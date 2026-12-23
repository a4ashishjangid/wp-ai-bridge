<?php
/**
 * Optional WP-CLI commands and STDIO JSON-RPC transport (FR-003, FR-016, SEC-003, SEC-004).
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage WP AI Bridge and serve MCP over WP-CLI STDIO.
 */
class CLI_Command {

	/**
	 * Maximum allowed STDIO JSON-RPC frame size in bytes (1 MiB).
	 */
	const MAX_FRAME_BYTES = 1048576;

	/**
	 * Default and maximum row limits for `wp wab logs`.
	 */
	const DEFAULT_LOGS_LIMIT = 20;
	const MAX_LOGS_LIMIT     = 100;

	/**
	 * @var MCP_Server
	 */
	private $server;

	/**
	 * @var Tool_Registry
	 */
	private $registry;

	/**
	 * @var Permission_Engine
	 */
	private $permissions;

	/**
	 * @var Audit_Log
	 */
	private $audit_log;

	/**
	 * @var Auth
	 */
	private $auth;

	/**
	 * @var HTTP_Transport
	 */
	private $transport;

	/**
	 * @var ?Operational_Tools
	 */
	private $operational_tools;

	/**
	 * @var ?Integration_Manager
	 */
	private $integrations;

	/**
	 * Constructor — receives the shared plugin service instances from wab_bootstrap().
	 *
	 * @param MCP_Server           $server            Shared MCP server.
	 * @param Tool_Registry        $registry          Shared tool registry.
	 * @param Permission_Engine    $permissions       Shared permission engine.
	 * @param Audit_Log            $audit_log         Shared audit log.
	 * @param Auth                 $auth              Shared auth manager.
	 * @param HTTP_Transport       $transport         Shared HTTP transport.
	 * @param ?Operational_Tools   $operational_tools Shared operational/diagnostics tools.
	 * @param ?Integration_Manager $integrations      Shared integration manager.
	 */
	public function __construct(
		MCP_Server $server,
		Tool_Registry $registry,
		Permission_Engine $permissions,
		Audit_Log $audit_log,
		Auth $auth,
		HTTP_Transport $transport,
		?Operational_Tools $operational_tools = null,
		?Integration_Manager $integrations = null
	) {
		$this->server            = $server;
		$this->registry          = $registry;
		$this->permissions       = $permissions;
		$this->audit_log         = $audit_log;
		$this->auth              = $auth;
		$this->transport         = $transport;
		$this->operational_tools = $operational_tools;
		$this->integrations      = $integrations;
	}

	/**
	 * Show WP AI Bridge runtime and safety status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab status --user=admin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function status( array $args = array(), array $assoc_args = array() ): void {
		$this->require_admin_cli_auth();

		$paused       = $this->permissions->is_paused() ? 'yes' : 'no';
		$read_only    = $this->permissions->is_read_only() ? 'yes' : 'no';
		$http_enabled = $this->transport->is_enabled() ? 'yes' : 'no';
		$tools_count  = count( $this->registry->list_tools() );
		$cred_count   = count( $this->auth->list_credentials() );

		\WP_CLI::line( 'WP AI Bridge Status' );
		\WP_CLI::line( '  Paused:          ' . $paused );
		\WP_CLI::line( '  Read-Only Mode:  ' . $read_only );
		\WP_CLI::line( '  HTTP Enabled:    ' . $http_enabled );
		\WP_CLI::line( '  Exposed Tools:   ' . (string) $tools_count );
		\WP_CLI::line( '  AI Credentials:  ' . (string) $cred_count );
		\WP_CLI::line( '  STDIO Context:   ' . ( Execution_Context::is_stdio() ? 'active' : 'inactive' ) );
	}

	/**
	 * Run read-only WP AI Bridge environment, schema, transport, and integration diagnostics.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (`table` or `json`). Default: `table`.
	 *
	 * [--strict]
	 * : Exit with a non-zero status code when one or more blocking diagnostic checks fail.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab diagnose --user=admin
	 *     wp wab diagnose --user=admin --format=json --strict
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function diagnose( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$this->require_admin_cli_auth();
		$format = $this->resolve_output_format( $assoc_args );
		$strict = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'strict', false );

		if ( ! $this->operational_tools ) {
			\WP_CLI::error( 'Operational diagnostics service is unavailable.' );
		}

		try {
			$diag = $this->operational_tools->exec_diagnose();
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Diagnostics execution failed: ' . $e->getMessage() );
		}

		if ( is_wp_error( $diag ) ) {
			\WP_CLI::error( $diag->get_error_message() );
		}

		$blocking_ids   = array( 'wp_version', 'php_version', 'audit_table', 'audit_schema', 'abilities_api', 'php_extensions' );
		$checks         = is_array( $diag['checks'] ?? null ) ? $diag['checks'] : array();
		$rows           = array();
		$blocking_count = 0;

		foreach ( $checks as $chk ) {
			$cid    = (string) ( $chk['id'] ?? '' );
			$status = (string) ( $chk['status'] ?? 'info' );
			if ( 'warn' === $status && in_array( $cid, $blocking_ids, true ) ) {
				$severity = 'blocking';
				++$blocking_count;
			} elseif ( 'warn' === $status ) {
				$severity = 'warning';
			} elseif ( 'ok' === $status ) {
				$severity = 'healthy';
			} else {
				$severity = 'info';
			}

			$rows[] = array(
				'id'          => $cid,
				'severity'    => $severity,
				'status'      => $status,
				'label'       => (string) ( $chk['label'] ?? '' ),
				'detail'      => (string) ( $chk['detail'] ?? '' ),
				'remediation' => (string) ( $chk['remediation'] ?? '' ),
			);
		}

		$summary = is_array( $diag['summary'] ?? null ) ? $diag['summary'] : array();
		if ( 'json' === $format ) {
			$payload = array(
				'overall'        => (string) ( $summary['overall'] ?? 'ok' ),
				'blocking_count' => $blocking_count,
				'counts'         => is_array( $summary['counts'] ?? null ) ? $summary['counts'] : array(),
				'checks'         => $rows,
			);
			\WP_CLI::line( (string) wp_json_encode( $payload ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'severity', 'status', 'label', 'detail', 'remediation' ) );
		}

		if ( $strict && $blocking_count > 0 ) {
			\WP_CLI::error( sprintf( 'Diagnostics reported %d blocking check(s).', $blocking_count ) );
		}
	}

	/**
	 * Inspect runtime-detected optional integrations and compatibility status (read-only).
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format (`table` or `json`). Default: `table`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab integrations --user=admin
	 *     wp wab integrations --user=admin --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function integrations( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$this->require_admin_cli_auth();
		$format = $this->resolve_output_format( $assoc_args );

		if ( ! $this->integrations ) {
			\WP_CLI::error( 'Integration manager service is unavailable.' );
		}

		$rows = array();
		foreach ( $this->integrations->get_all() as $adapter ) {
			$status     = $adapter->get_status();
			$active     = ! empty( $status['active'] );
			$compatible = ! empty( $status['compatible'] );
			$failed     = ! empty( $status['failed'] ) || ! empty( $status['error'] );

			if ( $failed ) {
				$state = 'failed';
			} elseif ( $active && $compatible ) {
				$state = 'active';
			} elseif ( $active ) {
				$state = 'incompatible';
			} else {
				$state = 'inactive';
			}

			$rows[] = array(
				'id'         => (string) ( $status['id'] ?? $adapter->get_id() ),
				'name'       => (string) ( $status['name'] ?? $adapter->get_name() ),
				'category'   => (string) ( $status['category'] ?? $adapter->get_category() ),
				'state'      => $state,
				'active'     => 'json' === $format ? $active : ( $active ? 'yes' : 'no' ),
				'compatible' => 'json' === $format ? $compatible : ( $compatible ? 'yes' : 'no' ),
				'version'    => isset( $status['version'] ) ? (string) $status['version'] : '',
			);
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}

		if ( empty( $rows ) ) {
			\WP_CLI::line( 'No integrations registered.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'name', 'category', 'state', 'active', 'compatible', 'version' ) );
	}

	/**
	 * Inspect registered MCP tools, exposure status, and read-only annotations (read-only).
	 *
	 * ## OPTIONS
	 *
	 * [--exposed-only]
	 * : Show only currently exposed tools.
	 *
	 * [--format=<format>]
	 * : Output format (`table` or `json`). Default: `table`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab tools --user=admin
	 *     wp wab tools --user=admin --exposed-only --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function tools( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$this->require_admin_cli_auth();
		$format       = $this->resolve_output_format( $assoc_args );
		$exposed_only = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'exposed-only', false );

		$catalog = $this->registry->list_catalog();
		$rows    = array();
		foreach ( $catalog as $item ) {
			$exposed  = ! empty( $item['exposed'] );
			$readonly = ! empty( $item['readonly'] );
			if ( $exposed_only && ! $exposed ) {
				continue;
			}
			$rows[] = array(
				'name'     => (string) ( $item['name'] ?? '' ),
				'scope'    => ! empty( $item['is_core'] ) ? 'core' : 'third_party',
				'exposure' => $exposed ? 'exposed' : 'default-closed',
				'exposed'  => 'json' === $format ? $exposed : ( $exposed ? 'yes' : 'no' ),
				'readonly' => 'json' === $format ? $readonly : ( $readonly ? 'yes' : 'no' ),
			);
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}

		if ( empty( $rows ) ) {
			\WP_CLI::line( 'No matching tools found.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'scope', 'exposure', 'readonly' ) );
	}

	/**
	 * Inspect recent audit log entries (strictly redacted metadata only, newest first).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : Maximum entries to return (1-100). Default: 20.
	 *
	 * [--status=<status>]
	 * : Filter by status (`success`, `denied`, `failure`).
	 *
	 * [--format=<format>]
	 * : Output format (`table` or `json`). Default: `table`.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab logs --user=admin --limit=10 --status=success
	 *     wp wab logs --user=admin --format=json
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function logs( array $args = array(), array $assoc_args = array() ): void {
		unset( $args );
		$this->require_admin_cli_auth();
		$format = $this->resolve_output_format( $assoc_args );

		$limit = self::DEFAULT_LOGS_LIMIT;
		if ( isset( $assoc_args['limit'] ) ) {
			$raw_limit = trim( (string) $assoc_args['limit'] );
			if ( 1 !== preg_match( '/^\d+$/', $raw_limit ) || (int) $raw_limit < 1 || (int) $raw_limit > self::MAX_LOGS_LIMIT ) {
				\WP_CLI::error( sprintf( 'Invalid --limit value. Provide an integer between 1 and %d.', self::MAX_LOGS_LIMIT ) );
			}
			$limit = (int) $raw_limit;
		}

		$status = '';
		if ( isset( $assoc_args['status'] ) && '' !== trim( (string) $assoc_args['status'] ) ) {
			$raw_status = strtolower( trim( (string) $assoc_args['status'] ) );
			if ( ! in_array( $raw_status, array( 'success', 'denied', 'failure' ), true ) ) {
				\WP_CLI::error( 'Invalid --status value. Supported values: success, denied, failure.' );
			}
			$status = $raw_status;
		}

		try {
			$query_args = array(
				'page'     => 1,
				'per_page' => $limit,
			);
			if ( '' !== $status ) {
				$query_args['status'] = $status;
			}
			$res = $this->audit_log->query_logs( $query_args );
		} catch ( \Throwable $e ) {
			\WP_CLI::error( 'Failed to query audit logs: ' . $e->getMessage() );
		}

		$items = is_array( $res['items'] ?? null ) ? $res['items'] : array();
		$rows  = array();
		foreach ( $items as $row ) {
			// Strictly expose only safe metadata fields; never snapshots, summaries, fingerprints, or secrets.
			$rows[] = array(
				'id'         => (int) ( $row['id'] ?? 0 ),
				'created_at' => (string) ( $row['created_at'] ?? '' ),
				'tool_name'  => (string) ( $row['tool_name'] ?? '' ),
				'transport'  => (string) ( $row['transport'] ?? '' ),
				'status'     => (string) ( $row['status'] ?? '' ),
				'reversible' => (string) ( $row['reversible'] ?? 'not_reversible' ),
			);
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows ) );
			return;
		}

		if ( empty( $rows ) ) {
			\WP_CLI::line( 'No audit log entries found.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'created_at', 'tool_name', 'transport', 'status', 'reversible' ) );
	}

	/**
	 * Enable global Pause (emergency kill switch) across HTTP and STDIO.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab pause --user=admin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function pause( array $args = array(), array $assoc_args = array() ): void {
		$this->require_admin_cli_auth();

		update_option( 'wab_paused', '1', false );
		$this->audit_log->record(
			array(
				'user_id'        => get_current_user_id(),
				'raw_uuid'       => null,
				'transport'      => 'cli',
				'tool_name'      => 'cli/pause',
				'operation_type' => 'update',
				'target_type'    => 'option',
				'target_id'      => 'wab_paused',
				'status'         => 'success',
				'summary'        => array( 'paused' => true ),
			)
		);

		\WP_CLI::success( 'WP AI Bridge is now PAUSED. All HTTP and STDIO MCP execution is blocked.' );
	}

	/**
	 * Disable global Pause so HTTP and STDIO MCP requests can resume.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab resume --user=admin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function resume( array $args = array(), array $assoc_args = array() ): void {
		$this->require_admin_cli_auth();

		update_option( 'wab_paused', '0', false );
		$this->audit_log->record(
			array(
				'user_id'        => get_current_user_id(),
				'raw_uuid'       => null,
				'transport'      => 'cli',
				'tool_name'      => 'cli/resume',
				'operation_type' => 'update',
				'target_type'    => 'option',
				'target_id'      => 'wab_paused',
				'status'         => 'success',
				'summary'        => array( 'paused' => false ),
			)
		);

		\WP_CLI::success( 'WP AI Bridge has RESUMED.' );
	}

	/**
	 * Serve MCP JSON-RPC 2.0 over line-delimited STDIN/STDOUT.
	 *
	 * ## OPTIONS
	 *
	 * [--user=<user>]
	 * : Required WordPress user ID, login, or email for STDIO authorization.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wab mcp serve --user=admin
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function mcp_serve( array $args = array(), array $assoc_args = array() ): void {
		$user_id = $this->resolve_stdio_user( $assoc_args );

		$stdin  = defined( 'STDIN' ) ? STDIN : fopen( 'php://stdin', 'rb' );
		$stdout = defined( 'STDOUT' ) ? STDOUT : fopen( 'php://stdout', 'wb' );
		$stderr = defined( 'STDERR' ) ? STDERR : fopen( 'php://stderr', 'wb' );

		if ( ! is_resource( $stdin ) || ! is_resource( $stdout ) || ! is_resource( $stderr ) ) {
			\WP_CLI::error( 'Unable to open STDIO streams.' );
			return;
		}

		$this->process_stdio_stream( $stdin, $stdout, $stderr, $user_id );
	}

	/**
	 * Processes line-delimited JSON-RPC 2.0 frames from an input stream and writes responses to output stream.
	 *
	 * @param resource $stdin   Readable input stream.
	 * @param resource $stdout  Writable JSON-RPC output stream.
	 * @param resource $stderr  Writable diagnostic stream for stray output.
	 * @param int      $user_id Validated WordPress user ID (> 0).
	 * @return void
	 */
	public function process_stdio_stream( $stdin, $stdout, $stderr, int $user_id ): void {
		if ( $user_id <= 0 ) {
			throw new \InvalidArgumentException( 'STDIO serve requires a positive WordPress user ID.' );
		}

		$prev_display_errors = ini_get( 'display_errors' );
		ini_set( 'display_errors', '0' );
		$prev_user_id        = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $user_id );
		}

		try {
			while ( ! feof( $stdin ) ) {
				$frame = $this->read_bounded_line( $stdin, self::MAX_FRAME_BYTES );
				if ( null === $frame['line'] ) {
					break;
				}

				if ( $frame['oversized'] ) {
					$this->write_json_line(
						$stdout,
						array(
							'jsonrpc' => '2.0',
							'id'      => null,
							'error'   => array(
								'code'    => -32600,
								'message' => sprintf( 'Frame exceeds maximum size of %d bytes.', self::MAX_FRAME_BYTES ),
							),
						)
					);
					continue;
				}

				$trimmed = trim( $frame['line'] );
				if ( '' === $trimmed ) {
					continue;
				}

				$payload = json_decode( $trimmed, true );
				if ( JSON_ERROR_NONE !== json_last_error() ) {
					$this->write_json_line(
						$stdout,
						array(
							'jsonrpc' => '2.0',
							'id'      => null,
							'error'   => array(
								'code'    => -32700,
								'message' => 'Parse error: malformed JSON.',
							),
						)
					);
					continue;
				}

				$response   = null;
				$stray_out  = '';
				$base_level = ob_get_level();

				ob_start();
				Execution_Context::enter_stdio( $user_id );
				try {
					global $wpdb;
					if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'check_connection' ) ) {
						$wpdb->check_connection( false );
					}
					$response = $this->server->dispatch( $payload );
				} catch ( \Throwable $e ) {
					fwrite( $stderr, '[WAB STDIO Error] ' . $e->getMessage() . "\n" );
					$response = array(
						'jsonrpc' => '2.0',
						'id'      => is_array( $payload ) && array_key_exists( 'id', $payload ) ? $payload['id'] : null,
						'error'   => array(
							'code'    => -32603,
							'message' => 'Internal error.',
						),
					);
				} finally {
					Execution_Context::leave_stdio();
					while ( ob_get_level() > $base_level ) {
						$chunk = ob_get_clean();
						if ( is_string( $chunk ) && '' !== $chunk ) {
							$stray_out .= $chunk;
						}
					}
				}

				if ( '' !== $stray_out ) {
					fwrite( $stderr, $stray_out );
					fflush( $stderr );
				}

				if ( null !== $response ) {
					$this->write_json_line( $stdout, $response );
				}
			}
		} finally {
			Execution_Context::leave_stdio();
			if ( function_exists( 'wp_set_current_user' ) ) {
				wp_set_current_user( $prev_user_id );
			}
			if ( false !== $prev_display_errors ) {
				ini_set( 'display_errors', (string) $prev_display_errors );
			}
		}
	}

	/**
	 * Reads a single newline-delimited frame bounded by $max_bytes without buffering unbounded oversized lines.
	 *
	 * @param resource $stream    Readable stream.
	 * @param int      $max_bytes Maximum allowed bytes per line.
	 * @return array{line: ?string, oversized: bool}
	 */
	private function read_bounded_line( $stream, int $max_bytes ): array {
		$buffer    = '';
		$oversized = false;

		while ( ! feof( $stream ) ) {
			$chunk = fgets( $stream, 8192 );
			if ( false === $chunk ) {
				break;
			}

			$has_newline = ( false !== strpos( $chunk, "\n" ) );

			if ( ! $oversized ) {
				if ( strlen( $buffer ) + strlen( $chunk ) > $max_bytes ) {
					$oversized = true;
					$buffer    = '';
				} else {
					$buffer .= $chunk;
				}
			}

			if ( $has_newline ) {
				return array(
					'line'      => $oversized ? '' : $buffer,
					'oversized' => $oversized,
				);
			}
		}

		if ( '' === $buffer && ! $oversized ) {
			return array(
				'line'      => null,
				'oversized' => false,
			);
		}

		return array(
			'line'      => $oversized ? '' : $buffer,
			'oversized' => $oversized,
		);
	}

	/**
	 * Encodes and writes a single JSON-RPC response line to STDOUT.
	 *
	 * @param resource             $stdout  Writable stream.
	 * @param array<string, mixed> $payload Response payload.
	 * @return void
	 */
	private function write_json_line( $stdout, array $payload ): void {
		$encoded = wp_json_encode( $payload );
		if ( false === $encoded ) {
			$raw_id   = array_key_exists( 'id', $payload ) ? $payload['id'] : null;
			$safe_id  = ( is_string( $raw_id ) || is_int( $raw_id ) || null === $raw_id ) ? $raw_id : null;
			$fallback = wp_json_encode(
				array(
					'jsonrpc' => '2.0',
					'id'      => $safe_id,
					'error'   => array(
						'code'    => -32603,
						'message' => 'Internal error.',
					),
				)
			);
			$encoded  = false !== $fallback
				? $fallback
				: '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error."}}';
		}
		fwrite( $stdout, $encoded . "\n" );
		fflush( $stdout );
	}

	/**
	 * Validates and returns the requested WP-CLI output format (`table` or `json`).
	 *
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return string
	 */
	private function resolve_output_format( array $assoc_args ): string {
		$format = isset( $assoc_args['format'] ) ? strtolower( trim( (string) $assoc_args['format'] ) ) : 'table';
		if ( ! in_array( $format, array( 'table', 'json' ), true ) ) {
			\WP_CLI::error( 'Invalid --format value. Supported formats: table, json.' );
		}
		return $format;
	}

	/**
	 * Enforces administrative authorization (`manage_options` + WAB_ADMINS / wab_admins allowlist) for CLI commands.
	 *
	 * @return void
	 */
	private function require_admin_cli_auth(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! user_can( $user_id, 'manage_options' ) ) {
			\WP_CLI::error( 'Administrative authorization required. Pass --user=<admin> with manage_options capability.' );
		}

		$allowed_ids = array();
		if ( defined( 'WAB_ADMINS' ) ) {
			$raw         = WAB_ADMINS;
			$allowed_ids = is_array( $raw ) ? array_map( 'absint', $raw ) : array_map( 'absint', explode( ',', (string) $raw ) );
		} else {
			$opt = get_option( 'wab_admins', array() );
			if ( is_array( $opt ) ) {
				$allowed_ids = array_map( 'absint', $opt );
			}
		}
		$allowed_ids = array_values( array_unique( array_filter( $allowed_ids ) ) );

		if ( ! empty( $allowed_ids ) && ! in_array( $user_id, $allowed_ids, true ) ) {
			\WP_CLI::error( 'Administrative authorization denied by WAB_ADMINS / wab_admins allowlist.' );
		}
	}

	/**
	 * Validates and returns the explicit WordPress user ID for STDIO MCP serve (`SEC-003`).
	 *
	 * Never reads HTTP Application Passwords.
	 *
	 * @param array<string, string> $assoc_args Command associative arguments.
	 * @return int Positive WordPress user ID.
	 */
	private function resolve_stdio_user( array $assoc_args ): int {
		$user_id = get_current_user_id();

		// Support explicit --user passed directly if not already consumed by WP-CLI global runner config.
		if ( $user_id <= 0 && isset( $assoc_args['user'] ) && '' !== (string) $assoc_args['user'] ) {
			$raw_user = (string) $assoc_args['user'];
			$user_obj = is_numeric( $raw_user )
				? get_user_by( 'id', absint( $raw_user ) )
				: get_user_by( 'login', $raw_user );
			if ( ! $user_obj && false !== strpos( $raw_user, '@' ) ) {
				$user_obj = get_user_by( 'email', $raw_user );
			}
			if ( $user_obj instanceof \WP_User && $user_obj->exists() ) {
				wp_set_current_user( $user_obj->ID );
				$user_id = (int) $user_obj->ID;
			}
		}

		if ( $user_id <= 0 ) {
			\WP_CLI::error( 'STDIO MCP requires a valid WordPress user via --user=<username|id>. Anonymous execution (user_id=0) is rejected.' );
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! ( $user instanceof \WP_User ) || ! $user->exists() || ! user_can( $user_id, 'edit_posts' ) ) {
			\WP_CLI::error( 'The specified WordPress user does not exist or lacks required MCP permissions (edit_posts).' );
		}

		return $user_id;
	}
}

if ( class_exists( '\WP_CLI\Dispatcher\CommandNamespace' ) ) {
	/**
	 * Top-level WP-CLI command namespace for WP AI Bridge (`wp wab`).
	 */
	class CLI_Namespace extends \WP_CLI\Dispatcher\CommandNamespace {
	}
}
