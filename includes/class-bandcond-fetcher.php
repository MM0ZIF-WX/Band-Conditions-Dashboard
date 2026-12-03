<?php
/**
 * Fetches band-condition data from N0NBH (hamqsl.com) with NOAA SWPC
 * as fallback, and caches the result in a transient.
 *
 * HamQSL is tried first because it publishes ready-made per-band
 * day/night ratings (Good/Fair/Poor). If its feed cannot be fetched or
 * parsed, the plugin falls back to NOAA's key-free JSON products
 * (10.7 cm solar flux + planetary K-index) and derives band guidance
 * from them using documented rules of thumb. Derived ratings are
 * labelled as estimates in the output.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BandCond_Fetcher {

	/**
	 * NOAA SWPC endpoints (key-free public JSON products).
	 */
	const NOAA_SFI_URL = 'https://services.swpc.noaa.gov/products/summary/10cm-flux.json';
	const NOAA_KP_URL  = 'https://services.swpc.noaa.gov/products/noaa-planetary-k-index.json';

	/**
	 * Band groups, in display order.
	 */
	const BAND_GROUPS = array( '80-40', '30-20', '17-15', '12-10' );

	/**
	 * Get the current data, using the transient cache unless forced.
	 *
	 * @param bool $force_refresh Bypass the cache and fetch now.
	 * @return array Data array. Always contains 'source' (hamqsl|noaa|none),
	 *               'fetched_at' (Unix time), 'stale' (bool) and 'error' (string).
	 */
	public static function get_data( $force_refresh = false ) {
		$options = bandcond_get_options();
		$cache   = (int) $options['cache_minutes'];
		$cache   = $cache >= 5 && $cache <= 240 ? $cache : 30;

		if ( ! $force_refresh ) {
			$cached = get_transient( BANDCOND_TRANSIENT );
			if ( is_array( $cached ) && ! empty( $cached ) ) {
				$cached['stale'] = false;
				return $cached;
			}
		}

		$data = self::fetch_hamqsl( $options['feed_url'] );

		if ( false === $data ) {
			$data = self::fetch_noaa();
		}

		if ( false === $data ) {
			// Nothing fresh available: serve the stale cache if there is one.
			$stale = get_transient( BANDCOND_TRANSIENT );
			if ( is_array( $stale ) && ! empty( $stale ) ) {
				$stale['stale'] = true;
				$stale['error'] = __( 'Live data could not be fetched; showing the last cached report.', 'band-conditions' );
				return $stale;
			}
			return array(
				'source'     => 'none',
				'fetched_at' => time(),
				'stale'      => false,
				'error'      => __( 'Live data could not be fetched from either source. Please try again later.', 'band-conditions' ),
				'solar'      => array(),
				'bands'      => array(),
				'vhf'        => array(),
			);
		}

		$data['fetched_at'] = time();
		$data['stale']      = false;
		$data['error']      = '';
		set_transient( BANDCOND_TRANSIENT, $data, $cache * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Fetch and parse the N0NBH (hamqsl.com) solar XML feed.
	 *
	 * @param string $url Feed URL from settings.
	 * @return array|false Parsed data array, or false on any failure.
	 */
	public static function fetch_hamqsl( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url ) {
			return false;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => 'BandConditions/' . BANDCOND_VERSION . ' (+' . home_url( '/' ) . ')',
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( '' === trim( (string) $body ) ) {
			return false;
		}

		return self::parse_hamqsl_xml( $body );
	}

	/**
	 * Parse N0NBH solar XML into the plugin's data shape.
	 *
	 * The parser is deliberately defensive about element names: it
	 * normalises every element/attribute name (lowercase, alphanumerics
	 * only) and matches on content, so it copes with the feed's band
	 * ratings whether they arrive as <band name="80m-40m" time="Day">
	 * elements or as flat elements such as <hf80-40day>.
	 *
	 * @param string $xml Raw XML string.
	 * @return array|false Parsed data array, or false if unusable.
	 */
	public static function parse_hamqsl_xml( $xml ) {
		$prev = libxml_use_internal_errors( true );
		$doc  = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NOCDATA );
		libxml_use_internal_errors( $prev );

		if ( false === $doc ) {
			return false;
		}

		$flat = array();
		self::flatten_xml( $doc, $flat );

		if ( empty( $flat ) ) {
			return false;
		}

		$solar = array();
		foreach ( array(
			'solarflux'    => 'sfi',
			'sfi'          => 'sfi',
			'aindex'       => 'a_index',
			'kindex'       => 'k_index',
			'sunspots'     => 'sunspots',
			'xray'         => 'xray',
			'solarwind'    => 'solar_wind',
			'geomagfield'  => 'geomagnetic',
			'signalnoise'  => 'signal_noise',
			'heliumline'   => 'helium_line',
			'protonflux'   => 'proton_flux',
			'electronflux' => 'electron_flux',
			'magneticfield' => 'magnetic_field',
			'fof2'         => 'fof2',
			'updated'      => 'updated',
		) as $xml_key => $our_key ) {
			if ( isset( $flat[ $xml_key ] ) && '' !== trim( (string) $flat[ $xml_key ] ) ) {
				$solar[ $our_key ] = trim( (string) $flat[ $xml_key ] );
			}
		}

		// Band ratings: look for day/night values per band group.
		$bands = array();
		foreach ( self::BAND_GROUPS as $group ) {
			list( $low, $high ) = explode( '-', $group );
			foreach ( array( 'day', 'night' ) as $tod ) {
				$value = self::find_band_value( $flat, $low, $high, $tod );
				if ( null !== $value ) {
					$bands[ $group ][ $tod ] = self::normalise_rating( $value );
				}
			}
		}

		// VHF: aurora and sporadic-E items, if present.
		$vhf = array();
		foreach ( $flat as $key => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}
			if ( false !== strpos( $key, 'aurora' ) ) {
				$vhf['aurora'] = trim( (string) $value );
			} elseif ( 0 === strpos( $key, 'es' ) || false !== strpos( $key, 'sporadice' ) ) {
				$vhf[ $key ] = trim( (string) $value );
			}
		}

		// A usable HamQSL report needs at least the solar flux and one band rating.
		if ( empty( $solar['sfi'] ) || empty( $bands ) ) {
			return false;
		}

		return array(
			'source'    => 'hamqsl',
			'derived'   => false,
			'solar'     => $solar,
			'bands'     => $bands,
			'vhf'       => $vhf,
		);
	}

	/**
	 * Flatten a SimpleXML tree into normalised-name => value pairs.
	 *
	 * Handles both plain elements and <band name="..." time="..."> style
	 * elements: for the latter the key becomes e.g. "80m40mday".
	 *
	 * @param SimpleXMLElement $node Current node.
	 * @param array            $flat Accumulator (by reference).
	 */
	protected static function flatten_xml( $node, &$flat ) {
		foreach ( $node->children() as $child ) {
			$name  = self::normalise_key( $child->getName() );
			$attrs = $child->attributes();
			if ( $attrs && isset( $attrs['name'] ) ) {
				$key = self::normalise_key( (string) $attrs['name'] );
				if ( isset( $attrs['time'] ) ) {
					$key .= self::normalise_key( (string) $attrs['time'] );
				}
				$flat[ $key ] = (string) $child;
			} elseif ( count( $child->children() ) > 0 ) {
				self::flatten_xml( $child, $flat );
			} else {
				$flat[ $name ] = (string) $child;
			}
		}
	}

	/**
	 * Normalise an XML name: lowercase, alphanumerics only.
	 *
	 * @param string $key Raw name.
	 * @return string
	 */
	protected static function normalise_key( $key ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $key ) );
	}

	/**
	 * Find a band rating in the flattened map.
	 *
	 * Matches keys containing both band numbers and the time of day,
	 * e.g. "8040mday", "hf8040day", "80m40mnight".
	 *
	 * @param array  $flat Flattened name => value map.
	 * @param string $low  Low end of the band group (e.g. "80").
	 * @param string $high High end of the band group (e.g. "40").
	 * @param string $tod  "day" or "night".
	 * @return string|null Rating text, or null if not found.
	 */
	protected static function find_band_value( $flat, $low, $high, $tod ) {
		foreach ( $flat as $key => $value ) {
			if ( false === strpos( $key, $low ) || false === strpos( $key, $high ) ) {
				continue;
			}
			if ( false === strpos( $key, $tod ) ) {
				continue;
			}
			if ( '' !== trim( (string) $value ) ) {
				return trim( (string) $value );
			}
		}
		return null;
	}

	/**
	 * Normalise a rating word to Good, Fair or Poor.
	 *
	 * @param string $value Raw rating text.
	 * @return string
	 */
	protected static function normalise_rating( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( false !== strpos( $value, 'good' ) ) {
			return 'Good';
		}
		if ( false !== strpos( $value, 'poor' ) ) {
			return 'Poor';
		}
		return 'Fair';
	}

	/**
	 * Fetch SFI + Kp from NOAA SWPC and derive band guidance.
	 *
	 * @return array|false Data array, or false if neither value could be read.
	 */
	public static function fetch_noaa() {
		$sfi = self::fetch_noaa_number( self::NOAA_SFI_URL, array( 'flux', 'observed_flux', 'sfi', 'value' ) );
		$kp  = self::fetch_noaa_number( self::NOAA_KP_URL, array( 'kp_index', 'kp', 'value' ) );

		if ( null === $sfi && null === $kp ) {
			return false;
		}

		$solar = array();
		if ( null !== $sfi ) {
			$solar['sfi'] = (string) $sfi;
		}
		if ( null !== $kp ) {
			$solar['k_index'] = (string) $kp;
		}

		return array(
			'source'  => 'noaa',
			'derived' => true,
			'solar'   => $solar,
			'bands'   => self::derive_bands( $sfi, $kp ),
			'vhf'     => array(),
		);
	}

	/**
	 * Fetch one number from a NOAA SWPC JSON product.
	 *
	 * Tolerant of the product returning either a single object or an
	 * array of objects (in which case the last entry wins).
	 *
	 * @param string $url  Product URL.
	 * @param array  $keys Candidate field names, in priority order.
	 * @return float|null Number found, or null.
	 */
	protected static function fetch_noaa_number( $url, $keys ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => 'BandConditions/' . BANDCOND_VERSION . ' (+' . home_url( '/' ) . ')',
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		// Array of readings: use the latest entry.
		if ( isset( $decoded[0] ) && is_array( $decoded[0] ) ) {
			$decoded = end( $decoded );
		}

		$lowered = array_change_key_case( $decoded, CASE_LOWER );
		foreach ( $keys as $key ) {
			if ( isset( $lowered[ strtolower( $key ) ] ) && is_numeric( $lowered[ strtolower( $key ) ] ) ) {
				return (float) $lowered[ strtolower( $key ) ];
			}
		}
		return null;
	}

	/**
	 * Derive band guidance from solar flux and K-index.
	 *
	 * Rules of thumb, documented in the readme and labelled as estimates
	 * in the output — this is guidance, not a measurement:
	 * - SFI above ~120 with Kp 0–2: high bands likely open in daylight.
	 * - SFI 90–120, Kp ~3: average; 20 m and below reliable, 15–10 m hit and miss.
	 * - Kp 5+: geomagnetic storm; HF degraded across the board.
	 * - High bands (17–10 m) close at night; low bands (80–40 m) open at night.
	 *
	 * Missing inputs fall back to neutral assumptions (SFI 100, Kp 2).
	 *
	 * @param float|null $sfi 10.7 cm solar flux, or null.
	 * @param float|null $kp  Planetary K-index, or null.
	 * @return array Band group => array( 'day' => rating, 'night' => rating ).
	 */
	public static function derive_bands( $sfi, $kp ) {
		$sfi = null === $sfi ? 100 : (float) $sfi;
		$kp  = null === $kp ? 2 : (float) $kp;

		if ( $kp >= 5 ) {
			$storm = true;
			$rough = false;
		} elseif ( $kp >= 3 ) {
			$storm = false;
			$rough = true;
		} else {
			$storm = false;
			$rough = false;
		}

		$bands = array(
			'80-40' => array(
				'day'   => 'Fair',
				'night' => 'Good',
			),
			'30-20' => array(
				'day'   => $sfi >= 120 ? 'Good' : ( $sfi >= 90 ? 'Fair' : 'Poor' ),
				'night' => $sfi >= 120 ? 'Good' : 'Fair',
			),
			'17-15' => array(
				'day'   => $sfi >= 150 ? 'Good' : ( $sfi >= 120 ? 'Fair' : 'Poor' ),
				'night' => $sfi >= 170 ? 'Fair' : 'Poor',
			),
			'12-10' => array(
				'day'   => $sfi >= 170 ? 'Good' : ( $sfi >= 150 ? 'Fair' : 'Poor' ),
				'night' => 'Poor',
			),
		);

		// Unsettled geomagnetic conditions knock the high bands down a step.
		if ( $rough ) {
			foreach ( array( '17-15', '12-10' ) as $group ) {
				$bands[ $group ]['day'] = self::downgrade( $bands[ $group ]['day'] );
			}
			$bands['80-40']['night'] = self::downgrade( $bands['80-40']['night'] );
		}

		// A storm knocks everything down a step; a severe storm (Kp 7+)
		// leaves nothing usable.
		if ( $storm ) {
			if ( $kp >= 7 ) {
				foreach ( $bands as $group => $times ) {
					foreach ( $times as $tod => $rating ) {
						$bands[ $group ][ $tod ] = 'Poor';
					}
				}
			} else {
				foreach ( $bands as $group => $times ) {
					foreach ( $times as $tod => $rating ) {
						$bands[ $group ][ $tod ] = self::downgrade( $rating );
					}
				}
			}
		}

		return $bands;
	}

	/**
	 * Step a rating down one level: Good -> Fair -> Poor.
	 *
	 * @param string $rating Current rating.
	 * @return string
	 */
	protected static function downgrade( $rating ) {
		if ( 'Good' === $rating ) {
			return 'Fair';
		}
		return 'Poor';
	}
}
