<?php
/**
 * Uninstall: remove the plugin's options and cached data.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'bandcond_options' );
delete_option( 'bandcond_voacap_ssn' );
delete_option( 'bandcond_voacap_prewarm_idx' );
delete_transient( 'bandcond_data' );
wp_clear_scheduled_hook( 'bandcond_voacap_prewarm' );

// Remove every stored VOACAP path payload.
global $wpdb;
if ( isset( $wpdb ) ) {
	$like = $wpdb->esc_like( 'bandcond_voacap_path_' ) . '%';
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s", $like ) );
	if ( is_array( $rows ) ) {
		foreach ( $rows as $name ) {
			delete_option( $name );
		}
	}
}
