<?php
// Refused admin-post requests answer 403, not the default 500.
use Moksafopoi\Modules\Campaign\Screen as CampaignScreen;
use Moksafopoi\Modules\MyAccount\RedeemCode;
use Moksafopoi\Modules\PointsAdmin\LedgerBrowser;
use Moksafopoi\Modules\PointsAdmin\Module as PointsAdmin;
use Moksafopoi\Modules\RewardAdmin\Screen as RewardScreen;
use Moksafopoi\Settings\SettingsScreen;
use Moksafopoi\Support\Migration\ImportScreen;

$die_handler = static function () {
	return static function ( $message, $title = '', $args = array() ) {
		$code = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 500;
		throw new \RuntimeException( 'die:' . $code );
	};
};
add_filter( 'wp_die_handler', $die_handler );
add_filter( 'wp_die_ajax_handler', $die_handler );

$status_of = static function ( callable $cb ): string {
	try {
		$cb();
	} catch ( \RuntimeException $e ) {
		return $e->getMessage();
	}
	return 'no-die';
};

$handlers = array(
	'campaign'        => array( CampaignScreen::class, 'handle' ),
	'ledger export'   => array( LedgerBrowser::class, 'handle_export' ),
	'ledger reverse'  => array( LedgerBrowser::class, 'handle_reverse' ),
	'points batch'    => array( PointsAdmin::class, 'handle_batch' ),
	'points single'   => array( PointsAdmin::class, 'handle_single' ),
	'reward'          => array( RewardScreen::class, 'handle' ),
	'settings save'   => array( SettingsScreen::class, 'handle' ),
	'settings export' => array( SettingsScreen::class, 'handle_export' ),
	'import'          => array( ImportScreen::class, 'handle' ),
);

$cust = t_user( 'st_c' );
wp_set_current_user( $cust );
foreach ( $handlers as $name => $cb ) {
	t_eq( 'customer refused with 403: ' . $name, 'die:403', $status_of( $cb ) );
}
wp_set_current_user( 0 );
t_eq( 'logged-out redeem refused with 403', 'die:403', $status_of( array( RedeemCode::class, 'handle' ) ) );
wp_set_current_user( 1 );

remove_filter( 'wp_die_handler', $die_handler );
remove_filter( 'wp_die_ajax_handler', $die_handler );
