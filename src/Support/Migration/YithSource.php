<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Reads YITH WooCommerce Points and Rewards through its own functions and the user meta it keeps. The
 * plugin must be active while importing. Nothing here writes to YITH.
 *
 * - Figures come from user meta read with get_user_meta(), because YITH's own getter turns a negative
 *   balance into 0 and the import must carry the real value.
 * - History comes from YITH's points log object (`get_items()`), oldest first.
 * - Tiers come from YITH's level posts; their one-off bonuses from its `ywpar_points_on_levels` option.
 */
final class YithSource implements LegacySource {

	public function name(): string {
		return 'yith';
	}

	public function label(): string {
		$version = defined( 'YITH_YWPAR_VERSION' ) ? (string) constant( 'YITH_YWPAR_VERSION' ) : '';
		return trim( 'YITH Points and Rewards ' . $version );
	}

	public function available(): bool {
		return function_exists( 'ywpar_get_customer' ) && null !== $this->log();
	}

	public function member( int $user_id ): array {
		$num = static function ( $value ): int {
			return is_numeric( $value ) ? (int) round( (float) $value ) : 0;
		};
		$balance_raw = get_user_meta( $user_id, '_ywpar_user_total_points', true );
		$counter     = get_user_meta( $user_id, '_ywpar_extrapoint_counter', true );
		$levels      = array();
		if ( is_array( $counter ) && isset( $counter['level_achieved'] ) ) {
			$levels = self::flatten_ints( $counter['level_achieved'] );
		}
		$year = $num( get_user_meta( $user_id, 'ywpar_last_birthday_points', true ) );

		return array(
			'balance'         => $num( $balance_raw ),
			'collected'       => $num( get_user_meta( $user_id, '_ywpar_points_collected', true ) ),
			'rewarded'        => $num( get_user_meta( $user_id, '_ywpar_rewarded_points', true ) ),
			'used'            => $num( get_user_meta( $user_id, '_ywpar_used_points', true ) ),
			'level'           => sanitize_text_field( (string) get_user_meta( $user_id, '_ywpar_user_level', true ) ),
			'levels_reached'  => $levels,
			'birthday_year'   => $year >= 1900 && $year <= 9999 ? $year : 0,
			'signup_rewarded' => false, // Read from the history instead (a registration entry).
			'profile_done'    => '' !== (string) get_user_meta( $user_id, '_ywpar_completed_profile', true ),
			'has_data'        => '' !== (string) $balance_raw,
		);
	}

	public function history( int $user_id ): array {
		$log = $this->log();
		if ( null === $log || $user_id <= 0 ) {
			return array();
		}
		// Fixed column and direction only: YITH places these two values in its query as given.
		$rows = $log->get_items(
			array(
				'user_id'   => $user_id,
				'per_pages' => -1,
				'page'      => 1,
				'orderby'   => 'id',
				'order'     => 'ASC',
			)
		);
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row = (array) $row;
			if ( (int) ( $row['user_id'] ?? 0 ) !== $user_id ) {
				continue;
			}
			$out[] = array(
				'id'           => (int) ( $row['id'] ?? 0 ),
				'action'       => sanitize_key( (string) ( $row['action'] ?? '' ) ),
				'order_id'     => (int) ( $row['order_id'] ?? 0 ),
				'amount'       => (int) ( $row['amount'] ?? 0 ),
				'date_earning' => self::datetime( (string) ( $row['date_earning'] ?? '' ) ),
				'cancelled'    => self::datetime( (string) ( $row['cancelled'] ?? '' ) ),
				'description'  => sanitize_text_field( (string) ( $row['description'] ?? '' ) ),
				'info'         => is_scalar( $row['info'] ?? '' ) ? (string) ( $row['info'] ?? '' ) : (string) wp_json_encode( $row['info'] ),
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return array( $a['date_earning'], $a['id'] ) <=> array( $b['date_earning'], $b['id'] );
			}
		);
		return $out;
	}

	/**
	 * A tier picture stored there as an attachment id or as a URL, mapped to a usable picture in this
	 * site's media library (0 when there is none). Nothing is downloaded from elsewhere.
	 *
	 * @param mixed $raw
	 */
	private static function level_image( $raw ): int {
		if ( is_array( $raw ) ) {
			$raw = $raw['id'] ?? ( $raw['url'] ?? '' );
		}
		if ( is_numeric( $raw ) ) {
			return \Moksafopoi\Support\ImageField::sanitize( (int) $raw );
		}
		if ( is_string( $raw ) && '' !== $raw ) {
			return \Moksafopoi\Support\ImageField::from_local_url( $raw );
		}
		return 0;
	}

	public function levels(): array {
		$rewards = array();
		$option  = get_option( 'ywpar_points_on_levels', array() );
		$list    = is_array( $option ) && isset( $option['list'] ) && is_array( $option['list'] ) ? $option['list'] : array();
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['level'] ) ) {
				$rewards[ (int) $entry['level'] ] = max( 0, (int) ( $entry['points'] ?? 0 ) );
			}
		}
		if ( 'yes' !== get_option( 'ywpar_enable_point_on_achieve_level_exp', 'no' ) ) {
			$rewards = array();
		}

		$posts = get_posts(
			array(
				'post_type'      => 'ywpar-level-badge',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$out = array();
		foreach ( $posts as $post ) {
			$id    = (int) $post->ID;
			$range = get_post_meta( $id, '_points_to_collect', true );
			// Stored as a range {from, to}; the tier starts at "from".
			$from      = is_array( $range ) ? ( $range['from'] ?? 0 ) : $range;
			$image_raw = get_post_meta( $id, '_image', true );
			$out[]     = array(
				'id'        => $id,
				'label'     => sanitize_text_field( (string) $post->post_title ),
				'threshold' => is_numeric( $from ) ? max( 0, (int) $from ) : 0,
				'reward'    => $rewards[ $id ] ?? 0,
				'image_id'  => self::level_image( $image_raw ),
				'image_set' => ! empty( $image_raw ),
				'color'     => \Moksafopoi\Support\ImageField::color( get_post_meta( $id, '_level_color', true ) ),
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return $a['threshold'] <=> $b['threshold'];
			}
		);
		return $out;
	}

	public function expiry_days(): int {
		if ( 'yes' !== get_option( 'ywpar_enable_expiration_point', 'no' ) ) {
			return 0;
		}
		$setting = get_option( 'ywpar_days_before_expiration', array() );
		$number  = is_array( $setting ) ? (int) ( $setting['number'] ?? 0 ) : (int) $setting;
		$unit    = is_array( $setting ) ? (string) ( $setting['time'] ?? 'days' ) : 'days';
		if ( $number <= 0 ) {
			return 0;
		}
		if ( 'months' === $unit ) {
			return $number * 30;
		}
		if ( 'years' === $unit ) {
			return $number * 365;
		}
		return $number;
	}

	public function settings_summary(): array {
		$plain = static function ( $value ): string {
			return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : sanitize_text_field( (string) wp_json_encode( $value ) );
		};
		$out = array();
		foreach (
			array(
				'ywpar_earn_points_conversion_rate'     => __( 'Earning rate', 'moksa-points-for-woocommerce' ),
				'ywpar_rewards_conversion_rate'         => __( 'Redemption rate', 'moksa-points-for-woocommerce' ),
				'ywpar_minimum_amount_to_redeem'        => __( 'Minimum order to redeem', 'moksa-points-for-woocommerce' ),
				'ywpar_max_percentual_discount'         => __( 'Maximum discount per order', 'moksa-points-for-woocommerce' ),
				'ywpar_order_status_to_earn_points'     => __( 'Order status that earns points', 'moksa-points-for-woocommerce' ),
				'ywpar_days_before_expiration'          => __( 'Points expire after', 'moksa-points-for-woocommerce' ),
				'ywpar_points_on_birthday'              => __( 'Birthday points', 'moksa-points-for-woocommerce' ),
				'ywpar_birthday_date_format'            => __( 'Birthday format', 'moksa-points-for-woocommerce' ),
				'ywpar_points_on_registration'          => __( 'Registration points', 'moksa-points-for-woocommerce' ),
				'ywpar_points_on_completed_profile'     => __( 'Completed profile points', 'moksa-points-for-woocommerce' ),
				'ywpar_review_exp'                      => __( 'Review points', 'moksa-points-for-woocommerce' ),
				'ywpar_my_account_page_endpoint'        => __( 'My Account endpoint', 'moksa-points-for-woocommerce' ),
				'ywpar_points_label_plural'             => __( 'Points label', 'moksa-points-for-woocommerce' ),
			) as $option => $label
		) {
			$value = get_option( $option, null );
			if ( null !== $value ) {
				$out[ $label ] = $plain( $value );
			}
		}
		return $out;
	}

	/** YITH's points log object, or null. */
	private function log(): ?object {
		if ( ! function_exists( 'yith_points' ) ) {
			return null;
		}
		$main = yith_points();
		$log  = is_object( $main ) && isset( $main->points_log ) ? $main->points_log : null;
		return is_object( $log ) && method_exists( $log, 'get_items' ) ? $log : null;
	}

	/**
	 * Every integer found at any depth (YITH nests its "levels reached" list deeper on every save).
	 *
	 * @param mixed $value
	 * @return array<int,int>
	 */
	public static function flatten_ints( $value ): array {
		$out   = array();
		$stack = array( $value );
		$guard = 0;
		while ( array() !== $stack && $guard < 10000 ) {
			++$guard;
			$item = array_pop( $stack );
			if ( is_array( $item ) ) {
				foreach ( $item as $child ) {
					$stack[] = $child;
				}
			} elseif ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) {
				$out[] = (int) $item;
			}
		}
		$out = array_values( array_unique( array_filter( $out ) ) );
		sort( $out );
		return $out;
	}

	/** 'Y-m-d H:i:s', or '' for an empty / zero / unreadable date. */
	private static function datetime( string $value ): string {
		$value = trim( $value );
		if ( '' === $value || 0 === strpos( $value, '0000-00-00' ) ) {
			return '';
		}
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ? $value : '';
	}
}
