<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Stops a checkout whose points / store-credit discount can no longer be paid for.
 *
 * The discount line is put on the order before the balance is spent (the spend runs on
 * `woocommerce_checkout_order_processed` / `woocommerce_store_api_checkout_order_processed`, still
 * before payment). Two checkouts sent at the same moment can therefore both carry the discount while
 * only the first finds enough balance. The second must not go through with a discount nobody paid
 * for: it is cancelled (a cancelled order cannot be paid later from the account page) and the
 * checkout request fails with a message, which both checkout flows show to the shopper.
 */
final class CheckoutGuard {

	private const ROUTE_EXCEPTION = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';

	/**
	 * An order whose payment failed and that is being placed again goes back to pending first, so a
	 * second failed payment is a new move to failed and gives the deduction back again.
	 */
	public static function resume( \WC_Order $order ): void {
		if ( 'failed' === $order->get_status() ) {
			$order->update_status( 'pending', __( 'Placed again after a failed payment.', 'moksa-points-for-woocommerce' ) );
		}
	}

	/**
	 * Cancel the order and abort the checkout request.
	 *
	 * @param \WC_Order $order   The order being checked out.
	 * @param string    $code    Machine-readable reason.
	 * @param string    $message Message shown to the shopper (plain text).
	 * @param string    $note    Order note for the shop.
	 * @throws \Exception Always; both checkout flows turn it into an error for the shopper.
	 */
	public static function reject( \WC_Order $order, string $code, string $message, string $note ): void {
		$order->update_status( 'cancelled', $note );

		if ( class_exists( self::ROUTE_EXCEPTION ) ) {
			$class = self::ROUTE_EXCEPTION;
			throw new $class( sanitize_key( $code ), esc_html( $message ), 409 );
		}
		throw new \Exception( esc_html( $message ) );
	}
}
