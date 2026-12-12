<?php
declare(strict_types=1);

namespace ShortURL;

function connect_database(array $settings): \PDO
{
    if ($settings['driver'] === 'mysql') {
        if (!extension_loaded('pdo_mysql')) {
            fail(422, 'mysql_unavailable', 'Install the PDO MySQL extension to use MySQL or MariaDB. SQLite needs no MySQL components.');
        }
        $m = $settings['mysql'];
        $pdo = new \PDO("mysql:host={$m['host']};port={$m['port']};dbname={$m['database']};charset=utf8mb4", $m['username'], $m['password']);
        $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
    } else {
        if (!is_dir(storage_path()) && !mkdir(storage_path(), 0700, true) && !is_dir(storage_path())) {
            throw new \RuntimeException('Cannot create storage directory.');
        }
        $pdo = new \PDO('sqlite:' . storage_path() . '/shorturl.sqlite');
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
    initialize_schema($pdo);
    return $pdo;
}

function db(): \PDO
{
    static $pdo;
    if ($pdo === null) {
        $pdo = connect_database(config()['database']);
        if (config()['database']['driver'] === 'sqlite') {
            import_legacy($pdo);
        }
    }
    return $pdo;
}

function initialize_schema(\PDO $pdo): void
{
    try {
        if ($pdo->query("SELECT value FROM meta WHERE name = 'schema_version'")->fetchColumn() === '1') {
            return;
        }
    } catch (\PDOException) {
        // First connection to a new database.
    }
    $mysql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'BIGINT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $code = $mysql ? 'VARBINARY(64)' : 'VARCHAR(64) COLLATE BINARY';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    foreach ([
        "meta (name VARCHAR(190) PRIMARY KEY, value TEXT NOT NULL)",
        "links (id $id, short $code NOT NULL UNIQUE, url TEXT NOT NULL, title VARCHAR(255) NOT NULL DEFAULT '', is_active INTEGER NOT NULL DEFAULT 1, expires_at VARCHAR(32) NULL, redirect_code INTEGER NOT NULL, created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL)",
        "visits (id $id, link_id BIGINT NULL, short $code NOT NULL, url TEXT NOT NULL, ip VARCHAR(45) NULL, visitor_hash VARCHAR(64) NULL, ua TEXT NULL, referrer TEXT NULL, country VARCHAR(100) NULL, region VARCHAR(200) NULL, city VARCHAR(200) NULL, lat DOUBLE NULL, lon DOUBLE NULL, ts VARCHAR(32) NOT NULL)",
        "api_keys (id $id, name VARCHAR(100) NOT NULL, key_hash VARCHAR(64) NOT NULL UNIQUE, prefix VARCHAR(20) NOT NULL, scopes TEXT NOT NULL, created_at VARCHAR(32) NOT NULL, last_used_at VARCHAR(32) NULL)",
        "rate_limits (bucket VARCHAR(190) PRIMARY KEY, attempts INTEGER NOT NULL, expires_at BIGINT NOT NULL)",
        "idempotency (request_key VARCHAR(64) PRIMARY KEY, body_hash VARCHAR(64) NOT NULL, response TEXT NOT NULL, created_at VARCHAR(32) NOT NULL)",
    ] as $schema) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $schema . $engine);
    }
    foreach ([
        'idx_links_created' => 'links (created_at, id)',
        'idx_visits_link_ts' => 'visits (link_id, ts)',
        'idx_visits_ts' => 'visits (ts)',
        'idx_visits_short' => 'visits (short)',
        'idx_visits_visitor' => 'visits (visitor_hash)',
        'idx_rate_expiry' => 'rate_limits (expires_at)',
    ] as $name => $target) {
        try {
            $pdo->exec('CREATE INDEX ' . ($mysql ? '' : 'IF NOT EXISTS ') . "$name ON $target");
        } catch (\PDOException $e) {
            if (!$mysql || (int)($e->errorInfo[1] ?? 0) !== 1061) {
                throw $e;
            }
        }
    }
    set_meta($pdo, 'schema_version', '1');
}

function get_meta(\PDO $pdo, string $name): ?string
{
    $stmt = $pdo->prepare('SELECT value FROM meta WHERE name = ?');
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

function set_meta(\PDO $pdo, string $name, string $value): void
{
    $sql = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'INSERT INTO meta (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)'
        : 'INSERT INTO meta (name, value) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET value = excluded.value';
    $pdo->prepare($sql)->execute([$name, $value]);
}

function write_transaction(\PDO $pdo, callable $callback): mixed
{
    $pdo->beginTransaction();
    try {
        // Acquire the write lock before any reads, also serializing idempotency and imports.
        $pdo->exec("UPDATE meta SET value = value WHERE name = 'schema_version'");
        $result = $callback();
        $pdo->commit();
        return $result;
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function import_legacy(\PDO $pdo): void
{
    if (get_meta($pdo, 'legacy_import') !== null) {
        return;
    }
    write_transaction($pdo, function () use ($pdo): void {
        if (get_meta($pdo, 'legacy_import') !== null) {
            return;
        }
        $directory = getenv('SHORTURL_LEGACY_DIR') ?: ROOT;
        $counts = ['links' => 0, 'visits' => 0, 'skipped_links' => 0];
        if (is_file($directory . '/urls.json')) {
            $entries = json_decode(file_get_contents($directory . '/urls.json'), true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($entries)) {
                throw new \RuntimeException('Legacy urls.json must contain an object. No legacy data was changed.');
            }
            $insert = $pdo->prepare('INSERT INTO links (short, url, title, is_active, redirect_code, created_at, updated_at) VALUES (?, ?, ?, 1, 302, ?, ?)');
            foreach ($entries as $short => $entry) {
                try {
                    if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', (string)$short) || !is_array($entry) || !is_string($entry['url'] ?? null)) {
                        throw new \InvalidArgumentException();
                    }
                    $url = valid_url($entry['url']);
                } catch (HttpError | \InvalidArgumentException) {
                    $counts['skipped_links']++;
                    continue;
                }
                $created = is_string($entry['created'] ?? null) ? strtotime($entry['created']) : false;
                $stamp = $created === false ? now() : gmdate('Y-m-d\TH:i:s\Z', $created);
                $insert->execute([(string)$short, $url, '', $stamp, $stamp]);
                $counts['links']++;
            }
        }
        if (is_file($directory . '/visits.sqlite')) {
            $legacy = new \PDO('sqlite:' . $directory . '/visits.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $exists = $legacy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'visits'")->fetchColumn();
            if ($exists) {
                $insert = $pdo->prepare('INSERT INTO visits (link_id, short, url, ip, ua, referrer, country, region, city, lat, lon, ts) VALUES ((SELECT id FROM links WHERE short = ?), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach ($legacy->query('SELECT * FROM visits') as $row) {
                    $stamp = strtotime((string)($row['ts'] ?? ''));
                    $insert->execute([
                        $row['short'], $row['short'], $row['url'], $row['ip'] ?? null, $row['ua'] ?? null,
                        $row['referrer'] ?? null, $row['country'] ?? null, $row['region'] ?? null, $row['city'] ?? null,
                        $row['lat'] ?? null, $row['lon'] ?? null, $stamp === false ? now() : gmdate('Y-m-d\TH:i:s\Z', $stamp),
                    ]);
                    $counts['visits']++;
                }
            }
        }
        set_meta($pdo, 'legacy_import', json_encode($counts + ['completed_at' => now()], JSON_THROW_ON_ERROR));
    });
}

function migrate_to_mysql(array $mysql): array
{
    if (config()['database']['driver'] !== 'sqlite') {
        fail(409, 'migration_unavailable', 'Automatic import is available while SQLite is the active database.');
    }
    if (function_exists('set_time_limit')) {
        set_time_limit(0);
    }
    $source = db();
    $target = connect_database(['driver' => 'mysql', 'mysql' => $mysql]);
    $tables = ['links', 'visits', 'api_keys', 'rate_limits', 'idempotency'];
    foreach ($tables as $table) {
        if ((int)$target->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== 0) {
            fail(409, 'database_not_empty', 'Use an empty MySQL database so existing records are never overwritten.');
        }
    }
    // Hold the SQLite write lock through the copy and config switch. Queued SQLite
    // writers retry against MySQL after the switch (see API and redirect entrypoints).
    return write_transaction($source, function () use ($source, $target, $mysql, $tables): array {
        $target->beginTransaction();
        try {
            $counts = [];
            foreach ($tables as $table) {
                $counts[$table] = 0;
                $insert = null;
                foreach ($source->query("SELECT * FROM $table") as $row) {
                    if ($insert === null) {
                        $columns = array_keys($row);
                        $sql = "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
                        $insert = $target->prepare($sql);
                    }
                    $insert->execute(array_values($row));
                    $counts[$table]++;
                }
            }
            foreach ($source->query('SELECT * FROM meta') as $row) {
                set_meta($target, $row['name'], $row['value']);
            }
            $target->commit();
        } catch (\Throwable $e) {
            if ($target->inTransaction()) {
                $target->rollBack();
            }
            throw $e;
        }
        $settings = config(true);
        $settings['database'] = ['driver' => 'mysql', 'mysql' => $mysql];
        save_config($settings);
        return $counts;
    });
}

function ensure_database_current(): void
{
    $active = db()->getAttribute(\PDO::ATTR_DRIVER_NAME);
    if (config(true)['database']['driver'] !== $active) {
        fail(503, 'database_switched', 'The database just switched. Retry this request.');
    }
}
