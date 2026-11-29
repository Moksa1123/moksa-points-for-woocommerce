<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Birthdays read from a user-meta key the shop names (for example one written by a checkout field or
 * by a previous points plugin), without querying user meta by value.
 *
 * Searching every member's meta for "today's month-day" would be a slow meta query on every run. Instead
 * an index per month (`moksafopoi_bday_idx_MM`, not autoloaded: day => user ids) is built in the
 * background in pages of {@see PAGE} members and kept current when the meta changes. Each member's
 * indexed month-day is remembered in `_moksafopoi_bday_md`, so a changed birthday moves the member.
 * The index is rebuilt from scratch weekly and whenever the key or format setting changes, which also
 * repairs any entry lost to two profile saves landing at the same moment.
 */
final class BirthdayIndex {

	public const OPTION_KEY    = 'moksafopoi_birthday_meta_key';
	public const OPTION_FORMAT = 'moksafopoi_birthday_meta_format';
	private const IDX_PREFIX   = 'moksafopoi_bday_idx_';
	private const BUILD_PREFIX = 'moksafopoi_bday_build_';
	private const BUILT_AT     = 'moksafopoi_bday_built_at';
	private const USER_MD      = '_moksafopoi_bday_md';
	private const CRON_HOOK    = 'moksafopoi_bday_rebuild_page';
	private const PAGE         = 500;

	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'rebuild_page' ), 10, 1 );
		add_action( 'moksafopoi_daily', array( self::class, 'maybe_schedule_weekly' ), 5 );
		add_action( 'update_option_' . self::OPTION_KEY, array( self::class, 'schedule_rebuild' ) );
		add_action( 'update_option_' . self::OPTION_FORMAT, array( self::class, 'schedule_rebuild' ) );
		add_action( 'added_user_meta', array( self::class, 'on_meta_changed' ), 10, 4 );
		add_action( 'updated_user_meta', array( self::class, 'on_meta_changed' ), 10, 4 );
		add_action( 'deleted_user_meta', array( self::class, 'on_meta_deleted' ), 10, 3 );
	}

	/** The configured meta key, or '' when birthdays come from elsewhere. */
	public static function meta_key(): string {
		$key = trim( (string) get_option( self::OPTION_KEY, '' ) );
		return 1 === preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $key ) ? $key : '';
	}

	/**
	 * Month and day of a stored birthday, or null when it cannot be read.
	 *
	 * @param mixed $value
	 * @return array{m:int,d:int}|null
	 */
	public static function parse( $value, string $format ): ?array {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		if ( 'ymd' === $format && 1 === preg_match( '/^(\d{4})[-\/. ]?(\d{1,2})[-\/. ]?(\d{1,2})/', $value, $m ) ) {
			$y  = (int) $m[1];
			$mo = (int) $m[2];
			$d  = (int) $m[3];
		} elseif ( in_array( $format, array( 'mdy', 'dmy' ), true ) && 1 === preg_match( '/^(\d{1,2})[-\/. ](\d{1,2})[-\/. ](\d{4})/', $value, $m ) ) {
			$y  = (int) $m[3];
			$mo = 'mdy' === $format ? (int) $m[1] : (int) $m[2];
			$d  = 'mdy' === $format ? (int) $m[2] : (int) $m[1];
		} else {
			return null;
		}
		if ( $y < 1900 || ! checkdate( $mo, $d, $y ) ) {
			return null;
		}
		return array(
			'm' => $mo,
			'd' => $d,
		);
	}

	/**
	 * Members whose birthday is on the given local date (29 February birthdays fall on 28 February in
	 * other years).
	 *
	 * @return array<int,int>
	 */
	public static function members_on( int $month, int $day, int $year ): array {
		$idx = get_option( self::IDX_PREFIX . sprintf( '%02d', $month ), array() );
		$idx = is_array( $idx ) ? $idx : array();
		$ids = isset( $idx[ $day ] ) && is_array( $idx[ $day ] ) ? $idx[ $day ] : array();
		if ( 2 === $month && 28 === $day && ! checkdate( 2, 29, $year ) && isset( $idx[29] ) && is_array( $idx[29] ) ) {
			$ids = array_merge( $ids, $idx[29] );
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Every member with a birthday in the given month.
	 *
	 * @return array<int,int>
	 */
	public static function members_in_month( int $month ): array {
		$idx = get_option( self::IDX_PREFIX . sprintf( '%02d', $month ), array() );
		$out = array();
		foreach ( is_array( $idx ) ? $idx : array() as $ids ) {
			$out = array_merge( $out, is_array( $ids ) ? $ids : array() );
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $out ) ) ) );
	}

	/* ------------------------------------------------------------------ rebuild */

	public static function maybe_schedule_weekly(): void {
		if ( '' === self::meta_key() ) {
			return;
		}
		if ( time() - (int) get_option( self::BUILT_AT, 0 ) >= WEEK_IN_SECONDS ) {
			self::schedule_rebuild();
		}
	}

	public static function schedule_rebuild(): void {
		for ( $m = 1; $m <= 12; $m++ ) {
			delete_option( self::BUILD_PREFIX . sprintf( '%02d', $m ) );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( 1 ) ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK, array( 1 ) );
		}
	}

	/**
	 * Index one page of members into the build options; the last page swaps the build in.
	 *
	 * @param int $page 1-based.
	 */
	public static function rebuild_page( $page ): void {
		$page   = max( 1, (int) $page );
		$key    = self::meta_key();
		$format = self::format();
		if ( '' === $key ) {
			return;
		}

		$ids = get_users(
			array(
				'blog_id'     => 0,
				'fields'      => 'ID',
				'number'      => self::PAGE,
				'paged'       => $page,
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'count_total' => false,
			)
		);
		$ids = array_map( 'intval', (array) $ids );
		update_meta_cache( 'user', $ids );

		$build = array();
		foreach ( $ids as $user_id ) {
			$md = self::parse( get_user_meta( $user_id, $key, true ), $format );
			if ( null === $md ) {
				delete_user_meta( $user_id, self::USER_MD );
				continue;
			}
			$build[ $md['m'] ][ $md['d'] ][] = $user_id;
			update_user_meta( $user_id, self::USER_MD, sprintf( '%02d%02d', $md['m'], $md['d'] ) );
		}
		foreach ( $build as $month => $days ) {
			$name    = self::BUILD_PREFIX . sprintf( '%02d', $month );
			$current = get_option( $name, array() );
			$current = is_array( $current ) ? $current : array();
			foreach ( $days as $day => $users ) {
				$current[ $day ] = array_merge( isset( $current[ $day ] ) ? (array) $current[ $day ] : array(), $users );
			}
			update_option( $name, $current, false );
		}

		if ( count( $ids ) === self::PAGE ) {
			wp_schedule_single_event( time() + 2, self::CRON_HOOK, array( $page + 1 ) );
			return;
		}

		for ( $m = 1; $m <= 12; $m++ ) {
			$suffix = sprintf( '%02d', $m );
			$built  = get_option( self::BUILD_PREFIX . $suffix, array() );
			update_option( self::IDX_PREFIX . $suffix, is_array( $built ) ? $built : array(), false );
			delete_option( self::BUILD_PREFIX . $suffix );
		}
		update_option( self::BUILT_AT, time(), false );
	}

	/* ------------------------------------------------------------------ keep current */

	/**
	 * @param int    $meta_id
	 * @param int    $user_id
	 * @param string $meta_key
	 * @param mixed  $value
	 */
	public static function on_meta_changed( $meta_id, $user_id, $meta_key, $value ): void {
		$key = self::meta_key();
		if ( '' === $key || $key !== $meta_key ) {
			return;
		}
		self::move( (int) $user_id, self::parse( $value, self::format() ) );
	}

	/**
	 * @param array<int,int>|int $meta_ids
	 * @param int                $user_id
	 * @param string             $meta_key
	 */
	public static function on_meta_deleted( $meta_ids, $user_id, $meta_key ): void {
		$key = self::meta_key();
		if ( '' === $key || $key !== $meta_key ) {
			return;
		}
		self::move( (int) $user_id, null );
	}

	/**
	 * Take the member out of their old slot and put them in the new one.
	 *
	 * @param array{m:int,d:int}|null $md
	 */
	private static function move( int $user_id, ?array $md ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$old = (string) get_user_meta( $user_id, self::USER_MD, true );
		if ( 4 === strlen( $old ) ) {
			self::edit_slot( (int) substr( $old, 0, 2 ), (int) substr( $old, 2, 2 ), $user_id, false );
		}
		if ( null === $md ) {
			delete_user_meta( $user_id, self::USER_MD );
			return;
		}
		self::edit_slot( $md['m'], $md['d'], $user_id, true );
		update_user_meta( $user_id, self::USER_MD, sprintf( '%02d%02d', $md['m'], $md['d'] ) );
	}

	private static function edit_slot( int $month, int $day, int $user_id, bool $add ): void {
		$name = self::IDX_PREFIX . sprintf( '%02d', $month );
		$idx  = get_option( $name, array() );
		$idx  = is_array( $idx ) ? $idx : array();
		$ids  = isset( $idx[ $day ] ) ? array_map( 'intval', (array) $idx[ $day ] ) : array();
		$ids  = array_values( array_diff( $ids, array( $user_id ) ) );
		if ( $add ) {
			$ids[] = $user_id;
		}
		if ( array() === $ids ) {
			unset( $idx[ $day ] );
		} else {
			$idx[ $day ] = $ids;
		}
		update_option( $name, $idx, false );
	}

	private static function format(): string {
		$format = (string) get_option( self::OPTION_FORMAT, 'ymd' );
		return in_array( $format, array( 'ymd', 'mdy', 'dmy' ), true ) ? $format : 'ymd';
	}

	private function __construct() {}
}
