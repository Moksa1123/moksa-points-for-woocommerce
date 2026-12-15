<?php
/**
 * Moksa Kit — one database read for the settings of every Moksa plugin on the site.
 *
 * A setting that was never saved is not in the autoloaded set, so WordPress asks the database for it
 * by name on every request just to learn that it is missing. Each plugin registers the names it reads
 * on most requests; the kit loads all of them with one query at the start of `plugins_loaded` through
 * wp_prime_option_caches(), which stores found values in the options cache and records missing names
 * as not existing. Names already in the autoloaded set or already cached are skipped by WordPress.
 *
 * Plugins that read settings early should register from their main file with the loader function
 * moksa_kit_register_options(), which needs no class. This class is the same list for code that
 * runs after the kit has loaded.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit;

defined( 'ABSPATH' ) || exit;

final class Options {

	/**
	 * Register option names a plugin reads on most requests.
	 *
	 * @param string   $plugin Plugin code, e.g. `moksafocou`. Registering again adds to the list.
	 * @param string[] $names  Option names. Anything that is not a non-empty string is ignored.
	 */
	public static function register( string $plugin, array $names ): void {
		if ( function_exists( 'moksa_kit_register_options' ) ) {
			moksa_kit_register_options( $plugin, $names );
		}
	}

	/**
	 * Every registered name, across plugins.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		$all = array();
		foreach ( (array) ( $GLOBALS['moksa_kit_options'] ?? array() ) as $list ) {
			$all += (array) $list;
		}
		return array_map( 'strval', array_keys( $all ) );
	}

	/** Whether the shared load has already run in this request. */
	public static function primed(): bool {
		return ! empty( $GLOBALS['moksa_kit_options_primed'] );
	}
}
