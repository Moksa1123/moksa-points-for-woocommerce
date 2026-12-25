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
 * - Earning: the first time such an order is saved after the switch, what it looked like until then
 *   decides who pays its points, and the answer is kept on the order (see state()). An order the
 *   previous plugin dealt with, or that was completed before the switch, earns nothing here: its points
 *   are in the imported balance. An order still open at the switch earns here as usual. When neither is
 *   clear, no points move and the order is listed for the shop.
 * - Refund / cancellation: refunds made before the switch were the previous plugin's to settle. For
 *   those made since, the points it paid are taken back (like this plugin's own clawback) and the
 *   points the customer spent on the order there are given back (not counted towards tiers), in
 *   proportion to the refunded amount and cumulatively, never more than it left open.
 *
 * Only orders created before the switch time count, and only meta keys the shop lists.
 */
final class LegacyOrders {

	public const OPT_SWITCH_AT     = 'moksafopoi_legacy_switch_at';
	public const OPT_EARNED_KEYS   = 'moksafopoi_legacy_order_earned_keys';
	public const OPT_REDEEMED_KEYS = 'moksafopoi_legacy_order_redeemed_keys';
	public const DEFAULT_EARNED    = '_ywpar_points_earned, _ywpar_total_points';
	public const DEFAULT_REDEEMED  = '_ywpar_redemped_points, _ywpar_points_redeemed';

	/**
	 * Who pays the order's points: done (nobody any more) | open (this plugin) | a reason to ask the shop.
	 * Stored as `state:switch time`, so an import that was undone and run again decides anew.
	 */
	public const META_STATE = '_moksafopoi_legacy_state';
	/** Orders listed for the shop: order id => reason. */
	public const OPT_REVIEW = 'moksafopoi_legacy_review';

	private const REVIEW_MAX = 500;

	/** What YITH keeps on an order about points it already took back (its last refund only) or gave back. */
	private const YITH_TAKEN = '_ywpar_total_points_refunded';
	private const YITH_GIVEN = '_ywpar_redemped_points_reassigned';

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

	/** Whether the order's points were settled before the switch, so it earns nothing here. */
	public static function settled_there( \WC_Order $order ): bool {
		return self::earned_there( $order ) > 0 || 'done' === self::state( $order );
	}

	/**
	 * Before an order from before the switch is saved for the first time since: decide from what is still
	 * stored (completing the order again overwrites its completion date), and keep the answer.
	 *
	 * @param \WC_Abstract_Order $order
	 */
	public static function before_save( $order ): void {
		if ( ! $order instanceof \WC_Order || $order->get_id() <= 0 || ! self::is_legacy( $order ) || '' !== self::kept_state( $order ) ) {
			return;
		}
		// get_data() returns the stored values, without the changes about to be saved.
		$stored = $order->get_data();
		$state  = self::classify( $order, (string) ( $stored['status'] ?? '' ), $stored['date_completed'] ?? null );
		$order->update_meta_data( self::META_STATE, $state . ':' . self::switch_at() );
	}

	private static function kept_state( \WC_Order $order ): string {
		$kept = explode( ':', (string) $order->get_meta( self::META_STATE ) );
		return 2 === count( $kept ) && (int) $kept[1] === self::switch_at() ? $kept[0] : '';
	}

	/** The answer kept on the order, or '' for an order that is not from before the switch. */
	public static function state( \WC_Order $order ): string {
		if ( ! self::is_legacy( $order ) ) {
			return '';
		}
		$state = self::kept_state( $order );
		return '' !== $state ? $state : self::classify( $order, $order->get_status(), $order->get_date_completed() );
	}

	/**
	 * @param \WC_DateTime|null $completed
	 */
	private static function classify( \WC_Order $order, string $status, $completed ): string {
		$emptied = false;
		foreach ( self::keys( self::OPT_EARNED_KEYS, self::DEFAULT_EARNED ) as $key ) {
			if ( ! $order->meta_exists( $key ) ) {
				continue;
			}
			$value = $order->get_meta( $key, true );
			if ( is_scalar( $value ) && is_numeric( $value ) ) {
				return 'done'; // Paid there, even if that was 0 points.
			}
			$emptied = true; // Points taken back there on cancellation: due again once the order is active.
		}
		if ( $emptied ) {
			return 'open';
		}
		if ( $completed instanceof \WC_DateTime ) {
			return $completed->getTimestamp() < self::switch_at() ? 'done' : 'late_date';
		}
		if ( 'completed' === $status ) {
			return 'no_date';
		}
		return 'refunded' === $status ? 'refunded' : 'open';
	}

	/**
	 * Called when points are about to be paid: true when it is not clear whether they are due. The order
	 * is then listed for the shop, once, with an order note.
	 */
	public static function held_for_review( \WC_Order $order, int $user_id ): bool {
		$state = self::state( $order );
		if ( ! in_array( $state, array( 'late_date', 'no_date', 'refunded' ), true ) ) {
			return false;
		}
		$order_id = (int) $order->get_id();
		$list     = self::review();
		if ( isset( $list[ $order_id ] ) || null !== LedgerStore::row_for_ref( $user_id, 'spend_rule', (string) $order_id ) ) {
			return true; // Already listed, or already paid here.
		}
		$list[ $order_id ] = $state;
		update_option( self::OPT_REVIEW, array_slice( $list, -self::REVIEW_MAX, null, true ), false );
		$order->add_order_note( __( 'No points were given: this order is from before the switch to Moksa Points and it is not clear whether the previous plugin already dealt with it. Check it and add points by hand if they are due.', 'moksa-points-for-woocommerce' ) );
		return true;
	}

	/** @return array<int,string> Order id => reason. */
	public static function review(): array {
		$list = get_option( self::OPT_REVIEW, array() );
		return is_array( $list ) ? $list : array();
	}

	public static function reason_label( string $reason ): string {
		switch ( $reason ) {
			case 'no_date':
				return __( 'Completed at the switch, but without a completion date.', 'moksa-points-for-woocommerce' );
			case 'refunded':
				return __( 'Refunded at the switch, without a record of points paid.', 'moksa-points-for-woocommerce' );
			default:
				return __( 'Its completion date is after the switch, but no points were recorded for it.', 'moksa-points-for-woocommerce' );
		}
	}

	/**
	 * @param int $order_id
	 * @param int $refund_id
	 */
	public static function on_refunded( $order_id, $refund_id = 0 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! self::is_legacy( $order ) ) {
			return;
		}
		$total = (float) $order->get_total();
		self::settle( $order, $total > 0 ? self::refunded( $order, false ) / $total : 1.0 );
	}

	/** @param int $order_id */
	public static function on_cancelled( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! self::is_legacy( $order ) ) {
			return;
		}
		$total = (float) $order->get_total();
		self::settle( $order, $total > 0 ? 1 - self::refunded( $order, true ) / $total : 1.0 );
	}

	/** Money refunded before the switch, or since. */
	private static function refunded( \WC_Order $order, bool $before_switch ): float {
		$sum = 0.0;
		foreach ( $order->get_refunds() as $refund ) {
			if ( self::is_earlier( $refund ) === $before_switch ) {
				$sum += abs( (float) $refund->get_amount() );
			}
		}
		return $sum;
	}

	private static function is_earlier( \WC_Order_Refund $refund ): bool {
		$created = $refund->get_date_created();
		return null !== $created && $created->getTimestamp() < self::switch_at();
	}

	/**
	 * The most that may still be taken back of the points the previous plugin paid. YITH takes back all
	 * that is left of an order's points when a refund carries no lines, however small its amount.
	 */
	private static function open_to_claw( \WC_Order $order, int $earned ): int {
		$taken = self::meta_points( $order, array( self::YITH_TAKEN ) );
		if ( $taken <= 0 ) {
			return $earned;
		}
		foreach ( $order->get_refunds() as $refund ) {
			if ( self::is_earlier( $refund ) && array() === $refund->get_items( array( 'line_item', 'tax', 'shipping', 'fee', 'coupon' ) ) ) {
				return 0;
			}
		}
		return max( 0, $earned - $taken );
	}

	/** @param float $fraction Share of the order refunded since the switch. */
	private static function settle( \WC_Order $order, float $fraction ): void {
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$fraction = max( 0.0, min( 1.0, $fraction ) );
		$order_id = (int) $order->get_id();

		$earned = self::earned_there( $order );
		if ( $earned > 0 && ExternalOrders::claws_back( $order ) ) {
			$target  = min( (int) round( $earned * $fraction ), self::open_to_claw( $order, $earned ) );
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
			$target  = min( (int) round( $spent * $fraction ), max( 0, $spent - self::meta_points( $order, array( self::YITH_GIVEN ) ) ) );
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
