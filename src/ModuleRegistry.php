<?php

declare( strict_types=1 );

namespace Moksafopoi;

defined( 'ABSPATH' ) || exit;

/**
 * Central module registry. Modules are lazy-loaded: a module only boots when its
 * `moksafopoi_<key>_enabled` option is 'yes', so an unchecked module registers no
 * hooks and loads no code. Mirrors moforcoupon's ModuleRegistry.
 */
final class ModuleRegistry {

	/** @var array<string,class-string<Modules\AbstractModule>> */
	private const MODULES = array(
		'ledger'       => Modules\Ledger\Module::class,
		'earncoupon'   => Modules\EarnOnCoupon\Module::class,
		'earntriggers' => Modules\EarnTriggers\Module::class,
		'referral'     => Modules\Referral\Module::class,
		'cashback'   => Modules\Cashback\Module::class,
		'giftcard'   => Modules\GiftCard\Module::class,
		'spendrules' => Modules\SpendRules\Module::class,
		'productpoints'  => Modules\ProductPoints\Module::class,
		'categorypoints' => Modules\CategoryPoints\Module::class,
		'wallet'     => Modules\Wallet\Module::class,
		'refund'     => Modules\Refund\Module::class,
		'redeem'      => Modules\Redeem\Module::class,
		'transfer'    => Modules\Transfer\Module::class,
		'buywithpoints' => Modules\BuyWithPoints\Module::class,
		'checkoutredeem' => Modules\CheckoutRedeem\Module::class,
		'rewardadmin' => Modules\RewardAdmin\Module::class,
		'pointsadmin' => Modules\PointsAdmin\Module::class,
		'campaign'    => Modules\Campaign\Module::class,
		'myaccount'   => Modules\MyAccount\Module::class,
		'engage'      => Modules\Engage\Module::class,
		'tierladder'  => Modules\TierLadder\Module::class,
		'quests'      => Modules\Quests\Module::class,
		'webhooks'    => Modules\Webhooks\Module::class,
		'linenotify'  => Modules\LineNotify\Module::class,
		'blocks'      => Modules\Blocks\Module::class,
		'restapi'     => Modules\RestApi\Module::class,
		'storeapi'    => Modules\StoreApi\Module::class,
		'leaderboard' => Modules\Leaderboard\Module::class,
		'rewardhub'   => Modules\RewardHub\Module::class,
		'badges'      => Modules\Badges\Module::class,
		'expiryreminder' => Modules\ExpiryReminder\Module::class,
		'emailnotices'   => Modules\EmailNotices\Module::class,
		'abilities'  => Modules\Abilities\Module::class,
		'mcp'        => Modules\Mcp\Module::class,
		'adminmenu'  => Modules\AdminMenu\Module::class,
	);

	/**
	 * Settings that are not module switches but are read on most requests (admin and storefront).
	 * Settings read only on our own screens are left out: preloading loads their values too.
	 */
	private const PRELOAD = array(
		'moksafopoi_db_version',
		'moksafopoi_maintained',
		'moksafopoi_birthday_field',
		'moksafopoi_profile_bonus',
		'moksafopoi_birthday_meta_key',
		'moksafopoi_option_registry_backfilled',
		'moksafopoi_ref_index_ready',
		'moksafopoi_migrated_storecredit',
		'moksafopoi_settle_failed',
		'moksafopoi_show_earn_preview',
		'moksafopoi_earn_preview_position',
		'moksafopoi_disp_single_position',
		'moksafopoi_disp_loop_enabled',
		'moksafopoi_disp_cart_enabled',
		// The cart's redeem panel data, which block themes load on most storefront pages (mini cart).
		'moksafopoi_redeem_rate',
		'moksafopoi_currency_rates',
		'moksafopoi_redeem_min_points',
		'moksafopoi_redeem_min_order',
		'moksafopoi_redeem_step',
		'moksafopoi_redeem_block_with_coupon',
		'moksafopoi_redeem_min_tier',
		'moksafopoi_redeem_only_cats',
		'moksafopoi_redeem_max_percent',
		'moksafopoi_redeem_max_fixed',
	);

	/** @var array<string,class-string<Modules\AbstractModule>> */
	private array $modules = self::MODULES;

	/**
	 * Every module switch plus {@see self::PRELOAD}: the names moksa-kit loads in one query.
	 *
	 * @return array<int,string>
	 */
	public static function preload_options(): array {
		$names = self::PRELOAD;
		foreach ( array_keys( self::MODULES ) as $key ) {
			$names[] = sprintf( 'moksafopoi_%s_enabled', $key );
		}
		return $names;
	}

	/** @var array<string,Modules\AbstractModule> */
	private array $booted = array();

	public function boot(): void {
		foreach ( $this->modules as $key => $class ) {
			if ( ! $this->is_enabled( $key ) || ! class_exists( $class ) ) {
				continue;
			}
			$module = new $class();
			$module->boot();
			$this->booted[ $key ] = $module;
		}

		do_action( 'moksafopoi_modules_booted', $this->booted );
	}

	public function is_enabled( string $key ): bool {
		return get_option( sprintf( 'moksafopoi_%s_enabled', $key ), 'no' ) === 'yes';
	}

	/** @return array<string,class-string<Modules\AbstractModule>> */
	public function all(): array {
		return $this->modules;
	}

	public function booted( string $key ): ?Modules\AbstractModule {
		return $this->booted[ $key ] ?? null;
	}

	/**
	 * Keys of the modules that are running, in boot order.
	 *
	 * @return array<int,string>
	 */
	public function booted_keys(): array {
		return array_keys( $this->booted );
	}
}
