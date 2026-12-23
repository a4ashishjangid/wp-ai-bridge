<?php
/**
 * Uninstall handler for WP AI Bridge (D-023, D-024, F-23).
 *
 * Default behavior preserves `{$wpdb->prefix}wab_audit_log` audit tables and history while
 * removing plugin options, WAB-managed `_wab_ai_app_uuids` credentials, transients, and cron.
 * Audit tables are dropped only when explicit destructive opt-in is verified.
 *
 * @package WAB
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Checks whether explicit destructive audit-table deletion opt-in is active for the current site.
 *
 * @return bool
 */
function wab_uninstall_should_delete_audit_data(): bool {
	if ( defined( 'WAB_UNINSTALL_DELETE_ALL_DATA' ) && true === WAB_UNINSTALL_DELETE_ALL_DATA ) {
		return true;
	}
	return '1' === (string) get_option( 'wab_delete_data_on_uninstall', '0' );
}

/**
 * Cleans options, transients, cron, and optionally the audit table for the current site.
 *
 * @param bool $delete_audit_table Whether verified destructive opt-in allows dropping `wab_audit_log`.
 * @return void
 */
function wab_uninstall_cleanup_site( bool $delete_audit_table ): void {
	global $wpdb;

	$timestamp = wp_next_scheduled( 'wab_prune_audit_log' );
	while ( false !== $timestamp ) {
		wp_unschedule_event( $timestamp, 'wab_prune_audit_log' );
		$timestamp = wp_next_scheduled( 'wab_prune_audit_log' );
	}

	$options = array(
		'wab_http_enabled',
		'wab_paused',
		'wab_read_only',
		'wab_exposed_tools',
		'wab_rate_limit_uuid',
		'wab_rate_limit_ip',
		'wab_audit_retention_days',
		'wab_admins',
		'wab_post_types',
		'wab_allow_custom_css',
		'wab_allow_http_app_passwords',
		'wab_db_version',
		'wab_delete_data_on_uninstall',
	);
	foreach ( $options as $opt ) {
		delete_option( $opt );
	}

	$like_rl          = $wpdb->esc_like( '_transient_wab_rl_' ) . '%';
	$like_rl_timeout  = $wpdb->esc_like( '_transient_timeout_wab_rl_' ) . '%';
	$like_diag        = $wpdb->esc_like( '_transient_wab_diag_' ) . '%';
	$like_diag_to     = $wpdb->esc_like( '_transient_timeout_wab_diag_' ) . '%';
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$like_rl,
			$like_rl_timeout,
			$like_diag,
			$like_diag_to
		)
	);

	delete_site_transient( 'wab_github_release_cache' );

	if ( $delete_audit_table ) {
		$table = $wpdb->prefix . 'wab_audit_log';
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}

/**
 * Revokes only Application Passwords explicitly managed by WP AI Bridge (`_wab_ai_app_uuids`)
 * and removes `_wab_ai_app_uuids` user metadata without touching unrelated Application Passwords.
 *
 * @return void
 */
function wab_uninstall_cleanup_credentials(): void {
	$user_ids = get_users(
		array(
			'blog_id'  => 0,
			'meta_key' => '_wab_ai_app_uuids',
			'fields'   => 'ID',
		)
	);

	foreach ( $user_ids as $raw_uid ) {
		$uid    = (int) $raw_uid;
		$tagged = get_user_meta( $uid, '_wab_ai_app_uuids', true );
		if ( is_array( $tagged ) && class_exists( '\WP_Application_Passwords' ) ) {
			foreach ( $tagged as $uuid => $entry ) {
				$clean_uuid = is_string( $uuid ) ? trim( $uuid ) : '';
				if ( '' !== $clean_uuid ) {
					\WP_Application_Passwords::delete_application_password( $uid, $clean_uuid );
				}
			}
		}
		delete_user_meta( $uid, '_wab_ai_app_uuids' );
	}
}

if ( is_multisite() && function_exists( 'get_sites' ) ) {
	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		try {
			wab_uninstall_cleanup_site( wab_uninstall_should_delete_audit_data() );
		} finally {
			restore_current_blog();
		}
	}
	wab_uninstall_cleanup_credentials();
} else {
	wab_uninstall_cleanup_site( wab_uninstall_should_delete_audit_data() );
	wab_uninstall_cleanup_credentials();
}
