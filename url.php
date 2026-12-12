<?php
declare(strict_types=1);

// Compatibility entrypoint: POST with a Bearer token. The response also exposes
// the original shortLink, short, url, and created fields at the top level.
define('SHORTURL_CREATE_ENDPOINT', true);
require __DIR__ . '/api.php';
