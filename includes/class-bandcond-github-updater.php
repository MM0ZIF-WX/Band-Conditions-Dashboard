<?php
/**
 * GitHub Releases update checks for Band Conditions Dashboard.
 *
 * @package BandConditionsDashboard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'BandCond_GitHub_Updater' ) ) {
	/**
	 * Dependency-free WordPress updater backed by a GitHub repository.
	 */
	class BandCond_GitHub_Updater {

		/**
		 * Cache successful remote checks for six hours.
		 *
		 * @var int
		 */
		private $cache_duration = 21600;

		/**
		 * Cache failed checks for fifteen minutes.
		 *
		 * @var int
		 */
		private $failure_cache_duration = 900;

		/**
		 * Absolute path to the main plugin file.
		 *
		 * @var string
		 */
		private $plugin_file;

		/**
		 * Plugin basename, e.g. band-conditions/antenna-calculator-suite.php.
		 *
		 * @var string
		 */
		private $plugin_basename;

		/**
		 * Main plugin file name.
		 *
		 * @var string
		 */
		private $main_file_name;

		/**
		 * Plugin slug / directory name.
		 *
		 * @var string
		 */
		private $slug;

		/**
		 * Installed plugin version.
		 *
		 * @var string
		 */
		private $version;

		/**
		 * GitHub owner/repository.
		 *
		 * @var string
		 */
		private $repository;

		/**
		 * Public GitHub repository URL.
		 *
		 * @var string
		 */
		private $repository_url;

		/**
		 * Update cache key.
		 *
		 * @var string
		 */
		private $cache_key;

		/**
		 * Create and register an updater.
		 *
		 * @param string $plugin_file   Main plugin file.
		 * @param string $version       Installed version.
		 * @param string $repository    GitHub owner/repo or repository URL.
		 * @param int    $cache_duration Successful-check cache duration in seconds.
		 * @return BandCond_GitHub_Updater
		 */
		public static function init( $plugin_file, $version, $repository, $cache_duration = 21600 ) {
			$updater = new self( $plugin_file, $version, $repository, $cache_duration );
			$updater->register();
			return $updater;
		}

		/**
		 * Constructor.
		 *
		 * @param string $plugin_file    Main plugin file.
		 * @param string $version        Installed version.
		 * @param string $repository     GitHub owner/repo or repository URL.
		 * @param int    $cache_duration Successful-check cache duration in seconds.
		 */
		public function __construct( $plugin_file, $version, $repository, $cache_duration = 21600 ) {
			$this->plugin_file    = $plugin_file;
			$this->plugin_basename = plugin_basename( $plugin_file );
			$this->main_file_name  = basename( $plugin_file );
			$this->version         = (string) $version;
			$this->cache_duration  = max( 60, (int) $cache_duration );

			$slug = dirname( $this->plugin_basename );
			if ( '.' === $slug || '' === $slug || '/' === $slug ) {
				$slug = basename( $this->main_file_name, '.php' );
			}
			$this->slug = $slug;

			$repository = trim( (string) $repository );
			if ( preg_match( '#^https?://github\.com/#i', $repository ) ) {
				$repository = preg_replace( '#^https?://github\.com/#i', '', $repository );
			}
			$repository = trim( (string) $repository, '/' );
			$repository = preg_replace( '/\.git$/i', '', $repository );
			$repository = trim( (string) $repository, '/' );

			$this->repository     = $repository;
			$this->repository_url = 'https://github.com/' . $repository;
			$this->cache_key      = 'bandcond_github_update_' . md5( $repository . '|' . $this->plugin_basename );
		}

		/**
		 * Register WordPress update filters.
		 */
		public function register() {
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
			add_filter( 'plugins_api', array( $this, 'plugin_information' ), 20, 3 );
			add_filter( 'upgrader_source_selection', array( $this, 'normalize_source' ), 10, 4 );
			add_filter( 'http_request_args', array( $this, 'authorize_github_download' ), 10, 2 );
		}

		/**
		 * Add this plugin to WordPress's update lists when GitHub has a newer version.
		 *
		 * @param object $transient Update plugins transient.
		 * @return object
		 */
		public function inject_update( $transient ) {
			if ( ! is_object( $transient ) ) {
				$transient = new stdClass();
			}

			$remote = $this->get_remote_data();
			if ( empty( $remote['version'] ) ) {
				return $transient;
			}

			$remote_version = (string) $remote['version'];
			$package        = isset( $remote['package'] ) ? (string) $remote['package'] : '';
			$remote_url     = isset( $remote['url'] ) && '' !== $remote['url'] ? (string) $remote['url'] : $this->repository_url;

			$update = array(
				'id'           => $this->repository_url,
				'slug'         => $this->slug,
				'plugin'       => $this->plugin_basename,
				'new_version'  => $remote_version,
				'url'          => $remote_url,
				'package'      => $package,
				'requires'     => '6.0',
				'requires_php' => '7.4',
				'tested'       => '6.9',
			);

			if ( version_compare( $remote_version, $this->version, '>' ) ) {
				if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
					$transient->response = array();
				}
				$transient->response[ $this->plugin_basename ] = (object) $update;
				if ( isset( $transient->no_update[ $this->plugin_basename ] ) ) {
					unset( $transient->no_update[ $this->plugin_basename ] );
				}
			} else {
				if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
					$transient->no_update = array();
				}
				$transient->no_update[ $this->plugin_basename ] = (object) $update;
			}

			return $transient;
		}

		/**
		 * Supply details for the WordPress plugin information screen.
		 *
		 * @param false|object|array $result Existing result.
		 * @param string             $action plugins_api action.
		 * @param object             $args   Request arguments.
		 * @return false|object|array
		 */
		public function plugin_information( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || empty( $args->slug ) || $this->slug !== $args->slug ) {
				return $result;
			}

			$remote = $this->get_remote_data();
			if ( empty( $remote['version'] ) ) {
				return $result;
			}

			$version     = (string) $remote['version'];
			$package     = isset( $remote['package'] ) ? (string) $remote['package'] : '';
			$remote_url  = isset( $remote['url'] ) && '' !== $remote['url'] ? (string) $remote['url'] : $this->repository_url;
			$release_note = isset( $remote['release_notes'] ) ? (string) $remote['release_notes'] : '';

			return (object) array(
				'name'          => 'Band Conditions Dashboard',
				'slug'          => $this->slug,
				'version'       => $version,
				'author'        => 'Marcus Hazel-McGown (MM0ZIF) - https://mm0zif.radio/',
				'homepage'      => $this->repository_url,
				'requires'      => '6.0',
				'requires_php'  => '7.4',
				'tested'        => '6.9',
				'download_link' => $package,
				'trunk'         => $package,
				'last_updated'  => isset( $remote['published_at'] ) ? (string) $remote['published_at'] : '',
				'sections'      => array(
					'description' => 'Live HF band conditions, solar indices, day/night ratings, VHF openings and VOACAP path forecasts in one shortcode.',
					'changelog'   => '' !== $release_note ? $release_note : 'See ' . $remote_url . ' for release notes.',
				),
			);
		}

		/**
		 * Locate the plugin directory inside an extracted update package.
		 *
		 * Supports packages whose plugin files are at the root, in
		 * band-conditions/, or nested inside a release/source folder.
		 * Other plugins are returned unchanged.
		 *
		 * @param string $source        Source directory WordPress would install.
		 * @param string $remote_source Temporary directory containing extracted files.
		 * @param object $upgrader      WordPress upgrader instance.
		 * @param array  $hook_extra    Update context.
		 * @return string
		 */
		public function normalize_source( $source, $remote_source, $upgrader, $hook_extra = array() ) {
			if ( ! is_string( $source ) || ! is_string( $remote_source ) ) {
				return $source;
			}
			if ( ! is_array( $hook_extra ) ) {
				$hook_extra = array();
			}

			$is_our_plugin = false;
			if ( isset( $hook_extra['plugin'] ) && $this->plugin_basename === $hook_extra['plugin'] ) {
				$is_our_plugin = true;
			}
			if ( isset( $hook_extra['slug'] ) && $this->slug === $hook_extra['slug'] ) {
				$is_our_plugin = true;
			}
			if ( isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) && in_array( $this->plugin_basename, $hook_extra['plugins'], true ) ) {
				$is_our_plugin = true;
			}
			if ( ! $is_our_plugin ) {
				return $source;
			}

			if ( $this->directory_has_plugin_file( $source ) ) {
				return $source;
			}

			$found = $this->find_plugin_directory( $remote_source );
			return null === $found ? $source : $found;
		}

		/**
		 * Add GitHub authentication to package downloads for this repository.
		 *
		 * @param array  $args Request arguments.
		 * @param string $url  Request URL.
		 * @return array
		 */
		public function authorize_github_download( $args, $url ) {
			if ( ! is_array( $args ) || ! is_string( $url ) ) {
				return $args;
			}

			$token = $this->get_github_token();
			if ( '' === $token || ! $this->is_repository_download_url( $url ) ) {
				return $args;
			}

			if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
				$args['headers'] = array();
			}
			$args['headers']['Authorization'] = 'Bearer ' . $token;

			if ( ! isset( $args['headers']['User-Agent'] ) ) {
				$args['headers']['User-Agent'] = 'BandConditions/' . $this->version;
			}
			if ( $this->is_release_asset_url( $url ) ) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}

			return $args;
		}

		/**
		 * Clear cached GitHub data.
		 */
		public function clear_cache() {
			delete_transient( $this->cache_key );
		}

		/**
		 * Optional read-only GitHub token for private repositories.
		 *
		 * Define BANDCOND_GITHUB_TOKEN in wp-config.php or return a token through
		 * the acs_github_updater_token filter. Never commit the token.
		 *
		 * @return string
		 */
		private function get_github_token() {
			$token = '';
			if ( defined( 'BANDCOND_GITHUB_TOKEN' ) ) {
				$token = constant( 'BANDCOND_GITHUB_TOKEN' );
			}
			if ( function_exists( 'apply_filters' ) ) {
				$token = apply_filters( 'bandcond_github_updater_token', $token );
			}
			return trim( (string) $token );
		}

		/**
		 * Whether a URL is a downloadable archive/asset for this repository.
		 *
		 * @param string $url URL to check.
		 * @return bool
		 */
		private function is_repository_download_url( $url ) {
			$url      = strtolower( trim( $url ) );
			$repo_url = strtolower( rtrim( $this->repository_url, '/' ) );
			$api_repo = 'https://api.github.com/repos/' . strtolower( $this->repository );

			$prefixes = array(
				$repo_url . '/releases/download/',
				$repo_url . '/archive/',
				$api_repo . '/zipball/',
				$api_repo . '/tarball/',
			);

			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $url, $prefix ) ) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Whether a URL is a release asset rather than a source archive.
		 *
		 * @param string $url URL to check.
		 * @return bool
		 */
		private function is_release_asset_url( $url ) {
			$url      = strtolower( trim( $url ) );
			$repo_url = strtolower( rtrim( $this->repository_url, '/' ) );
			return 0 === strpos( $url, $repo_url . '/releases/download/' );
		}

		/**
		 * Return cached or freshly fetched remote version data.
		 *
		 * @return array
		 */
		private function get_remote_data() {
			if ( $this->is_force_check_requested() ) {
				$this->clear_cache();
			}

			$cached = get_transient( $this->cache_key );
			if ( false !== $cached ) {
				return is_array( $cached ) ? $cached : array();
			}

			$remote = $this->fetch_remote_data();
			if ( ! is_array( $remote ) ) {
				$remote = array();
			}

			$duration = empty( $remote['version'] ) ? $this->failure_cache_duration : $this->cache_duration;
			set_transient( $this->cache_key, $remote, $duration );
			return $remote;
		}

		/**
		 * Read published releases, then versioned tags, from GitHub.
		 *
		 * @return array
		 */
		private function fetch_remote_data() {
			$releases = $this->api_get( 'releases?per_page=50' );
			if ( is_array( $releases ) ) {
				$candidates = array();
				foreach ( $releases as $release ) {
					if ( ! is_array( $release ) || ! empty( $release['draft'] ) || ! empty( $release['prerelease'] ) ) {
						continue;
					}
					$remote = $this->remote_from_release( $release );
					if ( ! empty( $remote['version'] ) ) {
						$candidates[] = $remote;
					}
				}
				if ( ! empty( $candidates ) ) {
					usort(
						$candidates,
						function ( $a, $b ) {
							return version_compare( $b['version'], $a['version'] );
						}
					);
					return $candidates[0];
				}
			}

			$tags = $this->api_get( 'tags?per_page=50' );
			if ( is_array( $tags ) ) {
				$candidates = array();
				foreach ( $tags as $tag ) {
					if ( ! is_array( $tag ) || empty( $tag['name'] ) ) {
						continue;
					}
					$tag_name = trim( (string) $tag['name'] );
					$version  = $this->extract_version( $tag_name );
					if ( '' === $version ) {
						continue;
					}
					$candidates[] = array(
						'version'   => $version,
						'package'   => $this->repository_url . '/archive/refs/tags/' . rawurlencode( $tag_name ) . '.zip',
						'url'       => $this->repository_url . '/releases/tag/' . rawurlencode( $tag_name ),
						'tag_name'  => $tag_name,
					);
				}
				if ( ! empty( $candidates ) ) {
					usort(
						$candidates,
						function ( $a, $b ) {
							return version_compare( $b['version'], $a['version'] );
						}
					);
					return $candidates[0];
				}
			}

			return array();
		}

		/**
		 * Normalize one GitHub Releases API record.
		 *
		 * @param array $release GitHub release.
		 * @return array
		 */
		private function remote_from_release( $release ) {
			$tag_name = isset( $release['tag_name'] ) ? trim( (string) $release['tag_name'] ) : '';
			$version  = $this->extract_version( $tag_name );
			if ( '' === $version ) {
				return array();
			}

			$package = $this->find_release_package( $release, $version, $tag_name );
			if ( '' === $package && ! empty( $release['zipball_url'] ) ) {
				$package = (string) $release['zipball_url'];
			}
			if ( '' === $package ) {
				$package = $this->repository_url . '/archive/refs/tags/' . rawurlencode( $tag_name ) . '.zip';
			}

			return array(
				'version'       => $version,
				'package'       => $package,
				'url'           => ! empty( $release['html_url'] ) ? (string) $release['html_url'] : $this->repository_url,
				'release_notes' => ! empty( $release['body'] ) ? (string) $release['body'] : '',
				'published_at'  => ! empty( $release['published_at'] ) ? (string) $release['published_at'] : '',
				'tag_name'      => $tag_name,
			);
		}

		/**
		 * Choose a WordPress-ready zip release asset when one is available.
		 *
		 * Prefer an asset named for this plugin; otherwise accept a lone
		 * zip. Source archives are handled separately.
		 *
		 * @param array  $release GitHub release.
		 * @param string $version Release version.
		 * @param string $tag_name Release tag.
		 * @return string Download URL or empty string.
		 */
		private function find_release_package( $release, $version, $tag_name ) {
			if ( empty( $release['assets'] ) || ! is_array( $release['assets'] ) ) {
				return '';
			}

			$slug                = strtolower( $this->slug );
			// The directory slug can differ from the release asset name
			// (e.g. a version-suffixed install folder), so also match
			// assets named after the main plugin file.
			$base                = strtolower( basename( $this->main_file_name, '.php' ) );
			$exact_candidates    = array(
				$slug . '.zip',
				$slug . '-' . strtolower( $version ) . '.zip',
				$slug . '-' . strtolower( $tag_name ) . '.zip',
				$base . '.zip',
				$base . '-' . strtolower( $version ) . '.zip',
				$base . '-' . strtolower( $tag_name ) . '.zip',
			);
			$slug_candidate      = '';
			$first_zip_candidate = '';
			$zip_count           = 0;

			foreach ( $release['assets'] as $asset ) {
				if ( ! is_array( $asset ) || empty( $asset['browser_download_url'] ) || empty( $asset['name'] ) ) {
					continue;
				}
				$name = (string) $asset['name'];
				$url  = (string) $asset['browser_download_url'];
				if ( '.zip' !== strtolower( substr( $name, -4 ) ) ) {
					continue;
				}

				++$zip_count;
				$lower_name = strtolower( $name );
				if ( in_array( $lower_name, $exact_candidates, true ) ) {
					return $url;
				}
				if ( '' === $slug_candidate && ( false !== strpos( $lower_name, $slug ) || false !== strpos( $lower_name, $base ) ) ) {
					$slug_candidate = $url;
				}
				if ( '' === $first_zip_candidate ) {
					$first_zip_candidate = $url;
				}
			}

			if ( '' !== $slug_candidate ) {
				return $slug_candidate;
			}
			if ( 1 === $zip_count && '' !== $first_zip_candidate ) {
				return $first_zip_candidate;
			}
			return '';
		}

		/**
		 * Perform a GitHub API GET request.
		 *
		 * @param string $endpoint Endpoint below /repos/owner/repo/.
		 * @return array|null
		 */
		private function api_get( $endpoint ) {
			if ( '' === $this->repository || false === strpos( $this->repository, '/' ) ) {
				return null;
			}

			$url  = 'https://api.github.com/repos/' . $this->repository . '/' . ltrim( $endpoint, '/' );
			$args = array(
				'timeout' => 10,
				'headers' => array(
					'Accept'               => 'application/vnd.github+json',
					'User-Agent'           => 'BandConditions/' . $this->version,
					'X-GitHub-Api-Version' => '2022-11-28',
				),
			);

			$token = $this->get_github_token();
			if ( '' !== $token ) {
				$args['headers']['Authorization'] = 'Bearer ' . $token;
			}

			if ( function_exists( 'apply_filters' ) ) {
				$args = apply_filters( 'bandcond_github_updater_request_args', $args, $url );
			}

			$response = wp_remote_get( $url, $args );
			if ( is_wp_error( $response ) ) {
				return null;
			}
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return null;
			}

			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );
			return is_array( $data ) ? $data : null;
		}

		/**
		 * Extract a dotted version number from a Git tag or release name.
		 *
		 * Accepts 1.2.3, v1.2.3, release-1.2.3, and common prerelease suffixes.
		 *
		 * @param string $value Tag or name.
		 * @return string Version or empty string.
		 */
		private function extract_version( $value ) {
			$value = trim( (string) $value );
			if ( '' === $value ) {
				return '';
			}
			if ( preg_match( '/v?(\d+(?:\.\d+)+(?:[-+][0-9A-Za-z.-]+)?)/i', $value, $matches ) ) {
				return $matches[1];
			}
			return '';
		}

		/**
		 * Whether WordPress's Check again action requests a fresh remote check.
		 *
		 * @return bool
		 */
		private function is_force_check_requested() {
			if ( ! function_exists( 'current_user_can' ) || ! function_exists( 'wp_unslash' ) || ! function_exists( 'sanitize_key' ) ) {
				return false;
			}
			$force_check = isset( $_GET['force-check'] ) ? sanitize_key( wp_unslash( $_GET['force-check'] ) ) : '';
			return '1' === $force_check && current_user_can( 'update_plugins' );
		}

		/**
		 * Whether a directory contains this plugin's main PHP file.
		 *
		 * @param string $dir Directory.
		 * @return bool
		 */
		private function directory_has_plugin_file( $dir ) {
			return is_dir( $dir ) && is_file( trailingslashit( $dir ) . $this->main_file_name );
		}

		/**
		 * Find a directory containing this plugin's main PHP file.
		 *
		 * @param string $remote_source Extracted package directory.
		 * @return string|null
		 */
		private function find_plugin_directory( $remote_source ) {
			if ( ! is_dir( $remote_source ) ) {
				return null;
			}

			if ( $this->directory_has_plugin_file( $remote_source ) ) {
				return $remote_source;
			}

			try {
				$iterator = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $remote_source, FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $iterator as $file ) {
					if ( $file->isFile() && $this->main_file_name === $file->getFilename() ) {
						return dirname( $file->getPathname() );
					}
				}
			} catch ( Exception $e ) {
				return null;
			}

			return null;
		}
	}
}
