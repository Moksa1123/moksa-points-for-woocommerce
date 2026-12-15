<?php
// 1.5.0: settings preloaded through moksa-kit, and classes loaded only when their hook runs.
use Moksafopoi\ModuleRegistry;
use Moksafopoi\Plugin;

$v150_const = static function ( string $class, string $name ) {
	return ( new ReflectionClassConstant( $class, $name ) )->getValue();
};

t_section( 'v150: hook names written out match the class constants' );
$pairs = array(
	array( 'moksafopoi_ref_index_batch', 'Moksafopoi\Support\RefCodeIndex', 'HOOK' ),
	array( 'moksafopoi_ref_index_ready', 'Moksafopoi\Support\RefCodeIndex', 'READY' ),
	array( 'moksafopoi_bday_rebuild_page', 'Moksafopoi\Support\BirthdayIndex', 'CRON_HOOK' ),
	array( 'moksafopoi_birthday_meta_key', 'Moksafopoi\Support\BirthdayIndex', 'OPTION_KEY' ),
	array( 'moksafopoi_birthday_meta_format', 'Moksafopoi\Support\BirthdayIndex', 'OPTION_FORMAT' ),
	array( 'moksafopoi_birthday_field', 'Moksafopoi\Support\BirthdayField', 'OPT_MODE' ),
	array( 'moksafopoi_profile_bonus', 'Moksafopoi\Support\ProfileBonus', 'OPT_POINTS' ),
	array( 'moksafopoi_settle_retry', 'Moksafopoi\Support\SettleRetry', 'HOOK' ),
	array( 'moksafopoi_settle_clear', 'Moksafopoi\Support\SettleRetry', 'CLEAR' ),
	array( 'moksafopoi_settle_failed', 'Moksafopoi\Support\SettleRetry', 'OPT_FAILED' ),
	array( 'moksafopoi_legacy_job_page', 'Moksafopoi\Support\Migration\LegacyJob', 'CRON_HOOK' ),
	array( 'manage_options', 'Moksafopoi\Support\Migration\LegacyJob', 'CAP_A' ),
	array( 'moksafopoi_daily', 'Moksafopoi\Support\Cron', 'HOOK' ),
	array( 'moksafopoi_save_settings', 'Moksafopoi\Settings\SettingsScreen', 'ACTION' ),
	array( 'moksafopoi-settings', 'Moksafopoi\Settings\SettingsScreen', 'SLUG' ),
	array( 'moksafopoi_ledger_reverse', 'Moksafopoi\Modules\PointsAdmin\LedgerBrowser', 'ACTION' ),
	array( 'moksafopoi_ledger_export', 'Moksafopoi\Modules\PointsAdmin\LedgerBrowser', 'EXPORT_ACTION' ),
	array( 'manage_woocommerce', 'Moksafopoi\Modules\PointsAdmin\LedgerBrowser', 'CAP' ),
	array( 'moksafopoi_bulk_run', 'Moksafopoi\Support\BulkPoints', 'CRON_HOOK' ),
	array( 'my-points', 'Moksafopoi\Modules\MyAccount\Endpoint', 'SLUG' ),
	array( 'moksafopoi_redeem_code', 'Moksafopoi\Modules\MyAccount\RedeemCode', 'ACTION' ),
	array( 'moksafopoi_recommended', 'Moksafopoi\Modules\AdminMenu\Recommended', 'ACTION' ),
	array( 'moksafopoi_option_registry_backfilled', 'Moksafopoi\Support\OptionRegistry', 'BACKFILLED' ),
	array( 'moksafopoi_migrated_storecredit', 'Moksafopoi\Support\Migration', 'SENTINEL' ),
);
foreach ( $pairs as $p ) {
	t_eq( $p[1] . '::' . $p[2], $p[0], $v150_const( $p[1], $p[2] ) );
}
t_eq( 'Pages::SLUG = SettingsScreen::SLUG', \Moksafopoi\Settings\SettingsScreen::SLUG, \Moksafopoi\Settings\Pages::SLUG );
t_eq( 'PointsAdmin LEDGER_PAGE = LedgerBrowser::PAGE', \Moksafopoi\Modules\PointsAdmin\LedgerBrowser::PAGE, \Moksafopoi\Modules\PointsAdmin\Module::LEDGER_PAGE );
t_eq( 'SettingsScreen::pages() = Pages::all()', \Moksafopoi\Settings\Pages::all(), \Moksafopoi\Settings\SettingsScreen::pages() );

t_section( 'v150: hooks are attached' );
foreach ( array(
	'moksafopoi_ref_index_batch',
	'deleted_user',
	'moksafopoi_bday_rebuild_page',
	'update_option_moksafopoi_birthday_meta_key',
	'moksafopoi_settle_retry',
	'admin_post_moksafopoi_settle_clear',
	'moksafopoi_legacy_job_page',
	'moforaffiliate_payout_store_credit',
	'moksafopoi_points_earned',
	'wp_privacy_personal_data_exporters',
	'moksafopoi_earn_multiplier',
	'admin_post_moksafopoi_save_settings',
	'admin_post_moksafopoi_export_settings',
	'admin_post_moksafopoi_ledger_reverse',
	'admin_post_moksafopoi_ledger_export',
	'moksafopoi_bulk_run',
	'woocommerce_account_my-points_endpoint',
	'admin_post_moksafopoi_redeem_code',
	'woocommerce_order_refunded',
) as $hook ) {
	t_ok( 'hooked: ' . $hook, false !== has_action( $hook ) );
}
t_ok( 'deleted_user forgets the referral code', false !== has_action( 'deleted_user', array( \Moksafopoi\Support\RefCodeIndex::class, 'forget_user' ) ) );
t_ok( 'refunds reach the earlier plugin orders', false !== has_action( 'woocommerce_order_refunded', array( \Moksafopoi\Support\Migration\LegacyOrders::class, 'on_refunded' ) ) );
t_ok( 'cancelled orders reach the earlier plugin orders', false !== has_action( 'woocommerce_order_status_cancelled', array( \Moksafopoi\Support\Migration\LegacyOrders::class, 'on_cancelled' ) ) );
t_ok( 'profile bonus taken back on cancel', false !== has_action( 'woocommerce_order_status_cancelled', array( \Moksafopoi\Support\ProfileBonus::class, 'on_order_reversed' ) ) );
t_ok( 'shortcode moksafopoi_balance', shortcode_exists( 'moksafopoi_balance' ) );
t_ok( 'shortcode moksafopoi_show_if', shortcode_exists( 'moksafopoi_show_if' ) );
t_ok( 'daily heartbeat scheduled', false !== wp_next_scheduled( 'moksafopoi_daily' ) );
t_ok( 'refund marks external orders', false !== has_action( 'woocommerce_order_status_refunded', array( \Moksafopoi\Support\ExternalOrders::class, 'mark_status_refund' ) ) );

t_section( 'v150: preload list' );
$v150_names = ModuleRegistry::preload_options();
foreach ( array_keys( ( new ModuleRegistry() )->all() ) as $key ) {
	t_ok( 'preloads switch ' . $key, in_array( 'moksafopoi_' . $key . '_enabled', $v150_names, true ) );
}
t_eq( 'preload names unique', count( $v150_names ), count( array_unique( $v150_names ) ) );
t_ok( 'kit has the list', in_array( 'moksafopoi_db_version', \Moksa\Kit\Options::all(), true ) && in_array( 'moksafopoi_mcp_enabled', \Moksa\Kit\Options::all(), true ) );
t_ok( 'kit preloaded', \Moksa\Kit\Options::primed() );

t_section( 'v150: one-time steps marked done for this version' );
// The admin-only steps have not run in this script; run every step as an admin request would.
\Moksafopoi\Support\ApiRole::maybe_install();
\Moksafopoi\Support\Connectors::maybe_upgrade();
\Moksafopoi\Support\OptionRegistry::maybe_backfill();
\Moksafopoi\Support\Schema::maybe_upgrade();
\Moksafopoi\Support\Migration::maybe_run();
delete_option( Plugin::MAINTAINED );
Plugin::mark_maintained();
t_eq( 'marked after all steps done', MOKSAFOPOI_VERSION, get_option( Plugin::MAINTAINED ) );
$v150_db = get_option( 'moksafopoi_db_version' );
update_option( 'moksafopoi_db_version', '0' );
delete_option( Plugin::MAINTAINED );
Plugin::mark_maintained();
t_eq( 'not marked while the schema is behind', false, get_option( Plugin::MAINTAINED ) );
update_option( 'moksafopoi_db_version', $v150_db );
Plugin::mark_maintained();
t_eq( 'marked again once current', MOKSAFOPOI_VERSION, get_option( Plugin::MAINTAINED ) );

t_section( 'v150: once marked, the one-time steps are not even hooked' );
$v150_reboot = static function (): void {
	$plugin = Plugin::instance();
	$prop   = new ReflectionProperty( Plugin::class, 'booted' );
	$prop->setValue( $plugin, false );
	$plugin->boot();
};
$v150_steps = array(
	array( 'init', array( \Moksafopoi\Support\ApiRole::class, 'maybe_install' ), 5 ),
	array( 'init', array( \Moksafopoi\Support\Connectors::class, 'maybe_upgrade' ), 6 ),
	array( 'init', array( \Moksafopoi\Support\OptionRegistry::class, 'maybe_backfill' ), 20 ),
	array( 'admin_init', array( \Moksafopoi\Support\Schema::class, 'maybe_upgrade' ), 10 ),
	array( 'admin_init', array( \Moksafopoi\Support\Migration::class, 'maybe_run' ), 10 ),
	array( 'admin_init', array( Plugin::class, 'mark_maintained' ), 99 ),
);
foreach ( $v150_steps as $st ) {
	remove_action( $st[0], $st[1], $st[2] );
}
update_option( Plugin::MAINTAINED, MOKSAFOPOI_VERSION );
$v150_reboot();
foreach ( $v150_steps as $st ) {
	t_eq( 'marked: not hooked ' . $st[1][1], false, has_action( $st[0], $st[1] ) );
}
update_option( Plugin::MAINTAINED, '1.4.1' );
$v150_reboot();
foreach ( $v150_steps as $st ) {
	t_eq( 'older version: hooked ' . $st[1][1], $st[2], has_action( $st[0], $st[1] ) );
}
update_option( Plugin::MAINTAINED, MOKSAFOPOI_VERSION );

t_section( 'v150: settings screen assets only on the settings screens' );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
remove_all_actions( 'admin_enqueue_scripts' );
$v150_hooked = static fn(): bool => false !== has_action( 'admin_enqueue_scripts', array( \Moksafopoi\Settings\SettingsScreen::class, 'enqueue_admin' ) );
Plugin::settings_screen_assets( WP_Screen::get( 'dashboard' ) );
t_ok( 'not on the dashboard', ! $v150_hooked() );
foreach ( array( 'moksa-points_page_moksafopoi-settings', 'admin_page_moksafopoi-settings-display', 'admin_page_moksafopoi-settings-tools', 'woocommerce_page_moksafopoi-settings' ) as $sid ) {
	remove_all_actions( 'admin_enqueue_scripts' );
	Plugin::settings_screen_assets( WP_Screen::get( $sid ) );
	t_ok( 'on ' . $sid, $v150_hooked() );
}

t_section( 'v150: settings screen registers with moksa-kit when needed' );
Plugin::register_settings_kit();
t_ok( 'kit screen registered', null !== \Moksa\Kit\Admin\Screen::get( 'moksafopoi' ) );

t_section( 'v150: YITH check' );
t_eq( 'no YITH options', false, \Moksafopoi\Support\Migration\YithSettingsMap::detected() );
