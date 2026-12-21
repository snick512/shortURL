<?php
declare(strict_types=1);

namespace ShortURL;

function with_config_lock(callable $callback): mixed
{
    ensure_storage_directory();
    $handle = fopen(storage_path() . '/config.lock', 'c');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        throw new \RuntimeException('Cannot lock configuration.');
    }
    try {
        config(true);
        return $callback();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function update_settings(array $input): array
{
    return with_config_lock(function () use ($input): array {
        $settings = config();
        $allowed = [
            'site' => ['name', 'base_url', 'default_theme'],
            'generation' => ['min_length', 'max_length', 'alphabet', 'prefix', 'allow_custom', 'deduplicate', 'redirect_code'],
            'analytics' => ['enabled', 'store_ip', 'retention_days'],
            'api' => ['requests_per_minute', 'allow_legacy_get'],
            'database' => ['mysql'],
        ];
        foreach ($allowed as $section => $fields) {
            if (isset($input[$section])) {
                if (!is_array($input[$section])) {
                    fail(422, 'invalid_settings', "$section must be an object.");
                }
                foreach ($fields as $field) {
                    if (array_key_exists($field, $input[$section])) {
                        if ($section === 'database') {
                            if (!is_array($input[$section][$field])) {
                                fail(422, 'invalid_settings', 'MySQL settings must be an object.');
                            }
                            foreach (['host', 'port', 'database', 'username', 'password'] as $key) {
                                if (array_key_exists($key, $input[$section][$field])) {
                                    $settings['database']['mysql'][$key] = $input[$section][$field][$key];
                                }
                            }
                        } else {
                            $settings[$section][$field] = $input[$section][$field];
                        }
                    }
                }
            }
        }
        if (isset($input['database']['driver']) && $input['database']['driver'] !== $settings['database']['driver']) {
            fail(422, 'migration_required', 'Use the database import action to switch safely from SQLite to MySQL.');
        }
        if (isset($input['new_password']) && $input['new_password'] !== '') {
            $password = password_field($input, 'new_password');
            $current = password_field($input, 'current_password');
            if (!password_verify($current, config()['admin']['password_hash'])) {
                fail(403, 'incorrect_password', 'The current administrator password is incorrect.');
            }
            if (strlen($password) < 12 || strlen($password) > 72) {
                fail(422, 'weak_password', 'Use a password between 12 and 72 bytes.');
            }
            $settings['admin']['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        if ($settings['site']['base_url'] !== '') {
            $settings['site']['base_url'] = rtrim($settings['site']['base_url'], '/');
        }
        save_config($settings);
        if (isset($input['new_password']) && $input['new_password'] !== '') {
            login_admin();
        }
        return editable_config() + ['csrf_token' => csrf_token()];
    });
}
