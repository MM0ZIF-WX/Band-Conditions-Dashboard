<?php
/**
 * Shortcode [band_conditions] and its rendering.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BandCond_Shortcode {

	/**
	 * Hook the shortcode and enqueue the stylesheet.
	 */
	public static function init() {
		add_shortcode( 'band_conditions', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Enqueue the stylesheet only when the shortcode is present.
	 */
	public static function enqueue() {
		global $post;
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return;
		}
		if ( false === strpos( $post->post_content, '[band_conditions' ) ) {
			return;
		}
		wp_enqueue_style(
			'band-conditions',
			BANDCOND_PLUGIN_URL . 'assets/css/band-conditions.css',
			array(),
			BANDCOND_VERSION
		);
	}

	/**
	 * Render the shortcode.
	 *
	 * Attributes: show="all|indices|bands|vhf|paths", title="...",
	 * paths="slug,slug", default_path="slug" (paths block only).
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string HTML.
	 */
	public static function render( $atts ) {
		$title_explicit = is_array( $atts ) && isset( $atts['title'] );
		$atts = shortcode_atts(
			array(
				'show'         => 'all',
				'title'        => '',
				'paths'        => '',
				'default_path' => '',
			),
			$atts,
			'band_conditions'
		);

		$show = strtolower( trim( (string) $atts['show'] ) );

		if ( 'paths' === $show ) {
			return BandCond_Voacap::render_paths(
				array(
					'title'        => $title_explicit ? (string) $atts['title'] : __( 'HF path forecasts (VOACAP)', 'band-conditions' ),
					'paths'        => (string) $atts['paths'],
					'default_path' => (string) $atts['default_path'],
				)
			);
		}

		$atts['title'] = $title_explicit ? (string) $atts['title'] : __( 'Band Conditions', 'band-conditions' );

		$options = bandcond_get_options();
		$data    = BandCond_Fetcher::get_data();

		wp_enqueue_style(
			'band-conditions',
			BANDCOND_PLUGIN_URL . 'assets/css/band-conditions.css',
			array(),
			BANDCOND_VERSION
		);

		$html = '<div class="bc-wrap">';

		if ( '' !== trim( (string) $atts['title'] ) ) {
			$html .= '<h2 class="bc-title">' . esc_html( $atts['title'] ) . '</h2>';
		}

		if ( 'none' === $data['source'] ) {
			$html .= '<p class="bc-error">' . esc_html( $data['error'] ) . '</p>';
			$html .= '</div>';
			return $html;
		}

		if ( ! empty( $data['error'] ) ) {
			$html .= '<p class="bc-notice">' . esc_html( $data['error'] ) . '</p>';
		}

		$show_indices = ( 'all' === $show || 'indices' === $show ) && ! empty( $options['show_indices'] );
		$show_bands   = ( 'all' === $show || 'bands' === $show ) && ! empty( $options['show_bands'] );
		$show_vhf     = ( 'all' === $show || 'vhf' === $show ) && ! empty( $options['show_vhf'] );

		if ( $show_indices && ! empty( $data['solar'] ) ) {
			$html .= self::render_indices( $data['solar'] );
		}

		if ( $show_bands && ! empty( $data['bands'] ) ) {
			$is_day = self::is_daytime( (float) $options['latitude'], (float) $options['longitude'] );
			$html  .= self::render_bands( $data['bands'], $is_day, ! empty( $data['derived'] ) );
		}

		if ( $show_vhf && ! empty( $data['vhf'] ) ) {
			$html .= self::render_vhf( $data['vhf'] );
		}

		$html .= self::render_footer( $data );

		$html .= '</div>';
		return $html;
	}

	/**
	 * Render the solar index tiles.
	 *
	 * @param array $solar Solar values.
	 * @return string HTML.
	 */
	protected static function render_indices( $solar ) {
		$labels = array(
			'sfi'           => array( __( 'Solar Flux', 'band-conditions' ), '' ),
			'sunspots'      => array( __( 'Sunspots', 'band-conditions' ), '' ),
			'k_index'       => array( __( 'K-Index', 'band-conditions' ), '' ),
			'a_index'       => array( __( 'A-Index', 'band-conditions' ), '' ),
			'solar_wind'    => array( __( 'Solar Wind', 'band-conditions' ), __( 'km/s', 'band-conditions' ) ),
			'xray'          => array( __( 'X-Ray Flux', 'band-conditions' ), '' ),
			'geomagnetic'   => array( __( 'Geomagnetic Field', 'band-conditions' ), '' ),
			'signal_noise'  => array( __( 'Signal Noise', 'band-conditions' ), '' ),
			'helium_line'   => array( __( 'Helium Line', 'band-conditions' ), '' ),
			'fof2'          => array( __( 'foF2', 'band-conditions' ), __( 'MHz', 'band-conditions' ) ),
		);

		$html = '<div class="bc-tiles">';
		foreach ( $labels as $key => $label ) {
			if ( ! isset( $solar[ $key ] ) || '' === trim( (string) $solar[ $key ] ) ) {
				continue;
			}
			$html .= '<div class="bc-tile">';
			$html .= '<span class="bc-tile-label">' . esc_html( $label[0] ) . '</span>';
			$html .= '<span class="bc-tile-value">' . esc_html( $solar[ $key ] );
			if ( '' !== $label[1] ) {
				$html .= ' <span class="bc-tile-unit">' . esc_html( $label[1] ) . '</span>';
			}
			$html .= '</span>';
			$html .= '</div>';
		}
		$html .= '</div>';
		return $html;
	}

	/**
	 * Render the HF band table.
	 *
	 * @param array    $bands   Band group => array( 'day' => rating, 'night' => rating ).
	 * @param bool|null $is_day True if currently daytime at the station, false if night, null if unknown.
	 * @param bool     $derived Whether the ratings are estimates derived from NOAA indices.
	 * @return string HTML.
	 */
	protected static function render_bands( $bands, $is_day, $derived ) {
		$html  = '<table class="bc-bands">';
		$html .= '<thead><tr><th>' . esc_html__( 'Band', 'band-conditions' ) . '</th>';
		$html .= '<th class="' . ( true === $is_day ? 'bc-now' : '' ) . '">' . esc_html__( 'Day', 'band-conditions' ) . '</th>';
		$html .= '<th class="' . ( false === $is_day ? 'bc-now' : '' ) . '">' . esc_html__( 'Night', 'band-conditions' ) . '</th></tr></thead>';
		$html .= '<tbody>';
		foreach ( BandCond_Fetcher::BAND_GROUPS as $group ) {
			if ( empty( $bands[ $group ] ) ) {
				continue;
			}
			$html .= '<tr><td class="bc-band-name">' . esc_html( $group ) . ' m</td>';
			foreach ( array( 'day', 'night' ) as $tod ) {
				$rating = isset( $bands[ $group ][ $tod ] ) ? $bands[ $group ][ $tod ] : 'Fair';
				$class  = 'bc-pill bc-pill-' . strtolower( $rating );
				$html  .= '<td><span class="' . esc_attr( $class ) . '">' . esc_html( $rating ) . '</span></td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table>';

		if ( $derived ) {
			$html .= '<p class="bc-derived">' . esc_html__( 'Band ratings estimated from solar flux and K-index (NOAA data).', 'band-conditions' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Render the VHF block (aurora / sporadic-E).
	 *
	 * @param array $vhf VHF values.
	 * @return string HTML.
	 */
	protected static function render_vhf( $vhf ) {
		$html = '<div class="bc-vhf"><h3 class="bc-vhf-title">' . esc_html__( 'VHF', 'band-conditions' ) . '</h3><ul>';
		foreach ( $vhf as $key => $value ) {
			$html .= '<li><strong>' . esc_html( self::humanise_key( $key ) ) . ':</strong> ' . esc_html( $value ) . '</li>';
		}
		$html .= '</ul></div>';
		return $html;
	}

	/**
	 * Turn a normalised data key back into a readable label.
	 *
	 * @param string $key Normalised key.
	 * @return string
	 */
	protected static function humanise_key( $key ) {
		$key = str_replace( array( '_', '-' ), ' ', (string) $key );
		return ucwords( $key );
	}

	/**
	 * Render the footer: source credit, update time, guidance note.
	 *
	 * @param array $data Data array.
	 * @return string HTML.
	 */
	protected static function render_footer( $data ) {
		$updated = ! empty( $data['fetched_at'] )
			? gmdate( 'H:i', (int) $data['fetched_at'] ) . ' UTC'
			: __( 'unknown', 'band-conditions' );

		$html  = '<p class="bc-foot">';
		$html .= esc_html__( 'Updated', 'band-conditions' ) . ' ' . esc_html( $updated );
		if ( ! empty( $data['stale'] ) ) {
			$html .= ' (' . esc_html__( 'cached', 'band-conditions' ) . ')';
		}
		$html .= ' &middot; ' . esc_html__( 'Data:', 'band-conditions' ) . ' ';
		if ( 'hamqsl' === $data['source'] ) {
			$html .= '<a href="https://www.hamqsl.com/">N0NBH / hamqsl.com</a>';
		} elseif ( 'noaa' === $data['source'] ) {
			$html .= '<a href="https://www.swpc.noaa.gov/">NOAA Space Weather Prediction Center</a>';
		}
		$html .= '</p>';
		$html .= '<p class="bc-note">' . esc_html__( 'Conditions are guidance — the only sure way to know if a band is open is to get on the air.', 'band-conditions' ) . '</p>';
		return $html;
	}

	/**
	 * Work out whether it is currently daytime at the given position.
	 *
	 * Uses PHP's built-in sunrise/sunset calculation for the configured
	 * latitude/longitude and the site's GMT offset.
	 *
	 * @param float $lat Latitude in decimal degrees.
	 * @param float $lon Longitude in decimal degrees.
	 * @return bool|null True = day, false = night, null = cannot tell.
	 */
	public static function is_daytime( $lat, $lon ) {
		if ( ! is_numeric( $lat ) || ! is_numeric( $lon ) ) {
			return null;
		}
		$lat = (float) $lat;
		$lon = (float) $lon;
		if ( $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 ) {
			return null;
		}

		$now        = time();
		$gmt_offset = (float) get_option( 'gmt_offset', 0 );
		$sunrise    = date_sunrise( $now, SUNFUNCS_RET_TIMESTAMP, $lat, $lon, 90.833, $gmt_offset );
		$sunset     = date_sunset( $now, SUNFUNCS_RET_TIMESTAMP, $lat, $lon, 90.833, $gmt_offset );

		if ( false === $sunrise || false === $sunset ) {
			return null;
		}

		return ( $now >= $sunrise && $now < $sunset );
	}
}
