<?php
// A member of an excluded role: no hint, no points. The excluded lists are read once per request, so this
// file only checks anything when it is the only suite of the run.
use Moksafopoi\Api;
use Moksafopoi\Modules\SpendRules\CartPoints;

if ( 1 === count( glob( '/tests/*.test.php' ) ) ) {
	update_option( 'moksafopoi_exclude_roles', 'customer' );
	$cx_user = t_user( 'cart_excluded' );
	wp_set_current_user( $cx_user );
	wc_load_cart();

	$cx_product = new \WC_Product_Simple();
	$cx_product->set_name( 'Excluded' );
	$cx_product->set_regular_price( '1000' );
	$cx_product->set_virtual( true );
	$cx_product->save();

	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $cx_product->get_id(), 1 );
	WC()->cart->calculate_totals();
	t_eq( 'the cart has goods to pay for', 1000.0, (float) WC()->cart->get_total( 'edit' ) );
	t_eq( 'excluded role: no hint', 0, CartPoints::estimate() );

	$cx_order = new \WC_Order();
	$cx_order->set_customer_id( $cx_user );
	WC()->checkout()->set_data_from_cart( $cx_order );
	$cx_order->set_status( 'processing' );
	$cx_order->save();
	t_eq( 'excluded role: no points on the paid order', 0, Api::get_points( $cx_user ) );

	wp_set_current_user( 0 );
	t_ok( 'a guest still sees what the purchase earns', CartPoints::estimate() > 0, CartPoints::estimate() );
	WC()->cart->empty_cart();
	delete_option( 'moksafopoi_exclude_roles' );
}
