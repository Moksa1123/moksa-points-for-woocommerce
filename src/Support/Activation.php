<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * First-run defaults. Every module is opt-in (off); on the very first activation only the core
 * is switched on ({@see \Moksafopoi\Modules\AdminMenu\Recommended::CORE}) so a fresh install
 * shows a short settings page. Value-moving modules that take over checkout (wallet) or absorb
 * another plugin's state stay OFF until the operator runs the takeover sequence.
 *
 * Uses add_option (never overwrites a prior choice) gated by a one-time sentinel.
 */
final class Activation {

	private const SENTINEL = 'moksafopoi_defaults_seeded';

	/**
	 * Only the core: giving points on purchases, using them at checkout, taking them back on refunds,
	 * the My Account page, the menu and staff adjustments. Everything else is switched on by the owner.
	 *
	 * @var array<int,string>
	 */
	private const DEFAULTS = \Moksafopoi\Modules\AdminMenu\Recommended::CORE;

	public static function on_activate(): void {
		if ( 'yes' === get_option( self::SENTINEL ) ) {
			return;
		}

		/**
		 * Filter the modules enabled on first activation.
		 *
		 * @param array<int,string> $defaults Module keys.
		 */
		$defaults = (array) apply_filters( 'moksafopoi_default_modules', self::DEFAULTS );
		foreach ( $defaults as $key ) {
			if ( is_string( $key ) && '' !== $key ) {
				FreshOption::add( 'moksafopoi_' . $key . '_enabled', 'yes', true );
			}
		}

		// Seed the achievement-badge ladder (銅 / 銀 / 金). add_option never overwrites an
		// operator's edited ladder on a re-activation (FreshOption: not even with a stale cache).
		FreshOption::add( \Moksafopoi\Modules\Badges\Module::OPTION, \Moksafopoi\Modules\Badges\Module::default_ladder_json(), true );

		// Public leaderboard masks member names by default (privacy-first).
		FreshOption::add( 'moksafopoi_leaderboard_mask_names', 'yes', true );

		// A new site calls the store-system API only through connectors; sites upgraded from earlier
		// versions keep their access rules ({@see Connectors::upgrade()}).
		FreshOption::add( Connectors::LEGACY, 'no', true );

		update_option( self::SENTINEL, 'yes', false );
	}
}
