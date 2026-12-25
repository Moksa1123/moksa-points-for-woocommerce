<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\SpendRules;

use Moksafopoi\Support\CategoryPoints;
use Moksafopoi\Support\Multipliers;
use Moksafopoi\Support\ProductPoints;

defined( 'ABSPATH' ) || exit;

/**
 * 消費集點的計算 — how many points a set of goods lines earns. It only reads settings and works on the
 * amounts it is given: it knows nothing about orders, carts or the ledger, and writes nothing.
 */
final class EarnMath {

	/**
	 * Points for the given lines, with the figures they were worked out from.
	 *
	 * Each line holds the product, the id its points settings are read from, the amount paid for the
	 * line (after coupons, excluding tax) and the pieces that count towards fixed points; `term_ids`
	 * holds the product's category ids when they are already loaded. $net_factor is the share of the
	 * goods total left after negative fees. Shipping and tax count only when the shop includes them.
	 *
	 * @param array<int,array{product:\WC_Product,product_id:int,paid:float,quantity:float,term_ids?:array<int,int>|null}> $lines
	 * @return array{points:int,meta:array<string,mixed>}
	 */
	public static function points( array $lines, float $shipping, float $tax, float $net_factor, float $rate, float $tier_mult, int $user_id ): array {
		$exclude_sale = 'yes' === get_option( 'moksafopoi_earn_exclude_sale', 'no' );
		// Earn-base composition (default off: goods only). When enabled, shipping / tax join the earn base
		// at the site rate, with no category multiplier since they belong to no product category.
		$include_ship = 'yes' === get_option( 'moksafopoi_earn_include_shipping', 'no' );
		$include_tax  = 'yes' === get_option( 'moksafopoi_earn_include_tax', 'no' );

		// $line_points already carries each line's category multiplier. $earn_base is the same figure
		// before any multiplier; the spend-tier (滿額加倍) bonus is judged on it.
		$line_points = 0.0;
		$earn_base   = 0.0;
		$gross_base  = 0.0;

		foreach ( $lines as $line ) {
			$product_id = $line['product_id'];
			if ( ProductPoints::no_earn( $product_id ) ) {
				continue; // Excluded product — its spend never counts.
			}
			if ( $exclude_sale && $line['product']->is_on_sale() ) {
				continue; // Sale items excluded by the global switch.
			}

			$line_total  = $line['paid'] * $net_factor;
			$gross_base += $line_total;

			$cat_mult = CategoryPoints::product_multiplier( $product_id, $line['term_ids'] ?? null );

			$override = ProductPoints::earn_override( $product_id );
			if ( null !== $override ) {
				$base         = round( (float) $override * $line['quantity'], 6 );
				$earn_base   += $base;
				$line_points += $base * $cat_mult; // Fixed per-item award, scaled by the category.
				continue;
			}

			$base         = $line_total * $rate;
			$earn_base   += $base;
			$line_points += $base * $cat_mult;
		}

		if ( $include_ship ) {
			$ship_base    = max( 0.0, $shipping ) * $rate;
			$earn_base   += $ship_base;
			$line_points += $ship_base;
			$gross_base  += max( 0.0, $shipping );
		}
		if ( $include_tax ) {
			$tax_base     = max( 0.0, $tax ) * $rate;
			$earn_base   += $tax_base;
			$line_points += $tax_base;
			$gross_base  += max( 0.0, $tax );
		}

		$earn_base   = max( 0.0, $earn_base );
		$line_points = max( 0.0, $line_points );

		// Order-level multipliers (NOT per-line): the member's highest role multiplier and the
		// spend-tier (滿額加倍) bonus judged on the raw earn base. Final stacking order is explicit:
		//   final multiplier = tier(filter) × role × spend-bonus   (category was applied per line).
		// Every factor is individually clamped (≤10) in its resolver, so the product can never explode.
		$role_mult  = Multipliers::role_multiplier( $user_id );
		$bonus_mult = Multipliers::spend_bonus( $earn_base );
		$multiplier = $tier_mult * $role_mult * $bonus_mult;

		$points = Module::round_points_public( $line_points * $multiplier );

		// Single-order earn cap (0 = unlimited).
		$max = (int) get_option( 'moksafopoi_earn_max_per_order', 0 );
		if ( $max > 0 && $points > $max ) {
			$points = $max;
		}

		return array(
			'points' => $points,
			'meta'   => array(
				'earn_base'    => $earn_base,
				'gross_base'   => $gross_base,
				'line_points'  => $line_points,
				'rate'         => $rate,
				'tier_mult'    => $tier_mult,
				'role_mult'    => $role_mult,
				'bonus_mult'   => $bonus_mult,
				'multiplier'   => $multiplier,
				'capped_at'    => $max,
				'include_ship' => $include_ship,
				'include_tax'  => $include_tax,
				'net_factor'   => $net_factor,
			),
		);
	}

	/**
	 * Share of the goods total left once negative fees are taken off (1.0 = all of it).
	 *
	 * Points and store-credit redemption are booked as negative fee lines, not coupons, so the line
	 * totals do not include them. Without this a 1000 order paid 800 + 200 in points earned on 1000.
	 * The fee is spread over every product line in proportion (excluded products included, so an
	 * excluded item absorbs its own share). On by default; `moksafopoi_earn_net_of_fees = no` turns it off.
	 *
	 * @param float            $goods Total of the product lines, after coupons and excluding tax.
	 * @param array<int,float> $fees  Fee totals excluding tax; positive ones are ignored.
	 */
	public static function net_factor( float $goods, array $fees ): float {
		if ( 'no' === get_option( 'moksafopoi_earn_net_of_fees', 'yes' ) ) {
			return 1.0;
		}
		$off = 0.0;
		foreach ( $fees as $fee ) {
			if ( $fee < 0 ) {
				$off += -$fee;
			}
		}
		if ( $goods <= 0 || $off <= 0 ) {
			return 1.0;
		}
		return max( 0.0, 1 - $off / $goods );
	}
}
