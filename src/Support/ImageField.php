<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Tier and badge pictures: an attachment id from the media library, accepted only when it is a raster
 * image. Uploading itself is left to the media library (core checks the file type there); this class
 * only decides whether a chosen attachment may be used and prints it.
 */
final class ImageField {

	/** The only picture types accepted (no SVG: it can carry script). */
	public const MIMES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/**
	 * The attachment id when it is a usable picture, otherwise 0.
	 *
	 * @param mixed $raw Submitted or stored value.
	 */
	public static function sanitize( $raw ): int {
		$id = is_numeric( $raw ) ? (int) $raw : 0;
		return self::usable( $id ) ? $id : 0;
	}

	/** Is this attachment an image of an accepted type? */
	public static function usable( int $id ): bool {
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return false;
		}
		if ( ! wp_attachment_is_image( $id ) ) {
			return false;
		}
		// Files of downloadable products must never be shown on the storefront.
		if ( str_starts_with( ltrim( (string) get_post_meta( $id, '_wp_attached_file', true ), '/' ), 'woocommerce_uploads/' ) ) {
			return false;
		}
		return in_array( (string) get_post_mime_type( $id ), self::MIMES, true );
	}

	/**
	 * The id to store from a settings form: the current user must be allowed to upload files, and
	 * a value that was already stored is kept even when submitted by someone who could not pick it.
	 *
	 * @param mixed $raw      Submitted value.
	 * @param int   $previous Value stored before this save.
	 */
	public static function from_form( $raw, int $previous = 0 ): int {
		$id = is_numeric( $raw ) ? (int) $raw : 0;
		if ( $id === $previous ) {
			return self::sanitize( $id );
		}
		if ( ! current_user_can( 'upload_files' ) ) {
			return self::sanitize( $previous );
		}
		return self::sanitize( $id );
	}

	/**
	 * The picture tag, or '' when there is none. Core escapes the file name and the alt text.
	 *
	 * @param int    $id    Attachment id.
	 * @param string $alt   Alt text.
	 * @param string $class CSS class.
	 */
	public static function html( int $id, string $alt, string $class ): string {
		if ( ! self::usable( $id ) ) {
			return '';
		}
		return (string) wp_get_attachment_image(
			$id,
			'thumbnail',
			false,
			array(
				'alt'     => wp_strip_all_tags( $alt ),
				'class'   => $class,
				'loading' => 'lazy',
			)
		);
	}

	/**
	 * The usable picture in this site's media library that a URL points to, or 0. Nothing is fetched.
	 *
	 * Besides an exact match, finds a picture whose URL changed after it was edited or resized in
	 * WordPress (file names gain "-e<digits>", "-scaled" or "-<w>x<h>"): the attachment is looked up by
	 * its slug, which keeps the original name, and must sit in the same uploads folder.
	 */
	public static function from_local_url( string $url ): int {
		$url = esc_url_raw( trim( $url ) );
		if ( '' === $url ) {
			return 0;
		}
		$id = self::sanitize( attachment_url_to_postid( $url ) );
		if ( $id > 0 ) {
			return $id;
		}
		$uploads = wp_get_upload_dir();
		$base    = wp_parse_url( (string) $uploads['baseurl'] );
		$parts   = wp_parse_url( $url );
		if ( ! is_array( $base ) || ! is_array( $parts ) || empty( $parts['path'] ) || empty( $base['path'] ) ) {
			return 0;
		}
		if ( isset( $parts['host'], $base['host'] ) && strtolower( (string) $parts['host'] ) !== strtolower( (string) $base['host'] ) ) {
			return 0;
		}
		$prefix = trailingslashit( (string) $base['path'] );
		$path   = (string) $parts['path'];
		if ( ! str_starts_with( $path, $prefix ) ) {
			return 0;
		}
		$relative = substr( $path, strlen( $prefix ) );
		$dir      = dirname( $relative );
		$name     = pathinfo( $relative, PATHINFO_FILENAME );
		for ( $i = 0; $i < 3; $i++ ) {
			$name = (string) preg_replace( '/(?:-e\d{10,}|-scaled|-\d+x\d+)$/', '', $name );
		}
		$slug = sanitize_title( $name );
		if ( '' === $slug ) {
			return 0;
		}
		$candidates = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'name'             => $slug,
				'posts_per_page'   => 5,
				'fields'           => 'ids',
			)
		);
		foreach ( (array) $candidates as $candidate ) {
			$candidate = (int) $candidate;
			$file      = (string) get_post_meta( $candidate, '_wp_attached_file', true );
			if ( '' !== $file && dirname( $file ) === $dir && self::usable( $candidate ) ) {
				return $candidate;
			}
		}
		return 0;
	}

	/**
	 * A hex colour or ''.
	 *
	 * @param mixed $raw
	 */
	public static function color( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$hex = sanitize_hex_color( trim( $raw ) );
		return is_string( $hex ) ? $hex : '';
	}

	private function __construct() {}
}
