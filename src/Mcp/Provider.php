<?php

declare( strict_types=1 );

namespace Moksafopoi\Mcp;

use Moksafopoi\Modules\Abilities\Ability;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Moksa Points with the shared Moksa MCP endpoint (lib/moksa-mcp).
 *
 * The shared layer owns the transport, the permission re-checks, the two-step propose / apply, the
 * call limits and the audit log; this class only says which abilities are ours, which change-making
 * ones the shop owner ticked, and the hourly cap on applied changes. The alias endpoint
 * /moksafopoi/v1/mcp shows only points tools.
 *
 * The settings-change ability is never offered over MCP: an unattended client changing store
 * configuration has the widest reach, so it stays in the in-dashboard AI chat only.
 */
final class Provider {

	/** Option: change-making ability names the shop owner ticked for MCP (none by default). */
	public const TOOLS_OPTION = 'moksafopoi_mcp_destructive_tools';

	/** Abilities that are never offered over MCP, whatever is ticked. */
	private const NEVER = array( 'points/update-setting' );

	/** Tool-name prefix in the shared audit log. */
	public const TOOL_PREFIX = 'points-';

	/**
	 * Filter callback for moksa_mcp_providers.
	 *
	 * @param mixed $providers Providers so far.
	 * @return array<string,array<string,mixed>>
	 */
	public static function register( $providers ): array {
		$providers               = is_array( $providers ) ? $providers : array();
		$providers['moksafopoi'] = array(
			'label'                => 'Moksa Points',
			'version'              => MOKSAFOPOI_VERSION,
			'ability_prefix'       => 'points/',
			'enabled'              => Server::enabled(),
			'destructive_allow'    => self::allowed(),
			'capability'           => 'manage_woocommerce',
			'legacy_route'         => array( Server::NS, Server::ROUTE ),
			'destructive_limit'    => CallGuard::limit(),
			'destructive_handlers' => array( self::class, 'handlers' ),
			// Which abilities we register depends only on the running modules (and this version),
			// so tools/list can be answered from cache without loading the Abilities registry.
			'signature'            => implode( ',', \Moksafopoi\Plugin::instance()->modules()->booted_keys() ),
		);
		return $providers;
	}

	/**
	 * Ticked change-making ability names, minus the ones never offered.
	 *
	 * @return array<int,string>
	 */
	public static function allowed(): array {
		$picked = get_option( self::TOOLS_OPTION, array() );
		if ( ! is_array( $picked ) ) {
			return array();
		}
		return array_values( array_diff( array_map( 'strval', $picked ), self::NEVER ) );
	}

	/**
	 * The prepare / apply pairs for MCP: the same ones the in-dashboard AI chat uses, minus the ones
	 * never offered.
	 *
	 * @return array<string,array{prepare:callable,apply:callable}>
	 */
	public static function handlers(): array {
		$handlers = Ability::ai_destructive_handlers( array() );
		foreach ( self::NEVER as $name ) {
			unset( $handlers[ $name ] );
		}
		return $handlers;
	}

	/**
	 * Change-making points abilities that can be offered over MCP: they have a prepare / apply pair
	 * and name their own capability. Ability name => { label, capability }.
	 *
	 * @return array<string,array{label:string,capability:string}>
	 */
	public static function destructive_choices(): array {
		$out = array();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return $out;
		}
		$handlers = self::handlers();
		foreach ( wp_get_abilities( array( 'namespace' => 'points' ) ) as $ability ) {
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_name' ) ) {
				continue;
			}
			$name = (string) $ability->get_name();
			if ( 0 !== strpos( $name, 'points/' ) || ! isset( $handlers[ $name ] ) ) {
				continue;
			}
			$meta = (array) $ability->get_meta();
			$cap  = (string) ( $meta['mcp']['capability'] ?? '' );
			if ( empty( $meta['annotations']['destructive'] ) || '' === $cap ) {
				continue;
			}
			$out[ $name ] = array(
				'label'      => (string) $ability->get_label(),
				'capability' => $cap,
			);
		}
		ksort( $out );
		return $out;
	}

	/** The shared endpoint URL (the alias keeps working). */
	public static function endpoint_url(): string {
		return class_exists( '\Moksa\MCP\Server' ) ? \Moksa\MCP\Server::endpoint_url() : Server::endpoint_url();
	}

	/**
	 * Recent MCP calls on points tools, ready to display. Only a fingerprint of the arguments is
	 * kept by the shared log, never their content.
	 *
	 * @param int $limit Rows.
	 * @return array<int,array{time:string,user:string,tool:string,change:bool,result:string}>
	 */
	public static function recent_calls( int $limit ): array {
		if ( ! class_exists( '\Moksa\MCP\Audit' ) ) {
			return array();
		}
		$labels = array(
			'ok'           => __( 'Done', 'moksa-points-for-woocommerce' ),
			'proposed'     => __( 'Proposed (not carried out yet)', 'moksa-points-for-woocommerce' ),
			'applied'      => __( 'Carried out', 'moksa-points-for-woocommerce' ),
			'error'        => __( 'Failed', 'moksa-points-for-woocommerce' ),
			'exception'    => __( 'Failed', 'moksa-points-for-woocommerce' ),
			'denied'       => __( 'Refused: no permission', 'moksa-points-for-woocommerce' ),
			'rate_limited' => __( 'Refused: limit reached', 'moksa-points-for-woocommerce' ),
			'stale'        => __( 'Refused: token expired or already used', 'moksa-points-for-woocommerce' ),
			'not_allowed'  => __( 'Refused: tool not ticked', 'moksa-points-for-woocommerce' ),
		);
		$rows   = array();
		foreach ( \Moksa\MCP\Audit::recent( self::TOOL_PREFIX ) as $entry ) {
			$user    = get_userdata( (int) ( $entry['user'] ?? 0 ) );
			$outcome = (string) ( $entry['outcome'] ?? '' );
			$rows[]  = array(
				'time'   => get_date_from_gmt( (string) ( $entry['t'] ?? '' ), 'Y-m-d H:i' ),
				'user'   => $user ? (string) $user->user_login : '#' . (int) ( $entry['user'] ?? 0 ),
				'tool'   => (string) ( $entry['tool'] ?? '' ),
				'change' => ! empty( $entry['destr'] ),
				'result' => $labels[ $outcome ] ?? $outcome,
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}
		return $rows;
	}
}
