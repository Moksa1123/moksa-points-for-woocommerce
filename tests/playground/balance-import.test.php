<?php
// Balance import: the preview says what the import does, and the same batch never books a row twice.
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Support\BalanceImporter;

t_section( 'balance import' );
$bi_1    = t_user( 'bi_1' );
$bi_2    = t_user( 'bi_2' );
$bi_mail = get_userdata( $bi_1 )->user_email;
require_once ABSPATH . 'wp-admin/includes/file.php';
$bi_file = wp_tempnam( 'bi' );
file_put_contents( $bi_file, "\xEF\xBB\xBFuser,points,credit,note,expires_at\n$bi_mail,1200,50,old,2027-12-31\n$bi_2,300,,,\n$bi_mail,25,,second row,\nnobody@example.invalid,10,,,\n$bi_2,abc,,,\n$bi_2,,,,\n" );
$bi_bal = static fn(): array => array( Ledger::points( $bi_1 ), Ledger::credit( $bi_1 ), Ledger::points( $bi_2 ) );

$bi_preview = BalanceImporter::run( $bi_file, 'bi-batch', true );
t_eq( 'preview writes nothing', array( 0, 0.0, 0 ), $bi_bal() );
$bi_done = BalanceImporter::run( $bi_file, 'bi-batch', false );
t_eq( 'the import does what the preview said', $bi_preview, $bi_done );
t_eq( 'three rows booked, three refused', array( 3, 3 ), array( $bi_done['applied'], $bi_done['failed'] ) );
t_eq( 'balances', array( 1225, 50.0, 300 ), $bi_bal() );
$bi_again = BalanceImporter::run( $bi_file, 'bi-batch', false );
t_eq( 'the same batch again books nothing', array( 0, 3 ), array( $bi_again['applied'], $bi_again['skipped'] ) );
t_eq( 'balances after the second import', array( 1225, 50.0, 300 ), $bi_bal() );
$bi_look = BalanceImporter::run( $bi_file, 'bi-batch', true );
t_eq( 'the preview of a booked batch says so', array( 0, 3 ), array( $bi_look['applied'], $bi_look['skipped'] ) );
wp_delete_file( $bi_file );
