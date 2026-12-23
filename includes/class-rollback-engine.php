<?php
/**
 * Batch 5 Rollback Engine Core (FR-013, SEC-013, D-016–D-019).
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Executes snapshot-verified, lock-protected, non-destructive rollbacks for approved B4 operations.
 */
class Rollback_Engine {

	const LOCK_TIMEOUT_SECONDS = 2;
	const SUPPORTED_TOOLS      = array(
		'wab/update-post',
		'wab/create-post',
		'wab/update-media',
		'wab/sideload-media',
		'wab/update-term',
		'wab/update-menu',
	);

	/**
	 * Permission engine instance.
	 *
	 * @var Permission_Engine
	 */
	private $permissions;

	/**
	 * Audit log instance.
	 *
	 * @var Audit_Log
	 */
	private $audit_log;

	/**
	 * Optional auth instance.
	 *
	 * @var ?Auth
	 */
	private $auth;

	/**
	 * Constructor.
	 *
	 * @param Permission_Engine $permissions Permission engine.
	 * @param Audit_Log         $audit_log   Audit log manager.
	 * @param ?Auth             $auth        Optional auth manager.
	 */
	public function __construct( Permission_Engine $permissions, Audit_Log $audit_log, ?Auth $auth = null ) {
		$this->permissions = $permissions;
		$this->audit_log   = $audit_log;
		$this->auth        = $auth;
	}

	/**
	 * Hooks B5 MCP ability registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers `wab/list-changes` and `wab/rollback-change` in the `wab` category (FR-013, D-019).
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		wp_register_ability(
			'wab/list-changes',
			array(
				'label'               => __( 'List Changes', 'wp-ai-bridge' ),
				'description'         => __( 'Lists paginated AI content and rollback history entries without exposing raw snapshots or secrets.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'page'               => array( 'type' => 'integer' ),
						'per_page'           => array( 'type' => 'integer' ),
						'reversible'         => array( 'type' => 'string' ),
						'tool_name'          => array( 'type' => 'string' ),
						'only_unrolled_back' => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_changes' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'wab/rollback-change',
			array(
				'label'               => __( 'Rollback Change', 'wp-ai-bridge' ),
				'description'         => __( 'Safely rolls back an eligible AI-recorded change by audit_id with conflict detection and locking.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'audit_id' => array( 'type' => 'integer' ),
					),
					'required'             => array( 'audit_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_rollback_change' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Executes `wab/list-changes` with bounded pagination and zero snapshot exposure.
	 *
	 * @param array<string, mixed>|null $input Input args.
	 * @return array<string, mixed>
	 */
	public function exec_list_changes( $input ): array {
		$args = is_array( $input ) ? $input : array();
		return $this->list_changes( $args );
	}

	/**
	 * Executes `wab/rollback-change` via `Rollback_Engine::rollback_change()`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_rollback_change( array $input ) {
		$audit_id = isset( $input['audit_id'] ) ? (int) $input['audit_id'] : 0;
		if ( $audit_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A positive integer audit_id is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		$is_stdio  = Execution_Context::is_stdio();
		$transport = $is_stdio ? 'stdio' : 'http';
		$actor_id  = $is_stdio ? Execution_Context::stdio_user_id() : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		return $this->rollback_change( $audit_id, $transport, $actor_id );
	}

	/**
	 * Queries meaningful content/rollback history entries without selecting or exposing snapshots.
	 *
	 * @param array<string, mixed> $args Query arguments (`page`, `per_page`, `reversible`, `tool_name`, `only_unrolled_back`).
	 * @return array<string, mixed>
	 */
	public function list_changes( array $args = array() ): array {
		global $wpdb;

		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;
		$offset   = ( $page - 1 ) * $per_page;
		$blog_id  = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;

		$where  = array(
			'blog_id = %d',
			"operation_type IN ('create', 'update', 'delete', 'rollback')",
			"tool_name NOT LIKE 'admin/%'",
			"tool_name NOT LIKE 'rest:%'",
		);
		$params = array( $blog_id );

		if ( ! empty( $args['reversible'] ) ) {
			$rev = $this->audit_log->normalize_reversibility( $args['reversible'] );
			$where[]  = 'reversible = %s';
			$params[] = $rev;
		}
		if ( ! empty( $args['tool_name'] ) ) {
			$where[]  = 'tool_name = %s';
			$params[] = sanitize_text_field( (string) $args['tool_name'] );
		}
		if ( ! empty( $args['only_unrolled_back'] ) ) {
			$where[] = 'rolled_back_by IS NULL';
		}

		$table     = $this->audit_log->table_name();
		$where_sql = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$row_params = array_merge( $params, array( $per_page, $offset ) );
		$rows       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, created_at, user_id, transport, tool_name, operation_type, target_type, target_id, status, error_code, reversible, rolled_back_by, summary FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$row_params
			),
			ARRAY_A
		);

		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$items[] = array(
					'id'             => (int) $r['id'],
					'created_at'     => (string) $r['created_at'],
					'user_id'        => (int) $r['user_id'],
					'transport'      => (string) $r['transport'],
					'tool_name'      => (string) $r['tool_name'],
					'operation_type' => (string) $r['operation_type'],
					'target_type'    => (string) $r['target_type'],
					'target_id'      => (string) $r['target_id'],
					'status'         => (string) $r['status'],
					'error_code'     => null !== $r['error_code'] ? (string) $r['error_code'] : null,
					'reversible'     => (string) $r['reversible'],
					'rolled_back_by' => null !== $r['rolled_back_by'] ? (int) $r['rolled_back_by'] : null,
					'summary'        => $this->format_safe_change_summary( (string) ( $r['summary'] ?? '' ) ),
				);
			}
		}

		return array(
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/**
	 * Formats a compact, bounded non-secret change summary without snapshots or paths.
	 *
	 * @param string $raw_summary Stored redacted JSON summary.
	 * @return string
	 */
	private function format_safe_change_summary( string $raw_summary ): string {
		if ( '' === $raw_summary ) {
			return '';
		}
		$decoded = json_decode( $raw_summary, true );
		if ( ! is_array( $decoded ) ) {
			return substr( $raw_summary, 0, 256 );
		}
		unset( $decoded['before_snapshot'], $decoded['after_snapshot'], $decoded['raw_uuid'] );
		$compact = wp_json_encode( $decoded );
		if ( false === $compact ) {
			return '';
		}
		return strlen( $compact ) > 512 ? substr( $compact, 0, 509 ) . '...' : $compact;
	}

	/**
	 * Returns safe, field-level before/after diff data for a single eligible audit row (UI-009).
	 *
	 * Never exposes raw snapshots, credentials, secrets, or filesystem paths.
	 *
	 * @param int $audit_id Original audit row ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_safe_diff( int $audit_id ) {
		global $wpdb;

		if ( $audit_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A valid audit record ID is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$table   = $this->audit_log->table_name();
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$row     = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, tool_name, target_type, target_id, status, reversible, rolled_back_by, before_snapshot, after_snapshot FROM {$table} WHERE id = %d AND blog_id = %d LIMIT 1", $audit_id, $blog_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( empty( $row ) ) {
			return new \WP_Error( 'wab_not_found', __( 'Audit record not found.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
		}

		$validated = $this->validate_row_for_rollback( $row );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$tool      = (string) $row['tool_name'];
		$allowlist = $this->get_diff_allowlist( $tool );
		$before    = $validated['before'];
		$after     = $validated['after'];
		$fields    = array();

		foreach ( $allowlist as $key ) {
			$b_val = array_key_exists( $key, $before ) ? $this->stringify_diff_value( $before[ $key ] ) : '—';
			$a_val = array_key_exists( $key, $after ) ? $this->stringify_diff_value( $after[ $key ] ) : '—';
			$fields[] = array(
				'field'   => $key,
				'before'  => $b_val,
				'after'   => $a_val,
				'changed' => ( $b_val !== $a_val ),
			);
		}

		return array(
			'audit_id'       => (int) $row['id'],
			'tool_name'      => $tool,
			'target_type'    => (string) $row['target_type'],
			'target_id'      => (string) $row['target_id'],
			'reversible'     => (string) $row['reversible'],
			'rolled_back_by' => null !== $row['rolled_back_by'] ? (int) $row['rolled_back_by'] : null,
			'fields'         => $fields,
		);
	}

	/**
	 * Returns allowlisted diff fields for each supported B5 operation.
	 *
	 * @param string $tool Tool name.
	 * @return array<int, string>
	 */
	private function get_diff_allowlist( string $tool ): array {
		switch ( $tool ) {
			case 'wab/update-post':
				return array( 'id', 'post_type', 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_modified_gmt' );
			case 'wab/create-post':
				return array( 'exists', 'id', 'post_type', 'post_status', 'post_title', 'post_modified_gmt' );
			case 'wab/update-media':
				return array( 'id', 'title', 'alt', 'caption', 'description', 'post_modified_gmt' );
			case 'wab/sideload-media':
				return array( 'exists', 'id', 'post_type', 'post_status', 'title', 'mime_type', 'post_modified_gmt' );
			case 'wab/update-term':
				return array( 'term_id', 'taxonomy', 'name', 'slug', 'description', 'parent' );
			case 'wab/update-menu':
				return array( 'menu_id', 'name', 'locations', 'items' );
		}
		return array();
	}

	/**
	 * Converts an allowlisted snapshot field value into a bounded plain string for display.
	 *
	 * @param mixed $val Field value.
	 * @return string
	 */
	private function stringify_diff_value( $val ): string {
		if ( is_bool( $val ) ) {
			return $val ? 'true' : 'false';
		}
		if ( is_scalar( $val ) ) {
			$str = (string) $val;
		} else {
			$enc = wp_json_encode( $val );
			$str = false !== $enc ? $enc : '';
		}
		return strlen( $str ) > 2048 ? substr( $str, 0, 2045 ) . '...' : $str;
	}

	/**
	 * Builds an installation-safe MySQL advisory lock name (<= 48 chars) for an audit record.
	 *
	 * @param int $audit_id Original audit row ID.
	 * @return string
	 */
	/**
	 * Builds a MySQL advisory lock name scoped to this install, site, and target resource (falling back to audit ID).
	 *
	 * @param int    $audit_id    Original audit row ID.
	 * @param string $target_type Optional target type (`post`, `term`, `nav_menu`, etc.).
	 * @param string $target_id   Optional target object ID.
	 * @return string
	 */
	public function build_lock_name( int $audit_id, string $target_type = '', string $target_id = '' ): string {
		global $wpdb;
		$db_name = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		$prefix  = ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->base_prefix ) ) ? (string) $wpdb->base_prefix : 'wp_';
		$site_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$install = substr( md5( $db_name . '|' . $prefix ), 0, 12 );

		$norm_type = sanitize_key( $target_type );
		$norm_id   = trim( $target_id );
		if ( '' !== $norm_type && '' !== $norm_id ) {
			return 'wab_rb_' . substr( hash( 'sha256', $install . '|' . $site_id . '|' . $norm_type . '|' . $norm_id ), 0, 40 );
		}

		$safe_id   = max( 0, $audit_id );
		$candidate = 'wab_rb_' . $install . '_' . $site_id . '_' . $safe_id;
		if ( strlen( $candidate ) <= 48 ) {
			return $candidate;
		}
		return 'wab_rb_' . substr( hash( 'sha256', $install . '|' . $site_id . '|' . $safe_id ), 0, 40 );
	}

	/**
	 * Resolves target-scoped lock key for an audit row before acquiring the advisory lock.
	 *
	 * @param int $audit_id Audit row ID.
	 * @param int $blog_id  Site ID.
	 * @return string
	 */
	private function resolve_lock_name_for_audit( int $audit_id, int $blog_id ): string {
		global $wpdb;
		$table = $this->audit_log->table_name();
		$meta  = $wpdb->get_row(
			$wpdb->prepare( "SELECT target_type, target_id FROM {$table} WHERE id = %d AND blog_id = %d LIMIT 1", $audit_id, $blog_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		if ( is_array( $meta ) && ! empty( $meta['target_type'] ) && isset( $meta['target_id'] ) && '' !== (string) $meta['target_id'] ) {
			return $this->build_lock_name( $audit_id, (string) $meta['target_type'], (string) $meta['target_id'] );
		}
		return $this->build_lock_name( $audit_id );
	}

	/**
	 * Executes a snapshot-verified rollback for a given original audit row ID.
	 *
	 * @param int    $audit_id      Original audit record ID.
	 * @param string $transport     Execution transport (`http` | `admin` | `stdio`).
	 * @param int    $actor_user_id Optional acting WordPress user ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function rollback_change( int $audit_id, string $transport = 'http', int $actor_user_id = 0 ) {
		global $wpdb;

		if ( $this->permissions->is_paused() ) {
			return new \WP_Error( 'wab_paused', __( 'WP AI Bridge is currently paused by an administrator.', 'wp-ai-bridge' ), array( 'status' => 503 ) );
		}
		if ( $this->permissions->is_read_only() ) {
			return new \WP_Error( 'wab_read_only', __( 'WP AI Bridge is in Read-Only Mode; rollback mutations are blocked.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}
		if ( $audit_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A valid audit record ID is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$actor_id = $actor_user_id > 0 ? $actor_user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		$blog_id  = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$lock     = $this->resolve_lock_name_for_audit( $audit_id, $blog_id );
		$acquired = $this->acquire_lock( $lock, self::LOCK_TIMEOUT_SECONDS );
		if ( null === $acquired ) {
			return new \WP_Error( 'wab_lock_error', __( 'Unable to acquire rollback advisory lock due to a database error.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}
		if ( '1' !== (string) $acquired ) {
			return new \WP_Error( 'wab_lock_busy', __( 'Another rollback is already in progress for this record. Please retry.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
		}

		try {
			$table   = $this->audit_log->table_name();
			$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
			$row     = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND blog_id = %d LIMIT 1", $audit_id, $blog_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);

			if ( empty( $row ) ) {
				return new \WP_Error( 'wab_not_found', __( 'Audit record not found.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
			}
			if ( ! empty( $row['rolled_back_by'] ) ) {
				return new \WP_Error( 'wab_already_rolled_back', __( 'This operation has already been rolled back.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
			}

			$validated = $this->validate_row_for_rollback( $row );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			$tool   = (string) $row['tool_name'];
			$before = $validated['before'];
			$after  = $validated['after'];

			$auth_ok = $this->check_target_authorization( $tool, $before, $after );
			if ( is_wp_error( $auth_ok ) ) {
				$this->record_rollback_audit( $audit_id, $row, 'denied', $auth_ok->get_error_code(), $transport, $actor_id );
				return $auth_ok;
			}

			// Scenario A recovery: rollback audit row already exists, only original rolled_back_by linkage was missing.
			$existing_rb = $this->find_existing_rollback_row( $audit_id, $blog_id );
			if ( is_wp_error( $existing_rb ) ) {
				return $existing_rb;
			}
			if ( null !== $existing_rb ) {
				$reconciled = $this->link_original_row( $audit_id, $blog_id, (int) $existing_rb['id'] );
				if ( ! $reconciled ) {
					return new \WP_Error( 'wab_linkage_update_failed', __( 'Existing rollback audit record found, but updating rolled_back_by failed.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
				}
				return array(
					'status'            => 'reconciled',
					'scenario'          => 'A',
					'mutated'           => false,
					'original_audit_id' => $audit_id,
					'rollback_audit_id' => (int) $existing_rb['id'],
				);
			}

			$conflict = $this->check_after_snapshot_conflict( $tool, $after );
			if ( is_wp_error( $conflict ) ) {
				$this->record_rollback_audit( $audit_id, $row, 'failure', $conflict->get_error_code(), $transport, $actor_id );
				return $conflict;
			}

			$mutated = $this->execute_mutation( $tool, $before, $after );
			if ( is_wp_error( $mutated ) ) {
				$this->record_rollback_audit( $audit_id, $row, 'failure', $mutated->get_error_code(), $transport, $actor_id );
				return $mutated;
			}

			$rb_audit_id = $this->record_rollback_audit( $audit_id, $row, 'success', null, $transport, $actor_id );
			if ( $rb_audit_id <= 0 ) {
				// Scenario B: mutation completed, audit insert failed -> leave rolled_back_by NULL.
				return new \WP_Error(
					'wab_audit_write_failed',
					__( 'Rollback mutation completed, but recording the rollback audit event failed. Inspect live state before reconciling.', 'wp-ai-bridge' ),
					array( 'status' => 500, 'mutated' => true )
				);
			}

			if ( ! $this->link_original_row( $audit_id, $blog_id, $rb_audit_id ) ) {
				return new \WP_Error(
					'wab_linkage_update_failed',
					__( 'Rollback audit row recorded, but updating rolled_back_by failed.', 'wp-ai-bridge' ),
					array( 'status' => 500, 'rollback_audit_id' => $rb_audit_id )
				);
			}

			return array(
				'status'            => 'rolled_back',
				'mutated'           => true,
				'original_audit_id' => $audit_id,
				'rollback_audit_id' => $rb_audit_id,
				'tool_name'         => $tool,
				'target_type'       => (string) $row['target_type'],
				'target_id'         => (string) $row['target_id'],
			);
		} finally {
			$this->release_lock( $lock );
		}
	}

	/**
	 * Safely reconciles an interrupted rollback (Scenario A or Scenario B) without repeating mutations.
	 *
	 * @param int    $audit_id      Original audit row ID.
	 * @param string $transport     Execution transport.
	 * @param int    $actor_user_id Acting user ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function reconcile_interrupted_rollback( int $audit_id, string $transport = 'admin', int $actor_user_id = 0 ) {
		global $wpdb;

		if ( $audit_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A valid audit record ID is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$actor_id = $actor_user_id > 0 ? $actor_user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		$blog_id  = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		$lock     = $this->resolve_lock_name_for_audit( $audit_id, $blog_id );
		$acquired = $this->acquire_lock( $lock, self::LOCK_TIMEOUT_SECONDS );
		if ( null === $acquired ) {
			return new \WP_Error( 'wab_lock_error', __( 'Unable to acquire rollback advisory lock.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}
		if ( '1' !== (string) $acquired ) {
			return new \WP_Error( 'wab_lock_busy', __( 'Another rollback is already in progress.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
		}

		try {
			$table   = $this->audit_log->table_name();
			$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
			$row     = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND blog_id = %d LIMIT 1", $audit_id, $blog_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);
			if ( empty( $row ) ) {
				return new \WP_Error( 'wab_not_found', __( 'Audit record not found.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
			}
			if ( ! empty( $row['rolled_back_by'] ) ) {
				return new \WP_Error( 'wab_already_rolled_back', __( 'This operation has already been rolled back.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
			}

			// Scenario A: existing rollback audit row found.
			$existing_rb = $this->find_existing_rollback_row( $audit_id, $blog_id );
			if ( is_wp_error( $existing_rb ) ) {
				return $existing_rb;
			}
			if ( null !== $existing_rb ) {
				if ( ! $this->link_original_row( $audit_id, $blog_id, (int) $existing_rb['id'] ) ) {
					return new \WP_Error( 'wab_linkage_update_failed', __( 'Failed to update rolled_back_by.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
				}
				return array(
					'status'            => 'reconciled',
					'scenario'          => 'A',
					'mutated'           => false,
					'original_audit_id' => $audit_id,
					'rollback_audit_id' => (int) $existing_rb['id'],
				);
			}

			// Scenario B: verify live target state already matches expected restored before_snapshot.
			$validated = $this->validate_row_for_rollback( $row );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
			$tool    = (string) $row['tool_name'];
			$before  = $validated['before'];
			$after   = $validated['after'];
			$auth_ok = $this->check_target_authorization( $tool, $before, $after );
			if ( is_wp_error( $auth_ok ) ) {
				return $auth_ok;
			}

			if ( ! $this->matches_restored_state( $tool, $before, $after ) ) {
				return new \WP_Error(
					'wab_reconcile_unsafe',
					__( 'Live target state does not match the expected restored state; safe reconciliation is not possible.', 'wp-ai-bridge' ),
					array( 'status' => 409 )
				);
			}

			$rb_audit_id = $this->record_rollback_audit( $audit_id, $row, 'success', null, $transport, $actor_id, true );
			if ( $rb_audit_id <= 0 ) {
				return new \WP_Error( 'wab_audit_write_failed', __( 'Failed to record reconciled rollback audit row.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}
			if ( ! $this->link_original_row( $audit_id, $blog_id, $rb_audit_id ) ) {
				return new \WP_Error( 'wab_linkage_update_failed', __( 'Failed to update rolled_back_by.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}

			return array(
				'status'            => 'reconciled',
				'scenario'          => 'B',
				'mutated'           => false,
				'original_audit_id' => $audit_id,
				'rollback_audit_id' => $rb_audit_id,
			);
		} finally {
			$this->release_lock( $lock );
		}
	}

	/**
	 * Acquires a session-scoped MySQL advisory lock.
	 *
	 * @param string $lock_name Lock identifier.
	 * @param int    $timeout   Timeout in seconds.
	 * @return mixed `'1'`/`1`, `'0'`/`0`, or `null` on error.
	 */
	private function acquire_lock( string $lock_name, int $timeout ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $timeout ) );
	}

	/**
	 * Releases a session-scoped MySQL advisory lock on the same `$wpdb` connection.
	 *
	 * @param string $lock_name Lock identifier.
	 * @return void
	 */
	private function release_lock( string $lock_name ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	/**
	 * Finds an existing successful rollback audit row referencing `$original_audit_id` via deterministic keyset pagination.
	 *
	 * @param int $original_audit_id Original audit row ID.
	 * @param int $blog_id           Site ID.
	 * @return ?array<string, mixed>|\WP_Error Matching row, null if none exists, or WP_Error on query failure.
	 */
	private function find_existing_rollback_row( int $original_audit_id, int $blog_id ) {
		global $wpdb;
		$table      = $this->audit_log->table_name();
		$like_comma = '%' . $wpdb->esc_like( '"original_audit_id":' . $original_audit_id . ',' ) . '%';
		$like_brace = '%' . $wpdb->esc_like( '"original_audit_id":' . $original_audit_id . '}' ) . '%';
		$batch_size = 50;
		$cursor_id  = null;

		while ( true ) {
			$wpdb->last_error = '';
			if ( null === $cursor_id ) {
				$sql = $wpdb->prepare(
					"SELECT id, summary FROM {$table} WHERE blog_id = %d AND operation_type = 'rollback' AND status = 'success' AND (summary LIKE %s OR summary LIKE %s) ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$blog_id,
					$like_comma,
					$like_brace,
					$batch_size
				);
			} else {
				$sql = $wpdb->prepare(
					"SELECT id, summary FROM {$table} WHERE blog_id = %d AND id < %d AND operation_type = 'rollback' AND status = 'success' AND (summary LIKE %s OR summary LIKE %s) ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$blog_id,
					$cursor_id,
					$like_comma,
					$like_brace,
					$batch_size
				);
			}

			$rows = $wpdb->get_results( $sql, ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				return new \WP_Error(
					'wab_audit_query_failed',
					__( 'Unable to query rollback recovery records.', 'wp-ai-bridge' ),
					array( 'status' => 500 )
				);
			}

			if ( empty( $rows ) ) {
				return null;
			}

			$last_id_in_batch = null;
			foreach ( $rows as $cand ) {
				$row_id = isset( $cand['id'] ) ? (int) $cand['id'] : 0;
				if ( $row_id > 0 && ( null === $last_id_in_batch || $row_id < $last_id_in_batch ) ) {
					$last_id_in_batch = $row_id;
				}
				$sum = json_decode( (string) ( $cand['summary'] ?? '' ), true );
				if (
					is_array( $sum )
					&& array_key_exists( 'original_audit_id', $sum )
					&& is_int( $sum['original_audit_id'] )
					&& $sum['original_audit_id'] === $original_audit_id
				) {
					return $cand;
				}
			}

			if ( count( $rows ) < $batch_size ) {
				return null;
			}
			if ( null === $last_id_in_batch || $last_id_in_batch <= 1 || ( null !== $cursor_id && $last_id_in_batch >= $cursor_id ) ) {
				return null;
			}

			$cursor_id = $last_id_in_batch;
		}
	}

	/**
	 * Atomically sets `rolled_back_by` on the original audit row if still NULL.
	 *
	 * @param int $original_audit_id Original audit ID.
	 * @param int $blog_id           Site ID.
	 * @param int $rollback_audit_id Rollback audit ID.
	 * @return bool
	 */
	private function link_original_row( int $original_audit_id, int $blog_id, int $rollback_audit_id ): bool {
		global $wpdb;
		$table   = $this->audit_log->table_name();
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET rolled_back_by = %d WHERE id = %d AND blog_id = %d AND rolled_back_by IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rollback_audit_id,
				$original_audit_id,
				$blog_id
			)
		);
		return false !== $updated && (int) $updated === 1;
	}

	/**
	 * Validates original audit row eligibility, reversibility, and snapshot integrity.
	 *
	 * @param array<string, mixed> $row Original audit row.
	 * @return array{before: array<string, mixed>, after: array<string, mixed>}|\WP_Error
	 */
	private function validate_row_for_rollback( array $row ) {
		if ( 'success' !== ( $row['status'] ?? '' ) ) {
			return new \WP_Error( 'wab_not_reversible', __( 'Only successful operations can be rolled back.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		$rev = (string) ( $row['reversible'] ?? 'not_reversible' );
		if ( ! in_array( $rev, array( 'reversible', 'conditional' ), true ) ) {
			return new \WP_Error( 'wab_not_reversible', __( 'This operation is marked not reversible.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		$tool = (string) ( $row['tool_name'] ?? '' );
		if ( ! in_array( $tool, self::SUPPORTED_TOOLS, true ) ) {
			return new \WP_Error( 'wab_not_reversible', __( 'This tool does not support rollback.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$raw_before = $row['before_snapshot'] ?? null;
		$raw_after  = $row['after_snapshot'] ?? null;
		if ( ! is_string( $raw_before ) || '' === $raw_before || ! is_string( $raw_after ) || '' === $raw_after ) {
			return new \WP_Error( 'wab_not_reversible', __( 'Required before/after snapshots are missing.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		if ( strlen( $raw_before ) > Audit_Log::MAX_SNAPSHOT_BYTES || strlen( $raw_after ) > Audit_Log::MAX_SNAPSHOT_BYTES ) {
			return new \WP_Error( 'wab_not_reversible', __( 'Snapshot exceeds maximum permitted size.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$before = json_decode( $raw_before, true );
		$after  = json_decode( $raw_after, true );
		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return new \WP_Error( 'wab_not_reversible', __( 'Snapshots are malformed.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		return array(
			'before' => $before,
			'after'  => $after,
		);
	}

	/**
	 * Enforces D-019 target-object capability mapping and runtime Trash preconditions.
	 *
	 * @param string               $tool   Tool name.
	 * @param array<string, mixed> $before Before snapshot.
	 * @param array<string, mixed> $after  After snapshot.
	 * @return true|\WP_Error
	 */
	private function check_target_authorization( string $tool, array $before, array $after ) {
		switch ( $tool ) {
			case 'wab/create-post':
				if ( defined( 'EMPTY_TRASH_DAYS' ) && 0 === (int) EMPTY_TRASH_DAYS ) {
					return new \WP_Error( 'wab_not_reversible', __( 'Trash is disabled (EMPTY_TRASH_DAYS=0); refusing to permanently delete post.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$id   = isset( $after['id'] ) ? absint( $after['id'] ) : 0;
				$post = $id > 0 ? get_post( $id ) : null;
				if ( ! $post instanceof \WP_Post ) {
					return new \WP_Error( 'wab_not_found', __( 'Target post no longer exists.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
				}
				if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) && 'edit' !== $this->permissions->get_cpt_access( $post->post_type ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'Custom post type edit access is required for rollback.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				if ( ! current_user_can( 'delete_post', $post->ID ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to trash this post.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				return true;

			case 'wab/update-post':
				$id   = isset( $before['id'] ) ? absint( $before['id'] ) : 0;
				$post = $id > 0 ? get_post( $id ) : null;
				if ( ! $post instanceof \WP_Post ) {
					return new \WP_Error( 'wab_not_found', __( 'Target post no longer exists.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
				}
				if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) && 'edit' !== $this->permissions->get_cpt_access( $post->post_type ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'Custom post type edit access is required for rollback.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				if ( ! current_user_can( 'edit_post', $post->ID ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit this post.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				return true;

			case 'wab/sideload-media':
				if ( ! defined( 'MEDIA_TRASH' ) || ! MEDIA_TRASH || ( defined( 'EMPTY_TRASH_DAYS' ) && 0 === (int) EMPTY_TRASH_DAYS ) ) {
					return new \WP_Error( 'wab_not_reversible', __( 'Media Trash is disabled; refusing to permanently delete attachment.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$id  = isset( $after['id'] ) ? absint( $after['id'] ) : 0;
				$att = $id > 0 ? get_post( $id ) : null;
				if ( ! $att instanceof \WP_Post || 'attachment' !== $att->post_type ) {
					return new \WP_Error( 'wab_not_found', __( 'Target attachment no longer exists.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
				}
				if ( ! current_user_can( 'delete_post', $att->ID ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to trash this attachment.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				return true;

			case 'wab/update-media':
				$id  = isset( $before['id'] ) ? absint( $before['id'] ) : 0;
				$att = $id > 0 ? get_post( $id ) : null;
				if ( ! $att instanceof \WP_Post || 'attachment' !== $att->post_type ) {
					return new \WP_Error( 'wab_not_found', __( 'Target attachment no longer exists.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
				}
				if ( ! current_user_can( 'edit_post', $att->ID ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit this attachment.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				return true;

			case 'wab/update-term':
				$tax = isset( $before['taxonomy'] ) ? sanitize_key( (string) $before['taxonomy'] ) : '';
				if ( ! in_array( $tax, array( 'category', 'post_tag' ), true ) ) {
					return new \WP_Error( 'wab_not_reversible', __( 'Only standard category and post_tag terms are supported.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$tax_obj = get_taxonomy( $tax );
				if ( ! $tax_obj instanceof \WP_Taxonomy || ! current_user_can( $tax_obj->cap->edit_terms ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit terms in this taxonomy.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				return true;

			case 'wab/update-menu':
				if ( ! current_user_can( 'edit_theme_options' ) ) {
					return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit navigation menus.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
				}
				return true;
		}

		return new \WP_Error( 'wab_not_reversible', __( 'Unsupported rollback operation.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
	}

	/**
	 * Compares live WordPress state against `after_snapshot` to detect external modifications (SEC-013).
	 *
	 * @param string               $tool  Tool name.
	 * @param array<string, mixed> $after Expected post-operation state.
	 * @return true|\WP_Error
	 */
	private function check_after_snapshot_conflict( string $tool, array $after ) {
		switch ( $tool ) {
			case 'wab/create-post':
			case 'wab/update-post':
				$id   = isset( $after['id'] ) ? absint( $after['id'] ) : 0;
				$post = $id > 0 ? get_post( $id ) : null;
				if ( ! $post instanceof \WP_Post || 'trash' === $post->post_status ) {
					return new \WP_Error( 'wab_conflict', __( 'Post was deleted or trashed externally since the AI operation.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
				}
				$expected_gmt     = (string) ( $after['post_modified_gmt'] ?? '' );
				$current_gmt      = (string) $post->post_modified_gmt;
				$content_conflict = array_key_exists( 'post_content', $after ) && (string) $post->post_content !== (string) $after['post_content'];
				$excerpt_conflict = array_key_exists( 'post_excerpt', $after ) && (string) $post->post_excerpt !== (string) $after['post_excerpt'];
				if ( $current_gmt !== $expected_gmt || (string) $post->post_title !== (string) ( $after['post_title'] ?? '' ) || (string) $post->post_status !== (string) ( $after['post_status'] ?? '' ) || $content_conflict || $excerpt_conflict ) {
					return new \WP_Error(
						'wab_conflict',
						__( 'Post was modified externally since the recorded AI operation.', 'wp-ai-bridge' ),
						array(
							'status'                => 409,
							'current_modified_gmt'  => $current_gmt,
							'expected_modified_gmt' => $expected_gmt,
						)
					);
				}
				return true;

			case 'wab/sideload-media':
			case 'wab/update-media':
				$id  = isset( $after['id'] ) ? absint( $after['id'] ) : 0;
				$att = $id > 0 ? get_post( $id ) : null;
				if ( ! $att instanceof \WP_Post || 'attachment' !== $att->post_type || 'trash' === $att->post_status ) {
					return new \WP_Error( 'wab_conflict', __( 'Attachment was deleted or trashed externally.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
				}
				$expected_gmt     = (string) ( $after['post_modified_gmt'] ?? '' );
				$current_gmt      = (string) $att->post_modified_gmt;
				$caption_conflict = array_key_exists( 'caption', $after ) && (string) $att->post_excerpt !== (string) $after['caption'];
				$desc_conflict    = array_key_exists( 'description', $after ) && (string) $att->post_content !== (string) $after['description'];
				if ( $current_gmt !== $expected_gmt || (string) $att->post_title !== (string) ( $after['title'] ?? '' ) || $caption_conflict || $desc_conflict ) {
					return new \WP_Error(
						'wab_conflict',
						__( 'Attachment was modified externally since the recorded AI operation.', 'wp-ai-bridge' ),
						array(
							'status'                => 409,
							'current_modified_gmt'  => $current_gmt,
							'expected_modified_gmt' => $expected_gmt,
						)
					);
				}
				if ( 'wab/update-media' === $tool ) {
					$cur_alt = (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true );
					if ( $cur_alt !== (string) ( $after['alt'] ?? '' ) ) {
						return new \WP_Error( 'wab_conflict', __( 'Attachment alt text was modified externally.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
					}
				}
				return true;

			case 'wab/update-term':
				$term_id = isset( $after['term_id'] ) ? absint( $after['term_id'] ) : 0;
				$tax     = isset( $after['taxonomy'] ) ? sanitize_key( (string) $after['taxonomy'] ) : '';
				$term    = $term_id > 0 ? get_term( $term_id, $tax ) : null;
				if ( ! $term instanceof \WP_Term ) {
					return new \WP_Error( 'wab_conflict', __( 'Term no longer exists.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
				}
				if (
					(string) $term->name !== (string) ( $after['name'] ?? '' )
					|| (string) $term->slug !== (string) ( $after['slug'] ?? '' )
					|| (string) $term->description !== (string) ( $after['description'] ?? '' )
					|| (int) $term->parent !== (int) ( $after['parent'] ?? 0 )
				) {
					return new \WP_Error( 'wab_conflict', __( 'Term was modified externally since the AI operation.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
				}
				return true;

			case 'wab/update-menu':
				$menu_id = isset( $after['menu_id'] ) ? absint( $after['menu_id'] ) : 0;
				$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : null;
				if ( ! $menu instanceof \WP_Term ) {
					return new \WP_Error( 'wab_conflict', __( 'Navigation menu no longer exists.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
				}
				$live = $this->read_live_menu_snapshot( $menu );
				if ( wp_json_encode( $live ) !== wp_json_encode( $after ) ) {
					return new \WP_Error( 'wab_conflict', __( 'Navigation menu was modified externally since the AI operation.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
				}
				return true;
		}

		return new \WP_Error( 'wab_not_reversible', __( 'Unsupported conflict check.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
	}

	/**
	 * Checks whether live target state already matches the expected restored `before_snapshot` (Scenario B).
	 *
	 * @param string               $tool   Tool name.
	 * @param array<string, mixed> $before Expected restored before_snapshot.
	 * @param array<string, mixed> $after  After snapshot (for created object IDs).
	 * @return bool
	 */
	private function matches_restored_state( string $tool, array $before, array $after ): bool {
		switch ( $tool ) {
			case 'wab/create-post':
			case 'wab/sideload-media':
				$id   = isset( $after['id'] ) ? absint( $after['id'] ) : 0;
				$post = $id > 0 ? get_post( $id ) : null;
				return $post instanceof \WP_Post && 'trash' === $post->post_status;

			case 'wab/update-post':
				$id   = isset( $before['id'] ) ? absint( $before['id'] ) : 0;
				$post = $id > 0 ? get_post( $id ) : null;
				return $post instanceof \WP_Post
					&& (string) $post->post_title === (string) ( $before['post_title'] ?? '' )
					&& (string) $post->post_content === (string) ( $before['post_content'] ?? '' )
					&& (string) $post->post_excerpt === (string) ( $before['post_excerpt'] ?? '' )
					&& (string) $post->post_status === (string) ( $before['post_status'] ?? '' );

			case 'wab/update-media':
				$id  = isset( $before['id'] ) ? absint( $before['id'] ) : 0;
				$att = $id > 0 ? get_post( $id ) : null;
				return $att instanceof \WP_Post
					&& (string) $att->post_title === (string) ( $before['title'] ?? '' )
					&& (string) $att->post_excerpt === (string) ( $before['caption'] ?? '' )
					&& (string) $att->post_content === (string) ( $before['description'] ?? '' )
					&& (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ) === (string) ( $before['alt'] ?? '' );

			case 'wab/update-term':
				$term_id = isset( $before['term_id'] ) ? absint( $before['term_id'] ) : 0;
				$tax     = isset( $before['taxonomy'] ) ? sanitize_key( (string) $before['taxonomy'] ) : '';
				$term    = $term_id > 0 ? get_term( $term_id, $tax ) : null;
				return $term instanceof \WP_Term
					&& (string) $term->name === (string) ( $before['name'] ?? '' )
					&& (string) $term->slug === (string) ( $before['slug'] ?? '' )
					&& (string) $term->description === (string) ( $before['description'] ?? '' )
					&& (int) $term->parent === (int) ( $before['parent'] ?? 0 );

			case 'wab/update-menu':
				$menu_id = isset( $before['menu_id'] ) ? absint( $before['menu_id'] ) : 0;
				$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : null;
				if ( ! $menu instanceof \WP_Term ) {
					return false;
				}
				return wp_json_encode( $this->read_live_menu_snapshot( $menu ) ) === wp_json_encode( $before );
		}
		return false;
	}

	/**
	 * Executes the WordPress rollback mutation using only allowlisted snapshot fields.
	 *
	 * @param string               $tool   Tool name.
	 * @param array<string, mixed> $before Before snapshot.
	 * @param array<string, mixed> $after  After snapshot.
	 * @return true|\WP_Error
	 */
	private function execute_mutation( string $tool, array $before, array $after ) {
		switch ( $tool ) {
			case 'wab/create-post':
			case 'wab/sideload-media':
				$id  = isset( $after['id'] ) ? absint( $after['id'] ) : 0;
				$res = wp_trash_post( $id );
				if ( ! $res ) {
					return new \WP_Error( 'wab_rollback_failed', __( 'Failed to move created item to Trash.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
				}
				return true;

			case 'wab/update-post':
				$res = $this->run_with_preserved_kses_suspended(
					function () use ( $before ) {
						return wp_update_post(
							wp_slash(
								array(
									'ID'           => absint( $before['id'] ),
									'post_title'   => (string) ( $before['post_title'] ?? '' ),
									'post_content' => (string) ( $before['post_content'] ?? '' ),
									'post_excerpt' => (string) ( $before['post_excerpt'] ?? '' ),
									'post_status'  => (string) ( $before['post_status'] ?? 'draft' ),
								)
							),
							true
						);
					}
				);
				return is_wp_error( $res ) ? $res : true;

			case 'wab/update-media':
				$id  = absint( $before['id'] );
				$res = $this->run_with_preserved_kses_suspended(
					function () use ( $id, $before ) {
						return wp_update_post(
							wp_slash(
								array(
									'ID'           => $id,
									'post_title'   => (string) ( $before['title'] ?? '' ),
									'post_excerpt' => (string) ( $before['caption'] ?? '' ),
									'post_content' => (string) ( $before['description'] ?? '' ),
								)
							),
							true
						);
					}
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				update_post_meta( $id, '_wp_attachment_image_alt', (string) ( $before['alt'] ?? '' ) );
				return true;

			case 'wab/update-term':
				$res = wp_update_term(
					absint( $before['term_id'] ),
					sanitize_key( (string) $before['taxonomy'] ),
					array(
						'name'        => (string) ( $before['name'] ?? '' ),
						'slug'        => (string) ( $before['slug'] ?? '' ),
						'description' => (string) ( $before['description'] ?? '' ),
						'parent'      => absint( $before['parent'] ?? 0 ),
					)
				);
				return is_wp_error( $res ) ? $res : true;

			case 'wab/update-menu':
				$menu_id = absint( $before['menu_id'] );
				$res     = wp_update_nav_menu_object( $menu_id, array( 'menu-name' => (string) ( $before['name'] ?? '' ) ) );
				if ( is_wp_error( $res ) ) {
					return $res;
				}

				$before_locs = isset( $before['locations'] ) && is_array( $before['locations'] ) ? $before['locations'] : array();
				$after_locs  = isset( $after['locations'] ) && is_array( $after['locations'] ) ? $after['locations'] : array();
				$prev_owners = isset( $before['previous_location_owners'] ) && is_array( $before['previous_location_owners'] ) ? $before['previous_location_owners'] : array();
				$all_locs    = get_nav_menu_locations();
				if ( is_array( $all_locs ) ) {
					foreach ( $after_locs as $loc ) {
						if ( ! in_array( $loc, $before_locs, true ) && isset( $all_locs[ $loc ] ) && (int) $all_locs[ $loc ] === $menu_id ) {
							$prior_owner = isset( $prev_owners[ $loc ] ) ? absint( $prev_owners[ $loc ] ) : 0;
							if ( $prior_owner > 0 && is_nav_menu( $prior_owner ) ) {
								$all_locs[ $loc ] = $prior_owner;
							} else {
								unset( $all_locs[ $loc ] );
							}
						}
					}
					foreach ( $before_locs as $loc ) {
						$all_locs[ (string) $loc ] = $menu_id;
					}
					set_theme_mod( 'nav_menu_locations', $all_locs );
				}

				$before_items = isset( $before['items'] ) && is_array( $before['items'] ) ? $before['items'] : array();
				$after_items  = isset( $after['items'] ) && is_array( $after['items'] ) ? $after['items'] : array();
				$before_ids   = array();
				foreach ( $before_items as $bi ) {
					$iid = absint( $bi['id'] ?? 0 );
					if ( $iid > 0 ) {
						$before_ids[ $iid ] = true;
						$menu_item_data     = array(
							'menu-item-status'    => 'publish',
							'menu-item-title'     => (string) ( $bi['title'] ?? '' ),
							'menu-item-type'      => (string) ( $bi['type'] ?? 'custom' ),
							'menu-item-object'    => (string) ( $bi['object'] ?? '' ),
							'menu-item-object-id' => absint( $bi['object_id'] ?? 0 ),
							'menu-item-parent-id' => absint( $bi['parent'] ?? 0 ),
							'menu-item-position'  => (int) ( $bi['position'] ?? 0 ),
							'menu-item-url'       => (string) ( $bi['url'] ?? '' ),
						);
						$saved = wp_update_nav_menu_item( $menu_id, $iid, $menu_item_data );
						if ( is_wp_error( $saved ) ) {
							return $saved;
						}
					}
				}
				// Remove nav_menu_item posts created solely by the rolled-back AI edit so no orphans remain.
				foreach ( $after_items as $ai ) {
					$aid = absint( $ai['id'] ?? 0 );
					if ( $aid > 0 && ! isset( $before_ids[ $aid ] ) ) {
						if ( 'nav_menu_item' === get_post_type( $aid ) ) {
							wp_delete_post( $aid, true );
						} else {
							wp_remove_object_terms( $aid, $menu_id, 'nav_menu' );
						}
					}
				}
				return true;
		}

		return new \WP_Error( 'wab_not_reversible', __( 'Unsupported rollback execution.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
	}

	/**
	 * Temporarily suspends WordPress KSES filters strictly around a verified rollback `wp_update_post()` call,
	 * restoring exact KSES filter state in `finally` even on `WP_Error` or `\Throwable`.
	 *
	 * Never weakens `Permission_Engine::DENIED_CAPS` or globally disables KSES.
	 *
	 * @param callable $callback Verified `wp_update_post()` restoration callback.
	 * @return mixed
	 */
	private function run_with_preserved_kses_suspended( callable $callback ) {
		$had_kses = function_exists( 'kses_remove_filters' )
			&& function_exists( 'kses_init_filters' )
			&& (
				false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' )
				|| false !== has_filter( 'excerpt_save_pre', 'wp_filter_post_kses' )
				|| false !== has_filter( 'title_save_pre', 'wp_filter_kses' )
			);

		if ( $had_kses ) {
			kses_remove_filters();
		}

		try {
			return $callback();
		} finally {
			if ( $had_kses ) {
				kses_init_filters();
			}
		}
	}

	/**
	 * Reads live navigation menu state in the exact same structure as `Content_Tools::capture_menu_snapshot()`.
	 *
	 * @param \WP_Term $menu Navigation menu term.
	 * @return array<string, mixed>
	 */
	private function read_live_menu_snapshot( \WP_Term $menu ): array {
		$menu_id  = (int) $menu->term_id;
		$locs_raw = get_nav_menu_locations();
		$assigned = array();
		if ( is_array( $locs_raw ) ) {
			foreach ( $locs_raw as $loc_key => $assigned_id ) {
				if ( (int) $assigned_id === $menu_id ) {
					$assigned[] = (string) $loc_key;
				}
			}
		}
		sort( $assigned );

		$items_raw = wp_get_nav_menu_items( $menu_id );
		$items     = array();
		if ( is_array( $items_raw ) ) {
			foreach ( $items_raw as $item ) {
				$items[] = array(
					'id'        => (int) $item->ID,
					'title'     => (string) $item->title,
					'type'      => (string) $item->type,
					'object'    => (string) $item->object,
					'object_id' => (int) $item->object_id,
					'parent'    => (int) $item->menu_item_parent,
					'position'  => (int) $item->menu_order,
					'url'       => (string) $item->url,
				);
			}
		}

		return array(
			'menu_id'   => $menu_id,
			'name'      => (string) $menu->name,
			'locations' => $assigned,
			'items'     => $items,
		);
	}

	/**
	 * Records a rollback audit event and returns the inserted audit row ID (or 0 on failure).
	 *
	 * @param int                  $original_audit_id Original audit row ID.
	 * @param array<string, mixed> $original_row      Original audit row.
	 * @param string               $status            `success` | `failure` | `denied`.
	 * @param ?string              $error_code        Error code or null.
	 * @param string               $transport         Transport name.
	 * @param int                  $actor_id          Acting WordPress user ID.
	 * @param bool                 $reconciled        Whether this row came from Scenario B reconciliation.
	 * @return int Inserted audit row ID or 0 on failure.
	 */
	private function record_rollback_audit(
		int $original_audit_id,
		array $original_row,
		string $status,
		?string $error_code,
		string $transport,
		int $actor_id,
		bool $reconciled = false
	): int {
		global $wpdb;
		$ok = $this->audit_log->record(
			array(
				'user_id'        => $actor_id,
				'raw_uuid'       => $this->auth ? $this->auth->get_authenticated_uuid() : null,
				'transport'      => $transport,
				'tool_name'      => 'wab/rollback-change',
				'operation_type' => 'rollback',
				'target_type'    => (string) ( $original_row['target_type'] ?? '' ),
				'target_id'      => (string) ( $original_row['target_id'] ?? '' ),
				'status'         => $status,
				'error_code'     => $error_code,
				'reversible'     => 'not_reversible',
				'summary'        => array(
					'original_audit_id' => $original_audit_id,
					'original_tool'     => (string) ( $original_row['tool_name'] ?? '' ),
					'actor_user_id'     => $actor_id,
					'reconciled'        => $reconciled,
				),
			)
		);
		if ( ! $ok || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$this->audit_log->mark_tool_audited();
		return (int) $wpdb->insert_id;
	}
}
