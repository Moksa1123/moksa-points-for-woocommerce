<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\MyAccount;

use Moksafopoi\Support\RewardStore;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Api;
use Moksafopoi\Support\Input;
use Moksafopoi\Support\ImageField;
use Moksafopoi\Support\Label;

defined( 'ABSPATH' ) || exit;

/**
 * The "My points" WooCommerce My Account endpoint: registers the rewrite endpoint + menu item
 * and renders the logged-in customer's points / store-credit balance (a hero card) followed
 * by their paginated ledger history as TW-formatted rows.
 *
 * All dynamic output is escaped; styling is enqueued (never echoed as <style>), gated to
 * is_account_page() with filemtime() cache-busting — the proven moforcoupon pattern.
 */
final class Endpoint {

	/** Endpoint + menu-item key (also the URL segment under /my-account/). */
	public const SLUG = 'my-points';

	/** Page-size for the history list. */
	private const PER_PAGE = 12;

	/** Asset handle for the account-page card CSS. */
	private const HANDLE = 'moksafopoi-card';

	/** Script that turns the panels into tabs (no file: an inline script on an empty handle). */
	private const TABS_HANDLE = 'moksafopoi-account-tabs';

	public static function add_endpoint(): void {
		add_rewrite_endpoint( self::SLUG, EP_ROOT | EP_PAGES );
	}

	/**
	 * Insert "My points" just before the logout link.
	 *
	 * @param array<string,string> $items
	 * @return array<string,string>
	 */
	public static function add_menu_item( array $items ): array {
		$out = array();
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key && ! isset( $out[ self::SLUG ] ) ) {
				$out[ self::SLUG ] = __( 'My points', 'moksa-points-for-woocommerce' );
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::SLUG ] ) ) {
			$out[ self::SLUG ] = __( 'My points', 'moksa-points-for-woocommerce' );
		}
		return $out;
	}

	/** Render the hero balance card + paginated history inside the account content area. */
	public static function render(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			echo '<p>' . esc_html__( 'Please log in to view your points.', 'moksa-points-for-woocommerce' ) . '</p>';
			return;
		}

		$points = Api::get_points( $user_id );
		$credit = Api::get_balance( $user_id );
		$tier   = self::tier_status( $user_id );

		// The tier colour is set on the wrapper so the summary, the progress bar and the tier card share it.
		$color = null !== $tier && is_array( $tier['tier'] ) ? ImageField::color( $tier['tier']['color'] ?? '' ) : '';
		echo '<div class="moksafopoi-account' . ( null !== $tier ? ' has-tier-summary' : '' ) . '"'
			. ( '' !== $color ? ' style="' . esc_attr( '--moksafopoi-accent:' . $color ) . '"' : '' ) . '>';

		self::render_notice( $user_id );
		self::render_hero( $user_id, $points, $credit, $tier );

		// The plugin's own blocks that hang on the hook below go into the tabs instead; anything else
		// on the hook (the shop's account message, other plugins) still prints right after the summary.
		$quests = self::take( array( \Moksafopoi\Modules\Quests\Module::class, 'render_account' ) );
		$howto  = self::take( array( \Moksafopoi\Modules\Engage\HowToEarn::class, 'render_account' ) );
		$share  = self::take( array( \Moksafopoi\Modules\Engage\Share::class, 'render_account' ) );
		$ladder = self::take( array( \Moksafopoi\Modules\TierLadder\Module::class, 'render_account' ) );

		/**
		 * Fires right after the balance hero on the「我的點數」page. The Display layer hangs the
		 * optional 顯示客製化 account message here (moksafopoi_disp_account_msg); other code may too.
		 *
		 * @param int $points The member's current points balance.
		 */
		do_action( 'moksafopoi_after_account_hero', $points );

		$panels = array(
			'rewards' => array(
				__( 'Use points', 'moksa-points-for-woocommerce' ),
				self::capture(
					static function () use ( $user_id, $points ): void {
						self::render_rewards( $user_id, $points );
						RedeemCode::render( $user_id );
					}
				),
			),
			'history' => array(
				__( 'History', 'moksa-points-for-woocommerce' ),
				self::capture(
					static function () use ( $user_id ): void {
						self::render_history( $user_id );
						self::render_legacy_history( $user_id );
					}
				),
			),
			'earn'    => array(
				__( 'Ways to earn', 'moksa-points-for-woocommerce' ),
				self::capture(
					static function () use ( $quests, $howto ): void {
						self::render_ratio_summary();
						echo wp_kses( $quests . $howto, self::allowed_html() );
					}
				),
			),
			'status'  => array(
				__( 'Tier & badges', 'moksa-points-for-woocommerce' ),
				self::capture(
					static function () use ( $user_id, $ladder, $share ): void {
						echo wp_kses( $ladder, self::allowed_html() );
						self::render_badges( $user_id );
						echo wp_kses( $share, self::allowed_html() );
					}
				),
			),
		);
		self::render_tabs( array_filter( $panels, static fn( array $p ): bool => '' !== trim( $p[1] ) ) );

		echo '</div>';
	}

	/**
	 * Run one of the plugin's own callbacks on the after-hero hook here instead, and return what it
	 * printed ('' when it is not hooked, because its module is off).
	 *
	 * @param array{0:class-string,1:string} $callback
	 */
	private static function take( array $callback ): string {
		$priority = has_action( 'moksafopoi_after_account_hero', $callback );
		if ( false === $priority ) {
			return '';
		}
		remove_action( 'moksafopoi_after_account_hero', $callback, (int) $priority );
		return self::capture(
			static function () use ( $callback ): void {
				call_user_func( $callback );
			}
		);
	}

	/**
	 * Post HTML plus the form fields the page's blocks print (redeem buttons, the code form).
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function allowed_html(): array {
		return \Moksafopoi\Modules\Blocks\Module::allowed_html();
	}

	/** What a renderer prints, as a string. */
	private static function capture( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	/**
	 * The panels under the summary. With scripts on they become tabs (the first open, or the one named in
	 * the address after #); without scripts every panel shows in turn under its own heading.
	 *
	 * @param array<string,array{0:string,1:string}> $panels key => [ label, html ]
	 */
	private static function render_tabs( array $panels ): void {
		if ( array() === $panels ) {
			return;
		}
		$tabbed = count( $panels ) > 1;
		if ( $tabbed ) {
			wp_enqueue_script( self::TABS_HANDLE );
			echo '<div class="moksafopoi-tabs" role="tablist" aria-label="' . esc_attr__( 'My points sections', 'moksa-points-for-woocommerce' ) . '" hidden>';
			$first = true;
			foreach ( $panels as $key => $panel ) {
				echo '<button type="button" class="moksafopoi-tabs__tab" role="tab" id="' . esc_attr( 'moksafopoi-tab-' . $key ) . '"'
					. ' aria-controls="' . esc_attr( 'moksafopoi-panel-' . $key ) . '" aria-selected="' . ( $first ? 'true' : 'false' ) . '"'
					. ( $first ? '' : ' tabindex="-1"' ) . '>' . esc_html( $panel[0] ) . '</button>';
				$first = false;
			}
			echo '</div>';
		}
		foreach ( $panels as $key => $panel ) {
			echo '<section class="moksafopoi-panel" id="' . esc_attr( 'moksafopoi-panel-' . $key ) . '"'
				. ( $tabbed ? ' role="tabpanel" aria-labelledby="' . esc_attr( 'moksafopoi-tab-' . $key ) . '"' : '' ) . '>';
			echo '<h3 class="moksafopoi-panel__title">' . esc_html( $panel[0] ) . '</h3>';
			echo wp_kses( $panel[1], self::allowed_html() );
			echo '</section>';
		}
	}

	/**
	 * The member's rank on the all-time leaderboard, or 0 when the Leaderboard module is off or the
	 * member does not rank. Uses the bounded rank query, never a full-table scan.
	 */
	private static function rank( int $user_id ): int {
		if ( ! self::module_on( 'leaderboard' ) || ! class_exists( \Moksafopoi\Modules\Leaderboard\Module::class ) ) {
			return 0;
		}
		return max( 0, (int) \Moksafopoi\Modules\Leaderboard\Module::rank_for_user( $user_id, 'all' ) );
	}

	/**
	 * Tier status for the summary card, or null when the tier module is off or there is no ladder.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function tier_status( int $user_id ): ?array {
		if ( ! self::module_on( 'tierladder' ) ) {
			return null;
		}
		$status = \Moksafopoi\Support\Tiers::status( $user_id );
		if ( null === $status || ( null === $status['tier'] && null === $status['next'] ) ) {
			return null;
		}
		return $status;
	}

	/**
	 * Earned achievement badges + the next badge's progress. Only when the Badges module is on.
	 */
	private static function render_badges( int $user_id ): void {
		if ( ! self::module_on( 'badges' ) || ! class_exists( \Moksafopoi\Modules\Badges\Module::class ) ) {
			return;
		}
		$badges_class = \Moksafopoi\Modules\Badges\Module::class;

		$earned = $badges_class::earned_badges( $user_id );
		$next   = $badges_class::next_badge( $user_id );

		if ( array() === $earned && null === $next ) {
			return; // No ladder configured / nothing to show.
		}

		echo '<section class="moksafopoi-badges moksafopoi-card">';
		echo '<h3 class="moksafopoi-section__title moksafopoi-badges__title">' . esc_html__( 'My achievement badges', 'moksa-points-for-woocommerce' ) . '</h3>';

		if ( array() === $earned ) {
			echo '<p class="moksafopoi-badges__empty">' . esc_html__( 'No badges earned yet — keep earning points to unlock them!', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			echo '<ul class="moksafopoi-badges__list">';
			$image_ids = array_values( array_filter( array_map( 'intval', array_column( $earned, 'image_id' ) ) ) );
			if ( array() !== $image_ids ) {
				_prime_post_caches( $image_ids, false, true );
			}
			foreach ( $earned as $badge ) {
				$icon  = (string) ( $badge['icon'] ?? '' );
				$label = (string) ( $badge['label'] ?? '' );
				$image = ImageField::html( (int) ( $badge['image_id'] ?? 0 ), $label, 'moksafopoi-badge__img' );
				echo '<li class="moksafopoi-badge">';
				if ( '' !== $image ) {
					echo wp_kses_post( $image ) . ' ';
				} elseif ( '' !== $icon ) {
					echo '<span class="moksafopoi-badge__icon">' . esc_html( $icon ) . '</span> ';
				}
				echo '<span class="moksafopoi-badge__label">' . esc_html( $label ) . '</span>';
				echo '</li>';
			}
			echo '</ul>';
		}

		if ( null !== $next ) {
			$badge = $next['badge'];
			$icon  = (string) ( $badge['icon'] ?? '' );
			$label = (string) ( $badge['label'] ?? '' );
			echo '<p class="moksafopoi-badges__next">' . esc_html(
				sprintf(
					/* translators: 1: next badge name (with icon), 2: points still needed. */
					__( '%2$s to go until the next badge "%1$s"', 'moksa-points-for-woocommerce' ),
					trim( $icon . ' ' . $label ),
					self::points_label( (int) $next['remaining'] )
				)
			) . '</p>';
		}

		echo '</section>';
	}

	/** Whether a sibling module's enable option is on (without coupling to ModuleRegistry). */
	private static function module_on( string $key ): bool {
		return 'yes' === get_option( 'moksafopoi_' . $key . '_enabled', 'no' );
	}

	/**
	 * "最近到期" line: the soonest batch of the member's still-held points to expire and its date.
	 * Only rendered when an expiry mechanism is active (moksafopoi_points_expire_months > 0) and
	 * the member actually has future-expiring points. The figure is capped at the current balance so
	 * we never claim more will expire than they hold.
	 */
	private static function render_next_expiry( int $user_id, int $points ): void {
		if ( (int) get_option( 'moksafopoi_points_expire_months', 0 ) <= 0 || $points <= 0 ) {
			return; // Expiry disabled or nothing to expire.
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// Soonest future expiry for this member + how many points expire on (or before) that date.
		$next = LedgerStore::next_expiry( $user_id, $now );
		if ( '' === $next ) {
			return;
		}

		$expiring = min( $points, LedgerStore::expiring_for_user( $user_id, $now, $next ) );
		if ( $expiring <= 0 ) {
			return;
		}

		echo '<p class="moksafopoi-alert moksafopoi-next-expiry">' . esc_html(
			sprintf(
				/* translators: 1: points amount (e.g. "300 點"), 2: expiry date (e.g. "2026-07-14"). */
				__( 'Expiring soon: %1$s will expire on %2$s', 'moksa-points-for-woocommerce' ),
				self::points_label( $expiring ),
				self::format_date( $next )
			)
		) . '</p>';
	}

	/**
	 * Plain-language "how points work" summary so a member understands the earn / redeem ratios
	 * (e.g.「消費 NT$1 得 1 點」「100 點 = NT$1」「滿 100 點可折」). All values are options, read
	 * directly (no dependency on the CheckoutRedeem module being on).
	 */
	private static function render_ratio_summary(): void {
		$per_currency = \Moksafopoi\Support\Rates::earn_rate();
		$redeem_rate  = \Moksafopoi\Support\Rates::redeem_rate();
		$min_points   = max( 0, (int) get_option( 'moksafopoi_redeem_min_points', 100 ) );

		$earn_text = sprintf(
			/* translators: 1: points earned per NT$1 spent (number); 2: the points unit, e.g.「點」. */
			__( 'Earn %1$s %2$s per NT$1 spent', 'moksa-points-for-woocommerce' ),
			self::trim_number( $per_currency ),
			\Moksafopoi\Support\Label::unit()
		);
		$redeem_text = sprintf(
			/* translators: 1: points required to redeem NT$1 (with unit, e.g.「100 點」). */
			__( '%s = NT$1', 'moksa-points-for-woocommerce' ),
			self::points_label( $redeem_rate )
		);

		echo '<section class="moksafopoi-ratio">';
		echo '<h3 class="moksafopoi-section__title moksafopoi-ratio__title">' . esc_html__( 'Earning / redemption rate', 'moksa-points-for-woocommerce' ) . '</h3>';
		echo '<ul class="moksafopoi-ratio__list">';
		echo '<li>' . esc_html( $earn_text ) . '</li>';
		echo '<li>' . esc_html( $redeem_text ) . '</li>';
		if ( $min_points > 0 ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: %s: minimum points (with unit) needed to start redeeming, e.g.「100 點」. */
					__( 'Reach %s to redeem at checkout', 'moksa-points-for-woocommerce' ),
					self::points_label( $min_points )
				)
			) . '</li>';
		}
		echo '</ul>';
		echo '</section>';
	}

	/** Drop a trailing ".00" so an integer rate reads cleanly while decimals survive. */
	private static function trim_number( float $value ): string {
		if ( floor( $value ) === $value ) {
			return number_format( (int) $value );
		}
		return rtrim( rtrim( number_format( $value, 2 ), '0' ), '.' );
	}

	/** One-shot redeem result notice (set by handle_redeem, stored per user transient). */
	private static function render_notice( int $user_id ): void {
		$key    = 'moksafopoi_redeem_notice_' . $user_id;
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$is_err = ! empty( $notice['error'] );
		echo '<div class="woocommerce-message' . ( $is_err ? ' woocommerce-error' : '' ) . '" role="alert">'
			. esc_html( (string) ( $notice['message'] ?? '' ) ) . '</div>';
	}

	/** Reward catalog: each active reward with its cost and a redeem button (gated on affordability). */
	private static function render_rewards( int $user_id, int $points ): void {
		$rewards = self::active_rewards();
		if ( empty( $rewards ) ) {
			return;
		}
		echo '<section class="moksafopoi-rewards-section">';
		echo '<h3 class="moksafopoi-section__title moksafopoi-rewards__title">' . esc_html__( 'Points redemption', 'moksa-points-for-woocommerce' ) . '</h3>';
		echo '<div class="moksafopoi-rewards">';
		foreach ( $rewards as $r ) {
			$cost   = (int) $r['cost_points'];
			$afford = $points >= $cost;
			$out    = 0 === (int) $r['stock'];
			$kind   = Mall::kind_label( (string) ( $r['kind'] ?? '' ) );
			echo '<div class="moksafopoi-reward' . ( $afford && ! $out ? '' : ' is-disabled' ) . '">';
			if ( '' !== $kind ) {
				echo '<span class="moksafopoi-reward__kind">' . esc_html( $kind ) . '</span>';
			}
			echo '<div class="moksafopoi-reward__label">' . esc_html( (string) $r['label'] ) . '</div>';
			echo '<div class="moksafopoi-reward__cost">' . esc_html( self::points_label( $cost ) ) . '</div>';
			if ( ! $afford && ! $out ) {
				echo '<div class="moksafopoi-reward__need">' . esc_html(
					sprintf(
						/* translators: %s: points still needed for this reward, with unit. */
						__( '%s more needed', 'moksa-points-for-woocommerce' ),
						self::points_label( $cost - $points )
					)
				) . '</div>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="moksafopoi_redeem">';
			echo '<input type="hidden" name="reward_id" value="' . esc_attr( (string) $r['id'] ) . '">';
			wp_nonce_field( 'moksafopoi_redeem_' . (int) $r['id'] );
			$label = $out ? __( 'Out of stock', 'moksa-points-for-woocommerce' ) : ( $afford ? __( 'Redeem now', 'moksa-points-for-woocommerce' ) : __( 'Insufficient points', 'moksa-points-for-woocommerce' ) );
			echo '<button type="submit" class="button"' . ( $afford && ! $out ? '' : ' disabled' ) . '>' . esc_html( $label ) . '</button>';
			echo '</form>';
			echo '</div>';
		}
		echo '</div>';
		echo '</section>';
	}

	/**
	 * Active reward catalog rows.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function active_rewards(): array {
		// kind='code' rows are入 lane(輸入代碼領點), never listed as spendable rewards.
		return RewardStore::spendable_for_account();
	}

	/**
	 * Front-end redeem handler (admin-post; any logged-in customer). Shared by the account-page
	 * reward list AND the [moksafopoi_mall] storefront — both post here with the same per-reward
	 * nonce, so point spending has exactly one entry point. The actual deduction + idempotent
	 * refund-on-failure lives in Api::redeem → Redeem\Service; this handler only gates and routes.
	 */
	public static function handle_redeem(): void {
		$user_id   = get_current_user_id();
		$reward_id = isset( $_POST['reward_id'] ) ? absint( wp_unslash( $_POST['reward_id'] ) ) : 0;

		// Where to send the member afterwards: the originating mall page (when posted with a safe
		// same-host redirect_to) or the account endpoint. wp_safe_redirect blocks off-host targets.
		// 只用來決定導回哪裡（wp_safe_redirect 擋站外）；扣點的動作在下面另驗 nonce。
		$redirect_to = esc_url_raw( Input::post( 'redirect_to' ) );
		$fallback    = wc_get_account_endpoint_url( self::SLUG );
		$redirect    = '' !== $redirect_to ? $redirect_to : $fallback;

		if ( $user_id <= 0 ) {
			wp_safe_redirect( $redirect );
			exit;
		}
		check_admin_referer( 'moksafopoi_redeem_' . $reward_id );

		$result = \Moksafopoi\Api::redeem( $user_id, 'reward', array( 'reward_id' => $reward_id ) );
		$notice = is_wp_error( $result )
			? array(
				'error'   => true,
				'message' => $result->get_error_message(),
			)
			: array( 'message' => self::success_message( is_array( $result ) ? $result : array() ) );

		set_transient( 'moksafopoi_redeem_notice_' . $user_id, $notice, 60 );
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Build the success notice for whichever reward kind was fulfilled. Coupon shows the minted
	 * code; product shows the created order; anything else gets a generic confirmation.
	 *
	 * @param array<string,mixed> $result
	 */
	private static function success_message( array $result ): string {
		$kind = (string) ( $result['kind'] ?? '' );

		if ( 'product' === $kind ) {
			$order_id = (int) ( $result['order_id'] ?? 0 );
			if ( $order_id > 0 ) {
				return sprintf(
					/* translators: %s: the created order number. */
					__( 'Redemption successful! We have created gift order #%s and will ship it shortly.', 'moksa-points-for-woocommerce' ),
					number_format( $order_id )
				);
			}
			return __( 'Redemption successful! Your gift order has been created and will ship shortly.', 'moksa-points-for-woocommerce' );
		}

		if ( 'coupon' === $kind ) {
			return sprintf(
				/* translators: %s: minted coupon code. */
				__( 'Redemption successful! Your coupon code: %s', 'moksa-points-for-woocommerce' ),
				strtoupper( (string) ( $result['coupon_code'] ?? '' ) )
			);
		}

		return __( 'Redemption successful!', 'moksa-points-for-woocommerce' );
	}

	/**
	 * Summary tiles: points with their checkout value, store credit, rank, the member's tier with the
	 * distance to the next one, then the next expiry.
	 *
	 * @param array<string,mixed>|null $tier Tier status, or null when tiers are not shown.
	 */
	private static function render_hero( int $user_id, int $points, float $credit, ?array $tier ): void {
		echo '<section class="moksafopoi-summary" aria-labelledby="moksafopoi-summary-title">';
		echo '<h3 id="moksafopoi-summary-title" class="moksafopoi-summary__title">' . esc_html__( 'My points', 'moksa-points-for-woocommerce' ) . '</h3>';
		echo '<div class="moksafopoi-stats">';

		echo '<div class="moksafopoi-stat moksafopoi-stat--points">';
		echo '<span class="moksafopoi-stat__label">' . esc_html__( 'Current points', 'moksa-points-for-woocommerce' ) . '</span>';
		echo '<span class="moksafopoi-stat__value">' . esc_html( self::points_label( $points ) ) . '</span>';
		$worth = floor( (float) $points / max( 1, \Moksafopoi\Support\Rates::redeem_rate() ) );
		if ( $worth > 0 ) {
			echo '<span class="moksafopoi-stat__hint">' . esc_html(
				sprintf(
					/* translators: %s: what the member's points take off at checkout, e.g. "NT$25". */
					__( 'Worth about %s at checkout', 'moksa-points-for-woocommerce' ),
					'NT$' . number_format( $worth )
				)
			) . '</span>';
		}
		echo '</div>';

		echo '<div class="moksafopoi-stat">';
		echo '<span class="moksafopoi-stat__label">' . esc_html__( 'Store credit', 'moksa-points-for-woocommerce' ) . '</span>';
		echo '<span class="moksafopoi-stat__value">' . esc_html( self::money_label( $credit ) ) . '</span>';
		echo '</div>';

		$rank = self::rank( $user_id );
		if ( $rank > 0 ) {
			echo '<div class="moksafopoi-stat">';
			echo '<span class="moksafopoi-stat__label">' . esc_html__( 'Leaderboard', 'moksa-points-for-woocommerce' ) . '</span>';
			echo '<span class="moksafopoi-stat__value">' . esc_html(
				sprintf(
					/* translators: %s: rank position, e.g. "3". */
					__( 'No. %s', 'moksa-points-for-woocommerce' ),
					number_format( $rank )
				)
			) . '</span>';
			echo '</div>';
		}

		if ( null !== $tier ) {
			echo '<div class="moksafopoi-stat moksafopoi-stat--tier">';
			echo '<div class="moksafopoi-stat__main">';
			echo '<span class="moksafopoi-stat__label">' . esc_html__( 'Tier', 'moksa-points-for-woocommerce' ) . '</span>';
			if ( is_array( $tier['tier'] ) ) {
				$image = ImageField::html( (int) ( $tier['tier']['image_id'] ?? 0 ), '', 'moksafopoi-stat__img' );
				echo '<span class="moksafopoi-stat__value moksafopoi-stat__tier">';
				echo '' !== $image ? wp_kses_post( $image ) : '<span class="moksafopoi-stat__dot" aria-hidden="true"></span>';
				echo '<span>' . esc_html( (string) $tier['tier']['label'] ) . '</span></span>';
			}
			echo '</div>';
			self::render_tier_progress( $tier );
			echo '</div>';
		}

		echo '</div>';
		self::render_next_expiry( $user_id, $points );
		echo '</section>';
	}

	/**
	 * The line and bar toward the next tier inside the summary card.
	 *
	 * @param array<string,mixed> $tier
	 */
	private static function render_tier_progress( array $tier ): void {
		echo '<div class="moksafopoi-progress">';
		if ( ! empty( $tier['top'] ) ) {
			echo '<p class="moksafopoi-progress__text">' . esc_html__( 'You have reached the highest tier — thank you!', 'moksa-points-for-woocommerce' ) . '</p>';
			echo '</div>';
			return;
		}
		$next = (array) $tier['next'];
		if ( null === $tier['remaining'] ) {
			// The membership plugin decides the tier, so only the next rung is named.
			echo '<p class="moksafopoi-progress__text">' . esc_html(
				sprintf(
					/* translators: %s: the next tier name. */
					__( 'Next tier: %s', 'moksa-points-for-woocommerce' ),
					(string) ( $next['label'] ?? '' )
				)
			) . '</p>';
			echo '</div>';
			return;
		}
		$text    = sprintf(
			/* translators: 1: points still needed, with unit, e.g.「2,400 點」; 2: the next tier name. */
			__( '%1$s to go until %2$s', 'moksa-points-for-woocommerce' ),
			Label::format( (int) $tier['remaining'] ),
			(string) ( $next['label'] ?? '' )
		);
		$percent = max( 0, min( 100, (int) round( (float) ( $tier['progress'] ?? 0.0 ) * 100 ) ) );
		echo '<p class="moksafopoi-progress__text" id="moksafopoi-tier-progress">' . esc_html( $text ) . '</p>';
		echo '<div class="moksafopoi-progress__bar" role="progressbar" aria-labelledby="moksafopoi-tier-progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '">'
			. '<span class="moksafopoi-progress__fill" style="' . esc_attr( 'width:' . $percent . '%' ) . '"></span></div>';
		echo '</div>';
	}

	/** Paginated ledger history as a TW-formatted table. */
	private static function render_history( int $user_id ): void {
		$paged  = self::current_page();
		$offset = ( $paged - 1 ) * self::PER_PAGE;
		// Fetch one extra row to know whether a "next" page exists without a COUNT query.
		$rows  = Api::get_history( $user_id, self::PER_PAGE + 1, $offset );
		$has_next = count( $rows ) > self::PER_PAGE;
		$rows  = array_slice( $rows, 0, self::PER_PAGE );

		echo '<section class="moksafopoi-history-section">';
		echo '<h3 class="moksafopoi-section__title moksafopoi-history__title">' . esc_html__( 'Points history', 'moksa-points-for-woocommerce' ) . '</h3>';

		if ( array() === $rows ) {
			echo '<p class="moksafopoi-history__empty">' . esc_html__( 'No points history yet. Points you earn and spend will be listed here.', 'moksa-points-for-woocommerce' ) . '</p>';
			echo '</section>';
			return;
		}

		echo '<table class="moksafopoi-history shop_table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Item', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="moksafopoi-history__num">' . esc_html__( 'Points', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="moksafopoi-history__num">' . esc_html__( 'Store credit', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="moksafopoi-history__num">' . esc_html__( 'Balance', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$points_delta = isset( $row['points_delta'] ) ? (int) $row['points_delta'] : 0;
			$amount_delta = isset( $row['amount_delta'] ) ? (float) $row['amount_delta'] : 0.0;
			$balance      = isset( $row['balance_after'] ) ? (int) $row['balance_after'] : 0;
			$note         = isset( $row['note'] ) && '' !== (string) $row['note']
				? (string) $row['note']
				: self::source_label( (string) ( $row['source'] ?? '' ), (string) ( $row['type'] ?? '' ) );
			$money        = (int) round( $amount_delta );
			// A store-credit row moves no points: on a narrow screen its credit change takes the
			// headline spot instead of a "0".
			$credit_only  = 0 === $points_delta && 0 !== $money;

			echo '<tr>';
			echo '<td class="moksafopoi-history__date" data-title="' . esc_attr__( 'Date', 'moksa-points-for-woocommerce' ) . '">' . esc_html( self::format_date( (string) ( $row['created_at'] ?? '' ) ) ) . '</td>';
			echo '<td class="moksafopoi-history__item" data-title="' . esc_attr__( 'Item', 'moksa-points-for-woocommerce' ) . '">' . esc_html( $note ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Points', 'moksa-points-for-woocommerce' ) . '" class="' . esc_attr( self::delta_class( $points_delta ) . ' moksafopoi-history__num moksafopoi-history__points' . ( $credit_only ? ' is-zero' : '' ) ) . '">' . esc_html( self::signed_points( $points_delta ) ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Store credit', 'moksa-points-for-woocommerce' ) . '" class="' . esc_attr( self::delta_class( $money ) . ' moksafopoi-history__num moksafopoi-history__credit' . ( $credit_only ? ' is-primary' : ' moksafopoi-history__extra' ) . ( 0 === $money ? ' is-empty' : '' ) ) . '">' . esc_html( self::signed_money( $amount_delta ) ) . '</td>';
			echo '<td class="moksafopoi-history__num moksafopoi-history__extra" data-title="' . esc_attr__( 'Balance', 'moksa-points-for-woocommerce' ) . '">' . esc_html( self::points_label( $balance ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		self::render_pagination( $paged, $has_next );
		echo '</section>';
	}

	/**
	 * Entries brought over from the shop's previous points system, read-only, folded away under the
	 * member's own history. Shown only when there are any.
	 */
	private static function render_legacy_history( int $user_id ): void {
		$rows = \Moksafopoi\Support\Migration\LegacyHistory::rows( $user_id );
		if ( array() === $rows ) {
			return;
		}
		echo '<details class="moksafopoi-history__legacy"><summary>' . esc_html__( 'Earlier points records', 'moksa-points-for-woocommerce' ) . '</summary>';
		echo '<p class="moksafopoi-history__legacy-note">' . esc_html__( 'Records from the points system this shop used before. Your balance already includes them.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<table class="moksafopoi-history shop_table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Date', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Item', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="moksafopoi-history__num">' . esc_html__( 'Points', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$note = '' !== $row['note'] ? $row['note'] : self::source_label( '', $row['type'] );
			if ( $row['order_id'] > 0 ) {
				/* translators: %d: order number. */
				$note .= ' ' . sprintf( __( '(order #%d)', 'moksa-points-for-woocommerce' ), $row['order_id'] );
			}
			echo '<tr>';
			echo '<td class="moksafopoi-history__date" data-title="' . esc_attr__( 'Date', 'moksa-points-for-woocommerce' ) . '">' . esc_html( self::format_date( $row['date'] ) ) . '</td>';
			echo '<td class="moksafopoi-history__item" data-title="' . esc_attr__( 'Item', 'moksa-points-for-woocommerce' ) . '">' . esc_html( $note ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Points', 'moksa-points-for-woocommerce' ) . '" class="' . esc_attr( self::delta_class( $row['points'] ) . ' moksafopoi-history__num moksafopoi-history__points' ) . '">' . esc_html( self::signed_points( $row['points'] ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></details>';
	}

	/** Prev / next links built from the account-page permalink + the endpoint. */
	private static function render_pagination( int $paged, bool $has_next ): void {
		if ( $paged <= 1 && ! $has_next ) {
			return;
		}
		$base = wc_get_account_endpoint_url( self::SLUG );

		echo '<nav class="moksafopoi-history__nav" aria-label="' . esc_attr__( 'Points history pages', 'moksa-points-for-woocommerce' ) . '">';
		if ( $paged > 1 ) {
			$prev = 2 === $paged ? $base : add_query_arg( 'mp_page', $paged - 1, $base );
			echo '<a class="button moksafopoi-history__prev" href="' . esc_url( $prev . '#moksafopoi-panel-history' ) . '">' . esc_html__( 'Previous', 'moksa-points-for-woocommerce' ) . '</a>';
		}
		if ( $has_next ) {
			$next = add_query_arg( 'mp_page', $paged + 1, $base );
			echo '<a class="button moksafopoi-history__next" href="' . esc_url( $next . '#moksafopoi-panel-history' ) . '">' . esc_html__( 'Next', 'moksa-points-for-woocommerce' ) . '</a>';
		}
		echo '</nav>';
	}

	private static function current_page(): int {
		// 唯讀：只翻自己的點數紀錄頁碼。
		return max( 1, absint( Input::get( 'mp_page' ) ) );
	}

	/** Load the account-page card CSS only on the account page (filemtime cache-bust). */
	public static function enqueue(): void {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		self::enqueue_card_styles();
		// Registered here, enqueued by render_tabs() only when there is more than one panel.
		wp_register_script( self::TABS_HANDLE, false, array(), MOKSAFOPOI_VERSION, true );
		wp_add_inline_script( self::TABS_HANDLE, self::tabs_js() );
	}

	/**
	 * Tabs for the panels: arrow keys, Home and End move between tabs, the open tab is kept in the address
	 * after # so a reload or the history pages come back to it.
	 */
	private static function tabs_js(): string {
		return '(function(){var list=document.querySelector(".moksafopoi-tabs");if(!list){return;}'
			. 'var root=list.closest(".moksafopoi-account");var tabs=[].slice.call(list.querySelectorAll("[role=tab]"));'
			. 'function panel(t){return document.getElementById(t.getAttribute("aria-controls"));}'
			. 'function open(t,focus,remember){tabs.forEach(function(x){var on=x===t;x.setAttribute("aria-selected",on?"true":"false");'
			. 'x.tabIndex=on?0:-1;panel(x).hidden=!on;});if(focus){t.focus();}if(remember&&t.scrollIntoView){t.scrollIntoView({block:"nearest",inline:"nearest"});}'
			. 'if(remember&&window.history&&history.replaceState){history.replaceState(null,"","#"+t.getAttribute("aria-controls"));}}'
			. 'list.hidden=false;root.classList.add("is-tabbed");'
			. 'var start=tabs[0];tabs.forEach(function(t){if(location.hash==="#"+t.getAttribute("aria-controls")){start=t;}});open(start,false,false);'
			. 'list.addEventListener("click",function(e){var t=e.target.closest("[role=tab]");if(t){open(t,false,true);}});'
			. 'list.addEventListener("keydown",function(e){var i=tabs.indexOf(document.activeElement);if(i<0){return;}'
			. 'var rtl=getComputedStyle(list).direction==="rtl";var k=e.key;var n=null;'
			. 'if(k==="ArrowRight"){n=rtl?i-1:i+1;}else if(k==="ArrowLeft"){n=rtl?i+1:i-1;}else if(k==="Home"){n=0;}else if(k==="End"){n=tabs.length-1;}'
			. 'if(null===n){return;}e.preventDefault();n=(n+tabs.length)%tabs.length;open(tabs[n],true,true);});'
			. '})();';
	}

	/**
	 * Register + enqueue the shared card stylesheet (account page + mall storefront). Public so the
	 * [moksafopoi_mall] shortcode can pull the same styles in on any page it is placed.
	 */
	public static function enqueue_card_styles(): void {
		$css = 'src/Modules/MyAccount/assets/css/points.css';
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			wp_register_style( self::HANDLE, MOKSAFOPOI_PLUGIN_URL . $css, array(), self::ver( $css ) );
		}
		wp_enqueue_style( self::HANDLE );
	}

	private static function ver( string $rel ): string {
		$path = MOKSAFOPOI_PLUGIN_DIR . $rel;
		return file_exists( $path ) ? (string) filemtime( $path ) : MOKSAFOPOI_VERSION;
	}

	/* ---------------- TW formatting helpers ---------------- */

	private static function points_label( int $points ): string {
		// Central brand helper so a rebranded unit (金幣 / 哩程 / P) shows here too.
		return \Moksafopoi\Support\Label::format( $points );
	}

	private static function signed_points( int $points ): string {
		if ( 0 === $points ) {
			return '0';
		}
		$sign = $points > 0 ? '+' : '−';
		return $sign . number_format( abs( $points ) );
	}

	/** NT$ integer money label (TW convention: whole dollars). */
	private static function money_label( float $amount ): string {
		return 'NT$' . number_format( (int) round( $amount ) );
	}

	private static function signed_money( float $amount ): string {
		$int = (int) round( $amount );
		if ( 0 === $int ) {
			return '—';
		}
		$sign = $int > 0 ? '+' : '−';
		return $sign . 'NT$' . number_format( abs( $int ) );
	}

	private static function delta_class( int $delta ): string {
		if ( $delta > 0 ) {
			return 'moksafopoi-history__delta moksafopoi-history__delta--up';
		}
		if ( $delta < 0 ) {
			return 'moksafopoi-history__delta moksafopoi-history__delta--down';
		}
		return 'moksafopoi-history__delta';
	}

	private static function format_date( string $gmt ): string {
		if ( '' === $gmt ) {
			return '—';
		}
		$ts = strtotime( $gmt . ' UTC' );
		if ( false === $ts ) {
			return $gmt;
		}
		// Render in the site's timezone using the site date format.
		return wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $ts );
	}

	/** Human-readable fallback label for a ledger row when no note was stored. */
	private static function source_label( string $source, string $type ): string {
		$map = array(
			'coupon_redeemed' => __( 'Add points on coupon use', 'moksa-points-for-woocommerce' ),
			'cashback'        => __( 'Purchase cashback', 'moksa-points-for-woocommerce' ),
			'giftcard'        => __( 'Gift card top-up', 'moksa-points-for-woocommerce' ),
			'spend_rule'      => __( 'Earn points on purchase', 'moksa-points-for-woocommerce' ),
			'manual'          => __( 'Manual adjustment', 'moksa-points-for-woocommerce' ),
			'redeem_coupon'   => __( 'Redeem for a coupon', 'moksa-points-for-woocommerce' ),
			'redeem_product'  => __( 'Redeem for a product', 'moksa-points-for-woocommerce' ),
			'checkout_wallet' => __( 'Checkout redemption', 'moksa-points-for-woocommerce' ),
			'refund'          => __( 'Refund reversal', 'moksa-points-for-woocommerce' ),
			'expiry'          => __( 'Points expiry', 'moksa-points-for-woocommerce' ),
			'migration'       => __( 'Opening balance import', 'moksa-points-for-woocommerce' ),
		);
		if ( isset( $map[ $source ] ) ) {
			return $map[ $source ];
		}
		$types = array(
			'earn'   => __( 'Earned', 'moksa-points-for-woocommerce' ),
			'redeem' => __( 'Redeemed', 'moksa-points-for-woocommerce' ),
			'expire' => __( 'Expired', 'moksa-points-for-woocommerce' ),
			'adjust' => __( 'Adjustment', 'moksa-points-for-woocommerce' ),
			'credit' => __( 'Top-up', 'moksa-points-for-woocommerce' ),
			'debit'  => __( 'Deducted', 'moksa-points-for-woocommerce' ),
		);
		return $types[ $type ] ?? __( 'Change', 'moksa-points-for-woocommerce' );
	}
}
