<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Ledger;

use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Daily points-expiry sweep. Earn rows may carry an `expires_at`; when the configured
 * expiry window lapses, the still-unspent portion of those points is written back as a
 * negative `expire` row (idempotent per user+day), keeping the ledger the single truth.
 */
final class Expiry {

	public static function run(): void {
		$months = (int) get_option( 'moksafopoi_points_expire_months', 0 );
		if ( $months <= 0 ) {
			return; // Expiry disabled.
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// Users who hold earn rows that have passed their expires_at and still have a positive balance.
		$user_ids = LedgerStore::users_with_expired_earns( $now );

		$day = gmdate( 'Y-m-d' );
		foreach ( array_map( 'intval', $user_ids ) as $user_id ) {
			if ( Ledger::points( $user_id ) <= 0 ) {
				continue;
			}

			// Lot accounting: replay this user's ledger chronologically, building a queue of earn "lots"
			// (each with its own expires_at and order). Each debit consumes the lots it belongs to first:
			// an expiry row the lots that had expired when it was written, an order clawback the lots
			// earned on that order. Everything else, and any remainder, consumes the oldest lots first.
			// What is left in lots whose expires_at has now passed is the still-unspent expired portion,
			// so points already spent, clawed back or expired are never burned again, and points that do
			// not expire are never burned in place of ones that do.
			$lots = self::replay( LedgerStore::rows_chronological( $user_id ) );

			$burn = 0;
			foreach ( $lots as $lot ) {
				if ( $lot['remaining'] > 0 && self::has_expired( $lot['expires_at'], $now ) ) {
					$burn += $lot['remaining'];
				}
			}
			$burn = min( $burn, Ledger::points( $user_id ) ); // Never more than the member holds.
			if ( $burn <= 0 ) {
				continue;
			}
			Ledger::record_once(
				$user_id,
				-$burn,
				'expire',
				'expiry',
				$day,
				array(
					'bucket' => $day,
					'note'   => __( 'Points expiry', 'moksa-points-for-woocommerce' ),
				)
			);
		}
	}

	/**
	 * Remaining points per earn lot after replaying every debit.
	 *
	 * @param array<int,array<string,mixed>> $rows Oldest first.
	 * @return array<int,array{remaining:int,expires_at:string,order_id:int}>
	 */
	public static function replay( array $rows ): array {
		$lots = array();
		foreach ( $rows as $r ) {
			$delta = (int) $r['points_delta'];
			if ( $delta > 0 ) {
				$lots[] = array(
					'remaining'  => $delta,
					'expires_at' => (string) ( $r['expires_at'] ?? '' ),
					'order_id'   => (int) ( $r['order_id'] ?? 0 ),
				);
				continue;
			}
			if ( $delta >= 0 ) {
				continue;
			}
			$need    = -$delta;
			$order   = (int) ( $r['order_id'] ?? 0 );
			$created = (string) ( $r['created_at'] ?? '' );
			if ( 'expire' === (string) ( $r['type'] ?? '' ) ) {
				$need = self::consume(
					$lots,
					$need,
					static function ( array $lot ) use ( $created ): bool {
						return self::has_expired( $lot['expires_at'], $created );
					}
				);
			} elseif ( $order > 0 && 'earn_clawback' === (string) ( $r['type'] ?? '' ) ) {
				$need = self::consume(
					$lots,
					$need,
					static function ( array $lot ) use ( $order ): bool {
						return $lot['order_id'] === $order;
					}
				);
			}
			self::consume(
				$lots,
				$need,
				static function (): bool {
					return true;
				}
			);
		}
		return $lots;
	}

	/**
	 * Take up to $need points from matching lots, oldest first.
	 *
	 * @param array<int,array{remaining:int,expires_at:string,order_id:int}> $lots
	 * @return int What is still needed.
	 */
	private static function consume( array &$lots, int $need, callable $match ): int {
		foreach ( $lots as $k => $lot ) {
			if ( $need <= 0 ) {
				break;
			}
			if ( $lot['remaining'] <= 0 || ! $match( $lot ) ) {
				continue;
			}
			$take                     = min( $lot['remaining'], $need );
			$lots[ $k ]['remaining'] -= $take;
			$need                    -= $take;
		}
		return $need;
	}

	/** Has a lot with this expires_at expired at $when (both UTC Y-m-d H:i:s)? */
	private static function has_expired( string $expires_at, string $when ): bool {
		return '' !== $expires_at && $expires_at > '1971-01-01 00:00:00' && $expires_at <= $when;
	}
}
