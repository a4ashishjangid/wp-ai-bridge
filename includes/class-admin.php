<?php
/**
 * Batch 1 Admin UI for WP AI Bridge.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the WordPress-native admin shell for Batch 1 (Overview, MCP Server, Basic Diagnostics).
 */
class Admin {

	const MENU_SLUG          = 'wp-ai-bridge';
	const OPTION_WAB_ADMINS  = 'wab_admins';

	/**
	 * @var Tool_Registry
	 */
	private $registry;

	/**
	 * @var MCP_Server
	 */
	private $server;

	/**
	 * @var HTTP_Transport
	 */
	private $transport;

	/**
	 * @var ?Auth
	 */
	private $auth;

	/**
	 * @var ?Permission_Engine
	 */
	private $permissions;

	/**
	 * @var ?Audit_Log
	 */
	private $audit_log;

	/**
	 * @var ?Rollback_Engine
	 */
	private $rollback_engine;

	/**
	 * @var ?Operational_Tools
	 */
	private $operational_tools;

	/**
	 * @var ?Integration_Manager
	 */
	private $integrations;

	/**
	 * Constructor.
	 *
	 * @param Tool_Registry        $registry          Tool registry.
	 * @param MCP_Server           $server            MCP server.
	 * @param HTTP_Transport       $transport         HTTP transport.
	 * @param ?Auth                $auth              Auth manager.
	 * @param ?Permission_Engine   $permissions       Permission engine.
	 * @param ?Audit_Log           $audit_log         Audit log.
	 * @param ?Rollback_Engine     $rollback_engine   Rollback engine.
	 * @param ?Operational_Tools   $operational_tools Operational tools.
	 * @param ?Integration_Manager $integrations      Integration manager.
	 */
	public function __construct(
		Tool_Registry $registry,
		MCP_Server $server,
		HTTP_Transport $transport,
		?Auth $auth = null,
		?Permission_Engine $permissions = null,
		?Audit_Log $audit_log = null,
		?Rollback_Engine $rollback_engine = null,
		?Operational_Tools $operational_tools = null,
		?Integration_Manager $integrations = null
	) {
		$this->registry          = $registry;
		$this->server            = $server;
		$this->transport         = $transport;
		$this->auth              = $auth;
		$this->permissions       = $permissions;
		$this->audit_log         = $audit_log;
		$this->rollback_engine   = $rollback_engine;
		$this->operational_tools = $operational_tools;
		$this->integrations      = $integrations;
	}

	/**
	 * Hooks admin menu, assets, and form handlers.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_head', array( $this, 'render_menu_icon_styles' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'in_admin_header', array( $this, 'suppress_third_party_notices' ), 999 );
		add_action( 'admin_post_wab_toggle_http', array( $this, 'handle_toggle_http' ) );
		add_action( 'admin_post_wab_create_credential', array( $this, 'handle_create_credential' ) );
		add_action( 'admin_post_wab_revoke_credential', array( $this, 'handle_revoke_credential' ) );
		add_action( 'admin_post_wab_bulk_revoke_credentials', array( $this, 'handle_bulk_revoke_credentials' ) );
		add_action( 'admin_post_wab_save_tools', array( $this, 'handle_save_tools' ) );
		add_action( 'admin_post_wab_save_cpts', array( $this, 'handle_save_cpts' ) );
		add_action( 'admin_post_wab_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_wab_toggle_safety', array( $this, 'handle_toggle_safety' ) );
		add_action( 'admin_post_wab_rollback_change', array( $this, 'handle_rollback_change' ) );
		add_action( 'admin_post_wab_bulk_rollback', array( $this, 'handle_bulk_rollback' ) );
		add_action( 'wp_ajax_wab_get_change_diff', array( $this, 'handle_ajax_get_diff' ) );
		add_action( 'wp_ajax_wab_run_diagnostics', array( $this, 'handle_ajax_run_diagnostics' ) );
	}

	/**
	 * Returns effective WAB_ADMINS / wab_admins visibility allowlist (D-014).
	 *
	 * @return array{locked: bool, ids: array<int, int>}
	 */
	public function get_effective_admin_allowlist(): array {
		if ( defined( 'WAB_ADMINS' ) ) {
			$raw = WAB_ADMINS;
			if ( is_array( $raw ) ) {
				$ids = array_map( 'absint', $raw );
			} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
				$ids = array_map( 'absint', explode( ',', $raw ) );
			} else {
				$ids = array();
			}
			return array(
				'locked' => true,
				'ids'    => array_values( array_unique( array_filter( $ids ) ) ),
			);
		}

		$opt = get_option( self::OPTION_WAB_ADMINS, array() );
		$ids = is_array( $opt ) ? array_map( 'absint', $opt ) : array();
		$valid = array();
		foreach ( array_unique( array_filter( $ids ) ) as $uid ) {
			$user = get_user_by( 'id', $uid );
			if ( $user instanceof \WP_User && user_can( $user, 'manage_options' ) ) {
				$valid[] = $uid;
			}
		}

		return array(
			'locked' => false,
			'ids'    => $valid,
		);
	}

	/**
	 * Checks whether the given (or current) user is authorized to view/manage WAB Admin UI (SEC-014, D-014).
	 *
	 * `manage_options` is always mandatory; empty effective allowlist allows all `manage_options` users.
	 *
	 * @param int $user_id Optional user ID (defaults to current user).
	 * @return bool
	 */
	public function is_admin_visible( int $user_id = 0 ): bool {
		$uid = $user_id > 0 ? $user_id : get_current_user_id();
		if ( $uid <= 0 || ! user_can( $uid, 'manage_options' ) ) {
			return false;
		}
		$effective = $this->get_effective_admin_allowlist();
		if ( empty( $effective['ids'] ) ) {
			return true;
		}
		return in_array( $uid, $effective['ids'], true );
	}

	/**
	 * Registers top-level AI Bridge admin page for visible administrators only.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		if ( ! $this->is_admin_visible() ) {
			return;
		}
		add_menu_page(
			__( 'WP AI Bridge', 'wp-ai-bridge' ),
			__( 'AI Bridge', 'wp-ai-bridge' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			WAB_PLUGIN_URL . 'assets/admin/wab-menu-icon.png',
			59
		);
	}

	/**
	 * Renders global admin sidebar menu icon sizing for WP AI Bridge.
	 *
	 * @return void
	 */
	public function render_menu_icon_styles(): void {
		if ( ! $this->is_admin_visible() ) {
			return;
		}
		?>
		<style>
			#adminmenu .toplevel_page_<?php echo esc_attr( self::MENU_SLUG ); ?> .wp-menu-image img {
				width: 24px;
				height: 24px;
				padding: 5px 0 0;
				object-fit: contain;
				filter: brightness(0) invert(1);
				opacity: 0.8;
			}
			#adminmenu .toplevel_page_<?php echo esc_attr( self::MENU_SLUG ); ?>:hover .wp-menu-image img,
			#adminmenu .toplevel_page_<?php echo esc_attr( self::MENU_SLUG ); ?>.current .wp-menu-image img,
			#adminmenu .toplevel_page_<?php echo esc_attr( self::MENU_SLUG ); ?>.wp-has-current-submenu .wp-menu-image img {
				opacity: 1;
			}
		</style>
		<?php
	}

	/**
	 * Suppresses third-party and core admin_notices strictly on WP AI Bridge's own screen.
	 *
	 * @return void
	 */
	public function suppress_third_party_notices(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'toplevel_page_' . self::MENU_SLUG !== $screen->id ) {
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'network_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
	}

	/**
	 * Enqueues admin CSS and JS strictly on WP AI Bridge screens (UI-001).
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'wab-admin',
			WAB_PLUGIN_URL . 'assets/admin/wab-admin.css',
			array(),
			WAB_VERSION
		);
		wp_enqueue_script(
			'wab-admin',
			WAB_PLUGIN_URL . 'assets/admin/wab-admin.js',
			array(),
			WAB_VERSION,
			true
		);
		wp_localize_script(
			'wab-admin',
			'wabAdminL10n',
			array(
				'copied'     => __( 'Copied to clipboard.', 'wp-ai-bridge' ),
				'copy'       => __( 'Copy', 'wp-ai-bridge' ),
				'copyFailed' => __( 'Copy failed. Please copy the command manually.', 'wp-ai-bridge' ),
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'diffError'   => __( 'Unable to load change diff.', 'wp-ai-bridge' ),
				'diffLoading' => __( 'Loading change diff...', 'wp-ai-bridge' ),
				'pageOf'      => __( 'Page %1$d of %2$d', 'wp-ai-bridge' ),
				'fieldLabel'  => __( 'Field', 'wp-ai-bridge' ),
				'beforeLbl'   => __( 'Before', 'wp-ai-bridge' ),
				'afterLbl'    => __( 'After', 'wp-ai-bridge' ),
				'diagLoading' => __( 'Checking diagnostics...', 'wp-ai-bridge' ),
				'diagError'   => __( 'Unable to refresh diagnostics.', 'wp-ai-bridge' ),
			)
		);
	}

	/**
	 * Handles toggling the HTTP MCP transport on/off (UI-002).
	 *
	 * @return void
	 */
	public function handle_toggle_http(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to manage WP AI Bridge settings.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_toggle_http' );

		$enabled = ! empty( $_POST['wab_http_enabled'] ) ? '1' : '0';
		update_option( 'wab_http_enabled', $enabled, false );
		$this->audit_admin_event( 'admin/toggle_http', 'option', 'wab_http_enabled', array( 'enabled' => '1' === $enabled ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => 'mcp-server',
					'wab_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles creating a dedicated AI Application Password (UI-003).
	 *
	 * Stores the one-time password briefly in a user-scoped transient so it renders once after redirect.
	 *
	 * @return void
	 */
	public function handle_create_credential(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to manage WP AI Bridge credentials.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_create_credential' );

		if ( ! $this->auth ) {
			wp_die( esc_html__( 'Auth module unavailable.', 'wp-ai-bridge' ), 500 );
		}

		$user_id = isset( $_POST['wab_user_id'] ) ? absint( $_POST['wab_user_id'] ) : 0;
		$label   = isset( $_POST['wab_label'] ) ? sanitize_text_field( wp_unslash( $_POST['wab_label'] ) ) : '';

		$created = $this->auth->create_credential( $user_id, $label );
		if ( is_wp_error( $created ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'      => self::MENU_SLUG,
						'tab'       => 'connections',
						'wab_error' => rawurlencode( $created->get_error_message() ),
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$this->audit_admin_event(
			'admin/create_credential',
			'credential',
			$created['masked'],
			array(
				'target_user_id' => $created['user_id'],
				'label'          => $created['label'],
				'masked_uuid'    => $created['masked'],
			)
		);

		$token = wp_generate_password( 16, false, false );
		set_transient(
			'wab_once_pw_' . get_current_user_id() . '_' . $token,
			array(
				'user_login' => $created['user_login'],
				'label'      => $created['label'],
				'masked'     => $created['masked'],
				'password'   => $created['password'],
			),
			60
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::MENU_SLUG,
					'tab'       => 'connections',
					'wab_once'  => $token,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles immediate revocation of a tagged AI Application Password (UI-003, SEC-002).
	 *
	 * @return void
	 */
	public function handle_revoke_credential(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to revoke WP AI Bridge credentials.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_revoke_credential' );

		if ( ! $this->auth ) {
			wp_die( esc_html__( 'Auth module unavailable.', 'wp-ai-bridge' ), 500 );
		}

		$user_id = isset( $_POST['wab_user_id'] ) ? absint( $_POST['wab_user_id'] ) : 0;
		$uuid    = isset( $_POST['wab_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['wab_uuid'] ) ) : '';

		$revoked_res = $this->auth->revoke_credential( $user_id, $uuid );
		if ( true !== $revoked_res || is_wp_error( $revoked_res ) ) {
			$err_code = is_wp_error( $revoked_res ) ? $revoked_res->get_error_code() : 'wab_revoke_failed';
			$err_msg  = is_wp_error( $revoked_res ) ? $revoked_res->get_error_message() : __( 'Failed to revoke credential.', 'wp-ai-bridge' );
			if ( $this->audit_log ) {
				$this->audit_log->record(
					array(
						'user_id'        => get_current_user_id(),
						'transport'      => 'admin',
						'tool_name'      => 'admin/revoke_credential',
						'operation_type' => 'governance',
						'target_type'    => 'credential',
						'target_id'      => $this->auth->mask_uuid( $uuid ),
						'status'         => 'failure',
						'error_code'     => $err_code,
						'summary'        => array(
							'target_user_id' => $user_id,
							'masked_uuid'    => $this->auth->mask_uuid( $uuid ),
						),
					)
				);
			}
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'      => self::MENU_SLUG,
						'tab'       => 'connections',
						'wab_error' => rawurlencode( $err_msg ),
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$this->audit_admin_event(
			'admin/revoke_credential',
			'credential',
			$this->auth->mask_uuid( $uuid ),
			array(
				'target_user_id' => $user_id,
				'masked_uuid'    => $this->auth->mask_uuid( $uuid ),
			)
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => 'connections',
					'wab_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles bulk revocation of selected AI Application Passwords.
	 *
	 * @return void
	 */
	public function handle_bulk_revoke_credentials(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to revoke WP AI Bridge credentials.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_bulk_revoke_credentials' );

		if ( ! $this->auth ) {
			wp_die( esc_html__( 'Auth module unavailable.', 'wp-ai-bridge' ), 500 );
		}

		$bulk_action = isset( $_POST['wab_bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['wab_bulk_action'] ) ) : '';
		$selected    = isset( $_POST['wab_bulk_creds'] ) && is_array( $_POST['wab_bulk_creds'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['wab_bulk_creds'] ) )
			: array();
		$paged       = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;

		$base = add_query_arg(
			array(
				'page'  => self::MENU_SLUG,
				'tab'   => 'connections',
				'paged' => $paged,
			),
			admin_url( 'admin.php' )
		);

		if ( 'revoke' !== $bulk_action || empty( $selected ) ) {
			wp_safe_redirect( add_query_arg( 'wab_error', rawurlencode( __( 'Select a bulk action and at least one credential.', 'wp-ai-bridge' ) ), $base ) );
			exit;
		}

		$revoked = 0;
		$failed  = 0;
		foreach ( $selected as $pair ) {
			$parts = explode( ':', (string) $pair, 2 );
			if ( 2 !== count( $parts ) ) {
				++$failed;
				continue;
			}
			$user_id = absint( $parts[0] );
			$uuid    = sanitize_text_field( $parts[1] );
			if ( $user_id <= 0 || '' === $uuid ) {
				++$failed;
				continue;
			}
			$rev_res = $this->auth->revoke_credential( $user_id, $uuid );
			if ( true === $rev_res && ! is_wp_error( $rev_res ) ) {
				++$revoked;
				$this->audit_admin_event(
					'admin/revoke_credential',
					'credential',
					$this->auth->mask_uuid( $uuid ),
					array(
						'target_user_id' => $user_id,
						'masked_uuid'    => $this->auth->mask_uuid( $uuid ),
						'bulk'           => true,
					)
				);
			} else {
				++$failed;
				if ( $this->audit_log ) {
					$this->audit_log->record(
						array(
							'user_id'        => get_current_user_id(),
							'transport'      => 'admin',
							'tool_name'      => 'admin/revoke_credential',
							'operation_type' => 'governance',
							'target_type'    => 'credential',
							'target_id'      => $this->auth->mask_uuid( $uuid ),
							'status'         => 'failure',
							'error_code'     => is_wp_error( $rev_res ) ? $rev_res->get_error_code() : 'wab_revoke_failed',
							'summary'        => array(
								'target_user_id' => $user_id,
								'masked_uuid'    => $this->auth->mask_uuid( $uuid ),
								'bulk'           => true,
							),
						)
					);
				}
			}
		}

		$redirect_args = array( 'wab_bulk_revoked' => (string) $revoked );
		if ( $failed > 0 && 0 === $revoked ) {
			$redirect_args = array(
				'wab_error' => rawurlencode( __( 'No selected credentials could be revoked.', 'wp-ai-bridge' ) ),
			);
		}
		wp_safe_redirect( add_query_arg( $redirect_args, $base ) );
		exit;
	}

	/**
	 * Handles saving third-party tool exposure allowlist (UI-005, FR-007).
	 *
	 * @return void
	 */
	public function handle_save_tools(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to manage WP AI Bridge tools.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_save_tools' );

		$submitted = isset( $_POST['wab_tools'] ) && is_array( $_POST['wab_tools'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['wab_tools'] ) )
			: array();

		$exposed = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( ! $ability instanceof \WP_Ability ) {
				continue;
			}
			$name            = $ability->get_name();
			$exposed[ $name ] = ! empty( $submitted[ $name ] );
		}

		update_option( Tool_Registry::OPTION_EXPOSED_TOOLS, $exposed, false );
		$this->audit_admin_event( 'admin/save_tools', 'option', Tool_Registry::OPTION_EXPOSED_TOOLS, array( 'enabled_count' => count( array_filter( $exposed ) ) ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => 'tools',
					'wab_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles saving Custom Post Type Access Matrix settings (FR-019, UI-008).
	 *
	 * @return void
	 */
	public function handle_save_cpts(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to manage WP AI Bridge CPT permissions.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_save_cpts' );

		$submitted = isset( $_POST['wab_post_types'] ) && is_array( $_POST['wab_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['wab_post_types'] ) )
			: array();

		$allowed_levels = array( 'none', 'read', 'edit' );
		$clean          = array();
		$custom_types   = get_post_types( array( '_builtin' => false ), 'names' );

		foreach ( $custom_types as $post_type ) {
			if ( in_array( $post_type, array( 'post', 'page' ), true ) ) {
				continue;
			}
			$level               = isset( $submitted[ $post_type ] ) ? $submitted[ $post_type ] : 'none';
			$clean[ $post_type ] = in_array( $level, $allowed_levels, true ) ? $level : 'none';
		}

		update_option( Permission_Engine::OPTION_POST_TYPES, $clean, false );
		$this->audit_admin_event(
			'admin/save_cpts',
			'option',
			Permission_Engine::OPTION_POST_TYPES,
			array(
				'configured_count' => count( $clean ),
				'post_types'       => $clean,
			)
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => 'tools',
					'wab_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles saving B2 Safety & Rate-Limit Settings (UI-004, SEC-010).
	 *
	 * @return void
	 */
	public function handle_save_settings(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to manage WP AI Bridge settings.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_save_settings' );

		$paused                   = ! empty( $_POST['wab_paused'] ) ? '1' : '0';
		$read_only                = ! empty( $_POST['wab_read_only'] ) ? '1' : '0';
		$allow_custom_css         = ! empty( $_POST['wab_allow_custom_css'] ) ? '1' : '0';
		$allow_http_app_passwords = ! empty( $_POST['wab_allow_http_app_passwords'] ) ? '1' : '0';
		$rl_uuid          = isset( $_POST['wab_rate_limit_uuid'] ) ? absint( $_POST['wab_rate_limit_uuid'] ) : Permission_Engine::DEFAULT_UUID_LIMIT;
		$rl_ip          = isset( $_POST['wab_rate_limit_ip'] ) ? absint( $_POST['wab_rate_limit_ip'] ) : Permission_Engine::DEFAULT_IP_LIMIT;
		$retention_days = isset( $_POST['wab_audit_retention_days'] ) ? absint( $_POST['wab_audit_retention_days'] ) : Audit_Log::DEFAULT_RETENTION;

		$rl_uuid        = max( 1, min( Permission_Engine::MAX_CONFIGURABLE_LIMIT, $rl_uuid > 0 ? $rl_uuid : Permission_Engine::DEFAULT_UUID_LIMIT ) );
		$rl_ip          = max( 1, min( Permission_Engine::MAX_CONFIGURABLE_LIMIT, $rl_ip > 0 ? $rl_ip : Permission_Engine::DEFAULT_IP_LIMIT ) );
		$retention_days = max( 1, min( 3650, $retention_days > 0 ? $retention_days : Audit_Log::DEFAULT_RETENTION ) );

		$effective = $this->get_effective_admin_allowlist();
		if ( ! $effective['locked'] ) {
			$submitted_admins = isset( $_POST['wab_admins'] ) && is_array( $_POST['wab_admins'] )
				? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['wab_admins'] ) ) ) ) )
				: array();

			$valid_admins = array();
			foreach ( $submitted_admins as $uid ) {
				$user = get_user_by( 'id', $uid );
				if ( $user instanceof \WP_User && user_can( $user, 'manage_options' ) ) {
					$valid_admins[] = $uid;
				}
			}

			if ( ! empty( $submitted_admins ) ) {
				if ( empty( $valid_admins ) ) {
					wp_safe_redirect(
						add_query_arg(
							array(
								'page'      => self::MENU_SLUG,
								'tab'       => 'settings',
								'wab_error' => rawurlencode( __( 'No valid administrator accounts were selected; allowlist was not updated.', 'wp-ai-bridge' ) ),
							),
							admin_url( 'admin.php' )
						)
					);
					exit;
				}
				if ( ! in_array( get_current_user_id(), $valid_admins, true ) ) {
					wp_safe_redirect(
						add_query_arg(
							array(
								'page'      => self::MENU_SLUG,
								'tab'       => 'settings',
								'wab_error' => rawurlencode( __( 'You cannot exclude your own administrator account from the WP AI Bridge allowlist.', 'wp-ai-bridge' ) ),
							),
							admin_url( 'admin.php' )
						)
					);
					exit;
				}
			}

			update_option( self::OPTION_WAB_ADMINS, $valid_admins, false );
		}

		update_option( 'wab_paused', $paused, false );
		update_option( 'wab_read_only', $read_only, false );
		update_option( Permission_Engine::OPTION_ALLOW_CUSTOM_CSS, $allow_custom_css, false );
		update_option( Auth::OPTION_ALLOW_HTTP_APP_PASSWORDS, $allow_http_app_passwords, false );
		update_option( 'wab_rate_limit_uuid', (string) $rl_uuid, false );
		update_option( 'wab_rate_limit_ip', (string) $rl_ip, false );
		update_option( Audit_Log::OPTION_RETENTION_DAYS, (string) $retention_days, false );

		$this->audit_admin_event(
			'admin/save_settings',
			'option',
			'wab_settings',
			array(
				'paused'                   => '1' === $paused,
				'read_only'                => '1' === $read_only,
				'allow_custom_css'         => '1' === $allow_custom_css,
				'allow_http_app_passwords' => '1' === $allow_http_app_passwords,
				'rl_uuid'                  => $rl_uuid,
				'rl_ip'                    => $rl_ip,
				'retention_days'           => $retention_days,
				'admins_locked'            => $effective['locked'],
			)
		);

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => 'settings',
					'wab_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles quick Pause / Read-Only toggles from the persistent status banner (UI-004).
	 *
	 * @return void
	 */
	public function handle_toggle_safety(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to manage WP AI Bridge safety controls.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_toggle_safety' );

		$mode  = isset( $_POST['wab_safety_mode'] ) ? sanitize_key( wp_unslash( $_POST['wab_safety_mode'] ) ) : '';
		$value = ! empty( $_POST['wab_safety_value'] ) ? '1' : '0';
		$tab   = isset( $_POST['wab_return_tab'] ) ? sanitize_key( wp_unslash( $_POST['wab_return_tab'] ) ) : 'overview';

		if ( 'paused' === $mode ) {
			update_option( 'wab_paused', $value, false );
			$this->audit_admin_event( 'admin/toggle_pause', 'option', 'wab_paused', array( 'paused' => '1' === $value ) );
		} elseif ( 'read_only' === $mode ) {
			update_option( 'wab_read_only', $value, false );
			$this->audit_admin_event( 'admin/toggle_read_only', 'option', 'wab_read_only', array( 'read_only' => '1' === $value ) );
		}

		$tabs = $this->tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'tab'         => $tab,
					'wab_updated' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles confirmed rollback submission from History & Rollback tab (UI-009, SEC-012, SEC-013).
	 *
	 * @return void
	 */
	public function handle_rollback_change(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to roll back WP AI Bridge changes.', 'wp-ai-bridge' ), 403 );
		}

		$audit_id = isset( $_POST['audit_id'] ) ? absint( wp_unslash( $_POST['audit_id'] ) ) : 0;
		check_admin_referer( 'wab_rollback_change_' . $audit_id );

		$paged = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;
		$base  = add_query_arg(
			array(
				'page'  => self::MENU_SLUG,
				'tab'   => 'rollback',
				'paged' => $paged,
			),
			admin_url( 'admin.php' )
		);

		if ( ! $this->rollback_engine || $audit_id <= 0 ) {
			wp_safe_redirect( add_query_arg( 'wab_error', rawurlencode( __( 'Invalid rollback request.', 'wp-ai-bridge' ) ), $base ) );
			exit;
		}

		$result = $this->rollback_engine->rollback_change( $audit_id, 'admin', get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'wab_error', rawurlencode( $result->get_error_message() ), $base ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'wab_rolled_back', (string) $audit_id, $base ) );
		exit;
	}

	/**
	 * Handles bulk rollback of selected eligible audit entries.
	 *
	 * @return void
	 */
	public function handle_bulk_rollback(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to roll back WP AI Bridge changes.', 'wp-ai-bridge' ), 403 );
		}
		check_admin_referer( 'wab_bulk_rollback' );

		$bulk_action = isset( $_POST['wab_bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['wab_bulk_action'] ) ) : '';
		$selected    = isset( $_POST['wab_bulk_audit_ids'] ) && is_array( $_POST['wab_bulk_audit_ids'] )
			? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['wab_bulk_audit_ids'] ) ) ) ) )
			: array();
		$paged       = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;

		$base = add_query_arg(
			array(
				'page'  => self::MENU_SLUG,
				'tab'   => 'rollback',
				'paged' => $paged,
			),
			admin_url( 'admin.php' )
		);

		if ( 'rollback' !== $bulk_action || empty( $selected ) || ! $this->rollback_engine ) {
			wp_safe_redirect( add_query_arg( 'wab_error', rawurlencode( __( 'Select a bulk action and at least one eligible change.', 'wp-ai-bridge' ) ), $base ) );
			exit;
		}

		$done   = 0;
		$errors = array();
		$uid    = get_current_user_id();
		foreach ( $selected as $aid ) {
			$res = $this->rollback_engine->rollback_change( $aid, 'admin', $uid );
			if ( is_wp_error( $res ) ) {
				$errors[] = '#' . $aid . ': ' . $res->get_error_message();
			} else {
				++$done;
			}
		}

		$redirect = $base;
		if ( $done > 0 ) {
			$redirect = add_query_arg( 'wab_bulk_rolled_back', (string) $done, $redirect );
		}
		if ( ! empty( $errors ) ) {
			$redirect = add_query_arg( 'wab_error', rawurlencode( implode( ' | ', array_slice( $errors, 0, 3 ) ) ), $redirect );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * AJAX handler for on-demand, allowlisted before/after diff inspection (UI-009).
	 *
	 * @return void
	 */
	public function handle_ajax_get_diff(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to inspect change diffs.', 'wp-ai-bridge' ) ),
				403
			);
		}

		check_ajax_referer( 'wab_get_change_diff', 'nonce' );

		$audit_id = isset( $_POST['audit_id'] ) ? absint( wp_unslash( $_POST['audit_id'] ) ) : 0;
		if ( ! $this->rollback_engine || $audit_id <= 0 ) {
			wp_send_json_error(
				array( 'message' => __( 'Invalid audit entry ID.', 'wp-ai-bridge' ) ),
				400
			);
		}

		$diff = $this->rollback_engine->get_safe_diff( $audit_id );
		if ( is_wp_error( $diff ) ) {
			wp_send_json_error(
				array( 'message' => $diff->get_error_message() ),
				400
			);
		}

		wp_send_json_success( $diff );
	}

	/**
	 * AJAX handler for refreshing read-only Diagnostics summary (UI-011).
	 *
	 * @return void
	 */
	public function handle_ajax_run_diagnostics(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to run WP AI Bridge diagnostics.', 'wp-ai-bridge' ) ),
				403
			);
		}

		check_ajax_referer( 'wab_run_diagnostics', 'nonce' );

		if ( ! $this->operational_tools ) {
			wp_send_json_error(
				array( 'message' => __( 'Operational diagnostics service is unavailable.', 'wp-ai-bridge' ) ),
				503
			);
		}

		$data         = $this->collect_diagnostics_data();
		$blocking_cnt = count( $data['blocking'] );
		$warn_cnt     = count( $data['warnings'] );
		$upd_total    = (int) ( $data['updates']['counts']['total'] ?? 0 );

		wp_send_json_success(
			array(
				'blocking_count' => $blocking_cnt,
				'warning_count'  => $warn_cnt,
				'updates_total'  => $upd_total,
				'summary_text'   => sprintf(
					/* translators: 1: blocking count, 2: warning count, 3: pending updates count */
					__( 'Diagnostics updated: %1$d blocking error(s), %2$d optional warning(s), %3$d cached pending update(s).', 'wp-ai-bridge' ),
					$blocking_cnt,
					$warn_cnt,
					$upd_total
				),
			)
		);
	}

	/**
	 * Returns Batch 1 + Batch 2 tabs.
	 *
	 * @return array<string, string>
	 */
	private function tabs(): array {
		return array(
			'overview'    => __( 'Overview', 'wp-ai-bridge' ),
			'mcp-server'  => __( 'MCP Server', 'wp-ai-bridge' ),
			'connections' => __( 'Connections & Auth', 'wp-ai-bridge' ),
			'tools'       => __( 'Tools & Permissions', 'wp-ai-bridge' ),
			'audit-logs'   => __( 'Activity & Audit Logs', 'wp-ai-bridge' ),
			'rollback'     => __( 'History & Rollback', 'wp-ai-bridge' ),
			'integrations' => __( 'Integrations', 'wp-ai-bridge' ),
			'settings'     => __( 'Settings', 'wp-ai-bridge' ),
			'diagnostics'  => __( 'Diagnostics', 'wp-ai-bridge' ),
		);
	}

	/**
	 * Renders the WP AI Bridge admin page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! $this->is_admin_visible() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'wp-ai-bridge' ), 403 );
		}

		$tabs         = $this->tabs();
		$current_tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $current_tab ] ) ) {
			$current_tab = 'overview';
		}
		$http_enabled = $this->transport->is_enabled();
		$is_paused    = $this->permissions && $this->permissions->is_paused();
		$is_read_only = $this->permissions && $this->permissions->is_read_only();

		$nav_groups = array(
			array( 'overview', 'mcp-server', 'connections' ),
			array( 'tools', 'integrations' ),
			array( 'audit-logs', 'rollback' ),
			array( 'diagnostics', 'settings' ),
		);
		?>
		<div class="wrap wab-wrap">
			<header class="wab-app-header">
				<div class="wab-brand">
					<img
						class="wab-brand-logo"
						src="<?php echo esc_url( WAB_PLUGIN_URL . 'assets/admin/wab-logo.png' ); ?>"
						alt="<?php esc_attr_e( 'WP AI Bridge — Connect AI. Control WordPress.', 'wp-ai-bridge' ); ?>"
					/>
					<h1 class="screen-reader-text"><?php esc_html_e( 'WP AI Bridge', 'wp-ai-bridge' ); ?></h1>
					<p class="screen-reader-text"><?php esc_html_e( 'Connect AI. Control WordPress.', 'wp-ai-bridge' ); ?></p>
					<span class="wab-version"><?php echo esc_html( 'v' . WAB_VERSION ); ?></span>
				</div>

				<div class="wab-header-actions">
					<?php if ( $is_paused ) : ?>
						<span class="wab-badge wab-badge--error wab-status-dot"><?php esc_html_e( 'AI Paused', 'wp-ai-bridge' ); ?></span>
					<?php elseif ( $is_read_only ) : ?>
						<span class="wab-badge wab-badge--warn wab-status-dot"><?php esc_html_e( 'Read-Only', 'wp-ai-bridge' ); ?></span>
					<?php elseif ( $http_enabled ) : ?>
						<span class="wab-badge wab-badge--ok wab-status-dot"><?php esc_html_e( 'Operational', 'wp-ai-bridge' ); ?></span>
					<?php else : ?>
						<span class="wab-badge wab-badge--info wab-status-dot"><?php esc_html_e( 'HTTP Disabled', 'wp-ai-bridge' ); ?></span>
					<?php endif; ?>

					<a class="wab-btn wab-btn--ghost wab-btn--sm" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'diagnostics' ), admin_url( 'admin.php' ) ) ); ?>">
						<?php esc_html_e( 'Diagnostics', 'wp-ai-bridge' ); ?>
					</a>

					<?php if ( $this->permissions ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-inline-form">
							<?php wp_nonce_field( 'wab_toggle_safety' ); ?>
							<input type="hidden" name="action" value="wab_toggle_safety" />
							<input type="hidden" name="wab_safety_mode" value="paused" />
							<input type="hidden" name="wab_safety_value" value="<?php echo $is_paused ? '0' : '1'; ?>" />
							<input type="hidden" name="wab_return_tab" value="<?php echo esc_attr( $current_tab ); ?>" />
							<?php if ( $is_paused ) : ?>
								<button type="submit" class="wab-btn wab-btn--primary wab-btn--sm" data-wab-confirm="<?php echo esc_attr__( 'Resume AI Access? Connected AI clients will be able to send requests again.', 'wp-ai-bridge' ); ?>">
									<?php esc_html_e( 'Resume AI', 'wp-ai-bridge' ); ?>
								</button>
							<?php else : ?>
								<button type="submit" class="wab-btn wab-btn--danger-outline wab-btn--sm" data-wab-confirm="<?php echo esc_attr__( 'Pause all AI MCP and REST requests immediately?', 'wp-ai-bridge' ); ?>">
									<?php esc_html_e( 'Emergency Pause', 'wp-ai-bridge' ); ?>
								</button>
							<?php endif; ?>
						</form>
					<?php endif; ?>
				</div>
			</header>

			<nav class="nav-tab-wrapper wab-top-nav" aria-label="<?php esc_attr_e( 'WP AI Bridge sections', 'wp-ai-bridge' ); ?>">
				<?php foreach ( $nav_groups as $group_index => $group_slugs ) : ?>
					<?php if ( $group_index > 0 ) : ?>
						<span class="wab-nav-divider" aria-hidden="true"></span>
					<?php endif; ?>
					<div class="wab-nav-group">
						<?php foreach ( $group_slugs as $slug ) : ?>
							<?php
							if ( ! isset( $tabs[ $slug ] ) ) {
								continue;
							}
							$url    = add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => $slug ), admin_url( 'admin.php' ) );
							$active = $slug === $current_tab ? ' nav-tab-active' : '';
							?>
							<a href="<?php echo esc_url( $url ); ?>" class="nav-tab<?php echo esc_attr( $active ); ?>"<?php echo $slug === $current_tab ? ' aria-current="page"' : ''; ?>>
								<?php echo esc_html( $tabs[ $slug ] ); ?>
							</a>
						<?php endforeach; ?>
					</div>
				<?php endforeach; ?>
			</nav>
			<hr class="wp-header-end" />

			<main class="wab-content">
				<?php $this->render_safety_banners( $current_tab ); ?>

				<?php if ( isset( $_GET['wab_updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success inline is-dismissible wab-notice"><p><?php esc_html_e( 'Settings saved.', 'wp-ai-bridge' ); ?></p></div>
				<?php endif; ?>

				<?php if ( isset( $_GET['wab_rolled_back'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success inline is-dismissible wab-notice"><p><?php echo esc_html( sprintf( __( 'Rollback completed for audit entry #%d.', 'wp-ai-bridge' ), absint( $_GET['wab_rolled_back'] ) ) ); ?></p></div>
				<?php endif; ?>

				<?php if ( isset( $_GET['wab_bulk_revoked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success inline is-dismissible wab-notice"><p><?php echo esc_html( sprintf( __( 'Revoked %d selected AI credential(s).', 'wp-ai-bridge' ), absint( $_GET['wab_bulk_revoked'] ) ) ); ?></p></div>
				<?php endif; ?>

				<?php if ( isset( $_GET['wab_bulk_rolled_back'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success inline is-dismissible wab-notice"><p><?php echo esc_html( sprintf( __( 'Rolled back %d selected change(s).', 'wp-ai-bridge' ), absint( $_GET['wab_bulk_rolled_back'] ) ) ); ?></p></div>
				<?php endif; ?>

				<?php if ( isset( $_GET['wab_error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-error inline is-dismissible wab-notice"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['wab_error'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p></div>
				<?php endif; ?>

				<?php
				if ( 'overview' === $current_tab ) {
					$this->render_overview( $http_enabled );
				} elseif ( 'mcp-server' === $current_tab ) {
					$this->render_mcp_server( $http_enabled );
				} elseif ( 'connections' === $current_tab ) {
					$this->render_connections();
				} elseif ( 'tools' === $current_tab ) {
					$this->render_tools();
				} elseif ( 'audit-logs' === $current_tab ) {
					$this->render_audit_logs();
				} elseif ( 'rollback' === $current_tab ) {
					$this->render_rollback_history();
				} elseif ( 'integrations' === $current_tab ) {
					$this->render_integrations();
				} elseif ( 'settings' === $current_tab ) {
					$this->render_settings();
				} else {
					$this->render_diagnostics( $http_enabled );
				}
				?>
			</main>

			<dialog id="wab-confirm-dialog" class="wab-dialog wab-dialog--confirm" aria-modal="true" aria-labelledby="wab-confirm-dialog-title">
				<div class="wab-dialog-header">
					<h3 id="wab-confirm-dialog-title"><?php esc_html_e( 'Confirm Action', 'wp-ai-bridge' ); ?></h3>
				</div>
				<p id="wab-confirm-dialog-message" class="wab-dialog-message"></p>
				<div class="wab-dialog-footer">
					<button type="button" class="button button-secondary" id="wab-confirm-dialog-cancel"><?php esc_html_e( 'Cancel', 'wp-ai-bridge' ); ?></button>
					<button type="button" class="button button-primary wab-btn--danger" id="wab-confirm-dialog-ok"><?php esc_html_e( 'Confirm', 'wp-ai-bridge' ); ?></button>
				</div>
			</dialog>
		</div>
		<?php
	}

	/**
	 * Renders a consistent page-level header inside a tab.
	 *
	 * @param string $title        Page title.
	 * @param string $description  Contextual description.
	 * @param string $actions_html Optional right-aligned actions HTML.
	 * @return void
	 */
	private function render_page_header( string $title, string $description, string $actions_html = '' ): void {
		?>
		<div class="wab-page-header">
			<div class="wab-page-header-text">
				<h2><?php echo esc_html( $title ); ?></h2>
				<?php if ( '' !== $description ) : ?>
					<p class="wab-page-description"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( '' !== $actions_html ) : ?>
				<div class="wab-page-actions">
					<?php echo $actions_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Resolves validated per-page limit from query args.
	 *
	 * @param int             $default Default limit.
	 * @param array<int, int> $allowed Allowed options.
	 * @return int
	 */
	private function resolve_per_page( int $default = 20, array $allowed = array( 20, 50, 100 ) ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$req = isset( $_GET['per_page'] ) ? absint( $_GET['per_page'] ) : $default;
		return in_array( $req, $allowed, true ) ? $req : $default;
	}

	/**
	 * Renders consistent server-side pagination and per-page controls.
	 *
	 * @param int             $page        Current 1-based page.
	 * @param int             $per_page    Items per page.
	 * @param int             $total       Total items.
	 * @param int             $total_pages Total pages.
	 * @param array<int, int> $options     Allowed per-page options.
	 * @return void
	 */
	private function render_pagination( int $page, int $per_page, int $total, int $total_pages, array $options = array( 20, 50, 100 ) ): void {
		$start = $total > 0 ? ( ( $page - 1 ) * $per_page ) + 1 : 0;
		$end   = min( $total, $page * $per_page );
		?>
		<div class="tablenav bottom wab-pagination">
			<div class="wab-pagination-info">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: start index, 2: end index, 3: total items */
						__( 'Showing %1$d–%2$d of %3$d', 'wp-ai-bridge' ),
						$start,
						$end,
						$total
					)
				);
				?>
			</div>
			<div class="wab-pagination-controls">
				<label class="wab-per-page-label">
					<span><?php esc_html_e( 'Per page', 'wp-ai-bridge' ); ?></span>
					<select class="wab-per-page-select" aria-label="<?php esc_attr_e( 'Items per page', 'wp-ai-bridge' ); ?>">
						<?php foreach ( $options as $opt ) : ?>
							<option value="<?php echo esc_url( add_query_arg( array( 'per_page' => $opt, 'paged' => 1 ) ) ); ?>" <?php selected( $per_page, $opt ); ?>>
								<?php echo (int) $opt; ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav-pages">
						<?php
						echo wp_kses_post(
							paginate_links(
								array(
									'base'      => add_query_arg( 'paged', '%#%' ),
									'format'    => '',
									'prev_text' => __( '&laquo; Prev', 'wp-ai-bridge' ),
									'next_text' => __( 'Next &raquo;', 'wp-ai-bridge' ),
									'mid_size'  => 1,
									'end_size'  => 1,
									'total'     => max( 1, $total_pages ),
									'current'   => $page,
								)
							)
						);
						?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders Batch 1 Overview tab showing actual system state only.
	 *
	 * @param bool $http_enabled Whether HTTP transport is enabled.
	 * @return void
	 */
	private function render_overview( bool $http_enabled ): void {
		$tools        = $this->registry->list_tools();
		$catalog      = $this->registry->list_catalog();
		$cred_count   = $this->auth ? count( $this->auth->list_credentials() ) : 0;
		$wp_cli_ready = $this->is_wp_cli_available();
		$is_paused    = $this->permissions && $this->permissions->is_paused();
		$is_read_only = $this->permissions && $this->permissions->is_read_only();
		$diag_data    = $this->collect_diagnostics_data();
		$blocking_cnt = count( $diag_data['blocking'] );
		$warn_cnt     = count( $diag_data['warnings'] );
		$upd_counts   = $diag_data['updates']['counts'] ?? array( 'total' => 0, 'blocked' => 0 );
		$audit_recent = $this->audit_log ? $this->audit_log->query_logs( array( 'page' => 1, 'per_page' => 5 ) ) : array( 'items' => array(), 'total' => 0 );

		$overview_actions = '<a class="button button-secondary" href="' . esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'tools' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Manage Tools', 'wp-ai-bridge' ) . '</a> '
			. '<a class="button button-primary" href="' . esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'connections' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Create Credential', 'wp-ai-bridge' ) . '</a>';
		$this->render_page_header(
			__( 'Operational Overview', 'wp-ai-bridge' ),
			__( 'Live status of MCP transports, tool governance, AI credentials, system diagnostics, and recent operations.', 'wp-ai-bridge' ),
			$overview_actions
		);
		?>
		<div class="wab-kpi-grid">
			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'MCP Server (HTTP)', 'wp-ai-bridge' ); ?></h3>
					<span class="wab-badge <?php echo $http_enabled ? 'wab-badge--ok' : 'wab-badge--warn'; ?>">
						<?php echo $http_enabled ? esc_html__( 'Enabled', 'wp-ai-bridge' ) : esc_html__( 'Disabled', 'wp-ai-bridge' ); ?>
					</span>
				</div>
				<div class="wab-kpi-value"><?php echo $http_enabled ? esc_html__( 'Ready', 'wp-ai-bridge' ) : esc_html__( 'Off', 'wp-ai-bridge' ); ?></div>
				<p class="description"><?php esc_html_e( 'Standalone JSON-RPC 2.0 endpoint over WordPress REST API. WP-CLI is not required.', 'wp-ai-bridge' ); ?></p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'mcp-server' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Configure MCP Server', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>

			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'Exposed Tools', 'wp-ai-bridge' ); ?></h3>
					<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Default-Closed', 'wp-ai-bridge' ); ?></span>
				</div>
				<div class="wab-kpi-value">
					<?php echo (int) count( $tools ); ?>
					<span class="wab-kpi-sub">/ <?php echo (int) count( $catalog ); ?></span>
				</div>
				<p class="description"><?php esc_html_e( 'MCP ability/abilities currently exposed. Third-party and B7+ tools remain closed unless enabled.', 'wp-ai-bridge' ); ?></p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'tools' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Manage Tools', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>

			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'AI Connections', 'wp-ai-bridge' ); ?></h3>
					<span class="wab-badge <?php echo $cred_count > 0 ? 'wab-badge--ok' : 'wab-badge--info'; ?>">
						<?php echo $cred_count > 0 ? esc_html__( 'Active', 'wp-ai-bridge' ) : esc_html__( 'None', 'wp-ai-bridge' ); ?>
					</span>
				</div>
				<div class="wab-kpi-value"><?php echo (int) $cred_count; ?></div>
				<p class="description"><?php esc_html_e( 'Dedicated UUID-tagged AI Application Password(s) active.', 'wp-ai-bridge' ); ?></p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'connections' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Manage Connections', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>

			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'Safety & Governance', 'wp-ai-bridge' ); ?></h3>
					<?php if ( $is_paused ) : ?>
						<span class="wab-badge wab-badge--error"><?php esc_html_e( 'Paused', 'wp-ai-bridge' ); ?></span>
					<?php elseif ( $is_read_only ) : ?>
						<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Read-Only Mode', 'wp-ai-bridge' ); ?></span>
					<?php else : ?>
						<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'Active', 'wp-ai-bridge' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="wab-kpi-value">
					<?php echo $is_paused ? esc_html__( 'Paused', 'wp-ai-bridge' ) : ( $is_read_only ? esc_html__( 'Read-Only', 'wp-ai-bridge' ) : esc_html__( 'Enforced', 'wp-ai-bridge' ) ); ?>
				</div>
				<p class="description"><?php esc_html_e( 'Pause, Read-Only Mode, rate limits, and admin visibility settings.', 'wp-ai-bridge' ); ?></p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'settings' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Safety Settings', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>
		</div>

		<div class="wab-cards">
			<div class="wab-card">
				<div class="wab-card-header">
					<h2><?php esc_html_e( 'STDIO Transport (Optional)', 'wp-ai-bridge' ); ?></h2>
					<?php if ( $wp_cli_ready ) : ?>
						<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'WP-CLI Detected', 'wp-ai-bridge' ); ?></span>
					<?php else : ?>
						<span class="wab-badge wab-badge--info"><?php esc_html_e( 'WP-CLI Not Detected', 'wp-ai-bridge' ); ?></span>
					<?php endif; ?>
				</div>
				<p class="description"><?php esc_html_e( 'Optional WP-CLI STDIO transport is available independently of HTTP. HTTP MCP works without WP-CLI.', 'wp-ai-bridge' ); ?></p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'mcp-server' ), admin_url( 'admin.php' ) ) . '#wab-stdio-panel' ); ?>"><?php esc_html_e( 'Configure STDIO', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>

			<div class="wab-card">
				<div class="wab-card-header">
					<h2><?php esc_html_e( 'Diagnostics Status', 'wp-ai-bridge' ); ?></h2>
					<?php if ( ! $diag_data['available'] ) : ?>
						<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Unavailable', 'wp-ai-bridge' ); ?></span>
					<?php elseif ( $blocking_cnt > 0 ) : ?>
						<span class="wab-badge wab-badge--error"><?php echo esc_html( sprintf( __( '%d Blocking Error(s)', 'wp-ai-bridge' ), $blocking_cnt ) ); ?></span>
					<?php elseif ( $warn_cnt > 0 ) : ?>
						<span class="wab-badge wab-badge--warn"><?php echo esc_html( sprintf( __( '%d Optional Warning(s)', 'wp-ai-bridge' ), $warn_cnt ) ); ?></span>
					<?php else : ?>
						<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'Healthy', 'wp-ai-bridge' ); ?></span>
					<?php endif; ?>
				</div>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: blocking errors count, 2: warnings count */
							__( '%1$d blocking error(s), %2$d optional warning(s). Zero outbound requests.', 'wp-ai-bridge' ),
							$blocking_cnt,
							$warn_cnt
						)
					);
					?>
				</p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'diagnostics' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'View Diagnostics', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>

			<div class="wab-card">
				<div class="wab-card-header">
					<h2><?php esc_html_e( 'Pending Updates (Cached)', 'wp-ai-bridge' ); ?></h2>
					<?php if ( ! empty( $upd_counts['blocked'] ) ) : ?>
						<span class="wab-badge wab-badge--warn"><?php echo esc_html( sprintf( __( '%d Blocked', 'wp-ai-bridge' ), (int) $upd_counts['blocked'] ) ); ?></span>
					<?php else : ?>
						<span class="wab-badge wab-badge--info"><?php echo esc_html( sprintf( __( '%d Pending', 'wp-ai-bridge' ), (int) ( $upd_counts['total'] ?? 0 ) ) ); ?></span>
					<?php endif; ?>
				</div>
				<p class="description"><?php esc_html_e( 'Read-only view from cached WordPress transients.', 'wp-ai-bridge' ); ?></p>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'diagnostics' ), admin_url( 'admin.php' ) ) . '#wab-updates-panel' ); ?>"><?php esc_html_e( 'View Updates', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>

			<div class="wab-card">
				<div class="wab-card-header">
					<h2><?php esc_html_e( 'Recent Activity', 'wp-ai-bridge' ); ?></h2>
					<span class="wab-badge wab-badge--info"><?php echo esc_html( sprintf( __( '%d Total', 'wp-ai-bridge' ), (int) ( $audit_recent['total'] ?? 0 ) ) ); ?></span>
				</div>
				<?php if ( ! empty( $audit_recent['items'] ) ) : ?>
					<ul class="wab-recent-list">
						<?php foreach ( $audit_recent['items'] as $ev ) : ?>
							<li>
								<code><?php echo esc_html( (string) ( $ev['tool_name'] ?? '' ) ); ?></code>
								<span class="wab-recent-meta"><?php echo esc_html( strtoupper( (string) ( $ev['transport'] ?? '' ) ) . ' · ' . (string) ( $ev['status'] ?? '' ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<div class="wab-empty-inline"><?php esc_html_e( 'No recent activity recorded yet.', 'wp-ai-bridge' ); ?></div>
				<?php endif; ?>
				<div class="wab-card-footer">
					<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'audit-logs' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'View Audit Logs', 'wp-ai-bridge' ); ?></a>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders Batch 1 MCP Server tab (UI-002).
	 *
	 * @param bool $http_enabled Whether HTTP transport is enabled.
	 * @return void
	 */
	private function render_mcp_server( bool $http_enabled ): void {
		$endpoint = $this->transport->endpoint_url();
		$this->render_page_header(
			__( 'MCP Server & Transports', 'wp-ai-bridge' ),
			__( 'Configure the standalone HTTP JSON-RPC 2.0 endpoint and optional WP-CLI STDIO transport.', 'wp-ai-bridge' )
		);
		?>
		<section class="wab-panel">
			<div class="wab-panel-header">
				<div>
					<h3><?php esc_html_e( 'HTTP MCP Transport', 'wp-ai-bridge' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Send MCP JSON-RPC 2.0 requests via HTTP POST using WordPress authentication.', 'wp-ai-bridge' ); ?></p>
				</div>
				<span class="wab-badge <?php echo $http_enabled ? 'wab-badge--ok' : 'wab-badge--warn'; ?>">
					<?php echo $http_enabled ? esc_html__( 'Enabled', 'wp-ai-bridge' ) : esc_html__( 'Disabled', 'wp-ai-bridge' ); ?>
				</span>
			</div>
			<div class="wab-panel-body">
				<div class="wab-field-group">
					<span class="wab-field-label"><?php esc_html_e( 'Endpoint URL', 'wp-ai-bridge' ); ?></span>
					<div class="wab-code-bar">
						<code id="wab-endpoint-url"><?php echo esc_html( $endpoint ); ?></code>
						<button type="button" class="button button-secondary wab-copy-btn" data-wab-copy="<?php echo esc_attr( $endpoint ); ?>">
							<?php esc_html_e( 'Copy', 'wp-ai-bridge' ); ?>
						</button>
						<span class="wab-live-region" aria-live="polite"></span>
					</div>
				</div>

				<div class="wab-field-group">
					<span class="wab-field-label"><?php esc_html_e( 'Protocol & Methods', 'wp-ai-bridge' ); ?></span>
					<div class="wab-pill-list">
						<code>JSON-RPC 2.0</code>
						<code><?php echo esc_html( MCP_Server::PROTOCOL_VERSION ); ?></code>
						<code>initialize</code>
						<code>ping</code>
						<code>server/discover</code>
						<code>tools/list</code>
						<code>tools/call</code>
					</div>
				</div>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-panel-form">
					<?php wp_nonce_field( 'wab_toggle_http' ); ?>
					<input type="hidden" name="action" value="wab_toggle_http" />
					<label class="wab-toggle-row" for="wab_http_enabled">
						<input type="checkbox" id="wab_http_enabled" name="wab_http_enabled" value="1" <?php checked( $http_enabled ); ?> />
						<span><?php esc_html_e( 'Enable HTTP MCP endpoint', 'wp-ai-bridge' ); ?></span>
					</label>
					<div class="wab-form-actions">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Transport Setting', 'wp-ai-bridge' ); ?></button>
					</div>
				</form>

				<div class="wab-howto">
					<h4><?php esc_html_e( 'How to Connect (HTTP MCP)', 'wp-ai-bridge' ); ?></h4>
					<ol class="wab-steps">
						<li><?php esc_html_e( 'Enable the HTTP MCP endpoint above and save your transport setting.', 'wp-ai-bridge' ); ?></li>
						<li>
							<?php
							printf(
								/* translators: %s: link to Connections & Auth tab */
								esc_html__( 'Create a dedicated UUID-tagged AI Application Password in %s (standard untagged Application Passwords are rejected).', 'wp-ai-bridge' ),
								'<a href="' . esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'connections' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Connections & Auth', 'wp-ai-bridge' ) . '</a>'
							);
							?>
						</li>
						<li><?php esc_html_e( 'Configure your MCP HTTP client with the Endpoint URL above, using HTTP Basic Auth (username + one-time AI password) or X-WAB-Authorization if your proxy strips Authorization headers.', 'wp-ai-bridge' ); ?></li>
						<li>
							<?php
							printf(
								/* translators: %s: link to Tools & Permissions tab */
								esc_html__( 'Send JSON-RPC 2.0 POST requests (e.g. initialize, tools/list, tools/call) and manage exposed abilities in %s.', 'wp-ai-bridge' ),
								'<a href="' . esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'tools' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Tools & Permissions', 'wp-ai-bridge' ) . '</a>'
							);
							?>
						</li>
					</ol>
				</div>
			</div>
		</section>

		<?php
		$wp_cli_ready    = $this->is_wp_cli_available();
		$eligible_users  = get_users(
			array(
				'role__in' => array( 'administrator', 'editor', 'author' ),
				'fields'   => array( 'ID', 'user_login', 'display_name' ),
				'orderby'  => 'user_login',
			)
		);
		$current_user    = wp_get_current_user();
		$selected_login  = ( $current_user instanceof \WP_User && $current_user->exists() && user_can( $current_user->ID, 'edit_posts' ) )
			? (string) $current_user->user_login
			: '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested_login = isset( $_GET['stdio_user'] ) ? sanitize_user( wp_unslash( $_GET['stdio_user'] ), true ) : '';
		$valid_logins    = array();
		foreach ( $eligible_users as $u ) {
			if ( user_can( (int) $u->ID, 'edit_posts' ) ) {
				$valid_logins[ (string) $u->user_login ] = $u;
			}
		}
		if ( '' !== $requested_login && isset( $valid_logins[ $requested_login ] ) ) {
			$selected_login = $requested_login;
		} elseif ( '' === $selected_login || ! isset( $valid_logins[ $selected_login ] ) ) {
			$first_login    = array_key_first( $valid_logins );
			$selected_login = null !== $first_login ? (string) $first_login : '';
		}

		$wp_abspath = rtrim( ABSPATH, '/\\' );
		$stdio_cmd  = '' !== $selected_login
			? self::format_stdio_command( $wp_abspath, $selected_login )
			: '';
		?>
		<section class="wab-panel" id="wab-stdio-panel">
			<div class="wab-panel-header">
				<div>
					<h3><?php esc_html_e( 'Optional STDIO Transport (WP-CLI)', 'wp-ai-bridge' ); ?></h3>
					<p class="description"><?php esc_html_e( 'WP-CLI STDIO is optional for local CLI clients. HTTP MCP works independently without WP-CLI.', 'wp-ai-bridge' ); ?></p>
				</div>
				<?php if ( $wp_cli_ready ) : ?>
					<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'WP-CLI Detected', 'wp-ai-bridge' ); ?></span>
				<?php else : ?>
					<span class="wab-badge wab-badge--info"><?php esc_html_e( 'WP-CLI Not Detected', 'wp-ai-bridge' ); ?></span>
				<?php endif; ?>
			</div>
			<div class="wab-panel-body">
				<div class="wab-field-group">
					<label class="wab-field-label" for="wab-stdio-user"><?php esc_html_e( 'Authorized STDIO User', 'wp-ai-bridge' ); ?></label>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wab-inline-form wab-inline-controls">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
						<input type="hidden" name="tab" value="mcp-server" />
						<select id="wab-stdio-user" name="stdio_user">
							<?php foreach ( $valid_logins as $login => $u ) : ?>
								<?php $opt_cmd = self::format_stdio_command( $wp_abspath, $login ); ?>
								<option value="<?php echo esc_attr( $login ); ?>" data-wab-cmd="<?php echo esc_attr( $opt_cmd ); ?>" <?php selected( $selected_login, $login ); ?>>
									<?php echo esc_html( sprintf( '%s (%s)', $u->display_name, $login ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php submit_button( __( 'Select User', 'wp-ai-bridge' ), 'secondary', '', false ); ?>
					</form>
					<p class="description"><?php esc_html_e( '--user is mandatory for STDIO. The selected user must have the required WordPress permissions (edit_posts minimum).', 'wp-ai-bridge' ); ?></p>
				</div>

				<div class="wab-field-group">
					<span class="wab-field-label"><?php esc_html_e( 'STDIO Serve Command', 'wp-ai-bridge' ); ?></span>
					<?php if ( '' !== $stdio_cmd ) : ?>
						<div class="wab-code-bar">
							<code id="wab-stdio-command"><?php echo esc_html( $stdio_cmd ); ?></code>
							<button type="button" id="wab-stdio-copy-btn" class="button button-secondary wab-copy-btn" data-wab-copy="<?php echo esc_attr( $stdio_cmd ); ?>">
								<?php esc_html_e( 'Copy', 'wp-ai-bridge' ); ?>
							</button>
							<span class="wab-live-region" aria-live="polite"></span>
						</div>
					<?php else : ?>
						<div class="wab-empty-inline"><?php esc_html_e( 'No eligible WordPress user with edit_posts capability was found.', 'wp-ai-bridge' ); ?></div>
					<?php endif; ?>
					<p class="description">
						<?php esc_html_e( 'Usage notes: WP-CLI is optional, HTTP MCP works without WP-CLI, STDIO requires WP-CLI, --user is mandatory, and the selected user must have the required WordPress permissions.', 'wp-ai-bridge' ); ?>
					</p>
				</div>

				<div class="wab-howto">
					<h4><?php esc_html_e( 'How to Connect (STDIO via WP-CLI)', 'wp-ai-bridge' ); ?></h4>
					<ol class="wab-steps">
						<li><?php esc_html_e( 'Confirm WP-CLI is installed and available on your server or local environment PATH.', 'wp-ai-bridge' ); ?></li>
						<li><?php esc_html_e( 'Select the WordPress user above (edit_posts capability minimum; STDIO does not use HTTP Application Passwords).', 'wp-ai-bridge' ); ?></li>
						<li><?php esc_html_e( 'Copy the generated STDIO Serve Command and add it as the command in your local MCP client (e.g. Claude Desktop, Cursor, or CLI runner).', 'wp-ai-bridge' ); ?></li>
						<li>
							<?php
							printf(
								/* translators: %s: link to Tools & Permissions tab */
								esc_html__( 'Your client communicates over STDIN/STDOUT using newline-delimited JSON-RPC 2.0 frames, while Pause, Read-Only, and %s rules remain enforced.', 'wp-ai-bridge' ),
								'<a href="' . esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'tools' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Tools & Permissions', 'wp-ai-bridge' ) . '</a>'
							);
							?>
						</li>
					</ol>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Formats a shell-safe WP-CLI STDIO serve command using OS-appropriate argument escaping.
	 *
	 * @param string $wp_path  WordPress root path.
	 * @param string $username WordPress user login.
	 * @return string
	 */
	public static function format_stdio_command( string $wp_path, string $username ): string {
		return sprintf(
			'wp --path=%s wab mcp serve --user=%s',
			escapeshellarg( $wp_path ),
			escapeshellarg( $username )
		);
	}

	/**
	 * Safely detects whether WP-CLI is available on PATH or running in WP-CLI context.
	 *
	 * @return bool
	 */
	private function is_wp_cli_available(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		$raw_path = getenv( 'PATH' );
		if ( ! is_string( $raw_path ) || '' === $raw_path ) {
			$raw_path = getenv( 'Path' );
		}
		if ( ! is_string( $raw_path ) || '' === $raw_path ) {
			return false;
		}
		$dirs       = explode( PATH_SEPARATOR, $raw_path );
		$candidates = ( DIRECTORY_SEPARATOR === '\\' )
			? array( 'wp.bat', 'wp.cmd', 'wp.phar', 'wp' )
			: array( 'wp', 'wp.phar' );

		foreach ( $dirs as $dir ) {
			$dir = trim( $dir, " \t\n\r\0\x0B\"" );
			if ( '' === $dir ) {
				continue;
			}
			foreach ( $candidates as $bin ) {
				if ( @is_file( $dir . DIRECTORY_SEPARATOR . $bin ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Renders persistent Pause / Read-Only status banners across all WAB tabs (UI-004).
	 *
	 * @param string $current_tab Current tab slug.
	 * @return void
	 */
	private function render_safety_banners( string $current_tab ): void {
		if ( ! $this->permissions ) {
			return;
		}
		if ( $this->permissions->is_paused() ) {
			?>
			<div class="notice notice-warning inline wab-safety-banner">
				<p>
					<strong><?php esc_html_e( 'AI Access is PAUSED.', 'wp-ai-bridge' ); ?></strong>
					<?php esc_html_e( 'All HTTP MCP and AI REST requests are currently blocked.', 'wp-ai-bridge' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'wab_toggle_safety' ); ?>
					<input type="hidden" name="action" value="wab_toggle_safety" />
					<input type="hidden" name="wab_safety_mode" value="paused" />
					<input type="hidden" name="wab_safety_value" value="0" />
					<input type="hidden" name="wab_return_tab" value="<?php echo esc_attr( $current_tab ); ?>" />
					<button type="submit" class="button button-secondary" data-wab-confirm="<?php echo esc_attr__( 'Resume AI Access? Connected AI clients will be able to send requests again.', 'wp-ai-bridge' ); ?>">
						<?php esc_html_e( 'Resume AI Access', 'wp-ai-bridge' ); ?>
					</button>
				</form>
			</div>
			<?php
		}
		if ( $this->permissions->is_read_only() ) {
			?>
			<div class="notice notice-info inline wab-safety-banner">
				<p>
					<strong><?php esc_html_e( 'Read-Only Mode is active.', 'wp-ai-bridge' ); ?></strong>
					<?php esc_html_e( 'Write and destructive MCP tools and REST mutations are blocked.', 'wp-ai-bridge' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'wab_toggle_safety' ); ?>
					<input type="hidden" name="action" value="wab_toggle_safety" />
					<input type="hidden" name="wab_safety_mode" value="read_only" />
					<input type="hidden" name="wab_safety_value" value="0" />
					<input type="hidden" name="wab_return_tab" value="<?php echo esc_attr( $current_tab ); ?>" />
					<button type="submit" class="button button-secondary" data-wab-confirm="<?php echo esc_attr__( 'Disable Read-Only Mode? Approved write tools will become callable again.', 'wp-ai-bridge' ); ?>">
						<?php esc_html_e( 'Disable Read-Only Mode', 'wp-ai-bridge' ); ?>
					</button>
				</form>
			</div>
			<?php
		}
	}

	/**
	 * Renders Connections & Auth tab (UI-003, UI-018).
	 *
	 * @return void
	 */
	private function render_connections(): void {
		$once_data = null;
		if ( isset( $_GET['wab_once'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$token = sanitize_text_field( wp_unslash( $_GET['wab_once'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$key   = 'wab_once_pw_' . get_current_user_id() . '_' . $token;
			$raw   = get_transient( $key );
			if ( is_array( $raw ) && ! empty( $raw['password'] ) ) {
				$once_data = $raw;
				delete_transient( $key );
			}
		}

		$credentials = $this->auth ? $this->auth->list_credentials() : array();
		$users       = get_users(
			array(
				'fields'  => array( 'ID', 'user_login', 'display_name' ),
				'orderby' => 'user_login',
			)
		);
		$this->render_page_header(
			__( 'Connections & Authentication', 'wp-ai-bridge' ),
			__( 'Create dedicated UUID-tagged Application Passwords for MCP HTTP clients. Untagged Application Passwords are rejected on the WAB MCP endpoint.', 'wp-ai-bridge' )
		);
		?>

		<?php if ( $once_data ) : ?>
			<div class="notice notice-success inline wab-once-box">
				<div class="wab-once-header">
					<strong><?php esc_html_e( 'New AI Application Password created:', 'wp-ai-bridge' ); ?></strong>
					<span class="wab-badge wab-badge--warn"><?php esc_html_e( 'Shown Once Only', 'wp-ai-bridge' ); ?></span>
				</div>
				<p>
					<?php echo esc_html( $once_data['label'] ); ?> (<?php echo esc_html( $once_data['user_login'] ); ?> · <code><?php echo esc_html( $once_data['masked'] ); ?></code>)
				</p>
				<div class="wab-code-bar">
					<code><?php echo esc_html( $once_data['password'] ); ?></code>
					<button type="button" class="button button-secondary wab-copy-btn" data-wab-copy="<?php echo esc_attr( $once_data['password'] ); ?>">
						<?php esc_html_e( 'Copy Password', 'wp-ai-bridge' ); ?>
					</button>
					<span class="wab-live-region" aria-live="polite"></span>
				</div>
				<p class="description"><?php esc_html_e( 'Save this password now. It will not be shown again.', 'wp-ai-bridge' ); ?></p>
			</div>
		<?php endif; ?>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Create AI Credential', 'wp-ai-bridge' ); ?></h3>
			</div>
			<div class="wab-panel-body">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-form-grid">
					<?php wp_nonce_field( 'wab_create_credential' ); ?>
					<input type="hidden" name="action" value="wab_create_credential" />
					<div class="wab-field-group">
						<label class="wab-field-label" for="wab_label"><?php esc_html_e( 'Connection Label', 'wp-ai-bridge' ); ?></label>
						<input type="text" id="wab_label" name="wab_label" class="regular-text" required placeholder="<?php esc_attr_e( 'e.g. Cursor Local', 'wp-ai-bridge' ); ?>" />
					</div>
					<div class="wab-field-group">
						<label class="wab-field-label" for="wab_user_id"><?php esc_html_e( 'WordPress User', 'wp-ai-bridge' ); ?></label>
						<select id="wab_user_id" name="wab_user_id">
							<?php foreach ( $users as $u ) : ?>
								<option value="<?php echo (int) $u->ID; ?>" <?php selected( (int) $u->ID, get_current_user_id() ); ?>>
									<?php echo esc_html( $u->user_login . ' (' . $u->display_name . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="wab-form-actions wab-form-actions--inline">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Create AI Credential', 'wp-ai-bridge' ); ?></button>
					</div>
				</form>
			</div>
		</section>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Active AI Connections', 'wp-ai-bridge' ); ?></h3>
				<span class="wab-badge wab-badge--info"><?php echo (int) count( $credentials ); ?></span>
			</div>
			<?php
			$conn_per_page    = $this->resolve_per_page( 20 );
			$conn_total       = count( $credentials );
			$conn_total_pages = max( 1, (int) ceil( $conn_total / $conn_per_page ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$conn_paged       = isset( $_GET['paged'] ) ? min( $conn_total_pages, max( 1, absint( $_GET['paged'] ) ) ) : 1;
			$page_creds       = array_slice( $credentials, ( $conn_paged - 1 ) * $conn_per_page, $conn_per_page );
			?>
			<?php if ( ! empty( $page_creds ) ) : ?>
				<form id="wab-bulk-creds-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-bulk-bar">
					<?php wp_nonce_field( 'wab_bulk_revoke_credentials' ); ?>
					<input type="hidden" name="action" value="wab_bulk_revoke_credentials" />
					<input type="hidden" name="paged" value="<?php echo (int) $conn_paged; ?>" />
					<select name="wab_bulk_action" aria-label="<?php esc_attr_e( 'Bulk actions', 'wp-ai-bridge' ); ?>">
						<option value=""><?php esc_html_e( 'Bulk Actions', 'wp-ai-bridge' ); ?></option>
						<option value="revoke"><?php esc_html_e( 'Revoke Selected', 'wp-ai-bridge' ); ?></option>
					</select>
					<button type="submit" class="button button-secondary" data-wab-confirm="<?php echo esc_attr__( 'Revoke all selected AI Application Passwords? Connected clients using them will immediately fail authentication.', 'wp-ai-bridge' ); ?>">
						<?php esc_html_e( 'Apply', 'wp-ai-bridge' ); ?>
					</button>
				</form>
			<?php endif; ?>
			<div class="wab-table-wrap">
				<table class="widefat striped wab-table">
					<thead>
						<tr>
							<th class="wab-check-col"><input type="checkbox" class="wab-select-all" data-wab-target="wab_bulk_creds[]" aria-label="<?php esc_attr_e( 'Select all credentials', 'wp-ai-bridge' ); ?>" /></th>
							<th><?php esc_html_e( 'Label', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'WordPress User', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Masked UUID', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Created', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Last Used', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'wp-ai-bridge' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $page_creds ) ) : ?>
							<tr><td colspan="7" class="wab-empty-cell"><?php esc_html_e( 'No AI credentials created yet.', 'wp-ai-bridge' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $page_creds as $cred ) : ?>
								<tr>
									<td class="wab-check-col">
										<input type="checkbox" form="wab-bulk-creds-form" name="wab_bulk_creds[]" value="<?php echo esc_attr( (int) $cred['user_id'] . ':' . $cred['uuid'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Select %s', 'wp-ai-bridge' ), $cred['label'] ) ); ?>" />
									</td>
									<td><strong><?php echo esc_html( $cred['label'] ); ?></strong></td>
									<td><?php echo esc_html( $cred['user_login'] ); ?></td>
									<td><code><?php echo esc_html( $cred['masked'] ); ?></code></td>
									<td><?php echo $cred['created_at'] ? esc_html( wp_date( 'Y-m-d H:i', (int) $cred['created_at'] ) ) : '—'; ?></td>
									<td><?php echo $cred['last_used'] ? esc_html( wp_date( 'Y-m-d H:i', (int) $cred['last_used'] ) ) : esc_html__( 'Never', 'wp-ai-bridge' ); ?></td>
									<td class="wab-actions-cell">
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-inline-form">
											<?php wp_nonce_field( 'wab_revoke_credential' ); ?>
											<input type="hidden" name="action" value="wab_revoke_credential" />
											<input type="hidden" name="wab_user_id" value="<?php echo (int) $cred['user_id']; ?>" />
											<input type="hidden" name="wab_uuid" value="<?php echo esc_attr( $cred['uuid'] ); ?>" />
											<button type="submit" class="wab-btn wab-btn--danger-outline wab-btn--sm" data-wab-confirm="<?php echo esc_attr__( 'Revoke this AI Application Password immediately? Connected clients using it will fail authentication.', 'wp-ai-bridge' ); ?>">
												<?php esc_html_e( 'Revoke', 'wp-ai-bridge' ); ?>
											</button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
			<?php
			if ( $conn_total > 0 ) {
				$this->render_pagination( $conn_paged, $conn_per_page, $conn_total, $conn_total_pages );
			}
			?>
		</section>
		<?php
	}

	/**
	 * Renders Tools & Permissions tab (UI-005, FR-007).
	 *
	 * @return void
	 */
	private function render_tools(): void {
		$catalog      = $this->registry->list_catalog();
		$is_read_only = $this->permissions && $this->permissions->is_read_only();
		$this->render_page_header(
			__( 'Tools & Permissions', 'wp-ai-bridge' ),
			__( 'Control which WordPress abilities and custom post types are exposed to MCP and REST AI clients.', 'wp-ai-bridge' )
		);
		?>
		<div class="notice notice-info inline wab-notice">
			<p><?php esc_html_e( 'Third-party WordPress abilities are disabled by default (default-closed). Only explicitly enabled tools appear in tools/list and can be executed via tools/call.', 'wp-ai-bridge' ); ?></p>
		</div>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Tool Governance Catalog', 'wp-ai-bridge' ); ?></h3>
				<span id="wab-tool-count" class="wab-badge wab-badge--info"><?php echo esc_html( sprintf( __( '%d Tools', 'wp-ai-bridge' ), count( $catalog ) ) ); ?></span>
			</div>
			<?php if ( ! empty( $catalog ) ) : ?>
				<div class="wab-filter-bar wab-filter-bar--embedded">
					<input type="search" id="wab-tool-search" placeholder="<?php esc_attr_e( 'Filter by tool name or description...', 'wp-ai-bridge' ); ?>" aria-label="<?php esc_attr_e( 'Filter tools', 'wp-ai-bridge' ); ?>" />
					<select id="wab-tool-filter" aria-label="<?php esc_attr_e( 'Filter by tool state', 'wp-ai-bridge' ); ?>">
						<option value="all"><?php esc_html_e( 'All Tools', 'wp-ai-bridge' ); ?></option>
						<option value="exposed"><?php esc_html_e( 'Exposed Only', 'wp-ai-bridge' ); ?></option>
						<option value="closed"><?php esc_html_e( 'Default-Closed Only', 'wp-ai-bridge' ); ?></option>
						<option value="readonly"><?php esc_html_e( 'Read-Only', 'wp-ai-bridge' ); ?></option>
						<option value="write"><?php esc_html_e( 'Write / Unmarked', 'wp-ai-bridge' ); ?></option>
					</select>
					<div class="wab-bulk-inline">
						<select id="wab-tools-bulk-action" aria-label="<?php esc_attr_e( 'Bulk tool action', 'wp-ai-bridge' ); ?>">
							<option value=""><?php esc_html_e( 'Bulk Actions', 'wp-ai-bridge' ); ?></option>
							<option value="enable"><?php esc_html_e( 'Enable Selected', 'wp-ai-bridge' ); ?></option>
							<option value="disable"><?php esc_html_e( 'Disable Selected', 'wp-ai-bridge' ); ?></option>
						</select>
						<button type="button" id="wab-tools-bulk-apply" class="button button-secondary"><?php esc_html_e( 'Apply', 'wp-ai-bridge' ); ?></button>
						<span id="wab-tools-bulk-status" class="wab-live-region" aria-live="polite"></span>
					</div>
				</div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wab_save_tools' ); ?>
				<input type="hidden" name="action" value="wab_save_tools" />
				<div class="wab-table-wrap">
					<table class="widefat striped wab-table" id="wab-tools-table">
						<thead>
							<tr>
								<th class="wab-check-col"><input type="checkbox" id="wab-tools-select-all" aria-label="<?php esc_attr_e( 'Select all visible tools', 'wp-ai-bridge' ); ?>" /></th>
								<th><?php esc_html_e( 'Tool Name', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Description', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Type', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Availability', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Exposed', 'wp-ai-bridge' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $catalog ) ) : ?>
								<tr><td colspan="6" class="wab-empty-cell"><?php esc_html_e( 'No WordPress abilities registered.', 'wp-ai-bridge' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $catalog as $item ) : ?>
									<?php
									$reason = __( 'Available', 'wp-ai-bridge' );
									if ( ! $item['exposed'] ) {
										$reason = __( 'Disabled by policy (default-closed)', 'wp-ai-bridge' );
									} elseif ( $is_read_only && ! $item['readonly'] ) {
										$reason = __( 'Blocked by Read-Only Mode', 'wp-ai-bridge' );
									} elseif ( ! $item['user_can'] ) {
										$reason = __( 'Current user lacks ability capability', 'wp-ai-bridge' );
									}
									?>
									<tr data-wab-tool-row="1" data-wab-exposed="<?php echo $item['exposed'] ? '1' : '0'; ?>" data-wab-readonly="<?php echo $item['readonly'] ? '1' : '0'; ?>" data-wab-search="<?php echo esc_attr( strtolower( $item['name'] . ' ' . $item['description'] ) ); ?>">
										<td class="wab-check-col">
											<input type="checkbox" class="wab-tool-select" aria-label="<?php echo esc_attr( sprintf( __( 'Select %s', 'wp-ai-bridge' ), $item['name'] ) ); ?>" />
										</td>
										<td><code><?php echo esc_html( $item['name'] ); ?></code></td>
										<td><?php echo esc_html( $item['description'] ); ?></td>
										<td>
											<span class="wab-badge <?php echo $item['readonly'] ? 'wab-badge--ok' : 'wab-badge--warn'; ?>">
												<?php echo $item['readonly'] ? esc_html__( 'Read-Only', 'wp-ai-bridge' ) : esc_html__( 'Write / Unmarked', 'wp-ai-bridge' ); ?>
											</span>
										</td>
										<td><?php echo esc_html( $reason ); ?></td>
										<td>
											<label class="wab-toggle-inline">
												<input type="checkbox" name="wab_tools[<?php echo esc_attr( $item['name'] ); ?>]" value="1" <?php checked( $item['exposed'] ); ?> />
												<span><?php esc_html_e( 'Allow', 'wp-ai-bridge' ); ?></span>
											</label>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
				<?php if ( ! empty( $catalog ) ) : ?>
					<div id="wab-tools-pagination" class="wab-pagination">
						<div id="wab-tools-page-info" class="wab-pagination-info"></div>
						<div class="wab-pagination-controls">
							<label class="wab-per-page-label">
								<span><?php esc_html_e( 'Per page', 'wp-ai-bridge' ); ?></span>
								<select id="wab-tools-per-page" aria-label="<?php esc_attr_e( 'Tools per page', 'wp-ai-bridge' ); ?>">
									<option value="15" selected>15</option>
									<option value="30">30</option>
									<option value="50">50</option>
									<option value="0"><?php esc_html_e( 'All', 'wp-ai-bridge' ); ?></option>
								</select>
							</label>
							<button type="button" id="wab-tools-prev" class="button button-secondary button-small"><?php esc_html_e( '« Prev', 'wp-ai-bridge' ); ?></button>
							<span id="wab-tools-page-num" class="wab-page-indicator"></span>
							<button type="button" id="wab-tools-next" class="button button-secondary button-small"><?php esc_html_e( 'Next »', 'wp-ai-bridge' ); ?></button>
						</div>
					</div>
				<?php endif; ?>
				<div class="wab-panel-footer">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Tool Governance', 'wp-ai-bridge' ); ?></button>
				</div>
			</form>
		</section>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Custom Post Type Access Matrix', 'wp-ai-bridge' ); ?></h3>
			</div>
			<div class="wab-panel-body">
				<div class="notice notice-info inline wab-notice">
					<p>
						<?php esc_html_e( 'Custom post types are excluded by default (none). Built-in post and page types are managed separately. When Read-Only Mode is active, edit access is blocked. REST DELETE requests on governed content endpoints are always rejected with HTTP 403.', 'wp-ai-bridge' ); ?>
					</p>
				</div>
			</div>

			<?php
			$custom_cpts = get_post_types( array( '_builtin' => false ), 'objects' );
			unset( $custom_cpts['post'], $custom_cpts['page'] );
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'wab_save_cpts' ); ?>
				<input type="hidden" name="action" value="wab_save_cpts" />
				<div class="wab-table-wrap">
					<table class="widefat striped wab-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Label', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Post Type Slug', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'REST Base', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Access Level', 'wp-ai-bridge' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $custom_cpts ) ) : ?>
								<tr><td colspan="4" class="wab-empty-cell"><?php esc_html_e( 'No custom post types are currently registered.', 'wp-ai-bridge' ); ?></td></tr>
							<?php else : ?>
								<?php foreach ( $custom_cpts as $cpt_slug => $cpt_obj ) : ?>
									<?php
									$current_level = $this->permissions ? $this->permissions->get_cpt_access( $cpt_slug ) : 'none';
									$rest_base     = ! empty( $cpt_obj->rest_base ) ? $cpt_obj->rest_base : $cpt_slug;
									?>
									<tr>
										<td><strong><?php echo esc_html( $cpt_obj->label ? $cpt_obj->label : $cpt_slug ); ?></strong></td>
										<td><code><?php echo esc_html( $cpt_slug ); ?></code></td>
										<td>
											<?php if ( ! empty( $cpt_obj->show_in_rest ) ) : ?>
												<code>/wp/v2/<?php echo esc_html( $rest_base ); ?></code>
											<?php else : ?>
												<span class="description"><?php esc_html_e( 'REST disabled', 'wp-ai-bridge' ); ?></span>
											<?php endif; ?>
										</td>
										<td>
											<select name="wab_post_types[<?php echo esc_attr( $cpt_slug ); ?>]" aria-label="<?php echo esc_attr( sprintf( __( 'Access level for %s', 'wp-ai-bridge' ), $cpt_slug ) ); ?>">
												<option value="none" <?php selected( $current_level, 'none' ); ?>><?php esc_html_e( 'None (Disabled)', 'wp-ai-bridge' ); ?></option>
												<option value="read" <?php selected( $current_level, 'read' ); ?>><?php esc_html_e( 'Read', 'wp-ai-bridge' ); ?></option>
												<option value="edit" <?php selected( $current_level, 'edit' ); ?>><?php esc_html_e( 'Edit', 'wp-ai-bridge' ); ?></option>
											</select>
											<?php if ( $is_read_only && 'edit' === $current_level ) : ?>
												<span class="description"><?php esc_html_e( '(Blocked by Read-Only Mode)', 'wp-ai-bridge' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
				<div class="wab-panel-footer">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save CPT Permissions', 'wp-ai-bridge' ); ?></button>
				</div>
			</form>
		</section>
		<?php
	}

	/**
	 * Renders Activity & Audit Logs tab (UI-006, FR-012, SEC-012).
	 *
	 * @return void
	 */
	private function render_audit_logs(): void {
		if ( ! $this->audit_log ) {
			echo '<p>' . esc_html__( 'Audit log module is unavailable.', 'wp-ai-bridge' ) . '</p>';
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$transport = isset( $_GET['wab_transport'] ) ? sanitize_key( wp_unslash( $_GET['wab_transport'] ) ) : '';
		$status    = isset( $_GET['wab_status'] ) ? sanitize_key( wp_unslash( $_GET['wab_status'] ) ) : '';
		$tool_name = isset( $_GET['wab_tool'] ) ? sanitize_text_field( wp_unslash( $_GET['wab_tool'] ) ) : '';
		$user_id   = isset( $_GET['wab_actor'] ) ? absint( $_GET['wab_actor'] ) : 0;
		$search    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$per_page = $this->resolve_per_page( 20 );
		$result   = $this->audit_log->query_logs(
			array(
				'transport' => $transport,
				'status'    => $status,
				'tool_name' => $tool_name,
				'user_id'   => $user_id,
				'search'    => $search,
				'page'      => $paged,
				'per_page'  => $per_page,
			)
		);

		$retention_days = $this->audit_log->get_retention_days();
		$users          = get_users( array( 'fields' => array( 'ID', 'user_login' ), 'orderby' => 'user_login' ) );
		$this->render_page_header(
			__( 'Activity & Audit Logs', 'wp-ai-bridge' ),
			sprintf(
				/* translators: %d: Retention period in days */
				__( 'Local audit log for AI tool calls, authenticated security denials, and governance changes. Retention policy: %d days (pruned daily via WP-Cron).', 'wp-ai-bridge' ),
				(int) $retention_days
			)
		);
		?>

		<section class="wab-panel">
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wab-filter-bar wab-filter-bar--embedded">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<input type="hidden" name="tab" value="audit-logs" />
				<select name="wab_transport" aria-label="<?php esc_attr_e( 'Filter by transport', 'wp-ai-bridge' ); ?>">
					<option value=""><?php esc_html_e( 'All Transports', 'wp-ai-bridge' ); ?></option>
					<option value="http" <?php selected( $transport, 'http' ); ?>>HTTP</option>
					<option value="stdio" <?php selected( $transport, 'stdio' ); ?>>STDIO</option>
					<option value="admin" <?php selected( $transport, 'admin' ); ?>>Admin</option>
				</select>
				<select name="wab_status" aria-label="<?php esc_attr_e( 'Filter by outcome', 'wp-ai-bridge' ); ?>">
					<option value=""><?php esc_html_e( 'All Outcomes', 'wp-ai-bridge' ); ?></option>
					<option value="success" <?php selected( $status, 'success' ); ?>><?php esc_html_e( 'Success', 'wp-ai-bridge' ); ?></option>
					<option value="denied" <?php selected( $status, 'denied' ); ?>><?php esc_html_e( 'Denied', 'wp-ai-bridge' ); ?></option>
					<option value="failure" <?php selected( $status, 'failure' ); ?>><?php esc_html_e( 'Failure', 'wp-ai-bridge' ); ?></option>
				</select>
				<select name="wab_actor" aria-label="<?php esc_attr_e( 'Filter by actor', 'wp-ai-bridge' ); ?>">
					<option value="0"><?php esc_html_e( 'All Actors', 'wp-ai-bridge' ); ?></option>
					<?php foreach ( $users as $u ) : ?>
						<option value="<?php echo (int) $u->ID; ?>" <?php selected( $user_id, (int) $u->ID ); ?>><?php echo esc_html( $u->user_login ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="wab_tool" value="<?php echo esc_attr( $tool_name ); ?>" placeholder="<?php esc_attr_e( 'Tool / Action', 'wp-ai-bridge' ); ?>" class="regular-text" />
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search summary / target...', 'wp-ai-bridge' ); ?>" />
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Filter', 'wp-ai-bridge' ); ?></button>
			</form>

			<div class="wab-table-wrap">
				<table class="widefat striped wab-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Timestamp (UTC)', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Actor', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Transport', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Credential', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Tool / Action', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Target', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Outcome', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Details', 'wp-ai-bridge' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $result['items'] ) ) : ?>
							<tr><td colspan="8" class="wab-empty-cell"><?php esc_html_e( 'No AI operations recorded yet.', 'wp-ai-bridge' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $result['items'] as $row ) : ?>
								<?php
								$actor_label = __( 'System / Guest', 'wp-ai-bridge' );
								if ( ! empty( $row['user_id'] ) ) {
									$actor       = get_user_by( 'id', (int) $row['user_id'] );
									$actor_label = $actor instanceof \WP_User ? $actor->user_login : ( '#' . (int) $row['user_id'] );
								}
								$badge_class = 'wab-badge--ok';
								if ( 'denied' === $row['status'] ) {
									$badge_class = 'wab-badge--warn';
								} elseif ( 'failure' === $row['status'] ) {
									$badge_class = 'wab-badge--error';
								}
								$target_display = trim( (string) $row['target_type'] . ( '' !== (string) $row['target_id'] ? ':' . $row['target_id'] : '' ) );
								$detail_payload = wp_json_encode(
									array(
										'id'             => (int) $row['id'],
										'created_at_utc' => (string) $row['created_at'],
										'correlation_id' => (string) $row['correlation_id'],
										'actor'          => $actor_label,
										'transport'      => (string) $row['transport'],
										'credential'     => $this->audit_log->mask_stored_credential( $row['credential_uuid'] ),
										'tool_name'      => (string) $row['tool_name'],
										'status'         => (string) $row['status'],
										'error_code'     => $row['error_code'],
										'summary'        => json_decode( (string) $row['summary'], true ),
									),
									JSON_PRETTY_PRINT
								);
								?>
								<tr>
									<td class="wab-mono-cell"><?php echo esc_html( (string) $row['created_at'] ); ?></td>
									<td><?php echo esc_html( $actor_label ); ?></td>
									<td><code><?php echo esc_html( strtoupper( (string) $row['transport'] ) ); ?></code></td>
									<td><code><?php echo esc_html( $this->audit_log->mask_stored_credential( $row['credential_uuid'] ) ); ?></code></td>
									<td><code><?php echo esc_html( (string) $row['tool_name'] ); ?></code></td>
									<td><?php echo '' !== $target_display ? esc_html( $target_display ) : '—'; ?></td>
									<td><span class="wab-badge <?php echo esc_attr( $badge_class ); ?>"><?php echo esc_html( ucfirst( (string) $row['status'] ) ); ?></span></td>
									<td class="wab-actions-cell">
										<button type="button" class="button button-secondary button-small wab-audit-detail-btn" data-wab-details="<?php echo esc_attr( false !== $detail_payload ? $detail_payload : '{}' ); ?>">
											<?php esc_html_e( 'Inspect', 'wp-ai-bridge' ); ?>
										</button>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php
			if ( (int) ( $result['total'] ?? 0 ) > 0 ) {
				$this->render_pagination( (int) $result['page'], $per_page, (int) $result['total'], (int) $result['total_pages'] );
			}
			?>
		</section>

		<dialog id="wab-audit-dialog" class="wab-dialog" aria-modal="true" aria-labelledby="wab-audit-dialog-title">
			<div class="wab-dialog-header">
				<h3 id="wab-audit-dialog-title"><?php esc_html_e( 'Audit Event Details (Redacted)', 'wp-ai-bridge' ); ?></h3>
			</div>
			<pre id="wab-audit-dialog-body" class="wab-dialog-pre"></pre>
			<div class="wab-dialog-footer">
				<button type="button" class="button button-primary" id="wab-audit-dialog-close"><?php esc_html_e( 'Close', 'wp-ai-bridge' ); ?></button>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Renders the History & Rollback tab (UI-009, FR-013).
	 *
	 * @return void
	 */
	private function render_rollback_history(): void {
		if ( ! $this->rollback_engine ) {
			echo '<p>' . esc_html__( 'Rollback engine unavailable.', 'wp-ai-bridge' ) . '</p>';
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reversibility = isset( $_GET['reversibility'] ) ? sanitize_key( wp_unslash( $_GET['reversibility'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tool_filter = isset( $_GET['tool'] ) ? sanitize_text_field( wp_unslash( $_GET['tool'] ) ) : '';

		$per_page = $this->resolve_per_page( 20 );
		$result   = $this->rollback_engine->list_changes(
			array(
				'page'       => $paged,
				'per_page'   => $per_page,
				'reversible' => $reversibility,
				'tool_name'  => $tool_filter,
			)
		);

		$items       = $result['items'] ?? array();
		$total       = (int) ( $result['total'] ?? 0 );
		$total_pages = max( 1, (int) ( $result['total_pages'] ?? 1 ) );
		$diff_nonce  = wp_create_nonce( 'wab_get_change_diff' );
		$paused      = $this->permissions && $this->permissions->is_paused();
		$read_only   = $this->permissions && $this->permissions->is_read_only();
		$this->render_page_header(
			__( 'History & Rollback', 'wp-ai-bridge' ),
			__( 'Review AI-initiated content changes, inspect field-level diffs on demand, and roll back eligible changes safely.', 'wp-ai-bridge' )
		);
		?>
		<section class="wab-panel">
			<?php if ( $paused || $read_only ) : ?>
				<div class="wab-panel-body">
					<div class="notice notice-warning inline wab-notice">
						<p><?php esc_html_e( 'Pause or Read-Only mode is currently active. Rollback executions are blocked until disabled in Settings or Overview.', 'wp-ai-bridge' ); ?></p>
					</div>
				</div>
			<?php endif; ?>

			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="wab-filter-bar wab-filter-bar--embedded">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<input type="hidden" name="tab" value="rollback" />
				<label for="wab-rb-filter-rev" class="screen-reader-text"><?php esc_html_e( 'Reversibility', 'wp-ai-bridge' ); ?></label>
				<select id="wab-rb-filter-rev" name="reversibility">
					<option value=""><?php esc_html_e( 'All Reversibility', 'wp-ai-bridge' ); ?></option>
					<option value="reversible" <?php selected( $reversibility, 'reversible' ); ?>><?php esc_html_e( 'Reversible', 'wp-ai-bridge' ); ?></option>
					<option value="conditional" <?php selected( $reversibility, 'conditional' ); ?>><?php esc_html_e( 'Conditional', 'wp-ai-bridge' ); ?></option>
					<option value="not_reversible" <?php selected( $reversibility, 'not_reversible' ); ?>><?php esc_html_e( 'Not Reversible', 'wp-ai-bridge' ); ?></option>
				</select>
				<label for="wab-rb-filter-tool" class="screen-reader-text"><?php esc_html_e( 'Tool', 'wp-ai-bridge' ); ?></label>
				<input id="wab-rb-filter-tool" type="text" name="tool" value="<?php echo esc_attr( $tool_filter ); ?>" class="regular-text" placeholder="wab/update-post" />
				<?php submit_button( __( 'Filter', 'wp-ai-bridge' ), 'secondary', '', false ); ?>
			</form>

			<?php
			$eligible_on_page = 0;
			foreach ( $items as $chk_item ) {
				$chk_tool   = (string) ( $chk_item['tool_name'] ?? '' );
				$chk_rev    = (string) ( $chk_item['reversible'] ?? 'not_reversible' );
				$chk_status = (string) ( $chk_item['status'] ?? '' );
				$chk_rbb    = isset( $chk_item['rolled_back_by'] ) && null !== $chk_item['rolled_back_by'] ? (int) $chk_item['rolled_back_by'] : null;
				if ( 'success' === $chk_status && in_array( $chk_rev, array( 'reversible', 'conditional' ), true ) && null === $chk_rbb && 'wab/rollback-change' !== $chk_tool ) {
					++$eligible_on_page;
				}
			}
			?>
			<?php if ( $eligible_on_page > 0 ) : ?>
				<form id="wab-bulk-rollback-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-bulk-bar">
					<?php wp_nonce_field( 'wab_bulk_rollback' ); ?>
					<input type="hidden" name="action" value="wab_bulk_rollback" />
					<input type="hidden" name="paged" value="<?php echo (int) $paged; ?>" />
					<select name="wab_bulk_action" aria-label="<?php esc_attr_e( 'Bulk rollback actions', 'wp-ai-bridge' ); ?>">
						<option value=""><?php esc_html_e( 'Bulk Actions', 'wp-ai-bridge' ); ?></option>
						<option value="rollback"><?php esc_html_e( 'Roll Back Selected', 'wp-ai-bridge' ); ?></option>
					</select>
					<button type="submit" class="button button-secondary" data-wab-confirm="<?php echo esc_attr__( 'Roll back all selected eligible changes? Previous supported states will be restored.', 'wp-ai-bridge' ); ?>">
						<?php esc_html_e( 'Apply', 'wp-ai-bridge' ); ?>
					</button>
				</form>
			<?php endif; ?>

			<div class="wab-table-wrap">
				<table class="widefat striped wab-table">
					<thead>
						<tr>
							<th class="wab-check-col">
								<?php if ( $eligible_on_page > 0 ) : ?>
									<input type="checkbox" class="wab-select-all" data-wab-target="wab_bulk_audit_ids[]" aria-label="<?php esc_attr_e( 'Select all eligible changes', 'wp-ai-bridge' ); ?>" />
								<?php endif; ?>
							</th>
							<th><?php esc_html_e( 'ID', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Date / Time (UTC)', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Actor', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Operation', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Target', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Reversibility', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Status', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'wp-ai-bridge' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $items ) ) : ?>
							<tr><td colspan="9" class="wab-empty-cell"><?php esc_html_e( 'No history entries found.', 'wp-ai-bridge' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $items as $item ) : ?>
								<?php
								$row_id         = (int) ( $item['id'] ?? 0 );
								$tool_name      = (string) ( $item['tool_name'] ?? '' );
								$rev_state      = (string) ( $item['reversible'] ?? 'not_reversible' );
								$row_status     = (string) ( $item['status'] ?? '' );
								$rolled_back_by = isset( $item['rolled_back_by'] ) && null !== $item['rolled_back_by'] ? (int) $item['rolled_back_by'] : null;
								$actor_label    = ! empty( $item['user_id'] ) ? sprintf( '#%d', (int) $item['user_id'] ) : __( 'System / Token', 'wp-ai-bridge' );
								$target_label   = trim( (string) ( $item['target_type'] ?? '' ) . ' ' . (string) ( $item['target_id'] ?? '' ) );
								$is_eligible    = ( 'success' === $row_status )
									&& in_array( $rev_state, array( 'reversible', 'conditional' ), true )
									&& null === $rolled_back_by
									&& 'wab/rollback-change' !== $tool_name;
								$rev_badge      = 'reversible' === $rev_state ? 'wab-badge-ok' : ( 'conditional' === $rev_state ? 'wab-badge-warn' : 'wab-badge-muted' );
								?>
								<tr>
									<td class="wab-check-col">
										<?php if ( $is_eligible ) : ?>
											<input type="checkbox" form="wab-bulk-rollback-form" name="wab_bulk_audit_ids[]" value="<?php echo (int) $row_id; ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Select audit entry #%d', 'wp-ai-bridge' ), $row_id ) ); ?>" />
										<?php else : ?>
											<input type="checkbox" disabled aria-label="<?php esc_attr_e( 'Ineligible for rollback', 'wp-ai-bridge' ); ?>" title="<?php esc_attr_e( 'Not eligible for rollback', 'wp-ai-bridge' ); ?>" />
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( (string) $row_id ); ?></td>
									<td class="wab-mono-cell"><?php echo esc_html( (string) ( $item['created_at'] ?? '' ) ); ?></td>
									<td><?php echo esc_html( $actor_label ); ?></td>
									<td><code><?php echo esc_html( $tool_name ); ?></code></td>
									<td><?php echo esc_html( '' !== $target_label ? $target_label : '—' ); ?></td>
									<td><span class="wab-badge <?php echo esc_attr( $rev_badge ); ?>"><?php echo esc_html( $rev_state ); ?></span></td>
									<td>
										<?php if ( null !== $rolled_back_by ) : ?>
											<span class="wab-badge wab-badge-muted"><?php echo esc_html( sprintf( __( 'Rolled back (#%d)', 'wp-ai-bridge' ), $rolled_back_by ) ); ?></span>
										<?php else : ?>
											<span class="wab-badge <?php echo 'success' === $row_status ? 'wab-badge-ok' : 'wab-badge-danger'; ?>"><?php echo esc_html( $row_status ); ?></span>
										<?php endif; ?>
									</td>
									<td class="wab-actions-cell">
										<?php if ( 'wab/rollback-change' !== $tool_name && in_array( $rev_state, array( 'reversible', 'conditional' ), true ) ) : ?>
											<button
												type="button"
												class="button button-small wab-diff-btn"
												data-audit-id="<?php echo esc_attr( (string) $row_id ); ?>"
												data-nonce="<?php echo esc_attr( $diff_nonce ); ?>"
											><?php esc_html_e( 'View Diff', 'wp-ai-bridge' ); ?></button>
										<?php endif; ?>
										<?php if ( $is_eligible ) : ?>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-inline-form">
												<input type="hidden" name="action" value="wab_rollback_change" />
												<input type="hidden" name="audit_id" value="<?php echo esc_attr( (string) $row_id ); ?>" />
												<input type="hidden" name="paged" value="<?php echo esc_attr( (string) $paged ); ?>" />
												<?php wp_nonce_field( 'wab_rollback_change_' . $row_id ); ?>
												<button type="submit" class="wab-btn wab-btn--danger-outline wab-btn--sm" data-wab-confirm="<?php echo esc_attr( sprintf( __( 'Roll back entry #%1$d (%2$s)? This will restore the previous supported state.', 'wp-ai-bridge' ), $row_id, $tool_name ) ); ?>"><?php esc_html_e( 'Rollback', 'wp-ai-bridge' ); ?></button>
											</form>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<?php
			if ( $total > 0 ) {
				$this->render_pagination( $paged, $per_page, $total, $total_pages );
			}
			?>
		</section>

		<dialog id="wab-diff-dialog" class="wab-dialog" aria-modal="true" aria-labelledby="wab-diff-dialog-title">
			<div class="wab-dialog-header">
				<h3 id="wab-diff-dialog-title"><?php esc_html_e( 'Change Diff (Allowlisted Fields)', 'wp-ai-bridge' ); ?></h3>
			</div>
			<div id="wab-diff-dialog-body"></div>
			<div class="wab-dialog-footer">
				<button type="button" class="button button-primary" id="wab-diff-dialog-close"><?php esc_html_e( 'Close', 'wp-ai-bridge' ); ?></button>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Renders the Integrations tab (`?page=wp-ai-bridge&tab=integrations`, UI-012, UI-013).
	 *
	 * @return void
	 */
	private function render_integrations(): void {
		$tools_url    = add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'tools' ), admin_url( 'admin.php' ) );
		$settings_url = add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'settings' ), admin_url( 'admin.php' ) ) . '#wab_allow_custom_css';

		$theme            = wp_get_theme();
		$theme_name       = $theme instanceof \WP_Theme ? (string) $theme->get( 'Name' ) : (string) get_stylesheet();
		$stylesheet       = (string) get_stylesheet();
		$is_block_theme   = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
		$has_customizer   = class_exists( 'WP_Customize_Manager' ) || file_exists( ABSPATH . WPINC . '/class-wp-customize-manager.php' );
		$has_theme_json   = class_exists( 'WP_Theme_JSON_Resolver' );
		$allow_custom_css = ( '1' === (string) get_option( Permission_Engine::OPTION_ALLOW_CUSTOM_CSS, '0' ) );

		$cache_adapters = $this->integrations ? $this->integrations->get_by_category( 'cache' ) : array();
		$this->render_page_header(
			__( 'Integrations Status', 'wp-ai-bridge' ),
			__( 'Runtime status of WordPress theme engines, page caches, SEO plugins, and page builders. Only active integrations with compatible, callable public APIs are reported as Active.', 'wp-ai-bridge' )
		);
		?>

		<section class="wab-section">
			<div class="wab-section-header">
				<h3><?php esc_html_e( 'Theme & Styling', 'wp-ai-bridge' ); ?></h3>
			</div>
			<div class="wab-cards wab-cards--3">
				<div class="wab-card">
					<div class="wab-card-header">
						<h2><?php esc_html_e( 'Theme / Customizer', 'wp-ai-bridge' ); ?></h2>
						<?php if ( $has_customizer ) : ?>
							<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'Active', 'wp-ai-bridge' ); ?></span>
						<?php else : ?>
							<span class="wab-badge wab-badge--warn"><?php esc_html_e( 'Unavailable', 'wp-ai-bridge' ); ?></span>
						<?php endif; ?>
					</div>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: active theme name, 2: theme stylesheet slug */
								__( 'Active theme: %1$s (%2$s).', 'wp-ai-bridge' ),
								$theme_name,
								$stylesheet
							)
						);
						?>
					</p>
					<p class="description">
						<?php
						echo esc_html(
							$is_block_theme
								? __( 'Block theme active; registered Customizer theme_mod settings remain readable/updatable via wab/get-theme-settings and wab/update-theme-settings.', 'wp-ai-bridge' )
								: __( 'Classic theme active; registered Customizer theme_mod settings are available via wab/get-theme-settings and wab/update-theme-settings.', 'wp-ai-bridge' )
						);
						?>
					</p>
					<div class="wab-card-footer">
						<a class="button button-secondary" href="<?php echo esc_url( $tools_url ); ?>"><?php esc_html_e( 'Configure Customizer Tools', 'wp-ai-bridge' ); ?></a>
					</div>
				</div>

				<div class="wab-card">
					<div class="wab-card-header">
						<h2><?php esc_html_e( 'Block Theme / Global Styles', 'wp-ai-bridge' ); ?></h2>
						<?php if ( $is_block_theme && $has_theme_json ) : ?>
							<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'Active', 'wp-ai-bridge' ); ?></span>
						<?php elseif ( ! $has_theme_json ) : ?>
							<span class="wab-badge wab-badge--warn"><?php esc_html_e( 'Unavailable', 'wp-ai-bridge' ); ?></span>
						<?php else : ?>
							<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Inactive', 'wp-ai-bridge' ); ?></span>
						<?php endif; ?>
					</div>
					<p class="description">
						<?php
						if ( $is_block_theme && $has_theme_json ) {
							esc_html_e( 'Block theme Global Styles (WP_Theme_JSON_Resolver) active and supported for wab/get-global-styles and wab/update-global-styles.', 'wp-ai-bridge' );
						} elseif ( ! $has_theme_json ) {
							esc_html_e( 'WP_Theme_JSON_Resolver API is unavailable in this WordPress version.', 'wp-ai-bridge' );
						} else {
							esc_html_e( 'Active theme is a classic theme; Global Styles editing is inactive and degrades safely.', 'wp-ai-bridge' );
						}
						?>
					</p>
					<div class="wab-card-footer">
						<a class="button button-secondary" href="<?php echo esc_url( $tools_url ); ?>"><?php esc_html_e( 'Configure Global Styles Tools', 'wp-ai-bridge' ); ?></a>
					</div>
				</div>

				<div class="wab-card">
					<div class="wab-card-header">
						<h2><?php esc_html_e( 'Additional CSS', 'wp-ai-bridge' ); ?></h2>
						<?php if ( $allow_custom_css ) : ?>
							<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'Enabled', 'wp-ai-bridge' ); ?></span>
						<?php else : ?>
							<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Disabled (Default)', 'wp-ai-bridge' ); ?></span>
						<?php endif; ?>
					</div>
					<p class="description">
						<?php esc_html_e( 'Controlled by wab_allow_custom_css and tool permissions (wab/get-custom-css, wab/add-custom-css), subject to WordPress edit_css capability.', 'wp-ai-bridge' ); ?>
					</p>
					<div class="wab-card-footer wab-actions-cell">
						<a class="button button-secondary" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Manage CSS Toggle', 'wp-ai-bridge' ); ?></a>
						<a class="button button-secondary" href="<?php echo esc_url( $tools_url ); ?>"><?php esc_html_e( 'Tool Permissions', 'wp-ai-bridge' ); ?></a>
					</div>
				</div>
			</div>
		</section>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Supported Cache Integrations', 'wp-ai-bridge' ); ?></h3>
			</div>
			<?php if ( ! $this->integrations ) : ?>
				<div class="wab-panel-body"><div class="notice notice-warning inline wab-notice"><p><?php esc_html_e( 'Integration manager is currently unavailable.', 'wp-ai-bridge' ); ?></p></div></div>
			<?php elseif ( empty( $cache_adapters ) ) : ?>
				<div class="wab-panel-body"><div class="wab-empty-inline"><?php esc_html_e( 'No cache integration adapters are registered.', 'wp-ai-bridge' ); ?></div></div>
			<?php else : ?>
				<div class="wab-table-wrap">
					<table class="widefat striped wab-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Integration', 'wp-ai-bridge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'wp-ai-bridge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Compatibility & Detection Details', 'wp-ai-bridge' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Tool Controls', 'wp-ai-bridge' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $cache_adapters as $adapter ) : ?>
						<?php
						$status     = $adapter->get_status();
						$is_active  = ! empty( $status['active'] );
						$is_compat  = ! empty( $status['compatible'] );
						$is_avail   = ! empty( $status['available'] );
						$has_failed = ! empty( $status['failed'] ) || ! empty( $status['error'] );

						if ( $has_failed ) {
							$badge_class = 'wab-badge--error';
							$badge_label = __( 'Failed', 'wp-ai-bridge' );
							$detail_text = ! empty( $status['error'] )
								? (string) $status['error']
								: __( 'Integration check or purge reported an error.', 'wp-ai-bridge' );
						} elseif ( $is_avail && $is_active && $is_compat ) {
							$badge_class = 'wab-badge--ok';
							$badge_label = __( 'Active', 'wp-ai-bridge' );
							$detail_text = __( 'Plugin is active and public purge API is callable.', 'wp-ai-bridge' );
						} elseif ( $is_active && ! $is_compat ) {
							$badge_class = 'wab-badge--warn';
							$badge_label = __( 'Unavailable', 'wp-ai-bridge' );
							$detail_text = __( 'Plugin appears active, but expected public purge API is unavailable or incompatible.', 'wp-ai-bridge' );
						} else {
							$badge_class = 'wab-badge--info';
							$badge_label = __( 'Inactive', 'wp-ai-bridge' );
							$detail_text = __( 'Plugin is not active; cache adapter will not execute.', 'wp-ai-bridge' );
						}
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( (string) ( $status['name'] ?? $adapter->get_name() ) ); ?></strong>
								<br /><code><?php echo esc_html( (string) ( $status['id'] ?? $adapter->get_id() ) ); ?></code>
							</td>
							<td><span class="wab-badge <?php echo esc_attr( $badge_class ); ?>"><?php echo esc_html( $badge_label ); ?></span></td>
							<td><?php echo esc_html( $detail_text ); ?></td>
							<td><a href="<?php echo esc_url( $tools_url ); ?>"><?php esc_html_e( 'Tools & Permissions (wab/clear-cache)', 'wp-ai-bridge' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>
		</section>

		<section class="wab-section">
			<div class="wab-section-header">
				<h3><?php esc_html_e( 'SEO & Page Builder Integrations', 'wp-ai-bridge' ); ?></h3>
			</div>
		<?php if ( ! $this->integrations ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Integration manager is currently unavailable.', 'wp-ai-bridge' ); ?></p></div>
		<?php else : ?>
			<?php
			$tools_url        = add_query_arg(
				array(
					'page' => self::MENU_SLUG,
					'tab'  => 'tools',
				),
				admin_url( 'admin.php' )
			);
			$seo_adapters     = $this->integrations->get_by_category( 'seo' );
			$builder_adapters = $this->integrations->get_by_category( 'builder' );
			$b9_adapters      = array_merge( $seo_adapters, $builder_adapters );

			$yoast_active = isset( $seo_adapters['yoast-seo'] )
				&& $seo_adapters['yoast-seo']->is_active()
				&& $seo_adapters['yoast-seo']->is_compatible();
			$rm_active    = isset( $seo_adapters['rank-math'] )
				&& $seo_adapters['rank-math']->is_active()
				&& $seo_adapters['rank-math']->is_compatible();
			?>
			<?php if ( $yoast_active && $rm_active ) : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'Both Yoast SEO and Rank Math SEO are active. wab/get-seo and wab/update-seo require an explicit provider argument ("yoast" or "rank_math").', 'wp-ai-bridge' ); ?></p>
				</div>
			<?php endif; ?>
			<div class="wab-cards wab-cards--3">
				<?php foreach ( $b9_adapters as $adapter_id => $adapter ) : ?>
					<?php
					$status     = $adapter->get_status();
					$is_active  = ! empty( $status['active'] );
					$is_compat  = ! empty( $status['compatible'] );
					$is_avail   = ! empty( $status['available'] );
					$has_failed = ! empty( $status['failed'] ) || ! empty( $status['error'] );
					$version    = isset( $status['version'] ) ? trim( (string) $status['version'] ) : '';
					$is_builder = ( 'builder' === $adapter->get_category() );

					if ( $has_failed ) {
						$badge_class = 'wab-badge--error';
						$badge_label = __( 'Failed', 'wp-ai-bridge' );
						$detail_text = ! empty( $status['error'] )
							? (string) $status['error']
							: __( 'Integration check reported an error.', 'wp-ai-bridge' );
					} elseif ( $is_avail && $is_active && $is_compat ) {
						$badge_class = 'wab-badge--ok';
						$badge_label = __( 'Active', 'wp-ai-bridge' );
						$detail_text = $is_builder
							? __( 'Active and compatible. Supports allowlisted Classic Content-tab widgets only; Elementor 4 atomic e-* elements are rejected.', 'wp-ai-bridge' )
							: __( 'Active and compatible. Supports wab/get-seo and wab/update-seo with %variable% preservation and if_unmodified_since.', 'wp-ai-bridge' );
					} elseif ( $is_active && ! $is_compat ) {
						$badge_class = 'wab-badge--warn';
						$badge_label = __( 'Incompatible', 'wp-ai-bridge' );
						$detail_text = __( 'Plugin appears active, but version or public API compatibility check failed; tools remain unavailable.', 'wp-ai-bridge' );
					} else {
						$badge_class = 'wab-badge--info';
						$badge_label = __( 'Inactive', 'wp-ai-bridge' );
						$detail_text = __( 'Plugin is not installed or not active; integration tools degrade safely.', 'wp-ai-bridge' );
					}

					$tool_label = $is_builder
						? __( 'Configure Elementor Tools (wab/list-elementor-pages, wab/get-elementor-page, wab/update-elementor-page)', 'wp-ai-bridge' )
						: __( 'Configure SEO Tools (wab/get-seo, wab/update-seo)', 'wp-ai-bridge' );
					?>
					<div class="wab-card" data-wab-integration="<?php echo esc_attr( (string) $adapter_id ); ?>">
						<div class="wab-card-header">
							<h2><?php echo esc_html( (string) ( $status['name'] ?? $adapter->get_name() ) ); ?></h2>
							<span class="wab-badge <?php echo esc_attr( $badge_class ); ?>"><?php echo esc_html( $badge_label ); ?></span>
						</div>
						<?php if ( '' !== $version ) : ?>
							<p><code class="wab-version-tag"><?php echo esc_html( 'v' . $version ); ?></code></p>
						<?php endif; ?>
						<p class="description"><?php echo esc_html( $detail_text ); ?></p>
						<div class="wab-card-footer">
							<a class="button button-secondary" href="<?php echo esc_url( $tools_url ); ?>"><?php echo esc_html( $tool_label ); ?></a>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Renders Settings tab for Pause, Read-Only, Rate Limiting, Retention, and Admin Visibility (UI-004, UI-007, UI-012, SEC-010, SEC-014).
	 *
	 * @return void
	 */
	private function render_settings(): void {
		$paused                   = $this->permissions && $this->permissions->is_paused();
		$read_only                = $this->permissions && $this->permissions->is_read_only();
		$allow_custom_css         = ( '1' === (string) get_option( Permission_Engine::OPTION_ALLOW_CUSTOM_CSS, '0' ) );
		$allow_http_app_passwords = ( '1' === (string) get_option( Auth::OPTION_ALLOW_HTTP_APP_PASSWORDS, '0' ) );
		$rl_uuid          = $this->permissions ? $this->permissions->get_uuid_rate_limit() : Permission_Engine::DEFAULT_UUID_LIMIT;
		$rl_ip          = $this->permissions ? $this->permissions->get_ip_rate_limit() : Permission_Engine::DEFAULT_IP_LIMIT;
		$retention_days = $this->audit_log ? $this->audit_log->get_retention_days() : Audit_Log::DEFAULT_RETENTION;
		$effective      = $this->get_effective_admin_allowlist();
		$all_admins     = get_users(
			array(
				'role'    => 'administrator',
				'fields'  => array( 'ID', 'user_login', 'display_name' ),
				'orderby' => 'user_login',
			)
		);
		$this->render_page_header(
			__( 'Security, Audit & Visibility Settings', 'wp-ai-bridge' ),
			__( 'Configure emergency kill switches, rate limits, audit log retention, and admin visibility allowlists.', 'wp-ai-bridge' )
		);
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wab-settings-form">
			<?php wp_nonce_field( 'wab_save_settings' ); ?>
			<input type="hidden" name="action" value="wab_save_settings" />

			<section class="wab-panel">
				<div class="wab-panel-header">
					<div>
						<h3><?php esc_html_e( 'Security & Emergency Controls', 'wp-ai-bridge' ); ?></h3>
						<p class="description"><?php esc_html_e( 'Control global AI access, read-only enforcement, CSS permissions, and request rate limits.', 'wp-ai-bridge' ); ?></p>
					</div>
					<span class="wab-badge <?php echo $paused ? 'wab-badge--error' : ( $read_only ? 'wab-badge--warn' : 'wab-badge--ok' ); ?>">
						<?php echo $paused ? esc_html__( 'Paused', 'wp-ai-bridge' ) : ( $read_only ? esc_html__( 'Read-Only', 'wp-ai-bridge' ) : esc_html__( 'Active', 'wp-ai-bridge' ) ); ?>
					</span>
				</div>
				<div class="wab-panel-body wab-settings-stack">
					<div class="wab-setting-row">
						<div class="wab-setting-label"><?php esc_html_e( 'Global Pause (Kill Switch)', 'wp-ai-bridge' ); ?></div>
						<div class="wab-setting-control">
							<label class="wab-toggle-row" for="wab_paused">
								<input type="checkbox" id="wab_paused" name="wab_paused" value="1" <?php checked( $paused ); ?> data-wab-was-active="<?php echo $paused ? '1' : '0'; ?>" data-wab-disable-confirm="<?php echo esc_attr__( 'Disable Global Pause? Connected AI clients will regain access.', 'wp-ai-bridge' ); ?>" />
								<span><?php esc_html_e( 'Pause all AI MCP and AI REST requests immediately', 'wp-ai-bridge' ); ?></span>
							</label>
						</div>
					</div>

					<div class="wab-setting-row">
						<div class="wab-setting-label"><?php esc_html_e( 'Global Read-Only Mode', 'wp-ai-bridge' ); ?></div>
						<div class="wab-setting-control">
							<label class="wab-toggle-row" for="wab_read_only">
								<input type="checkbox" id="wab_read_only" name="wab_read_only" value="1" <?php checked( $read_only ); ?> data-wab-was-active="<?php echo $read_only ? '1' : '0'; ?>" data-wab-disable-confirm="<?php echo esc_attr__( 'Disable Read-Only Mode? Approved write tools will become callable.', 'wp-ai-bridge' ); ?>" />
								<span><?php esc_html_e( 'Allow only tools explicitly marked readonly: true and block REST mutations', 'wp-ai-bridge' ); ?></span>
							</label>
						</div>
					</div>

					<div class="wab-setting-row">
						<div class="wab-setting-label"><?php esc_html_e( 'Additional CSS Tools', 'wp-ai-bridge' ); ?></div>
						<div class="wab-setting-control">
							<label class="wab-toggle-row" for="wab_allow_custom_css">
								<input type="checkbox" id="wab_allow_custom_css" name="wab_allow_custom_css" value="1" <?php checked( $allow_custom_css ); ?> />
								<span><?php esc_html_e( 'Allow eligible AI users to read and update Additional CSS (disabled by default)', 'wp-ai-bridge' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'Disabled (0) by default for fail-closed safety. Enabling permits eligible users to use wab/get-custom-css and wab/add-custom-css when those tools are enabled in Tools & Permissions, subject to WordPress edit_css capability and multisite/unfiltered_html restrictions.', 'wp-ai-bridge' ); ?>
							</p>
						</div>
					</div>

					<div class="wab-setting-row">
						<div class="wab-setting-label"><?php esc_html_e( 'Allow HTTP Application Passwords', 'wp-ai-bridge' ); ?></div>
						<div class="wab-setting-control">
							<label class="wab-toggle-row" for="wab_allow_http_app_passwords">
								<input type="checkbox" id="wab_allow_http_app_passwords" name="wab_allow_http_app_passwords" value="1" <?php checked( $allow_http_app_passwords ); ?> />
								<span><?php esc_html_e( 'Allow WordPress Application Passwords over non-HTTPS HTTP (local/dev only; disabled by default)', 'wp-ai-bridge' ); ?></span>
							</label>
							<p class="description">
								<?php esc_html_e( 'WordPress disables Application Passwords on non-HTTPS sites unless WP_ENVIRONMENT_TYPE is local/development. Enable this only on local or trusted environments; on public sites use HTTPS instead.', 'wp-ai-bridge' ); ?>
							</p>
						</div>
					</div>

					<div class="wab-setting-row">
						<label class="wab-setting-label" for="wab_rate_limit_uuid"><?php esc_html_e( 'Rate Limit (Per AI UUID / 60s)', 'wp-ai-bridge' ); ?></label>
						<div class="wab-setting-control">
							<input type="number" id="wab_rate_limit_uuid" name="wab_rate_limit_uuid" min="1" max="10000" value="<?php echo (int) $rl_uuid; ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Default: 60 requests per 60 seconds per authenticated AI credential.', 'wp-ai-bridge' ); ?></p>
						</div>
					</div>

					<div class="wab-setting-row">
						<label class="wab-setting-label" for="wab_rate_limit_ip"><?php esc_html_e( 'Rate Limit (Per Client IP / 60s)', 'wp-ai-bridge' ); ?></label>
						<div class="wab-setting-control">
							<input type="number" id="wab_rate_limit_ip" name="wab_rate_limit_ip" min="1" max="10000" value="<?php echo (int) $rl_ip; ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Default: 30 requests per 60 seconds per REMOTE_ADDR.', 'wp-ai-bridge' ); ?></p>
						</div>
					</div>
				</div>
			</section>

			<section class="wab-panel">
				<div class="wab-panel-header">
					<div>
						<h3><?php esc_html_e( 'Audit & Retention', 'wp-ai-bridge' ); ?></h3>
						<p class="description"><?php esc_html_e( 'Automatic daily WP-Cron pruning window for local audit records.', 'wp-ai-bridge' ); ?></p>
					</div>
				</div>
				<div class="wab-panel-body wab-settings-stack">
					<div class="wab-setting-row">
						<label class="wab-setting-label" for="wab_audit_retention_days"><?php esc_html_e( 'Audit Log Retention (Days)', 'wp-ai-bridge' ); ?></label>
						<div class="wab-setting-control">
							<input type="number" id="wab_audit_retention_days" name="wab_audit_retention_days" min="1" max="3650" value="<?php echo (int) $retention_days; ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'Default: 30 days. Expired rows are pruned daily via WP-Cron.', 'wp-ai-bridge' ); ?></p>
						</div>
					</div>
				</div>
			</section>

			<section class="wab-panel">
				<div class="wab-panel-header">
					<div>
						<h3><?php esc_html_e( 'Admin Visibility & Allowlist', 'wp-ai-bridge' ); ?></h3>
						<p class="description"><?php esc_html_e( 'Restrict which WordPress administrators can view and manage WP AI Bridge.', 'wp-ai-bridge' ); ?></p>
					</div>
					<?php if ( $effective['locked'] ) : ?>
						<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Locked by wp-config.php', 'wp-ai-bridge' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="wab-panel-body wab-settings-stack">
					<div class="wab-setting-row">
						<div class="wab-setting-label"><?php esc_html_e( 'Allowed Administrators', 'wp-ai-bridge' ); ?></div>
						<div class="wab-setting-control">
							<?php if ( $effective['locked'] ) : ?>
								<div class="notice notice-info inline wab-notice"><p><strong><?php esc_html_e( 'Locked by WAB_ADMINS constant in wp-config.php.', 'wp-ai-bridge' ); ?></strong></p></div>
							<?php endif; ?>
							<div class="wab-checkbox-list">
								<?php foreach ( $all_admins as $adm ) : ?>
									<label class="wab-checkbox-item">
										<input type="checkbox" name="wab_admins[]" value="<?php echo (int) $adm->ID; ?>" <?php checked( in_array( (int) $adm->ID, $effective['ids'], true ) ); ?> <?php disabled( $effective['locked'] ); ?> />
										<span><?php echo esc_html( $adm->user_login . ' (' . $adm->display_name . ')' ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
							<p class="description"><?php esc_html_e( 'Leave all unchecked to allow all manage_options administrators. manage_options remains mandatory; Users -> Profile stays visible.', 'wp-ai-bridge' ); ?></p>
						</div>
					</div>
				</div>
			</section>

			<div class="wab-form-actions">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Settings', 'wp-ai-bridge' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Records an administrative governance change in the audit log.
	 *
	 * @param string               $action      Action identifier.
	 * @param string               $target_type Target type.
	 * @param string               $target_id   Target ID.
	 * @param array<string, mixed> $summary     Summary payload.
	 * @return void
	 */
	private function audit_admin_event( string $action, string $target_type, string $target_id, array $summary ): void {
		if ( ! $this->audit_log ) {
			return;
		}
		$this->audit_log->record(
			array(
				'user_id'        => get_current_user_id(),
				'transport'      => 'admin',
				'tool_name'      => $action,
				'operation_type' => 'system',
				'target_type'    => $target_type,
				'target_id'      => $target_id,
				'status'         => 'success',
				'summary'        => $summary,
			)
		);
	}

	/**
	 * Renders Batch 1 basic environment diagnostics.
	 *
	 * @param bool $http_enabled Whether HTTP transport is enabled.
	 * @return void
	 */
	/**
	 * Collects structured diagnostics, site overview, and cached updates using B7 Step 1 tools without duplication.
	 *
	 * @return array<string, mixed>
	 */
	private function collect_diagnostics_data(): array {
		if ( ! $this->operational_tools ) {
			return array(
				'available' => false,
				'blocking'  => array(),
				'warnings'  => array(),
				'healthy'   => array(),
				'overview'  => array(),
				'updates'   => array(
					'counts' => array( 'core' => 0, 'plugins' => 0, 'themes' => 0, 'total' => 0, 'blocked' => 0 ),
					'cache'  => array(),
					'core'   => array(),
					'plugins' => array(),
					'themes' => array(),
				),
			);
		}

		$diag     = $this->operational_tools->exec_diagnose();
		$overview = $this->operational_tools->exec_site_overview();
		$updates  = $this->operational_tools->exec_list_updates();

		$checks = is_array( $diag['checks'] ?? null ) ? $diag['checks'] : array();
		if ( ! ( function_exists( 'wp_register_ability' ) && function_exists( 'wp_get_abilities' ) ) ) {
			$checks[] = array(
				'id'          => 'abilities_api',
				'label'       => __( 'WordPress Abilities API', 'wp-ai-bridge' ),
				'category'    => 'environment',
				'status'      => 'warn',
				'detail'      => __( 'WordPress Abilities API functions are missing.', 'wp-ai-bridge' ),
				'remediation' => __( 'Upgrade WordPress to 6.9+ so Abilities API is available.', 'wp-ai-bridge' ),
			);
		}
		if ( ! ( extension_loaded( 'json' ) && extension_loaded( 'pcre' ) ) ) {
			$checks[] = array(
				'id'          => 'php_extensions',
				'label'       => __( 'Required PHP Extensions (json, pcre)', 'wp-ai-bridge' ),
				'category'    => 'environment',
				'status'      => 'warn',
				'detail'      => __( 'One or more required PHP extensions (json, pcre) are missing.', 'wp-ai-bridge' ),
				'remediation' => __( 'Enable PHP json and pcre extensions in php.ini.', 'wp-ai-bridge' ),
			);
		}

		$blocking_ids = array( 'wp_version', 'php_version', 'audit_table', 'audit_schema', 'abilities_api', 'php_extensions' );
		$blocking     = array();
		$warnings     = array();
		$healthy      = array();

		foreach ( $checks as $chk ) {
			$cid    = (string) ( $chk['id'] ?? '' );
			$status = (string) ( $chk['status'] ?? 'info' );
			if ( 'warn' === $status && in_array( $cid, $blocking_ids, true ) ) {
				$chk['severity'] = 'blocking';
				$blocking[]      = $chk;
			} elseif ( 'warn' === $status ) {
				$chk['severity'] = 'warning';
				$warnings[]      = $chk;
			} else {
				$chk['severity'] = $status;
				$healthy[]       = $chk;
			}
		}

		return array(
			'available' => true,
			'blocking'  => $blocking,
			'warnings'  => $warnings,
			'healthy'   => $healthy,
			'overview'  => $overview,
			'updates'   => $updates,
		);
	}

	/**
	 * Renders Diagnostics tab (UI-011, FR-015, FR-023).
	 *
	 * @param bool $http_enabled Whether HTTP transport is enabled.
	 * @return void
	 */
	private function render_diagnostics( bool $http_enabled ): void {
		$data = $this->collect_diagnostics_data();
		if ( ! $data['available'] ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Operational diagnostics service is currently unavailable.', 'wp-ai-bridge' ); ?></p>
			</div>
			<?php
			return;
		}

		$blocking     = $data['blocking'];
		$warnings     = $data['warnings'];
		$healthy      = $data['healthy'];
		$overview     = $data['overview'];
		$updates      = $data['updates'];
		$diag_nonce   = wp_create_nonce( 'wab_run_diagnostics' );
		$diag_actions = '<button type="button" id="wab-diag-refresh-btn" class="button button-primary" data-nonce="' . esc_attr( $diag_nonce ) . '">'
			. esc_html__( 'Refresh Diagnostics', 'wp-ai-bridge' )
			. '</button>'
			. '<span id="wab-diag-live" class="wab-live-region" aria-live="polite"></span>';
		$this->render_page_header(
			__( 'Site & Environment Diagnostics', 'wp-ai-bridge' ),
			__( 'Read-only environment, security, and WordPress readiness checks. Zero outbound HTTP requests or state mutations are performed.', 'wp-ai-bridge' ),
			$diag_actions
		);
		?>
		<div class="wab-kpi-grid wab-kpi-grid--3">
			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'Blocking Errors', 'wp-ai-bridge' ); ?></h3>
					<span class="wab-badge <?php echo empty( $blocking ) ? 'wab-badge--ok' : 'wab-badge--error'; ?>">
						<?php echo empty( $blocking ) ? esc_html__( 'Clear', 'wp-ai-bridge' ) : esc_html__( 'Action Required', 'wp-ai-bridge' ); ?>
					</span>
				</div>
				<div class="wab-kpi-value"><?php echo (int) count( $blocking ); ?></div>
			</div>
			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'Optional Warnings', 'wp-ai-bridge' ); ?></h3>
					<span class="wab-badge <?php echo empty( $warnings ) ? 'wab-badge--ok' : 'wab-badge--warn'; ?>">
						<?php echo empty( $warnings ) ? esc_html__( 'None', 'wp-ai-bridge' ) : esc_html__( 'Review', 'wp-ai-bridge' ); ?>
					</span>
				</div>
				<div class="wab-kpi-value"><?php echo (int) count( $warnings ); ?></div>
			</div>
			<div class="wab-card wab-kpi-card">
				<div class="wab-card-header">
					<h3><?php esc_html_e( 'Healthy & Info Checks', 'wp-ai-bridge' ); ?></h3>
					<span class="wab-badge wab-badge--info"><?php esc_html_e( 'Verified', 'wp-ai-bridge' ); ?></span>
				</div>
				<div class="wab-kpi-value"><?php echo (int) ( count( $healthy ) + 1 ); ?></div>
			</div>
		</div>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Blocking Errors', 'wp-ai-bridge' ); ?></h3>
			</div>
			<?php if ( empty( $blocking ) ) : ?>
				<div class="wab-panel-body">
					<div class="notice notice-success inline wab-notice"><p><?php esc_html_e( 'No blocking errors detected.', 'wp-ai-bridge' ); ?></p></div>
				</div>
			<?php else : ?>
				<div class="wab-table-wrap">
					<table class="widefat striped wab-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Check', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Severity', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Details', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Recommended Action', 'wp-ai-bridge' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $blocking as $chk ) : ?>
								<tr>
									<td><strong><?php echo esc_html( (string) $chk['label'] ); ?></strong></td>
									<td><span class="wab-badge wab-badge--error"><?php esc_html_e( 'Blocking Error', 'wp-ai-bridge' ); ?></span></td>
									<td><?php echo esc_html( (string) $chk['detail'] ); ?></td>
									<td><?php echo esc_html( '' !== (string) ( $chk['remediation'] ?? '' ) ? (string) $chk['remediation'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Optional Warnings & Recommendations', 'wp-ai-bridge' ); ?></h3>
			</div>
			<?php if ( empty( $warnings ) ) : ?>
				<div class="wab-panel-body">
					<div class="notice notice-info inline wab-notice"><p><?php esc_html_e( 'No optional warnings detected.', 'wp-ai-bridge' ); ?></p></div>
				</div>
			<?php else : ?>
				<div class="wab-table-wrap">
					<table class="widefat striped wab-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Check', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Severity', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Details', 'wp-ai-bridge' ); ?></th>
								<th><?php esc_html_e( 'Recommended Action', 'wp-ai-bridge' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $warnings as $chk ) : ?>
								<tr>
									<td><strong><?php echo esc_html( (string) $chk['label'] ); ?></strong></td>
									<td><span class="wab-badge wab-badge--warn"><?php esc_html_e( 'Optional Warning', 'wp-ai-bridge' ); ?></span></td>
									<td><?php echo esc_html( (string) $chk['detail'] ); ?></td>
									<td><?php echo esc_html( '' !== (string) ( $chk['remediation'] ?? '' ) ? (string) $chk['remediation'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<h3><?php esc_html_e( 'Healthy & Informational Checks', 'wp-ai-bridge' ); ?></h3>
			</div>
			<div class="wab-table-wrap">
				<table class="widefat striped wab-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Check', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Status', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Details', 'wp-ai-bridge' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><strong><?php esc_html_e( 'HTTP MCP Transport', 'wp-ai-bridge' ); ?></strong></td>
							<td><span class="wab-badge <?php echo $http_enabled ? 'wab-badge--ok' : 'wab-badge--info'; ?>"><?php echo $http_enabled ? esc_html__( 'OK', 'wp-ai-bridge' ) : esc_html__( 'Info', 'wp-ai-bridge' ); ?></span></td>
							<td class="wab-wrap-cell"><?php echo esc_html( $http_enabled ? $this->transport->endpoint_url() : __( 'Disabled in settings', 'wp-ai-bridge' ) ); ?></td>
						</tr>
						<?php foreach ( $healthy as $chk ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $chk['label'] ); ?></strong></td>
								<td>
									<span class="wab-badge <?php echo 'ok' === ( $chk['status'] ?? '' ) ? 'wab-badge--ok' : 'wab-badge--info'; ?>">
										<?php echo 'ok' === ( $chk['status'] ?? '' ) ? esc_html__( 'OK', 'wp-ai-bridge' ) : esc_html__( 'Info', 'wp-ai-bridge' ); ?>
									</span>
								</td>
								<td><?php echo esc_html( (string) $chk['detail'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>

		<?php if ( ! empty( $overview['theme'] ) ) : ?>
			<section class="wab-panel">
				<div class="wab-panel-header">
					<h3><?php esc_html_e( 'Site Configuration Snapshot', 'wp-ai-bridge' ); ?></h3>
				</div>
				<div class="wab-table-wrap">
					<table class="widefat striped wab-table">
						<tbody>
							<tr>
								<th><?php esc_html_e( 'Active Theme', 'wp-ai-bridge' ); ?></th>
								<td><?php echo esc_html( sprintf( '%s (%s)', (string) ( $overview['theme']['name'] ?? '' ), ! empty( $overview['theme']['is_block_theme'] ) ? __( 'Block Theme', 'wp-ai-bridge' ) : __( 'Classic Theme', 'wp-ai-bridge' ) ) ); ?></td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Front Page & Menus', 'wp-ai-bridge' ); ?></th>
								<td>
									<?php
									echo esc_html(
										sprintf(
											'show_on_front=%s · %d menu(s) · %d/%d assigned location(s)',
											(string) ( $overview['front_page']['show_on_front'] ?? 'posts' ),
											(int) ( $overview['menus']['count'] ?? 0 ),
											(int) ( $overview['menus']['assigned_locations'] ?? 0 ),
											(int) ( $overview['menus']['locations_count'] ?? 0 )
										)
									);
									?>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</section>
		<?php endif; ?>

		<section class="wab-panel" id="wab-updates-panel">
			<div class="wab-panel-header">
				<div>
					<h3><?php esc_html_e( 'Pending Updates (Cached Transients)', 'wp-ai-bridge' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Update information is read from cached WordPress transients. No live external checks or package installations are performed.', 'wp-ai-bridge' ); ?></p>
				</div>
			</div>

		<?php
		$cache_info = is_array( $updates['cache'] ?? null ) ? $updates['cache'] : array();
		$upd_rows   = array();
		foreach ( ( $updates['core'] ?? array() ) as $u ) {
			$upd_rows[] = array(
				'type'    => __( 'Core', 'wp-ai-bridge' ),
				'name'    => 'WordPress',
				'current' => (string) ( $u['current_version'] ?? '' ),
				'new'     => (string) ( $u['new_version'] ?? '' ),
				'blocked' => ! empty( $u['blocked'] ),
				'reason'  => (string) ( $u['blocker_reason'] ?? '' ),
			);
		}
		foreach ( ( $updates['plugins'] ?? array() ) as $u ) {
			$upd_rows[] = array(
				'type'    => __( 'Plugin', 'wp-ai-bridge' ),
				'name'    => (string) ( $u['name'] ?? $u['slug'] ?? '' ),
				'current' => (string) ( $u['current_version'] ?? '' ),
				'new'     => (string) ( $u['new_version'] ?? '' ),
				'blocked' => ! empty( $u['blocked'] ),
				'reason'  => (string) ( $u['blocker_reason'] ?? '' ),
			);
		}
		foreach ( ( $updates['themes'] ?? array() ) as $u ) {
			$upd_rows[] = array(
				'type'    => __( 'Theme', 'wp-ai-bridge' ),
				'name'    => (string) ( $u['name'] ?? $u['slug'] ?? '' ),
				'current' => (string) ( $u['current_version'] ?? '' ),
				'new'     => (string) ( $u['new_version'] ?? '' ),
				'blocked' => ! empty( $u['blocked'] ),
				'reason'  => (string) ( $u['blocker_reason'] ?? '' ),
			);
		}
		?>

		<div class="wab-table-wrap">
			<table class="widefat striped wab-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Update Transient', 'wp-ai-bridge' ); ?></th>
						<th><?php esc_html_e( 'Cache Status', 'wp-ai-bridge' ); ?></th>
						<th><?php esc_html_e( 'Last Checked (UTC)', 'wp-ai-bridge' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( array( 'core' => __( 'WordPress Core', 'wp-ai-bridge' ), 'plugins' => __( 'Plugins', 'wp-ai-bridge' ), 'themes' => __( 'Themes', 'wp-ai-bridge' ) ) as $ckey => $clabel ) : ?>
						<?php
						$cstate = (string) ( $cache_info[ $ckey ]['status'] ?? 'missing' );
						$clast  = $cache_info[ $ckey ]['last_checked'] ?? null;
						$cbadge = 'fresh' === $cstate ? 'wab-badge--ok' : ( 'stale' === $cstate ? 'wab-badge--warn' : 'wab-badge--info' );
						?>
						<tr>
							<td><strong><?php echo esc_html( $clabel ); ?></strong></td>
							<td><span class="wab-badge <?php echo esc_attr( $cbadge ); ?>"><?php echo esc_html( $cstate ); ?></span></td>
							<td><?php echo esc_html( null !== $clast ? (string) $clast : __( 'Never / Missing', 'wp-ai-bridge' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<?php if ( empty( $upd_rows ) ) : ?>
			<div class="wab-panel-body">
				<div class="notice notice-info inline wab-notice">
					<p><?php esc_html_e( 'No pending updates found in cached WordPress transients.', 'wp-ai-bridge' ); ?></p>
				</div>
			</div>
		<?php else : ?>
			<div class="wab-table-wrap">
				<table class="widefat striped wab-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Type', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Package', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Current Version', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Available Version', 'wp-ai-bridge' ); ?></th>
							<th><?php esc_html_e( 'Compatibility', 'wp-ai-bridge' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $upd_rows as $ur ) : ?>
							<tr>
								<td><?php echo esc_html( $ur['type'] ); ?></td>
								<td><strong><?php echo esc_html( $ur['name'] ); ?></strong></td>
								<td><?php echo esc_html( '' !== $ur['current'] ? $ur['current'] : '—' ); ?></td>
								<td><?php echo esc_html( $ur['new'] ); ?></td>
								<td>
									<?php if ( $ur['blocked'] ) : ?>
										<span class="wab-badge wab-badge--error"><?php esc_html_e( 'Blocked', 'wp-ai-bridge' ); ?></span>
										<?php echo esc_html( $ur['reason'] ); ?>
									<?php else : ?>
										<span class="wab-badge wab-badge--ok"><?php esc_html_e( 'Compatible', 'wp-ai-bridge' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
		</section>

		<section class="wab-panel">
			<div class="wab-panel-header">
				<div>
					<h3><?php esc_html_e( 'Integrations Overview', 'wp-ai-bridge' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Detailed status and tool controls for Theme Engines, Page Caching, SEO plugins, and Elementor live on the Integrations tab.', 'wp-ai-bridge' ); ?></p>
				</div>
				<a class="button button-secondary" href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'integrations' ), admin_url( 'admin.php' ) ) ); ?>">
					<?php esc_html_e( 'Open Integrations', 'wp-ai-bridge' ); ?>
				</a>
			</div>
		</section>
		<?php
	}
}
