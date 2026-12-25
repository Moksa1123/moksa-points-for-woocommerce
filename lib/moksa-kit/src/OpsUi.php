<?php
/**
 * Moksa Kit — zero-build SaaS operations admin UI components (`OpsUi`).
 *
 * Provides reusable, themeable, mobile-first admin markup builders for operational screens
 * (lists, KPI dashboards, multi-tab detail workspaces, media sorters, danger zones) without any
 * build step or translatable strings. Every human-readable label is supplied by the caller.
 *
 * Escaping: plain strings (titles, labels, notices, cell text, URLs, attributes) are escaped here.
 * Arguments whose name ends in `html` (`badge_html`, `extra_html`, `right_html`, `header_html`,
 * `footer_html`, `nonce_field_html`, `empty_action_html`, `$body_html`, `$action_html`, a cell's
 * `html` key) are printed as given: the caller builds them with esc_*() / wp_nonce_field() and must
 * never put request or stored user input into them unescaped. They are not run through wp_kses here
 * because they legitimately carry form controls that wp_kses_post() would strip.
 *
 * @package Moksa\Kit
 */

declare( strict_types=1 );

namespace Moksa\Kit;

defined( 'ABSPATH' ) || exit;

final class OpsUi {

	public const HANDLE = 'moksa-kit-ops-ui';

	private const BADGE_VARIANTS = array(
		'success',
		'warning',
		'danger',
		'info',
		'neutral',
		'brand',
	);

	private const NOTICE_TYPES = array(
		'success',
		'warning',
		'error',
		'info',
	);

	private const BUTTON_VARIANTS = array(
		'primary',
		'secondary',
		'danger',
		'ghost',
	);

	private const CARD_TONES = array(
		'default',
		'accent',
		'warning',
		'danger',
	);

	private const CELL_ROLES = array(
		'primary',
		'status',
		'actions',
		'numeric',
	);

	private const TREND_DIRECTIONS = array(
		'up',
		'down',
		'flat',
	);

	/** @var bool */
	private static bool $enqueued = false;

	/** @var bool */
	private static bool $script_enqueued = false;

	/** @var bool */
	private static bool $commands_trimmed = false;

	/**
	 * Enqueue OpsUi stylesheet (and register script for on-demand loading) on the current admin screen.
	 *
	 * @param array<string,mixed> $options Optional keys: `media` (bool), `script` (bool), `brand` (hex string), `trim_commands` (bool, default true).
	 */
	public static function enqueue( array $options = array() ): void {
		$need_media    = ! empty( $options['media'] );
		$need_script   = $need_media || ! empty( $options['script'] );
		$trim_commands = ! array_key_exists( 'trim_commands', $options ) || ! empty( $options['trim_commands'] );
		if ( $need_media && function_exists( 'wp_enqueue_media' ) ) {
			wp_enqueue_media();
		}
		if ( $trim_commands ) {
			self::trim_command_palette();
		}

		if ( ! self::$enqueued ) {
			self::$enqueued = true;

			$root    = dirname( __DIR__ );
			$version = self::kit_version( $root );

			wp_enqueue_style(
				self::HANDLE,
				plugins_url( 'assets/ops-ui.css', $root . '/moksa-kit.php' ),
				array(),
				$version
			);
			wp_add_inline_style( self::HANDLE, Tokens::css() );

			$brand = isset( $options['brand'] ) ? self::sanitize_hex( (string) $options['brand'] ) : '';
			if ( '' !== $brand ) {
				wp_add_inline_style(
					self::HANDLE,
					'.mk-ops{--mk-brand:' . $brand . ';}'
				);
			}

			if ( function_exists( 'wp_register_script' ) ) {
				wp_register_script(
					self::HANDLE,
					plugins_url( 'assets/ops-ui.js', $root . '/moksa-kit.php' ),
					array(),
					$version,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
		}

		if ( $need_script ) {
			self::enqueue_script();
		}
	}

	/** Enqueue the deferred OpsUi progressive-enhancement script once when an interactive component is rendered. */
	private static function enqueue_script(): void {
		if ( self::$script_enqueued ) {
			return;
		}
		self::$script_enqueued = true;
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( self::HANDLE );
		}
	}

	/**
	 * Unload the Command Palette assets (`wp-commands` / `wp-core-commands`) on the page that called
	 * enqueue() only. That drops several MB of block-editor dependencies from this one page; every
	 * other admin page, the editors and the media modal keep the palette.
	 */
	public static function trim_command_palette(): void {
		if ( self::$commands_trimmed ) {
			return;
		}
		self::$commands_trimmed = true;

		if ( function_exists( 'remove_action' ) ) {
			remove_action( 'admin_enqueue_scripts', 'wp_enqueue_command_palette_assets', 10 );
		}
		self::dequeue_command_palette_assets();
		if ( function_exists( 'add_action' ) ) {
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'dequeue_command_palette_assets' ), 999 );
		}
	}

	/**
	 * Dequeue Command Palette scripts and styles on the current screen. Scripts that only extend the
	 * palette (they depend on `wp-commands`, e.g. WooCommerce's own commands) are dequeued with it,
	 * otherwise their dependency would load the palette again.
	 */
	public static function dequeue_command_palette_assets(): void {
		if ( function_exists( 'wp_scripts' ) && function_exists( 'wp_dequeue_script' ) ) {
			$scripts = wp_scripts();
			foreach ( (array) $scripts->queue as $handle ) {
				$item = $scripts->registered[ $handle ] ?? null;
				if ( $item && array_intersect( (array) $item->deps, array( 'wp-commands', 'wp-core-commands' ) ) ) {
					wp_dequeue_script( $handle );
				}
			}
		}
		if ( function_exists( 'wp_dequeue_script' ) ) {
			wp_dequeue_script( 'wp-core-commands' );
			wp_dequeue_script( 'wp-commands' );
			// WooCommerce's editor data store; on a settings page only the palette used it, and it pulls
			// in core-data, block-editor and components (several MB).
			wp_dequeue_script( 'wc-entities' );
		}
		if ( function_exists( 'wp_dequeue_style' ) ) {
			wp_dequeue_style( 'wp-commands' );
		}
	}

	/** Absolute filesystem path to the OpsUi stylesheet. */
	public static function css_path(): string {
		return dirname( __DIR__ ) . '/assets/ops-ui.css';
	}

	/** Absolute filesystem path to the OpsUi script. */
	public static function js_path(): string {
		return dirname( __DIR__ ) . '/assets/ops-ui.js';
	}

	/**
	 * Open the page shell wrapper.
	 *
	 * @param array<string,mixed> $args Optional keys: `id`, `class`, `brand` (hex), `hide_notices` (bool), `prefetch` (bool, default false), `data` (array).
	 */
	public static function shell_open( array $args = array() ): string {
		$classes = array( 'wrap', 'mk-ops' );
		if ( ! empty( $args['hide_notices'] ) ) {
			$classes[] = 'mk-ops--clean-notices';
		}
		$extra_class = self::sanitize_classes( (string) ( $args['class'] ?? '' ) );
		if ( '' !== $extra_class ) {
			$classes[] = $extra_class;
		}

		$attrs = ' class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		if ( ! empty( $args['id'] ) ) {
			$attrs .= ' id="' . esc_attr( (string) $args['id'] ) . '"';
		}

		$brand = isset( $args['brand'] ) ? self::sanitize_hex( (string) $args['brand'] ) : '';
		if ( '' !== $brand ) {
			$attrs .= ' style="' . esc_attr( '--mk-brand:' . $brand . ';' ) . '"';
		}

		if ( isset( $args['data'] ) && is_array( $args['data'] ) ) {
			$attrs .= self::render_data_attrs( $args['data'] );
		}

		// Prefetching is opt-in: a link that runs an action on GET would otherwise run on hover.
		$prefetch = ! empty( $args['prefetch'] );
		$rules    = $prefetch ? self::speculation_rules() : '';

		return $rules . '<div' . $attrs . '>';
	}

	/**
	 * Speculation Rules that prefetch plain links inside `.mk-ops` only when the visitor starts to
	 * click them. Any link carrying a nonce, token or action parameter is never prefetched, because
	 * opening it may change something.
	 */
	private static function speculation_rules(): string {
		$rules = array(
			'prefetch' => array(
				array(
					'where'     => array(
						'and' => array(
							array( 'selector_matches' => '.mk-ops a[href]' ),
							array(
								'not' => array(
									'href_matches' => array(
										'*nonce=*',
										'*security=*',
										'*token=*',
										'*action=*',
									),
								),
							),
						),
					),
					'eagerness' => 'conservative',
				),
			),
		);
		$json  = (string) wp_json_encode( $rules, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );
		if ( '' === $json ) {
			return '';
		}
		return wp_get_inline_script_tag( $json, array( 'type' => 'speculationrules' ) );
	}

	/** Close the page shell wrapper. */
	public static function shell_close(): string {
		return '</div>';
	}

	/**
	 * Render the unified SaaS page header (optional back link, title, status badge, subtitle, CTA buttons, notices).
	 *
	 * @param string              $title Page heading.
	 * @param array<string,mixed> $args  Optional keys: `subtitle`, `back_url`, `back_label`, `badge_html`, `actions`, `notices`.
	 */
	public static function header( string $title, array $args = array() ): string {
		$out = '';

		if ( ! empty( $args['back_url'] ) && ! empty( $args['back_label'] ) ) {
			$out .= '<a class="mk-back" href="' . esc_url( (string) $args['back_url'] ) . '">'
				. esc_html( (string) $args['back_label'] )
				. '</a>';
		}

		$out .= '<header class="mk-header"><div class="mk-header__main"><div class="mk-header__title-row">'
			. '<h1 class="mk-header__title">' . esc_html( $title ) . '</h1>';

		if ( ! empty( $args['badge_html'] ) ) {
			$out .= '<span class="mk-header__badge">' . (string) $args['badge_html'] . '</span>';
		}

		$out .= '</div>';

		if ( ! empty( $args['subtitle'] ) ) {
			$out .= '<p class="mk-header__sub">' . esc_html( (string) $args['subtitle'] ) . '</p>';
		}

		$out .= '</div>';

		if ( ! empty( $args['actions'] ) && is_array( $args['actions'] ) ) {
			$out .= '<div class="mk-header__actions">';
			foreach ( $args['actions'] as $action ) {
				if ( ! is_array( $action ) ) {
					continue;
				}
				$out .= self::render_action_button( $action );
			}
			$out .= '</div>';
		}

		$out .= '</header><hr class="wp-header-end">';

		if ( ! empty( $args['notices'] ) && is_array( $args['notices'] ) ) {
			$out .= '<div class="mk-notices">';
			foreach ( $args['notices'] as $notice ) {
				if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
					continue;
				}
				$out .= self::notice(
					(string) $notice['message'],
					(string) ( $notice['type'] ?? 'info' ),
					! empty( $notice['dismissible'] ),
					(string) ( $notice['dismiss_label'] ?? 'x' )
				);
			}
			$out .= '</div>';
		}

		return $out;
	}

	/**
	 * Render a clean, scoped notification banner inside the OpsUi shell.
	 *
	 * @param string $message       Plain-text notice message.
	 * @param string $type          One of: success, warning, error, info.
	 * @param bool   $dismissible   Whether to show a close button.
	 * @param string $dismiss_label Accessible label for the close button.
	 */
	public static function notice( string $message, string $type = 'info', bool $dismissible = false, string $dismiss_label = 'x' ): string {
		$safe_type = in_array( $type, self::NOTICE_TYPES, true ) ? $type : 'info';
		$out       = '<div class="mk-notice is-' . esc_attr( $safe_type ) . '" role="status">'
			. '<p class="mk-notice__text">' . esc_html( $message ) . '</p>';
		if ( $dismissible ) {
			self::enqueue_script();
			$out .= '<button type="button" class="mk-notice__close" data-mk-dismiss aria-label="' . esc_attr( $dismiss_label ) . '">&times;</button>';
		}
		$out .= '</div>';
		return $out;
	}

	/**
	 * Render a responsive KPI stat cards grid (2-5 cards on desktop, 2x2 grid on mobile).
	 *
	 * @param array<int,array<string,mixed>> $items Stat card definitions.
	 */
	public static function stats( array $items ): string {
		$items = array_values( array_filter( $items, 'is_array' ) );
		if ( empty( $items ) ) {
			return '';
		}

		$count = min( 5, max( 1, count( $items ) ) );
		$out   = '<div class="mk-stats" data-count="' . esc_attr( (string) $count ) . '">';

		foreach ( $items as $item ) {
			$label     = (string) ( $item['label'] ?? '' );
			$value     = (string) ( $item['value'] ?? '0' );
			$sub       = (string) ( $item['sub'] ?? '' );
			$raw_tone  = (string) ( $item['tone'] ?? 'brand' );
			$tone      = in_array( $raw_tone, self::BADGE_VARIANTS, true ) ? $raw_tone : 'brand';
			$raw_trend = (string) ( $item['trend'] ?? '' );
			$trend     = in_array( $raw_trend, self::TREND_DIRECTIONS, true ) ? $raw_trend : '';
			$url       = (string) ( $item['url'] ?? '' );

			$classes = array( 'mk-stat', 'is-' . $tone );
			if ( ! empty( $item['todo'] ) ) {
				$classes[] = 'is-todo';
			}

			$inner = '<span class="mk-stat__label">';
			if ( ! empty( $item['dot'] ) ) {
				$inner .= '<span class="mk-stat__dot" aria-hidden="true"></span>';
			}
			$inner .= esc_html( $label ) . '</span>'
				. '<strong class="mk-stat__value">' . esc_html( $value ) . '</strong>';

			if ( '' !== $sub ) {
				$sub_class = 'mk-stat__sub' . ( '' !== $trend ? ' is-trend-' . $trend : '' );
				$inner    .= '<span class="' . esc_attr( $sub_class ) . '">' . esc_html( $sub ) . '</span>';
			}

			if ( '' !== $url ) {
				$out .= '<a class="' . esc_attr( implode( ' ', $classes ) ) . '" href="' . esc_url( $url ) . '">' . $inner . '</a>';
			} else {
				$out .= '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">' . $inner . '</div>';
			}
		}

		$out .= '</div>';
		return $out;
	}

	/**
	 * Render a single-line pill filter bar with optional count badges (horizontally scrollable on mobile).
	 *
	 * @param array<int,array<string,mixed>> $items      Each item: `label`, `url`, optional `count` (int), `active` (bool).
	 * @param string                         $aria_label Accessible navigation label.
	 */
	public static function pills( array $items, string $aria_label = '' ): string {
		$items = array_values( array_filter( $items, 'is_array' ) );
		if ( empty( $items ) ) {
			return '';
		}

		$nav_attr = '' !== $aria_label ? ' aria-label="' . esc_attr( $aria_label ) . '"' : '';
		$out      = '<nav class="mk-pills"' . $nav_attr . '><ul class="mk-pills__list">';

		foreach ( $items as $item ) {
			$label  = (string) ( $item['label'] ?? '' );
			$url    = (string) ( $item['url'] ?? '#' );
			$active = ! empty( $item['active'] );
			$count  = isset( $item['count'] ) && is_numeric( $item['count'] ) ? (int) $item['count'] : null;

			$link_class = 'mk-pill' . ( $active ? ' is-active' : '' );
			$current    = $active ? ' aria-current="page"' : '';

			$out .= '<li class="mk-pills__item">'
				. '<a class="' . esc_attr( $link_class ) . '" href="' . esc_url( $url ) . '"' . $current . '>'
				. '<span class="mk-pill__label">' . esc_html( $label ) . '</span>';
			if ( null !== $count ) {
				$out .= '<span class="mk-pill__count">' . esc_html( (string) $count ) . '</span>';
			}
			$out .= '</a></li>';
		}

		$out .= '</ul></nav>';
		return $out;
	}

	/**
	 * Render a responsive search and dropdown filter toolbar.
	 *
	 * @param array<string,mixed> $args Keys: `action`, `method`, `hidden`, `search`, `selects`, `submit_label`, `reset_url`, `reset_label`, `right_html`, `extra_html`.
	 */
	public static function filter_bar( array $args ): string {
		$action = (string) ( $args['action'] ?? '' );
		$method = 'post' === strtolower( (string) ( $args['method'] ?? 'get' ) ) ? 'post' : 'get';

		$out = '<form class="mk-filter" method="' . esc_attr( $method ) . '" action="' . esc_url( $action ) . '">';

		if ( isset( $args['hidden'] ) && is_array( $args['hidden'] ) ) {
			foreach ( $args['hidden'] as $name => $value ) {
				$out .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}

		if ( isset( $args['selects'] ) && is_array( $args['selects'] ) ) {
			foreach ( $args['selects'] as $select ) {
				if ( ! is_array( $select ) || empty( $select['name'] ) ) {
					continue;
				}
				$s_name  = (string) $select['name'];
				$s_label = (string) ( $select['label'] ?? '' );
				$s_val   = (string) ( $select['value'] ?? '' );
				$opts    = isset( $select['options'] ) && is_array( $select['options'] ) ? $select['options'] : array();

				$out .= '<label class="mk-filter__field">';
				if ( '' !== $s_label ) {
					$out .= '<span class="mk-filter__label">' . esc_html( $s_label ) . '</span>';
				}
				$out .= '<select class="mk-select" name="' . esc_attr( $s_name ) . '">';
				foreach ( $opts as $opt_val => $opt_label ) {
					$sel  = ( (string) $opt_val === $s_val ) ? ' selected' : '';
					$out .= '<option value="' . esc_attr( (string) $opt_val ) . '"' . $sel . '>' . esc_html( (string) $opt_label ) . '</option>';
				}
				$out .= '</select></label>';
			}
		}

		if ( isset( $args['search'] ) && is_array( $args['search'] ) ) {
			$q_name  = (string) ( $args['search']['name'] ?? 's' );
			$q_val   = (string) ( $args['search']['value'] ?? '' );
			$q_label = (string) ( $args['search']['label'] ?? '' );
			$q_ph    = (string) ( $args['search']['placeholder'] ?? '' );

			$out .= '<label class="mk-filter__field mk-filter__search">';
			if ( '' !== $q_label ) {
				$out .= '<span class="mk-filter__label">' . esc_html( $q_label ) . '</span>';
			}
			$out .= '<input class="mk-input" type="search" name="' . esc_attr( $q_name ) . '" value="' . esc_attr( $q_val ) . '" placeholder="' . esc_attr( $q_ph ) . '">'
				. '</label>';
		}

		if ( ! empty( $args['extra_html'] ) ) {
			$out .= (string) $args['extra_html'];
		}

		$out .= '<div class="mk-filter__actions">';
		if ( ! empty( $args['submit_label'] ) ) {
			$out .= '<button type="submit" class="mk-btn mk-btn--secondary">' . esc_html( (string) $args['submit_label'] ) . '</button>';
		}
		if ( ! empty( $args['reset_url'] ) && ! empty( $args['reset_label'] ) ) {
			$out .= '<a class="mk-btn mk-btn--ghost" href="' . esc_url( (string) $args['reset_url'] ) . '">' . esc_html( (string) $args['reset_label'] ) . '</a>';
		}
		$out .= '</div>';

		if ( ! empty( $args['right_html'] ) ) {
			$out .= '<div class="mk-filter__right">' . (string) $args['right_html'] . '</div>';
		}

		$out .= '</form>';
		return $out;
	}

	/**
	 * Render a responsive data table that automatically transforms into stacked mobile cards (< 782px).
	 *
	 * @param array<string,string|array<string,string>> $columns Column key => label or config (`label`, `role`, `class`).
	 * @param array<int,array<string,mixed>>            $rows    Row arrays keyed by column key. Cell values may be plain strings (escaped here) or `['html' => '...']` / `['text' => '...']`.
	 * @param array<string,mixed>                       $args    Optional keys: `class`, `caption`, `empty_title`, `empty_desc`, `empty_action_html`.
	 */
	public static function table( array $columns, array $rows, array $args = array() ): string {
		$normalized_cols = array();
		foreach ( $columns as $key => $col ) {
			$col_key = (string) $key;
			if ( is_array( $col ) ) {
				$role                        = isset( $col['role'] ) && in_array( (string) $col['role'], self::CELL_ROLES, true )
					? (string) $col['role']
					: '';
				$normalized_cols[ $col_key ] = array(
					'label' => (string) ( $col['label'] ?? '' ),
					'role'  => $role,
					'class' => self::sanitize_classes( (string) ( $col['class'] ?? '' ) ),
				);
			} else {
				$normalized_cols[ $col_key ] = array(
					'label' => (string) $col,
					'role'  => '',
					'class' => '',
				);
			}
		}

		if ( empty( $rows ) ) {
			$empty_title  = (string) ( $args['empty_title'] ?? '' );
			$empty_desc   = (string) ( $args['empty_desc'] ?? '' );
			$empty_action = (string) ( $args['empty_action_html'] ?? '' );
			return self::empty_state( $empty_title, $empty_desc, $empty_action );
		}

		$table_classes = array( 'mk-table' );
		$extra_class   = self::sanitize_classes( (string) ( $args['class'] ?? '' ) );
		if ( '' !== $extra_class ) {
			$table_classes[] = $extra_class;
		}

		$out = '<div class="mk-table-wrap"><table class="' . esc_attr( implode( ' ', $table_classes ) ) . '">';

		if ( ! empty( $args['caption'] ) ) {
			$out .= '<caption class="screen-reader-text">' . esc_html( (string) $args['caption'] ) . '</caption>';
		}

		$out .= '<thead><tr>';
		foreach ( $normalized_cols as $col ) {
			$th_classes = array();
			if ( '' !== $col['role'] ) {
				$th_classes[] = 'mk-col--' . $col['role'];
			}
			if ( '' !== $col['class'] ) {
				$th_classes[] = $col['class'];
			}
			$th_attr = ! empty( $th_classes ) ? ' class="' . esc_attr( implode( ' ', $th_classes ) ) . '"' : '';
			$out    .= '<th scope="col"' . $th_attr . '>' . esc_html( $col['label'] ) . '</th>';
		}
		$out .= '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$tr_class = self::sanitize_classes( (string) ( $row['_class'] ?? '' ) );
			$tr_attr  = '' !== $tr_class ? ' class="' . esc_attr( $tr_class ) . '"' : '';
			if ( isset( $row['_data'] ) && is_array( $row['_data'] ) ) {
				$tr_attr .= self::render_data_attrs( $row['_data'] );
			}

			$out .= '<tr' . $tr_attr . '>';
			foreach ( $normalized_cols as $col_key => $col ) {
				$cell         = $row[ $col_key ] ?? '';
				$cell_label   = $col['label'];
				$cell_classes = array( 'mk-cell' );
				if ( '' !== $col['role'] ) {
					$cell_classes[] = 'mk-cell--' . $col['role'];
				}
				if ( '' !== $col['class'] ) {
					$cell_classes[] = $col['class'];
				}

				if ( is_array( $cell ) ) {
					if ( isset( $cell['label'] ) ) {
						$cell_label = (string) $cell['label'];
					}
					$extra_cell_cls = self::sanitize_classes( (string) ( $cell['class'] ?? '' ) );
					if ( '' !== $extra_cell_cls ) {
						$cell_classes[] = $extra_cell_cls;
					}
					$content = array_key_exists( 'html', $cell )
						? (string) $cell['html']
						: esc_html( (string) ( $cell['text'] ?? '' ) );
				} else {
					$content = esc_html( (string) $cell );
				}

				$out .= '<td class="' . esc_attr( implode( ' ', $cell_classes ) ) . '" data-label="' . esc_attr( $cell_label ) . '">'
					. '<div class="mk-cell__val">' . $content . '</div>'
					. '</td>';
			}
			$out .= '</tr>';
		}

		$out .= '</tbody></table></div>';
		return $out;
	}

	/**
	 * Render a clean empty state block.
	 *
	 * @param string $title       Plain-text headline.
	 * @param string $description Plain-text helper sentence.
	 * @param string $action_html Optional pre-escaped CTA button/link markup.
	 */
	public static function empty_state( string $title, string $description = '', string $action_html = '' ): string {
		$out = '<div class="mk-empty">';
		if ( '' !== $title ) {
			$out .= '<p class="mk-empty__title">' . esc_html( $title ) . '</p>';
		}
		if ( '' !== $description ) {
			$out .= '<p class="mk-empty__desc">' . esc_html( $description ) . '</p>';
		}
		if ( '' !== $action_html ) {
			$out .= '<div class="mk-empty__action">' . $action_html . '</div>';
		}
		$out .= '</div>';
		return $out;
	}

	/**
	 * Render a semantic status badge pill.
	 *
	 * @param string $label   Plain-text status label.
	 * @param string $variant One of: success, warning, danger, info, neutral, brand.
	 * @param bool   $dot     Whether to show a leading status dot.
	 */
	public static function badge( string $label, string $variant = 'neutral', bool $dot = true ): string {
		$safe_variant = in_array( $variant, self::BADGE_VARIANTS, true ) ? $variant : 'neutral';
		$classes      = 'mk-badge is-' . $safe_variant . ( $dot ? ' has-dot' : '' );
		return '<span class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Render a key-value summary bar for detail workspaces.
	 *
	 * @param array<int,array<string,mixed>> $items Each item: `label`, `value` (or `html`), optional `is_money` (bool).
	 */
	public static function facts( array $items ): string {
		$items = array_values( array_filter( $items, 'is_array' ) );
		if ( empty( $items ) ) {
			return '';
		}

		$out = '<dl class="mk-facts">';
		foreach ( $items as $item ) {
			$label    = (string) ( $item['label'] ?? '' );
			$dd_class = ! empty( $item['is_money'] ) ? ' class="is-money"' : '';
			$val_html = array_key_exists( 'html', $item )
				? (string) $item['html']
				: esc_html( (string) ( $item['value'] ?? '' ) );

			$out .= '<div class="mk-facts__item">'
				. '<dt>' . esc_html( $label ) . '</dt>'
				. '<dd' . $dd_class . '>' . $val_html . '</dd>'
				. '</div>';
		}
		$out .= '</dl>';
		return $out;
	}

	/**
	 * Render multi-tab workspace navigation (supports URL navigation or client-side pane switching).
	 *
	 * @param array<int,array<string,mixed>> $tabs       Each tab: `id`, `label`, optional `url`, `count`, `active`, `disabled`.
	 * @param string                         $aria_label Accessible label for the tablist/navigation.
	 */
	public static function workspace_tabs( array $tabs, string $aria_label = '' ): string {
		$tabs = array_values( array_filter( $tabs, 'is_array' ) );
		if ( empty( $tabs ) ) {
			return '';
		}

		$is_client = false;
		foreach ( $tabs as $tab ) {
			if ( empty( $tab['url'] ) && ! empty( $tab['id'] ) ) {
				$is_client = true;
				break;
			}
		}

		if ( $is_client ) {
			self::enqueue_script();
		}

		$nav_attr = '' !== $aria_label ? ' aria-label="' . esc_attr( $aria_label ) . '"' : '';
		$role     = $is_client ? ' role="tablist"' : '';
		$out      = '<nav class="mk-tabs"' . $nav_attr . $role . '>';

		foreach ( $tabs as $tab ) {
			$id       = (string) ( $tab['id'] ?? '' );
			$label    = (string) ( $tab['label'] ?? '' );
			$url      = (string) ( $tab['url'] ?? '' );
			$active   = ! empty( $tab['active'] );
			$disabled = ! empty( $tab['disabled'] );
			$count    = isset( $tab['count'] ) && is_numeric( $tab['count'] ) ? (int) $tab['count'] : null;

			$classes = array( 'mk-tab' );
			if ( $active ) {
				$classes[] = 'is-active';
			}
			if ( $disabled ) {
				$classes[] = 'is-disabled';
			}

			$inner = '<span class="mk-tab__label">' . esc_html( $label ) . '</span>';
			if ( null !== $count ) {
				$inner .= '<span class="mk-tab__count">' . esc_html( (string) $count ) . '</span>';
			}

			if ( $disabled ) {
				$out .= '<span class="' . esc_attr( implode( ' ', $classes ) ) . '" aria-disabled="true">' . $inner . '</span>';
			} elseif ( '' !== $url ) {
				$cur  = $active ? ' aria-current="page"' : '';
				$out .= '<a class="' . esc_attr( implode( ' ', $classes ) ) . '" href="' . esc_url( $url ) . '"' . $cur . '>' . $inner . '</a>';
			} else {
				$selected = $active ? 'true' : 'false';
				$tabindex = $active ? '0' : '-1';
				$out     .= '<button type="button" class="' . esc_attr( implode( ' ', $classes ) ) . '" role="tab"'
					. ' data-mk-tab="' . esc_attr( $id ) . '"'
					. ' aria-selected="' . esc_attr( $selected ) . '"'
					. ' aria-controls="' . esc_attr( 'mk-pane-' . $id ) . '"'
					. ' tabindex="' . esc_attr( $tabindex ) . '">'
					. $inner . '</button>';
			}
		}

		$out .= '</nav>';
		return $out;
	}

	/**
	 * Open a workspace layout container (single column or 1.6fr / 1fr two-column).
	 *
	 * @param bool   $two_col     Whether to use a two-column detail+sidebar grid on desktop.
	 * @param string $extra_class Optional extra class names.
	 */
	public static function workspace_open( bool $two_col = false, string $extra_class = '' ): string {
		$classes = array( 'mk-workspace' );
		if ( $two_col ) {
			$classes[] = 'mk-workspace--cols';
		}
		$extra = self::sanitize_classes( $extra_class );
		if ( '' !== $extra ) {
			$classes[] = $extra;
		}
		return '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">';
	}

	/** Close a workspace layout container. */
	public static function workspace_close(): string {
		return '</div>';
	}

	/**
	 * Open a client-side tab pane.
	 *
	 * @param string $id     Matches the `id` in `workspace_tabs()`.
	 * @param bool   $active Whether this pane is visible initially.
	 */
	public static function pane_open( string $id, bool $active = true ): string {
		$hidden = $active ? '' : ' hidden';
		return '<section class="mk-pane" id="' . esc_attr( 'mk-pane-' . $id ) . '" role="tabpanel" data-mk-pane="' . esc_attr( $id ) . '"' . $hidden . '>';
	}

	/** Close a client-side tab pane. */
	public static function pane_close(): string {
		return '</section>';
	}

	/**
	 * Render a structured card container for forms, details, or sidebars.
	 *
	 * @param string              $title     Card heading (optional).
	 * @param string              $body_html Pre-escaped body markup.
	 * @param array<string,mixed> $args      Optional keys: `desc`, `tone`, `header_html`, `footer_html`, `id`, `class`, `sticky`.
	 */
	public static function card( string $title, string $body_html, array $args = array() ): string {
		$raw_tone = (string) ( $args['tone'] ?? 'default' );
		$tone     = in_array( $raw_tone, self::CARD_TONES, true ) ? $raw_tone : 'default';
		$classes  = array( 'mk-card' );
		if ( 'default' !== $tone ) {
			$classes[] = 'is-' . $tone;
		}
		if ( ! empty( $args['sticky'] ) ) {
			$classes[] = 'is-sticky';
		}
		$extra = self::sanitize_classes( (string) ( $args['class'] ?? '' ) );
		if ( '' !== $extra ) {
			$classes[] = $extra;
		}

		$id_attr = ! empty( $args['id'] ) ? ' id="' . esc_attr( (string) $args['id'] ) . '"' : '';
		$out     = '<section class="' . esc_attr( implode( ' ', $classes ) ) . '"' . $id_attr . '>';

		if ( '' !== $title || ! empty( $args['header_html'] ) ) {
			$out .= '<div class="mk-card__head">';
			if ( '' !== $title ) {
				$out .= '<h2 class="mk-card__title">' . esc_html( $title ) . '</h2>';
			}
			if ( ! empty( $args['header_html'] ) ) {
				$out .= '<div class="mk-card__head-extra">' . (string) $args['header_html'] . '</div>';
			}
			$out .= '</div>';
		}

		if ( ! empty( $args['desc'] ) ) {
			$out .= '<p class="mk-card__desc">' . esc_html( (string) $args['desc'] ) . '</p>';
		}

		$out .= '<div class="mk-card__body">' . $body_html . '</div>';

		if ( ! empty( $args['footer_html'] ) ) {
			$out .= '<div class="mk-card__foot">' . (string) $args['footer_html'] . '</div>';
		}

		$out .= '</section>';
		return $out;
	}

	/**
	 * Render a universal multi-image media picker & drag-to-reorder component.
	 *
	 * Stores comma-separated attachment IDs in a hidden input, marks the first image as cover,
	 * and uses native HTML5 drag-and-drop plus accessible prev/next buttons (no jQuery UI required).
	 *
	 * @param array<string,mixed> $args Keys: `name`, `id`, `items` (array of `id`, `url`, `alt`), `labels` (caller-supplied strings).
	 */
	public static function media_sorter( array $args ): string {
		self::enqueue_script();
		$name   = (string) ( $args['name'] ?? 'media_ids' );
		$id     = (string) ( $args['id'] ?? $name );
		$items  = isset( $args['items'] ) && is_array( $args['items'] ) ? array_values( array_filter( $args['items'], 'is_array' ) ) : array();
		$labels = isset( $args['labels'] ) && is_array( $args['labels'] ) ? $args['labels'] : array();

		$lbl_add       = (string) ( $labels['add'] ?? '+' );
		$lbl_clear     = (string) ( $labels['clear'] ?? 'x' );
		$lbl_empty     = (string) ( $labels['empty'] ?? '' );
		$lbl_cover     = (string) ( $labels['cover'] ?? '#1' );
		$lbl_replace   = (string) ( $labels['replace'] ?? '↻' );
		$lbl_prev      = (string) ( $labels['move_prev'] ?? '←' );
		$lbl_next      = (string) ( $labels['move_next'] ?? '→' );
		$lbl_remove    = (string) ( $labels['remove'] ?? '×' );
		$lbl_modal_t   = (string) ( $labels['modal_title'] ?? '' );
		$lbl_modal_btn = (string) ( $labels['modal_button'] ?? '' );
		$lbl_rep_t     = (string) ( $labels['replace_title'] ?? '' );
		$lbl_rep_btn   = (string) ( $labels['replace_button'] ?? '' );

		$ids = array();
		foreach ( $items as $item ) {
			$att_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
			if ( $att_id > 0 ) {
				$ids[] = (string) $att_id;
			}
		}

		$data = array(
			'data-mk-media'          => $id,
			'data-mk-cover-label'    => $lbl_cover,
			'data-mk-replace-label'  => $lbl_replace,
			'data-mk-prev-label'     => $lbl_prev,
			'data-mk-next-label'     => $lbl_next,
			'data-mk-remove-label'   => $lbl_remove,
			'data-mk-modal-title'    => $lbl_modal_t,
			'data-mk-modal-button'   => $lbl_modal_btn,
			'data-mk-replace-title'  => $lbl_rep_t,
			'data-mk-replace-button' => $lbl_rep_btn,
		);

		$out = '<div class="mk-media"' . self::render_data_attrs( $data ) . '>'
			. '<input type="hidden" class="mk-media__input" name="' . esc_attr( $name ) . '" value="' . esc_attr( implode( ',', $ids ) ) . '">'
			. '<div class="mk-media__empty"' . ( ! empty( $items ) ? ' hidden' : '' ) . '>' . esc_html( $lbl_empty ) . '</div>'
			. '<ul class="mk-media__grid">';

		$total = count( $items );
		foreach ( $items as $index => $item ) {
			$att_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
			$url    = (string) ( $item['url'] ?? '' );
			$alt    = (string) ( $item['alt'] ?? '' );
			if ( $att_id <= 0 || '' === $url ) {
				continue;
			}
			$is_cover  = 0 === $index;
			$badge_cls = 'mk-media__badge' . ( $is_cover ? ' is-cover' : '' );
			$badge_txt = $is_cover ? $lbl_cover : '#' . ( $index + 1 );
			$prev_dis  = 0 === $index ? ' disabled' : '';
			$next_dis  = ( $total - 1 ) === $index ? ' disabled' : '';

			$out .= '<li class="mk-media__card" draggable="true" data-id="' . esc_attr( (string) $att_id ) . '">'
				. '<div class="mk-media__thumb">'
				. '<span class="' . esc_attr( $badge_cls ) . '">' . esc_html( $badge_txt ) . '</span>'
				. '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '">'
				. '</div>'
				. '<div class="mk-media__acts">'
				. '<button type="button" class="mk-btn mk-btn--small mk-media__replace">' . esc_html( $lbl_replace ) . '</button>'
				. '<button type="button" class="mk-btn mk-btn--small mk-media__prev" aria-label="' . esc_attr( $lbl_prev ) . '"' . $prev_dis . '>&larr;</button>'
				. '<button type="button" class="mk-btn mk-btn--small mk-media__next" aria-label="' . esc_attr( $lbl_next ) . '"' . $next_dis . '>&rarr;</button>'
				. '<button type="button" class="mk-btn mk-btn--danger-ghost mk-media__remove" aria-label="' . esc_attr( $lbl_remove ) . '">' . esc_html( $lbl_remove ) . '</button>'
				. '</div>'
				. '</li>';
		}

		$out .= '</ul>'
			. '<div class="mk-media__bar">'
			. '<button type="button" class="mk-btn mk-btn--secondary mk-media__add">' . esc_html( $lbl_add ) . '</button>'
			. '<button type="button" class="mk-btn mk-btn--danger-ghost mk-media__clear"' . ( empty( $items ) ? ' hidden' : '' ) . '>' . esc_html( $lbl_clear ) . '</button>'
			. '</div>'
			. '</div>';

		return $out;
	}

	/**
	 * Render an isolated Danger Zone section with checkbox or confirmation-word unlock guard.
	 *
	 * @param array<string,mixed> $args Keys: `title`, `description`, `action_url`, `method`, `nonce_field_html`, `hidden`, `button_label`, `confirm_label`, `confirm_word`, `confirm_placeholder`, `id`.
	 */
	public static function danger_zone( array $args ): string {
		self::enqueue_script();
		$title        = (string) ( $args['title'] ?? '' );
		$desc         = (string) ( $args['description'] ?? '' );
		$action_url   = (string) ( $args['action_url'] ?? '' );
		$method       = 'get' === strtolower( (string) ( $args['method'] ?? 'post' ) ) ? 'get' : 'post';
		$button_label = (string) ( $args['button_label'] ?? '' );
		$confirm_lbl  = (string) ( $args['confirm_label'] ?? '' );
		$confirm_word = (string) ( $args['confirm_word'] ?? '' );
		$confirm_ph   = (string) ( $args['confirm_placeholder'] ?? $confirm_word );
		$guard_id     = ! empty( $args['id'] ) ? (string) $args['id'] : 'mk-danger-' . substr( md5( $title . $action_url . $button_label ), 0, 8 );
		$requires_grd = '' !== $confirm_lbl || '' !== $confirm_word;

		$out = '<section class="mk-danger" data-mk-danger="' . esc_attr( $guard_id ) . '">';
		if ( '' !== $title ) {
			$out .= '<h2 class="mk-danger__title">' . esc_html( $title ) . '</h2>';
		}
		if ( '' !== $desc ) {
			$out .= '<p class="mk-danger__desc">' . esc_html( $desc ) . '</p>';
		}

		$out .= '<form class="mk-danger__form" method="' . esc_attr( $method ) . '" action="' . esc_url( $action_url ) . '">';

		if ( ! empty( $args['nonce_field_html'] ) ) {
			$out .= (string) $args['nonce_field_html'];
		}

		if ( isset( $args['hidden'] ) && is_array( $args['hidden'] ) ) {
			foreach ( $args['hidden'] as $name => $value ) {
				$out .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}

		if ( '' !== $confirm_lbl ) {
			$out .= '<label class="mk-danger__check">'
				. '<input type="checkbox" data-mk-danger-check="' . esc_attr( $guard_id ) . '">'
				. '<span>' . esc_html( $confirm_lbl ) . '</span>'
				. '</label>';
		}

		if ( '' !== $confirm_word ) {
			$out .= '<div class="mk-danger__word">'
				. '<input type="text" class="mk-input" autocomplete="off"'
				. ' data-mk-danger-input="' . esc_attr( $guard_id ) . '"'
				. ' data-mk-danger-word="' . esc_attr( $confirm_word ) . '"'
				. ' placeholder="' . esc_attr( $confirm_ph ) . '">'
				. '</div>';
		}

		$dis_attr = $requires_grd ? ' disabled aria-disabled="true"' : '';
		$out     .= '<div class="mk-danger__actions">'
			. '<button type="submit" class="mk-btn mk-btn--danger" data-mk-danger-submit="' . esc_attr( $guard_id ) . '"' . $dis_attr . '>'
			. esc_html( $button_label )
			. '</button>'
			. '</div>';

		$out .= '</form></section>';
		return $out;
	}

	/**
	 * Links to the pages of a list. A link carries only what `url` holds plus the page argument, so
	 * one-off arguments of the current address (notices, nonces) never travel to the next page.
	 *
	 * @param array<string,mixed> $args Keys: `total`, `per_page`, `page`, `url`, `page_arg` (default `paged`), `count_text`, `label`, `prev_label`, `next_label`.
	 */
	public static function pager( array $args ): string {
		$total    = max( 0, (int) ( $args['total'] ?? 0 ) );
		$per_page = (int) ( $args['per_page'] ?? 0 );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$url      = (string) ( $args['url'] ?? '' );
		$page_arg = (string) ( $args['page_arg'] ?? 'paged' );
		$count    = (string) ( $args['count_text'] ?? '' );
		$last     = $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;

		$links = '';
		if ( '' !== $url && $last > 0 && ( $last > 1 || $page > 1 ) ) {
			$url  = (string) remove_query_arg( $page_arg, $url );
			$link = static function ( int $to, string $text, string $aria = '' ) use ( $url, $page_arg ): string {
				$href = $to > 1 ? (string) add_query_arg( $page_arg, $to, $url ) : $url;
				return '<a class="mk-pager__link" href="' . esc_url( $href ) . '"'
					. ( '' !== $aria ? ' aria-label="' . esc_attr( $aria ) . '"' : '' )
					. '>' . esc_html( $text ) . '</a>';
			};

			if ( $page > 1 ) {
				$links .= $link( min( $page - 1, $last ), "\u{2039}", (string) ( $args['prev_label'] ?? '' ) );
			}
			// First, last and two on either side of the current page.
			$numbers = array_unique( array_merge( array( 1 ), range( max( 1, min( $page - 2, $last ) ), max( 1, min( $page + 2, $last ) ) ), array( $last ) ) );
			sort( $numbers );
			$shown = 0;
			foreach ( $numbers as $i ) {
				if ( $i - $shown > 1 ) {
					$links .= '<span class="mk-pager__gap">&hellip;</span>';
				}
				$shown  = $i;
				$links .= $i === $page
					? '<span class="mk-pager__link is-current" aria-current="page">' . esc_html( self::number( $i ) ) . '</span>'
					: $link( $i, self::number( $i ) );
			}
			if ( $page < $last ) {
				$links .= $link( $page + 1, "\u{203A}", (string) ( $args['next_label'] ?? '' ) );
			}
		}

		if ( '' === $links && '' === $count ) {
			return '';
		}
		$label = (string) ( $args['label'] ?? '' );
		return '<nav class="mk-pager"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '>'
			. ( '' !== $count ? '<span class="mk-pager__count">' . esc_html( $count ) . '</span>' : '' )
			. $links . '</nav>';
	}

	/**
	 * The bulk action bar of a list: a form of its own. Row checkboxes from row_check() join it through
	 * their `form` attribute, so rows may hold forms of their own.
	 *
	 * "Select all" and the `%d` in `selected_text` and in a question count the rows of this page only.
	 * The `confirmed` field is added by the script after the question was answered; it guards against a
	 * slip and is no permission check. The handler checks nonce, capability and every id itself, and
	 * answers a request without `confirmed` with confirm_panel() for actions that need one.
	 * Leave `confirm` out for actions such as delete, so the list of rows is always shown first.
	 *
	 * @param array<string,mixed> $args Keys: `id` (required), `url`, `hidden`, `nonce_field_html`, `name` (default `bulk_action`), `actions` (value => `label`, `confirm`), `all_label`, `select_label`, `placeholder`, `apply_label`, `selected_text`, `none_text`, `confirmed_name`.
	 */
	public static function bulk_bar( array $args ): string {
		$id = (string) ( $args['id'] ?? '' );
		if ( '' === $id ) {
			return '';
		}
		self::enqueue_script();

		$out = '<form id="' . esc_attr( $id ) . '" class="mk-bulk" method="post" action="' . esc_url( (string) ( $args['url'] ?? '' ) ) . '" data-mk-bulk'
			. ' data-mk-selected="' . esc_attr( (string) ( $args['selected_text'] ?? '' ) ) . '"'
			. ' data-mk-none="' . esc_attr( (string) ( $args['none_text'] ?? '' ) ) . '"'
			. ' data-mk-confirmed="' . esc_attr( (string) ( $args['confirmed_name'] ?? 'confirmed' ) ) . '">'
			. self::hidden_inputs( $args['hidden'] ?? array() )
			. (string) ( $args['nonce_field_html'] ?? '' );

		$all = (string) ( $args['all_label'] ?? '' );
		if ( '' !== $all ) {
			$out .= '<label class="mk-bulk__all" hidden><input type="checkbox" data-mk-all> <span>' . esc_html( $all ) . '</span></label>';
		}

		$select_label = (string) ( $args['select_label'] ?? '' );
		$out         .= '<select class="mk-select mk-bulk__action" name="' . esc_attr( (string) ( $args['name'] ?? 'bulk_action' ) ) . '"'
			. ( '' !== $select_label ? ' aria-label="' . esc_attr( $select_label ) . '"' : '' ) . '>'
			. '<option value="">' . esc_html( (string) ( $args['placeholder'] ?? $select_label ) ) . '</option>';
		foreach ( (array) ( $args['actions'] ?? array() ) as $value => $action ) {
			$action = is_array( $action ) ? $action : array( 'label' => $action );
			$ask    = (string) ( $action['confirm'] ?? '' );
			$out   .= '<option value="' . esc_attr( (string) $value ) . '"' . ( '' !== $ask ? ' data-mk-ask="' . esc_attr( $ask ) . '"' : '' ) . '>'
				. esc_html( (string) ( $action['label'] ?? '' ) ) . '</option>';
		}

		return $out . '</select>'
			. '<button type="submit" class="mk-btn mk-btn--secondary">' . esc_html( (string) ( $args['apply_label'] ?? '' ) ) . '</button>'
			. '<span class="mk-bulk__count" role="status"></span></form>';
	}

	/**
	 * A row checkbox of a bulk bar, as a table cell. Give its column `'class' => 'mk-check'`.
	 *
	 * @param string $form_id  `id` of the bulk_bar() form.
	 * @param string $name     Field name; sent as a list.
	 * @param string $value    Row id.
	 * @param string $label    Accessible label.
	 * @param bool   $checked  Ticked on load.
	 * @param bool   $disabled Cannot be chosen.
	 * @return array{html:string}
	 */
	public static function row_check( string $form_id, string $name, string $value, string $label, bool $checked = false, bool $disabled = false ): array {
		return array(
			'html' => '<label class="mk-check__box"><input type="checkbox" data-mk-row form="' . esc_attr( $form_id ) . '" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $value ) . '"'
				. ' aria-label="' . esc_attr( $label ) . '"' . ( $checked ? ' checked' : '' ) . ( $disabled ? ' disabled' : '' ) . '></label>',
		);
	}

	/**
	 * What an action is about to do and to which rows, with the button that does it.
	 *
	 * @param array<string,mixed> $args Keys: `title`, `description`, `items` (plain strings), `url`, `hidden`, `nonce_field_html`, `submit_label`, `variant` (default `danger`), `cancel_url`, `cancel_label`.
	 */
	public static function confirm_panel( array $args ): string {
		$out = '<form class="mk-confirm" method="post" action="' . esc_url( (string) ( $args['url'] ?? '' ) ) . '">'
			. self::hidden_inputs( $args['hidden'] ?? array() )
			. (string) ( $args['nonce_field_html'] ?? '' );
		if ( ! empty( $args['title'] ) ) {
			$out .= '<h2 class="mk-confirm__title">' . esc_html( (string) $args['title'] ) . '</h2>';
		}
		if ( ! empty( $args['description'] ) ) {
			$out .= '<p>' . esc_html( (string) $args['description'] ) . '</p>';
		}
		if ( ! empty( $args['items'] ) && is_array( $args['items'] ) ) {
			$out .= '<ul class="mk-confirm__items">';
			foreach ( $args['items'] as $item ) {
				$out .= '<li>' . esc_html( (string) $item ) . '</li>';
			}
			$out .= '</ul>';
		}
		$out .= '<div class="mk-confirm__actions">' . self::submit( (string) ( $args['submit_label'] ?? '' ), (string) ( $args['variant'] ?? 'danger' ) );
		if ( ! empty( $args['cancel_url'] ) && ! empty( $args['cancel_label'] ) ) {
			$out .= '<a class="mk-btn mk-btn--ghost" href="' . esc_url( (string) $args['cancel_url'] ) . '">' . esc_html( (string) $args['cancel_label'] ) . '</a>';
		}
		return $out . '</div></form>';
	}

	/**
	 * A submit button.
	 *
	 * @param string              $label   Button text.
	 * @param string              $variant primary, secondary, danger, danger-ghost or ghost.
	 * @param array<string,mixed> $args    Optional keys: `name`, `value`, `form`, `confirm` (question asked before sending).
	 */
	public static function submit( string $label, string $variant = 'secondary', array $args = array() ): string {
		$known   = 'danger-ghost' === $variant || in_array( $variant, self::BUTTON_VARIANTS, true );
		$variant = $known ? $variant : 'secondary';
		$attrs   = '';
		foreach ( array( 'name', 'value', 'form' ) as $key ) {
			if ( isset( $args[ $key ] ) ) {
				$attrs .= ' ' . $key . '="' . esc_attr( (string) $args[ $key ] ) . '"';
			}
		}
		if ( ! empty( $args['confirm'] ) ) {
			self::enqueue_script();
			$attrs .= ' data-mk-confirm="' . esc_attr( (string) $args['confirm'] ) . '"';
		}
		return '<button type="submit" class="' . esc_attr( 'mk-btn mk-btn--' . $variant ) . '"' . $attrs . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * A labelled form field with hint and error.
	 *
	 * `show_when` hides the field while another field of the same form has another value. It only
	 * changes what is shown: the field is still sent, and without a script it is always shown.
	 *
	 * @param array<string,mixed> $args Keys: `type`, `name`, `id`, `label`, `value`, `options`, `hint`, `error`, `required`, `disabled`, `readonly`, `placeholder`, `attrs`, `unchecked_value` (checkbox), `show_when` (`field`, `value`), `control_html` (type custom).
	 */
	public static function field( array $args ): string {
		$type  = (string) ( $args['type'] ?? 'text' );
		$types = array( 'text', 'email', 'url', 'number', 'date', 'time', 'datetime-local', 'password', 'textarea', 'select', 'checkbox', 'checkboxes', 'radios', 'custom' );
		$type  = in_array( $type, $types, true ) ? $type : 'text';
		$name  = (string) ( $args['name'] ?? '' );
		$id    = (string) ( $args['id'] ?? 'mk-' . trim( (string) preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $name ), '-' ) );
		$label = (string) ( $args['label'] ?? '' );
		$hint  = (string) ( $args['hint'] ?? '' );
		$error = (string) ( $args['error'] ?? '' );
		$value = $args['value'] ?? '';
		$group = 'checkboxes' === $type || 'radios' === $type;

		$described = array();
		if ( '' !== $hint ) {
			$described[] = $id . '-hint';
		}
		if ( '' !== $error ) {
			$described[] = $id . '-error';
		}

		$attrs = array();
		foreach ( (array) ( $args['attrs'] ?? array() ) as $key => $attr ) {
			$key = strtolower( (string) $key );
			if ( in_array( $key, array( 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'rows', 'autocomplete', 'inputmode', 'form' ), true ) || 1 === preg_match( '/^data-[a-z0-9-]+$/', $key ) ) {
				$attrs[ $key ] = (string) $attr;
			}
		}
		foreach ( array( 'required', 'disabled', 'readonly' ) as $flag ) {
			if ( ! empty( $args[ $flag ] ) ) {
				$attrs[ $flag ] = true;
			}
		}
		if ( $described ) {
			$attrs['aria-describedby'] = implode( ' ', $described );
		}
		if ( '' !== $error ) {
			$attrs['aria-invalid'] = 'true';
		}
		$options = (array) ( $args['options'] ?? array() );

		if ( $group ) {
			$chosen  = array_map( 'strval', (array) $value );
			$control = '';
			$n       = 0;
			// `required` on every box of a set would demand all of them.
			$each = 'radios' === $type ? $attrs : array_diff_key( $attrs, array( 'required' => 1 ) );
			foreach ( $options as $option => $text ) {
				++$n;
				$one = array(
					'type'  => 'radios' === $type ? 'radio' : 'checkbox',
					'id'    => $id . '-' . $n,
					'name'  => 'radios' === $type ? $name : $name . '[]',
					'value' => (string) $option,
				);
				if ( in_array( (string) $option, $chosen, true ) ) {
					$one['checked'] = true;
				}
				$control .= '<label class="mk-field__choice"><input' . self::render_attrs( $one + $each ) . '> <span>' . esc_html( (string) $text ) . '</span></label>';
			}
		} elseif ( 'checkbox' === $type ) {
			$one = array(
				'type'  => 'checkbox',
				'id'    => $id,
				'name'  => $name,
				'value' => '1',
			);
			if ( ! empty( $value ) && 'no' !== $value ) {
				$one['checked'] = true;
			}
			$control = '';
			if ( isset( $args['unchecked_value'] ) ) {
				$control .= self::hidden_inputs( array( $name => (string) $args['unchecked_value'] ) );
			}
			$control .= '<label class="mk-field__choice"><input' . self::render_attrs( $one + $attrs ) . '> <span>' . esc_html( $label ) . '</span></label>';
		} elseif ( 'select' === $type ) {
			$control = '<select' . self::render_attrs(
				array(
					'class' => 'mk-select',
					'id'    => $id,
					'name'  => $name,
				) + $attrs
			) . '>';
			foreach ( $options as $option => $text ) {
				$selected = is_scalar( $value ) && (string) $option === (string) $value ? ' selected' : '';
				$control .= '<option value="' . esc_attr( (string) $option ) . '"' . $selected . '>' . esc_html( (string) $text ) . '</option>';
			}
			$control .= '</select>';
		} elseif ( 'custom' === $type ) {
			$control = (string) ( $args['control_html'] ?? '' );
		} else {
			$one = array(
				'class' => 'mk-input',
				'id'    => $id,
				'name'  => $name,
			);
			if ( isset( $args['placeholder'] ) ) {
				$one['placeholder'] = (string) $args['placeholder'];
			}
			$text = is_scalar( $value ) ? (string) $value : '';
			if ( 'textarea' === $type ) {
				$control = '<textarea' . self::render_attrs( $one + $attrs + array( 'rows' => '4' ) ) . '>' . esc_html( $text ) . '</textarea>';
			} else {
				$one['type'] = $type;
				// A stored password is never printed back.
				if ( 'password' !== $type ) {
					$one['value'] = $text;
				}
				$control = '<input' . self::render_attrs( $one + $attrs ) . '>';
			}
		}

		$wrap = array( 'class' => 'mk-field mk-field--' . $type . ( '' !== $error ? ' has-error' : '' ) );
		if ( ! empty( $args['show_when']['field'] ) ) {
			self::enqueue_script();
			$wrap['data-mk-when']  = (string) $args['show_when']['field'];
			$wrap['data-mk-value'] = (string) ( $args['show_when']['value'] ?? '' );
		}

		$inner = '';
		if ( $group ) {
			$inner .= '<legend class="mk-field__label">' . esc_html( $label ) . '</legend>';
		} elseif ( 'checkbox' !== $type && '' !== $label ) {
			$inner .= '<label class="mk-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		}
		$inner .= $control;
		if ( '' !== $hint ) {
			$inner .= '<p class="mk-field__hint" id="' . esc_attr( $id . '-hint' ) . '">' . esc_html( $hint ) . '</p>';
		}
		if ( '' !== $error ) {
			$inner .= '<p class="mk-field__error" id="' . esc_attr( $id . '-error' ) . '">' . esc_html( $error ) . '</p>';
		}

		$tag = $group ? 'fieldset' : 'div';
		return '<' . $tag . self::render_attrs( $wrap ) . '>' . $inner . '</' . $tag . '>';
	}

	/**
	 * A progress bar, optionally kept current from a REST route of the plugin.
	 *
	 * The route answers `{ value, max, text, state }` and checks permission itself. Polling needs
	 * `state` running, an address under this site's rest_url(), a `refresh_label` and an
	 * `offline_text`; otherwise the bar is static. It stops when the state changes, on 401/403 or after
	 * three failures, and then `offline_text` replaces the progress text while the refresh link stays.
	 *
	 * @param array<string,mixed> $args Keys: `value`, `max` (0 = unknown), `label`, `text`, `state` (running, done, stopped), `refresh_url`, `refresh_label`, `offline_text`, `poll` (`url`, `interval` seconds, `reload_on_done`).
	 */
	public static function progress( array $args ): string {
		$max   = max( 0, (int) ( $args['max'] ?? 0 ) );
		$value = max( 0, (int) ( $args['value'] ?? 0 ) );
		$state = (string) ( $args['state'] ?? 'running' );
		$state = in_array( $state, array( 'running', 'done', 'stopped' ), true ) ? $state : 'running';
		$label = (string) ( $args['label'] ?? '' );
		$link  = (string) ( $args['refresh_label'] ?? '' );
		$poll  = is_array( $args['poll'] ?? null ) ? $args['poll'] : array();
		$url   = (string) ( $poll['url'] ?? '' );

		$wrap = array(
			'class'         => 'mk-progress is-' . $state,
			'data-mk-state' => $state,
		);
		if ( 'running' === $state && '' !== $link && '' !== (string) ( $args['offline_text'] ?? '' ) && self::is_rest_url( $url ) ) {
			self::enqueue_script();
			$wrap['data-mk-poll']     = $url;
			$wrap['data-mk-root']     = (string) rest_url();
			$wrap['data-mk-nonce']    = (string) wp_create_nonce( 'wp_rest' );
			$wrap['data-mk-interval'] = (string) max( 5, (int) ( $poll['interval'] ?? 15 ) );
			$wrap['data-mk-offline']  = (string) $args['offline_text'];
			if ( ! empty( $poll['reload_on_done'] ) ) {
				$wrap['data-mk-reload'] = '1';
			}
		}

		$bar = array( 'class' => 'mk-progress__bar' );
		if ( $max > 0 ) {
			$bar['max']   = (string) $max;
			$bar['value'] = (string) min( $value, $max );
		}
		if ( '' !== $label ) {
			$bar['aria-label'] = $label;
		}

		$out = '<div' . self::render_attrs( $wrap ) . '>';
		if ( '' !== $label ) {
			$out .= '<span class="mk-progress__label">' . esc_html( $label ) . '</span>';
		}
		$out .= '<progress' . self::render_attrs( $bar ) . '></progress>'
			. '<span class="mk-progress__text" role="status">' . esc_html( (string) ( $args['text'] ?? '' ) ) . '</span>';
		if ( '' !== $link ) {
			$out .= '<a class="mk-progress__refresh" href="' . esc_url( (string) ( $args['refresh_url'] ?? '' ) ) . '">' . esc_html( $link ) . '</a>';
		}
		return $out . '</div>';
	}

	/**
	 * The wp_kses() list for markup built by these components, which wp_kses_post() would strip of its
	 * form controls. Use it only on HTML the plugin itself built with the kit, never to filter what a
	 * user or customer entered. No `style` and no event handler attribute passes.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function allowed_html(): array {
		$allowed = wp_kses_allowed_html( 'post' );
		$common  = array_fill_keys(
			array( 'class', 'id', 'role', 'tabindex', 'hidden', 'title', 'data-*', 'aria-label', 'aria-describedby', 'aria-invalid', 'aria-current', 'aria-hidden', 'aria-controls', 'aria-selected', 'aria-disabled' ),
			true
		);
		$control = array_fill_keys( array( 'name', 'value', 'form', 'disabled', 'required', 'readonly', 'autocomplete' ), true );
		$extra   = array(
			'form'     => array_fill_keys( array( 'action', 'method', 'name', 'autocomplete', 'novalidate' ), true ),
			'input'    => $control + array_fill_keys( array( 'type', 'checked', 'placeholder', 'min', 'max', 'step', 'minlength', 'maxlength', 'pattern', 'inputmode' ), true ),
			'select'   => $control + array( 'multiple' => true ),
			'option'   => array_fill_keys( array( 'value', 'selected', 'disabled' ), true ),
			'textarea' => $control + array_fill_keys( array( 'rows', 'cols', 'placeholder', 'minlength', 'maxlength' ), true ),
			'button'   => $control + array( 'type' => true ),
			'label'    => array( 'for' => true ),
			'fieldset' => array( 'disabled' => true ),
			'legend'   => array(),
			'progress' => array_fill_keys( array( 'value', 'max' ), true ),
			'li'       => array( 'draggable' => true ),
		);
		foreach ( $extra as $tag => $attrs ) {
			$allowed[ $tag ] = $attrs + $common + (array) ( $allowed[ $tag ] ?? array() );
		}
		foreach ( $allowed as $tag => $attrs ) {
			if ( is_array( $attrs ) ) {
				unset( $allowed[ $tag ]['style'] );
				foreach ( array_keys( $attrs ) as $name ) {
					if ( 0 === strpos( (string) $name, 'on' ) ) {
						unset( $allowed[ $tag ][ $name ] );
					}
				}
			}
		}
		return $allowed;
	}

	/** Whether an address is a route of this site's REST API. */
	private static function is_rest_url( string $url ): bool {
		if ( '' === $url || ! function_exists( 'rest_url' ) ) {
			return false;
		}
		$root = wp_parse_url( (string) rest_url() );
		$test = wp_parse_url( $url );
		if ( ! is_array( $root ) || ! is_array( $test ) || isset( $test['user'] ) || isset( $test['pass'] ) ) {
			return false;
		}
		foreach ( array( 'scheme', 'host', 'port' ) as $part ) {
			if ( strtolower( (string) ( $root[ $part ] ?? '' ) ) !== strtolower( (string) ( $test[ $part ] ?? '' ) ) ) {
				return false;
			}
		}
		$path = (string) ( $test['path'] ?? '' );
		// No step out of the route: dot segments, encoded ones and backslashes.
		if ( 1 === preg_match( '#(\.|%2e){2}|\\\\#i', $path ) ) {
			return false;
		}
		parse_str( (string) ( $root['query'] ?? '' ), $root_query );
		if ( isset( $root_query['rest_route'] ) ) {
			// Plain permalinks: the route is a query argument of index.php.
			parse_str( (string) ( $test['query'] ?? '' ), $query );
			$route = $query['rest_route'] ?? '';
			return ( $root['path'] ?? '' ) === $path && is_string( $route ) && strlen( $route ) > 1 && '/' === $route[0] && false === strpos( $route, '..' );
		}
		$base = (string) ( $root['path'] ?? '' );
		return '' !== $base && 0 === strpos( $path, $base ) && strlen( $path ) > strlen( $base );
	}

	/** A number in the site's format. */
	private static function number( int $number ): string {
		return function_exists( 'number_format_i18n' ) ? (string) number_format_i18n( $number ) : (string) $number;
	}

	/**
	 * Hidden inputs; a list value is sent as `name[]`.
	 *
	 * @param mixed $fields name => value.
	 */
	private static function hidden_inputs( $fields ): string {
		$out = '';
		foreach ( (array) $fields as $name => $value ) {
			$field = is_array( $value ) ? $name . '[]' : (string) $name;
			foreach ( (array) $value as $one ) {
				if ( ! is_scalar( $one ) ) {
					continue;
				}
				$out .= '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( (string) $one ) . '">';
			}
		}
		return $out;
	}

	/**
	 * Attributes of one element. True prints the bare name. Names come from this class only.
	 *
	 * @param array<string,string|bool> $attrs Name => value.
	 */
	private static function render_attrs( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= true === $value ? ' ' . $name : ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return $out;
	}

	/**
	 * Render a button or link for the header action bar.
	 *
	 * @param array<string,mixed> $action Action config (`label`, `url`, `variant`, `type`, `data`).
	 */
	private static function render_action_button( array $action ): string {
		$label       = (string) ( $action['label'] ?? '' );
		$url         = (string) ( $action['url'] ?? '' );
		$raw_variant = (string) ( $action['variant'] ?? 'secondary' );
		$variant     = in_array( $raw_variant, self::BUTTON_VARIANTS, true ) ? $raw_variant : 'secondary';
		$classes     = 'mk-btn mk-btn--' . $variant;
		$data        = isset( $action['data'] ) && is_array( $action['data'] ) ? self::render_data_attrs( $action['data'] ) : '';

		if ( '' !== $url ) {
			return '<a class="' . esc_attr( $classes ) . '" href="' . esc_url( $url ) . '"' . $data . '>' . esc_html( $label ) . '</a>';
		}

		$btn_type = 'submit' === (string) ( $action['type'] ?? 'button' ) ? 'submit' : 'button';
		return '<button type="' . esc_attr( $btn_type ) . '" class="' . esc_attr( $classes ) . '"' . $data . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * Render whitelisted `data-*` attributes.
	 *
	 * @param array<string,mixed> $data Attribute map.
	 */
	private static function render_data_attrs( array $data ): string {
		$out = '';
		foreach ( $data as $key => $value ) {
			$attr = strtolower( (string) $key );
			if ( 0 !== strpos( $attr, 'data-' ) ) {
				$attr = 'data-' . $attr;
			}
			if ( 1 !== preg_match( '/^data-[a-z0-9-]+$/', $attr ) ) {
				continue;
			}
			$out .= ' ' . $attr . '="' . esc_attr( (string) $value ) . '"';
		}
		return $out;
	}

	/** Sanitize a space-separated list of CSS class names. */
	private static function sanitize_classes( string $raw ): string {
		$parts = preg_split( '/\s+/', trim( $raw ) );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		$clean = array();
		foreach ( $parts as $part ) {
			if ( 1 === preg_match( '/^[a-zA-Z0-9_-]+$/', $part ) ) {
				$clean[] = $part;
			}
		}
		return implode( ' ', $clean );
	}

	/** Validate a 3- or 6-digit hex color string. */
	private static function sanitize_hex( string $color ): string {
		$color = trim( $color );
		return 1 === preg_match( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color ) ? $color : '';
	}

	/** Resolve the winning bundled kit version string for asset cache-busting. */
	private static function kit_version( string $root ): string {
		$pool = isset( $GLOBALS['moksa_kit_pool'] ) && is_array( $GLOBALS['moksa_kit_pool'] ) ? $GLOBALS['moksa_kit_pool'] : array();
		foreach ( $pool as $entry ) {
			if ( isset( $entry['dir'], $entry['version'] ) && function_exists( 'wp_normalize_path' )
				&& wp_normalize_path( (string) $entry['dir'] ) === wp_normalize_path( $root ) ) {
				return (string) $entry['version'];
			}
		}
		return '1';
	}
}
