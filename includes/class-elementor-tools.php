<?php
/**
 * B9 Step 2 Elementor Classic Integration & Tools (`FR-011`, `FR-028`, `NFR-009`, `SEC-013`).
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and executes runtime-optional Elementor Classic read/update tools.
 */
class Elementor_Tools {

	/**
	 * @var Permission_Engine
	 */
	private $permissions;

	/**
	 * @var Audit_Log
	 */
	private $audit_log;

	/**
	 * @var Integration_Manager
	 */
	private $integrations;

	/**
	 * Strictly allowlisted Classic Content-tab fields per supported widget type (`D-021`).
	 *
	 * @var array<string, array<string, string>>
	 */
	const ALLOWED_WIDGET_FIELDS = array(
		'heading'     => array(
			'title'       => 'text',
			'header_size' => 'html_tag',
			'link'        => 'url',
		),
		'text-editor' => array(
			'editor' => 'html',
		),
		'button'      => array(
			'text'        => 'text',
			'link'        => 'url',
			'button_type' => 'button_type',
		),
		'image'       => array(
			'caption_source' => 'caption_source',
			'caption'        => 'text',
			'link_to'        => 'link_to',
			'link'           => 'url',
		),
		'icon-box'    => array(
			'title_text'       => 'text',
			'description_text' => 'html',
			'link'             => 'url',
			'title_size'       => 'html_tag',
		),
		'image-box'   => array(
			'title_text'       => 'text',
			'description_text' => 'html',
			'link'             => 'url',
			'title_size'       => 'html_tag',
		),
	);

	/**
	 * Allowed HTML tag options for heading/title_size.
	 *
	 * @var array<int, string>
	 */
	const ALLOWED_HTML_TAGS = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'span', 'p' );

	/**
	 * Constructor.
	 *
	 * @param Permission_Engine   $permissions  Permission engine.
	 * @param Audit_Log           $audit_log    Audit log.
	 * @param Integration_Manager $integrations Integration manager.
	 */
	public function __construct( Permission_Engine $permissions, Audit_Log $audit_log, Integration_Manager $integrations ) {
		$this->permissions  = $permissions;
		$this->audit_log    = $audit_log;
		$this->integrations = $integrations;
	}

	/**
	 * Hooks ability registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_tools' ), 20 );
	}

	/**
	 * Registers default-closed B9 Elementor Classic MCP tools.
	 *
	 * @return void
	 */
	public function register_tools(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'wab/list-elementor-pages',
			array(
				'label'               => __( 'List Elementor Pages', 'wp-ai-bridge' ),
				'description'         => __( 'Lists posts/pages built with Elementor when Elementor is active and compatible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_type' => array( 'type' => 'string' ),
						'per_page'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_elementor_pages' ),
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
			'wab/get-elementor-page',
			array(
				'label'               => __( 'Get Elementor Page Content Widgets', 'wp-ai-bridge' ),
				'description'         => __( 'Reads allowlisted Elementor Classic Content-tab fields for a post/page and flags any Elementor 4 atomic e-* elements.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_elementor_page' ),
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
			'wab/update-elementor-page',
			array(
				'label'               => __( 'Update Elementor Classic Widgets', 'wp-ai-bridge' ),
				'description'         => __( 'Updates allowlisted Elementor Classic Content-tab widget fields via $document->save(), rejecting atomic e-* elements (wab_unsupported_element) and enforcing if_unmodified_since (409 wab_conflict). Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'             => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'if_unmodified_since' => array( 'type' => 'string' ),
						'updates'             => array(
							'type'     => 'array',
							'minItems' => 1,
							'items'    => array(
								'type'                 => 'object',
								'properties'           => array(
									'element_id' => array( 'type' => 'string' ),
									'settings'   => array( 'type' => 'object' ),
								),
								'required'             => array( 'element_id', 'settings' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'post_id', 'if_unmodified_since', 'updates' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_elementor_page' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Executes `wab/list-elementor-pages`.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_list_elementor_pages( $input = array() ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to list Elementor pages.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$integration = $this->require_elementor();
		if ( is_wp_error( $integration ) ) {
			return $integration;
		}

		$args      = is_array( $input ) ? $input : array();
		$per_page  = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;
		$post_type = isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : 'any';
		if ( '' === $post_type ) {
			$post_type = 'any';
		}
		if ( 'any' !== $post_type && ! in_array( $post_type, array( 'post', 'page' ), true ) ) {
			if ( 'none' === $this->permissions->get_cpt_access( $post_type ) ) {
				return new \WP_Error( 'ability_permission_denied', __( 'Custom post type access is disabled for Elementor operations.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
			}
		}

		$query = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => $per_page,
				'meta_query'     => array(
					array(
						'key'   => '_elementor_edit_mode',
						'value' => 'builder',
					),
				),
				'no_found_rows'  => true,
			)
		);

		$pages = array();
		foreach ( $query->posts as $p ) {
			if ( ! $p instanceof \WP_Post || ! current_user_can( 'edit_post', $p->ID ) ) {
				continue;
			}
			if ( ! in_array( $p->post_type, array( 'post', 'page' ), true ) && 'none' === $this->permissions->get_cpt_access( (string) $p->post_type ) ) {
				continue;
			}
			$pages[] = array(
				'post_id'           => (int) $p->ID,
				'title'             => (string) $p->post_title,
				'post_type'         => (string) $p->post_type,
				'post_status'       => (string) $p->post_status,
				'post_modified_gmt' => (string) $p->post_modified_gmt,
			);
		}

		return array(
			'elementor_version' => $integration['version'],
			'count'             => count( $pages ),
			'pages'             => $pages,
		);
	}

	/**
	 * Executes `wab/get-elementor-page`.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_elementor_page( $input ) {
		$args    = is_array( $input ) ? $input : array();
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;

		$integration = $this->require_elementor();
		if ( is_wp_error( $integration ) ) {
			return $integration;
		}

		$doc_ctx = $this->load_editable_document( $post_id, 'edit' );
		if ( is_wp_error( $doc_ctx ) ) {
			return $doc_ctx;
		}

		/** @var \WP_Post $post */
		$post         = $doc_ctx['post'];
		$raw_elements = $doc_ctx['elements'];

		$widgets         = array();
		$atomic_elements = array();
		$this->collect_elements_summary( $raw_elements, $widgets, $atomic_elements );

		return array(
			'post_id'             => $post_id,
			'post_type'           => (string) $post->post_type,
			'post_modified_gmt'   => (string) $post->post_modified_gmt,
			'if_unmodified_since' => $this->compute_concurrency_token( $post, $raw_elements ),
			'elementor_version'   => $integration['version'],
			'has_atomic_elements' => ! empty( $atomic_elements ),
			'atomic_elements'     => $atomic_elements,
			'widget_count'        => count( $widgets ),
			'widgets'             => $widgets,
		);
	}

	/**
	 * Executes `wab/update-elementor-page`.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_elementor_page( $input ) {
		$args    = is_array( $input ) ? $input : array();
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;

		$integration = $this->require_elementor();
		if ( is_wp_error( $integration ) ) {
			return $integration;
		}

		$doc_ctx = $this->load_editable_document( $post_id, 'edit' );
		if ( is_wp_error( $doc_ctx ) ) {
			return $doc_ctx;
		}

		$raw_if_unmod = isset( $args['if_unmodified_since'] ) ? trim( (string) $args['if_unmodified_since'] ) : '';
		if ( '' === $raw_if_unmod ) {
			return new \WP_Error( 'ability_invalid_input', __( 'if_unmodified_since is required for wab/update-elementor-page.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$parsed_token = $this->parse_concurrency_token( $raw_if_unmod );
		if ( null === $parsed_token ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Invalid if_unmodified_since concurrency token format.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$updates = isset( $args['updates'] ) && is_array( $args['updates'] ) ? $args['updates'] : array();
		if ( empty( $updates ) ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A non-empty updates list is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		/** @var \WP_Post $post */
		$post         = $doc_ctx['post'];
		$document     = $doc_ctx['document'];
		$raw_elements = $doc_ctx['elements'];

		$current_token = $this->compute_concurrency_token( $post, $raw_elements );
		$current_ts    = $this->parse_utc_timestamp( (string) $post->post_modified_gmt );
		if ( null !== $parsed_token['hash'] ) {
			$matches = hash_equals( $current_token, $parsed_token['ts'] . '|el:' . $parsed_token['hash'] );
		} else {
			$matches = ( null !== $current_ts && $current_ts === $parsed_token['ts'] );
		}

		if ( ! $matches ) {
			return new \WP_Error(
				'wab_conflict',
				__( 'Elementor page was modified since the provided if_unmodified_since token.', 'wp-ai-bridge' ),
				array(
					'status'              => 409,
					'post_modified_gmt'   => (string) $post->post_modified_gmt,
					'if_unmodified_since' => $current_token,
				)
			);
		}

		// Index existing elements by ID for strict pre-mutation validation.
		$indexed = array();
		$this->index_elements_by_id( $raw_elements, $indexed );

		$prepared_updates = array();
		foreach ( $updates as $item ) {
			$el_id    = isset( $item['element_id'] ) ? trim( (string) $item['element_id'] ) : '';
			$settings = isset( $item['settings'] ) && is_array( $item['settings'] ) ? $item['settings'] : array();
			if ( '' === $el_id || empty( $settings ) ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Each update entry requires a non-empty element_id and settings object.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
			if ( ! isset( $indexed[ $el_id ] ) ) {
				return new \WP_Error( 'wab_element_not_found', sprintf( 'Elementor element "%s" was not found on post #%d.', $el_id, $post_id ), array( 'status' => 404 ) );
			}

			$el_node     = $indexed[ $el_id ];
			$el_type     = isset( $el_node['elType'] ) ? (string) $el_node['elType'] : '';
			$widget_type = isset( $el_node['widgetType'] ) ? (string) $el_node['widgetType'] : '';

			if ( $this->is_atomic_element( $el_type, $widget_type ) ) {
				return new \WP_Error(
					'wab_unsupported_element',
					sprintf( 'Elementor 4 atomic element "%s" (%s) is not supported for editing.', $el_id, '' !== $widget_type ? $widget_type : $el_type ),
					array( 'status' => 400 )
				);
			}

			if ( 'widget' !== $el_type || ! isset( self::ALLOWED_WIDGET_FIELDS[ $widget_type ] ) ) {
				return new \WP_Error(
					'wab_unsupported_element',
					sprintf( 'Elementor element "%s" (%s) is not an allowlisted Classic Content widget.', $el_id, '' !== $widget_type ? $widget_type : $el_type ),
					array( 'status' => 400 )
				);
			}

			$sanitized = $this->validate_and_sanitize_widget_settings( $widget_type, $settings );
			if ( is_wp_error( $sanitized ) ) {
				return $sanitized;
			}

			$prepared_updates[ $el_id ] = array(
				'widgetType' => $widget_type,
				'settings'   => $sanitized,
			);
		}

		$before_map = array();
		$after_map  = array();
		$mutated    = $this->apply_widget_updates( $raw_elements, $prepared_updates, $before_map, $after_map );

		$save_res = $document->save( array( 'elements' => $mutated ) );
		if ( is_wp_error( $save_res ) ) {
			return $save_res;
		}
		if ( false === $save_res ) {
			return new \WP_Error( 'wab_elementor_save_failed', __( 'Failed to save Elementor document.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}

		if ( isset( \Elementor\Plugin::$instance->files_manager ) && method_exists( \Elementor\Plugin::$instance->files_manager, 'clear_cache' ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		clean_post_cache( $post_id );
		$cache_purge = $this->integrations->purge_caches();

		$updated_post = get_post( $post_id );
		$reloaded_doc = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		$new_elements = ( $reloaded_doc && method_exists( $reloaded_doc, 'get_elements_data' ) )
			? $reloaded_doc->get_elements_data()
			: $mutated;
		if ( ! is_array( $new_elements ) ) {
			$new_elements = $mutated;
		}

		return array(
			'post_id'             => $post_id,
			'post_type'           => $updated_post instanceof \WP_Post ? (string) $updated_post->post_type : (string) $post->post_type,
			'post_modified_gmt'   => $updated_post instanceof \WP_Post ? (string) $updated_post->post_modified_gmt : (string) $post->post_modified_gmt,
			'if_unmodified_since' => $this->compute_concurrency_token( $updated_post instanceof \WP_Post ? $updated_post : $post, $new_elements ),
			'elementor_version'   => $integration['version'],
			'reversible'          => 'not_reversible',
			'before'              => $before_map,
			'after'               => $after_map,
			'cache_purge'         => $cache_purge,
		);
	}

	/**
	 * Verifies Elementor is active and compatible via Integration_Manager.
	 *
	 * @return array{version: string}|\WP_Error
	 */
	private function require_elementor() {
		$builders = $this->integrations->get_by_category( 'builder' );
		$adapter  = $builders['elementor'] ?? null;

		if ( ! $adapter instanceof Integration_Interface || ! $adapter->is_active() ) {
			return new \WP_Error( 'wab_integration_inactive', __( 'Elementor is not active on this site.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		if ( ! $adapter->is_compatible() ) {
			return new \WP_Error( 'wab_integration_incompatible', __( 'Installed Elementor version or Documents API is incompatible.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$status = $adapter->get_status();
		return array(
			'version' => (string) ( $status['version'] ?? '' ),
		);
	}

	/**
	 * Loads post, verifies CPT governance + edit capabilities, and fetches Elementor document + elements tree.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $mode    Required CPT access mode (`read` or `edit`).
	 * @return array{post: \WP_Post, document: object, elements: array<int, array<string, mixed>>}|\WP_Error
	 */
	private function load_editable_document( int $post_id, string $mode = 'read' ) {
		if ( $post_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A valid post_id is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wab_post_not_found', __( 'Target post not found.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
		}

		if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			$access = $this->permissions->get_cpt_access( (string) $post->post_type );
			if ( 'none' === $access ) {
				return new \WP_Error( 'ability_permission_denied', __( 'Custom post type access is disabled for Elementor operations.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
			}
			if ( 'edit' === $mode && 'edit' !== $access ) {
				return new \WP_Error( 'ability_permission_denied', __( 'Custom post type is configured as read-only.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
			}
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit this post.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
		if ( ! $document || ! is_object( $document ) || ! method_exists( $document, 'get_elements_data' ) || ! method_exists( $document, 'save' ) ) {
			return new \WP_Error( 'wab_elementor_document_not_found', __( 'Elementor document is unavailable for this post.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
		}

		if ( method_exists( $document, 'is_built_with_elementor' ) && ! $document->is_built_with_elementor() ) {
			return new \WP_Error( 'wab_not_elementor_page', __( 'Target post is not built with Elementor.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		if ( method_exists( $document, 'is_editable_by_current_user' ) && ! $document->is_editable_by_current_user() ) {
			return new \WP_Error( 'ability_permission_denied', __( 'Current user is not permitted to edit this Elementor document.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$elements = $document->get_elements_data();
		if ( ! is_array( $elements ) ) {
			$elements = array();
		}

		return array(
			'post'     => $post,
			'document' => $document,
			'elements' => $elements,
		);
	}

	/**
	 * Collects allowlisted widget summaries and atomic element flags recursively.
	 *
	 * @param array<int, array<string, mixed>> $elements        Element tree.
	 * @param array<int, array<string, mixed>> $widgets         Collected classic widgets.
	 * @param array<int, array<string, string>> $atomic_elements Collected Elementor 4 atomic elements.
	 * @return void
	 */
	private function collect_elements_summary( array $elements, array &$widgets, array &$atomic_elements ): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$id          = isset( $el['id'] ) ? (string) $el['id'] : '';
			$el_type     = isset( $el['elType'] ) ? (string) $el['elType'] : '';
			$widget_type = isset( $el['widgetType'] ) ? (string) $el['widgetType'] : '';

			if ( $this->is_atomic_element( $el_type, $widget_type ) ) {
				$atomic_elements[] = array(
					'id'         => $id,
					'elType'     => $el_type,
					'widgetType' => $widget_type,
				);
			} elseif ( 'widget' === $el_type && isset( self::ALLOWED_WIDGET_FIELDS[ $widget_type ] ) ) {
				$raw_settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
				$widgets[]    = array(
					'element_id' => $id,
					'widgetType' => $widget_type,
					'settings'   => $this->extract_allowlisted_settings( $widget_type, $raw_settings ),
				);
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->collect_elements_summary( $el['elements'], $widgets, $atomic_elements );
			}
		}
	}

	/**
	 * Indexes all elements in the tree by element ID.
	 *
	 * @param array<int, array<string, mixed>> $elements Tree.
	 * @param array<string, array<string, mixed>> $map   Output map.
	 * @return void
	 */
	private function index_elements_by_id( array $elements, array &$map ): void {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( isset( $el['id'] ) && '' !== (string) $el['id'] ) {
				$map[ (string) $el['id'] ] = $el;
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$this->index_elements_by_id( $el['elements'], $map );
			}
		}
	}

	/**
	 * Recursively applies validated allowlisted settings updates while preserving all other document data.
	 *
	 * @param array<int, array<string, mixed>>   $elements Element tree.
	 * @param array<string, array<string, mixed>> $updates Prepared updates keyed by element_id.
	 * @param array<string, array<string, mixed>> $before  Before snapshot map.
	 * @param array<string, array<string, mixed>> $after   After snapshot map.
	 * @return array<int, array<string, mixed>>
	 */
	private function apply_widget_updates( array $elements, array $updates, array &$before, array &$after ): array {
		foreach ( $elements as $idx => $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$id = isset( $el['id'] ) ? (string) $el['id'] : '';
			if ( '' !== $id && isset( $updates[ $id ] ) ) {
				$widget_type  = $updates[ $id ]['widgetType'];
				$cur_settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
				$before[ $id ] = $this->extract_allowlisted_settings( $widget_type, $cur_settings );

				foreach ( $updates[ $id ]['settings'] as $key => $val ) {
					$cur_settings[ $key ] = $val;
				}
				// Ensure Image caption/link edits automatically enable the corresponding source/target if currently 'none'.
				if ( 'image' === $widget_type ) {
					if ( array_key_exists( 'caption', $updates[ $id ]['settings'] ) && ! array_key_exists( 'caption_source', $updates[ $id ]['settings'] ) && ( ! isset( $cur_settings['caption_source'] ) || 'none' === $cur_settings['caption_source'] ) ) {
						$cur_settings['caption_source'] = 'custom';
					}
					if ( array_key_exists( 'link', $updates[ $id ]['settings'] ) && ! array_key_exists( 'link_to', $updates[ $id ]['settings'] ) && ( ! isset( $cur_settings['link_to'] ) || 'none' === $cur_settings['link_to'] ) ) {
						$cur_settings['link_to'] = 'custom';
					}
				}

				$el['settings'] = $cur_settings;
				$after[ $id ]   = $this->extract_allowlisted_settings( $widget_type, $cur_settings );
			}

			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$el['elements'] = $this->apply_widget_updates( $el['elements'], $updates, $before, $after );
			}

			$elements[ $idx ] = $el;
		}

		return $elements;
	}

	/**
	 * Validates and sanitizes incoming widget settings strictly against ALLOWED_WIDGET_FIELDS.
	 *
	 * @param string               $widget_type Widget slug.
	 * @param array<string, mixed> $settings    Raw settings map.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function validate_and_sanitize_widget_settings( string $widget_type, array $settings ) {
		$allowed = self::ALLOWED_WIDGET_FIELDS[ $widget_type ] ?? array();
		$out     = array();

		foreach ( $settings as $key => $val ) {
			$k = (string) $key;
			if ( ! isset( $allowed[ $k ] ) ) {
				return new \WP_Error(
					'ability_invalid_input',
					sprintf( 'Setting "%s" is not allowlisted for Elementor widget "%s".', $k, $widget_type ),
					array( 'status' => 400 )
				);
			}

			$type = $allowed[ $k ];
			if ( 'text' === $type ) {
				if ( ! is_string( $val ) ) {
					return new \WP_Error( 'ability_invalid_input', sprintf( 'Field "%s" must be a string.', $k ), array( 'status' => 400 ) );
				}
				$out[ $k ] = sanitize_text_field( $val );
			} elseif ( 'html' === $type ) {
				if ( ! is_string( $val ) ) {
					return new \WP_Error( 'ability_invalid_input', sprintf( 'Field "%s" must be an HTML string.', $k ), array( 'status' => 400 ) );
				}
				$out[ $k ] = wp_kses_post( $val );
			} elseif ( 'html_tag' === $type ) {
				$tag = is_string( $val ) ? strtolower( trim( $val ) ) : '';
				if ( ! in_array( $tag, self::ALLOWED_HTML_TAGS, true ) ) {
					return new \WP_Error( 'ability_invalid_input', sprintf( 'Invalid HTML tag for "%s".', $k ), array( 'status' => 400 ) );
				}
				$out[ $k ] = $tag;
			} elseif ( 'button_type' === $type ) {
				$bt = is_string( $val ) ? sanitize_key( $val ) : null;
				if ( null === $bt || ! in_array( $bt, array( '', 'info', 'success', 'warning', 'danger' ), true ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'Invalid button_type value.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$out[ $k ] = $bt;
			} elseif ( 'caption_source' === $type ) {
				$cs = is_string( $val ) ? sanitize_key( $val ) : '';
				if ( ! in_array( $cs, array( 'none', 'attachment', 'custom' ), true ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'Invalid caption_source value.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$out[ $k ] = $cs;
			} elseif ( 'link_to' === $type ) {
				$lt = is_string( $val ) ? sanitize_key( $val ) : '';
				if ( ! in_array( $lt, array( 'none', 'file', 'custom' ), true ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'Invalid link_to value.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$out[ $k ] = $lt;
			} elseif ( 'url' === $type ) {
				$norm = $this->sanitize_elementor_url_setting( $val );
				if ( is_wp_error( $norm ) ) {
					return $norm;
				}
				$out[ $k ] = $norm;
			}
		}

		return $out;
	}

	/**
	 * Extracts only allowlisted Content-tab settings from a widget's raw settings array.
	 *
	 * @param string               $widget_type  Widget slug.
	 * @param array<string, mixed> $raw_settings Raw Elementor widget settings.
	 * @return array<string, mixed>
	 */
	private function extract_allowlisted_settings( string $widget_type, array $raw_settings ): array {
		$allowed = self::ALLOWED_WIDGET_FIELDS[ $widget_type ] ?? array();
		$out     = array();
		foreach ( $allowed as $field => $kind ) {
			if ( 'url' === $kind ) {
				$u             = isset( $raw_settings[ $field ] ) && is_array( $raw_settings[ $field ] ) ? $raw_settings[ $field ] : array();
				$out[ $field ] = array(
					'url'         => isset( $u['url'] ) ? (string) $u['url'] : '',
					'is_external' => ! empty( $u['is_external'] ),
					'nofollow'    => ! empty( $u['nofollow'] ),
				);
			} else {
				$out[ $field ] = isset( $raw_settings[ $field ] ) ? (string) $raw_settings[ $field ] : '';
			}
		}
		return $out;
	}

	/**
	 * Sanitizes an Elementor URL control value (`string` or `{url, is_external, nofollow}`).
	 *
	 * @param mixed $val Raw URL setting value.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize_elementor_url_setting( $val ) {
		if ( is_string( $val ) ) {
			$raw_url     = trim( $val );
			$is_external = '';
			$nofollow    = '';
		} elseif ( is_array( $val ) ) {
			$raw_url     = isset( $val['url'] ) ? trim( (string) $val['url'] ) : '';
			$is_external = ! empty( $val['is_external'] ) ? 'on' : '';
			$nofollow    = ! empty( $val['nofollow'] ) ? 'on' : '';
		} else {
			return new \WP_Error( 'ability_invalid_input', __( 'Link setting must be a URL string or {url, is_external, nofollow} object.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		if ( '' !== $raw_url ) {
			if ( 1 === preg_match( '/^\s*(?:javascript|vbscript|data):/i', $raw_url ) ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Unsafe URL scheme rejected in Elementor link.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
			$clean_url = esc_url_raw( $raw_url );
			if ( '' === $clean_url ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Invalid URL in Elementor link.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
		} else {
			$clean_url = '';
		}

		return array(
			'url'         => $clean_url,
			'is_external' => $is_external,
			'nofollow'    => $nofollow,
		);
	}

	/**
	 * Determines whether an element is an Elementor 4 atomic element (`e-*`).
	 *
	 * @param string $el_type     Element `elType`.
	 * @param string $widget_type Element `widgetType`.
	 * @return bool
	 */
	private function is_atomic_element( string $el_type, string $widget_type ): bool {
		return 0 === strpos( $el_type, 'e-' ) || 0 === strpos( $widget_type, 'e-' );
	}

	/**
	 * Computes a deterministic concurrency token combining canonical UTC post_modified_gmt
	 * with a hash of the Elementor elements tree.
	 *
	 * @param \WP_Post                         $post     Target post.
	 * @param array<int, array<string, mixed>> $elements Elementor elements tree.
	 * @return string
	 */
	private function compute_concurrency_token( \WP_Post $post, array $elements ): string {
		$ts   = $this->parse_utc_timestamp( (string) $post->post_modified_gmt ) ?? (string) $post->post_modified_gmt;
		$hash = substr( hash( 'sha256', (string) wp_json_encode( $elements ) ), 0, 16 );
		return $ts . '|el:' . $hash;
	}

	/**
	 * Parses either `<UTC>|el:<16-hex>` or a bare UTC timestamp.
	 *
	 * @param string $raw Raw input token.
	 * @return ?array{ts: string, hash: ?string}
	 */
	private function parse_concurrency_token( string $raw ): ?array {
		if ( false !== strpos( $raw, '|el:' ) ) {
			$parts = explode( '|el:', $raw, 2 );
			$ts    = $this->parse_utc_timestamp( trim( $parts[0] ) );
			$hash  = trim( $parts[1] );
			if ( null === $ts || 1 !== preg_match( '/^[0-9a-f]{16}$/', $hash ) ) {
				return null;
			}
			return array( 'ts' => $ts, 'hash' => $hash );
		}

		$ts = $this->parse_utc_timestamp( $raw );
		if ( null === $ts ) {
			return null;
		}
		return array( 'ts' => $ts, 'hash' => null );
	}

	/**
	 * Parses a UTC timestamp string into canonical `Y-m-d H:i:s` at second precision.
	 *
	 * @param string $raw Raw timestamp input.
	 * @return ?string
	 */
	private function parse_utc_timestamp( string $raw ): ?string {
		return Content_Tools::normalize_utc_timestamp( $raw );
	}
}
