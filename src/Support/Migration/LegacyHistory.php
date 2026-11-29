<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A member's history from a previous points system, kept read-only beside the ledger.
 *
 * It is not written into the ledger (that would count the points twice); the import books the balance
 * and tier total separately. Stored as one user meta per member (newest first, at most MAX entries) and
 * shown after the member's own ledger rows in My Account and the history APIs.
 */
final class LegacyHistory {

	public const META = '_moksafopoi_legacy_history';
	public const MAX  = 500;

	/**
	 * Store the history (oldest-first input) for a member.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function store( int $user_id, array $rows ): int {
		$items = array();
		foreach ( array_reverse( $rows ) as $row ) {
			$items[] = array(
				'd' => (string) ( $row['date_utc'] ?? '' ),
				'p' => (int) ( $row['amount'] ?? 0 ),
				't' => self::type_for( (string) ( $row['action'] ?? '' ), (int) ( $row['amount'] ?? 0 ) ),
				'a' => sanitize_key( (string) ( $row['action'] ?? '' ) ),
				'o' => (int) ( $row['order_id'] ?? 0 ),
				'n' => sanitize_text_field( (string) ( $row['description'] ?? '' ) ),
			);
			if ( count( $items ) >= self::MAX ) {
				break;
			}
		}
		if ( array() === $items ) {
			delete_user_meta( $user_id, self::META );
			return 0;
		}
		// The metadata API unslashes what it stores; slash the JSON so its escapes survive.
		update_user_meta( $user_id, self::META, wp_slash( (string) wp_json_encode( $items ) ) );
		return count( $items );
	}

	/**
	 * The stored entries, newest first, in the same shape as a ledger history row.
	 *
	 * @return array<int,array{id:int,date:string,points:int,credit:float,type:string,source:string,reference:string,order_id:int,note:string,balance_after:null,legacy:bool,legacy_action:string}>
	 */
	public static function rows( int $user_id ): array {
		$raw   = get_user_meta( $user_id, self::META, true );
		$items = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		$out   = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$out[] = array(
				'id'            => 0,
				'date'          => (string) ( $item['d'] ?? '' ), // UTC: converted on import, like the ledger's.
				'date_iso'      => \Moksafopoi\Modules\StoreApi\Module::iso( (string) ( $item['d'] ?? '' ) ),
				'points'        => (int) ( $item['p'] ?? 0 ),
				'credit'        => 0.0,
				'type'          => (string) ( $item['t'] ?? '' ),
				'source'        => 'legacy',
				'reference'     => '',
				'order_id'      => (int) ( $item['o'] ?? 0 ),
				'note'          => (string) ( $item['n'] ?? '' ),
				'balance_after' => null,
				'action'        => '',
				'legacy'        => true,
				'legacy_action' => (string) ( $item['a'] ?? '' ),
			);
		}
		return $out;
	}

	public static function count( int $user_id ): int {
		return count( self::rows( $user_id ) );
	}

	public static function forget( int $user_id ): void {
		delete_user_meta( $user_id, self::META );
	}

	/** The ledger type a previous system's entry corresponds to. */
	public static function type_for( string $action, int $amount ): string {
		if ( 'order_completed' === $action || ( '_exp' === substr( $action, -4 ) && $amount >= 0 ) ) {
			return 'earn';
		}
		if ( 'redeemed_points' === $action ) {
			return 'redeem';
		}
		if ( 'expired_points' === $action ) {
			return 'expire';
		}
		if ( 'shared_points' === $action ) {
			return 'transfer';
		}
		if ( 'order_refund' === $action || 'admin_action' === $action ) {
			if ( $amount >= 0 ) {
				return 'order_refund' === $action ? 'refund' : 'adjust';
			}
			return 'debit';
		}
		return $amount >= 0 ? 'adjust' : 'debit';
	}

	private function __construct() {}
}
