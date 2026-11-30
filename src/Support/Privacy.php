<?php

declare( strict_types=1 );

namespace Moksafopoi\Support;

use Moksafopoi\Modules\Referral\SignupReward;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress personal-data tools for what this plugin keeps about a member beyond the points ledger:
 * the birthday, the referral states and the hashes used against self-referral. Also suggests text for
 * the site's privacy policy, covering the cookies.
 */
final class Privacy {

	private const GROUP = 'moksa-points';

	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		add_action( 'admin_init', array( self::class, 'policy_text' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( self::class, 'erase_order' ) );
	}

	/**
	 * The block checkout also keeps the birthday on the order: remove it when WooCommerce erases the
	 * order's personal data.
	 *
	 * @param mixed $order
	 */
	public static function erase_order( $order ): void {
		if ( $order instanceof \WC_Order && '' !== (string) $order->get_meta( BirthdayField::BLOCK_META ) ) {
			$order->delete_meta_data( BirthdayField::BLOCK_META );
			$order->save();
		}
	}

	/**
	 * @param array<string,mixed> $exporters
	 * @return array<string,mixed>
	 */
	public static function exporters( $exporters ): array {
		$exporters                       = is_array( $exporters ) ? $exporters : array();
		$exporters['moksa-points-member'] = array(
			'exporter_friendly_name' => __( 'Moksa Points member details', 'moksa-points-for-woocommerce' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string,mixed> $erasers
	 * @return array<string,mixed>
	 */
	public static function erasers( $erasers ): array {
		$erasers                       = is_array( $erasers ) ? $erasers : array();
		$erasers['moksa-points-member'] = array(
			'eraser_friendly_name' => __( 'Moksa Points member details', 'moksa-points-for-woocommerce' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email
	 * @param int    $page
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$uid  = (int) $user->ID;
		$data = array();

		$birthday = BirthdayField::get( $uid );
		if ( '' !== $birthday ) {
			$data[] = array(
				'name'  => __( 'Date of birth', 'moksa-points-for-woocommerce' ),
				'value' => $birthday,
			);
			$filled = (int) get_user_meta( $uid, BirthdayField::META_FILLED_AT, true );
			if ( $filled > 0 ) {
				$data[] = array(
					'name'  => __( 'Date of birth entered on', 'moksa-points-for-woocommerce' ),
					'value' => wp_date( 'Y-m-d H:i', $filled ),
				);
			}
		}

		$referrer = (int) get_user_meta( $uid, '_moksafopoi_referred_by', true );
		if ( $referrer > 0 ) {
			$data[] = array(
				'name'  => __( 'Referred by member ID', 'moksa-points-for-woocommerce' ),
				'value' => (string) $referrer,
			);
		}
		$state = (string) get_user_meta( $uid, SignupReward::META_STATE, true );
		if ( '' !== $state ) {
			$data[] = array(
				'name'  => __( 'Referral sign-up reward status', 'moksa-points-for-woocommerce' ),
				'value' => $state,
			);
		}
		$friends = count( SignupReward::friend_ids( $uid ) );
		if ( $friends > 0 ) {
			$data[] = array(
				'name'  => __( 'Friends you referred', 'moksa-points-for-woocommerce' ),
				'value' => (string) $friends,
			);
		}
		$kept = array();
		if ( ! empty( get_user_meta( $uid, ReferralGuard::META_IP, true ) ) ) {
			$kept[] = __( 'network address (as a one-way hash)', 'moksa-points-for-woocommerce' );
		}
		if ( ! empty( get_user_meta( $uid, ReferralGuard::META_DEVICE, true ) ) ) {
			$kept[] = __( 'browser id (as a one-way hash)', 'moksa-points-for-woocommerce' );
		}
		if ( array() !== $kept ) {
			$data[] = array(
				'name'  => __( 'Kept to stop self-referral', 'moksa-points-for-woocommerce' ),
				'value' => implode( ', ', $kept ),
			);
		}

		if ( array() === $data ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		return array(
			'data' => array(
				array(
					'group_id'    => self::GROUP,
					'group_label' => __( 'Moksa Points', 'moksa-points-for-woocommerce' ),
					'item_id'     => 'moksa-points-member-' . $uid,
					'data'        => $data,
				),
			),
			'done' => true,
		);
	}

	/**
	 * @param string $email
	 * @param int    $page
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$uid     = (int) $user->ID;
		$removed = false;
		if ( '' !== BirthdayField::get( $uid ) || '' !== (string) get_user_meta( $uid, BirthdayField::key(), true ) ) {
			delete_user_meta( $uid, BirthdayField::key() );
			$removed = true;
		}
		foreach ( array( BirthdayField::BLOCK_META, BirthdayField::META_FILLED_AT, BirthdayField::META_CHANGED_YEAR, '_moksafopoi_bday_md', ReferralGuard::META_IP, ReferralGuard::META_DEVICE ) as $key ) {
			if ( '' !== get_user_meta( $uid, $key, true ) ) {
				delete_user_meta( $uid, $key );
				$removed = true;
			}
		}
		// The list of friends this member referred holds other members' ids; the member is also taken
		// off their referrer's list.
		if ( array() !== SignupReward::friend_ids( $uid ) ) {
			delete_user_meta( $uid, SignupReward::META_FRIENDS );
			$removed = true;
		}
		$referrer = (int) get_user_meta( $uid, '_moksafopoi_referred_by', true );
		if ( $referrer > 0 ) {
			SignupReward::remove_friend( $referrer, $uid );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => true,
			'messages'       => array(
				__( 'Moksa Points keeps the points history (amounts, dates and order numbers) as a record of transactions.', 'moksa-points-for-woocommerce' ),
				__( 'Moksa Points keeps who referred this member and the referral reward status, so a reward can still be taken back after a refund.', 'moksa-points-for-woocommerce' ),
			),
			'done'           => true,
		);
	}

	/** Suggested privacy-policy text (Settings → Privacy → Policy guide). */
	public static function policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p>' . esc_html__( 'Birthday: if you give your date of birth, we keep it to send your birthday gift. Only you and store staff can see it. You can ask us to export or erase it.', 'moksa-points-for-woocommerce' ) . '</p>';
		$text .= '<p>' . esc_html__( 'Referral cookies: when you open a member\'s referral link we set the cookie "moksafopoi_ref" (30 days) to remember who referred you. When you are signed in we set the cookie "moksafopoi_did" (1 year), a random id for your browser. Together with your last few network addresses, it is used only to stop members from referring themselves. Both are stored pseudonymised (as keyed hashes), never in plain form.', 'moksa-points-for-woocommerce' ) . '</p>';
		$text .= '<p>' . esc_html__( 'Points history: your points earned and spent, with dates and order numbers, are kept as a record of transactions.', 'moksa-points-for-woocommerce' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Moksa Points for WooCommerce', 'moksa-points-for-woocommerce' ), wp_kses_post( $text ) );
	}

	private function __construct() {}
}
