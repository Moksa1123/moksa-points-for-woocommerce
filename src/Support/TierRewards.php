<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

use Moksafopoi\Modules\Ledger\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * 升級一次性送點 — the bonus a member gets the first time they reach a tier of the native ladder.
 *
 * - Only a write that moves the tier basis can cross a threshold, and only the thresholds it actually
 *   crossed (before < threshold <= after) are paid. Turning the feature on therefore never pays
 *   members who were already above a tier.
 * - Once per member per tier, ever: the ref is `tier_reward:{user}:{tier key}`, guarded by the
 *   ledger's unique key, so dropping below a tier after a refund and climbing back never pays twice,
 *   concurrent writes never pay twice, and a bonus a previous points system already paid can be
 *   recorded as done with {@see Ledger::mark_once()}.
 * - A membership plugin that owns the ladder owns its benefits too; nothing is paid then.
 */
final class TierRewards {

	public const SOURCE = 'tier_reward';

	public static function register(): void {
		add_action( 'moksafopoi_points_earned', array( self::class, 'on_earned' ), 20, 4 );
		add_action( 'moksafopoi_points_redeemed', array( self::class, 'on_redeemed' ), 20, 4 );
	}

	/**
	 * A deduction that lowers the tier basis (earned points taken back on a refund) may move a member
	 * down a tier: announce it. Nothing is paid or taken back here.
	 *
	 * @param int                 $user_id
	 * @param int                 $points  Positive amount deducted.
	 * @param string              $source
	 * @param array<string,mixed> $args
	 */
	public static function on_redeemed( $user_id, $points, $source = '', $args = array() ): void {
		$type = is_array( $args ) ? (string) ( $args['ledger_type'] ?? '' ) : '';
		if ( (int) $user_id <= 0 || (int) $points <= 0 || ! Tiers::row_counts( $type, (string) $source, - (int) $points ) || 'native' !== self::ladder_source() ) {
			return;
		}
		$after = Tiers::basis( (int) $user_id );
		self::announce( (int) $user_id, $after + (int) $points, $after );
	}

	/** The rung a basis falls on (null below the first). */
	private static function tier_at( int $basis ): ?array {
		$found = null;
		foreach ( Tiers::ladder() as $tier ) {
			if ( $basis >= (int) $tier['threshold'] ) {
				$found = $tier;
			}
		}
		return $found;
	}

	/** Fire moksafopoi_tier_changed when the basis moved the member to another rung. */
	private static function announce( int $user_id, int $before, int $after ): void {
		$from = self::tier_at( $before );
		$to   = self::tier_at( $after );
		if ( ( $from['key'] ?? '' ) === ( $to['key'] ?? '' ) ) {
			return;
		}
		/**
		 * A member moved to another tier of the native ladder.
		 *
		 * @param int        $user_id
		 * @param array|null $from    Previous rung {key,label,threshold,reward} (null below the first).
		 * @param array|null $to      New rung (null below the first).
		 */
		do_action( 'moksafopoi_tier_changed', $user_id, $from, $to );
	}

	/** The once-per-tier ref for a member. */
	public static function ref( int $user_id, string $tier_key ): string {
		return 'tier_reward:' . $user_id . ':' . $tier_key;
	}

	/**
	 * @param int                 $user_id
	 * @param int                 $points
	 * @param string              $source
	 * @param array<string,mixed> $args
	 */
	public static function on_earned( $user_id, $points, $source = '', $args = array() ): void {
		$user_id = (int) $user_id;
		$points  = (int) $points;
		$type    = is_array( $args ) ? (string) ( $args['ledger_type'] ?? '' ) : '';
		if ( $user_id <= 0 || $points <= 0 || '' === $type ) {
			return;
		}
		if ( ! Tiers::row_counts( $type, (string) $source, $points ) || 'native' !== self::ladder_source() ) {
			return;
		}

		$after  = Tiers::basis( $user_id );
		$before = $after - $points;
		self::announce( $user_id, $before, $after );
		foreach ( Tiers::ladder() as $tier ) {
			$reward = (int) ( $tier['reward'] ?? 0 );
			$at     = (int) $tier['threshold'];
			if ( $reward <= 0 || $at <= $before || $at > $after ) {
				continue;
			}
			Ledger::record_once(
				$user_id,
				$reward,
				'earn',
				self::SOURCE,
				self::ref( $user_id, (string) $tier['key'] ),
				array(
					/* translators: %s: tier name. */
					'note' => sprintf( __( 'Bonus for reaching %s', 'moksa-points-for-woocommerce' ), (string) $tier['label'] ),
					'meta' => array(
						'tier'      => (string) $tier['key'],
						'threshold' => $at,
					),
				)
			);
		}
	}

	/** 'native' when this plugin's own ladder is in use, 'member' when a membership plugin owns it. */
	private static function ladder_source(): string {
		return function_exists( 'moformember_tiers' ) && is_array( moformember_tiers() ) && array() !== moformember_tiers() ? 'member' : 'native';
	}

	private function __construct() {}
}
