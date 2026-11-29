<?php

declare( strict_types=1 );

namespace Moksafopoi\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * The points side of the MCP call limits and the older call log.
 *
 * Counting, refusing and logging every tool call is done by the shared MCP layer (lib/moksa-mcp).
 * This class only reads the shop's hourly cap on applied changes, which the provider hands to the
 * shared layer, and the call log this plugin kept before it joined the shared endpoint, which the
 * Tools page still shows read-only.
 */
final class CallGuard {

	/** Option holding the older call log (newest first); no longer written. */
	public const LOG_OPTION = 'moksafopoi_mcp_audit';

	/** Default applied changes allowed per user per hour. */
	private const DEFAULT_LIMIT = 20;

	/**
	 * The configured hourly cap on applied changes (0 disables the limit entirely — an explicit,
	 * opt-out choice rather than a silent default).
	 */
	public static function limit(): int {
		$limit = get_option( 'moksafopoi_mcp_destructive_limit', self::DEFAULT_LIMIT );
		return max( 0, (int) $limit );
	}

	/**
	 * The older call log, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent(): array {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}
}
