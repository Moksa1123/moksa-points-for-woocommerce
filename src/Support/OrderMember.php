<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The member whose points or store credit an order moved. Settling an order (refund, cancel, made
 * active again) books against that member even if the order's customer was changed afterwards; the
 * order's current customer is used only when the order moved nothing yet.
 */
final class OrderMember {

	/**
	 * @param array<int,string> $sources Ledger sources the order books under, checked in order.
	 */
	public static function of( \WC_Order $order, array $sources ): int {
		foreach ( $sources as $source ) {
			$member = LedgerStore::member_for_order_source( (int) $order->get_id(), $source );
			if ( $member > 0 ) {
				return $member;
			}
		}
		return (int) $order->get_customer_id();
	}

	private function __construct() {}
}
