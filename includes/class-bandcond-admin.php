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
				<?php esc_html_e( 'Use show="indices", show="bands" or show="vhf" to show one block only, and title="" to change the heading.', 'band-conditions' ); ?>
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
							<input type="number" step="0.01" min="-90" max="90" id="bandcond-latitude" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[latitude]" value="<?php echo esc_attr( $options['latitude'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Used to work out whether it is day or night at your station, so the current column is highlighted.', 'band-conditions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="bandcond-longitude"><?php esc_html_e( 'Station longitude', 'band-conditions' ); ?></label></th>
						<td>
							<input type="number" step="0.01" min="-180" max="180" id="bandcond-longitude" name="<?php echo esc_attr( BANDCOND_OPTION ); ?>[longitude]" value="<?php echo esc_attr( $options['longitude'] ); ?>" />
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
			<p class="description">
				<?php esc_html_e( 'Solar and band data: Paul Herrman, N0NBH (hamqsl.com) and NOAA Space Weather Prediction Center. Please keep the credit link in the shortcode output intact.', 'band-conditions' ); ?>
			</p>
		</div>
		<?php
	}
}
