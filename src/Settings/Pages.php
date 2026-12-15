<?php

declare( strict_types=1 );

namespace Moksafopoi\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The settings pages (slug, labels, render callback, tabs). Kept apart from SettingsScreen so the
 * admin menu, built on every admin page, does not load the settings screen itself.
 */
final class Pages {

	/** Same as SettingsScreen::SLUG. */
	public const SLUG = 'moksafopoi-settings';

	/**
	 * @return array<string,array{slug:string,label:string,menu:string,desc:string,cb:callable,tabs:array<int,string>}>
	 */
	public static function all(): array {
		return array(
			'main'    => array(
				'slug'  => self::SLUG,
				'label' => __( 'Basic settings', 'moksa-points-for-woocommerce' ),
				'menu'  => __( 'Settings', 'moksa-points-for-woocommerce' ),
				'desc'  => __( 'Choose the points and member reward features you want to enable. Click each section heading to collapse it and focus on the settings you need.', 'moksa-points-for-woocommerce' ),
				'cb'    => array( SettingsScreen::class, 'render' ),
				'tabs'  => array( 'general', 'earn', 'redeem', 'gamify', 'advanced' ),
			),
			'display' => array(
				'slug'  => self::SLUG . '-display',
				'label' => __( 'Display and emails', 'moksa-points-for-woocommerce' ),
				'menu'  => __( 'Display and emails', 'moksa-points-for-woocommerce' ),
				'desc'  => __( 'Adjust how points appear on the product page, cart, and My Account, and the look and content of notification emails.', 'moksa-points-for-woocommerce' ),
				'cb'    => array( SettingsScreen::class, 'render_display' ),
				'tabs'  => array( 'display', 'email' ),
			),
			'tools'   => array(
				'slug'  => self::SLUG . '-tools',
				'label' => __( 'Tools / History', 'moksa-points-for-woocommerce' ),
				'menu'  => __( 'Tools / History', 'moksa-points-for-woocommerce' ),
				'desc'  => __( 'Export / import settings, and view the settings change log.', 'moksa-points-for-woocommerce' ),
				'cb'    => array( SettingsScreen::class, 'render_tools' ),
				'tabs'  => array( 'tools' ),
			),
		);
	}
}
