<?php
if ( 'cli' !== PHP_SAPI && 'phpdbg' !== PHP_SAPI && ( ! defined( 'SISC_TEST_RUNNER' ) || true !== SISC_TEST_RUNNER ) ) {
	http_response_code( 403 );
	exit;
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );
define( 'SISC_VERSION', '1.6.0' );
define( 'SISC_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'SISC_PLUGIN_URL', 'https://example.test/plugins/sisc/' );
define( 'SISC_PLUGIN_BASENAME', 'secure-image-sequence-captcha/secure-image-sequence-captcha.php' );
define( 'SISC_OPTIONS_NAME', 'sisc_options' );
define( 'SISC_TAXONOMY', 'sisc_captcha_category' );
define( 'SISC_SEQUENCE_LENGTH', 4 );
define( 'SISC_TOTAL_IMAGES', 9 );
define( 'SISC_CHALLENGE_TTL', 180 );
define( 'SISC_MIN_SOLVE_TIME', 2 );
define( 'SISC_CHALLENGE_PREFIX', 'sisc_ch16_' );
define( 'SISC_CLEANUP_HOOK', 'sisc_cleanup_security_records' );
function get_option( $name, $default = false ) { return $default; }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, is_array($args)?$args:array() ); }
function add_action() { return true; }
function add_filter() { return true; }
function is_admin() { return true; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_textarea_field( $v ) { return trim( (string) $v ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function sanitize_key( $v ) { return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$v)); }
function wp_unslash( $v ) { return $v; }
function wp_salt( $scheme = 'auth' ) { return 'smoke-' . $scheme; }
function is_ssl() { return false; }
function apply_filters( $tag, $value ) { return $value; }
function get_transient() { return false; }
function set_transient() { return true; }
function add_option() { return true; }
require_once dirname( __DIR__ ) . '/includes/class-sisc-security.php';
require_once dirname( __DIR__ ) . '/includes/class-sisc-challenge.php';
require_once dirname( __DIR__ ) . '/includes/class-sisc-plugin.php';
$plugin = SISC_Plugin::instance();
if ( ! $plugin instanceof SISC_Plugin ) { fwrite(STDERR,"FAIL: plugin bootstrap\n"); exit(1); }
$clean = $plugin->sanitize_options(array(
  'enable_comments'=>'1', 'enable_login'=>'1', 'enable_register'=>'x',
  'image_source'=>'invalid', 'login_lockdown_attempts'=>'9999',
  'login_lockdown_duration'=>'0', 'proxy_header'=>'x_forwarded_for',
  'trusted_proxy_cidrs'=>"0.0.0.0/0\n198.51.100.0/24\nnot-an-ip"
));
if ( 1 !== $clean['enable_comments'] || 1 !== $clean['enable_login'] || 0 !== $clean['enable_register'] ) { fwrite(STDERR,"FAIL: checkbox sanitation\n"); exit(1); }
if ( 'predefined' !== $clean['image_source'] || 100 !== $clean['login_lockdown_attempts'] || 1 !== $clean['login_lockdown_duration'] ) { fwrite(STDERR,"FAIL: bounds sanitation\n"); exit(1); }
if ( '198.51.100.0/24' !== $clean['trusted_proxy_cidrs'] ) { fwrite(STDERR,"FAIL: CIDR sanitation: {$clean['trusted_proxy_cidrs']}\n"); exit(1); }
echo "PASS: plugin bootstrap and settings sanitation\n";
