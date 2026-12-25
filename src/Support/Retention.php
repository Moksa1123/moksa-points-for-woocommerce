<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

defined( 'ABSPATH' ) || exit;

/**
 * 帳本彙總預覽 — counts the old ledger rows that could be replaced by one opening-balance row per member.
 *
 * It only reads. Points expiry, member tiers, once-only awards and refunds all look at individual ledger
 * rows, so replacing rows can change what they do later even when the balance stays the same. Nothing
 * here writes or deletes a row.
 *
 * Not counted: rows younger than {@see MIN_AGE_DAYS}, rows that have not expired yet, redemptions, once-only
 * tier rewards and markers.
 */
final class Retention {

	/** Rows younger than this are never counted, whatever the caller asks. */
	public const MIN_AGE_DAYS = 365;

	/** Members counted per run, so one request cannot run away on a huge table. */
	public const MAX_USERS = 500;

	/**
	 * Count the rows older than `$days`.
	 *
	 * @param int $days Age in days; raised to {@see MIN_AGE_DAYS} when lower.
	 * @return array{cutoff:string,users:int,rows:int}
	 */
	public static function preview( int $days ): array {
		$days   = max( self::MIN_AGE_DAYS, $days );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$out = array(
			'cutoff' => $cutoff,
			'users'  => 0,
			'rows'   => 0,
		);
		foreach ( LedgerStore::retention_candidates( $cutoff, gmdate( 'Y-m-d H:i:s' ), self::MAX_USERS ) as $row ) {
			if ( (int) $row['user_id'] > 0 ) {
				++$out['users'];
				$out['rows'] += (int) $row['rows_count'];
			}
		}
		return $out;
	}
}
