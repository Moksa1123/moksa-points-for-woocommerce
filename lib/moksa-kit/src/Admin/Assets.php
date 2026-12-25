<?php
/**
 * Moksa Kit — screen assets and first-paint preload.
 *
 * Only on a registered screen's own admin page: tokens + screen CSS, the screen JS, the plugin's
 * messages, and the page's GET response preloaded into wp.apiFetch so the browser starts without a
 * round trip. The response is built directly ({@see Rest::preload()}), so drawing a settings page does
 * not start the REST server. Dependencies are WordPress core handles only.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit\Admin;

use Moksa\Kit\Tokens;

defined( 'ABSPATH' ) || exit;

final class Assets {

	public const HANDLE = 'moksa-kit-admin-screen';

	/** @var bool */
	private static $printed_base = false;

	/** Hooked to admin_enqueue_scripts. */
	public static function enqueue(): void {
		foreach ( Screen::all() as $screen ) {
			if ( null === $screen['current'] ) {
				continue;
			}
			$page = (string) call_user_func( $screen['current'] );
			if ( '' === $page || ! in_array( $page, $screen['pages'], true ) || ! current_user_can( $screen['capability'] ) ) {
				continue;
			}
			self::enqueue_base();
			self::enqueue_screen( $screen, $page );
			if ( ! empty( $screen['trim_commands'] ) ) {
				\Moksa\Kit\OpsUi::trim_command_palette();
			}
		}
	}

	private static function enqueue_base(): void {
		if ( self::$printed_base ) {
			return;
		}
		self::$printed_base = true;

		$root    = dirname( __DIR__, 2 );
		$version = self::version( $root );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin-screen.css', $root . '/moksa-kit.php' ), array(), $version );
		wp_style_add_data( self::HANDLE, 'path', $root . '/assets/admin-screen.css' );
		wp_add_inline_style( self::HANDLE, Tokens::css() );
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/admin-screen.js', $root . '/moksa-kit.php' ),
			array( 'wp-api-fetch', 'wp-dom-ready', 'wp-a11y' ),
			$version,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * @param array<string,mixed> $screen Normalized config.
	 */
	private static function enqueue_screen( array $screen, string $page ): void {
		$path = '/' . $screen['rest_ns'] . '/settings/' . $page;

		$config = array(
			'id'       => $screen['id'],
			'path'     => $path,
			'page'     => $page,
			'messages' => $screen['messages'],
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.moksaKitScreens=window.moksaKitScreens||{};window.moksaKitScreens[' . wp_json_encode( $screen['id'], JSON_HEX_TAG ) . ']=' . wp_json_encode( $config, JSON_HEX_TAG ) . ';',
			'before'
		);

		$data = Rest::preload( $screen['id'], $page );
		if ( null === $data ) {
			return;
		}
		$preload = array(
			$path => array(
				'body'    => $data,
				'headers' => array( 'Allow' => 'GET, POST' ),
			),
		);
		wp_add_inline_script(
			'wp-api-fetch',
			'wp.apiFetch.use(wp.apiFetch.createPreloadingMiddleware(' . wp_json_encode( $preload, JSON_HEX_TAG ) . '));',
			'after'
		);
	}

	/** Version string of the copy that serves this request (cache-busts the asset URLs). */
	private static function version( string $root ): string {
		$pool = isset( $GLOBALS['moksa_kit_pool'] ) && is_array( $GLOBALS['moksa_kit_pool'] ) ? $GLOBALS['moksa_kit_pool'] : array();
		foreach ( $pool as $entry ) {
			if ( isset( $entry['dir'], $entry['version'] ) && wp_normalize_path( (string) $entry['dir'] ) === wp_normalize_path( $root ) ) {
				return (string) $entry['version'];
			}
		}
		return '1';
	}
}
