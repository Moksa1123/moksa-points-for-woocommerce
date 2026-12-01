<?php
use Moksafopoi\Support\Migration\YithSettingsMap;
use Moksafopoi\Support\SettingsAudit;

// Option shapes as the previous plugin stores them (per-currency pairs, {list:{…}} rules, yes/no flags).
$ys_opts = array(
	'ywpar_earn_points_conversion_rate'                => array( 'TWD' => array( 'money' => '10', 'points' => '3' ) ),
	'ywpar_enable_points_upon_sales'                   => 'yes',
	'ywpar_points_round_type'                          => 'down',
	'ywpar_order_status_to_earn_points'                => array( 'woocommerce_order_status_completed' ),
	'ywpar_exclude_product_on_sale'                    => 'no',
	'ywpar_earn_prices_tax'                            => 'incl',
	'ywpar_conversion_rate_method'                     => 'fixed',
	'ywpar_rewards_conversion_rate'                    => array( 'TWD' => array( 'points' => '40', 'money' => '1' ) ),
	'ywpar_max_percentual_discount'                    => '30',
	'ywpar_minimum_amount_to_redeem'                   => '800',
	'ywpar_enable_expiration_point'                    => 'yes',
	'ywpar_days_before_expiration'                     => array( 'number' => '180', 'time' => 'days' ),
	'ywpar_send_email_before_expiration_date'          => 'yes',
	'ywpar_send_email_days_before'                     => '7',
	'ywpar_points_on_registration'                     => '300',
	'ywpar_enable_points_on_registration_exp'          => 'yes',
	'ywpar_points_on_birthday'                         => '500',
	'ywpar_enable_points_on_birthday_exp'              => 'yes',
	'ywpar_points_on_completed_profile'                => '200',
	'ywpar_enable_points_on_completed_profile_exp'     => 'yes',
	'ywpar_points_referral_purchase'                   => '400',
	'ywpar_enable_points_on_referral_purchase_exp'     => 'yes',
	'ywpar_points_referral_registration'               => '150',
	'ywpar_enable_points_on_referral_registration_exp' => 'no',
	'ywpar_review_exp'                                 => array( 'list' => array( '1' => array( 'number' => '1', 'points' => '25', 'repeat' => '1' ) ) ),
	'ywpar_enable_review_exp'                          => 'yes',
	'ywpar_points_label_plural'                        => 'Coins',
);
$ys_get = static function ( string $name, $fallback = null ) use ( $ys_opts ) {
	return array_key_exists( $name, $ys_opts ) ? $ys_opts[ $name ] : $fallback;
};
$ys_by  = static function ( array $rows ): array {
	$out = array();
	foreach ( $rows as $row ) {
		$out[ '' === $row['key'] ? $row['label'] : $row['key'] ] = $row;
	}
	return $out;
};

$rows = $ys_by( YithSettingsMap::rows( $ys_get, 'TWD' ) );
t_eq( 'ys earn rate', 0.3, $rows['moksafopoi_points_per_currency']['value'] ?? null );
t_eq( 'ys rounding', 'floor', $rows['moksafopoi_earn_rounding']['value'] ?? null );
t_eq( 'ys completed only', 'completed', $rows['moksafopoi_earn_on_status']['value'] ?? null );
t_eq( 'ys sale', 'no', $rows['moksafopoi_earn_exclude_sale']['value'] ?? null );
t_eq( 'ys tax', 'yes', $rows['moksafopoi_earn_include_tax']['value'] ?? null );
t_eq( 'ys redeem rate', 40, $rows['moksafopoi_redeem_rate']['value'] ?? null );
t_eq( 'ys max %', 30, $rows['moksafopoi_redeem_max_percent']['value'] ?? null );
t_eq( 'ys expiry months', 6, $rows['moksafopoi_points_expire_months']['value'] ?? null );
t_eq( 'ys reminder', 7, $rows['moksafopoi_expiry_reminder_days']['value'] ?? null );
t_eq( 'ys signup', 300, $rows['moksafopoi_signup_bonus']['value'] ?? null );
t_eq( 'ys birthday', 500, $rows['moksafopoi_birthday_bonus']['value'] ?? null );
t_eq( 'ys review', 25, $rows['moksafopoi_review_bonus']['value'] ?? null );
t_eq( 'ys label', 'Coins', $rows['moksafopoi_label']['value'] ?? null );
t_eq( 'ys referral purchase', 400, $rows['moksafopoi_referral_reward']['value'] ?? null );
t_ok( 'ys profile row present', isset( $rows['moksafopoi_profile_bonus'] ), array_keys( $rows ) );
t_ok( 'ys referral signup row present', isset( $rows['moksafopoi_referral_signup_reward'] ), array_keys( $rows ) );
if ( isset( $rows['moksafopoi_referral_signup_reward'] ) ) {
	t_eq( 'ys referral signup off -> 0', 0, $rows['moksafopoi_referral_signup_reward']['value'] );
}
t_eq( 'ys min order', 800.0, $rows['moksafopoi_redeem_min_order']['value'] ?? null );

// Minimum order for redemption, on a real cart.
$mo_user = t_user( 'minorder' );
wp_set_current_user( $mo_user );
if ( function_exists( 'wc_load_cart' ) ) {
	wc_load_cart();
}
$mo_product = new WC_Product_Simple();
$mo_product->set_name( 'min order item' );
$mo_product->set_regular_price( '600' );
$mo_product->set_status( 'publish' );
$mo_product->save();
update_option( 'moksafopoi_redeem_max_percent', 100 );
update_option( 'moksafopoi_redeem_max_fixed', 0 );
delete_option( 'moksafopoi_redeem_only_cats' );
if ( WC()->cart ) {
	WC()->cart->empty_cart();
	WC()->cart->add_to_cart( $mo_product->get_id(), 1 );
	WC()->cart->calculate_totals();
	update_option( 'moksafopoi_redeem_min_order', 0 );
	t_ok( 'mo no minimum: redeemable', \Moksafopoi\Modules\CheckoutRedeem\Module::max_discount() > 0 );
	update_option( 'moksafopoi_redeem_min_order', 900 );
	t_ok( 'mo 600 < 900: below', \Moksafopoi\Modules\CheckoutRedeem\Module::below_min_order() );
	t_eq( 'mo 600 < 900: nothing redeemable', 0.0, \Moksafopoi\Modules\CheckoutRedeem\Module::max_discount() );
	WC()->cart->add_to_cart( $mo_product->get_id(), 1 );
	WC()->cart->calculate_totals();
	t_ok( 'mo 1200 >= 900: not below', ! \Moksafopoi\Modules\CheckoutRedeem\Module::below_min_order() );
	t_ok( 'mo 1200 >= 900: redeemable', \Moksafopoi\Modules\CheckoutRedeem\Module::max_discount() > 0 );
	$mo_data = \Moksafopoi\Modules\CheckoutRedeem\StoreApi::cart_data();
	t_eq( 'mo store api min_order', 900.0, $mo_data['min_order'] ?? null );
	t_eq( 'mo store api below flag', false, $mo_data['below_min_order'] ?? null );
	update_option( 'moksafopoi_redeem_min_order', 1200 );
	t_ok( 'mo exactly at the minimum: allowed', ! \Moksafopoi\Modules\CheckoutRedeem\Module::below_min_order() );
	update_option( 'moksafopoi_redeem_min_order', 1201 );
	t_ok( 'mo 1 under the minimum: blocked', \Moksafopoi\Modules\CheckoutRedeem\Module::below_min_order() );
	t_eq( 'mo 1 under: nothing redeemable', 0.0, \Moksafopoi\Modules\CheckoutRedeem\Module::max_discount() );
	update_option( 'moksafopoi_redeem_min_order', 0 );
	t_ok( 'mo 0 means no minimum', ! \Moksafopoi\Modules\CheckoutRedeem\Module::below_min_order() );
	WC()->cart->empty_cart();
} else {
	t_ok( 'mo cart available', false );
}
delete_option( 'moksafopoi_redeem_min_order' );
$mo_product->delete( true );
wp_set_current_user( 0 );

// Shape variations.
t_eq( 'ys pair other currency only: not used', null, YithSettingsMap::pair( array( 'USD' => array( 'points' => '50', 'money' => '1' ) ), 'TWD', 'points', 'money' ) );
t_eq( 'ys pair zero money', null, YithSettingsMap::pair( array( 'TWD' => array( 'points' => '5', 'money' => '0' ) ), 'TWD', 'points', 'money' ) );
t_eq( 'ys days months', 180, YithSettingsMap::days( array( 'number' => '6', 'time' => 'months' ) ) );
t_eq( 'ys days years', 730, YithSettingsMap::days( array( 'number' => '2', 'time' => 'years' ) ) );
t_eq( 'ys days junk', 0, YithSettingsMap::days( array( false ) ) );

$ys_opts2                                  = $ys_opts;
$ys_opts2['ywpar_conversion_rate_method']  = 'percentage';
$ys_opts2['ywpar_order_status_to_earn_points'] = array( 'woocommerce_order_status_processing', 'woocommerce_order_status_completed' );
$ys_opts2['ywpar_enable_expiration_point'] = 'no';
$ys_opts2['ywpar_earn_points_conversion_rate'] = array( 'TWD' => array( 'money' => '1', 'points' => '-5' ) );
$ys_opts2['ywpar_review_exp']              = array( 'list' => array( '1' => array( 'number' => '3', 'points' => '10' ) ) );
$rows2 = $ys_by(
	YithSettingsMap::rows(
		static function ( string $name, $fallback = null ) use ( $ys_opts2 ) {
			return array_key_exists( $name, $ys_opts2 ) ? $ys_opts2[ $name ] : $fallback;
		},
		'TWD'
	)
);
t_eq( 'ys percentage method not copied', null, $rows2['moksafopoi_redeem_rate']['value'] );
t_eq( 'ys processing', 'processing', $rows2['moksafopoi_earn_on_status']['value'] );
t_eq( 'ys expiry off -> 0', 0, $rows2['moksafopoi_points_expire_months']['value'] );
t_eq( 'ys review count rule not copied', null, $rows2['moksafopoi_review_bonus']['value'] );
$rows3 = $ys_by(
	YithSettingsMap::rows(
		static function ( string $name, $fallback = null ) {
			return 'ywpar_points_label_plural' === $name ? 'Coins' : $fallback;
		},
		'TWD'
	)
);
t_eq( 'ys missing source birthday: not offered', null, $rows3['moksafopoi_birthday_bonus']['value'] );
t_eq( 'ys missing source review: not offered', null, $rows3['moksafopoi_review_bonus']['value'] );
t_eq( 'ys missing source expiry: not offered', null, $rows3['moksafopoi_points_expire_months']['value'] );
t_eq( 'ys missing source rate: not offered', null, $rows3['moksafopoi_points_per_currency']['value'] );
t_eq( 'ys out-of-range value not offered', null, $rows2['moksafopoi_points_per_currency']['value'] );
t_ok( 'ys out-of-range value explained', '' !== $rows2['moksafopoi_points_per_currency']['note'] );

// Apply / restore against real options.
foreach ( $ys_opts as $k => $v ) {
	update_option( $k, $v );
}
update_option( 'moksafopoi_redeem_rate', 100 );
update_option( 'moksafopoi_label', 'Points' );
update_option( 'moksafopoi_points_expire_months', 0 );
delete_option( YithSettingsMap::BACKUP_OPTION );
$ys_had_after_order = get_option( 'moksafopoi_profile_after_order', null );
delete_option( 'moksafopoi_profile_after_order' );

$res = YithSettingsMap::apply( array( 'moksafopoi_redeem_rate', 'moksafopoi_label', 'moksafopoi_points_expire_months', 'moksafopoi_not_a_setting' ) );
t_ok( 'ys apply ok', $res['ok'], $res );
t_eq( 'ys applied 3', 3, $res['applied'] );
t_eq( 'ys redeem rate written', 40, (int) get_option( 'moksafopoi_redeem_rate' ) );
t_eq( 'ys label written', 'Coins', get_option( 'moksafopoi_label' ) );
t_eq( 'ys months written', 6, (int) get_option( 'moksafopoi_points_expire_months' ) );
t_eq( 'ys unticked untouched', 0, (int) get_option( 'moksafopoi_signup_bonus', 0 ) );
t_ok( 'ys unknown key ignored', false === get_option( 'moksafopoi_not_a_setting' ) );
t_ok( 'ys backup taken', YithSettingsMap::has_backup() );
$audit = (array) get_option( SettingsAudit::OPTION, array() );
t_ok( 'ys audit logged', false !== strpos( (string) wp_json_encode( $audit ), 'moksafopoi_redeem_rate' ) );

$none = YithSettingsMap::apply( array() );
t_ok( 'ys empty apply refused', ! $none['ok'] );

$back = YithSettingsMap::restore();
t_ok( 'ys restore ok', $back['ok'], $back );
t_eq( 'ys redeem rate restored', 100, (int) get_option( 'moksafopoi_redeem_rate' ) );
t_eq( 'ys label restored', 'Points', get_option( 'moksafopoi_label' ) );
t_eq( 'ys months restored', 0, (int) get_option( 'moksafopoi_points_expire_months' ) );
t_ok( 'ys backup cleared', ! YithSettingsMap::has_backup() );
t_ok( 'ys never-saved toggle stays unsaved', null === get_option( 'moksafopoi_profile_after_order', null ) );
if ( null !== $ys_had_after_order ) {
	update_option( 'moksafopoi_profile_after_order', $ys_had_after_order );
}
t_ok( 'ys yith options untouched', $ys_opts['ywpar_rewards_conversion_rate'] === get_option( 'ywpar_rewards_conversion_rate' ) );

// Restore only puts back what the copy changed; later edits elsewhere survive.
update_option( 'moksafopoi_redeem_rate', 100 );
update_option( 'moksafopoi_mcp_server_enabled', 'no' );
delete_option( 'moksafopoi_redeem_max_fixed' );
update_option( 'moksafopoi_redeem_min_order', '' );
update_option( 'moksafopoi_label', '' );
$ys_badges = get_option( 'moksafopoi_badges', null );
YithSettingsMap::apply( array( 'moksafopoi_redeem_rate', 'moksafopoi_redeem_min_order' ) );
t_eq( 'g4 min order copied', '800', (string) get_option( 'moksafopoi_redeem_min_order' ) );
update_option( 'moksafopoi_mcp_server_enabled', 'yes' );
update_option( 'moksafopoi_redeem_max_fixed', 50 );
$back = YithSettingsMap::restore();
t_ok( 'g4 restore ok', $back['ok'], $back );
t_eq( 'g4 later edit kept (MCP switch)', 'yes', get_option( 'moksafopoi_mcp_server_enabled' ) );
t_eq( 'g4 later edit kept (cap)', 50, (int) get_option( 'moksafopoi_redeem_max_fixed' ) );
t_eq( 'g4 empty value put back as it was', '', get_option( 'moksafopoi_redeem_min_order' ) );
t_eq( 'g4 unticked empty label untouched', '', get_option( 'moksafopoi_label' ) );
t_ok( 'g4 badges untouched', $ys_badges === get_option( 'moksafopoi_badges', null ) );
t_eq( 'g4 rate back', 100, (int) get_option( 'moksafopoi_redeem_rate' ) );
update_option( 'moksafopoi_mcp_server_enabled', 'no' );
delete_option( 'moksafopoi_redeem_max_fixed' );
delete_option( 'moksafopoi_redeem_min_order' );
delete_option( 'moksafopoi_label' );

// A tampered backup cannot reach secrets, the MCP tool list or other options.
update_option( 'moksafopoi_webhook_secret', 'keep-me' );
update_option(
	YithSettingsMap::BACKUP_OPTION,
	array(
		'previous' => array(
			'moksafopoi_webhook_secret'        => null,
			'moksafopoi_mcp_destructive_tools' => null,
			'siteurl'                          => 'https://example.invalid',
			'moksafopoi_redeem_rate'           => array( 'x' ),
		),
	),
	false
);
$siteurl = get_option( 'siteurl' );
$back    = YithSettingsMap::restore();
t_ok( 'g4 tampered backup reported as failed', ! $back['ok'] );
t_eq( 'g4 secret kept', 'keep-me', get_option( 'moksafopoi_webhook_secret' ) );
t_eq( 'g4 siteurl kept', $siteurl, get_option( 'siteurl' ) );
t_eq( 'g4 array value refused', 100, (int) get_option( 'moksafopoi_redeem_rate' ) );
t_ok( 'g4 failed restore keeps the backup', YithSettingsMap::has_backup() );
delete_option( YithSettingsMap::BACKUP_OPTION );
delete_option( 'moksafopoi_webhook_secret' );

// A missing switch means "cannot tell": nothing is proposed.
$rows4 = $ys_by(
	YithSettingsMap::rows(
		static function ( string $name, $fallback = null ) {
			$o = array(
				'ywpar_points_on_registration' => '300',
				'ywpar_points_on_birthday'     => '500',
			);
			return $o[ $name ] ?? $fallback;
		},
		'TWD'
	)
);
t_eq( 'g4 amount without switch: not offered', null, $rows4['moksafopoi_signup_bonus']['value'] );
t_ok( 'g4 amount without switch: explained', '' !== $rows4['moksafopoi_signup_bonus']['note'] );
$rows5 = $ys_by( YithSettingsMap::rows( static fn( $n, $f = null ) => 'ywpar_minimum_amount_to_redeem' === $n ? '12.50' : $f, 'TWD' ) );
t_eq( 'g4 min order keeps decimals', 12.5, $rows5['moksafopoi_redeem_min_order']['value'] ?? null );

foreach ( array_keys( $ys_opts ) as $k ) {
	delete_option( $k );
}
