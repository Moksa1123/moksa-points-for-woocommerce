<?php
/**
 * Moksa AI Launcher — 選舉勝出那份副本的進入點。
 *
 * `moksa-ai.php` 的 `moksa_ai_boot()` 只認得兩件事：這個檔案的路徑，以及
 * `Launcher::init( $dir )` 這個簽章。**兩者都 FROZEN** —— 因為定義 `moksa_ai_boot()`
 * 的是「第一個被載入的副本」（可能是舊版），而它 require 的是「版本最高的副本」的
 * 這個檔案。新舊就在這裡交界，所以新功能一律掛在 init() 裡，不要動 moksa-ai.php。
 *
 * 其他類別不在這裡 require：init() 只登記勝出副本 src/ 的自動載入，掛勾用類別名稱登記，
 * 掛勾真的觸發時才讀那個檔。沒用到 AI 的頁面只多讀這一個檔。
 *
 * @package Moksa\AI
 */

declare( strict_types=1 );

namespace Moksa\AI;

defined( 'ABSPATH' ) || exit;

final class Launcher {

	private static bool $booted = false;

	/** $dir = 選舉勝出那份副本的目錄（資源都在它底下）。 */
	public static function init( string $dir ): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// 只認這個命名空間，檔案一律從勝出副本的 src/ 讀（Launcher 本身就在那裡）.
		$src = __DIR__ . '/';
		spl_autoload_register(
			static function ( string $class_name ) use ( $src ): void {
				$prefix = __NAMESPACE__ . '\\';
				if ( 0 !== strncmp( $prefix, $class_name, strlen( $prefix ) ) ) {
					return;
				}
				$file = $src . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);

		// 要在任何 ability 註冊之前掛上（註冊發生在 init 之後，這裡是 plugins_loaded:50）。
		// 晚了的話就攔不到，整包工具會被 Gemini 退掉。20 = 比外掛自己可能掛的 filter 晚，收到的是最終形狀.
		add_filter( 'wp_register_ability_args', array( SchemaCompat::class, 'compat_args' ), 20, 2 );
		// 提示只給開發者看，所以只在 WP_DEBUG 下才排；正式站不多花任何成本.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			add_action( 'wp_loaded', array( SchemaCompat::class, 'flush_reports' ), 99 );
		}

		add_action( 'rest_api_init', array( Host::class, 'routes' ) );
		add_action( Once::HOOK, array( Once::class, 'release' ) );
		add_action(
			'admin_enqueue_scripts',
			static function (): void {
				// 沒有任何外掛提供能力就不會有視窗，不必讀 Host；有的話照 Host::enqueue() 原本的判斷.
				if ( has_filter( 'moksa_ai_abilities' ) ) {
					Host::enqueue();
				}
			}
		);
	}
}
