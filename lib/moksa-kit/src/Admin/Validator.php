<?php
/**
 * Moksa Kit — server-side validation for settings fields.
 *
 * Every value written through the kit passes through clean(), whatever the browser already checked.
 * Failures are reported as short codes (`required`, `invalid_choice`, …); the plugin maps codes to
 * sentences, because a bundled library cannot own a textdomain.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit\Admin;

defined( 'ABSPATH' ) || exit;

final class Validator {

	/** Longest string accepted when a field sets no maxlength. */
	private const DEFAULT_MAXLENGTH = 10000;

	/**
	 * Validate and sanitize one submitted value.
	 *
	 * Secrets come in as `array( 'action' => 'replace', 'value' => '…' )` or `array( 'action' => 'clear' )`
	 * and leave as the same shape with a cleaned value.
	 *
	 * @param array<string,mixed> $field Normalized field ({@see Field::normalize()}).
	 * @param mixed               $raw   Submitted value.
	 * @return array{ok:bool,value?:mixed,code?:string}
	 */
	public static function clean( array $field, $raw ): array {
		$type   = (string) ( $field['type'] ?? '' );
		$result = self::prepare( $field, $raw );
		if ( ! $result['ok'] ) {
			return $result;
		}

		$value = $result['value'];
		if ( is_callable( $field['validate'] ?? null ) ) {
			$verdict = call_user_func( $field['validate'], $value, $field );
			if ( true !== $verdict ) {
				return self::fail( is_string( $verdict ) && '' !== $verdict ? sanitize_key( $verdict ) : 'bad_format' );
			}
		}
		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * {@see clean()} up to but without the field's `validate` callback: the value as it would be
	 * stored, for comparing. Such a callback may be costly (a DNS lookup) and runs once, on save.
	 *
	 * @param array<string,mixed> $field Normalized field.
	 * @param mixed               $raw   Submitted value.
	 * @return array{ok:bool,value?:mixed,code?:string}
	 */
	public static function prepare( array $field, $raw ): array {
		$type   = (string) ( $field['type'] ?? '' );
		$result = self::by_type( $field, $type, $raw );
		if ( $result['ok'] && 'secret' !== $type && is_callable( $field['sanitize'] ?? null ) ) {
			$result['value'] = call_user_func( $field['sanitize'], $result['value'], $field );
		}
		return $result;
	}

	/**
	 * @param array<string,mixed> $field Normalized field.
	 * @param string              $type  Field type.
	 * @param mixed               $raw
	 * @return array{ok:bool,value?:mixed,code?:string}
	 */
	private static function by_type( array $field, string $type, $raw ): array {
		switch ( $type ) {
			case 'toggle':
				return self::toggle( $raw );
			case 'text':
			case 'slug':
			case 'email':
			case 'url':
			case 'color':
			case 'textarea':
				return self::text_like( $field, $type, $raw );
			case 'number':
				return self::number( $field, $raw );
			case 'select':
				return self::select( $field, $raw );
			case 'multiselect':
				return self::multiselect( $field, $raw );
			case 'rows':
				return self::rows( $field, $raw );
			case 'secret':
				return self::secret( $field, $raw );
			case 'custom':
				if ( ! is_scalar( $raw ) && ! is_array( $raw ) ) {
					return self::fail( 'bad_format' );
				}
				return self::ok( $raw );
		}
		return self::fail( 'unknown_field' );
	}

	/** @param mixed $raw */
	private static function toggle( $raw ): array {
		if ( true === $raw || 1 === $raw || in_array( $raw, array( 'yes', '1', 'true', 'on' ), true ) ) {
			return self::ok( 'yes' );
		}
		if ( false === $raw || 0 === $raw || null === $raw || in_array( $raw, array( 'no', '0', 'false', 'off', '' ), true ) ) {
			return self::ok( 'no' );
		}
		return self::fail( 'bad_format' );
	}

	/**
	 * @param array<string,mixed> $field Normalized field.
	 * @param string              $type  Field type.
	 * @param mixed               $raw
	 */
	private static function text_like( array $field, string $type, $raw ): array {
		if ( null === $raw ) {
			$raw = '';
		}
		if ( ! is_scalar( $raw ) ) {
			return self::fail( 'bad_format' );
		}
		$raw = (string) $raw;

		$max = (int) ( $field['maxlength'] ?? 0 );
		if ( self::length( $raw ) > ( $max > 0 ? $max : self::DEFAULT_MAXLENGTH ) ) {
			return self::fail( 'too_long' );
		}

		switch ( $type ) {
			case 'slug':
				$value = sanitize_title( $raw );
				break;
			case 'email':
				$value = sanitize_email( $raw );
				if ( '' !== trim( $raw ) && ( '' === $value || ! is_email( $value ) ) ) {
					return self::fail( 'bad_format' );
				}
				break;
			case 'url':
				$value = '' === trim( $raw ) ? '' : esc_url_raw( trim( $raw ), array( 'http', 'https' ) );
				if ( '' !== trim( $raw ) && '' === $value ) {
					return self::fail( 'bad_format' );
				}
				break;
			case 'color':
				$value = '' === trim( $raw ) ? '' : (string) sanitize_hex_color( trim( $raw ) );
				if ( '' !== trim( $raw ) && '' === $value ) {
					return self::fail( 'bad_format' );
				}
				break;
			case 'textarea':
				$value = ! empty( $field['html'] ) ? wp_kses_post( $raw ) : sanitize_textarea_field( $raw );
				break;
			default:
				$value = sanitize_text_field( $raw );
		}

		if ( '' === $value ) {
			if ( ! empty( $field['required'] ) ) {
				return self::fail( 'required' );
			}
			if ( ! empty( $field['empty_default'] ) ) {
				$value = is_scalar( $field['default'] ?? '' ) ? (string) ( $field['default'] ?? '' ) : '';
			}
			return self::ok( $value );
		}

		$pattern = (string) ( $field['pattern'] ?? '' );
		if ( '' !== $pattern && 1 !== preg_match( '~^(?:' . str_replace( '~', '\~', $pattern ) . ')$~u', $value ) ) {
			return self::fail( 'bad_format' );
		}
		return self::ok( $value );
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $raw
	 */
	private static function number( array $field, $raw ): array {
		if ( ( null === $raw || '' === $raw ) ) {
			if ( ! empty( $field['required'] ) ) {
				return self::fail( 'required' );
			}
			return self::ok( $field['default'] ?? '' );
		}
		if ( ! is_scalar( $raw ) || ! is_numeric( trim( (string) $raw ) ) ) {
			return self::fail( 'bad_format' );
		}
		$step    = $field['step'] ?? null;
		$integer = null === $step || ( is_numeric( $step ) && floor( (float) $step ) === (float) $step && 'any' !== $step );
		$num     = (float) trim( (string) $raw );
		if ( ! is_finite( $num ) || ( $integer && abs( $num ) > PHP_INT_MAX ) ) {
			return self::fail( 'out_of_range' );
		}
		if ( $integer && floor( $num ) !== $num ) {
			return self::fail( 'bad_format' );
		}
		if ( null !== $field['min'] && is_numeric( $field['min'] ) && $num < (float) $field['min'] ) {
			return self::fail( 'out_of_range' );
		}
		if ( null !== $field['max'] && is_numeric( $field['max'] ) && $num > (float) $field['max'] ) {
			return self::fail( 'out_of_range' );
		}
		return self::ok( $integer ? (int) $num : $num );
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $raw
	 */
	private static function select( array $field, $raw ): array {
		if ( ! is_scalar( $raw ) ) {
			return self::fail( 'bad_format' );
		}
		$raw = (string) $raw;
		if ( ! array_key_exists( $raw, self::options( $field ) ) ) {
			return self::fail( 'invalid_choice' );
		}
		return self::ok( $raw );
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $raw
	 */
	private static function multiselect( array $field, $raw ): array {
		if ( null === $raw || '' === $raw ) {
			$raw = array();
		}
		if ( ! is_array( $raw ) ) {
			return self::fail( 'bad_format' );
		}
		$options = self::options( $field );
		$picked  = array();
		foreach ( $raw as $item ) {
			if ( ! is_scalar( $item ) ) {
				return self::fail( 'bad_format' );
			}
			$item = (string) $item;
			if ( ! array_key_exists( $item, $options ) ) {
				return self::fail( 'invalid_choice' );
			}
			$picked[ $item ] = true;
		}
		if ( empty( $picked ) && ! empty( $field['required'] ) ) {
			return self::fail( 'required' );
		}
		return self::ok( array_map( 'strval', array_keys( $picked ) ) );
	}

	/**
	 * @param array<string,mixed> $field
	 * @param mixed               $raw
	 */
	private static function secret( array $field, $raw ): array {
		if ( ! is_array( $raw ) || ! isset( $raw['action'] ) ) {
			return self::fail( 'bad_format' );
		}
		if ( 'clear' === $raw['action'] ) {
			if ( ! empty( $field['required'] ) ) {
				return self::fail( 'required' );
			}
			return self::ok( array( 'action' => 'clear' ) );
		}
		if ( 'replace' !== $raw['action'] || ! isset( $raw['value'] ) || ! is_scalar( $raw['value'] ) ) {
			return self::fail( 'bad_format' );
		}
		// Keys and tokens pass through as given (no tag or percent-sequence stripping); only
		// surrounding whitespace is dropped and control characters are refused. A field's own
		// `sanitize` or the screen's `store_set` may apply further rules.
		$value = trim( (string) $raw['value'] );
		if ( '' === $value ) {
			return self::fail( 'required' );
		}
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return self::fail( 'bad_format' );
		}
		$max = (int) ( $field['maxlength'] ?? 0 );
		if ( self::length( $value ) > ( $max > 0 ? $max : 2000 ) ) {
			return self::fail( 'too_long' );
		}
		if ( is_callable( $field['sanitize'] ?? null ) ) {
			$value = (string) call_user_func( $field['sanitize'], $value, $field );
		}
		return self::ok(
			array(
				'action' => 'replace',
				'value'  => $value,
			)
		);
	}

	/**
	 * A list of rows; every row is column => value and each column is validated by its own field
	 * description. Rows whose columns are all empty are dropped; unknown columns are refused.
	 *
	 * @param array<string,mixed> $field Normalized field.
	 * @param mixed               $raw   Submitted rows.
	 */
	private static function rows( array $field, $raw ): array {
		if ( null === $raw || '' === $raw ) {
			$raw = array();
		}
		if ( ! is_array( $raw ) ) {
			return self::fail( 'bad_format' );
		}
		$columns = is_array( $field['columns'] ?? null ) ? $field['columns'] : array();
		if ( ! $columns ) {
			return self::fail( 'bad_format' );
		}
		if ( count( $raw ) > (int) ( $field['max_rows'] ?? 200 ) ) {
			return self::fail( 'too_long' );
		}
		// Describe each column once; choice lists are resolved once for all rows.
		$subs = array();
		foreach ( $columns as $key => $column ) {
			$sub = Field::normalize( array_merge( (array) $column, array( 'id' => (string) $key ) ), 'wc' );
			if ( null === $sub || 'rows' === $sub['type'] || 'secret' === $sub['type'] || ! Field::writable( $sub ) ) {
				return self::fail( 'bad_format' );
			}
			if ( in_array( $sub['type'], array( 'select', 'multiselect' ), true ) ) {
				$sub['options']    = self::options( $sub );
				$sub['options_cb'] = null;
			}
			$subs[ (string) $key ] = $sub;
		}
		$out = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || array_diff_key( $row, $columns ) ) {
				return self::fail( 'bad_format' );
			}
			$blank = true;
			foreach ( $row as $cell ) {
				if ( ! is_scalar( $cell ) && null !== $cell ) {
					return self::fail( 'bad_format' );
				}
				if ( '' !== trim( (string) $cell ) ) {
					$blank = false;
				}
			}
			if ( $blank ) {
				continue;
			}
			$clean = array();
			foreach ( $subs as $key => $sub ) {
				$result = self::clean( $sub, $row[ $key ] ?? '' );
				if ( ! $result['ok'] ) {
					return $result;
				}
				$clean[ (string) $key ] = $result['value'];
			}
			$out[] = $clean;
		}
		return self::ok( $out );
	}

	/**
	 * Resolved choices of a select / multiselect. `options_cb` is only called here, when it is needed.
	 *
	 * @param array<string,mixed> $field
	 * @return array<string,mixed>
	 */
	public static function options( array $field ): array {
		if ( is_callable( $field['options_cb'] ?? null ) ) {
			$options = call_user_func( $field['options_cb'] );
			return is_array( $options ) ? $options : array();
		}
		return is_array( $field['options'] ?? null ) ? $field['options'] : array();
	}

	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/** @param mixed $value */
	private static function ok( $value ): array {
		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	private static function fail( string $code ): array {
		return array(
			'ok'   => false,
			'code' => $code,
		);
	}
}
