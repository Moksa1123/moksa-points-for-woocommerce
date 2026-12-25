<?php

declare( strict_types=1 );

namespace Moksafopoi;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin bootstrap (singleton). Wires always-on services (the read API + its global
 * wrappers) and the lazy module registry once WooCommerce is ready, after a hard
 * requirements check. Mirrors the moforcoupon reference architecture.
 */
final class Plugin {

	private static ?self $instance = null;

	private ModuleRegistry $modules;

	private bool $booted = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->modules = new ModuleRegistry();
	}

	public function __clone() {
		throw new \LogicException( 'Plugin is a singleton.' );
	}

	public function __wakeup(): void {
		throw new \LogicException( 'Plugin is a singleton.' );
	}

	public function modules(): ModuleRegistry {
		return $this->modules;
	}

	public static function version(): string {
		return MOKSAFOPOI_VERSION;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Always-on: record every option we write, so uninstall can delete them through the options API.
		// Hooks name their class as a string, so a class file is read only when its hook runs.
		add_action( 'added_option', array( Support\OptionRegistry::class, 'track' ) );

		if ( ! self::requirements_met() ) {
			Compatibility\Requirements::register_admin_notice();
			return;
		}

		// Always-on storage: the redemption catalog CPT (+ one-time move from the old table) and the
		// referral-code index. Registered on init like any post type / taxonomy.
		add_action( 'init', array( Support\RewardStore::class, 'register' ), 5 );
		add_action( 'init', array( Support\RefCodeIndex::class, 'register' ), 5 );
		add_action( 'moksafopoi_ref_index_batch', array( Support\RefCodeIndex::class, 'run_batch' ) );
		add_action( 'deleted_user', array( Support\RefCodeIndex::class, 'forget_user' ) );
		if ( 'yes' !== get_option( 'moksafopoi_ref_index_ready' ) ) {
			add_action( 'init', array( Support\RefCodeIndex::class, 'maybe_schedule' ), 30 );
		}

		// One-time work after install or update (tables, the API role, connector and option upgrades,
		// the store-credit move). Each step checks its own flag; once all are done for this version the
		// steps are not even loaded.
		if ( MOKSAFOPOI_VERSION !== get_option( self::MAINTAINED ) ) {
			add_action( 'init', array( Support\ApiRole::class, 'maybe_install' ), 5 );
			// After ApiRole (priority 5), which the earlier way still relies on.
			add_action( 'init', array( Support\Connectors::class, 'maybe_upgrade' ), 6 );
			add_action( 'init', array( Support\OptionRegistry::class, 'maybe_backfill' ), 20 );
			// Keep the custom-table schema current even if the ledger / reward-admin modules are off.
			add_action( 'admin_init', array( Support\Schema::class, 'maybe_upgrade' ) );
			add_action( 'admin_init', array( Support\Migration::class, 'maybe_run' ) );
			add_action( 'admin_init', array( self::class, 'mark_maintained' ), 99 );
		}

		add_action( 'woocommerce_init', array( $this, 'on_woocommerce_init' ) );
		add_filter( 'plugin_action_links_' . MOKSAFOPOI_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	/**
	 * @param array<int,string> $links
	 * @return array<int,string>
	 */
	public function plugin_action_links( array $links ): array {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( Settings\SettingsScreen::url() ),
			esc_html__( 'Settings', 'moksa-points-for-woocommerce' )
		);
		array_unshift( $links, $settings );
		return $links;
	}

	public function on_woocommerce_init(): void {
		// Always-on: the read API global wrappers, so a sibling's function_exists() probe is
		// stable regardless of which modules are toggled on.
		if ( ! function_exists( 'moksafopoi_get_points' ) ) {
			require_once MOKSAFOPOI_PLUGIN_DIR . 'src/api-wrappers.php';
		}

		// The always-on services below are wired here rather than by calling each class's register():
		// a hook that names its class as a string reads that file only when the hook runs, so a request
		// that never reaches a feature never loads it. tests/playground/99-v150.test.php checks that
		// every hook name written out here still matches the class constant it stands for.

		// Sibling store-credit intake (affiliate commission paid as store credit). Idle until the event
		// fires; the ledger's unique key keeps a replayed event from paying twice.
		add_action( 'moforaffiliate_payout_store_credit', array( Support\SiblingCredits::class, 'on_affiliate_payout' ), 10, 3 );

		// One-off tier bonuses. Nothing is paid unless a tier on the ladder has a bonus set.
		add_action( 'moksafopoi_points_earned', array( Support\TierRewards::class, 'on_earned' ), 20, 4 );
		add_action( 'moksafopoi_points_redeemed', array( Support\TierRewards::class, 'on_redeemed' ), 20, 4 );

		// Birthday index for a shop-chosen birthday meta key. Member meta changes reach the index only
		// while a key is set (checked when the change happens), so other meta writes do not load it.
		add_action( 'moksafopoi_bday_rebuild_page', array( Support\BirthdayIndex::class, 'rebuild_page' ), 10, 1 );
		add_action( 'moksafopoi_daily', array( Support\BirthdayIndex::class, 'maybe_schedule_weekly' ), 5 );
		add_action( 'update_option_moksafopoi_birthday_meta_key', array( Support\BirthdayIndex::class, 'schedule_rebuild' ) );
		add_action( 'update_option_moksafopoi_birthday_meta_format', array( Support\BirthdayIndex::class, 'schedule_rebuild' ) );
		add_action( 'added_user_meta', array( self::class, 'birthday_meta_changed' ), 10, 4 );
		add_action( 'updated_user_meta', array( self::class, 'birthday_meta_changed' ), 10, 4 );
		add_action( 'deleted_user_meta', array( self::class, 'birthday_meta_deleted' ), 10, 3 );

		// Birthday input for members (idle while switched off) and the completed-profile bonus (idle at
		// 0 points, but points it paid are still taken back on cancel / refund).
		if ( in_array( get_option( 'moksafopoi_birthday_field', 'off' ), array( 'account', 'checkout' ), true ) ) {
			Support\BirthdayField::register();
		}
		add_action( 'woocommerce_order_status_cancelled', array( Support\ProfileBonus::class, 'on_order_reversed' ), 30 );
		add_action( 'woocommerce_order_status_refunded', array( Support\ProfileBonus::class, 'on_order_reversed' ), 30 );
		if ( (int) get_option( 'moksafopoi_profile_bonus', 0 ) > 0 ) {
			Support\ProfileBonus::register();
		}

		// Personal-data export / erasure and the suggested privacy-policy text.
		add_filter( 'wp_privacy_personal_data_exporters', array( Support\Privacy::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Support\Privacy::class, 'erasers' ) );
		add_action( 'admin_init', array( Support\Privacy::class, 'policy_text' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( Support\Privacy::class, 'erase_order' ) );

		// Order settlements that could not take the member lock run again later; the notice only
		// loads while something is waiting.
		add_action( 'moksafopoi_settle_retry', array( Support\SettleRetry::class, 'run' ), 10, 1 );
		add_action( 'admin_post_moksafopoi_settle_clear', array( Support\SettleRetry::class, 'handle_clear' ) );
		if ( array() !== (array) get_option( 'moksafopoi_settle_failed', array() ) ) {
			add_action( 'admin_notices', array( Support\SettleRetry::class, 'notice' ) );
		}

		// Importing from a previous points plugin (admin tool + its background steps).
		add_action( 'moksafopoi_legacy_job_page', array( Support\Migration\LegacyJob::class, 'run_page' ) );
		if ( is_admin() ) {
			Support\Migration\ImportScreen::register();
		}
		add_action( 'woocommerce_order_refunded', array( Support\Migration\LegacyOrders::class, 'on_refunded' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( Support\Migration\LegacyOrders::class, 'on_cancelled' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( Support\Migration\LegacyOrders::class, 'on_cancelled' ), 20 );
		if ( (int) get_option( 'moksafopoi_legacy_switch_at', 0 ) > 0 ) {
			add_action( 'woocommerce_before_order_object_save', array( Support\Migration\LegacyOrders::class, 'before_save' ) );
		}

		// Display shortcodes ([moksafopoi_balance] / [moksafopoi_show_if]): read-only, and nothing runs
		// unless a page uses them.
		add_shortcode( 'moksafopoi_balance', array( Support\Shortcodes::class, 'balance' ) );
		add_shortcode( 'moksafopoi_show_if', array( Support\Shortcodes::class, 'show_if' ) );

		// The WooCommerce Subscriptions compatibility layer hooks nothing unless that extension is present.
		if ( function_exists( 'wcs_order_contains_renewal' ) ) {
			Compatibility\Subscriptions::init();
		}

		// Inert until configured: extra points for paying with a particular gateway.
		add_filter( 'moksafopoi_earn_multiplier', array( Support\GatewayPoints::class, 'apply' ), 25, 3 );

		if ( is_admin() ) {
			// The order edit screen's read-only points line (earned / spent / store credit).
			add_action( 'woocommerce_admin_order_data_after_order_details', array( Support\AdminOrderInfo::class, 'render' ) );
			// The connectors page, which offers to switch the store system API on while it is off.
			Modules\StoreApi\ConnectorsScreen::boot();
			// Screens without their own menu item still highlight the item they belong to.
			Support\AdminNav::boot();
		}

		// The settings screen: save handler, export, and (when our menu is off) a fallback menu.
		add_action( 'admin_post_moksafopoi_save_settings', array( Settings\SettingsScreen::class, 'handle' ) );
		add_action( 'admin_post_moksafopoi_export_settings', array( Settings\SettingsScreen::class, 'handle_export' ) );
		// Its moksa-kit registration (REST routes for saving and content loaded on request, and the
		// screen's assets) is only needed on REST requests and on the settings screen itself.
		add_action( 'rest_api_init', array( self::class, 'register_settings_kit' ), 0 );
		add_action( 'current_screen', array( self::class, 'settings_screen_assets' ), 0 );
		// Fall back to the WooCommerce submenu unless an independent AdminMenu module is BOTH enabled
		// AND actually built — otherwise the settings page is orphaned when the toggle is on but the
		// module class was never shipped.
		if ( ! $this->modules->is_enabled( 'adminmenu' ) || ! class_exists( Modules\AdminMenu\Module::class ) ) {
			add_action( 'admin_menu', array( Settings\SettingsScreen::class, 'register_fallback' ) );
		}

		// Always-on (front-end only): the 顯示客製化 storefront teasers (shop loop / cart / my-account).
		// Each surface gates itself on its own moksafopoi_disp_* option, so nothing renders unless the
		// operator switched that position on — no module toggle gates this display layer.
		if ( ! is_admin() ) {
			Modules\Display\Frontend::init();
		}

		// The shared daily heartbeat (expiry sweeps attach here).
		if ( ! wp_next_scheduled( 'moksafopoi_daily' ) ) {
			Support\Cron::register();
		}

		$this->modules->boot();
	}

	/** Option holding the version whose one-time install / upgrade steps have all completed. */
	public const MAINTAINED = 'moksafopoi_maintained';

	/**
	 * Record that this version's one-time steps are done, so later requests skip them. Each step is
	 * checked first: one that did not complete keeps running on later requests, as it always has.
	 */
	public static function mark_maintained(): void {
		$done = Support\Schema::is_current()
			&& Support\ApiRole::is_current()
			&& Support\Connectors::is_current()
			&& Support\OptionRegistry::is_backfilled()
			&& Support\Migration::is_done();
		if ( $done ) {
			update_option( self::MAINTAINED, MOKSAFOPOI_VERSION, true );
		}
	}

	/** PHP, WordPress and WooCommerce are new enough (the full check, also used by Requirements::met()). */
	public static function requirements_met(): bool {
		if ( version_compare( PHP_VERSION, MOKSAFOPOI_MIN_PHP, '<' ) ) {
			return false;
		}
		global $wp_version;
		if ( version_compare( (string) $wp_version, MOKSAFOPOI_MIN_WP, '<' ) ) {
			return false;
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			return false;
		}
		if ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, MOKSAFOPOI_MIN_WC, '<' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Member meta added or changed: passed to the birthday index when it is the chosen birthday key.
	 *
	 * @param int    $meta_id  Meta row id.
	 * @param int    $user_id  Member.
	 * @param string $meta_key Meta key.
	 * @param mixed  $value    New value.
	 */
	public static function birthday_meta_changed( $meta_id, $user_id, $meta_key, $value ): void {
		$key = trim( (string) get_option( 'moksafopoi_birthday_meta_key', '' ) );
		if ( '' !== $key && $key === $meta_key ) {
			Support\BirthdayIndex::on_meta_changed( $meta_id, $user_id, $meta_key, $value );
		}
	}

	/**
	 * Member meta deleted: passed to the birthday index when it is the chosen birthday key.
	 *
	 * @param array<int,int>|int $meta_ids Meta row ids.
	 * @param int                $user_id  Member.
	 * @param string             $meta_key Meta key.
	 */
	public static function birthday_meta_deleted( $meta_ids, $user_id, $meta_key ): void {
		$key = trim( (string) get_option( 'moksafopoi_birthday_meta_key', '' ) );
		if ( '' !== $key && $key === $meta_key ) {
			Support\BirthdayIndex::on_meta_deleted( $meta_ids, $user_id, $meta_key );
		}
	}

	/** Registers the settings screen with moksa-kit (once). */
	public static function register_settings_kit(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		Settings\SettingsScreen::register_kit();
	}

	/**
	 * On the settings screen only: register it with moksa-kit before scripts are queued, and queue
	 * its own styles.
	 *
	 * @param \WP_Screen|mixed $screen Current screen.
	 */
	public static function settings_screen_assets( $screen ): void {
		if ( ! $screen instanceof \WP_Screen || false === strpos( (string) $screen->id, 'moksafopoi-settings' ) ) {
			return;
		}
		self::register_settings_kit();
		add_action( 'admin_enqueue_scripts', array( Settings\SettingsScreen::class, 'enqueue_admin' ) );
	}
}
