<?php
/**
 * Plugin Name:       Band Conditions Dashboard
 * Plugin URI:        https://github.com/MM0ZIF-WX/Band-Conditions-Dashboard
 * Description:       Live HF band conditions and solar indices for amateur radio — solar flux, K/A indices, day/night band ratings, VHF openings and VOACAP path forecasts — via a shortcode. Data from N0NBH (hamqsl.com) with NOAA SWPC as fallback; VOACAP monthly medians via the DXtron public API.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Marcus Hazel-McGown (MM0ZIF)
 * Author URI:        https://mm0zif.radio/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       band-conditions
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BANDCOND_VERSION', '1.2.0' );
define( 'BANDCOND_PLUGIN_FILE', __FILE__ );
define( 'BANDCOND_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BANDCOND_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BANDCOND_OPTION', 'bandcond_options' );
define( 'BANDCOND_TRANSIENT', 'bandcond_data' );

require_once BANDCOND_PLUGIN_DIR . 'includes/class-bandcond-fetcher.php';
require_once BANDCOND_PLUGIN_DIR . 'includes/class-bandcond-admin.php';
require_once BANDCOND_PLUGIN_DIR . 'includes/class-bandcond-shortcode.php';
require_once BANDCOND_PLUGIN_DIR . 'includes/class-bandcond-voacap.php';
require_once BANDCOND_PLUGIN_DIR . 'includes/class-bandcond-github-updater.php';

// Automatic version updates from published GitHub releases for MM0ZIF-WX/Band-Conditions-Dashboard.
BandCond_GitHub_Updater::init( BANDCOND_PLUGIN_FILE, BANDCOND_VERSION, 'MM0ZIF-WX/Band-Conditions-Dashboard' );

/**
 * Default settings.
 *
 * @return array
 */
function bandcond_default_options() {
	return array(
		'feed_url'      => 'https://www.hamqsl.com/solarxml.php',
		'latitude'      => 58.21,
		'longitude'     => -6.39,
		'cache_minutes'        => 30,
		'show_indices'         => 1,
		'show_bands'           => 1,
		'show_vhf'             => 1,
		'station_label'        => '',
		'voacap_power_w'       => 100,
		'voacap_required_snr'  => 67,
		'voacap_tx_antenna'    => 'isotrope',
		'voacap_rx_antenna'    => 'swwhip.voa',
		'voacap_paths'         => BandCond_Voacap::default_paths(),
	);
}

/**
 * Get the plugin settings, merged over defaults.
 *
 * @return array
 */
function bandcond_get_options() {
	$saved = get_option( BANDCOND_OPTION, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, bandcond_default_options() );
}

/**
 * One-time correction: installs before 1.1.1 saved the HamQSL feed
 * URL without the .php extension (which 404s and forces the NOAA
 * fallback). If the saved value is still that exact old default,
 * correct it in place and drop the cached fallback data. Custom
 * feed URLs are never touched.
 */
function bandcond_fix_feed_url() {
	$saved = get_option( BANDCOND_OPTION, false );
	if ( is_array( $saved ) && isset( $saved['feed_url'] ) && 'https://www.hamqsl.com/solarxml/' === trim( (string) $saved['feed_url'] ) ) {
		$saved['feed_url'] = 'https://www.hamqsl.com/solarxml.php';
		update_option( BANDCOND_OPTION, $saved, false );
		delete_transient( BANDCOND_TRANSIENT );
	}
}
add_action( 'init', 'bandcond_fix_feed_url', 20 );

/**
 * Activation: seed the default options.
 */
function bandcond_activate() {
	if ( false === get_option( BANDCOND_OPTION ) ) {
		add_option( BANDCOND_OPTION, bandcond_default_options() );
	}
}
register_activation_hook( __FILE__, 'bandcond_activate' );

/**
 * Deactivation: drop the cached data (options stay, so settings survive).
 */
function bandcond_deactivate() {
	delete_transient( BANDCOND_TRANSIENT );
	BandCond_Voacap::unschedule_prewarm();
}
register_deactivation_hook( __FILE__, 'bandcond_deactivate' );

/**
 * Boot the admin and shortcode handlers.
 */
function bandcond_init() {
	BandCond_Admin::init();
	BandCond_Shortcode::init();
	BandCond_Voacap::init();
}
add_action( 'init', 'bandcond_init' );

/**
 * Load translations.
 */
function bandcond_load_textdomain() {
	load_plugin_textdomain( 'band-conditions', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'plugins_loaded', 'bandcond_load_textdomain' );
