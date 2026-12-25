<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\SpendRules;

use Moksafopoi\Support\EarnCap;
use Moksafopoi\Support\EarnExclusions;
use Moksafopoi\Support\GatewayPoints;
use Moksafopoi\Support\Rates;

defined( 'ABSPATH' ) || exit;

/**
 * Points the current cart would earn if it were ordered now, worked out by the same {@see EarnMath} the
 * paid order goes through: coupons, points and store credit used, multipliers, caps and excluded members
 * all count. Read-only. A guest sees what the purchase earns without any member multiplier.
 */
final class CartPoints {

	/** Settings the calculation reads. Loaded together, or each one never saved costs its own query. */
	private const SETTINGS = array(
		'moksafopoi_campaigns',
		'moksafopoi_currency_rates',
		'moksafopoi_earn_cap_amount',
		'moksafopoi_earn_cap_exclude_sources',
		'moksafopoi_earn_cap_period',
		'moksafopoi_earn_exclude_sale',
		'moksafopoi_earn_include_shipping',
		'moksafopoi_earn_include_tax',
		'moksafopoi_earn_max_per_order',
		'moksafopoi_earn_net_of_fees',
		'moksafopoi_earn_rounding',
		'moksafopoi_exclude_roles',
		'moksafopoi_exclude_users',
		'moksafopoi_gateway_multipliers',
		'moksafopoi_points_per_currency',
		'moksafopoi_role_multipliers',
		'moksafopoi_rounding',
		'moksafopoi_spend_bonus_tiers',
	);

	/** @var array{0:string,1:int}|null Result for the cart contents it was last worked out for. */
	private static ?array $last = null;

	/** Never throws: a hint that cannot be worked out is 0, which shows nothing. */
	public static function estimate(): int {
		try {
			return self::calculate();
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'Cart points estimate: ' . $e->getMessage(), array( 'source' => 'moksa-points' ) );
			}
			return 0;
		}
	}

	private static function calculate(): int {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart instanceof \WC_Cart || 'yes' !== get_option( 'moksafopoi_spendrules_enabled', 'no' ) ) {
			return 0;
		}
		$user_id = get_current_user_id();

		$lines = array();
		$goods = 0.0;
		$seen  = array();
		foreach ( $cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$total   = (float) ( $line['line_total'] ?? 0 );
			$goods  += $total;
			$lines[] = array(
				'product'    => $product,
				'product_id' => (int) ( $line['product_id'] ?? $product->get_id() ),
				'paid'       => max( 0.0, $total ),
				'quantity'   => (float) max( 0, (int) ( $line['quantity'] ?? 0 ) ),
			);
			$seen[]  = array( $product->get_id(), $line['quantity'] ?? 0, $total );
		}
		if ( array() === $lines ) {
			return 0;
		}

		$fees = array();
		foreach ( $cart->get_fees() as $fee ) {
			$fees[] = (float) ( $fee->total ?? 0 );
		}
		$shipping = (float) $cart->get_shipping_total();
		$tax      = (float) $cart->get_total_tax();
		wp_prime_option_caches( self::SETTINGS );
		$payment = self::payment_method();

		// The totals can change within one request (a cart update answers with the new cart), so the
		// result is kept for these exact contents only, and only until the request ends.
		$key = md5( (string) wp_json_encode( array( $user_id, get_woocommerce_currency(), $payment, $seen, $fees, $shipping, $tax ) ) );
		if ( null !== self::$last && self::$last[0] === $key ) {
			return self::$last[1];
		}

		// Variations take their categories from the parent, which is the product id of the line.
		update_object_term_cache( array_column( $lines, 'product_id' ), 'product' );
		foreach ( $lines as $i => $line ) {
			$terms                   = get_object_term_cache( $line['product_id'], 'product_cat' );
			$lines[ $i ]['term_ids'] = is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : null;
		}

		$points = 0;
		if ( $user_id <= 0 || ! EarnExclusions::excluded( $user_id ) ) {
			$order = new CartOrder();
			$order->set_customer_id( $user_id );
			$order->set_currency( get_woocommerce_currency() );
			$order->set_payment_method( $payment );

			$rate      = Rates::earn_rate( $order );
			$tier_mult = (float) apply_filters( 'moksafopoi_earn_multiplier', 1.0, $user_id, $order );
			$earned    = EarnMath::points( $lines, $shipping, $tax, EarnMath::net_factor( $goods, $fees ), $rate, $tier_mult, $user_id );
			$points    = max( 0, EarnCap::clamp( $user_id, $earned['points'], 'spend_rule' ) );
		}
		self::$last = array( $key, $points );
		return $points;
	}

	/**
	 * The payment method the order would use: the one chosen, or before any choice the first one offered,
	 * which is what the checkout preselects. Only looked up when payment methods have multipliers.
	 */
	private static function payment_method(): string {
		$chosen = WC()->session ? (string) WC()->session->get( 'chosen_payment_method', '' ) : '';
		if ( '' !== $chosen || array() === GatewayPoints::map() ) {
			return $chosen;
		}
		return (string) array_key_first( WC()->payment_gateways()->get_available_payment_gateways() );
	}
}
