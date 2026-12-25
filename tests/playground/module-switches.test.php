<?php
// The earning triggers and per-product points have a switch on the settings page, and showing it
// changes nothing until the shop saves; the redeem panel prints both of its states.
use Moksafopoi\Api;
use Moksafopoi\Modules\CheckoutRedeem\Module as CheckoutRedeem;
use Moksafopoi\Settings\SettingsScreen;

t_section( 'switches on the settings page' );
$ms_fields = array();
foreach ( SettingsScreen::groups() as $ms_g ) {
	foreach ( $ms_g['fields'] as $ms_f ) {
		if ( isset( $ms_f['id'] ) ) {
			$ms_fields[ $ms_f['id'] ][] = $ms_f + array( 'tab' => $ms_g['tab'] ?? '' );
		}
	}
}
foreach ( array( 'moksafopoi_earntriggers_enabled', 'moksafopoi_productpoints_enabled' ) as $id ) {
	t_eq( $id . ' shown once', 1, count( $ms_fields[ $id ] ?? array() ) );
	t_eq( $id . ' off unless switched on', 'no', $ms_fields[ $id ][0]['default'] ?? null );
	t_eq( $id . ' on the earn tab', 'earn', $ms_fields[ $id ][0]['tab'] ?? null );
	$was = get_option( $id, null );
	delete_option( $id );
	SettingsScreen::groups();
	t_eq( $id . ' not written by opening the page', null, get_option( $id, null ) );
	t_ok( $id . ' unset means off', ! ( new \Moksafopoi\ModuleRegistry() )->is_enabled( str_replace( array( 'moksafopoi_', '_enabled' ), '', $id ) ) );
	if ( null !== $was ) {
		update_option( $id, $was );
	}
}
t_ok( 'the review points default is spelled out next to the switch', false !== strpos( (string) ( $ms_fields['moksafopoi_earntriggers_enabled'][0]['desc'] ?? '' ), '20 points' ) );

t_section( 'redeem panel prints both states' );
$ms_user = t_user( 'ms' );
Api::adjust_detailed( $ms_user, 50000, 'seed', 'ms-seed-' . $ms_user );
wp_set_current_user( $ms_user );
if ( null === WC()->cart ) {
	wc_load_cart();
}
$ms_p = new WC_Product_Simple();
$ms_p->set_name( 'MS' );
$ms_p->set_regular_price( '1000' );
$ms_p->save();
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $ms_p->get_id(), 1 );
WC()->cart->calculate_totals();
$ms_panel = static function (): array {
	$html = CheckoutRedeem::shortcode();
	$out  = array();
	foreach ( array( 'applied', 'remove', 'form' ) as $part ) {
		preg_match_all( '/<(?:p|button)[^>]*moksafopoi-redeem-' . $part . '"[^>]*>/', $html, $m );
		$out[ $part ] = array( count( $m[0] ), count( array_filter( $m[0], static fn( $t ) => false !== strpos( $t, 'display:none' ) ) ) );
	}
	return $out;
};
t_eq( 'nothing used: form shown, remove hidden', array( 'applied' => array( 1, 1 ), 'remove' => array( 1, 1 ), 'form' => array( 2, 0 ) ), $ms_panel() );
$ms_key = ( new ReflectionClass( CheckoutRedeem::class ) )->getConstants();
$ms_set = null;
foreach ( $ms_key as $name => $value ) {
	if ( is_string( $value ) && false !== stripos( $name, 'SESSION' ) ) {
		$ms_set = $value;
	}
}
t_ok( 'session key found', null !== $ms_set, wp_json_encode( array_keys( $ms_key ) ) );
WC()->session->set( (string) $ms_set, 1000 );
WC()->cart->calculate_totals();
t_eq( 'points used: remove shown, form hidden', array( 'applied' => array( 1, 0 ), 'remove' => array( 1, 0 ), 'form' => array( 2, 2 ) ), $ms_panel() );
WC()->session->set( (string) $ms_set, 0 );
WC()->cart->empty_cart();
wp_set_current_user( 0 );
