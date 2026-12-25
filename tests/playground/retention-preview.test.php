<?php
// Compacting old ledger entries only previews: no request to the tools page may change the ledger.
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Settings\SettingsScreen;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\Retention;

$rp_ago  = static fn( int $days ): string => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
$rp_n    = 0;
$rp_row  = static function ( int $user, int $points, string $type, int $days_ago, ?int $expired_days_ago = null ) use ( &$rp_n, $rp_ago ): void {
	++$rp_n;
	LedgerStore::insert_ignore(
		array(
			'user_id'         => $user,
			'points_delta'    => $points,
			'amount_delta'    => 0.0,
			'balance_after'   => 0,
			'type'            => $type,
			'source'          => 'rp_test',
			'source_ref'      => 'rp' . $rp_n,
			'idempotency_key' => sha1( 'rp' . $rp_n ),
			'order_id'        => 0,
			'note'            => '',
			'meta'            => null,
			'created_by'      => 0,
			'created_at'      => $rp_ago( $days_ago ),
			'expires_at'      => null === $expired_days_ago ? null : $rp_ago( $expired_days_ago ),
		)
	);
};
/** Every ledger row, byte for byte. */
$rp_table = static function (): array {
	global $wpdb;
	return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', LedgerStore::table() ), ARRAY_A );
};
$rp_post = static function ( array $post ): string {
	$_POST    = $post + array(
		'action'   => SettingsScreen::ACTION,
		'_wpnonce' => wp_create_nonce( SettingsScreen::NONCE ),
	);
	$_REQUEST = $_POST;
	$to       = '';
	$stop     = static function ( $location ) use ( &$to ) {
		$to = (string) $location;
		throw new \RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		SettingsScreen::handle();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	}
	remove_filter( 'wp_redirect', $stop, 1 );
	$_POST    = array();
	$_REQUEST = array();
	return $to;
};

t_section( 'ledger preview: nothing is written' );
$rp_before = Retention::preview( 730 );
$rp_a      = t_user( 'rp_a' );
foreach ( array( array( 100, 'earn', 1000 ), array( 150, 'earn', 990 ), array( -30, 'adjust', 980 ), array( 70, 'earn', 970, -400 ), array( -50, 'redeem', 960 ), array( 300, 'earn', 100 ) ) as $rp_r ) {
	$rp_row( $rp_a, ...$rp_r );
}
$rp_b = t_user( 'rp_b' );
$rp_row( $rp_b, 40, 'earn', 1000 );
Ledger::recompute( $rp_a );
Ledger::recompute( $rp_b );
$rp_rows = $rp_table();
$rp_bal  = Ledger::points( $rp_a );
$rp_uid  = get_current_user_id();
wp_set_current_user( 1 );

$rp_now = Retention::preview( 730 );
t_eq( 'preview counts one more member', 1, $rp_now['users'] - $rp_before['users'] );
t_eq( 'preview counts three old rows (not unexpired, redeemed or recent ones)', 3, $rp_now['rows'] - $rp_before['rows'] );
t_eq( 'preview never goes below one year', substr( $rp_ago( 365 ), 0, 16 ), substr( Retention::preview( 1 )['cutoff'], 0, 16 ) );

$rp_requests = array(
	'run asked for (no preview box)' => array( 'moksafopoi_do_retention' => '1', 'moksafopoi_retention_days' => '730' ),
	'run asked for, shortest age'    => array( 'moksafopoi_do_retention' => '1', 'moksafopoi_retention_days' => '0' ),
	'preview box empty'              => array( 'moksafopoi_do_retention' => '1', 'moksafopoi_retention_days' => '730', 'moksafopoi_retention_dry_run' => '' ),
	'preview'                        => array( 'moksafopoi_do_retention' => '1', 'moksafopoi_retention_days' => '730', 'moksafopoi_retention_dry_run' => '1' ),
);
foreach ( $rp_requests as $rp_name => $rp_request ) {
	$rp_to = $rp_post( $rp_request );
	t_ok( $rp_name . ': comes back as a preview', false !== strpos( $rp_to, 'moksafopoi_retention=preview' ), $rp_to );
	t_ok( $rp_name . ': every ledger row is the same', $rp_rows === $rp_table() );
	$rp_report = get_transient( 'moksafopoi_retention_1' );
	t_eq( $rp_name . ': has a report', true, is_array( $rp_report ) && $rp_report['rows'] >= 3 );
}
Ledger::recompute( $rp_a );
t_eq( 'balance is the same', array( 540, 540 ), array( $rp_bal, Ledger::points( $rp_a ) ) );

ob_start();
( new ReflectionMethod( SettingsScreen::class, 'render_retention_card' ) )->invoke( null );
$rp_html = (string) ob_get_clean();
t_ok( 'the card says it is a preview only', false !== strpos( $rp_html, 'mowp-note--warn' ) );
t_ok( 'the card has no way to ask for a run', false === strpos( $rp_html, 'moksafopoi_retention_dry_run' ) && false === strpos( $rp_html, 'confirm(' ) );
wp_set_current_user( $rp_uid );
