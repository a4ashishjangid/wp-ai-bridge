<?php
/**
 * WordPress-native GitHub Releases automatic updater for WP AI Bridge.
 *
 * Integrates with WordPress's native plugin update transient and plugin
 * information modal without adding custom update dashboards or credentials.
 *
 * @package WAB
 */

namespace WAB;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles checking, validating, and downloading plugin updates from GitHub Releases.
 */
class GitHub_Updater {

	/**
	 * GitHub repository owner/name slug.
	 */
	const GITHUB_REPO = 'a4ashishjangid/wp-ai-bridge';

	/**
	 * Plugin slug.
	 */
	const PLUGIN_SLUG = 'wp-ai-bridge';

	/**
	 * Main plugin entry filename.
	 */
	const PLUGIN_ENTRY = 'wp-ai-bridge.php';

	/**
	 * Site transient key for cached GitHub release metadata.
	 */
	const CACHE_TRANSIENT_KEY = 'wab_github_release_cache';

	/**
	 * Cache TTL for successful GitHub API lookups (6 hours).
	 */
	const CACHE_TTL_SUCCESS = 21600;

	/**
	 * Cache TTL for failed/rate-limited/empty GitHub API lookups (15 minutes).
	 */
	const CACHE_TTL_FAILURE = 900;

	/**
	 * Maximum HTTP redirect hops followed during package download.
	 */
	const MAX_REDIRECTS = 5;

	/**
	 * Maximum allowed downloaded ZIP file size (50 MiB).
	 */
	const MAX_ARCHIVE_BYTES = 52428800;

	/**
	 * Maximum allowed entries in update ZIP.
	 */
	const MAX_ZIP_ENTRIES = 5000;

	/**
	 * Maximum uncompressed size for a single ZIP entry (25 MiB).
	 */
	const MAX_ENTRY_BYTES = 26214400;

	/**
	 * Maximum aggregate uncompressed size across all ZIP entries (150 MiB).
	 */
	const MAX_UNCOMPRESSED_BYTES = 157286400;

	/**
	 * Maximum allowed compression ratio (uncompressed / compressed) for entries >= RATIO_CHECK_MIN_BYTES.
	 */
	const MAX_COMPRESSION_RATIO = 100;

	/**
	 * Minimum uncompressed entry size (64 KiB) before compression ratio threshold is enforced.
	 */
	const RATIO_CHECK_MIN_BYTES = 65536;

	/**
	 * Allowed hosts for GitHub API and release asset downloads.
	 *
	 * @var string[]
	 */
	const ALLOWED_HOSTS = array(
		'api.github.com',
		'github.com',
		'release-assets.githubusercontent.com',
		'objects.githubusercontent.com',
	);

	/**
	 * Plugin basename (e.g. wp-ai-bridge/wp-ai-bridge.php).
	 *
	 * @var string
	 */
	private $plugin_basename;

	/**
	 * Current installed plugin version.
	 *
	 * @var string
	 */
	private $current_version;

	/**
	 * Optional injectable HTTP requester for deterministic testing.
	 *
	 * Signature: function(string $url, array $args): array|WP_Error
	 *
	 * @var callable|null
	 */
	private $http_requester;

	/**
	 * Constructor.
	 *
	 * @param string|null   $plugin_basename Plugin basename.
	 * @param string|null   $current_version Current installed version.
	 * @param callable|null $http_requester  Optional HTTP requester callback.
	 */
	public function __construct( ?string $plugin_basename = null, ?string $current_version = null, ?callable $http_requester = null ) {
		$this->plugin_basename = null !== $plugin_basename
			? $plugin_basename
			: ( defined( 'WAB_PLUGIN_FILE' ) ? plugin_basename( WAB_PLUGIN_FILE ) : 'wp-ai-bridge/wp-ai-bridge.php' );
		$this->current_version = null !== $current_version
			? $current_version
			: ( defined( 'WAB_VERSION' ) ? WAB_VERSION : '0.0.1' );
		$this->http_requester  = $http_requester;
	}

	/**
	 * Register WordPress-native update hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_update_transient' ) );
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'filter_upgrader_pre_download' ), 10, 4 );
		add_filter( 'upgrader_source_selection', array( $this, 'filter_upgrader_source_selection' ), 10, 4 );
	}

	/**
	 * Inject update metadata into WordPress's plugin update transient.
	 *
	 * @param mixed $transient Update plugins transient object.
	 * @return mixed
	 */
	public function filter_update_transient( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) || ! is_array( $transient->checked ) ) {
			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
			$transient->no_update = array();
		}

		$release = $this->get_latest_release();
		if ( null === $release ) {
			return $transient;
		}

		$remote_version = $release['version'];
		if ( version_compare( $remote_version, $this->current_version, '>' ) ) {
			$transient->response[ $this->plugin_basename ] = $this->build_update_object( $release );
			unset( $transient->no_update[ $this->plugin_basename ] );
		} else {
			unset( $transient->response[ $this->plugin_basename ] );
			$transient->no_update[ $this->plugin_basename ] = $this->build_no_update_object( $release );
		}

		return $transient;
	}

	/**
	 * Provide plugin information for the native WordPress plugin details modal.
	 *
	 * @param mixed  $result Existing plugins_api result.
	 * @param string $action Requested action.
	 * @param object $args   Request arguments.
	 * @return mixed
	 */
	public function filter_plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) ) {
			return $result;
		}

		if ( self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();

		$info               = new \stdClass();
		$info->name         = 'WP AI Bridge';
		$info->slug         = self::PLUGIN_SLUG;
		$info->version      = null !== $release ? $release['version'] : $this->current_version;
		$info->author       = '<a href="https://github.com/a4ashishjangid">Aashish Kumar Jangid</a>';
		$info->homepage     = 'https://github.com/' . self::GITHUB_REPO . '/';
		$info->requires     = defined( 'WAB_MIN_WP' ) ? WAB_MIN_WP : '6.9';
		$info->requires_php = defined( 'WAB_MIN_PHP' ) ? WAB_MIN_PHP : '7.4';
		$info->tested       = '7.2';
		$info->last_updated = null !== $release ? $release['published_at'] : '';
		$info->download_link = ( null !== $release && version_compare( $release['version'], $this->current_version, '>' ) )
			? $release['package']
			: '';

		$changelog_html = ( null !== $release && '' !== $release['changelog'] )
			? nl2br( esc_html( $release['changelog'] ) )
			: esc_html__( 'See the GitHub Releases page for release notes.', 'wp-ai-bridge' );

		$info->sections = array(
			'description' => esc_html__( 'Connect AI. Control WordPress. Standalone WordPress AI Integration & MCP Framework.', 'wp-ai-bridge' ),
			'changelog'   => $changelog_html,
		);

		return $info;
	}

	/**
	 * Download and validate the update ZIP package via strict host allowlist and ZIP structure checks.
	 *
	 * @param bool|string|WP_Error $reply      Existing pre-download reply.
	 * @param string               $package    Package URL.
	 * @param object|null          $upgrader   WP_Upgrader instance.
	 * @param array                $hook_extra Extra upgrader context.
	 * @return bool|string|WP_Error
	 */
	public function filter_upgrader_pre_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply ) {
			return $reply;
		}

		if ( ! $this->is_our_upgrade_context( $package, $hook_extra ) ) {
			return false;
		}

		return $this->download_and_validate_package( (string) $package );
	}

	/**
	 * Ensure extracted update directory matches wp-ai-bridge without renaming foreign archives.
	 *
	 * @param string|WP_Error $source        Extracted source directory path.
	 * @param string          $remote_source Remote source parent directory.
	 * @param object|null     $upgrader      WP_Upgrader instance.
	 * @param array           $hook_extra    Extra upgrader context.
	 * @return string|WP_Error
	 */
	public function filter_upgrader_source_selection( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$target_plugin = isset( $hook_extra['plugin'] ) ? (string) $hook_extra['plugin'] : '';
		if ( $target_plugin !== $this->plugin_basename ) {
			return $source;
		}

		$folder_name = basename( untrailingslashit( (string) $source ) );
		if ( self::PLUGIN_SLUG !== $folder_name ) {
			return new WP_Error(
				'wab_invalid_package_root',
				__( 'The update archive does not contain the expected wp-ai-bridge/ root directory.', 'wp-ai-bridge' )
			);
		}

		$entry_file = trailingslashit( (string) $source ) . self::PLUGIN_ENTRY;
		if ( ! file_exists( $entry_file ) ) {
			return new WP_Error(
				'wab_missing_plugin_entry',
				__( 'The update archive is missing wp-ai-bridge/wp-ai-bridge.php.', 'wp-ai-bridge' )
			);
		}

		return $source;
	}

	/**
	 * Retrieve the latest valid stable GitHub release, using site transient caching.
	 *
	 * @param bool $force_refresh Bypass cache when true.
	 * @return array|null Normalized release array or null when unavailable/invalid.
	 */
	public function get_latest_release( bool $force_refresh = false ): ?array {
		if ( ! $force_refresh ) {
			$cached = get_site_transient( self::CACHE_TRANSIENT_KEY );
			if ( is_array( $cached ) && array_key_exists( 'status', $cached ) ) {
				if ( 'ok' === $cached['status'] && isset( $cached['release'] ) && is_array( $cached['release'] ) ) {
					return $this->validate_cached_release( $cached['release'] );
				}
				if ( 'none' === $cached['status'] ) {
					return null;
				}
			}
		}

		$api_url  = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases?per_page=20';
		$response = $this->perform_http_request(
			$api_url,
			array(
				'timeout'     => 10,
				'sslverify'   => true,
				'redirection' => 3,
				'headers'     => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WP-AI-Bridge/' . $this->current_version,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			set_site_transient( self::CACHE_TRANSIENT_KEY, array( 'status' => 'none' ), self::CACHE_TTL_FAILURE );
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			set_site_transient( self::CACHE_TRANSIENT_KEY, array( 'status' => 'none' ), self::CACHE_TTL_FAILURE );
			return null;
		}

		$body    = wp_remote_retrieve_body( $response );
		$decoded = json_decode( (string) $body, true );
		if ( ! is_array( $decoded ) ) {
			set_site_transient( self::CACHE_TRANSIENT_KEY, array( 'status' => 'none' ), self::CACHE_TTL_FAILURE );
			return null;
		}

		$release = $this->select_best_stable_release( $decoded );
		if ( null === $release ) {
			set_site_transient( self::CACHE_TRANSIENT_KEY, array( 'status' => 'none' ), self::CACHE_TTL_FAILURE );
			return null;
		}

		set_site_transient(
			self::CACHE_TRANSIENT_KEY,
			array(
				'status'  => 'ok',
				'release' => $release,
			),
			self::CACHE_TTL_SUCCESS
		);

		return $release;
	}

	/**
	 * Select the highest-versioned valid stable release from GitHub API releases list.
	 *
	 * @param array $releases Decoded GitHub releases array.
	 * @return array|null
	 */
	public function select_best_stable_release( array $releases ): ?array {
		$best = null;

		foreach ( $releases as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( ! empty( $item['draft'] ) || ! empty( $item['prerelease'] ) ) {
				continue;
			}

			$tag_name = isset( $item['tag_name'] ) ? trim( (string) $item['tag_name'] ) : '';
			$version  = $this->extract_semantic_version( $tag_name );
			if ( null === $version ) {
				continue;
			}

			$asset = $this->find_matching_release_asset( $item, $version );
			if ( null === $asset ) {
				continue;
			}

			$html_url = isset( $item['html_url'] ) ? (string) $item['html_url'] : '';
			if ( ! $this->is_allowed_download_url( $html_url ) ) {
				$html_url = 'https://github.com/' . self::GITHUB_REPO . '/releases/tag/' . rawurlencode( $tag_name );
			}

			$candidate = array(
				'version'      => $version,
				'tag_name'     => $tag_name,
				'package'      => $asset['download_url'],
				'asset_name'   => $asset['name'],
				'url'          => $html_url,
				'published_at' => isset( $item['published_at'] ) ? sanitize_text_field( (string) $item['published_at'] ) : '',
				'changelog'    => isset( $item['body'] ) ? sanitize_textarea_field( (string) $item['body'] ) : '',
			);

			if ( null === $best || version_compare( $candidate['version'], $best['version'], '>' ) ) {
				$best = $candidate;
			}
		}

		return $best;
	}

	/**
	 * Extract and validate a semantic version (X.Y.Z) from a release tag.
	 *
	 * @param string $tag_name GitHub tag name (e.g. v0.0.2 or 0.0.2).
	 * @return string|null Normalized version without leading v, or null if invalid/prerelease.
	 */
	public function extract_semantic_version( string $tag_name ): ?string {
		$normalized = preg_replace( '/^[vV]/', '', trim( $tag_name ) );
		if ( ! is_string( $normalized ) || ! preg_match( '/^\d+\.\d+\.\d+$/', $normalized ) ) {
			return null;
		}
		return $normalized;
	}

	/**
	 * Locate the single mandatory production ZIP asset: wp-ai-bridge-{version}.zip.
	 *
	 * @param array  $release GitHub release item.
	 * @param string $version Normalized semantic version.
	 * @return array|null ['name' => string, 'download_url' => string] or null.
	 */
	private function find_matching_release_asset( array $release, string $version ): ?array {
		if ( empty( $release['assets'] ) || ! is_array( $release['assets'] ) ) {
			return null;
		}

		$expected_filename = self::PLUGIN_SLUG . '-' . $version . '.zip';
		$matches           = array();

		foreach ( $release['assets'] as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}

			$name = isset( $asset['name'] ) ? (string) $asset['name'] : '';
			if ( $name !== $expected_filename ) {
				continue;
			}

			$download_url = isset( $asset['browser_download_url'] ) ? trim( (string) $asset['browser_download_url'] ) : '';
			if ( ! $this->is_allowed_download_url( $download_url ) ) {
				continue;
			}

			$matches[] = array(
				'name'         => $name,
				'download_url' => $download_url,
			);
		}

		if ( 1 !== count( $matches ) ) {
			return null;
		}

		return $matches[0];
	}

	/**
	 * Strictly validate that a URL uses HTTPS and an allowed GitHub host.
	 *
	 * @param string $url URL to validate.
	 * @return bool
	 */
	public function is_allowed_download_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}

		if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) ) {
			return false;
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		if ( 'https' !== $scheme ) {
			return false;
		}

		$host = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		return in_array( $host, self::ALLOWED_HOSTS, true );
	}

	/**
	 * Download a release ZIP following only allowlisted HTTPS redirects and validate its structure.
	 *
	 * @param string $package_url Initial release asset URL.
	 * @return string|WP_Error Local temporary ZIP path on success, or WP_Error on failure.
	 */
	public function download_and_validate_package( string $package_url ) {
		if ( ! $this->is_allowed_download_url( $package_url ) ) {
			return new WP_Error(
				'wab_invalid_download_host',
				__( 'Update download rejected: untrusted host or insecure URL.', 'wp-ai-bridge' )
			);
		}

		$current_url = $package_url;
		$tmp_file    = '';

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			// Name the temp file after the original asset URL, never a redirect target: signed CDN URLs are
			// hundreds of characters long, and WordPress unpacks into a folder named after this file, which
			// pushes extracted paths past the Windows MAX_PATH limit (260 characters).
			$tmp_file = function_exists( 'wp_tempnam' )
				? wp_tempnam( $package_url )
				: (string) tempnam( sys_get_temp_dir(), 'wab_upd_' );

			if ( '' === $tmp_file ) {
				return new WP_Error(
					'wab_temp_file_failed',
					__( 'Could not allocate temporary file for update.', 'wp-ai-bridge' )
				);
			}

			$response = $this->perform_http_request(
				$current_url,
				array(
					'timeout'     => 30,
					'sslverify'   => true,
					'redirection' => 0,
					'stream'      => true,
					'filename'    => $tmp_file,
					'headers'     => array(
						'Accept'     => 'application/octet-stream',
						'User-Agent' => 'WP-AI-Bridge/' . $this->current_version,
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				@unlink( $tmp_file );
				$detail = $this->describe_transport_error( $response );
				return new WP_Error(
					'wab_download_failed',
					__( 'Failed to download the plugin update package from GitHub.', 'wp-ai-bridge' )
						. ' (' . $detail . ')'
				);
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				@unlink( $tmp_file );
				$raw_location = wp_remote_retrieve_header( $response, 'location' );
				if ( is_array( $raw_location ) ) {
					$raw_location = end( $raw_location );
				}
				$location = $this->resolve_redirect_url( (string) $raw_location, $current_url );
				if ( ! $this->is_allowed_download_url( $location ) ) {
					return new WP_Error(
						'wab_invalid_redirect_host',
						__( 'Update download redirect rejected: untrusted host or insecure URL.', 'wp-ai-bridge' )
					);
				}
				$current_url = $location;
				continue;
			}

			if ( 200 !== $code ) {
				@unlink( $tmp_file );
				return new WP_Error(
					'wab_download_http_error',
					__( 'GitHub returned an unexpected status while downloading the update package.', 'wp-ai-bridge' )
				);
			}

			$validation = $this->validate_package_zip( $tmp_file );
			if ( is_wp_error( $validation ) ) {
				@unlink( $tmp_file );
				return $validation;
			}

			return $tmp_file;
		}

		if ( '' !== $tmp_file && file_exists( $tmp_file ) ) {
			@unlink( $tmp_file );
		}

		return new WP_Error(
			'wab_too_many_redirects',
			__( 'Update download exceeded the maximum number of redirects.', 'wp-ai-bridge' )
		);
	}

	/**
	 * Validate that a downloaded ZIP contains only wp-ai-bridge/, wp-ai-bridge/wp-ai-bridge.php,
	 * and safe resource bounds (via Central Directory metadata without decompressing entries).
	 *
	 * @param string $zip_path Path to local ZIP file.
	 * @param array  $limits   Optional threshold overrides for testing.
	 * @return true|WP_Error
	 */
	public function validate_package_zip( string $zip_path, array $limits = array() ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error(
				'wab_zip_unavailable',
				__( 'PHP ZipArchive extension is required to validate update packages.', 'wp-ai-bridge' )
			);
		}

		if ( ! file_exists( $zip_path ) ) {
			return new WP_Error(
				'wab_empty_package',
				__( 'Downloaded update package is empty or missing.', 'wp-ai-bridge' )
			);
		}

		$archive_size = filesize( $zip_path );
		if ( false === $archive_size || $archive_size <= 0 ) {
			return new WP_Error(
				'wab_empty_package',
				__( 'Downloaded update package is empty or missing.', 'wp-ai-bridge' )
			);
		}

		$max_archive_bytes = isset( $limits['max_archive_bytes'] ) ? (int) $limits['max_archive_bytes'] : self::MAX_ARCHIVE_BYTES;
		if ( $archive_size > $max_archive_bytes ) {
			return new WP_Error(
				'wab_archive_too_large',
				__( 'Downloaded update archive exceeds the maximum allowed package size.', 'wp-ai-bridge' )
			);
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error(
				'wab_invalid_zip',
				__( 'Downloaded update package is not a valid ZIP archive.', 'wp-ai-bridge' )
			);
		}

		$num_files = $zip->numFiles;
		if ( $num_files <= 0 ) {
			$zip->close();
			return new WP_Error(
				'wab_empty_zip',
				__( 'Downloaded update ZIP archive contains no entries.', 'wp-ai-bridge' )
			);
		}

		$max_entries = isset( $limits['max_entries'] ) ? (int) $limits['max_entries'] : self::MAX_ZIP_ENTRIES;
		if ( $num_files > $max_entries ) {
			$zip->close();
			return new WP_Error(
				'wab_too_many_zip_entries',
				__( 'Update ZIP contains too many archive entries.', 'wp-ai-bridge' )
			);
		}

		$max_entry_bytes = isset( $limits['max_entry_bytes'] ) ? (int) $limits['max_entry_bytes'] : self::MAX_ENTRY_BYTES;
		$max_total_bytes = isset( $limits['max_total_bytes'] ) ? (int) $limits['max_total_bytes'] : self::MAX_UNCOMPRESSED_BYTES;
		$max_ratio       = isset( $limits['max_ratio'] ) ? (float) $limits['max_ratio'] : (float) self::MAX_COMPRESSION_RATIO;
		$ratio_min_bytes = isset( $limits['ratio_min_bytes'] ) ? (int) $limits['ratio_min_bytes'] : self::RATIO_CHECK_MIN_BYTES;

		$required_prefix    = self::PLUGIN_SLUG . '/';
		$required_entry     = self::PLUGIN_SLUG . '/' . self::PLUGIN_ENTRY;
		$has_entry_file     = false;
		$seen_entries       = array();
		$total_uncompressed = 0;

		for ( $i = 0; $i < $num_files; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( ! is_string( $name ) || '' === $name ) {
				$zip->close();
				return new WP_Error( 'wab_invalid_zip_entry', __( 'Update ZIP contains an invalid entry name.', 'wp-ai-bridge' ) );
			}

			if ( false !== strpos( $name, "\0" ) || false !== strpos( $name, '..' ) || false !== strpos( $name, '\\' ) || '/' === $name[0] || preg_match( '/^[a-zA-Z]:/', $name ) ) {
				$zip->close();
				return new WP_Error( 'wab_unsafe_zip_entry', __( 'Update ZIP contains an unsafe path entry.', 'wp-ai-bridge' ) );
			}

			$lower_name = strtolower( $name );
			if ( isset( $seen_entries[ $lower_name ] ) ) {
				$zip->close();
				return new WP_Error( 'wab_duplicate_zip_entry', __( 'Update ZIP contains duplicate entries.', 'wp-ai-bridge' ) );
			}
			$seen_entries[ $lower_name ] = true;

			$opsys = 0;
			$attr  = 0;
			if ( $zip->getExternalAttributesIndex( $i, $opsys, $attr ) && ZipArchive::OPSYS_UNIX === $opsys ) {
				$mode = ( $attr >> 16 ) & 0170000;
				if ( 0120000 === $mode ) {
					$zip->close();
					return new WP_Error( 'wab_symlink_zip_entry', __( 'Update ZIP contains a symbolic link entry.', 'wp-ai-bridge' ) );
				}
			}

			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) || ! isset( $stat['size'], $stat['comp_size'] ) ) {
				$zip->close();
				return new WP_Error( 'wab_invalid_zip_metadata', __( 'Update ZIP entry metadata is unreadable.', 'wp-ai-bridge' ) );
			}

			$entry_size = (int) $stat['size'];
			$comp_size  = (int) $stat['comp_size'];
			if ( $entry_size < 0 || $comp_size < 0 || ( $entry_size > 0 && 0 === $comp_size ) ) {
				$zip->close();
				return new WP_Error( 'wab_invalid_zip_metadata', __( 'Update ZIP entry contains inconsistent size metadata.', 'wp-ai-bridge' ) );
			}

			if ( $entry_size > $max_entry_bytes ) {
				$zip->close();
				return new WP_Error( 'wab_zip_entry_too_large', __( 'Update ZIP contains an entry exceeding the maximum allowed uncompressed size.', 'wp-ai-bridge' ) );
			}

			if ( $entry_size >= $ratio_min_bytes && $comp_size > 0 && ( $entry_size / $comp_size ) > $max_ratio ) {
				$zip->close();
				return new WP_Error( 'wab_suspicious_compression_ratio', __( 'Update ZIP entry has a suspicious compression ratio.', 'wp-ai-bridge' ) );
			}

			$total_uncompressed += $entry_size;
			if ( $total_uncompressed > $max_total_bytes ) {
				$zip->close();
				return new WP_Error( 'wab_zip_uncompressed_too_large', __( 'Update ZIP total uncompressed size exceeds the maximum allowed limit.', 'wp-ai-bridge' ) );
			}

			if ( 0 !== strncmp( $name, $required_prefix, strlen( $required_prefix ) ) ) {
				$zip->close();
				return new WP_Error(
					'wab_invalid_package_root',
					__( 'Update ZIP must contain only the wp-ai-bridge/ root directory.', 'wp-ai-bridge' )
				);
			}

			if ( $name === $required_entry ) {
				$has_entry_file = true;
			}
		}

		$zip->close();

		if ( ! $has_entry_file ) {
			return new WP_Error(
				'wab_missing_plugin_entry',
				__( 'Update ZIP is missing wp-ai-bridge/wp-ai-bridge.php.', 'wp-ai-bridge' )
			);
		}

		return true;
	}

	/**
	 * Build the update object expected by WordPress's update_plugins transient response map.
	 *
	 * @param array $release Normalized release array.
	 * @return \stdClass
	 */
	private function build_update_object( array $release ): \stdClass {
		$obj               = new \stdClass();
		$obj->id           = 'github.com/' . self::GITHUB_REPO;
		$obj->slug         = self::PLUGIN_SLUG;
		$obj->plugin       = $this->plugin_basename;
		$obj->new_version  = $release['version'];
		$obj->url          = $release['url'];
		$obj->package      = $release['package'];
		$obj->tested       = '7.2';
		$obj->requires_php = defined( 'WAB_MIN_PHP' ) ? WAB_MIN_PHP : '7.4';
		$obj->requires     = defined( 'WAB_MIN_WP' ) ? WAB_MIN_WP : '6.9';

		return $obj;
	}

	/**
	 * Build the no_update object expected by WordPress's update_plugins transient.
	 *
	 * @param array $release Normalized release array.
	 * @return \stdClass
	 */
	private function build_no_update_object( array $release ): \stdClass {
		$obj              = new \stdClass();
		$obj->id          = 'github.com/' . self::GITHUB_REPO;
		$obj->slug        = self::PLUGIN_SLUG;
		$obj->plugin      = $this->plugin_basename;
		$obj->new_version = $release['version'];
		$obj->url         = $release['url'];
		$obj->package     = '';

		return $obj;
	}

	/**
	 * Re-validate cached release data before returning it.
	 *
	 * @param array $release Cached release array.
	 * @return array|null
	 */
	private function validate_cached_release( array $release ): ?array {
		$version    = isset( $release['version'] ) ? $this->extract_semantic_version( (string) $release['version'] ) : null;
		$package    = isset( $release['package'] ) ? (string) $release['package'] : '';
		$asset_name = isset( $release['asset_name'] ) ? (string) $release['asset_name'] : '';

		if ( null === $version || $asset_name !== self::PLUGIN_SLUG . '-' . $version . '.zip' || ! $this->is_allowed_download_url( $package ) ) {
			return null;
		}

		return $release;
	}

	/**
	 * Resolve relative or protocol-relative Location headers against the current request URL.
	 *
	 * @param string $location    Raw Location header value.
	 * @param string $current_url Current request URL.
	 * @return string Resolved absolute URL, or empty string if invalid.
	 */
	public function resolve_redirect_url( string $location, string $current_url ): string {
		$location = trim( $location );
		if ( '' === $location ) {
			return '';
		}

		if ( class_exists( 'WP_Http' ) && method_exists( 'WP_Http', 'make_absolute_url' ) ) {
			return (string) \WP_Http::make_absolute_url( $location, $current_url );
		}

		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}

		$base = wp_parse_url( $current_url );
		if ( ! is_array( $base ) || empty( $base['scheme'] ) || empty( $base['host'] ) ) {
			return '';
		}

		if ( 0 === strncmp( $location, '//', 2 ) ) {
			return $base['scheme'] . ':' . $location;
		}

		if ( '/' === $location[0] ) {
			return $base['scheme'] . '://' . $base['host'] . $location;
		}

		$base_path = isset( $base['path'] ) ? (string) $base['path'] : '/';
		$dir       = rtrim( dirname( $base_path ), '/' );
		return $base['scheme'] . '://' . $base['host'] . $dir . '/' . $location;
	}

	/**
	 * Determine whether an upgrader download hook invocation targets this plugin.
	 *
	 * @param string $package    Package URL.
	 * @param array  $hook_extra Hook context.
	 * @return bool
	 */
	private function is_our_upgrade_context( $package, $hook_extra ): bool {
		if ( is_array( $hook_extra ) && isset( $hook_extra['plugin'] ) ) {
			return (string) $hook_extra['plugin'] === $this->plugin_basename;
		}

		$package_str     = (string) $package;
		$expected_prefix = 'https://github.com/' . self::GITHUB_REPO . '/releases/download/';
		return 0 === strncmp( $package_str, $expected_prefix, strlen( $expected_prefix ) );
	}

	/**
	 * Describe an HTTP transport error for logs and the update failure message.
	 *
	 * Query strings are removed (release asset URLs carry signed tokens) and the text is length-limited.
	 *
	 * @param WP_Error $error Transport error.
	 * @return string
	 */
	private function describe_transport_error( WP_Error $error ): string {
		$text = $error->get_error_code() . ': ' . $error->get_error_message();
		$text = (string) preg_replace( '/\?[^\s)"\']*/', '', $text );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		return substr( $text, 0, 200 );
	}

	/**
	 * Execute an HTTP GET request via WordPress HTTP API or injected requester.
	 *
	 * @param string $url  Target URL.
	 * @param array  $args Request arguments.
	 * @return array|WP_Error
	 */
	private function perform_http_request( string $url, array $args ) {
		if ( null !== $this->http_requester ) {
			return call_user_func( $this->http_requester, $url, $args );
		}

		return wp_remote_get( $url, $args );
	}
}
