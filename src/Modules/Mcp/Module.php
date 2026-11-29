<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Mcp;

use Moksafopoi\Mcp\Provider;
use Moksafopoi\Modules\AbstractModule;

defined( 'ABSPATH' ) || exit;

/**
 * MCP module — joins the shared Moksa MCP endpoint (lib/moksa-mcp, /moksa/v1/mcp) as the points
 * provider, with /moksafopoi/v1/mcp kept as an alias that lists points tools only.
 *
 * Nothing is served until the shop switches on `moksafopoi_mcp_server_enabled`. Read tools are
 * listed for accounts with manage_woocommerce. A change-making tool is listed only when the shop
 * ticked it, and then runs in two steps: the call returns a summary and a one-time token, and the
 * change is carried out only when the client sends that token to `moksa-apply`.
 */
final class Module extends AbstractModule {

	public function slug(): string {
		return 'mcp';
	}

	public function label(): string {
		return __( 'Points MCP server', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'integration';
	}

	public function tagline(): string {
		return __( 'Offers the points Abilities as tools to external AI clients over MCP (requires the separate server toggle)', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger', 'abilities' );
	}

	public function boot(): void {
		add_filter( 'moksa_mcp_providers', array( Provider::class, 'register' ) );
	}
}
