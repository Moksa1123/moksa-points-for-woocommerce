<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\ExternalOrders;
use Moksafopoi\Support\LedgerStore;

defined( 'ABSPATH' ) || exit;

/**
 * Orders placed before the switch from a previous points plugin.
 *
 * - Earning: an order the previous plugin already paid points for (one of the "earned" meta keys is
 *   above 0) earns nothing here, since those points are already in the imported balance. An order it
 *   had not paid yet (for example still processing at the switch) earns here as usual.
 * - Refund / cancellation: the previous plugin is gone, so its share is settled here, in proportion to
 *   the refunded amount and cumulatively (each partial refund books only what is newly owed): the
 *   points it paid are taken back (like this plugin's own clawback) and the points the customer spent
 *   on the order there are given back (not counted towards tiers).
 *
 * Only orders created before the switch time count, and only meta keys the shop lists.
 */
final class LegacyOrders {

	public const OPT_SWITCH_AT     = 'moksafopoi_legacy_switch_at';
	public const OPT_EARNED_KEYS   = 'moksafopoi_legacy_order_earned_keys';
	public const OPT_REDEEMED_KEYS = 'moksafopoi_legacy_order_redeemed_keys';
	public const DEFAULT_EARNED    = '_ywpar_points_earned, _ywpar_total_points';
	public const DEFAULT_REDEEMED  = '_ywpar_points_redeemed';

	public static function register(): void {
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'on_cancelled' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'on_cancelled' ), 20 );
	}

	/** When the switch happened (0 = not switched; nothing here applies). */
	public static function switch_at(): int {
		return max( 0, (int) get_option( self::OPT_SWITCH_AT, 0 ) );
	}

	/** Whether the order was created before the switch. */
	public static function is_legacy( \WC_Order $order ): bool {
		$at      = self::switch_at();
		$created = $order->get_date_created();
		return $at > 0 && null !== $created && $created->getTimestamp() < $at;
	}

	/** Points the previous plugin paid on this order (0 when none, or not a pre-switch order). */
	public static function earned_there( \WC_Order $order ): int {
		return self::is_legacy( $order ) ? self::meta_points( $order, self::keys( self::OPT_EARNED_KEYS, self::DEFAULT_EARNED ) ) : 0;
	}

	/** Points the customer spent on this order in the previous plugin. */
	public static function redeemed_there( \WC_Order $order ): int {
		return self::is_legacy( $order ) ? self::meta_points( $order, self::keys( self::OPT_REDEEMED_KEYS, self::DEFAULT_REDEEMED ) ) : 0;
	}

	/**
	 * @param int $order_id
	 * @param int $refund_id
	 */
	public static function on_refunded( $order_id, $refund_id = 0 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$total = (float) $order->get_total();
		self::settle( $order, $total > 0 ? (float) $order->get_total_refunded() / $total : 1.0 );
	}

	/** @param int $order_id */
	public static function on_cancelled( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			self::settle( $order, 1.0 );
		}
	}

	private static function settle( \WC_Order $order, float $fraction ): void {
		if ( ! self::is_legacy( $order ) ) {
			return;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$fraction = max( 0.0, min( 1.0, $fraction ) );
		$order_id = (int) $order->get_id();

		$earned = self::earned_there( $order );
		if ( $earned > 0 && ExternalOrders::claws_back( $order ) ) {
			$target  = (int) round( $earned * $fraction );
			$already = -LedgerStore::sum_for_order_source( $user_id, $order_id, 'legacy_clawback' );
			if ( $target > $already ) {
				Ledger::record_once(
					$user_id,
					-( $target - $already ),
					'earn_clawback',
					'legacy_clawback',
					'legacy_clawback:' . $order_id . ':' . $target,
					array(
						'order_id' => $order_id,
						'note'     => __( 'Points from the previous plugin taken back on refund', 'moksa-points-for-woocommerce' ),
						'meta'     => array(
							'earned'   => $earned,
							'fraction' => $fraction,
						),
					)
				);
			}
		}

		$spent = self::redeemed_there( $order );
		if ( $spent > 0 && ExternalOrders::restores_spent( $order ) ) {
			$target  = (int) round( $spent * $fraction );
			$already = LedgerStore::sum_for_order_source( $user_id, $order_id, 'legacy_restore' );
			if ( $target > $already ) {
				Ledger::record_once(
					$user_id,
					$target - $already,
					'refund',
					'legacy_restore',
					'legacy_restore:' . $order_id . ':' . $target,
					array(
						'order_id' => $order_id,
						'note'     => __( 'Points spent in the previous plugin given back on refund', 'moksa-points-for-woocommerce' ),
						'meta'     => array(
							'spent'    => $spent,
							'fraction' => $fraction,
						),
					)
				);
			}
		}
	}

	/**
	 * Meta keys from a comma-separated option.
	 *
	 * @return array<int,string>
	 */
	private static function keys( string $option, string $default ): array {
		$raw  = (string) get_option( $option, $default );
		$keys = array();
		foreach ( explode( ',', $raw ) as $key ) {
			$key = (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', trim( $key ) );
			if ( '' !== $key && ! ExternalOrders::customer_controlled( $key ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/**
	 * The first of the keys with a positive number.
	 *
	 * @param array<int,string> $keys
	 */
	private static function meta_points( \WC_Order $order, array $keys ): int {
		foreach ( $keys as $key ) {
			$value = $order->get_meta( $key, true );
			if ( is_scalar( $value ) && is_numeric( $value ) && (float) $value > 0 ) {
				return (int) min( LegacyImporter::MAX_POINTS, round( (float) $value ) );
			}
		}
		return 0;
	}

	private function __construct() {}
}
