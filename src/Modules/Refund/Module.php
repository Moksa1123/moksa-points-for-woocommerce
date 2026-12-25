<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Refund;

use Moksafopoi\Support\OrderMember;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Api;
use Moksafopoi\Modules\AbstractModule;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * 退款回補(扣回已賺點數) — when an order is cancelled or refunded, claw back the loyalty points that
 * the purchase awarded, so a refunded order does not leave the customer holding points they should no
 * longer have. The counterpart flows are owned by their own modules and are intentionally NOT touched
 * here: {@see \Moksafopoi\Modules\CheckoutRedeem\Module} restores points SPENT at checkout,
 * {@see \Moksafopoi\Modules\GiftCard\Module} / Cashback reverse their store-credit grants.
 *
 * This module reverses only the EARN rows (ledger type `earn`) booked against the order — the spend
 * points. The clawback is idempotent (order-meta marker + the ledger UNIQUE ref) and books the full
 * amount owed: a customer who already spent the points ends up below zero, and later earnings fill
 * that first. No CPT / table: it reads the shared {@see Ledger} and writes one offsetting debit.
 */
final class Module extends AbstractModule {

	private const ORDER_MARK  = '_moksafopoi_earn_clawed';
	private const CLAWED_META = '_moksafopoi_earn_clawed_pts';

	public function slug(): string {
		return 'refund';
	}

	public function label(): string {
		return __( 'Refund claw-back (claw back earned points)', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'spend';
	}

	public function tagline(): string {
		return __( 'When an order is canceled / refunded, claw back the points issued for that purchase (the balance goes below zero when the points were already spent; points earned later make up for it first); works alongside checkout redemption refunds and store credit refunds.', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		// Cancellation has no refund object → full clawback. Refunds (partial OR full) fire
		// woocommerce_order_refunded → proportional clawback. The status-only
		// woocommerce_order_status_refunded hook is not used because it does not fire on a PARTIAL refund.
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'clawback' ) );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		add_action( 'woocommerce_order_status_refunded', array( \Moksafopoi\Support\ExternalOrders::class, 'mark_status_refund' ), 1 );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'on_status_refunded' ) );
	}

	/**
	 * A cancelled order put back to an active status gets back the points its cancellation took; a
	 * later cancellation takes them again.
	 *
	 * @param int    $order_id
	 * @param string $from
	 * @param string $to
	 */
	public static function on_status_changed( $order_id, $from = '', $to = '' ): void {
		// Given back once the order is paid for again (processing or completed), whichever way it got
		// there; the ledger says what a cancellation took beyond what refunds keep.
		if ( ! in_array( $to, array( 'processing', 'completed' ), true ) || $from === $to ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = OrderMember::of( $order, array( 'spend_rule', 'first_order', 'coupon_redeemed', 'earn_clawback' ) );
		if ( $user_id <= 0 ) {
			return;
		}
		$work = static function () use ( $order, $user_id ): void {
			$order_id = (int) $order->get_id();
			$clawed   = -LedgerStore::sum_for_order_source( $user_id, $order_id, 'earn_clawback' );
			$earned   = self::earned_points( $order_id, $user_id );
			// A cancellation takes everything. An order that kept some of its points was only refunded, and
			// what those refunds took is not worked out again on a change of status.
			if ( $clawed < $earned && '1' !== (string) $order->get_meta( self::ORDER_MARK ) ) {
				return;
			}
			// What the order's refunds took stays taken; only the cancellation's part comes back.
			$keep    = min( $clawed, self::refunds_take( $order, $earned ) );
			$restore = $clawed - $keep;
			if ( $restore <= 0 ) {
				return;
			}
			$round = self::rounds( $user_id, $order_id ) + 1;
			// The points come back with the expiry they were earned with.
			$earned_row = LedgerStore::row_for_ref( $user_id, 'spend_rule', (string) $order_id );
			$ok         = Ledger::record_once(
				$user_id,
				$restore,
				'earn_clawback',
				'earn_clawback',
				'earn_restore:' . $order_id . ':' . $round,
				array(
					'order_id'   => $order_id,
					'note'       => __( 'Points given back: the cancelled order is active again', 'moksa-points-for-woocommerce' ),
					'expires_at' => null !== $earned_row && ! empty( $earned_row['expires_at'] ) ? (string) $earned_row['expires_at'] : null,
				)
			);
			if ( $ok ) {
				$order->update_meta_data( self::CLAWED_META, (string) $keep );
				$order->delete_meta_data( self::ORDER_MARK );
				$order->save();
			}
		};
		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( \Moksafopoi\Support\UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'on_status_changed' ), array( (int) $order_id, $from, $to ), array( $order->get_status() ) );
		}
	}

	/** How many times a cancelled order was made active again, from the ledger. */
	private static function rounds( int $user_id, int $order_id ): int {
		return LedgerStore::count_ref_prefix( $user_id, 'earn_clawback', 'earn_restore:' . $order_id . ':' );
	}

	/** Reference suffix for the current round of an order that was made active again ('' before that). */
	private static function round_suffix( int $user_id, int $order_id ): string {
		$round = self::rounds( $user_id, $order_id );
		return $round > 0 ? ':r' . $round : '';
	}

	/** Cancellation: claw back the full earned points (no refund object exists). */
	public static function clawback( $order_id ): void {
		if ( ! \Moksafopoi\Support\ExternalOrders::claws_back( (int) $order_id ) ) {
			return;
		}
		self::reverse_earned( (int) $order_id, 1.0 );
	}

	/**
	 * Refund (partial or full): claw back earned points in proportion to the cumulative refunded amount.
	 *
	 * @param int $order_id
	 * @param int $refund_id
	 */
	public static function on_refunded( $order_id, $refund_id = 0 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! \Moksafopoi\Support\ExternalOrders::claws_back( $order ) ) {
			return;
		}
		self::reverse_earned( (int) $order_id, \Moksafopoi\Support\RefundShare::earn_share( $order ) );
	}

	/**
	 * Status set to Refunded on an order with a total of 0: WooCommerce adds no refund for it, so the
	 * whole order is settled here. Any other order is settled by its refund.
	 *
	 * @param int $order_id
	 */
	public static function on_status_refunded( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || (float) $order->get_total() > 0 ) {
			return;
		}
		if ( \Moksafopoi\Support\ExternalOrders::is_external( $order ) && 'all' !== get_option( 'moksafopoi_external_order_clawback', 'explicit' ) ) {
			return; // Only a real refund counts on these orders, or none at all.
		}
		self::reverse_earned( (int) $order_id, 1.0 );
	}

	/** Points the order's refunds (not its cancellation) take back, given what it earned. */
	private static function refunds_take( \WC_Order $order, int $earned ): int {
		$fraction = \Moksafopoi\Support\RefundShare::earn_share( $order );
		$before   = (float) $order->get_meta( \Moksafopoi\Modules\SpendRules\Module::META_REFUNDED_AT_EARN );
		if ( $before > 0 && $before < 1 && $fraction < 1 ) {
			$fraction = max( 0.0, ( $fraction - $before ) / ( 1 - $before ) );
		}
		return (int) round( $earned * $fraction );
	}

	/**
	 * Claw back earned points to match the refunded fraction, cumulatively and idempotently. Books the
	 * FULL owed reversal even if it drives the balance negative (a recoverable debt) — points already
	 * spent or transferred before the refund cannot escape the clawback. Successive partial
	 * refunds each book only the newly-owed delta.
	 */
	public static function reverse_earned( int $order_id, float $fraction ): void {
		$asked = $fraction; // As given, before the adjustment below; a retry starts from this again.
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = OrderMember::of( $order, array( 'spend_rule', 'first_order', 'coupon_redeemed', 'earn_clawback' ) );
		if ( $user_id <= 0 ) {
			return;
		}
		$earned = self::earned_points( $order_id, $user_id );
		if ( $earned <= 0 ) {
			$order->update_meta_data( self::ORDER_MARK, '1' ); // nothing to claw; mark to avoid re-scanning.
			$order->save();
			return;
		}

		$fraction = max( 0.0, min( 1.0, $fraction ) );
		// Points paid after part of the order was refunded already left that part out: only what was
		// refunded since counts, as a share of what was left.
		$before = (float) $order->get_meta( \Moksafopoi\Modules\SpendRules\Module::META_REFUNDED_AT_EARN );
		if ( $before > 0 && $before < 1 && $fraction < 1 ) {
			$fraction = max( 0.0, ( $fraction - $before ) / ( 1 - $before ) );
		}
		$target   = (int) round( $earned * $fraction ); // cumulative points that should be clawed by now.

		// Read what was already clawed from the ledger under the member's lock, so two refunds of the
		// same order processed at once cannot both see "nothing clawed yet".
		$work = static function () use ( $order, $order_id, $user_id, $earned, $fraction, $target ): void {
			$already = max(
				-LedgerStore::sum_for_order_source( $user_id, $order_id, 'earn_clawback' ),
				(int) $order->get_meta( self::CLAWED_META )
			);
			$delta   = $target - $already;
			if ( $delta <= 0 ) {
				return; // replay / earlier partial already covered this — idempotent no-op.
			}

			Ledger::record_once(
				$user_id,
				-$delta,
				'earn_clawback',
				'earn_clawback',
				'earn_clawback:' . $order_id . ':' . $target . self::round_suffix( $user_id, $order_id ), // ref advances with the cumulative target so each new partial books once.
				array(
					'order_id' => $order_id,
					'note'     => __( 'Claw back points earned on purchase', 'moksa-points-for-woocommerce' ),
					'meta'     => array(
						'earned'   => $earned,
						'fraction' => $fraction,
					),
				)
			);

			$order->update_meta_data( self::CLAWED_META, (string) $target );
			if ( $target >= $earned ) {
				$order->update_meta_data( self::ORDER_MARK, '1' );
			}
			$order->save();
		};

		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( \Moksafopoi\Support\UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'reverse_earned' ), array( $order_id, $asked ), array( $order->get_status() ) );
		}
	}

	/**
	 * Sum of the positive `earn` points this order awarded (spend-rule / coupon earn carry order_id).
	 * Reversal / adjust / store-credit rows are excluded by the type filter.
	 */
	private static function earned_points( int $order_id, int $user_id ): int {
		return max( 0, LedgerStore::earned_for_order_user( $order_id, $user_id ) );
	}
}
