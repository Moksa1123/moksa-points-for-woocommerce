<?php
/**
 * Moksa Kit — design tokens.
 *
 * One set of `--moksa-*` CSS custom properties shared by every Moksa admin screen. Rules elsewhere
 * read them with a literal fallback (`var(--moksa-text,#0f172a)`), so a screen that never prints the
 * tokens still looks the same. A plugin may override the accent inside its own screen wrapper; it
 * never redefines `:root`.
 *
 * @package Moksa\Kit
 */

namespace Moksa\Kit;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	/**
	 * Token name (without the `--moksa-` prefix) => value.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		return array(
			'accent'        => '#f97316',
			'accent-strong' => '#c2410c',
			'accent-soft'   => '#fff7ed',
			'admin'         => 'var(--wp-admin-theme-color,#2271b1)',
			'text'          => '#0f172a',
			'text-muted'    => '#64748b',
			'text-faint'    => '#94a3b8',
			'surface'       => '#ffffff',
			'surface-alt'   => '#f1f5f9',
			'border'        => '#e2e8f0',
			'success'       => '#1a7f37',
			'success-soft'  => '#ecfdf3',
			'warning'       => '#8a6d1f',
			'warning-soft'  => '#fef9e7',
			'danger'        => '#b32d2e',
			'danger-soft'   => '#fcf0f1',
			'info'          => '#2271b1',
			'info-soft'     => '#f0f6fc',
			'space-1'       => '4px',
			'space-2'       => '8px',
			'space-3'       => '12px',
			'space-4'       => '16px',
			'space-5'       => '24px',
			'space-6'       => '32px',
			'radius-s'      => '4px',
			'radius-m'      => '8px',
			'radius-l'      => '12px',
			'shadow-1'      => '0 1px 2px rgba(15,23,42,.06)',
			'shadow-2'      => '0 8px 24px rgba(15,23,42,.12)',
			'font-size-s'   => '12px',
			'font-size-m'   => '13px',
			'font-size-l'   => '15px',
			'line'          => '1.5',
			'duration'      => '150ms',
		);
	}

	/** The `:root` block plus the reduced-motion override. */
	public static function css(): string {
		$decl = '';
		foreach ( self::all() as $name => $value ) {
			$decl .= '--moksa-' . $name . ':' . $value . ';';
		}
		return ':root{' . $decl . '}@media (prefers-reduced-motion:reduce){:root{--moksa-duration:0ms}}';
	}
}
