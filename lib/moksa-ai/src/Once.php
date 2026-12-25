<?php
/**
 * 確認碼的一次性搶占。
 *
 * 搶占是用 INSERT IGNORE 在 options 表寫一列（核心 WP_Upgrader::create_lock），由資料庫決定誰搶到，
 * 不經物件快取：同一碼不管同時來幾個請求，只有一個搶得到。
 *
 * 那一列留到確認碼一定讀不到之後（確認碼 TTL 再加一段時間），之後由單次 cron 清掉；
 * 這段期間同一碼一律搶不到。
 *
 * @package Moksa\AI
 */

declare( strict_types=1 );

namespace Moksa\AI;

defined( 'ABSPATH' ) || exit;

final class Once {

	const HOOK = 'moksa_ai_release_once';

	private const PREFIX = 'moksa_ai_cf_';

	// 那一列比確認碼多留這麼久，確保它過期時確認碼已經讀不到.
	private const MARGIN = 5 * MINUTE_IN_SECONDS;

	/**
	 * 搶占一個確認碼。同一碼只有一個呼叫者拿到 true。
	 *
	 * @param string $token 確認碼。
	 * @param int    $ttl   確認碼的有效秒數。
	 */
	public static function claim( string $token, int $ttl ): bool {
		$name = self::PREFIX . substr( hash( 'sha256', $token ), 0, 32 );
		$hold = max( 1, $ttl ) + self::MARGIN;
		self::load();
		if ( ! \WP_Upgrader::create_lock( $name, $hold ) ) {
			return false;
		}
		wp_schedule_single_event( time() + $hold + MINUTE_IN_SECONDS, self::HOOK, array( $name ) );
		return true;
	}

	/**
	 * Cron：清掉一列搶占紀錄。只接受本類別產生的名稱。
	 *
	 * @param mixed $name 鎖的名稱。
	 */
	public static function release( $name ): void {
		if ( ! is_string( $name ) || 1 !== preg_match( '/^moksa_ai_cf_[0-9a-f]{32}$/', $name ) ) {
			return;
		}
		self::load();
		\WP_Upgrader::release_lock( $name );
	}

	/**
	 * 載入 WP_Upgrader（在 wp-admin/includes 裡）。
	 */
	private static function load(): void {
		if ( ! class_exists( '\WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}
}
