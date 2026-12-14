<?php
// Source names on the dashboard and in My points.
use Moksafopoi\Support\SourceLabels;

function v141_zh( bool $on ): void {
	unload_textdomain( 'moksa-points-for-woocommerce', true );
	if ( $on ) {
		load_textdomain( 'moksa-points-for-woocommerce', WP_PLUGIN_DIR . '/moksa-points-for-woocommerce/languages/moksa-points-for-woocommerce-zh_TW.mo', 'zh_TW' );
	}
}

v141_zh( true );
t_eq( 'manual has a name', '手動調整', SourceLabels::label( 'manual' ) );
t_eq( 'review of a product has a name', '商品評論獎勵', SourceLabels::label( 'review_123' ) );
t_eq( 'unknown code: no name', null, SourceLabels::label( 'some_other_plugin' ) );
t_eq( 'empty code: no name', null, SourceLabels::label( '' ) );
v141_zh( false );

$fixed = array( 'affiliate_payout', 'anniversary', 'birthday', 'buy_product', 'buy_product_refund', 'cashback', 'cashback_refund', 'checkin', 'checkout_redeem', 'checkout_redeem_refund', 'coupon_redeemed', 'earn_clawback', 'expiry', 'first_order', 'giftcard', 'giftcard_refund', 'import', 'legacy_clawback', 'legacy_restore', 'legacy_import', 'line_link', 'manual', 'manual_credit', 'migration', 'points_order_refund', 'pointspack', 'pointspack_refund', 'profile', 'profile_reverse', 'quest', 'redeem_code', 'redeem_coupon', 'redeem_product', 'redeem_refund', 'referral', 'referral_friend', 'referral_reverse', 'referral_signup', 'referral_signup_reverse', 'retention', 'reward_credit', 'share', 'signup', 'spend_rule', 'subscription', 'tier_reward', 'transfer_in', 'transfer_out', 'transfer_reversal', 'redeem_cart_discount', 'wallet', 'wallet_refund' );
$unnamed = array_values( array_filter( $fixed, static fn( $c ) => null === SourceLabels::label( $c ) ) );
t_eq( 'every fixed source code has a name', array(), $unnamed );

// The dashboard shows the name, with the code kept as a tooltip.
wp_set_current_user( 1 );
\Moksafopoi\Modules\Ledger\Ledger::record_once( t_user( 'v141src' ), 5, 'earn', 'manual', 'v141-' . wp_generate_password( 6, false ) );
delete_transient( 'moksafopoi_dash_report' );
v141_zh( true );
ob_start();
\Moksafopoi\Modules\AdminMenu\Dashboard::render();
$html = (string) ob_get_clean();
v141_zh( false );
t_ok( 'dashboard: source shown by name', false !== strpos( $html, '<span title="manual">手動調整</span>' ), substr( $html, (int) strpos( $html, 'mowp-datatable' ), 400 ) );

// Sign-up points for an account created from a LINE login: Moksa for LINE creates it with
// wp_insert_user (user_register fires) and then fires mofoline_user_registered. One row only.
// Linking LINE to an existing account fires mofoline_user_linked only: no new sign-up points.
update_option( 'moksafopoi_signup_bonus', 2500 );
update_option( 'moksafopoi_line_link_bonus', 0 );
$v141_signups = static fn( int $uid ): int => \Moksafopoi\Support\LedgerStore::count_source_since( $uid, 'signup', '1970-01-01 00:00:00' );
$line_new     = t_user( 'v141line' );
do_action( 'mofoline_user_registered', $line_new, 'U' . str_repeat( 'a', 32 ), array() );
t_eq( 'LINE sign-up: one sign-up row', 1, $v141_signups( $line_new ) );
t_eq( 'LINE sign-up: points once', 2500, \Moksafopoi\Modules\Ledger\Ledger::points( $line_new ) );
$line_old = t_user( 'v141old' );
$before   = \Moksafopoi\Modules\Ledger\Ledger::points( $line_old );
do_action( 'mofoline_user_linked', $line_old, 'U' . str_repeat( 'b', 32 ) );
t_eq( 'linking an existing account: no new points', $before, \Moksafopoi\Modules\Ledger\Ledger::points( $line_old ) );
t_eq( 'linking an existing account: still one sign-up row', 1, $v141_signups( $line_old ) );
update_option( 'moksafopoi_signup_bonus', 0 );
