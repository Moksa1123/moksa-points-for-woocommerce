<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Readable names for the fixed source codes written to the ledger. Codes another plugin passes in, or
 * codes built from an id (a review of one product), have no name here: callers show the code itself.
 */
final class SourceLabels {

	/**
	 * Name of a source code, or null when the code is not one of the fixed ones.
	 */
	public static function label( string $source ): ?string {
		if ( '' === $source ) {
			return null;
		}
		if ( 0 === strpos( $source, 'review_' ) ) {
			return __( 'Product review', 'moksa-points-for-woocommerce' );
		}
		$map = self::map();
		return $map[ $source ] ?? null;
	}

	/**
	 * @return array<string,string>
	 */
	private static function map(): array {
		return array(
			'manual'                  => __( 'Manual adjustment', 'moksa-points-for-woocommerce' ),
			'manual_credit'           => __( 'Manual adjustment', 'moksa-points-for-woocommerce' ),
			'import'                  => __( 'Balance import', 'moksa-points-for-woocommerce' ),
			'migration'               => __( 'Opening balance import', 'moksa-points-for-woocommerce' ),
			'legacy_import'           => __( 'Imported from the previous plugin', 'moksa-points-for-woocommerce' ),
			'legacy'                  => __( 'Imported from the previous plugin', 'moksa-points-for-woocommerce' ),
			'legacy_clawback'         => __( 'Points from the previous plugin taken back on refund', 'moksa-points-for-woocommerce' ),
			'legacy_restore'          => __( 'Points spent in the previous plugin given back on refund', 'moksa-points-for-woocommerce' ),
			'retention'               => __( 'Carried-over balance', 'moksa-points-for-woocommerce' ),
			'spend_rule'              => __( 'Earn points on purchase', 'moksa-points-for-woocommerce' ),
			'cashback'                => __( 'Purchase cashback', 'moksa-points-for-woocommerce' ),
			'cashback_refund'         => __( 'Purchase cashback: refunded', 'moksa-points-for-woocommerce' ),
			'coupon_redeemed'         => __( 'Add points on coupon use', 'moksa-points-for-woocommerce' ),
			'subscription'            => __( 'Subscription renewal', 'moksa-points-for-woocommerce' ),
			'signup'                  => __( 'Sign-up bonus', 'moksa-points-for-woocommerce' ),
			'first_order'             => __( 'First order bonus', 'moksa-points-for-woocommerce' ),
			'birthday'                => __( 'Birthday bonus', 'moksa-points-for-woocommerce' ),
			'anniversary'             => __( 'Membership anniversary', 'moksa-points-for-woocommerce' ),
			'checkin'                 => __( 'Daily check-in', 'moksa-points-for-woocommerce' ),
			'line_link'               => __( 'LINE account linked', 'moksa-points-for-woocommerce' ),
			'profile'                 => __( 'Completed profile', 'moksa-points-for-woocommerce' ),
			'profile_reverse'         => __( 'Completed profile: taken back', 'moksa-points-for-woocommerce' ),
			'tier_reward'             => __( 'Tier reward', 'moksa-points-for-woocommerce' ),
			'quest'                   => __( 'Quest reward', 'moksa-points-for-woocommerce' ),
			'share'                   => __( 'Shared a link', 'moksa-points-for-woocommerce' ),
			'referral'                => __( 'Referral reward', 'moksa-points-for-woocommerce' ),
			'referral_friend'         => __( 'Referred friend reward', 'moksa-points-for-woocommerce' ),
			'referral_reverse'        => __( 'Referral reward: taken back', 'moksa-points-for-woocommerce' ),
			'referral_signup'         => __( 'Referral sign-up reward', 'moksa-points-for-woocommerce' ),
			'referral_signup_reverse' => __( 'Referral sign-up reward: taken back', 'moksa-points-for-woocommerce' ),
			'redeem_code'             => __( 'Redemption code', 'moksa-points-for-woocommerce' ),
			'redeem_coupon'           => __( 'Redeem for a coupon', 'moksa-points-for-woocommerce' ),
			'redeem_product'          => __( 'Redeem for a product', 'moksa-points-for-woocommerce' ),
			'redeem_cart_discount'    => __( 'Redeemed points for store credit', 'moksa-points-for-woocommerce' ),
			'redeem_refund'           => __( 'Redemption: refunded', 'moksa-points-for-woocommerce' ),
			'reward_credit'           => __( 'Redeemed points for store credit', 'moksa-points-for-woocommerce' ),
			'points_order_refund'     => __( 'Points order: refunded', 'moksa-points-for-woocommerce' ),
			'buy_product'             => __( 'Bought with points', 'moksa-points-for-woocommerce' ),
			'buy_product_refund'      => __( 'Bought with points: refunded', 'moksa-points-for-woocommerce' ),
			'checkout_redeem'         => __( 'Checkout redemption', 'moksa-points-for-woocommerce' ),
			'checkout_redeem_refund'  => __( 'Checkout redemption: refunded', 'moksa-points-for-woocommerce' ),
			'checkout_wallet'         => __( 'Checkout redemption', 'moksa-points-for-woocommerce' ),
			'wallet'                  => __( 'Store credit', 'moksa-points-for-woocommerce' ),
			'wallet_refund'           => __( 'Store credit: refunded', 'moksa-points-for-woocommerce' ),
			'giftcard'                => __( 'Gift card top-up', 'moksa-points-for-woocommerce' ),
			'giftcard_refund'         => __( 'Gift card top-up: refunded', 'moksa-points-for-woocommerce' ),
			'pointspack'              => __( 'Points pack purchase', 'moksa-points-for-woocommerce' ),
			'pointspack_refund'       => __( 'Points pack purchase: refunded', 'moksa-points-for-woocommerce' ),
			'transfer_in'             => __( 'Transfer received', 'moksa-points-for-woocommerce' ),
			'transfer_out'            => __( 'Transfer sent', 'moksa-points-for-woocommerce' ),
			'transfer_reversal'       => __( 'Auto-refund on failed transfer', 'moksa-points-for-woocommerce' ),
			'earn_clawback'           => __( 'Refund: earned points taken back', 'moksa-points-for-woocommerce' ),
			'refund'                  => __( 'Refund reversal', 'moksa-points-for-woocommerce' ),
			'expiry'                  => __( 'Points expiry', 'moksa-points-for-woocommerce' ),
			'affiliate_payout'        => __( 'Affiliate commission', 'moksa-points-for-woocommerce' ),
		);
	}
}
