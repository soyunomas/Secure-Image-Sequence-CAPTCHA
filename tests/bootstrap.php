<?php
if ( 'cli' !== PHP_SAPI && 'phpdbg' !== PHP_SAPI && ( ! defined( 'SISC_TEST_RUNNER' ) || true !== SISC_TEST_RUNNER ) ) {
	http_response_code( 403 );
	exit;
}
// Minimal WordPress stubs for isolated security tests.
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
$test_transients = array();
$test_options    = array();
function sanitize_text_field( $value ) { return is_string( $value ) ? trim( preg_replace( '/[\x00-\x1F\x7F]/', '', $value ) ) : ''; }
function wp_unslash( $value ) { return $value; }
function wp_salt( $scheme = 'auth' ) { return 'unit-test-secret-' . $scheme; }
function is_ssl() { return false; }
function apply_filters( $tag, $value ) { return $value; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function get_transient( $key ) { global $test_transients; return isset( $test_transients[ $key ] ) ? $test_transients[ $key ] : false; }
function set_transient( $key, $value, $expiration ) { global $test_transients; $test_transients[ $key ] = $value; return true; }
function add_option( $key, $value, $deprecated = '', $autoload = false ) { global $test_options; if ( array_key_exists( $key, $test_options ) ) { return false; } $test_options[ $key ] = $value; return true; }
require_once dirname( __DIR__ ) . '/includes/class-sisc-security.php';

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) { define( 'MINUTE_IN_SECONDS', 60 ); }
if ( ! defined( 'MB_IN_BYTES' ) ) { define( 'MB_IN_BYTES', 1048576 ); }
define( 'SISC_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'SISC_TOTAL_IMAGES', 9 );
define( 'SISC_SEQUENCE_LENGTH', 4 );
define( 'SISC_CHALLENGE_PREFIX', 'sisc_ch16_' );
define( 'SISC_CHALLENGE_TTL', 180 );
define( 'SISC_MIN_SOLVE_TIME', 0 );
define( 'SISC_TAXONOMY', 'sisc_captcha_category' );
class WP_Error {
	private $code; private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text, $domain = null ) { return $text; }
function wp_list_pluck( $list, $field ) { return array_map( function( $item ) use ( $field ) { return is_array( $item ) ? $item[$field] : $item->$field; }, $list ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function delete_transient( $key ) { global $test_transients; unset( $test_transients[$key] ); return true; }
function wp_get_upload_dir() { return array( 'basedir' => sys_get_temp_dir() ); }
function wp_check_filetype( $path ) { return array( 'type' => 'image/png' ); }
function status_header( $status ) {}
require_once dirname( __DIR__ ) . '/includes/class-sisc-challenge.php';
