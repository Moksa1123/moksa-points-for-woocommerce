<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

use Moksafopoi\Modules\Ledger\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Points for a completed profile: once per member, ever, the first time every field the shop picked
 * is filled in. Emptying the fields later takes nothing back, and filling them again pays nothing.
 *
 * When the shop requires a completed order first, the points are taken back if that requirement stops
 * holding: an order of the member is cancelled or refunded and no completed order is left. The bonus is
 * not paid a second time after that, so ordering and refunding over and over earns nothing.
 */
final class ProfileBonus {

	public const SOURCE         = 'profile';
	public const SOURCE_REVERSE = 'profile_reverse';

	/** Digits a phone number needs before it counts as filled in. */
	public const PHONE_MIN_DIGITS = 8;

	public const OPT_POINTS      = 'moksafopoi_profile_bonus';
	public const OPT_AFTER_ORDER = 'moksafopoi_profile_after_order';

	/** Per-field switches are named this prefix plus the field name (yes / no). */
	public const OPT_NEED_PREFIX = 'moksafopoi_profile_need_';

	/** Fields required unless the shop changes them. */
	public const DEFAULT_FIELDS = array( 'first_name', 'last_name', 'phone', 'birthday' );

	public static function register(): void {
		// Taking back runs even after the shop turns the bonus off, for points paid while it was on.
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'on_order_reversed' ), 30 );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'on_order_reversed' ), 30 );
		if ( self::points() <= 0 ) {
			return;
		}
		add_action( 'woocommerce_save_account_details', array( self::class, 'check' ), 30 );
		add_action( 'woocommerce_customer_save_address', array( self::class, 'check' ), 30 );
		add_action( 'woocommerce_checkout_update_user_meta', array( self::class, 'check' ), 30 );
		add_action( 'profile_update', array( self::class, 'check' ), 30 );
		add_action( 'moksafopoi_birthday_saved', array( self::class, 'check' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_order_completed' ), 30 );
	}

	public static function points(): int {
		return max( 0, min( 10000000, (int) get_option( self::OPT_POINTS, 0 ) ) );
	}

	/** The once-ever ledger reference. */
	public static function ref( int $user_id ): string {
		return 'profile_' . $user_id;
	}

	/**
	 * Field names that may be required.
	 *
	 * @return array<string,string> name => label
	 */
	public static function choices(): array {
		return array(
			'first_name' => __( 'First name', 'moksa-points-for-woocommerce' ),
			'last_name'  => __( 'Last name', 'moksa-points-for-woocommerce' ),
			'phone'      => __( 'Phone', 'moksa-points-for-woocommerce' ),
			'address'    => __( 'Billing address (street, city, postcode)', 'moksa-points-for-woocommerce' ),
			'birthday'   => __( 'Birthday', 'moksa-points-for-woocommerce' ),
		);
	}

	/**
	 * The fields this shop requires.
	 *
	 * @return array<int,string>
	 */
	public static function fields(): array {
		$out = array();
		foreach ( array_keys( self::choices() ) as $field ) {
			$default = in_array( $field, self::DEFAULT_FIELDS, true ) ? 'yes' : 'no';
			if ( 'yes' === get_option( self::OPT_NEED_PREFIX . $field, $default ) ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	/** @param int|\WC_Order $order_id */
	public static function on_order_completed( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			self::check( (int) $order->get_customer_id() );
		}
	}

	/**
	 * Pay the bonus when this member's profile is complete and it has not been paid before.
	 *
	 * @param int|mixed $user_id
	 */
	public static function check( $user_id ): void {
		$user_id = (int) $user_id;
		$points  = self::points();
		if ( $user_id <= 0 || $points <= 0 || ! self::complete( $user_id ) ) {
			return;
		}
		if ( null !== LedgerStore::row_for_ref( $user_id, self::SOURCE, self::ref( $user_id ) ) ) {
			return; // Paid before, or recorded as paid by the previous points plugin.
		}
		$args = array( 'note' => __( 'Thanks for completing your profile', 'moksa-points-for-woocommerce' ) );
		if ( 'no' !== get_option( self::OPT_AFTER_ORDER, 'yes' ) ) {
			$first = self::completed_order_ids( $user_id, 0, 1 );
			if ( array() === $first ) {
				return;
			}
			// The order goes in meta, not the order column: these points were not earned on that order, so
			// the order's own refund claw-back and order summaries must not count them.
			$args['meta'] = array(
				'after_order' => 1,
				'order'       => $first[0],
			);
		}
		Ledger::record_once( $user_id, $points, 'earn', self::SOURCE, self::ref( $user_id ), $args );
	}

	/**
	 * Take the bonus back when it was paid for having a completed order and none is left.
	 *
	 * @param int|mixed $order_id
	 */
	public static function on_order_reversed( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$row = LedgerStore::row_for_ref( $user_id, self::SOURCE, self::ref( $user_id ) );
		if ( null === $row || (int) $row['points_delta'] <= 0 ) {
			return; // Never paid, or only marked as paid by the previous points plugin.
		}
		$meta = json_decode( (string) $row['meta'], true );
		if ( ! is_array( $meta ) || empty( $meta['after_order'] ) ) {
			return; // Paid without needing an order, so a refund changes nothing.
		}
		UserLock::with(
			$user_id,
			static function () use ( $user_id, $order ): void {
				if ( array() !== self::completed_order_ids( $user_id, (int) $order->get_id(), 1 ) ) {
					return;
				}
				$granted = LedgerStore::granted_for_ref( $user_id, self::SOURCE, self::ref( $user_id ) );
				if ( $granted <= 0 ) {
					return;
				}
				Ledger::record_once(
					$user_id,
					-$granted,
					'earn_clawback',
					self::SOURCE_REVERSE,
					self::SOURCE_REVERSE . '_' . $user_id,
					array(
						'note' => __( 'Profile bonus taken back: no completed order left', 'moksa-points-for-woocommerce' ),
						'meta' => array( 'order' => (int) $order->get_id() ),
					)
				);
			}
		);
	}

	/** Are all required fields filled in? */
	public static function complete( int $user_id ): bool {
		$fields = self::fields();
		if ( array() === $fields ) {
			return false;
		}
		foreach ( $fields as $field ) {
			if ( ! self::filled( $user_id, $field ) ) {
				return false;
			}
		}
		return true;
	}

	private static function filled( int $user_id, string $field ): bool {
		$meta = static function ( string $key ) use ( $user_id ): bool {
			return '' !== trim( (string) get_user_meta( $user_id, $key, true ) );
		};
		switch ( $field ) {
			case 'first_name':
				return $meta( 'first_name' ) || $meta( 'billing_first_name' );
			case 'last_name':
				return $meta( 'last_name' ) || $meta( 'billing_last_name' );
			case 'phone':
				$digits = (string) preg_replace( '/\D+/', '', (string) get_user_meta( $user_id, 'billing_phone', true ) );
				return strlen( $digits ) >= self::PHONE_MIN_DIGITS;
			case 'address':
				return $meta( 'billing_address_1' ) && $meta( 'billing_city' ) && $meta( 'billing_postcode' );
			case 'birthday':
				if ( BirthdayField::member_collects() && function_exists( 'moksafomem_get_birthday' ) ) {
					return '' !== (string) moksafomem_get_birthday( $user_id );
				}
				return '' !== BirthdayField::get( $user_id );
		}
		return false;
	}

	/**
	 * Completed orders of a member, oldest first, leaving out one order.
	 *
	 * @return array<int,int>
	 */
	private static function completed_order_ids( int $user_id, int $exclude, int $limit ): array {
		// One extra row instead of an exclusion clause, then drop the left-out order here.
		$ids = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => array( 'wc-completed' ),
				'limit'       => $exclude > 0 ? $limit + 1 : $limit,
				'orderby'     => 'date',
				'order'       => 'ASC',
				'return'      => 'ids',
			)
		);
		$ids = array_values( array_diff( array_map( 'intval', (array) $ids ), array( $exclude ) ) );
		return array_slice( $ids, 0, $limit );
	}

	private function __construct() {}
}
