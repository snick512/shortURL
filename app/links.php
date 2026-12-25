<?php
declare(strict_types=1);

namespace ShortURL;

function validate_short(string $short): void
{
    if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $short)) {
        fail(422, 'invalid_short', 'Short names must contain 1–64 letters, digits, hyphens, or underscores.');
    }
    $reserved = ['api', 'v1', 'app', 'assets', 'bin', 'storage', 'tests', 'extensions', 'backups', 'config', 'setup', 'install', 'login', 'logout', 'dashboard', 'index', 'url', 'router', 'favicon', 'robots'];
    if (in_array(strtolower($short), $reserved, true) || file_exists(ROOT . '/' . $short)) {
        fail(422, 'reserved_short', 'That short name is reserved. Choose another.');
    }
}

function generate_short(): string
{
    $g = config()['generation'];
    $length = random_int($g['min_length'], $g['max_length']);
    $short = $g['prefix'];
    for ($i = 0; $i < $length; $i++) {
        $short .= $g['alphabet'][random_int(0, strlen($g['alphabet']) - 1)];
    }
    return $short;
}

function link_fields(array $input, ?array $existing = null): array
{
    $result = [];
    if ($existing === null || array_key_exists('url', $input)) {
        $result['url'] = valid_url(text_field($input, 'url'));
    }
    if ($existing === null || array_key_exists('title', $input)) {
        $result['title'] = text_field($input, 'title');
        if (strlen($result['title']) > 255) {
            fail(422, 'validation_error', 'Title must be 255 bytes or fewer.');
        }
    }
    if ($existing === null || array_key_exists('is_active', $input)) {
        if (array_key_exists('is_active', $input) && !is_bool($input['is_active'])) {
            fail(422, 'validation_error', 'is_active must be a JSON boolean.');
        }
        $result['is_active'] = ($input['is_active'] ?? true) ? 1 : 0;
    }
    if ($existing === null || array_key_exists('expires_at', $input)) {
        $expiry = $input['expires_at'] ?? null;
        if ($expiry === '' || $expiry === null) {
            $result['expires_at'] = null;
        } else {
            if (!is_string($expiry) || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})\z/', $expiry)) {
                fail(422, 'validation_error', 'expires_at must be an ISO 8601 date with a timezone, or null.');
            }
            try {
                $date = new \DateTimeImmutable($expiry);
                $errors = \DateTimeImmutable::getLastErrors();
                if (is_array($errors) && ($errors['warning_count'] || $errors['error_count'])) {
                    throw new \InvalidArgumentException();
                }
            } catch (\Exception) {
                fail(422, 'validation_error', 'expires_at must be a valid date.');
            }
            $result['expires_at'] = $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
    }
    if ($existing === null || array_key_exists('redirect_code', $input)) {
        $code = $input['redirect_code'] ?? config()['generation']['redirect_code'];
        if (!in_array($code, [301, 302, 307, 308], true)) {
            fail(422, 'validation_error', 'redirect_code must be 301, 302, 307, or 308.');
        }
        $result['redirect_code'] = $code;
    }
    return $result;
}

function serialize_link(array $row): array
{
    foreach (['id', 'redirect_code', 'clicks'] as $key) {
        $row[$key] = (int)($row[$key] ?? 0);
    }
    $row['is_active'] = (bool)$row['is_active'];
    $row['status'] = !$row['is_active'] ? 'disabled' : ($row['expires_at'] !== null && $row['expires_at'] <= now() ? 'expired' : 'active');
    $row['shortLink'] = local_url($row['short']);
    $row['created'] = $row['created_at'];
    return $row;
}

function find_link(int $id): array
{
    $stmt = db()->prepare('SELECT l.*, (SELECT COUNT(*) FROM visits v WHERE v.link_id = l.id) AS clicks FROM links l WHERE l.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        fail(404, 'link_not_found', 'The link was not found.');
    }
    return serialize_link($row);
}

function create_link(array $input): array
{
    $fields = link_fields($input);
    $custom = text_field($input, 'short');
    if ($custom !== '') {
        if (!config()['generation']['allow_custom']) {
            fail(422, 'custom_names_disabled', 'Custom short names are disabled in Settings.');
        }
        validate_short($custom);
    } elseif (config()['generation']['deduplicate']) {
        $stmt = db()->prepare('SELECT id FROM links WHERE url = ? AND is_active = 1 AND (expires_at IS NULL OR expires_at > ?) ORDER BY id LIMIT 1');
        $stmt->execute([$fields['url'], now()]);
        if (($id = $stmt->fetchColumn()) !== false) {
            return find_link((int)$id) + ['reused' => true];
        }
    }
    $insert = db()->prepare('INSERT INTO links (short, url, title, is_active, expires_at, redirect_code, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $short = $custom !== '' ? $custom : generate_short();
        try {
            validate_short($short);
        } catch (HttpError $e) {
            if ($custom !== '') {
                throw $e;
            }
            continue;
        }
        try {
            $insert->execute([$short, $fields['url'], $fields['title'], $fields['is_active'], $fields['expires_at'], $fields['redirect_code'], now(), now()]);
            return find_link((int)db()->lastInsertId()) + ['reused' => false];
        } catch (\PDOException $e) {
            if (!in_array((string)$e->getCode(), ['23000', '23505'], true)) {
                throw $e;
            }
            if ($custom !== '') {
                fail(409, 'short_exists', 'That short name already exists.');
            }
        }
    }
    fail(409, 'namespace_exhausted', 'Could not generate an unused short name. Increase its length or alphabet in Settings.');
}

function update_link(int $id, array $input): array
{
    $existing = find_link($id);
    if (array_key_exists('short', $input) && $input['short'] !== $existing['short']) {
        fail(422, 'immutable_short', 'Short names cannot be changed. Create another link to keep published URLs stable.');
    }
    $fields = link_fields($input, $existing);
    if ($fields === []) {
        fail(422, 'empty_update', 'Supply a destination, title, status, expiry, or redirect code.');
    }
    $fields['updated_at'] = now();
    $sets = array_map(fn(string $key): string => "$key = ?", array_keys($fields));
    db()->prepare('UPDATE links SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute([...array_values($fields), $id]);
    return find_link($id);
}

function list_links(): array
{
    $page = integer_query('page', 1, 1, 1000000);
    $perPage = integer_query('per_page', 20, 1, 100);
    $query = text_field($_GET, 'q');
    if (strlen($query) > 255) {
        fail(422, 'validation_error', 'Search is limited to 255 bytes.');
    }
    $status = text_field($_GET, 'status', 'all');
    $where = ['1 = 1'];
    $values = [];
    if ($query !== '') {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
        $where[] = "(l.short LIKE ? ESCAPE '!' OR l.url LIKE ? ESCAPE '!' OR l.title LIKE ? ESCAPE '!')";
        $values = [$like, $like, $like];
    }
    switch ($status) {
        case 'active': $where[] = 'l.is_active = 1 AND (l.expires_at IS NULL OR l.expires_at > ?)'; $values[] = now(); break;
        case 'expired': $where[] = 'l.is_active = 1 AND l.expires_at IS NOT NULL AND l.expires_at <= ?'; $values[] = now(); break;
        case 'disabled': $where[] = 'l.is_active = 0'; break;
        case 'all': break;
        default: fail(422, 'validation_error', 'Status must be all, active, disabled, or expired.');
    }
    $filter = implode(' AND ', $where);
    $count = db()->prepare("SELECT COUNT(*) FROM links l WHERE $filter");
    $count->execute($values);
    $total = (int)$count->fetchColumn();
    $offset = ($page - 1) * $perPage;
    $sort = text_field($_GET, 'sort', 'newest');
    $order = match ($sort) {
        'newest' => 'l.id DESC', 'oldest' => 'l.id ASC', 'clicks' => 'clicks DESC, l.id DESC', 'short' => 'l.short ASC',
        default => fail(422, 'validation_error', 'Sort must be newest, oldest, clicks, or short.'),
    };
    $stmt = db()->prepare("SELECT l.*, (SELECT COUNT(*) FROM visits v WHERE v.link_id = l.id) AS clicks FROM links l WHERE $filter ORDER BY $order LIMIT $perPage OFFSET $offset");
    $stmt->execute($values);
    return ['data' => array_map(__NAMESPACE__ . '\\serialize_link', $stmt->fetchAll()), 'pagination' => [
        'page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => max(1, (int)ceil($total / $perPage)),
    ]];
}
