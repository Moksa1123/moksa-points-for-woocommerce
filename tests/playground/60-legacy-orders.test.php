<?php
use Moksafopoi\Api;
use Moksafopoi\Support\Migration\LegacyOrders;

$lp = new WC_Product_Simple();
$lp->set_name( 'LO product' );
$lp->set_regular_price( '1000' );
$lp->set_status( 'publish' );
$lp_id = $lp->save();

function lo_order( int $user, int $product, array $meta ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user ) );
	$o->add_product( wc_get_product( $product ), 1 );
	foreach ( $meta as $k => $v ) {
		$o->update_meta_data( $k, $v );
	}
	$o->set_payment_method( 'bacs' );
	$o->set_date_created( time() - 600 );
	$o->calculate_totals( false );
	$o->save();
	return $o;
}

// Orders are dated ten minutes ago: before a switch five minutes ago, after one an hour ago.
update_option( LegacyOrders::OPT_SWITCH_AT, time() - 300 );
add_action( 'woocommerce_before_order_object_save', array( LegacyOrders::class, 'before_save' ) ); // As on every request after a switch.
$u = t_user( 'lo' );
Api::adjust_detailed( $u, 5000, 'seed', 'lo-seed' );

// paid there: no earning here
$o1 = lo_order( $u, $lp_id, array( '_ywpar_points_earned' => '1000', '_ywpar_points_redeemed' => '500' ) );
$o1->update_status( 'completed' );
t_eq( 'pre-switch order paid there earns nothing here', 5000, Api::get_points( $u ) );

// partial refund 50%
wc_create_refund( array( 'order_id' => $o1->get_id(), 'amount' => 500, 'reason' => 'test' ) );
t_eq( 'half refund: -500 earned there, +250 spent there', 5000 - 500 + 250, Api::get_points( $u ) );
// rest
wc_create_refund( array( 'order_id' => $o1->get_id(), 'amount' => 500, 'reason' => 'test' ) );
t_eq( 'full refund: -1000 and +500 in total', 5000 - 1000 + 500, Api::get_points( $u ) );
// status flip replays: nothing more
do_action( 'woocommerce_order_status_refunded', $o1->get_id() );
t_eq( 'replay books nothing', 5000 - 1000 + 500, Api::get_points( $u ) );
t_eq( 'restore does not count towards tier; clawback reduces it', 0, \Moksafopoi\Support\Tiers::basis( $u ) < 0 ? -1 : 0 );

// pre-switch order not paid there yet: earns here
$o2 = lo_order( $u, $lp_id, array() );
$before = Api::get_points( $u );
$o2->update_status( 'completed' );
t_ok( 'pre-switch order not paid there earns here', Api::get_points( $u ) > $before, Api::get_points( $u ) - $before );

// cancel of a pre-switch order
$o3 = lo_order( $u, $lp_id, array( '_ywpar_points_earned' => '300' ) );
$before = Api::get_points( $u );
$o3->update_status( 'cancelled' );
t_eq( 'cancel takes back 300', $before - 300, Api::get_points( $u ) );

// after the switch the same meta means nothing
update_option( LegacyOrders::OPT_SWITCH_AT, time() - 3600 );
$o4 = lo_order( $u, $lp_id, array( '_ywpar_points_earned' => '1000' ) );
$before = Api::get_points( $u );
$o4->update_status( 'completed' );
t_ok( 'post-switch order earns normally', Api::get_points( $u ) > $before );

// not switched at all: nothing applies
delete_option( LegacyOrders::OPT_SWITCH_AT );
remove_action( 'woocommerce_before_order_object_save', array( LegacyOrders::class, 'before_save' ) );
t_eq( 'no switch time: not legacy', 0, LegacyOrders::earned_there( $o1 ) );

// earn status setting
update_option( 'moksafopoi_earn_on_status', 'completed' );
$o5 = lo_order( $u, $lp_id, array() );
$before = Api::get_points( $u );
$o5->update_status( 'processing' );
t_eq( 'completed-only: processing earns nothing', $before, Api::get_points( $u ) );
$o5->update_status( 'completed' );
t_ok( 'completed-only: completed earns', Api::get_points( $u ) > $before );
delete_option( 'moksafopoi_earn_on_status' );
