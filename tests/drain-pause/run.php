<?php
/**
 * Checks how the drain judges a request with no answer, and the pause alert, outside WordPress:
 *
 *     php tests/drain-pause/run.php
 *
 * Loads the real plugin file. WordPress is replaced by the small stand-ins below; the only
 * network use is one curl_multi request to a closed port on 127.0.0.1, to show what curl
 * reports for a failed transfer. Nothing is sent anywhere.
 *
 * What it checks:
 *   1. A curl_multi transfer that never finished reports HTTP 0, curl_errno() 0 and an empty
 *      body, which the old code logged as "http 0: null" and treated as a refusal (the
 *      Dec 2026 15-day pause). It, and a transfer that failed to connect, are judged unclear.
 *   2. CHTQ::is_unclear() treats HTTP 0 as unclear even with no error code, as well as curl
 *      errors and 5xx; 2xx and 4xx refusals stay clear.
 *   3. CHTQ::pause() stores the reason and time and emails the admin once; a second pause
 *      while still paused sends nothing more.
 *   4. A failing wp_mail is logged and still does not repeat the alert.
 *   5. After resume (settings cleared), a new pause emails again.
 *
 * Exit code 0 when every check passes, 1 otherwise. Added 2026-12-16 with 2.9.1.
 */

error_reporting( E_ALL );
const ABSPATH = '/';
const WPINC   = 'wp-includes';

$log_file = sys_get_temp_dir() . '/chtq-drain-test-' . getmypid() . '.log';
@unlink( $log_file );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $log_file );

$GLOBALS['T'] = array( 'options' => array(), 'mailed' => array(), 'mail_ok' => true );

// ── WordPress stand-ins ─────────────────────────────────────────────────────────────────────
function add_filter() {}
function add_action() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function is_admin() { return false; }
function wp_doing_cron() { return false; }
function apply_filters( $h, $v ) { return $v; }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function maybe_unserialize( $v ) { return is_string( $v ) && @unserialize( $v ) !== false ? unserialize( $v ) : $v; }
function get_option( $k, $d = false ) {
	if ( 'admin_email' === $k ) return 'admin@example.test';
	return $GLOBALS['T']['options'][ $k ] ?? $d;
}
function update_option( $k, $v ) { $GLOBALS['T']['options'][ $k ] = $v; return true; }
function home_url() { return 'https://shop.example.test'; }
function admin_url( $p ) { return 'https://shop.example.test/wp-admin/' . $p; }
function wp_parse_url( $u, $c ) { return parse_url( $u, $c ); }
function wp_mail( $to, $subject, $body ) {
	$GLOBALS['T']['mailed'][] = compact( 'to', 'subject', 'body' );
	return $GLOBALS['T']['mail_ok'];
}
class Fake_WPDB {
	public $prefix  = 'wp_';
	public $options = 'wp_options';
	public function prepare( $q, ...$a ) { return array( $q, $a ); }
	public function get_var( $q ) {
		if ( is_array( $q ) ) { // the fresh settings read
			$v = $GLOBALS['T']['options'][ $q[1][0] ] ?? null;
			return null === $v ? null : serialize( $v );
		}
		return 1234; // waiting emails
	}
}
$GLOBALS['wpdb'] = new Fake_WPDB();

require dirname( __DIR__, 2 ) . '/funnelkit-automations-tosend-queue-by-5daydeal.php';

// ── Helpers ─────────────────────────────────────────────────────────────────────────────────
$fails = 0;
function ok( $c, $label, $detail = '' ) {
	global $fails;
	echo ( $c ? '  ok   ' : '  FAIL ' ) . $label . ( $c || '' === $detail ? '' : " ($detail)" ) . "\n";
	$fails += $c ? 0 : 1;
}
function logs() {
	global $log_file;
	return is_file( $log_file ) ? file_get_contents( $log_file ) : '';
}

// ── 1. What curl_multi reports ──────────────────────────────────────────────────────────────
echo "curl_multi\n";
$mh = curl_multi_init();
$ch = curl_init( 'http://127.0.0.1:1/' );
curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
curl_multi_add_handle( $mh, $ch ); // added, never run: what a run loop that stopped early leaves
$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
$errn = curl_errno( $ch );
$body = json_decode( (string) curl_multi_getcontent( $ch ), true );
ok( 0 === $code && 0 === $errn && null === $body, 'unfinished transfer: http 0, no error, null body', "http $code, curl $errn" );
ok( 'http 0: null' === 'http ' . $code . ': ' . substr( json_encode( $body ), 0, 300 ), 'matches the live pause reason "http 0: null"' );
ok( CHTQ::is_unclear( $code, $errn ), 'judged unclear, so resent with the same key' );
do {
	$st = curl_multi_exec( $mh, $running );
	if ( $running ) curl_multi_select( $mh, 0.5 );
} while ( $running && CURLM_OK === $st );
$results = array();
while ( ( $info = curl_multi_info_read( $mh ) ) ) {
	if ( CURLMSG_DONE === $info['msg'] ) $results[ spl_object_id( $info['handle'] ) ] = (int) $info['result'];
}
$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
$errn = curl_errno( $ch ) ?: ( $results[ spl_object_id( $ch ) ] ?? 0 );
ok( 0 === $code && $errn > 0, 'refused connection: http 0 with a curl error', "http $code, curl $errn" );
ok( CHTQ::is_unclear( $code, $errn ), 'judged unclear' );
curl_multi_remove_handle( $mh, $ch );
curl_multi_close( $mh );

// ── 2. is_unclear ───────────────────────────────────────────────────────────────────────────
echo "is_unclear\n";
foreach ( array( array( 0, 0, true ), array( 0, 28, true ), array( 200, 0, false ), array( 207, 0, false ), array( 401, 0, false ), array( 422, 0, false ), array( 429, 0, false ), array( 500, 0, true ), array( 503, 0, true ), array( 200, 56, true ) ) as list( $c, $e, $want ) ) {
	ok( CHTQ::is_unclear( $c, $e ) === $want, "http $c, curl $e => " . ( $want ? 'unclear' : 'clear' ) );
}

// ── 3. pause emails once ────────────────────────────────────────────────────────────────────
echo "pause alert\n";
CHTQ::pause( 'http 401: {"message":"bad key"}' );
$s = CHTQ::settings( true );
ok( 'http 401: {"message":"bad key"}' === $s['paused'], 'reason stored' );
ok( $s['paused_at'] > 0 && $s['pause_mailed_at'] > 0, 'pause and alert times stored' );
ok( 1 === count( $GLOBALS['T']['mailed'] ), 'one alert email', count( $GLOBALS['T']['mailed'] ) . ' sent' );
$m = $GLOBALS['T']['mailed'][0] ?? array( 'to' => '', 'subject' => '', 'body' => '' );
ok( 'admin@example.test' === $m['to'], 'sent to the admin email' );
ok( false !== strpos( $m['body'], 'wp chtq resume' ) && false !== strpos( $m['body'], '1,234' ), 'body names the fix and the waiting count' );
ok( false === strpos( $m['body'] . $m['subject'], "\u{2014}" ), 'no em dashes in the email' );
$first_at = $s['paused_at'];
CHTQ::pause( 'http 403: {}' );
ok( 1 === count( $GLOBALS['T']['mailed'] ), 'second pause while paused sends nothing' );
ok( CHTQ::settings( true )['paused_at'] === $first_at, 'pause time kept from the first pause' );

// ── 4. failing wp_mail ──────────────────────────────────────────────────────────────────────
echo "failing wp_mail\n";
$GLOBALS['T']['options'] = array();
$GLOBALS['T']['mailed']  = array();
$GLOBALS['T']['mail_ok'] = false;
CHTQ::pause( 'http 401: {}' );
CHTQ::pause( 'http 401: {}' );
ok( 1 === count( $GLOBALS['T']['mailed'] ), 'tried once, not again', count( $GLOBALS['T']['mailed'] ) . ' tries' );
ok( false !== strpos( logs(), 'could not be sent' ), 'failure logged' );

// ── 5. resume, then a new pause emails again ────────────────────────────────────────────────
echo "after resume\n";
$GLOBALS['T']['mail_ok'] = true;
$s = CHTQ::settings( true );
$s['paused'] = '';
$s['paused_at'] = 0;
$s['pause_mailed_at'] = 0; // what `wp chtq resume` does
CHTQ::save( $s );
CHTQ::pause( 'http 401: {}' );
ok( 2 === count( $GLOBALS['T']['mailed'] ), 'new pause, new alert' );

@unlink( $log_file );
echo $fails ? "\n$fails failed\n" : "\nall passed\n";
exit( $fails ? 1 : 0 );
