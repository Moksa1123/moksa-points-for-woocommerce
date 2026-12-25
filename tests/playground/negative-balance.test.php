<?php
// A refund after the points were spent leaves the balance below zero; everything that reads the
// balance has to cope with that. Also: gifts for registering and linking LINE are paid once, and count
// towards tiers.
use Moksafopoi\Api;
use Moksafopoi\Modules\EarnTriggers\Module as EarnTriggers;
use Moksafopoi\Modules\Ledger\Expiry;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\Tiers;

t_section( 'below zero after a refund' );
$nb_keep = array();
foreach ( array( 'moksafopoi_points_per_currency' => '1', 'moksafopoi_earn_on_status' => 'completed', 'moksafopoi_points_expire_months' => '1' ) as $k => $v ) {
	$nb_keep[ $k ] = get_option( $k, null );
	update_option( $k, $v );
}
$nb_u = t_user( 'nb' );
$nb_p = new WC_Product_Simple();
$nb_p->set_name( 'NB' );
$nb_p->set_regular_price( '1000' );
$nb_p->save();
$nb_order = static function () use ( $nb_u, $nb_p ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $nb_u ) );
	$o->add_product( $nb_p, 1 );
	$o->calculate_totals( false );
	$o->update_status( 'completed' );
	return wc_get_order( $o->get_id() );
};
$nb_base  = Api::get_points( $nb_u );
$nb_first = $nb_order();
$nb_paid  = Api::get_points( $nb_u ) - $nb_base;
t_eq( 'order pays', 1000, $nb_paid - LedgerStore::sum_for_order_source( $nb_u, $nb_first->get_id(), 'first_purchase' ) );
Api::adjust_detailed( $nb_u, -Api::get_points( $nb_u ), 'spent', 'nb-spent' );
t_eq( 'all spent', 0, Api::get_points( $nb_u ) );
$nb_first->update_status( 'refunded' );
t_eq( 'refund leaves the member below zero', -$nb_paid, Api::get_points( $nb_u ) );

wp_set_current_user( $nb_u );
if ( null === WC()->cart ) {
	wc_load_cart();
}
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $nb_p->get_id(), 1 );
WC()->cart->calculate_totals();
$nb_total = (float) WC()->cart->get_total( 'edit' );
$nb_panel = \Moksafopoi\Modules\CheckoutRedeem\Module::shortcode();
t_ok( 'redeem panel offers no points', ! preg_match( '/max="-?[1-9]/', $nb_panel ), $nb_panel );
WC()->session->set( 'moksafopoi_redeem_points', 500 );
WC()->cart->calculate_totals();
t_eq( 'points below zero take nothing off the cart', $nb_total, (float) WC()->cart->get_total( 'edit' ) );
WC()->session->set( 'moksafopoi_redeem_points', 0 );
WC()->cart->empty_cart();
$nb_html = do_shortcode( '[moksafopoi_balance]' );
t_ok( 'balance shortcode shows the amount owed', false !== strpos( wp_strip_all_tags( $nb_html ), '-' . number_format_i18n( $nb_paid ) ) || false !== strpos( wp_strip_all_tags( $nb_html ), '-' . $nb_paid ), $nb_html );
wp_set_current_user( 0 );

$nb_spend = Api::adjust_detailed( $nb_u, -1, 'spend', 'nb-more' );
t_eq( 'nothing more can be spent', -$nb_paid, Api::get_points( $nb_u ) );

Expiry::run();
t_eq( 'expiry leaves a balance below zero alone', -$nb_paid, Api::get_points( $nb_u ) );

Api::adjust_detailed( $nb_u, 300, 'earned', 'nb-300' );
t_eq( 'new points make up for it first', 300 - $nb_paid, Api::get_points( $nb_u ) );
Expiry::run();
t_eq( 'expiry still leaves it alone', 300 - $nb_paid, Api::get_points( $nb_u ) );
Api::adjust_detailed( $nb_u, $nb_paid, 'earned', 'nb-rest' );
t_eq( 'back above zero', 300, Api::get_points( $nb_u ) );
Expiry::run();
t_eq( 'what is left has not expired', 300, Api::get_points( $nb_u ) );
foreach ( $nb_keep as $k => $v ) {
	null === $v ? delete_option( $k ) : update_option( $k, $v );
}

t_section( 'gifts are paid once and count towards tiers' );
$nb_signup = get_option( 'moksafopoi_signup_bonus', null );
$nb_link   = get_option( 'moksafopoi_line_link_bonus', null );
update_option( 'moksafopoi_signup_bonus', '2500' );
update_option( 'moksafopoi_line_link_bonus', '2500' );
update_option( Tiers::OPTION, wp_json_encode( array( array( 'key' => 'g1', 'label' => 'G1', 'threshold' => 0, 'reward' => 0 ), array( 'key' => 'g2', 'label' => 'G2', 'threshold' => 5000, 'reward' => 100 ) ) ) );
$nb_id = 'U' . str_repeat( 'a', 32 );
$nb_n  = t_user( 'nbline' );
t_eq( 'registration gift', 2500, Api::get_points( $nb_n ) );
do_action( 'mofoline_user_linked', $nb_n, $nb_id );
t_eq( 'linking LINE adds its own gift and reaches the tier bonus', 5100, Api::get_points( $nb_n ) );
t_eq( 'both gifts and the tier bonus count towards the tier', 5100, Tiers::basis( $nb_n ) );
do_action( 'mofoline_user_linked', $nb_n, $nb_id );
do_action( 'mofoline_user_linked', $nb_n, 'U' . str_repeat( 'b', 32 ) );
EarnTriggers::on_signup( $nb_n );
t_eq( 'again, or with another LINE account: nothing more', 5100, Api::get_points( $nb_n ) );
$nb_old = t_user( 'nbold' );
$nb_was = Api::get_points( $nb_old );
Ledger::mark_once( $nb_old, 'line_link', 'line_link:' . $nb_old );
do_action( 'mofoline_user_linked', $nb_old, $nb_id );
t_eq( 'already given elsewhere: nothing', $nb_was, Api::get_points( $nb_old ) );
delete_option( Tiers::OPTION );
null === $nb_signup ? delete_option( 'moksafopoi_signup_bonus' ) : update_option( 'moksafopoi_signup_bonus', $nb_signup );
null === $nb_link ? delete_option( 'moksafopoi_line_link_bonus' ) : update_option( 'moksafopoi_line_link_bonus', $nb_link );
