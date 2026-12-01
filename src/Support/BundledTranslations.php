<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Translations shipped in the plugin's languages/ folder. A language pack from translate.wordpress.org
 * (wp-content/languages/plugins/) comes first; the shipped copy fills in the strings the pack has not
 * translated yet, and is used whole when there is no pack. PHP strings (.mo) and script strings (.json)
 * alike.
 */
final class BundledTranslations {

	public const DOMAIN = 'moksa-points-for-woocommerce';

	private static bool $loading = false;

	public static function init(): void {
		add_filter( 'lang_dir_for_domain', array( self::class, 'lang_dir' ), 10, 3 );
		add_filter( 'override_load_textdomain', array( self::class, 'load_with_fallback' ), 10, 4 );
		add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
		add_filter( 'load_script_translations', array( self::class, 'script_with_fallback' ), 10, 4 );
	}

	/**
	 * When WordPress loads the language pack, load it as usual and then the shipped copy. With several
	 * files in one domain the first one loaded answers first, so the pack's wording wins and the shipped
	 * copy covers what the pack has not translated yet.
	 *
	 * @param bool        $override Whether other code already took over.
	 * @param string      $domain   Text domain.
	 * @param string      $mofile   File about to be loaded.
	 * @param string|null $locale   Locale.
	 */
	public static function load_with_fallback( $override, $domain, $mofile, $locale = null ): bool {
		if ( $override || self::$loading || self::DOMAIN !== $domain || ! is_string( $mofile ) ) {
			return (bool) $override;
		}
		$locale  = is_string( $locale ) && '' !== $locale ? $locale : determine_locale();
		$bundled = self::bundled_file( $locale );
		if ( null === $bundled || str_starts_with( wp_normalize_path( $mofile ), wp_normalize_path( self::dir() ) ) ) {
			return false;
		}
		global $wp_textdomain_registry;
		self::$loading = true;
		$official      = load_textdomain( $domain, $mofile, $locale );
		// Every load records the folder of the file it loaded as the domain's language folder, and script
		// strings registered without a folder are looked for there first. Keep the folder the pack load
		// recorded and put it back after the shipped copy, so script strings come from the pack first too.
		$official_dir  = $official ? $wp_textdomain_registry->get( $domain, $locale ) : false;
		$own           = load_textdomain( $domain, $bundled, $locale );
		self::$loading = false;
		if ( is_string( $official_dir ) && '' !== $official_dir ) {
			$wp_textdomain_registry->set( $domain, $locale, $official_dir );
		}
		return $official || $own;
	}

	/**
	 * Script strings read from a language pack, with the shipped .json of the same name filling in the
	 * strings the pack does not have. The pack's wording wins.
	 *
	 * @param string|false $translations JSON WordPress read.
	 * @param string|false $file         File it was read from.
	 * @param string       $handle       Script handle.
	 * @param string       $domain       Text domain.
	 * @return string|false
	 */
	public static function script_with_fallback( $translations, $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $translations ) || ! is_string( $file ) ) {
			return $translations;
		}
		$bundled_file = self::dir() . basename( $file );
		if ( wp_normalize_path( $bundled_file ) === wp_normalize_path( $file ) || ! is_readable( $bundled_file ) ) {
			return $translations;
		}
		$official = json_decode( $translations, true );
		$bundled  = wp_json_file_decode( $bundled_file, array( 'associative' => true ) );
		if ( ! is_array( $official ) ) {
			// The pack's file is readable but empty or broken (for example a half-downloaded pack): use the
			// shipped copy so the strings do not fall back to English.
			$raw = is_array( $bundled ) ? wp_json_encode( $bundled, JSON_UNESCAPED_UNICODE ) : false;
			return is_string( $raw ) ? $raw : $translations;
		}
		$key    = isset( $official['locale_data'][ $domain ] ) ? $domain : 'messages';
		$theirs = $official['locale_data'][ $key ] ?? null;
		$ours   = is_array( $bundled ) ? ( $bundled['locale_data'][ $domain ] ?? $bundled['locale_data']['messages'] ?? null ) : null;
		if ( ! is_array( $theirs ) || ! is_array( $ours ) ) {
			return $translations;
		}
		$official['locale_data'][ $key ] = $theirs + $ours;
		$merged                          = wp_json_encode( $official, JSON_UNESCAPED_UNICODE );
		return is_string( $merged ) ? $merged : $translations;
	}

	/** Path of the shipped .mo for a locale, or null when none is shipped. */
	private static function bundled_file( string $locale ): ?string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $locale ) ) {
			return null;
		}
		$base = self::dir() . self::DOMAIN . '-' . $locale;
		return ( is_readable( $base . '.l10n.php' ) || is_readable( $base . '.mo' ) ) ? $base . '.mo' : null;
	}

	public static function dir(): string {
		return trailingslashit( MOKSAFOPOI_PLUGIN_DIR . 'languages' );
	}

	/**
	 * Point WordPress at languages/ only when it found no language pack ($path is false).
	 *
	 * @param string|false $path   Folder WordPress found for the domain.
	 * @param string       $domain Text domain.
	 * @param string       $locale Locale.
	 * @return string|false
	 */
	public static function lang_dir( $path, $domain, $locale ) {
		if ( self::DOMAIN !== $domain || false !== $path || ! is_string( $locale ) ) {
			return $path;
		}
		return null !== self::bundled_file( $locale ) ? self::dir() : $path;
	}

	/**
	 * Script strings: when the language pack's .json cannot be read, read the file of the same name in
	 * languages/.
	 *
	 * @param string|false $file   Path WordPress is about to read.
	 * @param string       $handle Script handle.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function script_file( $file, $handle, $domain ) {
		unset( $handle );
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || '' === $file || is_readable( $file ) ) {
			return $file;
		}
		$bundled = self::dir() . basename( $file );
		return is_readable( $bundled ) ? $bundled : $file;
	}
}
