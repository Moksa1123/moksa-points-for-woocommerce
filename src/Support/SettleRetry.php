<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Settling an order (claw-back, give-back, spending again) runs under the member's lock. When the lock
 * cannot be had, nothing is written: the settlement is scheduled again a few minutes later, and only
 * while the order is still in a status the settlement applies to. After MAX_ATTEMPTS the order is listed
 * for the shop on the admin screens instead.
 *
 * Every settlement reads what was already booked from the ledger, so running one again books only
 * what is still owed.
 */
final class SettleRetry {

	public const HOOK         = 'moksafopoi_settle_retry';
	public const OPT_FAILED   = 'moksafopoi_settle_failed';
	public const MAX_ATTEMPTS = 5;
	public const CLEAR        = 'moksafopoi_settle_clear';

	/** Settlement methods that may be scheduled: class => methods. */
	private const ALLOWED = array(
		'Moksafopoi\Modules\Cashback\Module'       => array( 'take_back', 'on_status_changed' ),
		'Moksafopoi\Modules\CheckoutRedeem\Module' => array( 'restore', 'on_status_changed' ),
		'Moksafopoi\Modules\GiftCard\Module'       => array( 'settle', 'on_status_changed' ),
		'Moksafopoi\Modules\Redeem\Service'        => array( 'give_back_for_order', 'on_status_changed' ),
		'Moksafopoi\Modules\Refund\Module'         => array( 'reverse_earned', 'on_status_changed' ),
		'Moksafopoi\Modules\Referral\Module'       => array( 'reverse_referrer', 'on_status_changed' ),
		'Moksafopoi\Modules\Wallet\Module'         => array( 'refund', 'on_status_changed' ),
	);

	/** Attempt number of the retry running now (0 outside a retry). */
	private static int $attempt = 0;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 1 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::CLEAR, array( self::class, 'handle_clear' ) );
	}

	/** The shop has settled the listed orders by hand: clear the list. */
	public static function handle_clear(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-points-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CLEAR );
		delete_option( self::OPT_FAILED );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Schedule a settlement that could not take the member's lock.
	 *
	 * @param array{0:string,1:string} $method   Class and method, one of ALLOWED.
	 * @param array<int,mixed>         $args     Arguments; the first is the order id.
	 * @param array<int,string>        $statuses Order statuses the settlement still applies to.
	 */
	public static function later( array $method, array $args, array $statuses ): void {
		$order_id = (int) ( $args[0] ?? 0 );
		$attempt  = self::$attempt + 1;
		if ( $attempt > self::MAX_ATTEMPTS ) {
			self::give_up( $method, $order_id );
			return;
		}
		$payload = array(
			'm' => array( (string) $method[0], (string) $method[1] ),
			'a' => array_values( $args ),
			's' => self::widen( array_map( 'strval', $statuses ) ),
			'n' => $attempt,
		);
		$when    = time() + 60 * ( 1 + $attempt );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $when, self::HOOK, array( $payload ), 'moksafopoi' );
			return;
		}
		wp_schedule_single_event( $when, self::HOOK, array( $payload ) );
	}

	/**
	 * Run a scheduled settlement again.
	 *
	 * @param mixed $payload
	 */
	public static function run( $payload ): void {
		if ( ! is_array( $payload ) || ! isset( $payload['m'], $payload['a'], $payload['s'], $payload['n'] ) ) {
			return;
		}
		$class  = (string) ( $payload['m'][0] ?? '' );
		$method = (string) ( $payload['m'][1] ?? '' );
		if ( ! isset( self::ALLOWED[ $class ] ) || ! in_array( $method, self::ALLOWED[ $class ], true ) || ! is_callable( array( $class, $method ) ) ) {
			return;
		}
		$args  = (array) $payload['a'];
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $args[0] ?? 0 ) ) : null;
		if ( ! $order instanceof \WC_Order || ! in_array( $order->get_status(), (array) $payload['s'], true ) ) {
			return; // The order moved on; the settlement for its new status runs on its own.
		}
		self::$attempt = max( 1, (int) $payload['n'] );
		try {
			call_user_func_array( array( $class, $method ), $args );
		} finally {
			self::$attempt = 0;
		}
	}

	/**
	 * Statuses a retry still applies to: the whole group of the status it was scheduled in. An order
	 * moving between active statuses (processing → completed) runs no settlement of its own, so the
	 * retry must still run; every settlement books only what the ledger says is still owed.
	 *
	 * @param array<int,string> $statuses
	 * @return array<int,string>
	 */
	private static function widen( array $statuses ): array {
		$groups = array(
			array( 'pending', 'on-hold', 'processing', 'completed' ),
			array( 'cancelled', 'refunded', 'failed' ),
		);
		$out = $statuses;
		foreach ( $groups as $group ) {
			if ( array() !== array_intersect( $statuses, $group ) ) {
				$out = array_merge( $out, $group );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** @param array{0:string,1:string} $method */
	private static function give_up( array $method, int $order_id ): void {
		$list   = (array) get_option( self::OPT_FAILED, array() );
		$list[] = array(
			'order' => $order_id,
			'what'  => substr( (string) strrchr( '\\' . $method[0], '\\' ), 1 ) . '::' . $method[1],
			'at'    => time(),
		);
		update_option( self::OPT_FAILED, array_slice( $list, -50 ), false );
		/**
		 * A settlement gave up after MAX_ATTEMPTS: the member stayed busy every time.
		 *
		 * @param int    $order_id
		 * @param string $what     Class::method.
		 */
		do_action( 'moksafopoi_settle_gave_up', $order_id, $method[0] . '::' . $method[1] );
	}

	/** Orders whose settlement gave up, for the shop to settle by hand. */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$list = (array) get_option( self::OPT_FAILED, array() );
		if ( array() === $list ) {
			return;
		}
		$links = array();
		foreach ( array_slice( $list, -10 ) as $row ) {
			$order   = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $row['order'] ?? 0 ) ) : null;
			$label   = '#' . (int) ( $row['order'] ?? 0 );
			$what    = ' (' . esc_html( (string) ( $row['what'] ?? '' ) ) . ')';
			$links[] = ( $order instanceof \WC_Order ? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . $what;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html(
			sprintf(
				/* translators: %d: number of orders. */
				_n( 'Moksa Points could not settle the points or store credit of %d order: the member was busy every time it tried. Check the order and adjust by hand.', 'Moksa Points could not settle the points or store credit of %d orders: the member was busy every time it tried. Check the orders and adjust by hand.', count( $list ), 'moksa-points-for-woocommerce' ),
				count( $list )
			)
		) . ' ' . wp_kses_post( implode( ', ', $links ) ) . '</p><p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::CLEAR ), self::CLEAR ) ) . '">' . esc_html__( 'Settled by hand — clear this list', 'moksa-points-for-woocommerce' ) . '</a></p></div>';
	}

	private function __construct() {}
}
