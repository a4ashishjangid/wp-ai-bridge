=== WP AI Bridge ===
Contributors: wpagentbridge
Tags: mcp, ai, abilities, rest-api, governance
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect AI. Control WordPress. Standalone WordPress AI integration and MCP server with local audit logging, rollback, and fail-closed security governance.

== Description ==

WP AI Bridge exposes WordPress Abilities over a standalone, WordPress-native MCP (Model Context Protocol) server with strict fail-closed authorization, dedicated UUID-tagged Application Passwords, local audit logging, snapshot-backed rollback, and optional WP-CLI STDIO transport.

Key features:

* Standalone HTTP MCP endpoint (`/wp-json/wp-ai-bridge/v1/mcp`) with zero mandatory third-party plugins, Composer packages, or hosted SaaS dependencies.
* Optional WP-CLI STDIO transport (`wp wab mcp serve --user=<user>`) isolated via `WAB\Execution_Context`.
* Fail-closed capability ceiling (`map_meta_cap`), REST route firewall, Global Pause kill switch, Read-Only Mode, and per-UUID / per-IP rate limiting.
* Local audit logging (`{$wpdb->prefix}wab_audit_log`) with secret redaction and snapshot-backed rollback for supported WordPress operations.
* Optional runtime adapters for Theme Customizer / Global Styles, Additional CSS, Cache purge, Yoast SEO / Rank Math, and Elementor Classic.

== Installation ==

1. Upload the `wp-ai-bridge` directory to `/wp-content/plugins/`, or install the plugin ZIP via **Plugins -> Add New**.
2. Activate the plugin through the **Plugins** screen in WordPress (or Network Admin on Multisite).
3. Open **AI Bridge** in `wp-admin` to create a dedicated AI Application Password and enable the specific tools you want to expose.

== Frequently Asked Questions ==

= Does HTTP MCP require WP-CLI? =
No. The HTTP MCP endpoint runs directly inside WordPress REST API without WP-CLI. WP-CLI is only required for the optional STDIO transport and `wp wab` maintenance commands.

= What happens to audit logs when the plugin is deleted? =
By default, deleting WP AI Bridge removes plugin options, transients, cron schedules, and WAB-managed Application Passwords while preserving `{$wpdb->prefix}wab_audit_log` audit history. To remove audit tables on uninstall, explicitly define `WAB_UNINSTALL_DELETE_ALL_DATA` as `true` or set `wab_delete_data_on_uninstall` to `'1'`.

== Changelog ==

= 0.0.1 =
* Initial release of WP AI Bridge (`B1`–`B12`).
