<?php
/**
 * Explicit STDIO execution context for WP-CLI MCP sessions (SEC-004).
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds request-local STDIO execution state.
 *
 * Entered solely around CLI_Command::serve() dispatch and cleared in finally.
 * Never relies on defined( 'WP_CLI' ) alone, so ordinary WP-CLI commands are unaffected.
 */
final class Execution_Context {

	/**
	 * Whether an explicit STDIO MCP execution context is currently active.
	 *
	 * @var bool
	 */
	private static $stdio_active = false;

	/**
	 * Authenticated WordPress user ID for the active STDIO context.
	 *
	 * @var int
	 */
	private static $stdio_user_id = 0;

	/**
	 * Enters the explicit STDIO execution context for a positive WordPress user ID.
	 *
	 * @param int $user_id WordPress user ID (> 0).
	 * @return void
	 * @throws \InvalidArgumentException When $user_id is not a positive integer.
	 */
	public static function enter_stdio( int $user_id ): void {
		if ( $user_id <= 0 ) {
			self::leave_stdio();
			throw new \InvalidArgumentException( 'STDIO execution context requires a positive WordPress user ID.' );
		}

		self::$stdio_active  = true;
		self::$stdio_user_id = $user_id;
	}

	/**
	 * Leaves the explicit STDIO execution context and clears all state.
	 *
	 * @return void
	 */
	public static function leave_stdio(): void {
		self::$stdio_active  = false;
		self::$stdio_user_id = 0;
	}

	/**
	 * Returns true only when an explicit STDIO context is active with a positive user ID.
	 *
	 * @return bool
	 */
	public static function is_stdio(): bool {
		return self::$stdio_active && self::$stdio_user_id > 0;
	}

	/**
	 * Returns the active STDIO user ID, or 0 when STDIO context is inactive.
	 *
	 * @return int
	 */
	public static function stdio_user_id(): int {
		return self::is_stdio() ? self::$stdio_user_id : 0;
	}
}
