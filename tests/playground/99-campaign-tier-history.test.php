<?php
// Campaigns: which one ranks first and when it ends for repeating campaigns, daily windows past
// midnight; the tier is reported only with the tier module on; customer history carries date_iso.
use Moksafopoi\Modules\Campaign\Campaigns;
use Moksafopoi\Modules\Ledger\Ledger;

$cw_tz_before = get_option( 'timezone_string' );
$cw_campaigns = get_option( Campaigns::OPTION, '' );
update_option( 'timezone_string', 'Asia/Taipei' );
$cw_tz = new DateTimeZone( 'Asia/Taipei' );
$cw_at = static function ( string $local ) use ( $cw_tz ): int {
	return ( new DateTimeImmutable( $local, $cw_tz ) )->getTimestamp();
};
$cw_set = static function ( array $rows ): void {
	update_option( Campaigns::OPTION, wp_json_encode( $rows ) );
};
$cw_row = static function ( string $id, array $extra ): array {
	return array_merge(
		array(
			'id'                  => $id,
			'name'                => $id,
			'start'               => 0,
			'end'                 => 0,
			'points_mult'         => 2,
			'commission_mult'     => 1,
			'member_discount_pct' => 0,
			'enabled'             => true,
			'recurrence'          => 'none',
			'days'                => array(),
			'time_start'          => '',
			'time_end'            => '',
		),
		$extra
	);
};
$cw_every_day = array( '0', '1', '2', '3', '4', '5', '6' );

t_section( 'an every-day campaign does not outrank a one-off ending sooner' );
$cw_set(
	array(
		$cw_row( 'daily2', array( 'recurrence' => 'weekly', 'days' => $cw_every_day ) ),
		$cw_row( 'flash3', array( 'points_mult' => 3, 'start' => $cw_at( '2026-12-15 00:00' ), 'end' => $cw_at( '2026-12-17 12:00' ) ) ),
	)
);
$a = Campaigns::active( $cw_at( '2026-12-16 10:00' ) );
t_eq( 'one-off 3x wins over every-day 2x', 'flash3', $a['id'] ?? '' );
t_eq( 'its end is the one-off end', $cw_at( '2026-12-17 12:00' ), $a['ends_at'] ?? -1 );
$a = Campaigns::active( $cw_at( '2026-12-18 10:00' ) );
t_eq( 'after the one-off ends the every-day campaign runs', 'daily2', $a['id'] ?? '' );
t_eq( 'every-day without an outer end is open-ended', 0, $a['ends_at'] ?? -1 );
$cw_set( array( $cw_row( 'daily2', array( 'recurrence' => 'weekly', 'days' => $cw_every_day, 'end' => $cw_at( '2027-01-31 23:59:59' ) ) ) ) );
$a = Campaigns::active( $cw_at( '2026-12-18 10:00' ) );
t_eq( 'every-day with an outer end counts down to it', $cw_at( '2027-01-31 23:59:59' ), $a['ends_at'] ?? -1 );

t_section( 'weekend countdown reaches Sunday night' );
$cw_set( array( $cw_row( 'weekend', array( 'recurrence' => 'weekly', 'days' => array( '6', '0' ) ) ) ) );
$a = Campaigns::active( $cw_at( '2026-12-19 15:00' ) );
t_eq( 'Saturday afternoon: weekend campaign active', 'weekend', $a['id'] ?? '' );
t_eq( 'Saturday: ends Sunday 23:59:59', $cw_at( '2026-12-20 23:59:59' ), $a['ends_at'] ?? -1 );
$a = Campaigns::active( $cw_at( '2026-12-20 09:00' ) );
t_eq( 'Sunday: same end', $cw_at( '2026-12-20 23:59:59' ), $a['ends_at'] ?? -1 );
t_eq( 'Monday: not active', null, Campaigns::active( $cw_at( '2026-12-21 09:00' ) ) );

t_section( 'an evening window still ends tonight' );
$cw_set( array( $cw_row( 'evening', array( 'recurrence' => 'weekly', 'days' => $cw_every_day, 'time_start' => '18:00', 'time_end' => '22:00' ) ) ) );
$a = Campaigns::active( $cw_at( '2026-12-16 19:00' ) );
t_eq( 'evening 18:00–22:00 ends 22:00:59', $cw_at( '2026-12-16 22:00:59' ), $a['ends_at'] ?? -1 );
t_eq( 'evening: 22:30 not active', null, Campaigns::active( $cw_at( '2026-12-16 22:30' ) ) );

t_section( 'a daily window past midnight runs into the next day' );
t_eq( 'daily_window 22:00–02:00 is overnight', array( '22:00', '02:00', true ), Campaigns::daily_window( '22:00', '02:00' ) );
t_eq( 'daily_window equal times = whole day', array( '00:00', '23:59', false ), Campaigns::daily_window( '10:00', '10:00' ) );
t_eq( 'daily_window blank end = until 23:59', array( '20:00', '23:59', false ), Campaigns::daily_window( '20:00', '' ) );
t_eq( 'daily_window blank = whole day', array( '00:00', '23:59', false ), Campaigns::daily_window( '', '' ) );
$cw_set( array( $cw_row( 'night', array( 'recurrence' => 'weekly', 'days' => array( '6' ), 'time_start' => '22:00', 'time_end' => '02:00' ) ) ) );
$a = Campaigns::active( $cw_at( '2026-12-19 23:30' ) );
t_eq( 'Saturday 23:30 active', 'night', $a['id'] ?? '' );
t_eq( 'ends Sunday 02:00:59', $cw_at( '2026-12-20 02:00:59' ), $a['ends_at'] ?? -1 );
$a = Campaigns::active( $cw_at( '2026-12-20 01:30' ) );
t_eq( 'Sunday 01:30 still active (started Saturday)', 'night', $a['id'] ?? '' );
t_eq( 'Sunday 02:30 not active', null, Campaigns::active( $cw_at( '2026-12-20 02:30' ) ) );
t_eq( 'Saturday 21:59 not active', null, Campaigns::active( $cw_at( '2026-12-19 21:59' ) ) );
t_eq( 'Saturday 01:30 not active (Friday not selected)', null, Campaigns::active( $cw_at( '2026-12-19 01:30' ) ) );
t_eq( 'Sunday 23:00 not active (Sunday not selected)', null, Campaigns::active( $cw_at( '2026-12-20 23:00' ) ) );
$cw_set( array( $cw_row( 'nightly', array( 'recurrence' => 'weekly', 'days' => $cw_every_day, 'time_start' => '22:00', 'time_end' => '02:00' ) ) ) );
$a = Campaigns::active( $cw_at( '2026-12-16 23:00' ) );
t_eq( 'every night 22:00–02:00 ends at 02:00:59 next day', $cw_at( '2026-12-17 02:00:59' ), $a['ends_at'] ?? -1 );
$cw_set( array( $cw_row( 'chain', array( 'recurrence' => 'weekly', 'days' => $cw_every_day, 'time_start' => '10:00', 'time_end' => '09:59' ) ) ) );
$a = Campaigns::active( $cw_at( '2026-12-16 12:00' ) );
t_eq( 'every day 10:00–09:59 (end meets next start) is one open-ended run', 0, $a['ends_at'] ?? -1 );
$cw_set( array( $cw_row( 'allday',array( 'recurrence' => 'weekly', 'days' => array( '3' ), 'time_start' => '10:00', 'time_end' => '10:00' ) ) ) );
t_eq( 'equal times run the whole day (03:00)', 'allday', Campaigns::active( $cw_at( '2026-12-16 03:00' ) )['id'] ?? '' );

$cw_fmt = new ReflectionMethod( 'Moksafopoi\Modules\Campaign\Screen', 'fmt_schedule' );
$cw_txt = (string) $cw_fmt->invoke( null, $cw_row( 'n', array( 'recurrence' => 'weekly', 'days' => array( '6' ), 'time_start' => '22:00', 'time_end' => '02:00' ) ) );
t_ok( 'admin list shows 22:00 and 02:00', false !== strpos( $cw_txt, '22:00' ) && false !== strpos( $cw_txt, '02:00' ), $cw_txt );
t_ok( 'admin list does not show 23:59 for an overnight window', false === strpos( $cw_txt, '23:59' ), $cw_txt );
$cw_txt = (string) $cw_fmt->invoke( null, $cw_row( 'e', array( 'recurrence' => 'weekly', 'days' => array( '6' ), 'time_start' => '10:00', 'time_end' => '10:00' ) ) );
t_ok( 'admin list shows equal times as the whole day', false !== strpos( $cw_txt, '00:00–23:59' ), $cw_txt );

t_section( 'a clock change at midnight does not cut an every-day run' );
update_option( 'timezone_string', 'America/Santiago' );
$cw_cl   = new DateTimeZone( 'America/Santiago' );
$cw_cl_t = static function ( string $local ) use ( $cw_cl ): int {
	return ( new DateTimeImmutable( $local, $cw_cl ) )->getTimestamp();
};
$cw_set( array( $cw_row( 'daily2', array( 'recurrence' => 'weekly', 'days' => $cw_every_day ) ) ) );
t_eq( 'every day, whole day, Santiago: open-ended', 0, Campaigns::active( $cw_cl_t( '2027-03-10 12:00' ) )['ends_at'] ?? -1 );
t_eq( 'every day, whole day, Santiago, explicit 00:00–23:59: open-ended', 0, ( function () use ( $cw_set, $cw_row, $cw_every_day, $cw_cl_t ) {
	$cw_set( array( $cw_row( 'daily3', array( 'recurrence' => 'weekly', 'days' => $cw_every_day, 'time_start' => '00:00', 'time_end' => '23:59' ) ) ) );
	return Campaigns::active( $cw_cl_t( '2027-03-10 12:00' ) )['ends_at'] ?? -1;
} )() );

update_option( Campaigns::OPTION, $cw_campaigns );
update_option( 'timezone_string', $cw_tz_before );

t_section( 'tier only when the tier module is on' );
$cw_tier_before = get_option( 'moksafopoi_tierladder_enabled', 'no' );
$cw_u           = t_user( 'cwtier' );
Ledger::record_once( $cw_u, 1500, 'earn', 'spend_rule', 'cw-tier-' . $cw_u );
wp_set_current_user( $cw_u );
update_option( 'moksafopoi_tierladder_enabled', 'no' );
$me = \Moksafopoi\Modules\RestApi\Module::get_me()->get_data();
t_ok( 'module off: /me has no tier', ! isset( $me['tier'] ), $me );
$sum = \Moksafopoi\Modules\StoreApi\Module::summary( $cw_u );
t_eq( 'module off: store API tier blank', '', $sum['tier'] );
t_eq( 'module off: store API next_tier null', null, $sum['next_tier'] );
update_option( 'moksafopoi_tierladder_enabled', 'yes' );
$me = \Moksafopoi\Modules\RestApi\Module::get_me()->get_data();
t_ok( 'module on: /me has a tier label', isset( $me['tier']['label'] ) && '' !== $me['tier']['label'], $me );
t_eq( 'module on: /me lifetime', 1500, $me['tier']['lifetime'] ?? -1 );
$sum = \Moksafopoi\Modules\StoreApi\Module::summary( $cw_u );
t_ok( 'module on: store API tier set', '' !== $sum['tier'], $sum );
update_option( 'moksafopoi_tierladder_enabled', $cw_tier_before );

t_section( '/me/history carries date_iso' );
$req = new WP_REST_Request( 'GET', '/points/v1/me/history' );
$req->set_param( 'per_page', 5 );
$req->set_param( 'page', 1 );
$items = \Moksafopoi\Modules\RestApi\Module::get_history( $req )->get_data()['items'];
t_ok( 'history has a row', count( $items ) > 0, $items );
$first = $items[0] ?? array();
t_eq( 'date_iso = date with T and +00:00', str_replace( ' ', 'T', (string) ( $first['date'] ?? '' ) ) . '+00:00', $first['date_iso'] ?? '' );
t_ok( 'date unchanged (UTC, no offset)', 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $first['date'] ?? '' ) ), $first );
t_eq( 'date_iso is the same moment', strtotime( $first['date'] . ' UTC' ), strtotime( $first['date_iso'] ) );
wp_set_current_user( 0 );
