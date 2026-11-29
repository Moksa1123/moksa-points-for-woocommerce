<?php
use Moksafopoi\Api;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\Tiers;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\Migration\LegacyJob;
use Moksafopoi\Support\Migration\LegacyImporter;
use Moksafopoi\Support\Migration\LegacyHistory;
use Moksafopoi\Support\Migration\YithSource;

// ---------------------------------------------------------------- fake YITH (same functions / shapes)
$GLOBALS['FAKE_YITH_LOG'] = array();
if ( ! function_exists( 'ywpar_get_customer' ) ) {
	function ywpar_get_customer( $c ) { return (object) array( 'id' => (int) $c ); }
}
if ( ! function_exists( 'yith_points' ) ) {
	class Fake_Ywpar_Log {
		public function get_items( $args ) {
			$out = array();
			foreach ( $GLOBALS['FAKE_YITH_LOG'] as $row ) {
				if ( (int) $row['user_id'] === (int) $args['user_id'] ) {
					$out[] = $row;
				}
			}
			return $out;
		}
	}
	function yith_points() {
		static $o = null;
		if ( null === $o ) {
			$o             = new stdClass();
			$o->points_log = new Fake_Ywpar_Log();
		}
		return $o;
	}
}
function fy_log( int $uid, string $action, int $amount, int $days_ago, bool $cancelled, string $info = '', int $order = 0 ): void {
	static $id = 1000;
	++$id;
	$GLOBALS['FAKE_YITH_LOG'][] = array(
		'id'           => $id,
		'user_id'      => $uid,
		'action'       => $action,
		'order_id'     => $order,
		'amount'       => $amount,
		'date_earning' => wp_date( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
		'cancelled'    => $cancelled ? wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) : null,
		'description'  => 'desc ' . $action,
		'info'         => $info,
	);
}

update_option( 'ywpar_enable_expiration_point', 'yes' );
update_option( 'ywpar_days_before_expiration', array( 'number' => '365', 'time' => 'days' ) );
update_option( 'ywpar_enable_point_on_achieve_level_exp', 'yes' );
$lv = array();
foreach ( array( array( 'B1', 1000 ), array( 'B2', 100000 ), array( 'B3', 200000 ) ) as $l ) {
	$pid = wp_insert_post( array( 'post_type' => 'ywpar-level-badge', 'post_status' => 'publish', 'post_title' => $l[0] ) );
	update_post_meta( $pid, '_points_to_collect', array( 'from' => (string) $l[1], 'to' => (string) ( $l[1] * 2 - 1 ) ) );
	$lv[ $l[0] ] = $pid;
}
update_option( 'ywpar_points_on_levels', array( 'list' => array( array( 'points' => '2888', 'level' => (string) $lv['B2'] ), array( 'points' => '5888', 'level' => (string) $lv['B3'] ) ) ) );
update_option( Tiers::OPTION, wp_json_encode( array(
	array( 'key' => 'b1', 'label' => 'B1', 'threshold' => 1000, 'reward' => 0 ),
	array( 'key' => 'b2', 'label' => 'B2', 'threshold' => 100000, 'reward' => 2888 ),
	array( 'key' => 'b3', 'label' => 'B3', 'threshold' => 200000, 'reward' => 5888 ),
) ) );
update_option( LegacyImporter::OPT_REF_PREFIX, 'erp_ref:' );
update_option( 'moksafopoi_points_expire_months', 12 );

$admin = wp_insert_user( array( 'user_login' => 'imp_admin_' . wp_generate_password( 4, false ), 'user_pass' => wp_generate_password(), 'user_email' => 'ia' . wp_generate_password( 4, false ) . '@example.invalid', 'role' => 'administrator' ) );
wp_set_current_user( $admin );

// Member A
$a = t_user( 'ya' );
update_user_meta( $a, '_ywpar_user_total_points', '5000' );
update_user_meta( $a, '_ywpar_points_collected', '150000' );
update_user_meta( $a, '_ywpar_user_level', (string) $lv['B2'] );
update_user_meta( $a, 'ywpar_last_birthday_points', wp_date( 'Y' ) );
update_user_meta( $a, '_ywpar_extrapoint_counter', array( 'level_achieved' => array( 'levels' => array( 'levels' => array( $lv['B1'] ), 0 => $lv['B1'] ), 0 => $lv['B2'] ) ) );
fy_log( $a, 'order_completed', 3000, 400, true );
fy_log( $a, 'order_completed', 4000, 200, false, '', 77 );
fy_log( $a, 'order_completed', 2000, 10, false );
fy_log( $a, 'redeemed_points', -1000, 5, false, 'a:2:{i:0;s:22:"erp_ref:POS-1:redeem";s:6:"source";s:3:"erp";}' );
fy_log( $a, 'registration_exp', 2500, 500, true );
// Member B: nothing
$b = t_user( 'yb' );
// Member C: negative
$c = t_user( 'yc' );
update_user_meta( $c, '_ywpar_user_total_points', '-200' );
update_user_meta( $c, '_ywpar_points_collected', '1000' );
fy_log( $c, 'order_completed', 1000, 30, true );
// Member D: balance not explained by history
$d = t_user( 'yd' );
update_user_meta( $d, '_ywpar_user_total_points', '800' );
update_user_meta( $d, '_ywpar_points_collected', '800' );
fy_log( $d, 'order_completed', 300, 20, false );
// Member E: lot already past its 365 days but not yet expired there
$e = t_user( 'ye' );
update_user_meta( $e, '_ywpar_user_total_points', '100' );
update_user_meta( $e, '_ywpar_points_collected', '100' );
fy_log( $e, 'order_completed', 100, 370, false );

$src = new YithSource();
t_ok( 'fake YITH available', $src->available() );
t_eq( 'flatten nested levels', array( (int) $lv['B1'], (int) $lv['B2'] ), YithSource::flatten_ints( get_user_meta( $a, '_ywpar_extrapoint_counter', true )['level_achieved'] ) );
t_eq( 'expiry days', 365, $src->expiry_days() );

$imp  = LegacyJob::importer();
$plan = $imp->plan( $a );
t_eq( 'plan A lot count', 2, count( array_filter( $plan['rows'], fn( $r ) => '' !== $r['expires_at'] ) ) );
t_eq( 'plan A lots sum (FIFO spend from oldest)', 5000, array_sum( array_map( fn( $r ) => '' !== $r['expires_at'] ? $r['points'] : 0, $plan['rows'] ) ) );
t_eq( 'plan A first lot is 3000', 3000, $plan['rows'][2]['points'] ?? null );
t_eq( 'plan A refs found', array( 'POS-1:redeem' => -1000 ), $imp->references( $plan['history'] ) );
t_ok( 'plan B skipped', $imp->plan( $b )['skip'] );

// earned events must stay silent during import
$GLOBALS['earned_events'] = 0;
add_action( 'moksafopoi_points_earned', function () { ++$GLOBALS['earned_events']; } );

// ---- job: dry
$r = LegacyJob::start( 'dry', $admin );
t_ok( 'dry started', true === $r, $r );
t_ok( 'second start refused while running', is_wp_error( LegacyJob::start( 'dry', $admin ) ) );
for ( $i = 0; $i < 20 && 'running' === LegacyJob::current()['state']; $i++ ) { LegacyJob::run_page(); }
$dry = LegacyJob::current();
t_eq( 'dry done', 'done', $dry['state'] );
t_eq( 'dry members', 4, $dry['totals']['members'] );
t_eq( 'dry total balance', 5000 - 200 + 800 + 100, $dry['totals']['balance'] );
t_eq( 'dry wrote nothing', 0, Api::get_points( $a ) );

// apply refused without confirmation chain
t_ok( 'apply needs matching dry id', is_wp_error( LegacyJob::start( 'apply', $admin, 'wrong' ) ) );
$cust = t_user( 'notadmin' );
t_ok( 'customer cannot start', is_wp_error( LegacyJob::start( 'dry', $cust ) ) );

// ---- apply
$r = LegacyJob::start( 'apply', $admin, $dry['id'] );
t_ok( 'apply started', true === $r, $r );
t_ok( 'frozen during apply', LegacyJob::frozen() );
$rq = new WP_REST_Request( 'POST', '/points/v1/users/' . $a . '/adjust' ); $rq->set_param( 'points', -1 ); $rq->set_param( 'reference', 'during-import' ); $api = rest_do_request( $rq ); t_eq( 'store API busy while importing', 503, $api->get_status() );
for ( $i = 0; $i < 20 && 'running' === LegacyJob::current()['state']; $i++ ) { LegacyJob::run_page(); }
$job = LegacyJob::current();
t_eq( 'apply done (totals equal preview)', 'done', $job['state'] );
t_eq( 'no mismatches', 0, $job['totals']['mismatched'] );
t_ok( 'unfrozen after apply', ! LegacyJob::frozen() );
t_eq( 'no earned events fired by import', 0, $GLOBALS['earned_events'] );

t_eq( 'A balance', 5000, Api::get_points( $a ) );
t_eq( 'A tier basis', 150000, Tiers::basis( $a ) );
t_eq( 'C negative balance', -200, Api::get_points( $c ) );
t_eq( 'C tier basis', 1000, Tiers::basis( $c ) );
t_eq( 'D balance', 800, Api::get_points( $d ) );
t_eq( 'A history stored', 5, LegacyHistory::count( $a ) );
t_eq( 'A history newest first', 'registration_exp' === LegacyHistory::rows( $a )[0]['legacy_action'] || 'redeemed_points' === LegacyHistory::rows( $a )[0]['legacy_action'], true );
$lot = LedgerStore::row_for_ref( $a, 'legacy_import', 'yith:lot:' . $a . ':' . ( $GLOBALS['FAKE_YITH_LOG'][1]['id'] ) );
t_ok( 'lot row exists', null !== $lot );

// idempotent re-apply
$imp->apply( $imp->plan( $a ) );
t_eq( 'A balance unchanged after re-apply', 5000, Api::get_points( $a ) );

// tier bonus: B2 already paid there -> none; crossing B3 here -> paid
Ledger::record_once( $a, 60000, 'earn', 'spend_rule', 'ya-after' );
t_eq( 'only B3 bonus paid after switch', 5000 + 60000 + 5888, Api::get_points( $a ) );

// birthday this year already paid there
update_option( 'moksafopoi_birthday_bonus', 8888 );
update_option( 'moksafopoi_birthday_meta_key', 'yith_birthday' );
update_user_meta( $a, 'yith_birthday', wp_date( '1990-m-d' ) );
\Moksafopoi\Modules\EarnTriggers\Module::on_daily_birthday();
t_eq( 'birthday not paid twice this year', 5000 + 60000 + 5888, Api::get_points( $a ) );
delete_option( 'moksafopoi_birthday_bonus' );
delete_option( 'moksafopoi_birthday_meta_key' );

// signup marker
t_ok( 'signup recorded as already paid', null !== LedgerStore::row_for_ref( $a, 'signup', 'signup_' . $a ) );

// ERP retry of a reference booked in YITH
$dup = Api::adjust_detailed( $a, -1000, 'retry', 'ext:POS-1:redeem' );
t_eq( 'ERP retry of old reference = duplicate', 'duplicate', $dup['status'] );
$con = Api::adjust_detailed( $a, -999, 'retry', 'ext:POS-1:redeem' );
t_eq( 'same reference other points = conflict', 'conflict', $con['status'] );
$new = Api::adjust_detailed( $a, -10, 'case', 'ext:pos-1:redeem' );
t_eq( 'different case is a different reference', 'applied', $new['status'] );

// expiry: E's lot is past 365 days
\Moksafopoi\Modules\Ledger\Expiry::run();
t_eq( 'E lot expired by Moksa', 0, Api::get_points( $e ) );

// reconcile job
LegacyJob::start( 'reconcile', $admin );
for ( $i = 0; $i < 20 && 'running' === LegacyJob::current()['state']; $i++ ) { LegacyJob::run_page(); }
$rec = LegacyJob::current();
t_ok( 'reconcile flags A (points moved after switch) and E (expired)', $rec['totals']['mismatched'] >= 2, $rec['totals'] );

// undo
$r = LegacyJob::start( 'undo', $admin );
t_ok( 'undo started', true === $r, $r );
for ( $i = 0; $i < 20 && 'running' === LegacyJob::current()['state']; $i++ ) { LegacyJob::run_page(); }
t_eq( 'D back to 0', 0, Api::get_points( $d ) );
t_eq( 'C back to 0', 0, Api::get_points( $c ) );
t_eq( 'A keeps only post-switch rows', 60000 + 5888 - 10, Api::get_points( $a ) );
t_eq( 'A history removed', 0, LegacyHistory::count( $a ) );
t_ok( 'markers removed', null === LedgerStore::row_for_ref( $a, 'signup', 'signup_' . $a ) );

delete_option( Tiers::OPTION );
delete_option( 'moksafopoi_points_expire_months' );
wp_set_current_user( 0 );
