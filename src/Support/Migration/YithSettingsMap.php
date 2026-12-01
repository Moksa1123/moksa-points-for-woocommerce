<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

use Moksafopoi\Settings\SettingsScreen;
use Moksafopoi\Support\SettingsAudit;
use Moksafopoi\Support\SettingsPorter;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the previous points plugin's (YITH) settings and proposes the matching value for each of this
 * plugin's settings, so a store can copy them in one step instead of retyping them.
 *
 * - Read only: the previous plugin's options are never changed.
 * - Each proposal is recomputed on the server when applied; posted values are never trusted.
 * - Applying goes through {@see SettingsPorter::import_payload()}, so every value is re-sanitised by
 *   its field type and every real change is written to the settings audit log.
 * - Before applying, the current settings are saved as a backup that one button restores.
 * - A setting with no faithful equivalent is listed with a note and is never written.
 */
final class YithSettingsMap {

	/** Backup of this plugin's settings taken right before the last apply (not autoloaded). */
	public const BACKUP_OPTION = 'moksafopoi_yith_settings_backup';

	/** The only settings this tool ever writes or puts back. */
	public const KEYS = array(
		'moksafopoi_points_per_currency',
		'moksafopoi_earn_rounding',
		'moksafopoi_earn_on_status',
		'moksafopoi_earn_exclude_sale',
		'moksafopoi_earn_include_tax',
		'moksafopoi_redeem_rate',
		'moksafopoi_redeem_max_percent',
		'moksafopoi_redeem_min_order',
		'moksafopoi_points_expire_months',
		'moksafopoi_expiry_reminder_days',
		'moksafopoi_signup_bonus',
		'moksafopoi_birthday_bonus',
		'moksafopoi_profile_bonus',
		'moksafopoi_referral_reward',
		'moksafopoi_referral_signup_reward',
		'moksafopoi_review_bonus',
		'moksafopoi_label',
	);

	/**
	 * Whether the previous plugin's settings are stored on this site. Reads only the options it leaves
	 * behind, so the answer is the same whether that plugin is active, inactive or a different edition.
	 */
	public static function detected(): bool {
		foreach ( array( 'ywpar_earn_points_conversion_rate', 'ywpar_rewards_conversion_rate', 'ywpar_enable_points_upon_sales' ) as $name ) {
			if ( null !== get_option( $name, null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One row per setting.
	 *
	 * `value` is the proposed value for option `key` (null = cannot be copied; see `note`).
	 *
	 * @param callable|null $get     Option reader `fn( string $name, mixed $default ): mixed` (tests inject one).
	 * @param string|null   $currency Store currency code (defaults to WooCommerce's).
	 * @return array<int,array{key:string,label:string,from:string,value:int|float|string|null,current:string,note:string}>
	 */
	public static function rows( ?callable $get = null, ?string $currency = null ): array {
		$get      = $get ?? static function ( string $name, $fallback = null ) {
			return get_option( $name, $fallback );
		};
		$currency = $currency ?? ( function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '' );
		$on       = static function ( string $name ) use ( $get ): bool {
			return 'yes' === $get( $name, 'no' );
		};
		// 'yes', 'no', or '' when the switch is missing or unreadable (then nothing is proposed).
		$flag     = static function ( string $name ) use ( $get ): string {
			$value = $get( $name, null );
			return 'yes' === $value || 'no' === $value ? $value : '';
		};
		$unknown  = __( 'Could not tell whether this is switched on there; set it by hand.', 'moksa-points-for-woocommerce' );
		$rows     = array();

		// Earning rate: money → points, stored per currency.
		$rate = self::pair( $get( 'ywpar_earn_points_conversion_rate', null ), $currency, 'points', 'money' );
		$row  = self::row( 'moksafopoi_points_per_currency', __( 'Points per currency unit', 'moksa-points-for-woocommerce' ), $get( 'ywpar_earn_points_conversion_rate', null ) );
		if ( null === $rate ) {
			$row['note'] = __( 'No earning rate for the store currency.', 'moksa-points-for-woocommerce' );
		} elseif ( 'no' === $get( 'ywpar_enable_points_upon_sales', null ) ) {
			$row['value'] = 0;
			$row['note']  = __( 'Earning on purchases is turned off there.', 'moksa-points-for-woocommerce' );
		} else {
			$row['value'] = round( $rate, 2 );
		}
		$rows[] = $row;

		// Rounding.
		$round = (string) $get( 'ywpar_points_round_type', '' );
		$row   = self::row( 'moksafopoi_earn_rounding', __( 'Points rounding method', 'moksa-points-for-woocommerce' ), $round );
		$map   = array(
			'down' => 'floor',
			'up'   => 'ceil',
		);
		if ( isset( $map[ $round ] ) ) {
			$row['value'] = $map[ $round ];
		} elseif ( '' !== $round ) {
			$row['value'] = 'round';
		}
		$rows[] = $row;

		// When an order earns.
		$statuses = array_map( 'strval', (array) $get( 'ywpar_order_status_to_earn_points', array() ) );
		$row      = self::row( 'moksafopoi_earn_on_status', __( 'When an order earns its points', 'moksa-points-for-woocommerce' ), $statuses );
		$statuses = array_filter( $statuses );
		if ( array() !== $statuses ) {
			$only_completed = array() === array_diff( $statuses, array( 'woocommerce_order_status_completed' ) );
			$row['value']   = $only_completed ? 'completed' : 'processing';
		}
		$rows[] = $row;

		// Sale items and tax in the earning base.
		$rows[] = self::yes_no( $get, 'ywpar_exclude_product_on_sale', 'moksafopoi_earn_exclude_sale', __( 'No points on sale items', 'moksa-points-for-woocommerce' ) );
		$tax    = (string) $get( 'ywpar_earn_prices_tax', '' );
		$row    = self::row( 'moksafopoi_earn_include_tax', __( 'Earning base includes tax', 'moksa-points-for-woocommerce' ), $tax );
		if ( 'incl' === $tax || 'excl' === $tax ) {
			$row['value'] = 'incl' === $tax ? 'yes' : 'no';
		}
		$rows[] = $row;

		// Redemption rate: points → money. A percentage-based method has no equivalent here.
		$method = (string) $get( 'ywpar_conversion_rate_method', 'fixed' );
		$rate   = self::pair( $get( 'ywpar_rewards_conversion_rate', null ), $currency, 'points', 'money' );
		$row    = self::row( 'moksafopoi_redeem_rate', __( 'Points per currency unit redeemed', 'moksa-points-for-woocommerce' ), $get( 'ywpar_rewards_conversion_rate', null ) );
		if ( 'fixed' !== $method ) {
			$row['note'] = __( 'A percentage discount method is used there; set this by hand.', 'moksa-points-for-woocommerce' );
		} elseif ( null === $rate || $rate < 1 ) {
			$row['note'] = __( 'No redemption rate for the store currency.', 'moksa-points-for-woocommerce' );
		} else {
			$row['value'] = (int) round( $rate );
		}
		$rows[] = $row;

		// Maximum discount %.
		$max = $get( 'ywpar_max_percentual_discount', '' );
		$row = self::row( 'moksafopoi_redeem_max_percent', __( 'Maximum cart discount %', 'moksa-points-for-woocommerce' ), $max );
		if ( is_numeric( $max ) ) {
			$row['value'] = max( 0, min( 100, (int) $max ) );
		}
		$rows[] = $row;

		// Minimum order amount before points can be used.
		$min = $get( 'ywpar_minimum_amount_to_redeem', '' );
		$row = self::row( 'moksafopoi_redeem_min_order', __( 'Minimum order to redeem (NT$)', 'moksa-points-for-woocommerce' ), $min );
		if ( is_numeric( $min ) ) {
			$row['value'] = max( 0.0, round( (float) $min, 2 ) );
		} elseif ( '' === $min ) {
			$row['value'] = 0;
		}
		if ( 'excl' === (string) $get( 'ywpar_redeem_prices_tax', 'incl' ) ) {
			$row['note'] = __( 'The previous plugin compared this without tax; here it includes tax.', 'moksa-points-for-woocommerce' );
		}
		$rows[] = $row;

		// Expiry.
		$days = self::days( $get( 'ywpar_days_before_expiration', null ) );
		$row  = self::row( 'moksafopoi_points_expire_months', __( 'Points validity (months)', 'moksa-points-for-woocommerce' ), $get( 'ywpar_days_before_expiration', null ) );
		if ( '' === $flag( 'ywpar_enable_expiration_point' ) ) {
			$row['note'] = $days > 0 ? $unknown : __( 'Not set there.', 'moksa-points-for-woocommerce' );
		} elseif ( ! $on( 'ywpar_enable_expiration_point' ) ) {
			$row['value'] = 0;
			$row['note']  = __( 'Expiry is turned off there.', 'moksa-points-for-woocommerce' );
		} elseif ( $days > 0 ) {
			$row['value'] = max( 1, (int) round( $days / 30.4 ) );
			if ( 0 !== $days % 365 && 0 !== $days % 30 ) {
				$row['note'] = __( 'Rounded to whole months.', 'moksa-points-for-woocommerce' );
			}
		}
		$rows[] = $row;

		$reminder = $get( 'ywpar_send_email_days_before', '' );
		$row      = self::row( 'moksafopoi_expiry_reminder_days', __( 'Reminder days before expiry', 'moksa-points-for-woocommerce' ), $reminder );
		if ( $on( 'ywpar_send_email_before_expiration_date' ) && is_numeric( $reminder ) && (int) $reminder >= 1 ) {
			$row['value'] = (int) $reminder;
		}
		$rows[] = $row;

		// One-off rewards: the amount, or 0 when the reward is turned off there.
		foreach (
			array(
				array( 'ywpar_points_on_registration', 'ywpar_enable_points_on_registration_exp', 'moksafopoi_signup_bonus', __( 'Registration bonus points', 'moksa-points-for-woocommerce' ) ),
				array( 'ywpar_points_on_birthday', 'ywpar_enable_points_on_birthday_exp', 'moksafopoi_birthday_bonus', __( 'Birthday gift points', 'moksa-points-for-woocommerce' ) ),
				array( 'ywpar_points_on_completed_profile', 'ywpar_enable_points_on_completed_profile_exp', 'moksafopoi_profile_bonus', __( 'Completed profile points', 'moksa-points-for-woocommerce' ) ),
				array( 'ywpar_points_referral_purchase', 'ywpar_enable_points_on_referral_purchase_exp', 'moksafopoi_referral_reward', __( 'Referrer reward points', 'moksa-points-for-woocommerce' ) ),
				array( 'ywpar_points_referral_registration', 'ywpar_enable_points_on_referral_registration_exp', 'moksafopoi_referral_signup_reward', __( 'Referral sign-up reward points', 'moksa-points-for-woocommerce' ) ),
			) as $def
		) {
			$raw = $get( $def[0], '' );
			$row = self::row( $def[2], $def[3], $raw );
			if ( '' === $flag( $def[1] ) ) {
				$row['note'] = ( '' === $raw || null === $raw ) ? __( 'Not set there.', 'moksa-points-for-woocommerce' ) : $unknown;
			} elseif ( ! $on( $def[1] ) ) {
				$row['value'] = 0;
				$row['note']  = __( 'Turned off there.', 'moksa-points-for-woocommerce' );
			} elseif ( is_numeric( $raw ) ) {
				$row['value'] = max( 0, (int) $raw );
			}
			$rows[] = $row;
		}

		// Review points: only the simple "every review earns N" rule has an equivalent.
		$review = $get( 'ywpar_review_exp', null );
		$row    = self::row( 'moksafopoi_review_bonus', __( 'Product review points', 'moksa-points-for-woocommerce' ), $review );
		$rule   = is_array( $review ) && isset( $review['list'] ) && is_array( $review['list'] ) ? array_values( $review['list'] ) : array();
		if ( '' === $flag( 'ywpar_enable_review_exp' ) ) {
			$row['note'] = null === $review ? __( 'Not set there.', 'moksa-points-for-woocommerce' ) : $unknown;
		} elseif ( ! $on( 'ywpar_enable_review_exp' ) ) {
			$row['value'] = 0;
			$row['note']  = __( 'Turned off there.', 'moksa-points-for-woocommerce' );
		} elseif ( 1 === count( $rule ) && is_array( $rule[0] ) && '1' === (string) ( $rule[0]['number'] ?? '' ) && is_numeric( $rule[0]['points'] ?? '' ) ) {
			$row['value'] = max( 0, (int) $rule[0]['points'] );
		} else {
			$row['note'] = __( 'Rules based on a number of reviews; set this by hand.', 'moksa-points-for-woocommerce' );
		}
		$rows[] = $row;

		// Unit name.
		$label = $get( 'ywpar_points_label_plural', '' );
		$row   = self::row( 'moksafopoi_label', __( 'Points unit name', 'moksa-points-for-woocommerce' ), $label );
		if ( is_string( $label ) && '' !== trim( $label ) ) {
			$row['value'] = sanitize_text_field( $label );
		}
		$rows[] = $row;

		// Only settings this plugin actually has; add the current value for comparison.
		$known = array_fill_keys( SettingsScreen::known_keys(), true );
		$out   = array();
		foreach ( $rows as $row ) {
			if ( '' !== $row['key'] && ! isset( $known[ $row['key'] ] ) ) {
				continue;
			}
			$row['current'] = '' === $row['key'] ? '' : self::plain( get_option( $row['key'], '' ) );
			// The proposal must pass this plugin's own field rules unchanged, or it is not offered.
			if ( null !== $row['value'] ) {
				$check = SettingsScreen::sanitize_option_for_import( $row['key'], $row['value'] );
				if ( empty( $check['ok'] ) || ! self::same( $check['value'] ?? null, $row['value'] ) ) {
					$row['value'] = null;
					$row['note']  = __( 'The value there is outside what this setting allows; set it by hand.', 'moksa-points-for-woocommerce' );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Copy the chosen settings. Saves the previous value of each setting it writes first.
	 *
	 * @param array<int,string> $keys Option names chosen on the screen.
	 * @return array{ok:bool,applied:int,changed:array<int,string>}
	 */
	public static function apply( array $keys ): array {
		$chosen   = array_fill_keys( array_map( 'strval', $keys ), true );
		$settings = array();
		foreach ( self::rows() as $row ) {
			if ( '' !== $row['key'] && null !== $row['value'] && isset( $chosen[ $row['key'] ] ) ) {
				$settings[ $row['key'] ] = $row['value'];
			}
		}
		if ( array() === $settings ) {
			return array(
				'ok'      => false,
				'applied' => 0,
				'changed' => array(),
			);
		}

		// Previous raw values of exactly the settings about to be written (null = never saved).
		$previous = array();
		foreach ( array_keys( $settings ) as $key ) {
			$previous[ $key ] = get_option( $key, null );
		}

		$result  = SettingsPorter::import_payload(
			array(
				'format'   => SettingsPorter::FORMAT,
				'settings' => $settings,
			)
		);
		$changed = array_map( 'strval', (array) $result['changed'] );
		if ( array() !== $changed ) {
			update_option(
				self::BACKUP_OPTION,
				array( 'previous' => array_intersect_key( $previous, array_flip( $changed ) ) ),
				false
			);
		}

		return array(
			'ok'      => (bool) $result['ok'],
			'applied' => count( $changed ),
			'changed' => $changed,
		);
	}

	/** Whether a backup from an earlier apply exists. */
	public static function has_backup(): bool {
		$backup = get_option( self::BACKUP_OPTION, null );
		return is_array( $backup ) && isset( $backup['previous'] ) && is_array( $backup['previous'] ) && array() !== $backup['previous'];
	}

	/**
	 * Put back the previous value of each setting the last apply changed. Other settings are not touched.
	 * The backup is kept unless every setting in it was put back.
	 *
	 * @return array{ok:bool,applied:int}
	 */
	public static function restore(): array {
		if ( ! self::has_backup() ) {
			return array(
				'ok'      => false,
				'applied' => 0,
			);
		}
		$backup  = (array) get_option( self::BACKUP_OPTION );
		$allowed = array_fill_keys( self::KEYS, true );
		$done    = 0;
		$failed  = 0;
		foreach ( (array) $backup['previous'] as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $allowed[ $key ] ) || ( null !== $value && ! is_scalar( $value ) ) ) {
				++$failed;
				continue;
			}
			$now = get_option( $key, null );
			if ( null === $value ) {
				// Never saved before: back to "not saved", so the default applies again.
				if ( null !== $now ) {
					delete_option( $key );
					SettingsAudit::record( $key, $now, null, 'import' );
				}
			} elseif ( (string) $now !== (string) $value || null === $now ) {
				update_option( $key, $value );
				SettingsAudit::record( $key, $now, $value, 'import' );
			}
			++$done;
		}
		if ( 0 === $failed ) {
			delete_option( self::BACKUP_OPTION );
		}
		return array(
			'ok'      => 0 === $failed,
			'applied' => $done,
		);
	}

	/* ------------------------------------------------------------------ helpers */

	/**
	 * @param mixed $raw
	 * @return array{key:string,label:string,from:string,value:null,current:string,note:string}
	 */
	private static function row( string $key, string $label, $raw ): array {
		return array(
			'key'     => $key,
			'label'   => $label,
			'from'    => self::plain( $raw ),
			'value'   => null,
			'current' => '',
			'note'    => '',
		);
	}

	/**
	 * A yes/no option copied to a toggle.
	 *
	 * @return array{key:string,label:string,from:string,value:string|null,current:string,note:string}
	 */
	private static function yes_no( callable $get, string $from, string $key, string $label ): array {
		$raw = (string) $get( $from, '' );
		$row = self::row( $key, $label, $raw );
		if ( 'yes' === $raw || 'no' === $raw ) {
			$row['value'] = $raw;
		}
		return $row;
	}

	/**
	 * `a / b` from a per-currency pair such as `{"TWD":{"money":"1","points":"1"}}`; null if unusable.
	 *
	 * @param mixed $raw
	 */
	public static function pair( $raw, string $currency, string $top, string $bottom ): ?float {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$set = null;
		if ( '' !== $currency && isset( $raw[ $currency ] ) && is_array( $raw[ $currency ] ) ) {
			$set = $raw[ $currency ];
		} elseif ( isset( $raw[ $top ], $raw[ $bottom ] ) ) {
			$set = $raw; // Not split by currency.
		}
		if ( ! is_array( $set ) || ! is_numeric( $set[ $top ] ?? null ) || ! is_numeric( $set[ $bottom ] ?? null ) || (float) $set[ $bottom ] <= 0 ) {
			return null;
		}
		return (float) $set[ $top ] / (float) $set[ $bottom ];
	}

	/**
	 * Days from `{"number":"365","time":"days"}` (also months / years, or a bare number of days).
	 *
	 * @param mixed $raw
	 */
	public static function days( $raw ): int {
		if ( is_numeric( $raw ) ) {
			return max( 0, (int) $raw );
		}
		if ( ! is_array( $raw ) || ! is_numeric( $raw['number'] ?? null ) ) {
			return 0;
		}
		$number = max( 0, (int) $raw['number'] );
		$unit   = (string) ( $raw['time'] ?? 'days' );
		if ( 'months' === $unit ) {
			return $number * 30;
		}
		if ( 'years' === $unit ) {
			return $number * 365;
		}
		return $number;
	}

	/**
	 * @param mixed $a
	 * @param mixed $b
	 */
	private static function same( $a, $b ): bool {
		if ( is_numeric( $a ) && is_numeric( $b ) ) {
			return abs( (float) $a - (float) $b ) < 0.000001;
		}
		return is_scalar( $a ) && is_scalar( $b ) && (string) $a === (string) $b;
	}

	/** @param mixed $value */
	private static function plain( $value ): string {
		if ( null === $value ) {
			return '';
		}
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : sanitize_text_field( (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE ) );
	}
}
