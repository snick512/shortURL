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

if (!isset($_GET['short']) || $_GET['short'] === '') {
    web_redirect('dashboard.php');
}
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    fail(405, 'method_not_allowed', 'Short links accept GET and HEAD requests.');
}
$short = text_field($_GET, 'short');
if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $short)) {
    fail(404, 'link_not_found', 'Short link not found.');
}
$stmt = db()->prepare('SELECT * FROM links WHERE short = ?');
$stmt->execute([$short]);
$link = $stmt->fetch();
if (!$link) {
    fail(404, 'link_not_found', 'Short link not found.');
}
if (!(bool)$link['is_active'] || ($link['expires_at'] !== null && $link['expires_at'] <= now())) {
    header('Cache-Control: no-store');
    fail(410, 'link_unavailable', 'This short link is disabled or has expired.');
}
valid_url($link['url']);
try {
    record_visit($link);
} catch (\Throwable $e) {
    error_log('shortURL analytics: ' . $e->getMessage());
}
header('Cache-Control: no-store');
header('Location: ' . $link['url'], true, (int)$link['redirect_code']);
