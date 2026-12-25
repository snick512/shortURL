# shortURL

## Small links. Your name. Your control.

Turn a long web address into a link people can remember. Share it under your own domain, change its destination when plans change, and see how often it gets clicked—all from one workspace on your server.

**Built for creators, community projects, businesses, and anyone who wants to own the links they share.**

[Watch the quick demo](#see-it-in-action) · [Explore the features](#a-better-home-for-every-link) · [Installer](#get-started) · [Read more: installation & API](#read-more) · [Security audit](SECURITY.md) · [Changelog](CHANGELOG.md)

## See it in action

**Paste a destination. Get a short link. Make it yours when you want to.**

[![Watch shortURL create an automatic short link and a custom /listen link.](docs/media/create-links-poster.jpg)](docs/media/create-links.mp4)

[Watch or download the 36-second walkthrough (MP4)](docs/media/create-links.mp4) · [Captions (WebVTT)](docs/media/create-links.vtt) · [Text walkthrough](docs/media/README.md#video-transcript)

1. Paste a **Destination URL** and choose **Shorten link** to generate an address automatically.
2. For a memorable address, expand **Custom name, title, or expiry**, enter a **Custom short name** such as `listen`, then choose **Shorten link**.
3. Choose **Copy link** to share the result. Both links appear in your searchable library.

The screenshots and video use an isolated demonstration installation with example destinations and sample click data.

## A better home for every link

### Make your next link memorable

Give your podcast, event, article, or storefront a short name that makes sense. Choose a custom address such as `go.example.com/listen`, or let shortURL create one for you. Add a title so you can find it again later.

![The shortURL creation form expanded to show a custom short name and optional title, with the new /listen link ready to copy.](docs/media/custom-url.jpg)

### Keep control after you share

Correct a destination without replacing the short link you already published. Enable or disable a link, schedule its expiration, and copy its address when you're ready to share it again. Search and filter your library instead of hunting through old posts.

![The shortURL Links dashboard with a destination field, link totals, and a searchable library of example links with copy, statistics, edit, and status controls.](docs/media/dashboard.jpg)

### See which links make connections

Follow clicks over time, discover your most-used links, and see which sites send visitors your way. Open an individual link's report or look across your whole library. Choose the time period that matters and inspect the daily numbers behind the chart.

**Click tracking stays on your server.** New visitor IP addresses are omitted by default, and tracking works without an external analytics service.

![The Statistics dashboard showing sample click totals, estimated unique visitors, a daily chart, top links, and referring sites.](docs/media/statistics.jpg)

### Spend less time repeating yourself

Paste up to **100 destinations** into bulk creation, or connect your own scripts and applications through the API. Give each integration its own named key and permissions, then revoke access from the dashboard whenever you need to.

![The API keys screen with named demo integrations, permission checkboxes, and revocation controls. No complete API tokens are displayed.](docs/media/api-keys.jpg)

### Copy a short link straight from Chrome

Right-click a hyperlink or web page and choose **shortURL → Copy link URL** or **Copy page URL**. Use the toolbar popup to choose an optional custom short name, such as `listen`. The optional Chrome extension connects to your own API and copies the result. It reads a page address only after you choose to copy it, with no navigation tracking or browsing-history collection.

[Install the Chrome extension](extensions/chrome/README.md) · [Extension privacy](extensions/chrome/PRIVACY.md)

### Make the workspace yours

Choose how short names look, set your defaults, and decide how much click history to keep. Work in a dark neon interface or switch to light mode. Manage these choices from Settings, with an editable configuration file available when you want it.

![The URL generation settings with minimum and maximum lengths, character alphabet, prefix, redirect code, and controls for custom names and duplicate destinations.](docs/media/settings.jpg)

| What you need | What shortURL gives you |
| --- | --- |
| A recognizable address | Your own domain or subdomain, with custom or automatically generated short names. |
| A manageable link collection | Titles, search, status filters, sorting, and pagination. |
| Flexibility after publishing | Editable destinations, enable/disable controls, and expiration dates. |
| A clearer view of activity | Daily click trends, estimated unique visitors, referring sites, and individual link reports. |
| A faster publishing workflow | Bulk creation and an API with scoped keys and retry protection. |
| Ownership of your workspace | Self-hosted links, local analytics, and settings you can edit. |

## Get started

1. **Put shortURL on your PHP hosting.** Use a domain or subdomain you want people to recognize.
2. **Open your shortURL website.** The installer appears automatically. Retrieve your installation key with `php bin/console.php setup:key` on the server, or read `storage/setup-key` in your hosting file manager after opening the installer. Enter the key, your site address, your administrator account, and dark or light mode.
3. **Create, copy, and share.** Setup opens the admin dashboard, ready for your first link. Optional link details, API examples, and database migration controls expand when needed.

![The shortURL installer with server readiness checks and fields for the site address, administrator account, and appearance.](docs/media/installer.jpg)

Already using the original shortURL? The upgrade imports existing links and click history while retaining the source files. Follow the upgrade instructions below before replacing a live installation.

## Read more

The complete installation guide, API examples, configuration reference, and upgrade instructions are below. Expand this section when you're ready to set up or customize your installation.

<details>
<summary><strong>Read more: installation, API, configuration, upgrades, and maintenance</strong></summary>

**PHP 8.2+ · SQLite by default · JSON website settings · optional MySQL / MariaDB.** No Composer, npm, CDN, or external tracking service is required to run shortURL.

[Install](#install) · [Dashboard controls](#dashboard) · [API quick start](#api-quick-start) · [Configuration](#configuration) · [Upgrade](#upgrading-from-the-original-version) · [Database import](#optional-mysql--mariadb) · [Maintenance](#shell-clients-and-maintenance) · [Verification](#verification)

### What changed in v2.1

- A dedicated **`install.php`** creates `config.json`, initializes SQLite, imports legacy data, and signs you into the admin dashboard.
- The installer checks PHP, SQLite, sessions, configuration, and write permissions before enabling setup. It works without JavaScript and explains failures on the same screen.
- Completed installations redirect the installer to the dashboard. Existing v2 configurations continue working without running setup again.
- The dashboard starts with a destination field and a searchable link library. Custom names, titles, expiry, API examples, password changes, and MySQL options are expandable.

### What changed in v2

- Links, click history, scoped API keys, and request records live in **SQLite**.
- Website identity, short-name generation, redirect defaults, tracking, and database connection settings live in **`config.json`**, editable in the dashboard or a text editor.
- A responsive management dashboard creates, searches, filters, edits, disables, expires, copies, and deletes links. Bulk creation accepts up to 100 destinations.
- The API supports POST creation, paginated GET queries, PATCH updates, DELETE, bulk operations, retry-safe creation, useful HTTP statuses, and consistent JSON errors.
- Analytics include daily clicks, estimated unique visitors, referring sites, recent clicks, and individual link reports. Imported country/city information is retained.
- Secure administrator setup, password hashing, CSRF protection, hashed API tokens, key permissions, and request limits are included.
- Dark styling with green, purple, blue, pink, and orange accents; a light-mode toggle remembers each browser's preference.
- Automatic import preserves existing `urls.json` links and `visits.sqlite` visits. Original files are never modified by the import.
- Optional MySQL / MariaDB import and switch, without making MySQL a dependency.

### Install

Requirements:

- PHP **8.2 or newer**, with PDO, PDO SQLite, JSON, and sessions.
- Apache 2.4 with `mod_rewrite` and authorization modules, or another PHP web server configured with equivalent routing and access restrictions.
- Optional clients: Bash, curl, and jq. Clipboard support detects Wayland (`wl-copy`), X11 (`xclip`), or macOS (`pbcopy`).

1. Copy this repository to your PHP website directory.
2. Allow the PHP service account to write to **`storage/`** and create **`config.json`** in the project directory. Keep ownership limited to your account and the PHP service; do not use world-writable permissions.
3. For Apache, enable `.htaccess` overrides for rewrite rules, `Options`, and access controls. The included rules deny access to configuration, databases and sidecars, scripts, internal code, tests, backups, and dotfiles. Directory listing is disabled.
4. Open **`https://your-domain/`**. A fresh installation redirects to **`install.php`**; you can open that file directly too. Retrieve the private installation key with `php bin/console.php setup:key` in the same server environment as PHP, or read `storage/setup-key` through your hosting file manager. If `SHORTURL_DATA_DIR` is set, the key is in that directory. Enter the key, site name, public address, administrator username, password (12–72 bytes), and appearance. The key is never displayed by the public installer.
5. Select **Install & open dashboard**. The installer prepares SQLite and imports any legacy data, then atomically writes a private `config.json`, removes the installation key, signs you in, and opens the admin dashboard. You do not need to create a database or edit JSON by hand.
6. Create your first link. Open **API keys** to generate a token for your scripts.

Viewing the installer creates only the private installation key and session storage; it creates no configuration or link database. An incomplete or failed installation can be retried with the same key; configuration is published only after storage is ready. Once `config.json` contains a completed administrator setup, the installer redirects to the dashboard and cannot overwrite it. Existing v2 installations skip setup automatically.

If a requirement fails, the setup screen explains which PHP extension or folder permission needs attention. Invalid existing JSON is preserved for repair. If a legacy import fails, correct the source file and submit setup again; imported history is not duplicated. Password recovery uses `php bin/console.php password:reset`, rather than reinstalling.

The base URL may include a subdirectory, for example `https://example.com/go`. Use your actual public HTTPS URL behind a reverse proxy. The application deliberately does not infer HTTPS or visitor IP addresses from untrusted forwarded headers.

For local development:

```bash
php -S 127.0.0.1:8080 router.php
```

Open `http://127.0.0.1:8080/` to start the installer. Always provide `router.php` to the development server; it protects private files as well as routing short links. PHP's built-in server is for development only.

For web servers that ignore `.htaccess`, explicitly block `app/`, `storage/`, `bin/`, `tests/`, `extensions/`, `backups/`, dotfiles, all JSON/configuration files, database files and sidecars, shell scripts, backup/editor copies, and `router.php` including PATH_INFO. Match protected extensions case-insensitively and include suffixed copies such as `settings.JSON~` and `database.sqlite.old`. Route `/api/v1/...` to `api.php?route=...`, and a single short-name path to `index.php?short=...`. Query-style API endpoints and `index.php?short=name` work without rewriting. Do not deploy on a server that serves private files directly.

### Dashboard

- **Links:** paste a destination to create a short link. Expand **Custom name, title, or expiry** for optional fields. Search the library by short name, destination, or title; filter by status and sort by creation date, name, or click count. Row controls copy, inspect analytics, edit, enable/disable, and delete. Short names stay immutable so published URLs remain stable.
- **Bulk create:** paste one destination per line, up to 100. Each result reports its source line; invalid entries remain available for correction.
- **Statistics:** choose 7, 30, 90, or 365 days, or open a link's own report. The chart has an accessible daily-data table. All report dates use UTC.
- **API keys:** create named tokens with read-links, manage-links, and/or read-stats permissions. A token is shown once; revoke it to stop access immediately.
- **Settings:** edit generation rules, defaults, tracking, API compatibility and rate limits, and site identity. Database migration and password changes are in expandable sections. Changes save to JSON; private secrets are omitted from read responses.

Disabled and expired links return **410 Gone**. Missing or deleted links return **404**. A HEAD request redirects without counting as a click. Deleting a link preserves its historical clicks. Click totals reflect retained history, so enabling retention can lower those totals.

### API quick start

Create an API key in the dashboard and pass it in a header:

```bash
export SHORTURL_API_KEY='YOUR_NEW_TOKEN'

curl --fail-with-body 'https://go.example.com/api/v1/links' \
  -H "Authorization: Bearer $SHORTURL_API_KEY" \
  -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: my-first-request' \
  -d '{"url":"https://example.com/article","short":"article","title":"My article"}'
```

A newly created link returns **201** and a `Location` header identifying its API resource:

```json
{
  "success": true,
  "data": {
    "id": 1,
    "short": "article",
    "url": "https://example.com/article",
    "title": "My article",
    "is_active": true,
    "expires_at": null,
    "redirect_code": 302,
    "created_at": "2026-12-12T12:00:00Z",
    "updated_at": "2026-12-12T12:00:00Z",
    "clicks": 0,
    "status": "active",
    "shortLink": "https://go.example.com/article",
    "created": "2026-12-12T12:00:00Z",
    "reused": false
  }
}
```

`X-API-Key` is also accepted. API keys grant only their selected permissions; settings, database switching, and API-key administration require a signed-in administrator session and CSRF token.

#### Endpoints

| Method | Pretty route | Query-style equivalent | Permission |
| --- | --- | --- | --- |
| POST | `/api/v1/links` | `/api.php?resource=links` | `links:write` |
| GET | `/api/v1/links` | `/api.php?resource=links` | `links:read` |
| GET | `/api/v1/links/123` | `/api.php?resource=links&id=123` | `links:read` |
| PATCH | `/api/v1/links/123` | `/api.php?resource=links&id=123` | `links:write` |
| DELETE | `/api/v1/links/123` | `/api.php?resource=links&id=123` | `links:write` |
| POST | `/api/v1/links/bulk` | `/api.php?route=links/bulk` | `links:write` |
| GET | `/api/v1/stats` | `/api.php?resource=stats` | `stats:read` |

Creation fields:

| Field | Meaning |
| --- | --- |
| `url` | Required HTTP(S) destination. Embedded credentials, control characters, and invalid URLs are rejected. Maximum 8192 bytes. |
| `short` | Optional, case-sensitive custom name: 1–64 letters, digits, `_`, or `-`. Application paths are reserved. Omit it to generate a name. |
| `title` | Optional label, up to 255 UTF-8 bytes. |
| `is_active` | JSON boolean; defaults to `true`. |
| `expires_at` | ISO 8601 timestamp **with a timezone**, such as `2027-05-01T10:00:00Z`; `null` removes expiry. |
| `redirect_code` | `301`, `302`, `307`, or `308`. Defaults to the setting. Permanent redirects can be cached by clients. |

PATCH accepts the same mutable fields; `short` cannot change. JSON is recommended. Simple creation using form-encoded `url`, `short`, and `title` also works.

List parameters:

| Parameter | Values |
| --- | --- |
| `q` | Search short name, destination, or title; maximum 255 bytes. |
| `status` | `all`, `active`, `disabled`, or `expired`. |
| `sort` | `newest`, `oldest`, `clicks`, or `short`. |
| `page` | Starts at 1. |
| `per_page` | 1–100; default 20. |

List responses contain `data` and `pagination` (`page`, `per_page`, `total`, `pages`). Stats accept `days=1..365` (default 30) and optional `link_id` for a current link. Responses include a summary, a complete daily series, top links, referrers, imported country totals, and the latest 50 clicks in the period. `GET /api.php` remains an analytics alias, with the original `total`, `topShorts`, `topCountries`, and `recent` fields also at the top level; totals now reflect the requested report period.

Update example:

```bash
curl --fail-with-body -X PATCH 'https://go.example.com/api/v1/links/123' \
  -H "Authorization: Bearer $SHORTURL_API_KEY" \
  -H 'Content-Type: application/json' \
  -d '{"url":"https://example.com/new-page","is_active":true,"expires_at":null}'
```

Bulk example:

```bash
curl --fail-with-body 'https://go.example.com/api/v1/links/bulk' \
  -H "Authorization: Bearer $SHORTURL_API_KEY" \
  -H 'Content-Type: application/json' \
  -d '{"links":[{"url":"https://example.com/one"},{"url":"https://example.com/two","short":"two"}]}'
```

Bulk returns `data.created` and `data.errors`, each carrying a zero-based `index`. Valid items are saved even if another item is invalid. The maximum body size is 1 MiB. Idempotency headers apply to single creation, not bulk requests.

#### Retries and errors

Send the same `Idempotency-Key` and JSON body to retry a single creation safely for **24 hours**. Keys are scoped to the authenticating token (or administrator). A replay returns the original link and `Idempotency-Replayed: true`; reusing the key for another body returns 409. Keep the same serialized field order when retrying. When duplicate-destination reuse is enabled, an existing active link returns 200 with `reused: true`; its metadata remains unchanged.

```json
{"success":false,"error":{"code":"short_exists","message":"That short name already exists."}}
```

| Status | Meaning |
| --- | --- |
| 400 | Malformed JSON or request. |
| 401 / 403 | Missing/invalid authentication, insufficient permission, or failed CSRF. |
| 404 | Unknown endpoint or link. |
| 405 | Unsupported method; GET creation is off by default. |
| 409 | Duplicate name, idempotency conflict, or unavailable migration target. |
| 413 | Body exceeds 1 MiB. |
| 422 | Invalid URL, fields, or settings. |
| 429 | Rate limit reached; honor `Retry-After`. |
| 503 | Setup is incomplete or the database just switched; retry after the switch. |

The configurable API limit defaults to 120 requests per key per minute. Administrator sign-in attempts are limited to five per IP per 15-minute window. Dashboard actions use sessions rather than API-token limits.

### Configuration

`config.example.json` defines all defaults. The installer creates the runtime **`config.json`**, which is ignored by Git. Direct JSON edits take effect on the next request; maintain valid types and keep the administrator hash and secret. Use the dashboard or CLI to change a password rather than placing plaintext credentials in JSON.

| Section | Settings |
| --- | --- |
| `site` | `name`, canonical `base_url`, `default_theme` (`dark` or `light`). |
| `generation` | `min_length`, `max_length` (3–48 random characters), unique `alphabet` (2–64 characters), optional `prefix` (up to 16), `allow_custom`, `deduplicate`, `redirect_code`. |
| `analytics` | `enabled`, `store_ip` (off by default), `retention_days` (0 means unlimited). |
| `api` | `requests_per_minute`, `allow_legacy_get` (off by default). |
| `database` | `driver` (initially `sqlite`) and optional `mysql` connection details. Use the import action to switch existing data. |
| `admin` | Administrator `username` and `password_hash`. |
| `secret` | Random secret used to derive visitor identifiers. Generated at setup. |

Names are generated using cryptographically secure randomness. SQLite's unique constraint and serialized writes prevent concurrent requests from overwriting links. Generation retries collisions; increase length or alphabet size if a small namespace fills up.

New visits stay local: no IP-geolocation API or CDN is contacted. IP addresses are omitted by default; a secret-derived pseudonymous identifier estimates unique visitors from IP and user agent. Referrers are reduced to the referring origin, with path and query removed. Unique estimates exclude imported rows without an identifier. Tracking counts successful GET redirects, including bots that follow them; it does not claim to count individual people. Older imported IP and location data is preserved. Retention removes old visits on the next tracked click or through the CLI; it does not erase source backups.

Alternative paths can keep private data outside the website directory:

```bash
export SHORTURL_CONFIG=/srv/private/shorturl/config.json
export SHORTURL_DATA_DIR=/srv/private/shorturl/storage
```

Set those variables in your PHP service environment for production. Both parent directories must be writable by the PHP account. `SHORTURL_LEGACY_DIR` optionally identifies the directory containing original `urls.json` and `visits.sqlite`; it defaults to the repository root.

### Upgrading from the original version

1. Back up the whole installation, especially **`urls.json`**, **`visits.sqlite`**, and any local script settings.
2. Briefly stop writes on the old deployment while replacing its code. Put both original data files in the installation root **before the first request** to the new code (or set `SHORTURL_LEGACY_DIR`).
3. Open your site or `install.php`, retrieve the installation key using `php bin/console.php setup:key` or your hosting file manager, and complete the setup form. Before saving configuration, the installer imports valid HTTP(S) links and all existing visits into `storage/shorturl.sqlite` in one transaction. The import marker prevents duplicate history. `php bin/console.php status` reports imported and skipped-link counts. Invalid destinations are skipped; malformed source files abort the import and leave it retryable.
4. Use the same public short-link domain in the installer so existing published links continue to resolve after setup.
5. Create fresh API keys. Existing hard-coded server keys are not imported. Update clients to Bearer headers and POST creation.
6. Keep the original files as private backups until satisfied. They are no longer used after import.

`url.php` remains a POST creation alias and also includes the original `shortLink`, `short`, `url`, and `created` response fields at the top level. If an older client cannot be updated immediately, enable **legacy GET creation and query-string keys** in Settings. It still needs a newly issued scoped token. Query keys may appear in server logs; turn compatibility off after upgrading clients.

If the first import ran before source files were copied, restore your pre-upgrade backup and perform the upgrade with the source files present; do not delete an active v2 database containing new links just to rerun an import.

### Optional MySQL / MariaDB

SQLite is the default and needs no MySQL components. To move all application data:

1. Create an **empty dedicated** MySQL / MariaDB database and install PHP's optional `pdo_mysql` extension.
2. Enter host, port, database name, username, and password in **Settings → Optional database migration**, then save settings. A blank password field retains the saved password.
3. Choose **Import SQLite & switch to MySQL**, or run `php bin/console.php migrate:mysql`.
4. The importer checks that target tables contain no data, copies links, visits (including imported legacy history), API keys, rate limits, idempotency records, and metadata, then switches the JSON driver setting. SQLite is retained. Concurrent SQLite writers are serialized during the copy; queued API mutations detect the switch and can be retried. For a large history, use the CLI to avoid web-proxy timeouts.

The importer never overwrites a populated target. A connection/copy failure leaves SQLite active. If the data copy committed but the final JSON write failed, the target contains the copied data and the source remains active; restore a fresh empty target before retrying. Reverse synchronization is not implemented: switching manually back to a stale SQLite snapshot would omit newer MySQL writes. Back up the active database and config together.

### Shell clients and maintenance

```bash
export SHORTURL_API_KEY='YOUR_NEW_TOKEN'
export SHORTURL_API_ENDPOINT='https://go.example.com/url.php'
./urlgen.sh 'https://example.com/article' optional-name

export SHORTURL_API_URL='https://go.example.com/api.php'
./dashboard.sh
```

`SHORTURL_API_KEY` is required; the clients contain no built-in credentials. The URL client requires `links:write`; the terminal dashboard requires `stats:read`. Both pass the authorization header through stdin, keep the token out of curl's process arguments, ignore curl configuration files, and use HTTPS except on `localhost` or `127.0.0.1`. API redirects are not followed. Clipboard tools are optional. Revoke any credentials previously committed to scripts if they are still accepted by a deployment.

```bash
php bin/console.php status
php bin/console.php key:create 'Local automation' 'links:read,links:write'
php bin/console.php password:reset   # reads password from stdin
php bin/console.php cleanup          # uses configured retention
```

For a live SQLite backup, use SQLite's backup API / `.backup` command, or stop PHP writes before copying the database. Copying only the main file while WAL writes are active may omit recent changes. Keep backups outside the document root and back up `config.json` as well. Session files under `storage/sessions/` do not need to be restored.

### Project layout

| Path | Purpose |
| --- | --- |
| `index.php` | Resolve and track short links. |
| `install.php` | First-run setup, requirements checks, configuration creation, and administrator handoff. |
| `dashboard.php` | Administrator sign-in and link management. |
| `api.php`, `url.php` | Versioned/query API and compatibility creation alias. |
| `app/` | Shared configuration, database/migration, authentication, installation, links, analytics, HTTP, and settings modules. |
| `assets/` | Local CSS, JavaScript, and SVG icons. |
| `docs/media/` | Product screenshots, URL-creation video, captions, and a text walkthrough. |
| `extensions/chrome/` | Standalone Chrome extension, connection UI, icons, privacy information, and tests. |
| `config.example.json` | Tracked settings template. |
| `config.json` | Private runtime website configuration. |
| `storage/shorturl.sqlite` | Links, visits, API keys, limits, and request records. |
| `storage/sessions/` | Private administrator sessions. |
| `bin/console.php` | Status, keys, password reset, cleanup, MySQL import. |
| `router.php` | Protected PHP development-server router. |
| `tests/` | Isolated integration checks. |

### Verification

```bash
find . -name '*.php' -not -path './.git/*' -print0 | xargs -0 -n1 php -l
bash -n urlgen.sh dashboard.sh
python3 tests/integration.py
python3 tests/security.py
python3 tests/http_smoke.py
node extensions/chrome/tests/run.cjs
```

The dependency-free integration suite uses temporary SQLite databases and individual PHP entrypoint processes. It covers installer requirements and retry recovery, installation-key enforcement and concurrent setup, configuration lockout, subdirectory setup, host-only session cookies, sign-in, migration and source preservation, authorization and CSRF, scoped/hashed/revoked tokens, validation, concurrent name collisions, idempotency, search, pagination, editing, expiry, tracking and privacy, bulk partial failures, compatibility, JSON settings, rate limits, and protected development routes. The offline security suite checks Apache's filename regex with PCRE and uses a disposable curl stub to check client credentials, header injection, protocols, and loopback exceptions. The separate HTTP smoke suite starts an isolated temporary PHP server and checks real redirects, cookies, installer completion, API creation, tracking, and private-file protection. It requires local listening sockets. The extension suite requires Node.js and uses simulated Chrome APIs. These suites do not validate live Apache behavior, visual browser rendering, or a live MySQL server; check those on your deployment.

</details>

---

Like having your links under your control? [Support shortURL on Liberapay](https://go.tyclifford.com/liberapay).
