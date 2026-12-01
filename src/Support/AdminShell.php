<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The shared Moksa admin look (mowp-shell, intro, panels) for the plugin's own list and form screens.
 *
 * Each screen calls {@see self::enqueue_on()} from admin_enqueue_scripts with its page slug, so the
 * styles are printed only on that screen. The extra rules below fit WordPress's own form-table and
 * list tables into a panel; every selector stays inside .mowp-shell so nothing else in wp-admin changes.
 */
final class AdminShell {

	/** Add the shared styles (plus optional page rules) when the current screen is the given page. */
	public static function enqueue_on( string $page, string $extra = '' ): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, $page ) ) {
			return false;
		}
		wp_add_inline_style( 'common', \Moksa\Kit\SettingsUi::css() . self::css() . $extra );
		return true;
	}

	/** Rules that place core tables and forms inside a panel. */
	private static function css(): string {
		return '.mowp-shell>.mowp-panel{margin:0 0 16px}'
			. '.mowp-shell .mowp-intro .button{margin-top:12px}'
			. '.mowp-shell .mowp-panel__body .form-table{margin:0}'
			. '.mowp-shell .mowp-panel__body .form-table th{width:220px;padding-left:0}'
			. '.mowp-shell .mowp-panel__body .submit{margin:8px 0 0;padding:0}'
			. '.mowp-shell .mowp-panel__body>p.description:first-child{margin-top:0}'
			. '.mowp-shell .moksafopoi-flush{padding:0}'
			. '.mowp-shell .moksafopoi-flush>.widefat{border:0;box-shadow:none}'
			. '.mowp-shell .moksafopoi-flush>.widefat td,.mowp-shell .moksafopoi-flush>.widefat th{padding-left:18px}'
			. '.mowp-shell .moksafopoi-panel-foot{margin:0;padding:10px 18px;border-top:1px solid #e5e7eb;color:var(--moksa-text-muted,#64748b);font-size:12.5px}'
			. '.mowp-shell .moksafopoi-filters{display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end;margin:0}'
			. '.mowp-shell .moksafopoi-filters label{display:flex;flex-direction:column;gap:4px;font-size:12px;color:var(--moksa-text-muted,#64748b)}'
			. '.mowp-shell .moksafopoi-filters .button-link{align-self:center}'
			. '.mowp-shell .moksafopoi-pager{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:12px 0 0}';
	}

	private function __construct() {}
}
