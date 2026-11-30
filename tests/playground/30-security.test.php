<?php
use Moksafopoi\Api;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\GiftCard\Module as GC;
use Moksafopoi\Support\ProductAvailability;

function t_product( array $props, array $meta = array(), string $status = 'publish' ): int {
	$p = new WC_Product_Simple();
	$p->set_name( 'T ' . wp_generate_password( 4, false ) );
	$p->set_regular_price( (string) ( $props['price'] ?? '1000' ) );
	$p->set_status( $status );
	if ( isset( $props['stock'] ) ) {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( (int) $props['stock'] );
	}
	if ( isset( $props['stock_status'] ) ) {
		$p->set_stock_status( $props['stock_status'] );
	}
	$id = $p->save();
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	return (int) $id;
}
function t_order( int $user, int $product, string $method, float $fee = 0.0 ): WC_Order {
	$o = wc_create_order( array( 'customer_id' => $user ) );
	$o->add_product( wc_get_product( $product ), 1 );
	if ( $fee < 0 ) {
		$f = new WC_Order_Item_Fee();
		$f->set_name( 'Points redemption' );
		$f->set_total( (string) $fee );
		$f->set_tax_status( 'none' );
		$o->add_item( $f );
	}
	$o->set_payment_method( $method );
	$o->calculate_totals( false );
	$o->save();
	return $o;
}

// ---- gift card
$card  = t_product( array( 'price' => '1000' ), array( '_moksafopoi_giftcard' => 'yes', '_moksafopoi_giftcard_amount' => 1000 ) );
$buyer = t_user( 'gc' );

$cod = t_order( $buyer, $card, 'cod' );
$cod->update_status( 'processing' );
t_eq( 'COD gift card not credited while processing', 0.0, Api::get_balance( $buyer ) );
$cod->update_status( 'completed' );
t_eq( 'COD gift card credited on completed', 1000.0, Api::get_balance( $buyer ) );

$paid = t_order( $buyer, $card, 'ecpay' );
$paid->set_date_paid( time() );
$paid->save();
$paid->update_status( 'processing' );
t_eq( 'prepaid gift card credited on processing', 2000.0, Api::get_balance( $buyer ) );

$unpaid = t_order( $buyer, $card, 'ecpay' );
$unpaid->update_status( 'processing' );
t_eq( 'processing by a prepaid method is treated as paid (WC stamps the payment date)', 3000.0, Api::get_balance( $buyer ) );

$withfee = t_order( $buyer, $card, 'ecpay', -200.0 );
$withfee->set_date_paid( time() );
$withfee->save();
$withfee->update_status( 'processing' );
t_eq( 'fixed face value reduced by points paid share', 3800.0, Api::get_balance( $buyer ) );

// spend most of the credit then cancel the COD order: reversal stops at balance
Ledger::record_once( $buyer, 0, 'redeem', 'wallet', 'gc-spend', array( 'amount_delta' => -3500.0 ) );
t_eq( 'after spending', 300.0, Api::get_balance( $buyer ) );
$cod->update_status( 'cancelled' );
t_eq( 'reversal capped at balance, not negative', 0.0, Api::get_balance( $buyer ) );
$rev = \Moksafopoi\Support\LedgerStore::row_for_ref( $buyer, 'giftcard_refund', 'giftcard_refund:' . $cod->get_id() . ':t100000' );
$rev_meta = null !== $rev ? json_decode( (string) $rev['meta'], true ) : null;
t_ok( 'reversal row records shortfall', is_array( $rev_meta ) && 700.0 === round( (float) ( $rev_meta['shortfall'] ?? 0 ), 2 ), $rev );

// points pack reversal capped
$pack = t_product( array( 'price' => '100' ), array( '_moksafopoi_pointspack' => 'yes', '_moksafopoi_pointspack_points' => 500 ) );
$pb   = t_user( 'pk' );
$po   = t_order( $pb, $pack, 'cod' );
$po->update_status( 'completed' );
t_eq( 'points pack credited (+100 spend earn)', 600, Api::get_points( $pb ) );
Api::adjust_detailed( $pb, -400, 'spend', 'pk-spend' );
$po->update_status( 'refunded' );
t_eq( 'points pack reversal stops at 0', 0, Api::get_points( $pb ) );

// ---- product availability
$pub   = t_product( array( 'price' => '10', 'stock' => 3 ) );
$draft = t_product( array( 'price' => '10' ), array(), 'draft' );
$priv  = t_product( array( 'price' => '10' ), array(), 'private' );
$oos   = t_product( array( 'price' => '10', 'stock_status' => 'outofstock' ) );
$zero  = t_product( array( 'price' => '10', 'stock' => 0 ) );
t_ok( 'published in stock ok', true === ProductAvailability::check( $pub, true ) );
t_ok( 'draft refused for member pick', is_wp_error( ProductAvailability::check( $draft, true ) ) );
t_ok( 'private refused for member pick', is_wp_error( ProductAvailability::check( $priv, true ) ) );
t_ok( 'private allowed for shop gift', true === ProductAvailability::check( $priv, false ) );
t_ok( 'out of stock refused', is_wp_error( ProductAvailability::check( $oos, false ) ) );
t_ok( 'managed stock 0 refused', is_wp_error( ProductAvailability::check( $zero, false ) ) );
t_ok( 'missing product refused', is_wp_error( ProductAvailability::check( 999999, false ) ) );

// buy-with-points refuses draft and keeps points
$bw = t_user( 'bw' );
Api::adjust_detailed( $bw, 1000, 'seed', 'bw-seed' );
update_post_meta( $draft, '_moksafopoi_buyable_points', 100 );
$res = \Moksafopoi\Modules\BuyWithPoints\Service::purchase( $bw, $draft );
t_ok( 'buy-with-points refuses draft', is_wp_error( $res ), is_wp_error( $res ) ? $res->get_error_code() : $res );
t_eq( 'points untouched', 1000, Api::get_points( $bw ) );

// ---- transfer daily cap inside lock
update_option( 'moksafopoi_transfer_max_per_day', 2 );
$from = t_user( 'xf' );
$to   = t_user( 'xt' );
Api::adjust_detailed( $from, 1000, 'seed', 'xf-seed' );
$a = \Moksafopoi\Modules\Transfer\Service::transfer( $from, $to, 10 );
$b = \Moksafopoi\Modules\Transfer\Service::transfer( $from, $to, 10 );
$c = \Moksafopoi\Modules\Transfer\Service::transfer( $from, $to, 10 );
t_ok( 'third transfer refused by daily cap', ! is_wp_error( $a ) && ! is_wp_error( $b ) && is_wp_error( $c ) && 'moksafopoi_transfer_daycap' === $c->get_error_code(), is_wp_error( $c ) ? $c->get_error_code() : 'no error' );
t_eq( 'sender lost 20', 980, Api::get_points( $from ) );
delete_option( 'moksafopoi_transfer_max_per_day' );
