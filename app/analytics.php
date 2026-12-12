<?php
declare(strict_types=1);

namespace ShortURL;

function record_visit(array $link): void
{
    if (!config()['analytics']['enabled'] || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 1024);
    $referrer = substr($_SERVER['HTTP_REFERER'] ?? '', 0, 2048);
    $parts = parse_url($referrer);
    // Keep the referring site; discard path/query tokens and private document names.
    $referrer = is_array($parts) && isset($parts['host']) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) ? $parts['scheme'] . '://' . $parts['host'] : '';
    $secret = config()['secret'];
    $visitor = $secret !== '' ? hash_hmac('sha256', $ip . "\n" . $ua, $secret) : null;
    write_transaction(db(), function () use ($link, $ip, $ua, $referrer, $visitor): void {
        ensure_database_current();
        db()->prepare('INSERT INTO visits (link_id, short, url, ip, visitor_hash, ua, referrer, ts) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$link['id'], $link['short'], $link['url'], config()['analytics']['store_ip'] ? $ip : null, $visitor, $ua, $referrer, now()]);
        $days = config()['analytics']['retention_days'];
        if ($days > 0 && get_meta(db(), 'last_cleanup') !== gmdate('Y-m-d')) {
            db()->prepare('DELETE FROM visits WHERE ts < ?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400)]);
            set_meta(db(), 'last_cleanup', gmdate('Y-m-d'));
        }
    });
}

function analytics(): array
{
    $pdo = db();
    $days = integer_query('days', 30, 1, 365);
    $since = gmdate('Y-m-d\T00:00:00\Z', strtotime('-' . ($days - 1) . ' days'));
    $today = gmdate('Y-m-d\T00:00:00\Z');
    $where = 'ts >= ?';
    $params = [$since];
    $selected = null;
    if (isset($_GET['link_id'])) {
        $id = integer_query('link_id', 0, 1, PHP_INT_MAX);
        $selected = find_link($id);
        $where .= ' AND link_id = ?';
        $params[] = $id;
    }
    $totals = $pdo->prepare("SELECT COUNT(*) AS clicks, COUNT(DISTINCT visitor_hash) AS unique_visitors FROM visits WHERE $where");
    $totals->execute($params);
    $totals = $totals->fetch();
    $todayQuery = $pdo->prepare("SELECT COUNT(*) FROM visits WHERE $where AND ts >= ?");
    $todayQuery->execute([...$params, $today]);
    $linkTotals = $pdo->prepare('SELECT COUNT(*) AS links, COALESCE(SUM(CASE WHEN is_active = 1 AND (expires_at IS NULL OR expires_at > ?) THEN 1 ELSE 0 END), 0) AS active_links, COALESCE(SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END), 0) AS disabled_links FROM links');
    $linkTotals->execute([now()]);
    $summary = array_map('intval', $linkTotals->fetch());
    $summary += ['total_clicks' => (int)$totals['clicks'], 'unique_visitors' => (int)$totals['unique_visitors'], 'clicks_today' => (int)$todayQuery->fetchColumn()];
    $summary['expired_links'] = $summary['links'] - $summary['active_links'] - $summary['disabled_links'];
    $dailyQuery = $pdo->prepare("SELECT SUBSTR(ts, 1, 10) AS day, COUNT(*) AS clicks FROM visits WHERE $where GROUP BY SUBSTR(ts, 1, 10) ORDER BY day");
    $dailyQuery->execute($params);
    $byDay = array_column($dailyQuery->fetchAll(), 'clicks', 'day');
    $daily = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $day = gmdate('Y-m-d', strtotime("-$i days"));
        $daily[] = ['day' => $day, 'clicks' => (int)($byDay[$day] ?? 0)];
    }
    $top = $pdo->prepare("SELECT short, COUNT(*) AS c FROM visits WHERE $where GROUP BY short ORDER BY c DESC, short ASC LIMIT 10");
    $top->execute($params);
    $countries = $pdo->prepare("SELECT COALESCE(country, 'Unknown') AS country, COUNT(*) AS c FROM visits WHERE $where GROUP BY COALESCE(country, 'Unknown') ORDER BY c DESC LIMIT 10");
    $countries->execute($params);
    $referrers = $pdo->prepare("SELECT COALESCE(NULLIF(referrer, ''), 'Direct / unknown') AS referrer, COUNT(*) AS c FROM visits WHERE $where GROUP BY COALESCE(NULLIF(referrer, ''), 'Direct / unknown') ORDER BY c DESC LIMIT 10");
    $referrers->execute($params);
    $recent = $pdo->prepare("SELECT short, url, country, city, ip, referrer, ts FROM visits WHERE $where ORDER BY ts DESC, id DESC LIMIT 50");
    $recent->execute($params);
    $countRows = static function (array $rows): array {
        foreach ($rows as &$row) {
            $row['c'] = (int)$row['c'];
        }
        return $rows;
    };
    return [
        'summary' => $summary, 'days' => $days, 'link' => $selected, 'daily' => $daily,
        'topShorts' => $countRows($top->fetchAll()), 'topCountries' => $countRows($countries->fetchAll()),
        'referrers' => $countRows($referrers->fetchAll()), 'recent' => $recent->fetchAll(),
        'total' => $summary['total_clicks'],
    ];
}
