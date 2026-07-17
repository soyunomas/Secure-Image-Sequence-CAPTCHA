<?php
/**
 * Plugin Name:       Secure Image Sequence CAPTCHA
 * Plugin URI:        https://github.com/soyunomas/Secure-Image-Sequence-CAPTCHA
 * Description:       Protects comments, login and registration with one-time visual challenges, rate limiting and secure lockdown.
 * Version:           1.6.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Soyunomas
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       secure-image-sequence-captcha
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SISC_VERSION', '1.6.0' );
define( 'SISC_PLUGIN_FILE', __FILE__ );
define( 'SISC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SISC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SISC_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'SISC_OPTIONS_NAME', 'sisc_options' );
define( 'SISC_TAXONOMY', 'sisc_captcha_category' );
define( 'SISC_SEQUENCE_LENGTH', 4 );
define( 'SISC_TOTAL_IMAGES', 9 );
define( 'SISC_CHALLENGE_TTL', 3 * MINUTE_IN_SECONDS );
define( 'SISC_MIN_SOLVE_TIME', 2 );
define( 'SISC_CHALLENGE_PREFIX', 'sisc_ch16_' );
define( 'SISC_CLEANUP_HOOK', 'sisc_cleanup_security_records' );

require_once SISC_PLUGIN_DIR . 'includes/class-sisc-security.php';
require_once SISC_PLUGIN_DIR . 'includes/class-sisc-challenge.php';
require_once SISC_PLUGIN_DIR . 'includes/class-sisc-plugin.php';

register_activation_hook( __FILE__, array( 'SISC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SISC_Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		SISC_Plugin::instance();
	}
);
