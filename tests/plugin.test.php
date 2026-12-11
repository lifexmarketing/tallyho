<?php
/**
 * Unit tests with minimal WordPress stubs. Run: php tests/plugin.test.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['tallyho_test'] = array( 'filters' => array(), 'transients' => array(), 'http' => null, 'options' => array() );

function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['tallyho_test']['filters'][ $tag ][] = $cb; return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return add_filter( $tag, $cb, $prio, $args ); }
function apply_filters( $tag, $value, ...$args ) {
	foreach ( $GLOBALS['tallyho_test']['filters'][ $tag ] ?? array() as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return 'https://example.test/wp-content/plugins/tallyho/'; }
function plugin_basename( $f ) { return 'tallyho/tallyho.php'; }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function __( $s, $d = '' ) { return $s; }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function absint( $n ) { return abs( (int) $n ); }
function is_ssl() { return true; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function get_site_transient( $k ) { return $GLOBALS['tallyho_test']['transients'][ $k ] ?? false; }
function set_site_transient( $k, $v, $t = 0 ) { $GLOBALS['tallyho_test']['transients'][ $k ] = $v; return true; }
function delete_site_transient( $k ) { unset( $GLOBALS['tallyho_test']['transients'][ $k ] ); return true; }
function wp_remote_get( $url, $args = array() ) { $GLOBALS['tallyho_test']['last_url'] = $url; return $GLOBALS['tallyho_test']['http']; }
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function get_option( $k, $d = false ) { return $GLOBALS['tallyho_test']['options'][ $k ] ?? $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['tallyho_test']['options'][ $k ] = $v; $GLOBALS['tallyho_test']['option_writes'] = ( $GLOBALS['tallyho_test']['option_writes'] ?? 0 ) + 1; return true; }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_unslash( $s ) { return is_string( $s ) ? stripslashes( $s ) : $s; }
class WP_Error {}
class GFAPI {
	public static $forms = array();
	public static function get_forms() { return self::$forms; }
	public static function get_entry( $id ) { return $GLOBALS['tallyho_test']['entries'][ $id ] ?? new WP_Error(); }
}

require __DIR__ . '/../tallyho.php';

/**
 * One submission in Gravity Forms' order: confirmation resolved, then
 * gform_after_submission, then the text confirmation rendered (as $rendered,
 * or the confirmation itself).
 */
function submit( $confirmation, $form, $entry, $ajax = true, $rendered = null ) {
	$c = Tallyho_Gravity_Forms::note_confirmation( $confirmation, $form, $entry, $ajax );
	Tallyho_Gravity_Forms::decide( $entry, $form );
	return Tallyho_Gravity_Forms::add_marker( $rendered ?? ( is_string( $c ) ? $c : '' ), $form );
}

$failed = 0;
$count  = 0;
function check( $name, $cond ) {
	global $failed, $count;
	$count++;
	if ( $cond ) {
		echo "ok   $name\n";
	} else {
		$failed++;
		echo "FAIL $name\n";
	}
}

// ---- Conversion name sanitizing -------------------------------------------
check( 'name: keeps valid names', 'estimate_form' === Tallyho_Conversion::sanitize_event_name( 'estimate_form' ) );
check( 'name: lowercases and replaces spaces', 'request_an_estimate' === Tallyho_Conversion::sanitize_event_name( ' Request an Estimate ' ) );
check( 'name: must start with a letter', '' === Tallyho_Conversion::sanitize_event_name( '123_form' ) );
check( 'name: max 40 chars', 40 >= strlen( Tallyho_Conversion::sanitize_event_name( str_repeat( 'abc_', 20 ) ) ) );
check( 'name: no trailing underscore after cut', '_' !== substr( Tallyho_Conversion::sanitize_event_name( str_repeat( 'a', 39 ) . '_b' ), -1 ) );
check( 'name: empty stays empty', '' === Tallyho_Conversion::sanitize_event_name( '' ) );

// ---- Confirmation handling --------------------------------------------------
$form  = array( 'id' => 3, 'title' => 'Request an <b>Estimate</b> "Deck"', 'tallyhoConversionName' => 'Estimate Form' );
$entry = array( 'id' => 1542, 'status' => 'active' );

$out = submit( '<div>Thanks!</div>', $form, $entry, true );
check( 'text confirmation keeps original markup', 0 === strpos( $out, '<div>Thanks!</div>' ) );
check( 'marker added with entry id', false !== strpos( $out, 'data-entry-id="1542"' ) );
check( 'marker has site key', false !== strpos( $out, 'data-site="' . substr( md5( 'example.test' ), 0, 6 ) . '"' ) );
check( 'marker has ajax delivery', false !== strpos( $out, 'data-delivery="ajax"' ) );
check( 'marker has sanitized conversion name', false !== strpos( $out, 'data-conversion-name="estimate_form"' ) );
check( 'marker escapes and strips title', false !== strpos( $out, 'data-form-title="Request an Estimate &quot;Deck&quot;"' ) );

$out = submit( 'Thanks', $form, $entry, false );
check( 'non-AJAX marker has page delivery', false !== strpos( $out, 'data-delivery="page"' ) );

$spam = array( 'id' => 1543, 'status' => 'spam' );
check( 'spam entry gets no marker', 'Thanks' === submit( 'Thanks', $form, $spam, true ) );
check( 'empty entry gets no marker', 'Thanks' === submit( 'Thanks', $form, array(), true ) );

$off = $form + array( 'tallyhoEnabled' => '0' );
check( 'form toggle off gets no marker', 'Thanks' === submit( 'Thanks', $off, $entry, true ) );
check( 'form toggle false gets no marker', 'Thanks' === submit( 'Thanks', array( 'tallyhoEnabled' => false ) + $form, $entry, true ) );
check( 'form toggle on gets marker', 'Thanks' !== submit( 'Thanks', array( 'tallyhoEnabled' => true ) + $form, $entry, true ) );

$_SERVER['HTTP_SEC_GPC'] = '1';
check( 'GPC on submission request gets no marker', 'Thanks' === submit( 'Thanks', $form, $entry, true ) );
unset( $_SERVER['HTTP_SEC_GPC'] );
$_SERVER['HTTP_DNT'] = '1';
check( 'DNT is not honored: marker still added', false !== strpos( submit( 'Thanks', $form, $entry, true ), 'tallyho-conversion' ) );
unset( $_SERVER['HTTP_DNT'] );

$redirect = array( 'redirect' => 'https://example.test/thank-you/' );
check( 'redirect confirmation passes through untouched', $redirect === Tallyho_Gravity_Forms::note_confirmation( $redirect, $form, $entry, true ) );
check( 'redirect gets no marker, even when its AJAX page renders', 'JS redirect' === submit( $redirect, $form, $entry, true, 'JS redirect' ) );

// ---- Spam marked after the confirmation is resolved ---------------------------
$GLOBALS['tallyho_test']['entries'][1544] = array( 'id' => 1544, 'status' => 'spam' );
check( 'spam marked in the database later gets no marker', 'Thanks' === submit( 'Thanks', $form, array( 'id' => 1544, 'status' => 'active' ), true ) );
$GLOBALS['tallyho_test']['entries'][1545] = array( 'id' => 1545, 'status' => 'active' );
check( 'stored status still active gets a marker', false !== strpos( submit( 'Thanks', $form, array( 'id' => 1545, 'status' => 'active' ), true ), 'data-entry-id="1545"' ) );
check( 'entry missing from the database falls back to its own status', false !== strpos( submit( 'Thanks', $form, array( 'id' => 1546, 'status' => 'active' ), true ), 'data-entry-id="1546"' ) );
$GLOBALS['tallyho_test']['entries'] = array();

// ---- Marker placement -----------------------------------------------------------
$postback = "<!DOCTYPE html><html><head></head><body class='GF_AJAX_POSTBACK'><div>Thanks</div></body></html>";
$out      = submit( 'Thanks', $form, $entry, true, $postback );
check( 'AJAX postback: marker goes inside the body', 1 === preg_match( '#<div>Thanks</div><span class="tallyho-conversion"[^>]*></span></body></html>$#', $out ) );
check( 'marker is added once per entry', 'Again' === Tallyho_Gravity_Forms::add_marker( 'Again', $form ) );
Tallyho_Gravity_Forms::note_confirmation( 'Thanks', $form, $entry, false );
Tallyho_Gravity_Forms::decide( $entry, $form );
check( 'another form rendering gets no marker', 'Other' === Tallyho_Gravity_Forms::add_marker( 'Other', array( 'id' => 4 ) ) );
check( 'queued marker still lands on its own form', false !== strpos( Tallyho_Gravity_Forms::add_marker( 'Thanks', $form ), 'data-delivery="page"' ) );
Tallyho_Gravity_Forms::note_confirmation( 'Thanks', $form, $entry, true );
Tallyho_Gravity_Forms::decide( $entry, $form );
Tallyho_Gravity_Forms::decide( array( 'id' => 1547, 'status' => 'spam' ), $form );
check( 'a later spam submission of the same form clears the queued marker', 'Thanks' === Tallyho_Gravity_Forms::add_marker( 'Thanks', $form ) );

$p = Tallyho_Conversion::payload( 'gravityforms', 3, 777, 'A | B & C', 'estimate_form', 'redirect' );
$site = substr( md5( 'example.test' ), 0, 6 );
check( 'site key is short host hash', $site === Tallyho_Conversion::site_key() );
check( 'cookie value format', "v1|gravityforms|$site|3|777|estimate_form|A%20%7C%20B%20%26%20C|" === Tallyho_Conversion::cookie_value( $p ) );
check( 'cookie value only cookie-safe chars', 1 === preg_match( '/^[A-Za-z0-9._~%|-]+$/', Tallyho_Conversion::cookie_value( $p ) ) );

add_filter( 'tallyho_should_track', function () { return false; } );
add_filter( 'tallyho_site_key', function () { return 'Prod-Site!'; } );
check( 'site key filter is sanitized', 'prodsite' === Tallyho_Conversion::site_key() );
$GLOBALS['tallyho_test']['filters']['tallyho_site_key'] = array();

check( 'tallyho_should_track filter can veto', 'Thanks' === submit( 'Thanks', $form, $entry, true ) );
$GLOBALS['tallyho_test']['filters']['tallyho_should_track'] = array();

// ---- Meta handoff to MetaTrac ----------------------------------------------
check( 'meta: empty without MetaTrac', '' === $p['meta_handled_by'] );
check( 'meta: marker carries empty attribute', false !== strpos( submit( 'Thanks', $form, $entry, true ), 'data-meta-handled-by=""' ) );

class Metatrac_Settings {
	public static $pixel  = '';
	public static $events = array( 'Lead' );
	public static $forms  = null; // null = all forms; array = selected form IDs.
	public static function has_pixel_id() { return '' !== self::$pixel; }
	public static function is_event_enabled( $e ) { return in_array( $e, self::$events, true ); }
	public static function is_lead_form_tracked( $id ) { return null === self::$forms || in_array( (int) $id, self::$forms, true ); }
}
check( 'meta: MetaTrac without a pixel does not take over', '' === Tallyho_Conversion::meta_handled_by() );
check( 'meta note: none when MetaTrac has no pixel', '' === Tallyho_Gravity_Forms::metatrac_note( 3 ) && null === Tallyho_Conversion::metatrac_sends_form( 3 ) );
check( 'meta note: form settings have no description without MetaTrac', ! isset( Tallyho_Gravity_Forms::form_settings_fields( array(), $form )['tallyho_conversions']['description'] ) );
Metatrac_Settings::$pixel = '123';
check( 'meta: MetaTrac with a pixel takes over', 'metatrac' === Tallyho_Conversion::meta_handled_by() );

// Alerts only: what MetaTrac does with a form never changes the push.
check( 'meta note: MetaTrac sends every form by default', true === Tallyho_Conversion::metatrac_sends_form( 3 ) );
$note = Tallyho_Gravity_Forms::metatrac_note( 3 );
check( 'meta note: explains the dependency when the form is sent', false !== strpos( $note, 'MetaTrac sends' ) && false === strpos( $note, 'will not reach Meta' ) );
check( 'meta note: shown in form settings', false !== strpos( Tallyho_Gravity_Forms::form_settings_fields( array(), $form )['tallyho_conversions']['description'] ?? '', 'MetaTrac' ) );
Metatrac_Settings::$forms = array( 99 );
check( 'meta note: form left out of selected forms is flagged', false === Tallyho_Conversion::metatrac_sends_form( 3 ) && false !== strpos( Tallyho_Gravity_Forms::metatrac_note( 3 ), 'will not reach Meta' ) );
check( 'meta note: push still names MetaTrac for a form it skips', false !== strpos( submit( 'Thanks', $form, $entry, true ), 'data-meta-handled-by="metatrac"' ) );
Metatrac_Settings::$forms  = null;
Metatrac_Settings::$events = array();
check( 'meta note: Lead turned off in MetaTrac is flagged', false === Tallyho_Conversion::metatrac_sends_form( 3 ) );
Metatrac_Settings::$events = array( 'Lead' );
check( 'meta: marker names MetaTrac', false !== strpos( submit( 'Thanks', $form, $entry, true ), 'data-meta-handled-by="metatrac"' ) );
$pm = Tallyho_Conversion::payload( 'gravityforms', 3, 777, 'T', '', 'redirect' );
check( 'meta: cookie ends with handler', '|metatrac' === substr( Tallyho_Conversion::cookie_value( $pm ), -9 ) );
add_filter( 'tallyho_meta_handled_by', function () { return 'Other <b>'; } );
check( 'meta: filter is sanitized', 'otherb' === Tallyho_Conversion::meta_handled_by() );
$GLOBALS['tallyho_test']['filters']['tallyho_meta_handled_by'] = array();
Metatrac_Settings::$pixel = '';

// ---- Click IDs ----------------------------------------------------------------
$s = Tallyho_Click_Ids::settings();
check( 'click ids: gclid on by default', 1 === $s['gclid']['enabled'] && 'gclid' === $s['gclid']['param'] );
check( 'click ids: fbclid off by default', 0 === $s['fbclid']['enabled'] );
check( 'click ids: highlevel off by default', 0 === $s['highlevel']['enabled'] );

$GLOBALS['tallyho_test']['options']['trace_ids_settings'] = array(
	'gclid'     => array( 'enabled' => 1, 'param' => 'gclid', 'cookie_expiry' => 30 ),
	'fbclid'    => array( 'enabled' => 1, 'param' => 'fb_click' ),
	'highlevel' => array( 'enabled' => 1 ),
);
$s = Tallyho_Click_Ids::settings();
check( 'click ids: reads saved Trace IDs settings', 30 === $s['gclid']['cookie_expiry'] && 'fb_click' === $s['fbclid']['param'] && 1 === $s['highlevel']['enabled'] );
check( 'click ids: missing keys fall back to defaults', 90 === $s['fbclid']['cookie_expiry'] );
check(
	'click ids: trackers use tid_ cookies',
	array( array( 'param' => 'gclid', 'cookie' => 'tid_gclid', 'expiry' => 30 ), array( 'param' => 'fb_click', 'cookie' => 'tid_fb_click', 'expiry' => 90 ) ) === Tallyho_Click_Ids::trackers()
);

$clean = Tallyho_Click_Ids::sanitize( array( 'gclid' => array( 'enabled' => '1', 'param' => 'G CLID!', 'cookie_expiry' => '9999' ), 'fbclid' => array( 'param' => '' ) ) );
check( 'click ids: sanitize param and cap expiry', 'gclid' === $clean['gclid']['param'] && 365 === $clean['gclid']['cookie_expiry'] && 1 === $clean['gclid']['enabled'] );
check( 'click ids: sanitize empty param falls back', 'fbclid' === $clean['fbclid']['param'] && 0 === $clean['fbclid']['enabled'] && 0 === $clean['highlevel']['enabled'] );

$f = (object) array( 'id' => 5, 'inputName' => 'gclid' );
check( 'click ids: tags matching input', '<div><input data-trace-param="gclid" type="hidden"></div>' === Tallyho_Click_Ids::mark_field( '<div><input type="hidden"></div>', $f ) );
check( 'click ids: leaves other fields', '<input>' === Tallyho_Click_Ids::mark_field( '<input>', (object) array( 'inputName' => 'email' ) ) );

$gf_form = array(
	'fields' => array(
		(object) array( 'id' => 5, 'inputName' => 'gclid' ),
		(object) array( 'id' => 6, 'inputName' => 'fb_click' ),
		(object) array( 'id' => 7, 'inputName' => 'email' ),
	),
);
$_COOKIE = array( 'tid_gclid' => 'G-1', 'fb_click' => 'legacy-fb' );
$_POST   = array( 'input_5' => '', 'input_6' => '', 'input_7' => 'a@b.test' );
Tallyho_Click_Ids::fill_from_cookies( $gf_form );
check( 'click ids: fills empty field from cookie', 'G-1' === $_POST['input_5'] );
check( 'click ids: legacy unprefixed cookie still read', 'legacy-fb' === $_POST['input_6'] );
check( 'click ids: other fields untouched', 'a@b.test' === $_POST['input_7'] );

$_POST = array( 'input_5' => 'from-browser', 'input_6' => '' );
Tallyho_Click_Ids::fill_from_cookies( $gf_form );
check( 'click ids: keeps value the browser filled', 'from-browser' === $_POST['input_5'] );

$_SERVER['HTTP_SEC_GPC'] = '1';
$_POST = array( 'input_5' => 'from-browser', 'input_6' => '' );
Tallyho_Click_Ids::fill_from_cookies( $gf_form );
check( 'click ids: GPC blanks every click ID field', '' === $_POST['input_5'] && '' === $_POST['input_6'] );
unset( $_SERVER['HTTP_SEC_GPC'] );

$_SERVER['HTTP_DNT'] = '1';
$_POST = array( 'input_5' => 'from-browser', 'input_6' => '' );
Tallyho_Click_Ids::fill_from_cookies( $gf_form );
check( 'click ids: DNT is not honored', 'from-browser' === $_POST['input_5'] && 'legacy-fb' === $_POST['input_6'] );
unset( $_SERVER['HTTP_DNT'] );

$GLOBALS['tallyho_test']['options']['trace_ids_settings']['fbclid']['enabled'] = 0;
$_POST = array( 'input_5' => '', 'input_6' => '' );
Tallyho_Click_Ids::fill_from_cookies( $gf_form );
check( 'click ids: disabled tracker is not filled', '' === $_POST['input_6'] && 'G-1' === $_POST['input_5'] );
$_COOKIE = array();
$_POST   = array();

$GLOBALS['tallyho_test']['filters'] = array();
Tallyho_Click_Ids::register();
$hooks = $GLOBALS['tallyho_test']['filters'];
check( 'click ids: registers script and form hooks', isset( $hooks['wp_enqueue_scripts'], $hooks['gform_field_content'], $hooks['gform_pre_submission'] ) );
check( 'click ids: server never renders click IDs, even disabled ones', isset( $hooks['gform_field_value_gclid'], $hooks['gform_field_value_fb_click'] ) );

$GLOBALS['tallyho_test']['filters'] = array();
$GLOBALS['tallyho_test']['options']['trace_ids_settings']['gclid']['enabled'] = 0;
Tallyho_Click_Ids::register();
check( 'click ids: nothing registered when every tracker is off', array() === $GLOBALS['tallyho_test']['filters'] );
$GLOBALS['tallyho_test']['options'] = array();

define( 'TRACE_IDS_VERSION', '1.6.0' );
Tallyho_Click_Ids::register();
check( 'click ids: stands down while Trace IDs is active', array( 'admin_notices' ) === array_keys( $GLOBALS['tallyho_test']['filters'] ) );
$GLOBALS['tallyho_test']['filters'] = array();

// ---- Updater ----------------------------------------------------------------
function release( array $over = array() ) {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode(
			array_merge(
				array(
					'tag_name'     => 'v1.2.0',
					'draft'        => false,
					'prerelease'   => false,
					'published_at' => '2026-10-20T12:00:00Z',
					'body'         => "- Fixed a thing\n\nRequires at least: 6.0\nRequires PHP: 8.1",
					'assets'       => array(
						array(
							'name'                 => 'tallyho.zip',
							'browser_download_url' => 'https://github.com/lifexmarketing/tallyho/releases/download/v1.2.0/tallyho.zip',
						),
					),
				),
				$over
			)
		),
	);
}

$GLOBALS['tallyho_test']['http'] = release();
$u = Tallyho_Updater::check_update( false, array(), 'tallyho/tallyho.php', array() );
check( 'updater: returns update for our plugin', is_array( $u ) && '1.2.0' === $u['version'] );
check( 'updater: package is the release asset', is_array( $u ) && false !== strpos( $u['package'], '/releases/download/v1.2.0/tallyho.zip' ) );
check( 'updater: reads requirement lines', is_array( $u ) && '8.1' === $u['requires_php'] && '6.0' === $u['requires'] );
check( 'updater: hits the releases/latest endpoint', 'https://api.github.com/repos/lifexmarketing/tallyho/releases/latest' === $GLOBALS['tallyho_test']['last_url'] );
check( 'updater: ignores other plugins', 'untouched' === Tallyho_Updater::check_update( 'untouched', array(), 'trace-ids/trace-ids.php', array() ) );

$GLOBALS['tallyho_test']['http'] = null; // would fail if not cached
$u2 = Tallyho_Updater::check_update( false, array(), 'tallyho/tallyho.php', array() );
check( 'updater: second check uses cache', is_array( $u2 ) && '1.2.0' === $u2['version'] );

Tallyho_Updater::clear_cache();
$GLOBALS['tallyho_test']['http'] = release( array( 'prerelease' => true ) );
check( 'updater: ignores pre-releases', false === Tallyho_Updater::check_update( false, array(), 'tallyho/tallyho.php', array() ) );

Tallyho_Updater::clear_cache();
$GLOBALS['tallyho_test']['http'] = release( array( 'assets' => array() ) );
check( 'updater: ignores releases without the zip asset', false === Tallyho_Updater::check_update( false, array(), 'tallyho/tallyho.php', array() ) );

Tallyho_Updater::clear_cache();
$GLOBALS['tallyho_test']['http'] = release(
	array(
		'assets' => array(
			array(
				'name'                 => 'tallyho.zip',
				'browser_download_url' => 'https://evil.example/tallyho.zip',
			),
		),
	)
);
check( 'updater: rejects packages hosted outside the repo', false === Tallyho_Updater::check_update( false, array(), 'tallyho/tallyho.php', array() ) );

Tallyho_Updater::clear_cache();
$GLOBALS['tallyho_test']['http'] = array( 'response' => array( 'code' => 404 ), 'body' => '' );
check( 'updater: no release yet means no update', false === Tallyho_Updater::check_update( false, array(), 'tallyho/tallyho.php', array() ) );
check( 'updater: failure is cached briefly', array() === $GLOBALS['tallyho_test']['transients']['tallyho_github_release'] );

Tallyho_Updater::clear_cache();
$GLOBALS['tallyho_test']['http'] = release();
$info = Tallyho_Updater::plugin_info( false, 'plugin_information', (object) array( 'slug' => 'tallyho' ) );
check( 'updater: details modal has changelog', is_object( $info ) && false !== strpos( $info->sections['changelog'], 'Fixed a thing' ) );
check( 'updater: details modal hides requirement lines', is_object( $info ) && false === strpos( $info->sections['changelog'], 'Requires PHP' ) );
check( 'updater: details ignores other slugs', false === Tallyho_Updater::plugin_info( false, 'plugin_information', (object) array( 'slug' => 'other' ) ) );

// ---- GTM import file ------------------------------------------------------------
GFAPI::$forms = array(
	array( 'id' => 7, 'title' => "  Contact\n Us ", 'tallyhoConversionName' => '' ),
	array( 'id' => 3, 'title' => 'Request an <b>Estimate</b>', 'tallyhoConversionName' => 'Estimate Form' ),
	array( 'id' => 9, 'title' => 'Careers', 'tallyhoEnabled' => '0' ),
	array( 'id' => 12, 'title' => '2025 Promo' ),
	array( 'id' => 14, 'title' => 'Google Review Request' ),
);
$tpl = Tallyho_Gtm_Export::template();
check( 'gtm: template ships with the plugin and loads', is_array( $tpl ) && 2 === count( $tpl['containerVersion']['trigger'] ) );

$sf = Tallyho_Gtm_Export::site_forms();
check( 'gtm: forms sorted by ID', array( 3, 7, 9, 12, 14 ) === array_column( $sf, 'id' ) );
check( 'gtm: titles cleaned', 'Request an Estimate' === $sf[0]['title'] && 'Contact Us' === $sf[1]['title'] );
check( 'gtm: tracking toggle read', false === $sf[2]['enabled'] && true === $sf[1]['enabled'] );

check( 'gtm: event name prefers the Conversion name', 'estimate_form' === Tallyho_Gtm_Export::event_name( $sf[0] ) );
check( 'gtm: event name falls back to the title', 'contact_us' === Tallyho_Gtm_Export::event_name( $sf[1] ) );
check( 'gtm: event name falls back to form_<id>', 'form_12' === Tallyho_Gtm_Export::event_name( $sf[3] ) );
check( 'gtm: reserved GA4 prefix avoided', 'form_google_review_request' === Tallyho_Gtm_Export::event_name( $sf[4] ) );

$out = Tallyho_Gtm_Export::build( $tpl, $sf, 'example.test', '2026-12-11 10:00:00' );
$cv  = $out['containerVersion'];
$per = array_values( array_filter( $cv['trigger'], static fn( $t ) => 0 === strpos( $t['name'], Tallyho_Gtm_Export::TRIGGER_PREFIX ) ) );
check( 'gtm: shared triggers kept', 2 === count( array_intersect( array( 'CE - tallyho_conversion', 'CE - tallyho_conversion (Meta)' ), array_column( $cv['trigger'], 'name' ) ) ) );
check( 'gtm: one trigger per tracked form, none for forms turned off', array( 'CE - tallyho_conversion - #3 Request an Estimate', 'CE - tallyho_conversion - #7 Contact Us', 'CE - tallyho_conversion - #12 2025 Promo', 'CE - tallyho_conversion - #14 Google Review Request' ) === array_column( $per, 'name' ) );
check( 'gtm: trigger matches the event', 'tallyho_conversion' === $per[0]['customEventFilter'][0]['parameter'][1]['value'] && 'CUSTOM_EVENT' === $per[0]['type'] );
check( 'gtm: trigger filters on form_id', '{{DLV - form_id}}' === $per[0]['filter'][0]['parameter'][0]['value'] && '3' === $per[0]['filter'][0]['parameter'][1]['value'] && 'EQUALS' === $per[0]['filter'][0]['type'] );
$tids = array_column( $cv['trigger'], 'triggerId' );
check( 'gtm: trigger IDs unique', count( $tids ) === count( array_unique( $tids ) ) );
check( 'gtm: variables unchanged in number', count( $tpl['containerVersion']['variable'] ) === count( $cv['variable'] ) );

$lkp  = array_values( array_filter( $cv['variable'], static fn( $v ) => 'LKP - form_id to conversion event' === $v['name'] ) )[0];
$map  = array_values( array_filter( $lkp['parameter'], static fn( $p ) => 'map' === $p['key'] ) )[0]['list'];
$rows = array();
foreach ( $map as $row ) {
	$rows[ $row['map'][0]['value'] ] = $row['map'][1]['value'];
}
check( 'gtm: lookup filled with tracked forms only', array( '3' => 'estimate_form', '7' => 'contact_us', '12' => 'form_12', '14' => 'form_google_review_request' ) === $rows );
check( 'gtm: example lookup row removed', ! isset( $rows['999999'] ) );
check( 'gtm: lookup default kept', in_array( 'tallyho_form_submit', array_column( $lkp['parameter'], 'value' ), true ) );
check( 'gtm: container named for the site', 'Tallyho Form Tracking example.test' === $cv['container']['name'] && '2026-12-11 10:00:00' === $out['exportTime'] );
check( 'gtm: template not modified', 2 === count( $tpl['containerVersion']['trigger'] ) );
check( 'gtm: output is valid JSON', is_array( json_decode( json_encode( $out ), true ) ) );

$none = Tallyho_Gtm_Export::build( $tpl, array(), 'example.test', '2026-12-11 10:00:00' );
check( 'gtm: no tracked forms gives shared items and an empty lookup', 2 === count( $none['containerVersion']['trigger'] ) );
check( 'gtm: file name', 'tallyho-gtm-www-example-com-2026-12-11.json' === Tallyho_Gtm_Export::filename( 'www.Example.com', '2026-12-11' ) );

// Names are saved on first download, so renaming a form never changes them.
check( 'gtm save: nothing saved before a download', array() === Tallyho_Gtm_Export::saved() && '' === $sf[1]['saved_event'] );
$saved = Tallyho_Gtm_Export::remember( $sf );
check( 'gtm save: tracked forms saved on download', array( 3, 7, 12, 14 ) === array_keys( $saved ) );
check( 'gtm save: forms with tracking off not saved', ! isset( $saved[9] ) );
check( 'gtm save: saved name comes from the title', 'contact_us' === $saved[7]['event'] && 'Contact Us' === $saved[7]['label'] );

GFAPI::$forms[0]['title'] = 'Get in Touch';
GFAPI::$forms[1]['title'] = 'Free Quote';
$writes = $GLOBALS['tallyho_test']['option_writes'];
$sf2    = Tallyho_Gtm_Export::site_forms();
Tallyho_Gtm_Export::remember( $sf2 );
check( 'gtm save: second download writes nothing when no forms are new', $writes === $GLOBALS['tallyho_test']['option_writes'] );
check( 'gtm save: renamed form keeps its event name', 'contact_us' === Tallyho_Gtm_Export::event_name( $sf2[1] ) );
check( 'gtm save: renamed form keeps its trigger name', 'CE - tallyho_conversion - #7 Contact Us' === Tallyho_Gtm_Export::trigger_name( $sf2[1] ) );
$out2  = Tallyho_Gtm_Export::build( $tpl, Tallyho_Gtm_Export::with_saved( $sf2, Tallyho_Gtm_Export::saved() ), 'example.test', '2026-12-11 11:00:00' );
$names = array_column( $out2['containerVersion']['trigger'], 'name' );
check( 'gtm save: re-export after a rename has the same trigger names', array_column( $per, 'name' ) === array_values( array_filter( $names, static fn( $n ) => 0 === strpos( $n, Tallyho_Gtm_Export::TRIGGER_PREFIX ) ) ) );
$t7 = array_values( array_filter( $out2['containerVersion']['trigger'], static fn( $t ) => false !== strpos( $t['name'], '#7 ' ) ) )[0];
check( 'gtm save: trigger notes show the current title', false !== strpos( $t7['notes'], 'currently titled "Get in Touch"' ) );
check( 'gtm save: Conversion name still wins, as a deliberate change', 'estimate_form' === Tallyho_Gtm_Export::event_name( $sf2[0] ) );

GFAPI::$forms[] = array( 'id' => 20, 'title' => 'New Form' );
$sf3 = Tallyho_Gtm_Export::site_forms();
check( 'gtm save: new form previews its title name before download', 'new_form' === Tallyho_Gtm_Export::event_name( end( $sf3 ) ) && '' === end( $sf3 )['saved_event'] );
$saved3 = Tallyho_Gtm_Export::remember( $sf3 );
check( 'gtm save: new form saved, existing ones untouched', 'new_form' === $saved3[20]['event'] && 'contact_us' === $saved3[7]['event'] );
$GLOBALS['tallyho_test']['options']['tallyho_gtm_forms'] = array( 5 => array( 'event' => 'Bad Name!', 'label' => '<b>x</b>' ), 'x' => 'junk', 6 => array( 'event' => '' ) );
check( 'gtm save: stored values sanitized, junk ignored', array( 5 => array( 'event' => 'bad_name', 'label' => 'x' ) ) === Tallyho_Gtm_Export::saved() );

echo $failed ? "$failed failed\n" : "all $count passed\n";
exit( $failed ? 1 : 0 );
