<?php
/**
 * One-time claim of a confirm token.
 *
 * The claim is a row in the options table written with INSERT IGNORE (core
 * WP_Upgrader::create_lock), so the database decides which request gets it, not the object
 * cache: however many requests bring the same token at the same time, exactly one claims it.
 *
 * The row is kept until the token itself can no longer be read (token TTL plus a margin), and a
 * single cron event removes it afterwards. While the row exists the token cannot be claimed again.
 *
 * @package Moksa\MCP
 */

declare( strict_types=1 );

namespace Moksa\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Claim / release.
 */
final class Once {

	public const HOOK = 'moksa_mcp_release_once';

	private const PREFIX = 'moksa_mcp_ap_';

	/**
	 * Extra time the row outlives the token, so it never expires while the token is still readable.
	 */
	private const MARGIN = 5 * MINUTE_IN_SECONDS;

	/**
	 * Claim a token. True for exactly one caller per token.
	 *
	 * @param string $token Token.
	 * @param int    $ttl   Lifetime of the token in seconds.
	 */
	public static function claim( string $token, int $ttl ): bool {
		$name = self::PREFIX . substr( hash( 'sha256', $token ), 0, 32 );
		$hold = max( 1, $ttl ) + self::MARGIN;
		self::load();
		if ( ! \WP_Upgrader::create_lock( $name, $hold ) ) {
			return false;
		}
		wp_schedule_single_event( time() + $hold + MINUTE_IN_SECONDS, self::HOOK, array( $name ) );
		return true;
	}

	/**
	 * Cron: remove one claim row. Only names this class makes are accepted.
	 *
	 * @param mixed $name Lock name.
	 */
	public static function release( $name ): void {
		if ( ! is_string( $name ) || 1 !== preg_match( '/^moksa_mcp_ap_[0-9a-f]{32}$/', $name ) ) {
			return;
		}
		self::load();
		\WP_Upgrader::release_lock( $name );
	}

	/**
	 * Load WP_Upgrader (it lives in wp-admin/includes).
	 */
	private static function load(): void {
		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}
}
