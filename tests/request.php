<?php
declare(strict_types=1);

namespace ShortURL {
    // Record the same headers sent by the entrypoints so redirect destinations
    // can be checked even when the test process has no HTTP transport.
    function header(string $value, bool $replace = true, int $responseCode = 0): void
    {
        $GLOBALS['test_headers'][] = $value;
        \header($value, $replace, $responseCode);
    }

    function setcookie(string $name, string $value = '', array $options = []): bool
    {
        $GLOBALS['test_cookies'][] = ['name' => $name, 'options' => $options];
        return \setcookie($name, $value, $options);
    }
}

namespace {

// Exercise entrypoints in a separate PHP process without requiring a listening
// socket. HTTP status is reported at shutdown; headers need a real web server.
$request = json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
$root = dirname(__DIR__);
$_SERVER = [
    'REQUEST_METHOD' => $request['method'] ?? 'GET',
    'HTTP_HOST' => 'short.example.test',
    'SCRIPT_NAME' => $request['script_name'] ?? '/' . ($request['script'] ?? 'api.php'),
    'REMOTE_ADDR' => $request['ip'] ?? '203.0.113.9',
    'HTTP_USER_AGENT' => 'shortURL integration tests',
    'HTTPS' => ($request['https'] ?? true) ? 'on' : 'off',
];
foreach ($request['headers'] ?? [] as $name => $value) {
    $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
}
$_GET = $request['query'] ?? [];
$_POST = $request['form'] ?? [];
$_COOKIE = [];
if (isset($request['session'])) {
    $_COOKIE['shorturl_session'] = $request['session'];
    session_id($request['session']);
}
if (isset($request['body']) || isset($request['raw_body'])) {
    $_SERVER['CONTENT_TYPE'] = 'application/json';
    $GLOBALS['test_input'] = $request['raw_body'] ?? json_encode($request['body'], JSON_THROW_ON_ERROR);
    $_SERVER['CONTENT_LENGTH'] = (string)strlen($GLOBALS['test_input']);
    class TestInputStream
    {
        public mixed $context;
        private int $offset = 0;
        public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool { return $path === 'php://input'; }
        public function stream_read(int $count): string { $s = substr($GLOBALS['test_input'], $this->offset, $count); $this->offset += strlen($s); return $s; }
        public function stream_eof(): bool { return $this->offset >= strlen($GLOBALS['test_input']); }
        public function stream_stat(): array { return []; }
    }
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', TestInputStream::class);
}
register_shutdown_function(function (): void {
    fwrite(STDERR, "\nTEST_META:" . json_encode([
        'status' => http_response_code() ?: 200,
        'session' => function_exists('session_id') ? session_id() : '',
        'csrf' => $_SESSION['csrf'] ?? null,
        'headers' => $GLOBALS['test_headers'] ?? [],
        'cookies' => $GLOBALS['test_cookies'] ?? [],
        'cookie_params' => function_exists('session_get_cookie_params') ? session_get_cookie_params() : [],
        'trans_sid' => ini_get('session.use_trans_sid'),
        'display_errors' => ini_get('display_errors'),
    ], JSON_THROW_ON_ERROR) . "\n");
});
if (!in_array($request['script'] ?? 'api.php', ['api.php', 'url.php', 'index.php', 'dashboard.php', 'install.php', 'router.php'], true)) {
    throw new RuntimeException('Invalid test entrypoint.');
}
if (isset($request['uri'])) {
    $_SERVER['REQUEST_URI'] = $request['uri'];
}
require $root . '/' . ($request['script'] ?? 'api.php');
}
