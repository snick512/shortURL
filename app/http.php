<?php
declare(strict_types=1);

namespace ShortURL;

final class HttpError extends \RuntimeException
{
    public function __construct(public int $status, public string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

function fail(int $status, string $code, string $message): never
{
    throw new HttpError($status, $code, $message);
}

function security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    security_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function request_body(): array
{
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 1048576) {
        fail(413, 'body_too_large', 'Request bodies must be smaller than 1 MiB.');
    }
    if (str_contains(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        if (strlen((string)$raw) > 1048576) {
            fail(413, 'body_too_large', 'Request bodies must be smaller than 1 MiB.');
        }
        try {
            $body = json_decode((string)$raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            fail(400, 'invalid_json', 'Send a valid JSON object.');
        }
        if (!is_array($body) || !str_starts_with(ltrim((string)$raw), '{')) {
            fail(400, 'invalid_json', 'Send a JSON object.');
        }
        return $body;
    }
    return $_POST;
}

function text_field(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    if (!is_string($value)) {
        fail(422, 'validation_error', "$key must be a string.");
    }
    return trim($value);
}

function password_field(array $data, string $key): string
{
    $value = $data[$key] ?? '';
    if (!is_string($value)) {
        fail(422, 'validation_error', "$key must be a string.");
    }
    if (str_contains($value, "\0")) {
        fail(422, 'invalid_password', 'Passwords must not contain null bytes.');
    }
    return $value;
}

function integer_query(string $key, int $default, int $min, int $max): int
{
    $value = $_GET[$key] ?? $default;
    if (filter_var($value, FILTER_VALIDATE_INT) === false || (int)$value < $min || (int)$value > $max) {
        fail(422, 'validation_error', "$key must be between $min and $max.");
    }
    return (int)$value;
}

function request_base_url(): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/\A(?:\[[a-fA-F0-9:]+\]|[a-zA-Z0-9.-]+)(?::[0-9]{1,5})?\z/', $host)) {
        $host = 'localhost';
    }
    $directory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    return ($https ? 'https://' : 'http://') . $host . ($directory === '/' || $directory === '.' ? '' : $directory);
}

function base_url(): string
{
    return rtrim(config()['site']['base_url'] ?: request_base_url(), '/');
}

function local_url(string $path = ''): string
{
    return base_url() . '/' . ltrim($path, '/');
}

function web_redirect(string $path): never
{
    header('Location: ' . local_url($path), true, 303);
    exit;
}

function valid_url(string $value): string
{
    if (strlen($value) > 8192 || preg_match('/[\x00-\x20\x7f]/', $value) || !filter_var($value, FILTER_VALIDATE_URL)) {
        fail(422, 'invalid_url', 'Enter a complete HTTP or HTTPS URL without spaces (maximum 8192 characters).');
    }
    $parts = parse_url($value);
    if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
        fail(422, 'invalid_url', 'Only HTTP and HTTPS URLs without embedded credentials are supported.');
    }
    return $value;
}
