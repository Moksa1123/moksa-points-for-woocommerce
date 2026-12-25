<?php
/**
 * Moksa Kit — settings field descriptor normalizer.
 *
 * Plugins keep describing their fields the way they already do; this turns each source format into
 * one internal shape that Validator, Store and the REST layer understand. Source formats:
 *
 *  - `moksa`: the coupon / points `groups()` field arrays (`checkbox` or `toggle`, `text` with an
 *    optional `'sanitize' => 'slug'`, `select`, `textarea`, `number`, `color`, `secret`).
 *  - `wc`: WooCommerce settings arrays (`checkbox`, `text`, `password`, `number`, `select`,
 *    `multiselect`, `textarea`, `color`, `email`, `url`; layout rows become `display`).
 *
 * A type this class does not know becomes `custom` when the field brings its own `sanitize`
 * callable, otherwise `display` (rendered by the plugin, never written through the kit).
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit\Admin;

defined( 'ABSPATH' ) || exit;

final class Field {

	/** Types the kit can validate and store. */
	public const WRITABLE = array( 'toggle', 'text', 'slug', 'textarea', 'number', 'select', 'multiselect', 'color', 'url', 'email', 'secret', 'rows', 'custom' );

	/**
	 * Normalize one field from a source format. Returns null for a row without an id.
	 *
	 * @param array<string,mixed> $raw    Field as the plugin describes it.
	 * @param string              $format `moksa` or `wc`.
	 * @return array<string,mixed>|null
	 */
	public static function normalize( array $raw, string $format = 'moksa' ): ?array {
		$id = isset( $raw['id'] ) ? (string) $raw['id'] : '';
		if ( '' === $id ) {
			return null;
		}
		$type = 'wc' === $format ? self::wc_type( $raw ) : self::moksa_type( $raw );

		$attrs = isset( $raw['custom_attributes'] ) && is_array( $raw['custom_attributes'] ) ? $raw['custom_attributes'] : array();

		$field = array(
			'id'            => $id,
			'type'          => $type,
			'default'       => array_key_exists( 'default', $raw ) ? $raw['default'] : self::type_default( $type ),
			'options'       => isset( $raw['options'] ) && is_array( $raw['options'] ) ? $raw['options'] : array(),
			'options_cb'    => $raw['options_cb'] ?? null,
			'min'           => $raw['min'] ?? ( $attrs['min'] ?? null ),
			'max'           => $raw['max'] ?? ( $attrs['max'] ?? null ),
			'step'          => $raw['step'] ?? ( $attrs['step'] ?? null ),
			'maxlength'     => isset( $raw['maxlength'] ) ? (int) $raw['maxlength'] : 0,
			'pattern'       => isset( $raw['pattern'] ) ? (string) $raw['pattern'] : '',
			'required'      => ! empty( $raw['required'] ),
			'validate'      => $raw['validate'] ?? null,
			'sanitize'      => $raw['sanitize'] ?? null,
			'cap'           => isset( $raw['cap'] ) ? (string) $raw['cap'] : '',
			'after_save'    => isset( $raw['after_save'] ) ? (string) $raw['after_save'] : '',
			'autoload'      => array_key_exists( 'autoload', $raw ) ? $raw['autoload'] : null,
			// Not to be kept in browser storage. It does not hide the value from the settings API.
			'private'       => 'secret' === $type || ! empty( $raw['private'] ),
			'empty_default' => array_key_exists( 'empty_default', $raw ) ? (bool) $raw['empty_default'] : ( 'moksa' === $format && in_array( $type, array( 'text', 'slug' ), true ) ),
			'html'          => 'textarea_html' === ( $raw['sanitize'] ?? '' ),
			'lazy_cb'       => $raw['lazy_cb'] ?? null,
			// rows: each column is a field array keyed by column name (type, options, min, max…).
			'columns'       => isset( $raw['columns'] ) && is_array( $raw['columns'] ) ? $raw['columns'] : array(),
			'max_rows'      => isset( $raw['max_rows'] ) ? max( 1, (int) $raw['max_rows'] ) : 200,
			'ordered'       => ! empty( $raw['ordered'] ),
		);

		// 'slug' / 'textarea_html' are built-in names, not callables.
		if ( is_string( $field['sanitize'] ) && in_array( $field['sanitize'], array( 'slug', 'textarea_html' ), true ) ) {
			$field['sanitize'] = null;
		}
		if ( 'custom' === $type && ! is_callable( $field['sanitize'] ) ) {
			$field['type'] = 'display';
		}
		return $field;
	}

	/** True when the kit may write this field. */
	public static function writable( array $field ): bool {
		return in_array( (string) ( $field['type'] ?? '' ), self::WRITABLE, true );
	}

	/** @param array<string,mixed> $raw */
	private static function moksa_type( array $raw ): string {
		$type = isset( $raw['type'] ) ? (string) $raw['type'] : 'checkbox';
		switch ( $type ) {
			case 'checkbox':
			case 'toggle':
				return 'toggle';
			case 'text':
				return 'slug' === ( $raw['sanitize'] ?? '' ) ? 'slug' : 'text';
			case 'textarea':
			case 'number':
			case 'select':
			case 'multiselect':
			case 'rows':
			case 'color':
			case 'url':
			case 'email':
			case 'secret':
				return $type;
		}
		return isset( $raw['sanitize'] ) && is_callable( $raw['sanitize'] ) ? 'custom' : 'display';
	}

	/** @param array<string,mixed> $raw */
	private static function wc_type( array $raw ): string {
		$type = isset( $raw['type'] ) ? (string) $raw['type'] : 'text';
		switch ( $type ) {
			case 'checkbox':
			case 'toggle':
				return 'toggle';
			case 'password':
				return 'secret';
			case 'text':
			case 'textarea':
			case 'number':
			case 'select':
			case 'multiselect':
			case 'color':
			case 'url':
			case 'email':
				return $type;
		}
		return isset( $raw['sanitize'] ) && is_callable( $raw['sanitize'] ) ? 'custom' : 'display';
	}

	/** @return mixed */
	private static function type_default( string $type ) {
		switch ( $type ) {
			case 'toggle':
				return 'no';
			case 'multiselect':
			case 'rows':
				return array();
		}
		return '';
	}
}
