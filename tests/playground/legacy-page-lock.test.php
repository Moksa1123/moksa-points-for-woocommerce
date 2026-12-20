<?php
// Import job: one runner per page (page lock), stopped jobs stay stopped, a busy page never stalls the job.
// Uses the fake YITH source defined by the YITH import suite (runs earlier in name order).
use Moksafopoi\Support\Migration\LegacyJob;

$lk_admin = t_user( 'pagelock_admin' );
( new WP_User( $lk_admin ) )->set_role( 'administrator' );
( new WP_User( $lk_admin ) )->add_cap( 'manage_woocommerce' );

// Enough members for several pages.
for ( $i = 0; $i < 120; $i++ ) {
	$u = t_user( 'pagelock_m' . $i );
	update_user_meta( $u, '_ywpar_user_total_points', '10' );
}

if ( ! class_exists( 'WP_Upgrader', false ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

$r = LegacyJob::start( 'dry', $lk_admin );
t_ok( 'pagelock: dry started', true === $r, $r );
wp_clear_scheduled_hook( LegacyJob::CRON_HOOK );

// Another runner holds the page: this one does nothing but keeps a next run scheduled.
t_ok( 'pagelock: test takes the page lock', WP_Upgrader::create_lock( 'moksafopoi_legacy_page', 120 ) );
LegacyJob::run_page();
t_eq( 'pagelock: page unchanged while locked', 1, (int) LegacyJob::current()['page'] );
t_eq( 'pagelock: members unchanged while locked', 0, (int) LegacyJob::current()['totals']['members'] );
t_ok( 'pagelock: next run kept scheduled', false !== wp_next_scheduled( LegacyJob::CRON_HOOK ) );
WP_Upgrader::release_lock( 'moksafopoi_legacy_page' );

// Lock free: the page runs, and the lock is released afterwards.
LegacyJob::run_page();
t_eq( 'pagelock: page advanced after release', 2, (int) LegacyJob::current()['page'] );
t_ok( 'pagelock: lock released after the page', false === get_option( 'moksafopoi_legacy_page.lock', false ) );

// An expired lock (a runner that died) does not block for ever.
update_option( 'moksafopoi_legacy_page.lock', time() - 500, false );
LegacyJob::run_page();
t_eq( 'pagelock: expired lock taken over', 3, (int) LegacyJob::current()['page'] );

// A job stopped by another runner stays stopped: run_page does not write it back.
$job          = LegacyJob::current();
$job['state'] = 'stopped';
update_option( LegacyJob::OPTION, $job, false );
LegacyJob::run_page();
t_eq( 'pagelock: stopped job left stopped', 'stopped', LegacyJob::current()['state'] );
t_eq( 'pagelock: stopped job page unchanged', 3, (int) LegacyJob::current()['page'] );
t_ok( 'pagelock: lock released when nothing to do', false === get_option( 'moksafopoi_legacy_page.lock', false ) );

// Stopped while a page runs: the page's result is not written back over the stop.
$job          = LegacyJob::current();
$job['state'] = 'running';
update_option( LegacyJob::OPTION, $job, false );
$stop = static function ( $ids ) {
	$j          = LegacyJob::current();
	$j['state'] = 'stopped';
	update_option( LegacyJob::OPTION, $j, false );
	return $ids;
};
add_filter( 'moksafopoi_legacy_source', $stop_source = static function ( $source ) use ( $stop ) {
	$stop( array() );
	return $source;
} );
LegacyJob::run_page();
remove_filter( 'moksafopoi_legacy_source', $stop_source );
t_eq( 'pagelock: stop during a page wins', 'stopped', LegacyJob::current()['state'] );
t_eq( 'pagelock: page not advanced over the stop', 3, (int) LegacyJob::current()['page'] );

// A new job started while a page of the old one ran: the old runner does not write over it.
$job          = LegacyJob::current();
$job['state'] = 'running';
update_option( LegacyJob::OPTION, $job, false );
add_filter( 'moksafopoi_legacy_source', $swap = static function ( $source ) {
	$j       = LegacyJob::current();
	$j['id'] = 'another-job';
	update_option( LegacyJob::OPTION, $j, false );
	return $source;
} );
LegacyJob::run_page();
remove_filter( 'moksafopoi_legacy_source', $swap );
t_eq( 'pagelock: newer job kept', 'another-job', LegacyJob::current()['id'] );
t_eq( 'pagelock: newer job page untouched', 3, (int) LegacyJob::current()['page'] );

// The lock lapsed and another runner took it: this runner stops, writes nothing, and leaves that lock in place.
$job       = LegacyJob::current();
$job['id'] = 'lapse-job';
update_option( LegacyJob::OPTION, $job, false );
add_filter( 'moksafopoi_legacy_source', $lapse = static function ( $source ) {
	update_option( 'moksafopoi_legacy_page.lock', '12345', false );
	return $source;
} );
LegacyJob::run_page();
remove_filter( 'moksafopoi_legacy_source', $lapse );
t_eq( 'pagelock: lapsed holder wrote no page', 3, (int) LegacyJob::current()['page'] );
wp_cache_delete( 'moksafopoi_legacy_page.lock', 'options' );
t_eq( 'pagelock: the other runner\'s lock left alone', '12345', (string) get_option( 'moksafopoi_legacy_page.lock', '' ) );
delete_option( 'moksafopoi_legacy_page.lock' );

// Totals: a plain run and a run where a second runner tries every page while the first holds it are equal.
$lk_dry = static function ( bool $contend ) use ( $lk_admin ): array {
	WP_Upgrader::release_lock( 'moksafopoi_legacy_job' );
	$r = LegacyJob::start( 'dry', $lk_admin );
	t_ok( 'pagelock: dry started (' . ( $contend ? 'contended' : 'plain' ) . ')', true === $r, $r );
	for ( $i = 0; $i < 40 && 'running' === LegacyJob::current()['state']; $i++ ) {
		if ( $contend ) {
			WP_Upgrader::create_lock( 'moksafopoi_legacy_page', 120 );
			LegacyJob::run_page(); // the second runner: steps aside
			WP_Upgrader::release_lock( 'moksafopoi_legacy_page' );
		}
		LegacyJob::run_page();
	}
	return LegacyJob::current();
};
$plain = $lk_dry( false );
$cont  = $lk_dry( true );
t_eq( 'pagelock: plain dry finished', 'done', $plain['state'] );
t_eq( 'pagelock: contended dry finished', 'done', $cont['state'] );
t_eq( 'pagelock: same members', $plain['totals']['members'], $cont['totals']['members'] );
t_eq( 'pagelock: same hash', $plain['totals']['hash'], $cont['totals']['hash'] );
t_eq( 'pagelock: same last page', $plain['page'], $cont['page'] );
t_ok( 'pagelock: all lock options gone', false === get_option( 'moksafopoi_legacy_page.lock', false ) && false === get_option( 'moksafopoi_legacy_job.lock', false ) );
