<?php
use Moksafopoi\Api;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\Tiers;
use Moksafopoi\Support\TierRewards;

// ---- tier basis
$u = t_user( 'tb' );
Ledger::record_once( $u, 1000, 'earn', 'spend_rule', 'tb1' );
Api::adjust_detailed( $u, 500, 'manual add', 'tb-manual' );
Api::adjust_detailed( $u, 300, 'erp refund', 'ext:tb-refund', array( 'is_refund' => true ) );
Ledger::record_once( $u, 200, 'adjust', 'checkout_redeem_refund', 'tb-crr' );
Ledger::record_once( $u, 100, 'earn', 'transfer_in', 'tb-xin' );
Ledger::record_once( $u, -100, 'earn_clawback', 'earn_clawback', 'tb-claw' );
Api::adjust_detailed( $u, -50, 'erp redeem', 'ext:tb-redeem' );
t_eq( 'basis counts earn + manual - clawback, not refunds/transfer_in/spend', 1400, Tiers::basis( $u ) );
update_option( 'moksafopoi_manual_counts_toward_tier', 'no' );
t_eq( 'basis without manual', 900, Tiers::basis( $u ) );
delete_option( 'moksafopoi_manual_counts_toward_tier' );
$row = \Moksafopoi\Support\LedgerStore::row_for_ref( $u, 'manual', 'ext:tb-refund' );
t_eq( 'store-api refund row type', 'refund', (string) ( $row['type'] ?? '' ) );
t_eq( 'balance unaffected by type change', 1950, Api::get_points( $u ) );

// ---- tier rewards
update_option(
	Tiers::OPTION,
	wp_json_encode(
		array(
			array( 'key' => 'b1', 'label' => 'B1', 'threshold' => 1000, 'reward' => 0 ),
			array( 'key' => 'b2', 'label' => 'B2', 'threshold' => 2000, 'reward' => 2888 ),
			array( 'key' => 'b3', 'label' => 'B3', 'threshold' => 3000, 'reward' => 5888 ),
			array( 'key' => 'b4', 'label' => 'B4', 'threshold' => 20000, 'reward' => 8888 ),
		)
	)
);
$r = t_user( 'tr' );
Ledger::record_once( $r, 1500, 'earn', 'spend_rule', 'tr1' );
t_eq( 'no reward below first rewarded tier', 1500, Api::get_points( $r ) );
Ledger::record_once( $r, 600, 'earn', 'spend_rule', 'tr2' ); // basis 2100 -> crosses b2
t_eq( 'b2 paid on crossing, its bonus cascades into b3', 2100 + 2888 + 5888, Api::get_points( $r ) );
// clawback below and re-earn: no second payment
Ledger::record_once( $r, -3000, 'earn_clawback', 'earn_clawback', 'tr-claw' );
Ledger::record_once( $r, 3000, 'earn', 'spend_rule', 'tr3' );
t_eq( 'no repeat after dropping and climbing back', 2100 + 2888 + 5888, Api::get_points( $r ) );
// refund restore crossing does not pay
$q = t_user( 'tq' );
Ledger::record_once( $q, 1900, 'earn', 'spend_rule', 'tq1' );
Api::adjust_detailed( $q, 500, 'erp refund', 'ext:tq-r', array( 'is_refund' => true ) );
t_eq( 'refund restore does not cross', 2400, Api::get_points( $q ) );
// manual crossing pays (manual counts)
Api::adjust_detailed( $q, 200, 'manual', 'tq-m' );
t_eq( 'manual add crossing pays b2 (+b3 cascade)', 1900 + 500 + 200 + 2888 + 5888, Api::get_points( $q ) );
// marker blocks reward
$m = t_user( 'tm' );
Ledger::mark_once( $m, TierRewards::SOURCE, TierRewards::ref( $m, 'b2' ) );
Ledger::record_once( $m, 2500, 'earn', 'spend_rule', 'tm1' );
t_eq( 'marker blocks already-paid reward', 2500, Api::get_points( $m ) );
// two concurrent-ish calls (same request twice) still once
$c = t_user( 'tc' );
Ledger::record_once( $c, 1999, 'earn', 'spend_rule', 'tc1' );
Ledger::record_once( $c, 1, 'earn', 'spend_rule', 'tc2' );
TierRewards::on_earned( $c, 1, 'spend_rule', array( 'ledger_type' => 'earn' ) );
t_eq( 'replayed hook does not pay twice', 2000 + 2888 + 5888, Api::get_points( $c ) );

// ---- ladder save keeps keys and rewards
$ref    = new ReflectionMethod( \Moksafopoi\Settings\SettingsScreen::class, 'normalise_ladder_rows' );
$ref->setAccessible( true );
$json   = $ref->invoke( null, array( array( 'key' => 'b2', 'label' => 'B2', 'threshold' => '2000', 'reward' => '2888' ), array( 'key' => '', 'label' => 'New', 'threshold' => '5', 'reward' => '' ), array( 'key' => 'b2', 'label' => 'Dup', 'threshold' => '9' ) ) );
$rows   = json_decode( $json, true );
t_eq( 'ladder keeps existing key', 'b2', $rows[0]['key'] );
t_eq( 'ladder keeps reward', 2888, $rows[0]['reward'] );
t_ok( 'new rung gets random key', 0 === strpos( $rows[1]['key'], 'tier_' ) && strlen( $rows[1]['key'] ) === 13, $rows[1]['key'] );
t_ok( 'duplicate key replaced', 'b2' !== $rows[2]['key'], $rows[2]['key'] );
t_eq( 'ten rows allowed', 10, Tiers::MAX_ROWS );

// ---- retention keeps markers / tier rewards
$cands = array_map( 'intval', array_column( \Moksafopoi\Support\LedgerStore::retention_candidates( '9999-01-01 00:00:00', gmdate( 'Y-m-d H:i:s' ), 500 ), 'user_id' ) );
t_ok( 'retention preview does not count a marker (one earn row is left)', ! in_array( $m, $cands, true ), $cands );
delete_option( Tiers::OPTION );
