<?php
/**
 * Runtime integration contract for optional WordPress ecosystem plugins/features (FR-011, NFR-009).
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract implemented by optional runtime-detected integrations.
 */
interface Integration_Interface {

	/**
	 * Unique integration slug.
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Human-readable integration name.
	 *
	 * @return string
	 */
	public function get_name(): string;

	/**
	 * Integration category (`cache` | `theme` | `seo` | `builder` | `commerce`).
	 *
	 * @return string
	 */
	public function get_category(): string;

	/**
	 * Whether the underlying plugin or feature is currently active in WordPress.
	 *
	 * @return bool
	 */
	public function is_active(): bool;

	/**
	 * Whether the expected public integration API/version is available and compatible.
	 *
	 * @return bool
	 */
	public function is_compatible(): bool;

	/**
	 * Returns structured non-secret status metadata for Admin UI / diagnostics.
	 *
	 * @return array<string, mixed>
	 */
	public function get_status(): array;
}
