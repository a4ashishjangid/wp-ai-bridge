<?php
/**
 * Standalone MCP JSON-RPC 2.0 protocol dispatcher.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles MCP JSON-RPC 2.0 requests (initialize, ping, server/discover, tools/list, tools/call).
 */
class MCP_Server {

	const PROTOCOL_VERSION = '2025-11-25';

	/**
	 * Tool registry instance.
	 *
	 * @var Tool_Registry
	 */
	private $registry;

	/**
	 * Permission engine instance (optional for standalone unit checks).
	 *
	 * @var ?Permission_Engine
	 */
	private $permissions;

	/**
	 * Audit log instance.
	 *
	 * @var ?Audit_Log
	 */
	private $audit_log;

	/**
	 * Auth manager instance.
	 *
	 * @var ?Auth
	 */
	private $auth;

	/**
	 * Constructor.
	 *
	 * @param Tool_Registry      $registry    Tool registry.
	 * @param ?Permission_Engine $permissions Permission engine.
	 * @param ?Audit_Log         $audit_log   Audit log.
	 * @param ?Auth              $auth        Auth manager.
	 */
	public function __construct(
		Tool_Registry $registry,
		?Permission_Engine $permissions = null,
		?Audit_Log $audit_log = null,
		?Auth $auth = null
	) {
		$this->registry    = $registry;
		$this->permissions = $permissions;
		$this->audit_log   = $audit_log;
		$this->auth        = $auth;
	}

	/**
	 * Dispatches a decoded JSON-RPC 2.0 payload.
	 *
	 * Returns null for JSON-RPC notifications (no `id` field).
	 *
	 * @param mixed $payload Decoded JSON payload.
	 * @return ?array<string, mixed>
	 */
	public function dispatch( $payload ): ?array {
		if ( ! is_array( $payload ) || empty( $payload ) || ! $this->is_assoc_array( $payload ) ) {
			return $this->error_response( null, -32600, __( 'Invalid JSON-RPC 2.0 request.', 'wp-ai-bridge' ) );
		}

		$has_id = array_key_exists( 'id', $payload );
		$id     = $has_id ? $payload['id'] : null;
		if ( $has_id && null !== $id && ! is_string( $id ) && ! is_int( $id ) ) {
			return $this->error_response( null, -32600, __( 'Invalid JSON-RPC 2.0 request ID.', 'wp-ai-bridge' ) );
		}

		if ( ! isset( $payload['jsonrpc'] ) || '2.0' !== $payload['jsonrpc'] ) {
			return $this->error_response( $id, -32600, __( 'Invalid JSON-RPC 2.0 version.', 'wp-ai-bridge' ) );
		}

		if ( empty( $payload['method'] ) || ! is_string( $payload['method'] ) ) {
			return $this->error_response( $id, -32600, __( 'Missing JSON-RPC method.', 'wp-ai-bridge' ) );
		}

		if ( array_key_exists( 'params', $payload ) && ! is_array( $payload['params'] ) ) {
			if ( ! $has_id ) {
				return null;
			}
			return $this->error_response( $id, -32602, __( 'Invalid params: expected object or array.', 'wp-ai-bridge' ) );
		}

		$method = $payload['method'];
		$params = isset( $payload['params'] ) && is_array( $payload['params'] ) ? $payload['params'] : array();

		// Notifications (no id) must not produce a JSON-RPC response body.
		if ( ! $has_id ) {
			return null;
		}

		if ( $this->permissions && $this->permissions->is_paused() ) {
			if ( 'tools/call' === $method ) {
				$this->audit_tool_event(
					isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : 'mcp/paused',
					'system',
					'denied',
					'wab_paused',
					array()
				);
			}
			return $this->error_response(
				$id,
				-32000,
				__( 'Service unavailable: WP AI Bridge is currently paused by an administrator.', 'wp-ai-bridge' )
			);
		}

		switch ( $method ) {
			case 'initialize':
				return $this->success_response( $id, $this->handle_initialize( $params ) );

			case 'ping':
				return $this->success_response( $id, new \stdClass() );

			case 'server/discover':
				return $this->success_response( $id, $this->handle_discover() );

			case 'tools/list':
				return $this->success_response(
					$id,
					array(
						'tools' => $this->registry->list_tools(),
					)
				);

			case 'tools/call':
				return $this->handle_tools_call( $id, $params );

			default:
				return $this->error_response(
					$id,
					-32601,
					sprintf(
						/* translators: %s: JSON-RPC method name */
						__( 'Method not found: %s', 'wp-ai-bridge' ),
						$method
					)
				);
		}
	}

	/**
	 * Handles MCP initialize handshake.
	 *
	 * @param array<string, mixed> $params Initialize params.
	 * @return array<string, mixed>
	 */
	private function handle_initialize( array $params ): array {
		$client_version = isset( $params['protocolVersion'] ) && is_string( $params['protocolVersion'] )
			? $params['protocolVersion']
			: self::PROTOCOL_VERSION;

		$supported = array( '2024-11-05', '2025-03-26', '2025-06-18', '2025-11-25' );
		$version   = in_array( $client_version, $supported, true ) ? $client_version : self::PROTOCOL_VERSION;

		return array(
			'protocolVersion' => $version,
			'capabilities'    => array(
				'tools' => array(
					'listChanged' => false,
				),
			),
			'serverInfo'      => array(
				'name'    => 'WP AI Bridge',
				'version' => WAB_VERSION,
			),
		);
	}

	/**
	 * Handles stateless server/discover metadata request.
	 *
	 * @return array<string, mixed>
	 */
	private function handle_discover(): array {
		return array(
			'protocolVersion' => self::PROTOCOL_VERSION,
			'serverInfo'      => array(
				'name'    => 'WP AI Bridge',
				'version' => WAB_VERSION,
			),
			'capabilities'    => array(
				'tools' => array(
					'listChanged' => false,
				),
			),
		);
	}

	/**
	 * Executes an exposed WordPress ability via tools/call.
	 *
	 * @param mixed                $id     JSON-RPC request ID.
	 * @param array<string, mixed> $params Call parameters.
	 * @return array<string, mixed>
	 */
	private function handle_tools_call( $id, array $params ): array {
		$name      = isset( $params['name'] ) && is_string( $params['name'] ) ? $params['name'] : '';
		$arguments = isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array();

		if ( '' === $name ) {
			$this->audit_tool_event( 'unknown', 'system', 'failure', 'invalid_params', array( 'reason' => 'missing_tool_name' ) );
			return $this->error_response( $id, -32602, __( 'Missing tool name.', 'wp-ai-bridge' ) );
		}

		$ability = $this->registry->get_exposed_ability( $name );
		if ( ! $ability ) {
			$this->audit_tool_event( $name, 'system', 'denied', 'tool_not_exposed', array( 'arguments' => $arguments ) );
			return $this->error_response(
				$id,
				-32601,
				sprintf(
					/* translators: %s: Tool name */
					__( 'Unknown or unapproved tool: %s', 'wp-ai-bridge' ),
					$name
				)
			);
		}

		if ( 'wab/rollback-change' === $name ) {
			$op_type = 'rollback';
		} elseif ( 0 === strpos( $name, 'wab/create-' ) || 0 === strpos( $name, 'wab/sideload-' ) ) {
			$op_type = 'create';
		} elseif ( $this->registry->is_readonly( $ability ) ) {
			$op_type = 'read';
		} else {
			$op_type = 'update';
		}

		if ( $this->permissions && $this->permissions->is_read_only() && ! $this->registry->is_readonly( $ability ) ) {
			$this->audit_tool_event( $name, $op_type, 'denied', 'wab_read_only', array( 'arguments' => $arguments ) );
			return $this->tool_error_result(
				$id,
				'wab_read_only',
				__( 'WP AI Bridge is in Read-Only Mode; non-read-only tools are blocked.', 'wp-ai-bridge' )
			);
		}

		$schema = $ability->get_input_schema();
		$input  = ( empty( $arguments ) && empty( $schema ) ) ? null : $arguments;

		if ( $this->audit_log ) {
			$this->audit_log->clear_pending_snapshot();
			$this->audit_log->consume_tool_audited();
		}

		// Core WP_Ability::execute() enforces permission_callback and input_schema validation.
		try {
			$result = $ability->execute( $input );
		} catch ( \Throwable $e ) {
			if ( $this->audit_log ) {
				$this->audit_log->clear_pending_snapshot();
				$this->audit_log->consume_tool_audited();
			}
			$this->audit_tool_event( $name, $op_type, 'failure', 'wab_execution_error', array( 'arguments' => $arguments ) );
			return $this->tool_error_result(
				$id,
				'wab_execution_error',
				__( 'Tool execution failed due to an internal error.', 'wp-ai-bridge' )
			);
		}

		if ( is_wp_error( $result ) ) {
			if ( $this->audit_log ) {
				$this->audit_log->clear_pending_snapshot();
			}
			$code = (string) $result->get_error_code();
			$msg  = $result->get_error_message();
			if ( 'ability_invalid_input' === $code ) {
				$this->audit_tool_event( $name, $op_type, 'failure', $code, array( 'arguments' => $arguments ) );
				return $this->error_response( $id, -32602, $msg );
			}
			if ( 'ability_callback_exception' === $code ) {
				$this->audit_tool_event( $name, $op_type, 'failure', 'wab_execution_error', array( 'arguments' => $arguments ) );
				return $this->tool_error_result(
					$id,
					'wab_execution_error',
					__( 'Tool execution failed due to an internal error.', 'wp-ai-bridge' )
				);
			}
			$status     = in_array( $code, array( 'ability_permission_denied', 'ability_invalid_permissions', 'rest_forbidden' ), true )
				? 'denied'
				: 'failure';
			$error_data = $result->get_error_data();
			$extra      = is_array( $error_data ) ? $error_data : array();
			if ( ! $this->audit_log || ! $this->audit_log->consume_tool_audited() ) {
				$this->audit_tool_event(
					$name,
					$op_type,
					$status,
					$code,
					array_merge(
						array(
							'arguments' => $arguments,
							'message'   => $msg,
						),
						$extra
					)
				);
			}
			return $this->tool_error_result( $id, $code, $msg, $extra );
		}

		if ( ! $this->audit_log || ! $this->audit_log->consume_tool_audited() ) {
			$this->audit_tool_event(
				$name,
				$op_type,
				'success',
				null,
				array(
					'arguments' => $arguments,
					'result'    => $result,
				)
			);
		}

		$encoded = wp_json_encode( $result );
		return $this->success_response(
			$id,
			array(
				'content'           => array(
					array(
						'type' => 'text',
						'text' => false !== $encoded ? $encoded : '{}',
					),
				),
				'structuredContent' => ( is_array( $result ) && ( empty( $result ) || $this->is_assoc_array( $result ) ) ) ? $result : array( 'value' => $result ),
				'isError'           => false,
			)
		);
	}

	/**
	 * Records a single `tools/call` audit event when `Audit_Log` is attached.
	 *
	 * @param string               $tool_name  Tool identifier.
	 * @param string               $op_type    Operation type (`read` | `update` | `system`).
	 * @param string               $status     Outcome (`success` | `failure` | `denied`).
	 * @param ?string              $error_code Error code or null.
	 * @param array<string, mixed> $summary    Summary data (redacted & bounded by Audit_Log).
	 * @return void
	 */
	private function audit_tool_event( string $tool_name, string $op_type, string $status, ?string $error_code, array $summary ): void {
		if ( ! $this->audit_log ) {
			return;
		}
		$snap = ( 'success' === $status ) ? $this->audit_log->consume_pending_snapshot() : null;
		if ( 'success' !== $status ) {
			$this->audit_log->clear_pending_snapshot();
		}

		$is_stdio = Execution_Context::is_stdio();
		$event    = array(
			'user_id'        => $is_stdio ? Execution_Context::stdio_user_id() : ( function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 ),
			'raw_uuid'       => $is_stdio ? null : ( $this->auth ? $this->auth->get_authenticated_uuid() : null ),
			'transport'      => $is_stdio ? 'stdio' : 'http',
			'tool_name'      => $tool_name,
			'operation_type' => $op_type,
			'target_type'    => is_array( $snap ) && ! empty( $snap['target_type'] ) ? (string) $snap['target_type'] : 'ability',
			'target_id'      => is_array( $snap ) && isset( $snap['target_id'] ) ? (string) $snap['target_id'] : $tool_name,
			'status'         => $status,
			'error_code'     => $error_code,
			'summary'        => $summary,
			'reversible'     => is_array( $snap ) && isset( $snap['reversible'] ) ? (string) $snap['reversible'] : 'not_reversible',
		);

		if ( is_array( $snap ) && 'not_reversible' !== $event['reversible'] ) {
			$event['before_snapshot'] = $snap['before_snapshot'] ?? null;
			$event['after_snapshot']  = $snap['after_snapshot'] ?? null;
		}

		$this->audit_log->record( $event );
	}

	/**
	 * Builds an MCP tool execution error result (`isError: true`) without leaking internal details.
	 *
	 * @param mixed                $id      JSON-RPC request ID.
	 * @param string               $code    Safe error code.
	 * @param string               $message Safe error message.
	 * @param array<string, mixed> $extra   Optional safe structured fields (e.g. status: 409, timestamps).
	 * @return array<string, mixed>
	 */
	private function tool_error_result( $id, string $code, string $message, array $extra = array() ): array {
		$payload = array(
			'error'   => $code,
			'message' => $message,
		);
		foreach ( array( 'status', 'current_modified_gmt', 'expected_modified_gmt', 'if_unmodified_since' ) as $safe_key ) {
			if ( array_key_exists( $safe_key, $extra ) ) {
				$payload[ $safe_key ] = $extra[ $safe_key ];
			}
		}
		$encoded = wp_json_encode( $payload );
		return $this->success_response(
			$id,
			array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => false !== $encoded ? $encoded : '{}',
					),
				),
				'isError' => true,
			)
		);
	}

	/**
	 * Builds a JSON-RPC 2.0 success response.
	 *
	 * @param mixed $id     Request ID.
	 * @param mixed $result Result payload.
	 * @return array<string, mixed>
	 */
	private function success_response( $id, $result ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => $result,
		);
	}

	/**
	 * Checks whether a non-empty array is associative (rejects JSON-RPC batch list arrays).
	 *
	 * Uses PHP 7.4-compatible key comparison instead of array_is_list().
	 *
	 * @param array<mixed> $value Array to check.
	 * @return bool
	 */
	private function is_assoc_array( array $value ): bool {
		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	/**
	 * Builds a JSON-RPC 2.0 error response.
	 *
	 * @param mixed  $id      Request ID.
	 * @param int    $code    JSON-RPC error code.
	 * @param string $message Error message.
	 * @return array<string, mixed>
	 */
	private function error_response( $id, int $code, string $message ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}
}
