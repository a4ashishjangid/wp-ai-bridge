<?php
/**
 * B9 Step 1 Unified SEO Tools (`wab/get-seo`, `wab/update-seo`) for Yoast SEO and Rank Math (`FR-011`, `FR-027`, `NFR-009`).
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and executes runtime-optional SEO tools.
 */
class SEO_Tools {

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
	 * Post types excluded from SEO edits.
	 *
	 * @var array<int, string>
	 */
	const EXCLUDED_POST_TYPES = array( 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'wp_global_styles', 'wp_navigation' );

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
	 * Registers default-closed B9 SEO MCP tools.
	 *
	 * @return void
	 */
	public function register_tools(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'wab/get-seo',
			array(
				'label'               => __( 'Get Post SEO Metadata', 'wp-ai-bridge' ),
				'description'         => __( 'Reads SEO title, meta description, focus keyword, and noindex flags from active Yoast SEO or Rank Math integrations.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'  => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'provider' => array(
							'type' => 'string',
							'enum' => array( 'yoast', 'rank_math' ),
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_seo' ),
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
			'wab/update-seo',
			array(
				'label'               => __( 'Update Post SEO Metadata', 'wp-ai-bridge' ),
				'description'         => __( 'Updates SEO title, meta description, focus keyword, and noindex flags while preserving %variable% placeholders and enforcing if_unmodified_since concurrency. Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'             => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'provider'            => array(
							'type' => 'string',
							'enum' => array( 'yoast', 'rank_math' ),
						),
						'if_unmodified_since' => array( 'type' => 'string' ),
						'title'               => array( 'type' => 'string' ),
						'description'         => array( 'type' => 'string' ),
						'focus_keyword'       => array( 'type' => 'string' ),
						'noindex'             => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'post_id', 'if_unmodified_since' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_seo' ),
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
	 * Executes `wab/get-seo`.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_seo( $input ) {
		$args    = is_array( $input ) ? $input : array();
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$post    = $this->validate_target_post( $post_id, 'edit' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$requested_provider = isset( $args['provider'] ) ? (string) $args['provider'] : null;
		$provider           = $this->resolve_provider( $requested_provider );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		$data = $this->read_provider_seo( $provider['slug'], $post_id );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return array(
			'post_id'             => $post_id,
			'post_type'           => (string) $post->post_type,
			'post_modified_gmt'   => (string) $post->post_modified_gmt,
			'if_unmodified_since' => $this->compute_seo_concurrency_token( $post, $provider['slug'], $data ),
			'provider'            => $provider['slug'],
			'provider_version'    => $provider['version'],
			'seo'                 => $data,
		);
	}

	/**
	 * Executes `wab/update-seo`.
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_seo( $input ) {
		$args    = is_array( $input ) ? $input : array();
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$post    = $this->validate_target_post( $post_id, 'edit' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$has_any_field = array_key_exists( 'title', $args )
			|| array_key_exists( 'description', $args )
			|| array_key_exists( 'focus_keyword', $args )
			|| array_key_exists( 'noindex', $args );

		if ( ! $has_any_field ) {
			return new \WP_Error(
				'ability_invalid_input',
				__( 'At least one SEO field (title, description, focus_keyword, noindex) must be provided.', 'wp-ai-bridge' ),
				array( 'status' => 400 )
			);
		}

		$raw_if_unmod = isset( $args['if_unmodified_since'] ) ? trim( (string) $args['if_unmodified_since'] ) : '';
		if ( '' === $raw_if_unmod ) {
			return new \WP_Error(
				'ability_invalid_input',
				__( 'if_unmodified_since is required for wab/update-seo.', 'wp-ai-bridge' ),
				array( 'status' => 400 )
			);
		}

		$parsed_token = $this->parse_seo_concurrency_token( $raw_if_unmod );
		if ( null === $parsed_token ) {
			return new \WP_Error(
				'ability_invalid_input',
				__( 'Invalid if_unmodified_since concurrency token format.', 'wp-ai-bridge' ),
				array( 'status' => 400 )
			);
		}

		$sanitized = array();
		foreach ( array( 'title', 'description', 'focus_keyword' ) as $text_field ) {
			if ( array_key_exists( $text_field, $args ) ) {
				if ( ! is_string( $args[ $text_field ] ) ) {
					return new \WP_Error(
						'ability_invalid_input',
						sprintf( 'Field "%s" must be a string.', $text_field ),
						array( 'status' => 400 )
					);
				}
				$sanitized[ $text_field ] = $this->sanitize_seo_text( $args[ $text_field ] );
			}
		}

		if ( array_key_exists( 'noindex', $args ) ) {
			if ( ! is_bool( $args['noindex'] ) ) {
				return new \WP_Error(
					'ability_invalid_input',
					__( 'Field "noindex" must be a boolean.', 'wp-ai-bridge' ),
					array( 'status' => 400 )
				);
			}
			$sanitized['noindex'] = (bool) $args['noindex'];
		}

		$requested_provider = isset( $args['provider'] ) ? (string) $args['provider'] : null;
		$provider           = $this->resolve_provider( $requested_provider );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		$before = $this->read_provider_seo( $provider['slug'], $post_id );
		if ( is_wp_error( $before ) ) {
			return $before;
		}

		$current_ts    = $this->parse_utc_timestamp( (string) $post->post_modified_gmt );
		$current_token = $this->compute_seo_concurrency_token( $post, $provider['slug'], $before );
		$is_empty_seo  = ( '' === $before['title'] && '' === $before['description'] && '' === $before['focus_keyword'] && false === $before['noindex'] );

		if ( null !== $parsed_token['hash'] ) {
			$expected_token = $parsed_token['ts'] . '|seo:' . $parsed_token['hash'];
			$matches        = hash_equals( $current_token, $expected_token );
		} else {
			// Bare timestamps are only accepted before any managed SEO values exist; once SEO metadata is populated, require the full token from wab/get-seo.
			$matches = ( null !== $current_ts && $current_ts === $parsed_token['ts'] && $is_empty_seo );
		}

		if ( ! $matches ) {
			return new \WP_Error(
				'wab_conflict',
				__( 'Post or SEO metadata was modified since the provided if_unmodified_since token.', 'wp-ai-bridge' ),
				array(
					'status'              => 409,
					'post_modified_gmt'   => (string) $post->post_modified_gmt,
					'if_unmodified_since' => $current_token,
				)
			);
		}

		$write_res = $this->write_provider_seo( $provider['slug'], $post_id, $sanitized );
		if ( is_wp_error( $write_res ) ) {
			return $write_res;
		}

		clean_post_cache( $post_id );
		$cache_purge = $this->integrations->purge_caches();

		$after = $this->read_provider_seo( $provider['slug'], $post_id );
		if ( is_wp_error( $after ) ) {
			return $after;
		}

		return array(
			'post_id'             => $post_id,
			'post_type'           => (string) $post->post_type,
			'post_modified_gmt'   => (string) $post->post_modified_gmt,
			'if_unmodified_since' => $this->compute_seo_concurrency_token( $post, $provider['slug'], $after ),
			'provider'            => $provider['slug'],
			'provider_version'    => $provider['version'],
			'reversible'          => 'not_reversible',
			'before'              => $before,
			'after'               => $after,
			'cache_purge'         => $cache_purge,
		);
	}

	/**
	 * Sanitizes single-line SEO text while preserving Yoast `%%variable%%` and Rank Math `%variable%` tokens.
	 *
	 * Unlike `sanitize_text_field()`, this does not strip `/%[a-f0-9]{2}/i` sequences
	 * that otherwise corrupt placeholders such as `%date%`, `%category%`, or `%%category%%`.
	 *
	 * @param string $value Raw SEO text input.
	 * @return string
	 */
	private function sanitize_seo_text( string $value ): string {
		$filtered = wp_check_invalid_utf8( $value );
		if ( false !== strpos( $filtered, '<' ) ) {
			$filtered = wp_pre_kses_less_than( $filtered );
			$filtered = wp_strip_all_tags( $filtered, false );
			$filtered = str_replace( "<\n", "\n", $filtered );
		}
		$filtered = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $filtered );
		if ( ! is_string( $filtered ) ) {
			$filtered = '';
		}
		$filtered = preg_replace( '/[\r\n\t ]+/', ' ', $filtered );
		return is_string( $filtered ) ? trim( $filtered ) : '';
	}

	/**
	 * Validates post existence, type, CPT access governance, and edit_post capability.
	 *
	 * @param int    $post_id Target post ID.
	 * @param string $mode    Required CPT access mode (`read` or `edit`).
	 * @return \WP_Post|\WP_Error
	 */
	private function validate_target_post( int $post_id, string $mode = 'read' ) {
		if ( $post_id <= 0 ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A valid post_id is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, self::EXCLUDED_POST_TYPES, true ) ) {
			return new \WP_Error( 'wab_post_not_found', __( 'Target post not found or unsupported post type.', 'wp-ai-bridge' ), array( 'status' => 404 ) );
		}

		if ( ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
			$access = $this->permissions->get_cpt_access( (string) $post->post_type );
			if ( 'none' === $access ) {
				return new \WP_Error( 'ability_permission_denied', __( 'Custom post type access is disabled for SEO operations.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
			}
			if ( 'edit' === $mode && 'edit' !== $access ) {
				return new \WP_Error( 'ability_permission_denied', __( 'Custom post type is configured as read-only.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
			}
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to edit SEO metadata for this post.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		return $post;
	}

	/**
	 * Resolves the active, compatible SEO provider via Integration_Manager.
	 *
	 * Requires explicit `provider` when both Yoast SEO and Rank Math are active.
	 *
	 * @param ?string $requested Requested provider (`yoast` | `rank_math` | null).
	 * @return array{slug: string, version: string}|\WP_Error
	 */
	private function resolve_provider( ?string $requested ) {
		$seo_adapters = $this->integrations->get_by_category( 'seo' );
		$map          = array(
			'yoast'     => $seo_adapters['yoast-seo'] ?? null,
			'rank_math' => $seo_adapters['rank-math'] ?? null,
		);

		if ( null !== $requested && '' !== $requested ) {
			if ( ! isset( $map[ $requested ] ) ) {
				return new \WP_Error(
					'wab_unsupported_provider',
					sprintf( 'Unsupported SEO provider "%s". Supported providers: yoast, rank_math.', $requested ),
					array( 'status' => 400 )
				);
			}
			$adapter = $map[ $requested ];
			if ( ! $adapter instanceof Integration_Interface || ! $adapter->is_active() ) {
				return new \WP_Error(
					'wab_integration_inactive',
					sprintf( 'Requested SEO provider "%s" is not active.', $requested ),
					array( 'status' => 400 )
				);
			}
			if ( ! $adapter->is_compatible() ) {
				return new \WP_Error(
					'wab_integration_incompatible',
					sprintf( 'Requested SEO provider "%s" is an unsupported or incompatible version.', $requested ),
					array( 'status' => 400 )
				);
			}
			$status = $adapter->get_status();
			return array(
				'slug'    => $requested,
				'version' => (string) ( $status['version'] ?? '' ),
			);
		}

		$active_compat = array();
		$active_incompat = array();
		foreach ( $map as $slug => $adapter ) {
			if ( ! $adapter instanceof Integration_Interface || ! $adapter->is_active() ) {
				continue;
			}
			if ( $adapter->is_compatible() ) {
				$status          = $adapter->get_status();
				$active_compat[] = array(
					'slug'    => $slug,
					'version' => (string) ( $status['version'] ?? '' ),
				);
			} else {
				$active_incompat[] = $slug;
			}
		}

		if ( count( $active_compat ) > 1 ) {
			return new \WP_Error(
				'wab_ambiguous_provider',
				__( 'Both Yoast SEO and Rank Math are active; please specify an explicit provider ("yoast" or "rank_math").', 'wp-ai-bridge' ),
				array( 'status' => 400 )
			);
		}

		if ( 1 === count( $active_compat ) ) {
			return $active_compat[0];
		}

		if ( ! empty( $active_incompat ) ) {
			return new \WP_Error(
				'wab_integration_incompatible',
				sprintf( 'Active SEO integration (%s) is an unsupported or incompatible version.', implode( ', ', $active_incompat ) ),
				array( 'status' => 400 )
			);
		}

		return new \WP_Error(
			'wab_integration_unavailable',
			__( 'No active, compatible SEO plugin (Yoast SEO or Rank Math) is detected.', 'wp-ai-bridge' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Reads allowlisted SEO fields from the resolved provider's public API.
	 *
	 * @param string $provider `yoast` or `rank_math`.
	 * @param int    $post_id  Post ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function read_provider_seo( string $provider, int $post_id ) {
		if ( 'yoast' === $provider ) {
			if ( ! class_exists( 'WPSEO_Meta' ) ) {
				return new \WP_Error( 'wab_integration_incompatible', __( 'WPSEO_Meta API is unavailable.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}
			return array(
				'title'         => (string) \WPSEO_Meta::get_value( 'title', $post_id ),
				'description'   => (string) \WPSEO_Meta::get_value( 'metadesc', $post_id ),
				'focus_keyword' => (string) \WPSEO_Meta::get_value( 'focuskw', $post_id ),
				'noindex'       => ( '1' === (string) \WPSEO_Meta::get_value( 'meta-robots-noindex', $post_id ) ),
			);
		}

		if ( 'rank_math' === $provider ) {
			if ( ! class_exists( 'RankMath\\Helper' ) ) {
				return new \WP_Error( 'wab_integration_incompatible', __( 'RankMath\\Helper API is unavailable.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}
			// Read live post meta directly because RankMath\Post::get_metadata() caches per-request state across update_post_meta().
			$robots = get_post_meta( $post_id, 'rank_math_robots', true );
			if ( ! is_array( $robots ) ) {
				$robots = array();
			}
			return array(
				'title'         => (string) get_post_meta( $post_id, 'rank_math_title', true ),
				'description'   => (string) get_post_meta( $post_id, 'rank_math_description', true ),
				'focus_keyword' => (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ),
				'noindex'       => in_array( 'noindex', $robots, true ),
			);
		}

		return new \WP_Error( 'wab_unsupported_provider', __( 'Unsupported SEO provider.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
	}

	/**
	 * Writes allowlisted SEO fields using the resolved provider's supported API/meta keys.
	 *
	 * @param string               $provider  `yoast` or `rank_math`.
	 * @param int                  $post_id   Post ID.
	 * @param array<string, mixed> $sanitized Validated fields.
	 * @return true|\WP_Error
	 */
	private function write_provider_seo( string $provider, int $post_id, array $sanitized ) {
		if ( 'yoast' === $provider ) {
			if ( ! class_exists( 'WPSEO_Meta' ) ) {
				return new \WP_Error( 'wab_integration_incompatible', __( 'WPSEO_Meta API is unavailable.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}
			if ( array_key_exists( 'title', $sanitized ) ) {
				\WPSEO_Meta::set_value( 'title', $sanitized['title'], $post_id );
			}
			if ( array_key_exists( 'description', $sanitized ) ) {
				\WPSEO_Meta::set_value( 'metadesc', $sanitized['description'], $post_id );
			}
			if ( array_key_exists( 'focus_keyword', $sanitized ) ) {
				\WPSEO_Meta::set_value( 'focuskw', $sanitized['focus_keyword'], $post_id );
			}
			if ( array_key_exists( 'noindex', $sanitized ) ) {
				\WPSEO_Meta::set_value( 'meta-robots-noindex', $sanitized['noindex'] ? '1' : '2', $post_id );
			}
			return true;
		}

		if ( 'rank_math' === $provider ) {
			if ( ! class_exists( 'RankMath\\Helper' ) ) {
				return new \WP_Error( 'wab_integration_incompatible', __( 'RankMath\\Helper API is unavailable.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}
			if ( array_key_exists( 'title', $sanitized ) ) {
				update_post_meta( $post_id, 'rank_math_title', wp_slash( $sanitized['title'] ) );
			}
			if ( array_key_exists( 'description', $sanitized ) ) {
				update_post_meta( $post_id, 'rank_math_description', wp_slash( $sanitized['description'] ) );
			}
			if ( array_key_exists( 'focus_keyword', $sanitized ) ) {
				update_post_meta( $post_id, 'rank_math_focus_keyword', wp_slash( $sanitized['focus_keyword'] ) );
			}
			if ( array_key_exists( 'noindex', $sanitized ) ) {
				$robots = get_post_meta( $post_id, 'rank_math_robots', true );
				if ( ! is_array( $robots ) ) {
					$robots = array();
				}
				// Preserve unrelated robot directives (e.g., nofollow, noarchive) while toggling index/noindex.
				$robots = array_values( array_diff( $robots, array( 'index', 'noindex' ) ) );
				$robots[] = $sanitized['noindex'] ? 'noindex' : 'index';
				update_post_meta( $post_id, 'rank_math_robots', $robots );
			}
			return true;
		}

		return new \WP_Error( 'wab_unsupported_provider', __( 'Unsupported SEO provider.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
	}

	/**
	 * Computes a deterministic concurrency token combining canonical UTC post_modified_gmt
	 * with a hash of the resolved provider's managed SEO fields only.
	 *
	 * @param \WP_Post             $post     Target post.
	 * @param string               $provider Resolved provider (`yoast` | `rank_math`).
	 * @param array<string, mixed> $seo_data Allowlisted SEO fields.
	 * @return string
	 */
	private function compute_seo_concurrency_token( \WP_Post $post, string $provider, array $seo_data ): string {
		$ts   = $this->parse_utc_timestamp( (string) $post->post_modified_gmt ) ?? (string) $post->post_modified_gmt;
		$hash = substr(
			hash(
				'sha256',
				(string) wp_json_encode(
					array(
						'provider' => $provider,
						'seo'      => array(
							'title'         => (string) ( $seo_data['title'] ?? '' ),
							'description'   => (string) ( $seo_data['description'] ?? '' ),
							'focus_keyword' => (string) ( $seo_data['focus_keyword'] ?? '' ),
							'noindex'       => (bool) ( $seo_data['noindex'] ?? false ),
						),
					)
				)
			),
			0,
			16
		);

		return $ts . '|seo:' . $hash;
	}

	/**
	 * Parses either a combined SEO concurrency token (`<UTC>|seo:<16-hex>`) or a bare UTC timestamp.
	 *
	 * @param string $raw Raw input token.
	 * @return ?array{ts: string, hash: ?string}
	 */
	private function parse_seo_concurrency_token( string $raw ): ?array {
		if ( false !== strpos( $raw, '|seo:' ) ) {
			$parts = explode( '|seo:', $raw, 2 );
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
