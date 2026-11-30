<?php
// Second review round: referral checks, calendar expiry, proportional take-backs, points orders,
// reactivated and failed orders, leaderboard basis, refunds before points are paid.
use Moksafopoi\Api;
use Moksafopoi\Modules\BuyWithPoints\Service as BuyService;
use Moksafopoi\Modules\Cashback\Module as Cashback;
use Moksafopoi\Modules\CheckoutRedeem\Module as CheckoutRedeem;
use Moksafopoi\Modules\EarnTriggers\Module as EarnTriggers;
use Moksafopoi\Modules\GiftCard\Module as GiftCard;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\Redeem\Service as RedeemService;
use Moksafopoi\Modules\Referral\Module as Referral;
use Moksafopoi\Modules\Refund\Module as Refund;
use Moksafopoi\Modules\SpendRules\Module as SpendRules;
use Moksafopoi\Support\LedgerStore;

wp_set_current_user( 1 );

$mk_product = static function ( string $name, string $price ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( $price );
	$p->set_status( 'publish' );
	return (int) $p->save();
};
$mk_order = static function ( int $user_id, int $product_id, int $qty = 1 ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user_id ) );
	$o->add_product( wc_get_product( $product_id ), $qty );
	$o->calculate_totals();
	$o->save();
	return $o;
};
$line_of = static function ( WC_Order $o ): int {
	foreach ( $o->get_items() as $id => $it ) {
		return (int) $id;
	}
	return 0;
};
$pid = $mk_product( 'R2', '1000' );

// --- A. first-purchase referral reward runs the same checks as the sign-up reward.
update_option( 'moksafopoi_referral_reward', 100 );
$R = t_user( 'r2_ref' );
$F = wp_insert_user(
	array(
		'user_login' => 'r2_throwaway_' . wp_generate_password( 4, false ),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'r2_' . wp_generate_password( 4, false ) . '@yopmail.com',
		'role'       => 'customer',
	)
);
update_user_meta( $F, '_moksafopoi_referred_by', $R );
$o = $mk_order( $F, $pid );
Referral::on_order_paid( $o->get_id() );
t_eq( 'throwaway e-mail friend earns the referrer nothing', 0, Ledger::points( $R ) );
$G = t_user( 'r2_friend' );
update_user_meta( $G, '_moksafopoi_referred_by', $R );
$o = $mk_order( $G, $pid );
$o->set_billing_email( 'r2_friend_buyer@example.invalid' );
$o->save();
Referral::on_order_paid( $o->get_id() );
t_eq( 'a genuine friend still earns the reward', 100, Ledger::points( $R ) );
update_option( 'moksafopoi_referral_reward', 0 );

// --- C. expiry counts calendar months.
update_option( 'moksafopoi_points_expire_months', 12 );
$m   = new ReflectionMethod( SpendRules::class, 'expiry_date' );
$m->setAccessible( true );
$exp = (string) $m->invoke( null );
t_eq( '12 months is the same date next year', gmdate( 'Y-m-d', strtotime( '+1 year' ) ), substr( $exp, 0, 10 ) );
update_option( 'moksafopoi_points_expire_months', 0 );

// --- E. first-purchase gift goes with its order.
update_option( 'moksafopoi_first_order_bonus', 300 );
$U = t_user( 'r2_first' );
$o = $mk_order( $U, $pid );
EarnTriggers::on_first_order( $o->get_id() );
t_eq( 'first-purchase gift paid', 300, Ledger::points( $U ) );
Refund::clawback( $o->get_id() );
t_eq( 'cancelling the order takes the gift back', 0, Ledger::points( $U ) );
update_option( 'moksafopoi_first_order_bonus', 0 );

// --- F. cashback and gift cards follow partial refunds.
update_option( 'moksafopoi_cashback_rate', 10 );
$C = t_user( 'r2_cash' );
$o = $mk_order( $C, $pid, 2 );
Cashback::credit_order( $o->get_id() );
$credited = round( Api::get_balance( $C ), 2 );
t_ok( 'cashback credited', $credited > 0, $credited );
wc_create_refund(
	array(
		'order_id'   => $o->get_id(),
		'amount'     => 1000,
		'line_items' => array( $line_of( $o ) => array( 'qty' => 1, 'refund_total' => 1000 ) ),
	)
);
Cashback::on_refunded( $o->get_id() );
t_eq( 'half refunded takes back half the cashback', round( $credited / 2, 2 ), round( Api::get_balance( $C ), 2 ) );
Cashback::reverse_order( $o->get_id() );
t_eq( 'full reversal takes back the rest', 0.0, round( Api::get_balance( $C ), 2 ) );
update_option( 'moksafopoi_cashback_rate', 0 );

$card = $mk_product( 'R2 card', '1000' );
update_post_meta( $card, '_moksafopoi_giftcard', 'yes' );
$K = t_user( 'r2_card' );
$o = $mk_order( $K, $card, 2 );
GiftCard::credit_order( $o->get_id() );
t_eq( 'two gift cards credited', 2000.0, round( Api::get_balance( $K ), 2 ) );
wc_create_refund(
	array(
		'order_id'   => $o->get_id(),
		'amount'     => 1000,
		'line_items' => array( $line_of( $o ) => array( 'qty' => 1, 'refund_total' => 1000 ) ),
	)
);
GiftCard::on_refunded( $o->get_id() );
t_eq( 'one card refunded takes back one card', 1000.0, round( Api::get_balance( $K ), 2 ) );
GiftCard::on_refunded( $o->get_id() );
t_eq( 'running again takes nothing more', 1000.0, round( Api::get_balance( $K ), 2 ) );

// --- G. a points order gives the points back and earns nothing.
update_option( 'moksafopoi_buywithpoints_enabled', 'yes' );
$gift = $mk_product( 'R2 gift', '500' );
update_post_meta( $gift, BuyService::META_KEY, 400 );
$P = t_user( 'r2_points' );
Ledger::record_once( $P, 1000, 'adjust', 'manual', 'r2_seed_' . $P );
$res = BuyService::purchase( $P, $gift );
t_ok( 'points purchase made an order', is_array( $res ) && $res['order_id'] > 0, is_wp_error( $res ) ? $res->get_error_message() : '' );
$po = wc_get_order( (int) ( $res['order_id'] ?? 0 ) );
t_ok( 'points order is marked', $po instanceof WC_Order && RedeemService::is_points_order( $po ) );
t_eq( 'points order earned nothing', 600, Ledger::points( $P ) );
RedeemService::give_back_for_order( $po->get_id() );
RedeemService::give_back_for_order( $po->get_id() );
t_eq( 'cancelling gives the points back once', 1000, Ledger::points( $P ) );
update_option( 'moksafopoi_buywithpoints_enabled', 'no' );

// --- D. a cancelled order made active again gets its points back, and loses them on a new cancel.
$D = t_user( 'r2_react' );
$o = $mk_order( $D, $pid );
$o->set_status( 'processing' );
$o->save();
SpendRules::earn( $o->get_id() );
$earned = Ledger::points( $D );
t_ok( 'order earned points', $earned > 0, $earned );
Refund::clawback( $o->get_id() );
t_eq( 'cancel takes them back', 0, Ledger::points( $D ) );
Refund::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again gives them back', $earned, Ledger::points( $D ) );
Refund::clawback( $o->get_id() );
t_eq( 'a second cancel takes them again', 0, Ledger::points( $D ) );

// --- D/H. points spent at checkout across cancel, reactivation, failed payment and placing again.
$S = t_user( 'r2_spend' );
Ledger::record_once( $S, 1000, 'adjust', 'manual', 'r2_seed_' . $S );
$o = $mk_order( $S, $pid );
$o->update_meta_data( '_moksafopoi_redeem_pending', '100' );
$o->save();
CheckoutRedeem::commit( $o->get_id() );
t_eq( 'checkout spends 100', 900, Ledger::points( $S ) );
CheckoutRedeem::refund( $o->get_id() );
t_eq( 'cancel gives 100 back', 1000, Ledger::points( $S ) );
CheckoutRedeem::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again spends 100 again', 900, Ledger::points( $S ) );
CheckoutRedeem::refund( $o->get_id() );
t_eq( 'cancelled again gives 100 back again', 1000, Ledger::points( $S ) );

$o = $mk_order( $S, $pid );
$o->update_meta_data( '_moksafopoi_redeem_pending', '200' );
$o->save();
CheckoutRedeem::commit( $o->get_id() );
CheckoutRedeem::refund( $o->get_id() ); // Payment failed.
t_eq( 'failed payment gives the points back', 1000, Ledger::points( $S ) );
$o = wc_get_order( $o->get_id() );
$o->update_meta_data( '_moksafopoi_redeem_pending', '300' );
$o->save();
CheckoutRedeem::commit( $o->get_id() ); // Placed again with more points.
t_eq( 'placed again spends the new amount', 700, Ledger::points( $S ) );
CheckoutRedeem::refund( $o->get_id() );
t_eq( 'cancel after that gives all of it back', 1000, Ledger::points( $S ) );

// --- I. leaderboard counts earned points only.
$L = t_user( 'r2_board' );
Ledger::record_once( $L, 100, 'earn', 'signup', 'r2_l1_' . $L );
Ledger::record_once( $L, 500, 'refund', 'manual', 'r2_l2_' . $L );
t_eq( 'refunds do not count as earned', 100, LedgerStore::earned_between( $L, LedgerStore::MIN_DATETIME, LedgerStore::MAX_DATETIME ) );

// --- points paid after part of the order was refunded.
update_option( 'moksafopoi_earn_on_status', 'completed' );
$W = t_user( 'r2_late' );
$o = $mk_order( $W, $pid, 2 );
wc_create_refund(
	array(
		'order_id'   => $o->get_id(),
		'amount'     => 1000,
		'line_items' => array( $line_of( $o ) => array( 'qty' => 1, 'refund_total' => 1000 ) ),
	)
);
$o = wc_get_order( $o->get_id() );
$o->set_status( 'completed' );
$o->save();
SpendRules::earn( $o->get_id() );
$paid = Ledger::points( $W );
t_eq( 'refunded goods earn nothing', 1000, $paid );
wc_create_refund(
	array(
		'order_id'   => $o->get_id(),
		'amount'     => 1000,
		'line_items' => array( $line_of( $o ) => array( 'qty' => 1, 'refund_total' => 1000 ) ),
	)
);
Refund::on_refunded( $o->get_id() );
t_eq( 'refunding the rest takes back exactly what was paid', 0, Ledger::points( $W ) );
update_option( 'moksafopoi_earn_on_status', 'processing' );

// --- reversing earned points lowers the tier basis.
$TU = t_user( 'r2_tier' );
Ledger::record_once( $TU, 500, 'earn', 'signup', 'r2_t1_' . $TU );
Api::adjust_detailed( $TU, -500, 'Reversal', 'r2_rev_' . $TU, array( 'takes_back_earned' => true ) );
t_eq( 'tier basis back to 0', 0, LedgerStore::tier_basis( $TU, true, true ) );
