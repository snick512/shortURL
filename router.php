<?php
declare(strict_types=1);

// Development only: php -S 127.0.0.1:8080 router.php
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if (preg_match('#(?:^|/)\.|^/(?:app|storage|bin|tests|extensions|backups)(?:/|$)|^/(?:config.*|urls\.json.*|visits\.sqlite.*)$|^/router\.php(?:/|$)#i', $path)
    || preg_match('/\.(?:json|sqlite3?|db3?|sql|bak|backup|old|orig|save|swp|swo|tmp|log|sh|lock|py|ini|env|ya?ml|toml|conf|md)(?:[.~_-].*)?$|~$/i', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
if (preg_match('#\A/api/v1(?:/(.*))?/?\z#', $path, $match)) {
    $_GET['route'] = $match[1] ?? '';
    $_SERVER['SCRIPT_NAME'] = '/api.php';
    require __DIR__ . '/api.php';
    return true;
}
if ($path === '/' || $path === '/index.php' || preg_match('#\A/([A-Za-z0-9_-]+)/?\z#', $path, $match)) {
    if (isset($match[1])) {
        $_GET['short'] = $match[1];
    }
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    require __DIR__ . '/index.php';
    return true;
}
$public = ['/api.php', '/url.php', '/dashboard.php', '/install.php'];
if (in_array($path, $public, true) || preg_match('#\A/assets/[A-Za-z0-9._-]+\.(?:css|js|svg)\z#', $path)) {
    return false;
}
http_response_code(404);
echo 'Not found';
