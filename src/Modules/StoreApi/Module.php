<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\StoreApi;

use Moksafopoi\Api;
use Moksafopoi\Modules\AbstractModule;
use Moksafopoi\Support\Tiers;

defined( 'ABSPATH' ) || exit;

/**
 * 店務系統 API — what an ERP / POS needs to keep points in step with the shop, server to server.
 *
 *   wc/v3/customers/{id}          + `moksa_points` field (balance, credit, lifetime, tier). Riding on the
 *                                  WooCommerce customer route means it works with BOTH WooCommerce
 *                                  consumer keys and WordPress Application Passwords, under
 *                                  WooCommerce's own customer-read permission.
 *   GET  points/v1/users/{id}     balance (same shape as the field above)
 *   GET  points/v1/users/{id}/history   page, per_page (≤100), include_legacy (entries from a previous
 *                                       points plugin, after this plugin's own)
 *   GET  points/v1/members              email | line_user_id (phone only through the
 *                                       moksafopoi_resolve_member filter) → { user_id } or 404 (60/min)
 *   GET  points/v1/ledger               since_id, limit (≤500), order_id → every member's entries after an
 *                                       id, oldest first, for a store system keeping its own copy
 *   GET  points/v1/schema               response versions and keys
 *   GET  points/v1/health               200 only when this key, its connector and scope work right now
 *   POST points/v1/users/{id}/adjust
 *        { points, reference, action?, order_id?, note? }   (reference may also come as the
 *        Idempotency-Key header; action=refund gives points back without raising the tier total)
 *        503 also while points are being imported; 429 when over 120 writes a minute
 *   Access: an API key made on Settings › Connectors, sent as `Authorization: Bearer mfpoi_…` (or
 *   `X-Moksa-Key`), over HTTPS; its connector switched on and the route's scopes ticked (401 forbidden with
 *   data.reason, 403 connector_disabled / scope_denied; see Support\Connectors). Calls without a key keep
 *   the earlier account rules while legacy access is on: the shop-manager rights below, or
 *   moksafopoi_api_read (and _write to change points). An optional address allow-list applies; every
 *   answer is sent with Cache-Control: no-store; 429 and 503 carry Retry-After.
 *        200 applied:true             written
 *        200 applied:false duplicate  this reference was already booked; the body repeats what the
 *                                     first call booked. A retry must treat this as success.
 *        409 insufficient_points      a deduction larger than the balance; nothing written, do NOT retry
 *        409 reference_conflict       this reference was booked with a different number of points;
 *                                     nothing written, do NOT retry (fix the reference)
 *        503 busy                     the member's lock was held; safe to retry
 *        500 write_failed             nothing written; safe to retry
 *   A reference is 1-60 characters of plain text, used exactly as sent: one that sanitising would
 *   change (tags, line breaks, repeated spaces) is refused, so two references never collapse into one.
 *   References are case-sensitive: "INV-1" and "inv-1" are two different references.
 *
 * The keys in these responses are a contract: new keys may be added, existing ones are never renamed
 * or removed. Off by default. Reads need `moksafopoi_store_api_capability`, writes also need
 * `moksafopoi_store_api_write_capability` (both default `manage_woocommerce`).
 */
final class Module extends AbstractModule {

	public const NS = 'points/v1';

	/** Reference prefix inside the ledger, so an ERP reference can never collide with an admin bucket. */
	private const REF_PREFIX = 'ext:';

	/**
	 * Requests already counted towards the rate limits. WordPress runs the permission callbacks of a route
	 * again after dispatch to build the Allow header; those later checks read the limits but take nothing from them.
	 *
	 * @var \WeakMap<\WP_REST_Request,bool>|null
	 */
	private static ?\WeakMap $counted = null;

	/** Longest reference a caller may send (prefix + reference must fit Api::REF_MAX). */
	public const REF_MAX = 60;

	private const ACTIONS = array( 'earn', 'redeem', 'refund', 'admin' );

	public function slug(): string {
		return 'storeapi';
	}

	public function label(): string {
		return __( 'Store system API (ERP / POS)', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'admin';
	}

	public function tagline(): string {
		return __( 'Server-to-server endpoints for an ERP or POS: read any member\'s balance (also inside the WooCommerce customer API) and add or deduct points with a reference that is never booked twice. Each outside system gets its own API key under Settings › Connectors.', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( self::class, 'after_dispatch' ), 10, 3 );
		// Each dispatch starts without a connector, so an earlier internal request is never recorded twice.
		add_filter( 'rest_pre_dispatch', array( self::class, 'before_dispatch' ), 1 );
		add_filter( 'woocommerce_rest_prepare_customer', array( self::class, 'add_customer_field' ), 10, 2 );
	}

	/** Capability the routes require. */
	public static function capability(): string {
		/**
		 * Capability for the store-system (ERP / POS) points API.
		 *
		 * @param string $cap Default `manage_woocommerce`.
		 */
		return (string) apply_filters( 'moksafopoi_store_api_capability', 'manage_woocommerce' );
	}

	/** Capability the write route also requires (separate, so loosening reads never opens writes). */
	public static function write_capability(): string {
		/**
		 * Capability for adding / deducting points through the store-system API.
		 *
		 * @param string $cap Default `manage_woocommerce`.
		 */
		return (string) apply_filters( 'moksafopoi_store_api_write_capability', 'manage_woocommerce' );
	}

	/** Capability of the dedicated API role for reading (see Support\ApiRole). */
	public const CAP_READ = 'moksafopoi_api_read';

	/** Capability of the dedicated API role for adding / deducting points. */
	public const CAP_WRITE = 'moksafopoi_api_write';

	/** Capability of the dedicated API role for looking members up by e-mail, phone or LINE id. */
	public const CAP_LOOKUP = 'moksafopoi_api_lookup';

	/**
	 * @param \WP_REST_Request|null $request Request being checked.
	 * @return true|\WP_Error
	 */
	public static function can_write( $request = null ) {
		return self::authorize( 'write', array( 'points:read', 'points:write' ), $request );
	}

	/**
	 * @param \WP_REST_Request|null $request Request being checked.
	 * @return true|\WP_Error
	 */
	public static function can_use( $request = null ) {
		return self::authorize( 'read', array( 'points:read' ), $request );
	}

	/**
	 * Member lookup by e-mail / phone / LINE id: its own scope and a tighter rate limit.
	 *
	 * @param \WP_REST_Request|null $request Request being checked.
	 * @return true|\WP_Error
	 */
	public static function can_lookup( $request = null ) {
		return self::authorize( 'lookup', array( 'points:read', 'points:members:lookup' ), $request );
	}

	/**
	 * The check every store-system route runs. A request that sends an API key is decided by the key alone
	 * (HTTPS, the key, its connector and scopes; a sign-in cookie or application password beside it changes
	 * nothing). Without a key, the earlier account rules apply while legacy access is on. Then the address
	 * allow-list and the rate limit ({@see \Moksafopoi\Support\Connectors}).
	 *
	 * @param string                $kind    read | write | lookup (rate limit bucket).
	 * @param array<int,string>     $scopes  Scopes the route needs.
	 * @param \WP_REST_Request|null $request Request being checked.
	 * @return true|\WP_Error
	 */
	private static function authorize( string $kind, array $scopes, $request ) {
		\Moksafopoi\Support\Connectors::forget();
		$count = true;
		if ( $request instanceof \WP_REST_Request ) {
			self::$counted ??= new \WeakMap();
			$count = ! isset( self::$counted[ $request ] );
			self::$counted[ $request ] = true;
		}
		$token = self::sent_key( $request instanceof \WP_REST_Request ? $request : null );
		if ( null !== $token ) {
			return self::authorize_key( $kind, $scopes, $token, $count );
		}
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return new \WP_Error(
				'moksafopoi_forbidden',
				__( 'No credentials were received. Send the API key in the Authorization header.', 'moksa-points-for-woocommerce' ),
				array(
					'status' => 401,
					'reason' => 'missing_credentials',
				)
			);
		}
		if ( ! \Moksafopoi\Support\Connectors::legacy_on() ) {
			return new \WP_Error(
				'moksafopoi_connector_disabled',
				__( 'Calls without an API key are switched off on this site. Ask the site owner for an API key.', 'moksa-points-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}
		if ( ! self::legacy_allows( $kind ) ) {
			// Any signed-in visitor lands here; recording it would let them flush the log of real calls.
			return self::refused( $kind );
		}
		\Moksafopoi\Support\Connectors::begin_legacy( $user );
		return self::gate( $kind, $count );
	}

	/**
	 * Steps for a request that sent a key.
	 *
	 * @param string            $kind   Rate limit bucket.
	 * @param array<int,string> $scopes Scopes the route needs.
	 * @param string            $token  The key as sent ('' when the two headers disagree).
	 * @param bool              $count  Whether this check counts towards the rate limits.
	 * @return true|\WP_Error
	 */
	private static function authorize_key( string $kind, array $scopes, string $token, bool $count ) {
		if ( ! self::secure() ) {
			return new \WP_Error(
				'moksafopoi_https_required',
				__( 'API keys are only accepted over HTTPS.', 'moksa-points-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}
		$ip  = self::remote_ip();
		$row = \Moksafopoi\Support\Connectors::authenticate( $token );
		if ( $row instanceof \WP_Error ) {
			// Only failing requests are slowed down: a right key always passes, also from a busy shared address.
			if ( \Moksafopoi\Support\Connectors::auth_blocked( $ip ) ) {
				return new \WP_Error(
					'moksafopoi_rate_limited',
					__( 'Too many failed API key checks from this address; please wait a minute.', 'moksa-points-for-woocommerce' ),
					array(
						'status'      => 429,
						'retryable'   => true,
						'retry_after' => \Moksafopoi\Support\Connectors::auth_wait( $ip ),
					)
				);
			}
			if ( $count ) {
				\Moksafopoi\Support\Connectors::auth_failed( $ip );
			}
			return $row;
		}
		$ok = \Moksafopoi\Support\Connectors::check( $row, $scopes );
		if ( $ok instanceof \WP_Error ) {
			return $ok;
		}
		return self::gate( $kind, $count );
	}

	/**
	 * The API key a request sent: from `Authorization: Bearer …` or `X-Moksa-Key`. A Bearer value counts as a
	 * sent key, so a malformed one is refused as invalid_key; the one exception, only while legacy access is on,
	 * is a Bearer value without this plugin's prefix on a request that another authentication plugin already
	 * signed in (a token of its own), which takes the earlier way. '' when both headers are sent and differ (refused, neither is picked);
	 * null when no key was sent. Never read from the query string.
	 */
	private static function sent_key( ?\WP_REST_Request $request ): ?string {
		$auth = null !== $request ? trim( (string) $request->get_header( 'authorization' ) ) : '';
		$alt  = null !== $request ? trim( (string) $request->get_header( 'x_moksa_key' ) ) : '';
		$bear = null;
		if ( 1 === preg_match( '/^Bearer(?:\s+(.*))?$/is', $auth, $m ) ) {
			$bear = trim( (string) ( $m[1] ?? '' ) );
		}
		if ( null !== $bear && '' !== $alt ) {
			return hash_equals( $bear, $alt ) ? $bear : '';
		}
		if ( null !== $bear ) {
			$ours = 0 === strncasecmp( $bear, \Moksafopoi\Support\Connectors::PREFIX . '_', strlen( \Moksafopoi\Support\Connectors::PREFIX ) + 1 );
			return ( ! $ours && get_current_user_id() > 0 && \Moksafopoi\Support\Connectors::legacy_on() ) ? null : $bear;
		}
		return '' !== $alt ? $alt : null;
	}

	/** Whether this request came over HTTPS (or the site is a local development install). */
	private static function secure(): bool {
		/**
		 * Whether API keys need HTTPS. Only for hosts where WordPress cannot tell that the request was
		 * secure; turning it off sends keys in the clear.
		 *
		 * @param bool $required Default true.
		 */
		$required = (bool) apply_filters( 'moksafopoi_api_require_https', true );
		return ! $required || is_ssl() || 'local' === wp_get_environment_type();
	}

	/** The connecting address. Forwarded-for headers are not trusted. */
	private static function remote_ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/** The rights a user without a connector needs while legacy access is on. */
	private static function legacy_allows( string $kind ): bool {
		if ( 'write' === $kind ) {
			return ( current_user_can( self::capability() ) && current_user_can( self::write_capability() ) )
				|| ( current_user_can( self::CAP_READ ) && current_user_can( self::CAP_WRITE ) );
		}
		return current_user_can( self::capability() ) || current_user_can( self::CAP_READ );
	}

	private static function refused( string $kind ): \WP_Error {
		$message = 'write' === $kind
			? __( 'You are not allowed to change points through the store system API.', 'moksa-points-for-woocommerce' )
			: __( 'You are not allowed to use the store system points API.', 'moksa-points-for-woocommerce' );
		return new \WP_Error( 'moksafopoi_forbidden', $message, array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Checks after the rights: the optional address allow-list and a per-connector rate limit (per user for
	 * legacy calls).
	 *
	 * @param string $kind  read | write | lookup.
	 * @param bool   $count Whether this check takes one from the limit; a repeated check of the same request only reads it.
	 * @return true|\WP_Error
	 */
	private static function gate( string $kind, bool $count = true ) {
		$allowed = self::allowed_ips();
		if ( array() !== $allowed ) {
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
			if ( ! in_array( $ip, $allowed, true ) ) {
				return new \WP_Error( 'moksafopoi_forbidden_ip', __( 'This address may not use the store system points API.', 'moksa-points-for-woocommerce' ), array( 'status' => 403 ) );
			}
		}
		$limits = array(
			'read'   => 600,
			'write'  => 120,
			'lookup' => 60,
		);
		$user   = get_current_user_id();
		$key    = 'moksafopoi_api_rl_' . $kind . '_' . \Moksafopoi\Support\Connectors::limit_key( $user ) . '_' . gmdate( 'YmdHi' );
		$used   = (int) get_transient( $key );
		if ( $used >= $limits[ $kind ] ) {
			return new \WP_Error(
				'moksafopoi_rate_limited',
				__( 'Too many requests; please slow down and try again in a minute.', 'moksa-points-for-woocommerce' ),
				array(
					'status'      => 429,
					'retryable'   => true,
					'retry_after' => max( 1, 60 - (int) gmdate( 's' ) ),
				)
			);
		}
		if ( $count ) {
			set_transient( $key, $used + 1, 2 * MINUTE_IN_SECONDS );
		}
		return true;
	}

	/**
	 * Addresses allowed to call the API (empty = any).
	 *
	 * @return array<int,string>
	 */
	public static function allowed_ips(): array {
		$raw = (string) get_option( 'moksafopoi_store_api_ips', '' );
		$out = array();
		foreach ( preg_split( '/[\s,]+/', $raw ) ?: array() as $ip ) {
			$ip = trim( (string) $ip );
			if ( '' !== $ip && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$out[] = $ip;
			}
		}
		return $out;
	}

	public static function register_routes(): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);
		register_rest_route(
			self::NS,
			'/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_health' ),
				'permission_callback' => array( self::class, 'can_use' ),
			)
		);
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_user' ),
				'permission_callback' => array( self::class, 'can_use' ),
				'args'                => $id_arg,
			)
		);
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/history',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_history' ),
				'permission_callback' => array( self::class, 'can_use' ),
				'args'                => $id_arg + array(
					'per_page' => array(
						'type'              => 'integer',
						'default'           => 20,
						'sanitize_callback' => 'absint',
					),
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'include_legacy' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/members',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_member_lookup' ),
				'permission_callback' => array( self::class, 'can_lookup' ),
				'args'                => array(
					'email'        => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
					'phone'        => array(
						'type'      => 'string',
						'maxLength' => 30,
					),
					'line_user_id' => array(
						'type'    => 'string',
						'pattern' => '^U[0-9a-f]{32}$',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/ledger',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_ledger' ),
				'permission_callback' => array( self::class, 'can_use' ),
				'args'                => array(
					'since_id' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'limit'    => array(
						'type'    => 'integer',
						'default' => 100,
						'minimum' => 1,
						'maximum' => 500,
					),
					'order_id' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/schema',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_schema' ),
				'permission_callback' => array( self::class, 'can_use' ),
			)
		);
		register_rest_route(
			self::NS,
			'/users/(?P<id>\d+)/adjust',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'post_adjust' ),
				'permission_callback' => array( self::class, 'can_write' ),
				'args'                => $id_arg + array(
					'points'    => array(
						'type'     => 'integer',
						'required' => true,
					),
					// Required, either here or as the Idempotency-Key header (checked in the callback).
					'reference' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => self::REF_MAX,
					),
					'action'    => array(
						'type'    => 'string',
						'enum'    => self::ACTIONS,
						'default' => 'admin',
					),
					'order_id'  => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'note'      => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * The balance block shared by the customer field and GET users/{id}.
	 *
	 * @return array<string,mixed>
	 */
	public static function summary( int $user_id ): array {
		$out    = array(
			'schema'    => self::SCHEMA_VERSION,
			'user_id'   => $user_id,
			'points'    => Api::get_points( $user_id ),
			'credit'    => Api::get_balance( $user_id ),
			'lifetime'  => Tiers::basis( $user_id ),
			'tier'      => '',
			'tier_key'  => '',
			'next_tier' => null,
			'expiring'  => null,
		);
		$status = Tiers::public_status( $user_id );
		if ( null !== $status && null !== $status['tier'] ) {
			$out['tier']     = (string) $status['tier']['label'];
			$out['tier_key'] = (string) $status['tier']['key'];
		}
		if ( null !== $status && null !== $status['next'] ) {
			$out['next_tier'] = array(
				'key'       => (string) $status['next']['key'],
				'label'     => (string) $status['next']['label'],
				'remaining' => null !== $status['remaining'] ? (int) $status['remaining'] : null,
			);
		}
		$now  = gmdate( 'Y-m-d H:i:s' );
		$next = \Moksafopoi\Support\LedgerStore::next_expiry( $user_id, $now );
		if ( '' !== $next ) {
			$out['expiring'] = array(
				'points' => \Moksafopoi\Support\LedgerStore::expiring_for_user( $user_id, $now, $next ),
				'at'     => $next,
			);
		}
		/**
		 * The member points block shown to store systems (wc/v3/customers, points/v1/users/{id}).
		 * Keys may be added, never renamed or removed.
		 *
		 * @param array<string,mixed> $out
		 * @param int                 $user_id
		 */
		return (array) apply_filters( 'moksafopoi_member_points_data', $out, $user_id );
	}

	/** Version of the response shapes; raised only when keys are added. */
	public const SCHEMA_VERSION = 1;

	/** GET members?email= | phone= | line_user_id= — the member's id, or 404. Only one value per call. */
	public static function get_member_lookup( \WP_REST_Request $request ) {
		$email = sanitize_email( (string) $request->get_param( 'email' ) );
		$phone = (string) preg_replace( '/[^0-9+]/', '', (string) $request->get_param( 'phone' ) );
		$line  = (string) $request->get_param( 'line_user_id' );
		$given = array_filter( array( $email, $phone, $line ), 'strlen' );
		if ( 1 !== count( $given ) ) {
			return new \WP_Error( 'moksafopoi_invalid', __( 'Give exactly one of email, phone or line_user_id.', 'moksa-points-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$user_id = 0;
		$kind    = '';
		if ( '' !== $email ) {
			$kind = 'email';
			$user = get_user_by( 'email', $email );
			$user_id = $user ? (int) $user->ID : 0;
		} elseif ( '' !== $phone ) {
			// Phone numbers are not indexed anywhere this plugin can search without scanning user meta;
			// a site can answer through the moksafopoi_resolve_member filter below.
			$kind = 'phone';
		} else {
			$kind = 'line_user_id';
			// Moksa for LINE (1.2.0+) answers this through its `mofoline_user_by_line_id` filter. The hook
			// belongs to that plugin, so it is run through its WP_Hook object rather than declared here.
			$hook = $GLOBALS['wp_filter']['mofoline_user_by_line_id'] ?? null;
			if ( ! $hook instanceof \WP_Hook || ! $hook->has_filters() ) {
				return new \WP_Error( 'moksafopoi_line_unavailable', __( 'Looking up by LINE needs Moksa for LINE 1.2.0 or later.', 'moksa-points-for-woocommerce' ), array( 'status' => 501 ) );
			}
			$user_id = absint( $hook->apply_filters( 0, array( 0, $line ) ) );
		}
		/**
		 * Resolve a member from an outside identifier when the built-in lookup found nobody.
		 *
		 * @param int    $user_id 0 when not found.
		 * @param string $kind    email | phone | line_user_id.
		 * @param string $value   The identifier.
		 */
		$user_id = absint( apply_filters( 'moksafopoi_resolve_member', $user_id, $kind, (string) reset( $given ) ) );
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'moksafopoi_no_user', __( 'No such member.', 'moksa-points-for-woocommerce' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( array( 'user_id' => $user_id ), 200 );
	}

	/** GET ledger?since_id=&limit=&order_id= — every member's entries after an id, oldest first. */
	public static function get_ledger( \WP_REST_Request $request ): \WP_REST_Response {
		$since = max( 0, (int) $request->get_param( 'since_id' ) );
		$limit = max( 1, min( 500, (int) $request->get_param( 'limit' ) ) );
		$order = max( 0, (int) $request->get_param( 'order_id' ) );
		$rows  = \Moksafopoi\Support\LedgerStore::rows_since( $since, $limit + 1, $order );
		$more  = count( $rows ) > $limit;
		$items = array();
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$items[] = self::entry( (array) $row ) + array( 'user_id' => (int) $row['user_id'] );
		}
		$last = array() !== $items ? (int) end( $items )['id'] : $since;
		return new \WP_REST_Response(
			array(
				'schema'   => self::SCHEMA_VERSION,
				'since_id' => $since,
				'next_id'  => $last,
				'has_more' => $more,
				'items'    => $items,
			),
			200
		);
	}

	/**
	 * GET health — reached only after the full check, so a 200 means this key (or account), its connector
	 * and scope work right now.
	 */
	public static function get_health(): \WP_REST_Response {
		$row       = \Moksafopoi\Support\Connectors::current_row();
		$importing = \Moksafopoi\Support\Migration\LegacyJob::frozen();
		$connector = null;
		$may_write = false;
		if ( null !== $row ) {
			$connector = array(
				'id'      => (string) $row['id'],
				'enabled' => (bool) $row['enabled'],
				'scopes'  => array_values( (array) $row['scopes'] ),
			);
			$may_write = in_array( 'points:write', (array) $row['scopes'], true );
		} else {
			$may_write = self::legacy_allows( 'write' );
		}
		return new \WP_REST_Response(
			array(
				'ok'             => true,
				'plugin_version' => defined( 'MOKSAFOPOI_VERSION' ) ? (string) MOKSAFOPOI_VERSION : '',
				'api_version'    => self::SCHEMA_VERSION,
				'connector'      => $connector,
				'can_write'      => $may_write && ! $importing,
				'busy'           => $importing ? 'importing' : false,
				'time'           => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * @param mixed $result Short-circuit value, passed through.
	 * @return mixed
	 */
	public static function before_dispatch( $result ) {
		\Moksafopoi\Support\Connectors::forget();
		return $result;
	}

	/**
	 * After every REST call: for this API's routes, forbid caching (a key call has no signed-in user, so core
	 * would not, and a cache in front of the site could hand a keyed answer to someone without a key), add
	 * Retry-After to 429 / 503 answers and record the call against the connector it was checked for.
	 *
	 * @param mixed            $result  Response.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function after_dispatch( $result, $server, $request ) {
		unset( $server );
		if ( ! $result instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		// Core matches routes case-insensitively, so the namespace check must too.
		$route = (string) $request->get_route();
		if ( 0 !== stripos( $route, '/' . self::NS . '/' ) ) {
			return $result;
		}
		$result->header( 'Cache-Control', 'no-store, private' );
		// An `_envelope` answer is built after this filter without these headers; core's own no-cache headers cover it.
		if ( null !== $request->get_param( '_envelope' ) ) {
			add_filter( 'rest_send_nocache_headers', '__return_true' );
		}
		$data   = $result->get_data();
		$code   = is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '';
		$status = (int) $result->get_status();
		if ( 0 === strpos( $code, 'moksafopoi_' ) && ( 429 === $status || 503 === $status ) ) {
			$wait = is_array( $data['data'] ?? null ) ? (int) ( $data['data']['retry_after'] ?? 0 ) : 0;
			$result->header( 'Retry-After', (string) max( 1, $wait > 0 ? $wait : 60 ) );
		}
		$matched = (string) $result->get_matched_route();
		$reason  = is_array( $data ) && is_array( $data['data'] ?? null ) ? (string) ( $data['data']['reason'] ?? '' ) : '';
		$started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		\Moksafopoi\Support\Connectors::record(
			(string) $request->get_method(),
			\Moksafopoi\Support\Connectors::template( '' !== $matched ? $matched : $route ),
			$status,
			sanitize_key( $code ),
			max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ),
			sanitize_key( $reason )
		);
		return $result;
	}

	/** GET schema — the version and key lists a store system can check on start-up. */
	public static function get_schema(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'schema'        => self::SCHEMA_VERSION,
				'member_points' => array( 'schema', 'user_id', 'points', 'credit', 'lifetime', 'tier', 'tier_key', 'next_tier', 'expiring' ),
				'ledger_entry'  => array( 'id', 'date', 'date_iso', 'points', 'credit', 'type', 'source', 'reference', 'order_id', 'note', 'balance_after', 'action', 'legacy', 'legacy_action' ),
				'adjust'        => array(
					'actions' => self::ACTIONS,
					'max_ref' => self::REF_MAX,
				),
				'health'        => array( 'ok', 'plugin_version', 'api_version', 'connector', 'can_write', 'busy', 'time' ),
				'scopes'        => \Moksafopoi\Support\Connectors::scopes(),
			),
			200
		);
	}

	/** A stored UTC 'Y-m-d H:i:s' as ISO 8601 with its offset ('' when empty). */
	public static function iso( string $utc ): string {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $utc ) ? str_replace( ' ', 'T', $utc ) . '+00:00' : '';
	}

	/**
	 * One ledger row in the public shape. `date` is UTC; `date_iso` is the same moment with its offset.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function entry( array $row ): array {
		$date = (string) ( $row['created_at'] ?? '' );
		// The action a store system sent with adjust (earn / redeem / refund / admin); '' for other rows.
		$meta   = json_decode( (string) ( $row['meta'] ?? '' ), true );
		$action = is_array( $meta ) && isset( $meta['action'] ) && in_array( $meta['action'], self::ACTIONS, true ) ? (string) $meta['action'] : '';
		return array(
			'id'            => (int) ( $row['id'] ?? 0 ),
			'date'          => $date,
			'date_iso'      => self::iso( $date ),
			'points'        => (int) ( $row['points_delta'] ?? 0 ),
			'credit'        => (float) ( $row['amount_delta'] ?? 0 ),
			'type'          => (string) ( $row['type'] ?? '' ),
			'source'        => (string) ( $row['source'] ?? '' ),
			'reference'     => self::public_ref( (string) ( $row['source_ref'] ?? '' ) ),
			'order_id'      => (int) ( $row['order_id'] ?? 0 ),
			'note'          => (string) ( $row['note'] ?? '' ),
			'balance_after' => isset( $row['balance_after'] ) ? (int) $row['balance_after'] : null,
			'action'        => $action,
			'legacy'        => false,
			'legacy_action' => '',
		);
	}

	/**
	 * Adds `moksa_points` to the WooCommerce customer response. WooCommerce has already checked that the
	 * caller may read this customer.
	 *
	 * @param \WP_REST_Response $response
	 * @param \WP_User          $customer
	 * @return \WP_REST_Response
	 */
	public static function add_customer_field( $response, $customer ) {
		if ( $response instanceof \WP_REST_Response && $customer instanceof \WP_User && $customer->ID > 0 ) {
			$data                 = (array) $response->get_data();
			$data['moksa_points'] = self::summary( (int) $customer->ID );
			$response->set_data( $data );
		}
		return $response;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function get_user( \WP_REST_Request $request ) {
		$user_id = self::user_or_error( $request );
		if ( $user_id instanceof \WP_Error ) {
			return $user_id;
		}
		return new \WP_REST_Response( self::summary( $user_id ), 200 );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function get_history( \WP_REST_Request $request ) {
		$user_id = self::user_or_error( $request );
		if ( $user_id instanceof \WP_Error ) {
			return $user_id;
		}
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$offset   = ( $page - 1 ) * $per_page;
		$rows     = Api::get_history( $user_id, $per_page + 1, $offset );
		$has_more = count( $rows ) > $per_page;
		$items    = array();
		foreach ( array_slice( $rows, 0, $per_page ) as $row ) {
			$items[] = self::entry( (array) $row );
		}
		// Entries from a previous points system follow this plugin's own, paged as one list.
		if ( $request->get_param( 'include_legacy' ) ) {
			$legacy = \Moksafopoi\Support\Migration\LegacyHistory::rows( $user_id );
			if ( array() !== $legacy ) {
				$own      = \Moksafopoi\Support\LedgerStore::count_for_user( $user_id );
				$start    = max( 0, $offset - $own );
				$room     = $per_page - count( $items );
				$items    = array_merge( $items, $room > 0 ? array_slice( $legacy, $start, $room ) : array() );
				$has_more = $offset + $per_page < $own + count( $legacy );
			}
		}
		return new \WP_REST_Response(
			array(
				'user_id'  => $user_id,
				'page'     => $page,
				'per_page' => $per_page,
				'has_more' => $has_more,
				'items'    => $items,
			),
			200
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function post_adjust( \WP_REST_Request $request ) {
		if ( \Moksafopoi\Support\Migration\LegacyJob::frozen() ) {
			return new \WP_Error(
				'moksafopoi_busy',
				__( 'Points are being imported; please try again later.', 'moksa-points-for-woocommerce' ),
				array(
					'status'      => 503,
					'retryable'   => true,
					'retry_after' => 60,
				)
			);
		}
		$user_id = self::user_or_error( $request );
		if ( $user_id instanceof \WP_Error ) {
			return $user_id;
		}
		$points    = (int) $request->get_param( 'points' );
		$raw_ref   = (string) $request->get_param( 'reference' );
		// The Idempotency-Key header is accepted as the reference; both together must agree.
		$header = (string) $request->get_header( 'idempotency_key' );
		if ( '' !== $header ) {
			if ( '' !== $raw_ref && $raw_ref !== $header ) {
				return new \WP_Error( 'moksafopoi_invalid_reference', __( 'The Idempotency-Key header and the reference differ.', 'moksa-points-for-woocommerce' ), array( 'status' => 400 ) );
			}
			$raw_ref = $header;
		}
		$reference = sanitize_text_field( $raw_ref );
		if ( $reference !== $raw_ref || mb_strlen( $reference ) > self::REF_MAX ) {
			return new \WP_Error( 'moksafopoi_invalid_reference', __( 'reference must be 1-60 characters of plain text, without tags, line breaks or repeated spaces.', 'moksa-points-for-woocommerce' ), array( 'status' => 400 ) );
		}
		$action    = (string) $request->get_param( 'action' );
		$order_id  = absint( $request->get_param( 'order_id' ) );
		$note      = sanitize_text_field( (string) $request->get_param( 'note' ) );
		if ( 0 === $points || '' === $reference ) {
			return new \WP_Error( 'moksafopoi_invalid', __( 'points must be non-zero and reference must not be empty.', 'moksa-points-for-woocommerce' ), array( 'status' => 400 ) );
		}
		if ( '' === $note ) {
			$note = __( 'Store system adjustment', 'moksa-points-for-woocommerce' );
		}

		$meta = array(
			'action'    => in_array( $action, self::ACTIONS, true ) ? $action : 'admin',
			'reference' => $reference,
		);
		// A key call has no user; the ledger names the connector instead (its name as it was at the time).
		$connector = \Moksafopoi\Support\Connectors::current_row();
		if ( null !== $connector ) {
			$meta['connector']      = (string) $connector['id'];
			$meta['connector_name'] = (string) $connector['name'];
		}
		$res = Api::adjust_detailed(
			$user_id,
			$points,
			$note,
			self::REF_PREFIX . $reference,
			array(
				'order_id'  => $order_id,
				'is_refund' => 'refund' === $action,
				'meta'      => $meta,
			)
		);

		$body = array(
			'applied'   => 'applied' === $res['status'],
			'duplicate' => 'duplicate' === $res['status'],
			'reference' => $reference,
			'points'    => $res['points'],
			'balance'   => $res['balance'],
			'entry_id'  => $res['row_id'],
		);

		switch ( $res['status'] ) {
			case 'applied':
			case 'duplicate':
				return new \WP_REST_Response( $body, 200 );
			case 'insufficient':
				return new \WP_Error(
					'moksafopoi_insufficient_points',
					__( 'The member does not have enough points; nothing was deducted.', 'moksa-points-for-woocommerce' ),
					array(
						'status'    => 409,
						'retryable' => false,
						'balance'   => $res['balance'],
					)
				);
			case 'conflict':
				return new \WP_Error(
					'moksafopoi_reference_conflict',
					__( 'This reference was already used with a different number of points; nothing was changed.', 'moksa-points-for-woocommerce' ),
					array(
						'status'    => 409,
						'retryable' => false,
						'points'    => $res['points'],
						'entry_id'  => $res['row_id'],
					)
				);
			case 'error':
				return new \WP_Error(
					'moksafopoi_write_failed',
					__( 'The adjustment could not be saved; nothing was changed. Please try again.', 'moksa-points-for-woocommerce' ),
					array(
						'status'    => 500,
						'retryable' => true,
					)
				);
			case 'busy':
				return new \WP_Error(
					'moksafopoi_busy',
					__( 'The system is busy, please try again later.', 'moksa-points-for-woocommerce' ),
					array(
						'status'      => 503,
						'retryable'   => true,
						'retry_after' => 60,
					)
				);
			default:
				return new \WP_Error( 'moksafopoi_invalid', __( 'Invalid request.', 'moksa-points-for-woocommerce' ), array( 'status' => 400 ) );
		}
	}

	/** A row booked through this API shows the caller's own reference, without the internal prefix. */
	private static function public_ref( string $ref ): string {
		return 0 === strpos( $ref, self::REF_PREFIX ) ? substr( $ref, strlen( self::REF_PREFIX ) ) : $ref;
	}

	/** @return int|\WP_Error */
	private static function user_or_error( \WP_REST_Request $request ) {
		$user_id = absint( $request->get_param( 'id' ) );
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'moksafopoi_no_user', __( 'No such member.', 'moksa-points-for-woocommerce' ), array( 'status' => 404 ) );
		}
		return $user_id;
	}
}
