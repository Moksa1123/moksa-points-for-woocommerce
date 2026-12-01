<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\AdminMenu;

use Moksafopoi\ModuleRegistry;
use Moksafopoi\Support\Input;
use Moksafopoi\Support\Migration\ImportScreen;
use Moksafopoi\Support\Migration\YithSettingsMap;

defined( 'ABSPATH' ) || exit;

/**
 * Cards at the top of the points overview:
 * - "Bring over from YITH" when the previous plugin's settings are stored on this site.
 * - "Use the recommended set-up" when display and engagement extras are switched on. It lists what
 *   would be switched off, asks once more, keeps the previous values, and can put them back. It only
 *   ever touches the extras in {@see OPTIONAL}: features that move money (store credit, gift cards,
 *   cashback, referrals, transfers) or connect to other systems are never switched off from here,
 *   because their order and refund hooks must keep running.
 * Nothing changes until the store owner confirms.
 */
final class Recommended {

	/**
	 * Features a store needs to give and take points; a new install starts with only these.
	 *
	 * @var array<int,string>
	 */
	public const CORE = array( 'ledger', 'adminmenu', 'myaccount', 'spendrules', 'checkoutredeem', 'refund', 'pointsadmin' );

	/**
	 * Display and engagement extras the recommended set-up may switch off. Switching them off changes
	 * what members see, never a balance or an order.
	 *
	 * @var array<int,string>
	 */
	public const OPTIONAL = array( 'leaderboard', 'badges', 'quests', 'rewardhub', 'blocks', 'engage' );

	private const ACTION     = 'moksafopoi_recommended';
	private const BACKUP     = 'moksafopoi_recommended_backup';
	private const DISMISSED  = 'moksafopoi_recommended_dismissed';
	private const CAP        = 'manage_woocommerce';
	private const QUERY_FLAG = 'moksafopoi_recommended';

	public static function boot(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Display and engagement extras switched on now, with their names.
	 *
	 * @return array<string,string>
	 */
	public static function extras(): array {
		$out = array();
		foreach ( ( new ModuleRegistry() )->all() as $key => $class ) {
			if ( ! in_array( $key, self::OPTIONAL, true ) || 'yes' !== get_option( 'moksafopoi_' . $key . '_enabled', 'no' ) || ! class_exists( $class ) ) {
				continue;
			}
			$out[ $key ] = ( new $class() )->label();
		}
		return $out;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		self::render_notice();
		self::render_yith();
		self::render_recommended();
	}

	private static function render_notice(): void {
		$flag = Input::get( self::QUERY_FLAG );
		if ( 'applied' === $flag ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The recommended set-up is in use. The features listed were switched off; you can put them back below.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		} elseif ( 'nothing' === $flag ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Nothing was switched off: the recommended set-up is already in use, or no extras are on.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		} elseif ( 'restored' === $flag ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The features are switched back to how they were.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		}
	}

	private static function render_yith(): void {
		if ( ! YithSettingsMap::detected() || ! current_user_can( \Moksafopoi\Support\Migration\LegacyJob::CAP_A ) ) {
			return;
		}
		echo '<div class="mowp-panel mowp-panel--wide moksafopoi-yith-card"><div class="mowp-panel__head">' . esc_html__( 'Moving from YITH Points and Rewards', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<p>' . esc_html__( 'YITH points settings were found on this site. Copy its settings here, then bring over every member\'s points, tiers and history. YITH itself is only read, never changed.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . ImportScreen::PAGE ) ) . '">' . esc_html__( 'Bring over from YITH', 'moksa-points-for-woocommerce' ) . '</a></p>';
		echo '</div></div>';
	}

	private static function render_recommended(): void {
		$backup = get_option( self::BACKUP, null );
		$extras = self::extras();
		$url    = admin_url( 'admin.php?page=' . Menu::TOPLEVEL );

		if ( is_array( $backup ) && array() !== $backup ) {
			echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Recommended set-up', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
			echo '<p>' . esc_html__( 'Switched off by the recommended set-up:', 'moksa-points-for-woocommerce' ) . ' ' . esc_html( implode( ', ', array_map( 'strval', array_values( (array) get_option( self::BACKUP . '_labels', array() ) ) ) ) ) . '</p>';
			self::form( 'restore', __( 'Switch them back on', 'moksa-points-for-woocommerce' ), 'secondary' );
			echo '</div></div>';
			return;
		}
		if ( array() === $extras || 'yes' === get_option( self::DISMISSED, 'no' ) ) {
			return;
		}

		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Recommended set-up', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		if ( 'preview' !== Input::get( self::QUERY_FLAG ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of features. */
					_n( '%d display or engagement extra is switched on. Most stores start without them and add them later; points, balances, earning and checkout do not depend on them.', '%d display or engagement extras are switched on. Most stores start without them and add them later; points, balances, earning and checkout do not depend on them.', count( $extras ), 'moksa-points-for-woocommerce' ),
					count( $extras )
				)
			) . '</p>';
			echo '<p><a class="button" href="' . esc_url( add_query_arg( self::QUERY_FLAG, 'preview', $url ) ) . '">' . esc_html__( 'See what would be switched off', 'moksa-points-for-woocommerce' ) . '</a> ';
			self::form( 'dismiss', __( 'Keep them, do not show this again', 'moksa-points-for-woocommerce' ), 'link' );
			echo '</p>';
		} else {
			echo '<p>' . esc_html__( 'These display and engagement extras will be switched off. Their settings, every member\'s points, earning and checkout stay as they are, and you can switch them back on with one click.', 'moksa-points-for-woocommerce' ) . '</p><ul class="ul-disc">';
			foreach ( $extras as $label ) {
				echo '<li>' . esc_html( $label ) . '</li>';
			}
			echo '</ul>';
			self::form( 'apply', __( 'Switch these off', 'moksa-points-for-woocommerce' ), 'primary' );
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Cancel', 'moksa-points-for-woocommerce' ) . '</a>';
		}
		echo '</div></div>';
	}

	private static function form( string $do, string $label, string $kind ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( self::ACTION . '_' . $do );
		echo '<button type="submit" class="button button-' . esc_attr( $kind ) . '">' . esc_html( $label ) . '</button></form>';
	}

	public static function handle(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'moksa-points-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		check_admin_referer( self::ACTION . '_' . $do );
		$flag = '';

		if ( 'apply' === $do ) {
			$extras = self::extras();
			$flag   = 'nothing';
			// An earlier switch-off that has not been undone keeps its backup; a second one would
			// overwrite it and lose the way back.
			if ( array() !== $extras && null === get_option( self::BACKUP, null ) ) {
				$backup = array();
				foreach ( array_keys( $extras ) as $key ) {
					$backup[ $key ] = (string) get_option( 'moksafopoi_' . $key . '_enabled', 'no' );
				}
				update_option( self::BACKUP, $backup, false );
				update_option( self::BACKUP . '_labels', $extras, false );
				foreach ( array_keys( $extras ) as $key ) {
					update_option( 'moksafopoi_' . $key . '_enabled', 'no' );
				}
				$flag = 'applied';
			}
		} elseif ( 'restore' === $do ) {
			$backup = get_option( self::BACKUP, null );
			if ( is_array( $backup ) ) {
				foreach ( $backup as $key => $value ) {
					$key = sanitize_key( (string) $key );
					if ( in_array( $key, self::OPTIONAL, true ) && in_array( $value, array( 'yes', 'no' ), true ) ) {
						update_option( 'moksafopoi_' . $key . '_enabled', $value );
					}
				}
			}
			delete_option( self::BACKUP );
			delete_option( self::BACKUP . '_labels' );
			$flag = 'restored';
		} elseif ( 'dismiss' === $do ) {
			update_option( self::DISMISSED, 'yes', false );
		}

		wp_safe_redirect( add_query_arg( self::QUERY_FLAG, $flag, admin_url( 'admin.php?page=' . Menu::TOPLEVEL ) ) );
		exit;
	}
}
