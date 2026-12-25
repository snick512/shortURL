<?php
declare(strict_types=1);

namespace ShortURL;

function session_cookie_options(): array
{
    $path = parse_url(base_url(), PHP_URL_PATH) ?: '/';
    return [
        'domain' => '',
        'path' => rtrim($path, '/') . '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)parse_url(base_url(), PHP_URL_SCHEME)) === 'https',
        'httponly' => true,
        'samesite' => 'Strict',
    ];
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    $directory = storage_path() . '/sessions';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new \RuntimeException('Cannot create the private session directory.');
    }
    session_save_path($directory);
    session_name('shorturl_session');
    // Override hosting defaults too: a shared parent-domain cookie would expose
    // administrator sessions to sibling sites, and a lifetime would persist them.
    session_set_cookie_params(['lifetime' => 0] + session_cookie_options());
    if (!session_start()) {
        throw new \RuntimeException('Cannot start the administrator session.');
    }
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function csrf_token(): string
{
    start_session();
    return $_SESSION['csrf'];
}

function verify_csrf(?string $submitted = null): void
{
    start_session();
    $submitted ??= $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf'], $submitted)) {
        fail(403, 'csrf_failed', 'The session token is missing or expired. Refresh this page and try again.');
    }
}

function is_admin(): bool
{
    start_session();
    return configured()
        && isset($_SESSION['admin'], $_SESSION['fingerprint'], $_SESSION['last_seen'])
        && $_SESSION['admin'] === config()['admin']['username']
        && hash_equals(hash('sha256', config()['admin']['password_hash']), $_SESSION['fingerprint'])
        && $_SESSION['last_seen'] > time() - 43200;
}

function login_admin(): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['admin'] = config()['admin']['username'];
    $_SESSION['fingerprint'] = hash('sha256', config()['admin']['password_hash']);
    $_SESSION['last_seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    // Setup may have established the canonical HTTPS URL behind a proxy after
    // this request's session began. Reissue using the saved URL's cookie flags.
    setcookie(session_name(), session_id(), session_cookie_options());
}

function logout_admin(): void
{
    start_session();
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'domain' => '', 'path' => $params['path'], 'secure' => $params['secure'], 'httponly' => true, 'samesite' => 'Strict']);
    session_destroy();
}

function rate_limit(string $bucket, int $limit, int $window): void
{
    $expires = (int)(floor(time() / $window) * $window + $window);
    $bucket = $bucket . ':' . $expires;
    $pdo = db();
    ensure_database_current();
    $sql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INSERT INTO rate_limits (bucket, attempts, expires_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE attempts = attempts + 1'
        : 'INSERT INTO rate_limits (bucket, attempts, expires_at) VALUES (?, 1, ?) ON CONFLICT(bucket) DO UPDATE SET attempts = attempts + 1';
    $pdo->prepare($sql)->execute([$bucket, $expires]);
    $stmt = $pdo->prepare('SELECT attempts FROM rate_limits WHERE bucket = ?');
    $stmt->execute([$bucket]);
    $attempts = (int)$stmt->fetchColumn();
    $stmt->closeCursor();
    if ($attempts > $limit) {
        header('Retry-After: ' . max(1, $expires - time()));
        fail(429, 'rate_limited', 'Too many requests. Try again after the Retry-After interval.');
    }
    $pdo->prepare('DELETE FROM rate_limits WHERE expires_at < ?')->execute([time()]);
}

function require_session_admin(): void
{
    if (!is_admin()) {
        fail(401, 'authentication_required', 'Sign in to the administrator dashboard.');
    }
    $_SESSION['last_seen'] = time();
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        verify_csrf();
    }
}

function authenticate(string $scope): array
{
    if (!configured()) {
        fail(503, 'setup_required', 'Complete installation at install.php first.');
    }
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $token = '';
    if (preg_match('/\ABearer\s+(\S+)\z/i', $authorization, $match)) {
        $token = $match[1];
    } elseif (isset($_SERVER['HTTP_X_API_KEY'])) {
        $token = $_SERVER['HTTP_X_API_KEY'];
    } elseif (config()['api']['allow_legacy_get']) {
        $token = text_field($_GET, 'key');
    }
    if ($token === '' && isset($_COOKIE['shorturl_session']) && is_admin()) {
        require_session_admin();
        return ['type' => 'session', 'id' => 'admin'];
    }
    if ($token === '') {
        header('WWW-Authenticate: Bearer realm="shortURL"');
        fail(401, 'authentication_required', 'Send Authorization: Bearer YOUR_API_KEY.');
    }
    $stmt = db()->prepare('SELECT * FROM api_keys WHERE key_hash = ?');
    $stmt->execute([hash('sha256', $token)]);
    $key = $stmt->fetch();
    $stmt->closeCursor();
    if (!$key) {
        fail(401, 'invalid_api_key', 'The API key is invalid or has been revoked.');
    }
    if (!in_array($scope, json_decode($key['scopes'], true, 16, JSON_THROW_ON_ERROR), true)) {
        fail(403, 'insufficient_scope', 'This API key does not have the ' . $scope . ' permission.');
    }
    rate_limit('api:' . $key['id'], config()['api']['requests_per_minute'], 60);
    db()->prepare('UPDATE api_keys SET last_used_at = ? WHERE id = ?')->execute([now(), $key['id']]);
    return ['type' => 'key', 'id' => (int)$key['id']];
}

function list_api_keys(): array
{
    $rows = db()->query('SELECT id, name, prefix, scopes, created_at, last_used_at FROM api_keys ORDER BY id DESC')->fetchAll();
    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['scopes'] = json_decode($row['scopes'], true, 16, JSON_THROW_ON_ERROR);
    }
    return $rows;
}

function create_api_key(array $input): array
{
    $name = text_field($input, 'name');
    $scopes = $input['scopes'] ?? [];
    if ($name === '' || strlen($name) > 100) {
        fail(422, 'validation_error', 'Give the key a name of 1–100 bytes.');
    }
    if (!is_array($scopes) || !array_is_list($scopes) || $scopes === [] || count(array_filter($scopes, 'is_string')) !== count($scopes) || array_diff($scopes, ['links:read', 'links:write', 'stats:read'])) {
        fail(422, 'validation_error', 'Choose one or more valid API permissions.');
    }
    $token = 'su_' . bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO api_keys (name, key_hash, prefix, scopes, created_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$name, hash('sha256', $token), substr($token, 0, 12), json_encode(array_values(array_unique($scopes)), JSON_THROW_ON_ERROR), now()]);
    return ['id' => (int)db()->lastInsertId(), 'name' => $name, 'token' => $token, 'scopes' => $scopes];
}
