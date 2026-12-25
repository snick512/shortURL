# Security audit

Audit date: **December 24, 2026**. Reviewed local `master`, starting at commit `df4c3d8`, and applied the fixes below. This is a source review with isolated regression testing; it is not a certification of a live deployment.

## Scope

Reviewed the PHP installer, administrator sessions and CSRF, scoped API authentication, link CRUD and redirects, SQLite queries and migrations, optional MySQL configuration/import, local analytics, configuration persistence, Apache/development routing, shell clients, and Manifest V3 Chrome extension. Tests use disposable data and credentials. No requests were made to the production shortener or its visitors' destinations.

## Findings and fixes

| Finding | Severity | Evidence and resolution |
| --- | --- | --- |
| Published credentials in shell clients | High if still valid | Both tracked shell clients contained literal API credentials. Removed these defaults and require `SHORTURL_API_KEY`. Clients send authorization through stdin so the token is absent from curl's argument list, reject whitespace/control characters, ignore curl configuration files, and permit HTTPS plus explicit loopback HTTP development endpoints. **Revocation on any deployment still accepting the old values remains necessary.** Their live validity was not tested. |
| Public first-run administrator claim | High on an uninstalled public site | A visitor could obtain their own CSRF token and create the first administrator without proving server access. Setup now also requires a random, private installation key from `php bin/console.php setup:key` or `storage/setup-key`. The file is created with mode `0600`, never rendered by the web page, retained across failed attempts, and removed after successful installation. Configuration locks prevent competing installers from gaining administrator access. |
| Incomplete Apache private-filename protection | Medium; impact depends on files deployed | Original filename rules missed mixed-case extensions and suffixed copies, including `settings.JSON`, `settings.json~`, and database backup variants. Rules now deny these variants and configuration/editor/backup files, and block `router.php` with PATH_INFO. Apache authorization rules are unconditional so missing authorization support fails closed. The development router has matching protections. |
| Session cookies inherited unsafe hosting defaults | Medium on affected PHP configurations | Cookie domain and lifetime were not explicitly set, allowing a host's parent-domain or persistent-cookie defaults to apply. They are now explicitly host-only and browser-session cookies. Initial and regenerated cookies retain HttpOnly and Strict SameSite, and Secure applies when the actual request or canonical site URL uses HTTPS. Session IDs are never rewritten into URLs. |
| Null-byte passwords caused server exceptions | Low | Password length checks allowed null bytes to reach PHP's password hashing, which can throw instead of validating the field. Shared password input handling now returns a validation error before hashing or verification. Installer and password-change regressions verify this behavior. |

Additional hardening: installed configurations cannot clear their canonical base URL and fall back to an arbitrary request Host header; canonical URLs reject backslashes; runtime PHP error display is disabled while server logging remains enabled; redirect responses use `Referrer-Policy: no-referrer`; protected route names are reserved case-insensitively.

## Existing controls checked

- SQL values use prepared statements; dynamic sort, table, and mutable-column selections are constrained by application code. URLs allow only HTTP(S), excluding embedded credentials and raw control characters. Redirect destinations are validated again before use.
- Administrator mutations require a valid session and CSRF token. API keys are stored as hashes, have explicit scopes and rate limits, can be revoked, and cannot manage settings or other keys. Password changes verify the current password and invalidate other sessions.
- Configuration writes use validation, private temporary files, and atomic replacement. SQLite writes and setup/migration operations are serialized. Failed legacy imports remain retryable without modifying their sources.
- Reviewed dashboard HTML and JavaScript escape user content. Content Security Policy, frame restrictions, and MIME-sniffing protection are present. The extension restricts command senders and configured-server permissions, omits cookies from API requests, refuses API redirects, and reads page URLs only after explicit copy commands.

These checks do not guarantee that every vulnerability has been identified.

## Verification

| Check | Result |
| --- | --- |
| `python3 tests/integration.py` | **156 checks passed**, including installation-key enforcement/removal, setup retry and races, inherited-cookie defaults, canonical URL protection, null-byte passwords, referrer suppression, authorization, CSRF, scoped tokens, and private development routes. |
| `python3 tests/security.py` | **60 checks passed** against Apache's actual filename regex using PCRE and shell clients using a disposable curl stub. Covers private filename variants, required credentials, header injection, HTTPS/loopback policy, and token-free curl arguments. |
| `extensions/chrome/tests/run.cjs` | **98 checks passed**, using the available Node runtime and simulated Chrome APIs. Covers privacy, menus, popup, settings, API workflow, and clipboard behavior. |
| PHP, Python, and Bash syntax | All **17 PHP files** passed lint; Python test files compiled; both shell clients passed `bash -n`. |
| Apache configuration syntax | Installed Apache accepted the root and private-directory `.htaccess` rules in an isolated test configuration: `Syntax OK`. |
| Real HTTP smoke test | **Blocked:** this execution environment rejects listening sockets (`PermissionError: Operation not permitted`). Updated the smoke test for installation keys and private-file regressions, but could not execute its HTTP workflow here. |
| Live Apache/PHP-FPM, browser rendering, MySQL/MariaDB, production TLS | Not exercised. MySQL server/driver behavior and real Chrome integration with the PHP server require deployment-side verification. |

## Deployment and credential follow-up

1. Revoke or replace any formerly embedded client credentials that are still accepted by a live installation. Removing them from current files does not remove copies from Git history. Use a separate scoped API key for each client.
2. Deploy the updated code and Apache rules together. On servers ignoring `.htaccess`, configure equivalent case-insensitive denial rules before exposing configuration, SQLite files, session storage, or the installation key. Private storage and configuration can live outside the document root using `SHORTURL_DATA_DIR` and `SHORTURL_CONFIG`.
3. New installations require the private installation key; installed sites skip setup. Keep a nonempty canonical public `site.base_url`. For existing manually edited configurations with an empty value, set the correct public URL before deployment.
4. Require HTTPS at the web server or trusted reverse proxy and set the canonical public HTTPS URL. Forwarded headers remain untrusted by the application. Configure PHP startup/parse error display off at the hosting level too; application code can suppress diagnostics only after it starts running.
5. Run the real HTTP smoke test and extension live-API test on a machine allowing local sockets; verify actual Apache access restrictions and optional MySQL migration on an isolated deployment. Keep backups outside the document root.

## Reference documentation

- [PHP session security settings](https://www.php.net/manual/en/session.security.ini.php)
- [PHP session cookie parameters and inherited defaults](https://www.php.net/manual/en/function.session-set-cookie-params.php)
- [Apache FilesMatch and configuration sections](https://httpd.apache.org/docs/2.4/mod/core.html#filesmatch)
- [curl options, stdin headers, protocol restrictions, and disabling configuration files](https://curl.se/docs/manpage.html)

Report suspected vulnerabilities privately to the repository maintainer. Exclude live credentials and visitor data from public issue reports.
