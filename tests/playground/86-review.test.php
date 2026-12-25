<?php
// Ledger, refund, checkout and import behaviour checked in the code review round.
use Moksafopoi\Api;
use Moksafopoi\Modules\Abilities\Ability;
use Moksafopoi\Modules\Blocks\Module as Blocks;
use Moksafopoi\Modules\CheckoutRedeem\Module as CheckoutRedeem;
use Moksafopoi\Modules\Ledger\Expiry;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\Referral\Module as Referral;
use Moksafopoi\Modules\Wallet\Module as Wallet;
use Moksafopoi\Support\BalanceImporter;
use Moksafopoi\Support\CategoryPoints;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\RefundShare;

wp_set_current_user( 1 );

// --- expiry: an expiry row consumes the expired lot, never a lot that does not expire.
$lots = Expiry::replay(
	array(
		array( 'points_delta' => 100, 'expires_at' => null, 'type' => 'earn', 'order_id' => 0, 'created_at' => '2026-01-01 00:00:00' ),
		array( 'points_delta' => 500, 'expires_at' => '2026-06-01 00:00:00', 'type' => 'earn', 'order_id' => 7, 'created_at' => '2026-02-01 00:00:00' ),
		array( 'points_delta' => -500, 'expires_at' => null, 'type' => 'expire', 'order_id' => 0, 'created_at' => '2026-06-02 00:00:00' ),
	)
);
t_eq( 'expiry replay keeps the non-expiring lot', 100, $lots[0]['remaining'] );
t_eq( 'expiry replay empties the expired lot', 0, $lots[1]['remaining'] );

$lots = Expiry::replay(
	array(
		array( 'points_delta' => 100, 'expires_at' => null, 'type' => 'earn', 'order_id' => 0, 'created_at' => '2026-01-01 00:00:00' ),
		array( 'points_delta' => 500, 'expires_at' => '2026-06-01 00:00:00', 'type' => 'earn', 'order_id' => 7, 'created_at' => '2026-02-01 00:00:00' ),
		array( 'points_delta' => -500, 'expires_at' => null, 'type' => 'earn_clawback', 'order_id' => 7, 'created_at' => '2026-03-01 00:00:00' ),
	)
);
t_eq( 'clawback consumes the lot of its own order', array( 100, 0 ), array( $lots[0]['remaining'], $lots[1]['remaining'] ) );

update_option( 'moksafopoi_points_expire_months', 12 );
$E = t_user( 'rv_exp' );
Ledger::record_once( $E, 100, 'earn', 'signup', 'rv_signup_' . $E );
Ledger::record_once( $E, 500, 'earn', 'spend_rule', 'rv_buy_' . $E, array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
Expiry::run();
t_eq( 'expiry burns only the expired 500', 100, Ledger::points( $E ) );
$left = 0;
foreach ( Expiry::replay( LedgerStore::rows_chronological( $E ) ) as $lot ) {
	if ( $lot['remaining'] > 0 && $lot['expires_at'] > '1971-01-01 00:00:00' && $lot['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
		$left += $lot['remaining'];
	}
}
t_eq( 'next day finds nothing more to burn', 0, $left );
update_option( 'moksafopoi_points_expire_months', 0 );

// --- referral: only the order that earned the reward takes it back.
$p = new WC_Product_Simple();
$p->set_name( 'RV' );
$p->set_regular_price( '1000' );
$p->set_status( 'publish' );
$pid = (int) $p->save();

$R = t_user( 'rv_ref' );
$F = t_user( 'rv_friend' );
update_user_meta( $F, '_moksafopoi_referred_by', $R );
$first = wc_create_order( array( 'customer_id' => $F ) );
$first->add_product( wc_get_product( $pid ), 1 );
$first->calculate_totals();
$first->save();
Ledger::record_once( $R, 200, 'earn', 'referral', 'referral_' . $F, array( 'order_id' => $first->get_id() ) );
$other = wc_create_order( array( 'customer_id' => $F ) );
$other->add_product( wc_get_product( $pid ), 1 );
$other->calculate_totals();
$other->save();
Referral::reverse_referrer( $other->get_id() );
t_eq( 'another order of the friend takes nothing back', 200, Ledger::points( $R ) );
Referral::reverse_referrer( $first->get_id() );
t_eq( 'the rewarded order takes the reward back', 0, Ledger::points( $R ) );
Referral::reverse_referrer( $first->get_id() );
t_eq( 'taken back only once', 0, Ledger::points( $R ) );

// --- store credit through the ability: each call without a key is its own adjustment.
$C = t_user( 'rv_credit' );
Ability::execute_adjust_credit( array( 'user_id' => $C, 'amount' => 100, 'bucket' => '' ) );
Ability::execute_adjust_credit( array( 'user_id' => $C, 'amount' => 50, 'bucket' => '' ) );
t_eq( 'two credit adjustments both written', 150.0, round( Api::get_balance( $C ), 2 ) );
Ability::execute_adjust_credit( array( 'user_id' => $C, 'amount' => -500 ) );
t_eq( 'deduction beyond the balance refused', 150.0, round( Api::get_balance( $C ), 2 ) );

// --- blocks keep the hidden fields of the redeem form.
$html = wp_kses( '<form action="/wp-admin/admin-post.php" method="post"><input type="hidden" name="action" value="moksafopoi_redeem"><button type="submit">Go</button></form>', Blocks::allowed_html() );
t_ok( 'block output keeps hidden form fields', false !== strpos( $html, 'name="action"' ) && false !== strpos( $html, 'method="post"' ), $html );
t_ok( 'block output still drops scripts', false === strpos( wp_kses( '<script>x</script>', Blocks::allowed_html() ), '<script' ) );

// --- CSV import: every row of a member is written; expiry dates follow the shop timezone.
update_option( 'timezone_string', 'Asia/Taipei' );
$B   = t_user( 'rv_csv' );
$csv = (string) tempnam( get_temp_dir(), 'rv' );
file_put_contents( $csv, "user_id,points,expires_at\n{$B},100,2030-12-31\n{$B},50,2031-06-30\n" );
$dry = BalanceImporter::run( $csv, 'rvbatch', true );
t_eq( 'dry run counts both rows', 2, $dry['applied'] );
$res = BalanceImporter::run( $csv, 'rvbatch', false );
t_eq( 'both rows of one member written', 150, Ledger::points( $B ) );
$again = BalanceImporter::run( $csv, 'rvbatch', false );
t_eq( 'running the same file again writes nothing', array( 0, 150 ), array( $again['applied'], Ledger::points( $B ) ) );
$exp = LedgerStore::rows_chronological( $B );
t_eq( 'end of the shop day stored in UTC', '2030-12-31 15:59:59', (string) $exp[0]['expires_at'] );
update_option( 'timezone_string', '' );
wp_delete_file( $csv );

// --- category multiplier below 1 lowers the line.
$low  = wp_insert_term( 'rv-low', 'product_cat' );
$none = wp_insert_term( 'rv-none', 'product_cat' );
update_term_meta( (int) $low['term_id'], CategoryPoints::META_MULTIPLIER, '0.5' );
$cp = new WC_Product_Simple();
$cp->set_name( 'RV cat' );
$cp->set_regular_price( '100' );
$cp->set_category_ids( array( (int) $low['term_id'], (int) $none['term_id'] ) );
$cpid = (int) $cp->save();
t_eq( 'category multiplier 0.5 applies', 0.5, CategoryPoints::product_multiplier( $cpid ) );
add_filter( 'get_the_terms', '__return_empty_array', 99 );
t_eq( 'categories hidden from display still count', 0.5, CategoryPoints::product_multiplier( $cpid ) );
remove_filter( 'get_the_terms', '__return_empty_array', 99 );

// --- refund share measured on goods when the refund names lines.
$o = wc_create_order( array( 'customer_id' => $F ) );
$o->add_product( wc_get_product( $pid ), 1 );
$ship = new WC_Order_Item_Shipping();
$ship->set_method_title( 'Ship' );
$ship->set_total( '200' );
$o->add_item( $ship );
$o->calculate_totals( false );
$o->save();
$line_id = 0;
foreach ( $o->get_items() as $id => $it ) {
	$line_id = (int) $id;
}
wc_create_refund(
	array(
		'order_id'   => $o->get_id(),
		'amount'     => 1000,
		'line_items' => array(
			$line_id => array(
				'qty'          => 1,
				'refund_total' => 1000,
			),
		),
	)
);
$o = wc_get_order( $o->get_id() );
t_eq( 'refunding the goods line is a full goods refund', 1.0, RefundShare::earn_share( $o ) );

// --- an order placed again settles the difference in points and store credit.
$M = t_user( 'rv_redo' );
Ledger::record_once( $M, 1000, 'adjust', 'manual', 'rv_seed_' . $M, array( 'amount_delta' => 1000.0 ) );
$ro = wc_create_order( array( 'customer_id' => $M ) );
$ro->add_product( wc_get_product( $pid ), 1 );
$ro->calculate_totals();
$ro->update_meta_data( '_moksafopoi_redeem_pending', '100' );
$ro->update_meta_data( '_moksafopoi_wallet_pending', '100' );
$ro->save();
CheckoutRedeem::commit( $ro->get_id() );
Wallet::commit( $ro->get_id() );
t_eq( 'first attempt deducts 100 points and 100 credit', array( 900, 900.0 ), array( Ledger::points( $M ), round( Api::get_balance( $M ), 2 ) ) );
CheckoutRedeem::commit( $ro->get_id() );
Wallet::commit( $ro->get_id() );
t_eq( 'a replay deducts nothing more', array( 900, 900.0 ), array( Ledger::points( $M ), round( Api::get_balance( $M ), 2 ) ) );
$ro = wc_get_order( $ro->get_id() );
$ro->update_meta_data( '_moksafopoi_redeem_pending', '600' );
$ro->update_meta_data( '_moksafopoi_wallet_pending', '300' );
$ro->save();
CheckoutRedeem::commit( $ro->get_id() );
Wallet::commit( $ro->get_id() );
t_eq( 'placed again with more: the difference is deducted', array( 400, 700.0 ), array( Ledger::points( $M ), round( Api::get_balance( $M ), 2 ) ) );
$ro = wc_get_order( $ro->get_id() );
$ro->update_meta_data( '_moksafopoi_redeem_pending', '0' );
$ro->update_meta_data( '_moksafopoi_wallet_pending', '0' );
$ro->save();
CheckoutRedeem::commit( $ro->get_id() );
Wallet::commit( $ro->get_id() );
t_eq( 'placed again without: everything given back', array( 1000, 1000.0 ), array( Ledger::points( $M ), round( Api::get_balance( $M ), 2 ) ) );
$ro = wc_get_order( $ro->get_id() );
$ro->update_meta_data( '_moksafopoi_redeem_pending', '300' );
$ro->save();
CheckoutRedeem::commit( $ro->get_id() );
CheckoutRedeem::refund( $ro->get_id() );
t_eq( 'cancel after placing again gives back what was finally spent', 1000, Ledger::points( $M ) );
