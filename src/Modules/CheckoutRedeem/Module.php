<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\CheckoutRedeem;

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
 * 結帳點數折抵 — the YITH-style "spend your points at checkout" wallet. A member chooses how many
 * points to apply on the cart page; the matching NT$ amount is added as a negative cart fee
 * (clamped by min/step/balance and by the max-percent / max-fixed / cart-eligible-total caps).
 * At order time the *actual* discounted points are debited once through the idempotent ledger
 * (keyed on the order), written to order meta, and refunded once if the order is cancelled/refunded.
 *
 * No CPT, no custom table — the in-progress choice lives in WC()->session; the committed spend
 * lives in the ledger + order meta. Honours per-product `_moksafopoi_no_redeem`.
 */
final class Module extends AbstractModule {

	private const SESSION_KEY = 'moksafopoi_redeem_points';
	private const PENDING_META = '_moksafopoi_redeem_pending';
	private const ORDER_META  = '_moksafopoi_redeem_points';
	private const LEDGER_META = '_moksafopoi_redeem_ledger_ref';
	/** Cumulative points given back so far (partial refunds). */
	private const RESTORED_META = '_moksafopoi_redeem_restored';
	public const NONCE        = 'moksafopoi_checkout_redeem';

	/**
	 * Points behind the discount line the last cart calculation in this request added (-1: none ran).
	 * Checkout recalculates the cart just before it builds the order, so this is exactly what the order's
	 * discount line was computed from; the stamp uses it so the debit always matches the discount.
	 */
	private static int $fee_points = -1;

	public function slug(): string {
		return 'checkoutredeem';
	}

	public function label(): string {
		return __( 'Checkout points redemption', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'spend';
	}

	public function tagline(): string {
		return __( 'Redeem points for an amount at cart / checkout (clamped by min/step/balance/cap; idempotent deduction on order, refunded on refund)', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		// Classic [woocommerce_cart] shortcode cart.
		add_action( 'woocommerce_cart_collaterals', array( self::class, 'render_panel' ) );
		// Modern Cart / Checkout blocks (the WooCommerce default): append the panel after the rendered
		// block, so block-based stores — the majority of new installs — get the redeem UI on both the
		// cart AND the checkout page.
		add_filter( 'render_block', array( self::class, 'inject_after_block' ), 10, 2 );
		// And a placeable shortcode for any layout.
		add_shortcode( 'moksafopoi_redeem', array( self::class, 'shortcode' ) );

		add_action( 'woocommerce_cart_calculate_fees', array( self::class, 'apply_fee' ) );

		// Apply / remove via WC AJAX (logged-in customers) — the classic-cart path.
		add_action( 'wp_ajax_moksafopoi_apply_redeem', array( self::class, 'ajax_apply' ) );
		add_action( 'wp_ajax_moksafopoi_remove_redeem', array( self::class, 'ajax_remove' ) );

		// Native block Cart/Checkout: Store API endpoint data + update callback (no full reload).
		// Not needed in wp-admin: the cart and checkout blocks reach it through REST or the storefront.
		if ( ! is_admin() ) {
			StoreApi::register();
		}

		// Land the chosen points ON THE ORDER at creation (session is reliable here, and Block
		// checkout only hands us the order object) so commit never depends on a late/lost session.
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'stamp_pending' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'stamp_pending' ), 10, 1 );

		// Commit (debit) + refund. commit() normalises both the classic int order-id and the
		// Store-API WC_Order caller, and reads the points from order meta — not the session.
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'commit' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'commit' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'refund' ) );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'refund' ) );
		// A failed payment gives the deduction back; paying later or placing the order again spends it again.
		add_action( 'woocommerce_order_status_failed', array( self::class, 'refund' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		// A partial refund gives back the same share of the points spent on the order.
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 10, 2 );

		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/* ------------------------------------------------------------------ config */

	public static function redeem_rate(): int {
		return \Moksafopoi\Support\Rates::redeem_rate();
	}

	public static function min_points(): int {
		return max( 0, (int) get_option( 'moksafopoi_redeem_min_points', 100 ) );
	}

	public static function step(): int {
		return max( 1, (int) get_option( 'moksafopoi_redeem_step', 100 ) );
	}

	public static function max_percent(): float {
		$pct = (float) get_option( 'moksafopoi_redeem_max_percent', 100 );
		return min( 100.0, max( 0.0, $pct ) );
	}

	public static function max_fixed(): float {
		return max( 0.0, (float) get_option( 'moksafopoi_redeem_max_fixed', 0 ) );
	}

	/** Product subtotal the cart must reach before points can be used (0 = no minimum). */
	public static function min_order(): float {
		return max( 0.0, (float) get_option( 'moksafopoi_redeem_min_order', 0 ) );
	}

	/** Product subtotal including tax, before coupons and before points; shipping and fees excluded. */
	public static function order_subtotal(): float {
		if ( ! WC()->cart ) {
			return 0.0;
		}
		return max( 0.0, (float) WC()->cart->get_subtotal() + (float) WC()->cart->get_subtotal_tax() );
	}

	/**
	 * Whether the cart is still under the minimum order for redemption. The minimum is set in the
	 * shop's base currency; a cart in another currency is converted before comparing.
	 */
	public static function below_min_order(): bool {
		$min = self::min_order();
		return $min > 0 && \Moksafopoi\Support\Rates::to_base( self::order_subtotal() ) + 0.000001 < $min;
	}

	/** The minimum order in the currency the cart is shown in. */
	public static function min_order_display(): float {
		$rate = \Moksafopoi\Support\Rates::to_base( 1.0 );
		return $rate > 0 ? self::min_order() / $rate : self::min_order();
	}

	/* ------------------------------------------------------------------ math */

	/**
	 * The cart subtotal that points are allowed to discount: line totals minus any line whose
	 * product is flagged `_moksafopoi_no_redeem`. Computed pre-fee so our own fee never feeds back.
	 */
	private static function eligible_total(): float {
		if ( ! WC()->cart ) {
			return 0.0;
		}
		// Redemption gates: block while a coupon is applied (option), and require a minimum member tier
		// (option, only enforced when moformember is present). A failed gate makes NOTHING eligible, so
		// the discount clamps to 0 — self-correcting even if points were chosen earlier in the session.
		if ( ! self::redemption_allowed( get_current_user_id() ) || self::below_min_order() ) {
			return 0.0;
		}

		$only_cats = self::redeem_only_cats();
		$total     = 0.0;
		foreach ( WC()->cart->get_cart() as $item ) {
			$product_id = (int) ( $item['product_id'] ?? 0 );
			if ( $product_id > 0 && ProductPoints::no_redeem( $product_id ) ) {
				continue;
			}
			// Category whitelist: when set, only line items in one of those categories (or a subcategory)
			// count toward the redeemable total.
			if ( array() !== $only_cats && ! self::product_in_cats( $product_id, $only_cats ) ) {
				continue;
			}
			$total += (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 );
		}
		return max( 0.0, $total );
	}

	/**
	 * Whether points redemption is permitted right now for a user: not blocked by an applied coupon
	 * (option) and meeting the minimum member tier (option; a no-op when moformember is absent).
	 */
	public static function redemption_allowed( int $user_id ): bool {
		if ( 'yes' === get_option( 'moksafopoi_redeem_block_with_coupon', 'no' )
			&& WC()->cart && ! empty( WC()->cart->get_applied_coupons() ) ) {
			return false;
		}
		$min_tier = sanitize_key( (string) get_option( 'moksafopoi_redeem_min_tier', '' ) );
		if ( '' !== $min_tier && function_exists( 'moformember_meets_tier' ) && ! moformember_meets_tier( $user_id, $min_tier ) ) {
			return false;
		}
		return true;
	}

	/** The configured redeem-only category term ids (CSV option), or [] when unrestricted. */
	private static function redeem_only_cats(): array {
		$raw = (string) get_option( 'moksafopoi_redeem_only_cats', '' );
		$ids = array();
		foreach ( preg_split( '/[\s,]+/', $raw ) ?: array() as $tok ) {
			$tok = (int) trim( $tok );
			if ( $tok > 0 ) {
				$ids[] = $tok;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/** Whether a product belongs to any of $cats (product_cat), including via a parent (ancestor) term. */
	public static function product_in_cats( int $product_id, array $cats ): bool {
		if ( $product_id <= 0 || array() === $cats ) {
			return false;
		}
		$terms = wc_get_product_term_ids( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return false;
		}
		$all = array();
		foreach ( $terms as $tid ) {
			$tid   = (int) $tid;
			$all[] = $tid;
			foreach ( (array) get_ancestors( $tid, 'product_cat' ) as $anc ) {
				$all[] = (int) $anc;
			}
		}
		return array() !== array_intersect( $all, array_map( 'intval', $cats ) );
	}

	/** Hard ceiling on the discount amount given the caps + the eligible cart total. */
	public static function max_discount(): float {
		$eligible = self::eligible_total();
		$cap      = $eligible * ( self::max_percent() / 100.0 );
		$fixed    = self::max_fixed();
		if ( $fixed > 0 ) {
			$cap = min( $cap, $fixed );
		}
		return max( 0.0, min( $cap, $eligible ) );
	}

	/**
	 * Clamp a requested point count to [0 | min..balance], snapped DOWN to the step, then capped so
	 * the resulting discount never exceeds max_discount(). Returns the points that will actually burn.
	 */
	private static function clamp_points( int $requested, int $balance ): int {
		if ( $requested <= 0 || $balance <= 0 ) {
			return 0;
		}
		if ( \Moksafopoi\Support\Migration\LegacyJob::frozen() ) {
			return 0; // Paused while points are being imported.
		}
		$points = min( $requested, $balance );

		$step = self::step();
		$points = intdiv( $points, $step ) * $step; // snap down to a whole step

		if ( $points < self::min_points() ) {
			return 0;
		}

		// Cap by the maximum allowed discount (convert back to points, snapped down to a step).
		$max_discount     = self::max_discount();
		$max_points_by_cap = (int) floor( $max_discount * self::redeem_rate() );
		if ( $points > $max_points_by_cap ) {
			$points = intdiv( $max_points_by_cap, $step ) * $step;
		}
		// The minimum holds after the cap too: a small cart whose cap is under it cannot use points.
		if ( $points < self::min_points() ) {
			return 0;
		}

		return max( 0, $points );
	}

	/** NT$ discount produced by burning $points (floor — house-safe). */
	public static function discount_for( int $points ): float {
		if ( $points <= 0 ) {
			return 0.0;
		}
		return floor( (float) $points / self::redeem_rate() );
	}

	/** The points currently chosen in this session, re-clamped to live balance + caps. */
	public static function chosen_points(): int {
		if ( ! WC()->session ) {
			return 0;
		}
		$raw     = (int) WC()->session->get( self::SESSION_KEY, 0 );
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || $raw <= 0 ) {
			return 0;
		}
		return self::clamp_points( $raw, Api::get_points( $user_id ) );
	}

	/** Clamp a requested point count against the CURRENT user's balance + caps (Store API entrypoint). */
	public static function clamp_for_current( int $points ): int {
		$user_id = get_current_user_id();
		return $user_id > 0 ? self::clamp_points( $points, Api::get_points( $user_id ) ) : 0;
	}

	/** Set / clear the chosen redeem points in session (validated). Used by the Store API callback. */
	public static function set_session_points( int $points ): int {
		if ( ! WC()->session ) {
			return 0;
		}
		$clamped = self::clamp_for_current( $points );
		WC()->session->set( self::SESSION_KEY, $clamped );
		return $clamped;
	}

	/* ------------------------------------------------------------------ fee */

	public static function apply_fee( \WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$points           = self::chosen_points();
		$discount         = self::discount_for( $points );
		self::$fee_points = $discount > 0 ? $points : 0;
		if ( $discount <= 0 ) {
			return;
		}
		// A fixed id: WooCommerce derives the id from the name otherwise, and a second line with the same
		// name (a custom label equal to another fee's) would be dropped while the points are still spent.
		$cart->fees_api()->add_fee(
			array(
				'id'      => 'moksafopoi-points-redemption',
				'name'    => self::fee_label( $points ),
				'amount'  => -$discount,
				'taxable' => false,
			)
		);
	}

	/* ------------------------------------------------------------------ UI */

	public static function render_panel(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! WC()->cart ) {
			return;
		}
		$balance = Api::get_points( $user_id );
		if ( $balance <= 0 ) {
			return;
		}

		$chosen        = self::chosen_points();
		$chosen_amount = self::discount_for( $chosen );
		$max_discount  = self::max_discount();
		$rate          = self::redeem_rate();

		echo '<div class="moksafopoi-redeem-panel" id="moksafopoi-redeem-panel">';
		echo '<h2>' . esc_html__( 'Use points redemption', 'moksa-points-for-woocommerce' ) . '</h2>';

		echo '<p class="moksafopoi-redeem-balance">'
			. sprintf(
				/* translators: 1: points balance, 2: redeem rate (points per NT$1). */
				esc_html__( 'You have %1$s point(s) (every %2$s point(s) is worth NT$1).', 'moksa-points-for-woocommerce' ),
				esc_html( number_format( $balance ) ),
				esc_html( number_format( $rate ) )
			)
			. '</p>';
		if ( $chosen <= 0 && self::below_min_order() ) {
			echo '<p class="moksafopoi-redeem-min-order">'
				. sprintf(
					/* translators: 1: minimum product subtotal, 2: current product subtotal; both formatted as currency. */
					esc_html__( 'Points can be used once your products reach %1$s (now %2$s).', 'moksa-points-for-woocommerce' ),
					wp_kses_post( wc_price( self::min_order_display() ) ),
					wp_kses_post( wc_price( self::order_subtotal() ) )
				)
				. '</p></div>';
			return;
		}

		echo '<p class="moksafopoi-redeem-max">'
			. sprintf(
				/* translators: %s: max discount amount, formatted as currency. */
				esc_html__( 'Maximum redeemable this time: %s', 'moksa-points-for-woocommerce' ),
				wp_kses_post( wc_price( $max_discount ) )
			)
			. '</p>';

		// Both states are printed and one is hidden, so the block cart can switch between them without
		// loading the page again.
		$used = $chosen > 0;
		echo '<p class="moksafopoi-redeem-applied"' . ( $used ? '' : ' style="display:none"' ) . '>'
			. sprintf(
				/* translators: 1: points used, 2: discount amount. */
				esc_html__( 'Used %1$s point(s), redeemed %2$s.', 'moksa-points-for-woocommerce' ),
				esc_html( number_format( $chosen ) ),
				wp_kses_post( wc_price( $chosen_amount ) )
			)
			. '</p>';
		echo '<button type="button" class="button moksafopoi-redeem-remove"' . ( $used ? '' : ' style="display:none"' ) . ' '
			. 'data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '">'
			. esc_html__( 'Remove points redemption', 'moksa-points-for-woocommerce' ) . '</button>';

		echo '<p class="moksafopoi-redeem-form"' . ( $used ? ' style="display:none"' : '' ) . '>';
		echo '<label for="moksafopoi-redeem-input">' . esc_html__( 'Points to use', 'moksa-points-for-woocommerce' ) . '</label> ';
		echo '<input type="number" id="moksafopoi-redeem-input" min="' . esc_attr( (string) self::min_points() ) . '" '
			. 'step="' . esc_attr( (string) self::step() ) . '" max="' . esc_attr( (string) $balance ) . '" '
			. 'value="' . esc_attr( (string) self::min_points() ) . '"> ';
		echo '<button type="button" class="button moksafopoi-redeem-apply" '
			. 'data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '">'
			. esc_html__( 'Apply', 'moksa-points-for-woocommerce' ) . '</button>';
		echo '</p>';
		echo '<p class="description moksafopoi-redeem-form"' . ( $used ? ' style="display:none"' : '' ) . '>'
			. sprintf(
				/* translators: 1: minimum points, 2: step. */
				esc_html__( 'Minimum %1$s point(s), in increments of %2$s point(s).', 'moksa-points-for-woocommerce' ),
				esc_html( number_format( self::min_points() ) ),
				esc_html( number_format( self::step() ) )
			)
			. '</p>';
		echo '</div>';
	}

	/** Shortcode form of the panel (return a string, never echo). */
	public static function shortcode( $atts = array() ): string {
		ob_start();
		self::render_panel();
		return (string) ob_get_clean();
	}

	/**
	 * Append the redeem panel right after the WooCommerce Cart OR Checkout block so block-based
	 * stores get the same UI on both pages. Only touches those two blocks; everything else passes
	 * through untouched.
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
		$rel  = 'src/Modules/CheckoutRedeem/assets/js/redeem.js';
		$path = MOKSAFOPOI_PLUGIN_DIR . $rel;
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOPOI_VERSION;
		wp_enqueue_script( 'moksafopoi-redeem', MOKSAFOPOI_PLUGIN_URL . $rel, array( 'jquery' ), $ver, true );
		wp_localize_script(
			'moksafopoi-redeem',
			'moksafopoiRedeem',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'rate'        => self::redeem_rate(),
				/* translators: %1$s: points used; %2$s: NT$ amount discounted. */
				'appliedText' => __( 'Used %1$s point(s), redeemed NT$%2$s.', 'moksa-points-for-woocommerce' ),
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
		$requested = isset( $_POST['points'] ) ? absint( wp_unslash( $_POST['points'] ) ) : 0;
		$points    = self::clamp_points( $requested, Api::get_points( $user_id ) );
		if ( $points <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient points or usage threshold not met.', 'moksa-points-for-woocommerce' ) ) );
		}
		WC()->session->set( self::SESSION_KEY, $points );
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}
		wp_send_json_success(
			array(
				'points'   => $points,
				'discount' => self::discount_for( $points ),
			)
		);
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
		wp_send_json_success( array( 'points' => 0 ) );
	}

	/* ------------------------------------------------------------------ commit / refund */

	/**
	 * Stamp the chosen points onto the order at creation, from the (here-reliable) session, so the
	 * commit step is session-independent. Already clamped against caps here, while the cart is live.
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
		// The points the discount line was computed from; without a cart calculation in this request,
		// re-clamp the session choice the same way the discount line does.
		$points = self::$fee_points >= 0
			? self::$fee_points
			: self::clamp_points( (int) WC()->session->get( self::SESSION_KEY, 0 ), Api::get_points( $user_id ) );
		// Also stamped as 0 over an earlier attempt: an order placed again (WooCommerce reuses one whose
		// payment or validation failed) must replace what that attempt chose, not keep it.
		if ( $points > 0 || '' !== (string) $order->get_meta( self::PENDING_META ) || '' !== (string) $order->get_meta( self::ORDER_META ) ) {
			$order->update_meta_data( self::PENDING_META, (string) max( 0, $points ) );
		}
	}

	/**
	 * Debit the chosen points once, keyed on the order; persist to order meta. Reads the points
	 * STAMPED ON THE ORDER at creation (session-independent), so Store-API / deferred-payment flows
	 * still debit. Accepts both an int order id (classic) and a WC_Order (Store API) caller.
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

		$points = (int) $order->get_meta( self::PENDING_META );
		if ( $points <= 0 && WC()->session ) {
			// Fallback for any flow that skipped a create-order hook (cart still present then).
			$points = self::clamp_points( (int) WC()->session->get( self::SESSION_KEY, 0 ), Api::get_points( $user_id ) );
		}
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, 0 );
		}
		if ( $points <= 0 ) {
			return;
		}
		// Serialise the balance read + debit per user so two orders for the same customer cannot spend the
		// same points. All or nothing: the order already carries the discount for $points, so a balance
		// that no longer covers it (another order spent it meanwhile) stops this checkout instead of
		// letting the discount through unpaid. Do NOT re-run the cart-based clamp (the cart may already be
		// emptied here). The per-order ORDER_META guard above is idempotency for ONE order only.
		$result = UserLock::with(
			$user_id,
			static function () use ( $order, $order_id, $user_id, $points ): string {
				// Read the order again inside the lock: another request may have settled it while this one waited.
				$fresh = wc_get_order( $order_id );
				if ( $fresh instanceof \WC_Order ) {
					$order = $fresh;
				}
				if ( '' !== (string) $order->get_meta( self::ORDER_META ) ) {
					return 'applied';
				}
				if ( Api::get_points( $user_id ) < $points ) {
					return 'insufficient';
				}

				$ref = 'checkout:' . $order_id;
				$ok  = Ledger::record_once(
					$user_id,
					-$points,
					'redeem',
					'checkout_redeem',
					$ref,
					array(
						'order_id' => $order_id,
						'note'     => __( 'Checkout points redemption', 'moksa-points-for-woocommerce' ),
						'meta'     => array( 'discount' => self::discount_for( $points ) ),
					)
				);
				// record_once() is false both for "already written" and for a failed write; only the
				// first one means the points were spent.
				if ( ! $ok && null === LedgerStore::row_for_ref( $user_id, 'checkout_redeem', $ref ) ) {
					return 'failed';
				}
				$order->update_meta_data( self::ORDER_META, (string) $points );
				$order->update_meta_data( self::LEDGER_META, $ref );
				$order->delete_meta_data( self::PENDING_META );
				$order->save();
				return 'applied';
			}
		);

		if ( 'applied' === $result ) {
			return;
		}
		if ( 'insufficient' === $result ) {
			CheckoutGuard::reject(
				$order,
				'moksafopoi_points_insufficient',
				__( 'Your points balance has changed and no longer covers the points discount. Please check your points and place the order again.', 'moksa-points-for-woocommerce' ),
				sprintf(
					/* translators: %d: points the order's discount needed. */
					__( 'Cancelled at checkout: the points balance no longer covered the %d point(s) used for the discount (another order spent them first).', 'moksa-points-for-woocommerce' ),
					$points
				)
			);
		}
		// Lock busy (WP_Error) or the ledger write failed.
		CheckoutGuard::reject(
			$order,
			'moksafopoi_points_unavailable',
			__( 'Your points could not be used just now. Please try placing the order again.', 'moksa-points-for-woocommerce' ),
			sprintf(
				/* translators: %d: points the order's discount needed. */
				__( 'Cancelled at checkout: the %d point(s) for the discount could not be deducted (system busy or ledger write failed).', 'moksa-points-for-woocommerce' ),
				$points
			)
		);
	}

	/**
	 * An order placed again after its points were already deducted (WooCommerce reuses an order whose
	 * payment failed): deduct or give back the difference so the points spent match the discount the
	 * order now carries.
	 */
	/** Reference for spending given-back points again: the next number after those already booked. */
	private static function recharge_ref( int $user_id, int $order_id ): string {
		return 'checkout_recharge:' . $order_id . ':' . ( LedgerStore::count_ref_prefix( $user_id, 'checkout_redeem_refund', 'checkout_recharge:' . $order_id . ':' ) + 1 );
	}

	private static function recommit( \WC_Order $order ): void {
		$order_id = (int) $order->get_id();
		$user_id  = (int) $order->get_customer_id();
		$result   = UserLock::with(
			$user_id,
			static function () use ( $order, $order_id, $user_id ): string {
				// Decided from the ledger, which every request reads afresh; the order object may be a copy
				// read before another request settled the same submission. Requests for the same state
				// compute the same references, so only one of them books.
				$want  = max( 0, (int) $order->get_meta( self::PENDING_META ) );
				$spent = -LedgerStore::sum_for_order_source( $user_id, $order_id, 'checkout_redeem' );
				$delta = $want - $spent;
				// Points a failed payment gave back are spent again first, so the order's give-backs net
				// to zero and a later cancellation gives back what this attempt spent.
				$given = max( 0, LedgerStore::sum_for_order_source( $user_id, $order_id, 'checkout_redeem_refund' ) );
				if ( $given + max( 0, $delta ) > 0 && Api::get_points( $user_id ) < $given + max( 0, $delta ) ) {
					return 'insufficient';
				}
				if ( $given > 0 ) {
					Ledger::record_once(
						$user_id,
						-$given,
						'redeem',
						'checkout_redeem_refund',
						self::recharge_ref( $user_id, $order_id ),
						array(
							'order_id' => $order_id,
							'note'     => __( 'Points spent again: the order was placed again', 'moksa-points-for-woocommerce' ),
						)
					);
					$order->update_meta_data( self::RESTORED_META, '0' );
				}
				if ( 0 !== $delta ) {
					$ref = 'checkout:' . $order_id . ':' . ( LedgerStore::count_ref_prefix( $user_id, 'checkout_redeem', 'checkout:' . $order_id . ':' ) + 1 );
					$ok    = Ledger::record_once(
						$user_id,
						-$delta,
						'redeem',
						'checkout_redeem',
						$ref,
						array(
							'order_id' => $order_id,
							'note'     => __( 'Checkout points redemption changed when the order was placed again', 'moksa-points-for-woocommerce' ),
							'meta'     => array( 'discount' => self::discount_for( $want ) ),
						)
					);
					if ( ! $ok && null === LedgerStore::row_for_ref( $user_id, 'checkout_redeem', $ref ) ) {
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
			'insufficient' === $result ? 'moksafopoi_points_insufficient' : 'moksafopoi_points_unavailable',
			'insufficient' === $result
				? __( 'Your points balance has changed and no longer covers the points discount. Please check your points and place the order again.', 'moksa-points-for-woocommerce' )
				: __( 'Your points could not be used just now. Please try placing the order again.', 'moksa-points-for-woocommerce' ),
			__( 'Cancelled at checkout: the change in points used when the order was placed again could not be deducted.', 'moksa-points-for-woocommerce' )
		);
	}

	/**
	 * Name of the discount line on the cart, order and invoice. A shop can fix it in settings so reports
	 * or an ERP that match on the line name keep working whatever the site language or translation.
	 * `{points}` in the setting is replaced by the number of points used (plain digits, no separators,
	 * so a parser can read it back).
	 */
	public static function fee_label( int $points = 0 ): string {
		$label = trim( (string) get_option( 'moksafopoi_redeem_fee_label', '' ) );
		if ( '' === $label ) {
			return __( 'Points redemption', 'moksa-points-for-woocommerce' );
		}
		return str_replace( '{points}', (string) max( 0, $points ), $label );
	}

	/**
	 * A cancelled order put back to an active status keeps its points discount, so the points its
	 * cancellation gave back are spent again (even past zero: the order already carries the discount).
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
		$user_id = OrderMember::of( $order, array( 'checkout_redeem' ) );
		if ( $user_id <= 0 ) {
			return;
		}
		$work = static function () use ( $order, $user_id ): void {
			$order_id = (int) $order->get_id();
			$given    = LedgerStore::sum_for_order_source( $user_id, $order_id, 'checkout_redeem_refund' );
			// What the order's refunds gave back stays given back; only the cancellation's part is spent again.
			$keep  = min( max( 0, $given ), (int) round( (int) $order->get_meta( self::ORDER_META ) * \Moksafopoi\Support\RefundShare::fraction( $order ) ) );
			$spend = $given - $keep;
			if ( $spend <= 0 ) {
				return;
			}
			$ok = Ledger::record_once(
				$user_id,
				-$spend,
				'redeem',
				'checkout_redeem_refund',
				self::recharge_ref( $user_id, $order_id ),
				array(
					'order_id' => $order_id,
					'note'     => __( 'Points spent again: the cancelled order is active again', 'moksa-points-for-woocommerce' ),
				)
			);
			if ( $ok ) {
				$order->update_meta_data( self::RESTORED_META, (string) $keep );
				$order->save();
			}
		};
		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'on_status_changed' ), array( (int) $order_id, $from, $to ), array( $order->get_status() ) );
		}
	}

	/** Give back all the points spent on the order when it is cancelled / fully refunded (idempotent). */
	public static function refund( int $order_id ): void {
		self::restore( (int) $order_id, 1.0 );
	}

	/**
	 * Refund (partial or full): give back the points spent on the order in proportion to the cumulative
	 * refunded amount.
	 *
	 * @param int $order_id
	 * @param int $refund_id
	 */
	public static function on_refunded( $order_id, $refund_id = 0 ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		self::restore( (int) $order_id, \Moksafopoi\Support\RefundShare::fraction( $order ) );
	}

	/**
	 * Restore spent points up to `fraction` of what the order spent, cumulatively: each call books only
	 * the newly-owed part, under a ref that advances with the cumulative target, so replays book nothing.
	 */
	public static function restore( int $order_id, float $fraction ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$points  = (int) $order->get_meta( self::ORDER_META );
		$user_id = OrderMember::of( $order, array( 'checkout_redeem' ) );
		if ( $points <= 0 || $user_id <= 0 || ! \Moksafopoi\Support\ExternalOrders::restores_spent( $order ) ) {
			return;
		}
		// An order already given everything back under the single, order-wide ref is finished.
		// Each time the points were spent again starts a new round of give-back references.
		$round = LedgerStore::count_ref_prefix( $user_id, 'checkout_redeem_refund', 'checkout_recharge:' . $order_id . ':' );
		if ( 0 === $round && LedgerStore::count_ref( $user_id, 'checkout_redeem_refund', 'checkout_refund:' . $order_id ) > 0 ) {
			return;
		}
		$suffix = $round > 0 ? ':r' . $round : '';

		$fraction = max( 0.0, min( 1.0, $fraction ) );
		$target   = (int) round( $points * $fraction );

		// Read what was already given back from the ledger, under the member's lock, so two refunds of
		// the same order processed at once cannot both see "nothing given back yet".
		$work = static function () use ( $order, $order_id, $user_id, $points, $fraction, $target, $suffix ): void {
				// The ledger is the record; the order meta is a floor in case old rows were ever removed.
				$already = max(
					LedgerStore::sum_for_order_source( $user_id, $order_id, 'checkout_redeem_refund' ),
					(int) $order->get_meta( self::RESTORED_META )
				);
				$delta   = min( $target, $points ) - $already;
			if ( $delta <= 0 ) {
				return;
			}
				$written = Ledger::record_once(
					$user_id,
					$delta,
					'adjust',
					'checkout_redeem_refund',
					'checkout_refund:' . $order_id . ':' . $target . $suffix,
					array(
						'order_id' => $order_id,
						'note'     => __( 'Checkout points redemption reversal', 'moksa-points-for-woocommerce' ),
						'meta'     => array(
							'spent'    => $points,
							'fraction' => $fraction,
						),
					)
				);
			if ( $written ) {
				$order->update_meta_data( self::RESTORED_META, (string) ( $already + $delta ) );
				$order->save();
			}
		};

		// The member stayed busy: nothing is written now; the settlement runs again later.
		if ( UserLock::with( $user_id, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'restore' ), array( $order_id, $fraction ), array( $order->get_status() ) );
		}
	}
}
