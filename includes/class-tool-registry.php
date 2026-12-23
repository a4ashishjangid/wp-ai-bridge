<?php
/**
 * WordPress Abilities API bridge and default-closed tool registry.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bridges WordPress Abilities API registrations to MCP tool definitions without requiring
 * third-party adapter metadata (such as meta.mcp.public).
 */
class Tool_Registry {

	const CATEGORY_SLUG       = 'wab';
	const OPTION_EXPOSED_TOOLS = 'wab_exposed_tools';

	/**
	 * Core `wab/*` tools introduced in B7+ that must remain default-closed unless explicitly enabled.
	 *
	 * @var array<int, string>
	 */
	const DEFAULT_CLOSED_CORE_TOOLS = array(
		'wab/site-overview',
		'wab/diagnose',
		'wab/list-updates',
		'wab/update-site-identity',
		'wab/list-patterns',
		'wab/insert-pattern',
		'wab/get-custom-css',
		'wab/add-custom-css',
		'wab/clear-cache',
		'wab/get-theme-settings',
		'wab/update-theme-settings',
		'wab/get-global-styles',
		'wab/update-global-styles',
		'wab/get-seo',
		'wab/update-seo',
		'wab/list-elementor-pages',
		'wab/get-elementor-page',
		'wab/update-elementor-page',
	);

	/**
	 * Registers Abilities API hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_core_abilities' ) );
	}

	/**
	 * Registers the WAB ability category.
	 *
	 * @return void
	 */
	public function register_category(): void {
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY_SLUG ) ) {
			return;
		}
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY_SLUG,
				array(
					'label'       => __( 'WP AI Bridge', 'wp-ai-bridge' ),
					'description' => __( 'Core WordPress AI Bridge capabilities.', 'wp-ai-bridge' ),
				)
			);
		}
	}

	/**
	 * Registers foundational Batch 1 read-only ability for MCP end-to-end verification.
	 *
	 * @return void
	 */
	public function register_core_abilities(): void {
		wp_register_ability(
			'wab/status',
			array(
				'label'               => __( 'Bridge Status', 'wp-ai-bridge' ),
				'description'         => __( 'Returns WP AI Bridge version, WordPress version, PHP version, and active transport status.', 'wp-ai-bridge' ),
				'category'            => self::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'plugin'     => array( 'type' => 'string' ),
						'version'    => array( 'type' => 'string' ),
						'wordpress'  => array( 'type' => 'string' ),
						'php'        => array( 'type' => 'string' ),
						'http_ready' => array( 'type' => 'boolean' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => static function () {
					return array(
						'plugin'     => 'wp-ai-bridge',
						'version'    => WAB_VERSION,
						'wordpress'  => get_bloginfo( 'version' ),
						'php'        => PHP_VERSION,
						'http_ready' => '1' === (string) get_option( 'wab_http_enabled', '1' ),
					);
				},
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Determines whether an ability is approved for MCP exposure (FR-007).
	 *
	 * Core `wab/*` abilities default to exposed unless explicitly disabled.
	 * Third-party abilities default to closed unless explicitly enabled in `wab_exposed_tools`.
	 *
	 * @param \WP_Ability $ability WordPress ability instance.
	 * @return bool
	 */
	public function is_exposed( \WP_Ability $ability ): bool {
		$name    = $ability->get_name();
		$exposed = get_option( self::OPTION_EXPOSED_TOOLS, array() );
		$exposed = is_array( $exposed ) ? $exposed : array();

		if ( 0 === strpos( $name, 'wab/' ) && ! in_array( $name, self::DEFAULT_CLOSED_CORE_TOOLS, true ) ) {
			return ! array_key_exists( $name, $exposed ) || ! empty( $exposed[ $name ] );
		}

		return ! empty( $exposed[ $name ] );
	}

	/**
	 * Determines whether an ability is strictly read-only from boolean `annotations.readonly` metadata.
	 *
	 * Missing or ambiguous (non-boolean) metadata is treated as non-read-only (fail closed).
	 *
	 * @param \WP_Ability $ability WordPress ability instance.
	 * @return bool
	 */
	public function is_readonly( \WP_Ability $ability ): bool {
		$annotations = $ability->get_meta_item( 'annotations' );
		return is_array( $annotations ) && isset( $annotations['readonly'] ) && true === $annotations['readonly'];
	}

	/**
	 * Lists all registered abilities for the Admin UI Tool Catalog (UI-005).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_catalog(): array {
		$items = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( ! $ability instanceof \WP_Ability ) {
				continue;
			}
			$name     = $ability->get_name();
			$is_core  = 0 === strpos( $name, 'wab/' );
			$readonly = $this->is_readonly( $ability );
			$exposed  = $this->is_exposed( $ability );
			$perm     = $ability->check_permissions( array() );

			$items[] = array(
				'name'        => $name,
				'label'       => $ability->get_label(),
				'description' => $ability->get_description(),
				'is_core'     => $is_core,
				'readonly'    => $readonly,
				'exposed'     => $exposed,
				'user_can'    => true === $perm,
			);
		}
		return $items;
	}

	/**
	 * Lists MCP tool definitions for all exposed abilities the current user is permitted to run.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_tools(): array {
		$tools = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( ! $ability instanceof \WP_Ability || ! $this->is_exposed( $ability ) ) {
				continue;
			}
			$perm = $ability->check_permissions( array() );
			if ( true !== $perm ) {
				continue;
			}
			$schema = $ability->get_input_schema();
			if ( empty( $schema ) ) {
				$schema = array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				);
			} elseif ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) && empty( $schema['properties'] ) ) {
				$schema['properties'] = new \stdClass();
			}
			$tool = array(
				'name'        => $ability->get_name(),
				'description' => $ability->get_description(),
				'inputSchema' => $schema,
			);
			$annotations = $ability->get_meta_item( 'annotations' );
			if ( is_array( $annotations ) && ! empty( $annotations ) ) {
				$tool['annotations'] = array(
					'readOnlyHint'    => ! empty( $annotations['readonly'] ),
					'destructiveHint' => ! empty( $annotations['destructive'] ),
					'idempotentHint'  => ! empty( $annotations['idempotent'] ),
				);
			}
			$tools[] = $tool;
		}
		return $tools;
	}

	/**
	 * Retrieves an exposed ability by name, or null if not registered or not exposed.
	 *
	 * @param string $name Ability name.
	 * @return ?\WP_Ability
	 */
	public function get_exposed_ability( string $name ): ?\WP_Ability {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
			return null;
		}
		$ability = wp_get_ability( $name );
		if ( ! $ability instanceof \WP_Ability || ! $this->is_exposed( $ability ) ) {
			return null;
		}
		return $ability;
	}
}
