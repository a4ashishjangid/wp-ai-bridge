<?php
/**
 * Batch 8 Step 1: Additional CSS & Cache Purge MCP Tools (FR-026, SEC-011).
 *
 * Implements:
 * - wab/get-custom-css
 * - wab/add-custom-css
 * - wab/clear-cache
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and executes labelled Additional CSS and cache-purge tools.
 */
class Theme_CSS_Tools {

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
	 * Constructor.
	 *
	 * @param Permission_Engine   $permissions  Permission engine.
	 * @param Audit_Log           $audit_log    Audit log service.
	 * @param Integration_Manager $integrations Integration manager.
	 */
	public function __construct( Permission_Engine $permissions, Audit_Log $audit_log, Integration_Manager $integrations ) {
		$this->permissions  = $permissions;
		$this->audit_log    = $audit_log;
		$this->integrations = $integrations;
	}

	/**
	 * Hooks B8 Step 1 ability registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers `wab/get-custom-css`, `wab/add-custom-css`, and `wab/clear-cache`.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		wp_register_ability(
			'wab/get-custom-css',
			array(
				'label'               => __( 'Get Custom CSS', 'wp-ai-bridge' ),
				'description'         => __( 'Reads WordPress Additional CSS and parses WAB-labelled CSS blocks without modifying any styles.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'label' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_custom_css' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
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
			'wab/add-custom-css',
			array(
				'label'               => __( 'Add or Update Labelled Custom CSS', 'wp-ai-bridge' ),
				'description'         => __( 'Adds or updates a single WAB-labelled CSS block while preserving human CSS, validating CSS safety, and purging active caches. Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'label' => array( 'type' => 'string' ),
						'css'   => array( 'type' => 'string' ),
					),
					'required'             => array( 'label', 'css' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_add_custom_css' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_css' );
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
			'wab/clear-cache',
			array(
				'label'               => __( 'Clear Site Cache', 'wp-ai-bridge' ),
				'description'         => __( 'Invalidates targeted WordPress theme/CSS caches and purges runtime-detected active cache plugins.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_clear_cache' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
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
			'wab/get-theme-settings',
			array(
				'label'               => __( 'Get Theme Customizer Settings', 'wp-ai-bridge' ),
				'description'         => __( 'Reads registered, supported Customizer theme_mod settings for the active theme.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'setting_id' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_theme_settings' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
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
			'wab/update-theme-settings',
			array(
				'label'               => __( 'Update Theme Customizer Settings', 'wp-ai-bridge' ),
				'description'         => __( 'Updates registered, supported Customizer theme_mod settings using WordPress sanitization, fires customize_save_after, and purges caches. Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'settings' => array( 'type' => 'object' ),
					),
					'required'             => array( 'settings' ),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_theme_settings' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_theme_options' );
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
			'wab/get-global-styles',
			array(
				'label'               => __( 'Get Block Theme Global Styles', 'wp-ai-bridge' ),
				'description'         => __( 'Reads user and merged Global Styles for the active block theme via WP_Theme_JSON_Resolver.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_get_global_styles' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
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
			'wab/update-global-styles',
			array(
				'label'               => __( 'Update Block Theme Global Styles', 'wp-ai-bridge' ),
				'description'         => __( 'Updates supported Block Theme Global Styles with if_unmodified_since concurrency protection and cache invalidation. Explicitly non-reversible.', 'wp-ai-bridge' ),
				'category'            => Tool_Registry::CATEGORY_SLUG,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'styles'              => array( 'type' => 'object' ),
						'settings'            => array( 'type' => 'object' ),
						'if_unmodified_since' => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => array( $this, 'exec_update_global_styles' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_theme_options' );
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
	 * Executes `wab/get-custom-css` (FR-026).
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_custom_css( $input = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to read Custom CSS.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$args       = is_array( $input ) ? $input : array();
		$full_css   = (string) wp_get_custom_css();
		$blocks     = $this->parse_wab_blocks( $full_css );
		$filter_lbl = isset( $args['label'] ) ? $this->normalize_label( (string) $args['label'] ) : '';

		if ( '' !== $filter_lbl ) {
			$matched = array();
			foreach ( $blocks as $b ) {
				if ( $b['label'] === $filter_lbl ) {
					$matched[] = $b;
				}
			}
			return array(
				'stylesheet'    => (string) get_stylesheet(),
				'label'         => $filter_lbl,
				'match_count'   => count( $matched ),
				'blocks'        => $matched,
				'total_length'  => strlen( $full_css ),
			);
		}

		return array(
			'stylesheet'   => (string) get_stylesheet(),
			'total_length' => strlen( $full_css ),
			'block_count'  => count( $blocks ),
			'blocks'       => $blocks,
			'css'          => $full_css,
		);
	}

	/**
	 * Executes `wab/add-custom-css` (FR-026, SEC-011).
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_add_custom_css( $input ) {
		if ( ! current_user_can( 'edit_css' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'Additional CSS editing is disabled or not permitted for this user.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$args  = is_array( $input ) ? $input : array();
		$label = isset( $args['label'] ) ? $this->normalize_label( (string) $args['label'] ) : '';
		$css   = isset( $args['css'] ) ? (string) $args['css'] : '';

		if ( '' === $label ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A valid non-empty CSS block label (alphanumeric, spaces, hyphens, underscores) is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$validation = $this->validate_css( $css );
		if ( is_wp_error( $validation ) ) {
			return $validation;
		}

		$trimmed_css = trim( $css );
		if ( '' === $trimmed_css ) {
			return new \WP_Error( 'ability_invalid_input', __( 'CSS content cannot be empty.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$full_css = (string) wp_get_custom_css();
		$pattern  = $this->build_block_regex( $label );
		$matches  = array();
		$count    = preg_match_all( $pattern, $full_css, $matches, PREG_OFFSET_CAPTURE );

		if ( false === $count ) {
			return new \WP_Error( 'wab_css_parse_error', __( 'Unable to parse existing Additional CSS.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}

		if ( $count > 1 ) {
			return new \WP_Error( 'wab_ambiguous_css_label', __( 'Duplicate WAB-labelled CSS blocks found for this label; refusing to overwrite ambiguously.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
		}

		// Reject unclosed start/end markers for this label when no complete pair matched.
		$start_marker = '/* WAB: ' . $label . ' */';
		$end_marker   = '/* /WAB: ' . $label . ' */';
		if ( 0 === $count && ( false !== strpos( $full_css, $start_marker ) || false !== strpos( $full_css, $end_marker ) ) ) {
			return new \WP_Error( 'wab_ambiguous_css_label', __( 'Malformed or unclosed WAB-labelled CSS marker found for this label.', 'wp-ai-bridge' ), array( 'status' => 409 ) );
		}

		$wrapped_block = $start_marker . "\n" . $trimmed_css . "\n" . $end_marker;
		$before_block  = null;
		$action        = 'added';

		if ( 1 === $count ) {
			$action       = 'updated';
			$before_block = trim( (string) $matches[1][0][0] );
			$full_match   = (string) $matches[0][0][0];
			$offset       = (int) $matches[0][0][1];
			$new_full_css = substr( $full_css, 0, $offset ) . $wrapped_block . substr( $full_css, $offset + strlen( $full_match ) );
		} else {
			$new_full_css = '' === trim( $full_css )
				? $wrapped_block
				: rtrim( $full_css ) . "\n\n" . $wrapped_block;
		}

		$saved = wp_update_custom_css_post( $new_full_css );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		if ( $saved instanceof \WP_Post ) {
			clean_post_cache( $saved->ID );
		}
		$purge_result = $this->integrations->purge_caches();

		return array(
			'stylesheet'   => (string) get_stylesheet(),
			'label'        => $label,
			'action'       => $action,
			'reversible'   => 'not_reversible',
			'before'       => $before_block,
			'after'        => $trimmed_css,
			'cache_purge'  => $purge_result,
		);
	}

	/**
	 * Executes `wab/clear-cache` (FR-026, T-CACHE-01).
	 *
	 * @param mixed $input Unused input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_clear_cache( $input = array() ) {
		unset( $input );

		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to clear site caches.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$core_cleared = array();
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
			$core_cleared[] = 'themes_cache';
		}
		if ( function_exists( 'wp_get_custom_css_post' ) ) {
			$css_post = wp_get_custom_css_post();
			if ( $css_post instanceof \WP_Post ) {
				clean_post_cache( $css_post->ID );
				$core_cleared[] = 'custom_css_post';
			}
		}

		$plugin_purge = $this->integrations->purge_caches();

		return array(
			'core_invalidated' => $core_cleared,
			'purged'           => $plugin_purge['purged'],
			'unavailable'      => $plugin_purge['unavailable'],
			'failed'           => $plugin_purge['failed'],
		);
	}

	/**
	 * Enforces `edit_css` capability and CSS validation for any `css` key in Global Styles (including nested block/element `css`).
	 *
	 * @param array<string, mixed> $node Global Styles subtree.
	 * @return true|\WP_Error
	 */
	private function enforce_global_styles_css_permissions( array $node ) {
		foreach ( $node as $key => $val ) {
			if ( 'css' === (string) $key ) {
				if ( ! current_user_can( 'edit_css' ) ) {
					return new \WP_Error(
						'ability_permission_denied',
						__( 'Global Styles CSS editing is disabled or not permitted for this user.', 'wp-ai-bridge' ),
						array( 'status' => 403 )
					);
				}
				if ( ! is_string( $val ) ) {
					return new \WP_Error( 'ability_invalid_input', __( 'styles.css must be a string.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
				$css_ok = $this->validate_css( $val );
				if ( is_wp_error( $css_ok ) ) {
					return $css_ok;
				}
			} elseif ( is_array( $val ) ) {
				$nested = $this->enforce_global_styles_css_permissions( $val );
				if ( is_wp_error( $nested ) ) {
					return $nested;
				}
			}
		}
		return true;
	}

	/**
	 * Validates CSS input against injection, escaped dangerous constructs, unsafe URLs, and unbalanced delimiters (SEC-011).
	 *
	 * @param string $css Raw CSS string (never mutated).
	 * @return true|\WP_Error
	 */
	public function validate_css( string $css ) {
		if ( false !== strpos( $css, "\0" ) ) {
			return new \WP_Error( 'wab_invalid_css', __( 'CSS contains null bytes.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		// Check balanced comments, strings, and braces first.
		$balance_check = $this->check_css_balance( $css );
		if ( is_wp_error( $balance_check ) ) {
			return $balance_check;
		}

		// Inspect raw CSS, CSS-escape-decoded CSS, and comment-stripped CSS without altering stored CSS.
		$decoded             = $this->decode_css_escapes_for_inspection( $css );
		$decoded_no_comments = (string) preg_replace( '/\/\*.*?\*\//s', '', $decoded );
		$variants            = array( $css, $decoded, $decoded_no_comments );

		foreach ( array( $css, $decoded ) as $marker_subject ) {
			if ( 1 === preg_match( '/\/\*\s*\/?\s*WAB\s*:/i', $marker_subject ) ) {
				return new \WP_Error(
					'wab_invalid_css',
					__( 'Reserved WAB CSS block marker comments are not allowed inside CSS content.', 'wp-ai-bridge' ),
					array( 'status' => 400 )
				);
			}
		}

		foreach ( $variants as $subject ) {
			if ( 1 === preg_match( '/<\/\s*style/i', $subject ) || 1 === preg_match( '/<[a-z!?\/]/i', $subject ) ) {
				return new \WP_Error( 'wab_invalid_css', __( 'HTML tags and </style> are not allowed in Custom CSS.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			if ( 1 === preg_match( '/@\s*import\b/i', $subject ) ) {
				return new \WP_Error( 'wab_invalid_css', __( '@import rules are not allowed in Custom CSS.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			if ( 1 === preg_match( '/\bexpression\s*\(/i', $subject ) || 1 === preg_match( '/-moz-binding\s*:/i', $subject ) || 1 === preg_match( '/\bbehavior\s*:/i', $subject ) ) {
				return new \WP_Error( 'wab_invalid_css', __( 'Legacy script-capable CSS properties (expression, -moz-binding, behavior) are not allowed.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			if ( 1 === preg_match( '/\b(?:javascript|vbscript)\s*:/i', $subject ) ) {
				return new \WP_Error( 'wab_invalid_css', __( 'Executable URL schemes are not allowed in Custom CSS.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			if ( preg_match_all( '/url\s*\(\s*([^)]*)\s*\)/is', $subject, $url_matches ) ) {
				foreach ( $url_matches[1] as $raw_url ) {
					$clean = trim( $raw_url, " \t\n\r\0\x0B\"'" );
					if ( '' === $clean ) {
						continue;
					}
					$compact_scheme = preg_replace( '/\s+/', '', $clean );
					if ( is_string( $compact_scheme ) && 1 === preg_match( '/^(?:javascript|vbscript|file|php):/i', $compact_scheme ) ) {
						return new \WP_Error( 'wab_invalid_css', __( 'Unsafe URL scheme detected in CSS url().', 'wp-ai-bridge' ), array( 'status' => 400 ) );
					}
					if ( 0 === stripos( $clean, 'data:' ) ) {
						if ( 1 !== preg_match( '/^data:image\/(?:png|jpeg|jpg|gif|webp);base64,[a-zA-Z0-9+\/=]+$/i', $clean ) ) {
							return new \WP_Error( 'wab_invalid_css', __( 'Only safe raster image base64 data URLs (png, jpeg, gif, webp) are permitted in CSS url().', 'wp-ai-bridge' ), array( 'status' => 400 ) );
						}
					} elseif ( false !== strpos( $clean, ':' ) && 1 !== preg_match( '/^https?:\/\//i', $clean ) ) {
						return new \WP_Error( 'wab_invalid_css', __( 'Unsupported URL scheme in CSS url().', 'wp-ai-bridge' ), array( 'status' => 400 ) );
					}
				}
			}
		}

		return true;
	}

	/**
	 * Decodes CSS backslash escapes and hex escapes strictly for security inspection.
	 *
	 * @param string $css Raw CSS string.
	 * @return string
	 */
	private function decode_css_escapes_for_inspection( string $css ): string {
		// Remove CSS backslash line continuations.
		$out = (string) preg_replace( '/\\\\(?:\r\n|\r|\n|\f)/', '', $css );

		// Decode CSS hex escapes (\H{1,6} followed by optional single whitespace).
		$out = (string) preg_replace_callback(
			'/\\\\([0-9a-fA-F]{1,6})[ \t\r\n\f]?/',
			static function ( array $m ): string {
				$cp = hexdec( $m[1] );
				if ( $cp <= 0 || $cp > 0x10FFFF || ( $cp >= 0xD800 && $cp <= 0xDFFF ) ) {
					return "\xEF\xBF\xBD";
				}
				if ( $cp < 0x80 ) {
					return chr( $cp );
				}
				return function_exists( 'mb_chr' ) ? (string) mb_chr( $cp, 'UTF-8' ) : '';
			},
			$out
		);

		// Decode remaining single-character backslash escapes (e.g., \j -> j).
		return (string) preg_replace( '/\\\\([^\r\n\f0-9a-fA-F])/', '$1', $out );
	}

	/**
	 * Verifies balanced CSS comments (`/* ... *\/`) and curly braces (`{ ... }`) outside strings.
	 *
	 * @param string $css CSS string.
	 * @return true|\WP_Error
	 */
	private function check_css_balance( string $css ) {
		$len        = strlen( $css );
		$in_comment = false;
		$quote      = '';
		$brace_dep  = 0;

		for ( $i = 0; $i < $len; $i++ ) {
			$ch   = $css[ $i ];
			$next = ( $i + 1 < $len ) ? $css[ $i + 1 ] : '';

			if ( $in_comment ) {
				if ( '*' === $ch && '/' === $next ) {
					$in_comment = false;
					++$i;
				}
				continue;
			}

			if ( '' !== $quote ) {
				if ( '\\' === $ch ) {
					++$i;
					continue;
				}
				if ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}

			if ( '/' === $ch && '*' === $next ) {
				$in_comment = true;
				++$i;
				continue;
			}

			if ( '*' === $ch && '/' === $next ) {
				return new \WP_Error( 'wab_invalid_css', __( 'Unbalanced CSS comment closing token detected.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}

			if ( '\'' === $ch || '"' === $ch ) {
				$quote = $ch;
				continue;
			}

			if ( '{' === $ch ) {
				++$brace_dep;
			} elseif ( '}' === $ch ) {
				--$brace_dep;
				if ( $brace_dep < 0 ) {
					return new \WP_Error( 'wab_invalid_css', __( 'Unbalanced closing CSS brace detected.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
				}
			}
		}

		if ( $in_comment ) {
			return new \WP_Error( 'wab_invalid_css', __( 'Unclosed CSS comment detected.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		if ( '' !== $quote ) {
			return new \WP_Error( 'wab_invalid_css', __( 'Unclosed CSS quoted string detected.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		if ( 0 !== $brace_dep ) {
			return new \WP_Error( 'wab_invalid_css', __( 'Unbalanced CSS braces detected.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		return true;
	}

	/**
	 * Normalizes a WAB CSS block label.
	 *
	 * @param string $raw Raw label input.
	 * @return string
	 */
	private function normalize_label( string $raw ): string {
		$clean = trim( sanitize_text_field( $raw ) );
		if ( '' === $clean || 1 !== preg_match( '/^[a-zA-Z0-9 _.-]{1,64}$/', $clean ) ) {
			return '';
		}
		return $clean;
	}

	/**
	 * Builds a regex matching a single WAB-labelled CSS block.
	 *
	 * @param string $label Normalized label.
	 * @return string
	 */
	private function build_block_regex( string $label ): string {
		$q = preg_quote( $label, '/' );
		return '/\/\*\s*WAB:\s*' . $q . '\s*\*\/(.*?)\/\*\s*\/WAB:\s*' . $q . '\s*\*\//s';
	}

	/**
	 * Parses all WAB-labelled CSS blocks from a stylesheet.
	 *
	 * @param string $full_css Stylesheet contents.
	 * @return array<int, array<string, string>>
	 */
	private function parse_wab_blocks( string $full_css ): array {
		$blocks = array();
		if ( preg_match_all( '/\/\*\s*WAB:\s*([a-zA-Z0-9 _.-]{1,64})\s*\*\/(.*?)\/\*\s*\/WAB:\s*\1\s*\*\//s', $full_css, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$blocks[] = array(
					'label' => trim( (string) $m[1] ),
					'css'   => trim( (string) $m[2] ),
				);
			}
		}
		return $blocks;
	}

	/**
	 * Executes `wab/get-theme-settings` (FR-025).
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_theme_settings( $input = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to read theme settings.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$args      = is_array( $input ) ? $input : array();
		$filter_id = isset( $args['setting_id'] ) ? trim( sanitize_text_field( (string) $args['setting_id'] ) ) : '';
		$theme     = wp_get_theme();
		$manager   = $this->boot_customize_manager();

		if ( is_wp_error( $manager ) ) {
			return $manager;
		}

		$controls = $manager->controls();
		$items    = array();

		foreach ( $manager->settings() as $id => $setting ) {
			if ( ! $setting instanceof \WP_Customize_Setting || ! $this->is_supported_customizer_setting( $setting ) ) {
				continue;
			}
			if ( '' !== $filter_id && $filter_id !== (string) $id ) {
				continue;
			}
			$ctrl    = isset( $controls[ $id ] ) && $controls[ $id ] instanceof \WP_Customize_Control ? $controls[ $id ] : null;
			$items[] = array(
				'id'           => (string) $id,
				'type'         => 'theme_mod',
				'value'        => $setting->value(),
				'default'      => $setting->default,
				'label'        => $ctrl ? (string) $ctrl->label : '',
				'control_type' => $ctrl ? (string) $ctrl->type : '',
			);
		}

		return array(
			'theme'    => array(
				'stylesheet'     => (string) get_stylesheet(),
				'name'           => $theme instanceof \WP_Theme ? (string) $theme->get( 'Name' ) : '',
				'is_block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			),
			'count'    => count( $items ),
			'settings' => $items,
		);
	}

	/**
	 * Executes `wab/update-theme-settings` (FR-025).
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_theme_settings( $input ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to update theme settings.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$args     = is_array( $input ) ? $input : array();
		$settings = isset( $args['settings'] ) && is_array( $args['settings'] ) ? $args['settings'] : array();
		if ( empty( $settings ) ) {
			return new \WP_Error( 'ability_invalid_input', __( 'A non-empty settings map is required.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$manager = $this->boot_customize_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}

		$registered = $manager->settings();
		$validated  = array();

		// Validate & sanitize all requested settings before mutating any state.
		foreach ( $settings as $id => $raw_val ) {
			$setting_id = (string) $id;
			if ( ! isset( $registered[ $setting_id ] ) || ! $registered[ $setting_id ] instanceof \WP_Customize_Setting ) {
				return new \WP_Error( 'wab_unsupported_setting', sprintf( 'Customizer setting "%s" is not registered.', $setting_id ), array( 'status' => 400 ) );
			}
			$setting = $registered[ $setting_id ];
			if ( ! $this->is_supported_customizer_setting( $setting ) ) {
				return new \WP_Error( 'wab_unsupported_setting', sprintf( 'Customizer setting "%s" is not supported or not permitted.', $setting_id ), array( 'status' => 403 ) );
			}

			$valid = $setting->validate( $raw_val );
			if ( is_wp_error( $valid ) ) {
				return new \WP_Error( 'ability_invalid_input', sprintf( 'Invalid value for "%s": %s', $setting_id, $valid->get_error_message() ), array( 'status' => 400 ) );
			}

			$sanitized = $setting->sanitize( $raw_val );
			if ( is_wp_error( $sanitized ) ) {
				return new \WP_Error( 'ability_invalid_input', sprintf( 'Sanitization failed for "%s": %s', $setting_id, $sanitized->get_error_message() ), array( 'status' => 400 ) );
			}
			if ( null === $sanitized && null !== $raw_val ) {
				return new \WP_Error( 'ability_invalid_input', sprintf( 'Value for "%s" was rejected by setting sanitizer.', $setting_id ), array( 'status' => 400 ) );
			}

			$validated[ $setting_id ] = array(
				'setting'   => $setting,
				'sanitized' => $sanitized,
			);
		}

		$before  = array();
		$after   = array();
		$updated = array();

		foreach ( $validated as $setting_id => $entry ) {
			/** @var \WP_Customize_Setting $setting */
			$setting              = $entry['setting'];
			$before[ $setting_id ] = $setting->value();
			$manager->set_post_value( $setting_id, $entry['sanitized'] );
			$setting->save();
			$after[ $setting_id ] = $setting->value();
			$updated[]            = $setting_id;
		}

		/** This action is documented in wp-includes/class-wp-customize-manager.php */
		do_action( 'customize_save_after', $manager );

		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
		}
		$cache_purge = $this->integrations->purge_caches();

		return array(
			'stylesheet'  => (string) get_stylesheet(),
			'updated'     => $updated,
			'reversible'  => 'not_reversible',
			'before'      => $before,
			'after'       => $after,
			'cache_purge' => $cache_purge,
		);
	}

	/**
	 * Executes `wab/get-global-styles` (FR-025).
	 *
	 * @param mixed $input Unused input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_get_global_styles( $input = array() ) {
		unset( $input );
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to read Global Styles.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		$is_block = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
		if ( ! $is_block || ! class_exists( 'WP_Theme_JSON_Resolver' ) ) {
			return array(
				'stylesheet'      => (string) get_stylesheet(),
				'is_block_theme'  => $is_block,
				'supported'       => false,
				'has_user_styles' => false,
				'post_id'         => 0,
				'modified_gmt'    => '0000-00-00 00:00:00',
				'user_styles'     => array(),
				'merged_styles'   => array(),
			);
		}

		$theme    = wp_get_theme();
		$user_cpt = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, false );
		$post_id  = isset( $user_cpt['ID'] ) ? (int) $user_cpt['ID'] : 0;
		$mod_gmt  = '0000-00-00 00:00:00';
		$user_raw = array( 'styles' => array(), 'settings' => array() );

		if ( $post_id > 0 ) {
			$post_obj = get_post( $post_id );
			if ( $post_obj instanceof \WP_Post ) {
				$mod_gmt = (string) $post_obj->post_modified_gmt;
			}
			$decoded = isset( $user_cpt['post_content'] ) ? json_decode( (string) $user_cpt['post_content'], true ) : array();
			if ( is_array( $decoded ) ) {
				$user_raw['styles']   = isset( $decoded['styles'] ) && is_array( $decoded['styles'] ) ? $decoded['styles'] : array();
				$user_raw['settings'] = isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array();
			}
		}

		$merged_raw = \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();

		return array(
			'stylesheet'      => (string) get_stylesheet(),
			'is_block_theme'  => true,
			'supported'       => true,
			'has_user_styles' => $post_id > 0,
			'post_id'         => $post_id,
			'modified_gmt'    => $mod_gmt,
			'user_styles'     => $user_raw,
			'merged_styles'   => array(
				'styles'   => isset( $merged_raw['styles'] ) && is_array( $merged_raw['styles'] ) ? $merged_raw['styles'] : array(),
				'settings' => isset( $merged_raw['settings'] ) && is_array( $merged_raw['settings'] ) ? $merged_raw['settings'] : array(),
			),
		);
	}

	/**
	 * Executes `wab/update-global-styles` (FR-025, SEC-013).
	 *
	 * @param mixed $input Input args.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exec_update_global_styles( $input ) {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new \WP_Error( 'ability_permission_denied', __( 'You are not allowed to update Global Styles.', 'wp-ai-bridge' ), array( 'status' => 403 ) );
		}

		if ( ! ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) || ! class_exists( 'WP_Theme_JSON_Resolver' ) || ! class_exists( 'WP_Theme_JSON' ) ) {
			return new \WP_Error( 'wab_not_block_theme', __( 'Global Styles updates require an active block theme.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$args         = is_array( $input ) ? $input : array();
		$has_styles   = array_key_exists( 'styles', $args );
		$has_settings = array_key_exists( 'settings', $args );

		if ( ! $has_styles && ! $has_settings ) {
			return new \WP_Error( 'ability_invalid_input', __( 'Provide styles and/or settings to update Global Styles.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$new_styles   = $has_styles ? $args['styles'] : null;
		$new_settings = $has_settings ? $args['settings'] : null;

		if ( $has_styles && ! is_array( $new_styles ) ) {
			return new \WP_Error( 'ability_invalid_input', __( 'styles must be an object.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}
		if ( $has_settings && ! is_array( $new_settings ) ) {
			return new \WP_Error( 'ability_invalid_input', __( 'settings must be an object.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
		}

		$allowed_styles   = array( 'color', 'typography', 'spacing', 'border', 'elements', 'blocks', 'css' );
		$allowed_settings = array( 'color', 'typography', 'spacing', 'layout', 'border', 'custom' );

		if ( is_array( $new_styles ) ) {
			foreach ( array_keys( $new_styles ) as $sk ) {
				if ( ! in_array( (string) $sk, $allowed_styles, true ) ) {
					return new \WP_Error( 'ability_invalid_input', sprintf( 'Unsupported Global Styles key: %s', (string) $sk ), array( 'status' => 400 ) );
				}
			}
			$css_guard = $this->enforce_global_styles_css_permissions( $new_styles );
			if ( is_wp_error( $css_guard ) ) {
				return $css_guard;
			}
		}

		if ( is_array( $new_settings ) ) {
			foreach ( array_keys( $new_settings ) as $sk ) {
				if ( ! in_array( (string) $sk, $allowed_settings, true ) ) {
					return new \WP_Error( 'ability_invalid_input', sprintf( 'Unsupported Global Styles setting key: %s', (string) $sk ), array( 'status' => 400 ) );
				}
			}
		}

		$theme     = wp_get_theme();
		$existing  = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, false );
		$post_id   = isset( $existing['ID'] ) ? (int) $existing['ID'] : 0;
		$has_since = array_key_exists( 'if_unmodified_since', $args );
		$raw_since = $has_since ? trim( (string) $args['if_unmodified_since'] ) : '';

		// Concurrency check BEFORE lazy creation or mutation.
		if ( $post_id > 0 ) {
			if ( '' === $raw_since ) {
				return new \WP_Error( 'ability_invalid_input', __( 'if_unmodified_since is required when updating existing Global Styles.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
			$expected_gmt = $this->parse_utc_timestamp( $raw_since );
			if ( null === $expected_gmt ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Malformed if_unmodified_since timestamp.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
			$post_obj    = get_post( $post_id );
			$current_gmt = $post_obj instanceof \WP_Post ? (string) $post_obj->post_modified_gmt : '0000-00-00 00:00:00';
			if ( $current_gmt !== $expected_gmt ) {
				return new \WP_Error(
					'wab_conflict',
					__( 'Global Styles were modified since if_unmodified_since timestamp.', 'wp-ai-bridge' ),
					array(
						'status'                => 409,
						'current_modified_gmt'  => $current_gmt,
						'expected_modified_gmt' => $expected_gmt,
					)
				);
			}
		} elseif ( $has_since ) {
			if ( '' === $raw_since ) {
				return new \WP_Error( 'ability_invalid_input', __( 'if_unmodified_since cannot be empty when supplied.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
			$expected_gmt = $this->parse_utc_timestamp( $raw_since );
			if ( null === $expected_gmt ) {
				return new \WP_Error( 'ability_invalid_input', __( 'Malformed if_unmodified_since timestamp.', 'wp-ai-bridge' ), array( 'status' => 400 ) );
			}
			if ( '0000-00-00 00:00:00' !== $expected_gmt ) {
				return new \WP_Error(
					'wab_conflict',
					__( 'No prior user Global Styles record exists; expected zero-date or omitted if_unmodified_since.', 'wp-ai-bridge' ),
					array(
						'status'                => 409,
						'current_modified_gmt'  => '0000-00-00 00:00:00',
						'expected_modified_gmt' => $expected_gmt,
					)
				);
			}
		}

		// Lazy-create user wp_global_styles post only after all validation & concurrency checks pass.
		$user_cpt = ( $post_id > 0 )
			? $existing
			: \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, true );
		if ( empty( $user_cpt['ID'] ) ) {
			return new \WP_Error( 'wab_global_styles_error', __( 'Unable to initialize user Global Styles record.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}
		$gs_id = (int) $user_cpt['ID'];

		$decoded = isset( $user_cpt['post_content'] ) ? json_decode( (string) $user_cpt['post_content'], true ) : array();
		if ( ! is_array( $decoded ) ) {
			$decoded = array();
		}

		$before = array(
			'styles'   => isset( $decoded['styles'] ) && is_array( $decoded['styles'] ) ? $decoded['styles'] : array(),
			'settings' => isset( $decoded['settings'] ) && is_array( $decoded['settings'] ) ? $decoded['settings'] : array(),
		);

		$merged = $decoded;
		$merged['isGlobalStylesUserThemeJSON'] = true;
		$merged['version']                     = isset( $decoded['version'] ) ? (int) $decoded['version'] : \WP_Theme_JSON::LATEST_SCHEMA;

		if ( is_array( $new_styles ) ) {
			$merged['styles'] = array_replace_recursive( $before['styles'], $new_styles );
		}
		if ( is_array( $new_settings ) ) {
			$merged['settings'] = array_replace_recursive( $before['settings'], $new_settings );
		}

		$theme_json     = new \WP_Theme_JSON( $merged, 'custom' );
		$sanitized_json = $theme_json->get_raw_data();
		$encoded        = wp_json_encode( $sanitized_json );
		if ( false === $encoded ) {
			return new \WP_Error( 'wab_global_styles_error', __( 'Unable to encode Global Styles JSON.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
		}

		$res = wp_update_post(
			array(
				'ID'           => $gs_id,
				'post_content' => wp_slash( $encoded ),
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		clean_post_cache( $gs_id );
		\WP_Theme_JSON_Resolver::clean_cached_data();
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
		}
		$cache_purge = $this->integrations->purge_caches();

		$updated_post = get_post( $gs_id );
		$after        = array(
			'styles'   => isset( $sanitized_json['styles'] ) && is_array( $sanitized_json['styles'] ) ? $sanitized_json['styles'] : array(),
			'settings' => isset( $sanitized_json['settings'] ) && is_array( $sanitized_json['settings'] ) ? $sanitized_json['settings'] : array(),
		);

		return array(
			'stylesheet'   => (string) get_stylesheet(),
			'post_id'      => $gs_id,
			'modified_gmt' => $updated_post instanceof \WP_Post ? (string) $updated_post->post_modified_gmt : '0000-00-00 00:00:00',
			'reversible'   => 'not_reversible',
			'before'       => $before,
			'after'        => $after,
			'cache_purge'  => $cache_purge,
		);
	}

	/**
	 * Safely loads and initializes WP_Customize_Manager in REST and STDIO contexts.
	 *
	 * @return \WP_Customize_Manager|\WP_Error
	 */
	private function boot_customize_manager() {
		if ( ! class_exists( 'WP_Customize_Manager' ) ) {
			$file = ABSPATH . WPINC . '/class-wp-customize-manager.php';
			if ( ! file_exists( $file ) ) {
				return new \WP_Error( 'wab_customizer_unavailable', __( 'WP_Customize_Manager is unavailable.', 'wp-ai-bridge' ), array( 'status' => 500 ) );
			}
			require_once $file;
		}

		$manager = new \WP_Customize_Manager();
		// Core controls/settings (e.g., blogname, blogdescription) must exist before priority-10 theme callbacks run.
		remove_action( 'customize_register', array( $manager, 'register_controls' ) );
		$manager->register_controls();
		/** This action is documented in wp-includes/class-wp-customize-manager.php */
		do_action( 'customize_register', $manager );
		remove_action( 'customize_register', array( $manager, 'register_dynamic_settings' ), 11 );
		return $manager;
	}

	/**
	 * Determines whether a Customizer setting is safe and supported for B8 read/update.
	 *
	 * @param \WP_Customize_Setting $setting Customizer setting instance.
	 * @return bool
	 */
	private function is_supported_customizer_setting( \WP_Customize_Setting $setting ): bool {
		if ( 'theme_mod' !== $setting->type ) {
			return false;
		}
		$id = (string) $setting->id;
		if ( 0 === strpos( $id, 'custom_css' ) || 0 === strpos( $id, 'nav_menu' ) || 0 === strpos( $id, 'widget_' ) || 0 === strpos( $id, 'sidebars_widgets' ) ) {
			return false;
		}
		return $setting->check_capabilities();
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
