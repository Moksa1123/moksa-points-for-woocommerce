<?php

declare( strict_types=1 );

namespace Moksafopoi\Modules\StoreApi;

use Moksafopoi\Plugin;
use Moksafopoi\Settings\SettingsScreen;
use Moksafopoi\Support\AdminNav;
use Moksafopoi\Support\Connectors;
use Moksafopoi\Support\Input;
use Moksafopoi\Support\RedirectNotice;

defined( 'ABSPATH' ) || exit;

/**
 * Settings › Connectors: register the outside systems that may call the store-system API, give each one an
 * API key and scopes, and see their last calls. Only for those who run the site (`manage_options`).
 *
 * Making a key (a new connector, or a new key for one) is posted to this page itself and answered on the
 * same request, so the whole key is printed once and never travels through a redirect, an option or a URL.
 * The other actions go through admin-post and come back with a notice.
 */
final class ConnectorsScreen {

	public const PAGE   = 'moksafopoi-settings-connectors';
	public const CAP    = 'manage_options';
	public const ACTION = 'moksafopoi_connector';

	/**
	 * The key just made on this request, shown once.
	 *
	 * @var array{connector:array<string,mixed>,key:string}|null
	 */
	private static ?array $issued = null;

	/** Error of a key request made on this page ('' none). */
	private static string $error = '';

	/**
	 * What the add form sent when it was refused, shown again so nothing ticked is lost.
	 *
	 * @var array{name:string,enabled:bool,scopes:array<int,string>}|null
	 */
	private static ?array $draft = null;

	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * Whether the connectors page exists for the current user. It exists while the store system API module
	 * is off too, and then says how to switch it on.
	 */
	public static function available(): bool {
		return current_user_can( self::CAP );
	}

	/** Whether the store system API module is on. */
	private static function module_on(): bool {
		return Plugin::instance()->modules()->is_enabled( 'storeapi' );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	public static function menu(): void {
		$hook = AdminNav::hidden_page( __( 'Connectors', 'moksa-points-for-woocommerce' ), self::CAP, self::PAGE, array( self::class, 'render' ) );
		if ( '' !== $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	// ---------------------------------------------------------------- render

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$all     = Connectors::all();
		$edit_id = sanitize_key( Input::get( 'edit' ) );
		$editing = '' !== $edit_id ? Connectors::get( $edit_id ) : null;
		if ( null !== self::$issued ) {
			$editing = Connectors::get( (string) self::$issued['connector']['id'] );
		}

		echo '<div class="wrap moksafopoi-settings-screen"><div class="mowp-shell" data-ns="moksa-points-for-woocommerce">';
		echo '<div class="mowp-intro"><h1>' . esc_html__( 'Connectors', 'moksa-points-for-woocommerce' ) . '</h1>'
			. '<p>' . esc_html__( 'Outside systems (an ERP, a POS) that may call the store system points API. Each one gets its own API key and may only use the scopes ticked here. No WordPress account is needed.', 'moksa-points-for-woocommerce' ) . '</p></div>';
		SettingsScreen::render_nav( 'connectors' );
		self::render_notice();
		if ( ! self::module_on() ) {
			self::render_module_off();
			echo '</div></div>';
			return;
		}
		self::render_issued();

		self::render_list( $all );
		if ( null !== $editing ) {
			self::render_edit( $editing );
		} else {
			self::render_add();
		}
		self::render_legacy();

		echo '</div></div>';
	}

	/** The page while the store system API module is off: what it is for and a button that switches it on. */
	private static function render_module_off(): void {
		$ledger = Plugin::instance()->modules()->is_enabled( 'ledger' );
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'The store system API is off', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<p>' . esc_html__( 'Connectors call the store system API, which is switched off on this site. Switch it on first; then add a connector here and give its API key to the outside system. Until a connector or the earlier access rules let a call in, the API refuses every call.', 'moksa-points-for-woocommerce' ) . '</p>';
		if ( ! $ledger ) {
			echo '<p>' . esc_html__( 'The store system API needs the points ledger, so the button switches the ledger on too.', 'moksa-points-for-woocommerce' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="enable">';
		wp_nonce_field( self::ACTION . '_enable' );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Switch on the store system API', 'moksa-points-for-woocommerce' ) . '</button></p>';
		echo '</form></div></div>';
	}

	/** @return array<string,array{0:string,1:string}> */
	private static function messages(): array {
		return array(
			'enabled'     => array( 'success', __( 'The store system API is on. Add a connector to make its API key.', 'moksa-points-for-woocommerce' ) ),
			'saved'       => array( 'success', __( 'Connector saved.', 'moksa-points-for-woocommerce' ) ),
			'deleted'     => array( 'success', __( 'Connector deleted. Its API keys stopped working at once.', 'moksa-points-for-woocommerce' ) ),
			'revoked'     => array( 'success', __( 'API key revoked. It stopped working at once.', 'moksa-points-for-woocommerce' ) ),
			'legacy'      => array( 'success', __( 'Saved.', 'moksa-points-for-woocommerce' ) ),
			'name'        => array( 'error', __( 'Give the connector a name.', 'moksa-points-for-woocommerce' ) ),
			'missing'     => array( 'error', __( 'That connector no longer exists.', 'moksa-points-for-woocommerce' ) ),
			'confirm'     => array( 'error', __( 'Tick the box to confirm.', 'moksa-points-for-woocommerce' ) ),
			'keys_full'   => array( 'error', __( 'This connector already has two keys. Revoke one before making another.', 'moksa-points-for-woocommerce' ) ),
			'confirm_now' => array( 'error', __( 'Tick the box to confirm that the current keys stop working at once.', 'moksa-points-for-woocommerce' ) ),
		);
	}

	private static function render_notice(): void {
		$key      = '' !== self::$error ? self::$error : sanitize_key( (string) RedirectNotice::get( 'moksafopoi_c' ) );
		$messages = self::messages();
		if ( isset( $messages[ $key ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $key ][0] ) . ' inline"><p>' . esc_html( $messages[ $key ][1] ) . '</p></div>';
		}
	}

	/** The key made on this request: printed once, here and nowhere else. */
	private static function render_issued(): void {
		if ( null === self::$issued ) {
			return;
		}
		$key = self::$issued['key'];
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">'
			. esc_html(
				sprintf(
					/* translators: %s: connector name. */
					__( 'API key for %s', 'moksa-points-for-woocommerce' ),
					(string) self::$issued['connector']['name']
				)
			) . '</div><div class="mowp-panel__body">';
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Copy this key now. It is shown only this once; afterwards only its last four characters are kept.', 'moksa-points-for-woocommerce' ) . '</strong></p></div>';
		echo '<p><label for="moksafopoi-c-key">' . esc_html__( 'API key', 'moksa-points-for-woocommerce' ) . '</label><br>'
			. '<input type="text" id="moksafopoi-c-key" class="large-text code" readonly autocomplete="off" spellcheck="false" value="' . esc_attr( $key ) . '"></p>';
		$scopes = (array) ( self::$issued['connector']['scopes'] ?? array() );
		$labels = array_map( array( self::class, 'scope_label' ), $scopes );
		echo '<p><strong>' . esc_html(
			array() === $labels
				? __( 'This key can do nothing yet: its connector has no scope ticked.', 'moksa-points-for-woocommerce' )
				: sprintf(
					/* translators: %s: list of what the key may do, separated by commas. */
					__( 'This key can: %s', 'moksa-points-for-woocommerce' ),
					implode( wp_get_list_item_separator(), $labels )
				)
		) . '</strong></p>';
		echo '<p class="description">' . esc_html__( 'Give it to the outside system over a safe channel. It sends the key with every call; to check that it works, call the health endpoint:', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<p><code style="word-break:break-all">curl -H "Authorization: Bearer ' . esc_html( $key ) . '" ' . esc_html( rest_url( Module::NS . '/health' ) ) . '</code></p>';
		echo '</div></div>';
	}

	/** @param array<string,array<string,mixed>> $all */
	private static function render_list( array $all ): void {
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Registered connectors', 'moksa-points-for-woocommerce' ) . '</div>';
		if ( array() === $all ) {
			echo '<div class="mowp-panel__body"><p class="mowp-panel__empty">' . esc_html__( 'No connectors yet. Until one is added, only accounts using the earlier access rules can call the API (see the bottom of this page).', 'moksa-points-for-woocommerce' ) . '</p></div></div>';
			return;
		}
		echo '<div class="mowp-panel__body moksafopoi-flush"><div style="overflow-x:auto"><table class="widefat striped" style="min-width:720px"><thead><tr>'
			. '<th>' . esc_html__( 'Name', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Status', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'API keys', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Scopes', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Last call', 'moksa-points-for-woocommerce' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $all as $row ) {
			$calls = Connectors::calls( (string) $row['id'] );
			$keys  = Connectors::live_keys( $row );
			echo '<tr><td><strong><a href="' . esc_url( self::url( array( 'edit' => (string) $row['id'] ) ) ) . '">' . esc_html( (string) $row['name'] ) . '</a></strong>'
				. ' <code>' . esc_html( (string) $row['id'] ) . '</code>';
			if ( array() !== $calls ) {
				self::render_log( (string) $row['id'], false );
			}
			echo '</td><td>' . ( $row['enabled'] ? esc_html__( 'On', 'moksa-points-for-woocommerce' ) : esc_html__( 'Off', 'moksa-points-for-woocommerce' ) ) . '</td><td>';
			if ( array() === $keys ) {
				echo '<em>' . esc_html__( 'No key', 'moksa-points-for-woocommerce' ) . '</em>';
			} else {
				echo esc_html( implode( ', ', array_map( static fn( $k ): string => '…' . $k['hint'], $keys ) ) );
			}
			echo '</td><td>' . esc_html( implode( ', ', array_map( array( self::class, 'scope_label' ), (array) $row['scopes'] ) ) ) . '</td><td>';
			if ( array() === $calls ) {
				echo '—';
			} else {
				echo esc_html( self::when( (int) $calls[0]['time'] ) . ' · ' . (string) $calls[0]['status'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></div></div>';
	}

	/** @param array<int,array<string,mixed>> $calls */
	private static function render_calls( array $calls, bool $legacy ): void {
		echo '<div style="overflow-x:auto"><table class="widefat" style="margin-top:6px;min-width:560px"><thead><tr>'
			. '<th>' . esc_html__( 'Time', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html( $legacy ? __( 'Account', 'moksa-points-for-woocommerce' ) : __( 'Key', 'moksa-points-for-woocommerce' ) ) . '</th>'
			. '<th>' . esc_html__( 'Request', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Result', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<th>' . esc_html__( 'Time taken', 'moksa-points-for-woocommerce' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $calls as $call ) {
			$result = (string) $call['status'];
			if ( '' !== $call['code'] ) {
				$result .= ' ' . $call['code'] . ( '' !== $call['reason'] ? ' (' . $call['reason'] . ')' : '' );
			}
			echo '<tr><td>' . esc_html( self::when( (int) $call['time'] ) ) . '</td>';
			if ( $legacy ) {
				$user = get_userdata( (int) $call['user_id'] );
				echo '<td>' . esc_html( $user instanceof \WP_User ? $user->user_login : '#' . (int) $call['user_id'] ) . '</td>';
			} else {
				echo '<td>' . esc_html( '' !== $call['hint'] ? '…' . $call['hint'] : '—' ) . '</td>';
			}
			echo '<td><code>' . esc_html( $call['method'] . ' ' . $call['route'] ) . '</code></td>'
				. '<td>' . esc_html( $result ) . '</td>'
				. '<td>' . esc_html( (int) $call['ms'] . ' ms' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Name, switch and scopes: the fields shared by the add and edit forms. */
	private static function render_fields( array $row ): void {
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="moksafopoi-c-name">' . esc_html__( 'Name', 'moksa-points-for-woocommerce' ) . '</label></th>'
			. '<td><input type="text" id="moksafopoi-c-name" name="name" maxlength="60" class="regular-text" value="' . esc_attr( (string) $row['name'] ) . '" required></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'moksa-points-for-woocommerce' ) . '</th>'
			. '<td><label><input type="checkbox" name="enabled" value="1"' . checked( (bool) $row['enabled'], true, false ) . '> ' . esc_html__( 'On: this connector may call the API', 'moksa-points-for-woocommerce' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Scopes', 'moksa-points-for-woocommerce' ) . '</th><td>';
		foreach ( Connectors::scopes() as $scope ) {
			echo '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="scopes[]" value="' . esc_attr( $scope ) . '"' . checked( in_array( $scope, (array) $row['scopes'], true ), true, false ) . '> '
				. esc_html( self::scope_label( $scope ) ) . ' <code>' . esc_html( $scope ) . '</code></label>';
		}
		echo '<p class="description">' . esc_html__( 'Adding or deducting points and finding members also need reading, so it is ticked along with them when saved.', 'moksa-points-for-woocommerce' ) . '</p>';
		if ( ! in_array( 'points:write', (array) $row['scopes'], true ) ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: label of the add-or-deduct scope. */
					__( 'To let the outside system add or deduct points, tick "%s".', 'moksa-points-for-woocommerce' ),
					self::scope_label( 'points:write' )
				)
			) . '</p>';
		}
		echo '</td></tr></tbody></table>';
	}

	private static function render_add(): void {
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Add a connector', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<form method="post" action="' . esc_url( self::url() ) . '" autocomplete="off">';
		echo '<input type="hidden" name="do" value="create">';
		wp_nonce_field( self::ACTION . '_create' );
		self::render_fields(
			self::$draft ?? array(
				'name'    => '',
				'enabled' => true,
				'scopes'  => array( 'points:read' ),
			)
		);
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Add connector and make an API key', 'moksa-points-for-woocommerce' ) . '</button></p>';
		echo '</form></div></div>';
	}

	/** @param array<string,mixed> $row */
	private static function render_edit( array $row ): void {
		$id = (string) $row['id'];
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Edit connector', 'moksa-points-for-woocommerce' ) . ' <code>' . esc_html( $id ) . '</code></div><div class="mowp-panel__body">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="save">';
		echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( self::ACTION . '_save' );
		self::render_fields( $row );
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save connector', 'moksa-points-for-woocommerce' ) . '</button>'
			. ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Cancel', 'moksa-points-for-woocommerce' ) . '</a></p>';
		echo '</form></div></div>';

		self::render_keys( $row );

		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Delete connector', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="delete">';
		echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( self::ACTION . '_delete' );
		echo '<label><input type="checkbox" name="confirm" value="1"> ' . esc_html__( 'Delete this connector, its API keys and its call log. The outside system stops working at once.', 'moksa-points-for-woocommerce' ) . '</label> ';
		echo '<button type="submit" class="button button-link-delete">' . esc_html__( 'Delete connector', 'moksa-points-for-woocommerce' ) . '</button>';
		echo '</form></div></div>';
	}

	/** @param array<string,mixed> $row */
	private static function render_keys( array $row ): void {
		$id   = (string) $row['id'];
		$now  = time();
		$keys = (array) $row['keys'];
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'API keys', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		if ( array() === $keys ) {
			echo '<p>' . esc_html__( 'This connector has no API key yet, so it cannot call the API.', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			echo '<div style="overflow-x:auto"><table class="widefat striped" style="min-width:640px"><thead><tr>'
				. '<th>' . esc_html__( 'Key', 'moksa-points-for-woocommerce' ) . '</th>'
				. '<th>' . esc_html__( 'Made', 'moksa-points-for-woocommerce' ) . '</th>'
				. '<th>' . esc_html__( 'Last used', 'moksa-points-for-woocommerce' ) . '</th>'
				. '<th>' . esc_html__( 'Expires', 'moksa-points-for-woocommerce' ) . '</th>'
				. '<th></th></tr></thead><tbody>';
			foreach ( $keys as $key ) {
				$used    = Connectors::last_used( $id, (string) $key['key_id'] );
				$expires = (int) $key['expires'];
				echo '<tr><td><code>…' . esc_html( (string) $key['hint'] ) . '</code></td>'
					. '<td>' . esc_html( self::when( (int) $key['created'] ) ) . '</td>'
					. '<td>' . ( $used > 0 ? esc_html( self::when( $used ) ) : '—' ) . '</td><td>';
				if ( 0 === $expires ) {
					echo '—';
				} elseif ( $expires <= $now ) {
					echo '<em>' . esc_html__( 'Expired', 'moksa-points-for-woocommerce' ) . '</em>';
				} else {
					echo esc_html( self::when( $expires ) );
				}
				echo '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
				echo '<input type="hidden" name="do" value="revoke">';
				echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
				echo '<input type="hidden" name="key_id" value="' . esc_attr( (string) $key['key_id'] ) . '">';
				wp_nonce_field( self::ACTION . '_revoke' );
				echo '<label><input type="checkbox" name="confirm" value="1"> ' . esc_html__( 'Confirm', 'moksa-points-for-woocommerce' ) . '</label> ';
				echo '<button type="submit" class="button button-link-delete">' . esc_html__( 'Revoke', 'moksa-points-for-woocommerce' ) . '</button>';
				echo '</form></td></tr>';
			}
			echo '</tbody></table></div>';
		}

		echo '<form method="post" action="' . esc_url( self::url( array( 'edit' => $id ) ) ) . '" autocomplete="off" style="margin-top:16px">';
		echo '<input type="hidden" name="do" value="newkey">';
		echo '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( self::ACTION . '_newkey' );
		echo '<p><strong>' . esc_html__( 'Make a new key', 'moksa-points-for-woocommerce' ) . '</strong></p>';
		echo '<p><label><input type="radio" name="mode" value="keep" checked> ' . esc_html__( 'Normal change: the current key keeps working for 24 hours, so the outside system can switch over without a break.', 'moksa-points-for-woocommerce' ) . '</label></p>';
		echo '<p><label><input type="radio" name="mode" value="now"> ' . esc_html__( 'Revoke at once: the current keys stop working now. Use this when a key may have leaked.', 'moksa-points-for-woocommerce' ) . '</label><br>'
			. '<label style="margin-left:24px"><input type="checkbox" name="confirm_now" value="1"> ' . esc_html__( 'I understand the outside system stops working until it has the new key.', 'moksa-points-for-woocommerce' ) . '</label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Make a new key', 'moksa-points-for-woocommerce' ) . '</button></p>';
		echo '</form></div></div>';
	}

	private static function render_legacy(): void {
		$on    = Connectors::legacy_on();
		$calls = Connectors::calls( Connectors::LEGACY_LOG );
		echo '<div class="mowp-panel mowp-panel--wide"><div class="mowp-panel__head">' . esc_html__( 'Earlier access rules', 'moksa-points-for-woocommerce' ) . '</div><div class="mowp-panel__body">';
		echo '<p class="description">' . esc_html__( 'Before connectors, a shop manager account (or one with the Points API role) called the API with an application password. While this is on, such calls keep working as before. Give each outside system a connector and an API key, check below that no calls arrive the earlier way any more, then switch this off.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		echo '<input type="hidden" name="do" value="legacy">';
		wp_nonce_field( self::ACTION . '_legacy' );
		echo '<label><input type="checkbox" name="legacy" value="1"' . checked( $on, true, false ) . '> ' . esc_html__( 'Allow calls without an API key, the earlier way', 'moksa-points-for-woocommerce' ) . '</label>';
		echo ' <button type="submit" class="button">' . esc_html__( 'Save', 'moksa-points-for-woocommerce' ) . '</button>';
		echo '</form>';
		$review = $on ? Connectors::review() : array();
		if ( array() !== $review ) {
			$names = array();
			foreach ( $review as $uid ) {
				$user    = get_userdata( $uid );
				$names[] = $user instanceof \WP_User ? $user->user_login : '#' . $uid;
			}
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: comma-separated account logins. */
					__( 'These accounts were tied to a connector, or refused, before this version: %s. They now follow the earlier rules again, so they may call the API if their role allows it. Check their role and application passwords.', 'moksa-points-for-woocommerce' ),
					implode( ', ', $names )
				)
			) . '</p></div>';
		}
		if ( array() === $calls ) {
			echo '<p>' . esc_html__( 'No calls the earlier way are recorded.', 'moksa-points-for-woocommerce' ) . '</p>';
		} else {
			$accounts = array();
			foreach ( $calls as $call ) {
				$uid = (int) $call['user_id'];
				if ( ! isset( $accounts[ $uid ] ) ) {
					$accounts[ $uid ] = (int) $call['time'];
				}
			}
			echo '<p><strong>' . esc_html__( 'Accounts that called the earlier way', 'moksa-points-for-woocommerce' ) . '</strong></p><ul>';
			foreach ( $accounts as $uid => $time ) {
				$user = get_userdata( $uid );
				echo '<li>' . esc_html(
					sprintf(
						/* translators: 1: account login, 2: date and time of its last call. */
						__( '%1$s, last call %2$s', 'moksa-points-for-woocommerce' ),
						$user instanceof \WP_User ? $user->user_login : '#' . $uid,
						self::when( $time )
					)
				) . '</li>';
			}
			echo '</ul>';
			self::render_log( Connectors::LEGACY_LOG, true );
		}
		echo '</div></div>';
	}

	/** Call log of one connector (or of the earlier way): last success of each request, then the failed calls. */
	private static function render_log( string $id, bool $legacy ): void {
		$ok   = Connectors::last_successes( $id );
		$fail = Connectors::failed_calls( $id );
		$head = $legacy
			/* translators: 1: number of different requests with a success kept, 2: number of failed calls kept. */
			? __( 'Calls the earlier way: last success of %1$d requests, %2$d failed calls', 'moksa-points-for-woocommerce' )
			/* translators: 1: number of different requests with a success kept, 2: number of failed calls kept. */
			: __( 'Call log: last success of %1$d requests, %2$d failed calls', 'moksa-points-for-woocommerce' );
		echo '<details><summary>' . esc_html( sprintf( $head, count( $ok ), count( $fail ) ) ) . '</summary>';
		echo '<h4 style="margin:10px 0 4px">' . esc_html__( 'Last success of each request', 'moksa-points-for-woocommerce' ) . '</h4>';
		echo '<p class="description">' . esc_html__( 'One line per request (method, route and key or account). The time is when the line was last written: another success of the same request less than a minute later does not change it, so the latest call can be up to a minute later than shown.', 'moksa-points-for-woocommerce' ) . '</p>';
		if ( array() === $ok ) {
			echo '<p><em>' . esc_html__( 'None yet.', 'moksa-points-for-woocommerce' ) . '</em></p>';
		} else {
			self::render_calls( $ok, $legacy );
		}
		echo '<h4 style="margin:14px 0 4px">' . esc_html(
			sprintf(
				/* translators: %d: how many failed calls are kept. */
				__( 'Failed calls (each of the last %d)', 'moksa-points-for-woocommerce' ),
				Connectors::LOG_MAX
			)
		) . '</h4>';
		if ( array() === $fail ) {
			echo '<p><em>' . esc_html__( 'None yet.', 'moksa-points-for-woocommerce' ) . '</em></p>';
		} else {
			self::render_calls( $fail, $legacy );
		}
		echo '<p class="description">' . esc_html__( 'Points added or deducted are all in the ledger, one line each.', 'moksa-points-for-woocommerce' ) . '</p>';
		echo '</details>';
	}

	public static function scope_label( string $scope ): string {
		$labels = array(
			'points:read'           => __( 'Read balances and the ledger', 'moksa-points-for-woocommerce' ),
			'points:write'          => __( 'Add or deduct points', 'moksa-points-for-woocommerce' ),
			'points:members:lookup' => __( 'Find a member by e-mail, phone or LINE ID', 'moksa-points-for-woocommerce' ),
		);
		return $labels[ $scope ] ?? $scope;
	}

	private static function when( int $time ): string {
		return $time > 0 ? wp_date( 'Y-m-d H:i:s', $time ) : '';
	}

	// ---------------------------------------------------------------- key requests (answered on this page)

	/**
	 * Before the page is drawn: make a connector with its first key, or a new key, and keep the whole key
	 * for this request only.
	 */
	public static function load(): void {
		self::$issued = null;
		self::$error  = '';
		self::$draft  = null;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : '';
		$do     = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'post' !== $method || ! in_array( $do, array( 'create', 'newkey' ), true ) || ! self::module_on() ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage connectors.', 'moksa-points-for-woocommerce' ), 403 );
		}
		check_admin_referer( self::ACTION . '_' . $do );
		nocache_headers();

		if ( 'create' === $do ) {
			$scopes = isset( $_POST['scopes'] ) && is_array( $_POST['scopes'] )
				? array_values( array_filter( array_map( 'sanitize_text_field', wp_unslash( $_POST['scopes'] ) ) ) )
				: array();
			$input  = array(
				'name'    => isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'enabled' => ! empty( $_POST['enabled'] ),
				'scopes'  => array_values( array_intersect( Connectors::scopes(), $scopes ) ),
			);
			$saved  = Connectors::save( $input );
			if ( $saved instanceof \WP_Error ) {
				self::$error = 'moksafopoi_connector_name' === $saved->get_error_code() ? 'name' : 'missing';
				self::$draft = $input;
				return;
			}
			self::issue( (string) $saved['id'], true );
			return;
		}

		$id   = isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$mode = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$keep = 'now' !== $mode;
		if ( ! $keep && empty( $_POST['confirm_now'] ) ) {
			self::$error = 'confirm_now';
			return;
		}
		self::issue( $id, $keep );
	}

	private static function issue( string $id, bool $keep ): void {
		$made = Connectors::issue_key( $id, $keep );
		if ( $made instanceof \WP_Error ) {
			self::$error = 'moksafopoi_connector_keys_full' === $made->get_error_code() ? 'keys_full' : 'missing';
			return;
		}
		self::$issued = $made;
	}

	// ---------------------------------------------------------------- other actions (admin-post)

	public static function handle(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage connectors.', 'moksa-points-for-woocommerce' ), 403 );
		}
		$do = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( ! in_array( $do, array( 'enable', 'save', 'delete', 'revoke', 'legacy' ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'moksa-points-for-woocommerce' ), 400 );
		}
		check_admin_referer( self::ACTION . '_' . $do );
		$id = isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';

		if ( 'enable' === $do ) {
			if ( ! Plugin::instance()->modules()->is_enabled( 'ledger' ) ) {
				self::set_option( 'moksafopoi_ledger_enabled', 'yes' );
			}
			self::set_option( 'moksafopoi_storeapi_enabled', 'yes' );
			self::back( array( 'moksafopoi_c' => 'enabled' ) );
		}
		if ( ! self::module_on() ) {
			self::back( array() );
		}

		if ( 'legacy' === $do ) {
			self::set_option( Connectors::LEGACY, empty( $_POST['legacy'] ) ? 'no' : 'yes' );
			if ( empty( $_POST['legacy'] ) ) {
				delete_option( Connectors::REVIEW );
			}
			self::back( array( 'moksafopoi_c' => 'legacy' ) );
		}

		if ( 'delete' === $do || 'revoke' === $do ) {
			if ( empty( $_POST['confirm'] ) ) {
				self::back(
					array(
						'moksafopoi_c' => 'confirm',
						'edit'         => $id,
					)
				);
			}
			if ( 'delete' === $do ) {
				self::back( array( 'moksafopoi_c' => Connectors::delete( $id ) ? 'deleted' : 'missing' ) );
			}
			$key_id = isset( $_POST['key_id'] ) && is_string( $_POST['key_id'] ) ? sanitize_key( wp_unslash( $_POST['key_id'] ) ) : '';
			self::back(
				array(
					'moksafopoi_c' => Connectors::revoke_key( $id, $key_id ) ? 'revoked' : 'missing',
					'edit'         => $id,
				)
			);
		}

		$scopes = isset( $_POST['scopes'] ) && is_array( $_POST['scopes'] )
			? array_values( array_filter( array_map( 'sanitize_text_field', wp_unslash( $_POST['scopes'] ) ) ) )
			: array();
		$saved  = Connectors::save(
			array(
				'id'      => $id,
				'name'    => isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'enabled' => ! empty( $_POST['enabled'] ),
				'scopes'  => $scopes,
			)
		);
		if ( $saved instanceof \WP_Error ) {
			self::back(
				array(
					'moksafopoi_c' => 'moksafopoi_connector_name' === $saved->get_error_code() ? 'name' : 'missing',
					'edit'         => $id,
				)
			);
		}
		self::back(
			array(
				'moksafopoi_c' => 'saved',
				'edit'         => $id,
			)
		);
	}

	/**
	 * @param array<string,string> $args
	 * @return never
	 */
	/** Change a switch from this page and record it in the settings audit log, like the settings screen does. */
	private static function set_option( string $key, string $value ): void {
		$old = get_option( $key, null );
		update_option( $key, $value, true );
		\Moksafopoi\Support\SettingsAudit::record( $key, $old, $value, 'ui' );
	}

	private static function back( array $args ): void {
		$flags = array( 'moksafopoi_c' => (string) ( $args['moksafopoi_c'] ?? '' ) );
		unset( $args['moksafopoi_c'] );
		wp_safe_redirect( RedirectNotice::url( $flags, self::url( array_filter( $args ) ) ) );
		exit;
	}

	private function __construct() {}
}
