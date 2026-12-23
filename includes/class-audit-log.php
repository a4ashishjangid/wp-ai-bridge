<?php
/**
 * Local Audit Log persistence, pre-persistence redaction, 64 KiB deterministic JSON reduction,
 * credential fingerprinting, and WP-Cron retention pruning.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the local `{$wpdb->prefix}wab_audit_log` table (FR-012, NFR-008, NFR-010, NFR-011, SEC-012).
 */
class Audit_Log {

	const DB_VERSION                 = '1.1.0';
	const OPTION_DB_VERSION          = 'wab_db_version';
	const OPTION_RETENTION_DAYS      = 'wab_audit_retention_days';
	const DEFAULT_RETENTION          = 30;
	const MAX_SUMMARY_BYTES          = 65536;   // Strict 64 KiB application-level B3 summary cap.
	const MAX_SNAPSHOT_BYTES         = 1048576; // Hard 1 MB B5 per-snapshot serialized cap.
	const MAX_REDACT_DEPTH           = 12;      // Max recursion depth during pre-serialization redaction.
	const MAX_REDACT_ITEMS_PER_LEVEL = 100;     // Max entries processed per array/object level.
	const MAX_REDACT_TOTAL_NODES     = 500;     // Max total nodes processed per audit summary.
	const MAX_REDACT_STRING_BYTES    = 8192;    // Max string bytes passed through regex scrubbing.
	const CRON_HOOK                  = 'wab_prune_audit_log';
	const REVERSIBLE_STATES          = array( 'reversible', 'conditional', 'not_reversible' );

	/**
	 * Sensitive key fragments redacted recursively before persistence.
	 *
	 * @var array<int, string>
	 */
	const SENSITIVE_KEYS = array(
		'password',
		'passwd',
		'pwd',
		'secret',
		'token',
		'api_key',
		'apikey',
		'authorization',
		'x-wab-authorization',
		'cookie',
		'nonce',
		'_wpnonce',
		'license',
		'private_key',
		'client_secret',
		'access_token',
		'refresh_token',
	);

	/**
	 * Recursion guard so audit failures never trigger recursive audit writes.
	 *
	 * @var bool
	 */
	private $recording = false;

	/**
	 * Request-scoped correlation ID.
	 *
	 * @var string
	 */
	private $correlation_id = '';

	/**
	 * Resource accounting from the most recent encode/redact pass.
	 *
	 * @var array{nodes: int, truncated: bool}
	 */
	private $last_redact_stats = array(
		'nodes'     => 0,
		'truncated' => false,
	);

	/**
	 * Request-scoped staged snapshot context from an executing tool for the next audit row.
	 *
	 * @var ?array<string, mixed>
	 */
	private $pending_snapshot = null;

	/**
	 * Whether the currently executing tool already wrote its own audit record.
	 *
	 * @var bool
	 */
	private $tool_audited = false;

	/**
	 * Registers WP-Cron pruning hook.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::CRON_HOOK, array( $this, 'prune_expired' ) );
	}

	/**
	 * Returns the per-site audit table name using `$wpdb->prefix`.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wab_audit_log';
	}

	/**
	 * Installs or upgrades the 14-column B3-only audit table via `dbDelta()`.
	 *
	 * @return void
	 */
	public function maybe_install_schema(): void {
		$installed = (string) get_option( self::OPTION_DB_VERSION, '' );
		if ( self::DB_VERSION === $installed ) {
			return;
		}
		$this->install_schema();
	}

	/**
	 * Runs `dbDelta()` for `{$wpdb->prefix}wab_audit_log` (B3 14 columns + B5 4 snapshot/rollback columns).
	 *
	 * @return void
	 */
	public function install_schema(): void {
		global $wpdb;

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table           = $this->table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 1,
			correlation_id varchar(64) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			credential_uuid varchar(64) NULL,
			transport varchar(16) NOT NULL DEFAULT 'http',
			tool_name varchar(191) NOT NULL DEFAULT '',
			operation_type varchar(32) NOT NULL DEFAULT 'system',
			target_type varchar(64) NOT NULL DEFAULT '',
			target_id varchar(191) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT 'success',
			error_code varchar(64) NULL,
			summary mediumtext NULL,
			reversible varchar(20) NOT NULL DEFAULT 'not_reversible',
			before_snapshot longtext NULL,
			after_snapshot longtext NULL,
			rolled_back_by bigint(20) unsigned NULL,
			PRIMARY KEY  (id),
			KEY idx_created_at (created_at),
			KEY idx_blog_created (blog_id, created_at),
			KEY idx_user_id (user_id),
			KEY idx_tool_status (tool_name, status)
		) {$charset_collate};";

		dbDelta( $sql );
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, false );
	}

	/**
	 * Schedules daily WP-Cron retention cleanup without creating duplicate schedules.
	 *
	 * @return void
	 */
	public function ensure_cron_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedules the daily retention cleanup cron event on plugin deactivation.
	 *
	 * @return void
	 */
	public function unschedule_cron(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		while ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
			$timestamp = wp_next_scheduled( self::CRON_HOOK );
		}
	}

	/**
	 * Returns configured retention days (default 30, bounded [1, 3650]).
	 *
	 * @return int
	 */
	public function get_retention_days(): int {
		$days = absint( get_option( self::OPTION_RETENTION_DAYS, self::DEFAULT_RETENTION ) );
		return max( 1, min( 3650, $days > 0 ? $days : self::DEFAULT_RETENTION ) );
	}

	/**
	 * Returns a consistent correlation ID for the current PHP request.
	 *
	 * @return string
	 */
	public function get_correlation_id(): string {
		if ( '' === $this->correlation_id ) {
			if ( function_exists( 'wp_generate_uuid4' ) ) {
				$this->correlation_id = wp_generate_uuid4();
			} else {
				$this->correlation_id = md5( uniqid( 'wab_', true ) );
			}
		}
		return $this->correlation_id;
	}

	/**
	 * Computes the masked + deterministic non-reversible HMAC-SHA256 fingerprint of a UUID.
	 *
	 * Note: Uses `wp_salt('auth')`. Rotating WordPress auth salts changes newly computed
	 * fingerprints and breaks correlation with historical rows (accepted B3 tradeoff).
	 *
	 * @param ?string $uuid Raw Application Password UUID.
	 * @return ?string Compact `…<last4>:<16-hex-hmac>` string, or null when empty.
	 */
	public function fingerprint_uuid( ?string $uuid ): ?string {
		if ( null === $uuid || '' === $uuid ) {
			return null;
		}
		$clean  = (string) $uuid;
		$last4  = strlen( $clean ) <= 4 ? $clean : substr( $clean, -4 );
		$salt   = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'wab-fallback-salt';
		$digest = substr( hash_hmac( 'sha256', $clean, $salt ), 0, 16 );
		return '…' . $last4 . ':' . $digest;
	}

	/**
	 * Extracts the short masked UI reference (`…xxxx`) from a stored fingerprint or raw UUID.
	 *
	 * @param ?string $stored Stored `credential_uuid` value.
	 * @return string
	 */
	public function mask_stored_credential( ?string $stored ): string {
		if ( null === $stored || '' === $stored ) {
			return '—';
		}
		$pos = strpos( $stored, ':' );
		if ( false !== $pos ) {
			return substr( $stored, 0, $pos );
		}
		$len = strlen( $stored );
		return $len <= 4 ? '…' . $stored : '…' . substr( $stored, -4 );
	}

	/**
	 * Records an audit event with pre-persistence redaction and deterministic 64 KiB JSON cap.
	 *
	 * Best-effort: `$wpdb->insert()` failures never throw, recurse, or break MCP execution.
	 *
	 * @param array<string, mixed> $event Event fields.
	 * @return bool True if persisted, false on failure or guard skip.
	 */
	public function record( array $event ): bool {
		if ( $this->recording ) {
			return false;
		}

		$this->recording = true;
		try {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return false;
			}

			$summary_data = isset( $event['summary'] ) ? $event['summary'] : array();
			$summary_json = $this->encode_bounded_summary( $summary_data );

			$reversible  = $this->normalize_reversibility( $event['reversible'] ?? 'not_reversible' );
			$before_json = null;
			$after_json  = null;
			if ( 'not_reversible' !== $reversible ) {
				$has_before = array_key_exists( 'before_snapshot', $event ) && null !== $event['before_snapshot'];
				$has_after  = array_key_exists( 'after_snapshot', $event ) && null !== $event['after_snapshot'];
				if ( $has_before ) {
					$before_json = $this->encode_snapshot( $event['before_snapshot'] );
				}
				if ( $has_after ) {
					$after_json = $this->encode_snapshot( $event['after_snapshot'] );
				}
				// Never persist partial snapshots if any provided snapshot fails serialization or exceeds 1 MB.
				if ( ( $has_before && null === $before_json ) || ( $has_after && null === $after_json ) ) {
					$reversible  = 'not_reversible';
					$before_json = null;
					$after_json  = null;
				}
			}

			$rolled_back_by = isset( $event['rolled_back_by'] ) && (int) $event['rolled_back_by'] > 0
				? (int) $event['rolled_back_by']
				: null;

			$raw_uuid    = isset( $event['raw_uuid'] ) && is_string( $event['raw_uuid'] ) ? $event['raw_uuid'] : null;
			$fingerprint = isset( $event['credential_uuid'] ) && is_string( $event['credential_uuid'] )
				? $event['credential_uuid']
				: $this->fingerprint_uuid( $raw_uuid );

			$row = array(
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				'blog_id'         => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
				'correlation_id'  => substr( (string) ( $event['correlation_id'] ?? $this->get_correlation_id() ), 0, 64 ),
				'user_id'         => isset( $event['user_id'] ) ? max( 0, (int) $event['user_id'] ) : 0,
				'credential_uuid' => null !== $fingerprint ? substr( $fingerprint, 0, 64 ) : null,
				'transport'       => substr( sanitize_key( (string) ( $event['transport'] ?? 'http' ) ), 0, 16 ),
				'tool_name'       => substr( sanitize_text_field( (string) ( $event['tool_name'] ?? '' ) ), 0, 191 ),
				'operation_type'  => substr( sanitize_key( (string) ( $event['operation_type'] ?? 'system' ) ), 0, 32 ),
				'target_type'     => substr( sanitize_key( (string) ( $event['target_type'] ?? '' ) ), 0, 64 ),
				'target_id'       => substr( $this->scrub_string( (string) ( $event['target_id'] ?? '' ) ), 0, 191 ),
				'status'          => substr( sanitize_key( (string) ( $event['status'] ?? 'success' ) ), 0, 16 ),
				'error_code'      => isset( $event['error_code'] ) && '' !== (string) $event['error_code']
					? substr( sanitize_text_field( (string) $event['error_code'] ), 0, 64 )
					: null,
				'summary'         => $summary_json,
				'reversible'      => $reversible,
				'before_snapshot' => $before_json,
				'after_snapshot'  => $after_json,
				'rolled_back_by'  => $rolled_back_by,
			);

			$formats  = array( '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' );
			$inserted = $wpdb->insert( $this->table_name(), $row, $formats );
			return false !== $inserted;
		} catch ( \Throwable $e ) {
			return false;
		} finally {
			$this->recording = false;
		}
	}

	/**
	 * Queries audit log rows for the Admin UI with prepared SQL, filters, and pagination.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed> `items`, `total`, `page`, `per_page`, `total_pages`.
	 */
	public function query_logs( array $args = array() ): array {
		global $wpdb;

		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, (int) $args['per_page'] ) ) : 20;
		$offset   = ( $page - 1 ) * $per_page;

		$where  = array( 'blog_id = %d' );
		$params = array( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 );

		if ( ! empty( $args['transport'] ) ) {
			$where[]  = 'transport = %s';
			$params[] = sanitize_key( (string) $args['transport'] );
		}
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = sanitize_key( (string) $args['status'] );
		}
		if ( ! empty( $args['tool_name'] ) ) {
			$where[]  = 'tool_name = %s';
			$params[] = sanitize_text_field( (string) $args['tool_name'] );
		}
		if ( ! empty( $args['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = absint( $args['user_id'] );
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( sanitize_text_field( (string) $args['search'] ) ) . '%';
			$where[]  = '(tool_name LIKE %s OR target_id LIKE %s OR error_code LIKE %s OR summary LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$table      = $this->table_name();
		$where_sql  = implode( ' AND ', $where );
		$count_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $params ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total      = (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$list_sql    = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$list_params
		);
		$items       = $wpdb->get_results( $list_sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items'       => is_array( $items ) ? $items : array(),
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
		);
	}

	/**
	 * Deletes audit rows older than the configured retention period in bounded batches.
	 *
	 * @return int Number of deleted rows.
	 */
	public function prune_expired(): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}

		$days       = $this->get_retention_days();
		$cutoff_utc = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$table      = $this->table_name();
		$total      = 0;

		do {
			$sql     = $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 1000", $cutoff_utc ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_int( $deleted ) || $deleted <= 0 ) {
				break;
			}
			$total += $deleted;
		} while ( 1000 === $deleted );

		return $total;
	}

	/**
	 * Returns resource counters (`nodes`, `truncated`) from the last `redact()` / `encode_bounded_summary()` call.
	 *
	 * @return array{nodes: int, truncated: bool}
	 */
	public function get_last_redact_stats(): array {
		return $this->last_redact_stats;
	}

	/**
	 * Redacts sensitive keys/patterns with deterministic pre-serialization resource bounds,
	 * validates UTF-8, and enforces a strict 64 KiB JSON cap.
	 *
	 * @param mixed $data Arbitrary summary payload.
	 * @return string Valid JSON string <= 65,536 bytes.
	 */
	public function encode_bounded_summary( $data ): string {
		$stats    = array(
			'nodes'     => 0,
			'truncated' => false,
		);
		$redacted = $this->redact_bounded( $data, 0, $stats );
		$this->last_redact_stats = $stats;

		$payload = is_array( $redacted ) ? $redacted : array( 'value' => $redacted );
		if ( $stats['truncated'] ) {
			$payload['truncated'] = true;
		}

		$json = wp_json_encode( $payload );
		if ( false === $json ) {
			$json = wp_json_encode(
				array(
					'truncated' => true,
					'note'      => 'Summary encoding failed.',
				)
			);
			return false !== $json ? $json : '{"truncated":true}';
		}

		if ( strlen( $json ) <= self::MAX_SUMMARY_BYTES ) {
			return $json;
		}

		$original_bytes = strlen( $json );
		$profiles       = array(
			array( 'str' => 2048, 'items' => 50, 'depth' => 5 ),
			array( 'str' => 512, 'items' => 25, 'depth' => 4 ),
			array( 'str' => 128, 'items' => 10, 'depth' => 3 ),
			array( 'str' => 64, 'items' => 5, 'depth' => 2 ),
		);

		foreach ( $profiles as $profile ) {
			$reduced                  = $this->reduce_structure( $payload, $profile['str'], $profile['items'], $profile['depth'], 0 );
			$reduced_arr              = is_array( $reduced ) ? $reduced : array( 'value' => $reduced );
			$reduced_arr['truncated'] = true;

			$candidate = wp_json_encode( $reduced_arr );
			if ( false !== $candidate && strlen( $candidate ) <= self::MAX_SUMMARY_BYTES ) {
				return $candidate;
			}
		}

		$fallback = wp_json_encode(
			array(
				'truncated'      => true,
				'original_bytes' => $original_bytes,
				'note'           => 'Summary exceeded 64 KiB limit after redaction.',
			)
		);
		return false !== $fallback && strlen( $fallback ) <= self::MAX_SUMMARY_BYTES
			? $fallback
			: '{"truncated":true}';
	}

	/**
	 * Recursively redacts sensitive keys, scrubs patterns, and sanitizes UTF-8 within resource bounds.
	 *
	 * @param mixed $value Input value.
	 * @param int   $depth Current recursion depth.
	 * @return mixed
	 */
	public function redact( $value, int $depth = 0 ) {
		$stats                   = array(
			'nodes'     => 0,
			'truncated' => false,
		);
		$result                  = $this->redact_bounded( $value, $depth, $stats );
		$this->last_redact_stats = $stats;
		return $result;
	}

	/**
	 * Bounded recursive redaction worker enforcing depth, per-level, total-node, and string-byte caps.
	 *
	 * @param mixed                         $value Input value.
	 * @param int                           $depth Current recursion depth.
	 * @param array{nodes: int, truncated: bool} $stats Resource counters.
	 * @return mixed
	 */
	private function redact_bounded( $value, int $depth, array &$stats ) {
		if ( $stats['nodes'] >= self::MAX_REDACT_TOTAL_NODES ) {
			$stats['truncated'] = true;
			return '[NODE_LIMIT_TRUNCATED]';
		}
		++$stats['nodes'];

		if ( $depth > self::MAX_REDACT_DEPTH ) {
			$stats['truncated'] = true;
			return '[MAX_DEPTH]';
		}

		if ( is_string( $value ) ) {
			return $this->scrub_string_bounded( $value, $stats );
		}

		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}

		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}

		if ( is_array( $value ) ) {
			$out       = array();
			$processed = 0;
			$total     = count( $value );
			foreach ( $value as $key => $item ) {
				if ( $processed >= self::MAX_REDACT_ITEMS_PER_LEVEL ) {
					$stats['truncated']      = true;
					$out['_truncated_items'] = $total - $processed;
					break;
				}
				if ( $stats['nodes'] >= self::MAX_REDACT_TOTAL_NODES ) {
					$stats['truncated']      = true;
					$out['_truncated_items'] = $total - $processed;
					break;
				}
				if ( is_string( $key ) && $this->is_sensitive_key( $key ) ) {
					$out[ $key ] = '[REDACTED]';
					++$stats['nodes'];
					++$processed;
					continue;
				}
				$out[ $key ] = $this->redact_bounded( $item, $depth + 1, $stats );
				++$processed;
			}
			return $out;
		}

		return '[UNSERIALIZABLE]';
	}

	/**
	 * Checks whether a key name matches a sensitive field fragment.
	 *
	 * @param string $key Key name.
	 * @return bool
	 */
	private function is_sensitive_key( string $key ): bool {
		$lower = strtolower( $key );
		if ( 'pass' === $lower || 'auth' === $lower ) {
			return true;
		}
		foreach ( self::SENSITIVE_KEYS as $fragment ) {
			if ( false !== strpos( $lower, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Scrubs credential patterns, auth headers, paths, and invalid UTF-8 from free text
	 * after enforcing the pre-regex byte cap.
	 *
	 * @param string                             $text  Input string.
	 * @param array{nodes: int, truncated: bool} $stats Resource counters.
	 * @return string
	 */
	private function scrub_string_bounded( string $text, array &$stats ): string {
		$clean = $this->sanitize_utf8( $text );
		if ( strlen( $clean ) > self::MAX_REDACT_STRING_BYTES ) {
			$stats['truncated'] = true;
			$clean              = $this->truncate_utf8_bytes( $clean, max( 16, self::MAX_REDACT_STRING_BYTES - 14 ) ) . '...[TRUNCATED]';
		}
		return $this->scrub_patterns( $clean );
	}

	/**
	 * Scrubs credential patterns, auth headers, paths, and invalid UTF-8 from short strings (e.g., target_id).
	 *
	 * @param string $text Input string.
	 * @return string
	 */
	private function scrub_string( string $text ): string {
		$clean = $this->sanitize_utf8( $text );
		if ( strlen( $clean ) > self::MAX_REDACT_STRING_BYTES ) {
			$clean = $this->truncate_utf8_bytes( $clean, max( 16, self::MAX_REDACT_STRING_BYTES - 14 ) ) . '...[TRUNCATED]';
		}
		return $this->scrub_patterns( $clean );
	}

	/**
	 * Runs pattern scrubbing on a bounded UTF-8 string.
	 *
	 * @param string $clean Bounded UTF-8 string.
	 * @return string
	 */
	private function scrub_patterns( string $clean ): string {
		$patterns = array(
			'/\bBasic\s+[A-Za-z0-9+\/=]{6,}/i'                              => 'Basic [REDACTED]',
			'/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i'                          => 'Bearer [REDACTED]',
			'/\b[a-zA-Z0-9]{4}(?:\s+[a-zA-Z0-9]{4}){5}\b/'                  => '[REDACTED_APP_PASSWORD]',
			'/\b(?:sk-|pk_|ghp_|gho_|AIza|xox[baprs]-)[A-Za-z0-9_\-]{8,}/'  => '[REDACTED_KEY]',
		);
		foreach ( $patterns as $regex => $replacement ) {
			$result = preg_replace( $regex, $replacement, $clean );
			if ( is_string( $result ) ) {
				$clean = $result;
			}
		}

		if ( defined( 'ABSPATH' ) && '' !== ABSPATH ) {
			$norm_abs = str_replace( '\\', '/', ABSPATH );
			$clean    = str_replace( array( ABSPATH, $norm_abs ), '[ABSPATH]/', $clean );
		}
		$clean_paths = preg_replace( '#(?:[A-Za-z]:\\\\[^\s"\']+|/(?:var/www|home|srv|etc)/[^\s"\']+)#', '[PATH]', $clean );
		if ( is_string( $clean_paths ) ) {
			$clean = $clean_paths;
		}

		return $clean;
	}

	/**
	 * Safely truncates a UTF-8 string to at most `$max_bytes` without splitting multibyte characters.
	 *
	 * Uses `mb_strcut()` when mbstring is loaded, with a deterministic pure-PHP UTF-8 boundary fallback.
	 *
	 * @param string $text           Valid UTF-8 string.
	 * @param int    $max_bytes      Maximum byte length.
	 * @param bool   $allow_mbstring Whether to use mb_strcut when available (false tests fallback).
	 * @return string
	 */
	public function truncate_utf8_bytes( string $text, int $max_bytes, bool $allow_mbstring = true ): string {
		if ( $max_bytes <= 0 ) {
			return '';
		}
		if ( strlen( $text ) <= $max_bytes ) {
			return $text;
		}

		if ( $allow_mbstring && function_exists( 'mb_strcut' ) ) {
			return (string) mb_strcut( $text, 0, $max_bytes, 'UTF-8' );
		}

		$slice = substr( $text, 0, $max_bytes );
		$len   = strlen( $slice );

		// Walk back past any incomplete trailing UTF-8 sequence (at most 3 continuation bytes).
		$i = $len - 1;
		while ( $i >= 0 && ( ord( $slice[ $i ] ) & 0xC0 ) === 0x80 ) {
			--$i;
		}

		if ( $i < 0 ) {
			return '';
		}

		$lead = ord( $slice[ $i ] );
		if ( $lead < 0x80 ) {
			return $slice;
		}

		$expected_len = 1;
		if ( ( $lead & 0xE0 ) === 0xC0 ) {
			$expected_len = 2;
		} elseif ( ( $lead & 0xF0 ) === 0xE0 ) {
			$expected_len = 3;
		} elseif ( ( $lead & 0xF8 ) === 0xF0 ) {
			$expected_len = 4;
		}

		$actual_len = $len - $i;
		if ( $actual_len < $expected_len ) {
			return substr( $slice, 0, $i );
		}

		return $slice;
	}

	/**
	 * Ensures valid UTF-8 so `wp_json_encode()` never fails on malformed binary/UTF-8 sequences.
	 *
	 * @param string $text Raw string.
	 * @return string
	 */
	private function sanitize_utf8( string $text ): string {
		if ( function_exists( 'wp_check_invalid_utf8' ) ) {
			$checked = wp_check_invalid_utf8( $text, true );
			if ( is_string( $checked ) && '' === $checked && '' !== $text ) {
				return '[INVALID_UTF8_STRIPPED]';
			}
			if ( is_string( $checked ) ) {
				return $checked;
			}
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		$clean = @iconv( 'UTF-8', 'UTF-8//IGNORE', $text );
		return is_string( $clean ) ? $clean : '[INVALID_UTF8_STRIPPED]';
	}

	/**
	 * Deterministically shrinks nested strings and collection lengths to fit within 64 KiB.
	 *
	 * @param mixed $value     Redacted value.
	 * @param int   $max_str   Max bytes per string leaf.
	 * @param int   $max_items Max items per array.
	 * @param int   $max_depth Max nesting depth.
	 * @param int   $depth     Current depth.
	 * @return mixed
	 */
	private function reduce_structure( $value, int $max_str, int $max_items, int $max_depth, int $depth ) {
		if ( is_string( $value ) ) {
			if ( strlen( $value ) <= $max_str ) {
				return $value;
			}
			return $this->truncate_utf8_bytes( $value, max( 8, $max_str - 14 ) ) . '...[TRUNCATED]';
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( $depth >= $max_depth ) {
			return '[DEPTH_TRUNCATED]';
		}

		$out   = array();
		$count = 0;
		foreach ( $value as $k => $v ) {
			if ( $count >= $max_items ) {
				$out['_truncated_items'] = count( $value ) - $max_items;
				break;
			}
			$out[ $k ] = $this->reduce_structure( $v, $max_str, $max_items, $max_depth, $depth + 1 );
			++$count;
		}
		return $out;
	}

	/**
	 * Normalizes a reversibility classification into one of the three approved B5 states.
	 *
	 * @param mixed $state Raw reversibility value.
	 * @return string One of `reversible`, `conditional`, or `not_reversible`.
	 */
	public function normalize_reversibility( $state ): string {
		if ( is_string( $state ) && in_array( $state, self::REVERSIBLE_STATES, true ) ) {
			return $state;
		}
		return 'not_reversible';
	}

	/**
	 * Serializes a B5 snapshot without B3 summary truncation or lossy transformation.
	 *
	 * Returns null if the snapshot is null, contains disallowed sensitive/path keys,
	 * contains confirmed secret or sensitive server/credential path patterns,
	 * fails JSON encoding, or exceeds the hard 1 MB (1,048,576-byte) snapshot cap.
	 *
	 * @param mixed $snapshot Allowlisted snapshot payload.
	 * @return ?string Complete JSON string or null.
	 */
	public function encode_snapshot( $snapshot ): ?string {
		if ( null === $snapshot ) {
			return null;
		}
		if ( $this->snapshot_has_disallowed_key( $snapshot, 0 ) ) {
			return null;
		}

		$prepared = $this->prepare_snapshot_value( $snapshot, 0 );
		if ( null === $prepared ) {
			return null;
		}

		$encoded = json_encode( $prepared );
		if ( false === $encoded || ! is_string( $encoded ) || '' === $encoded ) {
			return null;
		}
		if ( strlen( $encoded ) > self::MAX_SNAPSHOT_BYTES ) {
			return null;
		}
		return $encoded;
	}

	/**
	 * Recursively validates snapshot strings against secret/sensitive-path patterns and normalizes invalid UTF-8.
	 *
	 * Returns null if any string leaf contains confirmed secret patterns or sensitive server/credential paths
	 * (fail-closed to non-reversible rather than storing `[REDACTED]` inside restorable snapshots).
	 *
	 * @param mixed $value Snapshot node.
	 * @param int   $depth Current recursion depth.
	 * @return mixed Normalized value or null on fail-closed rejection.
	 */
	private function prepare_snapshot_value( $value, int $depth ) {
		if ( $depth > 20 || is_resource( $value ) ) {
			return null;
		}
		if ( is_string( $value ) ) {
			$clean = $this->sanitize_utf8( $value );
			if ( $this->snapshot_has_sensitive_pattern( $clean ) ) {
				return null;
			}
			return $clean;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$clean_k = is_string( $k ) ? $this->sanitize_utf8( $k ) : $k;
				if ( is_string( $clean_k ) && $this->snapshot_has_sensitive_pattern( $clean_k ) ) {
					return null;
				}
				if ( null === $v ) {
					$out[ $clean_k ] = null;
					continue;
				}
				$prepared_v = $this->prepare_snapshot_value( $v, $depth + 1 );
				if ( null === $prepared_v ) {
					return null;
				}
				$out[ $clean_k ] = $prepared_v;
			}
			return $out;
		}
		return $value;
	}

	/**
	 * Checks whether a snapshot string contains confirmed secret tokens or sensitive server/credential paths.
	 *
	 * Distinguishes sensitive server/configuration/credential paths from ordinary path-like post text.
	 *
	 * @param string $text UTF-8 snapshot string.
	 * @return bool
	 */
	private function snapshot_has_sensitive_pattern( string $text ): bool {
		if ( '' === $text ) {
			return false;
		}

		$secret_patterns = array(
			'/\bBasic\s+[A-Za-z0-9+\/=]{6,}/i',
			'/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i',
			'/\b[a-zA-Z0-9]{4}(?:\s+[a-zA-Z0-9]{4}){5}\b/',
			'/\b(?:sk-|pk_|ghp_|gho_|AIza|xox[baprs]-)[A-Za-z0-9_\-]{8,}/',
		);
		foreach ( $secret_patterns as $regex ) {
			if ( 1 === preg_match( $regex, $text ) ) {
				return true;
			}
		}

		if ( defined( 'ABSPATH' ) && '' !== ABSPATH ) {
			$norm_abs = str_replace( '\\', '/', ABSPATH );
			if ( false !== strpos( $text, ABSPATH ) || false !== strpos( $text, $norm_abs ) ) {
				return true;
			}
		}

		// Sensitive configuration, credential, and server-root paths (without rejecting ordinary blog paths like /home/garden-tips or /docs/setup).
		$sensitive_path_patterns = array(
			'#(?:^|[\s"\'=])/(?:var/www|srv|etc)/[^\s"\']+#',
			'#(?:^|[\s"\'=])/(?:home|Users)/[^\s"\']+/(?:\.ssh|\.aws|\.gnupg|\.config|\.env|wp-config\.php|id_rsa|id_ed25519)\b#i',
			'#(?:^|[\s"\'=])[A-Za-z]:\\\\(?:wamp64|xampp|laragon|inetpub|Windows)\\\\[^\s"\']+#i',
			'#(?:^|[\s"\'=])[A-Za-z]:\\\\Users\\\\[^\s"\'\\\\]+\\\\(?:\.ssh|\.aws|\.config|\.env|id_rsa|id_ed25519)\b#i',
			'#(?:wp-config\.php|\.htpasswd|/\.env\b|\\\\\.env\b|id_rsa\b|id_ed25519\b)#i',
		);
		foreach ( $sensitive_path_patterns as $regex ) {
			if ( 1 === preg_match( $regex, $text ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stages allowlisted B5 snapshot metadata for the current tool call's audit row.
	 *
	 * @param array<string, mixed> $snapshot_ctx Snapshot context.
	 * @return void
	 */
	public function set_pending_snapshot( array $snapshot_ctx ): void {
		$this->pending_snapshot = $snapshot_ctx;
	}

	/**
	 * Consumes and clears any staged B5 snapshot metadata.
	 *
	 * @return ?array<string, mixed>
	 */
	public function consume_pending_snapshot(): ?array {
		$ctx                    = $this->pending_snapshot;
		$this->pending_snapshot = null;
		return $ctx;
	}

	/**
	 * Clears any staged B5 snapshot metadata without persisting it.
	 *
	 * @return void
	 */
	public function clear_pending_snapshot(): void {
		$this->pending_snapshot = null;
	}

	/**
	 * Marks that the currently executing tool already recorded its own audit row.
	 *
	 * @return void
	 */
	public function mark_tool_audited(): void {
		$this->tool_audited = true;
	}

	/**
	 * Consumes and resets the `tool_audited` flag.
	 *
	 * @return bool
	 */
	public function consume_tool_audited(): bool {
		$handled            = $this->tool_audited;
		$this->tool_audited = false;
		return $handled;
	}

	/**
	 * Checks whether a snapshot structure contains disallowed sensitive or filesystem-path keys.
	 *
	 * @param mixed $value Snapshot value.
	 * @param int   $depth Current recursion depth.
	 * @return bool
	 */
	private function snapshot_has_disallowed_key( $value, int $depth ): bool {
		if ( $depth > 20 || is_resource( $value ) ) {
			return true;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}

		$extra_disallowed = array( 'pass', 'auth', 'filepath', 'tmp_name', 'abspath', 'private_key', 'application_password' );
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) ) {
				$lower = strtolower( $key );
				foreach ( self::SENSITIVE_KEYS as $frag ) {
					if ( false !== strpos( $lower, $frag ) ) {
						return true;
					}
				}
				if ( in_array( $lower, $extra_disallowed, true ) ) {
					return true;
				}
			}
			if ( $this->snapshot_has_disallowed_key( $item, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}
}
