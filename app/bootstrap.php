<?php
declare(strict_types=1);

namespace ShortURL;

const ROOT = __DIR__ . '/..';
const VERSION = '2.1.0';

require_once __DIR__ . '/http.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/links.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/auth.php';

date_default_timezone_set('UTC');
umask(0077);
// Runtime warnings can contain private paths or database details on shared hosts.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

set_exception_handler(function (\Throwable $exception): void {
    $status = $exception instanceof HttpError ? $exception->status : 500;
    if ($status === 500) {
        error_log('shortURL: ' . $exception->getMessage());
    }
    $message = $status === 500 ? 'The server could not complete this request. Check the server error log.' : $exception->getMessage();
    if (defined('SHORTURL_API')) {
        json_response(['success' => false, 'error' => [
            'code' => $exception instanceof HttpError ? $exception->errorCode : 'server_error',
            'message' => $message,
        ]], $status);
    }
    http_response_code($status);
    security_headers();
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>shortURL</title><body><h1>' . $status . '</h1><p>' . h($message) . '</p></body></html>';
});

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}
