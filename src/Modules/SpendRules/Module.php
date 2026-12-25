<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\SpendRules;

use Moksafopoi\Modules\AbstractModule;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\CategoryPoints;
use Moksafopoi\Support\Multipliers;
use Moksafopoi\Support\ProductPoints;

defined( 'ABSPATH' ) || exit;

/**
 * 消費集點 — earn points on a paid order. The Taiwan-native base loyalty rule: roughly
 * 1 點 per NT$1 of the goods total, floor-rounded to whole points (house-safe). Members
 * declare a tier multiplier through the `moksafopoi_earn_multiplier` filter (moformember
 * returns e.g. VIP ×1.5) — this module never reads tier directly.
 *
 * Idempotent + replay-safe: keyed on the order id, credited only when payment actually
 * lands (processing/completed), so deferred ATM / 超商代碼 callbacks never double-credit.
 */
final class Module extends AbstractModule {

	/** Share of the order already refunded when its points were paid (0..1); later claw-backs use the rest. */
	public const META_REFUNDED_AT_EARN = '_moksafopoi_refunded_at_earn';

	public function slug(): string {
		return 'spendrules';
	}

	public function label(): string {
		return __( 'Earn points on purchase', 'moksa-points-for-woocommerce' );
	}

	public function category(): string {
		return 'earn';
	}

	public function tagline(): string {
		return __( 'Add points based on the amount spent after order payment (default 1 point / NT$1, applies the membership multiplier).', 'moksa-points-for-woocommerce' );
	}

	/** @return array<int,string> */
	public function requires(): array {
		return array( 'ledger' );
	}

	public function boot(): void {
		add_action( 'woocommerce_order_status_processing', array( self::class, 'earn' ) );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'earn' ) );

		// Storefront「購買可得約 X 點」preview on the single-product page (opt-out via option).
		if ( ! is_admin() && 'no' !== get_option( 'moksafopoi_show_earn_preview', 'yes' ) ) {
			EarnPreview::init();
		}
	}

	public static function earn( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			return; // Guests do not accrue points (no account to hold them).
		}
		if ( 'completed' === get_option( 'moksafopoi_earn_on_status', 'processing' ) && 'completed' !== $order->get_status() ) {
			return; // This shop pays purchase points only once the order is completed.
		}
		if ( \Moksafopoi\Support\Migration\LegacyOrders::settled_there( $order ) ) {
			return; // The previous points plugin already dealt with this order; its points were imported.
		}
		if ( \Moksafopoi\Modules\Redeem\Service::is_points_order( $order ) ) {
			return; // Paid with points: spending points does not earn points.
		}

		// Currency-aware: a multi-currency shop hands us an order total in the CUSTOMER's currency,
		// so the rate has to be the one for that currency, not the base one.
		$rate          = \Moksafopoi\Support\Rates::earn_rate( $order );
		$exclude_sale  = 'yes' === get_option( 'moksafopoi_earn_exclude_sale', 'no' );
		// Earn-base composition (default OFF → goods-only, the current behaviour). When enabled, the
		// order's shipping / tax totals join the earn base at the site rate (no category multiplier,
		// since shipping & tax belong to no product category).
		$include_ship  = 'yes' === get_option( 'moksafopoi_earn_include_shipping', 'no' );
		$include_tax   = 'yes' === get_option( 'moksafopoi_earn_include_tax', 'no' );
		// Tier multiplier (e.g. moformember VIP ×1.5). Kept as the canonical sibling-facing filter.
		$tier_mult     = (float) apply_filters( 'moksafopoi_earn_multiplier', 1.0, $user_id, $order );

		// Walk line items so per-product overrides (fixed per-item points, no-earn, sale exclusion)
		// and per-CATEGORY multipliers apply. $line_points = points already multiplied by the line's
		// category multiplier (so a 2× category earns double on that line). We read $item->get_total()
		// (already net of any coupon discount), so we never earn on the pre-discount price.
		//
		// We also accumulate $earn_base (the un-multiplied rate-base + override points) purely to
		// decide the spend-tier (滿額加倍) bonus below — the bonus is judged on the raw earn base,
		// before any multiplier inflates it.
		if ( ! \Moksafopoi\Support\ExternalOrders::earns( $order ) ) {
			return; // An external-source order whose points the other system handles.
		}

		// An order that already carries its points (an ERP / POS order, or one from a previous points
		// plugin) earns exactly that and is not recalculated, less the share already refunded. Where
		// refunds of another system's orders never take points back, that system owns the figure and it
		// is paid as given.
		$preset = self::preset_points( $order );
		if ( null !== $preset ) {
			$points = $preset['points'];
			$share  = \Moksafopoi\Support\ExternalOrders::claws_back( $order ) ? self::note_refunded_share( $order, $user_id ) : 0.0;
			if ( $share > 0 ) {
				$points = (int) floor( round( $points * ( 1 - $share ), 6 ) );
			}
			// Order meta can be typed by anyone who may edit orders, so the per-order cap still applies.
			$max    = (int) get_option( 'moksafopoi_earn_max_per_order', 0 );
			if ( $max > 0 && $points > $max ) {
				$points = $max;
			}
			self::book(
				$order,
				$user_id,
				$points,
				array(
					'from_meta' => $preset['key'],
					'preset'    => $preset['points'],
					'refunded'  => $share,
					'capped_at' => $max,
				)
			);
			return;
		}

		$line_points = 0.0;
		$earn_base   = 0.0;
		$gross_base  = 0.0;
		$net_factor  = self::net_of_fees_factor( $order );

		// Goods refunded before the points are paid (a shop that pays on completion) earn nothing. The
		// share already refunded is kept on the order so later refunds claw back only their own part.
		$left = null;
		if ( array() !== $order->get_refunds() ) {
			self::note_refunded_share( $order, $user_id );
			$left = \Moksafopoi\Support\RefundShare::left( $order );
		}

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$product_id = (int) $item->get_product_id();

			if ( ProductPoints::no_earn( $product_id ) ) {
				continue; // Excluded product — its spend never counts.
			}
			if ( $exclude_sale && $product->is_on_sale() ) {
				continue; // Sale items excluded by the global switch.
			}

			// After line-level coupon discounts, then this line's share of any order-level negative fee
			// (points / store-credit redemption), so points follow what the customer actually paid.
			$line_paid   = max( 0.0, (float) $item->get_total() );
			if ( null !== $left ) {
				$line_paid = round( $left['lines'][ (int) $item_id ] ?? 0.0, 6 ); // What refunds left of it.
			}
			$line_total  = $line_paid * $net_factor;
			$gross_base += $line_total;

			$cat_mult = CategoryPoints::product_multiplier( $product_id );

			$override = ProductPoints::earn_override( $product_id );
			if ( null !== $override ) {
				$base         = round( (float) $override * self::quantity_left( $order, $item, (int) $item_id, $line_paid, null !== $left ? $left['spread'] : 1.0 ), 6 );
				$earn_base   += $base;
				$line_points += $base * $cat_mult; // Fixed per-item award, scaled by the category.
				continue;
			}

			$base         = $line_total * $rate;
			$earn_base   += $base;
			$line_points += $base * $cat_mult;
		}

		// Optionally fold shipping and/or tax into the earn base at the plain site rate (category
		// multiplier = 1.0 — they belong to no product). Both default OFF, preserving goods-only earn.
		if ( $include_ship ) {
			$ship_total  = (float) $order->get_shipping_total(); // Net of any shipping discount, ex-tax.
			if ( null !== $left ) {
				$ship_total = round( $ship_total * $left['shipping'], 6 );
			}
			$ship_base   = max( 0.0, $ship_total ) * $rate;
			$earn_base  += $ship_base;
			$line_points += $ship_base;
			$gross_base += max( 0.0, $ship_total );
		}
		if ( $include_tax ) {
			$tax_total   = (float) $order->get_total_tax(); // All tax on the order (goods + shipping).
			if ( null !== $left ) {
				$tax_total = round( $tax_total * $left['tax'], 6 );
			}
			$tax_base    = max( 0.0, $tax_total ) * $rate;
			$earn_base  += $tax_base;
			$line_points += $tax_base;
			$gross_base += max( 0.0, $tax_total );
		}

		$earn_base   = max( 0.0, $earn_base );
		$line_points = max( 0.0, $line_points );

		// Order-level multipliers (NOT per-line): the member's highest role multiplier and the
		// spend-tier (滿額加倍) bonus judged on the raw earn base. Final stacking order is explicit:
		//   final multiplier = tier(filter) × role × spend-bonus   (category was applied per line).
		// Every factor is individually clamped (≤10) in its resolver, so the product can never explode.
		$role_mult   = Multipliers::role_multiplier( $user_id );
		$bonus_mult  = Multipliers::spend_bonus( $earn_base );
		$multiplier  = $tier_mult * $role_mult * $bonus_mult;

		$raw    = $line_points * $multiplier;
		$points = self::round_points( $raw );

		// Single-order earn cap (0 = unlimited).
		$max = (int) get_option( 'moksafopoi_earn_max_per_order', 0 );
		if ( $max > 0 && $points > $max ) {
			$points = $max;
		}

		self::book(
			$order,
			$user_id,
			$points,
			array(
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
			)
		);
	}

	/**
	 * Share of the order already refunded when its points are paid. Kept on the order only when they are
	 * paid now: an order that already earned (it ran again on a later status) keeps the share from its
	 * first payment.
	 */
	private static function note_refunded_share( \WC_Order $order, int $user_id ): float {
		if ( array() === $order->get_refunds() ) {
			return 0.0;
		}
		$share = \Moksafopoi\Support\RefundShare::earn_share( $order );
		if ( null === \Moksafopoi\Support\LedgerStore::row_for_ref( $user_id, 'spend_rule', (string) $order->get_id() ) ) {
			$order->update_meta_data( self::META_REFUNDED_AT_EARN, (string) $share );
			$order->save();
		}
		return $share;
	}

	/**
	 * Pieces of a line that still count towards its fixed points: by the money left on it, so a refund
	 * of part of the line's price counts too. A line that cost nothing goes by quantity.
	 */
	private static function quantity_left( \WC_Order $order, \WC_Order_Item_Product $item, int $item_id, float $line_paid, float $spread ): float {
		$qty   = max( 0, (int) $item->get_quantity() );
		$total = (float) $item->get_total();
		if ( $total > 0 && (float) $order->get_total() > 0 ) {
			return $qty * min( 1.0, $line_paid / $total );
		}
		return max( 0, $qty - abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) ) * $spread;
	}

	/**
	 * Book the order's earn once (ledger ref `spend_rule:{order_id}`) and stamp the order.
	 *
	 * @param array<string,mixed> $meta Stored on the ledger row to explain the figure.
	 */
	private static function book( \WC_Order $order, int $user_id, int $points, array $meta ): void {
		if ( $points <= 0 ) {
			return;
		}
		$order_id = (int) $order->get_id();
		if ( \Moksafopoi\Support\Migration\LegacyOrders::held_for_review( $order, $user_id ) ) {
			return;
		}

		$written = Ledger::record_once(
			$user_id,
			$points,
			'earn',
			'spend_rule',
			(string) $order_id,
			array(
				'order_id'   => $order_id,
				'note'       => __( 'Earn points on purchase', 'moksa-points-for-woocommerce' ),
				'meta'       => $meta,
				'expires_at' => self::expiry_date(),
			)
		);

		// Leave an order footprint (order note + machine-readable meta) so external reports/exports,
		// sibling plugins and the HPOS order screen can see points EARNED for this order — parity with
		// the redeem / wallet / cashback marks, which all stamp the order. Only on the first (idempotent)
		// write; the ledger UNIQUE key already prevents double-award on replayed status hooks.
		if ( $written && $order instanceof \WC_Order ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: number of points earned on the order. */
					__( 'Earned %s points on this purchase.', 'moksa-points-for-woocommerce' ),
					number_format_i18n( $points )
				)
			);
			$order->update_meta_data( '_moksafopoi_earned_points', (string) $points );
			$order->save();
		}
	}

	/**
	 * Order meta keys that already hold an order's points, in priority order (setting
	 * `moksafopoi_earn_preset_meta_keys`, comma or newline separated; empty by default).
	 *
	 * @return array<int,string>
	 */
	public static function preset_meta_keys(): array {
		$raw  = (string) get_option( 'moksafopoi_earn_preset_meta_keys', '' );
		$keys = array();
		foreach ( preg_split( '/[\s,]+/', $raw ) ?: array() as $key ) {
			$key = (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $key ); // Meta keys are case-sensitive.
			if ( '' !== $key && ! \Moksafopoi\Support\ExternalOrders::customer_controlled( $key ) ) {
				$keys[] = $key;
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Points an order already carries in one of the configured meta keys, or null to calculate.
	 * A present but non-numeric or negative value is ignored (the order is calculated as usual).
	 *
	 * @return array{key:string,points:int}|null
	 */
	public static function preset_points( \WC_Order $order ): ?array {
		foreach ( self::preset_meta_keys() as $key ) {
			$value = $order->get_meta( $key, true );
			if ( is_scalar( $value ) && '' !== (string) $value && is_numeric( $value ) && (float) $value >= 0 ) {
				return array(
					'key'    => $key,
					// Same sanity ceiling as the balance importer: a stray huge number must not mint a fortune.
					'points' => (int) min( \Moksafopoi\Support\BalanceImporter::MAX_POINTS, floor( (float) $value ) ),
				);
			}
		}
		return null;
	}

	/**
	 * Share of the goods total the customer actually paid once order-level negative fees are taken off.
	 *
	 * Points and store-credit redemption are booked as negative fee lines, not coupons, so the line
	 * totals do not include them. Without this a 1000 order paid 800 + 200 in points earned on 1000.
	 * The fee is spread over every product line in proportion (excluded products included, so an
	 * excluded item absorbs its own share). On by default; `moksafopoi_earn_net_of_fees = no` restores
	 * the old behaviour.
	 */
	public static function net_of_fees_factor( \WC_Order $order ): float {
		if ( 'no' === get_option( 'moksafopoi_earn_net_of_fees', 'yes' ) ) {
			return 1.0;
		}
		$goods = 0.0;
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$goods += (float) $item->get_total();
			}
		}
		$off = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$total = (float) $fee->get_total();
			if ( $total < 0 ) {
				$off += -$total;
			}
		}
		if ( $goods <= 0 || $off <= 0 ) {
			return 1.0;
		}
		return max( 0.0, 1 - $off / $goods );
	}

	/**
	 * Round a raw points figure exactly as the earn engine does (floor by default; option allows
	 * round/ceil). Public so the single-product earn preview rounds identically and never diverges
	 * from what the order will actually award.
	 */
	public static function round_points_public( float $raw ): int {
		return self::round_points( $raw );
	}

	/** Floor by default (house-safe); option allows round/ceil. */
	private static function round_points( float $raw ): int {
		// `moksafopoi_earn_rounding` is the canonical key; fall back to the legacy `moksafopoi_rounding`.
		$mode = (string) get_option( 'moksafopoi_earn_rounding', (string) get_option( 'moksafopoi_rounding', 'floor' ) );
		switch ( $mode ) {
			case 'round':
				return (int) round( $raw );
			case 'ceil':
				return (int) ceil( $raw );
			default:
				return (int) floor( $raw );
		}
	}

	/** Expiry stamp for earned points, honouring the configured window (0 = never). */
	private static function expiry_date(): ?string {
		$months = (int) get_option( 'moksafopoi_points_expire_months', 0 );
		if ( $months <= 0 ) {
			return null;
		}
		// Calendar months: 12 months from today is the same date next year, not 360 days.
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )
			->add( new \DateInterval( 'P' . $months . 'M' ) )
			->format( 'Y-m-d H:i:s' );
	}
}
