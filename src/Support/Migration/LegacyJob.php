<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Runs an import step over every member in the background, PAGE members per run.
 *
 * Modes: `dry` (plan only, totals and flags), `apply` (write), `undo` (remove what the import wrote),
 * `reconcile` (compare). One job at a time for the whole site: starting takes a lock with
 * WP_Upgrader::create_lock() (an atomic insert, so two admins pressing the button together cannot both
 * start). While an apply or undo job runs, the site is frozen: the store-system API answers "busy" and
 * checkout redemption is paused, so no other write lands in the middle.
 *
 * An apply job must name the dry run it follows and, when it ends, its totals must equal that dry run's;
 * a difference (the other system changed in between) is reported and the job is marked as mismatched.
 * Each cron run re-checks that the admin who started the job still has the rights to run it.
 */
final class LegacyJob {

	public const OPTION         = 'moksafopoi_legacy_job';
	public const LAST_DRY       = 'moksafopoi_legacy_last_dry';
	public const FREEZE         = 'moksafopoi_legacy_freeze';
	public const CRON_HOOK      = 'moksafopoi_legacy_job_page';
	public const CAP_A          = 'manage_options';
	public const CAP_B          = 'manage_woocommerce';
	private const LOCK          = 'moksafopoi_legacy_job';
	private const PAGE_LOCK     = 'moksafopoi_legacy_page';
	private const PAGE_LOCK_TTL = 120;
	private const PAGE          = 50;
	private const MAX_FLAG      = 500;

	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run_page' ) );
	}

	public static function can_run( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, self::CAP_A ) && user_can( $user_id, self::CAP_B );
	}

	public static function frozen(): bool {
		return 'yes' === get_option( self::FREEZE, 'no' );
	}

	/**
	 * The current or last job.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function current(): ?array {
		$job = get_option( self::OPTION, null );
		return is_array( $job ) ? $job : null;
	}

	/** The source the importer reads (filterable so another previous system can be added). */
	public static function importer(): LegacyImporter {
		/**
		 * The previous points system to import from.
		 *
		 * @param LegacySource $source Default YITH Points and Rewards.
		 */
		$source = apply_filters( 'moksafopoi_legacy_source', new YithSource() );
		return new LegacyImporter( $source instanceof LegacySource ? $source : new YithSource() );
	}

	/**
	 * Start a job.
	 *
	 * @return true|\WP_Error
	 */
	public static function start( string $mode, int $user_id, string $after_dry = '' ) {
		if ( ! in_array( $mode, array( 'dry', 'apply', 'undo', 'reconcile' ), true ) ) {
			return new \WP_Error( 'moksafopoi_legacy_mode', __( 'Unknown import step.', 'moksa-points-for-woocommerce' ) );
		}
		if ( ! self::can_run( $user_id ) ) {
			return new \WP_Error( 'moksafopoi_legacy_cap', __( 'You are not allowed to run the import.', 'moksa-points-for-woocommerce' ) );
		}
		$importer = self::importer();
		if ( in_array( $mode, array( 'dry', 'apply' ), true ) && ! $importer->source()->available() ) {
			return new \WP_Error( 'moksafopoi_legacy_source', __( 'The previous points plugin must be active while importing.', 'moksa-points-for-woocommerce' ) );
		}
		if ( 'apply' === $mode ) {
			$dry = get_option( self::LAST_DRY, array() );
			if ( ! is_array( $dry ) || ( $dry['id'] ?? '' ) !== $after_dry || 'done' !== ( $dry['state'] ?? '' ) ) {
				return new \WP_Error( 'moksafopoi_legacy_dry', __( 'Run a fresh preview first; the import must follow the preview you checked.', 'moksa-points-for-woocommerce' ) );
			}
			if ( time() - (int) ( $dry['finished'] ?? 0 ) > HOUR_IN_SECONDS ) {
				return new \WP_Error( 'moksafopoi_legacy_dry_old', __( 'The preview is more than an hour old. Run it again before importing.', 'moksa-points-for-woocommerce' ) );
			}
		}
		if ( ! class_exists( 'WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! \WP_Upgrader::create_lock( self::LOCK, DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'moksafopoi_legacy_busy', __( 'Another import step is already running.', 'moksa-points-for-woocommerce' ) );
		}

		$job = array(
			'id'        => wp_generate_uuid4(),
			'mode'      => $mode,
			'state'     => 'running',
			'by'        => $user_id,
			'after_dry' => $after_dry,
			'page'      => 1,
			'started'   => time(),
			'finished'  => 0,
			'totals'    => self::empty_totals(),
			'flags'     => array(),
			'source'    => $importer->source()->label(),
		);
		update_option( self::OPTION, $job, false );
		if ( in_array( $mode, array( 'apply', 'undo' ), true ) ) {
			update_option( self::FREEZE, 'yes', false );
		}
		wp_schedule_single_event( time(), self::CRON_HOOK );
		return true;
	}

	/**
	 * One page of the running job. Also callable directly (WP-CLI, tests).
	 *
	 * Only one runner works on a page at a time: WP-Cron, a request to wp-cron.php and a WP-CLI run can
	 * all fire this together. A runner that finds the page taken leaves it to the holder, which schedules
	 * the next page itself; it only makes sure a next run is scheduled, so a busy page does not stall the
	 * job. The holder renews the lock while it works; if the lock still lapses and another runner takes
	 * it, the first one stops without writing anything back and leaves the other runner's lock alone.
	 */
	public static function run_page(): void {
		if ( ! class_exists( 'WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		if ( ! \WP_Upgrader::create_lock( self::PAGE_LOCK, self::PAGE_LOCK_TTL ) ) {
			$job = self::current();
			if ( null !== $job && 'running' === $job['state'] && ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 5, self::CRON_HOOK );
			}
			return;
		}
		$stamp = self::lock_stamp();
		try {
			// Read again under the lock: another runner may have moved the page on or ended the job.
			wp_cache_delete( self::OPTION, 'options' );
			$job = self::current();
			if ( null === $job || 'running' !== $job['state'] ) {
				return;
			}
			self::run_locked_page( $job, $stamp );
		} finally {
			if ( self::lock_stamp() === $stamp ) {
				\WP_Upgrader::release_lock( self::PAGE_LOCK );
			}
		}
	}

	/** The page lock's current value (the time it was taken or last renewed), read from the database. */
	private static function lock_stamp(): string {
		wp_cache_delete( self::PAGE_LOCK . '.lock', 'options' );
		return (string) get_option( self::PAGE_LOCK . '.lock', '' );
	}

	/**
	 * Renew the page lock if this runner still holds it.
	 *
	 * @param string $stamp The value this runner last wrote; updated on success.
	 */
	private static function renew_lock( string &$stamp ): bool {
		if ( self::lock_stamp() !== $stamp ) {
			return false;
		}
		$stamp = (string) time();
		update_option( self::PAGE_LOCK . '.lock', $stamp, false );
		return true;
	}

	/**
	 * @param array<string,mixed> $job   The running job, read under the page lock.
	 * @param string              $stamp The page lock value this runner holds; renewed while it works.
	 */
	private static function run_locked_page( array $job, string &$stamp ): void {
		if ( ! self::can_run( (int) $job['by'] ) ) {
			self::finish( $job, 'stopped' );
			return;
		}

		$importer = self::importer();
		$ids      = get_users(
			array(
				'blog_id'     => 0,
				'fields'      => 'ID',
				'number'      => self::PAGE,
				'paged'       => (int) $job['page'],
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'count_total' => false,
			)
		);
		$ids = array_map( 'intval', (array) $ids );
		update_meta_cache( 'user', $ids );

		foreach ( $ids as $i => $user_id ) {
			// A page that runs longer than the lock lasts must not be shared: renew it as the page goes.
			if ( 0 === $i % 10 && ! self::renew_lock( $stamp ) ) {
				return;
			}
			self::process( $importer, (string) $job['mode'], $user_id, $job );
		}

		// The job may have been stopped, or moved on by another runner, while this page ran: then leave it.
		wp_cache_delete( self::OPTION, 'options' );
		$now = self::current();
		if ( null === $now || 'running' !== $now['state'] || $now['id'] !== $job['id'] || (int) $now['page'] !== (int) $job['page'] || ! self::renew_lock( $stamp ) ) {
			return;
		}

		if ( count( $ids ) < self::PAGE ) {
			self::finish( $job, 'done' );
			return;
		}
		$job['page'] = (int) $job['page'] + 1;
		update_option( self::OPTION, $job, false );
		wp_schedule_single_event( time() + 1, self::CRON_HOOK );
	}

	/**
	 * @param array<string,mixed> $job Passed by reference: totals and flags are added up here.
	 */
	private static function process( LegacyImporter $importer, string $mode, int $user_id, array &$job ): void {
		$t = &$job['totals'];
		if ( 'undo' === $mode ) {
			$removed = LegacyImporter::undo( $user_id );
			if ( $removed < 0 ) {
				self::flag( $job, $user_id, 'undo_busy' );
				return;
			}
			if ( $removed > 0 ) {
				++$t['members'];
				$t['rows'] += $removed;
			}
			return;
		}

		$plan = $importer->plan( $user_id );
		if ( ! empty( $plan['skip'] ) ) {
			return;
		}
		++$t['members'];
		$t['balance']   += (int) $plan['balance'];
		$t['collected'] += (int) $plan['collected'];
		$t['history']   += count( (array) $plan['history'] );
		$t['markers']   += count( (array) $plan['markers'] );
		$t['rows']      += count( (array) $plan['rows'] );
		if ( 0 !== (int) $plan['balance'] ) {
			++$t['with_balance'];
		}
		$t['near_dupes'] += LegacyImporter::near_duplicate_groups( $importer->references( (array) $plan['history'] ) );
		$t['hash']        = md5( $t['hash'] . $plan['hash'] );
		foreach ( (array) $plan['flags'] as $flag ) {
			self::flag( $job, $user_id, (string) $flag );
		}

		if ( 'apply' === $mode ) {
			$res = $importer->apply( $plan );
			if ( 'applied' !== $res['status'] ) {
				self::flag( $job, $user_id, 'apply_' . $res['status'] );
			}
			$t['written'] += (int) $res['written'];
		}
		if ( 'reconcile' === $mode || 'apply' === $mode ) {
			$rec = $importer->reconcile( $user_id, $plan );
			if ( 'ok' !== $rec['status'] ) {
				++$t['mismatched'];
				self::flag( $job, $user_id, 'reconcile_' . $rec['status'] );
			}
		}
	}

	/** @param array<string,mixed> $job */
	private static function flag( array &$job, int $user_id, string $flag ): void {
		$base = (string) strtok( $flag, ':' );
		if ( ! isset( $job['totals']['flags'][ $base ] ) ) {
			$job['totals']['flags'][ $base ] = 0;
		}
		++$job['totals']['flags'][ $base ];
		if ( count( $job['flags'] ) < self::MAX_FLAG ) {
			$job['flags'][] = array( $user_id, $flag );
		}
	}

	/** @param array<string,mixed> $job */
	private static function finish( array $job, string $state ): void {
		$job['state']    = $state;
		$job['finished'] = time();
		if ( 'apply' === $job['mode'] && 'done' === $state ) {
			$dry = get_option( self::LAST_DRY, array() );
			$dt  = is_array( $dry ) && isset( $dry['totals'] ) ? (array) $dry['totals'] : array();
			if ( ( $dt['hash'] ?? '' ) !== $job['totals']['hash'] ) {
				$job['state'] = 'mismatch';
			}
			// Orders created before this moment belong to the previous plugin (see LegacyOrders).
			if ( LegacyOrders::switch_at() <= 0 ) {
				update_option( LegacyOrders::OPT_SWITCH_AT, (int) $job['started'], false );
			}
		}
		// A member left busy still holds imported points, so the switch moment stays until a clean undo.
		if ( 'undo' === $job['mode'] && 'done' === $state && empty( $job['totals']['flags']['undo_busy'] ) ) {
			delete_option( LegacyOrders::OPT_SWITCH_AT );
			delete_option( LegacyOrders::OPT_REVIEW );
		}
		update_option( self::OPTION, $job, false );
		if ( 'dry' === $job['mode'] ) {
			update_option( self::LAST_DRY, $job, false );
		}
		delete_option( self::FREEZE );
		if ( ! class_exists( 'WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
		\WP_Upgrader::release_lock( self::LOCK );
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Stop the running job (it can be started again; every step is safe to repeat). */
	public static function cancel( int $user_id ): bool {
		$job = self::current();
		if ( null === $job || 'running' !== $job['state'] || ! self::can_run( $user_id ) ) {
			return false;
		}
		self::finish( $job, 'stopped' );
		return true;
	}

	/** @return array<string,mixed> */
	private static function empty_totals(): array {
		return array(
			'members'      => 0,
			'with_balance' => 0,
			'balance'      => 0,
			'collected'    => 0,
			'history'      => 0,
			'markers'      => 0,
			'rows'         => 0,
			'written'      => 0,
			'mismatched'   => 0,
			'near_dupes'   => 0,
			'hash'         => '',
			'flags'        => array(),
		);
	}

	private function __construct() {}
}
