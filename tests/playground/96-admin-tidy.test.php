<?php
// Admin screens: short menu, screens without a menu item still open, YITH settings found from options
// alone, core-only defaults, and the recommended set-up switch with its undo.
use Moksafopoi\Modules\AdminMenu\Recommended;
use Moksafopoi\Settings\SettingsScreen;
use Moksafopoi\Support\Migration\YithSettingsMap;

wp_set_current_user( 1 );

// ---- tabs: the first tab carries the switches and both rates; gamification has its own tab
$pages = SettingsScreen::pages();
t_eq( 'main page tabs', array( 'general', 'earn', 'redeem', 'gamify', 'advanced' ), $pages['main']['tabs'] );
$first = array();
foreach ( SettingsScreen::groups() as $group ) {
	if ( 'general' === ( $group['tab'] ?? 'general' ) ) {
		foreach ( $group['fields'] as $field ) {
			if ( isset( $field['id'] ) ) {
				$first[] = (string) $field['id'];
			}
			foreach ( (array) ( $field['ids'] ?? array() ) as $sub ) {
				$first[] = (string) $sub;
			}
		}
	}
}
foreach ( array( 'moksafopoi_ledger_enabled', 'moksafopoi_spendrules_enabled', 'moksafopoi_checkoutredeem_enabled', 'moksafopoi_redeem_min_order' ) as $name ) {
	t_ok( 'first tab has ' . $name, in_array( $name, $first, true ), $first );
}
t_ok( 'first tab has no leaderboard switch', ! in_array( 'moksafopoi_leaderboard_enabled', $first, true ) );

// ---- menu: this request is not an admin one, so build the points menu the way the admin does
global $submenu, $_registered_pages;
require_once ABSPATH . 'wp-admin/includes/plugin.php';
add_filter( 'moksafopoi_rewardadmin_parent', array( \Moksafopoi\Modules\AdminMenu\Module::class, 'rewardadmin_parent' ) );
\Moksafopoi\Modules\AdminMenu\Menu::register();
( new \Moksafopoi\Modules\PointsAdmin\Module() )->register_menu();
\Moksafopoi\Support\Migration\ImportScreen::menu();
$listed = array();
foreach ( (array) ( $submenu['moksa-points-for-woocommerce'] ?? array() ) as $item ) {
	$listed[] = (string) $item[2];
}
t_ok( 'overview listed', in_array( 'moksa-points-for-woocommerce', $listed, true ), $listed );
t_ok( 'settings listed', in_array( 'moksafopoi-settings', $listed, true ), $listed );
t_ok( 'member points listed', in_array( 'moksafopoi-ledger', $listed, true ), $listed );
t_ok( 'import listed under points', in_array( 'moksafopoi-legacy-import', $listed, true ), $listed );
foreach ( array( 'moksafopoi-settings-display', 'moksafopoi-settings-tools', 'moksafopoi-bulk' ) as $slug ) {
	t_ok( $slug . ' registered under the points menu', in_array( $slug, $listed, true ), $listed );
	t_eq( $slug . ' highlights its sibling', \Moksafopoi\Support\AdminNav::HIDDEN[ $slug ], ( static function () use ( $slug ) {
		$keep                   = $GLOBALS['plugin_page'] ?? null;
		$GLOBALS['plugin_page'] = $slug;
		$out                    = \Moksafopoi\Support\AdminNav::submenu_file( null );
		$GLOBALS['plugin_page'] = $keep;
		return $out;
	} )() );
}
wp_enqueue_style( 'common' );
\Moksafopoi\Support\AdminNav::hide_items();
$inline = implode( '', (array) wp_styles()->get_data( 'common', 'after' ) );
foreach ( array( 'moksafopoi-settings-display', 'moksafopoi-settings-tools', 'moksafopoi-bulk' ) as $slug ) {
	t_ok( $slug . ' menu item hidden by style', false !== strpos( $inline, 'page=' . $slug . '"' ), $inline );
}
t_ok( 'visible items not hidden', false === strpos( $inline, 'page=moksafopoi-settings"' ) && false === strpos( $inline, 'page=moksafopoi-ledger"' ) );
$woo = array();
foreach ( (array) ( $submenu['woocommerce'] ?? array() ) as $item ) {
	$woo[] = (string) $item[2];
}
t_ok( 'import no longer under WooCommerce', ! in_array( 'moksafopoi-legacy-import', $woo, true ), $woo );

// ---- YITH settings are found from the options alone
foreach ( array( 'ywpar_earn_points_conversion_rate', 'ywpar_rewards_conversion_rate', 'ywpar_enable_points_upon_sales' ) as $name ) {
	delete_option( $name );
}
t_ok( 'no YITH options, not detected', ! YithSettingsMap::detected() );
update_option( 'ywpar_earn_points_conversion_rate', array( 'TWD' => array( 'points' => 1, 'money' => 10 ) ) );
t_ok( 'YITH options alone are enough', YithSettingsMap::detected() );
delete_option( 'ywpar_earn_points_conversion_rate' );

// ---- recommended set-up: only display and engagement extras, asks first, puts back exactly
$opt_keys = array_merge( Recommended::OPTIONAL, array( 'wallet', 'cashback', 'giftcard', 'storeapi', 'ledger', 'spendrules' ) );
$keep     = array();
foreach ( $opt_keys as $key ) {
	$keep[ $key ] = get_option( 'moksafopoi_' . $key . '_enabled', null );
}
$keep_backup = get_option( 'moksafopoi_recommended_backup', null );
delete_option( 'moksafopoi_recommended_backup' );
delete_option( 'moksafopoi_recommended_backup_labels' );
delete_option( 'moksafopoi_recommended_dismissed' );
update_option( 'moksafopoi_leaderboard_enabled', 'yes' );
update_option( 'moksafopoi_badges_enabled', 'yes' );
update_option( 'moksafopoi_quests_enabled', 'no' );
foreach ( array( 'wallet', 'cashback', 'giftcard', 'storeapi', 'ledger', 'spendrules' ) as $key ) {
	update_option( 'moksafopoi_' . $key . '_enabled', 'yes' );
}
$extras = Recommended::extras();
t_ok( 'leaderboard listed', isset( $extras['leaderboard'] ), $extras );
t_ok( 'quests (off) not listed', ! isset( $extras['quests'] ), $extras );
foreach ( array( 'wallet', 'cashback', 'giftcard', 'storeapi', 'ledger', 'spendrules' ) as $key ) {
	t_ok( $key . ' (money, outside systems or core) never listed', ! isset( $extras[ $key ] ), $extras );
}

// handle() ends with a redirect and exit, or with wp_die; both stop the test here instead.
add_filter( 'wp_redirect', static function () { throw new \RuntimeException( 'redirect' ); }, 100 );
$die = static function () {
	return static function () { throw new \RuntimeException( 'die' ); };
};
add_filter( 'wp_die_handler', $die, 100 );
$at_post = static function ( string $do, ?string $nonce = null ): string {
	$_POST    = array( 'do' => $do, '_wpnonce' => $nonce ?? wp_create_nonce( 'moksafopoi_recommended_' . $do ) );
	$_REQUEST = $_POST;
	$how      = 'returned';
	try {
		Recommended::handle();
	} catch ( \RuntimeException $e ) {
		$how = $e->getMessage();
	}
	$_POST    = array();
	$_REQUEST = array();
	return $how;
};
t_eq( 'wrong nonce stops', 'die', $at_post( 'apply', 'nope' ) );
t_eq( 'nothing changed after wrong nonce', 'yes', get_option( 'moksafopoi_leaderboard_enabled' ) );
wp_set_current_user( 0 );
t_eq( 'no capability stops', 'die', $at_post( 'apply' ) );
wp_set_current_user( 1 );
t_eq( 'nothing changed without capability', 'yes', get_option( 'moksafopoi_leaderboard_enabled' ) );

$before = array();
foreach ( array_keys( $extras ) as $key ) {
	$before[ $key ] = get_option( 'moksafopoi_' . $key . '_enabled' );
}
t_ok( 'apply redirects', 0 === strpos( $at_post( 'apply' ), 'redirect' ) );
t_eq( 'leaderboard off after apply', 'no', get_option( 'moksafopoi_leaderboard_enabled' ) );
foreach ( array( 'wallet', 'cashback', 'giftcard', 'storeapi', 'ledger', 'spendrules' ) as $key ) {
	t_eq( $key . ' untouched by apply', 'yes', get_option( 'moksafopoi_' . $key . '_enabled' ) );
}
$first_backup = get_option( 'moksafopoi_recommended_backup' );
t_ok( 'backup kept', is_array( $first_backup ) );

// A second apply while the first is not undone keeps the first backup.
update_option( 'moksafopoi_quests_enabled', 'yes' );
$at_post( 'apply' );
t_eq( 'second apply keeps the first backup', $first_backup, get_option( 'moksafopoi_recommended_backup' ) );
t_eq( 'second apply switched nothing off', 'yes', get_option( 'moksafopoi_quests_enabled' ) );
update_option( 'moksafopoi_quests_enabled', 'no' );

// Restore writes back only the extras it may touch, and only yes / no.
$tampered                  = $first_backup;
$tampered['wallet']        = 'no';
$tampered['../siteurl']    = 'no';
$tampered['leaderboard']   = $first_backup['leaderboard'];
$tampered['badges']        = 'maybe';
update_option( 'moksafopoi_recommended_backup', $tampered, false );
$at_post( 'restore' );
t_eq( 'restore puts the leaderboard back', $before['leaderboard'], get_option( 'moksafopoi_leaderboard_enabled' ) );
t_eq( 'restore ignores a key outside the extras', 'yes', get_option( 'moksafopoi_wallet_enabled' ) );
t_eq( 'restore ignores a value other than yes / no', 'no', get_option( 'moksafopoi_badges_enabled' ) );
t_ok( 'siteurl untouched', '' !== (string) get_option( 'siteurl' ) && null === get_option( 'moksafopoi_siteurl_enabled', null ) );
t_ok( 'backup removed', null === get_option( 'moksafopoi_recommended_backup', null ) );

$at_post( 'dismiss' );
t_eq( 'dismiss remembered', 'yes', get_option( 'moksafopoi_recommended_dismissed' ) );
delete_option( 'moksafopoi_recommended_dismissed' );

remove_all_filters( 'wp_redirect', 100 );
remove_filter( 'wp_die_handler', $die, 100 );
foreach ( $keep as $key => $value ) {
	null === $value ? delete_option( 'moksafopoi_' . $key . '_enabled' ) : update_option( 'moksafopoi_' . $key . '_enabled', $value );
}
null === $keep_backup ? delete_option( 'moksafopoi_recommended_backup' ) : update_option( 'moksafopoi_recommended_backup', $keep_backup, false );

// ---- saving the main settings page covers the switches that moved to the gamification tab
$main_ids    = \Moksa\Kit\Admin\Screen::writable_ids( SettingsScreen::KIT_ID, 'main' );
$display_ids = \Moksa\Kit\Admin\Screen::writable_ids( SettingsScreen::KIT_ID, 'display' );
foreach ( array( 'moksafopoi_leaderboard_enabled', 'moksafopoi_campaign_enabled', 'moksafopoi_spendrules_enabled', 'moksafopoi_checkoutredeem_enabled', 'moksafopoi_points_per_currency', 'moksafopoi_redeem_min_order' ) as $id ) {
	t_ok( 'main page saves ' . $id, in_array( $id, $main_ids, true ) );
	t_ok( 'display page does not save ' . $id, ! in_array( $id, $display_ids, true ) );
}

// ---- activation: a site that already ran the plugin keeps every switch; a new one gets only the core
global $wpdb;
$enabled_before = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafopoi_' ) . '%' . $wpdb->esc_like( '_enabled' ) ), OBJECT_K );
\Moksafopoi\Support\Activation::on_activate();
$enabled_after = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'moksafopoi_' ) . '%' . $wpdb->esc_like( '_enabled' ) ), OBJECT_K );
t_eq( 'existing site: activation changes no switch', wp_list_pluck( $enabled_before, 'option_value' ), wp_list_pluck( $enabled_after, 'option_value' ) );

$seeded = get_option( 'moksafopoi_defaults_seeded' );
foreach ( array_keys( $enabled_before ) as $name ) {
	delete_option( $name );
}
delete_option( 'moksafopoi_defaults_seeded' );
\Moksafopoi\Support\Activation::on_activate();
$on = array();
foreach ( ( new \Moksafopoi\ModuleRegistry() )->all() as $key => $class ) {
	if ( 'yes' === get_option( 'moksafopoi_' . $key . '_enabled', 'no' ) ) {
		$on[] = $key;
	}
}
sort( $on );
$core = Recommended::CORE;
sort( $core );
t_eq( 'new site: only the core is on', $core, $on );
foreach ( ( new \Moksafopoi\ModuleRegistry() )->all() as $key => $class ) {
	delete_option( 'moksafopoi_' . $key . '_enabled' );
}
foreach ( $enabled_before as $name => $row ) {
	update_option( $name, $row->option_value );
}
update_option( 'moksafopoi_defaults_seeded', $seeded, false );

// ---- shipped translations: a language pack comes first, languages/ fills in, other domains untouched
$bt = \Moksafopoi\Support\BundledTranslations::class;
t_eq( 'no pack: shipped folder', $bt::dir(), $bt::lang_dir( false, 'moksa-points-for-woocommerce', 'zh_TW' ) );
t_eq( 'pack found: pack kept', '/pack/', $bt::lang_dir( '/pack/', 'moksa-points-for-woocommerce', 'zh_TW' ) );
t_eq( 'no shipped file for this locale', false, $bt::lang_dir( false, 'moksa-points-for-woocommerce', 'xx_XX' ) );
t_eq( 'other domain untouched', false, $bt::lang_dir( false, 'woocommerce', 'zh_TW' ) );
t_eq( 'odd locale refused', false, $bt::load_with_fallback( false, 'moksa-points-for-woocommerce', '/x.mo', '../zh_TW' ) );
t_eq( 'other plugin already took over', true, $bt::load_with_fallback( true, 'moksa-points-for-woocommerce', '/x.mo', 'zh_TW' ) );

// Each case below starts like a new request: nothing of the domain loaded, a fresh registry, no cached
// folder listing.
$reset = static function (): void {
	unload_textdomain( 'moksa-points-for-woocommerce', true );
	WP_Translation_Controller::get_instance()->unload_textdomain( 'moksa-points-for-woocommerce' );
	wp_cache_delete( md5( WP_LANG_DIR . '/plugins/' ), 'translation_files' );
	$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
	$GLOBALS['wp_textdomain_registry']->init();
};
$zh = static function () {
	return 'zh_TW';
};
add_filter( 'locale', $zh, 99 );
add_filter( 'determine_locale', $zh, 99 );
$reset();
t_eq( 'A no pack: shipped zh_TW', '會員點數', __( 'Member points', 'moksa-points-for-woocommerce' ) );

require_once ABSPATH . WPINC . '/pomo/mo.php';
$pack_dir = WP_LANG_DIR . '/plugins';
wp_mkdir_p( $pack_dir );
$pack = $pack_dir . '/moksa-points-for-woocommerce-zh_TW.mo';
$mo   = new MO();
$mo->set_header( 'Language', 'zh_TW' );
$mo->add_entry( new Translation_Entry( array( 'singular' => 'Member points', 'translations' => array( '官方包的會員點數' ) ) ) );
$mo->export_to_file( $pack );
$reset();
t_eq( 'B pack wins for the strings it has', '官方包的會員點數', __( 'Member points', 'moksa-points-for-woocommerce' ) );
t_eq( 'B partial pack: shipped copy fills the rest', '總覽', __( 'Overview', 'moksa-points-for-woocommerce' ) );
t_eq( 'B registry points at the pack folder', trailingslashit( $pack_dir ), $GLOBALS['wp_textdomain_registry']->get( 'moksa-points-for-woocommerce', 'zh_TW' ) );

wp_delete_file( $pack );
$reset();
t_eq( 'E pack removed: shipped zh_TW again', '會員點數', __( 'Member points', 'moksa-points-for-woocommerce' ) );
t_ok( 'E no leftover pack file', ! file_exists( $pack ) );

remove_filter( 'locale', $zh, 99 );
remove_filter( 'determine_locale', $zh, 99 );
$reset();
t_eq( 'English site: original text', 'Member points', __( 'Member points', 'moksa-points-for-woocommerce' ) );

// Script strings: the plugin ships no script translations, so the JSON filters must leave the pack's
// file alone and never offer a shipped one that does not exist.
$json = wp_json_encode( array( 'locale_data' => array( 'messages' => array( 'Hi' => array( '嗨' ) ) ) ) );
t_eq( 'script pack JSON kept when nothing is shipped', $json, $bt::script_with_fallback( $json, WP_LANG_DIR . '/plugins/moksa-points-for-woocommerce-zh_TW-abc.json', 'h', 'moksa-points-for-woocommerce' ) );
t_eq( 'script file kept when nothing is shipped', '/nowhere/x.json', $bt::script_file( '/nowhere/x.json', 'h', 'moksa-points-for-woocommerce' ) );
t_eq( 'script other domain untouched', $json, $bt::script_with_fallback( $json, '/x.json', 'h', 'woocommerce' ) );

// ---- new installs start with only the core
t_eq( 'core set', array( 'ledger', 'adminmenu', 'myaccount', 'spendrules', 'checkoutredeem', 'refund', 'pointsadmin' ), Recommended::CORE );
