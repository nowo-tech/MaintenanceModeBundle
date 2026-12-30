# Configuration

Root alias: `nowo_maintenance_mode`.

| Key | Default | Description |
| --- | ------- | ----------- |
| `enabled` | `true` | Master switch for the 503 subscriber |
| `default_message` | Calm English fallback | Message used when enabling without a custom one |
| `status_code` | `503` | HTTP status for the maintenance response |
| `retry_after` | `3600` | Fallback `Retry-After` (seconds); overridden by remaining time until `scheduledDisableAt` when set |
| `subscriber_priority` | `31` | `kernel.request` listener priority (default after router so route/controller exclusions work) |
| `preview.enabled` | `null` (= `kernel.debug`) | Dev preview of the configured public page (like `/_error/503`) |
| `preview.path` | `/_maintenance_preview` | Preview URL (auto-excluded from 503) |
| `page.countdown` | `false` | *1.12*: live countdown to the scheduled end on the public page (a small script with the CSP nonce of `page.csp_nonce_attribute`); off = no JavaScript at all |
| `page.csp_nonce_attribute` | `csp_nonce` | *1.12*: request attribute holding the CSP nonce for the countdown script |
| `page.illustration.src` / `webp` / `alt` / `width` / `height` | `null` / `null` / `''` / `null` / `null` | *1.12*: image above the badge (asset path or URL; `webp` offered first; `alt` is a translation key or text) |
| `web_ui.show_preview_link` | `false` | *1.12*: link to the public page preview (`preview.path`) under the panel status |
| `web_ui.form_theme` | `null` | *1.12*: form theme of the panel section forms, e.g. `@NowoUiKit/form/nowo_ui_layout.html.twig` |
| `web_ui.enabled` | `true` | Register the admin panel (panel, history, password login). *Since 1.10* also replaces `panel.enabled`. Literal value only: `%env(...)%` is refused |
| `web_ui.path_prefix` | `/_maintenance` | Panel URL prefix (auto-excluded, segment-aware: `/_maintenance` and `/_maintenance/…`, not `/_maintenance-public`) |
| `web_ui.layout_template` | `null` | Layout the panel scaffolds extend instead of `nowo_ui_kit.layouts.admin` (null = UiKit layout). Must render the UiKit canonical blocks; a 1.x layout that renders `body` is wrapped in a deprecated bridge. The password login always uses `nowo_ui_kit.layouts.guest` |
| `web_ui.templates.<page>` | `{}` | Per-page template override: `index`, `history`, `login` (see [TEMPLATES.md](TEMPLATES.md)). Unknown pages are rejected |
| `web_ui.history_limit` | `100` | Most recent history entries listed |
| `web_ui.history_per_page` | `25` | History entries per page (UiKit pagination) |
| `templates.page` | `@NowoMaintenanceModeBundle/maintenance/page.html.twig` | Public 503 / preview page (UiKit guest layout + theme tokens; samples in [MAINTENANCE-PAGE-EXAMPLES.md](MAINTENANCE-PAGE-EXAMPLES.md)) |
| `security.access_roles` | `[ROLE_ADMIN]` | REQ-UI-002: at least one role grants panel access when `allow_unauthenticated` is false |
| `security.access_checker` | `null` | Optional service id implementing `MaintenanceModeAccessCheckerInterface` |
| `security.allow_unauthenticated` | `false` | DEV/DEMO only: skip Symfony role check (password gate may still apply). Requires SecurityBundle when `false` and panel is enabled. Literal value only: `%env(...)%` is refused |
| `security.password_protection` | `true` | When `true` and a hash is set, the panel shows login. Set to `false` to disable the login section entirely (trusted networks only). **Additional** to role check. Literal value only: `%env(...)%` is refused |
| `security.password_hash` | `null` | `password_hash()` (bcrypt/argon2id). Prefer env var; generate with `bin/console nowo:maintenance-mode:hash-password` |
| `security.login_max_attempts` | `5` | Failed panel password attempts allowed per session and per client IP (cache `cache.app`) within `login_lockout_seconds`; then the login answers 429 without checking the password. `0` = unlimited. Literal value only: `%env(...)%` is refused |
| `security.login_lockout_seconds` | `900` | Window (seconds) used to count failed panel password attempts. Literal value only: `%env(...)%` is refused |
| `security.bypass_token` | `null` | Shared secret for soft QA bypass (`?maintenance_bypass=TOKEN` + optional cookie). The cookie stores an HMAC derived from the token, never the token itself; rotating the token invalidates existing cookies |
| `security.bypass_query_parameter` | `maintenance_bypass` | Query parameter name for the soft bypass |
| `security.bypass_cookie_name` | `nowo_maintenance_bypass` | Cookie set after a successful query bypass |
| `security.bypass_set_cookie` | `true` | Persist bypass in an HttpOnly cookie after a successful query hit |
| `exclusions.paths` | `[]` | Exact paths that bypass 503 (never put panel-login links on the public page — use exclusions instead) |
| `exclusions.path_prefixes` | `[]` | Path prefixes that bypass 503. Segment-aware: `/api` matches `/api` and `/api/…`, not `/apix`. Append `*` (`/api*`) for a raw string prefix |
| `exclusions.routes` | `[]` | Symfony route names that bypass 503 |
| `exclusions.patterns` | `[]` | Glob (`fnmatch`) or regex delimited with `#…#` / `~…~` |
| `exclusions.ips` | `[]` | Client IPs or CIDR ranges (set `framework.trusted_proxies` behind a proxy) |
| `security.access_gate` | `null` | Custom `MaintenancePanelAccessGateInterface` service (ops password / session gate); the deprecated `MaintenanceAccessGateInterface` still works until 2.0 |
| `storage.state_file` | `%kernel.project_dir%/var/maintenance/state.json` | State JSON/YAML |
| `storage.history_file` | `%kernel.project_dir%/var/maintenance/history.jsonl` | Append-only history |
| `storage.state_storage` / `history_storage` | `null` | Override storage services |
| `storage.backend` | `filesystem` | Since 1.19.0. `filesystem` = `state_file` / `history_file` (one host). `doctrine` = database tables through Doctrine DBAL, for several hosts or pods. `state_storage` / `history_storage` still win when set. See [Several hosts or pods](#several-hosts-or-pods) |
| `storage.doctrine.connection` | `default` | Since 1.19.0. DBAL connection name (service `doctrine.dbal.<name>_connection`) of the `doctrine` backend |
| `storage.doctrine.table_prefix` | `''` | Since 1.19.0. Prefix of the tables `maintenance_mode_state` and `maintenance_mode_history` (empty, or a letter or `_` followed by letters, digits or `_`; at most 24 characters) |
| `storage.history.max_age_days` | `null` | Since 1.19.0. History entries older than this many days are deleted after each new entry (both backends; with `doctrine` a best-effort step after the entry committed, by the indexed `occurred_at`: a failed prune is logged, never fails the entry). `null` = keep every entry. Entries hold actor ids, which may be personal data |
| `storage.state_cache.ttl` | `null` | Since 1.19.0. Seconds (0–5) the request listener reuses the state it read: a change reaches every worker within `ttl`; only the worker that handled the write serves it at once. A failed read is cached for 1 s. `null` = `5` with the `doctrine` backend, `0` (read on every request, the 1.18 behaviour) with `filesystem` |
| `storage.state_cache.pool` | `null` | Since 1.19.0. PSR-6 pool service id for that cache (e.g. `cache.redis`). With a pool shared by every host, a change reaches all of them at once. The item key holds a hash of the connection name, the table prefix and the database identity (driver, host, port, database; never the credentials), or of the state file. Apps that share a pool should still set distinct `framework.cache.prefix_seed` values. `null` = a memo per worker process |
| `storage.on_error` | `fail_closed` | When the state storage throws on a request: `fail_closed` serves the maintenance page (503, `default_message`); `fail_open` serves the live site as if maintenance were off — **only for a state storage independent of the application database**, it can expose the site during maintenance; `rethrow` lets the exception through (1.15: a 500). Logged at most once a minute per process |
| `security.actor_resolver` | `null` | Service implementing `MaintenanceActorResolverInterface` (or the deprecated `ActorResolverInterface`), the actor recorded for panel writes. `null` = `panel`; `Nowo\MaintenanceModeBundle\Security\SecurityTokenActorResolver` = the logged-in user identifier |

CSS framework, icon set, row-action display and every class / attribute / partial of the panel come from UiKit:
`nowo_ui_kit.css_framework`, `nowo_ui_kit.theme` (once for every bundle) and, for exceptions,
`nowo_ui_kit.theme.bundles.NowoMaintenanceModeBundle`. See [TEMPLATES.md](TEMPLATES.md).

### Several hosts or pods

The state and history files only reach the workers of one host. With several hosts, containers on different nodes or
Kubernetes pods, store them in the database (since 1.19.0):

```yaml
# config/packages/nowo_maintenance_mode.yaml
nowo_maintenance_mode:
    storage:
        backend: doctrine        # state and history in the database
        doctrine:
            connection: default
        state_cache:
            ttl: 5               # every pod is in maintenance at most 5 s after the change (0 = read every request)
            # pool: cache.redis  # optional: a pool shared by every pod makes the change visible at once
```

- Requires `doctrine/dbal` and `nowo-tech/transaction-doctrine` (^1.10). With `doctrine/orm`,
  `doctrine:migrations:diff` creates the two tables; without it, run the copy command with `--create-tables`.
- Copy the existing files once: `php bin/console nowo:maintenance-mode:storage:copy-to-database` (idempotent, see
  [USAGE.md](USAGE.md#several-hosts-or-pods)).
- Only the request listener uses the cache. The panel, the CLI, the Twig helpers and every write read the database.
- `storage.on_error` still applies: with the default `fail_closed`, a database outage serves the maintenance page.

### Deprecated keys (1.10, removed in 2.0)

| Deprecated key | Use instead |
| --- | --- |
| `panel.enabled` | `web_ui.enabled` |
| `panel.path_prefix` | `web_ui.path_prefix` |
| `templates.panel_layout` | `web_ui.layout_template` (the 1.x default `@NowoMaintenanceModeBundle/panel/layout.html.twig` maps to `null`) |
| `templates.panel_index` / `panel_history` / `panel_login` | `web_ui.templates.index` / `history` / `login` |
| `web_ui.css_framework` / `web_ui.icon_set` | `nowo_ui_kit.css_framework` / `nowo_ui_kit.icon_set` (seeded from the old keys when the host does not set them) |
| `web_ui.classes.*` | `nowo_ui_kit.theme.bundles.NowoMaintenanceModeBundle.classes` (bridged automatically, see [UPGRADING](UPGRADING.md#template-contract-110)) |
| `web_ui.partials.*` | ignored — `nowo_ui_kit.theme.partials` |
| `web_ui.show_page_header` / `document_title` / `test_ids` | no effect — UiKit page header, scaffold titles, `data-testid` always rendered |

The canonical key wins when both are set. Twig globals `nowo_maintenance_mode_layout_template`,
`nowo_maintenance_mode_css_framework`, `nowo_maintenance_mode_icon_set` and `nowo_maintenance_mode_chrome` are
deprecated (kept for 1.x host templates, not read by the bundle pages).

Profiles (`default_profile` / `profiles`) are **not** used: maintenance state is global (REQ-CFG-001 N/A).

## Runtime settings (REQ-RUNTIME-004)

**No setting of this bundle can come from the database.** The maintenance page has to work exactly when the database does
not, so every value below comes from the configuration or `.env`. What an administrator
changes at runtime (on or off, message, schedule) is not a setting but the maintenance state, changed from the panel or
the commands.

| Key | Type | Default | Secret | Env-only | Why env-only |
| --- | --- | --- | --- | --- | --- |
| `enabled`, `subscriber_priority` | bool / int | `true` / `31` | no | yes | compile-time wiring: the request listener and its position |
| `default_message` | string | the English fallback text | no | yes | text of the page when the state cannot be read |
| `status_code`, `retry_after` | int (400–599) / int (≥ 0, s) | `503` / `3600` | no | yes | answer of the page; needed when the database is down |
| `preview.enabled`, `.path` | bool\|null / string | `null` (= `kernel.debug`) / `/_maintenance_preview` | no | yes | compile-time wiring: whether the route exists, and where |
| `page.countdown`, `.csp_nonce_attribute` | bool / string | `false` / `csp_nonce` | no | yes | content of the page; needed when the database is down |
| `page.illustration.src`, `.webp`, `.alt`, `.width`, `.height` | string\|null / string\|null / string / int\|null / int\|null | `null` / `null` / `''` / `null` / `null` | no | yes | content of the page; needed when the database is down |
| `templates.page` | string | `@NowoMaintenanceModeBundle/maintenance/page.html.twig` | no | yes | compile-time wiring: template of the page |
| `web_ui.enabled`, `.path_prefix` | bool / string | `true` / `/_maintenance` | no | yes | compile-time wiring: whether the panel routes exist, and where |
| `web_ui.layout_template`, `.templates`, `.form_theme`, `.show_preview_link` | string\|null / map / string\|null / bool | `null` / `{}` / `null` / `false` | no | yes | compile-time wiring: templates and links of the panel |
| `web_ui.history_limit`, `.history_per_page` | int (≥ 1) | `100` / `25` | no | yes | size limits of the history page |
| `exclusions.paths`, `.path_prefixes`, `.routes`, `.patterns`, `.ips` | list | `[]` | no | yes | **security control**: who reaches the application during maintenance |
| `security.access_roles`, `.allow_unauthenticated` | list / bool | `['ROLE_ADMIN']` / `false` | no | yes | **security control**: who may use the panel |
| `security.access_checker`, `.access_gate`, `.actor_resolver` | string\|null | `null` | no | yes | compile-time wiring: service ids |
| `security.password_protection` | bool | `true` | no | yes | **security control**: whether the panel asks for its password |
| `security.password_hash` | string\|null | `null` | **yes** | yes | **security control**: hash of the panel password |
| `security.login_max_attempts`, `.login_lockout_seconds` | int (≥ 0) / int (≥ 1, s) | `5` / `900` | no | yes | **security control**: limit of failed logins |
| `security.bypass_token` | string\|null | `null` | **yes** | yes | **security control**: opens the site during maintenance; also the key of the bypass cookie |
| `security.bypass_query_parameter`, `.bypass_cookie_name`, `.bypass_set_cookie` | string / string / bool | `maintenance_bypass` / `nowo_maintenance_bypass` / `true` | no | yes | **security control**: how the bypass travels |
| `storage.backend`, `.state_storage`, `.history_storage` | enum / string\|null / string\|null | `filesystem` / `null` / `null` | no | yes | compile-time wiring: which storage exists |
| `storage.state_file`, `.history_file` | string | `%kernel.project_dir%/var/maintenance/state.json` / `…/history.jsonl` | no | yes | where the state is; needed to read it |
| `storage.doctrine.connection`, `.table_prefix` | string | `default` / `''` | no | yes | compile-time wiring: connection and tables |
| `storage.history.max_age_days` | int\|null (≥ 1, days) | `null` (keep all) | no | yes | retention of the history, applied while an entry is written; with the `filesystem` backend that also happens when the database is down |
| `storage.state_cache.ttl`, `.pool` | int\|null (0–5, s) / string\|null | `null` (`5` with `doctrine`, `0` with `filesystem`) / `null` | no | yes | time limit and wiring of the cached state |
| `storage.on_error` | enum | `fail_closed` | no | yes | **security control**: what happens when the state cannot be read |

The keys of [Deprecated keys](#deprecated-keys-110-removed-in-20) are env-only too: they are compile-time aliases.

## FormKit profile (REQ-TWIG-005)

The panel forms are Symfony Form Types built with FormKit (`#[FormKitConfig('maintenance_mode')]`), rendered with
`form_start` / the `{% for child in form %}{% if not child.rendered %}{{ form_row(child) }}{% endif %}{% endfor %}` loop
/ `form_end` — never raw `<form>` / `<input>` (keep it that way in overrides). Their field options come from the FormKit
profile `nowo_form_kit.profiles.maintenance_mode`, which the bundle prepends when FormKitBundle is registered:

```yaml
nowo_form_kit:
    profiles:
        maintenance_mode:
            alias: maintenance_mode
            translation_domain: NowoMaintenanceModeBundle
            auto_placeholder: false   # the forms set their labels explicitly
            auto_help: false
```

Define `profiles.maintenance_mode` in your own `nowo_form_kit` config to theme the forms (for example
`defaults: { attr: { class: 'form-control' } }` or `field_types`); the bundle then does not prepend its default. The
stock profile adds no classes: the host form theme and the UiKit scaffolds style the rows.
