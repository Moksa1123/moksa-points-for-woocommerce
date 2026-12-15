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
		$json  = (string) wp_json_encode( $rules, JSON_UNESCAPED_SLASHES );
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
