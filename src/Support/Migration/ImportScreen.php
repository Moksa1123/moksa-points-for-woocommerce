<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

use Moksafopoi\Support\RedirectNotice;
use Moksafopoi\Support\Tiers;

defined( 'ABSPATH' ) || exit;

/**
 * 工具 → 從舊點數系統匯入. Preview, import, reconcile, download the reconciliation, undo.
 *
 * Every action needs both manage_options and manage_woocommerce, its own nonce, and (for import and
 * undo) a ticked "I have a backup" box plus a typed confirmation word. Import must name the preview it
 * follows. Nothing here writes to the previous system.
 */
final class ImportScreen {

	public const PAGE   = 'moksafopoi-legacy-import';
	public const ACTION = 'moksafopoi_legacy';

	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 30 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'styles' ) );
	}

	/** The shared Moksa admin look, on this screen only. */
	public static function styles(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::PAGE ) ) {
			wp_add_inline_style( 'common', \Moksa\Kit\SettingsUi::css() . '.moksafopoi-import-level-img{width:24px;height:24px;object-fit:contain;vertical-align:middle}' );
		}
	}

	/**
	 * Whether the previous plugin's settings are stored on this site (see YithSettingsMap::detected()).
	 * The three names are read in one query.
	 */
	public static function yith_detected(): bool {
		$names = array( 'ywpar_earn_points_conversion_rate', 'ywpar_rewards_conversion_rate', 'ywpar_enable_points_upon_sales' );
		wp_prime_option_caches( $names );
		foreach ( $names as $name ) {
			if ( null !== get_option( $name, null ) ) {
				return true;
			}
		}
		return false;
	}

	public static function menu(): void {
		add_submenu_page(
			\Moksafopoi\Support\AdminNav::parent(),
			__( 'Import points from another plugin', 'moksa-points-for-woocommerce' ),
			self::yith_detected() ? __( 'Import from YITH', 'moksa-points-for-woocommerce' ) : __( 'Import points', 'moksa-points-for-woocommerce' ),
			// LegacyJob::CAP_A, written out so building the menu does not load the import job.
			'manage_options',
			self::PAGE,
			array( self::class, 'render' ),
			40
		);
	}

	private static function allowed(): bool {
		return current_user_can( LegacyJob::CAP_A ) && current_user_can( LegacyJob::CAP_B );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	/* ------------------------------------------------------------------ handle */

	public static function handle(): void {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-points-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( (string) $_POST['do'] ) ) : '';
		check_admin_referer( self::ACTION . '_' . $do );
		$user_id = get_current_user_id();
		$notice  = 'ok';

		switch ( $do ) {
			case 'settings':
				$prefix = isset( $_POST['ref_prefix'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['ref_prefix'] ) ) : '';
				$tz     = isset( $_POST['dates_tz'] ) && 'utc' === sanitize_key( wp_unslash( (string) $_POST['dates_tz'] ) ) ? 'utc' : 'site';
				update_option( LegacyImporter::OPT_REF_PREFIX, mb_substr( $prefix, 0, 40 ), false );
				update_option( LegacyImporter::OPT_DATES_TZ, $tz, false );
				$key_fields = array(
					'earned_keys'   => LegacyOrders::OPT_EARNED_KEYS,
					'redeemed_keys' => LegacyOrders::OPT_REDEEMED_KEYS,
				);
				foreach ( $key_fields as $field => $option ) {
					$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) ) : '';
					update_option( $option, (string) preg_replace( '/[^A-Za-z0-9_,\- ]/', '', $value ), false );
				}
				break;
			case 'dry':
			case 'reconcile':
				$res    = LegacyJob::start( $do, $user_id );
				$notice = is_wp_error( $res ) ? $res->get_error_code() : 'started';
				break;
			case 'apply':
			case 'undo':
				$word     = 'apply' === $do ? 'IMPORT' : 'UNDO';
				$typed    = isset( $_POST['confirm_word'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['confirm_word'] ) ) : '';
				$backup   = ! empty( $_POST['backup_done'] );
				$after    = isset( $_POST['after_dry'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['after_dry'] ) ) : '';
				if ( ! $backup || $word !== $typed ) {
					$notice = 'confirm';
					break;
				}
				$res    = LegacyJob::start( $do, $user_id, $after );
				$notice = is_wp_error( $res ) ? $res->get_error_code() : 'started';
				break;
			case 'looks':
				$res = LegacyJob::importer()->copy_level_looks();
				wp_safe_redirect(
					RedirectNotice::url(
						array(
							'moksafopoi_legacy' => 'looks',
							'moksafopoi_looks'  => (int) $res['copied'] . '-' . (int) $res['missing'],
						),
						self::url()
					)
				);
				exit;
			case 'yith_settings':
				$keys = isset( $_POST['yith_keys'] ) && is_array( $_POST['yith_keys'] )
					? array_map( 'sanitize_key', wp_unslash( (array) $_POST['yith_keys'] ) )
					: array();
				$res    = YithSettingsMap::apply( $keys );
				$notice = $res['ok'] ? 'yith_applied' : 'yith_none';
				wp_safe_redirect(
					RedirectNotice::url(
						array(
							'moksafopoi_legacy' => $notice,
							'moksafopoi_looks'  => (int) $res['applied'] . '-0',
						),
						self::url()
					)
				);
				exit;
			case 'yith_restore':
				$res    = YithSettingsMap::restore();
				$notice = $res['ok'] ? 'yith_restored' : 'yith_restore_failed';
				break;
			case 'step':
				LegacyJob::run_page();
				break;
			case 'cancel':
				LegacyJob::cancel( $user_id );
				break;
			case 'csv':
				self::stream_csv();
				exit;
			default:
				$notice = 'unknown';
		}
		wp_safe_redirect( RedirectNotice::url( array( 'moksafopoi_legacy' => $notice ), self::url() ) );
		exit;
	}

	/** Reconciliation for every member with data in the previous system, streamed as CSV. */
	private static function stream_csv(): void {
		$importer = LegacyJob::importer();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="moksafopoi-import-reconcile-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false ) . '.csv"' );
		// 直接串流到回應（php://output），不是寫檔。
		$out = new \SplFileObject( 'php://output', 'w' );
		$out->fwrite( "\xEF\xBB\xBF" );
		$out->fputcsv( array( 'user_id', 'email', 'legacy_balance', 'balance', 'balance_diff', 'legacy_lifetime', 'tier_basis', 'tier_diff', 'legacy_level', 'tier', 'legacy_history', 'history', 'status' ) );
		$page = 1;
		do {
			$ids = array_map(
				'intval',
				(array) get_users(
					array(
						'blog_id'     => 0,
						'fields'      => 'ID',
						'number'      => 200,
						'paged'       => $page,
						'orderby'     => 'ID',
						'order'       => 'ASC',
						'count_total' => false,
					)
				)
			);
			update_meta_cache( 'user', $ids );
			foreach ( $ids as $user_id ) {
				$plan = $importer->plan( $user_id );
				if ( ! empty( $plan['skip'] ) ) {
					continue;
				}
				$r    = $importer->reconcile( $user_id, $plan );
				$user = get_userdata( $user_id );
				$out->fputcsv(
					array(
						$user_id,
						self::cell( $user instanceof \WP_User ? $user->user_email : '' ),
						$r['legacy_balance'],
						$r['balance'],
						$r['balance_diff'],
						$r['legacy_collected'],
						$r['tier_basis'],
						$r['tier_diff'],
						self::cell( $r['legacy_level'] ),
						self::cell( $r['tier'] ),
						$r['legacy_history'],
						$r['history'],
						$r['status'],
					)
				);
			}
			++$page;
			$more = 200 === count( $ids );
		} while ( $more );
		$out = null;
	}

	/** A spreadsheet must not run a cell as a formula. */
	private static function cell( string $value ): string {
		return '' !== $value && false !== strpos( '=+-@', $value[0] ) ? "'" . $value : $value;
	}

	/* ------------------------------------------------------------------ render */

	public static function render(): void {
		if ( ! self::allowed() ) {
			echo '<div class="wrap"><p>' . esc_html__( 'You need both the administrator and the shop manager rights to import points.', 'moksa-points-for-woocommerce' ) . '</p></div>';
			return;
		}
		$importer = LegacyJob::importer();
		$source   = $importer->source();
		$job      = LegacyJob::current();
		$dry      = get_option( LegacyJob::LAST_DRY, array() );
		$dry      = is_array( $dry ) ? $dry : array();

		echo '<div class="wrap"><div class="mowp-shell" data-ns="moksa-points-for-woocommerce">';
		echo '<div class="mowp-intro"><h1>' . esc_html__( 'Import points from another plugin', 'moksa-points-for-woocommerce' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Brings every member\'s balance (with expiry dates), lifetime total for tiers, bonuses already paid and history over from the previous points plugin. The previous plugin is only read, never changed. Every step can be run again without booking anything twice.', 'moksa-points-for-woocommerce' ) . '</p></div>';

		self::notice();

		// Source.
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Previous plugin', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<p><strong>' . esc_html( $source->label() ) . '</strong> — ';
		echo $source->available()
			? esc_html__( 'active, can be read.', 'moksa-points-for-woocommerce' )
			: esc_html__( 'its points cannot be read right now. Importing members\' points needs YITH Points and Rewards Premium active; its settings can still be copied below, and undo and the reconciliation of what was already imported still work.', 'moksa-points-for-woocommerce' );
		echo '</p>';
		$days = $source->available() ? $source->expiry_days() : 0;
		if ( $days > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days. */
					__( 'Points there expire after %d days: each unexpired earning is brought over with its own expiry date. Set this plugin\'s own expiry to match before switching.', 'moksa-points-for-woocommerce' ),
					$days
				)
			) . '</p>';
		}
		self::render_settings();
		echo '</div></div>';

		// Settings are copied from the options the previous plugin left behind, so this works while
		// it is inactive too; points and tiers need its code to read them.
		if ( $source instanceof YithSource && YithSettingsMap::detected() ) {
			self::render_yith_settings();
		}
		if ( $source->available() ) {
			self::render_levels( $importer );
			if ( ! $source instanceof YithSource ) {
				self::render_settings_summary( $source );
			}
		}

		self::render_review();
		self::render_job( $job );
		self::render_actions( $job, $dry );

		echo '</div></div>';
	}

	private static function notice(): void {
		$code = sanitize_key( (string) RedirectNotice::get( 'moksafopoi_legacy' ) );
		$map  = array(
			'ok'                         => __( 'Saved.', 'moksa-points-for-woocommerce' ),
			'started'                    => __( 'Started. It runs in the background; this page shows the progress.', 'moksa-points-for-woocommerce' ),
			'confirm'                    => __( 'Not started: tick the backup box and type the confirmation word exactly.', 'moksa-points-for-woocommerce' ),
			'moksafopoi_legacy_busy'     => __( 'Another import step is already running.', 'moksa-points-for-woocommerce' ),
			'moksafopoi_legacy_dry'      => __( 'Run a fresh preview first; the import must follow the preview you checked.', 'moksa-points-for-woocommerce' ),
			'moksafopoi_legacy_dry_old'  => __( 'The preview is more than an hour old. Run it again before importing.', 'moksa-points-for-woocommerce' ),
			'moksafopoi_legacy_source'   => __( 'The previous points plugin must be active while importing.', 'moksa-points-for-woocommerce' ),
			'moksafopoi_legacy_cap'      => __( 'You are not allowed to run the import.', 'moksa-points-for-woocommerce' ),
			'yith_none'                  => __( 'Nothing was copied: no ticked setting had a value to copy.', 'moksa-points-for-woocommerce' ),
			'yith_restored'              => __( 'The settings changed by the last copy are back to their previous values.', 'moksa-points-for-woocommerce' ),
			'yith_restore_failed'        => __( 'Some settings could not be put back; the saved values are kept so you can try again or set them by hand.', 'moksa-points-for-woocommerce' ),
		);
		if ( isset( $map[ $code ] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $map[ $code ] ) . '</p></div>';
		}
		if ( 'looks' === $code ) {
			$parts = array_map( 'intval', explode( '-', (string) RedirectNotice::get( 'moksafopoi_looks' ) . '-0' ) );
			echo '<div class="notice notice-info"><p>' . esc_html(
				sprintf(
					/* translators: 1: number of tiers updated, 2: number of pictures not found in the media library. */
					__( 'Tier pictures and colours copied to %1$d tier(s). Pictures not found in this site\'s media library: %2$d (choose those by hand in Settings).', 'moksa-points-for-woocommerce' ),
					$parts[0] ?? 0,
					$parts[1] ?? 0
				)
			) . '</p></div>';
		}
		if ( 'yith_applied' === $code ) {
			$parts = array_map( 'intval', explode( '-', (string) RedirectNotice::get( 'moksafopoi_looks' ) . '-0' ) );
			echo '<div class="notice notice-success"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of settings changed. */
					__( 'Settings copied: %d changed. Their previous values were saved and can be put back below.', 'moksa-points-for-woocommerce' ),
					$parts[0] ?? 0
				)
			) . '</p></div>';
		}
	}

	private static function form_open( string $do ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 8px 0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( self::ACTION . '_' . $do );
	}

	private static function render_settings(): void {
		self::form_open( 'settings' );
		$prefix = (string) get_option( LegacyImporter::OPT_REF_PREFIX, '' );
		$tz     = (string) get_option( LegacyImporter::OPT_DATES_TZ, 'site' );
		echo '<p><label>' . esc_html__( 'Store-system reference prefix in the previous plugin\'s entries', 'moksa-points-for-woocommerce' ) . '<br>';
		echo '<input type="text" name="ref_prefix" value="' . esc_attr( $prefix ) . '" maxlength="40" class="regular-text"></label><br>';
		echo '<span class="description">' . esc_html__( 'When an ERP or POS booked points there with its own reference, the text after this prefix is recorded as already booked, so the same reference is never booked again here. Leave empty when nothing booked points from outside.', 'moksa-points-for-woocommerce' ) . '</span></p>';
		echo '<p><label>' . esc_html__( 'Dates in the previous plugin are stored in', 'moksa-points-for-woocommerce' ) . ' ';
		echo '<select name="dates_tz"><option value="site"' . selected( 'site', $tz, false ) . '>' . esc_html__( 'the site\'s time zone', 'moksa-points-for-woocommerce' ) . '</option>';
		echo '<option value="utc"' . selected( 'utc', $tz, false ) . '>UTC</option></select></label></p>';
		echo '<p><label>' . esc_html__( 'Order meta keys holding the points the previous plugin paid on an order', 'moksa-points-for-woocommerce' ) . '<br>';
		echo '<input type="text" name="earned_keys" class="regular-text" value="' . esc_attr( (string) get_option( LegacyOrders::OPT_EARNED_KEYS, LegacyOrders::DEFAULT_EARNED ) ) . '"></label><br>';
		echo '<label>' . esc_html__( 'Order meta keys holding the points a customer spent on an order there', 'moksa-points-for-woocommerce' ) . '<br>';
		echo '<input type="text" name="redeemed_keys" class="regular-text" value="' . esc_attr( (string) get_option( LegacyOrders::OPT_REDEEMED_KEYS, LegacyOrders::DEFAULT_REDEEMED ) ) . '"></label><br>';
		echo '<span class="description">' . esc_html__( 'For orders created before the import: one already paid there earns nothing here, and a refund takes back what was paid there and gives back what was spent there. Only list keys the previous points plugin itself wrote.', 'moksa-points-for-woocommerce' ) . '</span></p>';
		$at = LegacyOrders::switch_at();
		if ( $at > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time. */
					__( 'Switch time: %s. Orders created before it are treated as the previous plugin\'s.', 'moksa-points-for-woocommerce' ),
					wp_date( 'Y-m-d H:i', $at )
				)
			) . '</p>';
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save', 'moksa-points-for-woocommerce' ) . '</button></p></form>';
	}

	/** Orders whose points nobody could settle automatically; shown only when there are some. */
	private static function render_review(): void {
		$rows = array();
		foreach ( LegacyOrders::review() as $order_id => $reason ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$rows[] = array( $order, $reason );
			}
		}
		if ( array() === $rows ) {
			return;
		}
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Orders to check by hand', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<p class="description">' . esc_html__( 'These orders are from before the switch, and it is not clear whether the previous plugin already dealt with their points. No points were given for them. Check each one and add points by hand if they are due. An order stays on this list after you add the points.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Order', 'moksa-points-for-woocommerce' ) . '</th><th>' . esc_html__( 'Reason', 'moksa-points-for-woocommerce' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as list( $order, $reason ) ) {
			echo '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td><td>' . esc_html( LegacyOrders::reason_label( $reason ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private static function render_levels( LegacyImporter $importer ): void {
		$map = $importer->level_map();
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Tiers', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<p class="description">' . esc_html__( 'Tiers are matched by the lifetime points they need. A tier with no match here means its bonuses already paid cannot be recorded: add a tier with the same threshold in Settings first.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:720px"><thead><tr><th>' . esc_html__( 'Previous tier', 'moksa-points-for-woocommerce' ) . '</th><th>' . esc_html__( 'Lifetime points', 'moksa-points-for-woocommerce' ) . '</th><th>' . esc_html__( 'Bonus', 'moksa-points-for-woocommerce' ) . '</th><th>' . esc_html__( 'Matched tier here', 'moksa-points-for-woocommerce' ) . '</th><th>' . esc_html__( 'Picture / colour', 'moksa-points-for-woocommerce' ) . '</th></tr></thead><tbody>';
		$labels = array();
		foreach ( Tiers::ladder() as $tier ) {
			$labels[ (string) $tier['key'] ] = (string) $tier['label'];
		}
		foreach ( $importer->source()->levels() as $level ) {
			$key = $map[ (int) $level['id'] ] ?? '';
			echo '<tr><td>' . esc_html( (string) $level['label'] ) . '</td><td>' . esc_html( number_format_i18n( (int) $level['threshold'] ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $level['reward'] ) ) . '</td><td>'
				. ( '' !== $key ? esc_html( $labels[ $key ] ?? $key ) : '<strong>' . esc_html__( 'No match', 'moksa-points-for-woocommerce' ) . '</strong>' ) . '</td><td>';
			$image = (int) ( $level['image_id'] ?? 0 );
			if ( $image > 0 ) {
				echo wp_kses_post( \Moksafopoi\Support\ImageField::html( $image, (string) $level['label'], 'moksafopoi-import-level-img' ) );
			} elseif ( ! empty( $level['image_set'] ) ) {
				echo esc_html__( 'Not in this site\'s media library', 'moksa-points-for-woocommerce' );
			}
			$color = \Moksafopoi\Support\ImageField::color( $level['color'] ?? '' );
			if ( '' !== $color ) {
				echo ' <span style="' . esc_attr( 'display:inline-block;width:14px;height:14px;border-radius:3px;vertical-align:middle;background:' . $color ) . '"></span> <code>' . esc_html( $color ) . '</code>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::form_open( 'looks' );
		echo '<p><button type="submit" class="button">' . esc_html__( 'Copy tier pictures and colours', 'moksa-points-for-woocommerce' ) . '</button> ';
		echo '<span class="description">' . esc_html__( 'Fills only the matched tiers that have no picture or colour yet. Save the tier ladder in Settings first.', 'moksa-points-for-woocommerce' ) . '</span></p></form>';
		echo '</div></div>';
	}

	/** Side-by-side table of the previous plugin's settings and the values they would become here. */
	private static function render_yith_settings(): void {
		$rows  = YithSettingsMap::rows();
		$found = array_filter(
			$rows,
			static function ( array $row ): bool {
				return '' !== $row['from'];
			}
		);
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Copy settings from the previous plugin', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		if ( array() === $found ) {
			echo '<p>' . esc_html__( 'No settings from the previous plugin were found on this site, so there is nothing to copy.', 'moksa-points-for-woocommerce' ) . '</p></div></div>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Tick the settings to copy. The previous value of each copied setting is saved and can be put back with one click; other settings are not touched. Rows without a box cannot be copied; set them by hand.', 'moksa-points-for-woocommerce' ) . '</p>';
		self::form_open( 'yith_settings' );
		echo '<table class="widefat striped" style="max-width:1100px"><thead><tr>';
		echo '<td class="check-column"></td>';
		echo '<th>' . esc_html__( 'Setting', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Previous plugin', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Current value here', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Will become', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '<th>' . esc_html__( 'Note', 'moksa-points-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$can     = '' !== $row['key'] && null !== $row['value'];
			$value   = $can ? (string) $row['value'] : '';
			$same    = $can && $value === $row['current'];
			$from    = mb_strlen( $row['from'] ) > 80 ? mb_substr( $row['from'], 0, 80 ) . '…' : $row['from'];
			echo '<tr>';
			echo '<th scope="row" class="check-column">';
			if ( $can ) {
				echo '<input type="checkbox" name="yith_keys[]" value="' . esc_attr( $row['key'] ) . '"' . checked( ! $same, true, false ) . '>';
			}
			echo '</th>';
			echo '<td>' . esc_html( $row['label'] ) . '</td>';
			echo '<td><code>' . esc_html( $from ) . '</code></td>';
			echo '<td>' . ( '' === $row['current'] ? '—' : '<code>' . esc_html( $row['current'] ) . '</code>' ) . '</td>';
			echo '<td>' . ( $can ? '<code>' . esc_html( $value ) . '</code>' : '—' ) . '</td>';
			echo '<td>' . esc_html( $same ? __( 'Already the same.', 'moksa-points-for-woocommerce' ) : $row['note'] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table><p>';
		submit_button( __( 'Copy the ticked settings', 'moksa-points-for-woocommerce' ), 'primary', 'submit', false );
		echo '</p></form>';
		if ( YithSettingsMap::has_backup() ) {
			self::form_open( 'yith_restore' );
			submit_button( __( 'Put back the values the last copy changed', 'moksa-points-for-woocommerce' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '</div></div>';
	}

	private static function render_settings_summary( LegacySource $source ): void {
		$summary = $source->settings_summary();
		if ( array() === $summary ) {
			return;
		}
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Previous plugin\'s settings (set the matching ones here by hand)', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<table class="widefat striped" style="max-width:720px"><tbody>';
		foreach ( $summary as $label => $value ) {
			echo '<tr><th style="width:40%">' . esc_html( (string) $label ) . '</th><td><code>' . esc_html( (string) $value ) . '</code></td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	/** @param array<string,mixed>|null $job */
	private static function render_job( ?array $job ): void {
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Last step', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		if ( null === $job ) {
			echo '<p>' . esc_html__( 'Nothing has run yet.', 'moksa-points-for-woocommerce' ) . '</p></div></div>';
			return;
		}
		$modes  = array(
			'dry'       => __( 'Preview', 'moksa-points-for-woocommerce' ),
			'apply'     => __( 'Import', 'moksa-points-for-woocommerce' ),
			'undo'      => __( 'Undo', 'moksa-points-for-woocommerce' ),
			'reconcile' => __( 'Reconcile', 'moksa-points-for-woocommerce' ),
		);
		$states = array(
			'running'  => __( 'running', 'moksa-points-for-woocommerce' ),
			'done'     => __( 'finished', 'moksa-points-for-woocommerce' ),
			'stopped'  => __( 'stopped', 'moksa-points-for-woocommerce' ),
			'mismatch' => __( 'finished, but the totals differ from the preview — check the reconciliation', 'moksa-points-for-woocommerce' ),
		);
		$t = (array) $job['totals'];
		echo '<p><strong>' . esc_html( $modes[ (string) $job['mode'] ] ?? '' ) . '</strong>：' . esc_html( $states[ (string) $job['state'] ] ?? (string) $job['state'] );
		if ( 'running' === $job['state'] ) {
			/* translators: %d: page number. */
			echo ' — ' . esc_html( sprintf( __( 'batch %d', 'moksa-points-for-woocommerce' ), (int) $job['page'] ) );
		}
		echo '</p>';
		$rows = array(
			__( 'Members with data', 'moksa-points-for-woocommerce' )                  => (int) ( $t['members'] ?? 0 ),
			__( 'Members with a balance', 'moksa-points-for-woocommerce' )             => (int) ( $t['with_balance'] ?? 0 ),
			__( 'Total balance', 'moksa-points-for-woocommerce' )                      => (int) ( $t['balance'] ?? 0 ),
			__( 'Total lifetime points', 'moksa-points-for-woocommerce' )              => (int) ( $t['collected'] ?? 0 ),
			__( 'History entries', 'moksa-points-for-woocommerce' )                    => (int) ( $t['history'] ?? 0 ),
			__( 'Ledger rows planned', 'moksa-points-for-woocommerce' )                => (int) ( $t['rows'] ?? 0 ),
			__( 'Ledger rows written', 'moksa-points-for-woocommerce' )                => (int) ( $t['written'] ?? 0 ),
			__( '"Already paid / booked" records', 'moksa-points-for-woocommerce' )    => (int) ( $t['markers'] ?? 0 ),
			__( 'References differing only by case or spaces', 'moksa-points-for-woocommerce' ) => (int) ( $t['near_dupes'] ?? 0 ),
			__( 'Members that do not match', 'moksa-points-for-woocommerce' )          => (int) ( $t['mismatched'] ?? 0 ),
		);
		echo '<table class="widefat striped" style="max-width:520px"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th>' . esc_html( (string) $label ) . '</th><td>' . esc_html( number_format_i18n( $value ) ) . '</td></tr>';
		}
		foreach ( (array) ( $t['flags'] ?? array() ) as $flag => $count ) {
			echo '<tr><th>' . esc_html( self::flag_label( (string) $flag ) ) . '</th><td>' . esc_html( number_format_i18n( (int) $count ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$flags = (array) ( $job['flags'] ?? array() );
		if ( array() !== $flags ) {
			echo '<details style="margin-top:8px"><summary>' . esc_html__( 'Members to look at', 'moksa-points-for-woocommerce' ) . '</summary><ul>';
			foreach ( array_slice( $flags, 0, 200 ) as $f ) {
				echo '<li>#' . esc_html( (string) (int) $f[0] ) . ' — ' . esc_html( self::flag_label( (string) $f[1] ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</div></div>';
	}

	private static function flag_label( string $flag ): string {
		$base   = (string) strtok( $flag, ':' );
		$labels = array(
			'out_of_range'           => __( 'Figure out of range (capped)', 'moksa-points-for-woocommerce' ),
			'balance_not_in_history' => __( 'Part of the balance is not explained by the history (brought over without an expiry date)', 'moksa-points-for-woocommerce' ),
			'lifetime_below_balance' => __( 'Lifetime total is lower than the balance', 'moksa-points-for-woocommerce' ),
			'negative_balance'       => __( 'Negative balance', 'moksa-points-for-woocommerce' ),
			'level_unmapped'         => __( 'A tier reached there has no matching tier here', 'moksa-points-for-woocommerce' ),
			'reference_too_long'     => __( 'Store-system reference longer than 60 characters (not recorded)', 'moksa-points-for-woocommerce' ),
			'apply_busy'             => __( 'Member was busy; run the import again', 'moksa-points-for-woocommerce' ),
			'undo_busy'              => __( 'Member was busy; run the undo again', 'moksa-points-for-woocommerce' ),
			'reconcile_balance_diff' => __( 'Balance differs', 'moksa-points-for-woocommerce' ),
			'reconcile_tier_diff'    => __( 'Lifetime total differs', 'moksa-points-for-woocommerce' ),
			'reconcile_history_diff' => __( 'History count differs', 'moksa-points-for-woocommerce' ),
			'reconcile_not_imported' => __( 'Not imported yet', 'moksa-points-for-woocommerce' ),
		);
		return $labels[ $base ] ?? $flag;
	}

	/**
	 * @param array<string,mixed>|null $job
	 * @param array<string,mixed>      $dry
	 */
	private static function render_actions( ?array $job, array $dry ): void {
		$running = null !== $job && 'running' === $job['state'];
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Steps', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';

		if ( $running ) {
			echo '<p>' . esc_html__( 'A step is running. It continues on its own; you can also push the next batch now.', 'moksa-points-for-woocommerce' ) . '</p>';
			self::form_open( 'step' );
			echo '<button type="submit" class="button">' . esc_html__( 'Run next batch now', 'moksa-points-for-woocommerce' ) . '</button></form>';
			self::form_open( 'cancel' );
			echo '<button type="submit" class="button">' . esc_html__( 'Stop', 'moksa-points-for-woocommerce' ) . '</button></form>';
			echo '<p><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Refresh', 'moksa-points-for-woocommerce' ) . '</a></p>';
			echo '</div></div>';
			return;
		}

		echo '<h3>1. ' . esc_html__( 'Preview', 'moksa-points-for-woocommerce' ) . '</h3><p class="description">' . esc_html__( 'Reads everything and shows what would be written. Writes nothing.', 'moksa-points-for-woocommerce' ) . '</p>';
		self::form_open( 'dry' );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Run preview', 'moksa-points-for-woocommerce' ) . '</button></form>';

		echo '<h3>2. ' . esc_html__( 'Import', 'moksa-points-for-woocommerce' ) . '</h3>';
		$dry_ok = 'done' === ( $dry['state'] ?? '' ) && time() - (int) ( $dry['finished'] ?? 0 ) <= HOUR_IN_SECONDS;
		if ( ! $dry_ok ) {
			echo '<p class="description">' . esc_html__( 'Available for one hour after a finished preview.', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'While it runs, the store-system API answers "busy" and checkout redemption is paused. Stop the other plugin\'s earning and redemption first so its figures do not move.', 'moksa-points-for-woocommerce' ) . '</p>';
			self::form_open( 'apply' );
			echo '<input type="hidden" name="after_dry" value="' . esc_attr( (string) $dry['id'] ) . '">';
			echo '<label><input type="checkbox" name="backup_done" value="1"> ' . esc_html__( 'I have a fresh backup of the database', 'moksa-points-for-woocommerce' ) . '</label><br>';
			echo '<label>' . esc_html__( 'Type IMPORT to confirm', 'moksa-points-for-woocommerce' ) . ' <input type="text" name="confirm_word" autocomplete="off"></label> ';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Import', 'moksa-points-for-woocommerce' ) . '</button></form>';
		}

		echo '<h3>3. ' . esc_html__( 'Reconcile', 'moksa-points-for-woocommerce' ) . '</h3><p class="description">' . esc_html__( 'Compares every member\'s balance, lifetime total and history count in both plugins. Run it after importing and daily after switching.', 'moksa-points-for-woocommerce' ) . '</p>';
		self::form_open( 'reconcile' );
		echo '<button type="submit" class="button">' . esc_html__( 'Run reconciliation', 'moksa-points-for-woocommerce' ) . '</button></form>';
		self::form_open( 'csv' );
		echo '<button type="submit" class="button">' . esc_html__( 'Download reconciliation (CSV)', 'moksa-points-for-woocommerce' ) . '</button></form>';

		echo '<h3>4. ' . esc_html__( 'Undo', 'moksa-points-for-woocommerce' ) . '</h3><p class="description">' . esc_html__( 'Removes only what the import wrote (balance rows, records of bonuses already paid, the history). Points earned or spent here afterwards stay.', 'moksa-points-for-woocommerce' ) . '</p>';
		self::form_open( 'undo' );
		echo '<label><input type="checkbox" name="backup_done" value="1"> ' . esc_html__( 'I have a fresh backup of the database', 'moksa-points-for-woocommerce' ) . '</label><br>';
		echo '<label>' . esc_html__( 'Type UNDO to confirm', 'moksa-points-for-woocommerce' ) . ' <input type="text" name="confirm_word" autocomplete="off"></label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Undo import', 'moksa-points-for-woocommerce' ) . '</button></form>';

		echo '</div></div>';
	}

	private function __construct() {}
}
