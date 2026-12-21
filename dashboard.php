<?php
declare(strict_types=1);

namespace ShortURL;

if (PHP_VERSION_ID < 80200) {
    header('Location: install.php', true, 303);
    exit;
}

require __DIR__ . '/app/bootstrap.php';
security_headers();
header('Cache-Control: no-store');
require_installation();
db();
start_session();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf(text_field($_POST, 'csrf'));
        $action = text_field($_POST, 'action');
        if ($action === 'login') {
            rate_limit('login:' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown'), 5, 900);
            $validPassword = password_verify(password_field($_POST, 'password'), config()['admin']['password_hash']);
            if (!hash_equals(config()['admin']['username'], text_field($_POST, 'username')) || !$validPassword) {
                fail(401, 'invalid_login', 'The username or password is incorrect.');
            }
            login_admin();
            web_redirect('dashboard.php');
        }
        if ($action === 'logout') {
            logout_admin();
            web_redirect('dashboard.php');
        }
        fail(400, 'invalid_action', 'This action is unavailable. Refresh the page.');
    } catch (HttpError $e) {
        http_response_code($e->status);
        $error = $e->getMessage();
    }
}
$loggedIn = is_admin();
$showWelcome = $loggedIn && !empty($_SESSION['installation_notice']);
if ($showWelcome) {
    unset($_SESSION['installation_notice']);
}
$view = text_field($_GET, 'view', 'links');
$views = ['links' => 'Links', 'stats' => 'Statistics', 'api' => 'API keys', 'settings' => 'Settings'];
if (!isset($views[$view])) {
    $view = 'links';
}
function icon(string $name): string
{
    return '<svg class="icon" aria-hidden="true"><use href="' . h(local_url('assets/icons.svg#' . $name)) . '"></use></svg>';
}
?>
<!doctype html>
<html lang="en" data-theme="<?= h(config()['site']['default_theme']) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title><?= h(config()['site']['name']) ?> · <?= $loggedIn ? h($views[$view]) : 'Sign in' ?></title>
<link rel="icon" href="<?= h(local_url('assets/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= h(local_url('assets/app.css')) ?>?v=<?= VERSION ?>">
<script src="<?= h(local_url('assets/app.js')) ?>?v=<?= VERSION ?>" defer></script>
</head>
<body data-api="<?= h(local_url('api.php')) ?>" data-base="<?= h(base_url()) ?>" data-view="<?= h($view) ?>" data-authenticated="<?= $loggedIn ? 'true' : 'false' ?>">
<a class="skip-link" href="#main">Skip to content</a>
<?php if (!$loggedIn): ?>
<div class="auth-shell">
    <div class="auth-top"><a class="brand" href="<?= h(local_url()) ?>"><span class="brand-mark">↗</span><?= h(config()['site']['name']) ?><span class="brand-dot">.</span></a><button class="icon-button theme-toggle" type="button" aria-label="Switch color theme"><?= icon('sun') ?></button></div>
    <main id="main" class="auth-card">
        <h1>Sign in</h1>
        <p class="muted">Manage your short links, statistics, and settings.</p>
        <?php if ($error): ?><div class="notice error" role="alert"><?= h($error) ?></div><?php endif; ?>
        <form method="post" class="stack">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="login">
            <label>Username<input name="username" autocomplete="username" required maxlength="64" value="<?= h(is_string($_POST['username'] ?? null) ? $_POST['username'] : '') ?>" autofocus></label>
            <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
            <button class="button primary full" type="submit">Sign in <?= icon('arrow') ?></button>
        </form>
        <p class="auth-foot">Your administrator account was created during installation.</p>
    </main>
    <div class="auth-bottom">shortURL <?= VERSION ?> <span>PHP + SQLite</span></div>
</div>
<?php else: ?>
<div class="app-shell">
<aside class="sidebar">
    <a class="brand" href="<?= h(local_url('dashboard.php')) ?>"><span class="brand-mark">↗</span><?= h(config()['site']['name']) ?><span class="brand-dot">.</span></a>
    <div class="workspace-label">ADMINISTRATION</div>
    <nav aria-label="Main navigation">
        <?php foreach ($views as $key => $label): ?><a class="nav-link <?= $view === $key ? 'active' : '' ?>" href="?view=<?= $key ?>" data-view-link="<?= $key ?>" <?= $view === $key ? 'aria-current="page"' : '' ?>><?= icon(['links' => 'link', 'stats' => 'chart', 'api' => 'code', 'settings' => 'settings'][$key]) ?><span><?= h($label) ?></span><?= $key === 'links' ? '<span class="nav-count" id="nav-count">—</span>' : '' ?></a><?php endforeach; ?>
    </nav>
    <div class="sidebar-bottom simplified-footer"><span class="storage-badge"><span class="live-dot"></span><span id="storage-label"><?= h(strtoupper(config()['database']['driver'])) ?> CONNECTED</span></span><span class="muted small">shortURL v<?= VERSION ?></span></div>
</aside>
<div class="main-shell">
    <header class="topbar"><div class="breadcrumb">Workspace <span>/</span> <strong id="breadcrumb"><?= h($views[$view]) ?></strong></div><div class="topbar-actions"><span class="domain-label"><?= h(parse_url(base_url(), PHP_URL_HOST)) ?></span><button class="icon-button theme-toggle" type="button" aria-label="Switch color theme"><?= icon('sun') ?></button><span class="avatar" aria-hidden="true"><?= h(strtoupper(substr(config()['admin']['username'], 0, 1))) ?></span><form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="action" value="logout"><button type="submit" class="text-button">Sign out</button></form></div></header>
    <main id="main" class="main-content">
        <noscript><div class="notice error">Enable JavaScript to manage links. The authenticated API is also available.</div></noscript>
        <?php if ($showWelcome): ?><div class="notice" role="status"><strong>Setup complete.</strong> Create a short link below, or manage your existing links.</div><?php endif; ?>
        <div id="toast" class="notice" role="status" aria-live="polite" hidden></div>
        <section id="view-links" class="view" <?= $view !== 'links' ? 'hidden' : '' ?> aria-labelledby="links-title">
            <div class="page-heading"><div><h1 id="links-title">Links</h1><p class="muted">Create a short link or manage your existing destinations.</p></div><button class="button secondary" id="open-bulk" type="button"><?= icon('layers') ?> Bulk create</button></div>
            <div class="metrics links-overview" id="link-metrics" aria-label="Link overview">
                <article class="metric"><div class="metric-label">LINKS <?= icon('link') ?></div><strong data-metric="links">—</strong></article>
                <article class="metric"><div class="metric-label">ACTIVE <span class="live-dot"></span></div><strong data-metric="active_links">—</strong></article>
                <article class="metric"><div class="metric-label">CLICKS · 30 DAYS <?= icon('chart') ?></div><strong data-metric="total_clicks">—</strong></article>
            </div>
            <div class="card creator"><div class="card-heading"><div class="section-title"><span class="section-icon"><?= icon('plus') ?></span><h2>Create a short link</h2></div><span class="small muted">Paste a destination to get started.</span></div>
                <form id="create-form" class="stack"><div class="create-row"><label class="grow">Destination URL<input type="url" name="url" placeholder="https://example.com/your-page" required maxlength="8192"></label><button class="button primary" type="submit">Shorten link <?= icon('arrow') ?></button></div><details class="create-details"><summary>Custom name, title, or expiry</summary><div class="create-options"><label>Custom short name <span class="optional">optional</span><div class="input-prefix"><span>/</span><input name="short" placeholder="your-name" maxlength="64" pattern="[A-Za-z0-9_\-]+"></div></label><label>Title <span class="optional">optional</span><input name="title" placeholder="A name to remember" maxlength="255"></label><label>Expires at <span class="optional">UTC · optional</span><input type="datetime-local" name="expires_at"></label></div></details></form>
                <div id="created-result" class="created-result" hidden><div><span class="eyebrow">READY TO SHARE</span><a id="created-url" target="_blank" rel="noopener noreferrer"></a></div><button type="button" class="button secondary" id="copy-created"><?= icon('copy') ?> Copy link</button></div>
            </div>
            <div class="card links-card"><div class="card-heading"><h2>Link library <span class="count-badge" id="link-count">0</span></h2><span class="muted small" id="library-note">Search, edit, or copy a link.</span></div><form id="search-form" class="toolbar" role="search"><label class="search-field"><span class="sr-only">Search links</span><?= icon('search') ?><input id="search" type="search" placeholder="Search short names, destinations, titles…"></label><label class="filter-label"><span class="sr-only">Filter by status</span><select id="status-filter"><option value="all">All statuses</option><option value="active">Active</option><option value="disabled">Disabled</option><option value="expired">Expired</option></select></label><label class="filter-label"><span class="sr-only">Sort links</span><select id="sort-filter"><option value="newest">Newest first</option><option value="oldest">Oldest first</option><option value="clicks">Most clicks</option><option value="short">Short name</option></select></label><button class="button secondary" type="submit">Search</button></form>
                <div class="table-wrap"><table><thead><tr><th scope="col">SHORT LINK</th><th scope="col">DESTINATION</th><th scope="col">STATUS</th><th scope="col" class="numeric">CLICKS</th><th scope="col">CREATED</th><th scope="col" class="actions-heading">ACTIONS</th></tr></thead><tbody id="links-body"><tr><td colspan="6" class="empty">Loading your links…</td></tr></tbody></table></div><div class="pagination"><span id="page-info" class="muted small"></span><div><button class="button small-button secondary" id="prev-page" type="button">Previous</button><button class="button small-button secondary" id="next-page" type="button">Next <?= icon('arrow') ?></button></div></div>
            </div>
            <div class="page-foot"><span>All dates are shown in UTC.</span><a href="?view=api" data-view-link="api">Manage API keys <?= icon('arrow') ?></a></div>
        </section>
        <section id="view-stats" class="view" <?= $view !== 'stats' ? 'hidden' : '' ?> aria-labelledby="stats-title">
            <div class="page-heading"><div><h1 id="stats-title">Statistics</h1><p class="muted" id="stats-subtitle">Clicks and recent activity for your short links.</p></div><div class="heading-actions"><button type="button" class="button secondary" id="clear-stats-filter" hidden>All links</button><label><span class="sr-only">Analytics date range</span><select id="stats-days"><option value="7">Last 7 days</option><option value="30" selected>Last 30 days</option><option value="90">Last 90 days</option><option value="365">Last 365 days</option></select></label></div></div>
            <div class="metrics"><article class="metric"><div class="metric-label">CLICKS IN PERIOD <?= icon('chart') ?></div><strong id="stats-clicks">—</strong><span class="metric-foot">Successful redirects</span></article><article class="metric"><div class="metric-label">UNIQUE VISITORS <?= icon('users') ?></div><strong id="stats-unique">—</strong><span class="metric-foot">Estimated by anonymous identifier</span></article><article class="metric"><div class="metric-label">CLICKS TODAY <?= icon('arrow') ?></div><strong id="stats-today">—</strong><span class="metric-foot">Since midnight UTC</span></article><article class="metric"><div class="metric-label">TRACKING STATUS <span class="live-dot"></span></div><strong class="metric-word" id="tracking-status">—</strong><span class="metric-foot">Configured in Settings</span></article></div>
            <div class="card"><div class="card-heading"><h2>Clicks over time</h2><span class="small muted">UTC</span></div><div id="chart" class="chart" role="img" aria-label="Clicks by day"></div><details class="chart-data"><summary>View daily data</summary><div class="table-wrap"><table><thead><tr><th scope="col">Date (UTC)</th><th scope="col">Clicks</th></tr></thead><tbody id="daily-body"></tbody></table></div></details></div>
            <div class="stats-grid"><div class="card"><div class="card-heading"><h2>Top links</h2><?= icon('link') ?></div><div id="top-links" class="rank-list"></div></div><div class="card"><div class="card-heading"><h2>Referring sites</h2><?= icon('arrow') ?></div><div id="top-referrers" class="rank-list"></div></div><div class="card"><div class="card-heading"><h2>Countries</h2><?= icon('users') ?></div><div id="top-countries" class="rank-list"></div><p class="card-note">Country data is available for imported visits. New clicks are tracked locally without an external geolocation service.</p></div></div>
            <div class="card"><div class="card-heading"><h2>Recent clicks</h2><span class="small muted">Latest 50 in this period</span></div><div class="table-wrap"><table><thead><tr><th scope="col">TIME · UTC</th><th scope="col">LINK</th><th scope="col">REFERRER</th><th scope="col">COUNTRY</th><th scope="col">IP</th></tr></thead><tbody id="recent-body"></tbody></table></div></div>
        </section>
        <section id="view-api" class="view" <?= $view !== 'api' ? 'hidden' : '' ?> aria-labelledby="api-title">
            <div class="page-heading"><div><h1 id="api-title">API keys</h1><p class="muted">Connect a script or application with its own access key.</p></div><span class="version-pill">API v1</span></div>
            <div class="card"><div class="card-heading"><h2>API keys</h2><span class="small muted">Keys are shown once. Permissions stay in your control.</span></div><form id="key-form" class="key-form"><label class="grow">Key name<input name="name" placeholder="e.g. Desktop shortcut" maxlength="100" required></label><fieldset class="scope-fields"><legend>Permissions</legend><label><input type="checkbox" name="scopes" value="links:read" checked> Read links</label><label><input type="checkbox" name="scopes" value="links:write" checked> Manage links</label><label><input type="checkbox" name="scopes" value="stats:read" checked> Read stats</label></fieldset><button type="submit" class="button primary"><?= icon('plus') ?> Create key</button></form><div id="new-key-result" class="key-result" hidden><strong>Save this key now. It will not be shown again.</strong><div class="copy-row"><input id="new-key-token" readonly aria-label="New API key"><button type="button" class="button secondary" id="copy-key">Copy key</button></div></div><div class="table-wrap"><table><thead><tr><th scope="col">NAME</th><th scope="col">KEY PREFIX</th><th scope="col">PERMISSIONS</th><th scope="col">LAST USED · UTC</th><th scope="col">ACTION</th></tr></thead><tbody id="keys-body"></tbody></table></div></div>
            <details class="advanced-panel api-guide"><summary>API guide and examples</summary><div class="docs-grid"><div class="card docs"><p class="eyebrow">01 / AUTHENTICATE</p><h2>One key. A clear workflow.</h2><p>Send a Bearer token with each request. Create links with POST; retrieve with GET; change with PATCH; remove with DELETE.</p><pre><code>Authorization: Bearer YOUR_API_KEY
Content-Type: application/json</code></pre><p>Use <code>Idempotency-Key</code> when creating a link to safely retry a request for 24 hours. Keys have a configurable per-minute request limit. A 429 response includes <code>Retry-After</code>.</p><p>The dashboard uses a session and CSRF token. API keys cannot change settings or manage other keys.</p></div><div class="card docs"><p class="eyebrow">02 / CREATE A LINK</p><h2>From long to short.</h2><pre><code id="api-example"></code></pre><p><code>short</code>, <code>title</code>, <code>expires_at</code>, <code>is_active</code>, and <code>redirect_code</code> are optional. Dates use ISO 8601 with a timezone.</p><p>Successful results contain <code>success: true</code> and <code>data</code>. Errors contain <code>error.code</code> and <code>error.message</code>.</p></div></div>
            <div class="card"><div class="card-heading"><h2>Endpoints</h2><span class="small muted">Pretty routes and query routes both work.</span></div><div class="table-wrap"><table><thead><tr><th scope="col">METHOD</th><th scope="col">ENDPOINT</th><th scope="col">PURPOSE</th></tr></thead><tbody><tr><td><span class="method">POST</span></td><td><code>/api/v1/links</code></td><td>Create a short link</td></tr><tr><td><span class="method">GET</span></td><td><code>/api/v1/links?q=example&amp;page=1</code></td><td>Search and paginate links</td></tr><tr><td><span class="method">GET / PATCH / DELETE</span></td><td><code>/api/v1/links/{id}</code></td><td>Read, update, or delete a link</td></tr><tr><td><span class="method">POST</span></td><td><code>/api/v1/links/bulk</code></td><td>Create up to 100 links; results include per-item errors</td></tr><tr><td><span class="method">GET</span></td><td><code>/api/v1/stats?days=30&amp;link_id=1</code></td><td>Overall or individual link analytics</td></tr></tbody></table></div><p class="card-note">Without URL rewriting, use <code>api.php?resource=links&amp;id=1</code> or <code>api.php?route=links/bulk</code>. The creation alias <code>url.php</code> accepts POST too.</p></div>
            </details>
        </section>
        <section id="view-settings" class="view" <?= $view !== 'settings' ? 'hidden' : '' ?> aria-labelledby="settings-title">
            <div class="page-heading"><div><h1 id="settings-title">Settings</h1><p class="muted">Set how new links are created and tracked.</p></div></div>
            <form id="settings-form" class="stack">
                <div class="card settings-card"><div class="settings-intro"><span class="section-icon"><?= icon('settings') ?></span><h2>Workspace</h2><p>Set the identity and public address of your short links.</p></div><div class="settings-fields"><label>Site name<input name="site.name" required maxlength="80"></label><label>Public base URL<input name="site.base_url" type="url" required><span class="field-hint">Include the installation path if hosted in a subdirectory.</span></label><label>Default color theme<select name="site.default_theme"><option value="dark">Dark</option><option value="light">Light</option></select></label></div></div>
                <div class="card settings-card"><div class="settings-intro"><span class="section-icon purple"><?= icon('link') ?></span><h2>URL generation</h2><p>Control exactly how new short names are created.</p><div class="generation-preview"><span class="small muted">EXAMPLE SHORT NAME</span><code id="generation-preview">/abc123</code></div></div><div class="settings-fields"><div class="form-row"><label>Minimum random length<input name="generation.min_length" type="number" min="3" max="48" required></label><label>Maximum random length<input name="generation.max_length" type="number" min="3" max="48" required></label></div><label>Character alphabet<input name="generation.alphabet" required minlength="2" maxlength="64" spellcheck="false"><span class="field-hint">Unique letters, numbers, hyphens, or underscores. Remove look-alike characters if preferred.</span></label><label>Prefix<input name="generation.prefix" maxlength="16" placeholder="e.g. go-"><span class="field-hint">Added before the random characters. Does not count toward random length.</span></label><label>Default redirect code<select name="generation.redirect_code"><option value="302">302 · Temporary</option><option value="307">307 · Temporary, preserve method</option><option value="301">301 · Permanent</option><option value="308">308 · Permanent, preserve method</option></select></label><label class="check-label"><input type="checkbox" name="generation.allow_custom"><span>Allow custom short names<small>Applies to new links created in the dashboard and API.</small></span></label><label class="check-label"><input type="checkbox" name="generation.deduplicate"><span>Reuse existing destinations<small>Return an active, unexpired link for an identical URL when no custom name is given.</small></span></label></div></div>
                <div class="card settings-card"><div class="settings-intro"><span class="section-icon blue"><?= icon('chart') ?></span><h2>Analytics & API</h2><p>Local click tracking. No external tracking service required.</p></div><div class="settings-fields"><label class="check-label"><input type="checkbox" name="analytics.enabled"><span>Track clicks<small>Store successful GET redirects and anonymous visitor estimates.</small></span></label><label class="check-label"><input type="checkbox" name="analytics.store_ip"><span>Store visitor IP addresses<small>Off by default. Forwarded IP headers are never trusted.</small></span></label><label>Retain click history for days<input name="analytics.retention_days" type="number" min="0" max="36500" required><span class="field-hint">0 keeps all history. When enabled, older clicks are removed on the next tracked visit.</span></label><label>API requests per key per minute<input name="api.requests_per_minute" type="number" min="1" max="10000" required></label><label class="check-label"><input type="checkbox" name="api.allow_legacy_get"><span>Enable legacy GET creation and query-string keys<small>For older clients using url.php?key=…&amp;url=…. Header authentication and POST are recommended.</small></span></label></div></div>
                <details class="advanced-panel"><summary>Optional database migration</summary><div class="card settings-card"><div class="settings-intro"><span class="section-icon purple"><?= icon('database') ?></span><h2>Database</h2><p>Links, visits, and API keys live in SQLite by default. Website configuration stays in JSON.</p><span class="version-pill" id="database-mode">SQLite</span></div><div class="settings-fields"><p class="muted small">Optional MySQL / MariaDB import. Save connection details, then import into an empty database. The active database switches after the copy succeeds; the SQLite source is retained.</p><div class="form-row"><label>Host<input name="database.mysql.host" required></label><label>Port<input name="database.mysql.port" type="number" min="1" max="65535" required></label></div><label>Database name<input name="database.mysql.database" required pattern="[A-Za-z0-9_]+"></label><div class="form-row"><label>Username<input name="database.mysql.username" autocomplete="off"></label><label>New database password<input name="database.mysql.password" type="password" autocomplete="new-password" placeholder="Leave blank to keep saved password"></label></div><button type="button" class="button secondary" id="migrate-mysql"><?= icon('database') ?> Import SQLite & switch to MySQL</button><span class="field-hint">The optional PDO MySQL extension and a pre-created empty database are required.</span></div></div></details>
                <details class="advanced-panel"><summary>Change administrator password</summary><div class="card settings-card"><div class="settings-intro"><span class="section-icon orange"><?= icon('key') ?></span><h2>Administrator</h2><p>Change your password. Other signed-in sessions expire after the change.</p></div><div class="settings-fields"><label>Current password<input type="password" name="current_password" autocomplete="current-password"></label><label>New password<input type="password" name="new_password" autocomplete="new-password" minlength="12"><span class="field-hint">At least 12 characters. Leave both fields blank to keep your password.</span></label></div></div></details>
                <div class="settings-save"><span class="muted small">Changes apply to new links unless you edit an existing link.</span><button type="submit" class="button primary">Save settings <?= icon('arrow') ?></button></div>
            </form>
        </section>
    </main>
</div>
</div>
<dialog id="edit-dialog" aria-labelledby="edit-title"><form id="edit-form" class="stack"><div class="dialog-heading"><h2 id="edit-title">Edit link</h2><button type="button" class="icon-button" data-close-dialog aria-label="Close edit dialog"><?= icon('close') ?></button></div><p id="edit-short" class="mono accent"></p><input type="hidden" name="id"><label>Destination URL<input type="url" name="url" required maxlength="8192"></label><label>Title<input name="title" maxlength="255"></label><div class="form-row"><label>Expires at · UTC<input type="datetime-local" name="expires_at"></label><label>Redirect code<select name="redirect_code"><option value="302">302 · Temporary</option><option value="307">307 · Temporary</option><option value="301">301 · Permanent</option><option value="308">308 · Permanent</option></select></label></div><label class="check-label"><input type="checkbox" name="is_active"> Link enabled</label><p id="edit-error" class="form-error" role="alert" hidden></p><div class="dialog-actions"><button type="button" class="button secondary" data-close-dialog>Cancel</button><button type="submit" class="button primary">Save link</button></div></form></dialog>
<dialog id="bulk-dialog" aria-labelledby="bulk-title"><form id="bulk-form" class="stack"><div class="dialog-heading"><h2 id="bulk-title">Create links in bulk</h2><button type="button" class="icon-button" data-close-dialog aria-label="Close bulk creation dialog"><?= icon('close') ?></button></div><p class="muted">Paste one destination URL per line, up to 100. Short names follow your generation settings.</p><label>Destination URLs<textarea name="urls" rows="8" required placeholder="https://example.com/first&#10;https://example.com/second"></textarea></label><div id="bulk-results" class="bulk-results" role="status" hidden></div><div class="dialog-actions"><button type="button" class="button secondary" data-close-dialog>Close</button><button type="submit" class="button primary">Create links <?= icon('arrow') ?></button></div></form></dialog>
<dialog id="confirm-dialog" aria-labelledby="confirm-title"><div class="stack"><h2 id="confirm-title">Confirm action</h2><p id="confirm-message" class="muted"></p><div class="dialog-actions"><button class="button secondary" type="button" id="confirm-cancel">Cancel</button><button class="button danger" type="button" id="confirm-accept">Confirm</button></div></div></dialog>
<?php endif; ?>
</body>
</html>
