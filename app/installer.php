<?php
declare(strict_types=1);

namespace ShortURL;

/** The initial administrator must prove access to the server, not just the form. */
function installation_key(): string
{
    return with_config_lock(function (): string {
        if (configured()) {
            fail(409, 'already_installed', 'shortURL is already installed. Open the dashboard to sign in.');
        }
        $path = storage_path() . '/setup-key';
        if (!file_exists($path)) {
            $key = bin2hex(random_bytes(32));
            if (file_put_contents($path, $key . "\n") === false || !chmod($path, 0600)) {
                throw new \RuntimeException('Cannot create the private installation key.');
            }
        }
        $key = trim((string)file_get_contents($path));
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new \RuntimeException('The private installation key is unreadable or invalid.');
        }
        return $key;
    });
}

/** Check directory permissions without creating the link database. */
function writable_directory(string $path): bool
{
    while (!file_exists($path)) {
        $parent = dirname($path);
        if ($parent === $path) {
            return false;
        }
        $path = $parent;
    }
    return is_dir($path) && is_writable($path);
}

function installation_checks(?string $configIssue): array
{
    $configWritable = is_dir(dirname(config_path())) && is_writable(dirname(config_path()))
        && (!file_exists(config_path()) || is_file(config_path()) && is_writable(config_path()));
    $dataWritable = writable_directory(storage_path()) && writable_directory(storage_path() . '/sessions');
    return [
        ['label' => 'PHP 8.2 or newer', 'ready' => PHP_VERSION_ID >= 80200, 'help' => 'Select PHP 8.2 or newer in your hosting control panel.'],
        ['label' => 'SQLite support', 'ready' => class_exists(\PDO::class) && extension_loaded('pdo_sqlite'), 'help' => 'Enable the PHP PDO and PDO SQLite extensions.'],
        ['label' => 'JSON and sessions', 'ready' => extension_loaded('json') && function_exists('session_start'), 'help' => 'Enable PHP JSON and session support.'],
        ['label' => 'Configuration is readable', 'ready' => $configIssue === null, 'help' => $configIssue ?? 'The settings template is ready.'],
        ['label' => 'Configuration folder is writable', 'ready' => $configWritable, 'help' => 'Allow the PHP service account to create and replace config.json in its configuration folder.'],
        ['label' => 'Private data folder is writable', 'ready' => $dataWritable, 'help' => 'Allow the PHP service account to write to the data folder and its sessions subfolder.'],
    ];
}

function install_shorturl(array $input): void
{
    $submitted = text_field($input, 'setup_key');
    if (!hash_equals(installation_key(), $submitted)) {
        fail(403, 'invalid_setup_key', 'Enter the installation key from your server. Run php bin/console.php setup:key or read storage/setup-key using your hosting file manager.');
    }
    $name = text_field($input, 'site_name', 'shortURL');
    $base = rtrim(text_field($input, 'base_url'), '/');
    $username = text_field($input, 'username');
    $password = password_field($input, 'password');
    $theme = text_field($input, 'default_theme', 'dark');
    if (!preg_match('/\A[A-Za-z0-9_.-]{3,64}\z/', $username)) {
        fail(422, 'invalid_username', 'Use 3–64 letters, numbers, dots, hyphens, or underscores for your username.');
    }
    if (strlen($password) < 12 || strlen($password) > 72) {
        fail(422, 'weak_password', 'Use a password between 12 and 72 bytes.');
    }
    if ($password !== password_field($input, 'password_confirm')) {
        fail(422, 'password_mismatch', 'The passwords do not match.');
    }
    if ($base === '') {
        fail(422, 'invalid_url', 'Enter the public address of your shortURL installation.');
    }
    // Validate before creating any database or changing configuration.
    $settings = config();
    $settings['site'] = ['name' => $name, 'base_url' => $base, 'default_theme' => $theme];
    $settings['database']['driver'] = 'sqlite';
    validate_config($settings);

    with_config_lock(function () use ($name, $base, $username, $password, $theme): void {
        // Another installer request may have finished while this one waited.
        if (configured()) {
            fail(409, 'already_installed', 'shortURL is already installed. Open the dashboard to sign in.');
        }
        $settings = config();
        $settings['site'] = ['name' => $name, 'base_url' => $base, 'default_theme' => $theme];
        $settings['database']['driver'] = 'sqlite';
        $settings['admin'] = ['username' => $username, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)];
        $settings['secret'] = bin2hex(random_bytes(32));
        // Prepare storage and complete any legacy import before publishing the
        // configuration that enables redirects, API access, and administrator login.
        $pdo = connect_database($settings['database']);
        import_legacy($pdo);
        save_config($settings);
        if (!@unlink(storage_path() . '/setup-key')) {
            error_log('shortURL: could not remove the installation key; the completed installer is locked.');
        }
    });
}
