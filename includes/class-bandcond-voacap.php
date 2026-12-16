<?php
/**
 * VOACAP path forecasts for the Band Conditions Dashboard.
 *
 * Monthly-median point-to-point HF predictions from the configured
 * station location to preset (admin-editable) paths, fetched
 * server-side from the DXtron public VOACAP API (no auth documented),
 * parsed from the Method 30 raw output, and cached per path/month.
 * These are monthly-median planning values, not live conditions.
 * Last-good payloads are served stale, labelled as such, when the
 * API cannot be reached or the prediction settings have changed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BandCond_Voacap {

	const DXTRON_URL = 'https://voacap.dxtron.com/api/voacap/public';
	const SSN_URL    = 'https://services.swpc.noaa.gov/json/solar-cycle/observed-solar-cycle-indices.json';
	const CRON_HOOK  = 'bandcond_voacap_prewarm';

	/**
	 * Hook REST routes, the pre-warm cron and scheduled-event cleanup.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_route' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'prewarm_run' ) );
		// Schedule directly: init() itself runs on the init hook, so
		// registering another init callback here would never fire.
		self::schedule_prewarm();
	}

	/**
	 * Remove the pre-warm schedule (used on deactivation/uninstall).
	 */
	public static function unschedule_prewarm() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Bands in display/request order, with centre frequencies (MHz).
	 *
	 * @return array<string,float>
	 */
	public static function bands() {
		return array(
			'80m' => 3.65,
			'60m' => 5.35,
			'40m' => 7.1,
			'30m' => 10.1,
			'20m' => 14.2,
			'17m' => 18.1,
			'15m' => 21.2,
			'12m' => 24.9,
			'10m' => 28.3,
		);
	}

	/**
	 * Default VOACAP path presets: label, latitude, longitude, enabled.
	 *
	 * @return array<int,array{label:string,lat:float,lon:float,enabled:int}>
	 */
	public static function default_paths() {
		return array(
			array( 'label' => 'Edinburgh', 'lat' => 55.95, 'lon' => -3.19, 'enabled' => 1 ),
			array( 'label' => 'London', 'lat' => 51.5074, 'lon' => -0.1278, 'enabled' => 1 ),
			array( 'label' => 'Dublin', 'lat' => 53.3498, 'lon' => -6.2603, 'enabled' => 1 ),
			array( 'label' => 'Reykjavik', 'lat' => 64.15, 'lon' => -21.94, 'enabled' => 1 ),
			array( 'label' => 'Oslo', 'lat' => 59.91, 'lon' => 10.75, 'enabled' => 1 ),
			array( 'label' => 'Berlin', 'lat' => 52.52, 'lon' => 13.405, 'enabled' => 1 ),
			array( 'label' => 'New York', 'lat' => 40.7128, 'lon' => -74.006, 'enabled' => 1 ),
			array( 'label' => 'Toronto', 'lat' => 43.6532, 'lon' => -79.3832, 'enabled' => 1 ),
		);
	}

	/**
	 * Resolve the enabled presets from the saved settings.
	 *
	 * Slugs are derived from labels with sanitize_title() and made
	 * unique. Rows with an empty label or out-of-range coordinates
	 * are skipped.
	 *
	 * @param array $options Plugin options (bandcond_get_options()).
	 * @return array<string,array{label:string,lat:float,lon:float}> Slug => preset.
	 */
	public static function get_presets( $options ) {
		$rows    = isset( $options['voacap_paths'] ) && is_array( $options['voacap_paths'] )
			? $options['voacap_paths']
			: self::default_paths();
		$presets = array();
		$used    = array();
		foreach ( array_slice( $rows, 0, 12 ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['enabled'] ) ) {
				continue;
			}
			$label = isset( $row['label'] ) ? trim( (string) $row['label'] ) : '';
			$lat   = isset( $row['lat'] ) && is_numeric( $row['lat'] ) ? (float) $row['lat'] : null;
			$lon   = isset( $row['lon'] ) && is_numeric( $row['lon'] ) ? (float) $row['lon'] : null;
			if ( '' === $label || null === $lat || null === $lon ) {
				continue;
			}
			if ( $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 ) {
				continue;
			}
			$slug = sanitize_title( $label );
			if ( '' === $slug ) {
				continue;
			}
			$base = $slug;
			$n    = 2;
			while ( isset( $used[ $slug ] ) ) {
				$slug = $base . '-' . $n;
				$n++;
			}
			$used[ $slug ]    = true;
			$presets[ $slug ] = array(
				'label' => $label,
				'lat'   => $lat,
				'lon'   => $lon,
			);
		}
		return $presets;
	}

	/**
	 * Fingerprint of the calculation-relevant settings for one path.
	 *
	 * Any change to station or path coordinates, power, required SNR
	 * or antennas produces a different fingerprint, so cached payloads
	 * computed with old inputs are treated as stale and refetched.
	 *
	 * @param array $options Plugin options.
	 * @param array $preset  Preset with lat/lon.
	 * @return string
	 */
	public static function fingerprint_for( $options, $preset ) {
		$parts = array(
			'tx_lat'     => isset( $options['latitude'] ) ? (float) $options['latitude'] : 0.0,
			'tx_lon'     => isset( $options['longitude'] ) ? (float) $options['longitude'] : 0.0,
			'rx_lat'     => (float) $preset['lat'],
			'rx_lon'     => (float) $preset['lon'],
			'power_w'    => isset( $options['voacap_power_w'] ) ? (float) $options['voacap_power_w'] : 100.0,
			'snr'        => isset( $options['voacap_required_snr'] ) ? (float) $options['voacap_required_snr'] : 67.0,
			'tx_ant'     => isset( $options['voacap_tx_antenna'] ) ? (string) $options['voacap_tx_antenna'] : 'isotrope',
			'rx_ant'     => isset( $options['voacap_rx_antenna'] ) ? (string) $options['voacap_rx_antenna'] : 'swwhip.voa',
			'bands'      => array_keys( self::bands() ),
			'method'     => 30,
		);
		return hash( 'sha256', wp_json_encode( $parts ) );
	}

	/**
	 * Human-readable antenna name for known DXtron antenna files.
	 *
	 * @param string $file Antenna file name from settings.
	 * @return string
	 */
	protected static function antenna_label( $file ) {
		$known = array(
			'isotrope'  => 'Isotropic',
			'swwhip.voa' => 'Whip',
		);
		return isset( $known[ $file ] ) ? $known[ $file ] : (string) $file;
	}

	/**
	 * Current sunspot number for VOACAP inputs.
	 *
	 * Uses the latest observed monthly SSN from NOAA SWPC observed
	 * solar-cycle indices (SSN is not SFI/solar flux). Cached for a
	 * day; falls back to the last stored value, then to 100 labelled
	 * fallback.
	 *
	 * @return array{value:float,month:string,source:string,fetched:int}
	 */
	public static function current_ssn() {
		$cached = get_option( 'bandcond_voacap_ssn', false );
		if ( is_array( $cached ) && isset( $cached['fetched'] ) && ( time() - (int) $cached['fetched'] ) < DAY_IN_SECONDS ) {
			return $cached;
		}
		$value    = null;
		$month    = '';
		$source   = '';
		$response = wp_remote_get(
			self::SSN_URL,
			array(
				'timeout'    => 30,
				'user-agent' => 'BandConditions/' . BANDCOND_VERSION . ' (+' . home_url( '/' ) . ')',
			)
		);
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$rows = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $rows ) ) {
				foreach ( array_reverse( $rows ) as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$candidate = null;
					if ( isset( $row['observed_swpc_ssn'] ) && is_numeric( $row['observed_swpc_ssn'] ) && (float) $row['observed_swpc_ssn'] >= 0 ) {
						$candidate = (float) $row['observed_swpc_ssn'];
					} elseif ( isset( $row['ssn'] ) && is_numeric( $row['ssn'] ) && (float) $row['ssn'] >= 0 ) {
						$candidate = (float) $row['ssn'];
					}
					if ( null !== $candidate ) {
						$value  = $candidate;
						$month  = isset( $row['time-tag'] ) ? (string) $row['time-tag'] : '';
						$source = 'NOAA SWPC observed monthly SSN';
						break;
					}
				}
			}
		}
		if ( null === $value && is_array( $cached ) && isset( $cached['value'] ) ) {
			return $cached;
		}
		if ( null === $value ) {
			$value  = 100.0;
			$month  = 'fallback';
			$source = 'fallback value (NOAA SWPC unavailable)';
		}
		$stored = array(
			'value'   => (float) $value,
			'month'   => $month,
			'source'  => $source,
			'fetched' => time(),
		);
		update_option( 'bandcond_voacap_ssn', $stored, false );
		return $stored;
	}

	/**
	 * Parse VOACAP Method 30 raw output into per-hour per-band values.
	 *
	 * The output is 24 hourly fixed-width blocks. Each block starts
	 * with a FREQ row whose first token is the hour (1-24) followed
	 * by selected frequencies; the engine prints one extra leading
	 * column whose frequency varies by hour, so columns are matched
	 * to the requested band frequencies by nearest value instead of
	 * position. Rows used: MUFday, SNR and REL.
	 *
	 * @param string               $raw   Raw VOACAP output text.
	 * @param array<string,float>  $bands Band => requested frequency (MHz).
	 * @return array<int,array<string,array{rel:float,snr:float,muf:float,freq:float}>> Hours 0-23.
	 */
	public static function parse_raw( $raw, $bands ) {
		$hours = array();
		$cur   = null;
		foreach ( preg_split( '/\r?\n/', (string) $raw ) as $line ) {
			$s = trim( $line );
			if ( '' === $s ) {
				continue;
			}
			if ( substr( $s, -4 ) === 'FREQ' ) {
				$toks = preg_split( '/\s+/', $s );
				if ( ! isset( $toks[0] ) || ! is_numeric( $toks[0] ) ) {
					continue;
				}
				$fvals = array_slice( $toks, 1, -1 );
				while ( ! empty( $fvals ) && in_array( end( $fvals ), array( '0.0', '-' ), true ) ) {
					array_pop( $fvals );
				}
				$cur = array(
					'hour'  => (int) round( (float) $toks[0] ) % 24,
					'freqs' => $fvals,
					'rows'  => array(),
				);
				continue;
			}
			if ( null === $cur ) {
				continue;
			}
			foreach ( array( 'MUFday', 'SNR', 'REL' ) as $label ) {
				if ( substr( $s, -strlen( $label ) ) === $label ) {
					$vals = preg_split( '/\s+/', trim( substr( $s, 0, -strlen( $label ) ) ) );
					while ( ! empty( $vals ) && end( $vals ) === '-' ) {
						array_pop( $vals );
					}
					$cur['rows'][ $label ] = $vals;
					break;
				}
			}
			if ( isset( $cur['rows']['REL'], $cur['rows']['SNR'], $cur['rows']['MUFday'] ) ) {
				$out = array();
				foreach ( $bands as $band => $tfreq ) {
					$best  = null;
					$bestd = null;
					foreach ( $cur['freqs'] as $i => $fv ) {
						if ( ! is_numeric( $fv ) ) {
							continue;
						}
						$d = abs( (float) $fv - (float) $tfreq );
						if ( null === $bestd || $d < $bestd ) {
							$bestd = $d;
							$best  = $i;
						}
					}
					if ( null === $best ) {
						continue;
					}
					$out[ $band ] = array(
						'rel'  => isset( $cur['rows']['REL'][ $best ] ) && is_numeric( $cur['rows']['REL'][ $best ] ) ? (float) $cur['rows']['REL'][ $best ] : null,
						'snr'  => isset( $cur['rows']['SNR'][ $best ] ) && is_numeric( $cur['rows']['SNR'][ $best ] ) ? (float) $cur['rows']['SNR'][ $best ] : null,
						'muf'  => isset( $cur['rows']['MUFday'][ $best ] ) && is_numeric( $cur['rows']['MUFday'][ $best ] ) ? (float) $cur['rows']['MUFday'][ $best ] : null,
						'freq' => (float) $cur['freqs'][ $best ],
					);
				}
				if ( count( $out ) === count( $bands ) ) {
					$hours[ $cur['hour'] ] = $out;
				}
				$cur = null;
			}
		}
		ksort( $hours );
		return $hours;
	}

	/**
	 * Fetch one preset path from the DXtron public API and store it.
	 *
	 * @param string $slug Preset slug.
	 * @return bool True when a fresh payload was stored.
	 */
	public static function fetch_path( $slug ) {
		$options = bandcond_get_options();
		$presets = self::get_presets( $options );
		if ( ! isset( $presets[ $slug ] ) ) {
			return false;
		}
		$preset     = $presets[ $slug ];
		$ssn_info   = self::current_ssn();
		$power_w    = isset( $options['voacap_power_w'] ) ? (float) $options['voacap_power_w'] : 100.0;
		$req_snr    = isset( $options['voacap_required_snr'] ) ? (float) $options['voacap_required_snr'] : 67.0;
		$tx_ant     = isset( $options['voacap_tx_antenna'] ) && '' !== trim( (string) $options['voacap_tx_antenna'] ) ? trim( (string) $options['voacap_tx_antenna'] ) : 'isotrope';
		$rx_ant     = isset( $options['voacap_rx_antenna'] ) && '' !== trim( (string) $options['voacap_rx_antenna'] ) ? trim( (string) $options['voacap_rx_antenna'] ) : 'swwhip.voa';
		$tx_label   = isset( $options['station_label'] ) && '' !== trim( (string) $options['station_label'] ) ? trim( (string) $options['station_label'] ) : 'Station';
		$payload    = array(
			'tx'                      => array(
				'label' => substr( $tx_label, 0, 16 ),
				'lat'   => (float) $options['latitude'],
				'lon'   => (float) $options['longitude'],
			),
			'rx'                      => array(
				'label' => substr( $preset['label'], 0, 16 ),
				'lat'   => (float) $preset['lat'],
				'lon'   => (float) $preset['lon'],
			),
			'year'                    => (int) gmdate( 'Y' ),
			'month'                   => (int) gmdate( 'n' ),
			'sunspot_number'          => (float) $ssn_info['value'],
			'bands'                   => array_keys( self::bands() ),
			'tx_power_kw'             => $power_w / 1000,
			'method'                  => 30,
			'noise'                   => 155.0,
			'required_snr'            => $req_snr,
			'minimum_takeoff_angle'   => 0.1,
			'short_path'              => true,
			'tx_antenna_file'         => $tx_ant,
			'rx_antenna_file'         => $rx_ant,
		);
		$response = wp_remote_post(
			self::DXTRON_URL,
			array(
				'timeout'    => 90,
				'user-agent' => 'BandConditions/' . BANDCOND_VERSION . ' (+' . home_url( '/' ) . ')',
				'headers'    => array( 'Content-Type' => 'application/json' ),
				'body'       => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['raw_output'] ) ) {
			return false;
		}
		$hours = self::parse_raw( $data['raw_output'], self::bands() );
		if ( count( $hours ) !== 24 ) {
			return false;
		}
		$stored = array(
			'path'          => $slug,
			'label'         => $preset['label'],
			'generated_utc' => gmdate( 'Y-m-d H:i' ),
			'month_key'     => gmdate( 'Y-m' ),
			'month_label'   => gmdate( 'F Y' ),
			'ssn'           => (float) $ssn_info['value'],
			'ssn_month'     => $ssn_info['month'],
			'ssn_source'    => $ssn_info['source'],
			'required_snr'  => $req_snr,
			'power_w'       => $power_w,
			'tx_antenna'    => self::antenna_label( $tx_ant ),
			'rx_antenna'    => self::antenna_label( $rx_ant ),
			'fingerprint'   => self::fingerprint_for( $options, $preset ),
			'tx'            => $payload['tx'],
			'rx'            => $payload['rx'],
			'hours'         => $hours,
			'raw_output'    => $data['raw_output'],
		);
		update_option( 'bandcond_voacap_path_' . $slug, $stored, false );
		return true;
	}

	/**
	 * Whether a stored payload is still current for path and settings.
	 *
	 * @param mixed  $stored  Stored payload (or false).
	 * @param string $fp      Current settings fingerprint for the path.
	 * @return bool
	 */
	protected static function is_current( $stored, $fp ) {
		return is_array( $stored )
			&& isset( $stored['month_key'] ) && $stored['month_key'] === gmdate( 'Y-m' )
			&& isset( $stored['fingerprint'] ) && $stored['fingerprint'] === $fp;
	}

	/**
	 * Register the cached path-prediction endpoint:
	 * bandcond/v1/voacap/path?path=edinburgh
	 */
	public static function register_rest_route() {
		register_rest_route(
			'bandcond/v1',
			'/voacap/path',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( __CLASS__, 'path_response' ),
			)
		);
	}

	/**
	 * Return the stored payload for a preset, fetching on a miss.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	public static function path_response( $request ) {
		$slug    = sanitize_key( (string) $request->get_param( 'path' ) );
		$options = bandcond_get_options();
		$presets = self::get_presets( $options );
		if ( ! isset( $presets[ $slug ] ) ) {
			return new WP_Error( 'unknown_path', 'Unknown path preset.', array( 'status' => 404 ) );
		}
		$fp     = self::fingerprint_for( $options, $presets[ $slug ] );
		$stored = get_option( 'bandcond_voacap_path_' . $slug, false );
		if ( ! self::is_current( $stored, $fp ) ) {
			$lock = 'bandcond_voacap_lock_' . $slug;
			if ( ! get_transient( $lock ) ) {
				set_transient( $lock, 1, 120 );
				self::fetch_path( $slug );
				delete_transient( $lock );
				$stored = get_option( 'bandcond_voacap_path_' . $slug, false );
			}
		}
		if ( ! is_array( $stored ) ) {
			return new WP_Error(
				'voacap_unavailable',
				'Path forecasts are unavailable right now. Please try again later.',
				array( 'status' => 503 )
			);
		}
		$stored['stale'] = ! self::is_current( $stored, $fp );
		// The raw VOACAP output stays server-side; visitors get the parsed hours.
		unset( $stored['raw_output'] );
		return $stored;
	}

	/**
	 * Schedule the hourly rotating pre-warm if needed.
	 */
	public static function schedule_prewarm() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Fetch the next preset whose stored payload is out of date.
	 */
	public static function prewarm_run() {
		$options = bandcond_get_options();
		$presets = self::get_presets( $options );
		$slugs   = array_keys( $presets );
		if ( empty( $slugs ) ) {
			return;
		}
		$idx = (int) get_option( 'bandcond_voacap_prewarm_idx', 0 );
		for ( $i = 0; $i < count( $slugs ); $i++ ) {
			$slug    = $slugs[ ( $idx + $i ) % count( $slugs ) ];
			$stored  = get_option( 'bandcond_voacap_path_' . $slug, false );
			$fp      = self::fingerprint_for( $options, $presets[ $slug ] );
			if ( ! self::is_current( $stored, $fp ) ) {
				self::fetch_path( $slug );
				update_option( 'bandcond_voacap_prewarm_idx', ( $idx + $i + 1 ) % count( $slugs ), false );
				return;
			}
		}
	}

	/**
	 * Delete every stored VOACAP path payload (settings cache clear).
	 */
	public static function clear_path_cache() {
		$options = bandcond_get_options();
		$slugs   = array_keys( self::get_presets( $options ) );
		// Also clear the bundled defaults in case presets were renamed.
		$defaults = self::default_paths();
		foreach ( $defaults as $row ) {
			$slugs[] = sanitize_title( $row['label'] );
		}
		foreach ( array_unique( $slugs ) as $slug ) {
			delete_option( 'bandcond_voacap_path_' . $slug );
			delete_transient( 'bandcond_voacap_lock_' . $slug );
		}
	}

	/**
	 * Render the VOACAP path-forecast block for [band_conditions show="paths"].
	 *
	 * Attributes: title, paths="slug,slug", default_path="slug".
	 *
	 * @param array $atts Shortcode attributes (already shortcode_atts-filtered by caller context).
	 * @return string HTML.
	 */
	public static function render_paths( $atts ) {
		$options = bandcond_get_options();
		$presets = self::get_presets( $options );

		// Optional per-instance filter: paths="edinburgh,london".
		if ( ! empty( $atts['paths'] ) ) {
			$wanted = array();
			foreach ( explode( ',', (string) $atts['paths'] ) as $piece ) {
				$piece = sanitize_key( trim( $piece ) );
				if ( '' !== $piece ) {
					$wanted[] = $piece;
				}
			}
			if ( $wanted ) {
				$filtered = array();
				foreach ( $wanted as $slug ) {
					if ( isset( $presets[ $slug ] ) ) {
						$filtered[ $slug ] = $presets[ $slug ];
					}
				}
				if ( $filtered ) {
					$presets = $filtered;
				}
			}
		}

		$title = isset( $atts['title'] ) ? (string) $atts['title'] : '';

		wp_enqueue_style(
			'band-conditions',
			BANDCOND_PLUGIN_URL . 'assets/css/band-conditions.css',
			array(),
			BANDCOND_VERSION
		);
		wp_enqueue_script(
			'bandcond-voacap',
			BANDCOND_PLUGIN_URL . 'assets/js/bandcond-voacap.js',
			array(),
			BANDCOND_VERSION,
			true
		);

		$preset_list = array();
		foreach ( $presets as $slug => $preset ) {
			$preset_list[] = array(
				'slug'  => $slug,
				'label' => $preset['label'],
			);
		}
		$default_path = isset( $atts['default_path'] ) ? sanitize_key( (string) $atts['default_path'] ) : '';
		if ( ! isset( $presets[ $default_path ] ) ) {
			$slugs        = array_keys( $presets );
			$default_path = $slugs ? $slugs[0] : '';
		}
		wp_localize_script(
			'bandcond-voacap',
			'bandcondVoacap',
			array(
				'restUrl'      => rest_url( 'bandcond/v1/voacap/path' ),
				'stationLabel' => isset( $options['station_label'] ) ? (string) $options['station_label'] : '',
				'presets'      => $preset_list,
				'bands'        => array_keys( self::bands() ),
				'defaultPath'  => $default_path,
			)
		);

		$station = isset( $options['station_label'] ) && '' !== trim( (string) $options['station_label'] )
			? trim( (string) $options['station_label'] )
			: 'your station';
		$power_w = isset( $options['voacap_power_w'] ) ? (float) $options['voacap_power_w'] : 100.0;
		$req_snr = isset( $options['voacap_required_snr'] ) ? (float) $options['voacap_required_snr'] : 67.0;

		$html  = '<div class="voacap-wrap">';
		if ( '' !== trim( $title ) ) {
			$html .= '<h2>' . esc_html( $title ) . '</h2>';
		}
		$html .= '<p>' . esc_html(
			sprintf(
				/* translators: 1: station label, 2: power in watts, 3: required SNR in dB. */
				__( 'Monthly-median VOACAP forecasts from %1$s to each path below, at %2$s W with a required SNR of %3$s dB (SSB). This is a planning view for a typical day this month — not conditions right now. Hover or tap a cell for SNR and MUFday.', 'band-conditions' ),
				$station,
				rtrim( rtrim( number_format( $power_w, 1, '.', '' ), '0' ), '.' ),
				rtrim( rtrim( number_format( $req_snr, 1, '.', '' ), '0' ), '.' )
			)
		) . '</p>';

		if ( empty( $presets ) ) {
			$html .= '<p class="voacap-verdict">' . esc_html__( 'No VOACAP paths are enabled. Add some in Settings > Band Conditions.', 'band-conditions' ) . '</p>';
			$html .= '</div>';
			return $html;
		}

		$html .= '<div id="voacap-path-btns" class="voacap-path-btns"></div>';
		$html .= '<p id="voacap-verdict" class="voacap-verdict" aria-live="polite">' . esc_html__( 'Loading path forecasts…', 'band-conditions' ) . '</p>';
		$html .= '<div class="voacap-tablewrap"><table id="voacap-heatmap" class="voacap-heat"><tbody><tr><td>' . esc_html__( 'Loading heatmap…', 'band-conditions' ) . '</td></tr></tbody></table></div>';
		$html .= '<p class="voacap-legend">' . esc_html__( 'Numbers are REL % — how often the circuit is predicted to work at the required SNR in a typical month. A dot is under 0.5%. The outlined column is the current UTC hour.', 'band-conditions' ) . '</p>';
		$html .= '<p id="voacap-meta" class="voacap-meta">' . esc_html__( 'VOACAP monthly median, generated server-side and cached.', 'band-conditions' ) . '</p>';
		$html .= '</div>';
		return $html;
	}
}
