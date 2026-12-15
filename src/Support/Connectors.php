<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Connectors: the outside systems (ERP, POS, CRM) allowed to call the store-system API. Each one has a name,
 * an on/off switch, the scopes it may use and up to two API keys made by this plugin. No WordPress user is
 * involved: a key only opens this plugin's `points/v1` routes and never signs anyone in.
 *
 * A key looks like `mfpoi_<key_id>_<secret>`. Only an HMAC-SHA256 of the secret (with a salt this plugin
 * makes and keeps in its own option) and the last four characters are stored; the whole key is shown once,
 * when it is made. The prefix lets secret scanners recognise a leaked key.
 *
 * Every call with a key passes, in this order:
 *   1. a key that exists, matches and has not expired   401 moksafopoi_forbidden
 *   2. its connector switched on                        403 moksafopoi_connector_disabled
 *   3. the route's scopes ticked on the connector        403 moksafopoi_scope_denied
 * then the address allow-list and the per-connector rate limit (see the store-system API module).
 *
 * Changing keys: a new key either keeps the current ones working for another 24 hours (the outside system
 * switches over without a break) or ends them at once (a leaked key). At most two keys live at a time.
 * Requests only read the list; expired keys are dropped when the admin next saves the connector.
 *
 * Calls without a key follow the account rules of earlier versions while "legacy access" is on: on for
 * sites updated from a version without connectors, off for new installs.
 *
 * Storage is plain options (no table, autoload off): the list with the key hashes, a sequence number, the
 * salt and, per connector, the last-use time of its keys, the last 200 failed calls and the last successful
 * call per method, route and account (time, method, route template, status, error code, duration, last four
 * characters of the key; never bodies, members, addresses or keys).
 */
final class Connectors {

	public const OPTION     = 'moksafopoi_connectors';
	public const SEQ        = 'moksafopoi_connectors_seq';
	public const VERSION    = 'moksafopoi_connectors_version';
	public const LEGACY     = 'moksafopoi_api_legacy_access';
	public const SALT       = 'moksafopoi_api_key_salt';
	public const LOG_PREFIX = 'moksafopoi_connector_calls_';

	/** Per connector: the last successful call for each method, route and account. */
	public const LAST_PREFIX = 'moksafopoi_connector_last_';

	/** Old-format list of accounts refused the earlier way; removed on upgrade and uninstall. */
	public const RETIRED = 'moksafopoi_connectors_retired';

	/** Accounts to check after the upgrade: once tied to a connector or refused, now on the earlier rules. */
	public const REVIEW = 'moksafopoi_connectors_review';

	/** Log id of calls made the earlier way (an account, no key). */
	public const LEGACY_LOG = '_legacy';

	/** Calls kept per connector. */
	public const LOG_MAX = 200;

	/** Key prefix: tells this plugin's keys apart and lets scanners find leaked ones. */
	public const PREFIX = 'mfpoi';

	/** Keys alive at the same time, per connector. */
	public const MAX_KEYS = 2;

	/** How long the current keys keep working after a new one is made the normal way. */
	public const OVERLAP = DAY_IN_SECONDS;

	/** Failed key checks allowed from one address in a minute before it gets 429. */
	public const FAIL_MAX = 20;

	public const CAP_READ   = 'moksafopoi_api_read';
	public const CAP_WRITE  = 'moksafopoi_api_write';
	public const CAP_LOOKUP = 'moksafopoi_api_lookup';

	/** Schema of the stored data; raising it runs {@see upgrade()} once. */
	private const SCHEMA = '3';

	/**
	 * The scopes a connector may be given. Names are a published contract: new ones may be added, none renamed.
	 *
	 * @return array<int,string>
	 */
	public static function scopes(): array {
		return array( 'points:read', 'points:write', 'points:members:lookup' );
	}

	/** Connector id the current request was checked against ('' none yet, LEGACY_LOG for the earlier way). */
	private static string $current = '';

	/** User id of a call made the earlier way, kept for its log. */
	private static int $current_user = 0;

	/** Last four characters of the key the current request used. */
	private static string $current_hint = '';

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $cache = null;

	public static function register(): void {
		// After ApiRole (priority 5), which the earlier way still relies on.
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 6 );
	}

	// ---------------------------------------------------------------- storage

	/** @return array<string,array<string,mixed>> */
	public static function all(): array {
		if ( null === self::$cache ) {
			$raw         = get_option( self::OPTION, array() );
			self::$cache = array();
			foreach ( is_array( $raw ) ? $raw : array() as $id => $row ) {
				if ( is_string( $id ) && is_array( $row ) ) {
					self::$cache[ $id ] = self::normalize( $row + array( 'id' => $id ) );
				}
			}
		}
		return self::$cache;
	}

	/** @return array<string,mixed>|null */
	public static function get( string $id ): ?array {
		$all = self::all();
		return $all[ $id ] ?? null;
	}

	/**
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed>
	 */
	private static function normalize( array $row ): array {
		$keys = array();
		foreach ( (array) ( $row['keys'] ?? array() ) as $key ) {
			if ( ! is_array( $key ) || ! is_string( $key['key_id'] ?? null ) || ! is_string( $key['hash'] ?? null ) ) {
				continue;
			}
			$keys[] = array(
				'key_id'  => $key['key_id'],
				'hash'    => $key['hash'],
				'hint'    => (string) ( $key['hint'] ?? '' ),
				'created' => (int) ( $key['created'] ?? 0 ),
				'expires' => (int) ( $key['expires'] ?? 0 ),
			);
		}
		return array(
			'id'      => (string) ( $row['id'] ?? '' ),
			'name'    => (string) ( $row['name'] ?? '' ),
			'enabled' => ! empty( $row['enabled'] ),
			'scopes'  => array_values( array_intersect( self::scopes(), array_map( 'strval', (array) ( $row['scopes'] ?? array() ) ) ) ),
			'keys'    => array_slice( $keys, 0, self::MAX_KEYS ),
			'created' => (int) ( $row['created'] ?? 0 ),
			'updated' => (int) ( $row['updated'] ?? 0 ),
		);
	}

	/** @param array<string,array<string,mixed>> $all */
	private static function persist( array $all ): void {
		self::$cache = $all;
		update_option( self::OPTION, $all, false );
	}

	/** A new connector id: c + a sequence number that is never reused. */
	private static function next_id(): string {
		$seq = max( 0, (int) get_option( self::SEQ, 0 ) ) + 1;
		while ( null !== self::get( 'c' . $seq ) ) {
			++$seq;
		}
		update_option( self::SEQ, $seq, false );
		return 'c' . $seq;
	}

	/**
	 * Create or update a connector's name, switch and scopes. Keys are made with {@see issue_key()}.
	 *
	 * @param array<string,mixed> $input name, enabled, scopes; id to update.
	 * @return array<string,mixed>|\WP_Error The stored connector.
	 */
	public static function save( array $input ) {
		$id       = isset( $input['id'] ) ? (string) $input['id'] : '';
		$existing = '' !== $id ? self::get( $id ) : null;
		if ( '' !== $id && null === $existing ) {
			return new \WP_Error( 'moksafopoi_connector_missing', __( 'That connector no longer exists.', 'moksa-points-for-woocommerce' ) );
		}
		$name = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
		if ( '' === $name ) {
			return new \WP_Error( 'moksafopoi_connector_name', __( 'Give the connector a name.', 'moksa-points-for-woocommerce' ) );
		}
		$row = self::normalize(
			array(
				'id'      => '' !== $id ? $id : self::next_id(),
				'name'    => mb_substr( $name, 0, 60 ),
				'enabled' => ! empty( $input['enabled'] ),
				'scopes'  => self::with_read( (array) ( $input['scopes'] ?? array() ) ),
				'keys'    => null !== $existing ? self::live_keys( $existing ) : array(),
				'created' => null !== $existing ? $existing['created'] : time(),
				'updated' => time(),
			)
		);
		$all               = self::all();
		$all[ $row['id'] ] = $row;
		self::persist( $all );
		return $row;
	}

	/** Delete a connector, its keys and its call log. */
	public static function delete( string $id ): bool {
		if ( null === self::get( $id ) ) {
			return false;
		}
		$all = self::all();
		unset( $all[ $id ] );
		self::persist( $all );
		delete_option( self::LOG_PREFIX . $id );
		delete_option( self::LAST_PREFIX . $id );
		delete_option( self::used_option( $id ) );
		return true;
	}

	// ---------------------------------------------------------------- keys

	/**
	 * The keys of a connector that still work.
	 *
	 * @param array<string,mixed> $row Connector.
	 * @return array<int,array<string,mixed>>
	 */
	public static function live_keys( array $row ): array {
		$now = time();
		return array_values(
			array_filter(
				(array) $row['keys'],
				static fn( $key ): bool => 0 === (int) $key['expires'] || (int) $key['expires'] > $now
			)
		);
	}

	/**
	 * Make a new key for a connector.
	 *
	 * @param bool $keep_current True: the keys in use keep working for {@see OVERLAP} more seconds. False:
	 *                           they stop at once.
	 * @return array{connector:array<string,mixed>,key:string}|\WP_Error The whole key, to be shown once.
	 */
	public static function issue_key( string $id, bool $keep_current ) {
		$row = self::get( $id );
		if ( null === $row ) {
			return new \WP_Error( 'moksafopoi_connector_missing', __( 'That connector no longer exists.', 'moksa-points-for-woocommerce' ) );
		}
		$keys = self::live_keys( $row );
		if ( $keep_current ) {
			if ( count( $keys ) >= self::MAX_KEYS ) {
				return new \WP_Error( 'moksafopoi_connector_keys_full', __( 'This connector already has two keys. Revoke one before making another.', 'moksa-points-for-woocommerce' ) );
			}
			foreach ( $keys as $i => $key ) {
				if ( 0 === (int) $key['expires'] ) {
					$keys[ $i ]['expires'] = time() + self::OVERLAP;
				}
			}
		} else {
			$keys = array();
		}
		$key_id = bin2hex( random_bytes( 6 ) );
		$secret = bin2hex( random_bytes( 24 ) );
		$keys[] = array(
			'key_id'  => $key_id,
			'hash'    => self::hash( $secret ),
			'hint'    => substr( $secret, -4 ),
			'created' => time(),
			'expires' => 0,
		);
		$row['keys']    = $keys;
		$row['updated'] = time();
		$all            = self::all();
		$all[ $id ]     = self::normalize( $row );
		self::persist( $all );
		return array(
			'connector' => $all[ $id ],
			'key'       => self::PREFIX . '_' . $key_id . '_' . $secret,
		);
	}

	/** Revoke one key of a connector at once. */
	public static function revoke_key( string $id, string $key_id ): bool {
		$row = self::get( $id );
		if ( null === $row ) {
			return false;
		}
		$live = self::live_keys( $row );
		$keys = array_values( array_filter( $live, static fn( $key ): bool => $key['key_id'] !== $key_id ) );
		if ( count( $keys ) === count( $live ) ) {
			return false;
		}
		$row['keys']    = $keys;
		$row['updated'] = time();
		$all            = self::all();
		$all[ $id ]     = $row;
		self::persist( $all );
		return true;
	}

	/** HMAC of a secret with this site's own salt, made on first use. */
	private static function hash( string $secret ): string {
		$salt = (string) get_option( self::SALT, '' );
		if ( strlen( $salt ) < 32 ) {
			FreshOption::add( self::SALT, bin2hex( random_bytes( 32 ) ), false );
			$salt = (string) get_option( self::SALT, '' );
		}
		return hash_hmac( 'sha256', $secret, $salt );
	}

	/**
	 * Step 1 of the check: the key a request sent. Reads only: nothing about the connector or its keys is
	 * written here, so a key revoked in the admin while a call is running can never be written back.
	 *
	 * @return array<string,mixed>|\WP_Error The connector the key belongs to; the refusal carries data.reason
	 *                                       invalid_key or expired_key.
	 */
	public static function authenticate( string $token ) {
		self::forget();
		$found = null;
		$match = false;
		if ( 1 === preg_match( '/^' . self::PREFIX . '_([a-f0-9]{12})_([A-Za-z0-9]{40,128})$/D', $token, $m ) ) {
			$hash = self::hash( $m[2] );
			foreach ( self::all() as $row ) {
				foreach ( (array) $row['keys'] as $key ) {
					if ( $key['key_id'] === $m[1] ) {
						$found = array( $row, $key );
					}
				}
			}
			// The same work whether or not the key id exists, so timing does not tell which ids are real.
			$match = hash_equals( null !== $found ? (string) $found[1]['hash'] : str_repeat( '0', 64 ), $hash ) && null !== $found;
		}
		$expired = $match && 0 !== (int) $found[1]['expires'] && (int) $found[1]['expires'] <= time();
		if ( ! $match || $expired ) {
			return new \WP_Error(
				'moksafopoi_forbidden',
				$expired
					? __( 'This API key has expired: a newer key replaced it.', 'moksa-points-for-woocommerce' )
					: __( 'The API key does not exist or was revoked.', 'moksa-points-for-woocommerce' ),
				array(
					'status' => 401,
					'reason' => $expired ? 'expired_key' : 'invalid_key',
				)
			);
		}
		list( $row, $key )  = $found;
		self::$current      = (string) $row['id'];
		self::$current_hint = (string) $key['hint'];
		self::touch( (string) $row['id'], (string) $key['key_id'] );
		return $row;
	}

	/**
	 * Adding or deducting and finding members both need reading too, so ticking either one brings read along.
	 *
	 * @param array<int,mixed> $scopes Scopes as sent.
	 * @return array<int,string>
	 */
	private static function with_read( array $scopes ): array {
		$scopes = array_map( 'strval', $scopes );
		if ( array() !== array_intersect( array( 'points:write', 'points:members:lookup' ), $scopes ) && ! in_array( 'points:read', $scopes, true ) ) {
			$scopes[] = 'points:read';
		}
		return $scopes;
	}

	/** Option with the last-use times of one connector's keys, kept apart from the keys themselves. */
	private static function used_option( string $id ): string {
		return 'moksafopoi_connector_used_' . $id;
	}

	/** Note when a key was last used, at most once a minute. */
	private static function touch( string $id, string $key_id ): void {
		$used = get_option( self::used_option( $id ), array() );
		$used = is_array( $used ) ? $used : array();
		if ( time() - (int) ( $used[ $key_id ] ?? 0 ) < MINUTE_IN_SECONDS ) {
			return;
		}
		$used[ $key_id ] = time();
		update_option( self::used_option( $id ), $used, false );
	}

	/** When a key was last used, 0 for never. */
	public static function last_used( string $id, string $key_id ): int {
		$used = get_option( self::used_option( $id ), array() );
		return is_array( $used ) ? (int) ( $used[ $key_id ] ?? 0 ) : 0;
	}

	/** Transient that counts failed key checks from one address; it lapses a minute after the first failure. */
	private static function fail_key( string $ip ): string {
		return 'moksafopoi_api_af_' . substr( hash( 'sha256', $ip ), 0, 20 );
	}

	/** Most addresses counted at once; past it, new addresses are checked as usual but not counted. */
	public const FAIL_IPS = 1000;

	/** Transient counting the addresses with a failure count right now. */
	private const FAIL_IPS_KEY = 'moksafopoi_api_af_ips';

	/**
	 * Failures counted for an address: [count, until].
	 *
	 * @return array{0:int,1:int}
	 */
	private static function failures( string $ip ): array {
		$v = get_transient( self::fail_key( $ip ) );
		if ( ! is_array( $v ) || (int) ( $v[1] ?? 0 ) <= time() ) {
			return array( 0, 0 );
		}
		return array( (int) $v[0], (int) $v[1] );
	}

	/** Whether an address has failed too many key checks in the last minute. */
	public static function auth_blocked( string $ip ): bool {
		return self::failures( $ip )[0] >= self::FAIL_MAX;
	}

	/** Seconds until an address may try again. */
	public static function auth_wait( string $ip ): int {
		return max( 1, self::failures( $ip )[1] - time() );
	}

	/** Count a failed key check from an address; the count lapses a minute after its first failure. */
	public static function auth_failed( string $ip ): void {
		list( $count, $until ) = self::failures( $ip );
		if ( 0 === $count ) {
			$ips = get_transient( self::FAIL_IPS_KEY );
			$ips = is_array( $ips ) && (int) ( $ips[1] ?? 0 ) > time() ? $ips : array( 0, time() + MINUTE_IN_SECONDS );
			if ( (int) $ips[0] >= self::FAIL_IPS ) {
				return;
			}
			set_transient( self::FAIL_IPS_KEY, array( (int) $ips[0] + 1, (int) $ips[1] ), max( 1, (int) $ips[1] - time() ) );
			$until = time() + MINUTE_IN_SECONDS;
		}
		set_transient( self::fail_key( $ip ), array( $count + 1, $until ), max( 1, $until - time() ) );
	}

	// ---------------------------------------------------------------- upgrade

	/** The connector store is at its current schema. */
	public static function is_current(): bool {
		return self::SCHEMA === (string) get_option( self::VERSION, '' );
	}

	public static function maybe_upgrade(): void {
		if ( self::SCHEMA === (string) get_option( self::VERSION, '' ) ) {
			return;
		}
		self::upgrade();
		update_option( self::VERSION, self::SCHEMA, true );
	}

	/**
	 * Sites that used the store-system API before keep their current access rules: legacy access is on and
	 * no account, role or capability is touched. A fresh install has already stored "no" on activation, which
	 * add_option leaves alone.
	 *
	 * Rows in the old account-bound format (user_id, granted, source): the capabilities listed in granted
	 * are removed from the account, rows with source=migrated are deleted, the others keep their name and
	 * scopes with no key until one is made. Every account such a row named, and every account on the old
	 * refused list, goes on the review list shown with the earlier access rules, because it now follows
	 * those rules again. The list is only written back when a row is in the old format.
	 */
	public static function upgrade(): void {
		FreshOption::add( self::LEGACY, 'yes', true );

		$review = array();
		$raw    = get_option( self::OPTION, array() );
		if ( is_array( $raw ) && array() !== $raw ) {
			$keep = array();
			$old  = false;
			foreach ( $raw as $id => $row ) {
				if ( ! is_string( $id ) || ! is_array( $row ) ) {
					$old = true;
					continue;
				}
				if ( ! array_key_exists( 'user_id', $row ) && ! array_key_exists( 'granted', $row ) && ! array_key_exists( 'source', $row ) ) {
					$keep[ $id ] = $row;
					continue;
				}
				$old  = true;
				$uid  = (int) ( $row['user_id'] ?? 0 );
				$user = $uid > 0 ? get_userdata( $uid ) : false;
				if ( $user instanceof \WP_User ) {
					foreach ( (array) ( $row['granted'] ?? array() ) as $cap ) {
						$user->remove_cap( (string) $cap );
					}
					$review[] = $uid;
				}
				if ( 'migrated' === ( $row['source'] ?? '' ) ) {
					delete_option( self::LOG_PREFIX . $id );
					continue;
				}
				$keep[ $id ] = self::normalize( $row + array( 'id' => $id ) );
			}
			if ( $old ) {
				self::persist( $keep );
			}
		}
		foreach ( (array) get_option( self::RETIRED, array() ) as $uid ) {
			if ( (int) $uid > 0 && get_userdata( (int) $uid ) instanceof \WP_User ) {
				$review[] = (int) $uid;
			}
		}
		if ( array() !== $review ) {
			$review = array_values( array_unique( array_merge( self::review(), $review ) ) );
			update_option( self::REVIEW, $review, false );
		}
		delete_option( self::RETIRED );

		$ids   = get_option( self::OPTION, array() );
		$ids   = is_array( $ids ) ? array_map( 'strval', array_keys( $ids ) ) : array();
		$ids[] = self::LEGACY_LOG;
		foreach ( $ids as $id ) {
			self::compact_log( $id );
		}
	}

	/**
	 * Bring a call list written one line per call into the current layout: successful lines move to the
	 * last-success list (the newest per method, route and account wins), failed lines stay, newest LOG_MAX
	 * kept. Nothing is written when the list already holds LOG_MAX failures or fewer and nothing else.
	 */
	private static function compact_log( string $id ): void {
		$log = get_option( self::LOG_PREFIX . $id, array() );
		if ( ! is_array( $log ) || array() === $log ) {
			return;
		}
		$last  = get_option( self::LAST_PREFIX . $id, array() );
		$last  = is_array( $last ) ? $last : array();
		$fails = array();
		$moved = false;
		foreach ( $log as $line ) {
			if ( ! is_array( $line ) || count( $line ) < 6 ) {
				$moved = true;
				continue;
			}
			$line = array_values( $line );
			if ( (int) $line[3] >= 400 ) {
				$fails[] = $line;
				continue;
			}
			$moved = true;
			$slot  = (string) $line[1] . ' ' . (string) $line[2] . ' ' . (int) ( $line[7] ?? 0 );
			if ( ! is_array( $last[ $slot ] ?? null ) || (int) $line[0] >= (int) $last[ $slot ][0] ) {
				$last[ $slot ] = $line;
			}
		}
		if ( ! $moved && count( $fails ) <= self::LOG_MAX ) {
			return;
		}
		usort( $fails, static fn( $a, $b ): int => (int) $a[0] <=> (int) $b[0] );
		$fails = array_slice( $fails, -self::LOG_MAX );
		if ( array() === $fails ) {
			delete_option( self::LOG_PREFIX . $id );
		} else {
			update_option( self::LOG_PREFIX . $id, $fails, false );
		}
		if ( array() !== $last ) {
			uasort( $last, static fn( $a, $b ): int => (int) $b[0] <=> (int) $a[0] );
			update_option( self::LAST_PREFIX . $id, array_slice( $last, 0, self::LOG_MAX, true ), false );
		}
	}

	/**
	 * Accounts to check after the upgrade (see upgrade()).
	 *
	 * @return array<int,int>
	 */
	public static function review(): array {
		$ids = get_option( self::REVIEW, array() );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
	}

	public static function legacy_on(): bool {
		return 'yes' === get_option( self::LEGACY, 'yes' );
	}

	// ---------------------------------------------------------------- per-request check

	/**
	 * Steps 2 and 3 of the check, for the connector a key belongs to.
	 *
	 * @param array<string,mixed> $row    Connector.
	 * @param array<int,string>   $scopes Scopes the route needs.
	 * @return true|\WP_Error
	 */
	public static function check( array $row, array $scopes ) {
		if ( ! $row['enabled'] ) {
			return new \WP_Error(
				'moksafopoi_connector_disabled',
				__( 'This connector is switched off.', 'moksa-points-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}
		foreach ( $scopes as $scope ) {
			if ( ! in_array( $scope, (array) $row['scopes'], true ) ) {
				return new \WP_Error(
					'moksafopoi_scope_denied',
					__( 'This connector may not use this endpoint.', 'moksa-points-for-woocommerce' ),
					array(
						'status' => 403,
						'scope'  => $scope,
					)
				);
			}
		}
		return true;
	}

	/** Start recording a call made the earlier way (an account, no key). */
	public static function begin_legacy( int $user_id ): void {
		self::forget();
		self::$current      = self::LEGACY_LOG;
		self::$current_user = $user_id;
	}

	/** Key the rate limit counts under: the connector, or the user for calls made the earlier way. */
	public static function limit_key( int $user_id ): string {
		return ( '' !== self::$current && self::LEGACY_LOG !== self::$current ) ? self::$current : (string) $user_id;
	}

	/** Connector id the current request was checked against. */
	public static function current(): string {
		return self::$current;
	}

	/**
	 * The connector of the current request, null for calls made the earlier way.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function current_row(): ?array {
		return ( '' !== self::$current && self::LEGACY_LOG !== self::$current ) ? self::get( self::$current ) : null;
	}

	/** Forget the request being checked: it is not recorded (a refused call without a key, or a new dispatch). */
	public static function forget(): void {
		self::$current      = '';
		self::$current_user = 0;
		self::$current_hint = '';
	}

	// ---------------------------------------------------------------- call log

	/**
	 * Record a checked call. A failed call (status 400 or more) is added to the list of the last LOG_MAX
	 * failures. A successful call only updates the last success for its method, route and account when
	 * {@see success_due()} says so (about once a minute), so busy connectors do not rewrite an option on
	 * every call. Points added or deducted are in the ledger with the connector's name either way.
	 */
	public static function record( string $method, string $route, int $status, string $code, int $ms, string $reason = '' ): void {
		if ( '' === self::$current ) {
			return;
		}
		$line = array( time(), $method, $route, $status, $code, $ms, $reason, self::$current_user, self::$current_hint );
		if ( $status >= 400 ) {
			$name  = self::LOG_PREFIX . self::$current;
			$log   = get_option( $name, array() );
			$log   = is_array( $log ) ? $log : array();
			$log[] = $line;
			if ( count( $log ) > self::LOG_MAX ) {
				$log = array_slice( $log, -self::LOG_MAX );
			}
			update_option( $name, $log, false );
		} else {
			$name = self::LAST_PREFIX . self::$current;
			$last = get_option( $name, array() );
			$last = is_array( $last ) ? $last : array();
			$slot = $method . ' ' . $route . ' ' . self::$current_user;
			if ( self::success_due( $last[ $slot ] ?? null, $method, $route, $status ) ) {
				$last[ $slot ] = $line;
				if ( count( $last ) > self::LOG_MAX ) {
					uasort( $last, static fn( $a, $b ): int => (int) $b[0] <=> (int) $a[0] );
					$last = array_slice( $last, 0, self::LOG_MAX, true );
				}
				update_option( $name, $last, false );
			}
		}
		self::forget();
	}

	/**
	 * Whether a success should rewrite the stored last success of its request. It does when none is stored,
	 * when the stored one is a minute old or more, when its status differs, or when the same request failed
	 * at or after the stored success, so the log never shows a failure as the latest call once it works again.
	 *
	 * @param mixed  $stored Stored line of the last success, or null.
	 * @param string $method HTTP method.
	 * @param string $route  Route.
	 * @param int    $status HTTP status of this success.
	 */
	private static function success_due( $stored, string $method, string $route, int $status ): bool {
		$stored = is_array( $stored ) ? array_values( $stored ) : array();
		if ( count( $stored ) < 4 ) {
			return true;
		}
		$at = (int) $stored[0];
		if ( time() - $at >= MINUTE_IN_SECONDS || (int) $stored[3] !== $status ) {
			return true;
		}
		$failed = get_option( self::LOG_PREFIX . self::$current, array() );
		foreach ( array_reverse( is_array( $failed ) ? $failed : array() ) as $line ) {
			$line = is_array( $line ) ? array_values( $line ) : array();
			if ( count( $line ) < 3 ) {
				continue;
			}
			if ( (int) $line[0] < $at ) {
				break;
			}
			if ( $method === $line[1] && $route === $line[2] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Calls of one connector, newest first: failures and last successes together.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function calls( string $id ): array {
		$all = array_merge( self::failed_calls( $id ), self::last_successes( $id ) );
		usort( $all, static fn( $a, $b ): int => $b['time'] <=> $a['time'] );
		return $all;
	}

	/**
	 * Last success of each request of one connector, newest first. The time is when the line was last
	 * written: a success less than a minute after it does not rewrite it.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function last_successes( string $id ): array {
		return self::rows( get_option( self::LAST_PREFIX . $id, array() ) );
	}

	/**
	 * Failed calls of one connector, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function failed_calls( string $id ): array {
		return self::rows( get_option( self::LOG_PREFIX . $id, array() ) );
	}

	/**
	 * Stored call lines as rows, newest first.
	 *
	 * @param mixed $lines Stored lines.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( $lines ): array {
		$out = array();
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( ! is_array( $line ) || count( $line ) < 6 ) {
				continue;
			}
			$line  = array_values( $line );
			$out[] = array(
				'time'    => (int) $line[0],
				'method'  => (string) $line[1],
				'route'   => (string) $line[2],
				'status'  => (int) $line[3],
				'code'    => (string) $line[4],
				'ms'      => (int) $line[5],
				'reason'  => (string) ( $line[6] ?? '' ),
				'user_id' => (int) ( $line[7] ?? 0 ),
				'hint'    => (string) ( $line[8] ?? '' ),
			);
		}
		usort( $out, static fn( $a, $b ): int => $b['time'] <=> $a['time'] );
		return $out;
	}

	/** Route template of a REST route pattern: `(?P<id>\d+)` becomes `{id}`, so no ids are logged. */
	public static function template( string $pattern ): string {
		$out = preg_replace( '#\(\?P<([A-Za-z0-9_]+)>[^)]*\)#', '{$1}', $pattern );
		return mb_substr( is_string( $out ) ? $out : '', 0, 120 );
	}

	// ---------------------------------------------------------------- uninstall

	/** Remove every connector option and this plugin's API capabilities from every user. */
	public static function uninstall(): void {
		$all = get_option( self::OPTION, array() );
		foreach ( is_array( $all ) ? array_keys( $all ) : array() as $id ) {
			delete_option( self::LOG_PREFIX . $id );
			delete_option( self::LAST_PREFIX . $id );
			delete_option( self::used_option( (string) $id ) );
		}
		delete_option( self::LOG_PREFIX . self::LEGACY_LOG );
		delete_option( self::LAST_PREFIX . self::LEGACY_LOG );
		foreach ( array( self::OPTION, self::SEQ, self::VERSION, self::LEGACY, self::SALT, self::RETIRED, self::REVIEW ) as $name ) {
			delete_option( $name );
		}
		self::$cache = null;
		$caps        = array( self::CAP_READ, self::CAP_WRITE, self::CAP_LOOKUP );
		$users       = get_users(
			array(
				'capability__in' => $caps,
				'fields'         => 'all',
			)
		);
		foreach ( $users as $user ) {
			if ( $user instanceof \WP_User ) {
				foreach ( $caps as $cap ) {
					$user->remove_cap( $cap );
				}
			}
		}
	}

	private function __construct() {}
}
