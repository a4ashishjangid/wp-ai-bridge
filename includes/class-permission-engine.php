<?php
/**
 * Central Authorization, Capability Ceiling, REST Route Allowlist, Pause/Read-Only, and Rate Limiter.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enforces Batch 2 security boundaries for authenticated tagged AI requests.
 */
class Permission_Engine {

	const RATE_WINDOW_SECONDS    = 60;
	const DEFAULT_UUID_LIMIT     = 60;
	const DEFAULT_IP_LIMIT       = 30;
	const MAX_CONFIGURABLE_LIMIT = 10000;
	const OPTION_POST_TYPES      = 'wab_post_types';

	/**
	 * Concrete WordPress capabilities hard-denied for tagged AI requests (SEC-005).
	 *
	 * Evaluated via map_meta_cap appending `do_not_allow`, which WP_User::has_cap()
	 * enforces for both standard Administrators and Multisite Super Admins.
	 *
	 * @var array<int, string>
	 */
	const DENIED_CAPS = array(
		'install_plugins',
		'delete_plugins',
		'edit_plugins',
		'activate_plugins',
		'install_themes',
		'delete_themes',
		'edit_themes',
		'switch_themes',
		'update_core',
		'edit_files',
		'list_users',
		'create_users',
		'add_users',
		'edit_users',
		'edit_user',
		'promote_users',
		'promote_user',
		'remove_users',
		'remove_user',
		'delete_users',
		'delete_user',
		'unfiltered_html',
		'unfiltered_upload',
		'import',
		'export',
		'manage_network',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'manage_sites',
		'create_sites',
		'delete_sites',
		'upgrade_network',
		'setup_network',
		'view_site_health_checks',
	);

	/**
	 * Additional mutating capabilities denied when Global Read-Only Mode is active (SEC-008).
	 *
	 * @var array<int, string>
	 */
	const READ_ONLY_CAPS = array(
		'edit_posts',
		'publish_posts',
		'delete_posts',
		'edit_others_posts',
		'delete_others_posts',
		'edit_published_posts',
		'delete_published_posts',
		'edit_private_posts',
		'delete_private_posts',
		'edit_pages',
		'publish_pages',
		'delete_pages',
		'edit_others_pages',
		'delete_others_pages',
		'edit_published_pages',
		'delete_published_pages',
		'edit_private_pages',
		'delete_private_pages',
		'upload_files',
		'edit_theme_options',
		'manage_categories',
		'manage_links',
		'edit_css',
		'moderate_comments',
		'edit_comment',
	);

	/**
	 * Option name controlling AI Additional CSS (`edit_css`) permission (default `'0'`, fail-closed).
	 */
	const OPTION_ALLOW_CUSTOM_CSS = 'wab_allow_custom_css';

	/**
	 * Auth manager instance.
	 *
	 * @var Auth
	 */
	private $auth;

	/**
	 * Audit log instance.
	 *
	 * @var ?Audit_Log
	 */
	private $audit_log;

	/**
	 * Constructor.
	 *
	 * @param Auth       $auth      Auth manager.
	 * @param ?Audit_Log $audit_log Audit log.
	 */
	public function __construct( Auth $auth, ?Audit_Log $audit_log = null ) {
		$this->auth      = $auth;
		$this->audit_log = $audit_log;
	}

	/**
	 * Registers capability ceiling, REST route allowlist, and Retry-After header hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'map_meta_cap', array( $this, 'filter_map_meta_cap' ), 999, 3 );
		add_filter( 'rest_pre_dispatch', array( $this, 'filter_rest_pre_dispatch' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'attach_retry_after_header' ), 10, 3 );
	}

	/**
	 * Whether global Pause kill switch is active (FR-008, SEC-007).
	 *
	 * @return bool
	 */
	public function is_paused(): bool {
		return '1' === (string) get_option( 'wab_paused', '0' );
	}

	/**
	 * Whether global Read-Only Mode is active (FR-009, SEC-008).
	 *
	 * @return bool
	 */
	public function is_read_only(): bool {
		return '1' === (string) get_option( 'wab_read_only', '0' );
	}

	/**
	 * Returns configured per-UUID request limit per 60s window.
	 *
	 * @return int
	 */
	public function get_uuid_rate_limit(): int {
		$val = absint( get_option( 'wab_rate_limit_uuid', self::DEFAULT_UUID_LIMIT ) );
		return max( 1, min( self::MAX_CONFIGURABLE_LIMIT, $val > 0 ? $val : self::DEFAULT_UUID_LIMIT ) );
	}

	/**
	 * Returns configured per-IP request limit per 60s window.
	 *
	 * @return int
	 */
	public function get_ip_rate_limit(): int {
		$val = absint( get_option( 'wab_rate_limit_ip', self::DEFAULT_IP_LIMIT ) );
		return max( 1, min( self::MAX_CONFIGURABLE_LIMIT, $val > 0 ? $val : self::DEFAULT_IP_LIMIT ) );
	}

	/**
	 * Determines whether the current request is authenticated via a tagged WAB AI App Password UUID.
	 *
	 * Ordinary human cookie sessions, WP-CLI commands, and untagged App Passwords return false.
	 *
	 * @return bool
	 */
	public function is_ai_http_request(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}
		$uuid = $this->auth->get_authenticated_uuid();
		if ( null === $uuid ) {
			return false;
		}
		return $this->auth->is_tagged_uuid( $user_id, $uuid );
	}

	/**
	 * Determines whether the current request is an AI HTTP or explicit STDIO request.
	 *
	 * @return bool
	 */
	private function is_ai_request(): bool {
		return $this->is_ai_http_request() || Execution_Context::is_stdio();
	}

	/**
	 * Returns the active transport identifier (`http` or `stdio`).
	 *
	 * @return string
	 */
	private function current_transport(): string {
		return Execution_Context::is_stdio() ? 'stdio' : 'http';
	}

	/**
	 * Returns the active AI actor user ID for the current transport.
	 *
	 * @return int
	 */
	private function current_actor_user_id(): int {
		return Execution_Context::is_stdio() ? Execution_Context::stdio_user_id() : get_current_user_id();
	}

	/**
	 * Returns true only when Additional CSS editing (`edit_css`) is explicitly enabled by an administrator.
	 *
	 * @return bool
	 */
	public function is_custom_css_allowed(): bool {
		return '1' === (string) get_option( self::OPTION_ALLOW_CUSTOM_CSS, '0' );
	}

	/**
	 * Enforces the concrete capability ceiling via map_meta_cap for AI HTTP and explicit STDIO requests (SEC-004, SEC-005).
	 *
	 * @param array<int, string> $caps    Resolved primitive capabilities.
	 * @param string             $cap     Requested capability.
	 * @param int                $user_id Target user ID.
	 * @return array<int, string>
	 */
	public function filter_map_meta_cap( array $caps, string $cap, int $user_id ): array {
		$actor_id = $this->current_actor_user_id();
		if ( $user_id <= 0 || $user_id !== $actor_id || ! $this->is_ai_request() ) {
			return $caps;
		}

		if ( 'edit_css' === $cap ) {
			if ( ! $this->is_custom_css_allowed() || $this->is_read_only() || is_multisite() ) {
				$caps[] = 'do_not_allow';
				return $caps;
			}
			// On single-site with explicit admin opt-in, map edit_css to edit_theme_options so
			// unfiltered_html remains strictly denied everywhere else; multisite remains denied.
			return array( 'edit_theme_options' );
		}

		if ( in_array( $cap, self::DENIED_CAPS, true ) || ! empty( array_intersect( $caps, self::DENIED_CAPS ) ) ) {
			$caps[] = 'do_not_allow';
			return $caps;
		}

		if ( $this->is_read_only() ) {
			$ro_caps = self::READ_ONLY_CAPS;
			if ( function_exists( 'get_post_types' ) ) {
				foreach ( get_post_types( array( '_builtin' => false ), 'objects' ) as $pt_obj ) {
					if ( ! $pt_obj instanceof \WP_Post_Type || empty( $pt_obj->cap ) || ! is_object( $pt_obj->cap ) ) {
						continue;
					}
					foreach ( array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'create_posts' ) as $cap_prop ) {
						if ( ! empty( $pt_obj->cap->$cap_prop ) && is_string( $pt_obj->cap->$cap_prop ) ) {
							$pt_cap = $pt_obj->cap->$cap_prop;
							if ( ! in_array( $pt_cap, array( 'manage_options', 'edit_theme_options', 'read', 'read_private_posts' ), true ) ) {
								$ro_caps[] = $pt_cap;
							}
						}
					}
				}
			}
			if ( in_array( $cap, $ro_caps, true ) || ! empty( array_intersect( $caps, $ro_caps ) ) ) {
				$caps[] = 'do_not_allow';
			}
		}

		return $caps;
	}

	/**
	 * Returns configured access level (`none`, `read`, or `edit`) for a custom post type (FR-019).
	 *
	 * Unknown or unconfigured custom post types default to `none`. Core `post`/`page` are not governed here.
	 *
	 * @param string $post_type Post type slug.
	 * @return string `none` | `read` | `edit`
	 */
	public function get_cpt_access( string $post_type ): string {
		$map = get_option( self::OPTION_POST_TYPES, array() );
		if ( ! is_array( $map ) || ! isset( $map[ $post_type ] ) ) {
			return 'none';
		}
		$val = (string) $map[ $post_type ];
		return in_array( $val, array( 'none', 'read', 'edit' ), true ) ? $val : 'none';
	}

	/**
	 * Matches a REST route against registered, REST-enabled custom post types (`_builtin === false`).
	 *
	 * @param string $route REST route string.
	 * @return ?string Matched CPT slug, or null if not a governed CPT route.
	 */
	public function match_governed_cpt_route( string $route ): ?string {
		$types = get_post_types(
			array(
				'_builtin'     => false,
				'show_in_rest' => true,
			),
			'objects'
		);
		foreach ( $types as $slug => $obj ) {
			if ( ! $obj instanceof \WP_Post_Type ) {
				continue;
			}
			$ns   = ! empty( $obj->rest_namespace ) ? trim( (string) $obj->rest_namespace, '/' ) : 'wp/v2';
			$base = ! empty( $obj->rest_base ) ? trim( (string) $obj->rest_base, '/' ) : $slug;
			if ( '' === $base ) {
				continue;
			}
			$pattern = '#^/' . preg_quote( $ns, '#' ) . '/' . preg_quote( $base, '#' ) . '(?:/\d+)?$#';
			if ( 1 === preg_match( $pattern, $route ) ) {
				return (string) $slug;
			}
		}
		return null;
	}

	/**
	 * Enforces Pause, Read-Only, governed CPT REST rules, and default-deny REST allowlist for tagged AI HTTP requests (SEC-006, FR-019).
	 *
	 * Ordinary human REST requests and untagged non-AI REST calls are unaffected.
	 *
	 * @param mixed            $result  Pre-dispatch result.
	 * @param \WP_REST_Server  $server  REST server instance.
	 * @param \WP_REST_Request $request REST request.
	 * @return mixed
	 */
	public function filter_rest_pre_dispatch( $result, \WP_REST_Server $server, \WP_REST_Request $request ) {
		if ( null !== $result || ! $this->is_ai_request() ) {
			return $result;
		}

		if ( $this->is_paused() ) {
			$this->audit_rest_denial( $request, 'wab_paused' );
			return new \WP_Error(
				'wab_paused',
				__( 'WP AI Bridge is currently paused by an administrator.', 'wp-ai-bridge' ),
				array( 'status' => 503 )
			);
		}

		$route = $request->get_route();
		if ( '/wp-ai-bridge/v1/mcp' === $route || 0 === strpos( $route, '/wp-ai-bridge/v1/' ) ) {
			return $result;
		}

		$method = strtoupper( (string) $request->get_method() );
		if ( $this->is_read_only() && ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			$this->audit_rest_denial( $request, 'wab_read_only' );
			return new \WP_Error(
				'wab_read_only',
				__( 'WP AI Bridge is in Read-Only Mode; REST mutations are blocked.', 'wp-ai-bridge' ),
				array( 'status' => 403 )
			);
		}

		$cpt_slug = $this->match_governed_cpt_route( $route );
		if ( null !== $cpt_slug ) {
			if ( 'DELETE' === $method ) {
				$this->audit_rest_denial( $request, 'wab_delete_forbidden' );
				return new \WP_Error(
					'wab_delete_forbidden',
					__( 'Permanent deletion via REST is disabled for WP AI Bridge AI credentials.', 'wp-ai-bridge' ),
					array( 'status' => 403 )
				);
			}

			$access = $this->get_cpt_access( $cpt_slug );
			if ( 'none' === $access ) {
				$this->audit_rest_denial( $request, 'wab_cpt_forbidden' );
				return new \WP_Error(
					'wab_cpt_forbidden',
					__( 'This custom post type is disabled for WP AI Bridge AI credentials.', 'wp-ai-bridge' ),
					array( 'status' => 403 )
				);
			}

			if ( 'read' === $access ) {
				if ( in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
					return $result;
				}
				$this->audit_rest_denial( $request, 'wab_cpt_read_only' );
				return new \WP_Error(
					'wab_cpt_read_only',
					__( 'This custom post type is configured as read-only for WP AI Bridge AI credentials.', 'wp-ai-bridge' ),
					array( 'status' => 403 )
				);
			}

			if ( 'edit' === $access && in_array( $method, array( 'GET', 'HEAD', 'POST', 'PUT', 'PATCH' ), true ) ) {
				return $result;
			}
		}

		// All other non-WAB REST routes remain default-denied for AI UUIDs.
		$this->audit_rest_denial( $request, 'wab_route_forbidden' );
		return new \WP_Error(
			'wab_route_forbidden',
			__( 'This REST route is not allowed for WP AI Bridge AI credentials.', 'wp-ai-bridge' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Records an authenticated AI REST denial in the audit log.
	 *
	 * @param \WP_REST_Request $request    REST request.
	 * @param string           $error_code Error code.
	 * @return void
	 */
	private function audit_rest_denial( \WP_REST_Request $request, string $error_code ): void {
		if ( ! $this->audit_log ) {
			return;
		}
		$route = $request->get_route();
		$this->audit_log->record(
			array(
				'user_id'        => $this->current_actor_user_id(),
				'raw_uuid'       => Execution_Context::is_stdio() ? null : $this->auth->get_authenticated_uuid(),
				'transport'      => $this->current_transport(),
				'tool_name'      => 'rest:' . $route,
				'operation_type' => strtolower( $request->get_method() ),
				'target_type'    => 'rest_route',
				'target_id'      => $route,
				'status'         => 'denied',
				'error_code'     => $error_code,
				'summary'        => array(
					'method' => $request->get_method(),
					'route'  => $route,
				),
			)
		);
	}

	/**
	 * Checks pre-authentication per-IP rate limit (SEC-010).
	 *
	 * Uses REMOTE_ADDR by default and ignores untrusted proxy headers.
	 *
	 * @return true|\WP_Error
	 */
	public function check_ip_rate_limit() {
		$ip = $this->get_client_ip();
		return $this->consume_rate_bucket(
			'wab_rl_ip_' . md5( $ip ),
			$this->get_ip_rate_limit(),
			__( 'Too many requests from this IP address. Please retry later.', 'wp-ai-bridge' )
		);
	}

	/**
	 * Checks post-authentication per-UUID rate limit (SEC-010).
	 *
	 * @param string $uuid Authenticated AI Application Password UUID.
	 * @return true|\WP_Error
	 */
	public function check_uuid_rate_limit( string $uuid ) {
		return $this->consume_rate_bucket(
			'wab_rl_u_' . md5( $uuid ),
			$this->get_uuid_rate_limit(),
			__( 'Rate limit exceeded for this AI credential. Please retry later.', 'wp-ai-bridge' )
		);
	}

	/**
	 * Attaches Retry-After HTTP header whenever a 429 rate-limit error is returned.
	 *
	 * @param \WP_HTTP_Response $response HTTP/REST response.
	 * @param \WP_REST_Server   $server   REST server.
	 * @param \WP_REST_Request  $request  REST request.
	 * @return \WP_HTTP_Response
	 */
	public function attach_retry_after_header( \WP_HTTP_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_HTTP_Response {
		if ( 429 === $response->get_status() ) {
			$data        = $response->get_data();
			$retry_after = self::RATE_WINDOW_SECONDS;
			if ( is_array( $data ) && isset( $data['data']['retry_after'] ) ) {
				$retry_after = max( 1, (int) $data['data']['retry_after'] );
			}
			$response->header( 'Retry-After', (string) $retry_after );
		}
		return $response;
	}

	/**
	 * Resolves client IP strictly from REMOTE_ADDR (never blindly trusts X-Forwarded-For).
	 *
	 * @return string
	 */
	public function get_client_ip(): string {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
			? trim( $_SERVER['REMOTE_ADDR'] )
			: '';

		/**
		 * Optional explicit trusted-proxy IP resolver; defaults to REMOTE_ADDR.
		 *
		 * @param string $remote_addr Raw REMOTE_ADDR value.
		 */
		$ip = apply_filters( 'wab_client_ip', $remote_addr );
		return is_string( $ip ) && '' !== $ip ? $ip : '0.0.0.0';
	}

	/**
	 * Fixed-window transient counter for rate limiting.
	 *
	 * Note: Standard WordPress transients without a persistent object cache are non-atomic
	 * under extreme concurrent bursts, which is an accepted v1 tradeoff without external dependencies.
	 *
	 * @param string $key     Hashed transient key.
	 * @param int    $limit   Max requests per window.
	 * @param string $message Error message on limit exceeded.
	 * @return true|\WP_Error
	 */
	private function consume_rate_bucket( string $key, int $limit, string $message ) {
		$now    = time();
		$bucket = get_transient( $key );

		if ( ! is_array( $bucket ) || ! isset( $bucket['reset'], $bucket['count'] ) || $now >= (int) $bucket['reset'] ) {
			$bucket = array(
				'count' => 1,
				'reset' => $now + self::RATE_WINDOW_SECONDS,
			);
			set_transient( $key, $bucket, self::RATE_WINDOW_SECONDS );
			return true;
		}

		$count = (int) $bucket['count'];
		$reset = (int) $bucket['reset'];
		if ( $count >= $limit ) {
			$retry_after = max( 1, $reset - $now );
			return new \WP_Error(
				'wab_rate_limited',
				$message,
				array(
					'status'      => 429,
					'retry_after' => $retry_after,
				)
			);
		}

		$bucket['count'] = $count + 1;
		set_transient( $key, $bucket, max( 1, $reset - $now ) );
		return true;
	}
}
