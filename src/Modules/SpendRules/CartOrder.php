<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\SpendRules;

defined( 'ABSPATH' ) || exit;

/**
 * The current cart as an order object, for filters that ask which order the points are for. It is never
 * stored: saving, notes and deletion do nothing here, so a filter callback that saves the order it is
 * given cannot create one.
 */
final class CartOrder extends \WC_Order {

	/** @return int Always 0: nothing is stored. */
	public function save() {
		return 0;
	}

	/** Nothing is stored. */
	public function save_meta_data() {}

	/**
	 * @param bool $force_delete Unused.
	 * @return bool Always false: there is nothing to delete.
	 */
	public function delete( $force_delete = false ) {
		return false;
	}

	/**
	 * @param string $note             Unused.
	 * @param int    $is_customer_note Unused.
	 * @param bool   $added_by_user    Unused.
	 * @param mixed  ...$more          Unused.
	 * @return int Always 0: no note is written.
	 */
	public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false, ...$more ) {
		return 0;
	}
}
