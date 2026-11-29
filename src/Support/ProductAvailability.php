<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a product may be handed out for points right now.
 *
 * A member chooses the product id, so the id alone proves nothing: the product must still exist, be in
 * stock (and have at least one unit when stock is managed), and — for products a member picks from the
 * catalogue — be published. A gift the shop itself attached to a reward may be private or hidden (shops
 * often keep gift items out of the catalogue), so that path only checks stock.
 */
final class ProductAvailability {

	/**
	 * @param int  $product_id     Product id (a variation id is fine).
	 * @param bool $must_be_public True when the member picked the product: it must be published.
	 * @return true|\WP_Error
	 */
	public static function check( int $product_id, bool $must_be_public ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return new \WP_Error( 'moksafopoi_product_missing', __( 'This product is no longer available.', 'moksa-points-for-woocommerce' ) );
		}

		if ( $must_be_public ) {
			$parent_id = (int) $product->get_parent_id();
			$parent    = $parent_id > 0 ? wc_get_product( $parent_id ) : null;
			$status    = $parent instanceof \WC_Product ? $parent->get_status() : $product->get_status();
			if ( 'publish' !== $status || ( $parent_id > 0 && 'publish' !== $product->get_status() ) ) {
				return new \WP_Error( 'moksafopoi_product_unavailable', __( 'This product is not available for redemption.', 'moksa-points-for-woocommerce' ) );
			}
		}

		if ( ! $product->is_in_stock() || ( $product->managing_stock() && ! $product->has_enough_stock( 1 ) ) ) {
			return new \WP_Error( 'moksafopoi_product_out_of_stock', __( 'This product is out of stock.', 'moksa-points-for-woocommerce' ) );
		}

		return true;
	}

	private function __construct() {}
}
