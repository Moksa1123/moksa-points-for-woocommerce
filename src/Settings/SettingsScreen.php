<?php

declare( strict_types=1 );

namespace Moksafopoi\Settings;

use Moksa\Kit\Admin\Field;
use Moksa\Kit\Admin\Screen as KitScreen;
use Moksa\Kit\Admin\Store as KitStore;
use Moksa\Kit\Admin\Validator;
use Moksa\Kit\SettingsUi;
use Moksafopoi\Modules\ExpiryReminder\Reminder;
use Moksafopoi\Plugin;
use Moksafopoi\Support\BalanceImporter;
use Moksafopoi\Support\GatewayPoints;
use Moksafopoi\Support\ImageField;
use Moksafopoi\Support\Multipliers;
use Moksafopoi\Support\SecretMap;
use Moksafopoi\Support\SettingsAudit;
use Moksafopoi\Support\Rates;
use Moksafopoi\Support\RedirectNotice;
use Moksafopoi\Support\Retention;
use Moksafopoi\Support\SettingsPorter;
use Moksafopoi\Modules\Quests\Quests;
use Moksafopoi\Support\Tiers;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's own card-styled settings screen (not a WC settings tab), registered with moksa-kit.
 *
 * Field id == option key, so writes go straight to the `moksafopoi_*` options every module reads.
 * With JavaScript the kit saves only the changed fields over REST (`moksafopoi/v1/settings/{page}`);
 * without it the form posts to admin-post and {@see handle()} runs the same kit validation. The
 * table settings are edited as row lists and converted to and from their stored JSON by
 * {@see store_get()} / {@see store_set()}, so the stored options keep their shape.
 */
final class SettingsScreen {

	public const SLUG   = 'moksafopoi-settings';
	public const CAP    = 'manage_woocommerce';
	public const NONCE  = 'moksafopoi_settings';
	public const ACTION = 'moksafopoi_save_settings';

	/** Screen id with moksa-kit (also its JS config key and the form's data-moksa-screen). */
	public const KIT_ID = 'moksafopoi';

	/** Needed to change which MCP change tools are switched on. */
	private const MCP_TOOLS_CAP = 'manage_options';

	/** The tools-page actions post through this form (it sits outside the kit form). */
	private const ACTIONS_FORM = 'moksafopoi-tools-actions';

	/** Content of the tools page loaded when its section is opened: field id => renderer. */
	private const LAZY_PARTS = array(
		'moksafopoi_tools_balance_report' => 'render_balance_report',
		'moksafopoi_tools_webhook_log'    => 'render_webhook_log',
		'moksafopoi_tools_mcp_log'        => 'render_mcp_log',
		'moksafopoi_tools_settings_log'   => 'render_settings_log',
	);

	/** Table settings edited as row lists: option => kind. */
	private const MAPS = array(
		'moksafopoi_role_multipliers'    => 'role_map',
		'moksafopoi_spend_bonus_tiers'   => 'tier_map',
		'moksafopoi_tier_ladder'         => 'ladder_map',
		'moksafopoi_badges'              => 'badge_map',
		'moksafopoi_quests'              => 'quest_map',
		'moksafopoi_gateway_multipliers' => 'gateway_map',
		'moksafopoi_currency_rates'      => 'currency_map',
	);

	/** Most spend-threshold tiers kept. */
	private const SPEND_TIER_ROWS = 10;

	/** @var array<string,string> Settings the last form save refused (id => error code), for this page view. */
	private static $refused = array();

	/** @var array<string,bool> Settings whose stored value the current rules do not accept, for this page view. */
	private static $invalid = array();

	/** Default tab a group lands in when it declares no 'tab' key. */
	private const DEFAULT_TAB = 'general';

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * The ordered tab list (slug => label). Every group is bucketed into one of these by its 'tab'
	 * key. The tabs are spread across the sub-pages declared in {@see pages()}; within one sub-page
	 * they render as pill tabs whose panes all stay in the DOM (JS only flips visibility).
	 *
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		return array(
			'general'  => __( 'Basics', 'moksa-points-for-woocommerce' ),
			'earn'     => __( 'Earn points', 'moksa-points-for-woocommerce' ),
			'redeem'   => _x( 'Use points', 'settings tab', 'moksa-points-for-woocommerce' ),
			'gamify'   => __( 'Tiers and gamification', 'moksa-points-for-woocommerce' ),
			'display'  => __( 'Display', 'moksa-points-for-woocommerce' ),
			'email'    => __( 'Emails', 'moksa-points-for-woocommerce' ),
			'advanced' => __( 'Advanced', 'moksa-points-for-woocommerce' ),
			'tools'    => __( 'Tools / History', 'moksa-points-for-woocommerce' ),
		);
	}

	/**
	 * The settings sub-pages (page key => spec). Each is a REAL admin page — its own submenu item
	 * under the independent menu, or a hidden-but-linked page when falling back under WooCommerce —
	 * rendering only its own tabs so every page stays short. Saving is scoped per page: the form
	 * posts a `moksafopoi_scope` field and {@see handle()} only writes the fields belonging to that
	 * page's tabs, so a toggle that lives on ANOTHER page is never misread as "off".
	 *
	 * @return array<string,array{slug:string,label:string,menu:string,desc:string,cb:callable,tabs:array<int,string>}>
	 */
	public static function pages(): array {
		return array(
			'main'    => array(
				'slug'  => self::SLUG,
				'label' => __( 'Basic settings', 'moksa-points-for-woocommerce' ),
				'menu'  => __( 'Settings', 'moksa-points-for-woocommerce' ),
				'desc'  => __( 'Choose the points and member reward features you want to enable. Click each section heading to collapse it and focus on the settings you need.', 'moksa-points-for-woocommerce' ),
				'cb'    => array( self::class, 'render' ),
				'tabs'  => array( 'general', 'earn', 'redeem', 'gamify', 'advanced' ),
			),
			'display' => array(
				'slug'  => self::SLUG . '-display',
				'label' => __( 'Display and emails', 'moksa-points-for-woocommerce' ),
				'menu'  => __( 'Display and emails', 'moksa-points-for-woocommerce' ),
				'desc'  => __( 'Adjust how points appear on the product page, cart, and My Account, and the look and content of notification emails.', 'moksa-points-for-woocommerce' ),
				'cb'    => array( self::class, 'render_display' ),
				'tabs'  => array( 'display', 'email' ),
			),
			'tools'   => array(
				'slug'  => self::SLUG . '-tools',
				'label' => __( 'Tools / History', 'moksa-points-for-woocommerce' ),
				'menu'  => __( 'Tools / History', 'moksa-points-for-woocommerce' ),
				'desc'  => __( 'Export / import settings, and view the settings change log.', 'moksa-points-for-woocommerce' ),
				'cb'    => array( self::class, 'render_tools' ),
				'tabs'  => array( 'tools' ),
			),
		);
	}

	/** Admin URL of one settings sub-page (unknown key falls back to the main page). */
	public static function page_url( string $page ): string {
		$pages = self::pages();
		$slug  = (string) ( $pages[ $page ]['slug'] ?? self::SLUG );
		return admin_url( 'admin.php?page=' . $slug );
	}

	/** Fallback submenu under WooCommerce when the independent menu module is off. */
	public static function register_fallback(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Points settings', 'moksa-points-for-woocommerce' ),
			__( 'Points settings', 'moksa-points-for-woocommerce' ),
			self::CAP,
			self::SLUG,
			array( self::class, 'render' )
		);
		// The other settings pages have no menu item; the links at the top of each page reach them.
		foreach ( self::pages() as $key => $spec ) {
			if ( 'main' === $key ) {
				continue;
			}
			\Moksafopoi\Support\AdminNav::hidden_page( (string) $spec['label'], self::CAP, (string) $spec['slug'], $spec['cb'] );
		}
	}

	/** Used by the independent AdminMenu module as the settings page callback. */
	public static function register(): void {
		self::register_fallback();
	}

	/**
	 * @return array<int,array{tab?:string,title:string,desc:string,fields:array<int,array<string,mixed>>}>
	 */
	public static function groups(): array {
		return array(
			array(
				'tab'    => 'general',
				'title'  => __( 'Core', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'The switches most stores need: keep the points ledger on (every other points feature reads and writes balances through it), give points on purchases and let customers use them at checkout. The rates below decide how many points an order earns and what a point is worth.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_ledger_enabled', __( 'Points ledger', 'moksa-points-for-woocommerce' ), __( 'Records each member\'s points and store credit balance; the foundation of all points features.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_spendrules_enabled', __( 'Earn points on purchase', 'moksa-points-for-woocommerce' ), __( 'Add points by rule after order payment (spend N to earn Y points).', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_checkoutredeem_enabled', __( 'Checkout redemption with points', 'moksa-points-for-woocommerce' ), __( 'Let customers redeem their points balance as a discount at checkout (classic and block checkout), using the redemption rate and limits below.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_adminmenu_enabled', __( 'Standalone points menu', 'moksa-points-for-woocommerce' ), __( 'Move points management into a standalone top-level menu "Moksa Points".', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_myaccount_enabled', __( 'My Account "My points"', 'moksa-points-for-woocommerce' ), __( 'Add points balance and history tabs to "My Account".', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'gamify',
				'title'  => __( 'Gamification and campaigns', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Optional extras that give members a reason to come back: a leaderboard, badges, tiers, quests and a reward widget. The leaderboard ranks by "total points earned" (names can be masked), and achievement badges are awarded when total points earned crosses a threshold.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_leaderboard_enabled', __( 'Points leaderboard', 'moksa-points-for-woocommerce' ), __( 'Shows each member\'s rank on "My points". To show the leaderboard on another page, use the shortcode [moksafopoi_leaderboard].', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::toggle( 'moksafopoi_leaderboard_mask_names', __( 'Mask names on leaderboard', 'moksa-points-for-woocommerce' ), __( 'Mask members\' display names on the public leaderboard (e.g. "J*hn"). We recommend enabling this.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_leaderboard_enabled' ),
					self::toggle( 'moksafopoi_badges_enabled', __( 'Achievement badges', 'moksa-points-for-woocommerce' ), __( 'Award badges (bronze / silver / gold) when total points earned crosses a threshold, and show them on "My points".', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_tierladder_enabled', __( 'Member tier ladder', 'moksa-points-for-woocommerce' ), __( 'Shows the member\'s current tier and how far the next one is on "My points". When the Moksa membership plugin is installed its tiers are used; otherwise the ladder below applies. To show it on another page, use the shortcode [moksafopoi_tier].', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_blocks_enabled', __( 'Editor blocks', 'moksa-points-for-woocommerce' ), __( 'Add the points balance / tier / quests / how-to-earn / leaderboard / redemption mall as blocks in the editor. Each block renders exactly what its shortcode renders.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_quests_enabled', __( 'Quests / achievements', 'moksa-points-for-woocommerce' ), __( 'Missions such as "complete 3 orders" or "leave a review" that pay out points when finished; progress shows on "My points". To show the quests on another page, use the shortcode [moksafopoi_quests].', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_rewardhub_enabled', __( 'Front-end reward hub widget', 'moksa-points-for-woocommerce' ), __( 'Adds a floating "How to earn points" button to the storefront and a "You earned +N points" hint on the thank-you page. The button sits in the bottom-right corner and opens a popup whose content is assembled automatically from the enabled earning features. Display only.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_campaign_enabled', __( 'Marketing campaigns', 'moksa-points-for-woocommerce' ), __( 'A site-wide campaign: limited-time double points, commission multiplier, and member discount (other plugins apply the same active campaign).', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'gamify',
				'title'  => __( 'Tier ladder', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets the member tiers used when the membership plugin is not installed. Tiers are reached on lifetime points earned, so spending points never demotes a member. Leave a name blank to drop that rung.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::dep( self::ladder_map( 'moksafopoi_tier_ladder', __( 'Tiers', 'moksa-points-for-woocommerce' ), __( 'Name plus the lifetime points needed. The lowest rung is usually 0 so every member starts inside the ladder.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_tierladder_enabled' ),
					self::toggle( 'moksafopoi_topup_counts_toward_tier', __( 'Purchased points count towards tiers', 'moksa-points-for-woocommerce' ), __( 'When on, points a customer bought (points pack) also raise their tier and unlock badges. Off by default: bought points can be spent but do not count, so nobody can buy their way past members who earned it.', 'moksa-points-for-woocommerce' ) ),
					self::toggle_on( 'moksafopoi_manual_counts_toward_tier', __( 'Manually added points count towards tiers', 'moksa-points-for-woocommerce' ), __( 'On by default: points added by hand, by the store system API or by an import raise the member\'s lifetime total. Points given back because an order was refunded never count.', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'gamify',
				'title'  => __( 'Achievement badges', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets the badges members unlock as their lifetime points earned grow. A badge is awarded when a member\'s lifetime points earned reach its threshold, and shows its picture when one is chosen, otherwise its emoji.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::dep( self::badge_map( \Moksafopoi\Modules\Badges\Module::OPTION, __( 'Badges', 'moksa-points-for-woocommerce' ), __( 'Name, lifetime points needed, an emoji and an optional picture from the media library (JPEG, PNG, GIF or WebP). Leave a name blank to drop that badge.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_badges_enabled' ),
				),
			),
			array(
				'tab'    => 'gamify',
				'title'  => __( 'Quests', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets the quests members can complete for a one-time points reward. Each quest pays its points once, the moment a member reaches the target. Leave a name blank to remove that quest. Changing a target does not take points back from members who already finished it.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::dep( self::quest_map( 'moksafopoi_quests', __( 'Quest list', 'moksa-points-for-woocommerce' ), __( 'Name, what is counted, how many times, and the reward.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_quests_enabled' ),
				),
			),
			array(
				'tab'    => 'email',
				'title'  => __( 'Email appearance', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets the header color and header text shared by every notification email sent to members, such as expiry reminders. A live preview is shown below.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::color( 'moksafopoi_email_accent', __( 'Email header background color', 'moksa-points-for-woocommerce' ), __( 'The background color of the band at the top of the email (default gold #d4af37).', 'moksa-points-for-woocommerce' ), '#d4af37', '#d4af37' ),
					self::text( 'moksafopoi_email_header', __( 'Email header text', 'moksa-points-for-woocommerce' ), __( 'The text shown in the band at the top of the email (empty = site name).', 'moksa-points-for-woocommerce' ), '', __( 'Empty = site name', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'email',
				'title'  => __( 'Points validity / expiry reminder', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Decides when earned points expire and when members get a reminder email. Points expire the set number of months after they were earned (0 = never expires), and the reminder is sent the set number of days before.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::number( 'moksafopoi_points_expire_months', __( 'Points validity (months)', 'moksa-points-for-woocommerce' ), __( 'How many months after the earned date points expire (0 = never expires).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::toggle( 'moksafopoi_expiryreminder_enabled', __( 'Points expiry reminder', 'moksa-points-for-woocommerce' ), __( 'Email a reminder to members before points expire (automatically disabled when set to never expire).', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::number( 'moksafopoi_expiry_reminder_days', __( 'Reminder days before expiry', 'moksa-points-for-woocommerce' ), __( 'How many days before points expire to send the reminder email (default 14 days).', 'moksa-points-for-woocommerce' ), 14, '1', '1' ), 'moksafopoi_expiryreminder_enabled' ),
				),
			),
			array(
				'tab'    => 'email',
				'title'  => __( 'Event-based notification emails (earn / redeem)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sends an email automatically whenever a member earns or redeems points, with your own subject and text. Requires "Event-based notification emails" to be enabled. Available variables: {points} {balance} {note} {name} {site}. "Throttle" is the minimum interval between emails for the same event to the same member (in seconds, 0 = no limit).', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_email_earned_enabled', __( 'Earn points notification email', 'moksa-points-for-woocommerce' ), __( 'Sent when a member earns points.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::text( 'moksafopoi_email_earned_subject', __( 'Earn email subject', 'moksa-points-for-woocommerce' ), __( 'Leave empty to use the default. The variables above are available.', 'moksa-points-for-woocommerce' ), '' ), 'moksafopoi_email_earned_enabled' ),
					self::dep( self::textarea( 'moksafopoi_email_earned_body', __( 'Earn email body', 'moksa-points-for-woocommerce' ), __( 'Leave empty to use the default; one paragraph per line. The variables above are available.', 'moksa-points-for-woocommerce' ), '' ), 'moksafopoi_email_earned_enabled' ),
					self::dep(
						self::select(
							'moksafopoi_email_earned_recipient',
							__( 'Earn email recipient', 'moksa-points-for-woocommerce' ),
							__( 'Send to member / admin / both.', 'moksa-points-for-woocommerce' ),
							'user',
							array(
								'user' => __( 'Member', 'moksa-points-for-woocommerce' ),
								'admin' => __( 'Admin', 'moksa-points-for-woocommerce' ),
								'both' => __( 'Both', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_email_earned_enabled'
					),
					self::dep( self::number( 'moksafopoi_email_earned_min', __( 'Earn email threshold (points)', 'moksa-points-for-woocommerce' ), __( 'Send only when points earned reach this value (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_email_earned_enabled' ),
					self::dep( self::number( 'moksafopoi_email_earned_throttle', __( 'Earn email throttle (seconds)', 'moksa-points-for-woocommerce' ), __( 'Minimum interval between two earn emails to the same member (0 = send every time).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_email_earned_enabled' ),
					self::toggle( 'moksafopoi_email_redeemed_enabled', __( 'Redeem points notification email', 'moksa-points-for-woocommerce' ), __( 'Sent when a member uses / redeems points.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::text( 'moksafopoi_email_redeemed_subject', __( 'Redeem email subject', 'moksa-points-for-woocommerce' ), __( 'Leave empty to use the default. The variables above are available.', 'moksa-points-for-woocommerce' ), '' ), 'moksafopoi_email_redeemed_enabled' ),
					self::dep( self::textarea( 'moksafopoi_email_redeemed_body', __( 'Redeem email body', 'moksa-points-for-woocommerce' ), __( 'Leave empty to use the default; one paragraph per line. The variables above are available.', 'moksa-points-for-woocommerce' ), '' ), 'moksafopoi_email_redeemed_enabled' ),
					self::dep(
						self::select(
							'moksafopoi_email_redeemed_recipient',
							__( 'Redeem email recipient', 'moksa-points-for-woocommerce' ),
							__( 'Send to member / admin / both.', 'moksa-points-for-woocommerce' ),
							'user',
							array(
								'user' => __( 'Member', 'moksa-points-for-woocommerce' ),
								'admin' => __( 'Admin', 'moksa-points-for-woocommerce' ),
								'both' => __( 'Both', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_email_redeemed_enabled'
					),
					self::dep( self::number( 'moksafopoi_email_redeemed_min', __( 'Redeem email threshold (points)', 'moksa-points-for-woocommerce' ), __( 'Send only when points used reach this value (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_email_redeemed_enabled' ),
					self::dep( self::number( 'moksafopoi_email_redeemed_throttle', __( 'Redeem email throttle (seconds)', 'moksa-points-for-woocommerce' ), __( 'Minimum interval between two redeem emails to the same member (0 = send every time).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_email_redeemed_enabled' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 10,
				'title'  => __( 'Earn points', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'How customers earn points / store credit.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_categorypoints_enabled', __( 'Per-category earning multiplier', 'moksa-points-for-woocommerce' ), __( 'Set "this category\'s points multiplier" on the product category edit page; applied line by line when earning points.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_earncoupon_enabled', __( 'Earn points with coupons', 'moksa-points-for-woocommerce' ), __( 'Award extra points when customers use a coupon (requires the coupon plugin).', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_cashback_enabled', __( 'Purchase cashback (store credit)', 'moksa-points-for-woocommerce' ), __( 'After order payment, give back a configured percentage of the amount as the customer\'s store credit (redeemable at checkout); refunds reverse automatically. See the store credit economy on the "Redeem" tab for the ratio / threshold.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_giftcard_enabled', __( 'Gift card top-up', 'moksa-points-for-woocommerce' ), __( 'Mark a product as a "gift card" on the product edit page; after purchase, its face value is added to the customer\'s store credit (redeemable at checkout); refunds reverse automatically.', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'redeem',
				'order'  => 10,
				'title'  => __( 'Spend', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Turns on the ways customers can spend points and store credit. This section also holds the refund, redemption catalog, manual adjustment and notification email switches.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_wallet_enabled', __( 'Checkout redemption with wallet', 'moksa-points-for-woocommerce' ), __( 'Redeem using your store credit balance at checkout (takes over checkout redemption; deducted after payment).', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_refund_enabled', __( 'Reclaim points on refund', 'moksa-points-for-woocommerce' ), __( 'When an order is cancelled or refunded, takes back the points awarded for that purchase. The balance will not go negative. Store credit redemption and gift cards / cashback are reversed by their own features.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_redeem_enabled', __( 'Points redemption', 'moksa-points-for-woocommerce' ), __( 'Redeem points for coupons / products / cart discount.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_rewardadmin_enabled', __( 'Redemption catalog management', 'moksa-points-for-woocommerce' ), __( 'Add / edit / delete / list or delist redeemable items in the admin (used by "Points redemption").', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_pointsadmin_enabled', __( 'Batch / manual add or deduct points', 'moksa-points-for-woocommerce' ), __( 'Lets staff add or deduct points in the admin, in bulk or for one member. Batch issue / revoke works by role or list, support staff can search for a single member to adjust by hand, and the member edit page gets a quick add / deduct box.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_emailnotices_enabled', __( 'Event-based notification emails', 'moksa-points-for-woocommerce' ), __( 'Earn / redeem events trigger custom notification emails (recipient / threshold / throttling). Configure the content on the "Notification emails" tab.', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'advanced',
				'title'  => __( 'Points branding', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Renames the points unit everywhere customers and staff see it. Once changed, the My Account area, points store, leaderboard, badge progress, and admin dashboard all display the new unit.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::text( 'moksafopoi_label', __( 'Points unit name', 'moksa-points-for-woocommerce' ), __( 'The points unit shown to customers (default "points"; can be changed to "coins / miles / P", etc.).', 'moksa-points-for-woocommerce' ), __( 'Points', 'moksa-points-for-woocommerce' ), __( 'For example: coins', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'display',
				'title'  => __( 'Product page earning preview', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Shows customers how many points a product earns before they add it to the cart. The message ("Earn about X points on purchase") appears on individual product pages. Requires "Earn points on purchase" to be enabled first.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_show_earn_preview', __( 'Show earning preview', 'moksa-points-for-woocommerce' ), __( 'Show the estimated points earnable on the product page (based on the product price × rate, applying per-product and per-category settings).', 'moksa-points-for-woocommerce' ) ),
					self::dep(
						self::select(
							'moksafopoi_earn_preview_position',
							__( 'Preview display position', 'moksa-points-for-woocommerce' ),
							__( 'Where to place the preview on the product page.', 'moksa-points-for-woocommerce' ),
							'before_add_to_cart',
							array(
								'before_add_to_cart' => __( 'Above the add-to-cart button', 'moksa-points-for-woocommerce' ),
								'after_summary'      => __( 'Bottom of the product summary', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_show_earn_preview'
					),
					self::dep(
						self::textarea(
							'moksafopoi_disp_single_msg',
							__( 'Product page message template', 'moksa-points-for-woocommerce' ),
							/* translators: do not translate the {tokens}. */
							__( 'Copy for the product page earning preview. Available variables: {points} (points), {points_label} (unit name), {value} (redeemable amount). Basic HTML is allowed.', 'moksa-points-for-woocommerce' ),
							__( 'Earn about {points} {points_label} on purchase', 'moksa-points-for-woocommerce' )
						),
						'moksafopoi_show_earn_preview'
					),
					self::dep( self::color( 'moksafopoi_disp_single_text_color', __( 'Text color', 'moksa-points-for-woocommerce' ), __( 'Text color of the product page message (default black #000000).', 'moksa-points-for-woocommerce' ), '#000000', '#000000' ), 'moksafopoi_show_earn_preview' ),
					self::dep( self::color( 'moksafopoi_disp_single_bg_color', __( 'Background color', 'moksa-points-for-woocommerce' ), __( 'Background color of the product page message (leave blank = transparent).', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = transparent', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_show_earn_preview' ),
					self::dep( self::color( 'moksafopoi_disp_single_border_color', __( 'Border color', 'moksa-points-for-woocommerce' ), __( 'Message border color (leave blank = no border). Setting a border or background automatically adds padding and turns it into a label style.', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = no border', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_show_earn_preview' ),
					self::dep( self::text( 'moksafopoi_disp_single_icon', __( 'Leading icon', 'moksa-points-for-woocommerce' ), __( 'A small icon shown at the start of the message (you can paste an emoji, e.g. 🎁 ⭐ 💰; up to 8 characters).', 'moksa-points-for-woocommerce' ), '', '🎁' ), 'moksafopoi_show_earn_preview' ),
					self::dep(
						self::select(
							'moksafopoi_disp_single_visible_to',
							__( 'Audience', 'moksa-points-for-woocommerce' ),
							__( 'Who this message is shown to. "Members only / non-members only" requires the membership plugin; when it is not installed, they are treated as logged in / logged out respectively.', 'moksa-points-for-woocommerce' ),
							'all',
							array(
								'all' => __( 'Everyone', 'moksa-points-for-woocommerce' ),
								'logged_in' => __( 'Logged-in users only', 'moksa-points-for-woocommerce' ),
								'guests' => __( 'Guests only (not logged in)', 'moksa-points-for-woocommerce' ),
								'members' => __( 'Members only', 'moksa-points-for-woocommerce' ),
								'non_members' => __( 'Non-members only', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_show_earn_preview'
					),
					self::dep(
						self::select(
							'moksafopoi_disp_single_position',
							__( 'Display position', 'moksa-points-for-woocommerce' ),
							__( 'Where the message is placed on the product page (overrides the "Preview display position" above).', 'moksa-points-for-woocommerce' ),
							'before_add_to_cart',
							array(
								'before_add_to_cart' => __( 'Above the add-to-cart button', 'moksa-points-for-woocommerce' ),
								'after_summary'      => __( 'Bottom of the product summary', 'moksa-points-for-woocommerce' ),
								'after_meta'         => __( 'After the product meta', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_show_earn_preview'
					),
				),
			),
			array(
				'tab'    => 'display',
				'title'  => __( 'Storefront engagement polish', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Adds a "how to earn points" guide, an earned-points toast after checkout, and a shareable achievement card to encourage members to earn. Display only — none of these write to the ledger, and every figure is read from the features you already switched on.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_engage_enabled', __( 'Storefront engagement polish', 'moksa-points-for-woocommerce' ), __( 'Master switch for the three surfaces below.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::toggle_on( 'moksafopoi_engage_howto_enabled', __( '"How to earn points" guide', 'moksa-points-for-woocommerce' ), __( 'Shows a "How to earn points" guide on "My points", built automatically from the earning features you switched on. To show it on another page, use the shortcode [moksafopoi_how_to_earn].', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_engage_enabled' ),
					self::dep( self::toggle_on( 'moksafopoi_engage_toast_enabled', __( 'Earned-points toast', 'moksa-points-for-woocommerce' ), __( 'On the order-received page, show the points this order actually booked (read from the ledger; nothing is shown when no points were awarded).', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_engage_enabled' ),
					self::dep( self::number( 'moksafopoi_share_bonus', __( 'Sharing bonus', 'moksa-points-for-woocommerce' ), __( 'One-off points the first time a member shares on each channel (0 = sharing earns nothing). Sharing cannot be verified from the store, so the bonus is deliberately once per channel for life.', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_engage_enabled' ),
					self::dep( self::toggle_on( 'moksafopoi_engage_share_enabled', __( 'Shareable achievement card', 'moksa-points-for-woocommerce' ), __( 'Let members share their own points / badges to LINE or Facebook, or copy the link. Uses their referral link when the referral feature is on.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_engage_enabled' ),
				),
			),
			array(
				'tab'    => 'display',
				'title'  => __( 'Shop listing earning hint', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Shows the estimated points earnable on purchase below each product card in the shop and category listings. Per-product and per-category settings are applied; products that earn no points show nothing.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_disp_loop_enabled', __( 'Show earning in the shop listing', 'moksa-points-for-woocommerce' ), __( 'Show "Earn X points on purchase" below the product listing card.', 'moksa-points-for-woocommerce' ) ),
					self::dep(
						self::textarea(
							'moksafopoi_disp_loop_msg',
							__( 'Listing message template', 'moksa-points-for-woocommerce' ),
							/* translators: do not translate the {tokens}. */
							__( 'Copy for the listing card. Available variables: {points}, {points_label}, {value}. Basic HTML is allowed.', 'moksa-points-for-woocommerce' ),
							__( 'Earn {points} {points_label} on this purchase', 'moksa-points-for-woocommerce' )
						),
						'moksafopoi_disp_loop_enabled'
					),
					self::dep( self::color( 'moksafopoi_disp_loop_text_color', __( 'Text color', 'moksa-points-for-woocommerce' ), __( 'Text color of the listing message (default black #000000).', 'moksa-points-for-woocommerce' ), '#000000', '#000000' ), 'moksafopoi_disp_loop_enabled' ),
					self::dep( self::color( 'moksafopoi_disp_loop_bg_color', __( 'Background color', 'moksa-points-for-woocommerce' ), __( 'Background color of the listing message (leave blank = transparent).', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = transparent', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_disp_loop_enabled' ),
					self::dep( self::color( 'moksafopoi_disp_loop_border_color', __( 'Border color', 'moksa-points-for-woocommerce' ), __( 'Message border color (leave blank = no border). Setting a border or background automatically adds padding and turns it into a label style.', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = no border', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_disp_loop_enabled' ),
					self::dep( self::text( 'moksafopoi_disp_loop_icon', __( 'Leading icon', 'moksa-points-for-woocommerce' ), __( 'A small icon shown at the start of the message (you can paste an emoji, e.g. 🎁 ⭐ 💰; up to 8 characters).', 'moksa-points-for-woocommerce' ), '', '🎁' ), 'moksafopoi_disp_loop_enabled' ),
					self::dep(
						self::select(
							'moksafopoi_disp_loop_visible_to',
							__( 'Audience', 'moksa-points-for-woocommerce' ),
							__( 'Who this message is shown to. "Members only / non-members only" requires the membership plugin; when it is not installed, they are treated as logged in / logged out respectively.', 'moksa-points-for-woocommerce' ),
							'all',
							array(
								'all' => __( 'Everyone', 'moksa-points-for-woocommerce' ),
								'logged_in' => __( 'Logged-in users only', 'moksa-points-for-woocommerce' ),
								'guests' => __( 'Guests only (not logged in)', 'moksa-points-for-woocommerce' ),
								'members' => __( 'Members only', 'moksa-points-for-woocommerce' ),
								'non_members' => __( 'Non-members only', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_disp_loop_enabled'
					),
					self::dep(
						self::select(
							'moksafopoi_disp_loop_position',
							__( 'Display position', 'moksa-points-for-woocommerce' ),
							__( 'Where the message is placed on each product card.', 'moksa-points-for-woocommerce' ),
							'after_title',
							array(
								'after_title'  => __( 'Below the product title', 'moksa-points-for-woocommerce' ),
								'before_title' => __( 'Above the product title', 'moksa-points-for-woocommerce' ),
								'after_price'  => __( 'After the price', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_disp_loop_enabled'
					),
				),
			),
			array(
				'tab'    => 'display',
				'title'  => __( 'Cart earning hint', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Shows in the cart totals how many points this purchase will earn. The figure is marked as "approx." because it does not yet include the spend-threshold multiplier.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_disp_cart_enabled', __( 'Show earning in the cart', 'moksa-points-for-woocommerce' ), __( 'Show "Earn about X points from this purchase" below the cart totals.', 'moksa-points-for-woocommerce' ) ),
					self::dep(
						self::textarea(
							'moksafopoi_disp_cart_msg',
							__( 'Cart message template', 'moksa-points-for-woocommerce' ),
							/* translators: do not translate the {tokens}. */
							__( 'Copy for the cart. Available variables: {points}, {points_label}, {value}. Basic HTML is allowed.', 'moksa-points-for-woocommerce' ),
							__( 'This purchase earns about {points} {points_label}', 'moksa-points-for-woocommerce' )
						),
						'moksafopoi_disp_cart_enabled'
					),
					self::dep( self::color( 'moksafopoi_disp_cart_text_color', __( 'Text color', 'moksa-points-for-woocommerce' ), __( 'Text color of the cart message (default black #000000).', 'moksa-points-for-woocommerce' ), '#000000', '#000000' ), 'moksafopoi_disp_cart_enabled' ),
					self::dep( self::color( 'moksafopoi_disp_cart_bg_color', __( 'Background color', 'moksa-points-for-woocommerce' ), __( 'Background color of the cart message (leave blank = transparent).', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = transparent', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_disp_cart_enabled' ),
					self::dep( self::color( 'moksafopoi_disp_cart_border_color', __( 'Border color', 'moksa-points-for-woocommerce' ), __( 'Message border color (leave blank = no border). Setting a border or background automatically adds padding and turns it into a label style.', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = no border', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_disp_cart_enabled' ),
					self::dep( self::text( 'moksafopoi_disp_cart_icon', __( 'Leading icon', 'moksa-points-for-woocommerce' ), __( 'A small icon shown at the start of the message (you can paste an emoji, e.g. 🎁 ⭐ 💰; up to 8 characters).', 'moksa-points-for-woocommerce' ), '', '🎁' ), 'moksafopoi_disp_cart_enabled' ),
					self::dep(
						self::select(
							'moksafopoi_disp_cart_visible_to',
							__( 'Audience', 'moksa-points-for-woocommerce' ),
							__( 'Who this message is shown to. "Members only / non-members only" requires the membership plugin; when it is not installed, they are treated as logged in / logged out respectively.', 'moksa-points-for-woocommerce' ),
							'all',
							array(
								'all' => __( 'Everyone', 'moksa-points-for-woocommerce' ),
								'logged_in' => __( 'Logged-in users only', 'moksa-points-for-woocommerce' ),
								'guests' => __( 'Guests only (not logged in)', 'moksa-points-for-woocommerce' ),
								'members' => __( 'Members only', 'moksa-points-for-woocommerce' ),
								'non_members' => __( 'Non-members only', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_disp_cart_enabled'
					),
					self::dep(
						self::select(
							'moksafopoi_disp_cart_position',
							__( 'Display position', 'moksa-points-for-woocommerce' ),
							__( 'Where the message is placed in the cart totals area.', 'moksa-points-for-woocommerce' ),
							'after_total',
							array(
								'after_total'  => __( 'Below the order total', 'moksa-points-for-woocommerce' ),
								'before_total' => __( 'Above the order total', 'moksa-points-for-woocommerce' ),
								'after_cart'   => __( 'After the cart table', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_disp_cart_enabled'
					),
				),
			),
			array(
				'tab'    => 'display',
				'title'  => __( 'My Account message', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Adds your own message below the "My points" balance card; leave it blank to hide it. {points} is replaced with the member\'s current balance.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::textarea(
						'moksafopoi_disp_account_msg',
						__( 'My Account message template', 'moksa-points-for-woocommerce' ),
						/* translators: do not translate the {tokens}. */
						__( 'Additional copy for the My points page. Available variables: {points} (current balance), {points_label}, {value}. Basic HTML is allowed. Leave blank to hide.', 'moksa-points-for-woocommerce' ),
						''
					),
					self::color( 'moksafopoi_disp_account_text_color', __( 'Text color', 'moksa-points-for-woocommerce' ), __( 'Text color of the My Account message (default black #000000).', 'moksa-points-for-woocommerce' ), '#000000', '#000000' ),
					self::color( 'moksafopoi_disp_account_bg_color', __( 'Background color', 'moksa-points-for-woocommerce' ), __( 'Background color of the My Account message (leave blank = transparent).', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = transparent', 'moksa-points-for-woocommerce' ) ),
					self::color( 'moksafopoi_disp_account_border_color', __( 'Border color', 'moksa-points-for-woocommerce' ), __( 'Message border color (leave blank = no border). Setting a border or background automatically adds padding and turns it into a label style.', 'moksa-points-for-woocommerce' ), '', __( 'Leave blank = no border', 'moksa-points-for-woocommerce' ) ),
					self::text( 'moksafopoi_disp_account_icon', __( 'Leading icon', 'moksa-points-for-woocommerce' ), __( 'A small icon shown at the start of the message (you can paste an emoji, e.g. 🎁 ⭐ 💰; up to 8 characters).', 'moksa-points-for-woocommerce' ), '', '🎁' ),
					self::select(
						'moksafopoi_disp_account_visible_to',
						__( 'Audience', 'moksa-points-for-woocommerce' ),
						__( 'Who this message is shown to. "Members only / non-members only" requires the membership plugin; when it is not installed, they are treated as logged in / logged out respectively.', 'moksa-points-for-woocommerce' ),
						'all',
						array(
							'all' => __( 'Everyone', 'moksa-points-for-woocommerce' ),
							'logged_in' => __( 'Logged-in users only', 'moksa-points-for-woocommerce' ),
							'guests' => __( 'Guests only (not logged in)', 'moksa-points-for-woocommerce' ),
							'members' => __( 'Members only', 'moksa-points-for-woocommerce' ),
							'non_members' => __( 'Non-members only', 'moksa-points-for-woocommerce' ),
						)
					),
					self::select(
						'moksafopoi_disp_account_position',
						__( 'Display position', 'moksa-points-for-woocommerce' ),
						__( 'Where the message is placed on the "My points" page.', 'moksa-points-for-woocommerce' ),
						'after_balance',
						array(
							'after_balance' => __( 'Below the balance card', 'moksa-points-for-woocommerce' ),
						)
					),
				),
			),
			array(
				'tab'    => 'general',
				'order'  => 20,
				'title'  => __( 'Earning rate', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'The calculation granularity for earning points on purchase: how many points per unit spent, the rounding method, sale-price exclusion, per-order cap, and whether the earning base includes shipping / tax.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::inline_row(
						__( 'Earning rate', 'moksa-points-for-woocommerce' ),
						/* translators: %1$s: number box (points awarded per NT$1 of the purchase base). */
						__( '%1$s points for every NT$1 spent', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_points_per_currency' ),
						__( 'How many points to award per 1 unit of the purchase base (decimals allowed, e.g. 0.5).', 'moksa-points-for-woocommerce' )
					),
					self::number( 'moksafopoi_points_per_currency', __( 'Points per NT$1', 'moksa-points-for-woocommerce' ), __( 'How many points to award per 1 unit of the purchase base (decimals allowed, e.g. 0.5).', 'moksa-points-for-woocommerce' ), 1, '0', '0.01' ),
					self::select(
						'moksafopoi_earn_rounding',
						__( 'Points rounding method', 'moksa-points-for-woocommerce' ),
						__( 'How fractional points are rounded. Default is round down (safest for the store).', 'moksa-points-for-woocommerce' ),
						'floor',
						array(
							'floor' => __( 'Round down', 'moksa-points-for-woocommerce' ),
							'round' => __( 'Round half up', 'moksa-points-for-woocommerce' ),
							'ceil'  => __( 'Round up', 'moksa-points-for-woocommerce' ),
						)
					),
					self::toggle( 'moksafopoi_earn_exclude_sale', __( 'No points on sale items', 'moksa-points-for-woocommerce' ), __( 'When checked, products currently on sale are excluded from the earning base.', 'moksa-points-for-woocommerce' ) ),
					self::toggle_on( 'moksafopoi_earn_net_of_fees', __( 'Earn on the amount actually paid', 'moksa-points-for-woocommerce' ), __( 'When checked, points or store credit used at checkout are taken off the earning base, so a customer does not earn points on the part paid with points.', 'moksa-points-for-woocommerce' ) ),
					self::select(
						'moksafopoi_earn_on_status',
						__( 'When an order earns its points', 'moksa-points-for-woocommerce' ),
						__( 'Processing: as soon as the order is paid (a refund later takes the points back). Completed: only once you mark the order completed.', 'moksa-points-for-woocommerce' ),
						'processing',
						array(
							'processing' => __( 'Processing or completed', 'moksa-points-for-woocommerce' ),
							'completed'  => __( 'Completed only', 'moksa-points-for-woocommerce' ),
						)
					),
					self::text( 'moksafopoi_earn_preset_meta_keys', __( 'Use points already stored on the order', 'moksa-points-for-woocommerce' ), __( 'Order meta keys (comma separated) that already hold the points an order earns, e.g. orders created by an ERP or POS, or by a previous points plugin. When an order has one of these keys, it earns exactly that value and is not recalculated. Leave empty to always calculate.', 'moksa-points-for-woocommerce' ), '', 'ywpar_points_from_cart' ),
					self::toggle( 'moksafopoi_earn_include_shipping', __( 'Earning base includes shipping', 'moksa-points-for-woocommerce' ), __( 'When checked, shipping is also included in the earning base (excluded by default; only the product amount counts).', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_earn_include_tax', __( 'Earning base includes tax', 'moksa-points-for-woocommerce' ), __( 'When checked, tax is also included in the earning base (excluded by default; only the product amount counts).', 'moksa-points-for-woocommerce' ) ),
					self::number( 'moksafopoi_earn_max_per_order', __( 'Per-order earning cap', 'moksa-points-for-woocommerce' ), __( 'Maximum points awarded per order (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::plain_textarea( 'moksafopoi_external_order_match', __( 'External-source orders', 'moksa-points-for-woocommerce' ), __( 'Orders that mirror a sale made in another system (POS, ERP, marketplace), one rule per line: meta_key=value, meta_key (any value), or created_via:value. Use only meta your other system writes — never meta a customer can set (order attribution, billing or shipping fields are ignored). A cancellation still takes back earned points. Leave empty if you have none.', 'moksa-points-for-woocommerce' ), '', "source=pos\ncreated_via:pos" ),
					self::dep( self::toggle_on( 'moksafopoi_external_order_earn', __( 'External-source orders earn points', 'moksa-points-for-woocommerce' ), __( 'Uncheck if the other system awards points for these sales itself.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_external_order_match' ),
					self::dep(
						self::select(
							'moksafopoi_external_order_clawback',
							__( 'External-source orders: claw back earned points on', 'moksa-points-for-woocommerce' ),
							__( 'Which refunds take back the points such an order earned. "Real refunds only" skips the automatic full refund WooCommerce adds when someone just changes the order status to Refunded.', 'moksa-points-for-woocommerce' ),
							'explicit',
							array(
								'explicit' => __( 'Real refunds only (refund box or API), not a status change', 'moksa-points-for-woocommerce' ),
								'all'      => __( 'Every refund, including a status change to Refunded', 'moksa-points-for-woocommerce' ),
								'none'     => __( 'Never', 'moksa-points-for-woocommerce' ),
							)
						),
						'moksafopoi_external_order_match'
					),
					self::dep( self::toggle( 'moksafopoi_external_order_restore', __( 'External-source orders: give back spent points on refund', 'moksa-points-for-woocommerce' ), __( 'Off by default: the other system usually returns the points a customer spent there.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_external_order_match' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 30,
				'title'  => __( 'Role multiplier / spend-threshold multiplier', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Advanced earning multipliers. Final multiplier = membership tier (filter) × role multiplier × spend-threshold multiplier; category multipliers are applied row by row. Each multiplier is capped at 10×.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::dep( self::role_map( 'moksafopoi_role_multipliers', __( 'Role earning multiplier', 'moksa-points-for-woocommerce' ), __( 'Set an earning multiplier for each user role (default 1). Each customer\'s "highest role multiplier" is multiplied into their total earning.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_spendrules_enabled' ),
					self::dep( self::tier_map( 'moksafopoi_spend_bonus_tiers', __( 'Spend-threshold multiplier tiers', 'moksa-points-for-woocommerce' ), __( 'When the order\'s earnable base amount reaches the threshold, the entire earning is multiplied by the corresponding multiplier. Enter 0 to disable that tier.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_spendrules_enabled' ),
				),
			),
			array(
				'tab'    => 'redeem',
				'order'  => 50,
				'title'  => __( 'Buy a whole product with points only', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Lets members get a whole product for points alone, using a "Redeem the whole product for X points" button on the product page. This creates an NT$0 order. Set the points price for each product on the "General" tab of the product editor. Point deduction uses a per-user lock to prevent concurrent double-spending, and points are automatically refunded on failure.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_buywithpoints_enabled', __( 'Enable buy with points only', 'moksa-points-for-woocommerce' ), __( 'For products with a points price set, members can redeem the whole item directly with points on the product page (NT$0 order).', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'redeem',
				'order'  => 60,
				'title'  => __( 'Points transfer (between members)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Lets members send points to other members. Each transfer is booked once even when a member clicks twice, and the points sent always equal the points received. To show the transfer form, place the shortcode [moksafopoi_transfer] on My Account or any page.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_transfer_enabled', __( 'Enable points transfer', 'moksa-points-for-woocommerce' ), __( 'Members can send points to each other. To show the transfer form, use the shortcode [moksafopoi_transfer].', 'moksa-points-for-woocommerce' ) ),
					self::inline_row(
						__( 'Points per transfer', 'moksa-points-for-woocommerce' ),
						/* translators: 1: number box (minimum points), 2: number box (maximum points). */
						__( 'From %1$s to %2$s points per transfer', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_transfer_min', 'moksafopoi_transfer_max' ),
						__( 'Minimum points for a single transfer (default 1); maximum 0 = no limit.', 'moksa-points-for-woocommerce' ),
						'moksafopoi_transfer_enabled'
					),
					self::number( 'moksafopoi_transfer_min', __( 'Minimum points per transfer', 'moksa-points-for-woocommerce' ), __( 'Minimum points for a single transfer (default 1).', 'moksa-points-for-woocommerce' ), 1, '1', '1' ),
					self::number( 'moksafopoi_transfer_max', __( 'Maximum points per transfer', 'moksa-points-for-woocommerce' ), __( 'Maximum points for a single transfer (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::dep( self::number( 'moksafopoi_transfer_max_per_day', __( 'Daily transfer count limit per person', 'moksa-points-for-woocommerce' ), __( 'How many transfers a single member can send per day (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_transfer_enabled' ),
				),
			),
			array(
				'tab'    => 'general',
				'order'  => 30,
				'title'  => __( 'Points redemption rate', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets what points are worth at checkout: how many points redeem 1 unit of currency, plus the minimum, step and cap for each redemption.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::inline_row(
						__( 'Redemption rate', 'moksa-points-for-woocommerce' ),
						/* translators: %1$s: number box (points needed for NT$1 off). */
						__( '%1$s points = NT$1 off', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_redeem_rate' ),
						__( 'How many points are needed to redeem 1 unit of currency (default 100 points = NT$1).', 'moksa-points-for-woocommerce' ),
						'moksafopoi_checkoutredeem_enabled'
					),
					self::inline_row(
						__( 'Minimum and step', 'moksa-points-for-woocommerce' ),
						/* translators: 1: number box (minimum points), 2: number box (points per step). */
						__( 'At least %1$s points, in steps of %2$s points', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_redeem_min_points', 'moksafopoi_redeem_step' ),
						__( 'Below the minimum, redemption cannot be used; each redemption applies points in whole steps (default 100 and 100).', 'moksa-points-for-woocommerce' ),
						'moksafopoi_checkoutredeem_enabled'
					),
					self::inline_row(
						__( 'Discount cap', 'moksa-points-for-woocommerce' ),
						/* translators: 1: number box (percentage of the subtotal), 2: number box (amount per order). */
						__( 'At most %1$s percent of the subtotal and NT$%2$s per order', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_redeem_max_percent', 'moksafopoi_redeem_max_fixed' ),
						__( 'The share of the redeemable subtotal points can offset (default 100), and the most per order (0 = no limit).', 'moksa-points-for-woocommerce' ),
						'moksafopoi_checkoutredeem_enabled'
					),
					self::inline_row(
						__( 'Minimum order', 'moksa-points-for-woocommerce' ),
						/* translators: %1$s: number box (product subtotal needed before points can be used). */
						__( 'Points can be used once products reach NT$%1$s', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_redeem_min_order' ),
						__( 'Product subtotal including tax, before coupons; shipping is not counted (0 = no minimum).', 'moksa-points-for-woocommerce' ),
						'moksafopoi_checkoutredeem_enabled'
					),
					self::number( 'moksafopoi_redeem_rate', __( 'Points per NT$1 redeemed', 'moksa-points-for-woocommerce' ), __( 'How many points are needed to redeem 1 unit of currency (default 100 points = NT$1).', 'moksa-points-for-woocommerce' ), 100, '1', '1' ),
					self::text( 'moksafopoi_redeem_fee_label', __( 'Name of the points discount line', 'moksa-points-for-woocommerce' ), __( 'Shown on the cart, order and invoice. Leave empty for the default ("Points redemption", translated). Set a fixed name if reports or an ERP match on it; {points} is replaced by the number of points used.', 'moksa-points-for-woocommerce' ), '', __( 'Points redemption', 'moksa-points-for-woocommerce' ) ),
					self::number( 'moksafopoi_redeem_min_points', __( 'Minimum redeemable points', 'moksa-points-for-woocommerce' ), __( 'Below this number of points, redemption cannot be used (default 100).', 'moksa-points-for-woocommerce' ), 100, '0', '1' ),
					self::number( 'moksafopoi_redeem_step', __( 'Redemption increment (points)', 'moksa-points-for-woocommerce' ), __( 'How many points each redemption applies per unit (default 100).', 'moksa-points-for-woocommerce' ), 100, '1', '1' ),
					self::number( 'moksafopoi_redeem_max_percent', __( 'Maximum cart discount %', 'moksa-points-for-woocommerce' ), __( 'Maximum percentage of the redeemable subtotal that points can offset (default 100).', 'moksa-points-for-woocommerce' ), 100, '0', '1' ),
					self::number( 'moksafopoi_redeem_max_fixed', __( 'Per-order redemption cap (NT$)', 'moksa-points-for-woocommerce' ), __( 'Maximum amount that points can offset per order (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::number( 'moksafopoi_redeem_min_order', __( 'Minimum order to redeem (NT$)', 'moksa-points-for-woocommerce' ), __( 'Product subtotal including tax, before coupons, that the cart must reach before points can be used (0 = no minimum).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
				),
			),
			array(
				'tab'    => 'redeem',
				'order'  => 30,
				'title'  => __( 'Redemption condition restrictions', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Limits which products and which members can pay with points, and whether points can be combined with coupons. Leave a field empty for no limit.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::term_select( 'moksafopoi_redeem_only_cats', __( 'Limit redeemable categories', 'moksa-points-for-woocommerce' ), __( 'Only amounts from these product categories (including subcategories) can be paid with points. Multiple selection allowed; leave empty to make all products eligible.', 'moksa-points-for-woocommerce' ), 'product_cat', '' ),
					self::text( 'moksafopoi_redeem_min_tier', __( 'Minimum membership tier for redemption', 'moksa-points-for-woocommerce' ), __( 'Only members at this tier and above can pay with points. Enter the membership tier code, for example gold. This restriction is automatically ignored when no member plugin is installed.', 'moksa-points-for-woocommerce' ), '' ),
					self::toggle( 'moksafopoi_redeem_block_with_coupon', __( 'Disable points redemption when a coupon is present', 'moksa-points-for-woocommerce' ), __( 'When a coupon is already applied to the cart, points redemption is not allowed (coupon or points, not both).', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 50,
				'title'  => __( 'One-time earning bonuses (signup / first purchase)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Reward members once for registering and once for their first purchase. Off by default (0). Requires the "Earning triggers" module to be enabled.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::number( 'moksafopoi_signup_bonus', __( 'Registration bonus points', 'moksa-points-for-woocommerce' ), __( 'Points awarded once when a member registers (0 = off).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::number( 'moksafopoi_first_order_bonus', __( 'First-purchase bonus points', 'moksa-points-for-woocommerce' ), __( 'Points awarded once when a member completes their first purchase (0 = off).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 60,
				'title'  => __( 'Completed profile bonus', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Points given once per member, ever, the first time every field ticked below is filled in. Emptying the fields later takes nothing back, and filling them again pays nothing more.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::number( \Moksafopoi\Support\ProfileBonus::OPT_POINTS, __( 'Completed profile points', 'moksa-points-for-woocommerce' ), __( '0 = off.', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::toggle( \Moksafopoi\Support\ProfileBonus::OPT_NEED_PREFIX . 'first_name', __( 'Requires: first name', 'moksa-points-for-woocommerce' ), __( 'Account first name or billing first name.', 'moksa-points-for-woocommerce' ), 'yes' ),
					self::toggle( \Moksafopoi\Support\ProfileBonus::OPT_NEED_PREFIX . 'last_name', __( 'Requires: last name', 'moksa-points-for-woocommerce' ), __( 'Account last name or billing last name.', 'moksa-points-for-woocommerce' ), 'yes' ),
					self::toggle( \Moksafopoi\Support\ProfileBonus::OPT_NEED_PREFIX . 'phone', __( 'Requires: phone', 'moksa-points-for-woocommerce' ), __( 'Billing phone, with at least 8 digits.', 'moksa-points-for-woocommerce' ), 'yes' ),
					self::toggle( \Moksafopoi\Support\ProfileBonus::OPT_NEED_PREFIX . 'address', __( 'Requires: billing address', 'moksa-points-for-woocommerce' ), __( 'Street, city and postcode of the billing address.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( \Moksafopoi\Support\ProfileBonus::OPT_NEED_PREFIX . 'birthday', __( 'Requires: birthday', 'moksa-points-for-woocommerce' ), __( 'Needs the birthday field below switched on (or a member plugin that collects birthdays).', 'moksa-points-for-woocommerce' ), 'yes' ),
					self::toggle( \Moksafopoi\Support\ProfileBonus::OPT_AFTER_ORDER, __( 'Only after a completed order', 'moksa-points-for-woocommerce' ), __( 'On by default: the bonus waits until the member has at least one completed order, so opening accounts just to collect it is not worth it. If that order is later cancelled or refunded and no other completed order is left, the bonus is taken back.', 'moksa-points-for-woocommerce' ), 'yes' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 70,
				'title'  => __( 'Check-in / birthday earning (repeatable trigger)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Points for a daily check-in (once a day) and a birthday gift (once a year). Birthdays come from the member plugin or from the birthday field below. To show the check-in button, place the shortcode [moksafopoi_checkin] on a member page.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::number( 'moksafopoi_checkin_bonus', __( 'Daily check-in points', 'moksa-points-for-woocommerce' ), __( 'Points a member earns for each daily check-in (0 = off).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::number( 'moksafopoi_birthday_bonus', __( 'Birthday gift points', 'moksa-points-for-woocommerce' ), __( 'Points automatically given on a member\'s birthday, once per year (0 = off). Birthdays come from the user meta key below, or from a member plugin when the key is empty.', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::text( \Moksafopoi\Support\BirthdayIndex::OPTION_KEY, __( 'Birthday user meta key', 'moksa-points-for-woocommerce' ), __( 'The user meta key that holds each member\'s birthday, for example one filled by a checkout field or a previous points plugin. Leave empty to use a member plugin. After changing it, the birthday list is rebuilt in the background.', 'moksa-points-for-woocommerce' ), '', 'birthday' ),
					self::select(
						\Moksafopoi\Support\BirthdayIndex::OPTION_FORMAT,
						__( 'Birthday format', 'moksa-points-for-woocommerce' ),
						__( 'How the date is written in that meta key.', 'moksa-points-for-woocommerce' ),
						'ymd',
						array(
							'ymd' => __( 'Year-month-day (2000-12-31 or 2000/12/31)', 'moksa-points-for-woocommerce' ),
							'mdy' => __( 'Month-day-year (12/31/2000)', 'moksa-points-for-woocommerce' ),
							'dmy' => __( 'Day-month-year (31/12/2000)', 'moksa-points-for-woocommerce' ),
						)
					),
					self::select(
						'moksafopoi_birthday_award_on',
						__( 'When to give the birthday gift', 'moksa-points-for-woocommerce' ),
						__( 'On the birthday itself, or on the first day of the birthday month.', 'moksa-points-for-woocommerce' ),
						'day',
						array(
							'day'   => __( 'On the birthday', 'moksa-points-for-woocommerce' ),
							'month' => __( 'On the first day of the birthday month', 'moksa-points-for-woocommerce' ),
						)
					),
					self::select(
						\Moksafopoi\Support\BirthdayField::OPT_MODE,
						__( 'Birthday field for members', 'moksa-points-for-woocommerce' ),
						__( 'Let members enter their date of birth. It is saved in the birthday user meta key above (when that is empty, this plugin\'s own key is used and filled in above). Hidden when Moksa Member already collects birthdays.', 'moksa-points-for-woocommerce' ),
						'off',
						array(
							'off'      => __( 'Off', 'moksa-points-for-woocommerce' ),
							'account'  => __( 'My Account → Account details', 'moksa-points-for-woocommerce' ),
							'checkout' => __( 'My Account and checkout', 'moksa-points-for-woocommerce' ),
						)
					),
					self::select(
						\Moksafopoi\Support\BirthdayField::OPT_EDITABLE,
						__( 'Changing the birthday', 'moksa-points-for-woocommerce' ),
						__( 'Staff can always correct it on the user\'s profile screen. A member who changes an already-filled birthday gets no birthday gift for the rest of that year, and a newly entered birthday earns the gift only from 30 days after it was entered.', 'moksa-points-for-woocommerce' ),
						'once',
						array(
							'once'   => __( 'Cannot be changed once filled in', 'moksa-points-for-woocommerce' ),
							'always' => __( 'Members can change it any time', 'moksa-points-for-woocommerce' ),
						)
					),
					self::toggle( \Moksafopoi\Support\BirthdayField::OPT_REQUIRED, __( 'Birthday required on My Account', 'moksa-points-for-woocommerce' ), __( 'Members must fill it in to save their account details. It is never required at checkout.', 'moksa-points-for-woocommerce' ) ),
					self::number( 'moksafopoi_line_link_bonus', __( 'Points for linking LINE', 'moksa-points-for-woocommerce' ), __( 'Given once per member, ever, when they link their LINE account through Moksa for LINE (version 1.2.0 or later). Linking again later or switching LINE accounts pays nothing more (0 = off).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::number( 'moksafopoi_anniversary_bonus', __( 'Membership anniversary gift points', 'moksa-points-for-woocommerce' ), __( 'Points automatically given on a member\'s registration anniversary, once per year (0 = off; based only on the registration date, no birthday data needed).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::number( 'moksafopoi_review_bonus', __( 'Product review points', 'moksa-points-for-woocommerce' ), __( 'Points a member can earn for each approved product review (default 20; 0 = off).', 'moksa-points-for-woocommerce' ), 20, '0', '1' ),
					self::number( 'moksafopoi_review_max_per_product', __( 'Points-eligible reviews per product (count)', 'moksa-points-for-woocommerce' ), __( 'The maximum number of reviews for which the same member can be rewarded for the same product, preventing review farming for points (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 110,
				'title'  => __( 'Total earning cap (anti-abuse safeguard)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Limit how many points each member can earn in total from all sources combined within a period, preventing campaign stacking from being abused. This is a "total" cap, a different dimension from the "per-order cap" or "how many times per day per action". Off by default. Purchase-based earning and system sources (transfer in / point purchase / import / scheduled / manual) are always automatically excluded and not subject to this cap.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::select(
						'moksafopoi_earn_cap_period',
						__( 'Cap period', 'moksa-points-for-woocommerce' ),
						__( 'Which period is used to calculate the total earning cap. Off = not applied.', 'moksa-points-for-woocommerce' ),
						'off',
						array(
							'off'   => __( 'Off (no limit)', 'moksa-points-for-woocommerce' ),
							'day'   => __( 'Daily', 'moksa-points-for-woocommerce' ),
							'week'  => __( 'Weekly (starting Monday)', 'moksa-points-for-woocommerce' ),
							'month' => __( 'Monthly', 'moksa-points-for-woocommerce' ),
							'year'  => __( 'Yearly', 'moksa-points-for-woocommerce' ),
							'total' => __( 'Cumulative (lifetime)', 'moksa-points-for-woocommerce' ),
						)
					),
					self::number( 'moksafopoi_earn_cap_amount', __( 'Cap earnable per period (points)', 'moksa-points-for-woocommerce' ), __( 'The maximum points that can be earned from all (non-excluded) sources combined within that period (0 = no limit). The excess is automatically trimmed and not recorded.', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::textarea( 'moksafopoi_earn_cap_exclude_sources', __( 'Excluded sources', 'moksa-points-for-woocommerce' ), __( 'Earning sources not counted toward the cap (one per line or comma-separated). By default, purchase-based earning spend_rule is excluded so high-spending members are not mistakenly blocked. You can enter: spend_rule, coupon_redeemed, signup, review, first_order, checkin, birthday.', 'moksa-points-for-woocommerce' ), 'spend_rule', 'spend_rule' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 120,
				'title'  => __( 'Earning exclusion list (staff / wholesale / test accounts)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Roles or accounts on this list will never earn any points (all earning sources are not recorded); spending points, store credit, and manual support adjustments are unaffected. Leaving both fields empty = exclude no one.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::textarea( 'moksafopoi_exclude_roles', __( 'Excluded roles', 'moksa-points-for-woocommerce' ), __( 'Role slugs, one per line or comma-separated, for example: administrator, shop_manager, wholesale_customer.', 'moksa-points-for-woocommerce' ), '', 'shop_manager' ),
					self::textarea( 'moksafopoi_exclude_users', __( 'Excluded accounts', 'moksa-points-for-woocommerce' ), __( 'Member ID / email / username, one per line or comma-separated. Items that cannot be found are automatically ignored.', 'moksa-points-for-woocommerce' ), '', '123, tester@example.com' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 80,
				'title'  => __( 'Refer a friend to earn points', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Members share a personal link; when a friend signs up and completes a first purchase, both earn points (once per friend, with a cap you can set per period). To show the member\'s link, use the shortcode [moksafopoi_referral].', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_referral_enabled', __( 'Refer a friend to earn points', 'moksa-points-for-woocommerce' ), __( 'Members refer friends with a personal link; both earn points after the friend completes a first purchase. To show the link, use the shortcode [moksafopoi_referral].', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::number( 'moksafopoi_referral_reward', __( 'Referrer reward points', 'moksa-points-for-woocommerce' ), __( 'Points the referrer can earn when the friend completes their first purchase (0 = none).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_referral_enabled' ),
					self::dep( self::number( 'moksafopoi_referral_friend_reward', __( 'Referred friend reward points', 'moksa-points-for-woocommerce' ), __( 'Extra points the referred friend can earn when completing their first purchase (0 = none).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_referral_enabled' ),
					self::dep( self::number( 'moksafopoi_referral_min_order', __( 'Qualifying order threshold (NT$)', 'moksa-points-for-woocommerce' ), __( 'The friend\'s order product subtotal must reach this amount to count as a qualifying referral (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_referral_enabled' ),
					self::inline_row(
						__( 'Referral cap', 'moksa-points-for-woocommerce' ),
						/* translators: 1: number box (most rewarded referrals), 2: period list (daily, weekly…). */
						__( 'At most %1$s rewarded referrals per referrer, %2$s', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_referral_cap', 'moksafopoi_referral_cap_period' ),
						__( 'The maximum number of referrals for which the same referrer can be rewarded within each period (0 = no limit).', 'moksa-points-for-woocommerce' ),
						'moksafopoi_referral_enabled'
					),
					self::number( 'moksafopoi_referral_cap', __( 'Referral cap per period (count)', 'moksa-points-for-woocommerce' ), __( 'The maximum number of referrals for which the same referrer can be rewarded within each period (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::select(
						'moksafopoi_referral_cap_period',
						__( 'Referral cap period', 'moksa-points-for-woocommerce' ),
						__( 'Calculated together with the count cap above.', 'moksa-points-for-woocommerce' ),
						'all',
						array(
							'day'   => __( 'Daily', 'moksa-points-for-woocommerce' ),
							'week'  => __( 'Weekly', 'moksa-points-for-woocommerce' ),
							'month' => __( 'Monthly', 'moksa-points-for-woocommerce' ),
							'year'  => __( 'Yearly', 'moksa-points-for-woocommerce' ),
							'all'   => __( 'No time limit', 'moksa-points-for-woocommerce' ),
						)
					),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 90,
				'title'  => __( 'Referral sign-up reward', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Extra points for the referrer when a friend registers through their link. It is recorded as pending at registration and paid only after the friend\'s first order is completed (delivered) and the return period has passed without a refund. Self-referrals are refused: the same network address, browser, mailbox, throwaway mailboxes, or the same phone, e-mail or address on the first order. Friends who registered before this was first switched on do not count. Needs the "Refer a friend" module; its first-purchase reward above is separate.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::number( \Moksafopoi\Modules\Referral\SignupReward::OPT_REWARD, __( 'Referrer points per registered friend', 'moksa-points-for-woocommerce' ), __( '0 = off. The friend gets the normal registration bonus, nothing extra.', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
					self::number( \Moksafopoi\Modules\Referral\SignupReward::OPT_HOLD, __( 'Return period (days)', 'moksa-points-for-woocommerce' ), __( 'Counted from the day the friend\'s first order is marked completed (delivered), not from the order date. 7 matches the 7-day cooling-off period for online purchases in Taiwan (0–60).', 'moksa-points-for-woocommerce' ), 7, '0', '1' ),
					self::number( \Moksafopoi\Modules\Referral\SignupReward::OPT_CAP, __( 'Most rewards per referrer per month', 'moksa-points-for-woocommerce' ), __( 'Rewards over the limit move to the next month, up to three times (0 = no limit).', 'moksa-points-for-woocommerce' ), 10, '0', '1' ),
					self::plain_textarea( \Moksafopoi\Support\ReferralGuard::OPT_BLOCKED, __( 'More blocked mailbox domains', 'moksa-points-for-woocommerce' ), __( 'One per line, added to the built-in list of throwaway mailbox domains.', 'moksa-points-for-woocommerce' ), '', 'example-temp-mail.com' ),
				),
			),
			array(
				'tab'    => 'redeem',
				'order'  => 40,
				'title'  => __( 'Store credit economy (purchase cashback / redemption)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets how much store credit customers get back on purchases, and how much of a cart store credit can pay for. Requires the "Cashback" / "Wallet checkout redemption" module to be enabled.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::inline_row(
						__( 'Cashback', 'moksa-points-for-woocommerce' ),
						/* translators: 1: number box (percentage), 2: list (product subtotal / order total). */
						__( 'Give back %1$s percent of the %2$s as store credit', 'moksa-points-for-woocommerce' ),
						array( 'moksafopoi_cashback_rate', 'moksafopoi_cashback_basis' ),
						__( 'What percentage of the order amount is returned as store credit (0 = no cashback).', 'moksa-points-for-woocommerce' ),
						'moksafopoi_cashback_enabled'
					),
					self::number( 'moksafopoi_cashback_rate', __( 'Cashback %', 'moksa-points-for-woocommerce' ), __( 'What percentage of the order amount is returned as store credit (0 = no cashback).', 'moksa-points-for-woocommerce' ), 0, '0', '0.1' ),
					self::select(
						'moksafopoi_cashback_basis',
						__( 'Cashback calculation base', 'moksa-points-for-woocommerce' ),
						__( 'Calculate cashback based on the product subtotal (excluding tax) or the order total.', 'moksa-points-for-woocommerce' ),
						'subtotal',
						array(
							'subtotal' => __( 'Product subtotal (excluding tax)', 'moksa-points-for-woocommerce' ),
							'total' => __( 'Order total', 'moksa-points-for-woocommerce' ),
						)
					),
					self::dep( self::number( 'moksafopoi_cashback_min_spend', __( 'Cashback threshold (NT$)', 'moksa-points-for-woocommerce' ), __( 'Cashback applies only when the order base reaches this amount (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_cashback_enabled' ),
					self::dep( self::number( 'moksafopoi_cashback_max', __( 'Cashback cap per order (NT$)', 'moksa-points-for-woocommerce' ), __( 'The maximum store credit returned for a single order (0 = no limit).', 'moksa-points-for-woocommerce' ), 0, '0', '1' ), 'moksafopoi_cashback_enabled' ),
					self::dep( self::text( 'moksafopoi_wallet_fee_label', __( 'Name of the store credit discount line', 'moksa-points-for-woocommerce' ), __( 'Shown on the cart, order and invoice. Leave empty for the default ("Store credit redemption", translated). Set a fixed name if reports or an ERP match on it; {amount} is replaced by the amount used.', 'moksa-points-for-woocommerce' ), '', __( 'Store credit redemption', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_wallet_enabled' ),
					self::dep( self::number( 'moksafopoi_wallet_max_percent', __( 'Store credit max cart offset %', 'moksa-points-for-woocommerce' ), __( 'The maximum percentage of the redeemable subtotal that store credit can offset at checkout (default 100).', 'moksa-points-for-woocommerce' ), 100, '0', '1' ), 'moksafopoi_wallet_enabled' ),
				),
			),
			array(
				'tab'    => 'advanced',
				'title'  => __( 'Multi-currency rates', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sets separate earning and redemption rates for each currency, needed only when your store sells in more than one currency (WPML / Aelia / FOX / WOOCS). Order totals arrive in the customer\'s currency, so a rate calibrated for your base currency would award wildly different amounts for the same real spend. Leave a row blank to convert the base rate with your currency plugin\'s own exchange rate.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::currency_map( 'moksafopoi_currency_rates', __( 'Per-currency rates', 'moksa-points-for-woocommerce' ), __( 'Points earned per 1 unit, and points needed to redeem 1 unit, for each currency you sell in.', 'moksa-points-for-woocommerce' ) ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 40,
				'title'  => __( 'Per-payment-method bonus', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Give extra points for paying with a particular method. Payment methods do not cost the store the same, and points are the cheapest way to steer customers towards the cheaper one. 1 = no change; the bonus stacks with the other multipliers under the same 10x ceiling.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::dep( self::gateway_map( 'moksafopoi_gateway_multipliers', __( 'Payment method multipliers', 'moksa-points-for-woocommerce' ), __( 'One row per payment method installed on this store.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_spendrules_enabled' ),
				),
			),
			array(
				'tab'    => 'earn',
				'order'  => 100,
				'title'  => __( 'WooCommerce Subscriptions', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Only applies when the WooCommerce Subscriptions extension is installed. Renewal orders already earn like any other paid order; these settings decide whether that is what you want. A renewal never counts as a first purchase.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle_on( 'moksafopoi_subs_renewal_earn', __( 'Renewals earn points', 'moksa-points-for-woocommerce' ), __( 'On by default. Turn off to give no points at all on subscription renewals.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::number( 'moksafopoi_subs_renewal_multiplier', __( 'Renewal multiplier', 'moksa-points-for-woocommerce' ), __( 'Multiply earning on renewal orders (1 = same as a normal order, max 10). Staying subscribed is exactly the behaviour worth rewarding.', 'moksa-points-for-woocommerce' ), 1, '0', '0.1' ), 'moksafopoi_subs_renewal_earn' ),
					self::number( 'moksafopoi_subs_signup_bonus', __( 'Subscription sign-up bonus', 'moksa-points-for-woocommerce' ), __( 'One-off points when a subscription first becomes active (0 = off). Paid once per subscription.', 'moksa-points-for-woocommerce' ), 0, '0', '1' ),
				),
			),
			array(
				'tab'    => 'advanced',
				'title'  => __( 'LINE notifications', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sends members a LINE message when they earn or redeem points, or when points are about to expire, through the LINE Messaging API. LINE Notify was shut down in 2025 and is not used. Members link their LINE account in the membership plugin; anyone who has not linked is simply skipped. Messages are queued, so LINE can never slow down checkout.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_linenotify_enabled', __( 'LINE notifications', 'moksa-points-for-woocommerce' ), __( 'Enable the LINE sender. Nothing is sent until a channel access token and at least one event are set.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::secret( 'moksafopoi_line_token', __( 'Channel access token', 'moksa-points-for-woocommerce' ), __( 'The long-lived channel access token of your LINE Messaging API channel.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_linenotify_enabled' ),
					self::dep( self::text( 'moksafopoi_line_meta_key', __( 'User-meta key holding the LINE ID', 'moksa-points-for-woocommerce' ), __( 'Where a member\'s LINE userId is stored. Leave blank for the membership plugin default (_moformember_line_user_id).', 'moksa-points-for-woocommerce' ), '', '_moformember_line_user_id' ), 'moksafopoi_linenotify_enabled' ),
					self::dep( self::toggle( 'moksafopoi_line_on_earned', __( 'Send: points earned', 'moksa-points-for-woocommerce' ), __( 'Message the member when points are credited.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_linenotify_enabled' ),
					self::dep( self::toggle( 'moksafopoi_line_on_redeemed', __( 'Send: points redeemed', 'moksa-points-for-woocommerce' ), __( 'Message the member when points are spent.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_linenotify_enabled' ),
					self::dep( self::toggle( 'moksafopoi_line_on_expiring', __( 'Send: points expiring soon', 'moksa-points-for-woocommerce' ), __( 'Message the member alongside the expiry reminder e-mail (same idempotent batch, so no duplicates).', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_linenotify_enabled' ),
				),
			),
			array(
				'tab'    => 'advanced',
				'title'  => __( 'Outbound webhooks', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Sends points events to your email marketing, CRM or automation platform, such as Klaviyo, Brevo, n8n, Zapier or a LINE bot. Deliveries are queued, so a slow endpoint never delays checkout, and each one is signed so the receiver can verify it. Internal / loopback addresses are refused.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_webhooks_enabled', __( 'Outbound webhooks', 'moksa-points-for-woocommerce' ), __( 'Enable the webhook sender. Nothing is sent until an endpoint URL and at least one event are set below.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::text( 'moksafopoi_webhook_url', __( 'Endpoint URL', 'moksa-points-for-woocommerce' ), __( 'The https:// URL each event is POSTed to as JSON.', 'moksa-points-for-woocommerce' ), '', 'https://hooks.example.com/moksa-points' ), 'moksafopoi_webhooks_enabled' ),
					self::dep( self::secret( 'moksafopoi_webhook_secret', __( 'Signing secret', 'moksa-points-for-woocommerce' ), __( 'Required: nothing is sent until it is set (use at least 32 random characters). Each delivery carries X-Moksafopoi-Signature-V2: t=TIME,v1=HMAC-SHA256("TIME.BODY", secret) — reject old times and repeated X-Moksafopoi-Event-Id values — and, for older receivers, X-Moksafopoi-Signature: sha256=HMAC(body, secret). Failed deliveries are retried after 1, 5 and 30 minutes.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_webhooks_enabled' ),
					self::dep( self::toggle( 'moksafopoi_webhook_include_email', __( 'Include the member e-mail', 'moksa-points-for-woocommerce' ), __( 'Off by default: the payload identifies members by user ID only. Turn on when your ESP needs the e-mail address to match a contact.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_webhooks_enabled' ),
					self::dep( self::toggle( 'moksafopoi_webhook_points_earned', __( 'Send: points earned', 'moksa-points-for-woocommerce' ), __( 'POST an event whenever points are credited.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_webhooks_enabled' ),
					self::dep( self::toggle( 'moksafopoi_webhook_points_redeemed', __( 'Send: points redeemed', 'moksa-points-for-woocommerce' ), __( 'POST an event whenever points are spent.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_webhooks_enabled' ),
					self::dep( self::toggle( 'moksafopoi_webhook_points_expiring', __( 'Send: points expiring soon', 'moksa-points-for-woocommerce' ), __( 'POST an event alongside the expiry reminder e-mail (same idempotent batch, so no duplicates).', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_webhooks_enabled' ),
					self::dep( self::toggle( 'moksafopoi_webhook_quest_completed', __( 'Send: quest completed', 'moksa-points-for-woocommerce' ), __( 'POST an event when a member finishes a quest.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_webhooks_enabled' ),
				),
			),
			array(
				'tab'    => 'advanced',
				'title'  => __( 'AI and external access (MCP)', 'moksa-points-for-woocommerce' ),
				'desc'   => __( 'Opens points features to AI assistants, headless storefronts and store systems. Ability registration is off until you switch it on, and every ability is capability-checked, so an assistant can never do more than you could by hand. The external MCP server is off until you switch it on.', 'moksa-points-for-woocommerce' ),
				'fields' => array(
					self::toggle( 'moksafopoi_restapi_enabled', __( 'Customer REST API', 'moksa-points-for-woocommerce' ), __( 'Read-only endpoints for a headless storefront or app: points/v1/me and points/v1/me/history. They always serve the logged-in customer only — there is no user_id parameter, so one member can never read another.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_storeapi_enabled', __( 'Store system API (ERP / POS)', 'moksa-points-for-woocommerce' ), __( 'Lets your ERP or POS read any member\'s balance and add or deduct points, server to server. Off by default. Reading: points/v1/users/{id}, and a moksa_points field in the WooCommerce customer API; adding or deducting: POST points/v1/users/{id}/adjust. Every call needs a reference (case-sensitive), and the same reference is never booked twice; a deduction larger than the balance is refused. Each outside system calls with its own API key, made under Settings › Connectors; a WooCommerce API key can read the moksa_points field only.', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::text( 'moksafopoi_store_api_ips', __( 'Store system API: allowed addresses', 'moksa-points-for-woocommerce' ), __( 'Accept store system calls only from these IP addresses (comma separated); any other address is refused. Optional: leave empty to allow any address. Behind a proxy or CDN the address seen here may be the proxy\'s.', 'moksa-points-for-woocommerce' ), '', '203.0.113.10' ), 'moksafopoi_storeapi_enabled' ),
					self::toggle( 'moksafopoi_abilities_enabled', __( 'Points AI abilities (Abilities)', 'moksa-points-for-woocommerce' ), __( 'Register points features as WordPress AI abilities (Abilities) for use by AI assistants.', 'moksa-points-for-woocommerce' ) ),
					self::toggle( 'moksafopoi_mcp_enabled', __( 'MCP module', 'moksa-points-for-woocommerce' ), __( 'Load the MCP server module (still requires the "External MCP server" toggle below to actually open access).', 'moksa-points-for-woocommerce' ) ),
					self::dep( self::toggle( 'moksafopoi_mcp_server_enabled', __( 'External MCP server', 'moksa-points-for-woocommerce' ), __( 'Open points abilities to external AI tools (MCP). Read-only tools only, unless you tick changes below. Off by default.', 'moksa-points-for-woocommerce' ) ), 'moksafopoi_mcp_enabled' ),
					array(
						'id'      => \Moksafopoi\Mcp\Provider::TOOLS_OPTION,
						'type'    => 'mcp_tools',
						'default' => array(),
						'depends' => 'moksafopoi_mcp_server_enabled',
						'title'   => __( 'Changes AI tools may make over MCP', 'moksa-points-for-woocommerce' ),
						'desc'    => __( 'None are ticked by default. Each change is first proposed with a summary, and only carried out when the AI tool confirms it with a one-time token (valid for 10 minutes, usable once). Each one also needs its own permission on the account the AI tool signs in with. Changing settings is never offered over MCP.', 'moksa-points-for-woocommerce' ),
					),
					self::dep( self::number( 'moksafopoi_mcp_destructive_limit', __( 'Changes carried out per hour (per account)', 'moksa-points-for-woocommerce' ), __( 'Cap on how many changes one account may carry out over MCP per hour (0 = no limit). When several Moksa plugins set a cap, the strictest one applies. Every call, allowed or refused, is recorded in the MCP call log on the Tools page.', 'moksa-points-for-woocommerce' ), 20, '0', '1' ), 'moksafopoi_mcp_server_enabled' ),
				),
			),
		);
	}

	/**
	 * Every option key this screen owns (field id == option key), across all tabs. This is the single
	 * source of truth for what 匯出 dumps and 匯入 is allowed to write — an uploaded key not in this
	 * list is skipped, so import can never inject an arbitrary option.
	 *
	 * @return array<int,string>
	 */
	public static function known_keys(): array {
		$keys = array();
		foreach ( self::groups() as $group ) {
			foreach ( $group['fields'] as $field ) {
				if ( isset( $field['id'] ) && '' !== (string) $field['id'] ) {
					$keys[] = (string) $field['id'];
				}
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Re-sanitise ONE imported value by its declared field type — the same rules {@see handle()} uses
	 * on a normal save, applied to a decoded JSON value instead of $_POST. Returns
	 * ['ok'=>true,'value'=>…] with the safe value to store, or ['ok'=>false] to skip the key.
	 *
	 * @param mixed $raw
	 * @return array{ok:bool,value?:mixed}
	 */
	public static function sanitize_option_for_import( string $key, $raw ): array {
		$field = self::field_for( $key );
		if ( null === $field ) {
			return array( 'ok' => false );
		}
		$type = (string) ( $field['type'] ?? 'toggle' );

		switch ( $type ) {
			case 'secret':
				return array( 'ok' => false ); // Secrets are never imported.
			case 'mcp_tools':
				return array( 'ok' => false ); // MCP change tools are ticked on the site itself, never imported.

			case 'term_select':
				// The comma-separated list the picker stores: term ids, or slugs written by hand.
				$parts = is_array( $raw ) ? array_filter( $raw, 'is_scalar' ) : ( is_scalar( $raw ) ? (array) preg_split( '/[\s,]+/', (string) $raw ) : array() );
				$terms = array();
				foreach ( $parts as $part ) {
					$part = trim( (string) $part );
					$term = is_numeric( $part ) ? (string) absint( $part ) : sanitize_title( $part );
					if ( '' !== $term && '0' !== $term ) {
						$terms[ $term ] = $term;
					}
				}
				return array(
					'ok'    => true,
					'value' => implode( ',', array_values( $terms ) ),
				);

			case 'text':
				$val = sanitize_text_field( is_scalar( $raw ) ? (string) $raw : '' );
				if ( '' === $val ) {
					$val = (string) ( $field['default'] ?? '' );
				}
				return array(
					'ok' => true,
					'value' => $val,
				);

			case 'textarea':
				$val     = ! empty( $field['plain'] )
					? sanitize_textarea_field( is_scalar( $raw ) ? (string) $raw : '' )
					: wp_kses_post( is_scalar( $raw ) ? (string) $raw : '' );
				$default = (string) ( $field['default'] ?? '' );
				if ( '' === trim( $val ) && '' !== $default ) {
					$val = $default;
				}
				return array(
					'ok' => true,
					'value' => $val,
				);

			case 'number':
				if ( ! is_scalar( $raw ) || ! is_numeric( (string) $raw ) ) {
					return array( 'ok' => false );
				}
				$num = max( 0.0, (float) $raw );
				$val = ( floor( $num ) === $num ) ? (string) (int) $num : (string) $num;
				return array(
					'ok' => true,
					'value' => $val,
				);

			case 'select':
				$choices = (array) ( $field['choices'] ?? array() );
				$val     = is_scalar( $raw ) ? (string) $raw : '';
				if ( ! isset( $choices[ $val ] ) ) {
					$val = (string) ( $field['default'] ?? '' );
				}
				return array(
					'ok' => true,
					'value' => $val,
				);

			case 'color':
				$default = (string) ( $field['default'] ?? '' );
				$raw_s   = is_scalar( $raw ) ? (string) $raw : '';
				if ( '' === $raw_s ) {
					return array(
						'ok' => true,
						'value' => $default,
					);
				}
				$hex = sanitize_hex_color( $raw_s );
				return array(
					'ok' => true,
					'value' => ( is_string( $hex ) && '' !== $hex ) ? $hex : $default,
				);

			case 'role_map':
				return array(
					'ok' => true,
					'value' => self::import_role_map( $raw ),
				);

			case 'tier_map':
				return array(
					'ok' => true,
					'value' => self::import_tier_map( $raw ),
				);

			case 'ladder_map':
				return array(
					'ok' => true,
					'value' => self::import_ladder_map( $raw ),
				);

			case 'badge_map':
				return array(
					'ok' => true,
					'value' => self::normalise_badge_rows( is_string( $raw ) ? (array) json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : array() ), null ),
				);

			case 'quest_map':
				return array(
					'ok' => true,
					'value' => self::import_quest_map( $raw ),
				);

			case 'gateway_map':
				return array(
					'ok' => true,
					'value' => self::import_gateway_map( $raw ),
				);

			case 'currency_map':
				return array(
					'ok' => true,
					'value' => self::import_currency_map( $raw ),
				);

			default: // toggle
				$truthy = ( true === $raw ) || in_array( is_scalar( $raw ) ? strtolower( (string) $raw ) : '', array( 'yes', '1', 'true', 'on' ), true );
				return array(
					'ok' => true,
					'value' => $truthy ? 'yes' : 'no',
				);
		}
	}

	/** Validate an imported role=>multiplier map (JSON string or array) back to a clean JSON option. */
	private static function import_role_map( $raw ): string {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			return '';
		}
		$valid = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->roles ) : array();
		$map   = array();
		foreach ( $data as $role => $value ) {
			$role = sanitize_key( (string) $role );
			if ( '' === $role || ! in_array( $role, $valid, true ) ) {
				continue;
			}
			$mult = Multipliers::clamp( (float) $value );
			if ( 1.0 === $mult ) {
				continue;
			}
			$map[ $role ] = $mult;
		}
		return array() === $map ? '' : (string) wp_json_encode( $map );
	}

	/** Validate an imported spend-tier list (JSON string or array) back to a clean JSON option. */
	private static function import_tier_map( $raw ): string {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			return '';
		}
		$list = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$min  = isset( $row['min'] ) ? max( 0.0, (float) $row['min'] ) : 0.0;
			$mult = isset( $row['mult'] ) ? Multipliers::clamp( (float) $row['mult'] ) : 1.0;
			if ( $min <= 0.0 ) {
				continue;
			}
			$list[] = array(
				'min' => $min,
				'mult' => $mult,
			);
		}
		return array() === $list ? '' : (string) wp_json_encode( $list );
	}

	/**
	 * Look up a field spec by its option key.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function field_for( string $key ): ?array {
		static $index = array();
		$locale       = determine_locale();
		if ( ! isset( $index[ $locale ] ) ) {
			$index[ $locale ] = array();
			foreach ( self::groups() as $group ) {
				foreach ( $group['fields'] as $field ) {
					$id = (string) ( $field['id'] ?? '' );
					if ( '' !== $id && ! isset( $index[ $locale ][ $id ] ) ) {
						$index[ $locale ][ $id ] = $field;
					}
				}
			}
		}
		return $index[ $locale ][ $key ] ?? null;
	}

	public static function render(): void {
		self::render_page( 'main' );
	}

	public static function render_display(): void {
		self::render_page( 'display' );
	}

	public static function render_tools(): void {
		self::render_page( 'tools' );
	}

	/** Render one settings sub-page: intro, search, this page's pill tabs / panes, and the save row. */
	private static function render_page( string $page ): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$pages = self::pages();
		$spec  = $pages[ $page ] ?? $pages['main'];

		// Values the last form save refused, and stored values the current rules no longer accept.
		self::$refused = 'tools' === $page ? array() : self::refused_fields();
		self::$invalid = 'tools' === $page ? array() : self::invalid_stored( $page );

		echo '<div class="wrap moksafopoi-settings-screen">';
		self::render_notices();

		// The tools page holds actions, not settings: the kit form only carries the sections loaded on
		// request, and every action posts through its own form below it.
		if ( 'tools' === $page ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-moksa-screen="' . esc_attr( self::KIT_ID ) . '" data-moksa-page="tools">';
			self::render_shell_open( $spec );
			self::render_tab_row( 'tools', array(), '' );
			self::render_tools_pane();
			echo '</div></form>';
			self::render_actions_form();
			echo '</div>';
			return;
		}

		// Only this page's tabs render here; the rest live on the sibling sub-pages.
		$tabs   = array_intersect_key( self::tabs(), array_flip( (array) $spec['tabs'] ) );
		$by_tab = self::groups_by_tab( array_keys( $tabs ) );

		// The tab opens on the first refused setting, if any.
		$active = (string) array_key_first( $tabs );
		foreach ( $by_tab as $slug => $groups ) {
			foreach ( $groups as $group ) {
				if ( self::group_has( $group, array_keys( self::$refused ) ) ) {
					$active = (string) $slug;
					break 2;
				}
			}
		}

		// The server checks every changed value; the browser's own checks would block saving the other
		// settings while one stored value is out of range.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-moksa-screen="' . esc_attr( self::KIT_ID ) . '" data-moksa-page="' . esc_attr( $page ) . '" novalidate>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="moksafopoi_scope" value="' . esc_attr( $page ) . '">';
		wp_nonce_field( self::NONCE );

		self::render_shell_open( $spec );

		// Pill tabs: with JavaScript only the active [data-pane] shows; without it every pane shows. All
		// panes stay in one form, and handle() saves only this page's fields (moksafopoi_scope).
		self::render_tab_row( $page, $tabs, $active );

		foreach ( $tabs as $slug => $label ) {
			echo '<div class="mowp-pane' . ( $active === $slug ? '' : ' is-inactive' ) . '" data-pane="' . esc_attr( $slug ) . '">';
			foreach ( $by_tab[ $slug ] as $group ) {
				self::render_group_card( $group );
			}
			if ( 'email' === $slug ) {
				self::render_email_preview();
			}
			echo '</div>';
		}

		echo '<p class="submit mowp-save"><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Save settings', 'moksa-points-for-woocommerce' ) . '</button></p>';
		echo '</div>'; // .mowp-shell
		echo '</form>';
		echo '</div>';
	}

	/**
	 * The shell (with the search box and the section list switched on) and the page intro.
	 *
	 * @param array<string,mixed> $spec Sub-page spec from {@see pages()}.
	 */
	private static function render_shell_open( array $spec ): void {
		echo '<div class="mowp-shell" data-ns="moksa-points-for-woocommerce"'
			. ' data-moksa-search="' . esc_attr__( 'Search settings', 'moksa-points-for-woocommerce' ) . '"'
			. ' data-moksa-search-empty="' . esc_attr__( 'No settings match your search.', 'moksa-points-for-woocommerce' ) . '">';
		echo '<div class="mowp-intro"><h1>' . esc_html( (string) $spec['label'] ) . '</h1>'
			. '<p>' . esc_html( (string) $spec['desc'] ) . '</p></div>';
	}

	/**
	 * One row of tabs for all settings pages. Tabs of the page being shown switch panes in place; tabs
	 * of the other settings pages are links that open that page on that tab.
	 *
	 * @param string               $page   Page key being shown.
	 * @param array<string,string> $panes  Tabs rendered on this page (slug => label).
	 * @param string               $active Tab shown first.
	 */
	private static function render_tab_row( string $page, array $panes, string $active ): void {
		$owner = array();
		foreach ( self::pages() as $key => $spec ) {
			foreach ( (array) $spec['tabs'] as $tab ) {
				$owner[ (string) $tab ] = (string) $key;
			}
		}
		echo '<div class="mowp-tabs nav-tab-wrapper moksafopoi-tabrow">';
		foreach ( self::tabs() as $slug => $label ) {
			$on_page = $owner[ $slug ] ?? 'main';
			if ( $on_page === $page && isset( $panes[ $slug ] ) ) {
				echo '<a href="#" class="nav-tab' . ( $active === $slug ? ' nav-tab-active' : '' ) . '" data-tab="' . esc_attr( $slug ) . '">' . esc_html( $label ) . '</a>';
				continue;
			}
			$current = $on_page === $page;
			echo '<a class="moksafopoi-tablink' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( self::page_url( $on_page ) . '#' . $slug ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		// Connectors: a page of its own, shown while the store-system API is on, to those who run the site.
		if ( \Moksafopoi\Modules\StoreApi\ConnectorsScreen::available() ) {
			$current = 'connectors' === $page;
			echo '<a class="moksafopoi-tablink' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( \Moksafopoi\Modules\StoreApi\ConnectorsScreen::url() ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html__( 'Connectors', 'moksa-points-for-woocommerce' ) . '</a>';
		}
		echo '</div>';
	}

	/** The settings tab row for a page outside {@see pages()} (the connectors page). */
	public static function render_nav( string $page ): void {
		self::render_tab_row( $page, array(), '' );
	}

	/**
	 * Tags and attributes the settings rows are made of (they are built escaped; this is the filter
	 * they are echoed through).
	 *
	 * @return array<string,array<string,bool>>
	 */
	private static function allowed_html(): array {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		$common  = array(
			'class'      => true,
			'id'         => true,
			'style'      => true,
			'data-*'     => true,
			'aria-label' => true,
		);
		$allowed = array(
			'div'      => $common + array( 'aria-disabled' => true ),
			'span'     => $common + array( 'aria-hidden' => true ),
			'p'        => $common,
			'label'    => $common + array( 'for' => true ),
			'input'    => $common + array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'checked'      => true,
				'min'          => true,
				'max'          => true,
				'step'         => true,
				'placeholder'  => true,
				'autocomplete' => true,
				'maxlength'    => true,
				'disabled'     => true,
			),
			'select'   => $common + array(
				'name'     => true,
				'multiple' => true,
				'disabled' => true,
			),
			'option'   => array(
				'value'    => true,
				'selected' => true,
			),
			'textarea' => $common + array(
				'name'        => true,
				'rows'        => true,
				'placeholder' => true,
			),
			'details'  => $common + array( 'open' => true ),
			'summary'  => $common,
			'button'   => $common + array( 'type' => true ),
			'template' => $common,
			'noscript' => array(),
			'fieldset' => $common + array( 'disabled' => true ),
			'code'     => array(),
			'br'       => array(),
			'strong'   => array(),
			'img'      => $common + array(
				'src'      => true,
				'srcset'   => true,
				'sizes'    => true,
				'alt'      => true,
				'width'    => true,
				'height'   => true,
				'loading'  => true,
				'decoding' => true,
			),
		);
		return $allowed;
	}

	/** The result notices of the last save or import (only after our own redirect). */
	private static function render_notices(): void {
		$saved = RedirectNotice::get( 'moksafopoi_saved' );
		if ( 'error' === $saved && array() !== self::$refused ) {
			// Every refused setting by name, linked to its row.
			$errors = (array) ( self::kit_messages()['errors'] ?? array() );
			echo '<div class="notice notice-error moksafopoi-refused"><p>' . esc_html__( 'Settings were not saved: these changes were not accepted. Nothing was changed.', 'moksa-points-for-woocommerce' ) . '</p><ul>';
			foreach ( self::$refused as $id => $code ) {
				$field = self::field_for( $id );
				echo '<li><a href="#' . esc_attr( self::row_anchor( $id ) ) . '">' . esc_html( (string) ( $field['title'] ?? $id ) ) . '</a> — '
					. esc_html( (string) ( $errors[ $code ] ?? $errors['bad_format'] ?? $code ) ) . '</li>';
			}
			echo '</ul></div>';
		} elseif ( 'error' === $saved ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Settings were not saved: a value was not accepted. Nothing was changed.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		} elseif ( null !== $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		}

		$imported = RedirectNotice::get( 'moksafopoi_imported' );
		if ( null !== $imported ) {
			$applied = absint( $imported );
			$skipped = absint( (string) RedirectNotice::get( 'moksafopoi_skipped' ) );
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html( sprintf( /* translators: 1: applied count, 2: skipped count. */ __( 'Imported %1$d setting(s) (skipped %2$d).', 'moksa-points-for-woocommerce' ), $applied, $skipped ) )
				. '</p></div>';
		}
		if ( null !== RedirectNotice::get( 'moksafopoi_import_error' ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Settings import failed: the file is invalid or the format does not match.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		}
	}

	/**
	 * The groups of the given tabs, each tab's groups in their `order` (declaration order otherwise).
	 *
	 * @param array<int,string> $tab_keys
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function groups_by_tab( array $tab_keys ): array {
		$by_tab = array_fill_keys( $tab_keys, array() );
		foreach ( self::groups() as $group ) {
			$tab = (string) ( $group['tab'] ?? self::DEFAULT_TAB );
			if ( ! array_key_exists( $tab, self::tabs() ) ) {
				$tab = self::DEFAULT_TAB; // Unknown tab → fold into general so the group is never dropped.
			}
			if ( isset( $by_tab[ $tab ] ) ) {
				$by_tab[ $tab ][] = $group;
			}
		}
		foreach ( $by_tab as $tab => $groups ) {
			usort( $groups, static fn( array $a, array $b ): int => (int) ( $a['order'] ?? 0 ) <=> (int) ( $b['order'] ?? 0 ) );
			$by_tab[ $tab ] = $groups;
		}
		return $by_tab;
	}

	/**
	 * Render one group as a collapsible section card.
	 *
	 * A card with switches shows "N of M on" next to its title (counted live) and starts folded when
	 * every switch is off; a card without switches says how many of its settings differ from the
	 * defaults. A manual fold or unfold is remembered per browser by the shared settings script.
	 *
	 * @param array<string,mixed> $group
	 */
	private static function render_group_card( array $group ): void {
		$title  = (string) ( $group['title'] ?? '' );
		$fields = (array) ( $group['fields'] ?? array() );

		$in_inline = array();
		foreach ( $fields as $f ) {
			if ( 'inline' === ( $f['type'] ?? '' ) ) {
				$in_inline = array_merge( $in_inline, (array) $f['ids'] );
			}
		}

		$toggles      = 0;
		$toggles_on   = 0;
		$value_fields = 0;
		$value_rows   = 0;
		$changed      = 0;
		foreach ( $fields as $f ) {
			$type = (string) ( $f['type'] ?? 'toggle' );
			if ( 'inline' === $type ) {
				++$value_rows;
				continue;
			}
			if ( ! isset( $f['id'] ) ) {
				continue;
			}
			if ( 'toggle' !== $type && ! in_array( (string) $f['id'], $in_inline, true ) ) {
				++$value_rows;
			}
			if ( 'toggle' === $type ) {
				++$toggles;
				if ( 'yes' === get_option( (string) $f['id'], (string) ( $f['default'] ?? 'no' ) ) ) {
					++$toggles_on;
				}
				continue;
			}
			++$value_fields;
			if ( self::differs_from_default( $f ) ) {
				++$changed;
			}
		}

		$collapsed = array_key_exists( 'collapsed', $group )
			? (bool) $group['collapsed']
			: ( $toggles > 0 ? 0 === $toggles_on : $value_rows >= 6 );
		if ( self::group_has( $group, array_keys( self::$refused ) ) ) {
			$collapsed = false; // A refused setting must be in view.
		}

		$status_name = '';
		$status      = '';
		if ( $toggles > 0 ) {
			$status_name = 'data-status-template';
			/* translators: 1: number of switched-on settings in this section, 2: number of switches in it. */
			$status = __( '%1$d of %2$d on', 'moksa-points-for-woocommerce' );
		} elseif ( $value_fields > 0 ) {
			$status_name = 'data-status';
			$status      = 0 === $changed
				? __( 'Default settings', 'moksa-points-for-woocommerce' )
				/* translators: %d: number of settings in this section that differ from the defaults. */
				: sprintf( _n( '%d setting changed', '%d settings changed', $changed, 'moksa-points-for-woocommerce' ), $changed );
		}

		// Cards are printed open; the settings script folds the ones marked here, so without JavaScript
		// (where a folded card could not be opened) every card stays open.
		echo '<section class="mowp-section-card"' . ( $collapsed ? ' data-moksafopoi-fold="1"' : '' ) . ' data-key="' . esc_attr( $title ) . '"'
			. ( '' !== $status_name ? ' ' . esc_attr( $status_name ) . '="' . esc_attr( $status ) . '"' : '' ) . '>';
		echo '<div class="mowp-section-card__head"><span class="mowp-section-card__title">' . esc_html( $title )
			. '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div>';
		echo '<div class="mowp-section-card__body">';
		if ( '' !== (string) ( $group['desc'] ?? '' ) ) {
			echo '<div class="mowp-section-card__desc">' . wp_kses_post( self::desc_html( (string) $group['desc'] ) ) . '</div>';
		}
		foreach ( $fields as $field ) {
			if ( isset( $field['id'] ) && in_array( (string) $field['id'], $in_inline, true ) ) {
				continue; // Drawn inside its sentence.
			}
			self::render_field( $field, $fields );
		}
		echo '</div></section>';
	}

	/**
	 * Whether a value setting holds something other than its default (for the card status).
	 *
	 * @param array<string,mixed> $field
	 */
	private static function differs_from_default( array $field ): bool {
		$id   = (string) $field['id'];
		$type = (string) ( $field['type'] ?? '' );
		if ( 'secret' === $type ) {
			return '' !== trim( (string) get_option( $id, '' ) );
		}
		if ( isset( self::MAPS[ $id ] ) || 'term_select' === $type ) {
			$value = get_option( $id, '' );
			return is_array( $value ) ? array() !== $value : '' !== trim( (string) $value );
		}
		if ( 'mcp_tools' === $type ) {
			return array() !== (array) get_option( $id, array() );
		}
		$value = get_option( $id, $field['default'] ?? '' );
		if ( 'number' === $type ) {
			return is_numeric( $value ) && (float) $value !== (float) ( $field['default'] ?? 0 );
		}
		return is_scalar( $value ) && (string) $value !== (string) ( $field['default'] ?? '' );
	}

	/**
	 * A description: short ones whole; a long one, or one that names a shortcode after its first
	 * sentence, shows the first sentence and folds the rest into "Read more", so the card stays
	 * scannable and the plain wording comes first. The text is escaped here.
	 */
	private static function desc_html( string $text, string $class = '' ): string {
		$open = '<p' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . '>';
		$min = false !== strpos( $text, '[moksafopoi_' ) ? 4 : 20;
		if ( 1 !== preg_match( '/^(.{' . $min . ',}?[.。!?！？])\s*(\S.*)$/su', $text, $m ) || ( mb_strlen( $text ) <= 140 && false === strpos( $m[2], '[moksafopoi_' ) ) ) {
			return $open . esc_html( $text ) . '</p>';
		}
		return $open . esc_html( $m[1] ) . '</p>'
			. '<details class="mowp-more"><summary>' . esc_html__( 'Read more', 'moksa-points-for-woocommerce' ) . '</summary><p>' . esc_html( $m[2] ) . '</p></details>';
	}

	/**
	 * Render the live e-mail preview card on the 信件 tab. The sample mail is built entirely
	 * server-side from placeholder data ({@see Reminder::sample_preview()}) — no real member data,
	 * no request input — and dropped into a sandboxed <iframe srcdoc>. The sandbox (no allow-*
	 * tokens) means the document cannot run scripts, submit forms, or navigate the parent, and
	 * srcdoc is attribute-escaped so the HTML cannot break out of the iframe. The preview reflects
	 * the saved 標頭底色 / 標頭文字 / 單位名稱 options (so it updates after each save).
	 */
	private static function render_email_preview(): void {
		$html = Reminder::sample_preview();

		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Email preview', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div>';
		echo '<div class="mowp-section-card__body">';
		echo '<p class="mowp-section-card__desc">' . esc_html__( 'Below is a sample appearance of the "Points expiry reminder" email (using sample data). After saving, this preview applies the latest header background color and text.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<div style="padding:4px 22px 16px"><iframe title="' . esc_attr__( 'Email preview', 'moksa-points-for-woocommerce' ) . '" '
			. 'sandbox="" '
			. 'style="width:100%;max-width:640px;height:460px;border:1px solid #dcdcde;border-radius:4px;background:#fff" '
			. 'srcdoc="' . esc_attr( $html ) . '"></iframe></div>';
		echo '</div></section>';
	}

	/**
	 * admin-post handler of the settings form (used when JavaScript is off; with it the kit saves over
	 * REST). Settings go through the kit's validation, the same one the REST save uses: nothing is
	 * written unless every value of the page is accepted. Import, balance import and ledger compaction
	 * are actions, not settings, and keep their own branches.
	 */
	public static function handle(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-points-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );

		if ( isset( $_POST['moksafopoi_do_import'] ) ) {
			self::handle_import();
			return;
		}
		if ( isset( $_POST['moksafopoi_do_balance_import'] ) ) {
			self::handle_balance_import();
			return;
		}
		if ( isset( $_POST['moksafopoi_do_retention'] ) ) {
			self::handle_retention();
			return;
		}

		// The form posts only its own sub-page's fields, so only that page's fields are written: a
		// switch that lives on another sub-page is never read as "off".
		$pages = self::pages();
		$scope = isset( $_POST['moksafopoi_scope'] ) ? sanitize_key( wp_unslash( (string) $_POST['moksafopoi_scope'] ) ) : 'main';
		if ( 'tools' === $scope ) {
			// The tools page has actions only; a post without one of them changes nothing.
			wp_safe_redirect( self::page_url( 'tools' ) );
			exit;
		}
		if ( ! isset( $pages[ $scope ] ) ) {
			$scope = 'main';
		}

		$posted = array();
		foreach ( KitScreen::writable_ids( self::KIT_ID, $scope ) as $fid ) {
			// Markers the kit reads: a row list shown on the form, a secret to clear.
			foreach ( array( '__present', '__clear' ) as $marker ) {
				if ( isset( $_POST[ $fid . $marker ] ) ) {
					$posted[ $fid . $marker ] = '1';
				}
			}
			if ( ! isset( $_POST[ $fid ] ) ) {
				continue;
			}
			$type = (string) ( self::field_for( $fid )['type'] ?? '' );
			if ( is_array( $_POST[ $fid ] ) ) {
				$posted[ $fid ] = map_deep( wp_unslash( $_POST[ $fid ] ), 'sanitize_text_field' );
			} elseif ( 'secret' === $type ) {
				// Keys and tokens are stored exactly as typed: only control characters are dropped.
				$posted[ $fid ] = (string) filter_var( wp_unslash( (string) $_POST[ $fid ] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW );
			} elseif ( 'textarea' === $type && empty( self::field_for( $fid )['plain'] ) ) {
				// Message templates keep newlines and basic markup.
				$posted[ $fid ] = wp_kses_post( wp_unslash( (string) $_POST[ $fid ] ) );
			} elseif ( 'textarea' === $type ) {
				$posted[ $fid ] = sanitize_textarea_field( wp_unslash( (string) $_POST[ $fid ] ) );
			} else {
				$posted[ $fid ] = sanitize_text_field( wp_unslash( (string) $_POST[ $fid ] ) );
			}
		}
		// Same rules as the REST save: values that are the stored ones count as untouched, and only the
		// changed ones are validated; nothing is written unless every changed value is accepted.
		$screen  = KitScreen::get( self::KIT_ID );
		$changes = self::drop_unchanged( $scope, self::posted_changes( $scope, $posted ) );
		$result  = null === $screen
			? new \WP_Error( 'moksa_unknown_screen', 'moksa_unknown_screen' )
			: KitScreen::save( $screen, $scope, $changes, array(), array_keys( $changes ), 'ui' );

		// The owner has now seen the per-tool MCP list, so the old all-or-nothing switch can go.
		if ( ! is_wp_error( $result ) && 'main' === $scope && current_user_can( self::MCP_TOOLS_CAP ) ) {
			delete_option( 'moksafopoi_mcp_expose_destructive' );
		}

		$flags = array( 'moksafopoi_saved' => is_wp_error( $result ) ? 'error' : '1' );
		if ( is_wp_error( $result ) ) {
			$data    = (array) $result->get_error_data();
			$refused = array();
			foreach ( (array) ( $data['errors'] ?? array() ) as $fid => $code ) {
				$refused[] = sanitize_key( (string) $fid ) . ':' . sanitize_key( (string) $code );
			}
			if ( isset( $data['field'] ) ) {
				$refused[] = sanitize_key( (string) $data['field'] ) . ':bad_format';
			}
			if ( array() !== $refused ) {
				$flags['moksafopoi_refused'] = implode( ',', $refused );
			}
		}
		wp_safe_redirect( RedirectNotice::url( $flags, self::page_url( $scope ) ) );
		exit;
	}

	/**
	 * The changes a classic form post makes, read the way moksa-kit reads a form: a switch not posted
	 * is off, a multi-choice not posted is empty, a row list only when the form showed it, a secret
	 * only when one was typed or its clear box ticked.
	 *
	 * @param array<string,mixed> $posted id => posted value (already unslashed and cleaned).
	 * @return array<string,mixed>
	 */
	private static function posted_changes( string $page, array $posted ): array {
		$screen = KitScreen::get( self::KIT_ID );
		if ( null === $screen ) {
			return array();
		}
		$changes = array();
		foreach ( KitScreen::fields( $screen, $page ) as $id => $field ) {
			$cap = '' !== $field['cap'] ? $field['cap'] : $screen['capability'];
			if ( ! Field::writable( $field ) || ! current_user_can( $cap ) ) {
				continue;
			}
			switch ( $field['type'] ) {
				case 'toggle':
					$changes[ $id ] = $posted[ $id ] ?? 'no';
					break;
				case 'multiselect':
					$changes[ $id ] = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? array_values( $posted[ $id ] ) : array();
					break;
				case 'rows':
					if ( isset( $posted[ $id ] ) || ! empty( $posted[ $id . '__present' ] ) ) {
						$changes[ $id ] = isset( $posted[ $id ] ) && is_array( $posted[ $id ] ) ? array_values( $posted[ $id ] ) : array();
					}
					break;
				case 'secret':
					if ( ! empty( $posted[ $id . '__clear' ] ) ) {
						$changes[ $id ] = array( 'action' => 'clear' );
					} elseif ( isset( $posted[ $id ] ) && '' !== trim( (string) $posted[ $id ] ) ) {
						$changes[ $id ] = array(
							'action' => 'replace',
							'value'  => (string) $posted[ $id ],
						);
					}
					break;
				default:
					if ( array_key_exists( $id, $posted ) ) {
						$changes[ $id ] = $posted[ $id ];
					}
			}
		}
		return $changes;
	}

	/**
	 * Render one settings field as a settings row (name on the left, control and description on the
	 * right), or a row list for the table settings. A setting the last save refused, or whose stored
	 * value the current rules do not accept, is marked and says why.
	 *
	 * @param array<string,mixed>            $field
	 * @param array<int,array<string,mixed>> $siblings The other fields of the card (for sentences).
	 */
	private static function render_field( array $field, array $siblings = array() ): void {
		$type  = (string) ( $field['type'] ?? 'toggle' );
		$title = (string) ( $field['title'] ?? '' );
		$desc  = (string) ( $field['desc'] ?? '' );
		$attrs = array();
		if ( '' !== (string) ( $field['depends'] ?? '' ) ) {
			$attrs['data-depends'] = (string) $field['depends'];
		}

		if ( 'inline' === $type ) {
			$controls = array();
			foreach ( (array) $field['ids'] as $sub_id ) {
				foreach ( $siblings as $sibling ) {
					if ( (string) ( $sibling['id'] ?? '' ) === (string) $sub_id ) {
						$controls[] = self::control_html( $sibling, true );
					}
				}
			}
			$first                     = (string) ( $field['ids'][0] ?? '' );
			$attrs['data-moksa-field'] = $first;
			$attrs['id']               = self::row_anchor( $first );
			$label                     = '<span data-moksa-label>' . esc_html( $title ) . '</span>';
			$problem                   = self::problem_html( (array) $field['ids'] );
			$html                      = SettingsUi::row( $label, SettingsUi::inline( (string) $field['template'], $controls ) . $problem . self::desc_html( $desc, 'mowp-row__desc' ), '', $attrs );
			echo wp_kses( self::mark_row( $html, '' !== $problem ), self::allowed_html() );
			return;
		}

		$id                        = (string) $field['id'];
		$attrs['data-moksa-field'] = $id;
		$attrs['id']               = self::row_anchor( $id );
		$problem                   = self::problem_html( array( $id ) );

		if ( isset( self::MAPS[ $id ] ) ) {
			// A row list needs the full card width.
			echo '<div class="mowp-field moksafopoi-rows' . ( '' !== $problem ? ' moksa-has-error' : '' ) . '" id="' . esc_attr( $attrs['id'] ) . '" data-moksa-field="' . esc_attr( $id ) . '"'
				. ( isset( $attrs['data-depends'] ) ? ' data-depends="' . esc_attr( $attrs['data-depends'] ) . '"' : '' ) . '>';
			echo '<span class="mowp-field__label" data-moksa-label>' . esc_html( $title ) . '</span>';
			echo wp_kses_post( $problem . self::desc_html( $desc, 'mowp-field__desc' ) );
			self::render_map( $id );
			echo '</div>';
			return;
		}

		$label = in_array( $type, array( 'mcp_tools' ), true )
			? '<span data-moksa-label>' . esc_html( $title ) . '</span>'
			: '<label for="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</label>';
		$html  = SettingsUi::row( $label, self::control_html( $field ) . $problem . self::desc_html( $desc, 'mowp-row__desc' ), '', $attrs );
		echo wp_kses( self::mark_row( $html, '' !== $problem ), self::allowed_html() );
	}

	/**
	 * Why the given settings need attention, escaped: refused by the last save, or a stored value the
	 * current rules do not accept. '' when neither.
	 *
	 * @param array<int,string> $ids
	 */
	private static function problem_html( array $ids ): string {
		$errors = (array) ( self::kit_messages()['errors'] ?? array() );
		$out    = '';
		foreach ( $ids as $id ) {
			$id = (string) $id;
			if ( isset( self::$refused[ $id ] ) ) {
				$code = self::$refused[ $id ];
				$out .= '<p class="moksa-field-error">' . esc_html( (string) ( $errors[ $code ] ?? $errors['bad_format'] ?? $code ) ) . '</p>';
			} elseif ( isset( self::$invalid[ $id ] ) ) {
				$out .= '<p class="moksa-field-error moksafopoi-stored-invalid">' . esc_html__( 'The current value is not one of the allowed values; please choose again.', 'moksa-points-for-woocommerce' ) . '</p>';
			}
		}
		return $out;
	}

	/** Mark a settings row (kit row markup) as needing attention. */
	private static function mark_row( string $html, bool $mark ): string {
		return $mark ? preg_replace( '/^<div class="mowp-row"/', '<div class="mowp-row moksa-has-error"', $html, 1 ) : $html;
	}

	/** Id of the row that shows a setting (a sentence row is named after its first setting). */
	private static function row_anchor( string $id ): string {
		foreach ( self::groups() as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( 'inline' === ( $field['type'] ?? '' ) && in_array( $id, (array) $field['ids'], true ) ) {
					return 'moksafopoi-row-' . (string) $field['ids'][0];
				}
			}
		}
		return 'moksafopoi-row-' . $id;
	}

	/**
	 * Whether a card holds any of the given settings.
	 *
	 * @param array<string,mixed> $group
	 * @param array<int,string>   $ids
	 */
	private static function group_has( array $group, array $ids ): bool {
		if ( array() === $ids ) {
			return false;
		}
		foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
			if ( in_array( (string) ( $field['id'] ?? '' ), $ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Settings the last form save refused, read from our own redirect (id => error code).
	 *
	 * @return array<string,string>
	 */
	private static function refused_fields(): array {
		$raw = (string) RedirectNotice::get( 'moksafopoi_refused' );
		$out = array();
		foreach ( array_filter( explode( ',', $raw ) ) as $pair ) {
			if ( 1 === preg_match( '/^(moksafopoi_[a-z0-9_]+):([a-z_]+)$/', $pair, $m ) && null !== self::field_for( $m[1] ) ) {
				$out[ $m[1] ] = $m[2];
			}
		}
		return $out;
	}

	/**
	 * Settings of a page whose stored value the current rules do not accept (left as they are; the
	 * screen only says so). Term pickers are checked against the stored terms only, so the full term
	 * list is not loaded.
	 *
	 * @return array<string,bool>
	 */
	private static function invalid_stored( string $page ): array {
		$screen = KitScreen::get( self::KIT_ID );
		if ( null === $screen ) {
			return array();
		}
		$out = array();
		foreach ( KitScreen::fields( $screen, $page ) as $id => $field ) {
			if ( ! Field::writable( $field ) || 'secret' === $field['type'] ) {
				continue;
			}
			if ( 'term_select' === ( self::field_for( $id )['type'] ?? '' ) ) {
				$stored = (array) KitStore::get( $field, $screen );
				$tax    = (string) ( self::field_for( $id )['taxonomy'] ?? 'product_cat' );
				if ( array() !== $stored && count( self::terms( $tax, $stored ) ) < count( $stored ) ) {
					$out[ $id ] = true;
				}
				continue;
			}
			$result = Validator::clean( $field, KitStore::get( $field, $screen ) );
			if ( ! $result['ok'] ) {
				$out[ $id ] = true;
			}
		}
		return $out;
	}

	/**
	 * Whether a submitted value is the stored one, so the save treats it as untouched:
	 *  - a row list: the submitted rows (blank rows aside) match the stored rows one by one;
	 *  - a term picker: the submitted terms are the stored terms that still exist (a stored term that
	 *    was deleted cannot be shown, so its absence is not a change);
	 *  - anything else: a valid value is compared after cleaning (so "1" and "1.0" match), a value the
	 *    rules refuse only when it is exactly what is stored.
	 *
	 * @param array<string,mixed> $field  Normalized kit field.
	 * @param mixed               $raw    Submitted value.
	 * @param array<string,mixed> $screen Normalized kit screen.
	 */
	private static function unchanged( array $field, $raw, array $screen ): bool {
		$id      = (string) $field['id'];
		$current = KitStore::get( $field, $screen );
		if ( isset( self::MAPS[ $id ] ) ) {
			return self::same_rows( $id, $raw, is_array( $current ) ? $current : array() );
		}
		if ( 'term_select' === ( self::field_for( $id )['type'] ?? '' ) ) {
			if ( ! is_array( $raw ) ) {
				return false;
			}
			$sent = array();
			foreach ( $raw as $item ) {
				if ( ! is_scalar( $item ) ) {
					return false;
				}
				$sent[] = (string) $item;
			}
			$tax  = (string) ( self::field_for( $id )['taxonomy'] ?? 'product_cat' );
			$kept = array();
			foreach ( array() === $current ? array() : self::terms( $tax, (array) $current ) as $term ) {
				$kept[] = (string) $term->term_id;
			}
			$sent = array_values( array_unique( $sent ) );
			sort( $sent );
			sort( $kept );
			return $sent === $kept;
		}
		$result = Validator::clean( $field, $raw );
		if ( $result['ok'] ) {
			return KitStore::hash( $result['value'] ) === KitStore::hash( $current );
		}
		if ( is_array( $raw ) && is_array( $current ) ) {
			$a = array_map( 'strval', array_filter( $raw, 'is_scalar' ) );
			$b = array_map( 'strval', array_filter( $current, 'is_scalar' ) );
			sort( $a );
			sort( $b );
			return count( $a ) === count( $raw ) && $a === $b;
		}
		if ( is_scalar( $raw ) && is_scalar( $current ) ) {
			return (string) $raw === (string) $current || ( is_numeric( $raw ) && is_numeric( $current ) && (float) $raw === (float) $current );
		}
		return false;
	}

	/**
	 * Whether submitted rows are the stored rows, row by row and cell by cell. Blank rows (every
	 * typed cell empty; a list's "add" row) are left out. Cells compare as the screen shows them: a
	 * number by value (an empty box reads as 0), a tick box as on / off, text as typed. Any other
	 * difference — an extra, missing or reordered row, an unknown column, a value the stored one
	 * cannot be — counts as a change, and the change is then validated.
	 *
	 * @param mixed                          $raw     Submitted rows.
	 * @param array<int,array<string,mixed>> $current Stored rows ({@see map_rows()}).
	 */
	private static function same_rows( string $id, $raw, array $current ): bool {
		if ( ! is_array( $raw ) ) {
			return false;
		}
		$cols = self::map_columns( $id );
		$sent = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || array_diff_key( $row, $cols ) ) {
				return false;
			}
			$blank = true;
			foreach ( $row as $col => $cell ) {
				if ( ! is_scalar( $cell ) && null !== $cell ) {
					return false;
				}
				$kind = (string) ( $cols[ $col ]['type'] ?? 'text' );
				if ( ! in_array( $kind, array( 'select', 'checkbox' ), true ) && '' !== trim( (string) $cell ) ) {
					$blank = false;
				}
			}
			if ( ! $blank ) {
				$sent[] = $row;
			}
		}
		if ( count( $sent ) !== count( $current ) ) {
			return false;
		}
		foreach ( array_values( $sent ) as $i => $row ) {
			foreach ( $cols as $col => $spec ) {
				$a    = isset( $row[ $col ] ) ? trim( (string) $row[ $col ] ) : '';
				$b    = isset( $current[ $i ][ $col ] ) && is_scalar( $current[ $i ][ $col ] ) ? trim( (string) $current[ $i ][ $col ] ) : '';
				$kind = (string) ( $spec['type'] ?? 'text' );
				if ( 'checkbox' === $kind ) {
					$on_a = in_array( strtolower( $a ), array( '1', 'yes', 'on', 'true' ), true );
					$on_b = in_array( strtolower( $b ), array( '1', 'yes', 'on', 'true' ), true );
					if ( $on_a !== $on_b ) {
						return false;
					}
					continue;
				}
				if ( 'number' === $kind ) {
					$a = '' === $a ? '0' : $a;
					$b = '' === $b ? '0' : $b;
					if ( ! is_numeric( $a ) || ! is_numeric( $b ) || (float) $a !== (float) $b ) {
						return false;
					}
					continue;
				}
				if ( $a !== $b ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Drop the submitted values that are the stored ones (see {@see unchanged()}), so a stored value
	 * the rules no longer accept never blocks saving the other settings. Secrets are always changes;
	 * a setting the user may not edit is left in, so the kit refuses it.
	 *
	 * @param array<string,mixed> $changes id => submitted value.
	 * @return array<string,mixed>
	 */
	private static function drop_unchanged( string $page, array $changes ): array {
		$screen = KitScreen::get( self::KIT_ID );
		if ( null === $screen ) {
			return $changes;
		}
		$fields = KitScreen::fields( $screen, $page );
		foreach ( $changes as $id => $raw ) {
			$field = $fields[ (string) $id ] ?? null;
			if ( null === $field || ! Field::writable( $field ) || 'secret' === $field['type'] ) {
				continue;
			}
			$cap = '' !== $field['cap'] ? $field['cap'] : $screen['capability'];
			if ( current_user_can( $cap ) && self::unchanged( $field, $raw, $screen ) ) {
				unset( $changes[ $id ] );
			}
		}
		return $changes;
	}

	/**
	 * REST save of this screen: values that are the stored ones are dropped before moksa-kit checks the
	 * request, the same rule the form save uses. Permission, versions and validation stay the kit's.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function rest_drop_unchanged( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() || ! current_user_can( self::CAP ) ) {
			return $response;
		}
		if ( 1 !== preg_match( '#^/moksafopoi/v1/settings/([a-z0-9_-]+)$#', (string) $request->get_route(), $m ) ) {
			return $response;
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ! isset( $body['changes'] ) || ! is_array( $body['changes'] ) ) {
			return $response;
		}
		$kept = self::drop_unchanged( $m[1], $body['changes'] );
		if ( count( $kept ) !== count( $body['changes'] ) ) {
			$body['changes'] = (object) $kept;
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return $response;
	}
	/**
	 * The control of one field, escaped. `$compact` draws it small, for a sentence.
	 *
	 * @param array<string,mixed> $field
	 */
	private static function control_html( array $field, bool $compact = false ): string {
		$id    = (string) $field['id'];
		$type  = (string) ( $field['type'] ?? 'toggle' );
		$title = (string) ( $field['title'] ?? '' );
		$aria  = $compact ? ' aria-label="' . esc_attr( $title ) . '"' : '';

		switch ( $type ) {
			case 'toggle':
				$on = 'yes' === get_option( $id, (string) ( $field['default'] ?? 'no' ) );
				return '<label class="mowp-toggle"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="yes"' . checked( $on, true, false ) . '>'
					. '<span class="mowp-toggle__slider"></span></label>';

			case 'secret':
				$is_set = '' !== trim( (string) get_option( $id, '' ) );
				$html   = '<input type="password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="" autocomplete="new-password" placeholder="'
					. esc_attr( $is_set ? __( 'Set — leave empty to keep it', 'moksa-points-for-woocommerce' ) : __( 'Not set', 'moksa-points-for-woocommerce' ) ) . '">';
				if ( $is_set ) {
					$html .= ' <label><input type="checkbox" name="' . esc_attr( $id . '__clear' ) . '" value="1"> ' . esc_html__( 'Clear', 'moksa-points-for-woocommerce' ) . '</label>';
				}
				return $html;

			case 'text':
				return '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="' . esc_attr( (string) get_option( $id, (string) ( $field['default'] ?? '' ) ) ) . '" placeholder="' . esc_attr( (string) ( $field['placeholder'] ?? '' ) ) . '"' . $aria . '>';

			case 'textarea':
				return '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" rows="3" placeholder="' . esc_attr( (string) ( $field['placeholder'] ?? '' ) ) . '">' . esc_textarea( (string) get_option( $id, (string) ( $field['default'] ?? '' ) ) ) . '</textarea>';

			case 'number':
				return '<input type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="' . esc_attr( (string) get_option( $id, (string) ( $field['default'] ?? '' ) ) ) . '" min="' . esc_attr( (string) ( $field['min'] ?? '0' ) ) . '" step="' . esc_attr( (string) ( $field['step'] ?? '1' ) ) . '"' . $aria . '>';

			case 'select':
				$current = (string) get_option( $id, (string) ( $field['default'] ?? '' ) );
				$choices = (array) ( $field['choices'] ?? array() );
				$html    = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '"' . $aria . '>';
				// A stored value that is no longer a choice stays selected as it is, so saving the page
				// does not change it behind the owner's back (the row says it needs choosing again).
				if ( '' !== $current && ! array_key_exists( $current, $choices ) ) {
					$html .= '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( $current ) . '</option>';
				}
				foreach ( $choices as $val => $label ) {
					$html .= '<option value="' . esc_attr( (string) $val ) . '"' . selected( $current, (string) $val, false ) . '>' . esc_html( (string) $label ) . '</option>';
				}
				return $html . '</select>';

			case 'color':
				$default = (string) ( $field['default'] ?? '' );
				$value   = (string) get_option( $id, $default );
				$swatch  = sanitize_hex_color( '' !== $value ? $value : $default );
				// An unset optional colour shows a neutral grey well, not black (black would read as "black
				// chosen"); the hex box stays blank, so saving keeps "empty = transparent / theme default".
				$swatch = ( is_string( $swatch ) && '' !== $swatch ) ? $swatch : '#c9ced6';
				return '<span style="display:inline-flex;gap:8px;align-items:center">'
					. '<input type="color" id="' . esc_attr( $id ) . '_picker" value="' . esc_attr( $swatch ) . '" data-target="' . esc_attr( $id ) . '" class="moksafopoi-color-picker" aria-label="' . esc_attr( $title ) . '">'
					. '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( (string) ( $field['placeholder'] ?? '#000000' ) ) . '" class="moksafopoi-color-hex" style="max-width:120px">'
					. '</span>';

			case 'term_select':
				$raw = (string) get_option( $id, (string) ( $field['default'] ?? '' ) );
				$sel = array_filter( array_map( 'trim', (array) preg_split( '/[\s,]+/', $raw ) ) );
				$tax = (string) ( $field['taxonomy'] ?? 'product_cat' );
				// Only the chosen terms are printed; the full list is fetched over REST the first time the
				// picker opens, so a shop with thousands of categories does not pay for it on every load.
				$html = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $id ) . '[]" multiple class="wc-enhanced-select moksafopoi-term-select" style="width:100%;max-width:640px" '
					. 'data-lazy-field="' . esc_attr( $id ) . '" '
					. 'data-placeholder="' . esc_attr__( 'Select categories (multiple allowed)…', 'moksa-points-for-woocommerce' ) . '">';
				// In the stored order, so saving the page unchanged stores the same text.
				$found = array() === $sel ? array() : self::terms( $tax, array_values( $sel ) );
				$pos   = array_flip( array_values( $sel ) );
				usort(
					$found,
					static fn( \WP_Term $a, \WP_Term $b ): int => ( $pos[ (string) $a->term_id ] ?? $pos[ $a->slug ] ?? PHP_INT_MAX ) <=> ( $pos[ (string) $b->term_id ] ?? $pos[ $b->slug ] ?? PHP_INT_MAX )
				);
				foreach ( $found as $term ) {
					$html .= '<option value="' . esc_attr( (string) $term->term_id ) . '" selected>' . esc_html( $term->name ) . '</option>';
				}
				return $html . '</select>';

			case 'mcp_tools':
				return self::mcp_tools_html( $id );
		}
		return '';
	}

	/* ------------------------------------------------------------------ row lists */

	/**
	 * Draw a table setting as a row list (moksa-kit repeater). Rows that only hold the neutral value
	 * (multiplier 1) are not stored, so they are not listed either.
	 */
	private static function render_map( string $id ): void {
		$kind = self::MAPS[ $id ];
		$rows = array();
		switch ( $kind ) {
			case 'ladder_map':
				// The stored rows in their stored order; the starter (or membership plugin) ladder when
				// nothing is stored yet, as the members see it.
				$stored = function_exists( 'moformember_tiers' ) ? array() : self::map_rows( $id, get_option( $id, '' ) );
				foreach ( array() !== $stored ? $stored : Tiers::ladder() as $tier ) {
					$rows[] = array(
						'key'       => (string) ( $tier['key'] ?? '' ),
						'label'     => (string) ( $tier['label'] ?? '' ),
						'threshold' => (string) (int) ( $tier['threshold'] ?? 0 ),
						'reward'    => (int) ( $tier['reward'] ?? 0 ) > 0 ? (string) (int) $tier['reward'] : '',
						'image_id'  => (int) ( $tier['image_id'] ?? 0 ),
						'color'     => (string) ( $tier['color'] ?? '' ),
					);
				}
				break;
			case 'badge_map':
				// The stored rows in their stored order; the bundled badges when nothing is stored yet.
				$stored = self::map_rows( $id, get_option( $id, '' ) );
				foreach ( array() !== $stored ? $stored : \Moksafopoi\Modules\Badges\Module::ladder() as $badge ) {
					$rows[] = array(
						'label'     => (string) ( $badge['label'] ?? '' ),
						'threshold' => (string) (int) ( $badge['threshold'] ?? 0 ),
						'icon'      => (string) ( $badge['icon'] ?? '' ),
						'image_id'  => (int) ( $badge['image_id'] ?? 0 ),
					);
				}
				break;
			case 'quest_map':
				foreach ( Quests::all() as $quest ) {
					$rows[] = array(
						'key'     => (string) $quest['key'],
						'label'   => (string) $quest['label'],
						'desc'    => (string) ( $quest['desc'] ?? '' ),
						'event'   => (string) $quest['event'],
						'target'  => (string) $quest['target'],
						'reward'  => (string) $quest['reward'],
						'enabled' => ! empty( $quest['enabled'] ) ? 'yes' : 'no',
					);
				}
				break;
			default:
				$rows = self::map_rows( $id, get_option( $id, '' ) );
		}

		$html = array();
		$i    = 0;
		foreach ( $rows as $row ) {
			$html[] = self::map_row_html( $id, (string) $i, $row );
			++$i;
		}
		$blank = self::map_row_html( $id, '__i__', array() );
		// Without JavaScript rows cannot be added, so one blank row is offered instead.
		$html[] = '<noscript>' . self::map_row_html( $id, 'nojs', array() ) . '</noscript>';

		echo wp_kses( SettingsUi::repeater( $id, $html, $blank, self::map_add_label( $id ) ), self::allowed_html() );
	}

	/** The "add a row" label of a row list. */
	private static function map_add_label( string $id ): string {
		switch ( self::MAPS[ $id ] ) {
			case 'role_map':
				return __( 'Add a role', 'moksa-points-for-woocommerce' );
			case 'tier_map':
				return __( 'Add a threshold', 'moksa-points-for-woocommerce' );
			case 'ladder_map':
				return __( 'Add a tier', 'moksa-points-for-woocommerce' );
			case 'badge_map':
				return __( 'Add a badge', 'moksa-points-for-woocommerce' );
			case 'quest_map':
				return __( 'Add a quest', 'moksa-points-for-woocommerce' );
			case 'gateway_map':
				return __( 'Add a payment method', 'moksa-points-for-woocommerce' );
		}
		return __( 'Add a currency', 'moksa-points-for-woocommerce' );
	}

	/**
	 * One row of a row list, escaped. Inputs are named `<id>[<row>][<column>]`.
	 *
	 * @param array<string,mixed> $row Column => value ('' everywhere for the blank row).
	 */
	private static function map_row_html( string $id, string $row_key, array $row ): string {
		$name  = static fn( string $col ): string => $id . '[' . $row_key . '][' . $col . ']';
		$v     = static fn( string $col ): string => isset( $row[ $col ] ) && is_scalar( $row[ $col ] ) ? (string) $row[ $col ] : '';
		$cells = array();
		$cols  = self::map_columns( $id );

		foreach ( $cols as $col => $spec ) {
			$type  = (string) ( $spec['type'] ?? 'text' );
			$label = (string) ( $spec['label'] ?? $col );
			if ( ! empty( $spec['hidden'] ) ) {
				$cells[] = '<input type="hidden" name="' . esc_attr( $name( $col ) ) . '" value="' . esc_attr( $v( $col ) ) . '">';
				continue;
			}
			if ( 'image' === ( $spec['ui'] ?? '' ) ) {
				ob_start();
				self::render_image_picker( $name( $col ), (int) $v( $col ) );
				$cells[] = '<span class="moksafopoi-cell"><span class="moksafopoi-cell__k">' . esc_html( $label ) . '</span>' . (string) ob_get_clean() . '</span>';
				continue;
			}
			if ( 'color' === $type ) {
				ob_start();
				self::render_color_input( $id . '_' . $row_key . '_' . $col, $name( $col ), $v( $col ) );
				$cells[] = '<span class="moksafopoi-cell"><span class="moksafopoi-cell__k">' . esc_html( $label ) . '</span><span>' . (string) ob_get_clean() . '</span></span>';
				continue;
			}
			switch ( $type ) {
				case 'select':
					$control = '<select name="' . esc_attr( $name( $col ) ) . '">';
					foreach ( (array) $spec['options'] as $val => $opt ) {
						$control .= '<option value="' . esc_attr( (string) $val ) . '"' . selected( $v( $col ), (string) $val, false ) . '>' . esc_html( (string) $opt ) . '</option>';
					}
					$control .= '</select>';
					break;
				case 'checkbox':
					$control = '<input type="checkbox" name="' . esc_attr( $name( $col ) ) . '" value="1"' . checked( 'yes', '' === $v( $col ) && array() === $row ? 'yes' : $v( $col ), false ) . '>';
					break;
				case 'number':
					$control = '<input type="number" name="' . esc_attr( $name( $col ) ) . '" value="' . esc_attr( $v( $col ) ) . '"'
						. ( isset( $spec['min'] ) ? ' min="' . esc_attr( (string) $spec['min'] ) . '"' : '' )
						. ( isset( $spec['max'] ) ? ' max="' . esc_attr( (string) $spec['max'] ) . '"' : '' )
						. ' step="' . esc_attr( (string) ( $spec['step'] ?? '1' ) ) . '"'
						. ( isset( $spec['placeholder'] ) ? ' placeholder="' . esc_attr( (string) $spec['placeholder'] ) . '"' : '' ) . '>';
					break;
				default:
					$control = '<input type="text" name="' . esc_attr( $name( $col ) ) . '" value="' . esc_attr( $v( $col ) ) . '"'
						. ( isset( $spec['maxlength'] ) ? ' maxlength="' . esc_attr( (string) $spec['maxlength'] ) . '"' : '' )
						. ( isset( $spec['width'] ) ? ' style="width:' . esc_attr( (string) $spec['width'] ) . '"' : '' ) . '>';
			}
			$cells[] = '<label class="moksafopoi-cell"><span class="moksafopoi-cell__k">' . esc_html( $label ) . '</span>' . $control . '</label>';
		}

		return '<div class="mowp-repeater__row">' . implode( '', $cells )
			. '<button type="button" class="button-link mowp-repeater__del">' . esc_html__( 'Remove', 'moksa-points-for-woocommerce' ) . '</button></div>';
	}

	/**
	 * Columns of a row list: what the kit validates each cell against, plus how the screen draws it
	 * (`label`, `hidden`, `ui`, `width`). Keys the kit does not know are ignored by it.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function map_columns( string $id ): array {
		$mult = array(
			'type'  => 'number',
			'min'   => 0,
			'max'   => Multipliers::MAX_MULTIPLIER,
			'step'  => '0.1',
			'label' => __( 'Multiplier', 'moksa-points-for-woocommerce' ),
		);
		switch ( self::MAPS[ $id ] ?? '' ) {
			case 'role_map':
				$roles = array( '' => __( '— Choose —', 'moksa-points-for-woocommerce' ) );
				foreach ( ( function_exists( 'wp_roles' ) ? wp_roles()->roles : array() ) as $role => $info ) {
					$roles[ sanitize_key( (string) $role ) ] = isset( $info['name'] ) ? translate_user_role( (string) $info['name'] ) : (string) $role;
				}
				return array(
					'role' => array(
						'type'    => 'select',
						'options' => $roles,
						'label'   => __( 'Role', 'moksa-points-for-woocommerce' ),
					),
					'mult' => $mult,
				);

			case 'tier_map':
				return array(
					'min'  => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'label' => __( 'Amount reached (NT$)', 'moksa-points-for-woocommerce' ),
					),
					'mult' => $mult,
				);

			case 'ladder_map':
				return array(
					'key'       => array(
						'type'      => 'text',
						'maxlength' => 64,
						'hidden'    => true,
					),
					'label'     => array(
						'type'      => 'text',
						'maxlength' => 200,
						'label'     => __( 'Tier name', 'moksa-points-for-woocommerce' ),
						'width'     => '180px',
					),
					'threshold' => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'label' => __( 'Lifetime points needed', 'moksa-points-for-woocommerce' ),
					),
					'reward'    => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'label' => __( 'Bonus the first time a member reaches it', 'moksa-points-for-woocommerce' ),
					),
					'image_id'  => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'ui'    => 'image',
						'label' => __( 'Icon', 'moksa-points-for-woocommerce' ),
					),
					'color'     => array(
						'type'  => 'color',
						'label' => __( 'Colour', 'moksa-points-for-woocommerce' ),
					),
				);

			case 'badge_map':
				return array(
					'label'     => array(
						'type'      => 'text',
						'maxlength' => 200,
						'label'     => __( 'Badge name', 'moksa-points-for-woocommerce' ),
						'width'     => '180px',
					),
					'threshold' => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'label' => __( 'Lifetime points needed', 'moksa-points-for-woocommerce' ),
					),
					'icon'      => array(
						'type'      => 'text',
						'maxlength' => 32,
						'label'     => __( 'Emoji', 'moksa-points-for-woocommerce' ),
						'width'     => '64px',
					),
					'image_id'  => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'ui'    => 'image',
						'label' => __( 'Picture', 'moksa-points-for-woocommerce' ),
					),
				);

			case 'quest_map':
				return array(
					'key'     => array(
						'type'      => 'text',
						'maxlength' => 64,
						'hidden'    => true,
					),
					'desc'    => array(
						'type'   => 'text',
						'hidden' => true,
					),
					'label'   => array(
						'type'      => 'text',
						'maxlength' => 200,
						'label'     => __( 'Quest name', 'moksa-points-for-woocommerce' ),
						'width'     => '180px',
					),
					'event'   => array(
						'type'    => 'select',
						'options' => Quests::events(),
						'label'   => __( 'What is counted', 'moksa-points-for-woocommerce' ),
					),
					'target'  => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'label' => __( 'Target', 'moksa-points-for-woocommerce' ),
					),
					'reward'  => array(
						'type'  => 'number',
						'min'   => 0,
						'step'  => '1',
						'label' => __( 'Reward points', 'moksa-points-for-woocommerce' ),
					),
					'enabled' => array(
						'type'  => 'checkbox',
						'label' => __( 'Enabled', 'moksa-points-for-woocommerce' ),
					),
				);

			case 'gateway_map':
				$gateways = array( '' => __( '— Choose —', 'moksa-points-for-woocommerce' ) );
				foreach ( GatewayPoints::available_gateways() as $gateway => $label ) {
					$gateways[ (string) $gateway ] = (string) $label;
				}
				// A stored method that is no longer installed stays selectable, so its row can be removed.
				foreach ( array_keys( GatewayPoints::map() ) as $gateway ) {
					if ( ! isset( $gateways[ (string) $gateway ] ) ) {
						$gateways[ (string) $gateway ] = (string) $gateway;
					}
				}
				return array(
					'gateway' => array(
						'type'    => 'select',
						'options' => $gateways,
						'label'   => __( 'Payment method', 'moksa-points-for-woocommerce' ),
					),
					'mult'    => $mult,
				);

			case 'currency_map':
				$currencies = array( '' => __( '— Choose —', 'moksa-points-for-woocommerce' ) );
				foreach ( self::offered_currencies() as $currency ) {
					$currencies[ $currency ] = $currency;
				}
				return array(
					'currency' => array(
						'type'    => 'select',
						'options' => $currencies,
						'label'   => __( 'Currency', 'moksa-points-for-woocommerce' ),
					),
					'earn'     => array(
						'type'        => 'number',
						'min'         => 0,
						'step'        => '0.01',
						'label'       => __( 'Points earned per 1 unit', 'moksa-points-for-woocommerce' ),
						'placeholder' => __( 'auto', 'moksa-points-for-woocommerce' ),
					),
					'redeem'   => array(
						'type'        => 'number',
						'min'         => 0,
						'step'        => '1',
						'label'       => __( 'Points to redeem 1 unit', 'moksa-points-for-woocommerce' ),
						'placeholder' => __( 'auto', 'moksa-points-for-woocommerce' ),
					),
				);
		}
		return array();
	}

	/**
	 * Currencies offered in the per-currency rate list: the shop's own, any already configured, and
	 * those a multi-currency plugin adds through the filter.
	 *
	 * @return array<int,string>
	 */
	private static function offered_currencies(): array {
		$currencies = array();
		$base       = strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
		if ( '' !== $base ) {
			$currencies[] = $base;
		}
		/**
		 * Filter the currencies offered in the per-currency rate table.
		 *
		 * @param array<int,string> $currencies
		 */
		$extra = (array) apply_filters( 'moksafopoi_settings_currencies', array() );
		$all   = array_merge( $currencies, array_keys( Rates::map() ), $extra );
		$out   = array();
		foreach ( $all as $currency ) {
			$currency = strtoupper( sanitize_text_field( (string) $currency ) );
			if ( 3 === strlen( $currency ) ) {
				$out[ $currency ] = $currency;
			}
		}
		return array_values( $out );
	}

	/**
	 * Rows of a table setting, read from its stored value (JSON text, or an array on old installs).
	 *
	 * @param mixed $raw Stored option value.
	 * @return array<int,array<string,mixed>>
	 */
	private static function map_rows( string $id, $raw ): array {
		$data = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			return array();
		}
		$rows = array();
		switch ( self::MAPS[ $id ] ?? '' ) {
			case 'role_map':
				foreach ( $data as $role => $mult ) {
					if ( is_scalar( $mult ) ) {
						$rows[] = array(
							'role' => (string) $role,
							'mult' => $mult,
						);
					}
				}
				break;
			case 'gateway_map':
				foreach ( $data as $gateway => $mult ) {
					if ( is_scalar( $mult ) ) {
						$rows[] = array(
							'gateway' => (string) $gateway,
							'mult'    => $mult,
						);
					}
				}
				break;
			case 'currency_map':
				foreach ( $data as $currency => $row ) {
					if ( is_array( $row ) ) {
						$rows[] = array(
							'currency' => (string) $currency,
							'earn'     => isset( $row['earn'] ) && is_scalar( $row['earn'] ) ? $row['earn'] : '',
							'redeem'   => isset( $row['redeem'] ) && is_scalar( $row['redeem'] ) ? $row['redeem'] : '',
						);
					}
				}
				break;
			default:
				$cols = array_keys( self::map_columns( $id ) );
				foreach ( $data as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$out = array();
					foreach ( $cols as $col ) {
						$cell = $row[ $col ] ?? '';
						if ( 'enabled' === $col ) {
							$cell = ! empty( $cell ) ? 'yes' : 'no';
						}
						$out[ $col ] = is_scalar( $cell ) ? $cell : '';
					}
					$rows[] = $out;
				}
		}
		return $rows;
	}

	/**
	 * The stored value of a table setting for the given rows: the same JSON the settings form has
	 * always written ('' when nothing is left), so the modules read it unchanged.
	 *
	 * @param array<int|string,mixed> $rows Rows of column => value (already validated by the kit).
	 */
	private static function map_encode( string $id, array $rows ): string {
		$rows = array_values( array_filter( $rows, 'is_array' ) );
		switch ( self::MAPS[ $id ] ?? '' ) {
			case 'role_map':
				$raw = array();
				foreach ( $rows as $row ) {
					$raw[ (string) ( $row['role'] ?? '' ) ] = $row['mult'] ?? '';
				}
				return self::encode_role_map( $raw );

			case 'tier_map':
				return self::encode_tier_map( array_slice( $rows, 0, self::SPEND_TIER_ROWS ) );

			case 'ladder_map':
				$previous = array();
				$stored   = self::stored_list( $id );
				foreach ( is_array( $stored ) ? $stored : array() as $row ) {
					if ( is_array( $row ) && isset( $row['key'] ) ) {
						$previous[ (string) $row['key'] ] = (int) ( $row['image_id'] ?? 0 );
					}
				}
				return self::normalise_ladder_rows( $rows, $previous );

			case 'badge_map':
				$previous = array();
				$stored   = self::stored_list( $id );
				foreach ( is_array( $stored ) ? $stored : array() as $row ) {
					if ( is_array( $row ) && isset( $row['threshold'] ) ) {
						$previous[ (int) $row['threshold'] ] = (int) ( $row['image_id'] ?? 0 );
					}
				}
				return self::normalise_badge_rows( $rows, $previous );

			case 'quest_map':
				foreach ( $rows as $i => $row ) {
					$on                    = $row['enabled'] ?? '';
					$rows[ $i ]['enabled'] = ( true === $on || in_array( $on, array( 'yes', '1', 1 ), true ) ) ? '1' : '';
				}
				$list = array_slice( self::normalise_quest_rows( $rows ), 0, Quests::MAX_QUESTS );
				return array() === $list ? '' : (string) wp_json_encode( $list );

			case 'gateway_map':
				$raw = array();
				foreach ( $rows as $row ) {
					$raw[ (string) ( $row['gateway'] ?? '' ) ] = $row['mult'] ?? '';
				}
				return GatewayPoints::encode( $raw );

			case 'currency_map':
				$raw = array();
				foreach ( $rows as $row ) {
					$raw[ (string) ( $row['currency'] ?? '' ) ] = array(
						'earn'   => $row['earn'] ?? '',
						'redeem' => $row['redeem'] ?? '',
					);
				}
				return Rates::encode( $raw );
		}
		return '';
	}

	/**
	 * The stored rows of a table setting as decoded data (JSON text, or an array on older installs).
	 *
	 * @return mixed
	 */
	private static function stored_list( string $id ) {
		$raw = get_option( $id, '' );
		return is_string( $raw ) ? json_decode( $raw, true ) : $raw;
	}

	/**
	 * Rows as they will read back once stored. Used as the kit `sanitize` of a row list, so an
	 * unchanged list compares equal to the stored one and is not written again.
	 *
	 * @param mixed $rows
	 * @return array<int,array<string,mixed>>
	 */
	private static function map_canonical( string $id, $rows ): array {
		return self::map_rows( $id, self::map_encode( $id, is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Role => multiplier map to its stored JSON. Only known WP roles are kept; each value is clamped
	 * to (0..MAX]; the neutral 1.0 is dropped so the stored map stays lean.
	 *
	 * @param array<string,mixed> $raw
	 */
	private static function encode_role_map( array $raw ): string {
		$valid = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->roles ) : array();
		$map   = array();
		foreach ( $raw as $role => $value ) {
			$role = sanitize_key( (string) $role );
			if ( '' === $role || ! in_array( $role, $valid, true ) || ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
				continue;
			}
			$mult = Multipliers::clamp( (float) $value );
			if ( 1.0 === $mult ) {
				continue; // neutral — no need to store.
			}
			$map[ $role ] = $mult;
		}
		return array() === $map ? '' : (string) wp_json_encode( $map );
	}

	/**
	 * Spend-tier rows to their stored JSON list of {min,mult}. Rows with min<=0 are dropped; mult is
	 * clamped to (0..MAX].
	 *
	 * @param array<int,mixed> $raw
	 */
	private static function encode_tier_map( array $raw ): string {
		$list = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$min  = isset( $row['min'] ) && is_scalar( $row['min'] ) ? max( 0.0, (float) $row['min'] ) : 0.0;
			$mult = isset( $row['mult'] ) && is_scalar( $row['mult'] ) && '' !== (string) $row['mult'] ? Multipliers::clamp( (float) $row['mult'] ) : 1.0;
			if ( $min <= 0.0 ) {
				continue;
			}
			$list[] = array(
				'min'  => $min,
				'mult' => $mult,
			);
		}
		return array() === $list ? '' : (string) wp_json_encode( $list );
	}

	/**
	 * Media-library picture chooser: a hidden attachment id, a preview and choose / remove buttons.
	 * The media window only lists images; the saved id is checked again on save.
	 *
	 * @param string $name     Field name.
	 * @param int    $image_id Current attachment id.
	 */
	private static function render_image_picker( string $name, int $image_id ): void {
		$preview = ImageField::html( $image_id, '', 'moksafopoi-image-picker__img' );
		echo '<span class="moksafopoi-image-picker">';
		echo '<input type="hidden" class="moksafopoi-image-picker__id" name="' . esc_attr( $name ) . '" value="' . esc_attr( $image_id > 0 && '' !== $preview ? (string) $image_id : '' ) . '">';
		echo '<span class="moksafopoi-image-picker__preview">' . wp_kses_post( $preview ) . '</span> ';
		if ( current_user_can( 'upload_files' ) ) {
			echo '<button type="button" class="button moksafopoi-image-picker__choose">' . esc_html__( 'Choose image', 'moksa-points-for-woocommerce' ) . '</button> ';
			echo '<button type="button" class="button-link moksafopoi-image-picker__remove">' . esc_html__( 'Remove', 'moksa-points-for-woocommerce' ) . '</button>';
		}
		echo '</span>';
	}

	/**
	 * Colour well plus hex text box (kept in sync by the settings script).
	 *
	 * @param string $dom_id Id of the hex text box.
	 * @param string $name   Field name.
	 * @param string $value  Current hex colour or ''.
	 */
	private static function render_color_input( string $dom_id, string $name, string $value ): void {
		$value = ImageField::color( $value );
		echo '<input type="color" class="moksafopoi-color-picker" data-target="' . esc_attr( $dom_id ) . '" value="' . esc_attr( '' !== $value ? $value : '#f59e0b' ) . '" style="width:36px;height:28px;padding:0;vertical-align:middle"> ';
		echo '<input type="text" id="' . esc_attr( $dom_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="#f59e0b" maxlength="7" style="width:84px">';
	}

	/** How many badge rows the editor offers. */
	private const BADGE_ROWS = 10;

	/**
	 * Badge rows to the stored JSON ('' falls back to the bundled badges).
	 *
	 * @param array<int|string,mixed> $rows
	 * @param array<int,int>|null     $previous Pictures stored before a settings-form save (threshold => id), or null for an import.
	 */
	private static function normalise_badge_rows( array $rows, ?array $previous ): string {
		$list = array();
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $list ) >= self::BADGE_ROWS ) {
				continue;
			}
			$label     = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
			$threshold = isset( $row['threshold'] ) ? (int) sanitize_text_field( (string) $row['threshold'] ) : 0;
			if ( '' === $label || $threshold <= 0 || isset( $seen[ $threshold ] ) ) {
				continue;
			}
			$seen[ $threshold ] = true;
			$list[]             = array(
				'threshold' => min( 1000000000, $threshold ),
				'label'     => $label,
				'icon'      => mb_substr( sanitize_text_field( (string) ( $row['icon'] ?? '' ) ), 0, 8 ),
				'image_id'  => null === $previous
					? ImageField::sanitize( $row['image_id'] ?? 0 )
					: ImageField::from_form( $row['image_id'] ?? 0, (int) ( $previous[ $threshold ] ?? 0 ) ),
			);
		}
		return array() === $list ? '' : (string) wp_json_encode( $list );
	}

	/**
	 * Re-sanitise an imported ladder value (array or JSON string) into the stored JSON shape.
	 *
	 * @param mixed $raw
	 */
	private static function import_ladder_map( $raw ): string {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		return self::normalise_ladder_rows( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Shared normaliser for both save paths: name required, threshold >= 0, capped at
	 * {@see Tiers::MAX_ROWS} rows, encoded as JSON ('' clears the option back to the starter ladder).
	 *
	 * @param array<int|string,mixed> $rows
	 * @param array<string,int>|null  $previous Pictures stored before a settings-form save (key => id), or
	 *                                          null for an import, where no upload permission applies.
	 */
	private static function normalise_ladder_rows( array $rows, ?array $previous = null ): string {
		$list = array();
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $list ) >= Tiers::MAX_ROWS ) {
				continue;
			}
			$label = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
			if ( '' === $label ) {
				continue; // A blank name drops the rung.
			}
			$key = sanitize_key( (string) ( $row['key'] ?? '' ) );
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				// A new rung gets a key of its own that never changes, so its one-off bonus is tied to
				// the rung and not to its position in the table.
				$key = 'tier_' . strtolower( wp_generate_password( 8, false, false ) );
			}
			$seen[ $key ] = true;
			$list[]       = array(
				'key'       => $key,
				'label'     => $label,
				'threshold' => isset( $row['threshold'] ) ? max( 0, (int) sanitize_text_field( (string) $row['threshold'] ) ) : 0,
				'reward'    => isset( $row['reward'] ) ? max( 0, min( 10000000, (int) sanitize_text_field( (string) $row['reward'] ) ) ) : 0,
				'image_id'  => null === $previous
					? ImageField::sanitize( $row['image_id'] ?? 0 )
					: ImageField::from_form( $row['image_id'] ?? 0, (int) ( $previous[ $key ] ?? 0 ) ),
				'color'     => ImageField::color( $row['color'] ?? '' ),
			);
		}
		return array() === $list ? '' : (string) wp_json_encode( $list );
	}

	/**
	 * Re-sanitise an imported quest list (array or JSON string) into the stored JSON shape.
	 *
	 * @param mixed $raw
	 */
	private static function import_quest_map( $raw ): string {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		$rows = self::normalise_quest_rows( is_array( $raw ) ? $raw : array() );
		return array() === $rows ? '' : (string) wp_json_encode( $rows );
	}

	/**
	 * Shared normaliser for both quest save paths. A quest KEY is preserved when the row already had
	 * one — the key is what member progress is filed under, so renaming a quest must not silently
	 * reset everybody's progress or re-pay a finished quest.
	 *
	 * @param array<int|string,mixed> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private static function normalise_quest_rows( array $rows ): array {
		$list   = array();
		$events = Quests::events();
		$used   = array();

		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) || count( $list ) >= Quests::MAX_QUESTS ) {
				continue;
			}
			$label = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
			if ( '' === $label ) {
				continue; // A blank name removes the quest.
			}
			$event = isset( $row['event'] ) ? sanitize_key( (string) $row['event'] ) : '';
			if ( ! isset( $events[ $event ] ) ) {
				continue;
			}

			$key = isset( $row['key'] ) ? sanitize_key( (string) $row['key'] ) : '';
			if ( '' === $key || isset( $used[ $key ] ) ) {
				$key = 'q' . substr( md5( $label . '|' . $event . '|' . (string) $index ), 0, 10 );
			}
			$used[ $key ] = true;

			$list[] = array(
				'key'     => $key,
				'label'   => $label,
				'desc'    => isset( $row['desc'] ) ? sanitize_text_field( (string) $row['desc'] ) : '',
				'event'   => $event,
				'target'  => max( 1, (int) sanitize_text_field( (string) ( $row['target'] ?? 1 ) ) ),
				'reward'  => min( Quests::MAX_REWARD, max( 0, (int) sanitize_text_field( (string) ( $row['reward'] ?? 0 ) ) ) ),
				'enabled' => ! empty( $row['enabled'] ),
			);
		}

		return $list;
	}

	/**
	 * Re-sanitise an imported payment-method map into the stored JSON shape.
	 *
	 * @param mixed $raw
	 */
	private static function import_gateway_map( $raw ): string {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			return '';
		}
		GatewayPoints::save( $raw );
		return (string) get_option( GatewayPoints::OPTION, '' );
	}

	/**
	 * Re-sanitise an imported per-currency map into the stored JSON shape.
	 *
	 * @param mixed $raw
	 */
	private static function import_currency_map( $raw ): string {
		if ( is_string( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw     = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw ) ) {
			return '';
		}
		Rates::save( $raw );
		return (string) get_option( Rates::OPTION, '' );
	}

	/**
	 * Stream the current settings as a downloadable JSON file (匯出). Its own nonce; manage_woocommerce
	 * enforced. Wired to admin_post_moksafopoi_export_settings by Plugin.
	 */
	public static function handle_export(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-points-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'moksafopoi_export_settings' );

		nocache_headers();
		header( 'Content-Disposition: attachment; filename="' . SettingsPorter::export_filename() . '"' );
		// wp_send_json 送出 application/json 並結束請求；旗標與 SettingsPorter::export_json() 相同（易讀、不轉義中文與斜線）。
		wp_send_json( SettingsPorter::export_payload(), 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Restore settings from the uploaded JSON (匯入). Called from {@see handle()} AFTER the nonce +
	 * capability are verified. Reads the uploaded temp file, decodes, and delegates to SettingsPorter,
	 * then redirects back with a result notice. Only known keys are written (see SettingsPorter).
	 */
	/**
	 * Read an uploaded temp file (already checked with is_uploaded_file). '' when unreadable or empty;
	 * SettingsPorter::decode_upload() then rejects it and enforces the size cap.
	 */
	private static function read_upload( string $path ): string {
		try {
			$file = new \SplFileObject( $path, 'r' );
			$size = (int) $file->getSize();
			return $size > 0 ? (string) $file->fread( $size ) : '';
		} catch ( \RuntimeException $e ) {
			return '';
		}
	}

	private static function handle_import(): void {
		// handle() 已驗過；這裡再驗一次，讓這支函式自己也成立（也讓 PHPCS 看得到）。
		check_admin_referer( self::NONCE );
		if ( empty( $_FILES['moksafopoi_import_file']['tmp_name'] ) || ! is_uploaded_file( sanitize_text_field( wp_unslash( (string) $_FILES['moksafopoi_import_file']['tmp_name'] ) ) ) ) {
			wp_safe_redirect( RedirectNotice::url( array( 'moksafopoi_import_error' => 'nofile' ), self::page_url( 'tools' ) ) );
			exit;
		}
		$tmp      = sanitize_text_field( wp_unslash( (string) $_FILES['moksafopoi_import_file']['tmp_name'] ) );
		$contents = self::read_upload( $tmp );
		$payload  = SettingsPorter::decode_upload( $contents );
		if ( null === $payload ) {
			wp_safe_redirect( RedirectNotice::url( array( 'moksafopoi_import_error' => 'parse' ), self::page_url( 'tools' ) ) );
			exit;
		}
		$res = SettingsPorter::import_payload( $payload );
		if ( true !== ( $res['ok'] ?? false ) ) {
			wp_safe_redirect( RedirectNotice::url( array( 'moksafopoi_import_error' => 'format' ), self::page_url( 'tools' ) ) );
			exit;
		}
		wp_safe_redirect(
			RedirectNotice::url(
				array(
					'moksafopoi_imported' => (int) $res['applied'],
					'moksafopoi_skipped'  => (int) $res['skipped'],
				),
				self::page_url( 'tools' )
			)
		);
		exit;
	}

	/**
	 * 餘額 CSV 匯入 handler. Called from {@see handle()} AFTER the nonce + capability are verified.
	 * Delegates parsing / booking to {@see BalanceImporter}, stashes the report in a short-lived
	 * transient for the current operator, and redirects back to 工具.
	 */
	private static function handle_balance_import(): void {
		// handle() 已驗過；這裡再驗一次，讓這支函式自己也成立（也讓 PHPCS 看得到）。
		check_admin_referer( self::NONCE );
		$batch   = isset( $_POST['moksafopoi_balance_batch'] ) ? sanitize_key( wp_unslash( (string) $_POST['moksafopoi_balance_batch'] ) ) : '';
		$dry_run = isset( $_POST['moksafopoi_balance_dry_run'] );
		$tmp     = isset( $_FILES['moksafopoi_balance_file']['tmp_name'] )
			? sanitize_text_field( wp_unslash( (string) $_FILES['moksafopoi_balance_file']['tmp_name'] ) )
			: '';

		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			$result = array(
				'ok'    => false,
				'error' => __( 'Please choose a CSV file to upload.', 'moksa-points-for-woocommerce' ),
			);
		} else {
			$result = BalanceImporter::run( $tmp, $batch, $dry_run );
		}
		$result['dry_run'] = $dry_run;

		set_transient( self::balance_report_key(), $result, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( RedirectNotice::url( array( 'moksafopoi_balance_import' => $dry_run ? 'preview' : 'done' ), self::page_url( 'tools' ) ) );
		exit;
	}

	/**
	 * 帳本彙總 handler. Called from {@see handle()} after the nonce + capability check.
	 */
	private static function handle_retention(): void {
		// handle() 已驗過；這裡再驗一次，讓這支函式自己也成立（也讓 PHPCS 看得到）。
		check_admin_referer( self::NONCE );
		$days    = isset( $_POST['moksafopoi_retention_days'] ) ? absint( wp_unslash( $_POST['moksafopoi_retention_days'] ) ) : 0;
		$dry_run = isset( $_POST['moksafopoi_retention_dry_run'] );

		$result = Retention::run( $days, $dry_run );
		set_transient( self::retention_report_key(), $result, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( add_query_arg( 'moksafopoi_retention', $dry_run ? 'preview' : 'done', self::page_url( 'tools' ) ) );
		exit;
	}

	/** Transient key holding the last retention report for the current operator. */
	private static function retention_report_key(): string {
		return 'moksafopoi_retention_' . get_current_user_id();
	}

	/**
	 * The 帳本彙總 card: what compaction does, what it deliberately refuses to touch, and the form.
	 */
	private static function render_retention_card(): void {
		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Compact old ledger entries', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';

		echo '<p class="mowp-section-card__desc">'
			. esc_html__( 'Replace each member\'s entries older than the cutoff with a single opening-balance row. Balances stay exactly the same — the sum is preserved and verified per member before anything is deleted — but the individual old rows are gone for good.', 'moksa-points-for-woocommerce' )
			. '</p>';
		echo '<p class="mowp-section-card__desc">'
			. esc_html(
				sprintf(
					/* translators: %s: the minimum age in days that may be compacted. */
					__( 'Entries newer than %s days are never compacted: deleting a row also deletes the duplicate-protection key that stops a replayed payment notification from awarding the same points twice. Entries that have not expired yet are left alone too, because they are still live inventory for the expiry engine.', 'moksa-points-for-woocommerce' ),
					number_format_i18n( Retention::MIN_AGE_DAYS )
				)
			)
			. '</p>';

		self::render_retention_report();

		echo '<div class="mowp-field">';
		echo '<label class="mowp-field__label" for="moksafopoi_retention_days">' . esc_html__( 'Compact entries older than (days)', 'moksa-points-for-woocommerce' ) . '</label>';
		echo '<input type="number" id="moksafopoi_retention_days" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_retention_days" class="small-text" value="730" min="' . esc_attr( (string) Retention::MIN_AGE_DAYS ) . '" step="1">';
		echo '</div>';

		echo '<div class="mowp-field">';
		echo '<label><input type="checkbox" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_retention_dry_run" value="1" checked> '
			. esc_html__( 'Preview only (write nothing)', 'moksa-points-for-woocommerce' ) . '</label><br><br>';
		echo '<button type="submit" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_do_retention" value="1" class="button button-secondary" onclick="return confirm(' . esc_attr( (string) wp_json_encode( __( 'Old entries will be replaced by one opening-balance row per member. Balances do not change, but the old rows cannot be recovered. Continue?', 'moksa-points-for-woocommerce' ) ) ) . ');">'
			. esc_html__( 'Run', 'moksa-points-for-woocommerce' ) . '</button>';
		echo '</div>';

		echo '</div></section>';
	}

	/** Render (and consume) the last retention report. */
	private static function render_retention_report(): void {
		$report = get_transient( self::retention_report_key() );
		if ( ! is_array( $report ) ) {
			return;
		}
		delete_transient( self::retention_report_key() );

		$head = empty( $report['dry_run'] )
			? __( 'Compaction complete.', 'moksa-points-for-woocommerce' )
			: __( 'Preview only — nothing was written.', 'moksa-points-for-woocommerce' );

		$summary = sprintf(
			/* translators: 1: members affected; 2: entries compacted; 3: the cutoff datetime. */
			__( '%1$s members, %2$s entries older than %3$s.', 'moksa-points-for-woocommerce' ),
			number_format_i18n( (int) $report['users'] ),
			number_format_i18n( (int) $report['rows'] ),
			(string) $report['cutoff']
		);

		echo '<div class="notice notice-info inline"><p><strong>' . esc_html( $head ) . '</strong><br>' . esc_html( $summary );
		if ( ! empty( $report['skipped_users'] ) ) {
			echo '<br>' . esc_html(
				sprintf(
					/* translators: %s: number of members skipped. */
					__( '%s members were skipped and left untouched.', 'moksa-points-for-woocommerce' ),
					number_format_i18n( (int) $report['skipped_users'] )
				)
			);
		}
		echo '</p></div>';
	}

	/** Transient key holding the last CSV import report for the current operator. */
	private static function balance_report_key(): string {
		return 'moksafopoi_bal_import_' . get_current_user_id();
	}

	/**
	 * The 餘額 CSV 匯入 card: the last report (if any), the format help, and the upload inputs, which
	 * post through the tools-page actions form like the settings import above it.
	 */
	private static function render_balance_import_card(): void {
		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Import points / store credit (CSV)', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';

		echo '<p class="mowp-section-card__desc">'
			. esc_html__( 'Seed existing balances when moving from another plugin or a spreadsheet. The first row must be a header; the "user" column accepts a user ID, e-mail or username, and the optional columns are points, credit, note and expires_at (YYYY-MM-DD).', 'moksa-points-for-woocommerce' )
			. '</p>';
		echo '<p class="mowp-section-card__desc"><code>user,points,credit,expires_at</code><br><code>vip@example.com,1200,50,2027-12-31</code></p>';
		echo '<p class="mowp-section-card__desc">'
			. esc_html__( 'Every row is booked once per batch code, so re-uploading the same file with the same batch code adds nothing a second time. Always run the preview first — it reports exactly what would happen and writes nothing.', 'moksa-points-for-woocommerce' )
			. '</p>';

		// Right after an upload the report is the answer to what was just done, so it shows at once;
		// otherwise it is fetched only when asked for.
		if ( null !== RedirectNotice::get( 'moksafopoi_balance_import' ) ) {
			self::render_balance_report();
		} else {
			self::render_lazy( 'moksafopoi_tools_balance_report', __( 'Show the last import report', 'moksa-points-for-woocommerce' ) );
		}

		echo '<div class="mowp-field">';
		echo '<label class="mowp-field__label" for="moksafopoi_balance_batch">' . esc_html__( 'Batch code', 'moksa-points-for-woocommerce' ) . '</label>';
		echo '<span class="mowp-field__desc">' . esc_html__( 'A short code identifying this import, e.g. migration-2026. Reusing a code makes the import idempotent; a NEW code books the rows again.', 'moksa-points-for-woocommerce' ) . '</span>';
		echo '<input type="text" id="moksafopoi_balance_batch" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_balance_batch" class="regular-text" value="" placeholder="migration-2026">';
		echo '</div>';

		echo '<div class="mowp-field">';
		echo '<input type="file" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_balance_file" accept="text/csv,.csv"><br><br>';
		echo '<label><input type="checkbox" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_balance_dry_run" value="1" checked> '
			. esc_html__( 'Preview only (write nothing)', 'moksa-points-for-woocommerce' ) . '</label><br><br>';
		echo '<button type="submit" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_do_balance_import" value="1" class="button button-secondary">'
			. esc_html__( 'Upload CSV', 'moksa-points-for-woocommerce' ) . '</button>';
		echo '</div>';

		echo '</div></section>';
	}

	/**
	 * The recent webhook deliveries, so an operator can see at a glance whether their endpoint is
	 * actually accepting events (the question every webhook integration ends up asking).
	 */
	private static function render_webhook_log_card(): void {
		if ( 'yes' !== get_option( 'moksafopoi_webhooks_enabled', 'no' ) ) {
			return;
		}
		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Webhook deliveries', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';
		self::render_lazy( 'moksafopoi_tools_webhook_log', __( 'Show recent deliveries', 'moksa-points-for-woocommerce' ) );
		echo '</div></section>';
	}

	/** The recent webhook deliveries table (loaded on request). */
	private static function render_webhook_log(): void {
		$log = \Moksafopoi\Modules\Webhooks\Module::recent_log();
		if ( array() === $log ) {
			echo '<p class="mowp-section-card__desc">' . esc_html__( 'Nothing delivered yet.', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			echo '<div style="padding:4px 22px 14px"><table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Time (UTC)', 'moksa-points-for-woocommerce' ), __( 'Event', 'moksa-points-for-woocommerce' ), __( 'Response', 'moksa-points-for-woocommerce' ) ) as $header ) {
				echo '<th>' . esc_html( (string) $header ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $log as $row ) {
				$code  = (int) ( $row['code'] ?? 0 );
				$error = (string) ( $row['error'] ?? '' );
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['t'] ?? '' ) ) . '</td>';
				echo '<td><code>' . esc_html( (string) ( $row['event'] ?? '' ) ) . '</code></td>';
				echo '<td>' . esc_html( 0 === $code ? $error : (string) $code ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	/**
	 * The per-tool list of change-making MCP tools, with the endpoint and the risk note, escaped.
	 * Only administrators can tick them; others see the list switched off.
	 *
	 * @param string $id Option id.
	 */
	private static function mcp_tools_html( string $id ): string {
		$html  = '<p class="mowp-row__desc">' . esc_html__( 'MCP endpoint:', 'moksa-points-for-woocommerce' )
			. ' <code>' . esc_html( \Moksafopoi\Mcp\Provider::endpoint_url() ) . '</code> '
			. esc_html__( '(the older address', 'moksa-points-for-woocommerce' )
			. ' <code>' . esc_html( \Moksafopoi\Mcp\Server::endpoint_url() ) . '</code> '
			. esc_html__( 'still works and lists points tools only)', 'moksa-points-for-woocommerce' ) . '</p>';
		$html .= '<div class="mowp-note mowp-note--warn">'
			. esc_html__( 'Create the application password for AI tools on a dedicated account with only the permissions it needs. If your AI tool is set to approve tool calls automatically, ticking a change here lets the AI confirm it by itself — the site cannot tell the difference.', 'moksa-points-for-woocommerce' )
			. '</div>';
		if ( 'yes' === get_option( 'moksafopoi_mcp_expose_destructive', 'no' ) ) {
			$html .= '<div class="mowp-note mowp-note--warn">'
				. esc_html__( 'The single "allow external MCP to execute changes" switch has been replaced by this list. Nothing has been ticked for you: tick the changes you want AI tools to make, then save.', 'moksa-points-for-woocommerce' )
				. '</div>';
		}

		$choices = \Moksafopoi\Mcp\Provider::destructive_choices();
		if ( array() === $choices ) {
			return $html . '<p class="mowp-row__desc">' . esc_html__( 'No change tools are available (requires WordPress 6.9 or later and the Abilities module).', 'moksa-points-for-woocommerce' ) . '</p>';
		}
		$can_edit = current_user_can( self::MCP_TOOLS_CAP );
		if ( ! $can_edit ) {
			$html .= '<p class="mowp-row__desc">' . esc_html__( 'Only administrators can change these.', 'moksa-points-for-woocommerce' ) . '</p>';
		}
		$picked = (array) get_option( $id, array() );
		$html  .= '<fieldset class="mowp-checklist"' . ( $can_edit ? '' : ' disabled' ) . '>';
		foreach ( $choices as $name => $choice ) {
			$html .= '<label class="mowp-checklist__item"><input type="checkbox" name="' . esc_attr( $id ) . '[]" value="' . esc_attr( $name ) . '"'
				. checked( in_array( $name, $picked, true ), true, false ) . '> '
				. esc_html( (string) $choice['label'] )
				. ' <code>' . esc_html( (string) $choice['capability'] ) . '</code></label><br>';
		}
		return $html . '</fieldset>';
	}
	/**
	 * The MCP call log for points tools: every external tool call, whether it was proposed, carried
	 * out, refused or failed. Only a fingerprint of the arguments is kept, never their content.
	 */
	private static function render_mcp_audit_card(): void {
		if ( 'yes' !== get_option( 'moksafopoi_mcp_enabled', 'no' ) ) {
			return;
		}
		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'External AI (MCP) call log', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';
		echo '<p class="mowp-section-card__desc">' . esc_html__( 'Only a fingerprint of what was sent is kept, never the content.', 'moksa-points-for-woocommerce' ) . '</p>';
		self::render_lazy( 'moksafopoi_tools_mcp_log', __( 'Show recent calls', 'moksa-points-for-woocommerce' ) );
		echo '</div></section>';
	}

	/** The MCP call tables (loaded on request). */
	private static function render_mcp_log(): void {
		$rows  = \Moksafopoi\Mcp\Provider::recent_calls( 50 );
		$older = \Moksafopoi\Mcp\CallGuard::recent();

		if ( array() === $rows ) {
			echo '<p class="mowp-section-card__desc">' . esc_html__( 'No external tool calls yet.', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			echo '<div style="padding:4px 22px 14px"><table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Time', 'moksa-points-for-woocommerce' ), __( 'Account', 'moksa-points-for-woocommerce' ), __( 'Tool', 'moksa-points-for-woocommerce' ), __( 'Type', 'moksa-points-for-woocommerce' ), __( 'Result', 'moksa-points-for-woocommerce' ) ) as $header ) {
				echo '<th>' . esc_html( (string) $header ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( $row['time'] ) . '</td>';
				echo '<td>' . esc_html( $row['user'] ) . '</td>';
				echo '<td><code>' . esc_html( $row['tool'] ) . '</code></td>';
				echo '<td>' . esc_html( $row['change'] ? __( 'Change', 'moksa-points-for-woocommerce' ) : __( 'Read', 'moksa-points-for-woocommerce' ) ) . '</td>';
				echo '<td>' . esc_html( $row['result'] ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}

		if ( array() !== $older ) {
			echo '<p class="mowp-section-card__desc">' . esc_html__( 'Earlier calls to the points-only endpoint:', 'moksa-points-for-woocommerce' ) . '</p>';
			echo '<div style="padding:4px 22px 14px"><table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Time (UTC)', 'moksa-points-for-woocommerce' ), __( 'Account', 'moksa-points-for-woocommerce' ), __( 'Tool', 'moksa-points-for-woocommerce' ), __( 'Type', 'moksa-points-for-woocommerce' ), __( 'Result', 'moksa-points-for-woocommerce' ) ) as $header ) {
				echo '<th>' . esc_html( (string) $header ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $older as $row ) {
				$user = get_userdata( (int) ( $row['user'] ?? 0 ) );
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['t'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( $user instanceof \WP_User ? $user->user_login : (string) ( $row['user'] ?? '' ) ) . '</td>';
				echo '<td><code>' . esc_html( (string) ( $row['tool'] ?? '' ) ) . '</code></td>';
				echo '<td>' . esc_html( empty( $row['destr'] ) ? __( 'Read', 'moksa-points-for-woocommerce' ) : __( 'Change', 'moksa-points-for-woocommerce' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['outcome'] ?? '' ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	/** Render (and consume) the last CSV import report; says so when there is none. */
	private static function render_balance_report(): void {
		$report = get_transient( self::balance_report_key() );
		if ( ! is_array( $report ) ) {
			echo '<p class="mowp-section-card__desc">' . esc_html__( 'No import report. A report is kept for 5 minutes after an upload.', 'moksa-points-for-woocommerce' ) . '</p>';
			return;
		}
		delete_transient( self::balance_report_key() );

		if ( empty( $report['ok'] ) ) {
			echo '<div class="notice notice-error inline"><p>'
				. esc_html( (string) ( $report['error'] ?? __( 'The import failed.', 'moksa-points-for-woocommerce' ) ) )
				. '</p></div>';
			return;
		}

		$summary = sprintf(
			/* translators: 1: rows read; 2: rows applied; 3: rows skipped as already imported; 4: rows rejected. */
			__( 'Read %1$s rows: %2$s to apply, %3$s already imported, %4$s rejected.', 'moksa-points-for-woocommerce' ),
			number_format_i18n( (int) $report['rows'] ),
			number_format_i18n( (int) $report['applied'] ),
			number_format_i18n( (int) $report['skipped'] ),
			number_format_i18n( (int) $report['failed'] )
		);
		$totals = sprintf(
			/* translators: 1: total points; 2: total store credit. */
			__( 'Totals: %1$s points and %2$s store credit.', 'moksa-points-for-woocommerce' ),
			number_format_i18n( (int) $report['points'] ),
			number_format_i18n( (float) $report['credit'], 2 )
		);
		$head = empty( $report['dry_run'] )
			? __( 'Import complete.', 'moksa-points-for-woocommerce' )
			: __( 'Preview only — nothing was written.', 'moksa-points-for-woocommerce' );

		echo '<div class="notice notice-info inline"><p><strong>' . esc_html( $head ) . '</strong><br>'
			. esc_html( $summary ) . '<br>' . esc_html( $totals ) . '</p>';
		if ( ! empty( $report['messages'] ) && is_array( $report['messages'] ) ) {
			echo '<ul style="margin:0 0 10px 18px;list-style:disc">';
			foreach ( $report['messages'] as $message ) {
				echo '<li>' . esc_html( (string) $message ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Render the 工具 / 紀錄 pane: 匯出 download link, 匯入 file upload, the other actions and the
	 * logs. The action inputs post through {@see render_actions_form()} (multipart, so the files
	 * transmit); the export link is a plain nonce'd GET; the logs load when opened.
	 */
	private static function render_tools_pane(): void {
		$export_url = wp_nonce_url( admin_url( 'admin-post.php?action=moksafopoi_export_settings' ), 'moksafopoi_export_settings' );

		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Export settings', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';
		echo '<p class="mowp-section-card__desc">' . esc_html__( 'Download all current points settings as a JSON file, for backup or moving to another site.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<div class="mowp-field"><a class="button button-secondary" href="' . esc_url( $export_url ) . '">' . esc_html__( 'Download settings JSON', 'moksa-points-for-woocommerce' ) . '</a></div>';
		echo '</div></section>';

		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Import settings', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';
		echo '<p class="mowp-section-card__desc">' . esc_html__( 'Upload a previously exported JSON file to restore settings. Only settings this plugin recognizes are applied; unknown items are automatically skipped; every change is recorded in the change log below.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<div class="mowp-field"><input type="file" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_import_file" accept="application/json,.json"><br><br>';
		echo '<button type="submit" form="' . esc_attr( self::ACTIONS_FORM ) . '" name="moksafopoi_do_import" value="1" class="button button-secondary" onclick="return confirm(' . esc_attr( (string) wp_json_encode( __( 'Are you sure you want to overwrite the current settings with the uploaded file?', 'moksa-points-for-woocommerce' ) ) ) . ');">' . esc_html__( 'Upload and apply', 'moksa-points-for-woocommerce' ) . '</button></div>';
		echo '</div></section>';

		self::render_balance_import_card();
		self::render_webhook_log_card();
		self::render_mcp_audit_card();
		self::render_retention_card();

		echo '<section class="mowp-section-card"><div class="mowp-section-card__head"><span class="mowp-section-card__title">'
			. esc_html__( 'Settings change log', 'moksa-points-for-woocommerce' ) . '</span><span class="mowp-section-card__chev" aria-hidden="true"></span></div><div class="mowp-section-card__body">';
		self::render_lazy( 'moksafopoi_tools_settings_log', __( 'Show recent changes', 'moksa-points-for-woocommerce' ) );
		echo '</div></section>';
	}

	/** The recent settings changes table (loaded on request). */
	private static function render_settings_log(): void {
		$log = SettingsAudit::recent( 50 );
		if ( array() === $log ) {
			echo '<p class="mowp-section-card__desc">' . esc_html__( 'There is no change log yet.', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			echo '<div style="padding:4px 22px 14px"><table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Time (UTC)', 'moksa-points-for-woocommerce' ), __( 'User', 'moksa-points-for-woocommerce' ), __( 'Settings', 'moksa-points-for-woocommerce' ), __( 'Old value → new value', 'moksa-points-for-woocommerce' ), __( 'Source', 'moksa-points-for-woocommerce' ) ) as $h ) {
				echo '<th>' . esc_html( (string) $h ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $log as $row ) {
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['t'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['user'] ?? '' ) ) . '</td>';
				echo '<td><code>' . esc_html( (string) ( $row['key'] ?? '' ) ) . '</code></td>';
				echo '<td>' . esc_html( (string) ( $row['old'] ?? '' ) ) . ' → ' . esc_html( (string) ( $row['new'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( (string) ( $row['source'] ?? '' ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	/**
	 * A closed section whose content is fetched over REST only when it is opened (moksa-kit `lazy_cb`),
	 * so the logs and reports behind it are neither queried nor in the page until asked for.
	 *
	 * @param string $field_id One of {@see LAZY_PARTS}.
	 * @param string $label    The summary text.
	 */
	private static function render_lazy( string $field_id, string $label ): void {
		echo '<div class="moksafopoi-lazy-wrap">' . wp_kses( SettingsUi::lazy( $field_id, $label ), self::allowed_html() ) . '</div>';
	}

	/**
	 * The form the tools-page actions (settings import, balance import, ledger compaction) post through.
	 * Their inputs sit in the cards above and point here with the `form` attribute.
	 */
	private static function render_actions_form(): void {
		echo '<form id="' . esc_attr( self::ACTIONS_FORM ) . '" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="moksafopoi_scope" value="tools">';
		wp_nonce_field( self::NONCE, '_wpnonce', true );
		echo '</form>';
	}

	/* ------------------------------------------------------------------ moksa-kit */

	/**
	 * Register this screen with moksa-kit: REST save of the changed fields only, first-paint preload,
	 * unsaved-change tracking, content loaded on request. The form still works without JavaScript.
	 */
	public static function register_kit(): void {
		KitScreen::register(
			array(
				'api'        => 1,
				'id'         => self::KIT_ID,
				'prefix'     => 'moksafopoi_',
				'rest_ns'    => 'moksafopoi/v1',
				'capability' => self::CAP,
				'pages'      => array_keys( self::pages() ),
				'fields'     => array( self::class, 'kit_fields' ),
				'current'    => array( self::class, 'current_page' ),
				'messages'   => self::kit_messages(),
				'audit'      => array( SettingsAudit::class, 'record' ),
				'store_get'  => array( self::class, 'store_get' ),
				'store_set'  => array( self::class, 'store_set' ),
			)
		);
		add_filter( 'rest_request_before_callbacks', array( self::class, 'rest_drop_unchanged' ), 10, 3 );
	}

	/**
	 * The fields of one sub-page in the shape moksa-kit reads.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function kit_fields( string $page ): array {
		$pages = self::pages();
		if ( ! isset( $pages[ $page ] ) ) {
			return array();
		}
		if ( 'tools' === $page ) {
			$out = array();
			foreach ( array_keys( self::LAZY_PARTS ) as $id ) {
				if ( 'moksafopoi_tools_webhook_log' === $id && 'yes' !== get_option( 'moksafopoi_webhooks_enabled', 'no' ) ) {
					continue;
				}
				if ( 'moksafopoi_tools_mcp_log' === $id && 'yes' !== get_option( 'moksafopoi_mcp_enabled', 'no' ) ) {
					continue;
				}
				$out[] = array(
					'id'      => $id,
					'type'    => 'display',
					'lazy_cb' => static fn(): array => self::lazy_html( $id ),
				);
			}
			return $out;
		}

		$tabs = (array) $pages[ $page ]['tabs'];
		$out  = array();
		foreach ( self::groups() as $group ) {
			$tab = (string) ( $group['tab'] ?? self::DEFAULT_TAB );
			if ( ! array_key_exists( $tab, self::tabs() ) ) {
				$tab = self::DEFAULT_TAB;
			}
			if ( ! in_array( $tab, $tabs, true ) ) {
				continue;
			}
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				$kit = self::kit_field( $field );
				if ( null !== $kit ) {
					$out[] = $kit;
				}
			}
		}
		return $out;
	}

	/**
	 * One field of this screen described for moksa-kit (validation, storage, extra permission).
	 *
	 * @param array<string,mixed> $field
	 * @return array<string,mixed>|null
	 */
	private static function kit_field( array $field ): ?array {
		$id = (string) ( $field['id'] ?? '' );
		if ( '' === $id ) {
			return null;
		}
		$type    = (string) ( $field['type'] ?? 'toggle' );
		$default = $field['default'] ?? '';

		if ( isset( self::MAPS[ $id ] ) ) {
			$max = array(
				'role_map'     => 100,
				'tier_map'     => self::SPEND_TIER_ROWS,
				'ladder_map'   => Tiers::MAX_ROWS,
				'badge_map'    => self::BADGE_ROWS,
				'quest_map'    => Quests::MAX_QUESTS,
				'gateway_map'  => 100,
				'currency_map' => 100,
			);
			$columns = array();
			foreach ( self::map_columns( $id ) as $col => $spec ) {
				$columns[ $col ] = array_intersect_key( $spec, array_flip( array( 'type', 'options', 'min', 'max', 'step', 'maxlength' ) ) );
			}
			return array(
				'id'       => $id,
				'type'     => 'rows',
				'default'  => array(),
				'columns'  => $columns,
				'max_rows' => $max[ self::MAPS[ $id ] ],
				'sanitize' => static fn( $rows ): array => self::map_canonical( $id, $rows ),
			);
		}

		switch ( $type ) {
			case 'toggle':
				return array(
					'id'         => $id,
					'type'       => 'toggle',
					'default'    => $default,
					// A module switch adds or removes menus and screens: the page reloads to show them.
					'after_save' => str_ends_with( $id, '_enabled' ) ? 'reload' : '',
				);
			case 'text':
				return array(
					'id'      => $id,
					'type'    => 'text',
					'default' => $default,
				);
			case 'textarea':
				if ( ! empty( $field['plain'] ) ) {
					return array(
						'id'            => $id,
						'type'          => 'textarea',
						'default'       => $default,
						'empty_default' => '' !== (string) $default,
					);
				}
				// Message templates keep basic markup; an empty box brings the default copy back.
				return array(
					'id'       => $id,
					'type'     => 'custom',
					'default'  => $default,
					'sanitize' => static fn( $value ) => self::clean_template( $value, (string) $default ),
					'validate' => static fn( $value ) => is_string( $value ) ? ( mb_strlen( $value ) <= 20000 ? true : 'too_long' ) : 'bad_format',
				);
			case 'number':
				return array(
					'id'      => $id,
					'type'    => 'number',
					'default' => $default,
					'min'     => $field['min'] ?? '0',
					'step'    => $field['step'] ?? '1',
				);
			case 'select':
				return array(
					'id'      => $id,
					'type'    => 'select',
					'default' => $default,
					'options' => (array) ( $field['choices'] ?? array() ),
				);
			case 'color':
				return array(
					'id'            => $id,
					'type'          => 'color',
					'default'       => $default,
					'empty_default' => true,
				);
			case 'secret':
				return array(
					'id'   => $id,
					'type' => 'secret',
				);
			case 'term_select':
				$taxonomy = (string) ( $field['taxonomy'] ?? 'product_cat' );
				return array(
					'id'         => $id,
					'type'       => 'multiselect',
					'default'    => array(),
					'options_cb' => static fn(): array => self::term_choices( $taxonomy ),
					// Every term of the picker's own taxonomy, fetched the first time the picker opens.
					'lazy_cb'    => static fn(): array => array( 'terms' => self::term_list( $taxonomy ) ),
				);
			case 'mcp_tools':
				return array(
					'id'         => $id,
					'type'       => 'multiselect',
					'default'    => array(),
					'options_cb' => array( self::class, 'mcp_tool_options' ),
					'autoload'   => false,
					// Which change tools AI may use over MCP is the site owner's call.
					'cap'        => self::MCP_TOOLS_CAP,
				);
		}
		return null;
	}

	/**
	 * A message template as the form has always stored it: basic markup kept, an empty box (only
	 * whitespace) gives the default copy back. Null for anything that is not text.
	 *
	 * @param mixed $value Submitted value.
	 */
	private static function clean_template( $value, string $default ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$clean = wp_kses_post( (string) $value );
		return ( '' === trim( $clean ) && '' !== $default ) ? $default : $clean;
	}

	/**
	 * Current value of a field as moksa-kit compares and validates it. Table settings come back as
	 * rows, a term picker as a list of term ids; everything else is the option as stored.
	 *
	 * @param array<string,mixed> $field Normalized kit field.
	 * @return mixed
	 */
	public static function store_get( array $field ) {
		$id = (string) $field['id'];
		if ( isset( self::MAPS[ $id ] ) ) {
			return self::map_rows( $id, get_option( $id, '' ) );
		}
		if ( 'term_select' === ( self::field_for( $id )['type'] ?? '' ) ) {
			$raw = get_option( $id, '' );
			// Split on commas and white space, the way checkout reads the list.
			$parts = is_array( $raw ) ? array_map( 'strval', array_filter( $raw, 'is_scalar' ) ) : (array) preg_split( '/[\s,]+/', (string) $raw );
			return array_values( array_filter( array_map( 'trim', $parts ), 'strlen' ) );
		}
		return get_option( $id, $field['default'] ?? '' );
	}

	/**
	 * Write a value moksa-kit has validated, in the shape the option has always had.
	 *
	 * @param array<string,mixed> $field Normalized kit field.
	 * @param mixed               $value Clean value (a secret arrives as the plain string).
	 */
	public static function store_set( array $field, $value ): void {
		$id = (string) $field['id'];
		if ( isset( self::MAPS[ $id ] ) ) {
			update_option( $id, self::map_encode( $id, is_array( $value ) ? $value : array() ) );
			return;
		}
		switch ( (string) ( self::field_for( $id )['type'] ?? '' ) ) {
			case 'secret':
				update_option( $id, (string) $value, false );
				return;
			case 'term_select':
				// The comma-separated id list the plain textbox used, so readers are unchanged.
				$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
				update_option( $id, implode( ',', $ids ) );
				return;
			case 'mcp_tools':
				// Only names this build can offer, in the order it offers them.
				update_option( $id, array_values( array_intersect( array_keys( \Moksafopoi\Mcp\Provider::destructive_choices() ), array_map( 'strval', (array) $value ) ) ), false );
				delete_option( 'moksafopoi_mcp_expose_destructive' );
				return;
			case 'number':
				// Stored as text: a whole number without decimals, otherwise as typed.
				$num = (float) $value;
				update_option( $id, ( floor( $num ) === $num ) ? (string) (int) $num : (string) $num );
				return;
		}
		update_option( $id, $value );
	}

	/**
	 * HTML of one tools-page section loaded on request.
	 *
	 * @return array{html:string}
	 */
	private static function lazy_html( string $field_id ): array {
		$method = self::LAZY_PARTS[ $field_id ] ?? '';
		if ( '' === $method ) {
			return array( 'html' => '' );
		}
		ob_start();
		call_user_func( array( self::class, $method ) );
		return array( 'html' => (string) ob_get_clean() );
	}

	/**
	 * Every term of a taxonomy as id => name (the picker's accepted values).
	 *
	 * @return array<string,string>
	 */
	private static function term_choices( string $taxonomy ): array {
		$out = array();
		foreach ( self::terms( $taxonomy ) as $term ) {
			$out[ (string) $term->term_id ] = $term->name;
		}
		return $out;
	}

	/**
	 * Every term of a taxonomy as a list of {id, text} for the picker.
	 *
	 * @return array<int,array{id:string,text:string}>
	 */
	private static function term_list( string $taxonomy ): array {
		$out = array();
		foreach ( self::terms( $taxonomy ) as $term ) {
			$out[] = array(
				'id'   => (string) $term->term_id,
				'text' => $term->name,
			);
		}
		return $out;
	}

	/**
	 * Destructive MCP tools this build can offer (name => label).
	 *
	 * @return array<string,string>
	 */
	public static function mcp_tool_options(): array {
		$out = array();
		foreach ( \Moksafopoi\Mcp\Provider::destructive_choices() as $name => $choice ) {
			$out[ (string) $name ] = (string) ( $choice['label'] ?? $name );
		}
		return $out;
	}

	/** Sub-page key of the admin screen being shown, '' when it is not one of ours. */
	public static function current_page(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return '';
		}
		$id    = (string) $screen->id;
		$pages = self::pages();
		// Longest slug first: the main slug is a prefix of the others.
		uasort( $pages, static fn( array $a, array $b ): int => strlen( (string) $b['slug'] ) <=> strlen( (string) $a['slug'] ) );
		foreach ( $pages as $key => $spec ) {
			if ( str_ends_with( $id, (string) $spec['slug'] ) ) {
				return (string) $key;
			}
		}
		return '';
	}

	/**
	 * Sentences the settings screen script shows.
	 *
	 * @return array<string,mixed>
	 */
	private static function kit_messages(): array {
		return array(
			'saved'           => __( 'Settings saved.', 'moksa-points-for-woocommerce' ),
			'saved_reload'    => __( 'Settings saved. Reload the page to see every change.', 'moksa-points-for-woocommerce' ),
			'reload'          => __( 'Reload', 'moksa-points-for-woocommerce' ),
			'unsaved_one'     => __( '1 unsaved change', 'moksa-points-for-woocommerce' ),
			/* translators: %d: number of changed settings that are not saved yet (2 or more). */
			'unsaved_many'    => __( '%d unsaved changes', 'moksa-points-for-woocommerce' ),
			'invalid'         => __( 'Some values were not accepted. Check the highlighted settings; nothing was saved.', 'moksa-points-for-woocommerce' ),
			'conflict_title'  => __( 'These settings were changed by someone else', 'moksa-points-for-woocommerce' ),
			'conflict_desc'   => __( 'They were saved after you opened this page. Nothing has been saved yet.', 'moksa-points-for-woocommerce' ),
			'theirs'          => __( 'now saved as:', 'moksa-points-for-woocommerce' ),
			'on'              => __( 'On', 'moksa-points-for-woocommerce' ),
			'off'             => __( 'Off', 'moksa-points-for-woocommerce' ),
			'empty'           => __( '(empty)', 'moksa-points-for-woocommerce' ),
			'secret_changed'  => __( 'replaced by someone else', 'moksa-points-for-woocommerce' ),
			'use_mine'        => __( 'Keep my changes', 'moksa-points-for-woocommerce' ),
			'use_theirs'      => __( 'Use the saved values', 'moksa-points-for-woocommerce' ),
			'cancel'          => __( 'Cancel', 'moksa-points-for-woocommerce' ),
			'session_expired' => __( 'Your login has expired. Log in again, then save; your changes are still on this page.', 'moksa-points-for-woocommerce' ),
			'network_error'   => __( 'Could not save. Check your connection and try again.', 'moksa-points-for-woocommerce' ),
			'retry'           => __( 'Try again', 'moksa-points-for-woocommerce' ),
			/* translators: %s: time of day the settings were saved, e.g. 12:03. */
			'saved_at'        => __( 'Saved · %s', 'moksa-points-for-woocommerce' ),
			'loading'         => __( 'Loading…', 'moksa-points-for-woocommerce' ),
			'load_failed'     => __( 'Could not load this section.', 'moksa-points-for-woocommerce' ),
			'errors'          => array(
				'required'       => __( 'This setting cannot be empty.', 'moksa-points-for-woocommerce' ),
				'invalid_choice' => __( 'Choose one of the listed options.', 'moksa-points-for-woocommerce' ),
				'out_of_range'   => __( 'The value is out of the allowed range.', 'moksa-points-for-woocommerce' ),
				'too_long'       => __( 'The value is too long.', 'moksa-points-for-woocommerce' ),
				'bad_format'     => __( 'The value is not in a valid format.', 'moksa-points-for-woocommerce' ),
			),
		);
	}

	/**
	 * Terms of a taxonomy, queried once per request.
	 *
	 * @param string           $taxonomy
	 * @param array<int,mixed> $only     Term ids or slugs to limit to; empty = every term.
	 * @return array<int,\WP_Term>
	 */
	private static function terms( string $taxonomy, array $only = array() ): array {
		static $cache = array();
		$key = $taxonomy . '|' . implode( ',', $only );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		$queries = array();
		if ( array() === $only ) {
			$queries[] = array();
		} else {
			$ids   = array_values( array_filter( array_map( 'absint', array_filter( $only, 'is_numeric' ) ) ) );
			$slugs = array_values( array_filter( array_map( 'strval', $only ), static fn( string $v ): bool => '' !== $v && ! is_numeric( $v ) ) );
			if ( array() !== $ids ) {
				$queries[] = array( 'include' => $ids );
			}
			if ( array() !== $slugs ) {
				$queries[] = array( 'slug' => $slugs );
			}
		}
		$out = array();
		foreach ( $queries as $extra ) {
			$found = get_terms(
				array_merge(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
					),
					$extra
				)
			);
			foreach ( is_wp_error( $found ) ? array() : (array) $found as $term ) {
				if ( $term instanceof \WP_Term ) {
					$out[ $term->term_id ] = $term;
				}
			}
		}
		$cache[ $key ] = array_values( $out );
		return $cache[ $key ];
	}

	public static function enqueue_admin( string $hook = '' ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, self::SLUG ) ) {
			return;
		}

		wp_add_inline_style( 'common', SettingsUi::css() );
		wp_add_inline_style(
			'common',
			'.moksafopoi-rows .mowp-repeater{margin-top:8px}'
			. '.moksafopoi-rows .mowp-repeater__row{align-items:flex-end;gap:10px 14px;padding:8px 0;border-bottom:1px solid var(--moksa-surface-alt,#f1f5f9)}'
			. '.moksafopoi-cell{display:inline-flex;flex-direction:column;gap:2px}'
			. '.moksafopoi-cell__k{font-size:12px;color:#50575e}'
			. '.moksafopoi-cell select{max-width:240px}'
			. '.moksafopoi-lazy-wrap{padding:4px 22px 14px}'
			. '.mowp-shell .mowp-row .mowp-inline input[type=number]{width:90px}'
			. '.mowp-shell .mowp-row textarea{width:100%;max-width:640px;min-height:72px}'
			. '.mowp-shell .mowp-row input[type=text],.mowp-shell .mowp-row input[type=password]{width:100%;max-width:420px}'
			. '.mowp-shell .mowp-row select{max-width:100%}'
			. '.mowp-shell .moksafopoi-tabrow .moksafopoi-tablink{display:inline-block;margin:0;padding:7px 15px;border:1px solid var(--moksa-border,#e2e8f0);border-radius:999px;background:#fff;color:#475569;font-size:13px;font-weight:500;line-height:1.4;text-decoration:none}'
			. '.mowp-shell .moksafopoi-tabrow .moksafopoi-tablink:hover{background:#f8fafc;color:#1d2327}'
			. '.mowp-shell .moksafopoi-tabrow .moksafopoi-tablink.is-current{background:var(--moksa-admin,#2271b1);border-color:var(--moksa-admin,#2271b1);color:#fff}'
			. '.no-js .mowp-shell .moksafopoi-tabrow{display:flex}'
		);
		wp_register_script( 'moksafopoi-settings-ui', false, array( 'wp-api-fetch' ), MOKSAFOPOI_VERSION, true );
		wp_enqueue_script( 'moksafopoi-settings-ui' );
		// Fold the cards the screen marked before the shared script reads (and remembers) their state.
		wp_add_inline_script( 'moksafopoi-settings-ui', 'document.querySelectorAll(".mowp-section-card[data-moksafopoi-fold]").forEach(function(c){c.classList.add("is-collapsed");});', 'before' );
		wp_add_inline_script( 'moksafopoi-settings-ui', SettingsUi::js() );
		// A tab named in the address (from a tab of another settings page) opens on arrival.
		wp_add_inline_script( 'moksafopoi-settings-ui', 'document.addEventListener("DOMContentLoaded",function(){setTimeout(function(){var h=(location.hash||"").slice(1);if(!/^[a-z]+$/.test(h)){return;}var t=document.querySelector(".mowp-tabs [data-tab=\\""+h+"\\"]");if(t){t.click();}},0);});' );

		// WooCommerce enhanced (select2) — powers the 限定可折抵分類 picker. WC auto-inits any
		// .wc-enhanced-select in the DOM on ready, so no custom init is needed.
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );

		// The term picker prints only the chosen terms; the first time it opens, the full list comes
		// from the screen's REST route (moksa-kit lazy_cb). select2 reports changes through jQuery
		// only, so they are passed on as a native change for the unsaved-change counter.
		wp_add_inline_script(
			'moksafopoi-settings-ui',
			'(function(){function r(f){if(document.readyState!=="loading"){f();}else{document.addEventListener("DOMContentLoaded",f);}}r(function(){'
			. 'if(!window.jQuery){return;}var $=window.jQuery;'
			. '$(document).on("change",".moksafopoi-term-select",function(e){if(e.originalEvent){return;}this.dispatchEvent(new Event("change",{bubbles:true}));});'
			. '$(document).on("select2:opening",".moksafopoi-term-select",function(e){var sel=this;if(sel.getAttribute("data-loaded")==="1"){return;}e.preventDefault();if(sel.getAttribute("data-loaded")==="0"){return;}'
			. 'var cfg=(window.moksaKitScreens||{})[' . wp_json_encode( self::KIT_ID ) . '];if(!cfg||!window.wp||!wp.apiFetch){return;}sel.setAttribute("data-loaded","0");'
			. 'wp.apiFetch({path:cfg.path+"/lazy/"+encodeURIComponent(sel.getAttribute("data-lazy-field"))}).then(function(j){'
			. 'var have={};Array.prototype.forEach.call(sel.options,function(o){have[o.value]=1;});'
			. '(j&&j.terms?j.terms:[]).forEach(function(t){if(!have[t.id]){var o=document.createElement("option");o.value=t.id;o.textContent=t.text;sel.appendChild(o);}});'
			. 'sel.setAttribute("data-loaded","1");$(sel).trigger("change.select2").select2("open");})'
			. '.catch(function(){sel.removeAttribute("data-loaded");});});'
			. '});})();'
		);

		// Tier and badge pictures: the media window only lists images; the chosen id is checked again on
		// save. Delegated, so rows added to a list work too.
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
			wp_add_inline_script(
				'moksafopoi-settings-ui',
				'(function(){var frame=null,box=null;function changed(el){el.dispatchEvent(new Event("change",{bubbles:true}));}'
				. 'document.addEventListener("click",function(e){var t=e.target;if(!t.closest){return;}'
				. 'var ch=t.closest(".moksafopoi-image-picker__choose"),rm=t.closest(".moksafopoi-image-picker__remove");if(!ch&&!rm){return;}e.preventDefault();'
				. 'var b=(ch||rm).closest(".moksafopoi-image-picker"),id=b.querySelector(".moksafopoi-image-picker__id"),pv=b.querySelector(".moksafopoi-image-picker__preview");'
				. 'if(rm){id.value="";pv.textContent="";changed(id);return;}'
				. 'if(!window.wp||!wp.media){return;}box=b;if(!frame){frame=wp.media({title:' . wp_json_encode( __( 'Choose image', 'moksa-points-for-woocommerce' ) ) . ',library:{type:["image/jpeg","image/png","image/gif","image/webp"]},multiple:false});'
				. 'frame.on("select",function(){var a=frame.state().get("selection").first().toJSON();var i=box.querySelector(".moksafopoi-image-picker__id"),p=box.querySelector(".moksafopoi-image-picker__preview");i.value=String(a.id||"");p.textContent="";var src=(a.sizes&&a.sizes.thumbnail)?a.sizes.thumbnail.url:a.url;if(src){var img=document.createElement("img");img.src=src;img.alt="";img.className="moksafopoi-image-picker__img";p.appendChild(img);}changed(i);});}'
				. 'frame.open();});})();'
			);
			wp_add_inline_style( 'common', '.moksafopoi-image-picker{display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap}.moksafopoi-image-picker__img{width:32px;height:32px;object-fit:contain;border-radius:4px;vertical-align:middle}' );
		}

		// Colour pickers: keep the native well and its paired hex text box in sync. Delegated, so rows
		// added to a list work too; a blank hex (transparent) leaves the box empty.
		wp_add_inline_script(
			'moksafopoi-settings-ui',
			'(function(){document.addEventListener("input",function(e){var t=e.target;if(!t.classList){return;}'
			. 'if(t.classList.contains("moksafopoi-color-picker")){var hex=document.getElementById(t.getAttribute("data-target"));if(hex){hex.value=t.value;hex.dispatchEvent(new Event("change",{bubbles:true}));}return;}'
			. 'if(/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(t.value||"")){var pk=document.querySelector(".moksafopoi-color-picker[data-target=\""+(window.CSS&&CSS.escape?CSS.escape(t.id):t.id)+"\"]");if(pk){pk.value=t.value;}}});})();'
		);
	}

	/**
	 * A field whose row belongs to a switch: shown faded (still saved) while that switch is off.
	 *
	 * @param array<string,mixed> $field
	 * @return array<string,mixed>
	 */
	private static function dep( array $field, string $controller ): array {
		$field['depends'] = $controller;
		return $field;
	}

	/**
	 * Several fields of a card read as one sentence ("[100] points = NT$1 off"). Each field stays its
	 * own setting, listed in the same card; the sentence takes their place on the screen.
	 *
	 * @param string            $title    Row name.
	 * @param string            $template Translated sentence with %1$s-style placeholders.
	 * @param array<int,string> $ids      Field ids, in placeholder order.
	 * @param string            $desc     Description under the sentence.
	 * @param string            $depends  Switch the row belongs to ('' for none).
	 * @return array<string,mixed>
	 */
	private static function inline_row( string $title, string $template, array $ids, string $desc = '', string $depends = '' ): array {
		return array(
			'type'     => 'inline',
			'title'    => $title,
			'template' => $template,
			'ids'      => $ids,
			'desc'     => $desc,
			'depends'  => $depends,
		);
	}

	/**
	 * Module enable/disable checkbox (id == moksafopoi_<key>_enabled). yes/no option.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * A per-currency earn/redeem rate table, stored as JSON in one option.
	 *
	 * @return array<string,mixed>
	 */
	private static function currency_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'currency_map',
		);
	}

	/**
	 * A per-payment-method multiplier table, stored as JSON in one option.
	 *
	 * @return array<string,mixed>
	 */
	private static function gateway_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'gateway_map',
		);
	}

	/**
	 * A quest editor (name + event + target + reward rows), stored as JSON in one option.
	 *
	 * @return array<string,mixed>
	 */
	private static function quest_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'quest_map',
		);
	}

	/**
	 * A tier-ladder editor (name + threshold rows), stored as JSON in one option.
	 *
	 * @return array<string,mixed>
	 */
	private static function badge_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'badge_map',
		);
	}

	/**
	 * A tier-ladder editor (name + threshold rows), stored as JSON in one option.
	 *
	 * @return array<string,mixed>
	 */
	private static function ladder_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'ladder_map',
		);
	}

	/**
	 * A toggle that is ON out of the box (the field's own default is 'yes'), for display polish a
	 * shop expects to be there rather than to have to find.
	 *
	 * @return array<string,mixed>
	 */
	private static function toggle_on( string $id, string $title, string $desc ): array {
		return self::toggle( $id, $title, $desc, 'yes' );
	}

	private static function toggle( string $id, string $title, string $desc, string $default = 'no' ): array {
		return array(
			'id'      => $id,
			'title'   => $title,
			'desc'    => $desc,
			'type'    => 'toggle',
			// A toggle that is ON until the operator says otherwise passes 'yes' here, so the card
			// reflects what the code actually does on a fresh install instead of showing "off".
			'default' => 'yes' === $default ? 'yes' : 'no',
		);
	}

	/**
	 * A plain text option field (sanitised with sanitize_text_field on save).
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * A secret (token / signing key): rendered as an empty password box that only says whether a value is
	 * set; an empty submit keeps the stored value, a "clear" checkbox removes it. The value never goes
	 * into the page HTML. The id must be listed in Support\SecretMap.
	 *
	 * @return array<string,mixed>
	 */
	private static function secret( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'secret',
		);
	}

	private static function text( string $id, string $title, string $desc, string $default = '', string $placeholder = '' ): array {
		return array(
			'id'          => $id,
			'title'       => $title,
			'desc'        => $desc,
			'type'        => 'text',
			'default'     => $default,
			'placeholder' => $placeholder,
		);
	}

	/**
	 * A multi-line message-template field (顯示客製化 copy). Saved with wp_kses_post so basic inline
	 * markup survives while anything unsafe is stripped; rendered with esc_textarea.
	 *
	 * @return array<string,mixed>
	 */
	/** A textarea for a plain-text list (rules, keys): saved without HTML or entity encoding. */
	private static function plain_textarea( string $id, string $title, string $desc, string $default = '', string $placeholder = '' ): array {
		return array( 'plain' => true ) + self::textarea( $id, $title, $desc, $default, $placeholder );
	}

	private static function textarea( string $id, string $title, string $desc, string $default = '', string $placeholder = '' ): array {
		return array(
			'id'          => $id,
			'title'       => $title,
			'desc'        => $desc,
			'type'        => 'textarea',
			'default'     => $default,
			'placeholder' => $placeholder,
		);
	}

	/**
	 * A numeric option field.
	 *
	 * @return array<string,mixed>
	 */
	private static function number( string $id, string $title, string $desc, float|int $default, string $min = '0', string $step = '1' ): array {
		return array(
			'id'      => $id,
			'title'   => $title,
			'desc'    => $desc,
			'type'    => 'number',
			'default' => $default,
			'min'     => $min,
			'step'    => $step,
		);
	}

	/**
	 * A role => multiplier map field (one numeric input per WP role). Stored as a JSON option.
	 *
	 * @return array<string,mixed>
	 */
	private static function role_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'role_map',
		);
	}

	/**
	 * A spend-tier map field (a fixed set of {min,mult} rows). Stored as a JSON option.
	 *
	 * @return array<string,mixed>
	 */
	private static function tier_map( string $id, string $title, string $desc ): array {
		return array(
			'id'    => $id,
			'title' => $title,
			'desc'  => $desc,
			'type'  => 'tier_map',
			'rows'  => 3, // number of fixed tier rows rendered.
		);
	}

	/**
	 * A select option field.
	 *
	 * @param array<string,string> $choices
	 * @return array<string,mixed>
	 */
	private static function select( string $id, string $title, string $desc, string $default, array $choices ): array {
		return array(
			'id'      => $id,
			'title'   => $title,
			'desc'    => $desc,
			'type'    => 'select',
			'default' => $default,
			'choices' => $choices,
		);
	}

	/**
	 * A colour-picker option field (顯示客製化 文字色 / 底色). Rendered as a native <input type="color">
	 * paired with a hex text box; saved with sanitize_hex_color (illegal → default). An empty $default
	 * means the colour is optional (e.g. a transparent background that may stay blank).
	 *
	 * @return array<string,mixed>
	 */
	private static function color( string $id, string $title, string $desc, string $default = '', string $placeholder = '' ): array {
		return array(
			'id'          => $id,
			'title'       => $title,
			'desc'        => $desc,
			'type'        => 'color',
			'default'     => $default,
			'placeholder' => $placeholder,
		);
	}

	/**
	 * A taxonomy-term multi-picker (prettified multi-select of every term in $taxonomy). Stored as a
	 * comma-separated list of term IDs — the same shape the plain-ID textbox used, so downstream
	 * readers are unchanged.
	 *
	 * @return array<string,mixed>
	 */
	private static function term_select( string $id, string $title, string $desc, string $taxonomy = 'product_cat', string $default = '' ): array {
		return array(
			'id'       => $id,
			'title'    => $title,
			'desc'     => $desc,
			'type'     => 'term_select',
			'taxonomy' => $taxonomy,
			'default'  => $default,
		);
	}
}
