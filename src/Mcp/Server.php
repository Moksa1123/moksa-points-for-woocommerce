<?php

declare( strict_types=1 );

namespace Moksafopoi\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * The points MCP endpoint, served by the shared Moksa MCP layer (lib/moksa-mcp).
 *
 * The transport, permission checks, two-step propose / apply, call limits and audit log live in the
 * shared layer, which serves one endpoint for every Moksa plugin at /moksa/v1/mcp. This plugin joins
 * it through {@see Provider}; the route below stays as an alias (registered by the shared layer and
 * scoped to points tools only) so clients set up against it keep working.
 */
final class Server {

	/** Alias REST namespace and route. */
	const NS    = 'moksafopoi/v1';
	const ROUTE = '/mcp';

	public static function enabled(): bool {
		return 'yes' === get_option( 'moksafopoi_mcp_server_enabled', 'no' );
	}

	/** The alias endpoint URL. */
	public static function endpoint_url(): string {
		return rest_url( self::NS . self::ROUTE );
	}
}
