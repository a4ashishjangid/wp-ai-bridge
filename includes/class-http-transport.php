<?php
/**
 * Streamable HTTP transport for WP AI Bridge MCP server.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes POST /wp-json/wp-ai-bridge/v1/mcp without requiring WP-CLI.
 */
class HTTP_Transport {

	const REST_NAMESPACE = 'wp-ai-bridge/v1';
	const REST_ROUTE     = '/mcp';
	const MAX_BODY_BYTES = 1048576; // 1 MB payload limit (SEC-009).

	/**
	 * MCP server instance.
	 *
	 * @var MCP_Server
	 */
	private $server;

	/**
	 * Permission engine instance.
	 *
	 * @var ?Permission_Engine
	 */
	private $permissions;

	/**
	 * Auth manager instance.
	 *
	 * @var ?Auth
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
	 * @param MCP_Server         $server      MCP server.
	 * @param ?Permission_Engine $permissions Permission engine.
	 * @param ?Auth              $auth        Auth manager.
	 * @param ?Audit_Log         $audit_log   Audit log.
	 */
	public function __construct( MCP_Server $server, ?Permission_Engine $permissions = null, ?Auth $auth = null, ?Audit_Log $audit_log = null ) {
		$this->server      = $server;
		$this->permissions = $permissions;
		$this->auth        = $auth;
		$this->audit_log   = $audit_log;
	}

	/**
	 * Registers REST API initialization hook.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_send_cors_headers', array( $this, 'filter_rest_send_cors_headers' ), 999 );
	}

	/**
	 * Suppresses permissive WordPress core REST CORS headers on the WAB MCP endpoint.
	 *
	 * @param bool $value Whether WordPress should send default REST CORS headers.
	 * @return bool
	 */
	public function filter_rest_send_cors_headers( bool $value ): bool {
		$rest_route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] )
			? $GLOBALS['wp']->query_vars['rest_route']
			: '';
		$req_uri    = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? $_SERVER['REQUEST_URI']
			: '';
		$target     = '/' . self::REST_NAMESPACE . self::REST_ROUTE;
		if ( $rest_route === $target || false !== strpos( $req_uri, $target ) ) {
			return false;
		}
		return $value;
	}

	/**
	 * Whether the HTTP MCP endpoint is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return '1' === (string) get_option( 'wab_http_enabled', '1' );
	}

	/**
	 * Returns the full MCP HTTP endpoint URL.
	 *
	 * @return string
	 */
	public function endpoint_url(): string {
		return rest_url( self::REST_NAMESPACE . self::REST_ROUTE );
	}

	/**
	 * Registers POST and GET handlers on /wp-json/wp-ai-bridge/v1/mcp.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE, // POST
					'callback'            => array( $this, 'handle_post' ),
					'permission_callback' => array( $this, 'check_permissions' ),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE, // GET
					'callback'            => array( $this, 'handle_get' ),
					'permission_callback' => array( $this, 'check_permissions' ),
				),
			)
		);
	}

	/**
	 * Fail-closed permission callback for HTTP MCP requests (B2 dedicated AI UUID model).
	 *
	 * Order: IP rate limit -> HTTP enabled -> Global Pause -> Origin -> Auth -> Tagged AI UUID -> UUID rate limit.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool|\WP_Error
	 */
	public function check_permissions( \WP_REST_Request $request ) {
		if ( $this->permissions ) {
			$ip_limit = $this->permissions->check_ip_rate_limit();
			if ( is_wp_error( $ip_limit ) ) {
				if ( is_user_logged_in() ) {
					$this->audit_security_denial( 'http/rate_limit', 'wab_rate_limited' );
				}
				return $ip_limit;
			}
		}

		if ( ! $this->is_enabled() ) {
			return new \WP_Error(
				'wab_http_disabled',
				__( 'WP AI Bridge HTTP transport is disabled.', 'wp-ai-bridge' ),
				array( 'status' => 503 )
			);
		}

		if ( $this->permissions && $this->permissions->is_paused() ) {
			if ( is_user_logged_in() ) {
				$this->audit_security_denial( 'http/mcp', 'wab_paused' );
			}
			return new \WP_Error(
				'wab_paused',
				__( 'WP AI Bridge is currently paused by an administrator.', 'wp-ai-bridge' ),
				array( 'status' => 503 )
			);
		}

		if ( ! $this->validate_origin( $request ) ) {
			if ( is_user_logged_in() ) {
				$this->audit_security_denial( 'http/mcp', 'wab_invalid_origin' );
			}
			return new \WP_Error(
				'wab_invalid_origin',
				__( 'Origin header is not allowed.', 'wp-ai-bridge' ),
				array( 'status' => 403 )
			);
		}

		if ( ! is_user_logged_in() ) {
			// Routine unauthenticated 401 probes are intentionally not persisted (D-013).
			return new \WP_Error(
				'wab_unauthorized',
				__( 'Authentication is required.', 'wp-ai-bridge' ),
				array( 'status' => 401 )
			);
		}

		if ( $this->permissions && $this->auth ) {
			$uuid = $this->auth->get_authenticated_uuid();
			if ( null === $uuid || ! $this->auth->is_tagged_uuid( get_current_user_id(), $uuid ) ) {
				$this->audit_security_denial( 'http/auth', 'wab_untagged_credential', $uuid );
				return new \WP_Error(
					'wab_untagged_credential',
					__( 'A dedicated WP AI Bridge AI Application Password is required.', 'wp-ai-bridge' ),
					array( 'status' => 403 )
				);
			}

			$uuid_limit = $this->permissions->check_uuid_rate_limit( $uuid );
			if ( is_wp_error( $uuid_limit ) ) {
				$this->audit_security_denial( 'http/rate_limit', 'wab_rate_limited', $uuid );
				return $uuid_limit;
			}
			return true;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'wab_forbidden',
				__( 'Insufficient permissions for WP AI Bridge.', 'wp-ai-bridge' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Records an authenticated HTTP transport security denial.
	 *
	 * @param string  $tool_name  Action/endpoint identifier.
	 * @param string  $error_code Error code.
	 * @param ?string $raw_uuid   Optional raw UUID for fingerprinting.
	 * @return void
	 */
	private function audit_security_denial( string $tool_name, string $error_code, ?string $raw_uuid = null ): void {
		if ( ! $this->audit_log ) {
			return;
		}
		$uuid = $raw_uuid ?? ( $this->auth ? $this->auth->get_authenticated_uuid() : null );
		$this->audit_log->record(
			array(
				'user_id'        => get_current_user_id(),
				'raw_uuid'       => $uuid,
				'transport'      => 'http',
				'tool_name'      => $tool_name,
				'operation_type' => 'system',
				'target_type'    => 'http_endpoint',
				'target_id'      => self::REST_NAMESPACE . self::REST_ROUTE,
				'status'         => 'denied',
				'error_code'     => $error_code,
				'summary'        => array(
					'error' => $error_code,
				),
			)
		);
	}

	/**
	 * Validates the HTTP Origin header when present to prevent DNS rebinding (SEC-009).
	 * Non-browser MCP clients that omit Origin are permitted.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool
	 */
	public function validate_origin( \WP_REST_Request $request ): bool {
		$origin = $request->get_header( 'origin' );
		if ( null === $origin || '' === trim( (string) $origin ) ) {
			return true;
		}
		$parsed = $this->normalize_origin_parts( (string) $origin );
		if ( null === $parsed ) {
			return false;
		}

		foreach ( array( home_url(), site_url() ) as $allowed_url ) {
			$allowed = $this->normalize_origin_parts( (string) $allowed_url );
			if (
				null !== $allowed
				&& $parsed['scheme'] === $allowed['scheme']
				&& $parsed['host'] === $allowed['host']
				&& $parsed['port'] === $allowed['port']
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parses a URL/Origin into normalized scheme, lowercase host, and effective port.
	 *
	 * @param string $url URL or Origin header value.
	 * @return ?array{scheme: string, host: string, port: int}
	 */
	private function normalize_origin_parts( string $url ): ?array {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}
		$host = strtolower( (string) $parts['host'] );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( $port <= 0 ) {
			return null;
		}
		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
		);
	}

	/**
	 * Handles GET requests: SSE server-push is not supported in PHP-FPM; returns 405.
	 *
	 * @return \WP_REST_Response
	 */
	public function handle_get(): \WP_REST_Response {
		$response = new \WP_REST_Response(
			array(
				'code'    => 'wab_method_not_allowed',
				'message' => __( 'GET SSE stream is not supported; send JSON-RPC requests via POST.', 'wp-ai-bridge' ),
			),
			405
		);
		$response->header( 'Allow', 'POST' );
		return $response;
	}

	/**
	 * Handles POST JSON-RPC 2.0 requests.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function handle_post( \WP_REST_Request $request ): \WP_REST_Response {
		$raw = $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return new \WP_REST_Response(
				array(
					'jsonrpc' => '2.0',
					'id'      => null,
					'error'   => array(
						'code'    => -32600,
						'message' => __( 'Request payload exceeds maximum allowed size.', 'wp-ai-bridge' ),
					),
				),
				413
			);
		}

		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new \WP_REST_Response(
				array(
					'jsonrpc' => '2.0',
					'id'      => null,
					'error'   => array(
						'code'    => -32700,
						'message' => __( 'Parse error: invalid JSON.', 'wp-ai-bridge' ),
					),
				),
				400
			);
		}

		$result = $this->server->dispatch( $decoded );
		if ( null === $result ) {
			return new \WP_REST_Response( null, 202 );
		}

		return new \WP_REST_Response( $result, 200 );
	}
}
