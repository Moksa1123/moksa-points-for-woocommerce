<?php
// The cart earning hint against the points the same cart really earns once ordered and paid; the Store
// API data; nothing is written while it is shown; the check-in script; points per coupon used.
use Moksafopoi\Api;
use Moksafopoi\Modules\Display\CartBlocks;
use Moksafopoi\Modules\Display\Frontend;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\SpendRules\CartPoints;
use Moksafopoi\Support\GatewayPoints;
use Moksafopoi\Support\LedgerStore;

$ce_keys  = array( 'moksafopoi_points_per_currency', 'moksafopoi_earn_exclude_sale', 'moksafopoi_earn_include_shipping', 'moksafopoi_earn_include_tax', 'moksafopoi_earn_net_of_fees', 'moksafopoi_earn_rounding', 'moksafopoi_earn_max_per_order', 'moksafopoi_role_multipliers', 'moksafopoi_spend_bonus_tiers', 'moksafopoi_campaigns', 'moksafopoi_earn_cap_period', 'moksafopoi_earn_cap_amount', 'moksafopoi_earn_cap_exclude_sources', 'moksafopoi_disp_cart_msg', 'moksafopoi_disp_cart_visible_to', 'moksafopoi_earn_on_status', 'moksafopoi_earn_preset_meta_keys', 'moksafopoi_external_order_match', 'moksafopoi_coupon_bonus_points', 'moksafopoi_checkin_bonus', 'moksafopoi_redeem_rate', 'moksafopoi_redeem_step', 'moksafopoi_redeem_min_points', 'moksafopoi_redeem_max_percent', 'moksafopoi_redeem_max_fixed', 'moksafopoi_redeem_min_order', GatewayPoints::OPTION, 'moksafopoi_spendrules_enabled', 'woocommerce_calc_taxes' );
$ce_saved = array();
foreach ( $ce_keys as $ce_k ) {
	$ce_saved[ $ce_k ] = get_option( $ce_k, null );
	delete_option( $ce_k );
}
update_option( 'moksafopoi_spendrules_enabled', 'yes' );

$ce_product = static function ( string $price, array $meta = array(), string $sale = '' ): \WC_Product {
	$p = new \WC_Product_Simple();
	$p->set_name( 'Cart hint ' . $price );
	$p->set_regular_price( $price );
	if ( '' !== $sale ) {
		$p->set_sale_price( $sale );
	}
	$p->set_virtual( true );
	foreach ( $meta as $k => $v ) {
		$p->update_meta_data( $k, $v );
	}
	$p->save();
	return $p;
};
$ce_a   = $ce_product( '333.33' );
$ce_b   = $ce_product( '1000' );
$ce_fix = $ce_product( '50', array( '_moksafopoi_earn_override' => '7' ) );
$ce_no  = $ce_product( '400', array( '_moksafopoi_no_earn' => 'yes' ) );
$ce_off = $ce_product( '900', array(), '700' );
$ce_cat = $ce_product( '250' );
$ce_t   = wp_insert_term( 'Cart hint ' . wp_rand(), 'product_cat' );
update_term_meta( (int) $ce_t['term_id'], '_moksafopoi_cat_earn_multiplier', '1.5' );
wp_set_object_terms( $ce_cat->get_id(), array( (int) $ce_t['term_id'] ), 'product_cat' );
$ce_mix = array( array( $ce_a, 3 ), array( $ce_b, 1 ), array( $ce_fix, 2 ), array( $ce_no, 1 ), array( $ce_off, 1 ), array( $ce_cat, 1 ) );

$ce_coupon = static function ( string $type, string $amount, array $products = array() ): string {
	$c = new \WC_Coupon();
	$c->set_code( 'ce' . strtolower( wp_generate_password( 8, false ) ) );
	$c->set_discount_type( $type );
	$c->set_amount( $amount );
	$c->set_product_ids( $products );
	$c->save();
	return $c->get_code();
};
$ce_fixed = $ce_coupon( 'fixed_cart', '250' );
$ce_item  = $ce_coupon( 'percent', '37', array( $ce_a->get_id() ) );

if ( null === WC()->cart ) {
	wc_load_cart();
}
$ce_fee = 0.0;
add_action(
	'woocommerce_cart_calculate_fees',
	static function ( $cart ) use ( &$ce_fee ) {
		if ( 0.0 !== $ce_fee ) {
			$cart->add_fee( 'cart hint fee', $ce_fee );
		}
	},
	99
);
$ce_fill = static function ( array $items, array $coupons = array() ): void {
	WC()->cart->empty_cart();
	foreach ( $items as $row ) {
		WC()->cart->add_to_cart( $row[0]->get_id(), $row[1] );
	}
	foreach ( $coupons as $code ) {
		WC()->cart->apply_coupon( $code );
	}
	WC()->cart->calculate_totals();
};
/** Order the current cart, pay it, and return the points it earned. */
$ce_pay = static function ( int $user_id, string $payment = '' ): int {
	$order = new \WC_Order();
	$order->set_customer_id( $user_id );
	$order->set_payment_method( $payment );
	WC()->checkout()->set_data_from_cart( $order );
	$order->save();
	$order->set_status( 'processing' );
	$order->save();
	$row = LedgerStore::row_for_ref( $user_id, 'spend_rule', (string) $order->get_id() );
	return null === $row ? 0 : (int) $row['points_delta'];
};

$ce_cases = array(
	'plain'                 => array( array(), array(), 0.0 ),
	'coupon on the cart'    => array( array(), array( $ce_fixed ), 0.0 ),
	'coupon on one product' => array( array(), array( $ce_item ), 0.0 ),
	'two coupons'           => array( array(), array( $ce_fixed, $ce_item ), 0.0 ),
	'negative fee'          => array( array(), array(), -611.5 ),
	'coupon and fee'        => array( array(), array( $ce_fixed ), -300.0 ),
	'fee ignored'           => array( array( 'moksafopoi_earn_net_of_fees' => 'no' ), array(), -300.0 ),
	'sale items excluded'   => array( array( 'moksafopoi_earn_exclude_sale' => 'yes' ), array(), 0.0 ),
	'rate 0.1 rounded up'   => array( array( 'moksafopoi_points_per_currency' => '0.1', 'moksafopoi_earn_rounding' => 'ceil' ), array( $ce_item ), 0.0 ),
	'rate 0.033 rounded'    => array( array( 'moksafopoi_points_per_currency' => '0.033', 'moksafopoi_earn_rounding' => 'round' ), array(), 0.0 ),
	'role multiplier'       => array( array( 'moksafopoi_role_multipliers' => '{"customer":1.5}' ), array(), 0.0 ),
	'spend tier'            => array( array( 'moksafopoi_spend_bonus_tiers' => '[{"min":500,"mult":1.2},{"min":3000,"mult":2}]' ), array(), 0.0 ),
	'spend tier missed'     => array( array( 'moksafopoi_spend_bonus_tiers' => '[{"min":3000,"mult":2}]' ), array( $ce_fixed ), -900.0 ),
	'payment multiplier'    => array( array( GatewayPoints::OPTION => '{"cheque":1.7}' ), array(), 0.0 ),
	'order cap'             => array( array( 'moksafopoi_earn_max_per_order' => '500' ), array(), 0.0 ),
	'period cap'            => array( array( 'moksafopoi_earn_cap_period' => 'day', 'moksafopoi_earn_cap_amount' => '320', 'moksafopoi_earn_cap_exclude_sources' => 'manual' ), array(), 0.0 ),
	'campaign running'      => array( array( 'moksafopoi_campaigns' => wp_json_encode( array( array( 'id' => 'ce', 'name' => 'ce', 'start' => time() - DAY_IN_SECONDS, 'end' => time() + DAY_IN_SECONDS, 'points_mult' => 2.5, 'enabled' => true ) ) ) ), array(), 0.0 ),
	'shipping and tax'      => array( array( 'moksafopoi_earn_include_shipping' => 'yes', 'moksafopoi_earn_include_tax' => 'yes', 'woocommerce_calc_taxes' => 'yes' ), array( $ce_item ), -100.0 ),
	'all paid with credit'  => array( array(), array(), -99999.0 ),
);
$ce_fixed_points = array(
	'order cap'            => 500,
	'period cap'           => 320,
	'all paid with credit' => 14, // Fixed points per product do not follow the money paid.
);
if ( ! has_filter( 'moksafopoi_earn_multiplier', array( \Moksafopoi\Modules\Campaign\Module::class, 'apply_earn_multiplier' ) ) ) {
	add_filter( 'moksafopoi_earn_multiplier', array( \Moksafopoi\Modules\Campaign\Module::class, 'apply_earn_multiplier' ), 20, 3 );
}
// One product is shipped, at a flat 99.5, with a tax rate of 7.25% on goods and shipping.
$ce_b->set_virtual( false );
$ce_b->save();
$ce_zone = new \WC_Shipping_Zone( 0 );
$ce_inst = $ce_zone->add_shipping_method( 'flat_rate' );
update_option( 'woocommerce_flat_rate_' . $ce_inst . '_settings', array( 'title' => 'Flat', 'tax_status' => 'taxable', 'cost' => '99.5' ) );
\WC_Cache_Helper::get_transient_version( 'shipping', true );
$ce_rate = \WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate_state' => '', 'tax_rate' => '7.25', 'tax_rate_name' => 'T', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 1, 'tax_rate_class' => '' ) );
$ce_plain = 0;
foreach ( $ce_cases as $ce_name => $ce_case ) {
	foreach ( $ce_case[0] as $ce_k => $ce_v ) {
		update_option( $ce_k, $ce_v );
	}
	$ce_fee = $ce_case[2];
	$ce_u   = t_user( 'carthint' );
	wp_set_current_user( $ce_u );
	WC()->session->set( 'chosen_payment_method', 'cheque' );
	$ce_fill( $ce_mix, $ce_case[1] );
	$ce_shown = CartPoints::estimate();
	$ce_got   = $ce_pay( $ce_u, 'cheque' );
	t_eq( 'cart hint = points earned: ' . $ce_name, $ce_got, $ce_shown );
	t_ok( 'earns something: ' . $ce_name, $ce_got > 0, $ce_got );
	if ( 'plain' === $ce_name ) {
		$ce_plain = $ce_got;
	} elseif ( isset( $ce_fixed_points[ $ce_name ] ) ) {
		t_eq( 'exact points: ' . $ce_name, $ce_fixed_points[ $ce_name ], $ce_got );
	} elseif ( ! in_array( $ce_name, array( 'spend tier missed', 'fee ignored' ), true ) ) {
		t_ok( 'the setting changes the points: ' . $ce_name, $ce_got !== $ce_plain, $ce_got );
	}
	if ( 'shipping and tax' === $ce_name ) {
		t_ok( 'shipping and tax are both on the cart', (float) WC()->cart->get_shipping_total() > 0 && (float) WC()->cart->get_total_tax() > 0, array( WC()->cart->get_shipping_total(), WC()->cart->get_total_tax() ) );
	}
	foreach ( $ce_case[0] as $ce_k => $ce_v ) {
		delete_option( $ce_k );
	}
}
$ce_zone->delete_shipping_method( $ce_inst );
\WC_Tax::_delete_tax_rate( $ce_rate );
\WC_Cache_Helper::get_transient_version( 'shipping', true );
$ce_b->set_virtual( true );
$ce_b->save();
$ce_fee = 0.0;

// Points and store credit used at checkout, through their own discount lines.
$ce_u = t_user( 'carthint' );
wp_set_current_user( $ce_u );
Ledger::record_once( $ce_u, 50000, 'adjust', 'manual', 'ce-points', array( 'amount_delta' => 5000.0 ) );
$ce_fill( array( array( $ce_b, 1 ) ) );
t_eq( 'before redemption', 1000, CartPoints::estimate() );
WC()->session->set( 'moksafopoi_redeem_points', 20000 );
add_action( 'woocommerce_cart_calculate_fees', array( \Moksafopoi\Modules\CheckoutRedeem\Module::class, 'apply_fee' ) );
WC()->cart->calculate_totals();
$ce_paid = (float) WC()->cart->get_total( 'edit' );
t_ok( 'points took something off', $ce_paid < 1000, $ce_paid );
t_eq( 'hint follows points used', (int) floor( $ce_paid ), CartPoints::estimate() );
WC()->session->set( 'moksafopoi_redeem_points', 0 );
WC()->session->set( 'moksafopoi_wallet_amount', 300 );
add_action( 'woocommerce_cart_calculate_fees', array( \Moksafopoi\Modules\Wallet\Module::class, 'apply_fee' ) );
WC()->cart->calculate_totals();
$ce_paid = (float) WC()->cart->get_total( 'edit' );
t_ok( 'store credit took something off', $ce_paid < 1000, $ce_paid );
t_eq( 'hint follows store credit used', (int) floor( $ce_paid ), CartPoints::estimate() );
WC()->session->set( 'moksafopoi_wallet_amount', 0 );
WC()->cart->calculate_totals();
t_eq( 'and goes back', 1000, CartPoints::estimate() );

// Before a payment method is chosen: the first one offered counts.
$ce_offer = static fn() => array(
	'bacs'   => new \WC_Gateway_BACS(),
	'cheque' => new \WC_Gateway_Cheque(),
);
add_filter( 'woocommerce_available_payment_gateways', $ce_offer, 99 );
WC()->session->set( 'chosen_payment_method', '' );
update_option( GatewayPoints::OPTION, '{"bacs":2}' );
t_eq( 'nothing chosen: multiplier of the first payment method', 2000, CartPoints::estimate() );
update_option( GatewayPoints::OPTION, '{"cheque":3}' );
$ce_fill( array( array( $ce_b, 2 ) ) );
t_eq( 'nothing chosen: multiplier of another method does not count', 2000, CartPoints::estimate() );
WC()->session->set( 'chosen_payment_method', 'cheque' );
t_eq( 'chosen: its own multiplier', 6000, CartPoints::estimate() );
remove_filter( 'woocommerce_available_payment_gateways', $ce_offer, 99 );
delete_option( GatewayPoints::OPTION );
$ce_fill( array( array( $ce_b, 1 ) ) );
t_eq( 'no multipliers: back to the plain figure', 1000, CartPoints::estimate() );

// Showing the hint writes nothing, even when a filter callback saves the order it is given.
global $wpdb;
$ce_count = static function () use ( $wpdb ): array {
	return array(
		count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'status' => 'any' ) ) ),
		(int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', LedgerStore::table() ) ),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments}" ),
		(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
	);
};
$ce_seen = null;
$ce_save = static function ( $m, $u = 0, $order = null ) use ( &$ce_seen ) {
	$ce_seen = array( $order instanceof \WC_Order, $order->get_id(), $order->save(), $order->add_order_note( 'x' ), $order->get_customer_id() );
	$order->update_meta_data( 'x', 'y' );
	$order->save_meta_data();
	$order->update_status( 'completed' );
	$order->set_status( 'processing' );
	$order->save();
	$order->payment_complete( 'x' );
	return $m;
};
add_filter( 'moksafopoi_earn_multiplier', $ce_save, 99, 3 );
$ce_mails = 0;
$ce_mail  = static function ( $null ) use ( &$ce_mails ) {
	++$ce_mails;
	return true;
};
add_filter( 'pre_wp_mail', $ce_mail );
$ce_b->set_manage_stock( true );
$ce_b->set_stock_quantity( 50 );
$ce_b->save();
$ce_before = $ce_count();
$ce_fill( array( array( $ce_b, 2 ) ) );
t_eq( 'hint with a callback that saves', 2000, CartPoints::estimate() );
t_eq( 'the callback got an order for this member', array( true, 0, 0, 0, $ce_u ), $ce_seen );
t_eq( 'orders, ledger rows, notes, posts unchanged', $ce_before, $ce_count() );
remove_filter( 'moksafopoi_earn_multiplier', $ce_save, 99 );
remove_filter( 'pre_wp_mail', $ce_mail );
t_eq( 'no mail sent', 0, $ce_mails );
t_eq( 'stock unchanged', 50, (int) wc_get_product( $ce_b->get_id() )->get_stock_quantity() );

// Same contents: worked out once. Changed contents: worked out again.
$ce_runs = 0;
$ce_tick = static function ( $m ) use ( &$ce_runs ) {
	++$ce_runs;
	return $m;
};
add_filter( 'moksafopoi_earn_multiplier', $ce_tick, 99 );
$ce_fill( array( array( $ce_b, 3 ) ) );
CartPoints::estimate();
CartPoints::estimate();
t_eq( 'worked out once for the same cart', 1, $ce_runs );
remove_filter( 'moksafopoi_earn_multiplier', $ce_tick, 99 );

// A callback that fails hides the hint and nothing else.
$ce_throw = static function () {
	throw new \RuntimeException( 'test' );
};
add_filter( 'moksafopoi_earn_multiplier', $ce_throw, 99 );
$ce_fill( array( array( $ce_b, 4 ) ) );
t_eq( 'a failing callback shows no hint', array( 'label' => '', 'html' => '' ), CartBlocks::data() );
remove_filter( 'moksafopoi_earn_multiplier', $ce_throw, 99 );

// Text, audience, guests, nothing to earn.
$ce_fill( array( array( $ce_b, 5 ) ) );
update_option( 'moksafopoi_disp_cart_msg', 'Get <strong>{points}</strong><script>x()</script><img src=x onerror=y()>' );
$ce_html = CartBlocks::data()['html'];
t_ok( 'block text has the figure and allowed tags', false !== strpos( $ce_html, '<strong>5,000</strong>' ), $ce_html );
t_ok( 'block text has no script or event attribute', false === strpos( $ce_html, '<script' ) && false === strpos( $ce_html, 'onerror' ), $ce_html );
ob_start();
Frontend::render_cart();
t_ok( 'classic cart shows the same text', false !== strpos( (string) ob_get_clean(), $ce_html ) );
update_option( 'moksafopoi_disp_cart_visible_to', 'guests' );
t_eq( 'hidden from members when set to guests', '', Frontend::cart_hint() );
wp_set_current_user( 0 );
$ce_fill( array( array( $ce_b, 1 ) ) );
t_ok( 'guest sees the hint', false !== strpos( Frontend::cart_hint(), '1,000' ), Frontend::cart_hint() );
$ce_fee = -400.0;
$ce_fill( array( array( $ce_b, 1 ) ) );
t_eq( 'guest with a negative fee', 600, CartPoints::estimate() );
update_option( 'moksafopoi_earn_net_of_fees', 'no' );
$ce_fill( array( array( $ce_b, 2 ) ) );
t_eq( 'guest, fee not counted', 2000, CartPoints::estimate() );
delete_option( 'moksafopoi_earn_net_of_fees' );
$ce_fill( array( array( $ce_product( '0' ), 1 ) ) );
t_eq( 'goods total 0 with a negative fee', 0, CartPoints::estimate() );
$ce_fee = 0.0;
$ce_fill( array( array( $ce_no, 2 ) ) );
t_eq( 'nothing to earn shows nothing', '', Frontend::cart_hint() );
WC()->cart->empty_cart();
t_eq( 'empty cart shows nothing', '', Frontend::cart_hint() );
update_option( 'moksafopoi_spendrules_enabled', 'no' );
$ce_fill( array( array( $ce_b, 1 ) ) );
t_eq( 'no hint when purchases earn nothing', '', Frontend::cart_hint() );
update_option( 'moksafopoi_spendrules_enabled', 'yes' );
WC()->cart->empty_cart();

// Check-in: the script is printed, a click pays once a day.
wp_set_current_user( $ce_u );
update_option( 'moksafopoi_checkin_bonus', 5 );
wp_dequeue_script( 'moksafopoi-checkin' );
wp_deregister_script( 'moksafopoi-checkin' );
\Moksafopoi\Modules\EarnTriggers\Module::enqueue_checkin_script();
ob_start();
wp_scripts()->do_items( array( 'moksafopoi-checkin' ) );
t_ok( 'check-in code is printed', false !== strpos( (string) ob_get_clean(), 'moksafopoi-checkin-btn' ) );

// Points per coupon used: once per coupon, taken back in proportion, nothing while the amount is 0.
if ( ! has_action( 'moksafocou_coupon_redeemed' ) ) {
	( new \Moksafopoi\Modules\EarnOnCoupon\Module() )->boot();
}
$ce_order = static function ( int $user_id ) use ( $ce_b, $ce_no ): \WC_Order {
	$order = new \WC_Order();
	$order->set_customer_id( $user_id );
	$order->add_product( $ce_no, 2 );
	$order->calculate_totals();
	$order->set_status( 'processing' );
	$order->save();
	return $order;
};
$ce_u2 = t_user( 'cartcoupon' );
$ce_o  = $ce_order( $ce_u2 );
do_action( 'moksafocou_coupon_redeemed', 'aa', $ce_o, $ce_u2, 0.0, '' );
t_eq( 'amount not set: nothing', 0, Api::get_points( $ce_u2 ) );
update_option( 'moksafopoi_coupon_bonus_points', 30 );
foreach ( array( 'aa', 'bb', 'aa' ) as $ce_code ) {
	do_action( 'moksafocou_coupon_redeemed', $ce_code, $ce_o, $ce_u2, 0.0, '' );
}
t_eq( 'two coupons pay twice, a repeat pays nothing', 60, Api::get_points( $ce_u2 ) );
do_action( 'moksafocou_coupon_redeemed', 'cc', $ce_o, 0, 0.0, '' );
t_eq( 'a guest order pays nothing', 60, Api::get_points( $ce_u2 ) );
wc_create_refund( array( 'order_id' => $ce_o->get_id(), 'amount' => 400 ) );
t_eq( 'half refunded: half back', 30, Api::get_points( $ce_u2 ) );
wc_create_refund( array( 'order_id' => $ce_o->get_id(), 'amount' => 400 ) );
t_eq( 'all refunded: all back', 0, Api::get_points( $ce_u2 ) );
$ce_o = $ce_order( $ce_u2 );
do_action( 'moksafocou_coupon_redeemed', 'aa', $ce_o, $ce_u2, 0.0, '' );
$ce_o = wc_get_order( $ce_o->get_id() );
$ce_o->update_status( 'cancelled' );
t_eq( 'cancelled: all back', 0, Api::get_points( $ce_u2 ) );

wp_set_current_user( 0 );
remove_action( 'woocommerce_cart_calculate_fees', array( \Moksafopoi\Modules\Wallet\Module::class, 'apply_fee' ) );
foreach ( $ce_saved as $ce_k => $ce_v ) {
	null === $ce_v ? delete_option( $ce_k ) : update_option( $ce_k, $ce_v );
}
