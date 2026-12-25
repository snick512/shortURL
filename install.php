<?php
declare(strict_types=1);

namespace ShortURL;

// Keep this check before loading files that need modern PHP syntax.
if (PHP_VERSION_ID < 80200) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Install shortURL</title><h1>Update PHP to continue</h1><p>shortURL requires PHP 8.2 or newer. Select a supported PHP version in your hosting control panel, then reload this page.</p></html>';
    exit;
}

require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/settings.php';
require __DIR__ . '/app/installer.php';
security_headers();
header('Cache-Control: no-store');

$configIssue = null;
$settings = ['site' => ['name' => 'shortURL', 'default_theme' => 'dark']];
try {
    if (!is_readable(ROOT . '/config.example.json') || is_file(config_path()) && !is_readable(config_path())) {
        throw new \RuntimeException('The configuration cannot be read.');
    }
    $settings = config();
    if (configured()) {
        web_redirect('dashboard.php');
    }
} catch (\Throwable $e) {
    error_log('shortURL installer configuration: ' . $e->getMessage());
    $configIssue = 'Check that config.example.json and any existing config.json are readable, valid JSON with supported values. Existing configuration will not be overwritten.';
}

$checks = installation_checks($configIssue);
$ready = !in_array(false, array_column($checks, 'ready'), true);
$error = '';
$csrf = '';
if ($ready) {
    try {
        installation_key();
        $csrf = csrf_token();
    } catch (HttpError $e) {
        if ($e->errorCode === 'already_installed') {
            web_redirect('dashboard.php');
        }
        throw $e;
    } catch (\Throwable $e) {
        error_log('shortURL installer session: ' . $e->getMessage());
        $checks[] = ['label' => 'Installation key and administrator session', 'ready' => false, 'help' => 'Check PHP session support and permissions on the private data folder, setup-key file, and sessions folder.'];
        $ready = false;
    }
}
if (!$ready) {
    http_response_code(503);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    try {
        verify_csrf(text_field($_POST, 'csrf'));
        install_shorturl($_POST);
        login_admin();
        $_SESSION['installation_notice'] = true;
        web_redirect('dashboard.php');
    } catch (HttpError $e) {
        http_response_code($e->status);
        $error = $e->getMessage();
    } catch (\Throwable $e) {
        http_response_code(500);
        error_log('shortURL installer: ' . $e->getMessage());
        $error = 'Installation could not finish. Check write permissions and any legacy urls.json or visits.sqlite files, then try again. Details are in the PHP error log. Your existing links and configuration are preserved.';
    }
} elseif (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    $error = 'Use the setup form below to install shortURL.';
}

function installer_value(string $key, string $default = ''): string
{
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
}

$assetBase = request_base_url() . '/assets/';
$theme = installer_value('default_theme', $settings['site']['default_theme']);
if (!in_array($theme, ['dark', 'light'], true)) {
    $theme = 'dark';
}
?>
<!doctype html>
<html lang="en" data-theme="<?= h($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Install shortURL</title>
    <link rel="icon" href="<?= h($assetBase) ?>favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="<?= h($assetBase) ?>app.css?v=<?= VERSION ?>">
    <link rel="stylesheet" href="<?= h($assetBase) ?>install.css?v=<?= VERSION ?>">
    <script src="<?= h($assetBase) ?>install.js?v=<?= VERSION ?>" defer></script>
</head>
<body class="installer-page">
<a class="skip-link" href="#main">Skip to setup</a>
<main id="main" class="installer">
    <header class="installer-heading">
        <span class="brand"><span class="brand-mark" aria-hidden="true">↗</span>shortURL<span class="brand-dot">.</span></span>
        <p class="eyebrow">WELCOME</p>
        <h1>Set up shortURL</h1>
        <p class="muted">Choose your address and create an administrator account. You can adjust everything else in the dashboard.</p>
    </header>

    <details class="installer-checks" <?= !$ready ? 'open' : '' ?>>
        <summary><span class="check-indicator <?= $ready ? 'ready' : 'blocked' ?>" aria-hidden="true"><?= $ready ? '✓' : '!' ?></span><?= $ready ? 'Your server is ready' : 'A few things need attention' ?><span class="small muted"><?= $ready ? 'View checks' : 'Fix these checks, then reload' ?></span></summary>
        <ul>
        <?php foreach ($checks as $check): ?>
            <li class="<?= $check['ready'] ? 'passed' : 'failed' ?>"><span class="check-state" aria-hidden="true"><?= $check['ready'] ? '✓' : '!' ?></span><div><strong><?= h($check['label']) ?><span class="sr-only">: <?= $check['ready'] ? 'ready' : 'needs attention' ?></span></strong><?php if (!$check['ready']): ?><p><?= h($check['help']) ?></p><?php endif; ?></div></li>
        <?php endforeach; ?>
        </ul>
    </details>

    <?php if ($error !== ''): ?><div class="notice error" role="alert"><?= h($error) ?></div><?php endif; ?>

    <form method="post" action="" id="install-form" class="card installer-form">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <fieldset <?= !$ready ? 'disabled' : '' ?>>
            <legend>Installation access</legend>
            <label>Installation key<input type="password" name="setup_key" required minlength="64" maxlength="64" autocomplete="off" spellcheck="false"><span class="field-hint">Run <code>php bin/console.php setup:key</code> on your server, or open <code>storage/setup-key</code> in your hosting file manager. This key keeps other visitors from claiming your installation.</span></label>
        </fieldset>
        <fieldset <?= !$ready ? 'disabled' : '' ?>>
            <legend>Your site</legend>
            <label>Site name<input name="site_name" value="<?= h(installer_value('site_name', $settings['site']['name'])) ?>" required maxlength="80" autocomplete="organization"></label>
            <label>Public address<input type="url" name="base_url" value="<?= h(installer_value('base_url', request_base_url())) ?>" required maxlength="8192" placeholder="https://go.example.com" spellcheck="false"><span class="field-hint">The domain or subdirectory where shortURL is installed.</span></label>
        </fieldset>
        <fieldset <?= !$ready ? 'disabled' : '' ?>>
            <legend>Administrator account</legend>
            <label>Username<input name="username" value="<?= h(installer_value('username', 'admin')) ?>" required minlength="3" maxlength="64" pattern="[A-Za-z0-9_.\-]{3,64}" autocomplete="username" autocapitalize="none" spellcheck="false"></label>
            <div class="form-row">
                <label>Password<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password"><span class="field-hint">Use at least 12 characters.</span></label>
                <label>Confirm password<input type="password" name="password_confirm" required minlength="12" maxlength="72" autocomplete="new-password"></label>
            </div>
        </fieldset>
        <fieldset class="installer-finish" <?= !$ready ? 'disabled' : '' ?>>
            <legend class="sr-only">Finish installation</legend>
            <label>Appearance<select name="default_theme"><option value="dark" <?= $theme === 'dark' ? 'selected' : '' ?>>Dark</option><option value="light" <?= $theme === 'light' ? 'selected' : '' ?>>Light</option></select></label>
            <button type="submit" class="button primary" id="install-submit">Install & open dashboard <span aria-hidden="true">→</span></button>
        </fieldset>
        <p class="installer-note">Setup saves your settings in <code>config.json</code> and prepares storage for your links and statistics.</p>
    </form>
    <footer class="installer-footer"><span>shortURL <?= VERSION ?></span><span>Install once. Manage everything from your dashboard.</span></footer>
</main>
</body>
</html>
