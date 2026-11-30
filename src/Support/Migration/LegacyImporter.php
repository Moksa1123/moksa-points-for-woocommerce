<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\Tiers;
use Moksafopoi\Support\TierRewards;
use Moksafopoi\Support\UserLock;

defined( 'ABSPATH' ) || exit;

/**
 * Brings one member over from a previous points system: plan (read only), apply, undo, reconcile.
 *
 * What a member gets (all rows source `legacy_import`, written silently, refs fixed per member so a
 * re-run writes nothing twice):
 *
 * - Balance. When the other system lets points expire, every still-unexpired earning that has not been
 *   spent comes over as its own row with its own expiry date (spending is taken from the oldest first);
 *   otherwise one row. A balance the history cannot explain comes over without an expiry date and is
 *   reported.
 * - Tier total. An extra earning row plus an equal deduction (written first, so the deduction uses it up
 *   and no real points) lifts the tier total to the other system's lifetime figure without changing the
 *   balance.
 * - "Already happened" markers ({@see Ledger::mark_once()}) for tier bonuses already paid, this year's
 *   birthday gift, the registration bonus, and store-system references already booked, so none of them
 *   is paid or booked again.
 * - The history, read-only ({@see LegacyHistory}).
 *
 * Nothing in the other system is changed.
 */
final class LegacyImporter {

	public const NOTE           = 'legacy_import';
	public const META_DONE      = '_moksafopoi_legacy_imported';
	public const OPT_REF_PREFIX = 'moksafopoi_legacy_ref_prefix';
	public const OPT_DATES_TZ   = 'moksafopoi_legacy_dates_tz';
	public const MAX_POINTS     = 100000000;

	private LegacySource $source;

	public function __construct( LegacySource $source ) {
		$this->source = $source;
	}

	public function source(): LegacySource {
		return $this->source;
	}

	/**
	 * Exactly what applying would write for one member. Reads only.
	 *
	 * @return array{user_id:int,skip:bool,balance:int,collected:int,rows:array<int,array<string,mixed>>,markers:array<int,array<string,mixed>>,history:array<int,array<string,mixed>>,flags:array<int,string>,hash:string}
	 */
	public function plan( int $user_id ): array {
		$m       = $this->source->member( $user_id );
		$history = $this->source->history( $user_id );
		$name    = $this->source->name();
		$flags   = array();
		$rows    = array();
		$markers = array();

		$balance   = max( -self::MAX_POINTS, min( self::MAX_POINTS, (int) $m['balance'] ) );
		$collected = max( 0, min( self::MAX_POINTS, (int) $m['collected'] ) );
		if ( $balance !== (int) $m['balance'] || $collected !== (int) $m['collected'] ) {
			$flags[] = 'out_of_range';
		}

		$out = array(
			'user_id'   => $user_id,
			'skip'      => false,
			'balance'   => $balance,
			'collected' => $collected,
			'rows'      => array(),
			'markers'   => array(),
			'history'   => array(),
			'flags'     => array(),
			'hash'      => '',
		);
		if ( ! $m['has_data'] && array() === $history ) {
			$out['skip'] = true;
			return $out;
		}

		foreach ( $history as $i => $h ) {
			$history[ $i ]['date_utc'] = $this->to_utc( (string) $h['date_earning'] );
		}

		// 1) Balance: unexpired lots (spending taken from the oldest), or one row.
		$days = $this->source->expiry_days();
		$lots = array();
		if ( $days > 0 && $balance > 0 ) {
			$live = array();
			foreach ( $history as $h ) {
				if ( (int) $h['amount'] > 0 && '' === (string) $h['cancelled'] && '' !== (string) $h['date_utc'] ) {
					$live[] = $h;
				}
			}
			$spent = array_sum( array_map( static fn( array $h ): int => (int) $h['amount'], $live ) ) - $balance;
			foreach ( $live as $h ) {
				$left = (int) $h['amount'];
				if ( $spent > 0 ) {
					$take   = min( $left, $spent );
					$left  -= $take;
					$spent -= $take;
				}
				if ( $left > 0 ) {
					$lots[] = array(
						'points'     => $left,
						'log_id'     => (int) $h['id'],
						'expires_at' => gmdate( 'Y-m-d H:i:s', (int) strtotime( $h['date_utc'] . ' UTC' ) + $days * DAY_IN_SECONDS ),
					);
				}
			}
		}
		$lot_sum = array_sum( array_column( $lots, 'points' ) );
		$extra   = max( 0, $balance - $lot_sum );
		if ( $days > 0 && $extra > 0 ) {
			$flags[] = 'balance_not_in_history';
		}

		// 2) Tier total: lifted to the other system's lifetime figure without moving the balance.
		$positive = $lot_sum + $extra;
		$lift     = $collected - $positive;
		if ( $lift < 0 ) {
			$flags[] = 'lifetime_below_balance';
			$lift    = 0;
		}
		if ( $lift > 0 ) {
			$rows[] = $this->row( $lift, 'earn', $name . ':lifetime:' . $user_id, __( 'Lifetime points carried over', 'moksa-points-for-woocommerce' ), array( 'tier_only' => true ) );
			$rows[] = $this->row( -$lift, 'debit', $name . ':lifetime_offset:' . $user_id, __( 'Lifetime points carried over (not spendable)', 'moksa-points-for-woocommerce' ) );
		}
		if ( $extra > 0 ) {
			$rows[] = $this->row( $extra, 'earn', $name . ':balance:' . $user_id, __( 'Points balance carried over', 'moksa-points-for-woocommerce' ) );
		}
		foreach ( $lots as $lot ) {
			$rows[] = $this->row(
				(int) $lot['points'],
				'earn',
				$name . ':lot:' . $user_id . ':' . (int) $lot['log_id'],
				__( 'Points carried over', 'moksa-points-for-woocommerce' ),
				array( 'log_id' => (int) $lot['log_id'] ),
				(string) $lot['expires_at']
			);
		}
		if ( $balance < 0 ) {
			$flags[] = 'negative_balance';
			$rows[]  = $this->row( $balance, 'debit', $name . ':negative:' . $user_id, __( 'Negative balance carried over', 'moksa-points-for-woocommerce' ) );
		}

		// 3) Markers.
		$map = $this->level_map();
		foreach ( (array) $m['levels_reached'] as $level_id ) {
			if ( isset( $map[ (int) $level_id ] ) ) {
				$markers[] = $this->marker( TierRewards::SOURCE, TierRewards::ref( $user_id, $map[ (int) $level_id ] ) );
			} elseif ( (int) $level_id > 0 ) {
				$flags[] = 'level_unmapped:' . (int) $level_id;
			}
		}
		if ( (int) $m['birthday_year'] > 0 ) {
			$markers[] = $this->marker( 'birthday', \Moksafopoi\Modules\EarnTriggers\Module::birthday_ref( $user_id, (int) $m['birthday_year'] ) );
		}
		$registered = (bool) $m['signup_rewarded'];
		foreach ( $history as $h ) {
			if ( 'registration_exp' === (string) $h['action'] ) {
				$registered = true;
			}
		}
		if ( $registered ) {
			$markers[] = $this->marker( 'signup', 'signup_' . $user_id );
		}
		$profile = ! empty( $m['profile_done'] );
		foreach ( $history as $h ) {
			if ( 'completed_profile_exp' === (string) $h['action'] ) {
				$profile = true;
			}
		}
		if ( $profile ) {
			$markers[] = $this->marker( \Moksafopoi\Support\ProfileBonus::SOURCE, \Moksafopoi\Support\ProfileBonus::ref( $user_id ) );
		}
		foreach ( $this->references( $history ) as $ref => $points ) {
			if ( mb_strlen( 'ext:' . $ref ) > \Moksafopoi\Api::REF_MAX ) {
				$flags[] = 'reference_too_long';
				continue;
			}
			$markers[] = $this->marker( 'manual', 'ext:' . $ref, 'ext:' . $ref, array( 'points' => $points ) );
		}

		$out['rows']    = $rows;
		$out['markers'] = $markers;
		$out['history'] = $history;
		$out['flags']   = array_values( array_unique( $flags ) );
		$out['hash']    = md5( (string) wp_json_encode( array( $balance, $collected, $rows, $markers, count( $history ) ) ) );
		return $out;
	}

	/**
	 * Write one member's plan. Safe to repeat: every row and marker is written at most once.
	 *
	 * @param array<string,mixed> $plan From {@see plan()}.
	 * @return array{status:string,written:int,markers:int,history:int}
	 */
	public function apply( array $plan ): array {
		$user_id = (int) $plan['user_id'];
		if ( ! empty( $plan['skip'] ) || $user_id <= 0 ) {
			return array(
				'status'  => 'skipped',
				'written' => 0,
				'markers' => 0,
				'history' => 0,
			);
		}
		$result = UserLock::with(
			$user_id,
			function () use ( $plan, $user_id ): array {
				$written = 0;
				$marked  = 0;
				foreach ( $plan['rows'] as $row ) {
					$args = array(
						'silent' => true,
						'note'   => (string) $row['note'],
						'meta'   => (array) $row['meta'],
					);
					if ( '' !== (string) $row['expires_at'] ) {
						$args['expires_at'] = (string) $row['expires_at'];
					}
					if ( Ledger::record_once( $user_id, (int) $row['points'], (string) $row['type'], Ledger::SILENT_SOURCE, (string) $row['ref'], $args ) ) {
						++$written;
					}
				}
				foreach ( $plan['markers'] as $mk ) {
					if ( Ledger::mark_once(
						$user_id,
						(string) $mk['source'],
						(string) $mk['ref'],
						array(
							'bucket' => (string) $mk['bucket'],
							'note'   => self::NOTE,
							'meta'   => (array) $mk['meta'],
						)
					) ) {
						++$marked;
					}
				}
				$stored = LegacyHistory::store( $user_id, (array) $plan['history'] );
				update_user_meta(
					$user_id,
					self::META_DONE,
					wp_slash(
						(string) wp_json_encode(
							array(
								'at'        => gmdate( 'Y-m-d H:i:s' ),
								'source'    => $this->source->name(),
								'balance'   => (int) $plan['balance'],
								'collected' => (int) $plan['collected'],
								'history'   => count( (array) $plan['history'] ),
								'hash'      => (string) $plan['hash'],
							)
						)
					)
				);
				Ledger::recompute( $user_id );
				return array(
					'status'  => 'applied',
					'written' => $written,
					'markers' => $marked,
					'history' => $stored,
				);
			},
			10
		);
		if ( $result instanceof \WP_Error ) {
			return array(
				'status'  => 'busy',
				'written' => 0,
				'markers' => 0,
				'history' => 0,
			);
		}
		return $result;
	}

	/**
	 * Remove everything the import wrote for one member.
	 *
	 * @return int Ledger rows removed, or -1 when the member stayed busy and nothing was removed.
	 */
	public static function undo( int $user_id ): int {
		$removed = UserLock::with(
			$user_id,
			static function () use ( $user_id ): int {
				$n = LedgerStore::delete_legacy_import( $user_id );
				LegacyHistory::forget( $user_id );
				delete_user_meta( $user_id, self::META_DONE );
				Ledger::recompute( $user_id );
				return $n;
			},
			10
		);
		return $removed instanceof \WP_Error ? -1 : (int) $removed;
	}

	/**
	 * Compare one member across both systems.
	 *
	 * @return array{user_id:int,legacy_balance:int,balance:int,balance_diff:int,legacy_collected:int,tier_basis:int,tier_diff:int,legacy_level:string,tier:string,legacy_history:int,history:int,imported:bool,status:string}
	 */
	public function reconcile( int $user_id, ?array $plan = null ): array {
		$plan      = $plan ?? $this->plan( $user_id );
		$done      = get_user_meta( $user_id, self::META_DONE, true );
		$imported  = is_string( $done ) && '' !== $done;
		$balance   = Ledger::points( $user_id );
		$basis     = Tiers::basis( $user_id );
		$status    = Tiers::status( $user_id );
		$m         = $this->source->member( $user_id );
		$tier      = null !== $status && null !== $status['tier'] ? (string) $status['tier']['label'] : '';
		$legacy_tl = '';
		foreach ( $this->source->levels() as $level ) {
			if ( (string) $level['id'] === (string) $m['level'] ) {
				$legacy_tl = (string) $level['label'];
			}
		}
		$row = array(
			'user_id'          => $user_id,
			'legacy_balance'   => (int) $plan['balance'],
			'balance'          => $balance,
			'balance_diff'     => $balance - (int) $plan['balance'],
			'legacy_collected' => (int) $plan['collected'],
			'tier_basis'       => $basis,
			'tier_diff'        => $basis - (int) $plan['collected'],
			'legacy_level'     => '' !== $legacy_tl ? $legacy_tl : (string) $m['level'],
			'tier'             => $tier,
			'legacy_history'   => count( (array) $plan['history'] ),
			'history'          => LegacyHistory::count( $user_id ),
			'imported'         => $imported,
			'status'           => 'ok',
		);
		if ( ! empty( $plan['skip'] ) ) {
			$row['status'] = 'no_data';
		} elseif ( ! $imported ) {
			$row['status'] = 'not_imported';
		} elseif ( 0 !== $row['balance_diff'] ) {
			$row['status'] = 'balance_diff';
		} elseif ( 0 !== $row['tier_diff'] && ! in_array( 'lifetime_below_balance', (array) $plan['flags'], true ) ) {
			$row['status'] = 'tier_diff';
		} elseif ( $row['history'] !== min( LegacyHistory::MAX, $row['legacy_history'] ) ) {
			$row['status'] = 'history_diff';
		}
		return $row;
	}

	/**
	 * The other system's tier ids mapped to our ladder keys, by equal threshold.
	 *
	 * @return array<int,string>
	 */
	public function level_map(): array {
		$ours = array();
		foreach ( Tiers::ladder() as $tier ) {
			$ours[ (int) $tier['threshold'] ] = (string) $tier['key'];
		}
		$map = array();
		foreach ( $this->source->levels() as $level ) {
			if ( isset( $ours[ (int) $level['threshold'] ] ) ) {
				$map[ (int) $level['id'] ] = $ours[ (int) $level['threshold'] ];
			}
		}
		return $map;
	}

	/**
	 * Copy the other system's tier pictures and colours onto the matched tiers of our own ladder.
	 * Only empty slots are filled, so a picture or colour chosen here is never overwritten.
	 *
	 * @return array{copied:int,missing:int}
	 */
	public function copy_level_looks(): array {
		$map  = $this->level_map();
		$from = array();
		foreach ( $this->source->levels() as $level ) {
			if ( isset( $map[ (int) $level['id'] ] ) ) {
				$from[ $map[ (int) $level['id'] ] ] = $level;
			}
		}
		$stored = json_decode( (string) get_option( Tiers::OPTION, '' ), true );
		if ( ! is_array( $stored ) || array() === $stored ) {
			return array(
				'copied'  => 0,
				'missing' => 0,
			);
		}
		$copied  = 0;
		$missing = 0;
		foreach ( $stored as $i => $row ) {
			if ( ! is_array( $row ) || ! isset( $row['key'], $from[ (string) $row['key'] ] ) ) {
				continue;
			}
			$level   = $from[ (string) $row['key'] ];
			$changed = false;
			$image   = (int) ( $level['image_id'] ?? 0 );
			if ( empty( $row['image_id'] ) && $image > 0 && \Moksafopoi\Support\ImageField::usable( $image ) ) {
				$stored[ $i ]['image_id'] = $image;
				$changed                  = true;
			} elseif ( empty( $row['image_id'] ) && ! empty( $level['image_set'] ) && $image <= 0 ) {
				++$missing;
			}
			$color = \Moksafopoi\Support\ImageField::color( $level['color'] ?? '' );
			if ( empty( $row['color'] ) && '' !== $color ) {
				$stored[ $i ]['color'] = $color;
				$changed               = true;
			}
			if ( $changed ) {
				++$copied;
			}
		}
		if ( $copied > 0 ) {
			update_option( Tiers::OPTION, (string) wp_json_encode( array_values( $stored ) ) );
		}
		return array(
			'copied'  => $copied,
			'missing' => $missing,
		);
	}

	/**
	 * Store-system references found in the history (the text after the configured prefix in each
	 * entry's info), exactly as written: never lower-cased or trimmed, so two references that differ
	 * only in case or spacing stay two references. Value = points that entry booked.
	 *
	 * @param array<int,array<string,mixed>> $history
	 * @return array<string,int>
	 */
	public function references( array $history ): array {
		$prefix = (string) get_option( self::OPT_REF_PREFIX, '' );
		if ( '' === $prefix ) {
			return array();
		}
		$out = array();
		foreach ( $history as $h ) {
			$info = (string) ( $h['info'] ?? '' );
			if ( false === strpos( $info, $prefix ) ) {
				continue;
			}
			if ( preg_match_all( '/' . preg_quote( $prefix, '/' ) . '([^"\'\r\n;{}\[\]]+)/', $info, $found ) ) {
				foreach ( $found[1] as $ref ) {
					if ( '' !== $ref && ! isset( $out[ $ref ] ) ) {
						$out[ $ref ] = (int) $h['amount'];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * References that differ only by case or surrounding spaces, per member (counted, never merged).
	 *
	 * @param array<string,int> $refs
	 */
	public static function near_duplicate_groups( array $refs ): int {
		$groups = array();
		foreach ( array_keys( $refs ) as $ref ) {
			$groups[ strtolower( trim( (string) $ref ) ) ][] = $ref;
		}
		return count( array_filter( $groups, static fn( array $g ): bool => count( $g ) > 1 ) );
	}

	/** A date from the other system as UTC. */
	private function to_utc( string $date ): string {
		if ( '' === $date ) {
			return '';
		}
		if ( 'utc' === get_option( self::OPT_DATES_TZ, 'site' ) ) {
			return $date;
		}
		return get_gmt_from_date( $date, 'Y-m-d H:i:s' );
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	private function row( int $points, string $type, string $ref, string $note, array $meta = array(), string $expires_at = '' ): array {
		return array(
			'points'     => $points,
			'type'       => $type,
			'ref'        => $ref,
			'note'       => $note,
			'meta'       => $meta + array( 'from' => $this->source->name() ),
			'expires_at' => $expires_at,
		);
	}

	/**
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	private function marker( string $source, string $ref, string $bucket = '', array $meta = array() ): array {
		return array(
			'source' => $source,
			'ref'    => $ref,
			'bucket' => $bucket,
			'meta'   => $meta + array( 'from' => $this->source->name() ),
		);
	}
}
