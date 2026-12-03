<?php
/**
 * Uninstall: remove the plugin's options and cached data.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'bandcond_options' );
delete_transient( 'bandcond_data' );
