<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Ledger;

use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\EarnCap;
use Moksafopoi\Support\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The value ledger service: append-only writes, derived balance, history. Every
 * state-changing write goes through record_once(), whose UNIQUE idempotency_key makes a
 * replayed or late hook a no-op — this is what lets sibling listeners attach late and
 * orders re-process (status flips, cron replays) without ever double-crediting.
 *
 * Two value lanes share the ledger: integer `points` (loyalty) and a `currency`
 * store-credit amount (wallet / gift card). Balance is a projection (SUM of deltas),
 * cached in user_meta for fast checkout reads but always recomputable from the table.
 */
final class Ledger {

	private const META_POINTS = '_moksafopoi_balance';
	private const META_CREDIT = '_moksafopoi_credit_balance';

	/** Source of rows brought over from a previous points system (see Support\Migration\YithImporter). */
	public const SILENT_SOURCE = 'legacy_import';

	/**
	 * Write a zero-point row that only records "this already happened" (for example a tier bonus or a
	 * birthday bonus a previous points system had already paid, or a store-system reference it had
	 * already booked). It shares the idempotency key of the real write for the same source / ref / user,
	 * so the real write is refused afterwards. Never fires events. True when the marker was written.
	 *
	 * @param array{note?:string,meta?:array<string,mixed>,bucket?:string} $args
	 */
	public static function mark_once( int $user_id, string $source, string $source_ref, array $args = array() ): bool {
		if ( $user_id <= 0 || '' === $source || '' === $source_ref ) {
			return false;
		}
		$bucket = (string) ( $args['bucket'] ?? '' );
		$rows   = LedgerStore::insert_ignore(
			array(
				'user_id'         => $user_id,
				'points_delta'    => 0,
				'amount_delta'    => 0.0,
				'balance_after'   => self::points( $user_id ),
				'type'            => 'marker',
				'source'          => $source,
				'source_ref'      => $source_ref,
				'idempotency_key' => sha1( $source . ':' . $source_ref . ':' . $user_id . ':' . $bucket ),
				'order_id'        => 0,
				'note'            => (string) ( $args['note'] ?? '' ),
				'meta'            => isset( $args['meta'] ) ? (string) wp_json_encode( $args['meta'] ) : null,
				'created_by'      => get_current_user_id(),
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'      => null,
			)
		);
		return 1 === $rows;
	}

	/**
	 * Append one immutable ledger row, idempotently. A duplicate (source, source_ref,
	 * user, bucket) is silently ignored (already recorded) and returns false.
	 *
	 * @param array{amount_delta?:float,order_id?:int,note?:string,meta?:array<string,mixed>,bucket?:string,expires_at?:?string,created_by?:int} $args
	 * @return bool True when a NEW row was written; false when it was already recorded.
	 */
	public static function record_once( int $user_id, int $points_delta, string $type, string $source, string $source_ref, array $args = array() ): bool {
		$amount_delta = isset( $args['amount_delta'] ) ? (float) $args['amount_delta'] : 0.0;
		if ( $user_id <= 0 || ( 0 === $points_delta && 0.0 === $amount_delta ) ) {
			return false;
		}

		// Earn-cap safety valve: a positive points EARN is clamped to the per-period ceiling so no
		// combination of sources can be farmed past it. Only the `earn` branch is affected —
		// corrections (adjust), redemptions (redeem/debit) and the store-credit lane are exempt by
		// construction. Off by default; excluded sources pass through untouched. Applied here so every
		// current and future earn module is covered without editing each one.
		if ( $points_delta > 0 && 'earn' === $type && self::SILENT_SOURCE !== $source ) {
			// 排除名單:被排除的角色 / 帳號(員工、批發、測試帳號)完全不賺點 — 在 EarnCap 之前
			// 早退,同樣一次蓋掉所有賺點模組。花點 / 手動調整 / 儲值金不受影響。
			if ( \Moksafopoi\Support\EarnExclusions::excluded( $user_id ) ) {
				return false;
			}
			$points_delta = EarnCap::clamp( $user_id, $points_delta, $source );
			if ( $points_delta <= 0 && 0.0 === $amount_delta ) {
				return false; // Cap fully consumed — nothing left to book.
			}
		}

		$bucket = (string) ( $args['bucket'] ?? '' );
		$idem   = sha1( $source . ':' . $source_ref . ':' . $user_id . ':' . $bucket );

		// The running `balance_after` snapshot must be read + written atomically per user, or two
		// concurrent writes can both read the same cached base and stamp an incorrect running balance
		// on the ledger-browser column (the authoritative balance is always recomputed below — this only
		// keeps the informational per-row column exact). Serialise the snapshot + INSERT with the per-user
		// lock. It is re-entrant with any caller-held UserLock (transfer / redeem already lock);
		// on contention we fall back to an unlocked insert so a write is never blocked (best-effort snapshot).
		$do_insert = static function () use ( $user_id, $points_delta, $amount_delta, $type, $source, $source_ref, $idem, $args ): int {
			// INSERT IGNORE: 0 rows affected means the UNIQUE idempotency_key already exists.
			return LedgerStore::insert_ignore(
				array(
					'user_id'         => $user_id,
					'points_delta'    => $points_delta,
					'amount_delta'    => $amount_delta,
					'balance_after'   => self::points( $user_id ) + $points_delta,
					'type'            => $type,
					'source'          => $source,
					'source_ref'      => $source_ref,
					'idempotency_key' => $idem,
					'order_id'        => (int) ( $args['order_id'] ?? 0 ),
					'note'            => (string) ( $args['note'] ?? '' ),
					'meta'            => isset( $args['meta'] ) ? (string) wp_json_encode( $args['meta'] ) : null,
					'created_by'      => (int) ( $args['created_by'] ?? 0 ),
					'created_at'      => gmdate( 'Y-m-d H:i:s' ),
					'expires_at'      => isset( $args['expires_at'] ) ? $args['expires_at'] : null,
				)
			);
		};

		// The cached balance is recomputed inside the same lock as the insert, so a slower writer can
		// never store a sum that misses a row another writer added meanwhile.
		$row_id = 0;
		$write  = static function () use ( $do_insert, $user_id, &$row_id ): int {
			$n = (int) $do_insert();
			if ( 1 === $n ) {
				$row_id = LedgerStore::last_insert_id();
				self::recompute( $user_id );
			}
			return $n;
		};
		$locked = \Moksafopoi\Support\UserLock::with( $user_id, $write );
		$rows   = ( $locked instanceof \WP_Error ) ? $write() : (int) $locked;

		if ( 1 !== $rows ) {
			return false; // Duplicate — already recorded.
		}

		// Rows brought over from a previous points system are history, not something that just
		// happened: no "you earned" e-mail, LINE message, webhook or badge for them.
		if ( ! empty( $args['silent'] ) && self::SILENT_SOURCE === $source ) {
			return true;
		}

		/**
		 * A ledger row was written. Same keys as a store-system API history entry (schema 1), plus
		 * user_id; keys may be added, never renamed or removed.
		 *
		 * @param array<string,mixed> $entry
		 */
		do_action(
			'moksafopoi_ledger_entry_created',
			array(
				'schema'        => 1,
				'id'            => $row_id,
				'user_id'       => $user_id,
				'date'          => gmdate( 'Y-m-d H:i:s' ),
				'points'        => $points_delta,
				'credit'        => $amount_delta,
				'type'          => $type,
				'source'        => $source,
				'reference'     => 0 === strpos( $source_ref, 'ext:' ) ? substr( $source_ref, 4 ) : $source_ref,
				'order_id'      => (int) ( $args['order_id'] ?? 0 ),
				'note'          => (string) ( $args['note'] ?? '' ),
				'balance_after' => self::points( $user_id ),
				'expires_at'    => isset( $args['expires_at'] ) ? (string) $args['expires_at'] : null,
			)
		);

		$event_args                = $args;
		$event_args['ledger_type'] = $type;
		if ( 0 !== $points_delta ) {
			if ( $points_delta > 0 ) {
				do_action( 'moksafopoi_points_earned', $user_id, $points_delta, $source, $event_args );
			} else {
				do_action( 'moksafopoi_points_redeemed', $user_id, abs( $points_delta ), $source, $event_args );
			}
		}
		do_action( 'moksafopoi_balance_changed', $user_id, self::points( $user_id ), self::credit( $user_id ) );

		return true;
	}

	/** Current integer points balance (cached projection of the ledger). */
	public static function points( int $user_id ): int {
		$cached = get_user_meta( $user_id, self::META_POINTS, true );
		return '' === $cached ? self::recompute( $user_id )['points'] : (int) $cached;
	}

	/** Current currency store-credit balance (wallet / gift-card lane). */
	public static function credit( int $user_id ): float {
		$cached = get_user_meta( $user_id, self::META_CREDIT, true );
		return '' === $cached ? self::recompute( $user_id )['credit'] : (float) $cached;
	}

	/**
	 * Recompute both balances from the table and refresh the cached projection.
	 *
	 * @return array{points:int,credit:float}
	 */
	public static function recompute( int $user_id ): array {
		$sums   = LedgerStore::sums_for_user( $user_id );
		$points = $sums['p'];
		$credit = $sums['c'];
		update_user_meta( $user_id, self::META_POINTS, $points );
		update_user_meta( $user_id, self::META_CREDIT, $credit );
		return array(
			'points' => $points,
			'credit' => $credit,
		);
	}

	/**
	 * Recent ledger rows for a user (newest first).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function history( int $user_id, int $limit = 50, int $offset = 0 ): array {
		$limit = max( 1, min( 200, $limit ) );
		return LedgerStore::history( $user_id, $limit, max( 0, $offset ) );
	}
}
