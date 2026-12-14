<?php
// Connectors with API keys: the check order and error codes, HTTPS, both headers, key changes (24-hour
// overlap and revoke at once), failed-check throttling, no-store answers, requests that never write the key
// list, the upgrade from earlier versions and test builds, legacy access, health, the call log, the admin
// page and uninstall.
use Moksafopoi\Support\ApiRole;
use Moksafopoi\Support\Connectors;
use Moksafopoi\Modules\StoreApi\ConnectorsScreen;

function cx_req( string $method, string $route, array $params = array(), array $headers = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $method, $route );
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	foreach ( $headers as $k => $v ) {
		$r->set_header( $k, $v );
	}
	$res = rest_ensure_response( rest_do_request( $r ) );
	// A real HTTP request runs rest_post_dispatch after dispatch; rest_do_request does not.
	return apply_filters( 'rest_post_dispatch', $res, rest_get_server(), $r );
}
function cx_key( string $key, string $method, string $route, array $params = array() ): WP_REST_Response {
	return cx_req( $method, $route, $params, array( 'Authorization' => 'Bearer ' . $key ) );
}
function cx_code( WP_REST_Response $res ): string {
	$d = $res->get_data();
	return is_array( $d ) ? (string) ( $d['code'] ?? '' ) : '';
}
function cx_reason( WP_REST_Response $res ): string {
	$d = $res->get_data();
	return is_array( $d ) && is_array( $d['data'] ?? null ) ? (string) ( $d['data']['reason'] ?? '' ) : '';
}
function cx_user( string $login, string $role = '' ): int {
	return (int) wp_insert_user(
		array(
			'user_login' => $login . '_' . wp_generate_password( 4, false ),
			'user_pass'  => wp_generate_password(),
			'user_email' => $login . wp_generate_password( 4, false ) . '@example.invalid',
			'role'       => $role,
		)
	);
}
/** Replace a stored key's expiry, as if time had passed. */
function cx_expire( string $id, string $hint, int $when ): void {
	$raw = get_option( Connectors::OPTION );
	foreach ( $raw[ $id ]['keys'] as $i => $k ) {
		if ( $k['hint'] === $hint ) {
			$raw[ $id ]['keys'][ $i ]['expires'] = $when;
		}
	}
	update_option( Connectors::OPTION, $raw, false );
	$ref = new ReflectionProperty( Connectors::class, 'cache' );
	$ref->setAccessible( true );
	$ref->setValue( null, null );
}

global $wpdb;
$member   = t_user( 'cxm' );
$had_ssl  = $_SERVER['HTTPS'] ?? null;
$_SERVER['HTTPS'] = 'on';
update_option( Connectors::LEGACY, 'no', true );
wp_set_current_user( 0 );

// ---- nothing sent
$res = cx_req( 'GET', '/points/v1/health' );
t_eq( 'nothing sent: 401', 401, $res->get_status() );
t_eq( 'nothing sent: code', 'moksafopoi_forbidden', cx_code( $res ) );
t_eq( 'nothing sent: reason', 'missing_credentials', cx_reason( $res ) );
t_eq( 'nothing sent: no-store', 'no-store, private', $res->get_headers()['Cache-Control'] ?? '' );
$plain = cx_user( 'cxplain' );
wp_set_current_user( $plain );
t_eq( 'signed in, no key, legacy off: connector_disabled', 'moksafopoi_connector_disabled', cx_code( cx_req( 'GET', '/points/v1/users/' . $member ) ) );
wp_set_current_user( 0 );

// ---- save and the first key
t_ok( 'empty name refused', is_wp_error( Connectors::save( array( 'name' => ' ' ) ) ) );
$c = Connectors::save( array( 'name' => 'ERP', 'enabled' => true, 'scopes' => array( 'points:read', 'bogus:scope' ) ) );
t_ok( 'connector saved', is_array( $c ), $c );
t_eq( 'unknown scope dropped', array( 'points:read' ), $c['scopes'] );
t_ok( 'id looks like c<number>', 1 === preg_match( '/^c\d+$/', (string) $c['id'] ) );
t_eq( 'no key yet', array(), $c['keys'] );
$made = Connectors::issue_key( (string) $c['id'], true );
$key  = (string) $made['key'];
t_ok( 'key format mfpoi_<12 hex>_<48>', 1 === preg_match( '/^mfpoi_[a-f0-9]{12}_[a-f0-9]{48}$/', $key ), $key );
$secret = substr( $key, 19 );
$stored = (string) wp_json_encode( get_option( Connectors::OPTION ) );
t_ok( 'the secret is not stored, only its hash', false === strpos( $stored, $secret ) );
t_eq( 'last four kept', substr( $secret, -4 ), Connectors::get( (string) $c['id'] )['keys'][0]['hint'] );
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Connectors::SALT ) );
t_ok( 'salt stored, not autoloaded', strlen( (string) get_option( Connectors::SALT ) ) >= 64 && in_array( $autoload, array( 'no', 'off' ), true ), $autoload );

// ---- HTTPS only
unset( $_SERVER['HTTPS'] );
$res = cx_key( $key, 'GET', '/points/v1/health' );
t_eq( 'plain HTTP: 403 https_required', 'moksafopoi_https_required', cx_code( $res ) );
add_filter( 'moksafopoi_api_require_https', '__return_false' );
t_eq( 'filter can lift the HTTPS rule', 200, cx_key( $key, 'GET', '/points/v1/health' )->get_status() );
remove_filter( 'moksafopoi_api_require_https', '__return_false' );
$_SERVER['HTTPS'] = 'on';

// ---- key checks
$res = cx_key( $key, 'GET', '/points/v1/users/' . $member );
t_eq( 'right key, read scope: 200', 200, $res->get_status() );
t_eq( 'keyed answer: no-store', 'no-store, private', $res->get_headers()['Cache-Control'] ?? '' );
$res = cx_key( substr( $key, 0, -1 ) . ( 'a' === substr( $key, -1 ) ? 'b' : 'a' ), 'GET', '/points/v1/health' );
t_eq( 'wrong secret: 401 invalid_key', array( 401, 'moksafopoi_forbidden', 'invalid_key' ), array( $res->get_status(), cx_code( $res ), cx_reason( $res ) ) );
t_eq( 'unknown key id: invalid_key', 'invalid_key', cx_reason( cx_key( 'mfpoi_000000000000_' . $secret, 'GET', '/points/v1/health' ) ) );
t_eq( 'malformed: invalid_key', 'invalid_key', cx_reason( cx_req( 'GET', '/points/v1/health', array(), array( 'X-Moksa-Key' => 'nonsense' ) ) ) );
t_eq( 'X-Moksa-Key alone works', 200, cx_req( 'GET', '/points/v1/health', array(), array( 'X-Moksa-Key' => $key ) )->get_status() );
t_eq( 'both headers, same key: 200', 200, cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer ' . $key, 'X-Moksa-Key' => $key ) )->get_status() );
$res = cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer ' . $key, 'X-Moksa-Key' => 'mfpoi_000000000000_' . $secret ) );
t_eq( 'both headers, different: 401 invalid_key', array( 401, 'invalid_key' ), array( $res->get_status(), cx_reason( $res ) ) );
$cx_ip                  = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '203.0.113.50'; // Its own address, so these failures do not count against the checks below.
t_eq( 'malformed Bearer alone: 401 invalid_key', array( 401, 'invalid_key' ), array( cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer nonsense' ) )->get_status(), cx_reason( cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer nonsense' ) ) ) ) );
t_eq( 'empty Bearer: invalid_key', 'invalid_key', cx_reason( cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer' ) ) ) );
t_eq( 'other Bearer beside the right X-Moksa-Key: invalid_key', 'invalid_key', cx_reason( cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer other-token', 'X-Moksa-Key' => $key ) ) ) );
wp_set_current_user( 1 );
t_eq( 'legacy off: another plugin token is checked as a key', 'invalid_key', cx_reason( cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer eyJ.other.token' ) ) ) );
update_option( Connectors::LEGACY, 'yes', true );
t_eq( 'legacy on: signed-in account with another plugin token takes the earlier way', 200, cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer eyJ.other.token' ) )->get_status() );
update_option( Connectors::LEGACY, 'no', true );
t_eq( 'signed-in account, our prefix, wrong key: still invalid_key', 'invalid_key', cx_reason( cx_req( 'GET', '/points/v1/health', array(), array( 'Authorization' => 'Bearer mfpoi_bad' ) ) ) );
wp_set_current_user( 0 );
if ( null === $cx_ip ) {
	unset( $_SERVER['REMOTE_ADDR'] );
} else {
	$_SERVER['REMOTE_ADDR'] = $cx_ip;
}
delete_option( Connectors::LAST_PREFIX . $c['id'] );
$n_before = count( Connectors::calls( (string) $c['id'] ) );
$res      = cx_key( $key, 'GET', '/Points/V1/health' );
t_eq( 'mixed-case route: answered', 200, $res->get_status() );
t_eq( 'mixed-case route: no-store', 'no-store, private', $res->get_headers()['Cache-Control'] ?? '' );
t_eq( 'mixed-case route: recorded', $n_before + 1, count( Connectors::calls( (string) $c['id'] ) ) );
remove_filter( 'rest_send_nocache_headers', '__return_true' );
cx_key( $key, 'GET', '/points/v1/health' );
t_ok( 'plain answer: core no-cache headers not added', false === has_filter( 'rest_send_nocache_headers', '__return_true' ) );
cx_key( $key, 'GET', '/points/v1/health', array( '_envelope' => '1' ) );
t_ok( 'envelope answer: core no-cache headers on', false !== has_filter( 'rest_send_nocache_headers', '__return_true' ) );
remove_filter( 'rest_send_nocache_headers', '__return_true' );
t_eq( 'key in the query string is ignored', 'missing_credentials', cx_reason( cx_req( 'GET', '/points/v1/health', array( 'key' => $key, 'api_key' => $key ) ) ) );
wp_set_current_user( 1 );
update_option( Connectors::LEGACY, 'yes', true );
t_eq( 'wrong key beside an administrator sign-in: still 401', 401, cx_key( 'mfpoi_000000000000_' . $secret, 'GET', '/points/v1/health' )->get_status() );
update_option( Connectors::LEGACY, 'no', true );
wp_set_current_user( 0 );

$res = cx_key( $key, 'POST', '/points/v1/users/' . $member . '/adjust', array( 'points' => 5, 'reference' => 'cx-1' ) );
t_eq( 'write without scope: scope_denied', array( 403, 'moksafopoi_scope_denied' ), array( $res->get_status(), cx_code( $res ) ) );
t_eq( 'lookup without scope: scope_denied', 'moksafopoi_scope_denied', cx_code( cx_key( $key, 'GET', '/points/v1/members', array( 'email' => 'nobody@example.invalid' ) ) ) );

// ---- requests read the key list only; last use is kept apart
$before = get_option( Connectors::OPTION );
delete_option( 'moksafopoi_connector_used_' . $c['id'] );
cx_key( $key, 'GET', '/points/v1/health' );
t_eq( 'a call does not rewrite the key list', $before, get_option( Connectors::OPTION ) );
t_ok( 'last use recorded apart', Connectors::last_used( (string) $c['id'], (string) $before[ $c['id'] ]['keys'][0]['key_id'] ) > 0 );

// ---- widen the scopes; write, ledger, health
$c = Connectors::save( array( 'id' => $c['id'], 'name' => 'ERP', 'enabled' => true, 'scopes' => array( 'points:read', 'points:write', 'points:members:lookup' ) ) );
t_eq( 'saving keeps the key', 1, count( $c['keys'] ) );
$res = cx_key( $key, 'POST', '/points/v1/users/' . $member . '/adjust', array( 'points' => 50, 'reference' => 'cx-2', 'action' => 'earn' ) );
t_eq( 'write with scope: 200', 200, $res->get_status() );
$meta = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE id = %d', \Moksafopoi\Support\LedgerStore::table(), (int) $res->get_data()['entry_id'] ) ), true );
t_ok( 'ledger names the connector', 'ERP' === ( $meta['connector_name'] ?? '' ) && $c['id'] === ( $meta['connector'] ?? '' ), $meta );
$res = cx_key( $key, 'POST', '/points/v1/users/' . $member . '/adjust', array( 'points' => -5000, 'reference' => 'cx-3', 'action' => 'redeem' ) );
t_ok( 'insufficient: 409 with data.balance', 409 === $res->get_status() && isset( $res->get_data()['data']['balance'] ), $res->get_data() );
t_eq( 'lookup with scope: 404 for unknown e-mail', 404, cx_key( $key, 'GET', '/points/v1/members', array( 'email' => 'nobody@example.invalid' ) )->get_status() );
$hd = cx_key( $key, 'GET', '/points/v1/health' )->get_data();
t_ok( 'health fields', true === $hd['ok'] && 1 === $hd['api_version'] && $c['id'] === $hd['connector']['id'] && true === $hd['can_write'] && false === $hd['busy'] && 1 === preg_match( '/Z$/', (string) $hd['time'] ), $hd );
t_ok( 'schema lists the scopes', in_array( 'points:members:lookup', (array) ( cx_key( $key, 'GET', '/points/v1/schema' )->get_data()['scopes'] ?? array() ), true ) );

// ---- call log
$log = Connectors::calls( (string) $c['id'] );
t_ok( 'calls recorded: successes and failures', count( $log ) >= 4 && in_array( 200, array_column( $log, 'status' ), true ) && array() !== array_filter( array_column( $log, 'status' ), static fn( $s ) => $s >= 400 ), array_column( $log, 'status' ) );
t_eq( 'log keeps the last four of the key', substr( $secret, -4 ), $log[0]['hint'] );
$routes = array_column( $log, 'route' );
t_ok( 'route templates, not ids', in_array( '/points/v1/users/{id}/adjust', $routes, true ) && false === strpos( implode( ' ', $routes ), (string) $member ), $routes );
t_ok( 'refused-by-scope call recorded', in_array( 'moksafopoi_scope_denied', array_column( $log, 'code' ), true ) );
t_ok( 'the key never reaches the log', false === strpos( (string) wp_json_encode( get_option( Connectors::LOG_PREFIX . $c['id'] ) ), $secret ) );
$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Connectors::LOG_PREFIX . $c['id'] ) );
t_ok( 'call log not autoloaded', in_array( $autoload, array( 'no', 'off' ), true ), $autoload );
t_ok( 'successful calls never reach the failure list', ! in_array( 200, array_column( (array) get_option( Connectors::LOG_PREFIX . $c['id'], array() ), 3 ), true ) );
update_option( Connectors::LOG_PREFIX . $c['id'], array_fill( 0, 250, array( time(), 'GET', '/points/v1/users/{id}', 404, 'moksafopoi_no_user', 1, '', 0, 'abcd' ) ), false );
$res = cx_key( $key, 'GET', '/points/v1/users/999999' );
t_ok( 'failed call after the key check', $res->get_status() >= 400, $res->get_status() );
t_eq( 'failure list keeps 200', 200, count( get_option( Connectors::LOG_PREFIX . $c['id'] ) ) );

// ---- successful calls: the last one per request, written at most once a minute
$last_name = Connectors::LAST_PREFIX . $c['id'];
delete_option( $last_name );
$writes = 0;
$spy    = static function ( $v ) use ( &$writes ) {
	++$writes;
	return $v;
};
add_filter( 'pre_update_option_' . $last_name, $spy );
cx_key( $key, 'GET', '/points/v1/health' );
cx_key( $key, 'GET', '/points/v1/health' );
cx_key( $key, 'GET', '/points/v1/health' );
$last = (array) get_option( $last_name, array() );
t_eq( 'three successes on one request: one entry', 1, count( $last ) );
t_eq( 'three successes within a minute: written once', 1, $writes );
cx_key( $key, 'GET', '/points/v1/schema' );
t_eq( 'another request: its own entry', 2, count( (array) get_option( $last_name, array() ) ) );
$last                                  = (array) get_option( $last_name, array() );
$slot                                  = 'GET /points/v1/health 0';
$last[ $slot ][0]                      = time() - 61;
update_option( $last_name, $last, false );
$writes                                = 0;
cx_key( $key, 'GET', '/points/v1/health' );
t_ok( 'after a minute: the entry is updated', 1 === $writes && time() - (int) ( (array) get_option( $last_name ) )[ $slot ][0] < 5 );
$log_now   = Connectors::LOG_PREFIX . $c['id'];
$keep_fail = get_option( $log_now );
$fail_list = is_array( $keep_fail ) ? $keep_fail : array();
$last      = (array) get_option( $last_name, array() );
$last[ $slot ][0] = time() - 10;
update_option( $last_name, $last, false );
$writes = 0;
cx_key( $key, 'GET', '/points/v1/health' );
t_eq( 'within a minute, no failure since: not rewritten', 0, $writes );
$fail_list[] = array( time() - 5, 'GET', '/points/v1/health', 500, 'x', 1, '', 0, '' );
update_option( $log_now, $fail_list, false );
cx_key( $key, 'GET', '/points/v1/health' );
t_ok( 'within a minute, same request failed since: rewritten', 1 === $writes && time() - (int) ( (array) get_option( $last_name ) )[ $slot ][0] < 5 );
$last[ $slot ][0] = time() - 10;
update_option( $last_name, $last, false );
$fail_list[ count( $fail_list ) - 1 ] = array( time() - 5, 'GET', '/points/v1/schema', 500, 'x', 1, '', 0, '' );
update_option( $log_now, $fail_list, false );
$writes = 0;
cx_key( $key, 'GET', '/points/v1/health' );
t_eq( 'within a minute, only another request failed: not rewritten', 0, $writes );
update_option( $log_now, $keep_fail, false );
remove_filter( 'pre_update_option_' . $last_name, $spy );
t_ok( 'last-success option not autoloaded', in_array( $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $last_name ) ), array( 'no', 'off' ), true ) );
t_ok( 'calls() lists successes and failures together, newest first', array() !== Connectors::calls( (string) $c['id'] ) && Connectors::calls( (string) $c['id'] )[0]['time'] >= Connectors::calls( (string) $c['id'] )[1]['time'] );

// ---- upgrade: a call list written one line per call (test builds) is brought into the current layout
$log_name  = Connectors::LOG_PREFIX . $c['id'];
$keep_log  = get_option( $log_name );
$keep_last = get_option( $last_name );
$t0        = time() - 3600;
update_option(
	$log_name,
	array(
		array( $t0, 'GET', '/points/v1/health', 200, '', 3, '', 0, 'abcd' ),
		array( $t0 + 10, 'GET', '/points/v1/health', 200, '', 3, '', 0, 'abcd' ),
		array( $t0 + 20, 'GET', '/points/v1/users/{id}', 200, '', 4, '', 0, 'abcd' ),
		array( $t0 + 30, 'POST', '/points/v1/users/{id}/adjust', 409, 'moksafopoi_insufficient_points', 5, '', 0, 'abcd' ),
		array( $t0 + 40, 'GET', '/points/v1/health', 200, '', 9, '', 0, 'abcd' ),
		array( $t0 + 50, 'GET', '/points/v1/schema', 200, '', 2, '' ),
		'broken',
	),
	false
);
update_option(
	$last_name,
	array(
		'GET /points/v1/health 0'      => array( $t0 + 5, 'GET', '/points/v1/health', 200, '', 1, '', 0, 'abcd' ),
		'GET /points/v1/users/{id} 0' => array( time(), 'GET', '/points/v1/users/{id}', 200, '', 1, '', 0, 'abcd' ),
	),
	false
);
update_option( Connectors::VERSION, '2', true );
Connectors::maybe_upgrade();
$fails = Connectors::failed_calls( (string) $c['id'] );
$oks   = Connectors::last_successes( (string) $c['id'] );
$by    = array();
foreach ( $oks as $row ) {
	$by[ $row['method'] . ' ' . $row['route'] ] = $row;
}
t_ok( 'upgrade: only failures stay in the failure list', 1 === count( $fails ) && 409 === $fails[0]['status'], $fails );
t_eq( 'upgrade: one success line per request', 3, count( $oks ) );
t_ok( 'upgrade: the newest success of a request wins', ( $t0 + 40 ) === ( $by['GET /points/v1/health']['time'] ?? 0 ) && 9 === $by['GET /points/v1/health']['ms'], $by );
t_ok( 'upgrade: a newer existing success line is kept', time() - (int) ( $by['GET /points/v1/users/{id}']['time'] ?? 0 ) < 60 );
t_ok( 'upgrade: lines without account move too', isset( $by['GET /points/v1/schema'] ) );
t_eq( 'upgrade: version recorded', '3', get_option( Connectors::VERSION ) );
$writes = 0;
$spy2   = static function ( $v ) use ( &$writes ) {
	++$writes;
	return $v;
};
add_filter( 'pre_update_option_' . $log_name, $spy2 );
add_filter( 'pre_update_option_' . $last_name, $spy2 );
Connectors::maybe_upgrade();
Connectors::upgrade();
t_eq( 'upgrade: a list already in the current layout is not written again', 0, $writes );
remove_filter( 'pre_update_option_' . $log_name, $spy2 );
remove_filter( 'pre_update_option_' . $last_name, $spy2 );
$many   = array_map( static fn( $i ) => array( $t0 + $i, 'GET', '/points/v1/users/{id}', 404, 'moksafopoi_no_user', 1, '', 0, 'abcd' ), range( 1, 250 ) );
$many[] = array( $t0 + 300, 'GET', '/points/v1/ledger', 200, '', 1, '', 0, 'abcd' );
update_option( $log_name, $many, false );
Connectors::upgrade();
$fails = Connectors::failed_calls( (string) $c['id'] );
t_ok( 'upgrade: the newest 200 failures kept', 200 === count( $fails ) && ( $t0 + 250 ) === $fails[0]['time'] && ( $t0 + 51 ) === $fails[199]['time'] );
update_option( $log_name, $keep_log, false );
update_option( $last_name, $keep_last, false );
$was_user = get_current_user_id();
$was_on   = get_option( 'moksafopoi_storeapi_enabled' );
update_option( 'moksafopoi_storeapi_enabled', 'yes' );
wp_set_current_user( 1 );
ob_start();
ConnectorsScreen::render();
$list_page = (string) ob_get_clean();
wp_set_current_user( $was_user );
update_option( 'moksafopoi_storeapi_enabled', $was_on );
$n_ok   = count( Connectors::last_successes( (string) $c['id'] ) );
$n_fail = count( Connectors::failed_calls( (string) $c['id'] ) );
t_ok( 'list page: call log heading counts both lists', false !== strpos( $list_page, sprintf( 'Call log: last success of %1$d requests, %2$d failed calls', $n_ok, $n_fail ) ), array( $n_ok, $n_fail ) );
t_ok( 'list page: two sections', false !== strpos( $list_page, 'Last success of each request' ) && false !== strpos( $list_page, 'Failed calls (each of the last 200)' ) && false === strpos( $list_page, 'recent call' ), substr( wp_strip_all_tags( $list_page ), 0, 600 ) );

// ---- rate limit per connector
set_transient( 'moksafopoi_api_rl_read_' . $c['id'] . '_' . gmdate( 'YmdHi' ), 600, 120 );
$res = cx_key( $key, 'GET', '/points/v1/health' );
t_ok( 'over the limit: 429 with Retry-After', 429 === $res->get_status() && (int) ( $res->get_headers()['Retry-After'] ?? 0 ) >= 1, $res->get_headers() );
delete_transient( 'moksafopoi_api_rl_read_' . $c['id'] . '_' . gmdate( 'YmdHi' ) );

// ---- failed checks from one address
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
for ( $i = 0; $i < Connectors::FAIL_MAX; $i++ ) {
	cx_key( 'mfpoi_000000000000_' . $secret, 'GET', '/points/v1/health' );
}
$res = cx_key( 'mfpoi_000000000000_' . $secret, 'GET', '/points/v1/health' );
t_ok( 'too many failures: the next failure gets 429 with Retry-After', 429 === $res->get_status() && (int) ( $res->get_headers()['Retry-After'] ?? 0 ) >= 1, $res->get_status() );
t_eq( 'too many failures: the right key still passes', 200, cx_key( $key, 'GET', '/points/v1/health' )->get_status() );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
t_eq( 'another address is not affected', 401, cx_key( 'mfpoi_000000000000_' . $secret, 'GET', '/points/v1/health' )->get_status() );
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// ---- switched off
Connectors::save( array( 'id' => $c['id'], 'name' => 'ERP', 'enabled' => false, 'scopes' => $c['scopes'] ) );
t_eq( 'switched off: connector_disabled', 'moksafopoi_connector_disabled', cx_code( cx_key( $key, 'GET', '/points/v1/health' ) ) );
Connectors::save( array( 'id' => $c['id'], 'name' => 'ERP', 'enabled' => true, 'scopes' => $c['scopes'] ) );

// ---- normal change: both keys work for 24 hours, then the old one expires
$hint1 = substr( $secret, -4 );
$made2 = Connectors::issue_key( (string) $c['id'], true );
$key2  = (string) $made2['key'];
$keys  = Connectors::get( (string) $c['id'] )['keys'];
t_eq( 'normal change: two keys', 2, count( $keys ) );
t_ok( 'normal change: the old key expires in 24 hours', abs( (int) $keys[0]['expires'] - ( time() + DAY_IN_SECONDS ) ) < 10, $keys[0] );
t_ok( 'normal change: both keys work', 200 === cx_key( $key, 'GET', '/points/v1/health' )->get_status() && 200 === cx_key( $key2, 'GET', '/points/v1/health' )->get_status() );
$full = Connectors::issue_key( (string) $c['id'], true );
t_ok( 'a third key the normal way is refused', is_wp_error( $full ) && 'moksafopoi_connector_keys_full' === $full->get_error_code() );
cx_expire( (string) $c['id'], $hint1, time() - 1 );
$res = cx_key( $key, 'GET', '/points/v1/health' );
t_eq( 'past the overlap: 401 expired_key', array( 401, 'expired_key' ), array( $res->get_status(), cx_reason( $res ) ) );
t_eq( 'past the overlap: the new key works', 200, cx_key( $key2, 'GET', '/points/v1/health' )->get_status() );
t_eq( 'the expired key stays until the admin saves', 2, count( Connectors::get( (string) $c['id'] )['keys'] ) );
Connectors::save( array( 'id' => $c['id'], 'name' => 'ERP', 'enabled' => true, 'scopes' => $c['scopes'] ) );
t_eq( 'saving drops the expired key', 1, count( Connectors::get( (string) $c['id'] )['keys'] ) );

// ---- revoke at once, and revoking one key
$made3 = Connectors::issue_key( (string) $c['id'], false );
$key3  = (string) $made3['key'];
t_eq( 'revoke at once: only the new key is left', 1, count( Connectors::get( (string) $c['id'] )['keys'] ) );
t_eq( 'revoke at once: the old key is refused now', 'invalid_key', cx_reason( cx_key( $key2, 'GET', '/points/v1/health' ) ) );
t_eq( 'revoke at once: the new key works', 200, cx_key( $key3, 'GET', '/points/v1/health' )->get_status() );
$kid3 = (string) Connectors::get( (string) $c['id'] )['keys'][0]['key_id'];
t_ok( 'revoke one key', Connectors::revoke_key( (string) $c['id'], $kid3 ) );
t_eq( 'revoked key refused at once', 'invalid_key', cx_reason( cx_key( $key3, 'GET', '/points/v1/health' ) ) );
t_ok( 'revoking an unknown key changes nothing', ! Connectors::revoke_key( (string) $c['id'], 'nope' ) );
$key = (string) Connectors::issue_key( (string) $c['id'], true )['key'];

// ---- delete
$dc  = Connectors::save( array( 'name' => 'POS', 'enabled' => true, 'scopes' => array( 'points:read' ) ) );
$dk  = (string) Connectors::issue_key( (string) $dc['id'], true )['key'];
cx_key( $dk, 'GET', '/points/v1/health' );
t_ok( 'delete', Connectors::delete( (string) $dc['id'] ) );
t_eq( 'deleted: its key is refused', 401, cx_key( $dk, 'GET', '/points/v1/health' )->get_status() );
t_ok( 'deleted: log and last-use options gone', false === get_option( Connectors::LOG_PREFIX . $dc['id'] ) && false === get_option( 'moksafopoi_connector_used_' . $dc['id'] ) );

// ---- legacy access
$manager = cx_user( 'cxmgr', 'shop_manager' );
update_option( Connectors::LEGACY, 'yes', true );
update_option( Connectors::LOG_PREFIX . Connectors::LEGACY_LOG, array(), false );
wp_set_current_user( $manager );
t_eq( 'legacy on: shop manager reads', 200, cx_req( 'GET', '/points/v1/users/' . $member )->get_status() );
t_eq( 'legacy on: shop manager looks up', 404, cx_req( 'GET', '/points/v1/members', array( 'email' => 'nobody@example.invalid' ) )->get_status() );
$h = cx_req( 'GET', '/points/v1/health' )->get_data();
t_ok( 'legacy health: no connector', array_key_exists( 'connector', $h ) && null === $h['connector'], $h );
$legacy_log = Connectors::calls( Connectors::LEGACY_LOG );
t_ok( 'legacy calls recorded with the account', array() !== $legacy_log && $manager === $legacy_log[0]['user_id'], $legacy_log[0] ?? null );
$role_user = cx_user( 'cxrole', ApiRole::ROLE );
wp_set_current_user( $role_user );
t_eq( 'legacy on: Points API role account writes', 200, cx_req( 'POST', '/points/v1/users/' . $member . '/adjust', array( 'points' => 1, 'reference' => 'cx-role-1', 'action' => 'earn' ) )->get_status() );
$cust = t_user( 'cxcust' );
$n    = count( Connectors::calls( Connectors::LEGACY_LOG ) );
wp_set_current_user( $cust );
t_eq( 'customer refused', 403, cx_req( 'GET', '/points/v1/users/' . $member )->get_status() );
t_eq( 'refused customer not recorded', $n, count( Connectors::calls( Connectors::LEGACY_LOG ) ) );
wp_set_current_user( $manager );
update_option( Connectors::LEGACY, 'no', true );
t_eq( 'legacy off: shop manager refused', 'moksafopoi_connector_disabled', cx_code( cx_req( 'GET', '/points/v1/users/' . $member ) ) );
wp_set_current_user( 0 );

// ---- upgrade: legacy on, accounts untouched; a test build's account connectors cleaned up
$direct = cx_user( 'cxdirect' );
( new WP_User( $direct ) )->add_cap( Connectors::CAP_READ );
$conv  = cx_user( 'cxconv' );
( new WP_User( $conv ) )->add_cap( Connectors::CAP_LOOKUP );
$raw            = get_option( Connectors::OPTION );
$raw['c900']    = array( 'id' => 'c900', 'name' => 'Default', 'enabled' => true, 'user_id' => $conv, 'scopes' => array( 'points:read' ), 'granted' => array( Connectors::CAP_LOOKUP ), 'source' => 'migrated' );
$raw['c901']    = array( 'id' => 'c901', 'name' => 'Kept', 'enabled' => true, 'user_id' => $plain, 'scopes' => array( 'points:read' ), 'granted' => array(), 'source' => 'manual' );
update_option( Connectors::OPTION, $raw, false );
update_option( Connectors::LOG_PREFIX . 'c900', array( array( time(), 'GET', '/x', 200, '', 1 ) ), false );
$refused = cx_user( 'cxrefused', ApiRole::ROLE );
update_option( Connectors::RETIRED, array( $refused, 999999 ), true );
delete_option( Connectors::REVIEW );
delete_option( Connectors::LEGACY );
Connectors::upgrade();
$review = Connectors::review();
sort( $review );
$expect = array( $conv, $plain, $refused );
sort( $expect );
t_eq( 'upgrade: bound and refused accounts listed for review', $expect, $review );
t_eq( 'upgrade: review list not autoloaded', 'off', $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT autoload FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", Connectors::REVIEW ) ) );
wp_set_current_user( 1 );
$render_legacy = new ReflectionMethod( ConnectorsScreen::class, 'render_legacy' );
$render_legacy->setAccessible( true );
ob_start();
$render_legacy->invoke( null );
$legacy_html = (string) ob_get_clean();
t_ok( 'review accounts shown with the earlier rules', false !== strpos( $legacy_html, get_userdata( $refused )->user_login ) && false !== strpos( $legacy_html, 'notice-warning' ) );
wp_set_current_user( 0 );
t_eq( 'upgrade: legacy access on for an updated site', 'yes', get_option( Connectors::LEGACY ) );
t_ok( 'upgrade: converted connector removed, its log too', null === Connectors::get( 'c900' ) && false === get_option( Connectors::LOG_PREFIX . 'c900' ) );
clean_user_cache( $conv );
t_ok( 'upgrade: the capability it added is taken back', ! user_can( $conv, Connectors::CAP_LOOKUP ) );
$kept = get_option( Connectors::OPTION )['c901'] ?? array();
t_ok( 'upgrade: other connector kept, unbound, no key', 'Kept' === ( $kept['name'] ?? '' ) && ! isset( $kept['user_id'] ) && array() === $kept['keys'], $kept );
t_ok( 'upgrade: retired list removed', false === get_option( Connectors::RETIRED ) );
t_ok( 'upgrade: accounts keep their capabilities', user_can( $direct, Connectors::CAP_READ ) && user_can( $role_user, Connectors::CAP_READ ) );
t_eq( 'upgrade: real connector and its key untouched', 200, cx_key( $key, 'GET', '/points/v1/health' )->get_status() );
$count  = count( Connectors::all() );
$stored = get_option( Connectors::OPTION );
add_filter( 'pre_update_option_' . Connectors::OPTION, $cx_spy = static function ( $v ) { $GLOBALS['cx_rewrites'] = ( $GLOBALS['cx_rewrites'] ?? 0 ) + 1; return $v; } );
Connectors::upgrade();
remove_filter( 'pre_update_option_' . Connectors::OPTION, $cx_spy );
t_eq( 'upgrade twice: no change', $count, count( Connectors::all() ) );
t_eq( 'upgrade on current-format data: key list not written', 0, (int) ( $GLOBALS['cx_rewrites'] ?? 0 ) );
t_eq( 'upgrade on current-format data: key list unchanged', $stored, get_option( Connectors::OPTION ) );
t_ok( 'role has the lookup capability', get_role( ApiRole::ROLE )->has_cap( Connectors::CAP_LOOKUP ) );
Connectors::delete( 'c901' );

// ---- settings tab row and the admin page
wp_set_current_user( 1 );
update_option( 'moksafopoi_storeapi_enabled', 'no' );
ob_start();
\Moksafopoi\Settings\SettingsScreen::render_nav( 'main' );
t_ok( 'module off: connectors tab still shown', false !== strpos( (string) ob_get_clean(), 'moksafopoi-settings-connectors' ) );
ob_start();
ConnectorsScreen::render();
$off_page = (string) ob_get_clean();
t_ok( 'module off: page explains and offers to switch it on', false !== strpos( $off_page, 'name="do" value="enable"' ) && false !== strpos( $off_page, 'The store system API is off' ) );
t_ok( 'module off: no connector forms', false === strpos( $off_page, 'value="create"' ) && false === strpos( $off_page, 'name="legacy"' ) );
t_ok( 'module off: needs the module, not a permission', false === strpos( $off_page, 'not allowed' ) );

// admin-post and page requests while the module is off; back() exits, so the redirect is caught here.
$cx_post = static function ( array $post ): string {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = $post;
	$_REQUEST                  = $post;
	$stop                      = static function ( $location ) {
		throw new RuntimeException( (string) $location );
	};
	add_filter( 'wp_redirect', $stop, -1000 ); // Ahead of a catch-all redirect filter left by an earlier suite.
	$to = '';
	try {
		ConnectorsScreen::handle();
	} catch ( RuntimeException $e ) {
		$to = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $stop, -1000 );
	return $to;
};
$n_off = count( Connectors::all() );
$cx_post( array( 'do' => 'save', 'name' => 'Off save', 'scopes' => array( 'points:read' ), 'enabled' => '1', '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_save' ) ) );
t_eq( 'module off: save does nothing', $n_off, count( Connectors::all() ) );
$legacy_before = get_option( Connectors::LEGACY );
$cx_post( array( 'do' => 'legacy', 'legacy' => '1', '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_legacy' ) ) );
t_eq( 'module off: legacy switch untouched', $legacy_before, get_option( Connectors::LEGACY ) );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST                     = array( 'do' => 'create', 'name' => 'Off create', 'enabled' => '1', 'scopes' => array( 'points:read' ), '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_create' ) );
$_REQUEST                  = $_POST;
ConnectorsScreen::load();
t_eq( 'module off: create on the page does nothing', $n_off, count( Connectors::all() ) );
wp_set_current_user( $manager );
t_ok( 'module off: a shop manager has no connectors page', false === ConnectorsScreen::available() );
wp_set_current_user( 1 );
update_option( 'moksafopoi_ledger_enabled', 'no' );
delete_option( \Moksafopoi\Support\SettingsAudit::OPTION );
$to = $cx_post( array( 'do' => 'enable', '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_enable' ) ) );
t_ok( 'enable: store system API and ledger on', 'yes' === get_option( 'moksafopoi_storeapi_enabled' ) && 'yes' === get_option( 'moksafopoi_ledger_enabled' ), array( get_option( 'moksafopoi_storeapi_enabled' ), get_option( 'moksafopoi_ledger_enabled' ) ) );
t_ok( 'enable: back to the connectors page', false !== strpos( $to, 'moksafopoi-settings-connectors' ), $to );
$audit_keys = array_column( \Moksafopoi\Support\SettingsAudit::recent( 10 ), 'key' );
t_ok( 'enable: both switches in the settings audit log', in_array( 'moksafopoi_storeapi_enabled', $audit_keys, true ) && in_array( 'moksafopoi_ledger_enabled', $audit_keys, true ), \Moksafopoi\Support\SettingsAudit::recent( 10 ) );
$_POST    = array();
$_REQUEST = array();
unset( $_SERVER['REQUEST_METHOD'] );
update_option( 'moksafopoi_storeapi_enabled', 'yes' );
ob_start();
\Moksafopoi\Settings\SettingsScreen::render_nav( 'connectors' );
$nav = (string) ob_get_clean();
t_ok( 'tab row links to connectors', false !== strpos( $nav, 'page=moksafopoi-settings-connectors' ) && false !== strpos( $nav, 'aria-current="page"' ), substr( $nav, -400 ) );
wp_set_current_user( $manager );
ob_start();
\Moksafopoi\Settings\SettingsScreen::render_nav( 'main' );
t_ok( 'shop manager does not see the connectors tab', false === strpos( (string) ob_get_clean(), 'moksafopoi-settings-connectors' ) );
wp_set_current_user( 1 );
ob_start();
ConnectorsScreen::render();
$page = (string) ob_get_clean();
t_ok( 'page lists the connector and the last four only', false !== strpos( $page, 'ERP' ) && false !== strpos( $page, '…' . substr( $key, -4 ) ) && false === strpos( $page, substr( $key, 19 ) ) );
t_ok( 'page has nonces and no account picker', false !== strpos( $page, '_wpnonce' ) && false === strpos( $page, 'name="user_id"' ) );

// The page's own key requests: a new connector shows its key once.
$set_post = static function ( array $post ): void {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = $post;
	$_REQUEST                  = $post;
};
$set_post( array( 'do' => 'create', 'name' => '', 'enabled' => '1', 'scopes' => array( 'points:read', 'points:write' ), '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_create' ) ) );
$n_all = count( Connectors::all() );
ConnectorsScreen::load();
ob_start();
ConnectorsScreen::render();
$page = (string) ob_get_clean();
t_ok( 'create without a name: refused, nothing stored', $n_all === count( Connectors::all() ) && false !== strpos( $page, 'Give the connector a name.' ) );
t_ok( 'create without a name: the ticked write scope is shown again', 1 === preg_match( '/value="points:write"\s+checked/', $page ), substr( $page, (int) strpos( $page, 'points:write' ) - 120, 200 ) );
$set_post( array( 'do' => 'create', 'name' => 'Till RW', 'enabled' => '1', 'scopes' => array( 'points:read', 'points:write' ), '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_create' ) ) );
ConnectorsScreen::load();
$rw = null;
foreach ( Connectors::all() as $row ) {
	if ( 'Till RW' === $row['name'] ) {
		$rw = $row;
	}
}
t_eq( 'create with read and write: both stored', array( 'points:read', 'points:write' ), $rw['scopes'] ?? null );
ob_start();
ConnectorsScreen::render();
$page = (string) ob_get_clean();
t_ok( 'read and write: the key page lists both', false !== strpos( $page, 'This key can: Read balances and the ledger, Add or deduct points' ) );
Connectors::delete( (string) ( $rw['id'] ?? '' ) );
$wo = Connectors::save( array( 'name' => 'Write only', 'enabled' => true, 'scopes' => array( 'points:write' ) ) );
t_eq( 'write ticked without read: read brought along', array( 'points:read', 'points:write' ), $wo['scopes'] );
$lo = Connectors::save( array( 'name' => 'Lookup only', 'enabled' => true, 'scopes' => array( 'points:members:lookup' ) ) );
t_eq( 'lookup ticked without read: read brought along', array( 'points:read', 'points:members:lookup' ), $lo['scopes'] );
$none = Connectors::save( array( 'name' => 'No scope', 'enabled' => true, 'scopes' => array() ) );
t_eq( 'nothing ticked: nothing added', array(), $none['scopes'] );
foreach ( array( $wo, $lo, $none ) as $tmp ) {
	Connectors::delete( (string) $tmp['id'] );
}
$set_post( array( 'do' => 'create', 'name' => 'Till', 'enabled' => '1', 'scopes' => array( 'points:read' ), '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_create' ) ) );
ConnectorsScreen::load();
ob_start();
ConnectorsScreen::render();
$page = (string) ob_get_clean();
t_ok( 'create: the whole key is shown once', 1 === preg_match( '/mfpoi_[a-f0-9]{12}_[a-f0-9]{48}/', $page, $shown ), substr( $page, 0, 300 ) );
t_ok( 'create: the key page says what the key can do', false !== strpos( $page, 'This key can: Read balances and the ledger' ) );
t_ok( 'read only: hint to tick add or deduct', false !== strpos( $page, 'To let the outside system add or deduct points, tick' ) );
$till = null;
foreach ( Connectors::all() as $row ) {
	if ( 'Till' === $row['name'] ) {
		$till = $row;
	}
}
t_ok( 'create: connector and key stored', null !== $till && 1 === count( $till['keys'] ) );
t_eq( 'create: the shown key works', 200, cx_key( $shown[0], 'GET', '/points/v1/health' )->get_status() );
$set_post( array( 'do' => 'newkey', 'id' => $till['id'], 'mode' => 'now', '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_newkey' ) ) );
ConnectorsScreen::load();
ob_start();
ConnectorsScreen::render();
$page = (string) ob_get_clean();
t_ok( 'revoke at once without the confirm box: refused, key unchanged', false === strpos( $page, 'mfpoi_' ) && 200 === cx_key( $shown[0], 'GET', '/points/v1/health' )->get_status() );
$set_post( array( 'do' => 'newkey', 'id' => $till['id'], 'mode' => 'keep', '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_newkey' ) ) );
ConnectorsScreen::load();
$set_post( array( 'do' => 'newkey', 'id' => $till['id'], 'mode' => 'keep', '_wpnonce' => wp_create_nonce( ConnectorsScreen::ACTION . '_newkey' ) ) );
$ref = new ReflectionProperty( ConnectorsScreen::class, 'issued' );
$ref->setAccessible( true );
$ref->setValue( null, null );
ConnectorsScreen::load();
ob_start();
ConnectorsScreen::render();
$page = (string) ob_get_clean();
t_ok( 'a third key the normal way: refused on the page', false === strpos( $page, 'mfpoi_' ) && 2 === count( Connectors::get( (string) $till['id'] )['keys'] ) );
$_POST    = array();
$_REQUEST = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
$ref->setValue( null, null );
$err = new ReflectionProperty( ConnectorsScreen::class, 'error' );
$err->setAccessible( true );
$err->setValue( null, '' );
Connectors::delete( (string) $till['id'] );

// ---- uninstall
$snapshot = get_option( Connectors::OPTION );
$salt     = get_option( Connectors::SALT );
$probe    = cx_user( 'cxprobe' );
( new WP_User( $probe ) )->add_cap( Connectors::CAP_READ );
Connectors::uninstall();
t_ok( 'uninstall: options gone', false === get_option( Connectors::OPTION ) && false === get_option( Connectors::LEGACY ) && false === get_option( Connectors::SALT ) && false === get_option( 'moksafopoi_connector_used_' . $c['id'] ) );
clean_user_cache( $probe );
t_ok( 'uninstall: API capability removed from accounts', ! user_can( $probe, Connectors::CAP_READ ) );
// Put the site back for the suites that follow.
update_option( Connectors::OPTION, $snapshot, false );
update_option( Connectors::SALT, $salt, false );
update_option( Connectors::LEGACY, 'yes', true );
update_option( Connectors::VERSION, '3', true );
$ref = new ReflectionProperty( Connectors::class, 'cache' );
$ref->setAccessible( true );
$ref->setValue( null, null );
if ( null === $had_ssl ) {
	unset( $_SERVER['HTTPS'] );
} else {
	$_SERVER['HTTPS'] = $had_ssl;
}
wp_set_current_user( 0 );
