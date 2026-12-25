<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * How much of an order has been refunded so far, as a share between 0 and 1 — the basis for clawing
 * back earned points and giving back spent points in proportion.
 *
 * fraction() measures the whole order: refunded money ÷ order total. An order paid entirely with
 * points has a total of 0, so money cannot measure it: then the share of the item subtotal that the
 * refunds took back is used (refunding one of three items gives back a third, not everything). With no
 * items to measure either, the share is 0 here; a full refund or cancellation still settles the whole
 * order through its own status hook.
 *
 * earn_share() measures only what points are earned on: goods, plus shipping and tax when the shop
 * lets those earn.
 */
final class RefundShare {

	public static function fraction( \WC_Order $order ): float {
		$total = (float) $order->get_total();
		if ( $total > 0 ) {
			return max( 0.0, min( 1.0, (float) $order->get_total_refunded() / $total ) );
		}

		// Weight each line by its original subtotal; a refund line takes back (refunded qty ÷ line qty)
		// of it. Quantities, not refund amounts: on a zero-total order the refund amounts are usually 0.
		$subtotal = 0.0;
		$lines    = array();
		foreach ( $order->get_items() as $id => $item ) {
			if ( $item instanceof \WC_Order_Item_Product && $item->get_quantity() > 0 ) {
				$lines[ (int) $id ] = array( (float) $item->get_subtotal(), (float) $item->get_quantity() );
				$subtotal          += (float) $item->get_subtotal();
			}
		}
		if ( $subtotal <= 0 ) {
			return 0.0;
		}
		$refunded = 0.0;
		foreach ( $order->get_refunds() as $refund ) {
			foreach ( $refund->get_items() as $item ) {
				$orig = (int) $item->get_meta( '_refunded_item_id', true );
				if ( isset( $lines[ $orig ] ) ) {
					$refunded += $lines[ $orig ][0] * min( 1.0, abs( (float) $item->get_quantity() ) / $lines[ $orig ][1] );
				}
			}
		}
		return max( 0.0, min( 1.0, $refunded / $subtotal ) );
	}

	/** Share of what the order's points are earned on that has been refunded. */
	public static function earn_share( \WC_Order $order ): float {
		$left = self::left( $order );

		// Goods weigh what the customer paid for them, after points / store-credit discount lines.
		$weights = array( 'goods' => $left['goods_total'] * \Moksafopoi\Modules\SpendRules\Module::net_of_fees_factor( $order ) );
		if ( 'yes' === get_option( 'moksafopoi_earn_include_shipping', 'no' ) ) {
			$weights['shipping'] = max( 0.0, (float) $order->get_shipping_total() );
		}
		if ( 'yes' === get_option( 'moksafopoi_earn_include_tax', 'no' ) ) {
			$weights['tax'] = max( 0.0, (float) $order->get_total_tax() );
		}

		$base = array_sum( $weights );
		if ( $base <= 0 ) {
			return 1 - $left['goods'];
		}
		$kept = 0.0;
		foreach ( $weights as $part => $weight ) {
			$kept += $weight * $left[ $part ];
		}
		return max( 0.0, min( 1.0, round( 1 - $kept / $base, 9 ) ) );
	}

	/**
	 * What the refunds left of the order, each part as a share between 0 and 1.
	 *
	 * Refunds are read in the order they were made. Money refunded on a named line comes off that part
	 * (goods, shipping or tax). Money no line accounts for — an amount typed on its own, or the refund
	 * WooCommerce adds when the status is set to Refunded — is spread evenly over everything not yet
	 * refunded. Once the whole order total is refunded nothing is left, whatever the lines say.
	 *
	 * `lines` is the money left on each product line; `spread` is what the amounts without a line left of
	 * everything (it counts for lines that cost nothing).
	 *
	 * @return array{goods:float,shipping:float,tax:float,lines:array<int,float>,spread:float,goods_total:float}
	 */
	public static function left( \WC_Order $order ): array {
		$line_total  = array(); // Money not yet refunded by name, per product line.
		$goods_total = 0.0;
		foreach ( $order->get_items() as $id => $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$line_total[ (int) $id ] = max( 0.0, (float) $item->get_total() );
				$goods_total            += $line_total[ (int) $id ];
			}
		}
		$total   = (float) $order->get_total();
		$refunds = $order->get_refunds();

		if ( $total <= 0 ) {
			return self::left_of_free_order( $order, $refunds, $line_total );
		}

		$ship_total = (float) $order->get_shipping_total();
		$tax_total  = (float) $order->get_total_tax();
		// Tax and shipping amounts are rounded per line: a difference below half the smallest price step
		// is rounding, not money refunded on its own.
		$rounding   = 0.5 * pow( 10, -wc_get_price_decimals() ) + 0.000001;
		$money      = $total;
		$lines      = $line_total; // Money left on each product line.
		$spread     = 1.0;
		$shipping   = 1.0;
		$tax        = 1.0;

		usort( $refunds, static fn( $a, $b ): int => $a->get_id() <=> $b->get_id() );
		foreach ( $refunds as $refund ) {
			$amount = abs( (float) $refund->get_amount() );
			$named  = 0.0;
			foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
				$value    = - (float) $item->get_total(); // Refund lines are negative.
				$line_tax = - (float) $item->get_total_tax();
				if ( $item instanceof \WC_Order_Item_Product ) {
					$orig = (int) $item->get_meta( '_refunded_item_id', true );
					// A line cannot give back more than was paid for it (a refund may carry the price
					// before the discount).
					$value = min( max( 0.0, $value ), $line_total[ $orig ] ?? 0.0 );
					if ( $value > 0 ) {
						$line_total[ $orig ] -= $value;
						$own                  = min( $value, $lines[ $orig ] );
						$lines[ $orig ]      -= $own;
						// More than an earlier amount left on this line: the rest comes off the other goods.
						$rest  = array_sum( $lines );
						$lines = self::scale( $lines, $rest > 0 ? 1 - min( 1.0, ( $value - $own ) / $rest ) : 0.0 );
					}
				} elseif ( $item instanceof \WC_Order_Item_Shipping && $ship_total > 0 ) {
					$shipping -= $value / $ship_total;
				}
				if ( $tax_total > 0 ) {
					$tax -= $line_tax / $tax_total;
				}
				$named += $value + $line_tax;
			}
			$money  -= min( $amount, max( 0.0, $named ) );
			$unnamed = $amount - $named;
			if ( $unnamed > $rounding && $money > 0 ) {
				$keep      = 1 - min( 1.0, $unnamed / $money );
				$lines     = self::scale( $lines, $keep );
				$spread   *= $keep;
				$shipping *= $keep;
				$tax      *= $keep;
				$money    -= $unnamed;
			}
			$shipping = max( 0.0, $shipping );
			$tax      = max( 0.0, $tax );
		}

		if ( (float) $order->get_total_refunded() >= $total - 0.000001 ) {
			$lines    = self::scale( $lines, 0.0 );
			$spread   = 0.0;
			$shipping = 0.0;
			$tax      = 0.0;
		}
		return array(
			'goods'       => $goods_total > 0 ? array_sum( $lines ) / $goods_total : $spread,
			'shipping'    => $shipping,
			'tax'         => $tax,
			'lines'       => $lines,
			'spread'      => $spread,
			'goods_total' => $goods_total,
		);
	}

	/**
	 * An order with a total of 0 has no money to measure: refunded quantities count, and a refund that
	 * names no line at all is a refund of everything.
	 *
	 * @param array<int,\WC_Order_Refund> $refunds
	 * @param array<int,float>            $line_total Money paid per product line.
	 * @return array{goods:float,shipping:float,tax:float,lines:array<int,float>,spread:float,goods_total:float}
	 */
	private static function left_of_free_order( \WC_Order $order, array $refunds, array $line_total ): array {
		$named = array() === $refunds;
		foreach ( $refunds as $refund ) {
			$named = $named || array() !== $refund->get_items( array( 'line_item', 'shipping', 'fee' ) );
		}
		$left  = $named ? 1 - self::fraction( $order ) : 0.0;
		$lines = array();
		foreach ( $line_total as $id => $money ) {
			$lines[ $id ] = $named ? max( 0.0, $money - abs( (float) $order->get_total_refunded_for_item( $id ) ) ) : 0.0;
		}
		return array(
			'goods'       => $left,
			'shipping'    => $left,
			'tax'         => $left,
			'lines'       => $lines,
			'spread'      => $named ? 1.0 : 0.0,
			'goods_total' => (float) array_sum( $line_total ),
		);
	}

	/**
	 * @param array<int,float> $lines
	 * @return array<int,float>
	 */
	private static function scale( array $lines, float $by ): array {
		return array_map( static fn( float $money ): float => $money * $by, $lines );
	}

	private function __construct() {}
}
