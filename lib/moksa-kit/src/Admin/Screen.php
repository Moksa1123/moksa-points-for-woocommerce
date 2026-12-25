<?php
/**
 * Moksa Kit — a plugin's settings screen, registered once and served by REST and admin-post alike.
 *
 * The plugin keeps printing its own form. The kit adds: a REST pair per page (read values and
 * versions, save only the changed fields), the same validation for the no-JS admin-post path, and
 * the browser behaviour in assets/admin-screen.js.
 *
 * Config (array, `'api' => 1`; unknown keys are ignored so newer configs keep working):
 *  - id          string   Plugin code, e.g. `moksafocou`. Also the key of the JS config.
 *  - prefix      string   Every field id must start with it, e.g. `moksafocou_`.
 *  - rest_ns     string   The plugin's own REST namespace, e.g. `moksafocou/v1`.
 *  - capability  string   Needed for every read and write of this screen.
 *  - pages       string[] Page slugs.
 *  - fields      callable `( string $page ): array` raw field arrays of that page, in `format`.
 *  - format      string   `moksa` (default) or `wc`.
 *  - current     callable `(): string` page slug of the admin screen being shown, '' elsewhere.
 *  - messages    array    Sentences the browser shows, keyed by message / error code.
 *  - audit       callable `( string $id, mixed $old, mixed $new, string $source ): void`, optional.
 *                 A secret is reported as old `''`, new `*`; its value never reaches the audit.
 *  - store_get / store_set callable, optional ({@see Store}).
 *  - trim_commands bool, default true. Leaves the Command Palette scripts off this screen's own
 *                 page, together with WooCommerce's editor data store (`wc-entities`) and the block
 *                 editor packages it pulls in; every other admin page keeps them. Set it to false if
 *                 this settings page itself uses WooCommerce or block editor components.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit\Admin;

defined( 'ABSPATH' ) || exit;

final class Screen {

	/** @var array<string,array<string,mixed>> */
	private static $screens = array();

	/** @var bool */
	private static $hooked = false;

	/**
	 * Register a settings screen. Call it on every request (it only stores the config and hooks once).
	 *
	 * @param array<string,mixed> $config See the class docblock.
	 */
	public static function register( array $config ): void {
		$screen = self::normalize( $config );
		if ( null === $screen ) {
			return;
		}
		self::$screens[ $screen['id'] ] = $screen;

		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'rest_api_init', array( Rest::class, 'register_routes' ) );
			add_action( 'admin_enqueue_scripts', array( Assets::class, 'enqueue' ) );
		}
	}

	/**
	 * A registered screen's normalized config.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function get( string $id ): ?array {
		return self::$screens[ $id ] ?? null;
	}

	/** @return array<string,array<string,mixed>> */
	public static function all(): array {
		return self::$screens;
	}

	/**
	 * Normalized fields of one page, keyed by id. Ids without the screen prefix are dropped.
	 *
	 * @param array<string,mixed> $screen Normalized config.
	 * @return array<string,array<string,mixed>>
	 */
	public static function fields( array $screen, string $page ): array {
		if ( ! in_array( $page, $screen['pages'], true ) ) {
			return array();
		}
		$raw = call_user_func( $screen['fields'], $page );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$field = Field::normalize( $row, $screen['format'] );
			if ( null === $field || 0 !== strpos( $field['id'], $screen['prefix'] ) ) {
				continue;
			}
			$out[ $field['id'] ] = $field;
		}
		return $out;
	}

	/**
	 * Values and versions of a page's writable fields, as the browser receives them.
	 *
	 * @param array<string,mixed> $screen Normalized config.
	 * @return array<string,mixed>
	 */
	public static function payload( array $screen, string $page ): array {
		$fields = array();
		foreach ( self::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) || ! self::can( $field, $screen ) ) {
				continue;
			}
			$fields[ $id ] = array(
				'type'  => $field['type'],
				'value' => Store::public_value( $field, $screen ),
				'base'  => Store::base( $field, $screen ),
			);
		}
		return array(
			'page'   => $page,
			'fields' => $fields,
		);
	}

	/**
	 * Save a batch of changes: all of them or none.
	 *
	 * Order: page capability (caller) → every id registered on this page (400) → prefix (400) →
	 * per-field capability (403) → versions (409) → validation (422) → write.
	 *
	 * @param array<string,mixed> $screen  Normalized config.
	 * @param string              $page    Page slug.
	 * @param array<string,mixed> $changes id => submitted value.
	 * @param array<string,mixed> $base    id => version the browser started from.
	 * @param string[]            $force   Ids whose version check is skipped (user chose "keep mine").
	 * @param string              $source  Audit source label.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save( array $screen, string $page, array $changes, array $base, array $force, string $source = 'rest' ) {
		$fields = self::fields( $screen, $page );

		foreach ( array_keys( $changes ) as $id ) {
			$id = (string) $id;
			if ( ! isset( $fields[ $id ] ) || ! Field::writable( $fields[ $id ] ) ) {
				return self::error( 'moksa_unknown_field', 400, array( 'field' => $id ) );
			}
			if ( 0 !== strpos( $id, $screen['prefix'] ) ) {
				return self::error( 'moksa_unknown_field', 400, array( 'field' => $id ) );
			}
		}
		foreach ( array_keys( $changes ) as $id ) {
			if ( ! self::can( $fields[ (string) $id ], $screen ) ) {
				return self::error( 'moksa_forbidden', 403, array( 'field' => (string) $id ) );
			}
		}

		$force          = array_map( 'strval', $force );
		$conflicts      = array();
		$secret_changed = array();
		foreach ( array_keys( $changes ) as $id ) {
			$id    = (string) $id;
			$field = $fields[ $id ];
			if ( in_array( $id, $force, true ) || ! array_key_exists( $id, $base ) ) {
				continue;
			}
			$current_base = Store::base( $field, $screen );
			if ( (string) $base[ $id ] === $current_base ) {
				continue;
			}
			if ( 'secret' === $field['type'] ) {
				$secret_changed[] = $id;
				continue;
			}
			// Somebody else saved the very value being sent: nothing is in dispute.
			$sent = Validator::prepare( $field, $changes[ $id ] );
			if ( $sent['ok'] && Store::version( $field, $sent['value'] ) === $current_base ) {
				continue;
			}
			$conflicts[] = array(
				'id'           => $id,
				'current'      => Store::public_value( $field, $screen ),
				'current_base' => $current_base,
			);
		}
		if ( $conflicts || $secret_changed ) {
			return self::error(
				'moksa_conflict',
				409,
				array(
					'conflicts'      => $conflicts,
					'secret_changed' => $secret_changed,
				)
			);
		}

		$clean  = array();
		$errors = array();
		foreach ( $changes as $id => $raw ) {
			$result = Validator::clean( $fields[ (string) $id ], $raw );
			if ( $result['ok'] ) {
				$clean[ (string) $id ] = $result['value'];
			} else {
				$errors[ (string) $id ] = $result['code'];
			}
		}
		if ( $errors ) {
			return self::error( 'moksa_invalid', 422, array( 'errors' => $errors ) );
		}

		$saved  = array();
		$bases  = array();
		$reload = false;
		foreach ( $clean as $id => $value ) {
			$field = $fields[ $id ];
			$old   = Store::get( $field, $screen );
			if ( 'secret' === $field['type'] || Store::hash( $old ) !== Store::hash( $value ) ) {
				Store::set( $field, $value, $screen );
				if ( is_callable( $screen['audit'] ) ) {
					$is_secret = 'secret' === $field['type'];
					call_user_func( $screen['audit'], $id, $is_secret ? '' : $old, $is_secret ? '*' : $value, $source );
				}
				if ( 'reload' === $field['after_save'] ) {
					$reload = true;
				}
			}
			$saved[ $id ] = Store::public_value( $field, $screen );
			$bases[ $id ] = Store::base( $field, $screen );
		}

		return array(
			'saved'  => $saved,
			'base'   => $bases,
			'reload' => $reload,
		);
	}

	/**
	 * Content of a field loaded on demand (logs, reports, long option lists).
	 *
	 * The field must be registered on this page with a `lazy_cb`; the user needs the page capability
	 * (checked by the route) and the field's own one. A returned `html` key is passed through
	 * wp_kses_post(); everything else is handed to the page as data.
	 *
	 * @param array<string,mixed> $screen   Normalized config.
	 * @param string              $page     Page slug.
	 * @param string              $field_id Field id.
	 * @param \WP_REST_Request    $request  The request (query arguments are the plugin's to clean).
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function lazy( array $screen, string $page, string $field_id, $request ) {
		$fields = self::fields( $screen, $page );
		if ( ! isset( $fields[ $field_id ] ) || ! is_callable( $fields[ $field_id ]['lazy_cb'] ) ) {
			return self::error( 'moksa_unknown_field', 404, array( 'field' => $field_id ) );
		}
		if ( ! self::can( $fields[ $field_id ], $screen ) ) {
			return self::error( 'moksa_forbidden', 403, array( 'field' => $field_id ) );
		}
		$data = call_user_func( $fields[ $field_id ]['lazy_cb'], $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data = is_array( $data ) ? $data : array();
		if ( isset( $data['html'] ) ) {
			$data['html'] = wp_kses_post( (string) $data['html'] );
		}
		return $data;
	}

	/**
	 * Save from a classic form post. The caller has already checked its nonce and capability and
	 * passes the posted values it read, sanitized, for this page's field ids.
	 *
	 * Absent toggles mean "no", absent multiselects mean "none"; an empty secret keeps the stored one
	 * and `<id>__clear` removes it.
	 *
	 * A form that printed {@see base_fields()} passes that string on as `moksa_base`. Then fields still showing
	 * what the form showed are left alone (not validated, not written), and an edited field somebody else
	 * saved meanwhile refuses the whole save with `moksa_conflict` (409). Without `moksa_base` every
	 * posted value is validated and written; a `moksa_base` that cannot be read refuses the save with
	 * `moksa_bad_request` (400).
	 *
	 * @param string              $screen_id Registered screen id.
	 * @param string              $page      Page slug.
	 * @param array<string,mixed> $posted    id => posted value (`<id>__clear` for secrets, `moksa_base` as posted).
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function save_posted( string $screen_id, string $page, array $posted ) {
		$screen = self::get( $screen_id );
		if ( null === $screen ) {
			return self::error( 'moksa_unknown_screen', 400, array() );
		}
		if ( ! current_user_can( $screen['capability'] ) ) {
			return self::error( 'moksa_forbidden', 403, array() );
		}
		$changes = array();
		foreach ( self::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) || ! self::can( $field, $screen ) ) {
				continue;
			}
			switch ( $field['type'] ) {
				case 'toggle':
					$changes[ $id ] = isset( $posted[ $id ] ) ? $posted[ $id ] : 'no';
					break;
				case 'multiselect':
					$changes[ $id ] = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? $posted[ $id ] : array();
					break;
				case 'rows':
					// Only a list the form actually showed (SettingsUi::repeater prints <id>__present) is
					// saved; then no rows posted means every row was removed.
					if ( isset( $posted[ $id ] ) || ! empty( $posted[ $id . '__present' ] ) ) {
						$changes[ $id ] = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? array_values( $posted[ $id ] ) : array();
					}
					break;
				case 'secret':
					if ( ! empty( $posted[ $id . '__clear' ] ) ) {
						$changes[ $id ] = array( 'action' => 'clear' );
					} elseif ( isset( $posted[ $id ] ) && '' !== trim( (string) $posted[ $id ] ) ) {
						$changes[ $id ] = array(
							'action' => 'replace',
							'value'  => (string) $posted[ $id ],
						);
					}
					break;
				default:
					if ( array_key_exists( $id, $posted ) ) {
						$changes[ $id ] = $posted[ $id ];
					}
			}
		}
		$versions = array();
		if ( isset( $posted['moksa_base'] ) ) {
			$versions = is_string( $posted['moksa_base'] ) ? json_decode( $posted['moksa_base'], true ) : null;
			if ( ! is_array( $versions ) ) {
				return self::error( 'moksa_bad_request', 400, array() );
			}
		}
		$base = array();
		foreach ( $versions as $id => $version ) {
			if ( isset( $changes[ $id ] ) && is_string( $version ) ) {
				$base[ $id ] = $version;
			}
		}
		if ( $base ) {
			$fields = self::fields( $screen, $page );
			foreach ( $base as $id => $version ) {
				if ( 'secret' !== $fields[ $id ]['type'] && self::untouched( $fields[ $id ], $changes[ $id ], $version ) ) {
					unset( $changes[ $id ], $base[ $id ] );
				}
			}
		}

		return self::save( $screen, $page, $changes, $base, array_values( array_diff( array_keys( $changes ), array_keys( $base ) ) ), 'ui' );
	}

	/**
	 * One hidden input, `moksa_base`, carrying the version of every field the current user may change.
	 * Print it inside the settings form so that a save without JavaScript can tell what was edited.
	 * Being a single variable it arrives whole or not at all.
	 */
	public static function base_fields( string $screen_id, string $page ): string {
		$screen = self::get( $screen_id );
		if ( null === $screen || ! current_user_can( $screen['capability'] ) ) {
			return '';
		}
		$versions = array();
		foreach ( self::fields( $screen, $page ) as $id => $field ) {
			if ( Field::writable( $field ) && self::can( $field, $screen ) ) {
				$versions[ $id ] = Store::base( $field, $screen );
			}
		}
		return $versions ? '<input type="hidden" name="moksa_base" value="' . esc_attr( (string) wp_json_encode( $versions ) ) . '">' : '';
	}

	/**
	 * Whether a posted value is the one the form was drawn with.
	 *
	 * @param array<string,mixed> $field   Normalized field.
	 * @param mixed               $value   Posted value.
	 * @param string              $version Version the form was drawn with.
	 */
	private static function untouched( array $field, $value, string $version ): bool {
		if ( Store::version( $field, $value ) === $version ) {
			return true;
		}
		$result = Validator::prepare( $field, $value );
		return $result['ok'] && Store::version( $field, $result['value'] ) === $version;
	}

	/**
	 * Writable field ids of a page the current user may change (the ids a classic form should read).
	 *
	 * @return string[]
	 */
	public static function writable_ids( string $screen_id, string $page ): array {
		$screen = self::get( $screen_id );
		if ( null === $screen ) {
			return array();
		}
		$ids = array();
		foreach ( self::fields( $screen, $page ) as $id => $field ) {
			if ( Field::writable( $field ) && self::can( $field, $screen ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * @param array<string,mixed> $field
	 * @param array<string,mixed> $screen
	 */
	private static function can( array $field, array $screen ): bool {
		$cap = '' !== $field['cap'] ? $field['cap'] : $screen['capability'];
		return current_user_can( $cap );
	}

	/**
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>|null
	 */
	private static function normalize( array $config ): ?array {
		$id     = isset( $config['id'] ) ? sanitize_key( (string) $config['id'] ) : '';
		$prefix = isset( $config['prefix'] ) ? (string) $config['prefix'] : '';
		$ns     = isset( $config['rest_ns'] ) ? trim( (string) $config['rest_ns'], '/' ) : '';
		$cap    = isset( $config['capability'] ) ? (string) $config['capability'] : '';
		$pages  = isset( $config['pages'] ) && is_array( $config['pages'] ) ? array_values( array_filter( array_map( 'sanitize_key', $config['pages'] ) ) ) : array();
		if ( '' === $id || strlen( $prefix ) < 4 || '' === $ns || '' === $cap || ! $pages || ! is_callable( $config['fields'] ?? null ) ) {
			return null;
		}
		return array(
			'id'            => $id,
			'prefix'        => $prefix,
			'rest_ns'       => $ns,
			'capability'    => $cap,
			'pages'         => $pages,
			'fields'        => $config['fields'],
			'format'        => 'wc' === ( $config['format'] ?? '' ) ? 'wc' : 'moksa',
			'current'       => is_callable( $config['current'] ?? null ) ? $config['current'] : null,
			'messages'      => isset( $config['messages'] ) && is_array( $config['messages'] ) ? $config['messages'] : array(),
			'audit'         => is_callable( $config['audit'] ?? null ) ? $config['audit'] : null,
			'store_get'     => is_callable( $config['store_get'] ?? null ) ? $config['store_get'] : null,
			'store_set'     => is_callable( $config['store_set'] ?? null ) ? $config['store_set'] : null,
			'trim_commands' => ! array_key_exists( 'trim_commands', $config ) || ! empty( $config['trim_commands'] ),
		);
	}

	/**
	 * @param string              $code   Error code (also the message: the kit has no sentences).
	 * @param int                 $status HTTP status.
	 * @param array<string,mixed> $data   Extra data for the browser.
	 */
	private static function error( string $code, int $status, array $data ): \WP_Error {
		return new \WP_Error( $code, $code, array_merge( $data, array( 'status' => $status ) ) );
	}
}
