<?php
/**
 * Moksa Kit — bundled loader (single-instance version election).
 *
 * Infrastructure every Moksa plugin needs: the `mowp-` settings design system, the settings audit
 * ring buffer, the settings export/import porter. Keeping one master copy means a change reaches
 * every plugin on the next sync instead of being hand-carried into each one.
 * This library is that shared layer, bundled exactly the way {@see moksa-ai.php} is bundled: every
 * plugin ships a full copy (wp.org plugins must stand alone), and at runtime the highest-version
 * copy wins one election and serves every consumer in the request.
 *
 * IMPORTANT: this file defines NO class and NO constant (those would collide across the bundled
 * copies). It only appends to a global array and defines guarded functions. The pool entry shape and
 * the `\Moksa\Kit\*` public API are FROZEN — only add, never break — because a NEWER copy will be
 * asked to serve an OLDER consumer that was written against an earlier version.
 *
 * The kit deliberately contains no translatable strings: a bundled library cannot own a textdomain
 * (each plugin has its own, and a dynamic domain cannot be extracted into a .pot). Anything a human
 * reads stays in the consuming plugin — the kit returns codes and markup, never sentences.
 *
 * @package Moksa\Kit
 */

defined( 'ABSPATH' ) || exit;

// Bump this string when shipping a newer bundled kit. Highest version wins the election.
$GLOBALS['moksa_kit_pool'][] = array(
	'version' => '1.3.2',
	'dir'     => __DIR__,
);

if ( ! function_exists( 'moksa_kit_register_options' ) ) {
	/**
	 * Register option names a plugin reads on most requests, so every Moksa plugin's settings come
	 * from one database query instead of one query per setting that was never saved.
	 *
	 * Call it from the plugin's main file, right after including its bundled kit. It needs no kit class,
	 * so it works before the election settles. Names registered before `plugins_loaded` are loaded together
	 * at the start of `plugins_loaded`; a name registered later is loaded at once. The same list is
	 * available as {@see \Moksa\Kit\Options::register()}.
	 *
	 * @param string   $plugin Plugin code, e.g. `moksafocou`. Registering again adds to the list.
	 * @param string[] $names  Option names. Anything that is not a non-empty string is ignored.
	 */
	function moksa_kit_register_options( string $plugin, array $names ): void {
		$plugin = strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', $plugin ) );
		if ( '' === $plugin ) {
			return;
		}
		$clean = array();
		foreach ( $names as $name ) {
			if ( is_string( $name ) && '' !== $name && strlen( $name ) <= 191 ) {
				$clean[ $name ] = true;
			}
		}
		if ( ! $clean ) {
			return;
		}
		$list = isset( $GLOBALS['moksa_kit_options'][ $plugin ] ) && is_array( $GLOBALS['moksa_kit_options'][ $plugin ] ) ? $GLOBALS['moksa_kit_options'][ $plugin ] : array();

		$GLOBALS['moksa_kit_options'][ $plugin ] = $list + $clean;

		if ( ! empty( $GLOBALS['moksa_kit_options_primed'] ) && function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array_keys( $clean ) );
		}
	}

	/**
	 * Load every registered option with one query. Found values go into the options cache; names that
	 * are not in the database are recorded as missing, so later reads of them do not query again.
	 * Names already in the autoloaded set or already cached are skipped by WordPress itself.
	 */
	function moksa_kit_prime_options(): void {
		if ( ! empty( $GLOBALS['moksa_kit_options_primed'] ) ) {
			return;
		}
		$GLOBALS['moksa_kit_options_primed'] = true;

		$all = array();
		foreach ( (array) ( $GLOBALS['moksa_kit_options'] ?? array() ) as $list ) {
			$all += (array) $list;
		}
		if ( $all && function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array_map( 'strval', array_keys( $all ) ) );
		}
	}

	add_action( 'plugins_loaded', 'moksa_kit_prime_options', PHP_INT_MIN );
}

if ( ! function_exists( 'moksa_kit_dir' ) ) {
	/**
	 * The directory of the highest-version bundled copy.
	 *
	 * The election is remembered until the pool changes. A plugin that loads later appends to the pool,
	 * so the pool size and its last entry together tell whether the stored answer is still current.
	 */
	function moksa_kit_dir(): string {
		static $cached_key = null;
		static $cached_dir = '';

		$pool = isset( $GLOBALS['moksa_kit_pool'] ) && is_array( $GLOBALS['moksa_kit_pool'] ) ? $GLOBALS['moksa_kit_pool'] : array();
		$last = empty( $pool ) ? array() : (array) end( $pool );
		$key  = count( $pool ) . '|' . (string) ( $last['version'] ?? '' ) . '|' . (string) ( $last['dir'] ?? '' );
		if ( $key === $cached_key ) {
			return $cached_dir;
		}
		$cached_key = $key;
		$cached_dir = '';
		if ( empty( $pool ) ) {
			return '';
		}
		$best     = '';
		$best_ver = '';
		foreach ( $pool as $entry ) {
			$ver = (string) ( $entry['version'] ?? '0' );
			$dir = (string) ( $entry['dir'] ?? '' );
			if ( '' === $dir ) {
				continue;
			}
			if ( '' === $best || version_compare( $ver, $best_ver, '>' ) ) {
				$best     = $dir;
				$best_ver = $ver;
			}
		}
		$cached_dir = $best;
		return $best;
	}

	/**
	 * Autoload `\Moksa\Kit\*` from whichever bundled copy wins the election.
	 *
	 * An autoloader rather than an eager require: the kit has no boot moment, its classes are used at
	 * very different points in a request (admin_enqueue_scripts, a settings save, an import), and a
	 * consumer must never have to care whether some other plugin has loaded yet. The path comes from
	 * the class name and is checked before it is required, so a class that only some copies carry can
	 * never stop the request.
	 *
	 * @param string $class_name Fully-qualified class name being autoloaded.
	 */
	function moksa_kit_autoload( string $class_name ): void {
		if ( 0 !== strpos( $class_name, 'Moksa\\Kit\\' ) ) {
			return;
		}
		$dir = moksa_kit_dir();
		if ( '' === $dir ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class_name, strlen( 'Moksa\\Kit\\' ) ) );
		// Defensive: never let a crafted class name walk out of the kit directory.
		if ( '' === $relative || false !== strpos( $relative, '..' ) ) {
			return;
		}
		$file = $dir . '/src/' . $relative . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	spl_autoload_register( 'moksa_kit_autoload' );
}
