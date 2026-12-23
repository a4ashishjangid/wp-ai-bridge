<?php
/**
 * Batch 4 Core Content, CPT Governance, Media, Taxonomy & Navigation Menu Abilities.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the 15 approved Batch 4 WordPress Abilities (FR-018–FR-021, SEC-011, SEC-013).
 */
class Content_Tools {

	const SIDELOAD_MAX_BYTES = 5242880; // Hard 5 MB limit enforced during download.
	const ALLOWED_IMAGE_MIME = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
	);

	/**
	 * Permission engine instance.
	 *
	 * @var Permission_Engine
	 */
	private $permissions;

	/**
	 * Optional audit log instance for B5 snapshot staging.
	 *
	 * @var ?Audit_Log
	 */
	private $audit_log;

	/**
	 * Constructor.
	 *
	 * @param Permission_Engine $permissions Permission engine.
	 * @param ?Audit_Log        $audit_log   Optional audit log for B5 snapshot staging.
	 */
	public function __construct( Permission_Engine $permissions, ?Audit_Log $audit_log = null ) {
		$this->permissions = $permissions;
		$this->audit_log   = $audit_log;
	}

	/**
	 * Hooks ability registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers all 15 Batch 4 abilities in the `wab` category.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		$this->register_post_type_abilities();
		$this->register_post_abilities();
		$this->register_media_abilities();
		$this->register_term_abilities();
		$this->register_menu_abilities();
	}

	/**
	 * Registers `wab/list-post-types` (FR-019).
	 *
	 * @return void
	 */
	private function register_post_type_abilities(): void {
		wp_register_ability(
			'wab/list-post-types',
			array(
				'label'               => __( 'List Post Types', 'wp-ai-bridge' ),
				'description'         => __( 'Lists core post/page types and custom post types with WAB CPT access levels and revision support.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_post_types' ),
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
	}

	/**
	 * Registers `wab/list-posts`, `wab/get-post`, `wab/create-post`, `wab/update-post` (FR-018, SEC-013).
	 *
	 * @return void
	 */
	private function register_post_abilities(): void {
		wp_register_ability(
			'wab/list-posts',
			array(
				'label'               => __( 'List Posts', 'wp-ai-bridge' ),
				'description'         => __( 'Lists posts, pages, or permitted custom post types.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_type' => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string' ),
						'search'    => array( 'type' => 'string' ),
						'page'      => array( 'type' => 'integer' ),
						'per_page'  => array( 'type' => 'integer' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_posts' ),
				'permission_callback' => static function () {
					return current_user_can( 'read' );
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
			'wab/get-post',
			array(
				'label'               => __( 'Get Post', 'wp-ai-bridge' ),
				'description'         => __( 'Retrieves a single post, page, or permitted custom post type item.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array( 'type' => 'integer' ),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_post' ),
				'permission_callback' => static function () {
					return current_user_can( 'read' );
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
			'wab/create-post',
			array(
				'label'               => __( 'Create Post (Draft-First)', 'wp-ai-bridge' ),
				'description'         => __( 'Creates a post, page, or editable custom post type defaulting to draft.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_type' => array( 'type' => 'string' ),
						'title'     => array( 'type' => 'string' ),
						'content'   => array( 'type' => 'string' ),
						'excerpt'   => array( 'type' => 'string' ),
						'status'    => array( 'type' => 'string' ),
					),
					'required'             => array( 'title' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_create_post' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			'wab/update-post',
			array(
				'label'               => __( 'Update Post', 'wp-ai-bridge' ),
				'description'         => __( 'Updates a post, page, or editable CPT with required if_unmodified_since concurrency check.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'                  => array( 'type' => 'integer' ),
						'if_unmodified_since' => array( 'type' => 'string' ),
						'title'               => array( 'type' => 'string' ),
						'content'             => array( 'type' => 'string' ),
						'excerpt'             => array( 'type' => 'string' ),
						'status'              => array( 'type' => 'string' ),
					),
					'required'             => array( 'id', 'if_unmodified_since' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_post' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Registers Media Library abilities (FR-020).
	 *
	 * @return void
	 */
	private function register_media_abilities(): void {
		wp_register_ability(
			'wab/list-media',
			array(
				'label'               => __( 'List Media', 'wp-ai-bridge' ),
				'description'         => __( 'Lists Media Library attachments.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'search'    => array( 'type' => 'string' ),
						'mime_type' => array( 'type' => 'string' ),
						'page'      => array( 'type' => 'integer' ),
						'per_page'  => array( 'type' => 'integer' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_media' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' ) || current_user_can( 'edit_posts' );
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
			'wab/get-media',
			array(
				'label'               => __( 'Get Media', 'wp-ai-bridge' ),
				'description'         => __( 'Retrieves metadata for a Media Library attachment.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array( 'type' => 'integer' ),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_media' ),
				'permission_callback' => static function () {
					return current_user_can( 'read' );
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
			'wab/update-media',
			array(
				'label'               => __( 'Update Media Metadata', 'wp-ai-bridge' ),
				'description'         => __( 'Updates attachment title, alt text, caption, and description.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'          => array( 'type' => 'integer' ),
						'title'       => array( 'type' => 'string' ),
						'alt'         => array( 'type' => 'string' ),
						'caption'     => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_media' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' );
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

		wp_register_ability(
			'wab/sideload-media',
			array(
				'label'               => __( 'Sideload Media Image', 'wp-ai-bridge' ),
				'description'         => __( 'Safely downloads a JPEG/PNG/GIF/WebP image (max 5 MB, SVG prohibited) into the Media Library.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'url'     => array( 'type' => 'string' ),
						'title'   => array( 'type' => 'string' ),
						'alt'     => array( 'type' => 'string' ),
						'post_id' => array( 'type' => 'integer' ),
					),
					'required'             => array( 'url' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_sideload_media' ),
				'permission_callback' => static function () {
					return current_user_can( 'upload_files' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Registers Categories & Tags abilities (FR-021).
	 *
	 * @return void
	 */
	private function register_term_abilities(): void {
		wp_register_ability(
			'wab/list-terms',
			array(
				'label'               => __( 'List Categories & Tags', 'wp-ai-bridge' ),
				'description'         => __( 'Lists terms in category or post_tag.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'taxonomy' => array( 'type' => 'string' ),
						'search'   => array( 'type' => 'string' ),
						'page'     => array( 'type' => 'integer' ),
						'per_page' => array( 'type' => 'integer' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_terms' ),
				'permission_callback' => static function () {
					return current_user_can( 'read' );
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
			'wab/create-term',
			array(
				'label'               => __( 'Create Category or Tag', 'wp-ai-bridge' ),
				'description'         => __( 'Creates a category or post_tag term.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'taxonomy'    => array( 'type' => 'string' ),
						'name'        => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'parent'      => array( 'type' => 'integer' ),
					),
					'required'             => array( 'taxonomy', 'name' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_create_term' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_categories' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			'wab/update-term',
			array(
				'label'               => __( 'Update Category or Tag', 'wp-ai-bridge' ),
				'description'         => __( 'Updates an existing category or post_tag term.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'taxonomy'    => array( 'type' => 'string' ),
						'term_id'     => array( 'type' => 'integer' ),
						'name'        => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
					),
					'required'             => array( 'taxonomy', 'term_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_term' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_categories' );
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
	 * Registers Navigation Menu abilities (FR-021).
	 *
	 * @return void
	 */
	private function register_menu_abilities(): void {
		wp_register_ability(
			'wab/list-menus',
			array(
				'label'               => __( 'List Navigation Menus', 'wp-ai-bridge' ),
				'description'         => __( 'Lists navigation menus, locations, and menu items.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'menu_id' => array( 'type' => 'integer' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_list_menus' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_theme_options' );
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
			'wab/create-menu',
			array(
				'label'               => __( 'Create Navigation Menu', 'wp-ai-bridge' ),
				'description'         => __( 'Creates a new WordPress navigation menu.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'name' => array( 'type' => 'string' ),
					),
					'required'             => array( 'name' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_create_menu' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_theme_options' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);

		wp_register_ability(
			'wab/update-menu',
			array(
				'label'               => __( 'Update Navigation Menu', 'wp-ai-bridge' ),
				'description'         => __( 'Updates menu name, locations, or non-destructively creates/updates items[] (omitted items remain untouched).', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'menu_id'   => array( 'type' => 'integer' ),
						'name'      => array( 'type' => 'string' ),
						'locations' => array( 'type' => 'array' ),
						'items'     => array( 'type' => 'array' ),
					),
					'required'             => array( 'menu_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_menu' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_theme_options' );
				},
				'meta'                => array(
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Executes `wab/list-post-types`.
	 *
	 * @return array<string, mixed>
	 */
	public function exec_list_post_types(): array {
		$core_types   = array();
		$custom_types = array();

		foreach ( get_post_types( array(), 'objects' ) as $slug => $obj ) {
			if ( ! $obj instanceof \WP_Post_Type ) {
				continue;
			}
			$entry = array(
				'slug'               => (string) $slug,
				'label'              => (string) $obj->label,
				'rest_namespace'     => ! empty( $obj->rest_namespace ) ? (string) $obj->rest_namespace : 'wp/v2',
				'rest_base'          => ! empty( $obj->rest_base ) ? (string) $obj->rest_base : (string) $slug,
				'supports_revisions' => post_type_supports( (string) $slug, 'revisions' ),
			);
			if ( in_array( $slug, array( 'post', 'page' ), true ) ) {
				$entry['governance'] = 'core_fr018';
				$core_types[]        = $entry;
			} elseif ( ! $obj->_builtin && ! empty( $obj->show_in_rest ) ) {
				$entry['access'] = $this->permissions->get_cpt_access( (string) $slug );
				$custom_types[]  = $entry;
			}
		}

		return array(
			'core_types'   => $core_types,
			'custom_types' => $custom_types,
		);
	}

	/**
	 * Checks whether the current user/AI can access a post type for `read` or `edit`.
	 *
	 * @param string $post_type Post type slug.
	 * @param string $mode      `read` | `edit`.
	 * @return true|\WP_Error
	 */
	private function check_post_type_governance( string $post_type, string $mode ) {
		if ( ! post_type_exists( $post_type ) || 'attachment' === $post_type || 'revision' === $post_type ) {
			return new \WP_Error( 'wab_invalid_post_type', __( 'Unsupported post type.', 'wp-ai-bridge' ) );
		}
		if ( in_array( $post_type, array( 'post', 'page' ), true ) ) {
			return true;
		}
		$obj = get_post_type_object( $post_type );
		if ( ! $obj instanceof \WP_Post_Type || $obj->_builtin ) {
			return new \WP_Error( 'wab_invalid_post_type', __( 'Unsupported builtin post type.', 'wp-ai-bridge' ) );
		}

		$access = $this->permissions->get_cpt_access( $post_type );
		if ( 'none' === $access ) {
			return new \WP_Error( 'ability_permission_denied', __( 'Custom post type access is disabled.', 'wp-ai-bridge' ) );
		}
		if ( 'edit' === $mode && 'edit' !== $access ) {
			return new \WP_Error( 'ability_permission_denied', __( 'Custom post type is configured as read-only.', 'wp-ai-bridge' ) );
		}
		return true;
	}

	/**
	 * Executes `wab/list-posts`.
	 *
	 * @param array<string, mixed>|null $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_list_posts( $input ) {
		$args      = is_array( $input ) ? $input : array();
		$post_type = isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : 'post';
		$gov       = $this->check_post_type_governance( $post_type, 'read' );
		if ( is_wp_error( $gov ) ) {
			return $gov;
		}

		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;
		$status   = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'any';

		$obj = get_post_type_object( $post_type );
		if ( 'publish' !== $status && $obj instanceof \WP_Post_Type && ! current_user_can( $obj->cap->edit_posts ) ) {
			$status = 'publish';
		}

		$query_args = array(
			'post_type'      => $post_type,
			'post_status'    => $status,
			'paged'          => $page,
			'posts_per_page' => $per_page,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( ! empty( $args['search'] ) ) {
			$query_args['s'] = sanitize_text_field( (string) $args['search'] );
		}

		$q     = new \WP_Query( $query_args );
		$items = array();
		foreach ( $q->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( 'publish' !== $post->post_status && ! current_user_can( 'read_post', $post->ID ) ) {
				continue;
			}
			$items[] = array(
				'id'           => (int) $post->ID,
				'post_type'    => (string) $post->post_type,
				'status'       => (string) $post->post_status,
				'title'        => (string) $post->post_title,
				'modified_gmt' => (string) $post->post_modified_gmt,
			);
		}

		return array(
			'items'       => $items,
			'total'       => (int) $q->found_posts,
			'total_pages' => max( 1, (int) $q->max_num_pages ),
		);
	}

	/**
	 * Executes `wab/get-post`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_post( array $input ) {
		$id   = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wab_not_found', __( 'Post not found.', 'wp-ai-bridge' ) );
		}

		$gov = $this->check_post_type_governance( $post->post_type, 'read' );
		if ( is_wp_error( $gov ) ) {
			return $gov;
		}
		if ( ! current_user_can( 'read_post', $post->ID ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to read this post.', 'wp-ai-bridge' ) );
		}

		return array(
			'id'           => (int) $post->ID,
			'post_type'    => (string) $post->post_type,
			'status'       => (string) $post->post_status,
			'title'        => (string) $post->post_title,
			'content'      => (string) $post->post_content,
			'excerpt'      => (string) $post->post_excerpt,
			'modified_gmt' => (string) $post->post_modified_gmt,
		);
	}

	/**
	 * Executes `wab/create-post` (draft-first, sanitized, truthful revision reporting).
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_create_post( array $input ) {
		$post_type = isset( $input['post_type'] ) ? sanitize_key( (string) $input['post_type'] ) : 'post';
		$gov       = $this->check_post_type_governance( $post_type, 'edit' );
		if ( is_wp_error( $gov ) ) {
			return $gov;
		}

		$obj = get_post_type_object( $post_type );
		if ( ! $obj instanceof \WP_Post_Type || ! current_user_can( $obj->cap->create_posts ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to create this post type.', 'wp-ai-bridge' ) );
		}

		$requested_status = isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : 'draft';
		$allowed_statuses = array( 'draft', 'pending', 'private', 'publish' );
		$status           = in_array( $requested_status, $allowed_statuses, true ) ? $requested_status : 'draft';
		if ( 'publish' === $status && ! current_user_can( $obj->cap->publish_posts ) ) {
			$status = 'draft';
		}

		$postarr = array(
			'post_type'    => $post_type,
			'post_status'  => $status,
			'post_title'   => sanitize_text_field( (string) ( $input['title'] ?? '' ) ),
			'post_content' => wp_kses_post( (string) ( $input['content'] ?? '' ) ),
			'post_excerpt' => wp_kses_post( (string) ( $input['excerpt'] ?? '' ) ),
		);

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$created       = get_post( $post_id );
		$revs          = wp_get_post_revisions( $post_id, array( 'fields' => 'ids', 'posts_per_page' => 1 ) );
		$rev_id        = ! empty( $revs ) ? (int) reset( $revs ) : null;
		$rev_created   = null !== $rev_id && $rev_id > 0;

		$trash_enabled = ( ! defined( 'EMPTY_TRASH_DAYS' ) || (int) EMPTY_TRASH_DAYS > 0 );
		if ( $trash_enabled && $created instanceof \WP_Post ) {
			$this->stage_snapshot(
				'post',
				(string) $post_id,
				'conditional',
				array(
					'exists'    => false,
					'post_type' => (string) $post_type,
				),
				array(
					'exists'            => true,
					'id'                => (int) $post_id,
					'post_type'         => (string) $created->post_type,
					'post_status'       => (string) $created->post_status,
					'post_title'        => (string) $created->post_title,
					'post_modified_gmt' => (string) $created->post_modified_gmt,
				)
			);
		} else {
			$this->stage_snapshot( 'post', (string) $post_id, 'not_reversible', null, null );
		}

		return array(
			'id'               => (int) $post_id,
			'post_type'        => (string) $post_type,
			'status'           => $created instanceof \WP_Post ? (string) $created->post_status : $status,
			'modified_gmt'     => $created instanceof \WP_Post ? (string) $created->post_modified_gmt : gmdate( 'Y-m-d H:i:s' ),
			'revision_created' => $rev_created,
			'revision_id'      => $rev_id,
			'after'            => array(
				'title'  => $created instanceof \WP_Post ? (string) $created->post_title : '',
				'status' => $created instanceof \WP_Post ? (string) $created->post_status : $status,
			),
		);
	}

	/**
	 * Executes `wab/update-post` with required `if_unmodified_since` and WP revision verification.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_post( array $input ) {
		$id        = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$raw_since = isset( $input['if_unmodified_since'] ) ? trim( (string) $input['if_unmodified_since'] ) : '';
		if ( $id <= 0 || '' === $raw_since ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Both id and a non-empty if_unmodified_since UTC timestamp are required.', 'wp-ai-bridge' ) );
		}

		$expected_gmt = $this->parse_utc_timestamp( $raw_since );
		if ( null === $expected_gmt ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Malformed if_unmodified_since timestamp.', 'wp-ai-bridge' ) );
		}

		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'wab_not_found', __( 'Post not found.', 'wp-ai-bridge' ) );
		}

		$gov = $this->check_post_type_governance( $post->post_type, 'edit' );
		if ( is_wp_error( $gov ) ) {
			return $gov;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit this post.', 'wp-ai-bridge' ) );
		}

		$current_gmt = (string) $post->post_modified_gmt;
		if ( $current_gmt !== $expected_gmt ) {
			return new \WP_Error(
				'wab_conflict',
				__( 'Post was modified since if_unmodified_since timestamp.', 'wp-ai-bridge' ),
				array(
					'status'                => 409,
					'current_modified_gmt'  => $current_gmt,
					'expected_modified_gmt' => $expected_gmt,
				)
			);
		}

		$before = array(
			'title'        => (string) $post->post_title,
			'status'       => (string) $post->post_status,
			'modified_gmt' => $current_gmt,
		);
		$before_snap = $this->capture_post_snapshot( $post );

		$rev_supported = post_type_supports( $post->post_type, 'revisions' ) && wp_revisions_enabled( $post );
		$prev_revs     = $rev_supported ? wp_get_post_revisions( $post->ID, array( 'fields' => 'ids', 'posts_per_page' => 1 ) ) : array();
		$prev_rev_id   = ! empty( $prev_revs ) ? (int) reset( $prev_revs ) : 0;

		$update_arr = array( 'ID' => $post->ID );
		if ( array_key_exists( 'title', $input ) ) {
			$update_arr['post_title'] = sanitize_text_field( (string) $input['title'] );
		}
		if ( array_key_exists( 'content', $input ) ) {
			$update_arr['post_content'] = wp_kses_post( (string) $input['content'] );
		}
		if ( array_key_exists( 'excerpt', $input ) ) {
			$update_arr['post_excerpt'] = wp_kses_post( (string) $input['excerpt'] );
		}
		if ( array_key_exists( 'status', $input ) ) {
			$obj       = get_post_type_object( $post->post_type );
			$new_stat  = sanitize_key( (string) $input['status'] );
			$allowed   = array( 'draft', 'pending', 'private', 'publish' );
			if ( in_array( $new_stat, $allowed, true ) ) {
				if ( 'publish' === $new_stat && ( ! $obj instanceof \WP_Post_Type || ! current_user_can( $obj->cap->publish_posts ) ) ) {
					$new_stat = 'draft';
				}
				$update_arr['post_status'] = $new_stat;
			}
		}

		$updated_id = wp_update_post( wp_slash( $update_arr ), true );
		if ( is_wp_error( $updated_id ) ) {
			return $updated_id;
		}

		$after_post    = get_post( $post->ID );
		$after_revs    = $rev_supported ? wp_get_post_revisions( $post->ID, array( 'fields' => 'ids', 'posts_per_page' => 1 ) ) : array();
		$after_rev_id  = ! empty( $after_revs ) ? (int) reset( $after_revs ) : 0;
		$rev_created   = $rev_supported && $after_rev_id > 0 && $after_rev_id !== $prev_rev_id;
		$rev_protection = ! $rev_supported ? 'unavailable' : ( $rev_created ? 'created' : 'not_created' );

		if ( $after_post instanceof \WP_Post ) {
			$this->stage_snapshot(
				'post',
				(string) $post->ID,
				'conditional',
				$before_snap,
				$this->capture_post_snapshot( $after_post )
			);
		}

		return array(
			'id'                  => (int) $post->ID,
			'status'              => $after_post instanceof \WP_Post ? (string) $after_post->post_status : (string) $post->post_status,
			'modified_gmt'        => $after_post instanceof \WP_Post ? (string) $after_post->post_modified_gmt : $current_gmt,
			'revision_supported'  => $rev_supported,
			'revision_created'    => $rev_created,
			'revision_id'         => $rev_created ? $after_rev_id : null,
			'revision_protection' => $rev_protection,
			'before'              => $before,
			'after'               => array(
				'title'        => $after_post instanceof \WP_Post ? (string) $after_post->post_title : '',
				'status'       => $after_post instanceof \WP_Post ? (string) $after_post->post_status : '',
				'modified_gmt' => $after_post instanceof \WP_Post ? (string) $after_post->post_modified_gmt : '',
			),
		);
	}

	/**
	 * Parses a UTC timestamp (`Y-m-d H:i:s` or ISO-8601) into canonical `Y-m-d H:i:s` UTC.
	 *
	 * Rejects relative date keywords (e.g. `now`) and normalizes zero-dates consistently.
	 *
	 * @param string $raw Raw timestamp string.
	 * @return ?string Canonical `Y-m-d H:i:s` or null if malformed.
	 */
	public static function normalize_utc_timestamp( string $raw ): ?string {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		if ( '0000-00-00 00:00:00' === $trimmed || '0000-00-00T00:00:00Z' === $trimmed ) {
			return '0000-00-00 00:00:00';
		}
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $trimmed ) ) {
			return null;
		}
		try {
			$has_tz = ( false !== strpos( $trimmed, 'Z' ) || false !== strpos( $trimmed, '+' ) || 1 === preg_match( '/[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?-\d{2}:?\d{2}$/', $trimmed ) );
			$dt     = $has_tz ? new \DateTimeImmutable( $trimmed ) : new \DateTimeImmutable( $trimmed, new \DateTimeZone( 'UTC' ) );
			return $dt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Parses a UTC timestamp (`Y-m-d H:i:s` or ISO-8601) into canonical `Y-m-d H:i:s` UTC.
	 *
	 * @param string $raw Raw timestamp string.
	 * @return ?string Canonical `Y-m-d H:i:s` or null if malformed.
	 */
	private function parse_utc_timestamp( string $raw ): ?string {
		return self::normalize_utc_timestamp( $raw );
	}

	/**
	 * Executes `wab/list-media`.
	 *
	 * @param array<string, mixed>|null $input Input args.
	 * @return array<string, mixed>
	 */
	public function exec_list_media( $input ): array {
		$args     = is_array( $input ) ? $input : array();
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;

		$q_args = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'paged'          => $page,
			'posts_per_page' => $per_page,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( ! empty( $args['search'] ) ) {
			$q_args['s'] = sanitize_text_field( (string) $args['search'] );
		}
		if ( ! empty( $args['mime_type'] ) ) {
			$q_args['post_mime_type'] = sanitize_text_field( (string) $args['mime_type'] );
		}

		$q     = new \WP_Query( $q_args );
		$items = array();
		foreach ( $q->posts as $att ) {
			if ( ! $att instanceof \WP_Post || ! current_user_can( 'read_post', $att->ID ) ) {
				continue;
			}
			$items[] = array(
				'id'        => (int) $att->ID,
				'title'     => (string) $att->post_title,
				'mime_type' => (string) $att->post_mime_type,
				'url'       => (string) wp_get_attachment_url( $att->ID ),
			);
		}

		return array(
			'items' => $items,
			'total' => (int) $q->found_posts,
		);
	}

	/**
	 * Executes `wab/get-media`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_media( array $input ) {
		$id  = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$att = $id > 0 ? get_post( $id ) : null;
		if ( ! $att instanceof \WP_Post || 'attachment' !== $att->post_type ) {
			return new \WP_Error( 'wab_not_found', __( 'Media attachment not found.', 'wp-ai-bridge' ) );
		}
		if ( ! current_user_can( 'read_post', $att->ID ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to read this media item.', 'wp-ai-bridge' ) );
		}

		return array(
			'id'          => (int) $att->ID,
			'url'         => (string) wp_get_attachment_url( $att->ID ),
			'mime_type'   => (string) $att->post_mime_type,
			'title'       => (string) $att->post_title,
			'alt'         => (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
			'caption'     => (string) $att->post_excerpt,
			'description' => (string) $att->post_content,
		);
	}

	/**
	 * Executes `wab/update-media`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_media( array $input ) {
		$id  = isset( $input['id'] ) ? absint( $input['id'] ) : 0;
		$att = $id > 0 ? get_post( $id ) : null;
		if ( ! $att instanceof \WP_Post || 'attachment' !== $att->post_type ) {
			return new \WP_Error( 'wab_not_found', __( 'Media attachment not found.', 'wp-ai-bridge' ) );
		}
		if ( ! current_user_can( 'edit_post', $att->ID ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit this media item.', 'wp-ai-bridge' ) );
		}

		$before = array(
			'title'       => (string) $att->post_title,
			'alt'         => (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
			'caption'     => (string) $att->post_excerpt,
			'description' => (string) $att->post_content,
		);
		$before_snap = $this->capture_media_snapshot( $att );

		$update  = array( 'ID' => $att->ID );
		$changed = array();
		if ( array_key_exists( 'title', $input ) ) {
			$update['post_title'] = sanitize_text_field( (string) $input['title'] );
			$changed[]            = 'title';
		}
		if ( array_key_exists( 'caption', $input ) ) {
			$update['post_excerpt'] = wp_kses_post( (string) $input['caption'] );
			$changed[]              = 'caption';
		}
		if ( array_key_exists( 'description', $input ) ) {
			$update['post_content'] = wp_kses_post( (string) $input['description'] );
			$changed[]              = 'description';
		}
		if ( count( $update ) > 1 ) {
			$res = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		if ( array_key_exists( 'alt', $input ) ) {
			update_post_meta( $att->ID, '_wp_attachment_image_alt', sanitize_text_field( (string) $input['alt'] ) );
			$changed[] = 'alt';
		}

		$updated = get_post( $att->ID );
		if ( $updated instanceof \WP_Post ) {
			$this->stage_snapshot(
				'attachment',
				(string) $att->ID,
				'conditional',
				$before_snap,
				$this->capture_media_snapshot( $updated )
			);
		}

		return array(
			'id'             => (int) $att->ID,
			'updated_fields' => $changed,
			'before'         => $before,
			'after'          => array(
				'title'       => $updated instanceof \WP_Post ? (string) $updated->post_title : '',
				'alt'         => (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
				'caption'     => $updated instanceof \WP_Post ? (string) $updated->post_excerpt : '',
				'description' => $updated instanceof \WP_Post ? (string) $updated->post_content : '',
			),
		);
	}

	/**
	 * Executes `wab/sideload-media` (JPEG/PNG/GIF/WebP only, hard 5 MB download cap, SSRF-safe).
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_sideload_media( array $input ) {
		$url     = isset( $input['url'] ) ? trim( (string) $input['url'] ) : '';
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;

		if ( $post_id > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to attach media to that post.', 'wp-ai-bridge' ) );
		}

		$parsed = wp_parse_url( $url );
		$scheme = is_array( $parsed ) && isset( $parsed['scheme'] ) ? strtolower( (string) $parsed['scheme'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || empty( $parsed['host'] ) ) {
			return new \WP_Error( 'wab_invalid_url', __( 'Only valid HTTP or HTTPS image URLs are allowed.', 'wp-ai-bridge' ) );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$path_part = isset( $parsed['path'] ) ? (string) $parsed['path'] : '';
		$basename  = wp_basename( $path_part );
		if ( '' === $basename || false === strpos( $basename, '.' ) ) {
			$basename = 'image.jpg';
		}

		$tmp = wp_tempnam( $basename );
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			return new \WP_Error( 'wab_temp_failed', __( 'Could not allocate temporary download file.', 'wp-ai-bridge' ) );
		}

		try {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => 15,
					'redirection'         => 3,
					'reject_unsafe_urls'  => true,
					'stream'              => true,
					'filename'            => $tmp,
					'limit_response_size' => self::SIDELOAD_MAX_BYTES + 1,
				)
			);

			if ( is_wp_error( $response ) ) {
				return new \WP_Error( 'wab_sideload_blocked', $response->get_error_message() );
			}

			$http_code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $http_code ) {
				return new \WP_Error( 'wab_sideload_http_error', __( 'Remote server returned a non-200 HTTP status.', 'wp-ai-bridge' ) );
			}

			$content_length = wp_remote_retrieve_header( $response, 'content-length' );
			if ( '' !== (string) $content_length && (int) $content_length > self::SIDELOAD_MAX_BYTES ) {
				return new \WP_Error( 'wab_sideload_size', __( 'Remote Content-Length exceeds the 5 MB limit.', 'wp-ai-bridge' ) );
			}

			$size = file_exists( $tmp ) ? (int) filesize( $tmp ) : 0;
			if ( $size <= 0 || $size > self::SIDELOAD_MAX_BYTES ) {
				return new \WP_Error( 'wab_sideload_size', __( 'Downloaded file is empty or exceeds the 5 MB limit.', 'wp-ai-bridge' ) );
			}

			$checked = wp_check_filetype_and_ext( $tmp, $basename, self::ALLOWED_IMAGE_MIME );
			$ext     = ! empty( $checked['ext'] ) ? strtolower( (string) $checked['ext'] ) : '';
			$type    = ! empty( $checked['type'] ) ? strtolower( (string) $checked['type'] ) : '';

			if ( '' === $ext || '' === $type || 'image/svg+xml' === $type || ! in_array( $type, self::ALLOWED_IMAGE_MIME, true ) ) {
				return new \WP_Error( 'wab_invalid_mime', __( 'Only JPEG, PNG, GIF, and WebP images are permitted (SVG is prohibited).', 'wp-ai-bridge' ) );
			}

			if ( function_exists( 'finfo_open' ) ) {
				$finfo = finfo_open( FILEINFO_MIME_TYPE );
				if ( $finfo ) {
					$detected = strtolower( (string) finfo_file( $finfo, $tmp ) );
					finfo_close( $finfo );
					if ( 'image/svg+xml' === $detected || ! in_array( $detected, self::ALLOWED_IMAGE_MIME, true ) ) {
						return new \WP_Error( 'wab_invalid_mime', __( 'File contents did not match an allowed image MIME type.', 'wp-ai-bridge' ) );
					}
				}
			}

			$file_array = array(
				'name'     => sanitize_file_name( $basename ),
				'tmp_name' => $tmp,
				'size'     => $size,
			);
			$title      = isset( $input['title'] ) ? sanitize_text_field( (string) $input['title'] ) : '';
			$att_id     = media_handle_sideload( $file_array, $post_id, $title );
			if ( is_wp_error( $att_id ) ) {
				return $att_id;
			}

			if ( ! empty( $input['alt'] ) ) {
				update_post_meta( $att_id, '_wp_attachment_image_alt', sanitize_text_field( (string) $input['alt'] ) );
			}

			$att_post            = get_post( $att_id );
			$media_trash_enabled = ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH && ( ! defined( 'EMPTY_TRASH_DAYS' ) || (int) EMPTY_TRASH_DAYS > 0 ) );
			if ( $media_trash_enabled && $att_post instanceof \WP_Post ) {
				$this->stage_snapshot(
					'attachment',
					(string) $att_id,
					'conditional',
					array(
						'exists'    => false,
						'post_type' => 'attachment',
					),
					array(
						'exists'            => true,
						'id'                => (int) $att_id,
						'post_type'         => 'attachment',
						'post_status'       => (string) $att_post->post_status,
						'title'             => (string) $att_post->post_title,
						'mime_type'         => (string) $type,
						'post_modified_gmt' => (string) $att_post->post_modified_gmt,
					)
				);
			} else {
				$this->stage_snapshot( 'attachment', (string) $att_id, 'not_reversible', null, null );
			}

			return array(
				'id'        => (int) $att_id,
				'url'       => (string) wp_get_attachment_url( $att_id ),
				'mime_type' => $type,
				'bytes'     => $size,
			);
		} finally {
			if ( file_exists( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Executes `wab/list-terms` (`category` & `post_tag` only).
	 *
	 * @param array<string, mixed>|null $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_list_terms( $input ) {
		$args     = is_array( $input ) ? $input : array();
		$taxonomy = isset( $args['taxonomy'] ) ? sanitize_key( (string) $args['taxonomy'] ) : 'category';
		if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
			return new \WP_Error( 'wab_invalid_taxonomy', __( 'Only category and post_tag are supported.', 'wp-ai-bridge' ) );
		}

		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? max( 1, min( 50, (int) $args['per_page'] ) ) : 20;

		$q_args = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => $per_page,
			'offset'     => ( $page - 1 ) * $per_page,
		);
		if ( ! empty( $args['search'] ) ) {
			$q_args['search'] = sanitize_text_field( (string) $args['search'] );
		}

		$terms = get_terms( $q_args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		$items = array();
		foreach ( $terms as $t ) {
			if ( ! $t instanceof \WP_Term ) {
				continue;
			}
			$items[] = array(
				'term_id'     => (int) $t->term_id,
				'taxonomy'    => (string) $t->taxonomy,
				'name'        => (string) $t->name,
				'slug'        => (string) $t->slug,
				'description' => (string) $t->description,
			);
		}

		$total = wp_count_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false ) );
		return array(
			'items' => $items,
			'total' => is_wp_error( $total ) ? count( $items ) : (int) $total,
		);
	}

	/**
	 * Executes `wab/create-term`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_create_term( array $input ) {
		$taxonomy = isset( $input['taxonomy'] ) ? sanitize_key( (string) $input['taxonomy'] ) : '';
		if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
			return new \WP_Error( 'wab_invalid_taxonomy', __( 'Only category and post_tag are supported.', 'wp-ai-bridge' ) );
		}
		$tax_obj = get_taxonomy( $taxonomy );
		if ( ! $tax_obj instanceof \WP_Taxonomy || ! current_user_can( $tax_obj->cap->manage_terms ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to create terms in this taxonomy.', 'wp-ai-bridge' ) );
		}

		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Term name is required.', 'wp-ai-bridge' ) );
		}

		$term_args = array();
		if ( isset( $input['slug'] ) ) {
			$term_args['slug'] = sanitize_title( (string) $input['slug'] );
		}
		if ( isset( $input['description'] ) ) {
			$term_args['description'] = wp_kses_post( (string) $input['description'] );
		}
		if ( isset( $input['parent'] ) && 'category' === $taxonomy ) {
			$term_args['parent'] = absint( $input['parent'] );
		}

		$created = wp_insert_term( $name, $taxonomy, $term_args );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$term = get_term( (int) $created['term_id'], $taxonomy );
		$this->stage_snapshot( 'term', (string) $created['term_id'], 'not_reversible', null, null );

		return array(
			'term_id'  => (int) $created['term_id'],
			'taxonomy' => $taxonomy,
			'name'     => $term instanceof \WP_Term ? (string) $term->name : $name,
			'slug'     => $term instanceof \WP_Term ? (string) $term->slug : '',
		);
	}

	/**
	 * Executes `wab/update-term`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_term( array $input ) {
		$taxonomy = isset( $input['taxonomy'] ) ? sanitize_key( (string) $input['taxonomy'] ) : '';
		$term_id  = isset( $input['term_id'] ) ? absint( $input['term_id'] ) : 0;
		if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) || $term_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Valid taxonomy (category/post_tag) and term_id are required.', 'wp-ai-bridge' ) );
		}
		$tax_obj = get_taxonomy( $taxonomy );
		if ( ! $tax_obj instanceof \WP_Taxonomy || ! current_user_can( $tax_obj->cap->edit_terms ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit terms in this taxonomy.', 'wp-ai-bridge' ) );
		}

		$existing = get_term( $term_id, $taxonomy );
		if ( ! $existing instanceof \WP_Term ) {
			return new \WP_Error( 'wab_not_found', __( 'Term not found.', 'wp-ai-bridge' ) );
		}

		$before    = array(
			'name'        => (string) $existing->name,
			'slug'        => (string) $existing->slug,
			'description' => (string) $existing->description,
		);
		$before_snap = $this->capture_term_snapshot( $existing );
		$term_args = array();
		if ( array_key_exists( 'name', $input ) ) {
			$term_args['name'] = sanitize_text_field( (string) $input['name'] );
		}
		if ( array_key_exists( 'slug', $input ) ) {
			$term_args['slug'] = sanitize_title( (string) $input['slug'] );
		}
		if ( array_key_exists( 'description', $input ) ) {
			$term_args['description'] = wp_kses_post( (string) $input['description'] );
		}

		$updated = wp_update_term( $term_id, $taxonomy, $term_args );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		$term = get_term( $term_id, $taxonomy );
		if ( $term instanceof \WP_Term ) {
			$this->stage_snapshot(
				'term',
				(string) $term_id,
				'conditional',
				$before_snap,
				$this->capture_term_snapshot( $term )
			);
		}

		return array(
			'term_id'  => $term_id,
			'taxonomy' => $taxonomy,
			'name'     => $term instanceof \WP_Term ? (string) $term->name : $before['name'],
			'before'   => $before,
			'after'    => array(
				'name'        => $term instanceof \WP_Term ? (string) $term->name : '',
				'slug'        => $term instanceof \WP_Term ? (string) $term->slug : '',
				'description' => $term instanceof \WP_Term ? (string) $term->description : '',
			),
		);
	}

	/**
	 * Executes `wab/list-menus`.
	 *
	 * @param array<string, mixed>|null $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_list_menus( $input ) {
		$args    = is_array( $input ) ? $input : array();
		$menu_id = isset( $args['menu_id'] ) ? absint( $args['menu_id'] ) : 0;

		$menus = array();
		if ( $menu_id > 0 ) {
			$m = wp_get_nav_menu_object( $menu_id );
			if ( ! $m instanceof \WP_Term ) {
				return new \WP_Error( 'wab_not_found', __( 'Navigation menu not found.', 'wp-ai-bridge' ) );
			}
			$menus[] = $this->format_menu_summary( $m );
		} else {
			foreach ( wp_get_nav_menus() as $m ) {
				if ( $m instanceof \WP_Term ) {
					$menus[] = $this->format_menu_summary( $m );
				}
			}
		}

		return array(
			'menus'     => $menus,
			'locations' => get_nav_menu_locations(),
		);
	}

	/**
	 * Executes `wab/create-menu`.
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_create_menu( array $input ) {
		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		if ( '' === $name ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Menu name is required.', 'wp-ai-bridge' ) );
		}
		$menu_id = wp_create_nav_menu( $name );
		if ( is_wp_error( $menu_id ) ) {
			return $menu_id;
		}
		$this->stage_snapshot( 'nav_menu', (string) $menu_id, 'not_reversible', null, null );
		return array(
			'term_id' => (int) $menu_id,
			'name'    => $name,
		);
	}

	/**
	 * Executes `wab/update-menu` with non-destructive `items[]` semantics and pre-edit audit summary.
	 *
	 * - Entry with `item_id`: updates that existing item (validated to belong to `$menu_id`).
	 * - Entry without `item_id`: creates a new menu item.
	 * - Omitted existing items: remain completely untouched (never deleted).
	 *
	 * @param array<string, mixed> $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_menu( array $input ) {
		$menu_id = isset( $input['menu_id'] ) ? absint( $input['menu_id'] ) : 0;
		$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : null;
		if ( ! $menu instanceof \WP_Term ) {
			return new \WP_Error( 'wab_not_found', __( 'Navigation menu not found.', 'wp-ai-bridge' ) );
		}

		$pre_edit_menu = $this->format_menu_summary( $menu );
		$before_snap   = $this->capture_menu_snapshot( $menu );
		$existing_ids  = array();
		foreach ( $pre_edit_menu['items'] as $existing_item ) {
			$existing_ids[ (int) $existing_item['id'] ] = true;
		}

		if ( array_key_exists( 'name', $input ) ) {
			$new_name = sanitize_text_field( (string) $input['name'] );
			if ( '' !== $new_name ) {
				$res = wp_update_nav_menu_object( $menu_id, array( 'menu-name' => $new_name ) );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
		}

		if ( isset( $input['locations'] ) && is_array( $input['locations'] ) ) {
			$registered  = get_registered_nav_menus();
			$locs        = get_nav_menu_locations();
			$prev_owners = array();
			foreach ( $input['locations'] as $loc ) {
				$loc_key = sanitize_key( (string) $loc );
				if ( isset( $registered[ $loc_key ] ) ) {
					if ( isset( $locs[ $loc_key ] ) && (int) $locs[ $loc_key ] > 0 && (int) $locs[ $loc_key ] !== $menu_id ) {
						$prev_owners[ $loc_key ] = (int) $locs[ $loc_key ];
					}
					$locs[ $loc_key ] = $menu_id;
				}
			}
			if ( ! empty( $prev_owners ) ) {
				$before_snap['previous_location_owners'] = $prev_owners;
			}
			set_theme_mod( 'nav_menu_locations', $locs );
		}

		$updated_items = array();
		if ( isset( $input['items'] ) && is_array( $input['items'] ) ) {
			foreach ( $input['items'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'Each menu item entry must be an object.', 'wp-ai-bridge' ) );
				}

				$item_id = isset( $entry['item_id'] ) ? absint( $entry['item_id'] ) : 0;
				if ( $item_id > 0 && ! isset( $existing_ids[ $item_id ] ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'Menu item_id does not belong to the target menu.', 'wp-ai-bridge' ) );
				}

				$item_type = isset( $entry['type'] ) ? sanitize_key( (string) $entry['type'] ) : 'custom';
				if ( ! in_array( $item_type, array( 'custom', 'post_type', 'taxonomy' ), true ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'Unsupported menu item type.', 'wp-ai-bridge' ) );
				}

				$menu_item_data = array(
					'menu-item-status' => 'publish',
					'menu-item-type'   => $item_type,
				);
				if ( array_key_exists( 'title', $entry ) ) {
					$menu_item_data['menu-item-title'] = sanitize_text_field( (string) $entry['title'] );
				}
				if ( array_key_exists( 'parent', $entry ) ) {
					$menu_item_data['menu-item-parent-id'] = absint( $entry['parent'] );
				}
				if ( array_key_exists( 'position', $entry ) ) {
					$menu_item_data['menu-item-position'] = (int) $entry['position'];
				}
				if ( 'custom' === $item_type ) {
					$url    = isset( $entry['url'] ) ? trim( (string) $entry['url'] ) : '';
					$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
					if ( '' !== $url && ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
						return new \WP_Error( 'ability_invalid_input', __( 'Custom menu item URLs must use http or https.', 'wp-ai-bridge' ) );
					}
					$menu_item_data['menu-item-url'] = esc_url_raw( $url );
				} else {
					if ( ! empty( $entry['object'] ) ) {
						$menu_item_data['menu-item-object'] = sanitize_key( (string) $entry['object'] );
					}
					if ( ! empty( $entry['object_id'] ) ) {
						$menu_item_data['menu-item-object-id'] = absint( $entry['object_id'] );
					}
				}

				$saved_item_id = wp_update_nav_menu_item( $menu_id, $item_id, $menu_item_data );
				if ( is_wp_error( $saved_item_id ) ) {
					return $saved_item_id;
				}
				$updated_items[] = (int) $saved_item_id;
			}
		}

		$post_items = wp_get_nav_menu_items( $menu_id );
		$after_menu = wp_get_nav_menu_object( $menu_id );
		if ( $after_menu instanceof \WP_Term ) {
			$this->stage_snapshot(
				'nav_menu',
				(string) $menu_id,
				'conditional',
				$before_snap,
				$this->capture_menu_snapshot( $after_menu )
			);
		}

		return array(
			'menu_id'       => $menu_id,
			'item_count'    => is_array( $post_items ) ? count( $post_items ) : 0,
			'touched_items' => $updated_items,
			'pre_edit_menu' => $pre_edit_menu,
		);
	}

	/**
	 * Formats a compact, bounded menu summary for listing and pre-edit audit logs.
	 *
	 * @param \WP_Term $menu Navigation menu term.
	 * @return array<string, mixed>
	 */
	private function format_menu_summary( \WP_Term $menu ): array {
		$items_raw = wp_get_nav_menu_items( $menu->term_id );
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
					'url'       => (string) $item->url,
				);
			}
		}
		return array(
			'term_id' => (int) $menu->term_id,
			'name'    => (string) $menu->name,
			'items'   => $items,
		);
	}

	/**
	 * Stages B5 snapshot metadata for the active Audit_Log instance if attached.
	 *
	 * @param string               $target_type     Target resource type.
	 * @param string               $target_id       Target resource ID.
	 * @param string               $reversible      Reversibility classification.
	 * @param ?array<string,mixed> $before_snapshot Pre-mutation allowlisted state.
	 * @param ?array<string,mixed> $after_snapshot  Post-mutation allowlisted state.
	 * @return void
	 */
	private function stage_snapshot(
		string $target_type,
		string $target_id,
		string $reversible,
		?array $before_snapshot,
		?array $after_snapshot
	): void {
		if ( ! $this->audit_log ) {
			return;
		}
		$this->audit_log->set_pending_snapshot(
			array(
				'target_type'     => $target_type,
				'target_id'       => $target_id,
				'reversible'      => $reversible,
				'before_snapshot' => $before_snapshot,
				'after_snapshot'  => $after_snapshot,
			)
		);
	}

	/**
	 * Captures allowlisted B4 post fields for B5 snapshot storage (no arbitrary meta/options).
	 *
	 * @param \WP_Post $post Post object.
	 * @return array<string, mixed>
	 */
	private function capture_post_snapshot( \WP_Post $post ): array {
		return array(
			'id'                => (int) $post->ID,
			'post_type'         => (string) $post->post_type,
			'post_title'        => (string) $post->post_title,
			'post_content'      => (string) $post->post_content,
			'post_excerpt'      => (string) $post->post_excerpt,
			'post_status'       => (string) $post->post_status,
			'post_modified_gmt' => (string) $post->post_modified_gmt,
		);
	}

	/**
	 * Captures allowlisted media metadata fields (no filesystem paths or arbitrary meta).
	 *
	 * @param \WP_Post $att Attachment post object.
	 * @return array<string, mixed>
	 */
	private function capture_media_snapshot( \WP_Post $att ): array {
		return array(
			'id'                => (int) $att->ID,
			'title'             => (string) $att->post_title,
			'alt'               => (string) get_post_meta( $att->ID, '_wp_attachment_image_alt', true ),
			'caption'           => (string) $att->post_excerpt,
			'description'       => (string) $att->post_content,
			'post_modified_gmt' => (string) $att->post_modified_gmt,
		);
	}

	/**
	 * Captures allowlisted term fields (`category` / `post_tag` only).
	 *
	 * @param \WP_Term $term Term object.
	 * @return array<string, mixed>
	 */
	private function capture_term_snapshot( \WP_Term $term ): array {
		return array(
			'term_id'     => (int) $term->term_id,
			'taxonomy'    => (string) $term->taxonomy,
			'name'        => (string) $term->name,
			'slug'        => (string) $term->slug,
			'description' => (string) $term->description,
			'parent'      => (int) $term->parent,
		);
	}

	/**
	 * Captures allowlisted navigation menu, assigned locations, and item state.
	 *
	 * @param \WP_Term $menu Menu term object.
	 * @return array<string, mixed>
	 */
	private function capture_menu_snapshot( \WP_Term $menu ): array {
		$menu_id   = (int) $menu->term_id;
		$locs_raw  = get_nav_menu_locations();
		$assigned  = array();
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
}
