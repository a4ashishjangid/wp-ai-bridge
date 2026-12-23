# WP AI Bridge

**Connect AI. Control WordPress.**

WP AI Bridge (`wp-ai-bridge`, namespace `WAB`, v`0.0.1`) is a standalone WordPress AI integration and Model Context Protocol (MCP) server plugin. It exposes WordPress Abilities to compatible AI clients over **HTTP** (WordPress REST API) and optional **STDIO** (WP-CLI) with default-closed tool governance, dedicated UUID-tagged Application Passwords, capability ceilings, local audit logging, and snapshot-backed rollback for supported operations.

---

## Table of Contents

- [1. Overview & Key Capabilities](#1-overview--key-capabilities)
- [2. What WP AI Bridge Is and Is Not](#2-what-wp-ai-bridge-is-and-is-not)
- [3. Architecture Overview](#3-architecture-overview)
- [4. Requirements](#4-requirements)
- [5. Installation & Activation](#5-installation--activation)
- [6. Initial Configuration](#6-initial-configuration)
- [7. Authentication & Credential Management](#7-authentication--credential-management)
- [8. Permissions, Governance & Security Controls](#8-permissions-governance--security-controls)
- [9. HTTP MCP Transport](#9-http-mcp-transport)
- [10. Optional WP-CLI & STDIO Transport](#10-optional-wp-cli--stdio-transport)
- [11. AI Client Connection Guide](#11-ai-client-connection-guide)
- [12. Complete MCP Tools Reference (36 Tools)](#12-complete-mcp-tools-reference-36-tools)
- [13. Content Management Workflows](#13-content-management-workflows)
- [14. Snapshots, Change History & Rollback](#14-snapshots-change-history--rollback)
- [15. Audit Logging](#15-audit-logging)
- [16. Optional Integrations](#16-optional-integrations)
- [17. Admin Dashboard Reference (9 Tabs)](#17-admin-dashboard-reference-9-tabs)
- [18. Security Best Practices](#18-security-best-practices)
- [19. Troubleshooting](#19-troubleshooting)
- [20. Frequently Asked Questions](#20-frequently-asked-questions)
- [21. Compatibility & Known Limitations](#21-compatibility--known-limitations)
- [22. Uninstall & Data Retention](#22-uninstall--data-retention)
- [23. Release & License Information](#23-release--license-information)

---

## 1. Overview & Key Capabilities

WP AI Bridge connects MCP-compatible AI applications directly to your WordPress site without external SaaS relays, Composer vendor packages, or third-party bridge plugins:

- **Two Transports, Shared Governance:** Serves JSON-RPC 2.0 MCP requests over **HTTP** (`/wp-json/wp-ai-bridge/v1/mcp`) and optionally over **WP-CLI STDIO** (`wp wab mcp serve --user=<user>`), both passing through the same `MCP_Server`, `Permission_Engine`, and `Audit_Log`.
- **Granular Tool Exposure:** Registers **36 first-party tools** (`wab/*`): **18 core content, media, taxonomy, menu, status, and rollback tools** are enabled by default (and can be disabled at any time), while **18 `B7+` operational, pattern, theme/CSS, cache, SEO, and Elementor tools** (`Tool_Registry::DEFAULT_CLOSED_CORE_TOOLS`) are **disabled by default** until explicitly enabled in **AI Bridge → Tools & Permissions**. Third-party abilities are also default-closed unless allowlisted.
- **Dedicated AI Credentials:** Issues WordPress Application Passwords tagged in `_wab_ai_app_uuids` user meta. Untagged Application Passwords are rejected on the MCP endpoint (`403`), and AI credentials are blocked from XML-RPC and restricted on non-WAB REST routes.
- **Fail-Closed Safety Controls:** Includes a Global Pause kill switch, Global Read-Only Mode, per-UUID and per-IP rate limiting, strict `Origin` validation, and a capability ceiling that denies dangerous capabilities (`install_plugins`, `edit_files`, `delete_users`, `unfiltered_html`, `manage_network`) to AI HTTP actors.
- **Local Audit Logging & Selective Rollback:** Records tool calls, admin changes, and security denials in `{$wpdb->prefix}wab_audit_log` with sensitive-key/pattern redaction, and supports conflict-checked rollback for 6 core content/media/term/menu tools.

---

## 2. What WP AI Bridge Is and Is Not

| WP AI Bridge **Is** | WP AI Bridge **Is Not** |
|---|---|
| A standalone WordPress plugin exposing controlled WordPress operations via MCP | An autonomous WordPress automation platform or background AI agent |
| Self-hosted inside your WordPress installation | Dependent on a hosted MCP cloud relay or external SaaS |
| Zero-dependency PHP (7.4+) using native WordPress APIs | Dependent on Composer, npm, or mandatory third-party plugins |
| Governed by WordPress user capabilities, tool allowlists, and safety switches | A way to grant unrestricted administrator access to an AI model |

**Explicitly Unsupported Operations:**
- No tools are exposed for permanently deleting posts, pages, media attachments, terms, or navigation menus.
- No tools are exposed for installing/updating/deleting plugins or themes, managing WordPress users, or modifying arbitrary `wp_options`.
- No tools are exposed for editing Elementor 4 atomic `e-*` elements (Elementor Classic widgets only).

---

## 3. Architecture Overview

```text
  HTTP MCP Client                              Local STDIO MCP Client
  (POST /wp-json/wp-ai-bridge/v1/mcp)       (wp wab mcp serve --user=<user>)
         │                                                    │
         ▼                                                    ▼
  WAB\HTTP_Transport                           WAB\CLI_Command::mcp_serve()
   • IP rate limit (429)                        • Validates user & edit_posts
   • HTTP enabled & Pause check (503)           • Enters WAB\Execution_Context (STDIO)
   • Origin & CORS suppression (403)            • Sets & restores wp_set_current_user()
   • WordPress App Password + _wab_ai_app_uuids • Enforces 1 MiB frame limit (-32600)
   • UUID rate limit (429)                                    │
         │                                                    │
         └──────────────────────────┬─────────────────────────┘
                                    ▼
                             WAB\MCP_Server
                      (JSON-RPC 2.0 Dispatcher)
                                    │
         ┌──────────────────────────┼──────────────────────────┐
         ▼                          ▼                          ▼
  WAB\Permission_Engine     WAB\Tool_Registry          WAB\Audit_Log
   • Global Pause / RO       • 36 wab/* Abilities       • {$wpdb->prefix}wab_audit_log
   • AI map_meta_cap ceiling • Default-closed allowlist • Key & pattern redaction
   • CPT Access Matrix       • Read-Only annotation     • Pre/post snapshots (1 MiB)
   • Non-WAB REST firewall     gate                            │
                                    │                          ▼
                                    └─────────────────► WAB\Rollback_Engine
                                                        • 6 reversible tools
                                                        • MySQL GET_LOCK + 409 conflict check
```

---

## 4. Requirements

| Requirement | Value / Status | Notes |
|---|---|---|
| **WordPress** | `6.9`+ (declared `Requires at least: 6.9`) | Requires WordPress Abilities API (`wp_register_ability()`, `wp_get_abilities()`) and `WP_Application_Passwords`. Tested on WordPress `7.2`. |
| **PHP** | `7.4`+ (declared `Requires PHP: 7.4`) | Syntax-linted (`19/19` files) and unit-tested on PHP `7.4.26`; live WordPress integration verified on PHP `8.3.22`. |
| **Database** | MySQL / MariaDB (`utf8mb4`) | Creates `{$wpdb->prefix}wab_audit_log` via `dbDelta()`. Uses `GET_LOCK()` / `RELEASE_LOCK()` for rollback concurrency locking. |
| **HTTPS** | Recommended for HTTP MCP | WordPress blocks Application Passwords over plain HTTP by default unless `wab_allow_http_app_passwords` is enabled for local development. |
| **WP-CLI** | Optional | Required only for `wp wab` maintenance commands and the optional STDIO MCP transport. HTTP MCP works without WP-CLI. |

---

## 5. Installation & Activation

### Install via WordPress Admin (ZIP Upload)
1. Download `wp-ai-bridge-0.0.1.zip`.
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**.
3. Choose the ZIP file and click **Install Now**, then **Activate Plugin**.

### Install via WP-CLI
```bash
wp plugin install /path/to/wp-ai-bridge-0.0.1.zip --activate
```

### Verify Active Status
- In WordPress Admin, **WP AI Bridge** (`v0.0.1`) appears in the **Plugins** list, and **AI Bridge** appears in the admin sidebar menu.
- Via WP-CLI:
  ```bash
  wp plugin is-active wp-ai-bridge
  wp wab status --user=<admin-user>
  ```

### Activation Behavior
- **Single-site:** Initializes default options (autoload `false`), creates/upgrades `{$wpdb->prefix}wab_audit_log` (`wab_db_version = 1.1.0`), and schedules the daily `wab_prune_audit_log` WP-Cron event.
- **Multisite:** Supports both per-site and network-wide activation (iterating existing sites via `get_sites()` + `switch_to_blog()` and lazily initializing new sites on `wp_initialize_site`).

---

## 6. Initial Configuration

1. Open **AI Bridge → Overview** in WordPress Admin.
2. Go to **AI Bridge → Connections & Auth**, enter a label (e.g., `Local MCP Client`), choose the WordPress user whose capabilities the connection will inherit, and click **Create AI Credential**. Copy the one-time password immediately.
3. Go to **AI Bridge → Tools & Permissions**, select only the tools the AI client needs (all 36 tools start disabled), and click **Save Tool Governance**.
4. If working with Custom Post Types, configure the **Custom Post Type Access Matrix** (`Disabled`, `Read Only`, or `Read & Edit`) and click **Save CPT Permissions**.
5. Go to **AI Bridge → MCP Server** to copy the HTTP endpoint URL or generate the WP-CLI STDIO command.

---

## 7. Authentication & Credential Management

### Dedicated AI Application Passwords
WP AI Bridge builds on WordPress core `WP_Application_Passwords` and tags each AI credential's UUID in user metadata (`_wab_ai_app_uuids`) with `uuid`, `label`, `created_at`, and `blog_id`:

- **Why tagging is enforced:** Untagged personal WordPress Application Passwords are rejected on `/wp-json/wp-ai-bridge/v1/mcp` with HTTP `403` (`wab_untagged_credential`).
- **One-time secret display:** Plaintext passwords are shown once at creation time via a short-lived transient (`?wab_once=<token>`) and are never stored by WP AI Bridge.
- **XML-RPC protection:** Tagged AI Application Passwords are blocked on `XMLRPC_REQUEST` (`wab_xmlrpc_forbidden`).
- **Multisite isolation:** `_wab_ai_app_uuids` stores `blog_id`; `Auth::is_tagged_uuid()`, `list_credentials()`, and `revoke_credential()` enforce current-site `blog_id` matching when `is_multisite()` is true (legacy entries lacking `blog_id` are scoped to the main site).

### Accepted HTTP Headers
1. **Standard HTTP Basic Auth:**
   ```http
   Authorization: Basic <base64(username:application_password)>
   ```
2. **Fallback Header (`X-WAB-Authorization`):**
   ```http
   X-WAB-Authorization: Basic <base64(username:application_password)>
   ```
   Used only when `HTTP_AUTHORIZATION`, `REDIRECT_HTTP_AUTHORIZATION`, and `PHP_AUTH_USER` are absent (helpful on hosts or proxies that strip the `Authorization` header).

### Local HTTP (Non-HTTPS) Development Setting
WordPress core disables Application Passwords over non-HTTPS connections. For local development only, enable **Allow HTTP Application Passwords** under **AI Bridge → Settings** (`wab_allow_http_app_passwords = '1'`). Do **not** enable this in production.

### Authentication Failure Responses
| HTTP Status | Error Code | Cause |
|---|---|---|
| `401` | `wab_unauthorized` | Missing or invalid Basic credentials |
| `403` | `wab_untagged_credential` | Valid WordPress Application Password that is not a tagged WAB AI credential (or wrong Multisite `blog_id`) |
| `403` | `wab_invalid_origin` | Disallowed `Origin` header |

---

## 8. Permissions, Governance & Security Controls

Authentication identifies the WordPress user; **authorization** determines what that user can do:

- **WordPress User Capabilities:** Every tool runs under the authenticated user (HTTP) or `--user=<user>` (STDIO) and checks `permission_callback` plus runtime `current_user_can()` checks.
- **AI Capability Ceiling (`map_meta_cap`):** When an HTTP request uses a tagged AI UUID, `Permission_Engine::filter_ai_capabilities()` denies:
  - `install_plugins`, `activate_plugins`, `delete_plugins`, `update_plugins`
  - `install_themes`, `switch_themes`, `delete_themes`, `update_themes`
  - `edit_files`, `edit_plugins`, `edit_themes`
  - `delete_users`, `create_users`, `promote_users`, `edit_users`
  - `manage_network`, `unfiltered_html`
  - When Read-Only Mode is active, it additionally denies `edit_posts`, `publish_posts`, `delete_posts`, `edit_pages`, `publish_pages`, `delete_pages`, `edit_others_posts`, `edit_published_posts`, `upload_files`, `manage_categories`, `edit_theme_options`, `edit_css`, and dynamic CPT edit/publish/delete capabilities.
- **Global Pause (`wab_paused = '1'`):** Immediately blocks all HTTP MCP requests (`503`), STDIO MCP dispatch (`-32000`), and AI-authenticated REST requests (`503`).
- **Global Read-Only Mode (`wab_read_only = '1'`):** Blocks any tool whose `meta.annotations.readonly !== true` (missing `readonly` metadata fails closed) and blocks non-`GET`/`HEAD` AI REST requests (`403`).
- **Rate Limiting:** Sliding 60-second transient windows:
  - Per-IP (`wab_rate_limit_ip`): default `30` req/min (configurable `1–10000`).
  - Per-UUID (`wab_rate_limit_uuid`): default `60` req/min (configurable `1–10000`).
  - Exceeding either returns HTTP `429` (`wab_rate_limited`) with a `Retry-After` header.
- **Custom Post Type (CPT) Governance (`wab_post_types`):** Non-builtin CPTs default to `none` (blocked). Administrators can grant `read` or `edit` per CPT.
- **Non-WAB REST Route Firewall:** Tagged AI credentials calling non-WAB REST routes are blocked by default (`403` `wab_route_forbidden`), cannot send `DELETE` (`403` `wab_delete_forbidden`), and may access `/wp/v2/<cpt>` only according to the CPT Access Matrix.
- **Origin Validation & CORS:** Missing `Origin` headers are permitted for CLI/desktop MCP clients. If `Origin` is present on `/wp-ai-bridge/v1/mcp`, its normalized `(scheme, host, port)` must match `home_url()` or `site_url()`, and `rest_send_cors_headers` is suppressed on the MCP route.

---

## 9. HTTP MCP Transport

- **Endpoint:** `POST /wp-json/wp-ai-bridge/v1/mcp`
- **Content-Type:** `application/json`
- **Max Request Size:** `1048576` bytes (1 MiB; larger payloads return HTTP `413` with JSON-RPC `-32600`)
- **`GET` Requests:** Rejected with HTTP `405` (`wab_method_not_allowed`, `Allow: POST`) — SSE streaming is not implemented.
- **Protocol Versions:** Negotiates `2024-11-05`, `2025-03-26`, `2025-06-18`, or `2025-11-25` (defaulting to `2025-11-25`).
- **JSON-RPC Methods:** `initialize`, `ping`, `server/discover`, `tools/list`, `tools/call`.
- **Notifications & Batching:** Valid JSON-RPC objects without an `id` key (e.g., `notifications/initialized`) are treated as notifications and return HTTP `202` with empty body. JSON-RPC batch arrays are rejected with `-32600`.
- **JSON-RPC Error Codes:** `-32700` (Parse error / HTTP `400`), `-32600` (Invalid Request), `-32601` (Method not found / unexposed tool), `-32602` (Invalid params), `-32000` (Server paused). Tool execution failures return `result.isError = true`.

### Example: `initialize`
```bash
curl -sS -X POST "https://example.org/wp-json/wp-ai-bridge/v1/mcp" \
  -u "your_wp_username:your_ai_app_password" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"example-client","version":"1.0.0"}}}'
```
Response:
```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "result": {
    "protocolVersion": "2025-11-25",
    "capabilities": {
      "tools": {
        "listChanged": false
      }
    },
    "serverInfo": {
      "name": "WP AI Bridge",
      "version": "0.0.1"
    }
  }
}
```

### Example: `tools/list` and `tools/call`
```bash
curl -sS -X POST "https://example.org/wp-json/wp-ai-bridge/v1/mcp" \
  -H "X-WAB-Authorization: Basic $(printf '%s' 'your_wp_username:your_ai_app_password' | base64)" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"wab/status","arguments":{}}}'
```

---

## 10. Optional WP-CLI & STDIO Transport

WP-CLI support is **optional** and independent of HTTP transport.

### Supported WP-CLI Commands
All administrative commands below require `--user=<admin>` with `manage_options` (and membership in `wab_admins` / `WAB_ADMINS` if configured):

| Command | Options / Flags | Purpose |
|---|---|---|
| `wp wab status` | `--user=<admin>` | Shows Pause, Read-Only, HTTP status, exposed tool count, credential count, and STDIO context |
| `wp wab diagnose` | `--user=<admin>`, `[--format=table\|json]`, `[--strict]` | Runs read-only diagnostics (`--strict` exits non-zero if a blocking check warns) |
| `wp wab integrations` | `--user=<admin>`, `[--format=table\|json]` | Lists detected Cache, SEO, and Page Builder adapters |
| `wp wab tools` | `--user=<admin>`, `[--exposed-only]`, `[--format=table\|json]` | Lists registered tools and exposure status |
| `wp wab logs` | `--user=<admin>`, `[--limit=1-100]`, `[--status=success\|denied\|failure]`, `[--format=table\|json]` | Displays recent audit entries (default limit `20`, max `100`) |
| `wp wab pause` | `--user=<admin>` | Enables Global Pause (`wab_paused = '1'`) |
| `wp wab resume` | `--user=<admin>` | Disables Global Pause (`wab_paused = '0'`) |
| `wp wab mcp serve` | `--user=<user>` (ID, login, or email; must hold `edit_posts`) | Starts line-delimited JSON-RPC 2.0 MCP server over `STDIN`/`STDOUT` |

### STDIO Behavior & Safeguards
- **Mandatory `--user`:** Anonymous `user_id=0` is rejected. `process_stdio_stream()` sets `wp_set_current_user($user_id)` inside `WAB\Execution_Context::enter_stdio($user_id)` and restores the previous user in `finally`.
- **Frame Limit:** `CLI_Command::MAX_FRAME_BYTES = 1048576` (1 MiB per line; oversized frames return `-32600`).
- **Stream Hygiene:** `display_errors` is suppressed during STDIO processing, output buffers redirect stray WordPress/plugin output to `STDERR`, and `STDOUT` emits only single-line JSON-RPC responses.
- **Database Keepalive:** Checks `$wpdb->check_connection(false)` before dispatching each frame.

---

## 11. AI Client Connection Guide

### Option A: HTTP MCP Client
1. Confirm **Enable HTTP MCP endpoint** is checked in **AI Bridge → MCP Server**.
2. Create a credential in **AI Bridge → Connections & Auth** and enable desired tools in **AI Bridge → Tools & Permissions**.
3. Configure your HTTP-capable MCP client with:
   - **URL:** `https://example.org/wp-json/wp-ai-bridge/v1/mcp`
   - **Headers:** `Authorization: Basic <base64(username:ai_app_password)>` (or `X-WAB-Authorization: Basic ...`) and `Content-Type: application/json`.
4. Send `initialize`, then `tools/list`.

### Option B: Local WP-CLI STDIO MCP Client
1. Open **AI Bridge → MCP Server → Optional STDIO Transport (WP-CLI)**, select an authorized WordPress user (`edit_posts` required), and copy the generated command.
2. Add the command to your local MCP client configuration (generic example):
   ```json
   {
     "mcpServers": {
       "wordpress": {
         "command": "wp",
         "args": [
           "--path=/path/to/wordpress",
           "wab",
           "mcp",
           "serve",
           "--user=editor_username"
         ]
       }
     }
   }
   ```
3. Test by sending a newline-delimited `initialize` frame over STDIN:
   ```bash
   printf '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"cli-check","version":"1.0"}}}\n' \
     | wp --path=/path/to/wordpress wab mcp serve --user=editor_username
   ```

---

## 12. Complete MCP Tools Reference (36 Tools)

WP AI Bridge registers **36** first-party tools:
- **18 core tools** (`wab/status`, `wab/list-post-types`, `wab/list-posts`, `wab/get-post`, `wab/create-post`, `wab/update-post`, `wab/list-media`, `wab/get-media`, `wab/update-media`, `wab/sideload-media`, `wab/list-terms`, `wab/create-term`, `wab/update-term`, `wab/list-menus`, `wab/create-menu`, `wab/update-menu`, `wab/list-changes`, `wab/rollback-change`) **default to exposed** unless explicitly disabled in **AI Bridge → Tools & Permissions**.
- **18 `B7+` tools** (`wab/site-overview`, `wab/diagnose`, `wab/list-updates`, `wab/update-site-identity`, `wab/list-patterns`, `wab/insert-pattern`, `wab/get-custom-css`, `wab/add-custom-css`, `wab/clear-cache`, `wab/get-theme-settings`, `wab/update-theme-settings`, `wab/get-global-styles`, `wab/update-global-styles`, `wab/get-seo`, `wab/update-seo`, `wab/list-elementor-pages`, `wab/get-elementor-page`, `wab/update-elementor-page`) and all **third-party abilities** are **disabled by default** and must be explicitly enabled in **AI Bridge → Tools & Permissions**.

### A. Bridge & Site Operations (7 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/status` | `readonly` | None | `manage_options` | No | Returns plugin/WP/PHP versions and `http_ready`. |
| `wab/site-overview` | `readonly` | None | `manage_options` | No | Read-only site, theme, menu, and integration summary. |
| `wab/diagnose` | `readonly` | None | `manage_options` | No | Read-only checks (`ok`, `warn`, `info`); zero outbound HTTP calls. |
| `wab/list-updates` | `readonly` | None | `manage_options` | No | Reads cached core/plugin/theme update transients (max `100` each; stale after 12h). |
| `wab/update-site-identity` | `idempotent` | Opt: `blogname` (`string`), `blogdescription` (`string`) | `manage_options` | No (`not_reversible`) | Needs ≥1 field; rejects empty `blogname`. Errors: `403`, `400` (`ability_invalid_input`). |
| `wab/list-patterns` | `readonly` | Opt: `category`, `search`, `page`, `per_page` (`1–50`) | `read` | No | Native block patterns only (excludes template parts). |
| `wab/insert-pattern` | write | Req: `pattern_name`; Opt: `page_id`, `title`, `position` (`append\|prepend\|replace`), `if_unmodified_since` | `edit_pages` (+ `edit_post` if `page_id > 0`) | No (`not_reversible`) | Target `page_id > 0` must be `page` with valid `if_unmodified_since`; otherwise creates `draft` page. Errors: `400`, `403`, `404` (`wab_pattern_not_found`, `wab_not_found`), `409` (`wab_conflict`). |

### B. Posts, Pages & Custom Post Types (5 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/list-post-types` | `readonly` | None | `edit_posts` | No | Lists `post`, `page`, and non-builtin `show_in_rest` CPTs with CPT access levels. |
| `wab/list-posts` | `readonly` | Opt: `post_type` (`post`), `status` (`any`), `search`, `page`, `per_page` (`1–50`) | `read` + CPT `read` + `read_post` | No | Excludes `attachment`/`revision`; non-editors forced to `publish`. Errors: `wab_invalid_post_type`, `ability_permission_denied`. |
| `wab/get-post` | `readonly` | Req: `id` (`integer`) | `read` + CPT `read` + `read_post` | No | Errors: `wab_not_found`, `wab_invalid_post_type`, `ability_permission_denied`. |
| `wab/create-post` | write | Req: `title` (`string`); Opt: `post_type` (`post`), `content`, `excerpt`, `status` (`draft`) | `edit_posts` + CPT `edit` + `create_posts` (+ `publish_posts`) | **Conditional** (if Trash enabled) | Draft-first; `publish` downgrades to `draft` if user lacks `publish_posts`. Rollback moves to Trash. |
| `wab/update-post` | write | Req: `id` (`integer`), `if_unmodified_since` (`string`); Opt: `title`, `content`, `excerpt`, `status` | `edit_posts` + CPT `edit` + `edit_post` | **Conditional** | Strict UTC `if_unmodified_since` vs `post_modified_gmt` (`409` `wab_conflict`). |

### C. Media Library (4 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/list-media` | `readonly` | Opt: `search`, `mime_type`, `page`, `per_page` (`1–50`) | `upload_files` or `edit_posts` + `read_post` | No | Lists `attachment` posts (`inherit`). |
| `wab/get-media` | `readonly` | Req: `id` (`integer`) | `read` + `read_post` | No | Errors: `wab_not_found`, `ability_permission_denied`. |
| `wab/update-media` | `idempotent` | Req: `id` (`integer`); Opt: `title`, `alt`, `caption`, `description` | `upload_files` + `edit_post` | **Conditional** | Updates attachment metadata and alt text. |
| `wab/sideload-media` | write | Req: `url` (`string`); Opt: `title`, `alt`, `post_id` (`integer`) | `upload_files` (+ `edit_post` if `post_id > 0`) | **Conditional** (only if `MEDIA_TRASH` & Trash enabled) | `http`/`https` only via `wp_safe_remote_get` (`reject_unsafe_urls`); max `5 MB`; JPEG/PNG/GIF/WebP only (`finfo_file` verified, SVG blocked). Errors: `wab_invalid_url`, `wab_sideload_blocked`, `wab_sideload_http_error`, `wab_sideload_size`, `wab_invalid_mime`. |

### D. Taxonomies & Terms (3 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/list-terms` | `readonly` | Opt: `taxonomy` (`category`), `search`, `page`, `per_page` (`1–50`) | `read` | No | Only `category` and `post_tag`. Error: `wab_invalid_taxonomy`. |
| `wab/create-term` | write | Req: `taxonomy`, `name`; Opt: `slug`, `description`, `parent` (`category` only) | `manage_categories` + `manage_terms` | No (`not_reversible`) | Only `category` and `post_tag`. |
| `wab/update-term` | `idempotent` | Req: `taxonomy`, `term_id`; Opt: `name`, `slug`, `description` | `manage_categories` + `edit_terms` | **Conditional** | Only `category` and `post_tag`. |

### E. Navigation Menus (3 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/list-menus` | `readonly` | Opt: `menu_id` (`integer`) | `edit_theme_options` | No | Lists menus, theme locations, and items. |
| `wab/create-menu` | write | Req: `name` (`string`) | `edit_theme_options` | No (`not_reversible`) | Creates empty nav menu. |
| `wab/update-menu` | write | Req: `menu_id` (`integer`); Opt: `name`, `locations` (`array`), `items` (`array`) | `edit_theme_options` | **Conditional** | Non-destructive: omitted `items` remain untouched; `type` restricted to `custom\|post_type\|taxonomy` (`http`/`https` URLs). |

### F. Theme, Customizer, Global Styles, CSS & Cache (7 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/get-custom-css` | `readonly` | Opt: `label` (`^[a-zA-Z0-9 _.-]{1,64}$`) | `manage_options` | No | Reads Additional CSS and parses `WAB:` labelled blocks. |
| `wab/add-custom-css` | `idempotent` | Req: `label`, `css` | `edit_css` | No (`not_reversible`) | Preserves human CSS; blocks `</style>`, `@import`, `expression()`, `javascript:`, non-raster `data:`; purges caches. Errors: `wab_invalid_css`, `wab_ambiguous_css_label` (`409`). |
| `wab/clear-cache` | `idempotent` | None | `manage_options` | No | Invalidates theme/CSS caches and active cache plugins. |
| `wab/get-theme-settings` | `readonly` | Opt: `setting_id` | `manage_options` + `$setting->check_capabilities()` | No | Reads supported `theme_mod` Customizer settings (excludes `custom_css*`, `nav_menu*`, `widget_*`, `sidebars_widgets*`). |
| `wab/update-theme-settings` | `idempotent` | Req: `settings` (`object`) | `edit_theme_options` + `$setting->check_capabilities()` | No (`not_reversible`) | Validates/sanitizes all settings before saving; fires `customize_save_after`; purges caches. |
| `wab/get-global-styles` | `readonly` | None | `manage_options` | No | Reads active block theme Global Styles via `WP_Theme_JSON_Resolver`. |
| `wab/update-global-styles` | `idempotent` | Opt: `styles` (`object`), `settings` (`object`), `if_unmodified_since` | `edit_theme_options` (+ `edit_css` if `css` key present) | No (`not_reversible`) | Block theme only; allowlists `styles`/`settings` keys; validates `css`; enforces `if_unmodified_since` (`409` `wab_conflict`). |

### G. SEO Integrations — Yoast SEO & Rank Math (2 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/get-seo` | `readonly` | Req: `post_id` (`>=1`); Opt: `provider` (`yoast\|rank_math`) | `edit_posts` + CPT `edit` + `edit_post` | No | Requires `provider` if both Yoast and Rank Math are active (`wab_ambiguous_provider`). |
| `wab/update-seo` | `idempotent` | Req: `post_id` (`>=1`), `if_unmodified_since`; Opt: `provider`, `title`, `description`, `focus_keyword`, `noindex` | `edit_posts` + CPT `edit` + `edit_post` | No (`not_reversible`) | Enforces `<UTC>\|seo:<16-hex>` token (`409` `wab_conflict`); preserves `%variable%` tokens; purges caches. |

### H. Page Builder — Elementor Classic (3 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/list-elementor-pages` | `readonly` | Opt: `post_type`, `per_page` (`1–50`) | `edit_posts` + CPT access (`!= none`) + `edit_post` | No | Requires active Elementor `>= 3.0.0`. |
| `wab/get-elementor-page` | `readonly` | Req: `post_id` (`>=1`) | `edit_posts` + CPT `edit` + `edit_post` + `$doc->is_editable_by_current_user()` | No | Reads allowlisted Classic widgets (`heading`, `text-editor`, `button`, `image`, `icon-box`, `image-box`); flags `e-*` atomic elements. |
| `wab/update-elementor-page` | `idempotent` | Req: `post_id` (`>=1`), `if_unmodified_since`, `updates` (`[{element_id, settings}]`) | `edit_posts` + CPT `edit` + `edit_post` + `$doc->is_editable_by_current_user()` | No (`not_reversible`) | Rejects `e-*` atomic elements (`wab_unsupported_element`); enforces `<UTC>\|el:<16-hex>` token (`409`); purges Elementor & site caches. |

### I. Change History & Rollback (2 Tools)

| Tool Name | Annotations | Required / Optional Inputs | Capability / Gate | Rollback | Notes & Errors |
|---|---|---|---|---|---|
| `wab/list-changes` | `readonly` | Opt: `page`, `per_page` (`1–50`), `reversible`, `tool_name`, `only_unrolled_back` | `edit_posts` | No | Returns bounded change history without raw snapshots or secrets. |
| `wab/rollback-change` | `destructive` | Req: `audit_id` (`integer`) | `edit_posts` + per-target capability (`check_target_authorization()`) | No | Acquires MySQL `GET_LOCK`, verifies authorization, checks `after_snapshot` conflicts (`409`), restores state, and links `rolled_back_by`. |

---

## 13. Content Management Workflows

- **Discovering Tools:** Call `tools/list` over HTTP or STDIO. Tools are filtered through `Tool_Registry::is_exposed()` (core baseline tools unless disabled in `wab_exposed_tools`, plus `B7+` and third-party tools explicitly enabled in `wab_exposed_tools`).
- **Draft-First Creation (`wab/create-post`):** `status` defaults to `'draft'`; requesting `'publish'` without `publish_posts` falls back to `'draft'`.
- **Safe Updates (`wab/update-post`):** First call `wab/get-post` to read `modified_gmt`, then pass that exact UTC timestamp in `if_unmodified_since`. If the post changed in the meantime, `wab/update-post` returns `409` (`wab_conflict`).
- **Media Sideloading (`wab/sideload-media`):** Only `http`/`https` JPEG/PNG/GIF/WebP images up to 5 MB are accepted; SVGs and unsafe/internal URLs are rejected.
- **Governed CPTs:** Enable CPTs in **AI Bridge → Tools & Permissions** (`read` or `edit`) before calling `wab/list-posts`, `wab/get-post`, `wab/create-post`, `wab/update-post`, or CPT REST routes.

---

## 14. Snapshots, Change History & Rollback

### Supported Rollback Operations
Only these **6 tools** (`Rollback_Engine::SUPPORTED_TOOLS`) stage before/after snapshots for `wab/rollback-change`:

1. `wab/update-post` — restores title, content, excerpt, and status (with temporary, `try/finally`-restored KSES suspension during verified rollback execution).
2. `wab/create-post` — moves the created post to Trash via `wp_trash_post()` (requires Trash enabled: `EMPTY_TRASH_DAYS > 0`).
3. `wab/update-media` — restores attachment title, alt text, caption, and description.
4. `wab/sideload-media` — moves the sideloaded attachment to Trash (requires `MEDIA_TRASH` truthy and `EMPTY_TRASH_DAYS > 0`).
5. `wab/update-term` — restores term name, slug, and description.
6. `wab/update-menu` — restores menu name, theme location ownership, and item metadata (removes items added by the edit).

### Rollback Lifecycle
1. An AI client invokes one of the 6 supported mutating tools.
2. `Audit_Log` validates UTF-8, checks for sensitive keys/patterns, enforces the 1 MiB snapshot cap, and records `before_snapshot` and `after_snapshot` (failing closed to `not_reversible` if unsafe or oversized).
3. An authorized user (`edit_posts`) inspects history via **AI Bridge → History & Rollback** or `wab/list-changes`.
4. When `wab/rollback-change` is called with `audit_id`:
   - Acquires a target-scoped MySQL `GET_LOCK` (2-second timeout; returns `409` `wab_lock_busy` on contention).
   - Validates row eligibility (`validate_row_for_rollback()`) and target capability (`check_target_authorization()`).
   - Handles Scenario A reconciliation if an unlinked rollback audit row already exists.
   - Compares current live WordPress state (including `post_modified_gmt`, `post_content`, `post_excerpt`, `post_title`, `post_status`, term fields, or menu state) against `after_snapshot` — returning `409` (`wab_conflict`) if modified externally.
   - Executes the restoration and writes a rollback audit row linked via `rolled_back_by`.

---

## 15. Audit Logging

- **Table:** `{$wpdb->prefix}wab_audit_log` (schema version `1.1.0`).
- **Recorded Events:** MCP `tools/call` executions and denials, HTTP transport security denials (for logged-in actors), non-WAB REST denials, Admin UI safety/governance/credential/rollback changes, WP-CLI `pause`/`resume`, and rollback executions.
- **Limits & Redaction:**
  - `summary` JSON capped at `65,536` bytes (64 KiB) with deterministic reduction profiles (`MAX_REDACT_DEPTH = 12`, `MAX_REDACT_ITEMS_PER_LEVEL = 100`, `MAX_REDACT_TOTAL_NODES = 500`, `MAX_REDACT_STRING_BYTES = 8192`).
  - `before_snapshot` / `after_snapshot` capped at `1,048,576` bytes (1 MiB).
  - Sensitive keys (`password`, `token`, `secret`, `api_key`, `authorization`, `x-wab-authorization`, `cookie`, `nonce`, `license`, etc.) and credential/path patterns (`Basic ...`, `Bearer ...`, `sk-`/`ghp_`/`AIza`, app passwords, `ABSPATH`) are redacted in summaries and fail closed to `null` (`not_reversible`) in snapshots.
- **Retention:** Controlled by `wab_audit_retention_days` (default `30` days, configurable `1–3650`). Pruned daily via WP-Cron (`wab_prune_audit_log`, 1,000 rows per batch).

---

## 16. Optional Integrations

All 9 adapters in `Integration_Manager` are optional and degrade gracefully when their plugin is inactive:

| Category | ID | Integration | Minimum Version / API Check |
|---|---|---|---|
| `cache` | `wp-super-cache` | WP Super Cache | `wp_cache_clear_cache()` |
| `cache` | `w3-total-cache` | W3 Total Cache | `w3tc_flush_all()` |
| `cache` | `litespeed-cache` | LiteSpeed Cache | `LiteSpeed_Cache_API::purge_all()` |
| `cache` | `wp-rocket` | WP Rocket | `rocket_clean_domain()` |
| `cache` | `autoptimize` | Autoptimize | `autoptimizeCache::clearall()` |
| `cache` | `wp-fastest-cache` | WP Fastest Cache | `wpfc_clear_all_cache()` or `$GLOBALS['wp_fastest_cache']->deleteCache()` |
| `seo` | `yoast-seo` | Yoast SEO | `WPSEO_VERSION >= 14.0`, `WPSEO_Meta` |
| `seo` | `rank-math` | Rank Math SEO | `RANK_MATH_VERSION >= 1.0.40`, `RankMath\Helper` |
| `builder` | `elementor` | Elementor | `ELEMENTOR_VERSION >= 3.0.0`, `\Elementor\Plugin` |

---

## 17. Admin Dashboard Reference (9 Tabs)

Access requires `manage_options` (and inclusion in `wab_admins` / `WAB_ADMINS` if the allowlist is non-empty). Persistent header controls include live status (`Operational`, `Read-Only`, `AI Paused`, `HTTP Disabled`), a **Diagnostics** link, and an **Emergency Pause / Resume AI** button.

1. **Overview (`?tab=overview`):** KPI cards for HTTP MCP status, exposed tool count, active AI connections, safety modes, STDIO quick-link, diagnostics, cached pending updates, and recent activity.
2. **MCP Server (`?tab=mcp-server`):** Copyable HTTP endpoint URL, supported JSON-RPC methods/protocol version, **Enable HTTP MCP endpoint** toggle, and the **Optional STDIO Transport (WP-CLI)** user selector and `escapeshellarg`-quoted command generator.
3. **Connections & Auth (`?tab=connections`):** Create new UUID-tagged AI credentials (with one-time password copy box), view active connections with masked UUIDs and last-used timestamps, and revoke single or bulk credentials.
4. **Tools & Permissions (`?tab=tools`):** Search/filter/bulk-toggle all 36 registered tools (`wab_exposed_tools`) and configure the **Custom Post Type Access Matrix** (`none`, `read`, `edit`).
5. **Integrations (`?tab=integrations`):** Read-only status cards for Theme/Customizer, Global Styles, Additional CSS, Cache plugins, Yoast/Rank Math SEO, and Elementor.
6. **Activity & Audit Logs (`?tab=audit-logs`):** Filter by transport, outcome, actor, tool, or search text, and inspect redacted JSON summaries in a modal dialog.
7. **History & Rollback (`?tab=rollback`):** Filter reversible/conditional operations, view live field diffs (`View Diff` AJAX modal), and execute single or bulk rollbacks.
8. **Diagnostics (`?tab=diagnostics`):** View blocking errors, optional warnings, healthy checks, site config snapshot, cached pending updates, and trigger live AJAX **Refresh Diagnostics**.
9. **Settings (`?tab=settings`):** Configure Global Pause, Global Read-Only Mode, Additional CSS Tools (`wab_allow_custom_css`), HTTP App Passwords (`wab_allow_http_app_passwords`), UUID/IP rate limits, audit retention days (`1–3650`), and the Administrator Visibility Allowlist (`wab_admins`, locked if `WAB_ADMINS` is defined).

---

## 18. Security Best Practices

- Create a dedicated, least-privilege WordPress user (such as `editor` or `author`) for AI content tasks instead of an `administrator`, unless admin tools (`wab/status`, `wab/diagnose`, `wab/update-site-identity`) are specifically required.
- Enable **only** the tools needed for your workflow in **AI Bridge → Tools & Permissions**.
- Keep **Global Read-Only Mode** enabled while testing discovery/reporting workflows.
- Always use **HTTPS** in production and leave `wab_allow_http_app_passwords` disabled.
- Revoke unused AI credentials immediately in **AI Bridge → Connections & Auth**.
- Use `WAB_ADMINS` in `wp-config.php` if you want to lock which administrator user IDs can view the AI Bridge admin screens.

---

## 19. Troubleshooting

| Symptom / Error | Cause & Resolution |
|---|---|
| `401 wab_unauthorized` | Missing or invalid Basic credentials, or server strips `Authorization` header (try `X-WAB-Authorization`, or verify HTTPS / `wab_allow_http_app_passwords` in local dev). |
| `403 wab_untagged_credential` | Authenticated with a personal WordPress Application Password instead of one created in **AI Bridge → Connections & Auth** (or wrong Multisite site). |
| `403 wab_invalid_origin` | Browser `Origin` header does not match `home_url()` or `site_url()`. |
| `503 wab_paused` / `-32000` | Global Pause is active. Resume in **AI Bridge** header/Settings or run `wp wab resume --user=<admin>`. |
| `503 wab_http_disabled` | HTTP MCP transport is disabled. Enable it in **AI Bridge → MCP Server**. |
| `429 wab_rate_limited` | IP or UUID per-minute rate limit exceeded; respect `Retry-After` or adjust limits in **Settings**. |
| `-32601 Method not found` on `tools/call` | Tool is disabled in **Tools & Permissions** or tool name is misspelled. |
| `wab_read_only` | Global Read-Only Mode blocks non-read-only tools and REST writes. |
| `409 wab_conflict` | Post, Global Styles, SEO metadata, Elementor document, or rollback target was modified after the snapshot/token timestamp. Re-read the target before retrying. |
| `wab_not_reversible` | Operation is non-reversible, missing snapshots, or Trash/`MEDIA_TRASH` is disabled. |
| `wp wab` unavailable | WP-CLI is not installed or `wp-ai-bridge` is inactive. Use HTTP MCP instead if WP-CLI is unavailable. |
| STDIO rejects user | `--user=<user>` was omitted, invalid, or lacks `edit_posts`. |

---

## 20. Frequently Asked Questions

- **Is WP AI Bridge an autonomous automation plugin?** No. It only responds to explicit MCP requests from clients you authorize.
- **Does it require a hosted MCP relay, Composer, or vendor plugin?** No. Everything runs locally inside the standalone plugin.
- **Can I use HTTP MCP without WP-CLI?** Yes. HTTP MCP runs directly on the WordPress REST API with no WP-CLI dependency.
- **Can I restrict AI operations to read-only?** Yes, via **Global Read-Only Mode** (`wab_read_only`) and per-CPT `read` access.
- **Are operations logged and reversible?** All MCP tool calls and security denials are logged locally; 6 core content/media/term/menu tools support conflict-checked rollback via `wab/rollback-change`.
- **Does it permanently delete posts or pages?** No permanent deletion tools are exposed; rolling back `wab/create-post` or `wab/sideload-media` moves items to Trash when Trash is enabled.
- **Can multiple AI clients connect?** Yes. Create separate labeled credentials per client in **Connections & Auth** so each can be audited and revoked independently.

---

## 21. Compatibility & Known Limitations

- **Verified Runtime:** Integration, regression, and isolated clean-ZIP installation tests passed on **PHP `8.3.22`** and **WordPress `7.2`** (single-site).
- **PHP `7.4`:** All `19/19` plugin PHP files pass PHP `7.4.26` syntax lint and standalone unit checks (`MCP_Server`, `Audit_Log`, `Cache_Integration`); live WordPress integration under PHP `7.4` + WordPress `6.9` has **not** yet been executed.

---

## 22. Uninstall & Data Retention

- **Deactivation:** Preserves `{$wpdb->prefix}wab_audit_log`, all plugin options, and AI credentials; unschedules `wab_prune_audit_log`.
- **Default Deletion (Plugins → Delete):** Removes all 13 plugin `wp_options`, deletes `wab_rl_*` and `wab_diag_*` transients, unschedules `wab_prune_audit_log`, revokes **only** WAB-managed Application Passwords listed in `_wab_ai_app_uuids` (leaving unrelated WordPress Application Passwords untouched), deletes `_wab_ai_app_uuids` user meta, and **preserves** `{$wpdb->prefix}wab_audit_log` audit history.
- **Explicit Destructive Deletion:** Drops `{$wpdb->prefix}wab_audit_log` **only** if `WAB_UNINSTALL_DELETE_ALL_DATA === true` is defined in `wp-config.php` or `wab_delete_data_on_uninstall === '1'` is set in the database.
- **Multisite Subsite Deletion:** Preserves the deleted subsite's `wab_audit_log` table archive and unschedules its cron hook.

---

## 23. Release & License Information

- **Version:** `0.0.1`
- **Plugin Slug / Text Domain:** `wp-ai-bridge`
- **PHP Namespace:** `WAB`
- **License:** `GPL-2.0-or-later` ([https://www.gnu.org/licenses/gpl-2.0.html](https://www.gnu.org/licenses/gpl-2.0.html))
