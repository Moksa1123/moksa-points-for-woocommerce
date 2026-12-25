<?php
// Orders from before the switch: who pays their points, and what a refund after the switch moves.
use Moksafopoi\Api;
use Moksafopoi\Support\Migration\ImportScreen;
use Moksafopoi\Support\Migration\LegacyOrders;

$ls_opts = array( LegacyOrders::OPT_SWITCH_AT, LegacyOrders::OPT_REVIEW, LegacyOrders::OPT_EARNED_KEYS, LegacyOrders::OPT_REDEEMED_KEYS, 'moksafopoi_earn_on_status', 'moksafopoi_points_per_currency', 'moksafopoi_first_order_bonus', 'moksafopoi_signup_bonus' );
$ls_keep = array();
foreach ( $ls_opts as $k ) {
	$ls_keep[ $k ] = get_option( $k, null );
	delete_option( $k );
}
$ls_switch = time() - 1000;
$ls_hooked = false !== has_action( 'woocommerce_before_order_object_save', array( LegacyOrders::class, 'before_save' ) );
t_ok( 'never imported: nothing runs when an order is saved', ! $ls_hooked );

$lsp = new WC_Product_Simple();
$lsp->set_name( 'LS product' );
$lsp->set_regular_price( '900' );
$lsp->save();
add_filter(
	'wc_order_statuses',
	static function ( array $s ): array {
		$s['wc-shipped'] = 'Shipped';
		return $s;
	}
);
register_post_status( 'wc-shipped', array( 'public' => false ) );

/** An order of 1800 as the previous plugin left it: created (and refunded) before the switch. */
$ls_order = static function ( string $status, array $meta = array(), ?int $completed = null, array $refunds = array() ) use ( $lsp, $ls_switch ): WC_Order {
	delete_option( LegacyOrders::OPT_SWITCH_AT );
	remove_action( 'woocommerce_before_order_object_save', array( LegacyOrders::class, 'before_save' ) );
	update_option( 'moksafopoi_points_per_currency', 0 );
	$o = wc_create_order( array( 'customer_id' => t_user( 'ls' ) ) );
	$o->add_product( $lsp, 2 );
	$o->calculate_totals( false );
	$o->set_date_created( $ls_switch - 5000 );
	$o->save();
	$o->set_status( $status );
	$o->set_date_completed( $completed );
	foreach ( $meta as $k => $v ) {
		$o->update_meta_data( $k, $v );
	}
	$o->save();
	foreach ( $refunds as $r ) {
		$lines = array();
		if ( ! empty( $r['named'] ) ) {
			foreach ( $o->get_items() as $id => $it ) {
				$lines[ $id ] = array( 'qty' => 0, 'refund_total' => $r['amount'] );
			}
		}
		$ref = wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => $r['amount'], 'line_items' => $lines ) );
		$ref->set_date_created( $ls_switch - 3000 );
		$ref->save();
	}
	// The switch.
	update_option( 'moksafopoi_points_per_currency', 1 );
	update_option( LegacyOrders::OPT_SWITCH_AT, $ls_switch );
	add_action( 'woocommerce_before_order_object_save', array( LegacyOrders::class, 'before_save' ) );
	Api::adjust_detailed( (int) $o->get_customer_id(), 10000, 'seed', 'ls-seed-' . $o->get_id() );
	return wc_get_order( $o->get_id() );
};
$ls_diff   = static function ( WC_Order $o ): int {
	return Api::get_points( (int) $o->get_customer_id() ) - 10000;
};
$ls_status = static function ( WC_Order $o, string $status ): void {
	$o = wc_get_order( $o->get_id() );
	$o->set_status( $status );
	$o->save();
};
$ls_refund = static function ( WC_Order $o, float $amount ): void {
	$r = wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => $amount ) );
	if ( is_wp_error( $r ) ) {
		t_ok( 'refund', false, $r->get_error_message() );
	}
};
$ls_notes  = static function ( WC_Order $o ): int {
	return count( array_filter( wc_get_order_notes( array( 'order_id' => $o->get_id() ) ), static fn( $n ) => false !== strpos( $n->content, 'before the switch' ) ) );
};

t_section( 'before the switch: completed again afterwards' );
$old = $ls_switch - 4000;
foreach ( array(
	array( 'paid there', 'processing', array( '_ywpar_points_earned' => '1800' ), null, 0 ),
	array( 'dealt with there, 0 points', 'processing', array( '_ywpar_points_earned' => '0' ), null, 0 ),
	array( 'taken back there, active again', 'cancelled', array( '_ywpar_points_earned' => '' ), null, 1800 ),
	array( 'taken back there, was completed', 'cancelled', array( '_ywpar_points_earned' => '' ), $old, 1800 ),
	array( 'no record, completed long ago', 'completed', array(), $old, 0 ),
	array( 'no record, completed long ago, processing at the switch', 'processing', array(), $old, 0 ),
	array( 'no record, processing', 'processing', array(), null, 1800 ),
	array( 'no record, on hold', 'on-hold', array(), null, 1800 ),
	array( 'no record, shop status', 'shipped', array(), null, 1800 ),
	array( 'no record, failed', 'failed', array(), null, 1800 ),
	array( 'no record, cancelled', 'cancelled', array(), null, 1800 ),
) as list( $name, $status, $meta, $date, $expect ) ) {
	update_option( 'moksafopoi_earn_on_status', 'completed' );
	$o = $ls_order( $status, $meta, $date );
	$ls_status( $o, 'on-hold' === $status ? 'pending' : 'on-hold' ); // Saved a few times before it completes.
	wc_get_order( $o->get_id() )->save();
	$state = wc_get_order( $o->get_id() )->get_meta( LegacyOrders::META_STATE );
	$ls_status( $o, 'completed' );
	t_eq( $name . ': points', $expect, $ls_diff( $o ) );
	$ls_status( $o, 'processing' );
	$ls_status( $o, 'completed' );
	t_eq( $name . ': completed twice', $expect, $ls_diff( $o ) );
	t_ok( $name . ': the answer never changes', '' !== $state && $state === wc_get_order( $o->get_id() )->get_meta( LegacyOrders::META_STATE ), $state );
	t_eq( $name . ': no note', 0, $ls_notes( $o ) );
}
t_eq( 'nothing listed', array(), LegacyOrders::review() );

t_section( 'before the switch: not clear' );
$o = $ls_order( 'completed' );
wc_get_order( $o->get_id() )->save();
t_eq( 'saving alone writes no note', 0, $ls_notes( $o ) );
t_eq( 'saving alone lists nothing', array(), LegacyOrders::review() );
$ls_status( $o, 'processing' );
$ls_status( $o, 'completed' );
$ls_status( $o, 'processing' );
$ls_status( $o, 'completed' );
t_eq( 'no points', 0, $ls_diff( $o ) );
t_eq( 'one note', 1, $ls_notes( $o ) );
t_eq( 'listed once, with the reason', array( $o->get_id() => 'no_date' ), LegacyOrders::review() );
ob_start();
$ls_render = new ReflectionMethod( ImportScreen::class, 'render_review' );
$ls_render->setAccessible( true );
$ls_render->invoke( null );
$html = (string) ob_get_clean();
t_ok( 'the import page lists it', false !== strpos( $html, '#' . $o->get_order_number() ) && false !== strpos( $html, 'without a completion date' ), $html );
delete_option( LegacyOrders::OPT_REVIEW );
ob_start();
$ls_render->invoke( null );
t_eq( 'no such orders: no list', '', (string) ob_get_clean() );

t_section( 'before the switch: refunds on both sides' );
$paid  = array( '_ywpar_points_earned' => '1800' );
$named = static fn( float $a ): array => array( 'amount' => $a, 'named' => true );
$plain = static fn( float $a ): array => array( 'amount' => $a );

$o = $ls_order( 'completed', $paid, $old );
$ls_refund( $o, 900 );
t_eq( 'nothing refunded there: half now', -900, $ls_diff( $o ) );
$ls_refund( $o, 900 );
t_eq( 'then the rest', -1800, $ls_diff( $o ) );

$o = $ls_order( 'completed', $paid + array( '_ywpar_total_points_refunded' => '900' ), $old, array( $named( 900 ) ) );
$ls_refund( $o, 300 );
t_eq( 'half taken there, part now', -300, $ls_diff( $o ) );
$ls_status( $o, 'refunded' );
t_eq( 'half taken there, all refunded now', -900, $ls_diff( $o ) );
$ls_status( $o, 'cancelled' );
t_eq( 'and cancelled: nothing more', -900, $ls_diff( $o ) );

$o = $ls_order( 'completed', $paid + array( '_ywpar_total_points_refunded' => '300' ), $old, array( $named( 600 ), $named( 300 ) ) );
$ls_status( $o, 'refunded' );
t_eq( 'two refunds there (only the last is on record)', -900, $ls_diff( $o ) );

$o = $ls_order( 'completed', $paid + array( '_ywpar_total_points_refunded' => '900' ), $old, array( $named( 900 ) ) );
$ls_status( $o, 'cancelled' );
t_eq( 'half taken there, cancelled now', -900, $ls_diff( $o ) );

$o = $ls_order( 'completed', $paid + array( '_ywpar_total_points_refunded' => '1800' ), $old, array( $plain( 180 ) ) );
$ls_status( $o, 'refunded' );
t_eq( 'a small refund without lines took everything there', 0, $ls_diff( $o ) );
$o = $ls_order( 'completed', $paid + array( '_ywpar_total_points_refunded' => '900' ), $old, array( $named( 900 ), $plain( 180 ) ) );
$ls_status( $o, 'refunded' );
t_eq( 'lines, then a small refund without lines there', 0, $ls_diff( $o ) );

$o = $ls_order( 'completed', $paid + array( '_ywpar_total_points_refunded' => '2' ), $old, array( $named( 900 ) ) );
$ls_status( $o, 'refunded' );
t_eq( 'what a short balance spared there is not taken later', -900, $ls_diff( $o ) );

t_section( 'before the switch: points spent there' );
$spent = array( '_ywpar_points_earned' => '0', '_ywpar_redemped_points' => '600' );
$o     = $ls_order( 'completed', $spent, $old );
$ls_refund( $o, 900 );
t_eq( 'half now: half given back', 300, $ls_diff( $o ) );
$ls_status( $o, 'refunded' );
t_eq( 'all now: all given back', 600, $ls_diff( $o ) );
$o = $ls_order( 'completed', $spent + array( '_ywpar_redemped_points_reassigned' => '600' ), $old, array( $named( 900 ) ) );
$ls_status( $o, 'refunded' );
t_eq( 'given back there already: nothing more', 0, $ls_diff( $o ) );
$o = $ls_order( 'completed', $spent + array( '_ywpar_redemped_points_reassigned' => '' ), $old );
$ls_status( $o, 'cancelled' );
t_eq( 'spent again there: given back on cancel', 600, $ls_diff( $o ) );
update_option( LegacyOrders::OPT_REDEEMED_KEYS, '_ywpar_points_redeemed' );
$o = $ls_order( 'completed', $spent, $old );
$ls_status( $o, 'refunded' );
t_eq( 'a shop that saved its own list keeps it', 0, $ls_diff( $o ) );
delete_option( LegacyOrders::OPT_REDEEMED_KEYS );

t_section( 'before the switch: paid here, refunded on both sides' );
update_option( 'moksafopoi_earn_on_status', 'completed' );
$o = $ls_order( 'processing', array(), null, array( $named( 900 ) ) );
$ls_status( $o, 'completed' );
t_eq( 'half refunded there, completed here', 900, $ls_diff( $o ) );
$ls_status( $o, 'refunded' );
t_eq( 'then refunded', 0, $ls_diff( $o ) );

t_section( 'before the switch: import undone and run again' );
$o = $ls_order( 'processing' );
$o->save();
t_eq( 'first answer', 'open', LegacyOrders::state( wc_get_order( $o->get_id() ) ) );
delete_option( LegacyOrders::OPT_SWITCH_AT );
$o = wc_get_order( $o->get_id() );
$o->update_meta_data( '_ywpar_points_earned', '0' );
$o->save();
t_eq( 'not switched: no answer', '', LegacyOrders::state( $o ) );
update_option( LegacyOrders::OPT_SWITCH_AT, $ls_switch + 10 );
wc_get_order( $o->get_id() )->save();
t_eq( 'decided anew', 'done', LegacyOrders::state( wc_get_order( $o->get_id() ) ) );

remove_action( 'woocommerce_before_order_object_save', array( LegacyOrders::class, 'before_save' ) );
foreach ( $ls_keep as $k => $v ) {
	delete_option( $k );
	if ( null !== $v ) {
		update_option( $k, $v );
	}
}
