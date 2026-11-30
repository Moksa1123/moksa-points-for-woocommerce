<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Birthday input for members: on My Account → Account details, optionally at checkout, and on the
 * admin user screen. The value is written to the birthday meta key the birthday gift already reads
 * ({@see BirthdayIndex}), in the format configured there, so no second index is needed.
 *
 * Only the member themselves (and staff who may edit users) can see or change it. When the shop
 * chooses "cannot be changed once filled in", the front end shows the saved date read-only.
 */
final class BirthdayField {

	public const OPT_MODE     = 'moksafopoi_birthday_field';
	public const OPT_EDITABLE = 'moksafopoi_birthday_editable';
	public const OPT_REQUIRED = 'moksafopoi_birthday_required';

	/** Meta key used when the shop has not named one. */
	public const DEFAULT_KEY = '_moksafopoi_birthday';

	/** The local year in which a member last changed an already-filled birthday. */
	public const META_CHANGED_YEAR = '_moksafopoi_bday_changed_year';

	/** When the birthday was first filled in (Unix time). */
	public const META_FILLED_AT = '_moksafopoi_bday_filled_at';

	/** Days a newly typed birthday waits before it can earn the birthday gift. */
	public const MIN_DAYS = 30;

	private const FIELD = 'moksafopoi_birthday';

	/** Block checkout field id. */
	private const BLOCK_FIELD = 'moksafopoi/birthday';

	/** Where WooCommerce keeps the block checkout value on the customer and the order. */
	public const BLOCK_META = '_wc_other/moksafopoi/birthday';

	public static function register(): void {
		if ( 'off' === self::mode() ) {
			return;
		}
		add_action( 'init', array( self::class, 'ensure_key' ), 20 );
		add_action( 'woocommerce_edit_account_form', array( self::class, 'render_account' ) );
		add_action( 'woocommerce_save_account_details_errors', array( self::class, 'validate_account' ), 10, 2 );
		add_action( 'woocommerce_save_account_details', array( self::class, 'save_account' ), 20 );

		if ( 'checkout' === self::mode() ) {
			add_filter( 'woocommerce_checkout_fields', array( self::class, 'checkout_fields' ) );
			add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate_checkout' ), 10, 2 );
			add_action( 'woocommerce_checkout_update_user_meta', array( self::class, 'save_checkout' ), 10, 2 );
			// This runs during woocommerce_init itself, where a callback added now would not run.
			if ( did_action( 'woocommerce_init' ) ) {
				self::register_block_field();
			} else {
				add_action( 'woocommerce_init', array( self::class, 'register_block_field' ) );
			}
			add_action( 'woocommerce_set_additional_field_value', array( self::class, 'save_block_field' ), 10, 4 );
			add_action( 'woocommerce_validate_additional_field', array( self::class, 'validate_block_field' ), 10, 3 );
		}

		if ( is_admin() ) {
			add_action( 'show_user_profile', array( self::class, 'render_admin' ) );
			add_action( 'edit_user_profile', array( self::class, 'render_admin' ) );
			add_action( 'personal_options_update', array( self::class, 'save_admin' ) );
			add_action( 'edit_user_profile_update', array( self::class, 'save_admin' ) );
		}
	}

	/** 'off', 'account' or 'checkout' (My Account plus checkout). */
	public static function mode(): string {
		$mode = (string) get_option( self::OPT_MODE, 'off' );
		return in_array( $mode, array( 'account', 'checkout' ), true ) ? $mode : 'off';
	}

	/** Whether a filled-in birthday may still be changed on the front end. */
	public static function editable(): bool {
		return 'always' === get_option( self::OPT_EDITABLE, 'once' );
	}

	/** Whether My Account requires a birthday. Checkout never does. */
	public static function required(): bool {
		return 'yes' === get_option( self::OPT_REQUIRED, 'no' );
	}

	/** The meta key the birthday is stored in. */
	public static function key(): string {
		$key = BirthdayIndex::meta_key();
		return '' !== $key ? $key : self::DEFAULT_KEY;
	}

	/**
	 * When the field is on but no birthday key is set, point the birthday gift at our own key, so the
	 * dates members type are the ones the gift reads.
	 */
	public static function ensure_key(): void {
		if ( '' === BirthdayIndex::meta_key() && ! self::member_collects() ) {
			update_option( BirthdayIndex::OPTION_FORMAT, 'ymd' );
			update_option( BirthdayIndex::OPTION_KEY, self::DEFAULT_KEY );
		}
	}

	/**
	 * Moksa Member's own birthday field is active: then it collects birthdays, and ours stays hidden so
	 * a member never sees two birthday fields.
	 */
	public static function member_collects(): bool {
		return false !== has_action( 'woocommerce_edit_account_form', array( 'Moksafomem\\Modules\\Birthday\\AccountField', 'render' ) );
	}

	/* ------------------------------------------------------------------ value */

	/** The stored birthday as Y-m-d, or '' when none can be read. */
	public static function get( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$raw = get_user_meta( $user_id, self::key(), true );
		if ( ! is_scalar( $raw ) || '' === trim( (string) $raw ) ) {
			return '';
		}
		$raw    = trim( (string) $raw );
		$format = (string) get_option( BirthdayIndex::OPTION_FORMAT, 'ymd' );
		$map    = array(
			'ymd' => array( 'Y-m-d', 'Y/m/d', 'Ymd', 'Y.m.d' ),
			'mdy' => array( 'm/d/Y', 'm-d-Y', 'm.d.Y' ),
			'dmy' => array( 'd/m/Y', 'd-m-Y', 'd.m.Y' ),
		);
		foreach ( $map[ $format ] ?? $map['ymd'] as $pattern ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $pattern, $raw );
			if ( $date instanceof \DateTimeImmutable && $date->format( $pattern ) === $raw ) {
				return $date->format( 'Y-m-d' );
			}
		}
		return '';
	}

	/**
	 * A typed date (Y-m-d) checked to be a real past date within the last 120 years, or null.
	 *
	 * @param mixed $raw
	 */
	public static function parse_input( $raw ): ?\DateTimeImmutable {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$raw  = trim( $raw );
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, wp_timezone() );
		if ( ! $date instanceof \DateTimeImmutable || $date->format( 'Y-m-d' ) !== $raw ) {
			return null;
		}
		$today = new \DateTimeImmutable( 'today', wp_timezone() );
		if ( $date > $today || (int) $date->format( 'Y' ) < (int) $today->format( 'Y' ) - 120 ) {
			return null;
		}
		return $date;
	}

	/**
	 * Write a birthday in the configured format. An already-filled birthday that changes marks the
	 * year, so the gift is not paid again for a date moved within the same year.
	 *
	 * @param bool $by_member False for a correction made by staff, which does not mark the year.
	 * @return bool Whether a value was written.
	 */
	public static function store( int $user_id, \DateTimeImmutable $date, bool $by_member = true ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$old    = self::get( $user_id );
		$new    = $date->format( 'Y-m-d' );
		$format = (string) get_option( BirthdayIndex::OPTION_FORMAT, 'ymd' );
		$out    = array(
			'ymd' => 'Y-m-d',
			'mdy' => 'm/d/Y',
			'dmy' => 'd/m/Y',
		);
		if ( $old === $new ) {
			return false;
		}
		if ( '' !== $old ) {
			if ( $by_member ) {
				update_user_meta( $user_id, self::META_CHANGED_YEAR, (int) wp_date( 'Y' ) );
			}
		} else {
			update_user_meta( $user_id, self::META_FILLED_AT, time() );
		}
		update_user_meta( $user_id, self::key(), $date->format( $out[ $format ] ?? 'Y-m-d' ) );

		/**
		 * A member's birthday was filled in or changed.
		 *
		 * @param int $user_id
		 */
		do_action( 'moksafopoi_birthday_saved', $user_id );
		return true;
	}

	/** May this member still change the birthday on the front end? */
	private static function can_change( int $user_id ): bool {
		return self::editable() || '' === self::get( $user_id );
	}

	/* ------------------------------------------------------------------ My Account */

	public static function render_account(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || self::member_collects() ) {
			return;
		}
		$value = self::get( $user_id );
		echo '<fieldset class="moksafopoi-birthday"><legend>' . esc_html__( 'Birthday', 'moksa-points-for-woocommerce' ) . '</legend>';
		if ( self::can_change( $user_id ) ) {
			echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">';
			echo '<label for="' . esc_attr( self::FIELD ) . '">' . esc_html__( 'Date of birth', 'moksa-points-for-woocommerce' )
				. ( self::required() ? '&nbsp;<span class="required" aria-hidden="true">*</span>' : '' ) . '</label>';
			echo '<input type="date" class="woocommerce-Input input-text" name="' . esc_attr( self::FIELD ) . '" id="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( $value ) . '" max="' . esc_attr( wp_date( 'Y-m-d' ) ) . '"'
				. ( self::required() ? ' required' : '' ) . '>';
			echo '</p>';
		} else {
			echo '<p>' . esc_html( wp_date( get_option( 'date_format', 'Y-m-d' ), strtotime( $value . ' 12:00:00' ) ) ) . '</p>';
		}
		echo '<p class="description"><small>' . esc_html( self::purpose_text() ) . '</small></p>';
		echo '</fieldset>';
	}

	/** What the date is used for, shown next to every birthday field. */
	private static function purpose_text(): string {
		$text = __( 'Used only for your birthday gift. Only you and the store can see it.', 'moksa-points-for-woocommerce' );
		if ( ! self::editable() ) {
			$text .= ' ' . __( 'Once saved it cannot be changed here; contact the store to correct it.', 'moksa-points-for-woocommerce' );
		}
		return $text;
	}

	/**
	 * The submitted account-form date ('' when the field was not sent). WooCommerce checks the
	 * account-details nonce too; it is checked again here before the form is read.
	 */
	private static function account_input(): string {
		if ( ! isset( $_POST['save-account-details-nonce'] ) || false === wp_verify_nonce( sanitize_key( wp_unslash( $_POST['save-account-details-nonce'] ) ), 'save_account_details' ) ) {
			return '';
		}
		if ( ! isset( $_POST[ self::FIELD ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD ] ) );
	}

	/**
	 * @param \WP_Error $errors
	 * @param mixed     $user
	 */
	public static function validate_account( $errors, $user ): void {
		$user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : get_current_user_id();
		if ( ! $errors instanceof \WP_Error || $user_id <= 0 || self::member_collects() || ! self::can_change( $user_id ) ) {
			return;
		}
		$raw = self::account_input();
		if ( '' === $raw ) {
			if ( self::required() && '' === self::get( $user_id ) ) {
				$errors->add( 'moksafopoi_birthday', __( 'Please enter your date of birth.', 'moksa-points-for-woocommerce' ) );
			}
			return;
		}
		if ( null === self::parse_input( $raw ) ) {
			$errors->add( 'moksafopoi_birthday', __( 'Please enter a valid date of birth.', 'moksa-points-for-woocommerce' ) );
		}
	}

	/** @param int $user_id */
	public static function save_account( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || get_current_user_id() !== $user_id || self::member_collects() || ! self::can_change( $user_id ) ) {
			return;
		}
		$date = self::parse_input( self::account_input() );
		if ( null !== $date ) {
			self::store( $user_id, $date );
		}
	}

	/* ------------------------------------------------------------------ classic checkout */

	/**
	 * Logged-in members without a birthday see the field with their billing details; a guest sees it
	 * only in the "create an account" part of the form.
	 *
	 * @param array<string,array<string,mixed>> $fields
	 * @return array<string,array<string,mixed>>
	 */
	public static function checkout_fields( $fields ): array {
		$fields = is_array( $fields ) ? $fields : array();
		if ( self::member_collects() ) {
			return $fields;
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 && '' !== self::get( $user_id ) ) {
			return $fields;
		}
		$field = array(
			'type'              => 'date',
			'label'             => __( 'Date of birth', 'moksa-points-for-woocommerce' ),
			'description'       => self::purpose_text(),
			'required'          => false,
			'priority'          => 125,
			'class'             => array( 'form-row-wide' ),
			'custom_attributes' => array( 'max' => wp_date( 'Y-m-d' ) ),
		);
		if ( $user_id > 0 ) {
			$fields['billing'][ self::FIELD ] = $field;
		} else {
			$fields['account'][ self::FIELD ] = $field;
		}
		return $fields;
	}

	/**
	 * @param array<string,mixed> $data
	 * @param \WP_Error           $errors
	 */
	public static function validate_checkout( $data, $errors ): void {
		$raw = is_array( $data ) && isset( $data[ self::FIELD ] ) ? (string) $data[ self::FIELD ] : '';
		if ( '' !== $raw && null === self::parse_input( $raw ) && $errors instanceof \WP_Error ) {
			$errors->add( 'validation', __( 'Please enter a valid date of birth.', 'moksa-points-for-woocommerce' ) );
		}
	}

	/**
	 * @param int                 $customer_id
	 * @param array<string,mixed> $data
	 */
	public static function save_checkout( $customer_id, $data ): void {
		$customer_id = (int) $customer_id;
		if ( $customer_id <= 0 || ! is_array( $data ) || '' !== self::get( $customer_id ) ) {
			return;
		}
		$date = self::parse_input( isset( $data[ self::FIELD ] ) ? (string) $data[ self::FIELD ] : '' );
		if ( null !== $date ) {
			self::store( $customer_id, $date );
		}
	}

	/* ------------------------------------------------------------------ block checkout */

	/** Register the block-checkout field for signed-in members who have not given a birthday yet. */
	public static function register_block_field(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || self::member_collects() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || '' !== self::get( $user_id ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => self::BLOCK_FIELD,
				'label'      => __( 'Date of birth (YYYY-MM-DD)', 'moksa-points-for-woocommerce' ),
				// "order" shows only at checkout; "contact" would add a second birthday field to My Account.
				'location'   => 'order',
				'type'       => 'text',
				'required'   => false,
				'attributes' => array(
					'autocomplete' => 'bday',
					'pattern'      => '[0-9]{4}-[0-9]{2}-[0-9]{2}',
					'title'        => __( 'For example 1990-05-12', 'moksa-points-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * @param \WP_Error $errors
	 * @param string    $key
	 * @param mixed     $value
	 */
	public static function validate_block_field( $errors, $key, $value ): void {
		if ( self::BLOCK_FIELD !== $key || ! $errors instanceof \WP_Error ) {
			return;
		}
		if ( is_string( $value ) && '' !== trim( $value ) && null === self::parse_input( $value ) ) {
			$errors->add( 'moksafopoi_birthday', __( 'Please enter a valid date of birth.', 'moksa-points-for-woocommerce' ) );
		}
	}

	/**
	 * Copy the block-checkout value to the birthday key of the member's account.
	 *
	 * @param string $key
	 * @param mixed  $value
	 * @param string $group
	 * @param mixed  $wc_object
	 */
	public static function save_block_field( $key, $value, $group, $wc_object ): void {
		if ( self::BLOCK_FIELD !== $key ) {
			return;
		}
		if ( $wc_object instanceof \WC_Order ) {
			$customer_id = (int) $wc_object->get_customer_id();
		} elseif ( $wc_object instanceof \WC_Customer ) {
			$customer_id = (int) $wc_object->get_id();
		} else {
			return;
		}
		if ( $customer_id <= 0 || '' !== self::get( $customer_id ) ) {
			return;
		}
		$date = self::parse_input( is_string( $value ) ? $value : '' );
		if ( null !== $date ) {
			self::store( $customer_id, $date );
		}
	}

	/* ------------------------------------------------------------------ admin user screen */

	/**
	 * Is this an edit by staff (someone who may manage users), rather than members editing their own
	 * profile in wp-admin? Members follow the same rules there as on My Account.
	 */
	private static function staff_edit( int $user_id ): bool {
		return current_user_can( 'edit_users' ) && current_user_can( 'edit_user', $user_id );
	}

	/** @param \WP_User $user */
	public static function render_admin( $user ): void {
		if ( ! $user instanceof \WP_User || ! current_user_can( 'edit_user', $user->ID ) || self::member_collects() ) {
			return;
		}
		$uid = (int) $user->ID;
		echo '<h2>' . esc_html__( 'Birthday (Moksa Points)', 'moksa-points-for-woocommerce' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tr><th><label for="' . esc_attr( self::FIELD ) . '">' . esc_html__( 'Date of birth', 'moksa-points-for-woocommerce' ) . '</label></th><td>';
		if ( ! self::staff_edit( $uid ) && ! self::can_change( $uid ) ) {
			echo esc_html( self::get( $uid ) ) . '</td></tr></table>';
			return;
		}
		echo '<input type="date" name="' . esc_attr( self::FIELD ) . '" id="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( self::get( $uid ) ) . '" max="' . esc_attr( wp_date( 'Y-m-d' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Staff can correct the date here even when members cannot change it themselves. Clearing it removes the birthday.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '</td></tr></table>';
	}

	/** @param int $user_id */
	public static function save_admin( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! current_user_can( 'edit_user', $user_id ) || self::member_collects() ) {
			return;
		}
		check_admin_referer( 'update-user_' . $user_id );
		if ( ! isset( $_POST[ self::FIELD ] ) ) {
			return;
		}
		$raw   = sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD ] ) );
		$staff = self::staff_edit( $user_id );
		if ( ! $staff && ! self::can_change( $user_id ) ) {
			return; // Members cannot change a locked birthday from wp-admin either.
		}
		if ( '' === $raw ) {
			if ( $staff ) {
				delete_user_meta( $user_id, self::key() );
			}
			return;
		}
		$date = self::parse_input( $raw );
		if ( null !== $date ) {
			self::store( $user_id, $date, ! $staff );
		}
	}

	private function __construct() {}
}
