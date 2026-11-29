<?php
use Moksafopoi\Api;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\RewardStore;

// ---- removed classes are gone and nothing references them at runtime
t_ok( 'LegacyStorage removed', ! class_exists( '\Moksafopoi\Support\LegacyStorage' ) );
t_ok( 'RewardMigration removed', ! class_exists( '\Moksafopoi\Support\RewardMigration' ) );
t_ok( 'referral resolve still works for unknown code', null === \Moksafopoi\Modules\Referral\Module::resolve_code( 'nosuchcode' ) );

// ---- redeem code: all or nothing under the earn cap
$code_id = RewardStore::save(
	0,
	array(
		'label'       => 'T code',
		'kind'        => 'code',
		'cost_points' => 0,
		'payload'     => wp_json_encode( array( 'code' => 'TCAP500', 'points' => 500 ) ),
		'stock'       => 5,
		'active'      => 1,
	)
);
t_ok( 'code saved', $code_id > 0, $code_id );

update_option( 'moksafopoi_earn_cap_period', 'day' );
update_option( 'moksafopoi_earn_cap_amount', 600 );
update_option( 'moksafopoi_earn_cap_exclude_sources', 'spend_rule' );

$u = t_user( 'rc' );
Ledger::record_once( $u, 300, 'earn', 'checkin', 'rc-pre' ); // 300 of 600 used
$attempt = new ReflectionMethod( \Moksafopoi\Modules\MyAccount\RedeemCode::class, 'attempt' );
$attempt->setAccessible( true );
$res = $attempt->invoke( null, $u, 'TCAP500' );
t_ok( 'partial cap refuses the code', false === $res[0], $res );
t_eq( 'no points written', 300, Api::get_points( $u ) );
$row = RewardStore::find( $code_id );
t_eq( 'stock handed back', 5, (int) ( $row['stock'] ?? -99 ) );

update_option( 'moksafopoi_earn_cap_amount', 10000 );
delete_transient( 'moksafopoi_code_try_' . $u );
$res = $attempt->invoke( null, $u, 'TCAP500' );
t_ok( 'redeems when room', true === $res[0], $res );
t_eq( 'full 500 credited', 800, Api::get_points( $u ) );
$res = $attempt->invoke( null, $u, 'TCAP500' );
t_ok( 'second redeem refused', false === $res[0], $res );
t_eq( 'stock used once', 4, (int) ( RewardStore::find( $code_id )['stock'] ?? -99 ) );

delete_option( 'moksafopoi_earn_cap_period' );
delete_option( 'moksafopoi_earn_cap_amount' );
