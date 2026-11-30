<?php
// Settlements that cannot take the member lock write nothing and run again later; cancelled orders made
// active again give back cashback, gift-card credit and referral rewards.
use Moksafopoi\Api;
use Moksafopoi\Modules\Cashback\Module as Cashback;
use Moksafopoi\Modules\GiftCard\Module as GiftCard;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\Referral\Module as Referral;
use Moksafopoi\Modules\Refund\Module as Refund;
use Moksafopoi\Modules\SpendRules\Module as SpendRules;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\SettleRetry;

wp_set_current_user( 1 );

$v3_product = static function ( string $name, string $price ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( $price );
	$p->set_status( 'publish' );
	return (int) $p->save();
};
$v3_order = static function ( int $user_id, int $product_id, int $qty = 1 ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user_id ) );
	$o->add_product( wc_get_product( $product_id ), $qty );
	$o->calculate_totals();
	$o->save();
	return $o;
};
$v3_refund_one = static function ( WC_Order $o, float $amount ): void {
	$line = 0;
	foreach ( $o->get_items() as $id => $it ) {
		$line = (int) $id;
	}
	wc_create_refund(
		array(
			'order_id'   => $o->get_id(),
			'amount'     => $amount,
			'line_items' => array( $line => array( 'qty' => 1, 'refund_total' => $amount ) ),
		)
	);
};
$v3_status = static function ( WC_Order $o, string $status ): void {
	$o = wc_get_order( $o->get_id() );
	$o->set_status( $status );
	$o->save();
};
$v3_pending = static function (): array {
	if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
		return array();
	}
	$out = array();
	foreach ( as_get_scheduled_actions( array( 'hook' => SettleRetry::HOOK, 'status' => 'pending', 'per_page' => 50 ) ) as $action ) {
		$out[] = $action->get_args()[0] ?? null;
	}
	return array_values( array_filter( $out ) );
};
$v3_hold = static function ( int $uid ): void {
	update_option( 'moksafopoi_spend_' . $uid . '.lock', (string) time(), false );
};
$v3_free = static function ( int $uid ): void {
	delete_option( 'moksafopoi_spend_' . $uid . '.lock' );
};
$pid = $v3_product( 'V3', '1000' );

// --- the member lock is busy: nothing is written, a retry is scheduled, the retry settles it.
$B = t_user( 'v3_busy' );
$o = $v3_order( $B, $pid );
$v3_status( $o, 'processing' );
SpendRules::earn( $o->get_id() );
$earned = Ledger::points( $B );
$before_jobs = count( $v3_pending() );
$v3_hold( $B );
$v3_status( $o, 'cancelled' ); // The cancel hook meets the busy member.
Refund::clawback( $o->get_id() );
t_eq( 'busy member: nothing clawed back yet', $earned, Ledger::points( $B ) );
$jobs = $v3_pending();
t_ok( 'busy member: a retry scheduled', count( $jobs ) > $before_jobs, count( $jobs ) );
$payload = end( $jobs );
t_eq( 'retry names the claw-back', array( 'Moksafopoi\Modules\Refund\Module', 'reverse_earned' ), $payload['m'] ?? null );
$v3_free( $B );
SettleRetry::run( $payload );
t_eq( 'retry after the lock is free claws back', 0, Ledger::points( $B ) );
SettleRetry::run( $payload );
t_eq( 'running the retry again takes nothing more', 0, Ledger::points( $B ) );

// --- a retry for an order that moved on does nothing.
$M = t_user( 'v3_moved' );
$o = $v3_order( $M, $pid );
$v3_status( $o, 'processing' );
SpendRules::earn( $o->get_id() );
$earned = Ledger::points( $M );
SettleRetry::run(
	array(
		'm' => array( 'Moksafopoi\Modules\Refund\Module', 'reverse_earned' ),
		'a' => array( $o->get_id(), 1.0 ),
		's' => array( 'cancelled' ),
		'n' => 1,
	)
);
t_eq( 'retry for a status the order left does nothing', $earned, Ledger::points( $M ) );
SettleRetry::run(
	array(
		'm' => array( 'Moksafopoi\Support\LedgerStore', 'delete_legacy_import' ),
		'a' => array( $M ),
		's' => array( 'processing' ),
		'n' => 1,
	)
);
t_eq( 'a method outside the list is not run', $earned, Ledger::points( $M ) );

// --- after the last attempt the order is listed for the shop.
delete_option( SettleRetry::OPT_FAILED );
$G = t_user( 'v3_giveup' );
$o = $v3_order( $G, $pid );
$v3_status( $o, 'processing' );
SpendRules::earn( $o->get_id() );
$v3_status( $o, 'cancelled' );
$v3_hold( $G );
SettleRetry::run(
	array(
		'm' => array( 'Moksafopoi\Modules\Refund\Module', 'reverse_earned' ),
		'a' => array( $o->get_id(), 1.0 ),
		's' => array( 'cancelled' ),
		'n' => SettleRetry::MAX_ATTEMPTS,
	)
);
$v3_free( $G );
$failed = (array) get_option( SettleRetry::OPT_FAILED, array() );
t_eq( 'gave up: order listed for the shop', $o->get_id(), (int) ( end( $failed )['order'] ?? 0 ) );
wp_set_current_user( 1 );
ob_start();
SettleRetry::notice();
t_ok( 'admin notice names the order', false !== strpos( (string) ob_get_clean(), '#' . $o->get_id() ) );
delete_option( SettleRetry::OPT_FAILED );

// --- cashback: made active again after a partial refund and a cancellation.
update_option( 'moksafopoi_cashback_rate', 10 );
$C = t_user( 'v3_cash' );
$o = $v3_order( $C, $pid, 2 );
Cashback::credit_order( $o->get_id() );
$credited = round( Api::get_balance( $C ), 2 );
$v3_refund_one( wc_get_order( $o->get_id() ), 1000 );
Cashback::on_refunded( $o->get_id() );
Cashback::reverse_order( $o->get_id() );
t_eq( 'cancel takes all the cashback', 0.0, round( Api::get_balance( $C ), 2 ) );
Cashback::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again gives back the cancelled half', round( $credited / 2, 2 ), round( Api::get_balance( $C ), 2 ) );
Cashback::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'given back once', round( $credited / 2, 2 ), round( Api::get_balance( $C ), 2 ) );
Cashback::reverse_order( $o->get_id() );
t_eq( 'a second cancel takes it again', 0.0, round( Api::get_balance( $C ), 2 ) );
update_option( 'moksafopoi_cashback_rate', 0 );

// --- gift cards: same.
$card = $v3_product( 'V3 card', '1000' );
update_post_meta( $card, '_moksafopoi_giftcard', 'yes' );
$K = t_user( 'v3_card' );
$o = $v3_order( $K, $card, 2 );
GiftCard::credit_order( $o->get_id() );
$v3_refund_one( wc_get_order( $o->get_id() ), 1000 );
GiftCard::on_refunded( $o->get_id() );
GiftCard::reverse_order( $o->get_id() );
t_eq( 'cancel takes both cards back', 0.0, round( Api::get_balance( $K ), 2 ) );
GiftCard::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again gives back the card not refunded', 1000.0, round( Api::get_balance( $K ), 2 ) );
GiftCard::reverse_order( $o->get_id() );
t_eq( 'a second cancel takes it again', 0.0, round( Api::get_balance( $K ), 2 ) );

// --- referral reward: taken on cancel, given back when active again, taken again.
$R = t_user( 'v3_ref' );
$F = t_user( 'v3_friend' );
update_user_meta( $F, '_moksafopoi_referred_by', $R );
$o = $v3_order( $F, $pid );
Ledger::record_once( $R, 200, 'earn', 'referral', 'referral_' . $F, array( 'order_id' => $o->get_id() ) );
Referral::reverse_referrer( $o->get_id() );
t_eq( 'cancel takes the reward', 0, Ledger::points( $R ) );
Referral::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'active again gives it back', 200, Ledger::points( $R ) );
Referral::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'given back once', 200, Ledger::points( $R ) );
Referral::reverse_referrer( $o->get_id() );
t_eq( 'a second cancel takes it again', 0, Ledger::points( $R ) );

// --- independent review round.
// A retry scheduled while processing still runs after the order is completed.
$W = t_user( 'v3_widen' );
$o = $v3_order( $W, $pid, 2 );
$v3_status( $o, 'processing' );
SpendRules::earn( $o->get_id() );
$earned = Ledger::points( $W );
$v3_hold( $W );
$v3_refund_one( wc_get_order( $o->get_id() ), 1000 );
$v3_free( $W );
$payload = null;
foreach ( $v3_pending() as $job ) {
	if ( (int) ( $job['a'][0] ?? 0 ) === $o->get_id() && 'reverse_earned' === ( $job['m'][1] ?? '' ) ) {
		$payload = $job;
	}
}
t_ok( 'partial refund while busy: retry allows completed too', in_array( 'completed', (array) ( $payload['s'] ?? array() ), true ), $payload['s'] ?? null );
$v3_status( $o, 'completed' );
SettleRetry::run( $payload );
t_eq( 'retry after completing claws back half', (int) ( $earned / 2 ), Ledger::points( $W ) );

// A cancelled order put on hold gets nothing back until it is paid for again.
update_option( 'moksafopoi_cashback_rate', 10 );
$H = t_user( 'v3_hold' );
$o = $v3_order( $H, $pid );
Cashback::credit_order( $o->get_id() );
Cashback::reverse_order( $o->get_id() );
Cashback::on_status_changed( $o->get_id(), 'cancelled', 'on-hold' );
t_eq( 'on hold: no cashback back yet', 0.0, round( Api::get_balance( $H ), 2 ) );
Cashback::on_status_changed( $o->get_id(), 'on-hold', 'processing' );
t_eq( 'paid again: cashback back', 100.0, round( Api::get_balance( $H ), 2 ) );
update_option( 'moksafopoi_cashback_rate', 0 );

// A gift card refunded in full by line amount (no quantity) gets nothing back when made active again.
$K2 = t_user( 'v3_card2' );
$o  = $v3_order( $K2, $card, 1 );
GiftCard::credit_order( $o->get_id() );
$line = 0;
foreach ( wc_get_order( $o->get_id() )->get_items() as $id => $it ) {
	$line = (int) $id;
}
wc_create_refund(
	array(
		'order_id'   => $o->get_id(),
		'amount'     => 1000,
		'line_items' => array( $line => array( 'qty' => 0, 'refund_total' => 1000 ) ),
	)
);
GiftCard::reverse_order( $o->get_id() );
t_eq( 'full refund takes the card back', 0.0, round( Api::get_balance( $K2 ), 2 ) );
GiftCard::on_status_changed( $o->get_id(), 'refunded', 'processing' );
t_eq( 'refunded in full: nothing back when active again', 0.0, round( Api::get_balance( $K2 ), 2 ) );

// Referral: the referrer booked on the order keeps the settlement after the customer changes; a full
// refund gives nothing back.
$R2 = t_user( 'v3_ref2' );
$F2 = t_user( 'v3_friend2' );
$X2 = t_user( 'v3_other2' );
$o  = $v3_order( $F2, $pid );
Ledger::record_once( $R2, 200, 'earn', 'referral', 'referral_' . $F2, array( 'order_id' => $o->get_id() ) );
$o = wc_get_order( $o->get_id() );
$o->set_customer_id( $X2 );
$o->save();
Referral::reverse_referrer( $o->get_id() );
t_eq( 'changed customer: the booked referrer loses the reward', 0, Ledger::points( $R2 ) );
Referral::on_status_changed( $o->get_id(), 'cancelled', 'processing' );
t_eq( 'changed customer: the booked referrer gets it back', 200, Ledger::points( $R2 ) );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 1000 ) );
Referral::reverse_referrer( $o->get_id() );
Referral::on_status_changed( $o->get_id(), 'refunded', 'processing' );
t_eq( 'refunded in full: no reward back', 0, Ledger::points( $R2 ) );

// The shop can clear the list of orders it settled by hand.
update_option( SettleRetry::OPT_FAILED, array( array( 'order' => 1, 'what' => 'Module::x', 'at' => time() ) ), false );
$_REQUEST['_wpnonce'] = wp_create_nonce( SettleRetry::CLEAR );
add_filter( 'wp_redirect', static function () { throw new RuntimeException( 'redirected' ); } );
try {
	SettleRetry::handle_clear();
} catch ( RuntimeException $e ) {
	unset( $e );
}
t_eq( 'cleared list', array(), (array) get_option( SettleRetry::OPT_FAILED, array() ) );
