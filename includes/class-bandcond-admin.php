<?php
/**
 * Settings page: Settings > Band Conditions.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BandCond_Admin {

	/**
	 * Hook the settings page and actions.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
	}

	/**
	 * Add the settings page.
	 */
	public static function register_menu() {
		add_options_page(
			__( 'Band Conditions', 'band-conditions' ),
			__( 'Band Conditions', 'band-conditions' ),
			'manage_options',
			'band-conditions',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Register the setting and its sanitiser.
	 */
	public static function register_settings() {
		register_setting(
			'bandcond_settings',
			BANDCOND_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => bandcond_default_options(),
			)
		);
	}

	/**
	 * Sanitise settings on save.
	 *
	 * @param array $input Raw input.
	 * @return array Cleaned settings.
	 */
	public static function sanitize( $input ) {
		$clean = bandcond_default_options();

		if ( isset( $input['feed_url'] ) ) {
			$clean['feed_url'] = esc_url_raw( trim( (string) $input['feed_url'] ) );
		}
		if ( isset( $input['latitude'] ) && is_numeric( $input['latitude'] ) ) {
			$clean['latitude'] = max( -90, min( 90, (float) $input['latitude'] ) );
		}
		if ( isset( $input['longitude'] ) && is_numeric( $input['longitude'] ) ) {
			$clean['longitude'] = max( -180, min( 180, (float) $input['longitude'] ) );
		}
		if ( isset( $input['cache_minutes'] ) && is_numeric( $input['cache_minutes'] ) ) {
			$clean['cache_minutes'] = max( 5, min( 240, (int) $input['cache_minutes'] ) );
		}
		$clean['show_indices'] = ! empty( $input['show_indices'] ) ? 1 : 0;
		$clean['show_bands']   = ! empty( $input['show_bands'] ) ? 1 : 0;
		$clean['show_vhf']     = ! empty( $input['show_vhf'] ) ? 1 : 0;

		if ( isset( $input['station_label'] ) ) {
			$clean['station_label'] = substr( sanitize_text_field( (string) $input['station_label'] ), 0, 40 );
		}
		if ( isset( $input['voacap_power_w'] ) && is_numeric( $input['voacap_power_w'] ) ) {
			$clean['voacap_power_w'] = max( 1, min( 10000, (int) $input['voacap_power_w'] ) );
		}
		if ( isset( $input['voacap_required_snr'] ) && is_numeric( $input['voacap_required_snr'] ) ) {
			$clean['voacap_required_snr'] = max( -50, min( 300, (float) $input['voacap_required_snr'] ) );
		}
		foreach ( array( 'voacap_tx_antenna', 'voacap_rx_antenna' ) as $ant_key ) {
			if ( isset( $input[ $ant_key ] ) ) {
				$value = preg_replace( '/[^a-zA-Z0-9._-]/', '', (string) $input[ $ant_key ] );
				$clean[ $ant_key ] = substr( $value, 0, 60 );
			}
		}
		if ( isset( $input['voacap_tx_antenna'] ) && '' === $clean['voacap_tx_antenna'] ) {
			$clean['voacap_tx_antenna'] = 'isotrope';
		}
		if ( isset( $input['voacap_rx_antenna'] ) && '' === $clean['voacap_rx_antenna'] ) {
			$clean['voacap_rx_antenna'] = 'swwhip.voa';
		}
		if ( isset( $input['voacap_paths'] ) && is_array( $input['voacap_paths'] ) ) {
			$rows = array();
			foreach ( array_slice( $input['voacap_paths'], 0, 12 ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$label = isset( $row['label'] ) ? substr( sanitize_text_field( (string) $row['label'] ), 0, 40 ) : '';
				if ( '' === trim( $label ) ) {
					continue;
				}
				$lat = isset( $row['lat'] ) && is_numeric( $row['lat'] ) ? max( -90, min( 90, (float) $row['lat'] ) ) : 0.0;
				$lon = isset( $row['lon'] ) && is_numeric( $row['lon'] ) ? max( -180, min( 180, (float) $row['lon'] ) ) : 0.0;
				$rows[] = array(
					'label'   => $label,
					'lat'     => $lat,
					'lon'     => $lon,
					'enabled' => ! empty( $row['enabled'] ) ? 1 : 0,
				);
			}
			$clean['voacap_paths'] = $rows;
		}

		return $clean;
	}

	/**
	 * Handle the "Test fetch" and "Clear cache" buttons.
	 */
	public static function handle_actions() {
		if ( ! isset( $_GET['page'] ) || 'band-conditions' !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! isset( $_GET['bandcond_action'] ) || ! isset( $_GET['_wpnonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ), 'bandcond_action' ) ) {
			return;
		}

		$action = sanitize_key( $_GET['bandcond_action'] );
		if ( 'test' === $action ) {
			delete_transient( BANDCOND_TRANSIENT );
			$data = BandCond_Fetcher::get_data( true );
			if ( 'none' === $data['source'] ) {
				add_settings_error(
					'bandcond',
					'bandcond_test_fail',
					__( 'Fetch failed: ', 'band-conditions' ) . $data['error'],
					'error'
				);
			} else {
				$source = 'hamqsl' === $data['source'] ? 'N0NBH / hamqsl.com' : 'NOAA SWPC (derived ratings)';
				add_settings_error(
					'bandcond',
					'bandcond_test_ok',
					sprintf(
						/* translators: %s: data source name. */
						__( 'Fetch worked — data from %s.', 'band-conditions' ),
						$source
					),
					'updated'
				);
			}
		} elseif ( 'clear' === $action ) {
			delete_transient( BANDCOND_TRANSIENT );
			add_settings_error(
				'bandcond',
				'bandcond_cleared',
				__( 'Cached data cleared. The next page view will fetch fresh data.', 'band-conditions' ),
				'updated'
			);
		} elseif ( 'voacap_fetch' === $action ) {
			$slug    = isset( $_GET['voacap_path'] ) ? sanitize_key( (string) $_GET['voacap_path'] ) : '';
			$options = bandcond_get_options();
			$presets = BandCond_Voacap::get_presets( $options );
			if ( '' !== $slug && isset( $presets[ $slug ] ) ) {
				if ( BandCond_Voacap::fetch_path( $slug ) ) {
					$stored = get_option( 'bandcond_voacap_path_' . $slug, false );
					add_settings_error(
						'bandcond',
						'bandcond_voacap_ok',
						sprintf(
							/* translators: 1: path label, 2: generated time. */
							__( 'VOACAP path %1$s fetched — generated %2$s UTC.', 'band-conditions' ),
							$presets[ $slug ]['label'],
							is_array( $stored ) && isset( $stored['generated_utc'] ) ? $stored['generated_utc'] : __( 'just now', 'band-conditions' )
						),
						'updated'
					);
				} else {
					add_settings_error(
						'bandcond',
						'bandcond_voacap_fail',
						sprintf(
							/* translators: %s: path label. */
							__( 'VOACAP fetch failed for %s. The last good run (if any) is still served.', 'band-conditions' ),
							$presets[ $slug ]['label']
						),
						'error'
					);
				}
			}
		} elseif ( 'voacap_clear' === $action ) {
			BandCond_Voacap::clear_path_cache();
			add_settings_error(
				'bandcond',
				'bandcond_voacap_cleared',
				__( 'VOACAP path cache cleared. The next page view of each path will fetch fresh predictions.', 'band-conditions' ),
				'updated'
			);
		}
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$options = bandcond_get_options();
		$cached  = get_transient( BANDCOND_TRANSIENT );
		$saved_paths = isset( $options['voacap_paths'] ) && is_array( $options['voacap_paths'] ) ? $options['voacap_paths'] : BandCond_Voacap::default_paths();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Band Conditions', 'band-conditions' ); ?></h1>
			<p>
				<?php
				printf(
					/* translators: %s: shortcode. */
					esc_html__( 'Show the dashboard on any page or post with the shortcode %s.', 'band-conditions' ),
					'<code>[band_conditions]</code>'
				);
				?>
				<?php esc_html_e( 'Use show="indices", show="bands", show="vhf" or show="paths" to show one block only (show="paths" renders the VOACAP path forecasts), and title="" to change the heading.', 'band-conditions' ); ?>
			</p>
			<?php settings_errors( 'bandcond' ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'bandcond_settings' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="bandcond-feed-url"><?php esc_html_e( 'HamQSL feed URL', 'band-conditions' ); ?></label></th>
						<td>
							<input type="url" id="bandcond-feed-url" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[feed_url]" value="<?php echo esc_attr( $options['feed_url'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'N0NBH solar XML feed. If it cannot be fetched or parsed, the plugin falls back to NOAA SWPC data and derives the band ratings.', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-latitude"><?php esc_html_e( 'Station latitude', 'band-conditions' ); ?></label></th>
						<td>
							<input type="number" step="0.0001" min="-90" max="90" id="bandcond-latitude" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[latitude]" value="<?php echo esc_attr( $options['latitude'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Station location: used for the day/night highlight and as the VOACAP transmitter location.', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-longitude"><?php esc_html_e( 'Station longitude', 'band-conditions' ); ?></label></th>
						<td>
							<input type="number" step="0.0001" min="-180" max="180" id="bandcond-longitude" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[longitude]" value="<?php echo esc_attr( $options['longitude'] ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-cache"><?php esc_html_e( 'Cache (minutes)', 'band-conditions' ); ?></label></th>
						<td>
							<input type="number" step="5" min="5" max="240" id="bandcond-cache" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[cache_minutes]" value="<?php echo esc_attr( $options['cache_minutes'] ); ?>" />
							<p class="description"><?php esc_html_e( 'How long to cache the fetched data. The HamQSL feed updates about once an hour; please do not set this below 30 minutes for that feed.', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Show blocks', 'band-conditions' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[show_indices]" value="1" <?php checked( $options['show_indices'], 1 ); ?> /> <?php esc_html_e( 'Solar indices', 'band-conditions' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[show_bands]" value="1" <?php checked( $options['show_bands'], 1 ); ?> /> <?php esc_html_e( 'HF band table', 'band-conditions' ); ?></label><br />
							<label><input type="checkbox" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[show_vhf]" value="1" <?php checked( $options['show_vhf'], 1 ); ?> /> <?php esc_html_e( 'VHF (aurora / sporadic-E)', 'band-conditions' ); ?></label>
						</td>
					</tr>
				</table>
				<h2><?php esc_html_e( 'VOACAP path forecasts', 'band-conditions' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Monthly-median VOACAP predictions from your station location (above) to each enabled path, via the DXtron public VOACAP API with the NOAA SWPC observed sunspot number. Changing power, SNR, antennas or coordinates refetches the affected paths automatically.', 'band-conditions' ); ?></p>
				<table class="form-table">
					<tr>
						<th scope="row"><label for="bandcond-station-label"><?php esc_html_e( 'Station label', 'band-conditions' ); ?></label></th>
						<td>
							<input type="text" id="bandcond-station-label" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[station_label]" value="<?php echo esc_attr( isset( $options['station_label'] ) ? (string) $options['station_label'] : '' ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Shown on the path buttons, e.g. "Marybank → Edinburgh". Leave blank to show path names only.', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-voacap-power"><?php esc_html_e( 'Transmit power (W)', 'band-conditions' ); ?></label></th>
						<td>
							<input type="number" step="1" min="1" max="10000" id="bandcond-voacap-power" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_power_w]" value="<?php echo esc_attr( isset( $options['voacap_power_w'] ) ? (string) $options['voacap_power_w'] : '100' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-voacap-snr"><?php esc_html_e( 'Required SNR (dB)', 'band-conditions' ); ?></label></th>
						<td>
							<input type="number" step="1" min="-50" max="300" id="bandcond-voacap-snr" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_required_snr]" value="<?php echo esc_attr( isset( $options['voacap_required_snr'] ) ? (string) $options['voacap_required_snr'] : '67' ); ?>" />
							<p class="description"><?php esc_html_e( 'Signal-to-noise ratio required for a circuit to count as reliable (67 dB is the usual SSB planning value).', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-voacap-tx-ant"><?php esc_html_e( 'TX antenna file', 'band-conditions' ); ?></label></th>
						<td>
							<input type="text" id="bandcond-voacap-tx-ant" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_tx_antenna]" value="<?php echo esc_attr( isset( $options['voacap_tx_antenna'] ) ? (string) $options['voacap_tx_antenna'] : 'isotrope' ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'DXtron/VOACAP antenna file name for the transmitter (default: isotrope).', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-voacap-rx-ant"><?php esc_html_e( 'RX antenna file', 'band-conditions' ); ?></label></th>
						<td>
							<input type="text" id="bandcond-voacap-rx-ant" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_rx_antenna]" value="<?php echo esc_attr( isset( $options['voacap_rx_antenna'] ) ? (string) $options['voacap_rx_antenna'] : 'swwhip.voa' ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'DXtron/VOACAP antenna file name for the receiver (default: swwhip.voa, a simple whip).', 'band-conditions' ); ?></p>
						</td>
					</tr>
				</table>
				<h3><?php esc_html_e( 'Paths', 'band-conditions' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Up to 12 paths. Leave a label blank to ignore that row. The shortcode slug is derived from the label (e.g. "New York" becomes new-york).', 'band-conditions' ); ?></p>
				<table class="form-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Path label', 'band-conditions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Latitude', 'band-conditions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Longitude', 'band-conditions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Enabled', 'band-conditions' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php for ( $i = 0; $i < 12; $i++ ) : ?>
							<?php $row = isset( $saved_paths[ $i ] ) && is_array( $saved_paths[ $i ] ) ? $saved_paths[ $i ] : array(); ?>
							<tr>
								<td><input type="text" id="bandcond-voacap-path-label-<?php echo esc_attr( (string) $i ); ?>" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_paths][<?php echo esc_attr( (string) $i ); ?>][label]" value="<?php echo esc_attr( isset( $row['label'] ) ? (string) $row['label'] : '' ); ?>" class="regular-text" /></td>
								<td><input type="number" step="0.0001" min="-90" max="90" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_paths][<?php echo esc_attr( (string) $i ); ?>][lat]" value="<?php echo esc_attr( isset( $row['lat'] ) ? (string) $row['lat'] : '' ); ?>" /></td>
								<td><input type="number" step="0.0001" min="-180" max="180" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_paths][<?php echo esc_attr( (string) $i ); ?>][lon]" value="<?php echo esc_attr( isset( $row['lon'] ) ? (string) $row['lon'] : '' ); ?>" /></td>
								<td><label><input type="checkbox" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[voacap_paths][<?php echo esc_attr( (string) $i ); ?>][enabled]" value="1" <?php checked( isset( $row['enabled'] ) ? (int) $row['enabled'] : 0, 1 ); ?> /> <?php esc_html_e( 'Show', 'band-conditions' ); ?></label></td>
							</tr>
						<?php endfor; ?>
					</tbody>
				</table>
				<?php submit_button(); ?>
			</form>
			<hr />
			<h2><?php esc_html_e( 'Data status', 'band-conditions' ); ?></h2>
			<?php if ( is_array( $cached ) && ! empty( $cached ) ) : ?>
				<p>
					<?php
					printf(
						/* translators: 1: data source name, 2: update time. */
						esc_html__( 'Cached report from %1$s, updated %2$s.', 'band-conditions' ),
						'hamqsl' === $cached['source'] ? 'N0NBH / hamqsl.com' : 'NOAA SWPC',
						gmdate( 'H:i', (int) $cached['fetched_at'] ) . ' UTC'
					);
					?>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'No data cached yet. The first page view with the shortcode will fetch it.', 'band-conditions' ); ?></p>
			<?php endif; ?>
			<p>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'options-general.php?page=band-conditions&bandcond_action=test' ), 'bandcond_action' ) ); ?>"><?php esc_html_e( 'Test fetch now', 'band-conditions' ); ?></a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'options-general.php?page=band-conditions&bandcond_action=clear' ), 'bandcond_action' ) ); ?>"><?php esc_html_e( 'Clear cache', 'band-conditions' ); ?></a>
			</p>
			<h2><?php esc_html_e( 'VOACAP path status', 'band-conditions' ); ?></h2>
			<?php $voacap_presets = BandCond_Voacap::get_presets( $options ); ?>
			<?php if ( ! empty( $voacap_presets ) ) : ?>
				<table class="widefat striped" style="max-width:760px;">
					<thead><tr><th scope="col"><?php esc_html_e( 'Path', 'band-conditions' ); ?></th><th scope="col"><?php esc_html_e( 'Generated (UTC)', 'band-conditions' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'band-conditions' ); ?></th><th scope="col"><?php esc_html_e( 'Fetch now', 'band-conditions' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( $voacap_presets as $vslug => $vpreset ) : ?>
							<?php
							$vstored = get_option( 'bandcond_voacap_path_' . $vslug, false );
							$vfp = BandCond_Voacap::fingerprint_for( $options, $vpreset );
							$vcurrent = is_array( $vstored ) && isset( $vstored['month_key'] ) && $vstored['month_key'] === gmdate( 'Y-m' ) && isset( $vstored['fingerprint'] ) && $vstored['fingerprint'] === $vfp;
							?>
							<tr>
								<td><?php echo esc_html( $vpreset['label'] ); ?></td>
								<td><?php echo esc_html( is_array( $vstored ) && isset( $vstored['generated_utc'] ) ? (string) $vstored['generated_utc'] : '—' ); ?></td>
								<td><?php echo esc_html( ! is_array( $vstored ) ? __( 'Not generated yet', 'band-conditions' ) : ( $vcurrent ? sprintf( __( 'Current (%s)', 'band-conditions' ), isset( $vstored['month_label'] ) ? $vstored['month_label'] : '' ) : __( 'Stale — refreshes on next view', 'band-conditions' ) ) ); ?></td>
								<td><a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'options-general.php?page=band-conditions&bandcond_action=voacap_fetch&voacap_path=' . $vslug ), 'bandcond_action' ) ); ?>"><?php esc_html_e( 'Fetch now', 'band-conditions' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'options-general.php?page=band-conditions&bandcond_action=voacap_clear' ), 'bandcond_action' ) ); ?>"><?php esc_html_e( 'Clear VOACAP cache', 'band-conditions' ); ?></a></p>
			<?php else : ?>
				<p><?php esc_html_e( 'No VOACAP paths are enabled.', 'band-conditions' ); ?></p>
			<?php endif; ?>
			<p class="description">
				<?php esc_html_e( 'Solar and band data: Paul Herrman, N0NBH (hamqsl.com) and NOAA Space Weather Prediction Center. VOACAP forecasts: DXtron public VOACAP API with NOAA SWPC sunspot numbers. Please keep the credit link in the shortcode output intact.', 'band-conditions' ); ?>
			</p>
		</div>
		<?php
	}
}
