<?php
declare(strict_types=1);

namespace ShortURL;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/settings.php';
require __DIR__ . '/../app/installer.php';

try {
    $command = $argv[1] ?? 'help';
    if (in_array($command, ['key:create', 'password:reset', 'migrate:mysql', 'cleanup'], true) && !configured()) {
        throw new \RuntimeException('Open install.php to complete installation first.');
    }
    switch ($command) {
        case 'setup:key':
            if (configured()) {
                throw new \RuntimeException('shortURL is already installed.');
            }
            echo installation_key() . "\n";
            break;
        case 'status':
            if (!configured()) {
                echo json_encode(['version' => VERSION, 'configured' => false, 'next_step' => 'Open install.php to install shortURL.'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
                break;
            }
            $pdo = db();
            echo json_encode([
                'version' => VERSION, 'configured' => configured(), 'driver' => config()['database']['driver'],
                'links' => (int)$pdo->query('SELECT COUNT(*) FROM links')->fetchColumn(),
                'visits' => (int)$pdo->query('SELECT COUNT(*) FROM visits')->fetchColumn(),
                'legacy_import' => json_decode(get_meta($pdo, 'legacy_import') ?? 'null', true),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            break;
        case 'key:create':
            $input = ['name' => $argv[2] ?? '', 'scopes' => explode(',', $argv[3] ?? 'links:read,links:write,stats:read')];
            $key = write_transaction(db(), function () use ($input): array {
                ensure_database_current();
                return create_api_key($input);
            });
            echo "Save this token; it will not be shown again:\n" . $key['token'] . "\n";
            break;
        case 'password:reset':
            if (function_exists('stream_isatty') && stream_isatty(STDIN)) {
                fwrite(STDERR, "Enter a new password (12–72 bytes). Input is visible; you may also pipe it on stdin:\n");
            }
            $password = rtrim((string)fgets(STDIN), "\r\n");
            if (strlen($password) < 12 || strlen($password) > 72) {
                throw new \RuntimeException('Password must contain 12–72 bytes.');
            }
            with_config_lock(function () use ($password): void {
                $settings = config();
                $settings['admin']['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                save_config($settings);
            });
            echo "Administrator password updated. Existing sessions will expire.\n";
            break;
        case 'migrate:mysql':
            $counts = with_config_lock(fn(): array => migrate_to_mysql(config()['database']['mysql']));
            echo json_encode(['driver' => 'mysql', 'imported' => $counts], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            break;
        case 'cleanup':
            $days = config()['analytics']['retention_days'];
            if ($days === 0) {
                echo "Retention is unlimited. No clicks removed.\n";
                break;
            }
            $count = write_transaction(db(), function () use ($days): int {
                ensure_database_current();
                $stmt = db()->prepare('DELETE FROM visits WHERE ts < ?');
                $stmt->execute([gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400)]);
                return $stmt->rowCount();
            });
            echo "$count old clicks removed.\n";
            break;
        default:
            echo "shortURL " . VERSION . "\n\n"
                . "php bin/console.php setup:key      # initial installation key\n"
                . "php bin/console.php status\n"
                . "php bin/console.php key:create NAME [links:read,links:write,stats:read]\n"
                . "php bin/console.php password:reset  # reads new password from stdin\n"
                . "php bin/console.php migrate:mysql   # imports and switches using saved settings\n"
                . "php bin/console.php cleanup         # applies configured retention\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
