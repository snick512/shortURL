# Changelog

## Unreleased

- Audit security and document findings, verification, credential rotation, and deployment limits in `SECURITY.md`.
- Require a private installation key before the first administrator can be created. Add `php bin/console.php setup:key`, hosting file-manager instructions, private key storage, and removal after successful setup. Preserve setup retry recovery and concurrent-installation lockout.
- Remove embedded API credentials from both shell clients. Require `SHORTURL_API_KEY`, pass authorization through stdin rather than curl arguments, reject credential header injection and remote plaintext endpoints, and ignore curl configuration files.
- Deny case variants, database sidecars, backup/editor copies, configuration files, and router PATH_INFO in private-file rules. Require Apache authorization support instead of silently skipping filename protection.
- Make administrator session cookies explicitly host-only and nonpersistent, retain Secure on HTTPS transport or a canonical HTTPS deployment, and disable session URL rewriting and public runtime diagnostics.
- Require a canonical URL for installed configurations, reject null-byte passwords with validation errors, reserve protected route names case-insensitively, and suppress redirect referrers.
- Extend isolated integration tests and add offline security regressions for the installer, sessions, private filenames, and credential-safe shell clients.

- Add current-interface README screenshots and a captioned video walkthrough for automatic and custom URL creation, using isolated demonstration data. Keep the product tour above the expandable technical guide.
- Add an optional custom short-name field to the Chrome popup for current-page and pasted-URL creation. Validate names before page access, use the API's `short` field, explain collisions/reserved/disabled names, and keep names out of persistent extension storage. Bump the extension to 1.1.0.
- Add a standalone Manifest V3 Chrome extension under `extensions/chrome/`, with right-click commands to shorten/copy a hyperlink or the whole page, plus a toolbar action and manually entered URLs.
- Use the existing POST API with a dedicated `links:write` Bearer key, query/pretty/compatibility endpoints, configured-server host permission, and clipboard compatibility support.
- Keep page reads and API calls behind explicit copy commands. Include no content scripts, navigation observation, browsing-history collection, synced credentials, or URL history. Store connection settings locally and provide connection removal and privacy documentation.
- Add automated privacy/workflow checks and isolated tests against the real PHP API. Keep the extension directory private when deploying the PHP site.

## 2.1.0 — 2026-12-20

- Add a dedicated installer with PHP/SQLite/session and write-permission checks, a compact site/account form, and live appearance preview. Setup works without JavaScript.
- Route fresh or incomplete installations to `install.php`. Create configuration and initialize link storage only when setup is submitted successfully; display actionable errors and preserve existing data when setup fails.
- Save `config.json` atomically after storage and any legacy import are ready, then sign the administrator in and open the dashboard. Completed configurations prevent reinstallation, including competing setup requests.
- Simplify dashboard navigation to Links, Statistics, API keys, and Settings. Keep URL creation prominent and move optional link fields, API examples, database migration, and password changes into expandable sections.
- Keep existing v2 configurations, URLs, analytics, API clients, SQLite storage, and optional MySQL migration compatible.
- Keep pre-install CLI status from creating a database, and direct maintenance commands to complete installation first.
- Extend integration coverage for installer routing, validation, configuration protection, missing extensions, storage problems, malformed configuration, failed import recovery, and subdirectory paths. Add an isolated real HTTP smoke test for cookies and the complete installation-to-link workflow.
- Update installation and upgrade instructions for the installer-first flow.

## 2.0.0 — 2026-12-12

- Replace JSON link mappings with indexed SQLite link storage. Keep website configuration in editable JSON, with validation and atomic writes.
- Import original `urls.json` links and `visits.sqlite` history transactionally and once, retaining source files and import counts.
- Add an administrator dashboard with first-run setup, sign-in, search and pagination, custom/random URL creation, bulk creation, edit controls, expiration, status controls, copying, deletion, per-link reports, API-key management, and settings.
- Add a responsive dark neon theme and persistent light-mode toggle, local SVG icons, keyboard focus states, labeled controls, dialogs, status messages, and an accessible chart data table. Remove CDN chart/map dependencies.
- Add a versioned API with query-route equivalents, scoped hashed Bearer tokens, POST creation, GET search/read, PATCH updates, DELETE, bulk results, 24-hour idempotency, rate limiting, and structured errors.
- Preserve `url.php` POST compatibility and original creation fields. Keep analytics summary aliases. Make GET creation/query-string credentials an explicit compatibility option.
- Make short-name length, alphabet, prefix, custom names, duplicate-destination reuse, and redirect status configurable. Use secure random generation, unique constraints, and serialized writes.
- Track local click history, daily counts, pseudonymous unique-visitor estimates, referrers, and recent traffic. Omit new visitor IPs by default, remove referrer paths/queries, avoid external geolocation calls, and support optional retention.
- Protect administration with hashed passwords, private sessions, CSRF tokens, login limits, secret-redacted settings, and session invalidation after password changes.
- Add optional SQLite-to-MySQL/MariaDB import and configuration switch; keep SQLite independent and retain the source database.
- Add CLI status, API-key creation, password reset, history cleanup, and database-import commands.
- Update Bash clients to header authentication and POST creation, environment overrides, error reporting, and optional Wayland/X11/macOS clipboard support. Preserve local client configuration values.
- Protect configuration, SQLite sidecars, internal directories, scripts, and dotfiles in Apache and the development router. Ignore runtime configuration, databases, and logs in Git.
- Add isolated integration coverage and replace installation/API documentation with v2 setup and upgrade instructions.
