<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\Referral;

use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Api;
use Moksafopoi\Support\Input;
use Moksafopoi\Modules\AbstractModule;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\EarnThrottle;
use Moksafopoi\Support\RefCodeIndex;
use Moksafopoi\Support\Schema;
use Moksafopoi\Support\ReferralGuard;

defined( 'ABSPATH' ) || exit;

/**
 * 推薦好友得點 — the myCred / WP-Swings "refer a friend, both earn" loop the points plugin lacked (the
 * casual customer-to-customer viral primitive, distinct from moforaffiliate's KOL commission lane). Each
 * member gets a referral link `?mfp_ref=<code>`; a friend who lands, registers and then makes a qualifying
 * first purchase earns the referrer (and optionally the friend) points — once per friend, idempotently,
 * capped per period so it cannot be farmed. Bound to user-meta only (NO CPT). moforaffiliate/moforcoupon
 * are untouched; this is points-only and self-contained.
 */
final class Module extends AbstractModule {

	public const COOKIE          = 'moksafopoi_ref';
	public const META_CODE       = '_moksafopoi_ref_code';
	private const META_REFERRED  = '_moksafopoi_referred_by';
	private const META_REWARDED  = '_moksafopoi_referral_rewarded';
	/** Why this friend's purchase earns no referral reward (same address, browser, e-mail or contact). */
	private const META_FLAG      = '_moksafopoi_referral_flag';
	private const SHORTCODE      = 'moksafopoi_referral';

	public function slug(): string {
		return 'referral';
	}

	public function label(): string {
		return __( 'Refer a friend to earn points', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'earn';
	}

	public function tagline(): string {
		return __( 'Members refer friends with a dedicated link; after a friend completes their first purchase, both sides earn points (once per friend, with an optional cap). Shortcode [moksafopoi_referral].', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		// Remembers members' addresses and browsers, which the referral checks compare against.
		ReferralGuard::register();
		add_action( 'init', array( self::class, 'maybe_set_cookie' ) );
		add_action( 'user_register', array( self::class, 'on_register' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'on_order_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_order_paid' ) );
		// Claw back the REFERRER reward when the qualifying order is cancelled/refunded. The
		// friend-side reward carries order_id + the order's customer, so the Refund module claws it;
		// the referrer is a different user and is reversed here.
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'reverse_referrer' ) );
		add_action( 'woocommerce_order_status_refunded', array( self::class, 'reverse_referrer' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		add_shortcode( self::SHORTCODE, array( self::class, 'render' ) );

		// Sign-up reward for the referrer (pending until the friend's first order is past its return period).
		SignupReward::register();
	}

	/**
	 * The referrer the order's reward was booked for: read from the ledger, so a later change of the
	 * order's customer does not move the settlement to someone else (0 when the order earned none).
	 */
	private static function rewarded_referrer( \WC_Order $order ): int {
		return LedgerStore::member_for_order_source( (int) $order->get_id(), 'referral' );
	}

	/**
	 * Take back the referrer's reward for a cancelled or refunded order. Only the order that earned the
	 * reward takes it back. Books the full reversal even if it drives the referrer negative — a reward
	 * tied to a refunded order cannot be kept. What is still owed is read from the ledger under the
	 * referrer's lock, so a reward given back when the order became active again is taken again by a
	 * later cancellation, and a replay takes nothing.
	 *
	 * @param int $order_id
	 */
	public static function reverse_referrer( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$referrer = self::rewarded_referrer( $order );
		if ( $referrer <= 0 ) {
			return;
		}
		$id   = (int) $order->get_id();
		$work = static function () use ( $referrer, $id ): void {
			$granted = LedgerStore::sum_for_order_source( $referrer, $id, 'referral' );
			$taken   = -LedgerStore::sum_for_order_source( $referrer, $id, 'referral_reverse' );
			if ( $granted - $taken <= 0 ) {
				return;
			}
			$round = LedgerStore::count_ref_prefix( $referrer, 'referral_reverse', 'referral_restore:' . $id . ':' );
			Ledger::record_once(
				$referrer,
				-( $granted - $taken ),
				'earn_clawback',
				'referral_reverse',
				'referral_reverse:' . $id . ( $round > 0 ? ':r' . $round : '' ),
				array(
					'order_id' => $id,
					'note'     => __( 'Claw back referral reward on refund', 'moksa-points-for-woocommerce' ),
				)
			);
		};
		// The referrer stayed busy: nothing is written now; the settlement runs again later.
		if ( \Moksafopoi\Support\UserLock::with( $referrer, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'reverse_referrer' ), array( $id ), array( $order->get_status() ) );
		}
	}

	/**
	 * The rewarded order paid for again after a cancellation gives the referrer the reward back, unless
	 * its money was refunded in full.
	 *
	 * @param int    $order_id
	 * @param string $from
	 * @param string $to
	 */
	public static function on_status_changed( $order_id, $from = '', $to = '' ): void {
		// Given back once the order is paid for again (processing or completed), whichever way it got
		// there; the ledger says what a cancellation took.
		if ( ! in_array( $to, array( 'processing', 'completed' ), true ) || $from === $to ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || \Moksafopoi\Support\RefundShare::fraction( $order ) >= 0.999 ) {
			return;
		}
		$referrer = self::rewarded_referrer( $order );
		if ( $referrer <= 0 ) {
			return;
		}
		$id   = (int) $order->get_id();
		$work = static function () use ( $referrer, $id ): void {
			$taken = -LedgerStore::sum_for_order_source( $referrer, $id, 'referral_reverse' );
			if ( $taken <= 0 ) {
				return;
			}
			$next = LedgerStore::count_ref_prefix( $referrer, 'referral_reverse', 'referral_restore:' . $id . ':' ) + 1;
			Ledger::record_once(
				$referrer,
				$taken,
				'earn_clawback',
				'referral_reverse',
				'referral_restore:' . $id . ':' . $next,
				array(
					'order_id' => $id,
					'note'     => __( 'Referral reward given back: the cancelled order is active again', 'moksa-points-for-woocommerce' ),
				)
			);
		};
		// The referrer stayed busy: nothing is written now; the settlement runs again later.
		if ( \Moksafopoi\Support\UserLock::with( $referrer, $work ) instanceof \WP_Error ) {
			\Moksafopoi\Support\SettleRetry::later( array( self::class, 'on_status_changed' ), array( $id, $from, $to ), array( $order->get_status() ) );
		}
	}

	/* ------------------------------------------------------------------ code */

	/** A member's referral code, generated + stored on first use. */
	public static function code_for( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$code = (string) get_user_meta( $user_id, self::META_CODE, true );
		if ( '' !== $code ) {
			return $code;
		}
		// Short, non-sequential, collision-checked.
		do {
			$code = strtolower( wp_generate_password( 8, false ) );
		} while ( null !== self::resolve_code( $code ) );
		update_user_meta( $user_id, self::META_CODE, $code );
		RefCodeIndex::index( $user_id, $code );
		return $code;
	}

	/** Resolve a referral code to its owner user id, or null. */
	public static function resolve_code( string $code ): ?int {
		$code = strtolower( trim( $code ) );
		if ( '' === $code ) {
			return null;
		}
		return RefCodeIndex::lookup( $code );
	}

	/** The full referral URL for a member. */
	public static function link_for( int $user_id ): string {
		$code = self::code_for( $user_id );
		return '' !== $code ? add_query_arg( 'mfp_ref', $code, home_url( '/' ) ) : '';
	}

	/* ------------------------------------------------------------------ capture + bind */

	/** Seed the referral cookie when a valid `?mfp_ref=<code>` lands (guests only — a member has an account). */
	public static function maybe_set_cookie(): void {
		if ( is_admin() ) {
			return;
		}
		// 公開的推薦連結參數，只用來種 cookie，不改任何資料。
		$raw = sanitize_text_field( Input::get( 'mfp_ref' ) );
		$code = strtolower( trim( $raw ) );
		if ( '' === $code || is_user_logged_in() ) {
			return;
		}
		if ( null === self::resolve_code( $code ) ) {
			return; // only for a real code.
		}
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				$code,
				array(
					'expires'  => time() + 30 * DAY_IN_SECONDS,
					'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
					'domain'   => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		$_COOKIE[ self::COOKIE ] = $code;
	}

	/** On registration, bind the new user to the referrer from the cookie (first-touch, never overwritten). */
	public static function on_register( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$code = isset( $_COOKIE[ self::COOKIE ] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) ) : '';
		if ( '' === $code ) {
			return;
		}
		$referrer = self::resolve_code( $code );
		if ( null === $referrer || $referrer === $user_id ) {
			return; // no self-referral.
		}
		if ( '' !== (string) get_user_meta( $user_id, self::META_REFERRED, true ) ) {
			return; // already bound.
		}
		update_user_meta( $user_id, self::META_REFERRED, $referrer );
		// Checked now, while the request still carries the new member's address and browser.
		$problem = ReferralGuard::registration_problem( $user_id, $referrer );
		if ( '' !== $problem ) {
			update_user_meta( $user_id, self::META_FLAG, $problem );
		}
	}

	/* ------------------------------------------------------------------ reward */

	/** Reward the referrer (and optionally the friend) when a referred friend makes a qualifying purchase. */
	public static function on_order_paid( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$friend_id = (int) $order->get_customer_id();
		if ( $friend_id <= 0 ) {
			return;
		}
		if ( '' !== (string) get_user_meta( $friend_id, self::META_REWARDED, true ) ) {
			return; // this friend already triggered a referral reward.
		}
		$referrer = (int) get_user_meta( $friend_id, self::META_REFERRED, true );
		if ( $referrer <= 0 || $referrer === $friend_id ) {
			return;
		}

			// Block mutual (A<->B) referral farming: if this buyer is the referrer's OWN referrer,
			// the pair are referring each other, so neither side may be rewarded.
		if ( (int) get_user_meta( $referrer, self::META_REFERRED, true ) === $friend_id ) {
			return;
		}

		// Qualifying order threshold — on the amount actually paid (post-discount), so a large coupon
		// cannot make a near-zero order "qualify".
		$min = (float) get_option( 'moksafopoi_referral_min_order', 0 );
		if ( $min > 0 && (float) $order->get_total() < $min ) {
			return;
		}

		// The same checks as the sign-up reward: a friend who registered from the referrer's address or
		// browser, with a throwaway e-mail, or who orders with the referrer's own contact details earns
		// neither side anything.
		$problem = (string) get_user_meta( $friend_id, self::META_FLAG, true );
		if ( '' === $problem ) {
			// The e-mail checks need no request, so they also cover accounts not made through sign-up.
			$friend   = get_userdata( $friend_id );
			$ref_user = get_userdata( $referrer );
			$email    = $friend instanceof \WP_User ? (string) $friend->user_email : '';
			if ( '' !== $email && ReferralGuard::disposable( $email ) ) {
				$problem = 'disposable_email';
			} elseif ( '' !== $email && $ref_user instanceof \WP_User && ReferralGuard::normalise_email( $email ) === ReferralGuard::normalise_email( (string) $ref_user->user_email ) ) {
				$problem = 'same_email';
			} else {
				$problem = ReferralGuard::order_problem( $order, $referrer );
			}
			if ( '' !== $problem ) {
				update_user_meta( $friend_id, self::META_FLAG, $problem );
			}
		}
		if ( '' !== $problem ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: short reason code. */
					__( 'No referral reward for this purchase (%s).', 'moksa-points-for-woocommerce' ),
					$problem
				)
			);
			update_user_meta( $friend_id, self::META_REWARDED, 'rejected' );
			return;
		}

		// Per-period cap on how many referrals a referrer may be rewarded for.
		$cap    = (int) get_option( 'moksafopoi_referral_cap', 0 );
		$period = (string) get_option( 'moksafopoi_referral_cap_period', 'all' );
		if ( $cap > 0 && ! EarnThrottle::allow( $referrer, 'referral', $cap, $period ) ) {
			return; // over cap — retry on a later order (no sentinel set), or simply not rewarded.
		}

		$referrer_reward = (int) get_option( 'moksafopoi_referral_reward', 0 );
		$friend_reward   = (int) get_option( 'moksafopoi_referral_friend_reward', 0 );

		$did = false;
		if ( $referrer_reward > 0 ) {
			$did = Ledger::record_once(
				$referrer,
				$referrer_reward,
				'earn',
				'referral',
				'referral_' . $friend_id,
				array(
					'order_id' => $order_id,
					'note'     => __( 'Referral reward', 'moksa-points-for-woocommerce' ),
					'meta'     => array(
						'friend_id' => $friend_id,
						'order_id' => $order_id,
					),
				)
			) || $did;
		}
		if ( $friend_reward > 0 ) {
			$did = Ledger::record_once(
				$friend_id,
				$friend_reward,
				'earn',
				'referral_friend',
				'referralfriend_' . $friend_id,
				array(
					'order_id' => $order_id,
					'note'     => __( 'Referred friend reward', 'moksa-points-for-woocommerce' ),
					'meta'     => array(
						'referrer_id' => $referrer,
						'order_id' => $order_id,
					),
				)
			) || $did;
		}

		if ( $did || ( 0 === $referrer_reward && 0 === $friend_reward ) ) {
			update_user_meta( $friend_id, self::META_REWARDED, (string) time() );
			do_action( 'moksafopoi_referral_rewarded', $referrer, $friend_id, $order_id );
		}
	}

	/** Count of friends a referrer has successfully brought in (rewarded). */
	public static function referral_count( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		return LedgerStore::count_positive_since( $user_id, 'referral', LedgerStore::MIN_DATETIME );
	}

	/* ------------------------------------------------------------------ shortcode */

	/** `[moksafopoi_referral]` — the member's referral link + copy button + how many friends they've earned from. */
	public static function render(): string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return '<div class="moksafopoi-referral"><p>' . esc_html__( 'Please log in first to get your referral link.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		}
		$link  = self::link_for( $user_id );
		$count = self::referral_count( $user_id );
		$reward = (int) get_option( 'moksafopoi_referral_reward', 0 );

		$out  = '<div class="moksafopoi-referral">';
		$out .= '<p><strong>' . esc_html__( 'Your dedicated referral link', 'moksa-points-for-woocommerce' ) . '</strong></p>';
		$out .= '<p><input type="text" readonly value="' . esc_attr( $link ) . '" onclick="this.select()" style="width:100%;max-width:420px"></p>';
		if ( $reward > 0 ) {
			$out .= '<p>' . esc_html(
				sprintf(
					/* translators: %d: points reward. */
					__( 'When a friend registers through this link and completes their first purchase, you earn %d point(s).', 'moksa-points-for-woocommerce' ),
					$reward
				)
			) . '</p>';
		}
		$out .= '<p>' . esc_html(
			sprintf(
				/* translators: %d: number of referred friends. */
				__( 'Friends successfully referred: %d', 'moksa-points-for-woocommerce' ),
				$count
			)
		) . '</p>';
		$signup = SignupReward::reward();
		if ( $signup > 0 ) {
			$out .= '<p>' . esc_html(
				sprintf(
					/* translators: 1: points reward, 2: number of days. */
					__( 'When a friend registers through this link you earn %1$d point(s), paid after their first order is delivered and the %2$d-day return period has passed.', 'moksa-points-for-woocommerce' ),
					$signup,
					SignupReward::hold_days()
				)
			) . '</p>';
		}
		$out .= SignupReward::friends_html( $user_id );
		$out .= '</div>';
		return $out;
	}
}
