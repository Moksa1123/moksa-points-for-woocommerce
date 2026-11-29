<?php
use Moksafopoi\Api;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\StoreApi\Module as SA;
use Moksafopoi\Support\ApiRole;

function api_req( string $method, string $route, array $params = array(), array $headers = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $method, $route );
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	foreach ( $headers as $k => $v ) {
		$r->set_header( $k, $v );
	}
	return rest_do_request( $r );
}

ApiRole::install();
t_ok( 'api role exists', null !== get_role( ApiRole::ROLE ) );
$api_user = wp_insert_user( array( 'user_login' => 'erp_' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'erp' . wp_generate_password( 4, false ) . '@example.invalid', 'role' => ApiRole::ROLE ) );
$cust     = t_user( 'apic' );
$m        = t_user( 'apim' );
update_user_meta( $m, 'billing_phone', '0912-345-678' );

// permissions
wp_set_current_user( $cust );
t_eq( 'customer cannot read', 403, api_req( 'GET', '/points/v1/users/' . $m )->get_status() );
wp_set_current_user( 0 );
t_eq( 'guest cannot read', 401, api_req( 'GET', '/points/v1/users/' . $m )->get_status() );
wp_set_current_user( $api_user );
t_eq( 'api role can read', 200, api_req( 'GET', '/points/v1/users/' . $m )->get_status() );
$res = api_req( 'POST', '/points/v1/users/' . $m . '/adjust', array( 'points' => 500, 'reference' => 'INV-1', 'action' => 'earn' ) );
t_eq( 'api role can write', 200, $res->get_status() );

// idempotency header
$res = api_req( 'POST', '/points/v1/users/' . $m . '/adjust', array( 'points' => -100, 'action' => 'redeem' ), array( 'Idempotency-Key' => 'POS-9:redeem' ) );
t_eq( 'Idempotency-Key header accepted', 200, $res->get_status() );
$res = api_req( 'POST', '/points/v1/users/' . $m . '/adjust', array( 'points' => -100, 'action' => 'redeem' ), array( 'Idempotency-Key' => 'POS-9:redeem' ) );
t_ok( 'header replay is duplicate', true === ( $res->get_data()['duplicate'] ?? false ), $res->get_data() );
$res = api_req( 'POST', '/points/v1/users/' . $m . '/adjust', array( 'points' => -1, 'reference' => 'A' ), array( 'Idempotency-Key' => 'B' ) );
t_eq( 'header and reference differ = 400', 400, $res->get_status() );
$res = api_req( 'POST', '/points/v1/users/' . $m . '/adjust', array( 'points' => -1 ) );
t_eq( 'no reference at all = 400', 400, $res->get_status() );

// summary shape
$d = api_req( 'GET', '/points/v1/users/' . $m )->get_data();
t_ok( 'summary has schema + next_tier + expiring keys', 1 === $d['schema'] && array_key_exists( 'next_tier', $d ) && array_key_exists( 'expiring', $d ) && 400 === $d['points'], $d );

// history with legacy
update_user_meta( $m, \Moksafopoi\Support\Migration\LegacyHistory::META, wp_slash( wp_json_encode( array( array( 'd' => '2025-01-01 00:00:00', 'p' => 100, 't' => 'earn', 'a' => 'order_completed', 'o' => 5, 'n' => 'old' ), array( 'd' => '2024-01-01 00:00:00', 'p' => 50, 't' => 'earn', 'a' => 'birthday_exp', 'o' => 0, 'n' => 'older' ) ) ) ) );
$h = api_req( 'GET', '/points/v1/users/' . $m . '/history', array( 'per_page' => 2, 'page' => 1, 'include_legacy' => true ) )->get_data();
t_ok( 'page1: own rows', 2 === count( $h['items'] ) && false === $h['items'][0]['legacy'] && $h['has_more'], $h );
$h = api_req( 'GET', '/points/v1/users/' . $m . '/history', array( 'per_page' => 2, 'page' => 2, 'include_legacy' => true ) )->get_data();
t_ok( 'page2: legacy rows', 2 === count( $h['items'] ) && true === $h['items'][0]['legacy'] && 'order_completed' === $h['items'][0]['legacy_action'] && ! $h['has_more'], $h );
$h = api_req( 'GET', '/points/v1/users/' . $m . '/history', array( 'per_page' => 2, 'page' => 2 ) )->get_data();
t_eq( 'without include_legacy: none', 0, count( $h['items'] ) );

// member lookup
$u = get_userdata( $m );
$r = api_req( 'GET', '/points/v1/members', array( 'email' => $u->user_email ) );
t_eq( 'lookup by email', $m, $r->get_data()['user_id'] ?? 0 );
t_eq( 'phone not searched built-in = 404', 404, api_req( 'GET', '/points/v1/members', array( 'phone' => '0912345678' ) )->get_status() );
add_filter( 'moksafopoi_resolve_member', function ( $id, $kind, $v ) use ( $m ) { return 'phone' === $kind && '0912345678' === $v ? $m : $id; }, 10, 3 );
t_eq( 'phone via resolve_member filter', $m, api_req( 'GET', '/points/v1/members', array( 'phone' => '0912345678' ) )->get_data()['user_id'] ?? 0 );
t_eq( 'lookup unknown = 404', 404, api_req( 'GET', '/points/v1/members', array( 'email' => 'nobody@example.invalid' ) )->get_status() );
t_eq( 'two identifiers = 400', 400, api_req( 'GET', '/points/v1/members', array( 'email' => $u->user_email, 'phone' => '0912345678' ) )->get_status() );
t_eq( 'line without Moksa for LINE = 501', 501, api_req( 'GET', '/points/v1/members', array( 'line_user_id' => 'U' . str_repeat( 'a', 32 ) ) )->get_status() );
add_filter( 'mofoline_user_by_line_id', function ( $id, $line ) use ( $m ) { return 'U' . str_repeat( 'a', 32 ) === $line ? $m : 0; }, 10, 2 );
t_eq( 'line lookup via Moksa for LINE', $m, api_req( 'GET', '/points/v1/members', array( 'line_user_id' => 'U' . str_repeat( 'a', 32 ) ) )->get_data()['user_id'] ?? 0 );
t_eq( 'bad line id rejected', 400, api_req( 'GET', '/points/v1/members', array( 'line_user_id' => 'xyz' ) )->get_status() );
set_transient( 'moksafopoi_api_rl_lookup_' . $api_user . '_' . gmdate( 'YmdHi' ), 60, 120 );
t_eq( 'lookup rate limited', 429, api_req( 'GET', '/points/v1/members', array( 'email' => $u->user_email ) )->get_status() );

// ledger sync
$all = api_req( 'GET', '/points/v1/ledger', array( 'since_id' => 0, 'limit' => 500 ) )->get_data();
t_ok( 'ledger returns rows oldest first', count( $all['items'] ) > 2 && $all['items'][0]['id'] < $all['items'][1]['id'], count( $all['items'] ) );
$mid  = $all['items'][ count( $all['items'] ) - 2 ]['id'];
$tail = api_req( 'GET', '/points/v1/ledger', array( 'since_id' => $mid, 'limit' => 500 ) )->get_data();
t_eq( 'since_id returns only newer', 1, count( $tail['items'] ) );
t_ok( 'ledger has no markers', array() === array_filter( $all['items'], fn( $i ) => 'marker' === $i['type'] ) );
t_eq( 'schema endpoint', 1, api_req( 'GET', '/points/v1/schema' )->get_data()['schema'] ?? 0 );

// IP allow-list
update_option( 'moksafopoi_store_api_ips', '203.0.113.10' );
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
t_eq( 'address not allowed', 403, api_req( 'GET', '/points/v1/users/' . $m )->get_status() );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
t_eq( 'allowed address', 200, api_req( 'GET', '/points/v1/users/' . $m )->get_status() );
delete_option( 'moksafopoi_store_api_ips' );
wp_set_current_user( 0 );

// hooks
$entries = array();
add_action( 'moksafopoi_ledger_entry_created', function ( $e ) use ( &$entries ) { $entries[] = $e; } );
Ledger::record_once( $m, 7, 'earn', 'spend_rule', 'hook-1' );
t_ok( 'ledger_entry_created fired with id and schema', 1 === count( $entries ) && $entries[0]['id'] > 0 && 1 === $entries[0]['schema'] && 7 === $entries[0]['points'], $entries );
$tiers = array();
add_action( 'moksafopoi_tier_changed', function ( $uid, $from, $to ) use ( &$tiers ) { $tiers[] = array( $from['key'] ?? null, $to['key'] ?? null ); }, 10, 3 );
update_option( \Moksafopoi\Support\Tiers::OPTION, wp_json_encode( array( array( 'key' => 'base', 'label' => 'Base', 'threshold' => 0 ), array( 'key' => 'gold', 'label' => 'Gold', 'threshold' => 1000 ) ) ) );
$tu = t_user( 'tch' );
Ledger::record_once( $tu, 1200, 'earn', 'spend_rule', 'tch-1' );
Ledger::record_once( $tu, -500, 'earn_clawback', 'earn_clawback', 'tch-2' );
t_eq( 'tier_changed up then down', array( array( 'base', 'gold' ), array( 'gold', 'base' ) ), $tiers );
delete_option( \Moksafopoi\Support\Tiers::OPTION );

// webhooks
update_option( 'moksafopoi_webhooks_enabled', 'yes' );
update_option( 'moksafopoi_webhook_url', 'https://hooks.example.com/in' );
delete_option( 'moksafopoi_webhook_secret' );
$sent = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$sent ) {
	$sent[] = array( 'url' => $url, 'args' => $args );
	return array( 'response' => array( 'code' => 500, 'message' => 'err' ), 'body' => '', 'headers' => array(), 'cookies' => array() );
}, 10, 3 );
\Moksafopoi\Modules\Webhooks\Module::deliver( 'points_earned', array( 'event_id' => 'e1', 'x' => 1 ) );
t_eq( 'no secret: nothing sent', 0, count( $sent ) );
update_option( 'moksafopoi_webhook_secret', str_repeat( 'k', 40 ) );
\Moksafopoi\Modules\Webhooks\Module::deliver( 'points_earned', array( 'event_id' => 'e2', 'x' => 1 ) );
t_eq( 'with secret: sent', 1, count( $sent ) );
$h = $sent[0]['args']['headers'];
preg_match( '/^t=(\d+),v1=([0-9a-f]{64})$/', $h['X-Moksafopoi-Signature-V2'], $mm );
t_ok( 'v2 signature verifies over time.body', isset( $mm[2] ) && hash_equals( hash_hmac( 'sha256', $mm[1] . '.' . $sent[0]['args']['body'], str_repeat( 'k', 40 ) ), $mm[2] ), $h );
t_eq( 'event id header', 'e2', $h['X-Moksafopoi-Event-Id'] );
t_ok( 'retry scheduled after 500', false !== wp_next_scheduled( 'moksafopoi_webhook_send', array( 'points_earned', array( 'event_id' => 'e2', 'x' => 1 ), 1 ) ) );
delete_option( 'moksafopoi_webhook_url' );

// LINE
$lu = t_user( 'line' );
update_user_meta( $lu, 'mofoline_user_id', 'U' . str_repeat( 'b', 32 ) );
t_eq( 'line id from Moksa for LINE meta', 'U' . str_repeat( 'b', 32 ), \Moksafopoi\Modules\LineNotify\Module::line_id( $lu ) );
update_user_meta( $lu, 'mofoline_user_id', 'not-a-line-id' );
t_eq( 'invalid line id treated as unlinked', '', \Moksafopoi\Modules\LineNotify\Module::line_id( $lu ) );
update_option( 'moksafopoi_line_link_bonus', 300 );
do_action( 'mofoline_user_linked', $lu, 'U' . str_repeat( 'c', 32 ) );
do_action( 'mofoline_user_linked', $lu, 'U' . str_repeat( 'd', 32 ) );
t_eq( 'line link bonus once', 300, Api::get_points( $lu ) );
delete_option( 'moksafopoi_line_link_bonus' );

// date_iso carries the offset
$h = api_req( 'GET', '/points/v1/users/' . $m . '/history', array( 'per_page' => 100, 'include_legacy' => true ) );
wp_set_current_user( $api_user );
$h = api_req( 'GET', '/points/v1/users/' . $m . '/history', array( 'per_page' => 100, 'include_legacy' => true ) )->get_data();
$last = end( $h['items'] );
t_ok( 'date_iso on own and legacy rows', '+00:00' === substr( $h['items'][0]['date_iso'], -6 ) && '2024-01-01T00:00:00+00:00' === $last['date_iso'], array( $h['items'][0]['date_iso'], $last['date_iso'] ) );
wp_set_current_user( 0 );

// action carried on history rows booked through adjust
wp_set_current_user( $api_user );
api_req( 'POST', '/points/v1/users/' . $m . '/adjust', array( 'points' => -5, 'reference' => 'ACT-1', 'action' => 'redeem' ) );
$h = api_req( 'GET', '/points/v1/users/' . $m . '/history', array( 'per_page' => 1 ) )->get_data();
t_eq( 'history row carries action', 'redeem', $h['items'][0]['action'] ?? null );
$l = api_req( 'GET', '/points/v1/ledger', array( 'since_id' => 0, 'limit' => 500 ) )->get_data();
$last = end( $l['items'] );
t_eq( 'ledger row carries action', 'redeem', $last['action'] ?? null );
wp_set_current_user( 0 );
