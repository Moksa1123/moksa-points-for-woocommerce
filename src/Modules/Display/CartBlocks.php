<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Display;

defined( 'ABSPATH' ) || exit;

/**
 * The cart earning hint in the Cart and Checkout blocks. WooCommerce sends the finished text with every
 * cart answer, so it follows quantities, coupons and redemption; the script only shows it under the
 * totals. The script loads only where one of the two blocks is on the page.
 */
final class CartBlocks {

	private const EXTENSION_NAMESPACE = 'moksafopoi-earn';
	private const HANDLE              = 'moksafopoi-cart-earn';

	public static function init(): void {
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_data();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_data' ) );
		}
		add_filter( 'render_block_woocommerce/cart', array( self::class, 'with_script' ) );
		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'with_script' ) );
	}

	public static function register_data(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CartSchema' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
				'namespace'       => self::EXTENSION_NAMESPACE,
				'data_callback'   => array( self::class, 'data' ),
				'schema_callback' => array( self::class, 'schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/** @return array{label:string,html:string} Empty text when there is nothing to show. */
	public static function data(): array {
		$html = Frontend::cart_hint();
		return array(
			'label' => '' === $html ? '' : __( 'Estimated earning', 'moksa-points-for-woocommerce' ),
			'html'  => $html,
		);
	}

	/** @return array<string,mixed> */
	public static function schema(): array {
		$text = array(
			'type'     => 'string',
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		return array(
			'label' => $text,
			'html'  => $text,
		);
	}

	/** @param string $content Rendered block, returned as it is. */
	public static function with_script( $content ) {
		$rel  = 'src/Modules/Display/assets/js/cart-earn.js';
		$path = MOKSAFOPOI_PLUGIN_DIR . $rel;
		wp_enqueue_script(
			self::HANDLE,
			MOKSAFOPOI_PLUGIN_URL . $rel,
			array( 'wc-blocks-checkout', 'wp-element', 'wp-plugins' ),
			file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOPOI_VERSION,
			true
		);
		return $content;
	}
}
