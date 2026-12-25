<?php
/**
 * Moksa Kit — REST routes of the registered settings screens.
 *
 * Each plugin gets its own pair under its own namespace, so deactivating one plugin never takes
 * another plugin's settings API with it:
 *
 *   GET  /{ns}/settings/{page}   values + versions of the page's writable fields
 *   POST /{ns}/settings/{page}   { changes: {id: value}, base: {id: version}, force: [id] }
 *
 * Authentication is the standard cookie + `X-WP-Nonce` (wp_rest) that wp.apiFetch sends; without a
 * valid nonce WordPress treats the request as logged out and the permission check refuses it.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit\Admin;

defined( 'ABSPATH' ) || exit;

final class Rest {

	/** Most fields one save may carry. */
	private const MAX_CHANGES = 300;

	/** Register the routes of every registered screen (rest_api_init). */
	public static function register_routes(): void {
		foreach ( Screen::all() as $screen ) {
			$id = $screen['id'];
			register_rest_route(
				$screen['rest_ns'],
				'/settings/(?P<page>[a-z0-9_-]+)',
				array(
					array(
						'methods'             => 'GET',
						'callback'            => static function ( \WP_REST_Request $request ) use ( $id ) {
							return Rest::read( $id, $request );
						},
						'permission_callback' => static function () use ( $id ): bool {
							return Rest::allowed( $id );
						},
					),
					array(
						'methods'             => 'POST',
						'callback'            => static function ( \WP_REST_Request $request ) use ( $id ) {
							return Rest::write( $id, $request );
						},
						'permission_callback' => static function () use ( $id ): bool {
							return Rest::allowed( $id );
						},
					),
				)
			);
			register_rest_route(
				$screen['rest_ns'],
				'/settings/(?P<page>[a-z0-9_-]+)/lazy/(?P<field>[a-z0-9_-]+)',
				array(
					'methods'             => 'GET',
					'callback'            => static function ( \WP_REST_Request $request ) use ( $id ) {
						return Rest::lazy( $id, $request );
					},
					'permission_callback' => static function () use ( $id ): bool {
						return Rest::allowed( $id );
					},
				)
			);
		}
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function lazy( string $screen_id, \WP_REST_Request $request ) {
		$screen = Screen::get( $screen_id );
		$page   = (string) $request->get_param( 'page' );
		if ( null === $screen || ! in_array( $page, $screen['pages'], true ) ) {
			return new \WP_Error( 'moksa_unknown_page', 'moksa_unknown_page', array( 'status' => 404 ) );
		}
		$result = Screen::lazy( $screen, $page, (string) $request->get_param( 'field' ), $request );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/** Page capability of a screen; never true for an unknown screen. */
	public static function allowed( string $screen_id ): bool {
		$screen = Screen::get( $screen_id );
		return null !== $screen && current_user_can( $screen['capability'] );
	}

	/**
	 * The GET response of a page for printing into the page itself, under the same checks as the
	 * route: page capability here, known page, and per-field capability in {@see Screen::payload()}.
	 * Filters other code hooks into REST dispatch do not run, as nothing is dispatched.
	 *
	 * @return array<string,mixed>|null Null when the current user may not read the page.
	 */
	public static function preload( string $screen_id, string $page ): ?array {
		$screen = Screen::get( $screen_id );
		if ( null === $screen || ! self::allowed( $screen_id ) || ! in_array( $page, $screen['pages'], true ) ) {
			return null;
		}
		return Screen::payload( $screen, $page );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function read( string $screen_id, \WP_REST_Request $request ) {
		$screen = Screen::get( $screen_id );
		$page   = (string) $request->get_param( 'page' );
		if ( null === $screen || ! in_array( $page, $screen['pages'], true ) ) {
			return new \WP_Error( 'moksa_unknown_page', 'moksa_unknown_page', array( 'status' => 404 ) );
		}
		return rest_ensure_response( Screen::payload( $screen, $page ) );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function write( string $screen_id, \WP_REST_Request $request ) {
		$screen = Screen::get( $screen_id );
		$page   = (string) $request->get_param( 'page' );
		if ( null === $screen || ! in_array( $page, $screen['pages'], true ) ) {
			return new \WP_Error( 'moksa_unknown_page', 'moksa_unknown_page', array( 'status' => 404 ) );
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['changes'] ) || ! is_array( $body['changes'] ) ) {
			return new \WP_Error( 'moksa_bad_request', 'moksa_bad_request', array( 'status' => 400 ) );
		}
		$changes = $body['changes'];
		$base    = isset( $body['base'] ) && is_array( $body['base'] ) ? $body['base'] : array();
		$force   = isset( $body['force'] ) && is_array( $body['force'] ) ? array_filter( $body['force'], 'is_string' ) : array();
		if ( count( $changes ) > self::MAX_CHANGES || ! self::shallow( $changes, Screen::fields( $screen, $page ) ) || ! self::flat( $base ) ) {
			return new \WP_Error( 'moksa_bad_request', 'moksa_bad_request', array( 'status' => 400 ) );
		}

		$result = Screen::save( $screen, $page, $changes, $base, array_values( $force ), 'rest' );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Values are scalars, lists of scalars, or a secret's `{action, value}`; nothing deeper.
	 *
	 * @param array<mixed>                      $changes
	 * @param array<string,array<string,mixed>> $fields  The page's normalized fields.
	 */
	private static function shallow( array $changes, array $fields ): bool {
		foreach ( $changes as $key => $value ) {
			if ( ! is_string( $key ) ) {
				return false;
			}
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( 'rows' !== ( $fields[ $key ]['type'] ?? '' ) ) {
				if ( ! self::flat( $value ) ) {
					return false;
				}
				continue;
			}
			// A row list may go one level deeper: a list of flat rows.
			foreach ( $value as $item ) {
				if ( is_array( $item ) ? ! self::flat( $item ) : ( ! is_scalar( $item ) && null !== $item ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/** @param array<mixed> $values */
	private static function flat( array $values ): bool {
		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) && null !== $value ) {
				return false;
			}
		}
		return true;
	}
}
