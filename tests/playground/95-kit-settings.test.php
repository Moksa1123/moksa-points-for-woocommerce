<?php
// Settings screen on moksa-kit: stored formats unchanged, REST save rules, content loaded on request.
use Moksa\Kit\Admin\Screen as KitScreen;
use Moksa\Kit\Admin\Store as KitStore;
use Moksafopoi\Settings\SettingsScreen;

wp_set_current_user( 1 );
$kit = KitScreen::get( SettingsScreen::KIT_ID );
t_ok( 'kit screen registered', is_array( $kit ) );
$routes = rest_get_server()->get_routes();
t_ok( 'settings route registered', isset( $routes['/moksafopoi/v1/settings/(?P<page>[a-z0-9_-]+)'] ) );
t_ok( 'lazy route registered', isset( $routes['/moksafopoi/v1/settings/(?P<page>[a-z0-9_-]+)/lazy/(?P<field>[a-z0-9_-]+)'] ) );
t_ok( 'admin-ajax tools endpoint removed', ! has_action( 'wp_ajax_moksafopoi_tools_part' ) );
t_ok( 'admin-ajax term endpoint removed', ! has_action( 'wp_ajax_moksafopoi_term_options' ) );

$req = static function ( string $method, string $path, $body = null, array $query = array() ) {
	$r = new WP_REST_Request( $method, $path );
	if ( null !== $body ) {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( $body ) );
	}
	foreach ( $query as $k => $v ) {
		$r->set_param( $k, $v );
	}
	return rest_do_request( $r );
};
$main = '/moksafopoi/v1/settings/main';

// ---- the 7 row lists: stored text in → rows → stored text out, byte for byte
$samples = array(
	'moksafopoi_role_multipliers'    => wp_json_encode( array( 'customer' => 1.5, 'shop_manager' => 2.0 ) ),
	'moksafopoi_spend_bonus_tiers'   => wp_json_encode( array( array( 'min' => 1000.0, 'mult' => 1.5 ), array( 'min' => 5000.0, 'mult' => 2.0 ) ) ),
	'moksafopoi_tier_ladder'         => wp_json_encode(
		array(
			array( 'key' => 'tier_aaaa1111', 'label' => 'Silver', 'threshold' => 0, 'reward' => 0, 'image_id' => 0, 'color' => '' ),
			array( 'key' => 'tier_bbbb2222', 'label' => 'Gold', 'threshold' => 5000, 'reward' => 200, 'image_id' => 0, 'color' => '#d4af37' ),
		)
	),
	'moksafopoi_badges'              => wp_json_encode(
		array(
			array( 'threshold' => 100, 'label' => 'Bronze', 'icon' => '🥉', 'image_id' => 0 ),
			array( 'threshold' => 1000, 'label' => 'Gold', 'icon' => '', 'image_id' => 0 ),
		)
	),
	'moksafopoi_quests'              => wp_json_encode(
		array(
			array( 'key' => 'q1', 'label' => 'Three orders', 'desc' => 'Order three times', 'event' => 'order', 'target' => 3, 'reward' => 50, 'enabled' => true ),
			array( 'key' => 'q2', 'label' => 'Review', 'desc' => '', 'event' => 'review', 'target' => 1, 'reward' => 10, 'enabled' => false ),
		)
	),
	'moksafopoi_gateway_multipliers' => wp_json_encode( array( 'bacs' => 1.5, 'cod' => 0.5 ) ),
	'moksafopoi_currency_rates'      => wp_json_encode( array( 'TWD' => array( 'earn' => 1.5, 'redeem' => 100.0 ), 'USD' => array( 'earn' => 30.0 ) ) ),
);
$fields = KitScreen::fields( $kit, 'main' );
foreach ( $samples as $id => $json ) {
	update_option( $id, $json );
	t_eq( 'rows field type: ' . $id, 'rows', $fields[ $id ]['type'] ?? '' );
	$rows = KitStore::get( $fields[ $id ], $kit );
	t_ok( 'store_get gives rows: ' . $id, is_array( $rows ) && count( $rows ) >= 2, $rows );
	KitStore::set( $fields[ $id ], $rows, $kit );
	t_eq( 'store_set keeps the stored text: ' . $id, $json, get_option( $id ) );

	// The same rows through the REST save (as the browser sends them: every cell a string).
	$as_strings = array_map( static fn( $row ) => array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : (string) $v, $row ), $rows );
	$res        = $req( 'POST', $main, array( 'changes' => array( $id => $as_strings ), 'base' => array(), 'force' => array( $id ) ) );
	t_eq( 'REST save of unchanged rows ok: ' . $id, 200, $res->get_status() );
	t_eq( 'REST save keeps the stored text: ' . $id, $json, get_option( $id ) );
}

// A row edit through REST is stored in the old shape.
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_role_multipliers' => array( array( 'role' => 'customer', 'mult' => '3' ), array( 'role' => 'subscriber', 'mult' => '1' ), array( 'role' => '', 'mult' => '' ) ) ), 'force' => array( 'moksafopoi_role_multipliers' ) ) );
t_eq( 'role rows saved', 200, $res->get_status() );
t_eq( 'role map stored as JSON, neutral row dropped', wp_json_encode( array( 'customer' => 3.0 ) ), get_option( 'moksafopoi_role_multipliers' ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_spend_bonus_tiers' => array() ), 'force' => array( 'moksafopoi_spend_bonus_tiers' ) ) );
t_eq( 'removing every tier stores empty text', '', get_option( 'moksafopoi_spend_bonus_tiers' ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_role_multipliers' => array( array( 'role' => 'customer', 'colour' => 'x' ) ) ), 'force' => array( 'moksafopoi_role_multipliers' ) ) );
t_eq( 'row with an unknown column refused', 422, $res->get_status() );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_role_multipliers' => array( array( 'role' => 'not_a_role', 'mult' => '2' ) ) ), 'force' => array( 'moksafopoi_role_multipliers' ) ) );
t_eq( 'row with an unknown role refused', 422, $res->get_status() );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_role_multipliers' => array( array( 'role' => 'customer', 'mult' => array( 'x' => array( 'y' ) ) ) ) ), 'force' => array() ) );
t_eq( 'rows nested deeper than a cell refused', 400, $res->get_status() );
t_eq( 'refused saves left the stored text alone', wp_json_encode( array( 'customer' => 3.0 ) ), get_option( 'moksafopoi_role_multipliers' ) );

// An unchanged list is not written again (no audit line).
$audit_before = count( \Moksafopoi\Support\SettingsAudit::recent( 200 ) );
$rows         = KitStore::get( $fields['moksafopoi_quests'], $kit );
$res          = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_quests' => $rows ), 'force' => array( 'moksafopoi_quests' ) ) );
t_eq( 'unchanged quests not logged as a change', $audit_before, count( \Moksafopoi\Support\SettingsAudit::recent( 200 ) ) );

// ---- term picker: comma-separated ids in, list out, same text back
$t1 = wp_insert_term( 'Kit cat A', 'product_cat' );
$t2 = wp_insert_term( 'Kit cat B', 'product_cat' );
$a  = (int) $t1['term_id'];
$b  = (int) $t2['term_id'];
update_option( 'moksafopoi_redeem_only_cats', $a . ',' . $b );
t_eq( 'term picker read as a list', array( (string) $a, (string) $b ), KitStore::get( $fields['moksafopoi_redeem_only_cats'], $kit ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_redeem_only_cats' => array( (string) $b ) ), 'force' => array( 'moksafopoi_redeem_only_cats' ) ) );
t_eq( 'term picker saved', 200, $res->get_status() );
t_eq( 'term picker stored as comma text', (string) $b, get_option( 'moksafopoi_redeem_only_cats' ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_redeem_only_cats' => array( '999999' ) ), 'force' => array( 'moksafopoi_redeem_only_cats' ) ) );
t_eq( 'term that does not exist refused', 422, $res->get_status() );
$res = $req( 'GET', $main . '/lazy/moksafopoi_redeem_only_cats' );
$ids = array_column( (array) ( $res->get_data()['terms'] ?? array() ), 'id' );
t_ok( 'term list loads over REST', 200 === $res->get_status() && in_array( (string) $a, $ids, true ), $res->get_data() );

// ---- numbers keep their text form, ranges are checked
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_points_per_currency' => '2.5', 'moksafopoi_redeem_rate' => '50' ), 'force' => array( 'moksafopoi_points_per_currency', 'moksafopoi_redeem_rate' ) ) );
t_eq( 'numbers saved', 200, $res->get_status() );
t_eq( 'decimal stored as text', '2.5', get_option( 'moksafopoi_points_per_currency' ) );
wp_cache_delete( 'alloptions', 'options' );
t_eq( 'whole number stored as text', '50', get_option( 'moksafopoi_redeem_rate' ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_redeem_rate' => '-3' ), 'force' => array( 'moksafopoi_redeem_rate' ) ) );
t_eq( 'number below its minimum refused', 422, $res->get_status() );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_redeem_rate' => array( '5' ) ), 'force' => array( 'moksafopoi_redeem_rate' ) ) );
t_eq( 'list for a number refused', 422, $res->get_status() );

// ---- secrets: stored as typed, never shown
$token = 'ab%2F<x>  y+z/=';
$res   = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_line_token' => array( 'action' => 'replace', 'value' => '  ' . $token . ' ' ) ), 'force' => array( 'moksafopoi_line_token' ) ) );
t_eq( 'secret saved', 200, $res->get_status() );
t_eq( 'secret stored exactly as typed (outer spaces only dropped)', $token, get_option( 'moksafopoi_line_token' ) );
t_ok( 'secret version token written', '' !== (string) get_option( 'moksafopoi_line_token_rev', '' ) );
t_ok( 'save response does not carry the secret', false === strpos( (string) wp_json_encode( $res->get_data() ), 'ab%2F' ) );
$res = $req( 'GET', $main );
t_ok( 'page read does not carry the secret', false === strpos( (string) wp_json_encode( $res->get_data() ), 'ab%2F' ) );
t_eq( 'page read says a secret is set', array( 'set' => true ), $res->get_data()['fields']['moksafopoi_line_token']['value'] ?? null );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_line_token' => array( 'action' => 'replace', 'value' => "a\x01b" ) ), 'force' => array( 'moksafopoi_line_token' ) ) );
t_eq( 'secret with a control character refused', 422, $res->get_status() );
t_eq( 'refused secret left the stored one', $token, get_option( 'moksafopoi_line_token' ) );
ob_start();
SettingsScreen::render();
$html = (string) ob_get_clean();
t_ok( 'settings page HTML does not carry the secret', false === strpos( $html, 'ab%2F' ) && false === strpos( $html, esc_attr( $token ) ) );
t_ok( 'settings page has the kit form', false !== strpos( $html, 'data-moksa-screen="moksafopoi"' ) );
t_ok( 'settings page has search and no section list', false !== strpos( $html, 'data-moksa-search=' ) && false === strpos( $html, 'data-moksa-toc=' ) );
t_ok( 'cards show their state', false !== strpos( $html, 'data-status-template=' ) && false !== strpos( $html, 'data-status=' ) );
t_ok( 'row lists drawn as repeaters', 7 === substr_count( $html, 'class="mowp-repeater"' ) );
t_ok( 'sentences drawn inline', false !== strpos( $html, 'class="mowp-inline"' ) );
t_ok( 'rows tied to their switch', false !== strpos( $html, 'data-depends="moksafopoi_referral_enabled"' ) );
update_option( 'moksafopoi_webhook_url', '"><img src=x onerror=alert(1)>' );
ob_start();
SettingsScreen::render();
$html = (string) ob_get_clean();
t_ok( 'stored markup is shown as text', false === strpos( $html, '<img src=x onerror' ) );
delete_option( 'moksafopoi_webhook_url' );

// ---- who may read and save
$cust = t_user( 'kit_c' );
$mgr  = wp_insert_user(
	array(
		'user_login' => 'kit_mgr_' . wp_generate_password( 5, false ),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'kit_mgr_' . wp_generate_password( 5, false ) . '@example.invalid',
		'role'       => 'shop_manager',
	)
);
wp_set_current_user( 0 );
t_eq( 'logged out: read refused', 401, $req( 'GET', $main )->get_status() );
t_eq( 'logged out: save refused', 401, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'X' ) ) )->get_status() );
t_eq( 'logged out: lazy refused', 401, $req( 'GET', '/moksafopoi/v1/settings/tools/lazy/moksafopoi_tools_settings_log' )->get_status() );
wp_set_current_user( $cust );
t_eq( 'customer: read refused', 403, $req( 'GET', $main )->get_status() );
t_eq( 'customer: save refused', 403, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'X' ) ) )->get_status() );
t_eq( 'customer: lazy refused', 403, $req( 'GET', '/moksafopoi/v1/settings/tools/lazy/moksafopoi_tools_settings_log' )->get_status() );
t_eq( 'customer could not change the label', false, 'X' === get_option( 'moksafopoi_label' ) );
wp_set_current_user( (int) $mgr );
t_eq( 'shop manager: read allowed', 200, $req( 'GET', $main )->get_status() );
t_ok( 'shop manager: MCP change tools not in the page read', ! isset( $req( 'GET', $main )->get_data()['fields'][ \Moksafopoi\Mcp\Provider::TOOLS_OPTION ] ) );
t_eq( 'shop manager: MCP change tools refused', 403, $req( 'POST', $main, array( 'changes' => array( \Moksafopoi\Mcp\Provider::TOOLS_OPTION => array() ) ) )->get_status() );
t_eq( 'shop manager: lazy allowed', 200, $req( 'GET', '/moksafopoi/v1/settings/tools/lazy/moksafopoi_tools_settings_log' )->get_status() );
wp_set_current_user( 1 );

// ---- tampered requests
t_eq( 'option of another plugin refused', 400, $req( 'POST', $main, array( 'changes' => array( 'siteurl' => 'https://example.invalid' ) ) )->get_status() );
t_eq( 'field of another page refused', 400, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_disp_loop_msg' => 'x' ) ) )->get_status() );
t_eq( 'unknown field with our prefix refused', 400, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_hash_salt' => 'x' ) ) )->get_status() );
t_eq( 'nested value refused', 400, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => array( 'a' => array( 'b' ) ) ) ) )->get_status() );
t_eq( 'choice not on the list refused', 422, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_earn_rounding' => 'sideways' ) ) )->get_status() );
t_eq( 'switch with a bad value refused', 422, $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_ledger_enabled' => 'maybe' ) ) )->get_status() );
t_eq( 'body without changes refused', 400, $req( 'POST', $main, array( 'nothing' => 1 ) )->get_status() );
t_eq( 'unknown page', 404, $req( 'GET', '/moksafopoi/v1/settings/nope' )->get_status() );
t_eq( 'tools page has nothing to save', 400, $req( 'POST', '/moksafopoi/v1/settings/tools', array( 'changes' => array( 'moksafopoi_label' => 'x' ) ) )->get_status() );
t_eq( 'salt untouched', false, 'x' === get_option( 'moksafopoi_hash_salt' ) );

// ---- 409 when someone saved in between
$base = $req( 'GET', $main )->get_data()['fields']['moksafopoi_label']['base'];
update_option( 'moksafopoi_label', 'Coins' );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'Miles' ), 'base' => array( 'moksafopoi_label' => $base ) ) );
t_eq( 'stale version answers 409', 409, $res->get_status() );
t_eq( '409 wrote nothing', 'Coins', get_option( 'moksafopoi_label' ) );
t_eq( '409 lists the field with its current value', 'Coins', $res->get_data()['data']['conflicts'][0]['current'] ?? ( $res->as_error()->get_error_data()['conflicts'][0]['current'] ?? null ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'Miles' ), 'base' => array( 'moksafopoi_label' => $base ), 'force' => array( 'moksafopoi_label' ) ) );
t_eq( '"keep mine" overwrites', 200, $res->get_status() );
t_eq( 'overwritten value stored', 'Miles', get_option( 'moksafopoi_label' ) );

// ---- content loaded on request
$res = $req( 'GET', '/moksafopoi/v1/settings/tools/lazy/moksafopoi_tools_settings_log' );
t_ok( 'settings log loads as HTML', 200 === $res->get_status() && is_string( $res->get_data()['html'] ?? null ) && '' !== $res->get_data()['html'] );
update_option( 'moksafopoi_webhooks_enabled', 'no' );
t_eq( 'webhook log not offered while webhooks are off', 404, $req( 'GET', '/moksafopoi/v1/settings/tools/lazy/moksafopoi_tools_webhook_log' )->get_status() );
t_eq( 'unknown lazy field', 404, $req( 'GET', '/moksafopoi/v1/settings/tools/lazy/moksafopoi_nope' )->get_status() );
t_eq( 'a setting is not a lazy field', 404, $req( 'GET', $main . '/lazy/moksafopoi_label' )->get_status() );

// ---- the classic form (no JavaScript) runs the same validation
$classic = static function ( array $post ) {
	$_POST                     = $post + array(
		'action'           => SettingsScreen::ACTION,
		'_wpnonce'         => wp_create_nonce( SettingsScreen::NONCE ),
		'_wp_http_referer' => '/wp-admin/admin.php?page=moksafopoi-settings',
	);
	$_REQUEST                  = $_POST;
	$GLOBALS['kit_redirected'] = '';
	$stop                      = static function ( $location ) {
		$GLOBALS['kit_redirected'] = (string) $location;
		throw new \RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		SettingsScreen::handle();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	}
	remove_filter( 'wp_redirect', $stop, 1 );
	$_POST    = array();
	$_REQUEST = array();
	return $GLOBALS['kit_redirected'];
};
// A classic save turns off every switch it does not post, so the switches are put back at the end.
$kit_switches = array();
foreach ( array_keys( ( new \Moksafopoi\ModuleRegistry() )->all() ) as $key ) {
	$kit_switches[ 'moksafopoi_' . $key . '_enabled' ] = get_option( 'moksafopoi_' . $key . '_enabled', null );
}
update_option( 'moksafopoi_campaign_enabled', 'yes' );
update_option( 'moksafopoi_disp_loop_enabled', 'yes' );
update_option( 'moksafopoi_role_multipliers', wp_json_encode( array( 'customer' => 3.0 ) ) );
$to = $classic(
	array(
		'moksafopoi_scope'         => 'main',
		'moksafopoi_label'         => 'Stars',
		'moksafopoi_ledger_enabled' => 'yes',
		'moksafopoi_webhook_secret' => 'k%2Fy<z>',
	)
);
t_ok( 'classic save redirects with success', false !== strpos( $to, 'moksafopoi_saved=1' ), $to );
t_eq( 'classic save stored the text', 'Stars', get_option( 'moksafopoi_label' ) );
t_eq( 'classic save: switch not posted is off', 'no', get_option( 'moksafopoi_campaign_enabled' ) );
t_eq( 'classic save: switch on another page untouched', 'yes', get_option( 'moksafopoi_disp_loop_enabled' ) );
t_eq( 'classic save: row list not on the form untouched', wp_json_encode( array( 'customer' => 3.0 ) ), get_option( 'moksafopoi_role_multipliers' ) );
t_eq( 'classic save: secret stored as typed', 'k%2Fy<z>', get_option( 'moksafopoi_webhook_secret' ) );
$to = $classic(
	array(
		'moksafopoi_scope'                     => 'main',
		'moksafopoi_label'                     => 'Stars',
		'moksafopoi_role_multipliers__present' => '1',
		'moksafopoi_role_multipliers'          => array( 'nojs' => array( 'role' => 'shop_manager', 'mult' => '2' ) ),
	)
);
t_eq( 'classic save: row list saved in the old shape', wp_json_encode( array( 'shop_manager' => 2.0 ) ), get_option( 'moksafopoi_role_multipliers' ) );
t_eq( 'classic save: empty secret keeps the stored one', 'k%2Fy<z>', get_option( 'moksafopoi_webhook_secret' ) );
$to = $classic(
	array(
		'moksafopoi_scope'         => 'main',
		'moksafopoi_label'         => 'Planets',
		'moksafopoi_earn_rounding' => 'sideways',
	)
);
t_ok( 'classic save with a bad value reports the error', false !== strpos( $to, 'moksafopoi_saved=error' ), $to );
t_eq( 'classic save with a bad value wrote nothing', 'Stars', get_option( 'moksafopoi_label' ) );
$to = $classic(
	array(
		'moksafopoi_scope'           => 'main',
		'moksafopoi_webhook_secret__clear' => '1',
	)
);
t_eq( 'classic save: clear box removes the secret', '', get_option( 'moksafopoi_webhook_secret' ) );

// ---- stored values the rules no longer accept never block the other settings
update_option( 'moksafopoi_transfer_min', '0' );        // below its minimum of 1
update_option( 'moksafopoi_earn_rounding', 'sideways' ); // not one of the choices
update_option( 'moksafopoi_label', 'Stars' );
ob_start();
SettingsScreen::render();
$html = (string) ob_get_clean();
t_eq( 'stored values out of the rules are pointed out', 2, substr_count( $html, 'moksafopoi-stored-invalid' ) );
// Attribute order is not fixed: WordPress 7.2 may print `selected` before `value`.
$t_selected = static fn( string $h, string $v ): bool => 1 === preg_match( '/<option(?=[^>]*\svalue="' . preg_quote( $v, '/' ) . '")(?=[^>]*\sselected[\s>="])[^>]*>/', $h );
t_ok( 'a stored value off the list stays selected', $t_selected( $html, 'sideways' ) );
t_ok( 'the form leaves range checks to the server', false !== strpos( $html, 'novalidate' ) );
t_eq( 'showing the page rewrote nothing', '0', get_option( 'moksafopoi_transfer_min' ) );

// (a) classic form: the old values come back as they are, another setting changes.
$to = $classic(
	array(
		'moksafopoi_scope'         => 'main',
		'moksafopoi_label'         => 'Comets',
		'moksafopoi_transfer_min'  => '0',
		'moksafopoi_earn_rounding' => 'sideways',
	)
);
t_ok( '(a) form: saved although old values are out of the rules', false !== strpos( $to, 'moksafopoi_saved=1' ), $to );
t_eq( '(a) form: the changed setting is stored', 'Comets', get_option( 'moksafopoi_label' ) );
t_eq( '(a) form: the old number is kept', '0', get_option( 'moksafopoi_transfer_min' ) );
t_eq( '(a) form: the old choice is kept', 'sideways', get_option( 'moksafopoi_earn_rounding' ) );
// The same over REST: the stored values sent back (also written differently) are not changes.
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'Planets', 'moksafopoi_transfer_min' => '0.0', 'moksafopoi_earn_rounding' => 'sideways' ) ) );
t_eq( '(a) REST: saved although old values are out of the rules', 200, $res->get_status() );
t_eq( '(a) REST: the changed setting is stored', 'Planets', get_option( 'moksafopoi_label' ) );
t_eq( '(a) REST: the old number is kept', '0', get_option( 'moksafopoi_transfer_min' ) );
$audit_before = count( \Moksafopoi\Support\SettingsAudit::recent( 200 ) );
$res          = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_redeem_rate' => '50.0' ) ) );
t_ok( '"50.0" for a stored "50" is not a change', 200 === $res->get_status() && $audit_before === count( \Moksafopoi\Support\SettingsAudit::recent( 200 ) ) );

// (b) changing the out-of-rule setting to another refused value: all or nothing, the field named.
$to = $classic(
	array(
		'moksafopoi_scope'         => 'main',
		'moksafopoi_label'         => 'Rockets',
		'moksafopoi_transfer_min'  => '-5',
		'moksafopoi_earn_rounding' => 'sideways',
	)
);
t_ok( '(b) form: refused', false !== strpos( $to, 'moksafopoi_saved=error' ), $to );
t_ok( '(b) form: the refused field is named in the redirect', false !== strpos( $to, 'moksafopoi_transfer_min%3Aout_of_range' ) || false !== strpos( $to, 'moksafopoi_transfer_min:out_of_range' ), $to );
t_eq( '(b) form: nothing written (other change)', 'Planets', get_option( 'moksafopoi_label' ) );
t_eq( '(b) form: nothing written (the field)', '0', get_option( 'moksafopoi_transfer_min' ) );
parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $_GET );
ob_start();
SettingsScreen::render();
$html  = (string) ob_get_clean();
$_GET  = array();
t_ok( '(b) form: the notice links to the field', false !== strpos( $html, 'href="#moksafopoi-row-moksafopoi_transfer_min"' ) );
t_ok( '(b) form: the notice names the field', 1 === preg_match( '/moksafopoi-refused.*Minimum points per transfer/s', $html ) );
t_ok( '(b) form: the row is marked', 1 === preg_match( '/class="mowp-row moksa-has-error"[^>]*id="moksafopoi-row-moksafopoi_transfer_min"|id="moksafopoi-row-moksafopoi_transfer_min"[^>]*class="mowp-row moksa-has-error"/', $html ) || false !== strpos( $html, '<div class="mowp-row moksa-has-error" id="moksafopoi-row-moksafopoi_transfer_min"' ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'Rockets', 'moksafopoi_transfer_min' => '-5' ) ) );
t_eq( '(b) REST: refused', 422, $res->get_status() );
t_eq( '(b) REST: the field is in the errors', 'out_of_range', $res->get_data()['data']['errors']['moksafopoi_transfer_min'] ?? null );
t_eq( '(b) REST: nothing written (other change)', 'Planets', get_option( 'moksafopoi_label' ) );
t_eq( '(b) REST: nothing written (the field)', '0', get_option( 'moksafopoi_transfer_min' ) );
update_option( 'moksafopoi_transfer_min', '1' );
update_option( 'moksafopoi_earn_rounding', 'floor' );

// ---- a row list with a new or changed row is a change, and is validated
$kit_tiers = wp_json_encode( array( array( 'min' => 1000.0, 'mult' => 1.5 ), array( 'min' => 5000.0, 'mult' => 2.0 ) ) );
update_option( 'moksafopoi_spend_bonus_tiers', $kit_tiers );
update_option( 'moksafopoi_label', 'Planets' );
$to = $classic(
	array(
		'moksafopoi_scope'                      => 'main',
		'moksafopoi_label'                      => 'Moons',
		'moksafopoi_spend_bonus_tiers__present' => '1',
		'moksafopoi_spend_bonus_tiers'          => array(
			'0' => array( 'min' => '1000', 'mult' => '1.5' ),
			'1' => array( 'min' => '5000', 'mult' => '2' ),
			'n' => array( 'min' => '-5', 'mult' => '2' ),
		),
	)
);
t_ok( 'rows: a new refused row is refused (form)', false !== strpos( $to, 'moksafopoi_saved=error' ) && false !== strpos( $to, 'moksafopoi_spend_bonus_tiers' ), $to );
t_eq( 'rows: nothing written with it (other change)', 'Planets', get_option( 'moksafopoi_label' ) );
t_eq( 'rows: the stored list is unchanged', $kit_tiers, get_option( 'moksafopoi_spend_bonus_tiers' ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_label' => 'Moons', 'moksafopoi_spend_bonus_tiers' => array( array( 'min' => '1000', 'mult' => '1.5' ), array( 'min' => '5000', 'mult' => '2' ), array( 'min' => '-5', 'mult' => '2' ) ) ) ) );
t_eq( 'rows: a new refused row is refused (REST)', 422, $res->get_status() );
$to = $classic(
	array(
		'moksafopoi_scope'                      => 'main',
		'moksafopoi_label'                      => 'Moons',
		'moksafopoi_spend_bonus_tiers__present' => '1',
		'moksafopoi_spend_bonus_tiers'          => array(
			'0' => array( 'min' => '1000', 'mult' => '1.5' ),
			'1' => array( 'min' => '5000.0', 'mult' => '2' ),
			'n' => array( 'min' => '', 'mult' => '' ),
		),
	)
);
t_ok( 'rows: the same rows written differently plus a blank row are no change', false !== strpos( $to, 'moksafopoi_saved=1' ), $to );
t_eq( 'rows: list kept byte for byte', $kit_tiers, get_option( 'moksafopoi_spend_bonus_tiers' ) );
update_option( 'moksafopoi_role_multipliers', wp_json_encode( array( 'customer' => 3.0 ) ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_role_multipliers' => array( array( 'role' => 'customer', 'mult' => '3' ), array( 'role' => 'not_a_role', 'mult' => '2' ) ) ) ) );
t_eq( 'rows: an unknown role next to the stored row is refused (REST)', 422, $res->get_status() );
t_eq( 'rows: role list unchanged', wp_json_encode( array( 'customer' => 3.0 ) ), get_option( 'moksafopoi_role_multipliers' ) );

// ---- a row list stored as an array (older installs) compares by its rows
update_option( 'moksafopoi_role_multipliers', array( 'customer' => 3.0 ) );
$warnings = array();
set_error_handler(
	static function ( $no, $msg ) use ( &$warnings ) {
		$warnings[] = $msg;
		return true;
	},
	E_WARNING | E_NOTICE
);
$to = $classic(
	array(
		'moksafopoi_scope'                     => 'main',
		'moksafopoi_label'                     => 'Moons',
		'moksafopoi_role_multipliers__present' => '1',
		'moksafopoi_role_multipliers'          => array( '0' => array( 'role' => 'customer', 'mult' => '3' ) ),
	)
);
restore_error_handler();
t_eq( 'array-stored list: no warning', array(), array_values( array_filter( $warnings, static fn( $w ) => false !== stripos( (string) $w, 'array to string' ) ) ) );
t_ok( 'array-stored list: saved', false !== strpos( $to, 'moksafopoi_saved=1' ), $to );
t_eq( 'array-stored list: same rows are no change (kept as stored)', array( 'customer' => 3.0 ), get_option( 'moksafopoi_role_multipliers' ) );
t_eq( 'array-stored list: other change stored', 'Moons', get_option( 'moksafopoi_label' ) );

// ---- the tools page form without an action changes nothing
update_option( 'moksafopoi_ledger_enabled', 'yes' );
update_option( 'moksafopoi_redeem_only_cats', (string) $a );
$to = $classic( array( 'moksafopoi_scope' => 'tools' ) );
t_ok( 'tools post without an action goes back to the tools page', false !== strpos( $to, 'page=moksafopoi-settings-tools' ) && false === strpos( $to, 'moksafopoi_saved' ), $to );
t_eq( 'tools post without an action: switches untouched', 'yes', get_option( 'moksafopoi_ledger_enabled' ) );
t_eq( 'tools post without an action: picker untouched', (string) $a, get_option( 'moksafopoi_redeem_only_cats' ) );

// ---- term picker: deleted terms are kept when nothing was picked differently
update_option( 'moksafopoi_redeem_only_cats', $b . ',999999' );
ob_start();
SettingsScreen::render();
$html = (string) ob_get_clean();
t_ok( 'picker shows the existing term only', $t_selected( $html, (string) $b ) &&false === strpos( $html, 'value="999999"' ) );
$to = $classic(
	array(
		'moksafopoi_scope'            => 'main',
		'moksafopoi_label'            => 'Suns',
		'moksafopoi_redeem_only_cats' => array( (string) $b ),
	)
);
t_eq( 'picker: shown terms posted back keep the stored list (deleted one too)', $b . ',999999', get_option( 'moksafopoi_redeem_only_cats' ) );
update_option( 'moksafopoi_redeem_only_cats', '999998' );
$to = $classic( array( 'moksafopoi_scope' => 'main', 'moksafopoi_label' => 'Stars' ) );
t_eq( 'picker: only deleted terms and nothing posted keeps the stored list', '999998', get_option( 'moksafopoi_redeem_only_cats' ) );
update_option( 'moksafopoi_redeem_only_cats', $a . ' ' . $b );
t_eq( 'picker: stored list split on white space too', array( (string) $a, (string) $b ), KitStore::get( $fields['moksafopoi_redeem_only_cats'], $kit ) );
$res = $req( 'POST', $main, array( 'changes' => array( 'moksafopoi_redeem_only_cats' => array( (string) $a ) ) ) );
t_eq( 'picker: a real change is stored', (string) $a, get_option( 'moksafopoi_redeem_only_cats' ) );

// ---- settings import keeps the picker's list
$imp = SettingsScreen::sanitize_option_for_import( 'moksafopoi_redeem_only_cats', '12, 34 shoes,12' );
t_eq( 'import: term list kept as a list', array( 'ok' => true, 'value' => '12,34,shoes' ), $imp );
$imp = SettingsScreen::sanitize_option_for_import( 'moksafopoi_redeem_only_cats', array( '7', 8 ) );
t_eq( 'import: term list from an array', '7,8', $imp['value'] ?? null );

// ---- without JavaScript every card is open
ob_start();
SettingsScreen::render();
$html = (string) ob_get_clean();
t_ok( 'cards are printed open (folded only by the script)', false === strpos( $html, 'is-collapsed' ) && false !== strpos( $html, 'data-moksafopoi-fold="1"' ) );
update_option( 'moksafopoi_redeem_only_cats', '' );
update_option( 'moksafopoi_label', '' );
delete_option( 'moksafopoi_role_multipliers' );
delete_option( 'moksafopoi_spend_bonus_tiers' );

foreach ( array_keys( $samples ) as $id ) {
	delete_option( $id );
}
delete_option( 'moksafopoi_line_token' );
delete_option( 'moksafopoi_line_token_rev' );
delete_option( 'moksafopoi_webhook_secret_rev' );
update_option( 'moksafopoi_label', '' );
foreach ( $kit_switches as $id => $value ) {
	null === $value ? delete_option( $id ) : update_option( $id, $value );
}
t_eq( 'switches are back as they were', $kit_switches, array_combine( array_keys( $kit_switches ), array_map( static fn( $id ) => get_option( $id, null ), array_keys( $kit_switches ) ) ) );
