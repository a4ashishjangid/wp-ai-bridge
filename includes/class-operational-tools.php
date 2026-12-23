<?php
/**
 * Batch 7 Step 1: Read-Only Operational MCP Tools (FR-015, FR-023).
 *
 * Implements:
 * - wab/site-overview
 * - wab/diagnose
 * - wab/list-updates
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and executes read-only site overview, diagnostic, and cached update tools.
 */
class Operational_Tools {

	/**
	 * Age threshold in seconds after which cached update transients are reported as stale (12 hours).
	 */
	const UPDATE_CACHE_STALE_SECONDS = 43200;

	/**
	 * Maximum items returned per update category to keep payloads bounded.
	 */
	const MAX_UPDATE_ITEMS = 100;

	/**
	 * @var Permission_Engine
	 */
	private $permissions;

	/**
	 * @var Audit_Log
	 */
	private $audit_log;

	/**
	 * @var ?Integration_Manager
	 */
	private $integrations;

	/**
	 * @var ?Auth
	 */
	private $auth;

	/**
	 * @var ?HTTP_Transport
	 */
	private $transport;

	/**
	 * @var ?Tool_Registry
	 */
	private $registry;

	/**
	 * Constructor.
	 *
	 * @param Permission_Engine    $permissions  Permission engine.
	 * @param Audit_Log            $audit_log    Audit log service.
	 * @param ?Integration_Manager $integrations Integration manager.
	 * @param ?Auth                $auth         Auth manager.
	 * @param ?HTTP_Transport      $transport    HTTP transport.
	 * @param ?Tool_Registry       $registry     Tool registry.
	 */
	public function __construct(
		Permission_Engine $permissions,
		Audit_Log $audit_log,
		?Integration_Manager $integrations = null,
		?Auth $auth = null,
		?HTTP_Transport $transport = null,
		?Tool_Registry $registry = null
	) {
		$this->permissions  = $permissions;
		$this->audit_log    = $audit_log;
		$this->integrations = $integrations;
		$this->auth         = $auth;
		$this->transport    = $transport;
		$this->registry     = $registry;
	}

	/**
	 * Hooks B7 Step 1 ability registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers `wab/site-overview`, `wab/diagnose`, and `wab/list-updates`.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		$empty_schema = array(
			'type'                 => 'object',
			'properties'           => array(),
			'additionalProperties' => false,
		);

		$readonly_meta = array(
			'annotations' => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
		);

		$admin_perm = static function () {
			return current_user_can( 'manage_options' );
		};

		wp_register_ability(
			'wab/site-overview',
			array(
				'label'               => __( 'Site Overview', 'wp-ai-bridge' ),
				'description'         => __( 'Returns a read-only summary of WordPress site configuration, versions, front page, menus, theme, and active integrations.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => $empty_schema,
				'execute_callback'    => array( $this, 'exec_site_overview' ),
				'permission_callback' => $admin_perm,
				'meta'                => $readonly_meta,
			)
		);

		wp_register_ability(
			'wab/diagnose',
			array(
				'label'               => __( 'Site Diagnostics', 'wp-ai-bridge' ),
				'description'         => __( 'Runs read-only environment and configuration checks (ok, warn, info) without mutating state or making outbound HTTP calls.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => $empty_schema,
				'execute_callback'    => array( $this, 'exec_diagnose' ),
				'permission_callback' => $admin_perm,
				'meta'                => $readonly_meta,
			)
		);

		wp_register_ability(
			'wab/list-updates',
			array(
				'label'               => __( 'List Pending Updates', 'wp-ai-bridge' ),
				'description'         => __( 'Reports cached pending core, plugin, and theme updates plus PHP/WP compatibility blockers without installing packages or making outbound calls.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => $empty_schema,
				'execute_callback'    => array( $this, 'exec_list_updates' ),
				'permission_callback' => $admin_perm,
				'meta'                => $readonly_meta,
			)
		);

		wp_register_ability(
			'wab/update-site-identity',
			array(
				'label'               => __( 'Update Site Identity', 'wp-ai-bridge' ),
				'description'         => __( 'Updates only the WordPress site title (blogname) and/or tagline (blogdescription) and returns before/after values. Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'blogname'        => array( 'type' => 'string' ),
						'blogdescription' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_site_identity' ),
				'permission_callback' => $admin_perm,
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'wab/list-patterns',
			array(
				'label'               => __( 'List Block Patterns', 'wp-ai-bridge' ),
				'description'         => __( 'Lists native registered WordPress block patterns (excluding template parts) with bounded metadata.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'category' => array( 'type' => 'string' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer' ),
						'per_page' => array( 'type' => 'integer' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_patterns' ),
				'permission_callback' => static function () {
					return current_user_can( 'read' );
				},
				'meta'                => $readonly_meta,
			)
		);

		wp_register_ability(
			'wab/insert-pattern',
			array(
				'label'               => __( 'Insert Block Pattern', 'wp-ai-bridge' ),
				'description'         => __( 'Inserts a registered native WordPress block pattern into an existing page (with if_unmodified_since) or a new draft page. Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'pattern_name'        => array( 'type' => 'string' ),
						'page_id'             => array( 'type' => 'integer' ),
						'title'               => array( 'type' => 'string' ),
						'position'            => array(
							'type' => 'string',
							'enum' => array( 'append', 'prepend', 'replace' ),
						),
						'if_unmodified_since' => array( 'type' => 'string' ),
					),
					'required'             => array( 'pattern_name' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_insert_pattern' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_pages' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Executes `wab/site-overview` (FR-015).
	 *
	 * @param mixed $input Unused input.
	 * @return array<string, mixed>
	 */
	public function exec_site_overview( $input = array() ): array {
		unset( $input );

		$theme               = wp_get_theme();
		$permalink_structure = (string) get_option( 'permalink_structure', '' );
		$menus               = wp_get_nav_menus();
		$locations           = get_registered_nav_menus();
		$assigned_locations  = get_nav_menu_locations();
		$integrations        = $this->detect_active_integrations();

		return array(
			'site'         => array(
				'name'        => (string) get_bloginfo( 'name' ),
				'description' => (string) get_bloginfo( 'description' ),
				'home_url'    => (string) home_url(),
				'site_url'    => (string) site_url(),
				'language'    => (string) get_bloginfo( 'language' ),
				'timezone'    => function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : (string) get_option( 'timezone_string', 'UTC' ),
				'multisite'   => is_multisite(),
			),
			'versions'     => array(
				'wordpress' => (string) get_bloginfo( 'version' ),
				'php'       => PHP_VERSION,
				'plugin'    => WAB_VERSION,
			),
			'environment'  => array(
				'https'                   => is_ssl(),
				'permalink_structure'     => '' !== $permalink_structure ? 'custom' : 'plain',
				'pretty_permalinks'       => '' !== $permalink_structure,
				'wp_cron_disabled'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'app_passwords_available' => function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available(),
			),
			'front_page'   => array(
				'show_on_front'  => (string) get_option( 'show_on_front', 'posts' ),
				'page_on_front'  => (int) get_option( 'page_on_front', 0 ),
				'page_for_posts' => (int) get_option( 'page_for_posts', 0 ),
			),
			'menus'        => array(
				'count'              => is_array( $menus ) ? count( $menus ) : 0,
				'locations_count'    => is_array( $locations ) ? count( $locations ) : 0,
				'assigned_locations' => is_array( $assigned_locations ) ? count( array_filter( $assigned_locations ) ) : 0,
			),
			'theme'        => array(
				'name'           => $theme instanceof \WP_Theme ? (string) $theme->get( 'Name' ) : '',
				'version'        => $theme instanceof \WP_Theme ? (string) $theme->get( 'Version' ) : '',
				'is_block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			),
			'integrations' => $integrations,
		);
	}

	/**
	 * Executes `wab/diagnose` (FR-015).
	 *
	 * @param mixed $input Unused input.
	 * @return array<string, mixed>
	 */
	public function exec_diagnose( $input = array() ): array {
		unset( $input );
		global $wpdb;

		$wp_version          = (string) get_bloginfo( 'version' );
		$wp_ok               = version_compare( $wp_version, WAB_MIN_WP, '>=' );
		$php_ok              = version_compare( PHP_VERSION, WAB_MIN_PHP, '>=' );
		$https_ok            = is_ssl();
		$pretty_permalinks   = '' !== (string) get_option( 'permalink_structure', '' );
		$cron_disabled       = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$app_pw_ok           = function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();
		$show_on_front       = (string) get_option( 'show_on_front', 'posts' );
		$menus               = wp_get_nav_menus();
		$menus_count         = is_array( $menus ) ? count( $menus ) : 0;
		$audit_table_name    = $this->audit_log->table_name();
		$audit_table_exists  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $audit_table_name ) ) === $audit_table_name ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$paused             = $this->permissions->is_paused();
		$read_only          = $this->permissions->is_read_only();
		$audit_schema_check = $this->check_audit_schema_integrity( $audit_table_name, $audit_table_exists );
		$audit_cron_check   = $this->check_audit_cron_integrity();
		$mcp_check          = $this->check_mcp_transport_readiness();
		$cred_stats         = $this->collect_credential_readiness_counts();
		$cred_check         = $this->build_credential_readiness_check( $cred_stats, $mcp_check['http_enabled'] );
		$exposure_check     = $this->check_tool_exposure_readiness( $mcp_check['http_enabled'], $cred_stats['usable'] );
		$integrations_check = $this->check_integrations_compatibility();

		$checks = array(
			array(
				'id'          => 'wp_version',
				'label'       => 'WordPress Version',
				'category'    => 'environment',
				'status'      => $wp_ok ? 'ok' : 'warn',
				'detail'      => sprintf( 'WordPress %s (minimum %s)', $wp_version, WAB_MIN_WP ),
				'remediation' => $wp_ok ? '' : 'Upgrade WordPress to at least ' . WAB_MIN_WP . '.',
			),
			array(
				'id'          => 'php_version',
				'label'       => 'PHP Version',
				'category'    => 'environment',
				'status'      => $php_ok ? 'ok' : 'warn',
				'detail'      => sprintf( 'PHP %s (minimum %s)', PHP_VERSION, WAB_MIN_PHP ),
				'remediation' => $php_ok ? '' : 'Upgrade PHP to at least ' . WAB_MIN_PHP . '.',
			),
			array(
				'id'          => 'https',
				'label'       => 'HTTPS',
				'category'    => 'security',
				'status'      => $https_ok ? 'ok' : 'warn',
				'detail'      => $https_ok ? 'HTTPS is active.' : 'Site is not served over HTTPS.',
				'remediation' => $https_ok ? '' : 'Enable HTTPS so Application Passwords and HTTP MCP credentials remain encrypted in transit.',
			),
			array(
				'id'          => 'permalinks',
				'label'       => 'Permalinks',
				'category'    => 'wordpress',
				'status'      => $pretty_permalinks ? 'ok' : 'warn',
				'detail'      => $pretty_permalinks ? 'Pretty permalinks are enabled.' : 'Plain permalink structure is active.',
				'remediation' => $pretty_permalinks ? '' : 'Configure a non-plain permalink structure for reliable REST API routing.',
			),
			array(
				'id'          => 'wp_cron',
				'label'       => 'WP-Cron',
				'category'    => 'wordpress',
				'status'      => $cron_disabled ? 'warn' : 'ok',
				'detail'      => $cron_disabled ? 'DISABLE_WP_CRON is true.' : 'WP-Cron is enabled.',
				'remediation' => $cron_disabled ? 'Ensure a system cron job triggers wp-cron.php so audit log pruning continues running.' : '',
			),
			array(
				'id'          => 'app_passwords',
				'label'       => 'Application Passwords',
				'category'    => 'security',
				'status'      => $app_pw_ok ? 'ok' : 'warn',
				'detail'      => $app_pw_ok ? 'WordPress Application Passwords are available.' : 'WordPress Application Passwords are unavailable.',
				'remediation' => $app_pw_ok ? '' : 'Enable HTTPS or a local development environment to use Application Passwords.',
			),
			array(
				'id'          => 'front_page',
				'label'       => 'Front Page Configuration',
				'category'    => 'wordpress',
				'status'      => 'info',
				'detail'      => 'page' === $show_on_front ? 'Static front page is configured.' : 'Latest posts front page is configured.',
				'remediation' => '',
			),
			array(
				'id'          => 'menus',
				'label'       => 'Navigation Menus',
				'category'    => 'wordpress',
				'status'      => $menus_count > 0 ? 'ok' : 'info',
				'detail'      => sprintf( '%d navigation menu(s) registered.', $menus_count ),
				'remediation' => '',
			),
			array(
				'id'          => 'audit_table',
				'label'       => 'Audit Log Storage',
				'category'    => 'security',
				'status'      => $audit_table_exists ? 'ok' : 'warn',
				'detail'      => $audit_table_exists ? 'Local audit log table is installed.' : 'Local audit log table is missing.',
				'remediation' => $audit_table_exists ? '' : 'Reactivate WP AI Bridge to install the audit log table.',
			),
			$audit_schema_check,
			$audit_cron_check,
			$mcp_check['check'],
			$cred_check,
			$exposure_check,
			array(
				'id'          => 'wab_safety',
				'label'       => 'AI Safety Controls',
				'category'    => 'security',
				'status'      => ( $paused || $read_only ) ? 'warn' : 'ok',
				'detail'      => $paused ? 'Global Pause is active.' : ( $read_only ? 'Global Read-Only Mode is active.' : 'Active (not paused, not read-only).' ),
				'remediation' => '',
			),
			$integrations_check,
		);

		$counts = array(
			'ok'   => 0,
			'warn' => 0,
			'info' => 0,
		);
		foreach ( $checks as $c ) {
			if ( isset( $counts[ $c['status'] ] ) ) {
				++$counts[ $c['status'] ];
			}
		}

		return array(
			'summary' => array(
				'overall' => $counts['warn'] > 0 ? 'warn' : 'ok',
				'counts'  => $counts,
			),
			'checks'  => $checks,
		);
	}

	/**
	 * Executes `wab/list-updates` (FR-023) without calling `wp_get_update_data()` or making outbound HTTP calls.
	 *
	 * @param mixed $input Unused input.
	 * @return array<string, mixed>
	 */
	public function exec_list_updates( $input = array() ): array {
		unset( $input );

		$wp_version = (string) get_bloginfo( 'version' );
		$now        = time();

		$core_t   = get_site_transient( 'update_core' );
		$plugin_t = get_site_transient( 'update_plugins' );
		$theme_t  = get_site_transient( 'update_themes' );

		$cache = array(
			'core'    => $this->classify_transient_cache( $core_t, $now ),
			'plugins' => $this->classify_transient_cache( $plugin_t, $now ),
			'themes'  => $this->classify_transient_cache( $theme_t, $now ),
		);

		$core_updates   = $this->extract_core_updates( $core_t, $wp_version );
		$plugin_updates = $this->extract_plugin_updates( $plugin_t, $wp_version );
		$theme_updates  = $this->extract_theme_updates( $theme_t, $wp_version );

		$blocked_count = 0;
		foreach ( array_merge( $core_updates, $plugin_updates, $theme_updates ) as $u ) {
			if ( ! empty( $u['blocked'] ) ) {
				++$blocked_count;
			}
		}

		return array(
			'read_only' => true,
			'note'      => 'Read-only cached update report; no outbound update checks or package installations were performed.',
			'cache'     => $cache,
			'counts'    => array(
				'core'    => count( $core_updates ),
				'plugins' => count( $plugin_updates ),
				'themes'  => count( $theme_updates ),
				'total'   => count( $core_updates ) + count( $plugin_updates ) + count( $theme_updates ),
				'blocked' => $blocked_count,
			),
			'core'      => $core_updates,
			'plugins'   => $plugin_updates,
			'themes'    => $theme_updates,
		);
	}

	/**
	 * Classifies an update transient as fresh, stale, or missing.
	 *
	 * @param mixed $transient Transient value.
	 * @param int   $now       Current Unix timestamp.
	 * @return array<string, mixed>
	 */
	private function classify_transient_cache( $transient, int $now ): array {
		if ( ! is_object( $transient ) || ! isset( $transient->last_checked ) ) {
			return array(
				'status'       => 'missing',
				'last_checked' => null,
			);
		}
		$last_checked = (int) $transient->last_checked;
		$is_stale     = ( $last_checked <= 0 ) || ( ( $now - $last_checked ) > self::UPDATE_CACHE_STALE_SECONDS );

		return array(
			'status'       => $is_stale ? 'stale' : 'fresh',
			'last_checked' => $last_checked > 0 ? gmdate( 'Y-m-d H:i:s', $last_checked ) : null,
		);
	}

	/**
	 * Extracts pending WordPress core updates from the cached `update_core` transient.
	 *
	 * @param mixed  $core_t     Cached transient.
	 * @param string $wp_version Current WordPress version.
	 * @return array<int, array<string, mixed>>
	 */
	private function extract_core_updates( $core_t, string $wp_version ): array {
		if ( ! is_object( $core_t ) || empty( $core_t->updates ) || ! is_array( $core_t->updates ) ) {
			return array();
		}

		$items = array();
		foreach ( $core_t->updates as $upd ) {
			if ( ! is_object( $upd ) ) {
				continue;
			}
			$response = isset( $upd->response ) ? (string) $upd->response : '';
			if ( 'latest' === $response || '' === $response ) {
				continue;
			}
			$new_version  = isset( $upd->version ) ? (string) $upd->version : ( isset( $upd->current ) ? (string) $upd->current : '' );
			$requires_php = isset( $upd->php_version ) ? (string) $upd->php_version : '';
			$php_ok       = '' === $requires_php || version_compare( PHP_VERSION, $requires_php, '>=' );
			$items[]      = array(
				'current_version' => $wp_version,
				'new_version'     => $new_version,
				'response'        => $response,
				'requires_php'    => $requires_php,
				'php_compatible'  => $php_ok,
				'blocked'         => ! $php_ok,
				'blocker_reason'  => $php_ok ? '' : sprintf( 'Requires PHP %s+ (running %s).', $requires_php, PHP_VERSION ),
			);
			if ( count( $items ) >= self::MAX_UPDATE_ITEMS ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Extracts pending plugin updates from the cached `update_plugins` transient without filesystem paths.
	 *
	 * @param mixed  $plugin_t   Cached transient.
	 * @param string $wp_version Current WordPress version.
	 * @return array<int, array<string, mixed>>
	 */
	private function extract_plugin_updates( $plugin_t, string $wp_version ): array {
		if ( ! is_object( $plugin_t ) || empty( $plugin_t->response ) || ! is_array( $plugin_t->response ) ) {
			return array();
		}

		if ( ! function_exists( 'get_plugins' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = function_exists( 'get_plugins' ) ? get_plugins() : array();

		$items = array();
		foreach ( $plugin_t->response as $plugin_file => $upd ) {
			if ( ! is_object( $upd ) ) {
				continue;
			}
			$slug         = isset( $upd->slug ) ? sanitize_key( (string) $upd->slug ) : sanitize_key( dirname( (string) $plugin_file ) );
			$meta         = isset( $installed[ $plugin_file ] ) && is_array( $installed[ $plugin_file ] ) ? $installed[ $plugin_file ] : array();
			$name         = isset( $meta['Name'] ) ? (string) $meta['Name'] : $slug;
			$current_ver  = isset( $meta['Version'] ) ? (string) $meta['Version'] : '';
			$new_ver      = isset( $upd->new_version ) ? (string) $upd->new_version : '';
			$requires_wp  = isset( $upd->requires ) ? (string) $upd->requires : '';
			$requires_php = isset( $upd->requires_php ) ? (string) $upd->requires_php : '';

			$wp_ok  = '' === $requires_wp || version_compare( $wp_version, $requires_wp, '>=' );
			$php_ok = '' === $requires_php || version_compare( PHP_VERSION, $requires_php, '>=' );
			$reason = $this->format_compat_blocker( $wp_ok, $requires_wp, $wp_version, $php_ok, $requires_php );

			$items[] = array(
				'slug'            => $slug,
				'name'            => $name,
				'current_version' => $current_ver,
				'new_version'     => $new_ver,
				'requires_wp'     => $requires_wp,
				'requires_php'    => $requires_php,
				'wp_compatible'   => $wp_ok,
				'php_compatible'  => $php_ok,
				'blocked'         => ! $wp_ok || ! $php_ok,
				'blocker_reason'  => $reason,
			);
			if ( count( $items ) >= self::MAX_UPDATE_ITEMS ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Extracts pending theme updates from the cached `update_themes` transient.
	 *
	 * @param mixed  $theme_t    Cached transient.
	 * @param string $wp_version Current WordPress version.
	 * @return array<int, array<string, mixed>>
	 */
	private function extract_theme_updates( $theme_t, string $wp_version ): array {
		if ( ! is_object( $theme_t ) || empty( $theme_t->response ) || ! is_array( $theme_t->response ) ) {
			return array();
		}

		$themes = function_exists( 'wp_get_themes' ) ? wp_get_themes() : array();
		$items  = array();

		foreach ( $theme_t->response as $stylesheet => $upd ) {
			if ( ! is_array( $upd ) && ! is_object( $upd ) ) {
				continue;
			}
			$upd_arr      = (array) $upd;
			$theme_obj    = isset( $themes[ $stylesheet ] ) && $themes[ $stylesheet ] instanceof \WP_Theme ? $themes[ $stylesheet ] : null;
			$name         = $theme_obj ? (string) $theme_obj->get( 'Name' ) : (string) $stylesheet;
			$current_ver  = $theme_obj ? (string) $theme_obj->get( 'Version' ) : '';
			$new_ver      = isset( $upd_arr['new_version'] ) ? (string) $upd_arr['new_version'] : '';
			$requires_wp  = isset( $upd_arr['requires'] ) ? (string) $upd_arr['requires'] : '';
			$requires_php = isset( $upd_arr['requires_php'] ) ? (string) $upd_arr['requires_php'] : '';

			$wp_ok  = '' === $requires_wp || version_compare( $wp_version, $requires_wp, '>=' );
			$php_ok = '' === $requires_php || version_compare( PHP_VERSION, $requires_php, '>=' );
			$reason = $this->format_compat_blocker( $wp_ok, $requires_wp, $wp_version, $php_ok, $requires_php );

			$items[] = array(
				'slug'            => sanitize_key( (string) $stylesheet ),
				'name'            => $name,
				'current_version' => $current_ver,
				'new_version'     => $new_ver,
				'requires_wp'     => $requires_wp,
				'requires_php'    => $requires_php,
				'wp_compatible'   => $wp_ok,
				'php_compatible'  => $php_ok,
				'blocked'         => ! $wp_ok || ! $php_ok,
				'blocker_reason'  => $reason,
			);
			if ( count( $items ) >= self::MAX_UPDATE_ITEMS ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Formats a concise WP/PHP compatibility blocker string.
	 *
	 * @param bool   $wp_ok        Whether WP version satisfies requirement.
	 * @param string $requires_wp  Required WP version.
	 * @param string $wp_version   Current WP version.
	 * @param bool   $php_ok       Whether PHP version satisfies requirement.
	 * @param string $requires_php Required PHP version.
	 * @return string
	 */
	private function format_compat_blocker( bool $wp_ok, string $requires_wp, string $wp_version, bool $php_ok, string $requires_php ): string {
		$reasons = array();
		if ( ! $wp_ok ) {
			$reasons[] = sprintf( 'Requires WordPress %s+ (running %s)', $requires_wp, $wp_version );
		}
		if ( ! $php_ok ) {
			$reasons[] = sprintf( 'Requires PHP %s+ (running %s)', $requires_php, PHP_VERSION );
		}
		return implode( '; ', $reasons );
	}

	/**
	 * Executes `wab/update-site-identity` (FR-022).
	 *
	 * Only updates `blogname` and/or `blogdescription`; rejects empty/whitespace-only titles.
	 * Marked explicitly `not_reversible` in audit logs.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_site_identity( $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to update site identity.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$args     = is_array( $input ) ? $input : array();
		$has_name = array_key_exists( 'blogname', $args );
		$has_desc = array_key_exists( 'blogdescription', $args );

		if ( ! $has_name && ! $has_desc ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Provide blogname and/or blogdescription to update.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$new_name = null;
		if ( $has_name ) {
			$new_name = trim( sanitize_text_field( (string) $args['blogname'] ) );
			if ( '' === $new_name ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Site title (blogname) cannot be empty or whitespace-only.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
		}

		$new_desc = null;
		if ( $has_desc ) {
			$new_desc = sanitize_text_field( (string) $args['blogdescription'] );
		}

		$before = array(
			'blogname'        => (string) get_option( 'blogname', '' ),
			'blogdescription' => (string) get_option( 'blogdescription', '' ),
		);

		$updated = array();
		if ( null !== $new_name ) {
			update_option( 'blogname', $new_name );
			$updated[] = 'blogname';
		}
		if ( null !== $new_desc ) {
			update_option( 'blogdescription', $new_desc );
			$updated[] = 'blogdescription';
		}

		$after = array(
			'blogname'        => (string) get_option( 'blogname', '' ),
			'blogdescription' => (string) get_option( 'blogdescription', '' ),
		);

		return array(
			'updated'      => $updated,
			'reversible'   => 'not_reversible',
			'before'       => $before,
			'after'        => $after,
		);
	}

	/**
	 * Executes `wab/list-patterns` (FR-024) using native `WP_Block_Patterns_Registry`.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>
	 */
	public function exec_list_patterns( $input = array() ): array {
		$args     = is_array( $input ) ? $input : array();
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;
		$category = isset( $args['category'] ) ? sanitize_key( (string) $args['category'] ) : '';
		$search   = isset( $args['search'] ) ? strtolower( sanitize_text_field( (string) $args['search'] ) ) : '';

		if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
			return array(
				'available'   => false,
				'items'       => array(),
				'total'       => 0,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => 1,
			);
		}

		$all_patterns = \WP_Block_Patterns_Registry::get_instance()->get_all_registered();
		$filtered     = array();

		if ( is_array( $all_patterns ) ) {
			foreach ( $all_patterns as $p ) {
				if ( ! is_array( $p ) || empty( $p['name'] ) ) {
					continue;
				}
				if ( $this->is_template_part_pattern( $p ) ) {
					continue;
				}

				$name       = (string) $p['name'];
				$title      = isset( $p['title'] ) ? (string) $p['title'] : $name;
				$desc       = isset( $p['description'] ) ? (string) $p['description'] : '';
				$categories = isset( $p['categories'] ) && is_array( $p['categories'] )
					? array_values( array_map( 'strval', $p['categories'] ) )
					: array();
				$keywords   = isset( $p['keywords'] ) && is_array( $p['keywords'] )
					? array_values( array_map( 'strval', $p['keywords'] ) )
					: array();

				if ( '' !== $category && ! in_array( $category, $categories, true ) ) {
					continue;
				}
				if ( '' !== $search ) {
					$hay = strtolower( $name . ' ' . $title . ' ' . $desc . ' ' . implode( ' ', $keywords ) );
					if ( false === strpos( $hay, $search ) ) {
						continue;
					}
				}

				$filtered[] = array(
					'name'        => $name,
					'title'       => $title,
					'description' => $desc,
					'categories'  => $categories,
					'keywords'    => $keywords,
					'inserter'    => ! isset( $p['inserter'] ) || (bool) $p['inserter'],
				);
			}
		}

		$total       = count( $filtered );
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		$offset      = ( $page - 1 ) * $per_page;
		$slice       = array_slice( $filtered, $offset, $per_page );

		return array(
			'available'   => true,
			'items'       => $slice,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $total_pages,
		);
	}

	/**
	 * Executes `wab/insert-pattern` (FR-024) into an existing page or a new draft page.
	 *
	 * Marked explicitly `not_reversible` in audit logs.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_insert_pattern( $input ) {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit pages.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$args         = is_array( $input ) ? $input : array();
		$pattern_name = isset( $args['pattern_name'] ) ? trim( sanitize_text_field( (string) $args['pattern_name'] ) ) : '';
		if ( '' === $pattern_name ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A registered pattern_name is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
			return new \WP_Error( 'wab_patterns_unavailable', __( 'WP_Block_Patterns_Registry is unavailable.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}

		$registry = \WP_Block_Patterns_Registry::get_instance();
		if ( ! $registry->is_registered( $pattern_name ) ) {
			return new \WP_Error( 'wab_pattern_not_found', __( 'Requested block pattern is not registered.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
		}

		$pattern = $registry->get_registered( $pattern_name );
		if ( ! is_array( $pattern ) || $this->is_template_part_pattern( $pattern ) ) {
			return new \WP_Error( 'wab_pattern_not_found', __( 'Requested block pattern is not eligible for insertion.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
		}

		$pattern_content = wp_kses_post( (string) ( $pattern['content'] ?? '' ) );
		$page_id         = isset( $args['page_id'] ) ? absint( $args['page_id'] ) : 0;

		if ( $page_id > 0 ) {
			$raw_since = isset( $args['if_unmodified_since'] ) ? trim( (string) $args['if_unmodified_since'] ) : '';
			if ( '' === $raw_since ) {
				return new \WP_Error( 'ability_invalid_input', __( 'if_unmodified_since is required when updating an existing page.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			$expected_gmt = $this->parse_utc_timestamp( $raw_since );
			if ( null === $expected_gmt ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Malformed if_unmodified_since timestamp.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			$page = get_post( $page_id );
			if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
				return new \WP_Error( 'wab_not_found', __( 'Target page not found.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
			}

			if ( ! current_user_can( 'edit_post', $page->ID ) ) {
				return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit this page.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
			}

			$current_gmt = (string) $page->post_modified_gmt;
			if ( $current_gmt !== $expected_gmt ) {
				return new \WP_Error(
					'wab_conflict',
					__( 'Page was modified since if_unmodified_since timestamp.', 'wp-ai-bridge' ),
					array(
						'status'                => 409,
						'current_modified_gmt'  => $current_gmt,
						'expected_modified_gmt' => $expected_gmt,
					)
				);
			}

			$position    = isset( $args['position'] ) && in_array( $args['position'], array( 'append', 'prepend', 'replace' ), true )
				? (string) $args['position']
				: 'append';
			$existing    = (string) $page->post_content;
			$new_content = $pattern_content;
			if ( 'append' === $position && '' !== $existing ) {
				$new_content = $existing . "\n\n" . $pattern_content;
			} elseif ( 'prepend' === $position && '' !== $existing ) {
				$new_content = $pattern_content . "\n\n" . $existing;
			}

			$res = wp_update_post(
				wp_slash(
					array(
						'ID'           => $page->ID,
						'post_content' => $new_content,
					)
				),
				true
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$updated_post = get_post( $page->ID );
			return array(
				'action'       => 'updated',
				'id'           => (int) $page->ID,
				'post_type'    => 'page',
				'status'       => $updated_post instanceof \WP_Post ? (string) $updated_post->post_status : (string) $page->post_status,
				'modified_gmt' => $updated_post instanceof \WP_Post ? (string) $updated_post->post_modified_gmt : $current_gmt,
				'pattern_name' => $pattern_name,
				'reversible'   => 'not_reversible',
			);
		}

		// Create a new draft page containing the selected pattern.
		$raw_title  = isset( $args['title'] ) ? trim( sanitize_text_field( (string) $args['title'] ) ) : '';
		$page_title = '' !== $raw_title
			? $raw_title
			: sanitize_text_field( (string) ( $pattern['title'] ?? 'Pattern Draft' ) );
		if ( '' === $page_title ) {
			$page_title = 'Pattern Draft';
		}

		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => $page_title,
					'post_content' => $pattern_content,
				)
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		$new_post = get_post( (int) $new_id );
		return array(
			'action'       => 'created',
			'id'           => (int) $new_id,
			'post_type'    => 'page',
			'status'       => 'draft',
			'modified_gmt' => $new_post instanceof \WP_Post ? (string) $new_post->post_modified_gmt : '',
			'pattern_name' => $pattern_name,
			'reversible'   => 'not_reversible',
		);
	}

	/**
	 * Determines whether a registered pattern entry is a template part or unrelated block-type entry.
	 *
	 * @param array<string, mixed> $pattern Registered pattern definition.
	 * @return bool
	 */
	private function is_template_part_pattern( array $pattern ): bool {
		if ( ! empty( $pattern['templateTypes'] ) ) {
			return true;
		}
		$name = isset( $pattern['name'] ) ? (string) $pattern['name'] : '';
		return 0 === strpos( $name, 'core/template-part' ) || false !== strpos( $name, 'template-part' );
	}

	/**
	 * Parses a UTC timestamp string into canonical `Y-m-d H:i:s` at second precision.
	 *
	 * @param string $raw Raw timestamp input.
	 * @return ?string
	 */
	private function parse_utc_timestamp( string $raw ): ?string {
		return Content_Tools::normalize_utc_timestamp( $raw );
	}

	/**
	 * Verifies audit schema version (`wab_db_version` === `1.1.0`) and required snapshot/rollback columns read-only.
	 *
	 * @param string $table_name   Audit table name.
	 * @param bool   $table_exists Whether table exists.
	 * @return array<string, string>
	 */
	private function check_audit_schema_integrity( string $table_name, bool $table_exists ): array {
		if ( ! $table_exists ) {
			return array(
				'id'          => 'audit_schema',
				'label'       => 'Audit Schema & Columns',
				'category'    => 'security',
				'status'      => 'warn',
				'detail'      => 'Audit log table is missing; schema version 1.1.0 cannot be verified.',
				'remediation' => 'Reactivate WP AI Bridge to install audit log schema 1.1.0.',
			);
		}

		global $wpdb;
		$installed_ver = (string) get_option( Audit_Log::OPTION_DB_VERSION, '' );
		$columns       = $wpdb->get_col( "SHOW COLUMNS FROM {$table_name}", 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns       = is_array( $columns ) ? $columns : array();
		$required_cols = array( 'before_snapshot', 'after_snapshot', 'rolled_back_by' );
		$missing_cols  = array_values( array_diff( $required_cols, $columns ) );

		$ver_ok = ( Audit_Log::DB_VERSION === $installed_ver );
		if ( $ver_ok && empty( $missing_cols ) ) {
			return array(
				'id'          => 'audit_schema',
				'label'       => 'Audit Schema & Columns',
				'category'    => 'security',
				'status'      => 'ok',
				'detail'      => sprintf( 'Audit log schema %s verified (before_snapshot, after_snapshot, rolled_back_by present).', Audit_Log::DB_VERSION ),
				'remediation' => '',
			);
		}

		$issues = array();
		if ( ! $ver_ok ) {
			$issues[] = sprintf( 'wab_db_version is "%s" (expected %s)', '' !== $installed_ver ? $installed_ver : 'unset', Audit_Log::DB_VERSION );
		}
		if ( ! empty( $missing_cols ) ) {
			$issues[] = 'missing columns: ' . implode( ', ', $missing_cols );
		}

		return array(
			'id'          => 'audit_schema',
			'label'       => 'Audit Schema & Columns',
			'category'    => 'security',
			'status'      => 'warn',
			'detail'      => 'Audit schema check failed: ' . implode( '; ', $issues ) . '.',
			'remediation' => 'Deactivate and reactivate WP AI Bridge to run the Audit_Log schema upgrade.',
		);
	}

	/**
	 * Verifies daily audit log pruning cron (`wab_prune_audit_log`) is scheduled without mutating cron state.
	 *
	 * @return array<string, string>
	 */
	private function check_audit_cron_integrity(): array {
		$next_ts   = wp_next_scheduled( Audit_Log::CRON_HOOK );
		$retention = $this->audit_log->get_retention_days();

		if ( false === $next_ts ) {
			return array(
				'id'          => 'audit_cron',
				'label'       => 'Audit Pruning Cron',
				'category'    => 'wordpress',
				'status'      => 'warn',
				'detail'      => sprintf( 'Audit pruning cron hook (%s) is not scheduled.', Audit_Log::CRON_HOOK ),
				'remediation' => 'Deactivate and reactivate WP AI Bridge to restore daily audit log pruning.',
			);
		}

		return array(
			'id'          => 'audit_cron',
			'label'       => 'Audit Pruning Cron',
			'category'    => 'wordpress',
			'status'      => 'ok',
			'detail'      => sprintf( 'Hook %s scheduled (next UTC run: %s; retention: %d day(s)).', Audit_Log::CRON_HOOK, gmdate( 'Y-m-d H:i:s', (int) $next_ts ), $retention ),
			'remediation' => '',
		);
	}

	/**
	 * Checks MCP REST endpoint registration and HTTP transport readiness read-only.
	 *
	 * @return array{http_enabled: bool, check: array<string, string>}
	 */
	private function check_mcp_transport_readiness(): array {
		$http_enabled = $this->transport
			? $this->transport->is_enabled()
			: ( '1' === (string) get_option( 'wab_http_enabled', '0' ) );

		$expected_route   = '/' . HTTP_Transport::REST_NAMESPACE . HTTP_Transport::REST_ROUTE;
		$route_registered = false;
		if ( function_exists( 'rest_get_server' ) ) {
			$server = rest_get_server();
			if ( is_object( $server ) && method_exists( $server, 'get_routes' ) ) {
				$routes           = $server->get_routes();
				$route_registered = is_array( $routes ) && isset( $routes[ $expected_route ] );
			}
		}

		if ( $http_enabled && ! $route_registered ) {
			return array(
				'http_enabled' => true,
				'check'        => array(
					'id'          => 'mcp_transport',
					'label'       => 'MCP Transport & REST Route',
					'category'    => 'security',
					'status'      => 'warn',
					'detail'      => sprintf( 'HTTP transport is enabled, but REST route %s is not registered.', $expected_route ),
					'remediation' => 'Verify WP AI Bridge HTTP_Transport initialization and flush rewrite rules if needed.',
				),
			);
		}

		if ( $http_enabled ) {
			return array(
				'http_enabled' => true,
				'check'        => array(
					'id'          => 'mcp_transport',
					'label'       => 'MCP Transport & REST Route',
					'category'    => 'security',
					'status'      => 'ok',
					'detail'      => sprintf( 'HTTP transport enabled; REST route %s is registered.', $expected_route ),
					'remediation' => '',
				),
			);
		}

		return array(
			'http_enabled' => false,
			'check'        => array(
				'id'          => 'mcp_transport',
				'label'       => 'MCP Transport & REST Route',
				'category'    => 'security',
				'status'      => 'info',
				'detail'      => sprintf(
					'HTTP transport disabled (STDIO/disabled mode); REST route %s is %s.',
					$expected_route,
					$route_registered ? 'registered' : 'not registered'
				),
				'remediation' => '',
			),
		);
	}

	/**
	 * Counts tagged AI Application Passwords strictly read-only without exposing UUIDs, hashes, or tokens.
	 *
	 * @return array{usable: int, orphaned: int}
	 */
	private function collect_credential_readiness_counts(): array {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return array( 'usable' => 0, 'orphaned' => 0 );
		}

		$user_ids = get_users(
			array(
				'meta_key' => Auth::USER_META_UUIDS,
				'fields'   => 'ID',
			)
		);

		$usable   = 0;
		$orphaned = 0;
		foreach ( $user_ids as $uid ) {
			$tagged = get_user_meta( (int) $uid, Auth::USER_META_UUIDS, true );
			if ( ! is_array( $tagged ) || empty( $tagged ) ) {
				continue;
			}
			$wp_uuids = array();
			foreach ( \WP_Application_Passwords::get_user_application_passwords( (int) $uid ) as $item ) {
				if ( ! empty( $item['uuid'] ) ) {
					$wp_uuids[ (string) $item['uuid'] ] = true;
				}
			}
			foreach ( array_keys( $tagged ) as $uuid ) {
				if ( isset( $wp_uuids[ (string) $uuid ] ) ) {
					++$usable;
				} else {
					++$orphaned;
				}
			}
		}

		return array( 'usable' => $usable, 'orphaned' => $orphaned );
	}

	/**
	 * Builds non-secret AI credential readiness diagnostic check.
	 *
	 * @param array{usable: int, orphaned: int} $counts       Credential counts.
	 * @param bool                              $http_enabled Whether HTTP transport is enabled.
	 * @return array<string, string>
	 */
	private function build_credential_readiness_check( array $counts, bool $http_enabled ): array {
		$usable = (int) $counts['usable'];

		if ( $http_enabled && 0 === $usable ) {
			return array(
				'id'          => 'ai_credentials',
				'label'       => 'AI Application Passwords',
				'category'    => 'security',
				'status'      => 'warn',
				'detail'      => 'HTTP MCP transport is enabled, but 0 usable tagged AI Application Passwords exist.',
				'remediation' => 'Create a tagged AI Application Password in Connections & Auth to authenticate HTTP MCP clients.',
			);
		}

		if ( 0 === $usable ) {
			return array(
				'id'          => 'ai_credentials',
				'label'       => 'AI Application Passwords',
				'category'    => 'security',
				'status'      => 'info',
				'detail'      => '0 usable tagged AI Application Passwords configured (not required while HTTP transport is disabled).',
				'remediation' => '',
			);
		}

		return array(
			'id'          => 'ai_credentials',
			'label'       => 'AI Application Passwords',
			'category'    => 'security',
			'status'      => 'ok',
			'detail'      => sprintf( '%d usable tagged AI Application Password(s) configured.', $usable ),
			'remediation' => '',
		);
	}

	/**
	 * Checks registered vs exposed MCP tool counts read-only.
	 *
	 * @param bool $http_enabled Whether HTTP transport is enabled.
	 * @param int  $usable_creds Usable tagged AI credentials count.
	 * @return array<string, string>
	 */
	private function check_tool_exposure_readiness( bool $http_enabled, int $usable_creds ): array {
		$abilities   = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array();
		$abilities   = is_array( $abilities ) ? $abilities : array();
		$total_count = 0;
		$exposed_cnt = 0;

		if ( $this->registry ) {
			foreach ( $abilities as $ability ) {
				if ( ! $ability instanceof \WP_Ability ) {
					continue;
				}
				++$total_count;
				if ( $this->registry->is_exposed( $ability ) ) {
					++$exposed_cnt;
				}
			}
		} else {
			$exposed_map = get_option( Tool_Registry::OPTION_EXPOSED_TOOLS, array() );
			$total_count = count( $abilities );
			$exposed_cnt = is_array( $exposed_map ) ? count( array_filter( $exposed_map ) ) : 0;
		}

		if ( 0 === $exposed_cnt && ( $http_enabled || $usable_creds > 0 ) ) {
			return array(
				'id'          => 'tool_exposure',
				'label'       => 'MCP Tool Exposure',
				'category'    => 'security',
				'status'      => 'info',
				'detail'      => sprintf( '0 of %d registered MCP tool(s) currently exposed (all tools closed).', $total_count ),
				'remediation' => 'Enable required tools explicitly in Tools & Permissions when ready for AI clients.',
			);
		}

		return array(
			'id'          => 'tool_exposure',
			'label'       => 'MCP Tool Exposure',
			'category'    => 'security',
			'status'      => 'ok',
			'detail'      => sprintf( '%d of %d registered MCP tool(s) currently exposed.', $exposed_cnt, $total_count ),
			'remediation' => '',
		);
	}

	/**
	 * Reports runtime integration compatibility via Integration_Manager without duplicate detection logic.
	 *
	 * @return array<string, string>
	 */
	private function check_integrations_compatibility(): array {
		if ( ! $this->integrations ) {
			$legacy = $this->detect_active_integrations();
			$active = array_keys( array_filter( $legacy ) );
			return array(
				'id'          => 'integrations',
				'label'       => 'Detected Ecosystem Integrations',
				'category'    => 'integrations',
				'status'      => 'info',
				'detail'      => empty( $active ) ? 'None detected.' : implode( ', ', $active ),
				'remediation' => '',
			);
		}

		$active_compat   = array();
		$active_incompat = array();
		$inactive_count  = 0;

		foreach ( $this->integrations->get_all() as $adapter ) {
			$status = $adapter->get_status();
			$name   = (string) ( $status['name'] ?? $adapter->get_name() );
			$ver    = isset( $status['version'] ) && '' !== (string) $status['version'] ? ' v' . (string) $status['version'] : '';

			if ( ! empty( $status['active'] ) && ! empty( $status['compatible'] ) ) {
				$active_compat[] = $name . $ver;
			} elseif ( ! empty( $status['active'] ) ) {
				$active_incompat[] = $name . $ver;
			} else {
				++$inactive_count;
			}
		}

		if ( ! empty( $active_incompat ) ) {
			$detail = sprintf(
				'Active & incompatible: %s. Active & compatible: %s. Inactive: %d.',
				implode( ', ', $active_incompat ),
				empty( $active_compat ) ? 'none' : implode( ', ', $active_compat ),
				$inactive_count
			);
			return array(
				'id'          => 'integrations',
				'label'       => 'Detected Ecosystem Integrations',
				'category'    => 'integrations',
				'status'      => 'warn',
				'detail'      => $detail,
				'remediation' => 'Update incompatible optional plugins to supported versions or leave their integration tools disabled.',
			);
		}

		$detail = empty( $active_compat )
			? sprintf( 'None active (%d optional integration(s) inactive).', $inactive_count )
			: sprintf( 'Active & compatible: %s (%d inactive).', implode( ', ', $active_compat ), $inactive_count );

		return array(
			'id'          => 'integrations',
			'label'       => 'Detected Ecosystem Integrations',
			'category'    => 'integrations',
			'status'      => 'info',
			'detail'      => $detail,
			'remediation' => '',
		);
	}

	/**
	 * Detects active third-party WordPress ecosystem integrations.
	 *
	 * @return array<string, bool>
	 */
	private function detect_active_integrations(): array {
		return array(
			'woocommerce' => class_exists( 'WooCommerce' ),
			'yoast_seo'   => defined( 'WPSEO_VERSION' ),
			'rank_math'   => defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ),
			'elementor'   => defined( 'ELEMENTOR_VERSION' ) || did_action( 'elementor/loaded' ) > 0,
			'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
		);
	}
}
