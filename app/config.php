<?php
declare(strict_types=1);

namespace ShortURL;

function config_path(): string
{
    return getenv('SHORTURL_CONFIG') ?: ROOT . '/config.json';
}

function storage_path(): string
{
    return getenv('SHORTURL_DATA_DIR') ?: ROOT . '/storage';
}

function ensure_storage_directory(): void
{
    if (!is_dir(storage_path()) && !mkdir(storage_path(), 0700, true) && !is_dir(storage_path())) {
        throw new \RuntimeException('Cannot create the private data directory.');
    }
}

function config(bool $reload = false): array
{
    static $cached;
    if ($cached !== null && !$reload) {
        return $cached;
    }
    $defaults = json_decode(file_get_contents(ROOT . '/config.example.json'), true, 64, JSON_THROW_ON_ERROR);
    $path = config_path();
    if (is_file($path)) {
        try {
            $saved = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('config.json contains invalid JSON.', 0, $e);
        }
        if (!is_array($saved)) {
            throw new \RuntimeException('config.json must contain an object.');
        }
        $defaults = array_replace_recursive($defaults, $saved);
    }
    validate_config($defaults);
    return $cached = $defaults;
}

function validate_config(array $c): void
{
    foreach (['site', 'generation', 'analytics', 'api', 'database', 'admin'] as $section) {
        if (!isset($c[$section]) || !is_array($c[$section])) {
            fail(422, 'invalid_settings', "$section must be a JSON object.");
        }
    }
    foreach (['site' => ['name', 'base_url', 'default_theme'], 'generation' => ['alphabet', 'prefix'], 'admin' => ['username', 'password_hash']] as $section => $keys) {
        foreach ($keys as $key) {
            if (!isset($c[$section][$key]) || !is_string($c[$section][$key])) {
                fail(422, 'invalid_settings', "$section.$key must be a string.");
            }
        }
    }
    if ($c['site']['name'] === '' || strlen($c['site']['name']) > 80 || !in_array($c['site']['default_theme'], ['dark', 'light'], true)) {
        fail(422, 'invalid_settings', 'Enter a site name (1–80 characters) and a dark or light theme.');
    }
    if ($c['site']['base_url'] !== '') {
        valid_url($c['site']['base_url']);
        $parts = parse_url($c['site']['base_url']);
        if (isset($parts['query']) || isset($parts['fragment']) || str_contains($c['site']['base_url'], '\\') || preg_match('/\.(?:php|json)\/?$/i', $parts['path'] ?? '')) {
            fail(422, 'invalid_settings', 'Base URL must be the installation URL, without a filename, query, or fragment.');
        }
    } elseif ($c['admin']['username'] !== '' || $c['admin']['password_hash'] !== '') {
        fail(422, 'invalid_settings', 'An installed site must have a public base URL.');
    }
    $g = $c['generation'];
    if (!is_int($g['min_length']) || !is_int($g['max_length']) || $g['min_length'] < 3 || $g['max_length'] > 48 || $g['min_length'] > $g['max_length']) {
        fail(422, 'invalid_settings', 'Generated lengths must be 3–48, with minimum no greater than maximum.');
    }
    if (!preg_match('/\A[A-Za-z0-9_-]{2,64}\z/', $g['alphabet']) || count(array_unique(str_split($g['alphabet']))) !== strlen($g['alphabet'])) {
        fail(422, 'invalid_settings', 'Alphabet must contain 2–64 unique letters, digits, hyphens, or underscores.');
    }
    if (!preg_match('/\A[A-Za-z0-9_-]{0,16}\z/', $g['prefix'])) {
        fail(422, 'invalid_settings', 'Prefix may contain up to 16 letters, digits, hyphens, or underscores.');
    }
    foreach (['generation' => ['allow_custom', 'deduplicate'], 'analytics' => ['enabled', 'store_ip'], 'api' => ['allow_legacy_get']] as $section => $keys) {
        foreach ($keys as $key) {
            if (!is_bool($c[$section][$key])) {
                fail(422, 'invalid_settings', "$section.$key must be true or false.");
            }
        }
    }
    if (!in_array($g['redirect_code'], [301, 302, 307, 308], true)) {
        fail(422, 'invalid_settings', 'Redirect status must be 301, 302, 307, or 308.');
    }
    foreach ([[$c['analytics']['retention_days'], 0, 36500], [$c['api']['requests_per_minute'], 1, 10000]] as [$value, $min, $max]) {
        if (!is_int($value) || $value < $min || $value > $max) {
            fail(422, 'invalid_settings', "Numeric settings must be between $min and $max.");
        }
    }
    if (!in_array($c['database']['driver'], ['sqlite', 'mysql'], true) || !is_array($c['database']['mysql'])) {
        fail(422, 'invalid_settings', 'Database driver must be sqlite or mysql.');
    }
    $m = $c['database']['mysql'];
    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!isset($m[$key]) || !is_string($m[$key]) || preg_match('/[;\x00-\x1f]/', $m[$key]) && $key !== 'password') {
            fail(422, 'invalid_settings', "Invalid MySQL $key.");
        }
    }
    if (!preg_match('/\A[a-zA-Z0-9_]+\z/', $m['database']) || !is_int($m['port']) || $m['port'] < 1 || $m['port'] > 65535 || !is_string($c['secret'])) {
        fail(422, 'invalid_settings', 'Invalid database name, port, or application secret.');
    }
}

function save_config(array $settings): void
{
    validate_config($settings);
    $path = config_path();
    $temporary = tempnam(dirname($path), '.shorturl-');
    if ($temporary === false) {
        throw new \RuntimeException('Cannot write configuration directory.');
    }
    try {
        if (file_put_contents($temporary, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
            throw new \RuntimeException('Cannot write configuration.');
        }
        chmod($temporary, 0600);
        if (!rename($temporary, $path)) {
            throw new \RuntimeException('Cannot replace configuration.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
    config(true);
}

function configured(): bool
{
    return config()['admin']['username'] !== '' && config()['admin']['password_hash'] !== '' && config()['secret'] !== '';
}

function require_installation(): void
{
    try {
        if (configured()) {
            return;
        }
    } catch (\Throwable) {
        // The installer explains unreadable or invalid configuration and never
        // replaces it automatically. Keep that recovery page reachable.
    }
    header('Location: ' . request_base_url() . '/install.php', true, 303);
    exit;
}

function editable_config(): array
{
    $c = config();
    unset($c['admin'], $c['secret'], $c['database']['mysql']['password']);
    $c['database']['mysql']['has_password'] = config()['database']['mysql']['password'] !== '';
    return $c;
}
