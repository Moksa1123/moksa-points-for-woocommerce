<?php
// Test runner: loads every suite named in /tests/suites.txt (or all *.test.php), writes /out/result.txt.
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\LedgerStore;

$GLOBALS['T'] = array( 'pass' => 0, 'fail' => 0, 'lines' => array() );

function t_ok( string $name, bool $cond, $detail = '' ): void {
	if ( $cond ) {
		++$GLOBALS['T']['pass'];
		$GLOBALS['T']['lines'][] = 'PASS ' . $name;
	} else {
		++$GLOBALS['T']['fail'];
		$GLOBALS['T']['lines'][] = 'FAIL ' . $name . ' :: ' . ( is_scalar( $detail ) ? (string) $detail : wp_json_encode( $detail ) );
	}
}
function t_eq( string $name, $expected, $actual ): void {
	t_ok( $name, $expected === $actual, 'expected ' . var_export( $expected, true ) . ' got ' . var_export( $actual, true ) );
}
function t_user( string $login ): int {
	$id = wp_insert_user(
		array(
			'user_login' => $login . '_' . wp_generate_password( 5, false ),
			'user_pass'  => wp_generate_password(),
			'user_email' => $login . '_' . wp_generate_password( 5, false ) . '@example.invalid',
			'role'       => 'customer',
		)
	);
	return is_wp_error( $id ) ? 0 : (int) $id;
}
function t_section( string $s ): void {
	$GLOBALS['T']['lines'][] = '--- ' . $s;
}

$files = glob( '/tests/*.test.php' );
sort( $files );
$only = getenv( 'SUITES' );
foreach ( $files as $t_file ) {
	t_section( basename( $t_file ) );
	try {
		require $t_file;
	} catch ( \Throwable $e ) {
		t_ok( basename( $t_file ) . ' threw', false, get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
	}
}

$summary = sprintf( "TOTAL pass=%d fail=%d\n", $GLOBALS['T']['pass'], $GLOBALS['T']['fail'] );
file_put_contents( '/out/result.txt', $summary . implode( "\n", $GLOBALS['T']['lines'] ) . "\n" );
echo $summary;
