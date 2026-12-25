<?php
/**
 * Moksa MCP — bundled loader (single-instance version election).
 *
 * One MCP endpoint for the whole site (/wp-json/moksa/v1/mcp) that lists the tools of every
 * Moksa plugin that is installed. Every Moksa plugin bundles a copy of this library and requires
 * THIS file early. Each copy registers its (version, dir) into a shared global pool; the
 * highest-version copy wins and boots the one server — the same pattern as moksa-ai.
 *
 * IMPORTANT: this file defines NO class and NO constant (those would collide across the
 * bundled copies). It only appends to global arrays and defines guarded functions.
 * The pool entry shape, moksa_mcp_boot behaviour and Server::init() signature are FROZEN —
 * only add, never break — or a newer copy electing against an older one will mismatch.
 * Also FROZEN: the moksa_mcp_api_routes array (route strings without the REST prefix) and what
 * moksa_mcp_is_api_request() does with it. The first copy loaded defines that function (it is
 * not elected), so every copy adds its routes to the array and the function reads all of them.
 *
 * @package Moksa\MCP
 */

defined( 'ABSPATH' ) || exit;

// Bump this string when shipping a newer bundled copy. Highest version wins the election.
$GLOBALS['moksa_mcp_pool'][] = array(
	'version' => '1.1.4',
	'dir'     => __DIR__,
);

// MCP endpoints, without the REST prefix. Every copy adds the ones it knows; the check reads them all.
$GLOBALS['moksa_mcp_api_routes'] = array_merge(
	isset( $GLOBALS['moksa_mcp_api_routes'] ) && is_array( $GLOBALS['moksa_mcp_api_routes'] ) ? $GLOBALS['moksa_mcp_api_routes'] : array(),
	array( 'moksa/v1/mcp', 'moksafocou/v1/mcp', 'moksafopoi/v1/mcp', 'moksa-for-woocommerce/v1/mcp' )
);

if ( ! function_exists( 'moksa_mcp_is_api_request' ) ) {
	/**
	 * Let core check application passwords when the request is for a Moksa MCP endpoint.
	 *
	 * Core only checks them when REST_REQUEST is defined, which happens at parse_request. A theme
	 * or plugin that asks for the current user before that fixes the user as logged out for the
	 * whole request. This looks at the URL instead: the path under the REST prefix, or the
	 * rest_route query argument. rest_url() is not used because rewrite may not be set up yet.
	 * Any other URL keeps the value it came with.
	 *
	 * @param mixed $is Value from core or earlier filters.
	 * @return mixed
	 */
	function moksa_mcp_is_api_request( $is ) {
		if ( $is ) {
			return $is;
		}
		$routes = isset( $GLOBALS['moksa_mcp_api_routes'] ) && is_array( $GLOBALS['moksa_mcp_api_routes'] ) ? $GLOBALS['moksa_mcp_api_routes'] : array();
		$routes = array_map( 'strtolower', array_map( 'strval', $routes ) );

		// With ?rest_route= the query argument alone decides.
		$route = filter_input( INPUT_GET, 'rest_route', FILTER_UNSAFE_RAW );
		if ( is_string( $route ) ) {
			return in_array( strtolower( trim( $route, '/' ) ), $routes, true ) ? true : $is;
		}

		// /wp-json/moksa/v1/mcp, under the site's own path on a subdirectory install
		// (/shop/wp-json/moksa/v1/mcp). A trailing slash is ignored; anything else must match whole.
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = strtolower( trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' ) );
		$home = strtolower( trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) );
		$base = ( '' === $home ? '' : $home . '/' ) . strtolower( trim( rest_get_url_prefix(), '/' ) ) . '/';
		foreach ( $routes as $r ) {
			if ( $path === $base . $r ) {
				return true;
			}
		}
		return $is;
	}
	add_filter( 'application_password_is_api_request', 'moksa_mcp_is_api_request' );
}

if ( ! function_exists( 'moksa_mcp_boot' ) ) {
	/**
	 * Elect the highest-version bundled copy and boot its single server.
	 * Defined once (first-loaded copy wins the definition); every copy still registered above.
	 */
	function moksa_mcp_boot(): void {
		$pool = isset( $GLOBALS['moksa_mcp_pool'] ) && is_array( $GLOBALS['moksa_mcp_pool'] ) ? $GLOBALS['moksa_mcp_pool'] : array();
		if ( empty( $pool ) ) {
			return;
		}
		usort(
			$pool,
			static function ( array $a, array $b ): int {
				return version_compare( (string) ( $a['version'] ?? '0' ), (string) ( $b['version'] ?? '0' ) );
			}
		);
		$latest = end( $pool );
		$dir    = (string) ( $latest['dir'] ?? '' );
		if ( '' === $dir || ! is_readable( $dir . '/src/Server.php' ) ) {
			return;
		}
		// Server::init() registers the autoloader for the rest of the classes.
		require_once $dir . '/src/Server.php';
		if ( class_exists( '\Moksa\MCP\Server' ) ) {
			\Moksa\MCP\Server::init( $dir, (string) ( $latest['version'] ?? '' ) );
		}
	}
	// Late on plugins_loaded so every bundled copy has registered first.
	add_action( 'plugins_loaded', 'moksa_mcp_boot', 50 );
}
