<?php
// Points and refunds: every order of naming lines / typing an amount / changing the status has to
// take back exactly what the refunded part earned, and give back exactly what it spent.
use Moksafopoi\Api;
use Moksafopoi\Modules\CheckoutRedeem\Module as CheckoutRedeem;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\SpendRules\Module as SpendRules;
use Moksafopoi\Support\ProductPoints;

$rs_opts = array(
	'moksafopoi_points_per_currency',
	'moksafopoi_earn_on_status',
	'moksafopoi_earn_include_shipping',
	'moksafopoi_earn_include_tax',
	'moksafopoi_earn_preset_meta_keys',
	'moksafopoi_earn_max_per_order',
	'moksafopoi_earn_net_of_fees',
	'moksafopoi_external_order_earn',
	'moksafopoi_external_order_match',
	'moksafopoi_external_order_clawback',
	'moksafopoi_external_order_restore',
	'moksafopoi_first_order_bonus',
	'moksafopoi_signup_bonus',
	'moksafopoi_points_expire_months',
	'woocommerce_calc_taxes',
);
$rs_keep = array();
foreach ( $rs_opts as $k ) {
	$rs_keep[ $k ] = get_option( $k, null );
}
$rs_reset = static function ( array $set = array() ) use ( $rs_opts ): void {
	foreach ( $rs_opts as $k ) {
		delete_option( $k );
	}
	update_option( 'moksafopoi_points_per_currency', 1 );
	foreach ( $set as $k => $v ) {
		update_option( $k, $v );
	}
};
t_section( 'refund share: order storage = ' . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'tables' : 'posts' ) );

$rs_product = static function ( string $name, float $price ): WC_Product {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( (string) $price );
	$p->save();
	return $p;
};
$rs_a = $rs_product( 'RS A', 600 );
$rs_b = $rs_product( 'RS B', 400 );

/** An order of A 600 + B 400 + shipping 100, optionally with a fee line (negative = discount) and order meta. */
$rs_order = static function ( array $args = array() ) use ( $rs_a, $rs_b ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => t_user( 'rs' ) ) );
	$o->add_product( $rs_a, 1 );
	$o->add_product( $rs_b, 1 );
	$ship = new WC_Order_Item_Shipping();
	$ship->set_method_title( 'Ship' );
	$ship->set_total( '100' );
	$o->add_item( $ship );
	if ( ! empty( $args['fee'] ) ) {
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Fee' );
		$fee->set_tax_status( 'none' );
		$fee->set_total( (string) $args['fee'] );
		$o->add_item( $fee );
	}
	foreach ( $args['meta'] ?? array() as $k => $v ) {
		$o->update_meta_data( $k, $v );
	}
	if ( ! empty( $args['free'] ) ) {
		foreach ( $o->get_items( array( 'line_item', 'shipping' ) ) as $it ) {
			$it->set_total( '0' );
		}
	}
	$o->calculate_totals( ! empty( $args['tax'] ) );
	$o->save();
	return $o;
};
$rs_status = static function ( WC_Order $o, string $status ): void {
	$o = wc_get_order( $o->get_id() );
	$o->set_status( $status );
	$o->save();
};
/** $what: a number (amount only), or the named lines: A / B / ship / fee => money, tax => per line, qty, amount => typed amount. */
$rs_refund = static function ( WC_Order $o, $what ): void {
	$o     = wc_get_order( $o->get_id() );
	$lines = array();
	$sum   = 0.0;
	if ( is_array( $what ) ) {
		$ids = array();
		foreach ( $o->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $id => $it ) {
			if ( $it instanceof WC_Order_Item_Shipping ) {
				$ids['ship'] = $id;
			} elseif ( $it instanceof WC_Order_Item_Fee ) {
				$ids['fee'] = $id;
			} else {
				$ids[ 'RS A' === $it->get_name() ? 'A' : 'B' ] = $id;
			}
		}
		foreach ( array( 'A', 'B', 'ship', 'fee' ) as $n ) {
			if ( isset( $what[ $n ] ) ) {
				$tax                 = $what['tax'][ $n ] ?? array();
				$lines[ $ids[ $n ] ] = array(
					'qty'          => in_array( $n, array( 'A', 'B' ), true ) ? ( $what['qty'] ?? 1 ) : 0,
					'refund_total' => $what[ $n ],
					'refund_tax'   => $tax,
				);
				$sum                += $what[ $n ] + array_sum( $tax );
			}
		}
	}
	$r = wc_create_refund(
		array(
			'order_id'   => $o->get_id(),
			'amount'     => is_array( $what ) ? ( $what['amount'] ?? $sum ) : $what,
			'line_items' => $lines,
		)
	);
	if ( is_wp_error( $r ) ) {
		t_ok( 'refund created', false, $r->get_error_message() );
	}
};
$rs_points = static function ( WC_Order $o ): int {
	return Api::get_points( (int) $o->get_customer_id() );
};
/** Run steps in turn; each step is array( do, expected points after it ). */
$rs_run = static function ( string $name, WC_Order $o, array $steps ) use ( $rs_refund, $rs_status, $rs_points ): void {
	foreach ( $steps as $i => $step ) {
		if ( is_string( $step[0] ) ) {
			$rs_status( $o, $step[0] );
		} else {
			$rs_refund( $o, $step[0] );
		}
		t_eq( $name . ' [' . ( $i + 1 ) . ': ' . ( is_string( $step[0] ) ? $step[0] : wp_json_encode( $step[0] ) ) . ']', $step[1], $rs_points( $o ) );
	}
};
$A    = array( 'A' => 600 );
$B    = array( 'B' => 400 );
$SHIP = array( 'ship' => 100 );

t_section( 'refund share: points paid first, then refunds' );
$rs_reset();
$rs_run( 'named, then status', $rs_order(), array( array( 'processing', 1000 ), array( $A, 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'named, then amount', $rs_order(), array( array( 'processing', 1000 ), array( $A, 400 ), array( 250, 200 ), array( 250, 0 ) ) );
$rs_run( 'amount, then named', $rs_order(), array( array( 'processing', 1000 ), array( 550, 500 ), array( $B, 100 ), array( 150, 0 ) ) );
$rs_run( 'named twice', $rs_order(), array( array( 'processing', 1000 ), array( $A, 400 ), array( $B, 0 ), array( $SHIP, 0 ) ) );
$rs_run( 'full amount', $rs_order(), array( array( 'processing', 1000 ), array( 1100, 0 ) ) );
$rs_run( 'amount in three', $rs_order(), array( array( 'processing', 1000 ), array( 275, 750 ), array( 275, 500 ), array( 550, 0 ) ) );
$rs_run( 'status only', $rs_order(), array( array( 'processing', 1000 ), array( 'refunded', 0 ) ) );
$rs_run( 'shipping, then goods', $rs_order(), array( array( 'processing', 1000 ), array( $SHIP, 1000 ), array( $A, 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'amount, then shipping', $rs_order(), array( array( 'processing', 1000 ), array( 550, 500 ), array( $SHIP, 500 ), array( 450, 0 ) ) );
$rs_run( 'part of a line', $rs_order(), array( array( 'processing', 1000 ), array( array( 'A' => 150, 'qty' => 0 ), 850 ), array( 'refunded', 0 ) ) );
$rs_run( 'line named by quantity, amount typed', $rs_order(), array( array( 'processing', 1000 ), array( array( 'A' => 0, 'amount' => 550 ), 500 ), array( 'refunded', 0 ) ) );
$rs_run( 'line named, larger amount typed', $rs_order(), array( array( 'processing', 1000 ), array( array( 'A' => 600, 'amount' => 850 ), 200 ), array( 'refunded', 0 ) ) );

$rs_run( 'half by name, rest by amount', $rs_order(), array( array( 'processing', 1000 ), array( array( 'A' => 300, 'B' => 200, 'qty' => 0 ), 500 ), array( 600, 0 ) ) );
$rs_run( 'one line, then cancelled', $rs_order(), array( array( 'processing', 1000 ), array( $A, 400 ), array( 'cancelled', 0 ) ) );
// Line A sold at 480 after a discount; the refund names it at its price before the discount.
$rs_cut = static function () use ( $rs_order ): WC_Order {
	$o = $rs_order();
	foreach ( $o->get_items() as $it ) {
		if ( 'RS A' === $it->get_name() ) {
			$it->set_total( '480' );
			$it->save();
		}
	}
	$o = wc_get_order( $o->get_id() );
	$o->calculate_totals( false );
	$o->save();
	return $o;
};
$rs_run( 'line refunded above what was paid', $rs_cut(), array( array( 'processing', 880 ), array( array( 'A' => 600, 'amount' => 480 ), 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'line refunded above what was paid, twice', $rs_cut(), array( array( 'processing', 880 ), array( array( 'A' => 600, 'amount' => 480 ), 400 ), array( array( 'B' => 480, 'amount' => 480 ), 0 ), array( 20, 0 ) ) );

t_section( 'refund share: points already spent' );
$o   = $rs_order();
$uid = (int) $o->get_customer_id();
$rs_status( $o, 'processing' );
Ledger::record_once( $uid, -900, 'redeem', 'rs_spend', 'rs_spend_' . $uid, array() );
$rs_refund( $o, $A );
t_eq( 'balance goes below zero', -500, $rs_points( $o ) );
t_ok( 'a deduction by hand is still refused below zero', 'insufficient' === Api::adjust_detailed( $uid, -1, 'x', 'rs-neg-' . $uid )['status'] );
\Moksafopoi\Modules\Ledger\Expiry::run();
t_eq( 'the expiry run takes nothing more', -500, $rs_points( $o ) );
Ledger::record_once( $uid, 700, 'earn', 'rs_more', 'rs_more_' . $uid, array() );
t_eq( 'later points fill the gap first', 200, $rs_points( $o ) );

t_section( 'refund share: many small refunds end at exactly zero' );
foreach ( array( 1, 0.37, 0.013 ) as $rate ) {
	$rs_reset( array( 'moksafopoi_points_per_currency' => $rate ) );
	$o = $rs_order();
	$rs_status( $o, 'processing' );
	$last = $rs_points( $o );
	$ok   = $last > 0;
	for ( $i = 0; $i < 7; $i++ ) {
		$rs_refund( $o, 0 === $i % 3 ? array( 'B' => 57, 'qty' => 0 ) : 157 );
		$now  = $rs_points( $o );
		$ok   = $ok && $now >= 0 && $now <= $last;
		$last = $now;
	}
	t_ok( 'rate ' . $rate . ': balance only goes down, never below zero', $ok, $last );
	$rs_status( $o, 'refunded' );
	t_eq( 'rate ' . $rate . ': nothing left after the last refund', 0, $rs_points( $o ) );
}
$rs_reset();

t_section( 'refund share: cancelled and made active again' );
$rs_run( 'named, cancelled, restored', $rs_order(), array( array( 'processing', 1000 ), array( $A, 400 ), array( 'cancelled', 0 ), array( 'processing', 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'mixed, cancelled, restored', $rs_order(), array( array( 'processing', 1000 ), array( $A, 400 ), array( 250, 200 ), array( 'cancelled', 0 ), array( 'processing', 200 ), array( 250, 0 ) ) );
$rs_run( 'amount, cancelled, restored', $rs_order(), array( array( 'processing', 1000 ), array( 550, 500 ), array( 'cancelled', 0 ), array( 'completed', 500 ), array( 'cancelled', 0 ) ) );

t_section( 'refund share: refunded before the points are paid' );
$done = array( 'moksafopoi_earn_on_status' => 'completed' );
$rs_reset( $done );
$rs_run( 'no refund', $rs_order(), array( array( 'processing', 0 ), array( 'completed', 1000 ) ) );
$rs_run( 'named first', $rs_order(), array( array( 'processing', 0 ), array( $A, 0 ), array( 'completed', 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'amount first', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( 'completed', 500 ), array( $B, 100 ), array( 150, 0 ) ) );
$rs_run( 'amount first, amount later', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( 'completed', 500 ), array( 275, 250 ), array( 'refunded', 0 ) ) );
$rs_run( 'mixed first', $rs_order(), array( array( 'processing', 0 ), array( $A, 0 ), array( 250, 0 ), array( 'completed', 200 ), array( 'refunded', 0 ) ) );
$rs_run( 'amount and named first', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( $B, 0 ), array( 'completed', 100 ), array( 150, 0 ) ) );
$rs_run( 'half first, more after', $rs_order(), array( array( 'processing', 0 ), array( array( 'A' => 300, 'B' => 200, 'qty' => 0 ), 0 ), array( 'completed', 500 ), array( array( 'A' => 300, 'qty' => 0 ), 200 ), array( 'refunded', 0 ) ) );
$rs_run( 'twice first, more after', $rs_order(), array( array( 'processing', 0 ), array( 275, 0 ), array( 275, 0 ), array( 'completed', 500 ), array( 'processing', 500 ), array( 'completed', 500 ), array( 275, 250 ), array( 275, 0 ) ) );
$rs_run( 'all first', $rs_order(), array( array( 'processing', 0 ), array( $A, 0 ), array( $B, 0 ), array( $SHIP, 0 ), array( 'completed', 0 ) ) );
$rs_run( 'shipping first', $rs_order(), array( array( 'processing', 0 ), array( $SHIP, 0 ), array( 'completed', 1000 ), array( $A, 400 ) ) );
$rs_run( 'amount first, cancelled, restored', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( 'completed', 500 ), array( 'cancelled', 0 ), array( 'completed', 500 ) ) );

t_section( 'refund share: points the order brings along' );
$rs_reset( $done + array( 'moksafopoi_earn_preset_meta_keys' => 'rs_points' ) );
$pre = array( 'meta' => array( 'rs_points' => '777' ) );
$rs_run( 'preset, no refund', $rs_order( $pre ), array( array( 'completed', 777 ), array( $A, 311 ), array( 'refunded', 0 ) ) );
$rs_run( 'preset, named first', $rs_order( $pre ), array( array( 'processing', 0 ), array( $A, 0 ), array( 'completed', 310 ), array( 'refunded', 0 ) ) );
$rs_run( 'preset, amount first', $rs_order( $pre ), array( array( 'processing', 0 ), array( 550, 0 ), array( 'completed', 388 ), array( 'refunded', 0 ) ) );
$rs_run( 'preset, shipping first', $rs_order( $pre ), array( array( 'processing', 0 ), array( $SHIP, 0 ), array( 'completed', 777 ) ) );
$rs_run( 'preset, all refunded first', $rs_order( $pre ), array( array( 'processing', 0 ), array( 1100, 0 ), array( 'completed', 0 ) ) );
update_option( 'moksafopoi_earn_max_per_order', 300 );
$rs_run( 'preset, capped', $rs_order( $pre ), array( array( 'processing', 0 ), array( $A, 0 ), array( 'completed', 300 ) ) );

t_section( 'refund share: orders from another system' );
$ext      = array( 'meta' => array( '_rs_origin' => 'pos', 'rs_points' => '777' ) );
$rs_rules = static function ( string $mode ) use ( $rs_reset ): void {
	$rs_reset(
		array(
			'moksafopoi_external_order_match'    => '_rs_origin=pos',
			'moksafopoi_external_order_clawback' => $mode,
			'moksafopoi_external_order_restore'  => 'no',
			'moksafopoi_earn_preset_meta_keys'   => 'rs_points',
		)
	);
};
$rs_rules( 'explicit' );
$rs_run( 'explicit: real refunds only', $rs_order( $ext ), array( array( 'completed', 777 ), array( $A, 311 ), array( 'refunded', 311 ) ) );
$rs_run( 'explicit: full refund', $rs_order( $ext ), array( array( 'completed', 777 ), array( 1100, 0 ) ) );
$rs_run( 'explicit: status only', $rs_order( $ext ), array( array( 'completed', 777 ), array( 'refunded', 777 ) ) );
$rs_run( 'explicit: cancelled', $rs_order( $ext ), array( array( 'completed', 777 ), array( 'cancelled', 0 ) ) );
$rs_rules( 'all' );
$rs_run( 'all: status counts', $rs_order( $ext ), array( array( 'completed', 777 ), array( $A, 311 ), array( 'refunded', 0 ) ) );
$rs_rules( 'none' );
$rs_run( 'none: nothing taken back', $rs_order( $ext ), array( array( 'completed', 777 ), array( $A, 777 ), array( 'refunded', 777 ) ) );
update_option( 'moksafopoi_earn_on_status', 'completed' );
$rs_run( 'none: refunded first, brought points stay', $rs_order( $ext ), array( array( 'processing', 0 ), array( $A, 0 ), array( 'completed', 777 ) ) );

t_section( 'refund share: discounts, fees, shipping and tax' );
$rs_reset();
$fee = array( 'fee' => -200 );
$rs_run( 'points discount, named', $rs_order( $fee ), array( array( 'processing', 800 ), array( $A, 320 ), array( 'refunded', 0 ) ) );
$rs_run( 'points discount, amount', $rs_order( $fee ), array( array( 'processing', 800 ), array( 450, 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'points discount, named then amount', $rs_order( $fee ), array( array( 'processing', 800 ), array( $A, 320 ), array( 150, 160 ), array( 150, 0 ) ) );
$rs_run( 'surcharge, amount', $rs_order( array( 'fee' => 100 ) ), array( array( 'processing', 1000 ), array( 600, 500 ), array( 'refunded', 0 ) ) );
$rs_run( 'surcharge refunded by name', $rs_order( array( 'fee' => 100 ) ), array( array( 'processing', 1000 ), array( array( 'fee' => 100 ), 1000 ), array( 'refunded', 0 ) ) );
$rs_reset( array( 'moksafopoi_earn_include_shipping' => 'yes' ) );
$rs_run( 'shipping earns, shipping refunded', $rs_order(), array( array( 'processing', 1100 ), array( $SHIP, 1000 ), array( $A, 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'shipping earns, amount', $rs_order(), array( array( 'processing', 1100 ), array( 550, 550 ), array( 'refunded', 0 ) ) );
update_option( 'moksafopoi_earn_on_status', 'completed' );
$rs_run( 'shipping earns, refunded first', $rs_order(), array( array( 'processing', 0 ), array( $SHIP, 0 ), array( 'completed', 1000 ), array( $A, 400 ), array( 'refunded', 0 ) ) );
$rs_run( 'shipping earns, amount first', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( 'completed', 550 ), array( 'refunded', 0 ) ) );

$rs_rate = WC_Tax::_insert_tax_rate(
	array(
		'tax_rate_country'  => '',
		'tax_rate_state'    => '',
		'tax_rate'          => '5.0000',
		'tax_rate_name'     => 'VAT',
		'tax_rate_priority' => 1,
		'tax_rate_compound' => 0,
		'tax_rate_shipping' => 1,
		'tax_rate_order'    => 1,
		'tax_rate_class'    => '',
	)
);
WC_Cache_Helper::invalidate_cache_group( 'taxes' );
$taxA = array( 'A' => 600, 'tax' => array( 'A' => array( $rs_rate => 30 ) ) );
$rs_reset( array( 'woocommerce_calc_taxes' => 'yes', 'moksafopoi_earn_include_tax' => 'yes' ) );
$tx = $rs_order( array( 'tax' => true ) );
t_eq( 'taxed order total', 1155.0, (float) $tx->get_total() );
$rs_run( 'tax earns, named with its tax', $tx, array( array( 'processing', 1055 ), array( $taxA, 425 ), array( 'refunded', 0 ) ) );
update_option( 'moksafopoi_earn_on_status', 'completed' );
$rs_run( 'tax earns, refunded first', $rs_order( array( 'tax' => true ) ), array( array( 'processing', 0 ), array( $taxA, 0 ), array( 'completed', 425 ), array( 'refunded', 0 ) ) );
$rs_reset( array( 'woocommerce_calc_taxes' => 'yes' ) );
$rs_run( 'tax does not earn, named with its tax', $rs_order( array( 'tax' => true ) ), array( array( 'processing', 1000 ), array( $taxA, 400 ), array( 'refunded', 0 ) ) );
WC_Tax::_delete_tax_rate( $rs_rate );

t_section( 'refund share: order total of zero' );
$rs_reset( array( 'moksafopoi_earn_preset_meta_keys' => 'rs_points' ) );
$free = array( 'fee' => -1100, 'meta' => array( 'rs_points' => '100' ) );
// Lines with a price and a total of 0: WooCommerce sets the whole order to Refunded on the first refund.
$rs_run( 'zero total, one priced line', $rs_order( $free ), array( array( 'processing', 100 ), array( array( 'A' => 0 ), 0 ) ) );
// Lines without a price: WooCommerce counts the items left, and so do the points.
$gift = array( 'free' => true, 'meta' => array( 'rs_points' => '100' ) );
$rs_run( 'zero total, lines by quantity', $rs_order( $gift ), array( array( 'processing', 100 ), array( array( 'A' => 0 ), 40 ), array( array( 'B' => 0 ), 0 ) ) );
$rs_run( 'zero total, status only', $rs_order( $free ), array( array( 'processing', 100 ), array( 'refunded', 0 ) ) );
$rs_run( 'zero total, one line then status', $rs_order( $gift ), array( array( 'processing', 100 ), array( array( 'A' => 0 ), 40 ), array( 'refunded', 0 ) ) );
update_option( 'moksafopoi_earn_on_status', 'completed' );
$rs_run( 'zero total, line first', $rs_order( $free ), array( array( 'processing', 0 ), array( array( 'A' => 0 ), 0 ), array( 'completed', 40 ), array( 'refunded', 0 ) ) );

t_section( 'refund share: fixed points per product' );
$rs_reset( $done );
update_post_meta( $rs_a->get_id(), ProductPoints::META_EARN_OVERRIDE, '600' );
$rs_run( 'fixed points, line refunded first', $rs_order(), array( array( 'processing', 0 ), array( $A, 0 ), array( 'completed', 400 ) ) );
$rs_run( 'fixed points, amount first', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( 'completed', 500 ), array( 'refunded', 0 ) ) );
$rs_run( 'fixed points, half the line by money first', $rs_order(), array( array( 'processing', 0 ), array( array( 'A' => 300, 'qty' => 0 ), 0 ), array( 'completed', 700 ) ) );
$rs_run( 'fixed points, amount then half the line first', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( array( 'A' => 150, 'qty' => 0 ), 0 ), array( 'completed', 350 ), array( 'refunded', 0 ) ) );
$rs_run( 'fixed points, half the line then amount first', $rs_order(), array( array( 'processing', 0 ), array( array( 'A' => 300, 'qty' => 0 ), 0 ), array( 400, 0 ), array( 'completed', 350 ), array( 'refunded', 0 ) ) );
delete_post_meta( $rs_a->get_id(), ProductPoints::META_EARN_OVERRIDE );
update_post_meta( $rs_a->get_id(), ProductPoints::META_NO_EARN, 'yes' );
$rs_run( 'one line earns nothing, amount then that line first', $rs_order(), array( array( 'processing', 0 ), array( 550, 0 ), array( array( 'A' => 300, 'qty' => 0 ), 0 ), array( 'completed', 200 ), array( 'refunded', 0 ) ) );
$rs_run( 'one line earns nothing, that line then amount first', $rs_order(), array( array( 'processing', 0 ), array( array( 'A' => 300, 'qty' => 0 ), 0 ), array( 400, 0 ), array( 'completed', 200 ), array( 'refunded', 0 ) ) );
delete_post_meta( $rs_a->get_id(), ProductPoints::META_NO_EARN );

t_section( 'refund share: orders settled by an earlier version' );
// Paid in full with only the share on record (an amount refunded before completion): a later refund
// counts what was refunded since, nothing is taken twice, and a full refund ends at zero.
$rs_old = static function () use ( $rs_order, $rs_status, $rs_refund ): WC_Order {
	$o = $rs_order();
	$rs_status( $o, 'processing' );
	$rs_refund( $o, 550 );
	Ledger::record_once( (int) $o->get_customer_id(), 1000, 'earn', 'spend_rule', (string) $o->get_id(), array( 'order_id' => $o->get_id() ) );
	$o = wc_get_order( $o->get_id() );
	$o->update_meta_data( SpendRules::META_REFUNDED_AT_EARN, '0.5' );
	$o->save();
	return $o;
};
$rs_run( 'earlier share on record', $rs_old(), array( array( 'completed', 1000 ), array( 275, 500 ), array( 'refunded', 0 ) ) );
// Already took back 600 for line A under the earlier reference.
$o = $rs_order();
Ledger::record_once( (int) $o->get_customer_id(), 1000, 'earn', 'spend_rule', (string) $o->get_id(), array( 'order_id' => $o->get_id() ) );
remove_action( 'woocommerce_order_refunded', array( \Moksafopoi\Modules\Refund\Module::class, 'on_refunded' ), 10 );
$rs_status( $o, 'processing' );
$rs_refund( $o, $A );
add_action( 'woocommerce_order_refunded', array( \Moksafopoi\Modules\Refund\Module::class, 'on_refunded' ), 10, 2 );
Ledger::record_once( (int) $o->get_customer_id(), -600, 'earn_clawback', 'earn_clawback', 'earn_clawback:' . $o->get_id() . ':600', array( 'order_id' => $o->get_id() ) );
$rs_run( 'earlier claw-back on record', $o, array( array( 'completed', 400 ), array( 250, 200 ), array( 'refunded', 0 ) ) );
// Took back more than the refund's share now comes to: a change of status alone gives nothing back,
// and an order that is cancelled and restored ends at its refund's share.
foreach ( array( 'completed' => 380, 'cancelled' => 0 ) as $rs_next => $rs_want ) {
	$o = $rs_order();
	Ledger::record_once( (int) $o->get_customer_id(), 1000, 'earn', 'spend_rule', (string) $o->get_id(), array( 'order_id' => $o->get_id() ) );
	remove_action( 'woocommerce_order_refunded', array( \Moksafopoi\Modules\Refund\Module::class, 'on_refunded' ), 10 );
	$rs_status( $o, 'processing' );
	$rs_refund( $o, $A );
	add_action( 'woocommerce_order_refunded', array( \Moksafopoi\Modules\Refund\Module::class, 'on_refunded' ), 10, 2 );
	Ledger::record_once( (int) $o->get_customer_id(), -620, 'earn_clawback', 'earn_clawback', 'earn_clawback:' . $o->get_id() . ':620', array( 'order_id' => $o->get_id() ) );
	$rs_run( 'earlier, larger claw-back on record', $o, array( array( $rs_next, $rs_want ), array( 'processing', 380 === $rs_want ? 380 : 400 ), array( 'refunded', 0 ) ) );
}

t_section( 'refund share: points spent on the order' );
// 200 off paid with 20000 points: total 900. Earning is switched off so only the spent points move.
$rs_reset( array( 'moksafopoi_points_per_currency' => 0 ) );
if ( false === has_action( 'woocommerce_order_refunded', array( CheckoutRedeem::class, 'on_refunded' ) ) ) {
	( new CheckoutRedeem() )->boot();
}
$rs_spent = static function ( array $meta = array() ) use ( $rs_order ): WC_Order {
	$o   = $rs_order( array( 'fee' => -200, 'meta' => $meta + array( '_moksafopoi_redeem_points' => '20000' ) ) );
	$uid = (int) $o->get_customer_id();
	Ledger::record_once( $uid, 20000, 'adjust', 'rs_seed', 'rs_seed_' . $o->get_id(), array() );
	Ledger::record_once( $uid, -20000, 'redeem', 'checkout_redeem', 'checkout:' . $o->get_id() . ':1', array( 'order_id' => $o->get_id() ) );
	return $o;
};
$rs_run( 'spent: named, then status', $rs_spent(), array( array( 'processing', 0 ), array( array( 'A' => 450 ), 10000 ), array( 'refunded', 20000 ) ) );
$rs_run( 'spent: named, then amount', $rs_spent(), array( array( 'processing', 0 ), array( array( 'A' => 450 ), 10000 ), array( 225, 15000 ), array( 225, 20000 ) ) );
$rs_run( 'spent: amount, then named', $rs_spent(), array( array( 'processing', 0 ), array( 450, 10000 ), array( array( 'B' => 225 ), 15000 ), array( 'refunded', 20000 ) ) );
$rs_run( 'spent: named twice', $rs_spent(), array( array( 'processing', 0 ), array( array( 'A' => 450 ), 10000 ), array( array( 'B' => 225 ), 15000 ) ) );
$rs_run( 'spent: shipping', $rs_spent(), array( array( 'processing', 0 ), array( array( 'ship' => 90 ), 2000 ), array( 'refunded', 20000 ) ) );
$rs_run( 'spent: full amount', $rs_spent(), array( array( 'processing', 0 ), array( 900, 20000 ) ) );
$rs_run( 'spent: before completion', $rs_spent(), array( array( 'processing', 0 ), array( 450, 10000 ), array( 'completed', 10000 ), array( 'refunded', 20000 ) ) );
$rs_run( 'spent: cancelled, restored, refunded', $rs_spent(), array( array( 'processing', 0 ), array( 450, 10000 ), array( 'cancelled', 20000 ), array( 'processing', 10000 ), array( 'refunded', 20000 ) ) );
update_option( 'moksafopoi_external_order_match', '_rs_origin=pos' );
update_option( 'moksafopoi_external_order_restore', 'no' );
$rs_run( 'spent: other system, restore off', $rs_spent( array( '_rs_origin' => 'pos' ) ), array( array( 'processing', 0 ), array( 450, 0 ), array( 'refunded', 0 ) ) );

foreach ( $rs_keep as $k => $v ) {
	if ( null === $v ) {
		delete_option( $k );
	} else {
		update_option( $k, $v );
	}
}
