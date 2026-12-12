<?php
declare(strict_types=1);

namespace ShortURL;

define('SHORTURL_API', true);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/settings.php';

$method = $_SERVER['REQUEST_METHOD'];
$route = trim(text_field($_GET, 'route', trim($_SERVER['PATH_INFO'] ?? '', '/')), '/');
$parts = $route === '' ? [] : explode('/', $route);
$resource = defined('SHORTURL_CREATE_ENDPOINT') ? 'links' : ($parts[0] ?? text_field($_GET, 'resource', 'stats'));
$item = $parts[1] ?? text_field($_GET, 'id');
if (count($parts) > 2) {
    fail(404, 'endpoint_not_found', 'This API endpoint does not exist.');
}
if ($method === 'OPTIONS') {
    header('Allow: GET, POST, PATCH, DELETE, OPTIONS');
    http_response_code(204);
    exit;
}
if (!in_array($resource, ['links', 'stats', 'settings', 'keys', 'database'], true)) {
    fail(404, 'endpoint_not_found', 'This API endpoint does not exist.');
}
$legacyCreate = defined('SHORTURL_CREATE_ENDPOINT') && $method === 'GET';
if ($legacyCreate && !config()['api']['allow_legacy_get']) {
    header('Allow: POST');
    fail(405, 'legacy_disabled', 'Create links using POST. Legacy GET creation can be enabled in Settings.');
}
if (in_array($resource, ['settings', 'keys', 'database'], true)) {
    require_session_admin();
    $identity = ['type' => 'session', 'id' => 'admin'];
} else {
    $scope = $resource === 'stats' ? 'stats:read' : (($method === 'GET' && !$legacyCreate) ? 'links:read' : 'links:write');
    $identity = authenticate($scope);
}

if ($resource === 'links') {
    if ($item === 'bulk' && $method === 'POST') {
        $input = request_body();
        $items = $input['links'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100) {
            fail(422, 'invalid_batch', 'Supply a links array containing 1–100 objects.');
        }
        $result = write_transaction(db(), function () use ($items): array {
            ensure_database_current();
            $created = [];
            $errors = [];
            foreach ($items as $index => $entry) {
                try {
                    if (!is_array($entry) || array_is_list($entry)) {
                        fail(422, 'validation_error', 'Each link must be an object.');
                    }
                    $created[] = ['index' => $index, 'link' => create_link($entry)];
                } catch (HttpError $e) {
                    $errors[] = ['index' => $index, 'code' => $e->errorCode, 'message' => $e->getMessage()];
                }
            }
            return ['created' => $created, 'errors' => $errors];
        });
        json_response(['success' => true, 'data' => $result]);
    }
    if ($item !== '' && !ctype_digit($item)) {
        fail(404, 'endpoint_not_found', 'Use a numeric link ID or the links/bulk endpoint.');
    }
    if ($method === 'GET' && !$legacyCreate) {
        if ($item !== '') {
            json_response(['success' => true, 'data' => find_link((int)$item)]);
        }
        json_response(['success' => true] + list_links());
    }
    if (($method === 'POST' || $legacyCreate) && $item === '') {
        if ($legacyCreate) {
            header('Deprecation: true');
            if ($identity['type'] === 'session') {
                verify_csrf();
            }
        }
        $input = $legacyCreate ? $_GET : request_body();
        $idempotency = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
        if (strlen($idempotency) > 128 || preg_match('/[^\x21-\x7e]/', $idempotency)) {
            fail(422, 'invalid_idempotency_key', 'Idempotency-Key must be 1–128 visible ASCII characters.');
        }
        $result = write_transaction(db(), function () use ($input, $identity, $idempotency): array {
            ensure_database_current();
            $requestKey = hash('sha256', $identity['type'] . ':' . $identity['id'] . ':' . $idempotency);
            $bodyHash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            if ($idempotency !== '') {
                db()->prepare('DELETE FROM idempotency WHERE created_at < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 86400)]);
                $stmt = db()->prepare('SELECT body_hash, response FROM idempotency WHERE request_key = ?');
                $stmt->execute([$requestKey]);
                if ($previous = $stmt->fetch()) {
                    if (!hash_equals($previous['body_hash'], $bodyHash)) {
                        fail(409, 'idempotency_conflict', 'That Idempotency-Key was already used with a different request body.');
                    }
                    header('Idempotency-Replayed: true');
                    return json_decode($previous['response'], true, 64, JSON_THROW_ON_ERROR);
                }
            }
            $link = create_link($input);
            if ($idempotency !== '') {
                db()->prepare('INSERT INTO idempotency (request_key, body_hash, response, created_at) VALUES (?, ?, ?, ?)')
                    ->execute([$requestKey, $bodyHash, json_encode($link, JSON_THROW_ON_ERROR), now()]);
            }
            return $link;
        });
        header('Location: ' . local_url('api.php?resource=links&id=' . $result['id']));
        json_response(['success' => true, 'data' => $result] + (defined('SHORTURL_CREATE_ENDPOINT') ? $result : []), $result['reused'] ? 200 : 201);
    }
    if (in_array($method, ['PATCH', 'DELETE'], true) && $item !== '') {
        $input = $method === 'PATCH' ? request_body() : [];
        $result = write_transaction(db(), function () use ($method, $item, $input): ?array {
            ensure_database_current();
            if ($method === 'PATCH') {
                return update_link((int)$item, $input);
            }
            find_link((int)$item);
            db()->prepare('DELETE FROM links WHERE id = ?')->execute([(int)$item]);
            return null;
        });
        json_response(['success' => true, 'data' => $result]);
    }
}
if ($resource === 'stats' && $method === 'GET' && $item === '') {
    $data = analytics();
    json_response(['success' => true, 'data' => $data] + $data);
}
if ($resource === 'settings' && $item === '') {
    if ($method === 'GET') {
        json_response(['success' => true, 'data' => editable_config()]);
    }
    if ($method === 'PATCH') {
        json_response(['success' => true, 'data' => update_settings(request_body())]);
    }
}
if ($resource === 'keys') {
    if ($method === 'GET' && $item === '') {
        json_response(['success' => true, 'data' => list_api_keys()]);
    }
    if ($method === 'POST' && $item === '') {
        $body = request_body();
        $data = write_transaction(db(), function () use ($body): array {
            ensure_database_current();
            return create_api_key($body);
        });
        json_response(['success' => true, 'data' => $data], 201);
    }
    if ($method === 'DELETE' && ctype_digit($item)) {
        write_transaction(db(), function () use ($item): void {
            ensure_database_current();
            db()->prepare('DELETE FROM api_keys WHERE id = ?')->execute([(int)$item]);
        });
        json_response(['success' => true, 'data' => null]);
    }
}
if ($resource === 'database' && $method === 'POST' && $item === '') {
    $body = request_body();
    if (text_field($body, 'action') !== 'migrate_mysql') {
        fail(422, 'validation_error', 'The supported database action is migrate_mysql.');
    }
    $counts = with_config_lock(fn(): array => migrate_to_mysql(config()['database']['mysql']));
    json_response(['success' => true, 'data' => ['driver' => 'mysql', 'imported' => $counts]]);
}
header('Allow: GET, POST, PATCH, DELETE');
fail(405, 'method_not_allowed', 'This method is not supported for the requested endpoint.');
