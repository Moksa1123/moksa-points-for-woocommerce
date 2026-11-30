<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Cashback;

use Moksafopoi\Support\OrderMember;
use Moksafopoi\Modules\AbstractModule;
use Moksafopoi\Modules\Ledger\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * 消費回饋(儲值金) — a native "spend and get NT$ back" rebate. When an order is paid, a configurable
 * percentage of the order value is booked as store credit (the wallet lane) through the idempotent
 * ledger, so it stacks cleanly with loyalty points (which are a separate lane). A later refund reverses
 * the rebate once, proportionally.
 *
 * Native + self-contained: unlike the original design note (which assumed a moforcoupon cashback event
 * that does not exist), this computes the rebate itself from the order total. No CPT, no custom table —
 * config lives in options, the value lives in {@see Ledger} (amount_delta), idempotency is keyed on the
 * order id so a status flip / cron replay never double-credits.
 */
final class Module extends AbstractModule {

	private const ORDER_MARK = '_moksafopoi_cashback_credited';
	/** Share of the order already refunded when the cashback was paid (0..1). */
	private const REFUNDED_BEFORE = '_moksafopoi_cashback_refunded_before';

	public function slug(): string {
		return 'cashback';
	}

	public function label(): string {
		return __( 'Purchase cashback (store credit)', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'earn';
	}

	public function tagline(): string {
		return __( 'After an order is paid, give back a fixed % of the amount as customer store credit (usable at checkout); refunds reverse it proportionally.', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		add_action( 'woocommerce_order_status_completed', array( self::class, 'credit_order' ) );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'credit_order' ) );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'reverse_order' ) );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'reverse_order' ) );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ config */

	public static function rate(): float {
		return max( 0.0, (float) get_option( 'moksafopoi_cashback_rate', 0 ) );
	}

	private static function basis_is_total(): bool {
		return 'total' === (string) get_option( 'moksafopoi_cashback_basis', 'subtotal' );
	}

	private static function min_spend(): float {
		return max( 0.0, (float) get_option( 'moksafopoi_cashback_min_spend', 0 ) );
	}

	private static function max_cashback(): float {
		return max( 0.0, (float) get_option( 'moksafopoi_cashback_max', 0 ) );
	}

	/* ------------------------------------------------------------------ math */

	/**
	 * The rebate an order earns: basis × rate%, floored (house-safe), clamped by min-spend + max-cap.
	 * Basis is the ex-tax subtotal by default (excludes shipping/tax), or the grand total when so
	 * configured.
	 */
	public static function cashback_for( \WC_Order $order ): float {
		$rate = self::rate();
		if ( $rate <= 0 ) {
			return 0.0;
		}
		// Base cashback on the REAL money paid, not the pre-discount subtotal. get_total() already
		// reflects coupon discounts and the negative store-credit/points cart fee, so an order paid
		// with credit/points or a heavy coupon does not mint cashback on money that was never spent.
		// Capped at the product subtotal so shipping/tax can't inflate it above merchandise value.
		// Money already refunded before the cashback is paid earns none.
		$paid  = max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() );
		$basis = min( $paid, (float) $order->get_subtotal() );
		if ( $basis < self::min_spend() ) {
			return 0.0;
		}
		$value = floor( $basis * ( $rate / 100.0 ) );
		$max   = self::max_cashback();
		if ( $max > 0 ) {
			$value = min( $value, $max );
		}
		return max( 0.0, $value );
	}

	/* ------------------------------------------------------------------ credit / reverse */

	/** @param int $order_id */
	public static function credit_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$value = self::cashback_for( $order );
		if ( $value <= 0 ) {
			return;
		}
		$ok = Ledger::record_once(
			$user_id,
			0,
			'cashback',
			'cashback',
			'cashback:' . $order_id,
			array(
				'amount_delta' => $value,
				'order_id'     => $order_id,
				'note'         => __( 'Purchase cashback store credit', 'moksa-points-for-woocommerce' ),
			)
		);
		if ( $ok ) {
			$order->update_meta_data( self::ORDER_MARK, (string) $value );
			$order->update_meta_data( self::REFUNDED_BEFORE, (string) \Moksafopoi\Support\RefundShare::fraction( $order ) );
			$order->save();
		}
	}

	/** Cancelled or fully refunded: take back all of the cashback. */
	public static function reverse_order( int $order_id ): void {
		self::take_back( (int) $order_id, 1.0 );
	}

	/**
	 * Partial refund: take back the same share of the cashback.
	 *
	 * @param int $order_id
	 */
	public static function on_refunded( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			self::take_back( (int) $order_id, self::refund_share( $order ) );
		}
	}

	/**
	 * Share of the cashback the order's refunds take back. Cashback paid after part of the order was
	 * refunded already left that part out: only what was refunded since counts, as a share of the rest.
	 */
	private static function refund_share( \WC_Order $order ): float {
		$fraction = \Moksafopoi\Support\RefundShare::fraction( $order );
		$before   = (float) $order->get_meta( self::REFUNDED_BEFORE );
		if ( $before > 0 && $before < 1 ) {
			$fraction = max( 0.0, ( $fraction - $before ) / ( 1 - $before ) );
		}
		return max( 0.0, min( 1.0, $fraction ) );
	}

	/** Reference suffix for the current round of an order made active again ('' before that). */
	private static function round_suffix( int $user_id, int $order_id ): string {
		$round = \Moksafopoi\Support\LedgerStore::count_ref_prefix( $user_id, 'cashback_refund', 'cashback_restore:' . $order_id . ':' );
		return $round > 0 ? ':r' . $round : '';
	}

	/**
	 * A cancelled order made active again gets back the cashback its cancellation took; what its
	 * refunds took stays taken. A later cancellation takes it again.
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
		$value   = (float) $order->get_meta( self::ORDER_MARK );
		$user_id = OrderMember::of( $order, array( 'cashback' ) );
		if ( $value <= 0 || $user_id <= 0 ) {
			return;
		}
		$keep = round( $value * self::refund_share( $order ), 2 );
		$work = static function () use ( $user_id, $order_id, $keep ): void {
			$order_id = (int) $order_id;
			$taken    = round( -\Moksafopoi\Support\LedgerStore::credit_for_order_source( $user_id, $order_id, 'cashback_refund' ), 2 );
			$restore  = round( $taken - min( $taken, $keep ), 2 );
			if ( $restore <= 0 ) {
				return;
			}
			$next = \Moksafopoi\Support\LedgerStore::count_ref_prefix( $user_id, 'cashback_refund', 'cashback_restore:' . $order_id . ':' ) + 1;
			Ledger::record_once(
				$user_id,
				0,
				'cashback_reverse',
				'cashback_refund',
				'cashback_restore:' . $order_id . ':' . $next,
				array(
					'amount_delta' => $restore,
					'order_id'     => $order_id,
					'note'         => __( 'Purchase cashback given back: the cancelled order is active again', 'moksa-points-for-woocommerce' ),
				)
			);
		};
		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( \Moksafopoi\Support\UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'on_status_changed' ), array( (int) $order_id, $from, $to ), array( $order->get_status() ) );
		}
	}

	/**
	 * Take back cashback up to `fraction` of what the order earned, cumulatively: what was already taken
	 * back is read from the ledger under the member's lock, so each refund books only the new part.
	 */
	public static function take_back( int $order_id, float $fraction ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$value = (float) $order->get_meta( self::ORDER_MARK );
		if ( $value <= 0 ) {
			return; // nothing credited.
		}
		$user_id = OrderMember::of( $order, array( 'cashback' ) );
		if ( $user_id <= 0 ) {
			return;
		}
		$target = round( $value * max( 0.0, min( 1.0, $fraction ) ), 2 );
		$work   = static function () use ( $user_id, $order_id, $target ): void {
			$already = round( -\Moksafopoi\Support\LedgerStore::credit_for_order_source( $user_id, $order_id, 'cashback_refund' ), 2 );
			$delta   = round( $target - $already, 2 );
			if ( $delta <= 0 ) {
				return;
			}
			Ledger::record_once(
				$user_id,
				0,
				'cashback_reverse',
				'cashback_refund',
				'cashback_refund:' . $order_id . ':' . (int) round( $target * 100 ) . self::round_suffix( $user_id, $order_id ),
				array(
					'amount_delta' => -$delta,
					'order_id'     => $order_id,
					'note'         => __( 'Purchase cashback store credit reversal', 'moksa-points-for-woocommerce' ),
				)
			);
		};
		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( \Moksafopoi\Support\UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'take_back' ), array( $order_id, $fraction ), array( $order->get_status() ) );
		}
	}
}
