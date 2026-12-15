<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the admin menu short. Some screens are reached from a sibling screen instead of having their
 * own visible menu item: they stay registered under the points menu (so their URL, slug, screen and
 * capability are unchanged, and menu editors still find them), their menu item is hidden, the menu
 * highlights the sibling they belong to, and both screens show the same row of links so moving between
 * them takes one click.
 */
final class AdminNav {

	/**
	 * Screens without a visible menu item => the menu item they belong to.
	 *
	 * @var array<string,string>
	 */
	public const HIDDEN = array(
		'moksafopoi-settings-display' => 'moksafopoi-settings',
		'moksafopoi-settings-tools'   => 'moksafopoi-settings',
		'moksafopoi-settings-connectors' => 'moksafopoi-settings',
		'moksafopoi-bulk'             => 'moksafopoi-ledger',
	);

	public static function boot(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'submenu_file', array( self::class, 'submenu_file' ), 999, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'hide_items' ) );
	}

	/**
	 * Register a screen whose menu item is hidden.
	 *
	 * @param string   $title Page and menu title.
	 * @param string   $cap   Capability.
	 * @param string   $slug  Page slug.
	 * @param callable $cb    Render callback.
	 * @return string The screen's hook suffix ('' when the user may not see it).
	 */
	public static function hidden_page( string $title, string $cap, string $slug, array|string|\Closure $cb ): string {
		$hook = add_submenu_page( self::parent(), $title, $title, $cap, $slug, $cb, 99 );
		return is_string( $hook ) ? $hook : '';
	}

	/** Hide the menu items of the screens reached from a sibling, on every admin screen. */
	public static function hide_items(): void {
		$rules = array();
		foreach ( array_keys( self::HIDDEN ) as $slug ) {
			$rules[] = '#adminmenu .wp-submenu li:has(> a[href$="page=' . $slug . '"])';
		}
		wp_add_inline_style( 'common', implode( ',', $rules ) . '{display:none}' );
	}

	/** Slug of the screen being shown, '' outside the admin pages. */
	private static function current(): string {
		global $plugin_page;
		return is_string( $plugin_page ) ? $plugin_page : '';
	}

	/** Parent menu the points screens live under. */
	public static function parent(): string {
		$parent = apply_filters( 'moksafopoi_rewardadmin_parent', 'woocommerce' );
		return is_string( $parent ) && '' !== $parent ? $parent : 'woocommerce';
	}

	/**
	 * Highlight the visible menu item a screen without one belongs to.
	 *
	 * @param string|null $file   Submenu file.
	 * @param string      $parent Parent file.
	 */
	public static function submenu_file( $file, $parent = '' ) {
		unset( $parent );
		return self::HIDDEN[ self::current() ] ?? $file;
	}

	/**
	 * Row of links between screens that share one menu item.
	 *
	 * @param array<string,string> $links  Page slug => label.
	 * @param string               $active Slug of the screen being shown.
	 */
	public static function render( array $links, string $active ): void {
		echo '<nav class="nav-tab-wrapper moksafopoi-pagenav" aria-label="' . esc_attr__( 'Pages in this section', 'moksa-points-for-woocommerce' ) . '">';
		foreach ( $links as $slug => $label ) {
			$current = $slug === $active;
			echo '<a class="nav-tab' . ( $current ? ' nav-tab-active' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}
}
