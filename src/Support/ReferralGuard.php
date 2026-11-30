<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Checks that keep a member from referring themselves for the sign-up reward: same network address,
 * same browser, same mailbox, a throwaway mailbox, or the same phone / e-mail / address on the first
 * order. Addresses and device ids are kept only as keyed hashes (the key lives in an option, never in
 * code), and only the member's own recent ones are kept.
 */
final class ReferralGuard {

	/** Option holding the hashing key (created on first use, not autoloaded). */
	public const OPT_SALT = 'moksafopoi_hash_salt';

	/** Extra blocked mailbox domains, one per line. */
	public const OPT_BLOCKED = 'moksafopoi_referral_blocked_domains';

	/** First-party cookie with a random id for this browser (set for signed-in members only). */
	public const DEVICE_COOKIE = 'moksafopoi_did';

	/** Recent network-address hashes of a member. */
	public const META_IP = '_moksafopoi_last_iph';

	/** Recent browser-id hashes of a member. */
	public const META_DEVICE = '_moksafopoi_did_h';

	private const KEEP = 5;

	/** Common throwaway mailbox domains. */
	private const DISPOSABLE = array(
		'10minutemail.com',
		'10minutemail.net',
		'20minutemail.com',
		'anonaddy.me',
		'burnermail.io',
		'byom.de',
		'discard.email',
		'dispostable.com',
		'emailondeck.com',
		'fakeinbox.com',
		'fakemail.net',
		'getairmail.com',
		'getnada.com',
		'guerrillamail.biz',
		'guerrillamail.com',
		'guerrillamail.de',
		'guerrillamail.net',
		'guerrillamail.org',
		'guerrillamailblock.com',
		'harakirimail.com',
		'inboxbear.com',
		'incognitomail.org',
		'mail.tm',
		'mail-temp.com',
		'mailcatch.com',
		'maildrop.cc',
		'mailinator.com',
		'mailinator.net',
		'mailnesia.com',
		'mailpoof.com',
		'mintemail.com',
		'moakt.com',
		'mohmal.com',
		'mytemp.email',
		'nada.email',
		'sharklasers.com',
		'spam4.me',
		'spambox.us',
		'spamgourmet.com',
		'temp-mail.io',
		'temp-mail.org',
		'tempail.com',
		'tempmail.com',
		'tempmail.dev',
		'tempmail.net',
		'tempmailo.com',
		'tempr.email',
		'throwawaymail.com',
		'trashmail.com',
		'trashmail.de',
		'yopmail.com',
		'yopmail.fr',
		'yopmail.net',
	);

	public static function register(): void {
		add_action( 'wp_login', array( self::class, 'on_login' ), 10, 2 );
		add_action( 'init', array( self::class, 'remember_device' ), 30 );
	}

	/* ------------------------------------------------------------------ hashing */

	private static function salt(): string {
		$salt = (string) get_option( self::OPT_SALT, '' );
		if ( strlen( $salt ) < 32 ) {
			add_option( self::OPT_SALT, wp_generate_password( 64, true, true ), '', false );
			$salt = (string) get_option( self::OPT_SALT, '' );
		}
		return $salt;
	}

	public static function hash( string $value ): string {
		return hash_hmac( 'sha256', $value, self::salt() );
	}

	/**
	 * Every address this request could have come from, normalised (IPv6 to its /64 network, since
	 * one connection rotates through many addresses there). Forwarding headers can be written by the
	 * visitor, so all candidates are compared and a match on any one counts: adding a header can only
	 * make a match more likely, never hide the real connection address.
	 *
	 * @return array<int,string>
	 */
	public static function ips(): array {
		$raw = array();
		if ( class_exists( '\WC_Geolocation' ) ) {
			$raw[] = (string) \WC_Geolocation::get_ip_address();
		}
		foreach ( array( 'REMOTE_ADDR', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $header ) {
			if ( isset( $_SERVER[ $header ] ) ) {
				foreach ( explode( ',', sanitize_text_field( wp_unslash( (string) $_SERVER[ $header ] ) ) ) as $part ) {
					$raw[] = trim( $part );
				}
			}
		}
		$out = array();
		foreach ( array_slice( $raw, 0, 12 ) as $ip ) {
			$norm = self::normalise_ip( $ip );
			if ( '' !== $norm ) {
				$out[ $norm ] = true;
			}
		}
		return array_keys( $out );
	}

	/** A public address in comparable form, or '' (private, reserved and malformed ones are skipped). */
	public static function normalise_ip( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return '';
		}
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $ip );
			if ( false === $bin ) {
				return '';
			}
			return bin2hex( substr( $bin, 0, 8 ) ) . '::/64';
		}
		return $ip;
	}

	/**
	 * Hashes of this request's addresses.
	 *
	 * @return array<int,string>
	 */
	private static function ip_hashes(): array {
		return array_map(
			static function ( string $ip ): string {
				return self::hash( 'ip|' . $ip );
			},
			self::ips()
		);
	}

	/**
	 * The address a member is remembered by: the connection address when it is public (a visitor
	 * cannot change it), otherwise (behind a proxy) the address WooCommerce resolves from the proxy's
	 * headers. '' when neither is usable.
	 */
	public static function trusted_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? self::normalise_ip( sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) ) : '';
		if ( '' !== $remote ) {
			return $remote;
		}
		return class_exists( '\WC_Geolocation' ) ? self::normalise_ip( (string) \WC_Geolocation::get_ip_address() ) : '';
	}

	/** This browser's id from the first-party cookie ('' when none). */
	public static function device(): string {
		$raw = isset( $_COOKIE[ self::DEVICE_COOKIE ] ) ? sanitize_key( wp_unslash( (string) $_COOKIE[ self::DEVICE_COOKIE ] ) ) : '';
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $raw ) ? $raw : '';
	}

	/* ------------------------------------------------------------------ remembering a member */

	/**
	 * @param string $login
	 * @param mixed  $user
	 */
	public static function on_login( $login, $user ): void {
		if ( $user instanceof \WP_User ) {
			self::remember( (int) $user->ID );
		}
	}

	/** Give a signed-in member's browser an id, and remember its hash (front end only). */
	public static function remember_device(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! is_user_logged_in() ) {
			return;
		}
		if ( '' === self::device() && ! headers_sent() ) {
			$id = bin2hex( random_bytes( 16 ) );
			setcookie(
				self::DEVICE_COOKIE,
				$id,
				array(
					'expires'  => time() + YEAR_IN_SECONDS,
					'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
			$_COOKIE[ self::DEVICE_COOKIE ] = $id;
		}
		self::remember( get_current_user_id() );
	}

	/** Keep the member's current address and browser hashes (the last few of each). */
	public static function remember( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		// Only the trusted address is kept, so forged headers on the member's own requests cannot push
		// the real address out of the short list.
		$ip = self::trusted_ip();
		if ( '' !== $ip ) {
			self::push( $user_id, self::META_IP, self::hash( 'ip|' . $ip ) );
		}
		$device = self::device();
		if ( '' !== $device ) {
			self::push( $user_id, self::META_DEVICE, self::hash( 'did|' . $device ) );
		}
	}

	private static function push( int $user_id, string $key, string $hash ): void {
		$list = get_user_meta( $user_id, $key, true );
		$list = is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
		if ( isset( $list[0] ) && $list[0] === $hash ) {
			return;
		}
		$list = array_values( array_diff( $list, array( $hash ) ) );
		array_unshift( $list, $hash );
		update_user_meta( $user_id, $key, array_slice( $list, 0, self::KEEP ) );
	}

	/** Remove what is kept about a member (privacy erasure). */
	public static function forget( int $user_id ): void {
		delete_user_meta( $user_id, self::META_IP );
		delete_user_meta( $user_id, self::META_DEVICE );
	}

	/* ------------------------------------------------------------------ checks */

	/**
	 * Mailbox in a comparable form: lower case, "+tag" removed, and dots removed for Gmail.
	 */
	public static function normalise_email( string $email ): string {
		$email = strtolower( trim( $email ) );
		$at    = strrpos( $email, '@' );
		if ( false === $at ) {
			return $email;
		}
		$local  = substr( $email, 0, $at );
		$domain = substr( $email, $at + 1 );
		$plus   = strpos( $local, '+' );
		if ( false !== $plus ) {
			$local = substr( $local, 0, $plus );
		}
		if ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ) {
			$local  = str_replace( '.', '', $local );
			$domain = 'gmail.com';
		}
		return $local . '@' . $domain;
	}

	/** Is this a throwaway mailbox? */
	public static function disposable( string $email ): bool {
		$domain = strtolower( (string) substr( (string) strrchr( trim( $email ), '@' ), 1 ) );
		if ( '' === $domain ) {
			return false;
		}
		$lines = preg_split( '/[\r\n,]+/', strtolower( (string) get_option( self::OPT_BLOCKED, '' ) ) );
		$extra = array_filter( array_map( 'trim', is_array( $lines ) ? $lines : array() ) );

		/**
		 * Filter the throwaway mailbox domains refused for the referral sign-up reward.
		 *
		 * @param array<int,string> $domains Lower-case domains.
		 */
		$list = (array) apply_filters( 'moksafopoi_disposable_email_domains', array_merge( self::DISPOSABLE, $extra ) );
		foreach ( $list as $blocked ) {
			$blocked = strtolower( trim( (string) $blocked ) );
			if ( '' !== $blocked && ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why a new registration may not earn its referrer the sign-up reward ('' = no reason found).
	 * Uses the current request's address and browser id, so it must run during the registration.
	 */
	public static function registration_problem( int $friend_id, int $referrer_id ): string {
		$friend   = get_userdata( $friend_id );
		$referrer = get_userdata( $referrer_id );
		if ( ! $friend instanceof \WP_User || ! $referrer instanceof \WP_User ) {
			return 'missing_user';
		}
		if ( self::disposable( (string) $friend->user_email ) ) {
			return 'disposable_email';
		}
		if ( self::normalise_email( (string) $friend->user_email ) === self::normalise_email( (string) $referrer->user_email ) ) {
			return 'same_email';
		}
		if ( array() !== array_intersect( self::ip_hashes(), self::list( $referrer_id, self::META_IP ) ) ) {
			return 'same_ip';
		}
		$device = self::device();
		if ( '' !== $device && in_array( self::hash( 'did|' . $device ), self::list( $referrer_id, self::META_DEVICE ), true ) ) {
			return 'same_device';
		}
		return '';
	}

	/**
	 * Why the friend's first order may not earn the referrer the sign-up reward ('' = none): the same
	 * phone, e-mail or address as the referrer's own billing or shipping details.
	 */
	public static function order_problem( \WC_Order $order, int $referrer_id ): string {
		$order_ip = self::normalise_ip( (string) $order->get_customer_ip_address() );
		if ( '' !== $order_ip && in_array( self::hash( 'ip|' . $order_ip ), self::list( $referrer_id, self::META_IP ), true ) ) {
			return 'same_ip';
		}
		$mine = self::contact_hashes_for_user( $referrer_id );
		if ( array() === $mine ) {
			return '';
		}
		$theirs = array_filter(
			array(
				self::phone_hash( (string) $order->get_billing_phone() ),
				self::email_hash( (string) $order->get_billing_email() ),
				self::address_hash( (string) $order->get_billing_address_1(), (string) $order->get_billing_postcode() ),
				self::address_hash( (string) $order->get_shipping_address_1(), (string) $order->get_shipping_postcode() ),
			)
		);
		return array() !== array_intersect( $theirs, $mine ) ? 'same_contact' : '';
	}

	/**
	 * @return array<int,string>
	 */
	private static function contact_hashes_for_user( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return array();
		}
		$m      = static function ( string $key ) use ( $user_id ): string {
			return (string) get_user_meta( $user_id, $key, true );
		};
		$hashes = array(
			self::phone_hash( $m( 'billing_phone' ) ),
			self::phone_hash( $m( 'shipping_phone' ) ),
			self::email_hash( (string) $user->user_email ),
			self::email_hash( $m( 'billing_email' ) ),
			self::address_hash( $m( 'billing_address_1' ), $m( 'billing_postcode' ) ),
			self::address_hash( $m( 'shipping_address_1' ), $m( 'shipping_postcode' ) ),
		);
		// The referrer's recent orders too, so changing the account details for a while does not help.
		$orders = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => 5,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof \WC_Order ) {
				$hashes[] = self::phone_hash( (string) $order->get_billing_phone() );
				$hashes[] = self::email_hash( (string) $order->get_billing_email() );
				$hashes[] = self::address_hash( (string) $order->get_billing_address_1(), (string) $order->get_billing_postcode() );
				$hashes[] = self::address_hash( (string) $order->get_shipping_address_1(), (string) $order->get_shipping_postcode() );
			}
		}
		return array_values( array_unique( array_filter( $hashes ) ) );
	}

	private static function phone_hash( string $phone ): string {
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		if ( str_starts_with( $digits, '886' ) ) {
			$digits = '0' . substr( $digits, 3 );
		}
		return strlen( $digits ) >= 8 ? self::hash( 'tel|' . $digits ) : '';
	}

	private static function email_hash( string $email ): string {
		return false !== strpos( $email, '@' ) ? self::hash( 'mail|' . self::normalise_email( $email ) ) : '';
	}

	private static function address_hash( string $street, string $postcode ): string {
		$street = (string) preg_replace( '/[\s\p{P}]+/u', '', mb_strtolower( $street ) );
		return mb_strlen( $street ) >= 4 ? self::hash( 'addr|' . $street . '|' . trim( $postcode ) ) : '';
	}

	/**
	 * @return array<int,string>
	 */
	private static function list( int $user_id, string $key ): array {
		$list = get_user_meta( $user_id, $key, true );
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	private function __construct() {}
}
