<?php
/**
 * Moksa Kit — reads and writes settings values, and computes their versions.
 *
 * By default every field is one option named by its id. A screen may supply its own `get` / `set`
 * callables (encrypted storage, a packed array option, a future secrets store); the kit then never
 * touches the stored representation itself.
 *
 * Versions ("base") let two people save different fields of one page without blocking each other:
 *  - an ordinary field's version is a short hash of its current value;
 *  - a secret's version is a random token kept in `<id>_rev`, renewed on every replace / clear, so
 *    nothing derived from the secret ever reaches the browser.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit\Admin;

defined( 'ABSPATH' ) || exit;

final class Store {

	/** Suffix of the option that holds a secret's version token. */
	public const REV_SUFFIX = '_rev';

	/**
	 * Current stored value.
	 *
	 * @param array<string,mixed> $field  Normalized field.
	 * @param array<string,mixed> $screen Normalized screen config.
	 * @return mixed
	 */
	public static function get( array $field, array $screen ) {
		if ( is_callable( $screen['store_get'] ?? null ) ) {
			return call_user_func( $screen['store_get'], $field );
		}
		return get_option( (string) $field['id'], $field['default'] ?? '' );
	}

	/**
	 * Write a cleaned value. Secrets arrive as `array( 'action' => 'replace'|'clear', … )`.
	 *
	 * @param array<string,mixed> $field  Normalized field.
	 * @param mixed               $value  Value from {@see Validator::clean()}.
	 * @param array<string,mixed> $screen Normalized screen config.
	 */
	public static function set( array $field, $value, array $screen ): void {
		$id = (string) $field['id'];
		if ( 'secret' === $field['type'] ) {
			$stored = ( is_array( $value ) && 'replace' === ( $value['action'] ?? '' ) ) ? (string) $value['value'] : '';
			if ( is_callable( $screen['store_set'] ?? null ) ) {
				call_user_func( $screen['store_set'], $field, $stored );
			} else {
				update_option( $id, $stored, false );
			}
			update_option( $id . self::REV_SUFFIX, wp_generate_password( 12, false ), false );
			return;
		}
		if ( is_callable( $screen['store_set'] ?? null ) ) {
			call_user_func( $screen['store_set'], $field, $value );
			return;
		}
		if ( null === $field['autoload'] ) {
			update_option( $id, $value );
		} else {
			update_option( $id, $value, (bool) $field['autoload'] );
		}
	}

	/**
	 * Version of the field's current value.
	 *
	 * @param array<string,mixed> $field  Normalized field.
	 * @param array<string,mixed> $screen Normalized screen config.
	 */
	public static function base( array $field, array $screen ): string {
		if ( 'secret' === $field['type'] ) {
			$rev = get_option( (string) $field['id'] . self::REV_SUFFIX, '0' );
			return is_scalar( $rev ) ? (string) $rev : '0';
		}
		return self::hash( self::get( $field, $screen ) );
	}

	/**
	 * What the browser may see of the current value. Secrets only say whether one is stored.
	 *
	 * @param array<string,mixed> $field  Normalized field.
	 * @param array<string,mixed> $screen Normalized screen config.
	 * @return mixed
	 */
	public static function public_value( array $field, array $screen ) {
		$value = self::get( $field, $screen );
		if ( 'secret' === $field['type'] ) {
			return array( 'set' => is_string( $value ) ? '' !== $value : ! empty( $value ) );
		}
		return $value;
	}

	/**
	 * Short, stable hash of a value; also used to tell whether a write changes anything.
	 *
	 * @param mixed $value Value.
	 */
	public static function hash( $value ): string {
		return substr( md5( (string) wp_json_encode( self::canonical( $value ) ) ), 0, 12 );
	}

	/**
	 * Scalars as strings so `1`, `'1'` and `true` read the same way they do when WordPress hands
	 * them back from the options table.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function canonical( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'canonical' ), $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		if ( null === $value ) {
			return '';
		}
		return is_scalar( $value ) ? (string) $value : $value;
	}
}
