<?php
// Rate limits count each store-system API request once. A real HTTP request runs the route's permission
// callback a second time after dispatch (for the Allow header); that check must not take from the limits.
use Moksafopoi\Support\Connectors;

/** One request the way the HTTP server handles it: dispatch, then rest_post_dispatch (Allow header). */
function rc_req( string $method, string $route, array $headers = array(), array $params = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $method, $route );
	foreach ( $headers as $k => $v ) {
		$r->set_header( $k, $v );
	}
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	$res = rest_ensure_response( rest_do_request( $r ) );
	return apply_filters( 'rest_post_dispatch', $res, rest_get_server(), $r );
}
function rc_rl_key( string $kind, string $who ): string {
	return 'moksafopoi_api_rl_' . $kind . '_' . $who . '_' . gmdate( 'YmdHi' );
}
/** The limits count per clock minute: start a block early in a minute so it does not run into the next one. */
function rc_fresh_minute(): void {
	while ( (int) gmdate( 's' ) >= 50 ) {
		usleep( 250000 );
	}
}
function rc_fail_key( string $ip ): string {
	$m = new ReflectionMethod( Connectors::class, 'fail_key' );
	$m->setAccessible( true );
	return (string) $m->invoke( null, $ip );
}

$rc_snapshot = get_option( Connectors::OPTION );
$rc_salt     = get_option( Connectors::SALT );
$rc_seq      = get_option( Connectors::SEQ );
$rc_legacy   = get_option( Connectors::LEGACY );
$rc_last_leg = get_option( Connectors::LAST_PREFIX . '_legacy', null );
$rc_log_leg  = get_option( Connectors::LOG_PREFIX . '_legacy', null );
$rc_af_ips   = get_transient( 'moksafopoi_api_af_ips' );
$rc_had_ssl  = $_SERVER['HTTPS'] ?? null;
$rc_had_ip   = $_SERVER['REMOTE_ADDR'] ?? null;
$rc_ip       = '203.0.113.77';
$_SERVER['HTTPS'] = 'on';
wp_set_current_user( 0 );

t_section( 'store-system API: each request counts once' );
t_ok( 'the Allow header check is hooked', false !== has_filter( 'rest_post_dispatch', 'rest_send_allow_header' ) );

$rc_member = t_user( 'rcm' );
$rc_c      = Connectors::save( array( 'name' => 'Rate count', 'enabled' => true, 'scopes' => array( 'points:read', 'points:write' ) ) );
$rc_id     = (string) $rc_c['id'];
$rc_key    = (string) Connectors::issue_key( $rc_id, true )['key'];
$rc_auth   = array( 'Authorization' => 'Bearer ' . $rc_key );
$rc_bad    = 'mfpoi_000000000000_' . str_repeat( 'a', 48 );

// ---- failed key checks: FAIL_MAX failures answer 401, the next one 429
$_SERVER['REMOTE_ADDR'] = $rc_ip;
delete_transient( rc_fail_key( $rc_ip ) );
$rc_codes = array();
for ( $i = 0; $i < Connectors::FAIL_MAX; $i++ ) {
	$rc_codes[] = rc_req( 'GET', '/points/v1/health', array( 'Authorization' => 'Bearer ' . $rc_bad ) )->get_status();
}
t_eq( 'wrong key: the first ' . Connectors::FAIL_MAX . ' answers are 401', array( 401 ), array_values( array_unique( $rc_codes ) ) );
$rc_res = rc_req( 'GET', '/points/v1/health', array( 'Authorization' => 'Bearer ' . $rc_bad ) );
t_ok( 'wrong key: the next one is 429 with Retry-After', 429 === $rc_res->get_status() && (int) ( $rc_res->get_headers()['Retry-After'] ?? 0 ) >= 1, $rc_res->get_status() );
t_eq( 'wrong key: the right key still passes', 200, rc_req( 'GET', '/points/v1/health', $rc_auth )->get_status() );
delete_transient( rc_fail_key( $rc_ip ) );
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

// ---- calls with a key: one request takes one from its own limit
rc_fresh_minute();
delete_transient( rc_rl_key( 'read', $rc_id ) );
delete_transient( rc_rl_key( 'write', $rc_id ) );
for ( $i = 0; $i < 3; $i++ ) {
	rc_req( 'GET', '/points/v1/health', $rc_auth );
}
t_eq( 'key: three reads count three', 3, (int) get_transient( rc_rl_key( 'read', $rc_id ) ) );
$rc_res = rc_req( 'POST', '/points/v1/users/' . $rc_member . '/adjust', $rc_auth, array( 'points' => 5, 'reference' => 'rc-1', 'action' => 'earn' ) );
t_ok( 'key: the write is applied', 200 === $rc_res->get_status(), $rc_res->get_data() );
t_eq( 'key: one write counts one write', 1, (int) get_transient( rc_rl_key( 'write', $rc_id ) ) );
t_eq( 'key: the write takes nothing from reads', 3, (int) get_transient( rc_rl_key( 'read', $rc_id ) ) );

rc_fresh_minute();
set_transient( rc_rl_key( 'read', $rc_id ), 599, 120 );
t_eq( 'key: read 600 of the minute passes', 200, rc_req( 'GET', '/points/v1/health', $rc_auth )->get_status() );
t_eq( 'key: read 601 gets 429', 429, rc_req( 'GET', '/points/v1/health', $rc_auth )->get_status() );
delete_transient( rc_rl_key( 'read', $rc_id ) );
delete_transient( rc_rl_key( 'write', $rc_id ) );

// ---- the same request object dispatched twice in code counts once
rc_fresh_minute();
$rc_twice = new WP_REST_Request( 'GET', '/points/v1/health' );
$rc_twice->set_header( 'Authorization', 'Bearer ' . $rc_key );
rest_do_request( $rc_twice );
rest_do_request( $rc_twice );
t_eq( 'one request object, two dispatches: counts once', 1, (int) get_transient( rc_rl_key( 'read', $rc_id ) ) );
delete_transient( rc_rl_key( 'read', $rc_id ) );

// ---- the earlier way (signed-in API account, no key): also one each
update_option( Connectors::LEGACY, 'yes', true );
$rc_acct = (int) wp_insert_user(
	array(
		'user_login' => 'rcacct_' . wp_generate_password( 4, false ),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'rcacct' . wp_generate_password( 4, false ) . '@example.invalid',
		'role'       => 'shop_manager',
	)
);
wp_set_current_user( $rc_acct );
rc_fresh_minute();
delete_transient( rc_rl_key( 'read', (string) $rc_acct ) );
for ( $i = 0; $i < 3; $i++ ) {
	rc_req( 'GET', '/points/v1/health' );
}
t_eq( 'earlier way: three requests count three', 3, (int) get_transient( rc_rl_key( 'read', (string) $rc_acct ) ) );
delete_transient( rc_rl_key( 'read', (string) $rc_acct ) );

// ---- a check made in code without a request object counts each time
rc_fresh_minute();
\Moksafopoi\Modules\StoreApi\Module::can_use();
\Moksafopoi\Modules\StoreApi\Module::can_use();
t_eq( 'no request object: each check counts', 2, (int) get_transient( rc_rl_key( 'read', (string) $rc_acct ) ) );
delete_transient( rc_rl_key( 'read', (string) $rc_acct ) );
wp_set_current_user( 0 );

// Put the site back for the suites that follow.
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $rc_acct );
Connectors::delete( $rc_id );
delete_option( 'moksafopoi_connector_used_' . $rc_id );
foreach ( array( Connectors::LAST_PREFIX . '_legacy' => $rc_last_leg, Connectors::LOG_PREFIX . '_legacy' => $rc_log_leg ) as $rc_name => $rc_was ) {
	if ( null === $rc_was ) {
		delete_option( $rc_name );
	} else {
		update_option( $rc_name, $rc_was, false );
	}
}
if ( false === $rc_af_ips ) {
	delete_transient( 'moksafopoi_api_af_ips' );
} else {
	set_transient( 'moksafopoi_api_af_ips', $rc_af_ips, MINUTE_IN_SECONDS );
}
update_option( Connectors::OPTION, $rc_snapshot, false );
update_option( Connectors::SALT, $rc_salt, false );
if ( false === $rc_seq ) {
	delete_option( Connectors::SEQ );
} else {
	update_option( Connectors::SEQ, $rc_seq, false );
}
update_option( Connectors::LEGACY, $rc_legacy, true );
$rc_ref = new ReflectionProperty( Connectors::class, 'cache' );
$rc_ref->setAccessible( true );
$rc_ref->setValue( null, null );
foreach ( array( 'HTTPS' => $rc_had_ssl, 'REMOTE_ADDR' => $rc_had_ip ) as $rc_k => $rc_v ) {
	if ( null === $rc_v ) {
		unset( $_SERVER[ $rc_k ] );
	} else {
		$_SERVER[ $rc_k ] = $rc_v;
	}
}
