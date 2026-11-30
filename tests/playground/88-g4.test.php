<?php
// Independent review round: refunds before a credit, changed customers, orders placed again after a
// failed payment, reactivated orders with partial refunds, points orders, expiry against a low balance.
use Moksafopoi\Api;
use Moksafopoi\Modules\Cashback\Module as Cashback;
use Moksafopoi\Modules\CheckoutRedeem\Module as CheckoutRedeem;
use Moksafopoi\Modules\GiftCard\Module as GiftCard;
use Moksafopoi\Modules\Ledger\Expiry;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\Redeem\Service as RedeemService;
use Moksafopoi\Modules\Refund\Module as Refund;
use Moksafopoi\Modules\SpendRules\Module as SpendRules;
use Moksafopoi\Support\CheckoutGuard;

wp_set_current_user( 1 );

$g4_product = static function ( string $name, string $price ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( $price );
	$p->set_status( 'publish' );
	return (int) $p->save();
};
$g4_order = static function ( int $user_id, int $product_id, int $qty = 1 ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user_id ) );
	$o->add_product( wc_get_product( $product_id ), $qty );
	$o->calculate_totals();
	$o->save();
	return $o;
};
$g4_line = static function ( WC_Order $o ): int {
	foreach ( $o->get_items() as $id => $it ) {
		return (int) $id;
	}
	return 0;
};
$g4_refund_one = static function ( WC_Order $o, float $amount ) use ( $g4_line ): void {
	wc_create_refund(
		array(
			'order_id'   => $o->get_id(),
			'amount'     => $amount,
			'line_items' => array( $g4_line( $o ) => array( 'qty' => 1, 'refund_total' => $amount ) ),
		)
	);
};
$pid = $g4_product( 'G4', '1000' );

// --- gift card: a unit refunded before the top-up is not credited.
$card = $g4_product( 'G4 card', '1000' );
update_post_meta( $card, '_moksafopoi_giftcard', 'yes' );
$K = t_user( 'g4_card' );
$o = $g4_order( $K, $card, 2 );
$g4_refund_one( $o, 1000 );
GiftCard::credit_order( $o->get_id() );
t_eq( 'only the unit not refunded is credited', 1000.0, round( Api::get_balance( $K ), 2 ) );
GiftCard::on_refunded( $o->get_id() );
t_eq( 'the earlier refund takes nothing from that credit', 1000.0, round( Api::get_balance( $K ), 2 ) );
$g4_refund_one( wc_get_order( $o->get_id() ), 1000 );
GiftCard::on_refunded( $o->get_id() );
t_eq( 'refunding the other unit takes its credit back', 0.0, round( Api::get_balance( $K ), 2 ) );

// --- cashback: money refunded before the cashback earns none.
update_option( 'moksafopoi_cashback_rate', 10 );
$C = t_user( 'g4_cash' );
$o = $g4_order( $C, $pid, 2 );
$g4_refund_one( $o, 1000 );
Cashback::credit_order( $o->get_id() );
t_eq( 'cashback on what is left', 100.0, round( Api::get_balance( $C ), 2 ) );
Cashback::on_refunded( $o->get_id() );
t_eq( 'earlier refund takes none of it', 100.0, round( Api::get_balance( $C ), 2 ) );
$g4_refund_one( wc_get_order( $o->get_id() ), 1000 );
Cashback::on_refunded( $o->get_id() );
t_eq( 'refunding the rest takes it all', 0.0, round( Api::get_balance( $C ), 2 ) );
update_option( 'moksafopoi_cashback_rate', 0 );

// --- a changed customer: the member who paid gets the points back.
$A = t_user( 'g4_payer' );
$B = t_user( 'g4_other' );
Ledger::record_once( $A, 500, 'adjust', 'manual', 'g4_seed_' . $A );
$o = $g4_order( $A, $pid );
$o->update_meta_data( '_moksafopoi_redeem_pending', '200' );
$o->save();
CheckoutRedeem::commit( $o->get_id() );
$o = wc_get_order( $o->get_id() );
$o->set_customer_id( $B );
$o->save();
CheckoutRedeem::refund( $o->get_id() );
t_eq( 'the paying member gets the points back', array( 500, 0 ), array( Ledger::points( $A ), Ledger::points( $B ) ) );

// --- an order placed again after a failed payment goes back to pending.
$F = t_user( 'g4_failed' );
Ledger::record_once( $F, 500, 'adjust', 'manual', 'g4_seed_' . $F );
$o = $g4_order( $F, $pid );
$o->update_meta_data( '_moksafopoi_redeem_pending', '100' );
$o->save();
CheckoutRedeem::commit( $o->get_id() );
$o = wc_get_order( $o->get_id() );
$o->set_status( 'failed' );
$o->save();
CheckoutRedeem::refund( $o->get_id() );
t_eq( 'failed payment gives the points back', 500, Ledger::points( $F ) );
$o = wc_get_order( $o->get_id() );
CheckoutGuard::resume( $o );
t_eq( 'placed again: back to pending', 'pending', wc_get_order( $o->get_id() )->get_status() );

// --- partial refund, cancel, made active again: only the cancellation's points come back.
$P = t_user( 'g4_partial' );
$o = $g4_order( $P, $pid, 2 );
$o->set_status( 'processing' );
$o->save();
SpendRules::earn( $o->get_id() );
$earned = Ledger::points( $P );
$g4_refund_one( wc_get_order( $o->get_id() ), 1000 );
Refund::on_refunded( $o->get_id() );
t_eq( 'half refunded takes half', (int) ( $earned / 2 ), Ledger::points( $P ) );
Refund::clawback( $o->get_id() );
t_eq( 'cancel takes the rest', 0, Ledger::points( $P ) );
Refund::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again gives back only the cancelled half', (int) ( $earned / 2 ), Ledger::points( $P ) );

$S = t_user( 'g4_spent' );
Ledger::record_once( $S, 1000, 'adjust', 'manual', 'g4_seed_' . $S );
$o = $g4_order( $S, $pid, 2 );
$o->update_meta_data( '_moksafopoi_redeem_pending', '1000' );
$o->save();
CheckoutRedeem::commit( $o->get_id() );
$g4_refund_one( wc_get_order( $o->get_id() ), 1000 );
CheckoutRedeem::on_refunded( $o->get_id() );
$after_refund = Ledger::points( $S );
CheckoutRedeem::refund( $o->get_id() );
t_eq( 'cancel gives back the rest', 1000, Ledger::points( $S ) );
CheckoutRedeem::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again spends only the cancelled part', $after_refund, Ledger::points( $S ) );

// --- a points order made active again is paid for again.
update_option( 'moksafopoi_buywithpoints_enabled', 'yes' );
$gift = $g4_product( 'G4 gift', '500' );
update_post_meta( $gift, \Moksafopoi\Modules\BuyWithPoints\Service::META_KEY, 300 );
$R = t_user( 'g4_points' );
Ledger::record_once( $R, 1000, 'adjust', 'manual', 'g4_seed_' . $R );
$res = \Moksafopoi\Modules\BuyWithPoints\Service::purchase( $R, $gift );
$oid = is_array( $res ) ? (int) $res['order_id'] : 0;
RedeemService::give_back_for_order( $oid );
t_eq( 'cancel gives 300 back', 1000, Ledger::points( $R ) );
RedeemService::on_status_changed( $oid, 'cancelled', 'processing' );
t_eq( 'active again spends 300 again', 700, Ledger::points( $R ) );
RedeemService::give_back_for_order( $oid );
t_eq( 'cancelled again gives 300 back again', 1000, Ledger::points( $R ) );
update_option( 'moksafopoi_buywithpoints_enabled', 'no' );

// --- expiry never burns more than the member holds.
update_option( 'moksafopoi_points_expire_months', 12 );
$X = t_user( 'g4_expiry' );
Ledger::record_once( $X, -100, 'earn_clawback', 'earn_clawback', 'g4_claw_' . $X, array( 'order_id' => 999999 ) );
Ledger::record_once( $X, 300, 'earn', 'spend_rule', 'g4_earn_' . $X, array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
Expiry::run();
t_eq( 'expiry stops at zero', 0, Ledger::points( $X ) );
update_option( 'moksafopoi_points_expire_months', 0 );
