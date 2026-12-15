<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The "Points API" role: a user for an ERP / POS that may read points and, separately, add or deduct
 * them through the store-system API, and nothing else (no admin screens, no orders, no customers).
 * Give that user an application password instead of using a shop manager's account.
 *
 * Created on the first load after install or update (and again whenever this version is newer than the one
 * that last set it up); removed
 * on uninstall. Only this plugin's own role and capabilities are touched.
 */
final class ApiRole {

	public const ROLE    = 'moksafopoi_points_api';
	private const OPTION = 'moksafopoi_api_role_version';
	private const VERSION = '2';

	public static function register(): void {
		// On every load, not only in the admin: after an automatic update the API may be used before anyone
		// opens wp-admin. The check is one autoloaded option.
		add_action( 'init', array( self::class, 'maybe_install' ), 5 );
	}

	/** The role is installed at its current version. */
	public static function is_current(): bool {
		return self::VERSION === (string) get_option( self::OPTION, '' );
	}

	public static function maybe_install(): void {
		if ( self::VERSION === (string) get_option( self::OPTION, '' ) ) {
			return;
		}
		self::install();
	}

	public static function install(): void {
		$caps = array(
			Connectors::CAP_READ   => true,
			Connectors::CAP_WRITE  => true,
			Connectors::CAP_LOOKUP => true,
		);
		if ( null === get_role( self::ROLE ) ) {
			add_role( self::ROLE, __( 'Points API (store system)', 'moksa-points-for-woocommerce' ), $caps );
		} else {
			$role = get_role( self::ROLE );
			foreach ( $caps as $cap => $grant ) {
				$role->add_cap( $cap, $grant );
			}
		}
		update_option( self::OPTION, self::VERSION, true );
	}

	/** Uninstall: remove the role (its users fall back to no role) and the version flag. */
	public static function uninstall(): void {
		remove_role( self::ROLE );
		delete_option( self::OPTION );
	}

	private function __construct() {}
}
