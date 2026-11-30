<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Referral;

use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\EarnThrottle;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\ReferralGuard;
use Moksafopoi\Support\UserLock;

defined( 'ABSPATH' ) || exit;

/**
 * Sign-up reward for the referrer: recorded as pending when a referred friend registers, and paid only
 * after the friend's first order is completed (delivered) and the return period has passed without a
 * refund. The first-purchase reward of {@see Module} is separate and unchanged.
 *
 * States kept on the friend: pending → holding (first order completed, waiting out the return period)
 * → granted, or rejected / capped. The referrer keeps one meta row per friend (added, never
 * rewritten), so concurrent registrations cannot overwrite each other and nothing has to be looked up
 * by meta value.
 */
final class SignupReward {

	public const SOURCE         = 'referral_signup';
	public const SOURCE_REVERSE = 'referral_signup_reverse';

	public const OPT_REWARD = 'moksafopoi_referral_signup_reward';
	public const OPT_HOLD   = 'moksafopoi_referral_hold_days';
	public const OPT_CAP    = 'moksafopoi_referral_signup_cap';
	public const OPT_SINCE  = 'moksafopoi_referral_signup_since';

	public const META_STATE   = '_moksafopoi_refsignup';
	public const META_REASON  = '_moksafopoi_refsignup_reason';
	public const META_ORDER   = '_moksafopoi_refsignup_order';
	public const META_DUE     = '_moksafopoi_refsignup_due';
	public const META_TRIES   = '_moksafopoi_refsignup_tries';
	public const META_FRIENDS = '_moksafopoi_ref_friends';

	public const RELEASE_HOOK = 'moksafopoi_refsignup_release';

	/** Friend rows a referrer keeps (older ones are not added once the list is full). */
	private const FRIENDS_MAX = 500;

	/** How many times a payment over the monthly limit moves to the next month. */
	private const MAX_POSTPONE = 3;

	public static function register(): void {
		// Release and reversal stay hooked even when the reward is switched off, so friends already
		// waiting are finished (or taken back on a refund) either way.
		add_action( self::RELEASE_HOOK, array( self::class, 'release' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'on_order_reversed' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'on_order_reversed' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_order_reversed' ), 20, 1 );
		if ( self::reward() <= 0 ) {
			return;
		}
		if ( '' === (string) get_option( self::OPT_SINCE, '' ) ) {
			// Friends who registered before the reward was first switched on never earn it.
			add_option( self::OPT_SINCE, (string) time(), '', false );
		}
		ReferralGuard::register();
		add_action( 'user_register', array( self::class, 'on_register' ), 30, 1 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_order_completed' ), 20, 1 );
	}

	public static function reward(): int {
		return max( 0, min( 10000000, (int) get_option( self::OPT_REWARD, 0 ) ) );
	}

	public static function hold_days(): int {
		return max( 0, min( 60, (int) get_option( self::OPT_HOLD, 7 ) ) );
	}

	public static function cap(): int {
		return max( 0, (int) get_option( self::OPT_CAP, 10 ) );
	}

	public static function ref( int $friend_id ): string {
		return 'refsignup_' . $friend_id;
	}

	/* ------------------------------------------------------------------ registration */

	/** A referred friend registered: record pending, or rejected with the reason (kept for staff only). */
	public static function on_register( int $friend_id ): void {
		$referrer = (int) get_user_meta( $friend_id, '_moksafopoi_referred_by', true );
		if ( $friend_id <= 0 || $referrer <= 0 || $referrer === $friend_id || '' !== (string) get_user_meta( $friend_id, self::META_STATE, true ) ) {
			return;
		}
		$since = (int) get_option( self::OPT_SINCE, 0 );
		$user  = get_userdata( $friend_id );
		if ( ! $user instanceof \WP_User || ( $since > 0 && strtotime( (string) $user->user_registered . ' UTC' ) < $since ) ) {
			return;
		}
		$problem = ReferralGuard::registration_problem( $friend_id, $referrer );
		self::set_state( $friend_id, '' === $problem ? 'pending' : 'rejected', $problem );
		self::add_friend( $referrer, $friend_id );
	}

	/* ------------------------------------------------------------------ first completed order */

	/** @param int $order_id */
	public static function on_order_completed( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$friend_id = (int) $order->get_customer_id();
		if ( $friend_id <= 0 || 'pending' !== (string) get_user_meta( $friend_id, self::META_STATE, true ) ) {
			return;
		}
		$referrer = (int) get_user_meta( $friend_id, '_moksafopoi_referred_by', true );
		if ( $referrer <= 0 ) {
			return;
		}
		// The same qualifying-order threshold as the first-purchase reward, on the amount actually paid.
		$min = (float) get_option( 'moksafopoi_referral_min_order', 0 );
		if ( $min > 0 && (float) $order->get_total() < $min ) {
			return; // Stays pending: a later, larger completed order can still qualify.
		}
		$problem = ReferralGuard::order_problem( $order, $referrer );
		if ( '' === $problem && self::affiliate_attributed( $order ) ) {
			$problem = 'affiliate';
		}
		if ( '' !== $problem ) {
			self::set_state( $friend_id, 'rejected', $problem );
			return;
		}

		$completed = $order->get_date_completed();
		$from      = $completed instanceof \WC_DateTime ? $completed->getTimestamp() : time();
		$due       = $from + self::hold_days() * DAY_IN_SECONDS;
		update_user_meta( $friend_id, self::META_ORDER, (int) $order->get_id() );
		update_user_meta( $friend_id, self::META_DUE, $due );
		self::set_state( $friend_id, 'holding' );
		self::schedule( $friend_id, (int) $order->get_id(), $due );
	}

	/**
	 * A friend attributed to a partner by Moksa Affiliate earns the referrer nothing here, so one
	 * friend never pays out twice.
	 */
	private static function affiliate_attributed( \WC_Order $order ): bool {
		if ( ! function_exists( 'moforaffiliate_attribution' ) ) {
			return false;
		}
		$attr = moforaffiliate_attribution( (int) $order->get_id() );
		return is_array( $attr ) && ! empty( $attr['kol_id'] );
	}

	private static function schedule( int $friend_id, int $order_id, int $when ): void {
		$args = array( $friend_id, $order_id );
		$when = max( time() + 60, $when );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::RELEASE_HOOK, $args, 'moksafopoi' );
			}
			as_schedule_single_action( $when, self::RELEASE_HOOK, $args, 'moksafopoi' );
			return;
		}
		wp_clear_scheduled_hook( self::RELEASE_HOOK, $args );
		wp_schedule_single_event( $when, self::RELEASE_HOOK, $args );
	}

	/**
	 * Ten minutes into the next calendar month, in UTC: the monthly limit counts UTC months, so a
	 * postponed payment must wake up after that month has really begun.
	 */
	public static function next_month_start(): int {
		$year  = (int) gmdate( 'Y' );
		$month = (int) gmdate( 'n' ) + 1;
		if ( $month > 12 ) {
			$month = 1;
			++$year;
		}
		return (int) gmmktime( 0, 10, 0, $month, 1, $year );
	}

	/* ------------------------------------------------------------------ release */

	/**
	 * The return period is over: pay the referrer when the order is still completed and nothing was
	 * refunded. The final checks and the payment run under the referrer's lock, the same lock a
	 * refund takes, so a refund landing at the same moment is either seen here or takes the payment back.
	 *
	 * @param int $friend_id
	 * @param int $order_id
	 */
	public static function release( $friend_id, $order_id ): void {
		$friend_id = (int) $friend_id;
		$order_id  = (int) $order_id;
		if ( $friend_id <= 0 || 'holding' !== (string) get_user_meta( $friend_id, self::META_STATE, true ) ) {
			return;
		}
		if ( (int) get_user_meta( $friend_id, self::META_ORDER, true ) !== $order_id ) {
			return;
		}
		$referrer = (int) get_user_meta( $friend_id, '_moksafopoi_referred_by', true );
		if ( $referrer <= 0 || ! get_userdata( $referrer ) || ! get_userdata( $friend_id ) ) {
			self::set_state( $friend_id, 'rejected', 'missing_user' );
			return;
		}
		if ( (int) get_user_meta( $referrer, '_moksafopoi_referred_by', true ) === $friend_id ) {
			self::set_state( $friend_id, 'rejected', 'mutual' );
			return;
		}
		$due = (int) get_user_meta( $friend_id, self::META_DUE, true );
		if ( $due > time() + 60 ) {
			self::schedule( $friend_id, $order_id, $due ); // Woken early: wait for the due time.
			return;
		}
		$reward = self::reward();
		if ( $reward <= 0 ) {
			// Switched off meanwhile: look again tomorrow, in case it is switched back on.
			self::schedule( $friend_id, $order_id, time() + DAY_IN_SECONDS );
			return;
		}

		$result = UserLock::with(
			$referrer,
			static function () use ( $referrer, $friend_id, $order_id, $reward ): string {
				wp_cache_delete( $friend_id, 'user_meta' );
				if ( 'holding' !== (string) get_user_meta( $friend_id, self::META_STATE, true ) ) {
					return 'gone';
				}
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof \WC_Order || 'completed' !== $order->get_status() || (float) $order->get_total_refunded() > 0 ) {
					return 'refunded';
				}
				if ( ! EarnThrottle::allow( $referrer, self::SOURCE, self::cap(), 'month' ) ) {
					return 'over_cap';
				}
				$booked = Ledger::record_once(
					$referrer,
					$reward,
					'earn',
					self::SOURCE,
					self::ref( $friend_id ),
					array(
						'order_id' => $order_id,
						'note'     => __( 'Referral sign-up reward', 'moksa-points-for-woocommerce' ),
						'meta'     => array( 'friend_id' => $friend_id ),
					)
				);
				if ( ! $booked && null === LedgerStore::row_for_ref( $referrer, self::SOURCE, self::ref( $friend_id ) ) ) {
					return 'not_credited'; // Refused by an earning exclusion or the total earning cap.
				}
				self::set_state( $friend_id, 'granted' );
				return 'granted';
			}
		);

		if ( $result instanceof \WP_Error ) {
			self::schedule( $friend_id, $order_id, time() + HOUR_IN_SECONDS ); // Lock busy: try again later.
			return;
		}
		switch ( $result ) {
			case 'refunded':
			case 'not_credited':
				self::set_state( $friend_id, 'rejected', $result );
				return;
			case 'over_cap':
				$postponed = (int) get_user_meta( $friend_id, self::META_TRIES, true ) + 1;
				if ( $postponed > self::MAX_POSTPONE ) {
					self::set_state( $friend_id, 'capped', 'monthly_cap' );
					return;
				}
				update_user_meta( $friend_id, self::META_TRIES, $postponed );
				$next = self::next_month_start();
				update_user_meta( $friend_id, self::META_DUE, $next );
				self::schedule( $friend_id, $order_id, $next );
				return;
			case 'granted':
				/**
				 * The referrer was paid the sign-up reward for a friend.
				 *
				 * @param int $referrer
				 * @param int $friend_id
				 * @param int $order_id
				 */
				do_action( 'moksafopoi_referral_signup_rewarded', $referrer, $friend_id, $order_id );
				return;
		}
	}

	/* ------------------------------------------------------------------ cancellation / refund */

	/** @param int $order_id */
	public static function on_order_reversed( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$friend_id = (int) $order->get_customer_id();
		if ( $friend_id <= 0 || (int) get_user_meta( $friend_id, self::META_ORDER, true ) !== (int) $order->get_id() ) {
			return;
		}
		$referrer = (int) get_user_meta( $friend_id, '_moksafopoi_referred_by', true );
		if ( $referrer <= 0 ) {
			return;
		}
		UserLock::with(
			$referrer,
			static function () use ( $referrer, $friend_id, $order ): void {
				wp_cache_delete( $friend_id, 'user_meta' );
				$state = (string) get_user_meta( $friend_id, self::META_STATE, true );
				if ( 'holding' === $state ) {
					self::set_state( $friend_id, 'rejected', 'refunded' );
					return;
				}
				if ( 'granted' !== $state ) {
					return;
				}
				$granted = LedgerStore::granted_for_ref( $referrer, self::SOURCE, self::ref( $friend_id ) );
				if ( $granted > 0 ) {
					Ledger::record_once(
						$referrer,
						-$granted,
						'earn_clawback',
						self::SOURCE_REVERSE,
						'refsignup_reverse:' . (int) $order->get_id() . ':' . $friend_id,
						array(
							'order_id' => (int) $order->get_id(),
							'note'     => __( 'Claw back referral sign-up reward on refund', 'moksa-points-for-woocommerce' ),
							'meta'     => array( 'friend_id' => $friend_id ),
						)
					);
				}
				self::set_state( $friend_id, 'rejected', 'refunded' );
			}
		);
	}

	/* ------------------------------------------------------------------ state + referrer list */

	public static function set_state( int $friend_id, string $state, string $reason = '' ): void {
		update_user_meta( $friend_id, self::META_STATE, $state );
		if ( '' !== $reason ) {
			update_user_meta( $friend_id, self::META_REASON, sanitize_key( $reason ) );
		}
	}

	/** One row per friend on the referrer (an insert, so concurrent registrations never collide). */
	private static function add_friend( int $referrer, int $friend_id ): void {
		$ids = self::friend_ids( $referrer );
		if ( in_array( $friend_id, $ids, true ) || count( $ids ) >= self::FRIENDS_MAX ) {
			return;
		}
		add_user_meta( $referrer, self::META_FRIENDS, $friend_id );
	}

	/** Remove a friend from a referrer's list (personal-data erasure). */
	public static function remove_friend( int $referrer, int $friend_id ): void {
		delete_user_meta( $referrer, self::META_FRIENDS, $friend_id );
	}

	/**
	 * A referrer's friend ids, newest first.
	 *
	 * @return array<int,int>
	 */
	public static function friend_ids( int $referrer ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) get_user_meta( $referrer, self::META_FRIENDS, false ) ) ) ) );
		rsort( $ids );
		return $ids;
	}

	/**
	 * A referrer's friends with registration time, state and expected payment, newest first. Users
	 * and their meta are loaded in two queries for the whole page.
	 *
	 * @return array<int,array{t:int,s:string,d:int}>
	 */
	public static function friends( int $referrer, int $limit = 0 ): array {
		$ids = self::friend_ids( $referrer );
		if ( $limit > 0 ) {
			$ids = array_slice( $ids, 0, $limit );
		}
		if ( array() === $ids ) {
			return array();
		}
		cache_users( $ids );
		$out = array();
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$state    = sanitize_key( (string) get_user_meta( $id, self::META_STATE, true ) );
			$out[ $id ] = array(
				't' => (int) strtotime( (string) $user->user_registered . ' UTC' ),
				's' => $state,
				'd' => 'holding' === $state ? (int) get_user_meta( $id, self::META_DUE, true ) : 0,
			);
		}
		return $out;
	}

	/** The friends table for the referral block: dates and states only, never names. */
	public static function friends_html( int $referrer ): string {
		if ( self::reward() <= 0 ) {
			return '';
		}
		$total = count( self::friend_ids( $referrer ) );
		if ( 0 === $total ) {
			return '';
		}
		$granted = LedgerStore::count_positive_since( $referrer, self::SOURCE, LedgerStore::MIN_DATETIME );
		$out     = '<div class="moksafopoi-referral__friends">';
		$out    .= '<p>' . esc_html(
			sprintf(
				/* translators: 1: friends registered, 2: friends whose reward was paid. */
				__( 'Friends registered: %1$d · Rewards paid: %2$d', 'moksa-points-for-woocommerce' ),
				$total,
				$granted
			)
		) . '</p>';
		$out   .= '<table class="shop_table"><thead><tr><th>' . esc_html__( 'Registered', 'moksa-points-for-woocommerce' ) . '</th><th>' . esc_html__( 'Status', 'moksa-points-for-woocommerce' ) . '</th></tr></thead><tbody>';
		$format = (string) get_option( 'date_format', 'Y-m-d' );
		foreach ( self::friends( $referrer, 50 ) as $row ) {
			$out .= '<tr><td>' . esc_html( $row['t'] > 0 ? wp_date( $format, $row['t'] ) : '—' ) . '</td><td>' . esc_html( self::state_label( $row['s'], $row['d'] ) ) . '</td></tr>';
		}
		$out .= '</tbody></table></div>';
		return $out;
	}

	private static function state_label( string $state, int $due ): string {
		switch ( $state ) {
			case 'pending':
				return __( 'Waiting for the friend\'s first completed order', 'moksa-points-for-woocommerce' );
			case 'holding':
				return sprintf(
					/* translators: %s: date the reward is expected. */
					__( 'In the return period, expected %s', 'moksa-points-for-woocommerce' ),
					$due > 0 ? wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $due ) : '—'
				);
			case 'granted':
				return __( 'Reward paid', 'moksa-points-for-woocommerce' );
		}
		return __( 'Not eligible', 'moksa-points-for-woocommerce' );
	}

	private function __construct() {}
}
