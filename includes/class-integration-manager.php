<?php
/**
 * Runtime integration manager and cache-plugin adapters (FR-011, FR-026, NFR-009).
 *
 * @package WP_Agent_Bridge
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lightweight runtime cache integration adapter.
 */
class Cache_Integration implements Integration_Interface {

	/**
	 * @var string
	 */
	private $id;

	/**
	 * @var string
	 */
	private $name;

	/**
	 * @var string
	 */
	private $plugin_file;

	/**
	 * @var ?string
	 */
	private $active_constant;

	/**
	 * @var callable
	 */
	private $api_check;

	/**
	 * @var callable
	 */
	private $purge_callback;

	/**
	 * Constructor.
	 *
	 * @param string   $id              Integration slug.
	 * @param string   $name            Display name.
	 * @param string   $plugin_file     Plugin basename (`dir/file.php`).
	 * @param ?string  $active_constant Optional plugin constant confirming active load.
	 * @param callable $api_check       Returns bool whether public purge API exists.
	 * @param callable $purge_callback  Executes the public purge call.
	 */
	public function __construct(
		string $id,
		string $name,
		string $plugin_file,
		?string $active_constant,
		callable $api_check,
		callable $purge_callback
	) {
		$this->id              = $id;
		$this->name            = $name;
		$this->plugin_file     = $plugin_file;
		$this->active_constant = $active_constant;
		$this->api_check       = $api_check;
		$this->purge_callback  = $purge_callback;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return $this->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return $this->name;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'cache';
	}

	/**
	 * {@inheritDoc}
	 *
	 * Strictly checks WordPress plugin activation (single-site or network-activated).
	 * Constants and callable APIs alone never mark an inactive plugin as active.
	 */
	public function is_active(): bool {
		return Integration_Manager::is_plugin_active_safe( $this->plugin_file );
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		if ( ! $this->is_active() ) {
			return false;
		}
		try {
			return (bool) call_user_func( $this->api_check );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_status(): array {
		$active     = $this->is_active();
		$compatible = $active && $this->is_compatible();
		return array(
			'id'         => $this->id,
			'name'       => $this->name,
			'category'   => $this->get_category(),
			'active'     => $active,
			'compatible' => $compatible,
			'available'  => $active && $compatible,
		);
	}

	/**
	 * Executes the cache purge safely.
	 *
	 * @return bool|string True on success, or error message string on failure.
	 */
	public function purge() {
		if ( ! $this->is_active() || ! $this->is_compatible() ) {
			return 'Integration unavailable.';
		}
		try {
			$res = call_user_func( $this->purge_callback );
			if ( is_wp_error( $res ) ) {
				return $res->get_error_message();
			}
			if ( false === $res ) {
				return 'Purge returned false.';
			}
			return true;
		} catch ( \Throwable $e ) {
			return $e->getMessage();
		}
	}
}

/**
 * Lightweight runtime adapter for optional non-cache integrations (e.g., SEO, Page Builder).
 */
class Plugin_Integration implements Integration_Interface {

	/**
	 * @var string
	 */
	private $id;

	/**
	 * @var string
	 */
	private $name;

	/**
	 * @var string
	 */
	private $category;

	/**
	 * @var string
	 */
	private $plugin_file;

	/**
	 * @var ?string
	 */
	private $active_constant;

	/**
	 * @var ?string
	 */
	private $min_version;

	/**
	 * @var callable
	 */
	private $api_check;

	/**
	 * Constructor.
	 *
	 * @param string   $id              Integration slug.
	 * @param string   $name            Display name.
	 * @param string   $category        Category (`seo` | `builder` | `commerce`).
	 * @param string   $plugin_file     Plugin basename (`dir/file.php`).
	 * @param ?string  $active_constant Constant confirming active load and/or version.
	 * @param ?string  $min_version     Optional minimum compatible version.
	 * @param callable $api_check       Returns bool whether public API is callable.
	 */
	public function __construct(
		string $id,
		string $name,
		string $category,
		string $plugin_file,
		?string $active_constant,
		?string $min_version,
		callable $api_check
	) {
		$this->id              = $id;
		$this->name            = $name;
		$this->category        = $category;
		$this->plugin_file     = $plugin_file;
		$this->active_constant = $active_constant;
		$this->min_version     = $min_version;
		$this->api_check       = $api_check;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return $this->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return $this->name;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return $this->category;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_active(): bool {
		if ( ! Integration_Manager::is_plugin_active_safe( $this->plugin_file ) ) {
			return false;
		}
		if ( null !== $this->active_constant && '' !== $this->active_constant ) {
			return defined( $this->active_constant );
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_compatible(): bool {
		if ( ! $this->is_active() ) {
			return false;
		}
		if ( null !== $this->min_version && null !== $this->active_constant && defined( $this->active_constant ) ) {
			$ver = (string) constant( $this->active_constant );
			if ( '' !== $ver && version_compare( $ver, $this->min_version, '<' ) ) {
				return false;
			}
		}
		try {
			return (bool) call_user_func( $this->api_check );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_status(): array {
		$active     = $this->is_active();
		$compatible = $active && $this->is_compatible();
		$version    = ( null !== $this->active_constant && defined( $this->active_constant ) )
			? (string) constant( $this->active_constant )
			: '';
		return array(
			'id'         => $this->id,
			'name'       => $this->name,
			'category'   => $this->category,
			'active'     => $active,
			'compatible' => $compatible,
			'available'  => $active && $compatible,
			'version'    => $version,
		);
	}
}

/**
 * Registers and coordinates optional runtime integrations for B8.
 */
class Integration_Manager {

	/**
	 * @var array<string, Integration_Interface>
	 */
	private $integrations = array();

	/**
	 * Registers built-in B8 cache adapters.
	 *
	 * @return void
	 */
	public function register_defaults(): void {
		$this->register(
			new Cache_Integration(
				'wp-super-cache',
				'WP Super Cache',
				'wp-super-cache/wp-cache.php',
				'WPCACHEHOME',
				static function () {
					return function_exists( 'wp_cache_clear_cache' );
				},
				static function () {
					wp_cache_clear_cache();
					return true;
				}
			)
		);

		$this->register(
			new Cache_Integration(
				'w3-total-cache',
				'W3 Total Cache',
				'w3-total-cache/w3-total-cache.php',
				'W3TC',
				static function () {
					return function_exists( 'w3tc_flush_all' );
				},
				static function () {
					w3tc_flush_all();
					return true;
				}
			)
		);

		$this->register(
			new Cache_Integration(
				'litespeed-cache',
				'LiteSpeed Cache',
				'litespeed-cache/litespeed-cache.php',
				'LSCWP_V',
				static function () {
					return class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' );
				},
				static function () {
					\LiteSpeed_Cache_API::purge_all();
					return true;
				}
			)
		);

		$this->register(
			new Cache_Integration(
				'wp-rocket',
				'WP Rocket',
				'wp-rocket/wp-rocket.php',
				'WP_ROCKET_VERSION',
				static function () {
					return function_exists( 'rocket_clean_domain' );
				},
				static function () {
					rocket_clean_domain();
					return true;
				}
			)
		);

		$this->register(
			new Cache_Integration(
				'autoptimize',
				'Autoptimize',
				'autoptimize/autoptimize.php',
				'AUTOPTIMIZE_PLUGIN_VERSION',
				static function () {
					return class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' );
				},
				static function () {
					return \autoptimizeCache::clearall();
				}
			)
		);

		$this->register(
			new Cache_Integration(
				'wp-fastest-cache',
				'WP Fastest Cache',
				'wp-fastest-cache/wpFastestCache.php',
				'WPFC_WP_PLUGIN_DIR',
				static function () {
					return function_exists( 'wpfc_clear_all_cache' )
						|| ( isset( $GLOBALS['wp_fastest_cache'] ) && is_object( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) );
				},
				static function () {
					if ( function_exists( 'wpfc_clear_all_cache' ) ) {
						wpfc_clear_all_cache( true );
						return true;
					}
					$GLOBALS['wp_fastest_cache']->deleteCache( true );
					return true;
				}
			)
		);

		$this->register(
			new Plugin_Integration(
				'yoast-seo',
				'Yoast SEO',
				'seo',
				'wordpress-seo/wp-seo.php',
				'WPSEO_VERSION',
				'14.0',
				static function () {
					return class_exists( 'WPSEO_Meta' )
						&& method_exists( 'WPSEO_Meta', 'get_value' )
						&& method_exists( 'WPSEO_Meta', 'set_value' );
				}
			)
		);

		$this->register(
			new Plugin_Integration(
				'rank-math',
				'Rank Math SEO',
				'seo',
				'seo-by-rank-math/rank-math.php',
				'RANK_MATH_VERSION',
				'1.0.40',
				static function () {
					return class_exists( 'RankMath\\Helper' )
						&& method_exists( 'RankMath\\Helper', 'get_post_meta' );
				}
			)
		);

		$this->register(
			new Plugin_Integration(
				'elementor',
				'Elementor',
				'builder',
				'elementor/elementor.php',
				'ELEMENTOR_VERSION',
				'3.0.0',
				static function () {
					return class_exists( '\\Elementor\\Plugin' )
						&& isset( \Elementor\Plugin::$instance )
						&& is_object( \Elementor\Plugin::$instance->documents )
						&& method_exists( \Elementor\Plugin::$instance->documents, 'get' );
				}
			)
		);
	}

	/**
	 * Registers an integration adapter.
	 *
	 * @param Integration_Interface $integration Adapter instance.
	 * @return void
	 */
	public function register( Integration_Interface $integration ): void {
		$this->integrations[ $integration->get_id() ] = $integration;
	}

	/**
	 * Returns all registered integration adapters.
	 *
	 * @return array<string, Integration_Interface>
	 */
	public function get_all(): array {
		return $this->integrations;
	}

	/**
	 * Returns registered integration adapters matching a category.
	 *
	 * @param string $category Integration category.
	 * @return array<string, Integration_Interface>
	 */
	public function get_by_category( string $category ): array {
		$out = array();
		foreach ( $this->integrations as $id => $adapter ) {
			if ( $category === $adapter->get_category() ) {
				$out[ $id ] = $adapter;
			}
		}
		return $out;
	}

	/**
	 * Purges all active, compatible cache integrations and reports purged, unavailable, and failed outcomes.
	 *
	 * @return array<string, array<int, string|array<string, string>>>
	 */
	public function purge_caches(): array {
		$purged      = array();
		$unavailable = array();
		$failed      = array();

		foreach ( $this->get_by_category( 'cache' ) as $adapter ) {
			if ( ! $adapter->is_active() || ! $adapter->is_compatible() ) {
				$unavailable[] = $adapter->get_id();
				continue;
			}
			if ( method_exists( $adapter, 'purge' ) ) {
				$res = $adapter->purge();
				if ( true === $res ) {
					$purged[] = $adapter->get_id();
				} else {
					$failed[] = array(
						'id'    => $adapter->get_id(),
						'error' => is_string( $res ) ? $res : 'Purge failed.',
					);
				}
			} else {
				$unavailable[] = $adapter->get_id();
			}
		}

		return array(
			'purged'      => $purged,
			'unavailable' => $unavailable,
			'failed'      => $failed,
		);
	}

	/**
	 * Safely checks whether a WordPress plugin basename is active without requiring wp-admin includes.
	 *
	 * @param string $plugin_file Plugin basename (`dir/file.php`).
	 * @return bool
	 */
	public static function is_plugin_active_safe( string $plugin_file ): bool {
		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin_file ) ) {
			return true;
		}
		$active = get_option( 'active_plugins', array() );
		if ( is_array( $active ) && in_array( $plugin_file, $active, true ) ) {
			return true;
		}
		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $network ) && isset( $network[ $plugin_file ] ) ) {
				return true;
			}
		}
		return false;
	}
}
