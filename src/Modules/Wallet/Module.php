<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Wallet;

use Moksafopoi\Support\OrderMember;
use Moksafopoi\Api;
use Moksafopoi\Modules\AbstractModule;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\CheckoutGuard;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\ProductPoints;
use Moksafopoi\Support\UserLock;

defined( 'ABSPATH' ) || exit;

/**
 * 結帳儲值金折抵(錢包) — spend the store-credit balance (fed by {@see \Moksafopoi\Modules\GiftCard\Module}
 * gift cards + Cashback) at checkout. The customer chooses an NT$ amount on the cart; it is applied as a
 * negative cart fee, clamped by balance and the eligible cart total. At order time the amount is debited
 * once through the idempotent ledger (currency lane), stamped to order meta, and restored once on a
 * cancellation / refund. Mirrors the points {@see \Moksafopoi\Modules\CheckoutRedeem\Module}
 * exactly, on the amount_delta lane (1 credit = NT$1, so no conversion rate).
 *
 * No CPT / table: the in-progress choice lives in WC()->session, the committed spend in the ledger +
 * order meta. Works on both the classic [woocommerce_cart] and the block Cart/Checkout (Store API).
 * Honours per-product `_moksafopoi_no_redeem`.
 */
final class Module extends AbstractModule {

	private const SESSION_KEY  = 'moksafopoi_wallet_amount';
	private const PENDING_META = '_moksafopoi_wallet_pending';
	private const ORDER_META   = '_moksafopoi_wallet_amount';
	private const LEDGER_META  = '_moksafopoi_wallet_ledger_ref';
	public const NONCE         = 'moksafopoi_wallet';

	/**
	 * Amount behind the discount line the last cart calculation in this request added (-1: none ran).
	 * Checkout recalculates the cart just before it builds the order, so the stamp uses this and the
	 * debit always matches the discount on the order.
	 */
	private static float $fee_amount = -1.0;

	public function slug(): string {
		return 'wallet';
	}

	public function label(): string {
		return __( 'Checkout store credit redemption', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'spend';
	}

	public function tagline(): string {
		return __( 'Use your store credit balance to reduce the amount at checkout (clamped by balance / cart cap, idempotent deduction on order, refunded on refund).', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		add_action( 'woocommerce_cart_collaterals', array( self::class, 'render_panel' ) );
		add_filter( 'render_block', array( self::class, 'inject_after_block' ), 10, 2 );
		add_shortcode( 'moksafopoi_wallet', array( self::class, 'shortcode' ) );

		add_action( 'woocommerce_cart_calculate_fees', array( self::class, 'apply_fee' ), 20 ); // After the points discount line.

		add_action( 'wp_ajax_moksafopoi_apply_wallet', array( self::class, 'ajax_apply' ) );
		add_action( 'wp_ajax_moksafopoi_remove_wallet', array( self::class, 'ajax_remove' ) );

		StoreApi::register();

		add_action( 'woocommerce_checkout_create_order', array( self::class, 'stamp_pending' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'stamp_pending' ), 10, 1 );

		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'commit' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'commit' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'refund' ) );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'refund' ) );
		// A failed payment gives the deduction back; paying later or placing the order again spends it again.
		add_action( 'woocommerce_order_status_failed', array( self::class, 'refund' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );

		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/* ------------------------------------------------------------------ config */

	public static function max_percent(): float {
		$pct = (float) get_option( 'moksafopoi_wallet_max_percent', 100 );
		return min( 100.0, max( 0.0, $pct ) );
	}

	/* ------------------------------------------------------------------ math */

	/** Cart subtotal store credit may discount: eligible line totals (ex the no-redeem lines), pre-fee. */
	private static function eligible_total(): float {
		if ( ! WC()->cart ) {
			return 0.0;
		}
		$total = 0.0;
		foreach ( WC()->cart->get_cart() as $item ) {
			$product_id = (int) ( $item['product_id'] ?? 0 );
			if ( $product_id > 0 && ProductPoints::no_redeem( $product_id ) ) {
				continue;
			}
			$total += (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 );
		}
		return max( 0.0, $total );
	}

	/** Hard ceiling on the discount: eligible total × max-percent cap. */
	public static function max_discount(): float {
		$eligible = self::eligible_total();
		$cap      = $eligible * ( self::max_percent() / 100.0 );
		// A points discount on the same cart comes first; store credit covers only what is left, so
		// the two together never exceed the cart and no deduction is larger than its discount line.
		$left = $eligible - self::points_discount_in_cart();
		return max( 0.0, min( $cap, $left ) );
	}

	/** The points discount line already on the cart (added before store credit), as a positive amount. */
	private static function points_discount_in_cart(): float {
		if ( ! WC()->cart ) {
			return 0.0;
		}
		$fees = WC()->cart->fees_api()->get_fees();
		$fee  = $fees['moksafopoi-points-redemption'] ?? null;
		return is_object( $fee ) && isset( $fee->amount ) ? abs( (float) $fee->amount ) : 0.0;
	}

	/**
	 * Clamp a requested NT$ amount to [0 .. min(balance, max_discount)], floored to a whole dollar
	 * (TW whole-NT$ convention, house-safe). Returns the amount that will actually be spent.
	 */
	private static function clamp_amount( float $requested, float $balance ): float {
		if ( $requested <= 0 || $balance <= 0 ) {
			return 0.0;
		}
		if ( ! \Moksafopoi\Support\Rates::is_base_currency() ) {
			return 0.0; // Store credit is held in the base currency and is not converted.
		}
		$amount = min( $requested, $balance, self::max_discount() );
		return max( 0.0, floor( $amount ) );
	}

	/** The amount currently chosen in this session, re-clamped to the live balance + caps. */
	public static function chosen_amount(): float {
		if ( ! WC()->session ) {
			return 0.0;
		}
		$raw     = (float) WC()->session->get( self::SESSION_KEY, 0 );
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || $raw <= 0 ) {
			return 0.0;
		}
		return self::clamp_amount( $raw, Api::get_balance( $user_id ) );
	}

	/** Clamp a requested amount against the CURRENT user's balance + caps (Store API entrypoint). */
	public static function clamp_for_current( float $amount ): float {
		$user_id = get_current_user_id();
		return $user_id > 0 ? self::clamp_amount( $amount, Api::get_balance( $user_id ) ) : 0.0;
	}

	/** Set / clear the chosen wallet amount in session (validated). Used by the Store API callback. */
	public static function set_session_amount( float $amount ): float {
		if ( ! WC()->session ) {
			return 0.0;
		}
		$clamped = self::clamp_for_current( $amount );
		WC()->session->set( self::SESSION_KEY, $clamped );
		return $clamped;
	}

	/* ------------------------------------------------------------------ fee */

	public static function apply_fee( \WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$amount           = self::chosen_amount();
		self::$fee_amount = max( 0.0, $amount );
		if ( $amount <= 0 ) {
			return;
		}
		// Fixed id, so a custom label equal to another fee's name cannot make WooCommerce drop this line.
		$cart->fees_api()->add_fee(
			array(
				'id'      => 'moksafopoi-store-credit-redemption',
				'name'    => self::fee_label( $amount ),
				'amount'  => -$amount,
				'taxable' => false,
			)
		);
	}

	/**
	 * Name of the store-credit discount line; fixed in settings, else the translated default.
	 * `{amount}` in the setting is replaced by the amount used (plain number, no currency symbol).
	 */
	public static function fee_label( float $amount = 0.0 ): string {
		$label = trim( (string) get_option( 'moksafopoi_wallet_fee_label', '' ) );
		if ( '' === $label ) {
			return __( 'Store credit redemption', 'moksa-points-for-woocommerce' );
		}
		return str_replace( '{amount}', wc_format_decimal( max( 0.0, $amount ), wc_get_price_decimals(), true ), $label );
	}

	/* ------------------------------------------------------------------ UI */

	public static function render_panel(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! WC()->cart ) {
			return;
		}
		$balance = Api::get_balance( $user_id );
		if ( $balance <= 0 ) {
			return;
		}

		$chosen       = self::chosen_amount();
		$max_discount = self::max_discount();

		echo '<div class="moksafopoi-wallet-panel" id="moksafopoi-wallet-panel">';
		echo '<h2>' . esc_html__( 'Apply store credit', 'moksa-points-for-woocommerce' ) . '</h2>';
		echo '<p class="moksafopoi-wallet-balance">'
			. sprintf(
				/* translators: %s: store-credit balance, formatted as currency. */
				esc_html__( 'Your store credit balance: %s', 'moksa-points-for-woocommerce' ),
				wp_kses_post( wc_price( $balance ) )
			)
			. '</p>';
		echo '<p class="moksafopoi-wallet-max">'
			. sprintf(
				/* translators: %s: max discount amount. */
				esc_html__( 'Maximum redeemable this time: %s', 'moksa-points-for-woocommerce' ),
				wp_kses_post( wc_price( $max_discount ) )
			)
			. '</p>';

		if ( $chosen > 0 ) {
			echo '<p class="moksafopoi-wallet-applied">'
				. sprintf(
					/* translators: %s: applied discount amount. */
					esc_html__( 'Applied %s in store credit.', 'moksa-points-for-woocommerce' ),
					wp_kses_post( wc_price( $chosen ) )
				)
				. '</p>';
			echo '<button type="button" class="button moksafopoi-wallet-remove" '
				. 'data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '">'
				. esc_html__( 'Remove store credit', 'moksa-points-for-woocommerce' ) . '</button>';
		} else {
			$suggest = (int) floor( min( $balance, $max_discount ) );
			echo '<p class="moksafopoi-wallet-form">';
			echo '<label for="moksafopoi-wallet-input">' . esc_html__( 'Amount to apply (NT$)', 'moksa-points-for-woocommerce' ) . '</label> ';
			echo '<input type="number" id="moksafopoi-wallet-input" min="1" step="1" '
				. 'max="' . esc_attr( (string) $suggest ) . '" value="' . esc_attr( (string) $suggest ) . '"> ';
			echo '<button type="button" class="button moksafopoi-wallet-apply" '
				. 'data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '">'
				. esc_html__( 'Apply', 'moksa-points-for-woocommerce' ) . '</button>';
			echo '</p>';
		}
		echo '</div>';
	}

	/** Shortcode form of the panel (return a string, never echo). */
	public static function shortcode( $atts = array() ): string {
		ob_start();
		self::render_panel();
		return (string) ob_get_clean();
	}

	/**
	 * Append the wallet panel right after the WooCommerce Cart OR Checkout block.
	 *
	 * @param string              $content
	 * @param array<string,mixed> $block
	 */
	public static function inject_after_block( $content, $block ) {
		if ( is_admin() || empty( $block['blockName'] ) ) {
			return $content;
		}
		if ( 'woocommerce/cart' !== $block['blockName'] && 'woocommerce/checkout' !== $block['blockName'] ) {
			return $content;
		}
		ob_start();
		self::render_panel();
		return $content . (string) ob_get_clean();
	}

	public static function enqueue(): void {
		$on_cart_or_checkout = function_exists( 'is_cart' ) && ( is_cart() || ( function_exists( 'is_checkout' ) && is_checkout() ) );
		if ( ! $on_cart_or_checkout || get_current_user_id() <= 0 ) {
			return;
		}
		$rel  = 'src/Modules/Wallet/assets/js/wallet.js';
		$path = MOKSAFOPOI_PLUGIN_DIR . $rel;
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOPOI_VERSION;
		wp_enqueue_script( 'moksafopoi-wallet', MOKSAFOPOI_PLUGIN_URL . $rel, array( 'jquery' ), $ver, true );
		wp_localize_script(
			'moksafopoi-wallet',
			'moksafopoiWallet',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				/* translators: %s: NT$ amount discounted from store credit. */
				'appliedText' => __( 'Applied NT$%s in store credit.', 'moksa-points-for-woocommerce' ),
			)
		);
	}

	/* ------------------------------------------------------------------ AJAX */

	public static function ajax_apply(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! WC()->session ) {
			wp_send_json_error( array( 'message' => __( 'Please log in first.', 'moksa-points-for-woocommerce' ) ), 403 );
		}
		$requested = isset( $_POST['amount'] ) ? (float) sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : 0.0;
		$amount    = self::clamp_amount( $requested, Api::get_balance( $user_id ) );
		if ( $amount <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient store credit or invalid amount.', 'moksa-points-for-woocommerce' ) ) );
		}
		WC()->session->set( self::SESSION_KEY, $amount );
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}
		wp_send_json_success( array( 'amount' => $amount ) );
	}

	public static function ajax_remove(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( get_current_user_id() <= 0 || ! WC()->session ) {
			wp_send_json_error( array( 'message' => __( 'Please log in first.', 'moksa-points-for-woocommerce' ) ), 403 );
		}
		WC()->session->set( self::SESSION_KEY, 0 );
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}
		wp_send_json_success( array( 'amount' => 0 ) );
	}

	/* ------------------------------------------------------------------ commit / refund */

	/**
	 * Stamp the chosen amount onto the order at creation from the (here-reliable) session, so commit is
	 * session-independent.
	 *
	 * @param \WC_Order|mixed $order
	 */
	public static function stamp_pending( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 || ! WC()->session ) {
			return;
		}
		// The amount the discount line was computed from; without a cart calculation in this request,
		// re-clamp the session choice the same way the discount line does.
		$amount = self::$fee_amount >= 0
			? self::$fee_amount
			: self::clamp_amount( (float) WC()->session->get( self::SESSION_KEY, 0 ), Api::get_balance( $user_id ) );
		// Also stamped as 0 over an earlier attempt: an order placed again (WooCommerce reuses one whose
		// payment or validation failed) must replace what that attempt chose, not keep it.
		if ( $amount > 0 || '' !== (string) $order->get_meta( self::PENDING_META ) || '' !== (string) $order->get_meta( self::ORDER_META ) ) {
			$order->update_meta_data( self::PENDING_META, (string) max( 0.0, $amount ) );
		}
	}

	/**
	 * Debit the chosen store credit once, keyed on the order; persist to order meta. Reads the amount
	 * STAMPED ON THE ORDER (session-independent). Accepts both an int order id (classic) and a WC_Order
	 * (Store API) caller.
	 *
	 * @param \WC_Order|int|mixed $order
	 */
	public static function commit( $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$order_id = (int) $order->get_id();
		$user_id  = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		// Already committed: a replay does nothing; an order placed again settles the difference.
		if ( '' !== (string) $order->get_meta( self::ORDER_META ) ) {
			if ( '' !== (string) $order->get_meta( self::PENDING_META ) ) {
				CheckoutGuard::resume( $order );
				$fresh = wc_get_order( $order->get_id() ); // The status change above may have settled meta on its own copy.
				self::recommit( $fresh instanceof \WC_Order ? $fresh : $order );
			}
			return;
		}

		$amount = (float) $order->get_meta( self::PENDING_META );
		if ( $amount <= 0 && WC()->session ) {
			$amount = self::clamp_amount( (float) WC()->session->get( self::SESSION_KEY, 0 ), Api::get_balance( $user_id ) );
		}
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, 0 );
		}
		if ( $amount <= 0 ) {
			return;
		}
		// Serialise the balance read + debit per user so two orders for the same customer cannot spend the
		// same credit. All or nothing: the order already carries the discount for $amount, so a balance
		// that no longer covers it (another order spent it meanwhile) stops this checkout instead of
		// letting the discount through unpaid. Do NOT re-run the cart clamp (cart may be emptied now).
		// The per-order ORDER_META guard above is idempotency for ONE order only.
		$result = UserLock::with(
			$user_id,
			static function () use ( $order, $order_id, $user_id, $amount ): string {
				// Read the order again inside the lock: another request may have settled it while this one waited.
				$fresh = wc_get_order( $order_id );
				if ( $fresh instanceof \WC_Order ) {
					$order = $fresh;
				}
				if ( '' !== (string) $order->get_meta( self::ORDER_META ) ) {
					return 'applied';
				}
				if ( round( Api::get_balance( $user_id ), 2 ) < round( $amount, 2 ) ) {
					return 'insufficient';
				}

				$ref = 'wallet:' . $order_id;
				$ok  = Ledger::record_once(
					$user_id,
					0,
					'redeem',
					'wallet',
					$ref,
					array(
						'amount_delta' => -$amount,
						'order_id'     => $order_id,
						'note'         => __( 'Checkout store credit redemption', 'moksa-points-for-woocommerce' ),
					)
				);
				// record_once() is false both for "already written" and for a failed write; only the
				// first one means the credit was spent.
				if ( ! $ok && null === LedgerStore::row_for_ref( $user_id, 'wallet', $ref ) ) {
					return 'failed';
				}
				$order->update_meta_data( self::ORDER_META, (string) $amount );
				$order->update_meta_data( self::LEDGER_META, $ref );
				$order->delete_meta_data( self::PENDING_META );
				$order->save();
				return 'applied';
			}
		);

		if ( 'applied' === $result ) {
			return;
		}
		$shown = wc_format_decimal( $amount, 2, true );
		if ( 'insufficient' === $result ) {
			CheckoutGuard::reject(
				$order,
				'moksafopoi_credit_insufficient',
				__( 'Your store credit balance has changed and no longer covers the store credit discount. Please check your balance and place the order again.', 'moksa-points-for-woocommerce' ),
				sprintf(
					/* translators: %s: store credit amount the order's discount needed. */
					__( 'Cancelled at checkout: the store credit balance no longer covered the %s used for the discount (another order spent it first).', 'moksa-points-for-woocommerce' ),
					$shown
				)
			);
		}
		// Lock busy (WP_Error) or the ledger write failed.
		CheckoutGuard::reject(
			$order,
			'moksafopoi_credit_unavailable',
			__( 'Your store credit could not be used just now. Please try placing the order again.', 'moksa-points-for-woocommerce' ),
			sprintf(
				/* translators: %s: store credit amount the order's discount needed. */
				__( 'Cancelled at checkout: the store credit of %s for the discount could not be deducted (system busy or ledger write failed).', 'moksa-points-for-woocommerce' ),
				$shown
			)
		);
	}

	/**
	 * An order placed again after its store credit was already deducted (WooCommerce reuses an order
	 * whose payment failed): deduct or give back the difference so the credit spent matches the
	 * discount the order now carries.
	 */
	private static function recommit( \WC_Order $order ): void {
		$order_id = (int) $order->get_id();
		$user_id  = (int) $order->get_customer_id();
		$result   = UserLock::with(
			$user_id,
			static function () use ( $order, $order_id, $user_id ): string {
				// Decided from the ledger, which every request reads afresh; the order object may be a copy
				// read before another request settled the same submission. Requests for the same state
				// compute the same references, so only one of them books.
				$want  = round( max( 0.0, (float) $order->get_meta( self::PENDING_META ) ), 2 );
				$spent = round( -LedgerStore::credit_for_order_source( $user_id, $order_id, 'wallet' ), 2 );
				$delta = round( $want - $spent, 2 );
				// Credit a failed payment gave back is spent again first, so the order's give-backs net
				// to zero and a later cancellation gives back what this attempt spent.
				$given = max( 0.0, round( LedgerStore::credit_for_order_source( $user_id, $order_id, 'wallet_refund' ), 2 ) );
				$need  = round( $given + max( 0.0, $delta ), 2 );
				if ( $need > 0 && round( Api::get_balance( $user_id ), 2 ) < $need ) {
					return 'insufficient';
				}
				if ( $given > 0 ) {
					Ledger::record_once(
						$user_id,
						0,
						'redeem',
						'wallet_refund',
						self::recharge_ref( $user_id, $order_id ),
						array(
							'amount_delta' => -$given,
							'order_id'     => $order_id,
							'note'         => __( 'Store credit spent again: the order was placed again', 'moksa-points-for-woocommerce' ),
						)
					);
				}
				if ( 0.0 !== $delta ) {
					$ref = 'wallet:' . $order_id . ':' . ( LedgerStore::count_ref_prefix( $user_id, 'wallet', 'wallet:' . $order_id . ':' ) + 1 );
					$ok    = Ledger::record_once(
						$user_id,
						0,
						'redeem',
						'wallet',
						$ref,
						array(
							'amount_delta' => -$delta,
							'order_id'     => $order_id,
							'note'         => __( 'Checkout store credit redemption changed when the order was placed again', 'moksa-points-for-woocommerce' ),
						)
					);
					if ( ! $ok && null === LedgerStore::row_for_ref( $user_id, 'wallet', $ref ) ) {
						return 'failed';
					}
				}
				$order->update_meta_data( self::ORDER_META, (string) $want );
				$order->delete_meta_data( self::PENDING_META );
				$order->save();
				return 'applied';
			}
		);
		if ( 'applied' === $result ) {
			return;
		}
		CheckoutGuard::reject(
			$order,
			'insufficient' === $result ? 'moksafopoi_credit_insufficient' : 'moksafopoi_credit_unavailable',
			'insufficient' === $result
				? __( 'Your store credit balance has changed and no longer covers the store credit discount. Please check your balance and place the order again.', 'moksa-points-for-woocommerce' )
				: __( 'Your store credit could not be used just now. Please try placing the order again.', 'moksa-points-for-woocommerce' ),
			__( 'Cancelled at checkout: the change in store credit used when the order was placed again could not be deducted.', 'moksa-points-for-woocommerce' )
		);
	}

	/** Restore the spent store credit once when the order is cancelled / refunded (idempotent). */
	public static function refund( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$amount = (float) $order->get_meta( self::ORDER_META );
		if ( $amount <= 0 ) {
			return;
		}
		$user_id = OrderMember::of( $order, array( 'wallet' ) );
		if ( $user_id <= 0 ) {
			return;
		}
		// What is still spent on the order comes back, read from the ledger; each time the credit was
		// spent again starts a new round of references.
		$work = static function () use ( $order_id, $user_id ): void {
			$owed = round( -LedgerStore::credit_for_order_source( $user_id, $order_id, 'wallet' ) - LedgerStore::credit_for_order_source( $user_id, $order_id, 'wallet_refund' ), 2 );
			if ( $owed <= 0 ) {
				return;
			}
			$round = LedgerStore::count_ref_prefix( $user_id, 'wallet_refund', 'wallet_recharge:' . $order_id . ':' );
			Ledger::record_once(
				$user_id,
				0,
				'adjust',
				'wallet_refund',
				'wallet_refund:' . $order_id . ( $round > 0 ? ':r' . $round : '' ),
				array(
					'amount_delta' => $owed,
					'order_id'     => $order_id,
					'note'         => __( 'Checkout store credit refund', 'moksa-points-for-woocommerce' ),
				)
			);
		};
		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'refund' ), array( $order_id ), array( $order->get_status() ) );
		}
	}

	/** Reference for spending given-back credit again: the next number after those already booked. */
	private static function recharge_ref( int $user_id, int $order_id ): string {
		return 'wallet_recharge:' . $order_id . ':' . ( LedgerStore::count_ref_prefix( $user_id, 'wallet_refund', 'wallet_recharge:' . $order_id . ':' ) + 1 );
	}

	/**
	 * A cancelled order put back to an active status keeps its store-credit discount, so the credit its
	 * cancellation gave back is spent again (even past zero: the order already carries the discount).
	 *
	 * @param int    $order_id
	 * @param string $from
	 * @param string $to
	 */
	public static function on_status_changed( $order_id, $from = '', $to = '' ): void {
		if ( ! in_array( $from, array( 'cancelled', 'failed' ), true ) || ! in_array( $to, array( 'pending', 'on-hold', 'processing', 'completed' ), true ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = OrderMember::of( $order, array( 'wallet' ) );
		if ( $user_id <= 0 ) {
			return;
		}
		$work = static function () use ( $order, $user_id ): void {
			$order_id = (int) $order->get_id();
			$given    = round( LedgerStore::credit_for_order_source( $user_id, $order_id, 'wallet_refund' ), 2 );
			if ( $given <= 0 ) {
				return;
			}
			Ledger::record_once(
				$user_id,
				0,
				'redeem',
				'wallet_refund',
				self::recharge_ref( $user_id, $order_id ),
				array(
					'amount_delta' => -$given,
					'order_id'     => $order_id,
					'note'         => __( 'Store credit spent again: the cancelled order is active again', 'moksa-points-for-woocommerce' ),
				)
			);
		};
		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'on_status_changed' ), array( (int) $order_id, $from, $to ), array( $order->get_status() ) );
		}
	}
}
