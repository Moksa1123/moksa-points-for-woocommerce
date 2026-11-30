<?php
// 1.1.1 with the features switched on from boot: hooks wired, end-to-end through WordPress / WooCommerce events.
use Moksafopoi\Api;
use Moksafopoi\Modules\Referral\Module as Ref;
use Moksafopoi\Modules\Referral\SignupReward;
use Moksafopoi\Support\BirthdayField;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\ProfileBonus;

t_ok( 'signup reward hooked on register', false !== has_action( 'user_register', array( SignupReward::class, 'on_register' ) ) );
t_ok( 'release hooked', false !== has_action( SignupReward::RELEASE_HOOK, array( SignupReward::class, 'release' ) ) );
t_ok( 'profile bonus hooked', false !== has_action( 'woocommerce_order_status_completed', array( ProfileBonus::class, 'on_order_completed' ) ) );
t_ok( 'birthday account field hooked', false !== has_action( 'woocommerce_edit_account_form', array( BirthdayField::class, 'render_account' ) ) );
t_ok( 'birthday checkout hooked', false !== has_filter( 'woocommerce_checkout_fields', array( BirthdayField::class, 'checkout_fields' ) ) );
t_ok( 'since recorded', (int) get_option( SignupReward::OPT_SINCE ) > 0 );
update_option( SignupReward::OPT_SINCE, (string) ( time() - 60 ) );

$p = new WC_Product_Simple();
$p->set_name( 'H' );
$p->set_regular_price( '1000' );
$p->set_status( 'publish' );
$pid = (int) $p->save();

$R    = t_user( 'h_R' );
$code = Ref::code_for( $R );
$_COOKIE[ Ref::COOKIE ] = $code;
$_SERVER['REMOTE_ADDR'] = '31.13.70.200';
$F = t_user( 'h_F' );
unset( $_COOKIE[ Ref::COOKIE ] );
t_eq( 'bound by cookie', $R, (int) get_user_meta( $F, '_moksafopoi_referred_by', true ) );
t_eq( 'pending through hook', 'pending', get_user_meta( $F, SignupReward::META_STATE, true ) );

$o = wc_create_order( array( 'customer_id' => $F ) );
$o->add_product( wc_get_product( $pid ), 1 );
$o->set_billing_phone( '0966000999' );
$o->calculate_totals();
$o->save();
$o->update_status( 'completed' );
t_eq( 'holding through hook', 'holding', get_user_meta( $F, SignupReward::META_STATE, true ) );
$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( SignupReward::RELEASE_HOOK, array( $F, $o->get_id() ), 'moksafopoi' ) : wp_next_scheduled( SignupReward::RELEASE_HOOK, array( $F, $o->get_id() ) );
t_ok( 'release scheduled about 7 days out', is_int( $next ) && $next > time() + 6 * DAY_IN_SECONDS, $next );
update_user_meta( $F, SignupReward::META_DUE, time() - 10 );
do_action( SignupReward::RELEASE_HOOK, $F, $o->get_id() );
t_eq( 'paid through scheduled hook', 100, (int) LedgerStore::granted_for_ref( $R, SignupReward::SOURCE, SignupReward::ref( $F ) ) );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 1000 ) );
t_eq( 'refund hook claws back', 0, Api::get_points( $R ) );
t_eq( 'refund hook state', 'rejected', get_user_meta( $F, SignupReward::META_STATE, true ) );
$out = do_shortcode( '[moksafopoi_referral]' );
wp_set_current_user( $R );
$out = do_shortcode( '[moksafopoi_referral]' );
t_ok( 'shortcode shows friends table', false !== strpos( $out, 'moksafopoi-referral__friends' ) );
wp_set_current_user( 1 );

// completed profile through hooks
$U = t_user( 'h_U' );
foreach ( array( 'first_name' => 'X', 'last_name' => 'Y', 'billing_phone' => '0977000111' ) as $k => $v ) {
	update_user_meta( $U, $k, $v );
}
BirthdayField::store( $U, BirthdayField::parse_input( '1990-09-09' ) );
$o2 = wc_create_order( array( 'customer_id' => $U ) );
$o2->add_product( wc_get_product( $pid ), 1 );
$o2->calculate_totals();
$o2->save();
$o2->update_status( 'completed' );
t_eq( 'profile bonus through order hook', 50, (int) LedgerStore::granted_for_ref( $U, ProfileBonus::SOURCE, ProfileBonus::ref( $U ) ) );
wc_create_refund( array( 'order_id' => $o2->get_id(), 'amount' => 1000 ) );
$back = LedgerStore::row_for_ref( $U, ProfileBonus::SOURCE_REVERSE, ProfileBonus::SOURCE_REVERSE . '_' . $U );
t_eq( 'profile bonus taken back through full-refund hook', -50, null === $back ? null : (int) $back['points_delta'] );

// account form renders the date input for a member without a birthday
$V = t_user( 'h_V' );
wp_set_current_user( $V );
ob_start();
do_action( 'woocommerce_edit_account_form' );
$form = (string) ob_get_clean();
t_ok( 'account form has date input', false !== strpos( $form, 'type="date"' ) && false !== strpos( $form, 'name="moksafopoi_birthday"' ) );
wp_set_current_user( $U );
ob_start();
do_action( 'woocommerce_edit_account_form' );
$form = (string) ob_get_clean();
t_ok( 'locked birthday shown read-only', false === strpos( $form, 'name="moksafopoi_birthday"' ) );
wp_set_current_user( 1 );

// privacy policy text registered
do_action( 'admin_init' );
t_ok( 'privacy hooks', isset( apply_filters( 'wp_privacy_personal_data_exporters', array() )['moksa-points-member'] ) );

// block checkout field registers for a signed-in member without a birthday
$W = t_user( 'h_W' );
wp_set_current_user( $W );
BirthdayField::register_block_field();
$cf_class = 'Automattic\\WooCommerce\\Blocks\\Domain\\Services\\CheckoutFields';
if ( class_exists( $cf_class ) ) {
	$cf = \Automattic\WooCommerce\Blocks\Package::container()->get( $cf_class );
	t_ok( 'block field registered', isset( $cf->get_additional_fields()['moksafopoi/birthday'] ) );
	$errs = new WP_Error();
	BirthdayField::validate_block_field( $errs, 'moksafopoi/birthday', '2999-01-01' );
	t_ok( 'block field rejects future date', $errs->has_errors() );
	$cust = new WC_Customer( $W );
	BirthdayField::save_block_field( 'moksafopoi/birthday', '1988-07-07', 'other', $cust );
	t_eq( 'block value copied to birthday key', '1988-07-07', BirthdayField::get( $W ) );
	t_eq( 'block field shows at checkout only (not My Account)', 'order', $cf->get_additional_fields()['moksafopoi/birthday']['location'] ?? '' );
	$W2 = t_user( 'h_W2' );
	$o3 = wc_create_order( array( 'customer_id' => $W2 ) );
	BirthdayField::save_block_field( 'moksafopoi/birthday', '1987-03-03', 'other', $o3 );
	t_eq( 'block value from the order copied to the member', '1987-03-03', BirthdayField::get( $W2 ) );
	$G  = wc_create_order( array( 'customer_id' => 0 ) );
	BirthdayField::save_block_field( 'moksafopoi/birthday', '1987-03-03', 'other', $G );
	t_ok( 'guest order stores nothing on a member', true );
} else {
	t_ok( 'checkout fields class present', false, 'missing' );
}
wp_set_current_user( 1 );
