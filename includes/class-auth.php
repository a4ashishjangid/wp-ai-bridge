<?php
/**
 * Dedicated AI Application Password lifecycle, X-WAB-Authorization fallback, and XML-RPC guard.
 *
 * @package WAB
 */

namespace WAB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages UUID-tagged WordPress Application Passwords for WP AI Bridge.
 */
class Auth {

	const USER_META_UUIDS = '_wab_ai_app_uuids';
	const OPTION_ALLOW_HTTP_APP_PASSWORDS = 'wab_allow_http_app_passwords';

	/**
	 * Registers authentication fallback and XML-RPC guards.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'determine_current_user', array( $this, 'maybe_apply_header_fallback' ), 1 );
		add_filter( 'wp_authenticate_application_password_errors', array( $this, 'block_xmlrpc_for_ai_uuid' ), 10, 4 );
		add_filter( 'wp_is_application_passwords_available', array( $this, 'maybe_allow_http_app_passwords' ), 10, 1 );
	}

	/**
	 * Optionally enables WordPress Application Passwords over non-HTTPS HTTP when explicitly opted in.
	 *
	 * Disabled ('0') by default for fail-closed production safety.
	 *
	 * @param bool $available Existing availability flag from WordPress core.
	 * @return bool
	 */
	public function maybe_allow_http_app_passwords( bool $available ): bool {
		if ( $available ) {
			return true;
		}
		return '1' === (string) get_option( self::OPTION_ALLOW_HTTP_APP_PASSWORDS, '0' );
	}

	/**
	 * Copies `X-WAB-Authorization: Basic ...` into PHP_AUTH_* only when standard Authorization is absent.
	 *
	 * Allows WordPress core `WP_Application_Passwords` to perform all password verification.
	 *
	 * @param int|false $user_id Current user ID from earlier determine_current_user filters.
	 * @return int|false
	 */
	public function maybe_apply_header_fallback( $user_id ) {
		if ( $user_id ) {
			return $user_id;
		}
		if ( ! $this->is_mcp_request() ) {
			return $user_id;
		}
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) || ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) || isset( $_SERVER['PHP_AUTH_USER'] ) ) {
			return $user_id;
		}
		if ( empty( $_SERVER['HTTP_X_WAB_AUTHORIZATION'] ) || ! is_string( $_SERVER['HTTP_X_WAB_AUTHORIZATION'] ) ) {
			return $user_id;
		}

		$header = trim( $_SERVER['HTTP_X_WAB_AUTHORIZATION'] );
		if ( 0 !== stripos( $header, 'Basic ' ) ) {
			return $user_id;
		}

		$decoded = base64_decode( trim( substr( $header, 6 ) ), true );
		if ( false === $decoded || false === strpos( $decoded, ':' ) ) {
			return $user_id;
		}

		list( $auth_user, $auth_pass ) = explode( ':', $decoded, 2 );
		$_SERVER['PHP_AUTH_USER']       = $auth_user;
		$_SERVER['PHP_AUTH_PW']         = $auth_pass;

		return $user_id;
	}

	/**
	 * Whether the current request targets the WP AI Bridge MCP REST route.
	 *
	 * Matches both pretty permalinks (/wp-json/...) and the ?rest_route= form.
	 *
	 * @return bool
	 */
	private function is_mcp_request(): bool {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? rawurldecode( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		return false !== strpos( $uri, 'wp-ai-bridge/v1/mcp' );
	}

	/**
	 * Rejects tagged AI Application Password UUIDs on XML-RPC requests (SEC-002).
	 *
	 * @param \WP_Error $error   Existing authentication error object.
	 * @param \WP_User  $user    User attempting authentication.
	 * @param array     $item    Application password item array.
	 * @param string    $password Raw password (never logged or stored).
	 * @return \WP_Error
	 */
	public function block_xmlrpc_for_ai_uuid( \WP_Error $error, \WP_User $user, array $item, string $password ): \WP_Error {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && ! empty( $item['uuid'] ) ) {
			if ( $this->is_tagged_uuid( (int) $user->ID, (string) $item['uuid'] ) ) {
				$error->add(
					'wab_xmlrpc_forbidden',
					__( 'WP AI Bridge AI Application Passwords cannot be used with XML-RPC.', 'wp-ai-bridge' )
				);
			}
		}
		return $error;
	}

	/**
	 * Returns the authenticated Application Password UUID if the current request used one.
	 *
	 * @return ?string
	 */
	public function get_authenticated_uuid(): ?string {
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return null;
		}
		$uuid = rest_get_authenticated_app_password();
		return is_string( $uuid ) && '' !== $uuid ? $uuid : null;
	}

	/**
	 * Checks whether a `_wab_ai_app_uuids` entry belongs to the current site.
	 *
	 * On single-site installs all entries belong to the site. On Multisite,
	 * entries with an explicit `blog_id` must match `get_current_blog_id()`;
	 * legacy entries lacking `blog_id` are scoped to the main site only.
	 *
	 * @param array<string, mixed> $meta Credential metadata entry.
	 * @return bool
	 */
	private function belongs_to_current_site( array $meta ): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		$current_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		if ( isset( $meta['blog_id'] ) ) {
			return (int) $meta['blog_id'] === $current_blog_id;
		}
		$main_site_id = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		return $current_blog_id === $main_site_id;
	}

	/**
	 * Checks whether the given UUID is tagged as a WAB AI credential for the user.
	 *
	 * Also verifies the UUID still exists in WP_Application_Passwords.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Application Password UUID.
	 * @return bool
	 */
	public function is_tagged_uuid( int $user_id, string $uuid ): bool {
		if ( $user_id <= 0 || '' === $uuid ) {
			return false;
		}
		$tagged = $this->get_user_tagged_map( $user_id );
		if ( ! isset( $tagged[ $uuid ] ) || ! is_array( $tagged[ $uuid ] ) || ! $this->belongs_to_current_site( $tagged[ $uuid ] ) ) {
			return false;
		}
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return false;
		}
		foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			if ( isset( $item['uuid'] ) && hash_equals( (string) $item['uuid'], $uuid ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Creates a dedicated UUID-tagged Application Password for a WordPress user (FR-005, SEC-001).
	 *
	 * Returns the one-time plaintext password in the return array only; never stores it.
	 *
	 * @param int    $user_id Target WordPress user ID.
	 * @param string $label   Human-readable connection label.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_credential( int $user_id, string $label ) {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return new \WP_Error( 'wab_app_pw_unavailable', __( 'WordPress Application Passwords are not available.', 'wp-ai-bridge' ) );
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'wab_invalid_user', __( 'Selected WordPress user does not exist.', 'wp-ai-bridge' ) );
		}
		$clean_label = sanitize_text_field( $label );
		if ( '' === $clean_label ) {
			return new \WP_Error( 'wab_empty_label', __( 'A connection label is required.', 'wp-ai-bridge' ) );
		}

		$created = \WP_Application_Passwords::create_new_application_password(
			$user_id,
			array( 'name' => 'WAB: ' . $clean_label )
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		list( $plaintext_password, $item ) = $created;
		$uuid = (string) $item['uuid'];

		$tagged          = $this->get_user_tagged_map( $user_id );
		$tagged[ $uuid ] = array(
			'uuid'       => $uuid,
			'label'      => $clean_label,
			'created_at' => isset( $item['created'] ) ? (int) $item['created'] : time(),
			'blog_id'    => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
		);
		update_user_meta( $user_id, self::USER_META_UUIDS, $tagged );

		return array(
			'user_id'    => $user_id,
			'user_login' => $user->user_login,
			'uuid'       => $uuid,
			'masked'     => $this->mask_uuid( $uuid ),
			'label'      => $clean_label,
			'password'   => $plaintext_password,
		);
	}

	/**
	 * Immediately revokes an AI Application Password and removes its UUID metadata (SEC-002).
	 *
	 * @param int    $user_id Target user ID.
	 * @param string $uuid    Application Password UUID.
	 * @return bool|\WP_Error
	 */
	public function revoke_credential( int $user_id, string $uuid ) {
		if ( $user_id <= 0 || '' === $uuid ) {
			return new \WP_Error( 'wab_invalid_credential', __( 'Invalid credential identifier.', 'wp-ai-bridge' ) );
		}

		$tagged = $this->get_user_tagged_map( $user_id );
		if ( is_multisite() ) {
			if ( ! isset( $tagged[ $uuid ] ) || ! is_array( $tagged[ $uuid ] ) || ! $this->belongs_to_current_site( $tagged[ $uuid ] ) ) {
				return new \WP_Error(
					'wab_credential_wrong_site',
					__( 'This credential does not belong to the current site.', 'wp-ai-bridge' ),
					array( 'status' => 403 )
				);
			}
		}
		if ( isset( $tagged[ $uuid ] ) ) {
			unset( $tagged[ $uuid ] );
			update_user_meta( $user_id, self::USER_META_UUIDS, $tagged );
		}

		if ( class_exists( '\WP_Application_Passwords' ) ) {
			$deleted = \WP_Application_Passwords::delete_application_password( $user_id, $uuid );
			if ( is_wp_error( $deleted ) ) {
				return $deleted;
			}
		}

		return true;
	}

	/**
	 * Lists active tagged AI credentials across users with masked UUIDs and zero secrets.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list_credentials(): array {
		if ( ! class_exists( '\WP_Application_Passwords' ) ) {
			return array();
		}

		$users = get_users(
			array(
				'meta_key' => self::USER_META_UUIDS,
				'fields'   => array( 'ID', 'user_login', 'display_name' ),
			)
		);

		$rows = array();
		foreach ( $users as $user ) {
			$uid    = (int) $user->ID;
			$tagged = $this->get_user_tagged_map( $uid );
			if ( empty( $tagged ) ) {
				continue;
			}

			$wp_items = array();
			foreach ( \WP_Application_Passwords::get_user_application_passwords( $uid ) as $item ) {
				if ( ! empty( $item['uuid'] ) ) {
					$wp_items[ (string) $item['uuid'] ] = $item;
				}
			}

			$changed = false;
			foreach ( $tagged as $uuid => $meta ) {
				if ( ! is_array( $meta ) || ! $this->belongs_to_current_site( $meta ) ) {
					continue;
				}
				if ( ! isset( $wp_items[ $uuid ] ) ) {
					// Clean up UUIDs revoked externally via Users -> Profile.
					unset( $tagged[ $uuid ] );
					$changed = true;
					continue;
				}
				$item   = $wp_items[ $uuid ];
				$rows[] = array(
					'user_id'    => $uid,
					'user_login' => $user->user_login,
					'uuid'       => $uuid,
					'masked'     => $this->mask_uuid( $uuid ),
					'label'      => isset( $meta['label'] ) ? (string) $meta['label'] : (string) $item['name'],
					'created_at' => isset( $item['created'] ) ? (int) $item['created'] : (int) ( $meta['created_at'] ?? 0 ),
					'last_used'  => ! empty( $item['last_used'] ) ? (int) $item['last_used'] : null,
				);
			}
			if ( $changed ) {
				update_user_meta( $uid, self::USER_META_UUIDS, $tagged );
			}
		}

		return $rows;
	}

	/**
	 * Masks a UUID for UI display (shows only the trailing 4 characters).
	 *
	 * @param string $uuid Application Password UUID.
	 * @return string
	 */
	public function mask_uuid( string $uuid ): string {
		$len = strlen( $uuid );
		if ( $len <= 4 ) {
			return '…' . $uuid;
		}
		return '…' . substr( $uuid, -4 );
	}

	/**
	 * Reads the tagged UUID map from user meta.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, array<string, mixed>>
	 */
	private function get_user_tagged_map( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::USER_META_UUIDS, true );
		return is_array( $raw ) ? $raw : array();
	}
}
