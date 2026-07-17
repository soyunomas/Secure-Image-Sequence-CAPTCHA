<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'sisc_options' );
wp_clear_scheduled_hook( 'sisc_cleanup_security_records' );
global $wpdb;
foreach ( array( '_transient_sisc_', '_transient_timeout_sisc_', 'sisc_used_' ) as $prefix ) {
	$like = $wpdb->esc_like( $prefix ) . '%';
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
}
