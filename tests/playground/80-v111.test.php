<?php
// 1.1.1: tier / badge pictures, birthday field, completed-profile bonus, referral sign-up reward, privacy.
use Moksafopoi\Api;
use Moksafopoi\Modules\Ledger\Ledger;
use Moksafopoi\Modules\Referral\SignupReward;
use Moksafopoi\Settings\SettingsScreen;
use Moksafopoi\Support\BirthdayField;
use Moksafopoi\Support\BirthdayIndex;
use Moksafopoi\Support\ImageField;
use Moksafopoi\Support\LedgerStore;
use Moksafopoi\Support\Privacy;
use Moksafopoi\Support\ProfileBonus;
use Moksafopoi\Support\ReferralGuard;
use Moksafopoi\Support\Tiers;

function v111_att( string $ext, string $mime, string $bytes ): int {
	$up   = wp_upload_dir();
	$path = trailingslashit( $up['path'] ) . 'v111-' . wp_generate_password( 6, false, false ) . '.' . $ext;
	file_put_contents( $path, $bytes );
	return (int) wp_insert_attachment(
		array(
			'post_mime_type' => $mime,
			'post_title'     => 'v111',
			'post_status'    => 'inherit',
		),
		$path
	);
}
function v111_order( int $user, string $status = 'completed', array $billing = array() ): WC_Order {
	static $product = 0;
	if ( 0 === $product ) {
		$p = new WC_Product_Simple();
		$p->set_name( 'V111' );
		$p->set_regular_price( '1000' );
		$p->set_status( 'publish' );
		$product = (int) $p->save();
	}
	$o = wc_create_order( array( 'customer_id' => $user ) );
	$o->add_product( wc_get_product( $product ), 1 );
	foreach ( $billing as $k => $v ) {
		$o->{'set_' . $k}( $v );
	}
	$o->calculate_totals();
	$o->save();
	$o->set_status( $status );
	$o->save();
	return wc_get_order( $o->get_id() );
}

$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );

// ---------------------------------------------------------------- pictures
t_section( 'pictures' );
$img_png = v111_att( 'png', 'image/png', $png );
$img_svg = v111_att( 'svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
$img_bmp = v111_att( 'bmp', 'image/bmp', 'BM' . str_repeat( "\0", 60 ) );
$img_txt = v111_att( 'txt', 'text/plain', 'hello' );
t_ok( 'png usable', ImageField::usable( $img_png ) );
t_ok( 'svg refused', ! ImageField::usable( $img_svg ) );
t_ok( 'bmp refused (not on list)', ! ImageField::usable( $img_bmp ) );
t_ok( 'text refused', ! ImageField::usable( $img_txt ) );
t_eq( 'post id refused', 0, ImageField::sanitize( (int) wp_insert_post( array( 'post_title' => 'x', 'post_status' => 'publish' ) ) ) );
t_eq( 'colour ok', '#ff0000', ImageField::color( '#ff0000' ) );
t_eq( 'colour word refused', '', ImageField::color( 'red' ) );
t_eq( 'colour script refused', '', ImageField::color( 'javascript:alert(1)' ) );
$html = ImageField::html( $img_png, '"><script>x</script>', 'c' );
t_ok( 'alt escaped', false === stripos( $html, '<script' ) && false !== strpos( $html, '<img' ) );

// upload permission: a customer cannot attach a new picture, keeps the previous one
$cust = t_user( 'v111_cust' );
wp_set_current_user( $cust );
t_eq( 'no upload_files keeps previous', 0, ImageField::from_form( $img_png, 0 ) );
wp_set_current_user( 1 );
t_eq( 'admin may pick', $img_png, ImageField::from_form( $img_png, 0 ) );

// tier ladder import path cleans pictures and colours
$res = SettingsScreen::sanitize_option_for_import(
	Tiers::OPTION,
	array(
		array( 'label' => 'Base', 'threshold' => 0, 'image_id' => $img_svg, 'color' => 'red' ),
		array( 'label' => 'Gold', 'threshold' => 5000, 'image_id' => $img_png, 'color' => '#d4af37' ),
	)
);
$rows = json_decode( (string) $res['value'], true );
t_eq( 'ladder svg dropped', 0, (int) $rows[0]['image_id'] );
t_eq( 'ladder bad colour dropped', '', (string) $rows[0]['color'] );
t_eq( 'ladder png kept', $img_png, (int) $rows[1]['image_id'] );
t_eq( 'ladder colour kept', '#d4af37', (string) $rows[1]['color'] );
update_option( Tiers::OPTION, (string) $res['value'] );
$gold = null;
foreach ( Tiers::ladder() as $t ) {
	if ( 'Gold' === $t['label'] ) {
		$gold = $t;
	}
}
t_ok( 'ladder carries picture', null !== $gold && $img_png === (int) $gold['image_id'] && '#d4af37' === $gold['color'] );

$rich = t_user( 'v111_rich' );
Ledger::record_once( $rich, 6000, 'earn', 'manual', 'v111rich', array() );
$card = \Moksafopoi\Modules\TierLadder\Module::html( $rich );
t_ok( 'tier card shows picture', false !== strpos( $card, '<img' ) );
t_ok( 'tier card colour', false !== strpos( $card, '--moksafopoi-tier-color:#d4af37' ) );

// badges
$res = SettingsScreen::sanitize_option_for_import(
	\Moksafopoi\Modules\Badges\Module::OPTION,
	array(
		array( 'label' => 'Star', 'threshold' => 100, 'icon' => '⭐', 'image_id' => $img_png ),
		array( 'label' => 'Bad', 'threshold' => 200, 'icon' => '<b>', 'image_id' => $img_txt ),
		array( 'label' => '', 'threshold' => 300 ),
	)
);
$b = json_decode( (string) $res['value'], true );
t_eq( 'badge rows kept', 2, count( $b ) );
t_eq( 'badge picture kept', $img_png, (int) $b[0]['image_id'] );
t_eq( 'badge text picture dropped', 0, (int) $b[1]['image_id'] );
update_option( \Moksafopoi\Modules\Badges\Module::OPTION, (string) $res['value'] );
t_eq( 'badge ladder reads picture', $img_png, (int) \Moksafopoi\Modules\Badges\Module::ladder()[0]['image_id'] );

// YITH tier looks
$lvl = (int) wp_insert_post( array( 'post_type' => 'ywpar-level-badge', 'post_status' => 'publish', 'post_title' => 'Y777' ) );
update_post_meta( $lvl, '_points_to_collect', array( 'from' => '777777', 'to' => '888888' ) );
update_post_meta( $lvl, '_image', $img_png );
update_post_meta( $lvl, '_level_color', '#123456' );
$lvl2 = (int) wp_insert_post( array( 'post_type' => 'ywpar-level-badge', 'post_status' => 'publish', 'post_title' => 'Y778' ) );
update_post_meta( $lvl2, '_points_to_collect', array( 'from' => '778000', 'to' => '779000' ) );
update_post_meta( $lvl2, '_image', 'https://elsewhere.invalid/x.png' );
$ladder   = json_decode( (string) get_option( Tiers::OPTION ), true );
$ladder[] = array( 'key' => 'tier_y777', 'label' => 'Y777', 'threshold' => 777777, 'reward' => 0, 'image_id' => 0, 'color' => '' );
$ladder[] = array( 'key' => 'tier_y778', 'label' => 'Y778', 'threshold' => 778000, 'reward' => 0, 'image_id' => 0, 'color' => '' );
update_option( Tiers::OPTION, wp_json_encode( $ladder ) );
$looks = \Moksafopoi\Support\Migration\LegacyJob::importer()->copy_level_looks();
$y     = array();
foreach ( Tiers::ladder() as $t ) {
	$y[ $t['key'] ] = $t;
}
t_eq( 'yith picture copied', $img_png, (int) $y['tier_y777']['image_id'] );
t_eq( 'yith colour copied', '#123456', (string) $y['tier_y777']['color'] );
t_eq( 'remote picture not fetched', 0, (int) $y['tier_y778']['image_id'] );
t_ok( 'missing picture counted', $looks['missing'] >= 1, $looks );
// a picture edited in WordPress after the previous plugin saved its URL ("-e<digits>" file name)
$up      = wp_upload_dir();
$edited  = trailingslashit( $up['path'] ) . 'v111tierpic-e1698775720247.png';
file_put_contents( $edited, $png );
$ed_id   = (int) wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'v111tierpic',
		'post_name'      => 'v111tierpic',
		'post_status'    => 'inherit',
	),
	$edited
);
$orig    = trailingslashit( $up['url'] ) . 'v111tierpic.png';
t_eq( 'edited picture found from original url', $ed_id, ImageField::from_local_url( $orig ) );
t_eq( 'resized url found too', $ed_id, ImageField::from_local_url( trailingslashit( $up['url'] ) . 'v111tierpic-150x150.png' ) );
t_eq( 'other host refused', 0, ImageField::from_local_url( 'https://elsewhere.invalid' . wp_parse_url( $orig, PHP_URL_PATH ) ) );
t_eq( 'other folder refused', 0, ImageField::from_local_url( str_replace( $up['subdir'], '/1999/01', $orig ) ) );

$looks2 = \Moksafopoi\Support\Migration\LegacyJob::importer()->copy_level_looks();
t_eq( 'copy again changes nothing', 0, (int) $looks2['copied'] );

// ---------------------------------------------------------------- birthday field
t_section( 'birthday field' );
delete_option( BirthdayIndex::OPTION_KEY );
update_option( BirthdayField::OPT_MODE, 'checkout' );
update_option( BirthdayField::OPT_EDITABLE, 'once' );
BirthdayField::ensure_key();
t_eq( 'default key filled in', BirthdayField::DEFAULT_KEY, BirthdayIndex::meta_key() );
t_ok( 'parse ok', null !== BirthdayField::parse_input( '1990-05-12' ) );
t_ok( 'parse future refused', null === BirthdayField::parse_input( wp_date( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ) ) );
t_ok( 'parse impossible refused', null === BirthdayField::parse_input( '2001-02-29' ) );
t_ok( 'parse too old refused', null === BirthdayField::parse_input( '1850-01-01' ) );
t_ok( 'parse junk refused', null === BirthdayField::parse_input( '<script>' ) );

$bu = t_user( 'v111_bd' );
wp_set_current_user( $bu );
$_POST['save-account-details-nonce'] = wp_create_nonce( 'save_account_details' );
$_POST['moksafopoi_birthday']        = '1990-05-12';
$err                                 = new WP_Error();
BirthdayField::validate_account( $err, get_userdata( $bu ) );
t_eq( 'valid date no error', 0, count( $err->get_error_codes() ) );
BirthdayField::save_account( $bu );
t_eq( 'saved from account form', '1990-05-12', BirthdayField::get( $bu ) );
t_eq( 'stored raw ymd', '1990-05-12', (string) get_user_meta( $bu, BirthdayField::DEFAULT_KEY, true ) );
$_POST['moksafopoi_birthday'] = '1991-06-13';
BirthdayField::save_account( $bu );
t_eq( 'locked after filled', '1990-05-12', BirthdayField::get( $bu ) );
$_POST['save-account-details-nonce'] = 'bad';
update_option( BirthdayField::OPT_EDITABLE, 'always' );
BirthdayField::save_account( $bu );
t_eq( 'bad nonce ignored', '1990-05-12', BirthdayField::get( $bu ) );
$_POST['save-account-details-nonce'] = wp_create_nonce( 'save_account_details' );
$_POST['moksafopoi_birthday']        = 'nope';
$err                                 = new WP_Error();
BirthdayField::validate_account( $err, get_userdata( $bu ) );
t_eq( 'invalid date error', array( 'moksafopoi_birthday' ), $err->get_error_codes() );
$_POST['moksafopoi_birthday'] = '1991-06-13';
BirthdayField::save_account( $bu );
t_eq( 'editable changes', '1991-06-13', BirthdayField::get( $bu ) );
t_eq( 'change marks year', (int) wp_date( 'Y' ), (int) get_user_meta( $bu, BirthdayField::META_CHANGED_YEAR, true ) );
unset( $_POST['save-account-details-nonce'], $_POST['moksafopoi_birthday'] );
wp_set_current_user( 1 );

// a member who moved the birthday to today this year gets no gift this year
$today_bd = sprintf( '1990-%s', wp_date( 'm-d' ) );
if ( '02-29' === wp_date( 'm-d' ) ) {
	$today_bd = '1992-02-29';
}
$mv = t_user( 'v111_mv' );
BirthdayField::store( $mv, BirthdayField::parse_input( '1990-01-01' ) );
BirthdayField::store( $mv, BirthdayField::parse_input( $today_bd ) );
$fresh = t_user( 'v111_fresh' );
BirthdayField::store( $fresh, BirthdayField::parse_input( $today_bd ) );
$staff = t_user( 'v111_staff' );
BirthdayField::store( $staff, BirthdayField::parse_input( '1990-01-01' ) );
BirthdayField::store( $staff, BirthdayField::parse_input( $today_bd ), false );
$just = t_user( 'v111_just' );
BirthdayField::store( $just, BirthdayField::parse_input( $today_bd ) );
// Entered long enough ago to count.
foreach ( array( $mv, $fresh, $staff ) as $old_uid ) {
	update_user_meta( $old_uid, BirthdayField::META_FILLED_AT, time() - ( BirthdayField::MIN_DAYS + 1 ) * DAY_IN_SECONDS );
}
update_option( 'moksafopoi_birthday_bonus', 300 );
\Moksafopoi\Modules\EarnTriggers\Module::on_daily_birthday();
t_eq( 'moved birthday not paid this year', 0, Api::get_points( $mv ) );
t_eq( 'first-time birthday paid', 300, Api::get_points( $fresh ) );
t_eq( 'staff correction still paid', 300, Api::get_points( $staff ) );
t_eq( 'birthday typed in today not paid yet', 0, Api::get_points( $just ) );

// format mdy
update_option( BirthdayIndex::OPTION_FORMAT, 'mdy' );
$md = t_user( 'v111_mdy' );
BirthdayField::store( $md, BirthdayField::parse_input( '1985-11-03' ) );
t_eq( 'mdy written', '11/03/1985', (string) get_user_meta( $md, BirthdayField::DEFAULT_KEY, true ) );
t_eq( 'mdy read back', '1985-11-03', BirthdayField::get( $md ) );
update_option( BirthdayIndex::OPTION_FORMAT, 'ymd' );

// checkout save only fills an empty birthday
$co = t_user( 'v111_co' );
BirthdayField::save_checkout( $co, array( 'moksafopoi_birthday' => '1992-03-04' ) );
t_eq( 'checkout saved', '1992-03-04', BirthdayField::get( $co ) );
BirthdayField::save_checkout( $co, array( 'moksafopoi_birthday' => '1993-03-04' ) );
t_eq( 'checkout does not overwrite', '1992-03-04', BirthdayField::get( $co ) );
wp_set_current_user( 0 );
$fields = BirthdayField::checkout_fields( array( 'billing' => array() ) );
t_ok( 'guest gets field in account part', isset( $fields['account']['moksafopoi_birthday'] ) );
wp_set_current_user( $co );
$fields = BirthdayField::checkout_fields( array( 'billing' => array() ) );
t_ok( 'member with birthday gets no field', ! isset( $fields['billing']['moksafopoi_birthday'] ) );
wp_set_current_user( 1 );

// ---------------------------------------------------------------- privacy
t_section( 'privacy' );
$pv = t_user( 'v111_pv' );
BirthdayField::store( $pv, BirthdayField::parse_input( '1980-08-08' ) );
update_user_meta( $pv, ReferralGuard::META_IP, array( 'abc' ) );
$email = get_userdata( $pv )->user_email;
$exp   = Privacy::export( $email );
$flat  = wp_json_encode( $exp );
t_ok( 'export has birthday', false !== strpos( $flat, '1980-08-08' ) );
t_ok( 'export hides hash value', false === strpos( $flat, '"abc"' ) );
$er = Privacy::erase( $email );
t_ok( 'erase removed', true === $er['items_removed'] && true === $er['items_retained'] );
t_eq( 'birthday gone', '', BirthdayField::get( $pv ) );
t_eq( 'hash gone', '', get_user_meta( $pv, ReferralGuard::META_IP, true ) );
t_ok( 'eraser registered', isset( apply_filters( 'wp_privacy_personal_data_erasers', array() )['moksa-points-member'] ) );

// ---------------------------------------------------------------- completed profile
t_section( 'profile bonus' );
update_option( ProfileBonus::OPT_POINTS, 50 );
$pf = t_user( 'v111_pf' );
update_user_meta( $pf, 'first_name', 'A' );
update_user_meta( $pf, 'last_name', 'B' );
update_user_meta( $pf, 'billing_phone', '0912000111' );
BirthdayField::store( $pf, BirthdayField::parse_input( '1990-02-02' ) );
ProfileBonus::check( $pf );
t_eq( 'needs a completed order first', 0, (int) LedgerStore::granted_for_ref( $pf, 'profile', ProfileBonus::ref( $pf ) ) );
$po  = v111_order( $pf );
$pe0 = LedgerStore::earned_for_order_user( $po->get_id(), $pf );
ProfileBonus::on_order_completed( $po->get_id() );
t_eq( 'bonus not counted as points earned on the order', $pe0, LedgerStore::earned_for_order_user( $po->get_id(), $pf ) );
t_eq( 'paid after order', 50, (int) LedgerStore::granted_for_ref( $pf, 'profile', ProfileBonus::ref( $pf ) ) );
delete_user_meta( $pf, 'billing_phone' );
update_user_meta( $pf, 'billing_phone', '0912000222' );
ProfileBonus::check( $pf );
t_eq( 'paid once ever', 50, (int) LedgerStore::granted_for_ref( $pf, 'profile', ProfileBonus::ref( $pf ) ) );
$prow = LedgerStore::row_for_ref( $pf, 'profile', ProfileBonus::ref( $pf ) );
t_eq( 'trigger order recorded in meta', $po->get_id(), (int) ( json_decode( (string) $prow['meta'], true )['order'] ?? 0 ) );
t_eq( 'not booked on the order column', 0, (int) $prow['order_id'] );
t_ok( 'hooked on cancel / refund', false !== has_action( 'woocommerce_order_status_refunded', array( ProfileBonus::class, 'on_order_reversed' ) ) && false !== has_action( 'woocommerce_order_status_cancelled', array( ProfileBonus::class, 'on_order_reversed' ) ) );
// Net profile points: what was paid plus what was taken back (order earn / refund rows left out).
$pnet = static function ( int $uid ): int {
	$back = LedgerStore::row_for_ref( $uid, ProfileBonus::SOURCE_REVERSE, ProfileBonus::SOURCE_REVERSE . '_' . $uid );
	return (int) LedgerStore::granted_for_ref( $uid, ProfileBonus::SOURCE, ProfileBonus::ref( $uid ) ) + ( null === $back ? 0 : (int) $back['points_delta'] );
};
$po2 = v111_order( $pf );
$po->update_status( 'refunded' );
t_eq( 'kept while another completed order is left', 50, $pnet( $pf ) );
$po2->update_status( 'cancelled' );
t_eq( 'taken back when none is left', 0, $pnet( $pf ) );
t_eq( 'take-back amount', -50, (int) LedgerStore::row_for_ref( $pf, ProfileBonus::SOURCE_REVERSE, ProfileBonus::SOURCE_REVERSE . '_' . $pf )['points_delta'] );
ProfileBonus::on_order_reversed( $po2->get_id() );
t_eq( 'taken back once', 1, LedgerStore::count_ref( $pf, ProfileBonus::SOURCE_REVERSE, ProfileBonus::SOURCE_REVERSE . '_' . $pf ) );
$po3 = v111_order( $pf );
ProfileBonus::on_order_completed( $po3->get_id() );
t_eq( 'not paid again after take-back', 0, $pnet( $pf ) );

// phone needs at least 8 digits
$pp = t_user( 'v111_pp' );
update_user_meta( $pp, 'first_name', 'E' );
update_user_meta( $pp, 'last_name', 'F' );
BirthdayField::store( $pp, BirthdayField::parse_input( '1990-04-04' ) );
update_user_meta( $pp, 'billing_phone', '+886 12-34' );
t_ok( 'short phone not complete', ! ProfileBonus::complete( $pp ) );
update_user_meta( $pp, 'billing_phone', '--- ---' );
t_ok( 'symbols only not complete', ! ProfileBonus::complete( $pp ) );
update_user_meta( $pp, 'billing_phone', '0912-345-678' );
t_ok( 'phone with dashes complete', ProfileBonus::complete( $pp ) );

// paid without the order requirement: a refund takes nothing back
update_option( ProfileBonus::OPT_AFTER_ORDER, 'no' );
ProfileBonus::check( $pp );
t_eq( 'paid without order', 50, (int) LedgerStore::granted_for_ref( $pp, 'profile', ProfileBonus::ref( $pp ) ) );
$ppo = v111_order( $pp );
$ppo->update_status( 'refunded' );
t_eq( 'no take-back when no order was needed', null, LedgerStore::row_for_ref( $pp, ProfileBonus::SOURCE_REVERSE, ProfileBonus::SOURCE_REVERSE . '_' . $pp ) );
update_option( ProfileBonus::OPT_AFTER_ORDER, 'yes' );
$pi = t_user( 'v111_pi' );
update_user_meta( $pi, 'billing_phone', '0912000333' );
ProfileBonus::check( $pi );
t_eq( 'incomplete not paid', null, LedgerStore::row_for_ref( $pi, 'profile', ProfileBonus::ref( $pi ) ) );
$pm = t_user( 'v111_pm' );
foreach ( array( 'first_name' => 'C', 'last_name' => 'D', 'billing_phone' => '0912000444' ) as $k => $v ) {
	update_user_meta( $pm, $k, $v );
}
BirthdayField::store( $pm, BirthdayField::parse_input( '1990-03-03' ) );
Ledger::mark_once( $pm, ProfileBonus::SOURCE, ProfileBonus::ref( $pm ), array( 'note' => 'legacy_import' ) );
v111_order( $pm );
ProfileBonus::check( $pm );
t_eq( 'marked by import not paid', 0, (int) LedgerStore::granted_for_ref( $pm, 'profile', ProfileBonus::ref( $pm ) ) );
$pmo = wc_get_orders( array( 'customer_id' => $pm, 'limit' => 1, 'return' => 'objects' ) )[0];
$pmo->update_status( 'refunded' );
t_eq( 'import marker not taken back', null, LedgerStore::row_for_ref( $pm, ProfileBonus::SOURCE_REVERSE, ProfileBonus::SOURCE_REVERSE . '_' . $pm ) );

// ---------------------------------------------------------------- referral guard
t_section( 'referral guard' );
t_eq( 'gmail normalised', 'johndoe@gmail.com', ReferralGuard::normalise_email( 'John.Doe+x@GoogleMail.com' ) );
t_eq( 'plus removed', 'a@example.com', ReferralGuard::normalise_email( 'a+b@example.com' ) );
t_ok( 'disposable', ReferralGuard::disposable( 'x@mailinator.com' ) );
t_ok( 'disposable subdomain', ReferralGuard::disposable( 'x@foo.yopmail.com' ) );
t_ok( 'normal mail ok', ! ReferralGuard::disposable( 'x@gmail.com' ) );
update_option( ReferralGuard::OPT_BLOCKED, "my-temp.example\nother.example" );
t_ok( 'shop list blocked', ReferralGuard::disposable( 'x@other.example' ) );

$ref = t_user( 'v111_ref' );
wp_update_user( array( 'ID' => $ref, 'user_email' => 'ref.person+a@gmail.com' ) );
$_SERVER['REMOTE_ADDR'] = '31.13.70.5';
ReferralGuard::remember( $ref );
t_ok( 'salt kept in option', strlen( (string) get_option( ReferralGuard::OPT_SALT ) ) >= 32 );
t_ok( 'raw address not stored', false === strpos( (string) wp_json_encode( get_user_meta( $ref ) ), '31.13.70.5' ) );
$f_ip = t_user( 'v111_fip' );
t_eq( 'same ip refused', 'same_ip', ReferralGuard::registration_problem( $f_ip, $ref ) );
$_SERVER['REMOTE_ADDR']                    = '31.13.70.9';
$_COOKIE[ ReferralGuard::DEVICE_COOKIE ]   = str_repeat( 'ab', 16 );
ReferralGuard::remember( $ref );
$_SERVER['REMOTE_ADDR'] = '31.13.70.10';
t_eq( 'same browser refused', 'same_device', ReferralGuard::registration_problem( $f_ip, $ref ) );
unset( $_COOKIE[ ReferralGuard::DEVICE_COOKIE ] );
t_eq( 'clean registration ok', '', ReferralGuard::registration_problem( $f_ip, $ref ) );
$f_mail = t_user( 'v111_fmail' );
wp_update_user( array( 'ID' => $f_mail, 'user_email' => 'refperson@gmail.com' ) );
t_eq( 'same mailbox refused', 'same_email', ReferralGuard::registration_problem( $f_mail, $ref ) );
$f_disp = t_user( 'v111_fdisp' );
wp_update_user( array( 'ID' => $f_disp, 'user_email' => 'x' . wp_generate_password( 4, false, false ) . '@mailinator.com' ) );
t_eq( 'throwaway refused', 'disposable_email', ReferralGuard::registration_problem( $f_disp, $ref ) );
update_user_meta( $ref, 'billing_phone', '0912-345-678' );
$tmp = new WC_Order();
$tmp->set_billing_phone( '+886 912 345 678' );
t_eq( 'same phone on order refused', 'same_contact', ReferralGuard::order_problem( $tmp, $ref ) );
$tmp2 = new WC_Order();
$tmp2->set_billing_phone( '0987654321' );
t_eq( 'different contact ok', '', ReferralGuard::order_problem( $tmp2, $ref ) );
$tmp3 = new WC_Order();
$tmp3->set_customer_ip_address( '31.13.70.5' );
t_eq( 'order from referrer address refused', 'same_ip', ReferralGuard::order_problem( $tmp3, $ref ) );

// forged forwarding header cannot hide the real connection address
$_SERVER['REMOTE_ADDR']          = '31.13.70.5';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '8.8.8.8';
t_eq( 'forged header does not hide address', 'same_ip', ReferralGuard::registration_problem( $f_ip, $ref ) );
unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
$_SERVER['REMOTE_ADDR'] = '31.13.70.10';
t_eq( 'private address ignored', '', ReferralGuard::normalise_ip( '10.0.0.1' ) );
t_eq( 'loopback ignored', '', ReferralGuard::normalise_ip( '127.0.0.1' ) );
t_eq( 'junk ignored', '', ReferralGuard::normalise_ip( '1.2.3.4<script>' ) );
t_eq( 'ipv6 grouped by /64', ReferralGuard::normalise_ip( '2001:4860:4860:1:aaaa::1' ), ReferralGuard::normalise_ip( '2001:4860:4860:1:bbbb::2' ) );
t_ok( 'ipv6 other network differs', ReferralGuard::normalise_ip( '2001:4860:4860:1::1' ) !== ReferralGuard::normalise_ip( '2001:4860:4860:2::1' ) );
$many = array();
for ( $i = 1; $i <= 8; $i++ ) {
	$_SERVER['REMOTE_ADDR'] = '31.13.71.' . $i;
	ReferralGuard::remember( $ref );
}
t_eq( 'address list stays short', 5, count( (array) get_user_meta( $ref, ReferralGuard::META_IP, true ) ) );
$_SERVER['REMOTE_ADDR'] = '31.13.70.10';

// ---------------------------------------------------------------- referral sign-up reward
t_section( 'referral sign-up reward' );
update_option( SignupReward::OPT_REWARD, 100 );
update_option( SignupReward::OPT_HOLD, 7 );
update_option( SignupReward::OPT_CAP, 10 );
update_option( SignupReward::OPT_SINCE, (string) ( time() - 60 ) );
$_SERVER['REMOTE_ADDR'] = '31.13.70.77';

$R = t_user( 'v111_R' );
$F = t_user( 'v111_F' );
update_user_meta( $F, '_moksafopoi_referred_by', $R );
SignupReward::on_register( $F );
t_eq( 'pending at registration', 'pending', get_user_meta( $F, SignupReward::META_STATE, true ) );
t_eq( 'referrer sees friend', 'pending', SignupReward::friends( $R )[ $F ]['s'] ?? '' );
t_eq( 'nothing paid yet', 0, Api::get_points( $R ) );
$o = v111_order( $F, 'completed', array( 'billing_phone' => '0955000111' ) );
SignupReward::on_order_completed( $o->get_id() );
t_eq( 'holding after completed', 'holding', get_user_meta( $F, SignupReward::META_STATE, true ) );
$due = (int) get_user_meta( $F, SignupReward::META_DUE, true );
t_eq( 'referrer list carries expected date', $due, SignupReward::friends( $R )[ $F ]['d'] ?? -1 );
t_ok( 'due about 7 days after completion', abs( $due - ( $o->get_date_completed()->getTimestamp() + 7 * DAY_IN_SECONDS ) ) < 5, $due );
SignupReward::release( $F, $o->get_id() );
t_eq( 'early release waits', 0, Api::get_points( $R ) );
update_user_meta( $F, SignupReward::META_DUE, time() - 10 );
SignupReward::release( $F, $o->get_id() );
t_eq( 'paid after return period', 100, Api::get_points( $R ) );
t_eq( 'granted', 'granted', get_user_meta( $F, SignupReward::META_STATE, true ) );
SignupReward::release( $F, $o->get_id() );
t_eq( 'release twice pays once', 100, Api::get_points( $R ) );
$html = SignupReward::friends_html( $R );
t_ok( 'list shows no friend name or mail', false === strpos( $html, get_userdata( $F )->user_email ) && false === strpos( $html, get_userdata( $F )->user_login ) );
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 100 ) );
SignupReward::on_order_reversed( $o->get_id() );
t_eq( 'refund after payment claws back', 0, Api::get_points( $R ) );
t_eq( 'state rejected after refund', 'rejected', get_user_meta( $F, SignupReward::META_STATE, true ) );

// refund during the return period
$F2 = t_user( 'v111_F2' );
update_user_meta( $F2, '_moksafopoi_referred_by', $R );
SignupReward::on_register( $F2 );
$o2 = v111_order( $F2 );
SignupReward::on_order_completed( $o2->get_id() );
wc_create_refund( array( 'order_id' => $o2->get_id(), 'amount' => 50 ) );
SignupReward::on_order_reversed( $o2->get_id() );
update_user_meta( $F2, SignupReward::META_DUE, time() - 10 );
SignupReward::release( $F2, $o2->get_id() );
t_eq( 'refund in period: not paid', 0, Api::get_points( $R ) );
t_eq( 'refund in period: rejected', 'rejected', get_user_meta( $F2, SignupReward::META_STATE, true ) );

// same contact on the first order
$R3 = t_user( 'v111_R3' );
update_user_meta( $R3, 'billing_phone', '0911222333' );
$F3 = t_user( 'v111_F3' );
update_user_meta( $F3, '_moksafopoi_referred_by', $R3 );
SignupReward::on_register( $F3 );
$o3 = v111_order( $F3, 'completed', array( 'billing_phone' => '0911-222-333' ) );
SignupReward::on_order_completed( $o3->get_id() );
t_eq( 'same phone rejected', 'rejected', get_user_meta( $F3, SignupReward::META_STATE, true ) );
t_eq( 'reason kept for staff', 'same_contact', get_user_meta( $F3, SignupReward::META_REASON, true ) );

// registered before the reward was switched on
update_option( SignupReward::OPT_SINCE, (string) ( time() + 3600 ) );
$F4 = t_user( 'v111_F4' );
update_user_meta( $F4, '_moksafopoi_referred_by', $R );
SignupReward::on_register( $F4 );
t_eq( 'before switch-on: no state', '', get_user_meta( $F4, SignupReward::META_STATE, true ) );
update_option( SignupReward::OPT_SINCE, (string) ( time() - 60 ) );

// monthly cap moves the reward to next month
update_option( SignupReward::OPT_CAP, 1 );
$R5 = t_user( 'v111_R5' );
$pay = array();
foreach ( array( 'a', 'b' ) as $n ) {
	$f = t_user( 'v111_F5' . $n );
	update_user_meta( $f, '_moksafopoi_referred_by', $R5 );
	SignupReward::on_register( $f );
	$of = v111_order( $f );
	SignupReward::on_order_completed( $of->get_id() );
	update_user_meta( $f, SignupReward::META_DUE, time() - 10 );
	SignupReward::release( $f, $of->get_id() );
	$pay[ $n ] = array( $f, $of->get_id() );
}
t_eq( 'cap: one paid', 100, Api::get_points( $R5 ) );
t_eq( 'cap: second waits', 'holding', get_user_meta( $pay['b'][0], SignupReward::META_STATE, true ) );
t_ok( 'cap: moved to next month', (int) get_user_meta( $pay['b'][0], SignupReward::META_DUE, true ) > time() + 3600 );
update_option( SignupReward::OPT_CAP, 10 );

// a small first order below the qualifying threshold keeps the friend pending
update_option( 'moksafopoi_referral_min_order', 5000 );
$F7 = t_user( 'v111_F7' );
update_user_meta( $F7, '_moksafopoi_referred_by', $R );
SignupReward::on_register( $F7 );
$o7 = v111_order( $F7 );
SignupReward::on_order_completed( $o7->get_id() );
t_eq( 'below threshold stays pending', 'pending', get_user_meta( $F7, SignupReward::META_STATE, true ) );
update_option( 'moksafopoi_referral_min_order', 0 );

// many friends changing state keep every entry in the referrer's list
$R8 = t_user( 'v111_R8' );
for ( $i = 0; $i < 6; $i++ ) {
	$fx = t_user( 'v111_F8' . $i );
	update_user_meta( $fx, '_moksafopoi_referred_by', $R8 );
	SignupReward::on_register( $fx );
}
t_eq( 'list keeps all friends', 6, count( SignupReward::friends( $R8 ) ) );

// throwaway mailbox at registration
$F6 = t_user( 'v111_F6' );
wp_update_user( array( 'ID' => $F6, 'user_email' => 'z' . wp_generate_password( 4, false, false ) . '@yopmail.com' ) );
update_user_meta( $F6, '_moksafopoi_referred_by', $R );
SignupReward::on_register( $F6 );
t_eq( 'throwaway mailbox rejected', 'rejected', get_user_meta( $F6, SignupReward::META_STATE, true ) );

unset( $_SERVER['REMOTE_ADDR'] );
update_option( BirthdayField::OPT_MODE, 'off' );
update_option( ProfileBonus::OPT_POINTS, 0 );
update_option( SignupReward::OPT_REWARD, 0 );
