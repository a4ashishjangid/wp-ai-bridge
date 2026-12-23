<?php
/**
 * Plugin Name: WP AI Bridge
 * Plugin URI:  https://github.com/a4ashishjangid/wp-ai-bridge/
 * Description: Connect AI. Control WordPress. Standalone WordPress AI Integration & MCP Framework.
 * Version: 0.0.1
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Author: Aashish Kumar Jangid
 * Author URI: https://github.com/a4ashishjangid
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-ai-bridge
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WAB_VERSION', '0.0.1' );
define( 'WAB_PLUGIN_FILE', __FILE__ );
define( 'WAB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WAB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WAB_MIN_WP', '6.9' );
define( 'WAB_MIN_PHP', '7.4' );

/**
 * Checks whether the current runtime satisfies minimum PHP and WordPress Abilities API requirements.
 *
 * @return bool
 */
function wab_requirements_met(): bool {
	if ( version_compare( PHP_VERSION, WAB_MIN_PHP, '<' ) ) {
		return false;
	}
	if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_get_abilities' ) ) {
		return false;
	}
	return true;
}

/**
 * Displays an admin notice when runtime requirements are not met.
 *
 * @return void
 */
function wab_requirements_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	if ( version_compare( PHP_VERSION, WAB_MIN_PHP, '<' ) ) {
		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: 1: Required PHP version, 2: Current PHP version */
			esc_html__( 'WP AI Bridge requires PHP %1$s or newer (running %2$s).', 'wp-ai-bridge' ),
			esc_html( WAB_MIN_PHP ),
			esc_html( PHP_VERSION )
		);
		echo '</p></div>';
		return;
	}
	if ( ! function_exists( 'wp_register_ability' ) ) {
		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: %s: Required WordPress version */
			esc_html__( 'WP AI Bridge requires WordPress %s or newer (WordPress Abilities API).', 'wp-ai-bridge' ),
			esc_html( WAB_MIN_WP )
		);
		echo '</p></div>';
	}
}

/**
 * Initializes default options, audit schema, and pruning cron for the current site.
 *
 * @return void
 */
function wab_activate_site(): void {
	$defaults = array(
		'wab_http_enabled'         => '1',
		'wab_paused'               => '0',
		'wab_read_only'            => '0',
		'wab_exposed_tools'        => array(),
		'wab_rate_limit_uuid'      => '60',
		'wab_rate_limit_ip'        => '30',
		'wab_audit_retention_days' => '30',
		'wab_admins'               => array(),
		'wab_post_types'           => array(),
	);
	foreach ( $defaults as $key => $value ) {
		if ( false === get_option( $key, false ) ) {
			add_option( $key, $value, '', false );
		}
	}

	require_once WAB_PLUGIN_DIR . 'includes/class-audit-log.php';
	$audit_log = new Audit_Log();
	$audit_log->install_schema();
	$audit_log->ensure_cron_scheduled();
}

/**
 * Unschedules daily pruning cron for the current site; preserves settings and audit data.
 *
 * @return void
 */
function wab_deactivate_site(): void {
	require_once WAB_PLUGIN_DIR . 'includes/class-audit-log.php';
	$audit_log = new Audit_Log();
	$audit_log->unschedule_cron();
}

/**
 * Activation hook: supports both single-site/per-site and Multisite network-wide activation (SEC-015, F-23).
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 * @return void
 */
function wab_activate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide && function_exists( 'get_sites' ) ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				wab_activate_site();
			} finally {
				restore_current_blog();
			}
		}
		return;
	}

	wab_activate_site();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\wab_activate' );

/**
 * Deactivation hook: unschedules daily pruning cron per-site or network-wide; preserves settings and audit data.
 *
 * @param bool $network_wide Whether the plugin is being network-deactivated.
 * @return void
 */
function wab_deactivate( bool $network_wide = false ): void {
	if ( is_multisite() && $network_wide && function_exists( 'get_sites' ) ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				wab_deactivate_site();
			} finally {
				restore_current_blog();
			}
		}
		return;
	}

	wab_deactivate_site();
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\wab_deactivate' );

/**
 * Initializes newly created Multisite subsites when WP AI Bridge is network-activated (SEC-015).
 *
 * @param \WP_Site $new_site Newly initialized site object.
 * @return void
 */
function wab_on_initialize_site( \WP_Site $new_site ): void {
	if ( ! is_multisite() || ! function_exists( 'is_plugin_active_for_network' ) ) {
		return;
	}
	if ( ! is_plugin_active_for_network( plugin_basename( WAB_PLUGIN_FILE ) ) ) {
		return;
	}
	switch_to_blog( (int) $new_site->blog_id );
	try {
		wab_activate_site();
	} finally {
		restore_current_blog();
	}
}
add_action( 'wp_initialize_site', __NAMESPACE__ . '\\wab_on_initialize_site', 10, 1 );

/**
 * Unschedules pruning cron when an individual Multisite subsite is deleted while preserving its audit table archive (D-024).
 *
 * @param \WP_Site $old_site Deleted site object.
 * @return void
 */
function wab_on_uninitialize_site( \WP_Site $old_site ): void {
	if ( ! is_multisite() ) {
		return;
	}
	switch_to_blog( (int) $old_site->blog_id );
	try {
		wab_deactivate_site();
	} finally {
		restore_current_blog();
	}
}
add_action( 'wp_uninitialize_site', __NAMESPACE__ . '\\wab_on_uninitialize_site', 10, 1 );

/**
 * Initializes WP AI Bridge once WordPress plugins are loaded.
 *
 * @return void
 */
function wab_bootstrap(): void {
	if ( ! wab_requirements_met() ) {
		add_action( 'admin_notices', __NAMESPACE__ . '\\wab_requirements_notice' );
		return;
	}

	require_once WAB_PLUGIN_DIR . 'includes/class-audit-log.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-auth.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-execution-context.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-permission-engine.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-tool-registry.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-content-tools.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-operational-tools.php';
	require_once WAB_PLUGIN_DIR . 'includes/interface-integration.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-integration-manager.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-theme-css-tools.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-seo-tools.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-elementor-tools.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-rollback-engine.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-mcp-server.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-http-transport.php';
	require_once WAB_PLUGIN_DIR . 'includes/class-github-updater.php';

	$audit_log   = new Audit_Log();
	$audit_log->maybe_install_schema();
	$audit_log->init();
	$audit_log->ensure_cron_scheduled();

	$auth          = new Auth();
	$permissions   = new Permission_Engine( $auth, $audit_log );
	$registry      = new Tool_Registry();
	$content_tools     = new Content_Tools( $permissions, $audit_log );
	$integrations      = new Integration_Manager();
	$integrations->register_defaults();
	$theme_css_tools   = new Theme_CSS_Tools( $permissions, $audit_log, $integrations );
	$seo_tools         = new SEO_Tools( $permissions, $audit_log, $integrations );
	$elementor_tools   = new Elementor_Tools( $permissions, $audit_log, $integrations );
	$rollback_engine   = new Rollback_Engine( $permissions, $audit_log, $auth );
	$server            = new MCP_Server( $registry, $permissions, $audit_log, $auth );
	$transport         = new HTTP_Transport( $server, $permissions, $auth, $audit_log );
	$operational_tools = new Operational_Tools( $permissions, $audit_log, $integrations, $auth, $transport, $registry );

	$auth->init();
	$permissions->init();
	$registry->init();
	$content_tools->init();
	$operational_tools->init();
	$theme_css_tools->init();
	$seo_tools->init();
	$elementor_tools->init();
	$rollback_engine->init();
	$transport->init();

	$updater = new GitHub_Updater();
	$updater->init();

	if ( is_admin() ) {
		require_once WAB_PLUGIN_DIR . 'includes/class-admin.php';
		$admin = new Admin( $registry, $server, $transport, $auth, $permissions, $audit_log, $rollback_engine, $operational_tools, $integrations );
		$admin->init();
	}

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once WAB_PLUGIN_DIR . 'includes/class-cli-command.php';
		$cli = new CLI_Command( $server, $registry, $permissions, $audit_log, $auth, $transport, $operational_tools, $integrations );
		if ( class_exists( __NAMESPACE__ . '\\CLI_Namespace' ) ) {
			\WP_CLI::add_command( 'wab', __NAMESPACE__ . '\\CLI_Namespace' );
		}
		\WP_CLI::add_command( 'wab status', array( $cli, 'status' ) );
		\WP_CLI::add_command( 'wab diagnose', array( $cli, 'diagnose' ) );
		\WP_CLI::add_command( 'wab integrations', array( $cli, 'integrations' ) );
		\WP_CLI::add_command( 'wab tools', array( $cli, 'tools' ) );
		\WP_CLI::add_command( 'wab logs', array( $cli, 'logs' ) );
		\WP_CLI::add_command( 'wab pause', array( $cli, 'pause' ) );
		\WP_CLI::add_command( 'wab resume', array( $cli, 'resume' ) );
		\WP_CLI::add_command( 'wab mcp serve', array( $cli, 'mcp_serve' ) );
	}
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\wab_bootstrap' );

/**
 * Loads plugin translations at `init` for standalone distributions (NFR-012).
 *
 * @return void
 */
function wab_load_textdomain(): void {
	load_plugin_textdomain( 'wp-ai-bridge', false, dirname( plugin_basename( WAB_PLUGIN_FILE ) ) . '/languages' );
}
add_action( 'init', __NAMESPACE__ . '\\wab_load_textdomain' );
