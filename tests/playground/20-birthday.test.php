<?php
use Moksafopoi\Api;
use Moksafopoi\Support\BirthdayIndex;
use Moksafopoi\Modules\EarnTriggers\Module as ET;

// parse
t_eq( 'parse ymd dash', array( 'm' => 12, 'd' => 31 ), BirthdayIndex::parse( '2000-12-31', 'ymd' ) );
t_eq( 'parse ymd slash', array( 'm' => 1, 'd' => 5 ), BirthdayIndex::parse( '1990/01/05', 'ymd' ) );
t_eq( 'parse ymd compact', array( 'm' => 5, 'd' => 12 ), BirthdayIndex::parse( '19900512', 'ymd' ) );
t_eq( 'parse mdy', array( 'm' => 12, 'd' => 31 ), BirthdayIndex::parse( '12/31/2000', 'mdy' ) );
t_eq( 'parse dmy', array( 'm' => 12, 'd' => 31 ), BirthdayIndex::parse( '31/12/2000', 'dmy' ) );
t_eq( 'parse invalid date', null, BirthdayIndex::parse( '2001-02-29', 'ymd' ) );
t_eq( 'parse garbage', null, BirthdayIndex::parse( 'abc', 'ymd' ) );
t_eq( 'parse array', null, BirthdayIndex::parse( array( 1 ), 'ymd' ) );

$today_m = (int) wp_date( 'n' );
$today_d = (int) wp_date( 'j' );
$year    = (int) wp_date( 'Y' );
$bday    = sprintf( '1990-%02d-%02d', $today_m, $today_d );
if ( 2 === $today_m && 29 === $today_d ) {
	$bday = '1992-02-29';
}

// a member whose birthday was stored before the key was configured -> found by the rebuild
$pre = t_user( 'bd_pre' );
update_user_meta( $pre, 'yith_birthday', $bday );

update_option( BirthdayIndex::OPTION_KEY, 'yith_birthday' );
update_option( BirthdayIndex::OPTION_FORMAT, 'ymd' );
BirthdayIndex::rebuild_page( 1 );
t_ok( 'rebuild indexes existing member', in_array( $pre, BirthdayIndex::members_on( $today_m, $today_d, $year ), true ) );

// incremental add / move / delete
$inc = t_user( 'bd_inc' );
update_user_meta( $inc, 'yith_birthday', $bday );
t_ok( 'incremental add', in_array( $inc, BirthdayIndex::members_on( $today_m, $today_d, $year ), true ) );
$other_m = 1 === $today_m ? 2 : 1;
update_user_meta( $inc, 'yith_birthday', sprintf( '1990-%02d-10', $other_m ) );
t_ok( 'moved out of today', ! in_array( $inc, BirthdayIndex::members_on( $today_m, $today_d, $year ), true ) );
t_ok( 'moved into new day', in_array( $inc, BirthdayIndex::members_on( $other_m, 10, $year ), true ) );
delete_user_meta( $inc, 'yith_birthday' );
t_ok( 'removed on delete', ! in_array( $inc, BirthdayIndex::members_on( $other_m, 10, $year ), true ) );

// feb 29 on non-leap year
$leap = t_user( 'bd_leap' );
update_user_meta( $leap, 'yith_birthday', '1992-02-29' );
t_ok( 'feb29 shows on feb28 in 2027', in_array( $leap, BirthdayIndex::members_on( 2, 28, 2027 ), true ) );
t_ok( 'feb29 not on feb28 in 2028', ! in_array( $leap, BirthdayIndex::members_on( 2, 28, 2028 ), true ) );

// award: twice in a row pays once
update_option( 'moksafopoi_birthday_bonus', 8888 );
$before = Api::get_points( $pre );
ET::on_daily_birthday();
ET::on_daily_birthday();
t_eq( 'birthday paid once', $before + 8888, Api::get_points( $pre ) );
$row = \Moksafopoi\Support\LedgerStore::row_for_ref( $pre, 'birthday', ET::birthday_ref( $pre, $year ) );
t_ok( 'birthday ref uses local year', null !== $row );

// marker for this year blocks payment
$mk = t_user( 'bd_mk' );
update_user_meta( $mk, 'yith_birthday', $bday );
\Moksafopoi\Modules\Ledger\Ledger::mark_once( $mk, 'birthday', ET::birthday_ref( $mk, $year ) );
ET::on_daily_birthday();
t_eq( 'already-paid marker blocks birthday', 0, Api::get_points( $mk ) );

delete_option( 'moksafopoi_birthday_bonus' );
delete_option( BirthdayIndex::OPTION_KEY );
