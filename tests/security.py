#!/usr/bin/env python3
"""Offline security regressions for Apache filename rules and shell clients.

Uses the actual Apache FilesMatch regex with PHP's PCRE and a disposable curl
stub. No server, production settings, credentials, or outbound requests are used.
Run the integration suite too for installer, session, API, and routing checks.
"""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


pattern = re.search(r'<FilesMatch "([^"]+)">', (ROOT / '.htaccess').read_text()).group(1)
private = [
    'config.json', 'config.JSON', 'settings.json~', 'settings.json.backup',
    'settings.json.2026-12-24', 'urls.json.gz', 'backup.sqlite',
    'backup.SQLITE3-WAL', 'backup.sqlite-shm.old', 'backup.db3-journal',
    'backup.db.old', 'export.SQL', 'export.sql.gz', 'api.php.bak',
    'api.php.orig', 'urlgen.sh', 'urlgen.sh~', 'config-local.ini',
    'service.conf', '.env', '.gitignore', 'error.LOG.1',
    'README.md', 'SECURITY.md', 'AUDIT.md',
]
public = ['index.php', 'api.php', 'dashboard.php', 'install.php', 'app.js',
          'app.css', 'favicon.svg', 'installer.jpg', 'create-links.mp4', 'create-links.vtt']
php = r'''
$input = json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
$matches = [];
foreach ($input['names'] as $name) {
    $match = preg_match('#' . $input['pattern'] . '#', $name);
    if ($match === false) { throw new RuntimeException('Invalid Apache filename regex.'); }
    $matches[$name] = $match === 1;
}
echo json_encode($matches, JSON_THROW_ON_ERROR);
'''
result = subprocess.run(['php', '-r', php], input=json.dumps({'pattern': pattern, 'names': private + public}),
                        capture_output=True, text=True, cwd=ROOT, timeout=10)
check(result.returncode == 0, 'Apache filename regex compiles with PCRE')
matches = json.loads(result.stdout)
for filename in private:
    check(matches[filename], f'Apache filename protection covers {filename}')
for filename in public:
    check(not matches[filename], f'Apache filename protection preserves public file {filename}')

with tempfile.TemporaryDirectory(prefix='shorturl-client-security-') as directory:
    work = Path(directory)
    capture = work / 'curl-call.json'
    stub = work / 'curl'
    stub.write_text('''#!/usr/bin/python3
import json, os, pathlib, sys
pathlib.Path(os.environ['SHORTURL_AUDIT_CAPTURE']).write_text(json.dumps({'args': sys.argv[1:], 'stdin': sys.stdin.read()}))
if os.environ.get('SHORTURL_AUDIT_FAIL'):
    print('offline test failure', file=sys.stderr)
    sys.exit(22)
print(json.dumps({'success': True, 'data': {'shortLink': 'https://short.example.test/test'}}))
''')
    stub.chmod(0o700)
    # Avoid accessing any real clipboard while testing the URL client's output.
    (work / 'pbcopy').write_text('#!/bin/sh\ncat >/dev/null\n')
    (work / 'pbcopy').chmod(0o700)
    env = {**os.environ, 'PATH': directory + os.pathsep + os.environ.get('PATH', ''),
           'SHORTURL_API_KEY': '', 'SHORTURL_AUDIT_CAPTURE': str(capture),
           'DISPLAY': '', 'WAYLAND_DISPLAY': '', 'TERM': ''}
    fixture_key = 'su_disposable_audit_fixture'
    for script, endpoint_variable in [('urlgen.sh', 'SHORTURL_API_ENDPOINT'), ('dashboard.sh', 'SHORTURL_API_URL')]:
        args = ['bash', str(ROOT / script)] + (['https://example.test/article', 'sample'] if script == 'urlgen.sh' else [])
        script_env = {**env, endpoint_variable: 'https://short.example.test/api.php'}
        if script == 'dashboard.sh':
            # Stop this normally repeating client after its first offline request.
            script_env['SHORTURL_AUDIT_FAIL'] = '1'

        def run(**overrides):
            capture.unlink(missing_ok=True)
            return subprocess.run(args, capture_output=True, text=True, cwd=ROOT,
                                  env={**script_env, **overrides}, timeout=10)

        result = run()
        check(result.returncode == 1 and not capture.exists() and 'Set SHORTURL_API_KEY' in result.stderr,
              f'{script} refuses to send a request without an explicit credential')
        for endpoint in ['http://example.test/api.php', 'http://127.0.0.1.evil.test/api.php',
                         'http://localhost:80@evil.test/api.php', 'file:///tmp/private']:
            result = run(**{'SHORTURL_API_KEY': fixture_key, endpoint_variable: endpoint})
            check(result.returncode == 1 and not capture.exists(), f'{script} rejects insecure/non-loopback endpoint {endpoint}')
        result = run(SHORTURL_API_KEY='su_fixture\r\nX-Injected: yes')
        check(result.returncode == 1 and not capture.exists(), f'{script} rejects header injection in credentials')
        result = run(SHORTURL_API_KEY=fixture_key)
        check(result.returncode == (0 if script == 'urlgen.sh' else 1), f'{script} completes its expected offline workflow')
        call = json.loads(capture.read_text())
        check(call['stdin'] == f'Authorization: Bearer {fixture_key}\n' and not any(fixture_key in arg for arg in call['args']),
              f'{script} sends authorization through stdin instead of process arguments')
        check(call['args'][0] == '--disable' and '--location' not in call['args'] and '-L' not in call['args'],
              f'{script} ignores curl configuration and does not enable redirects')
        check(call['args'][call['args'].index('--proto') + 1] == '=http,https' and '@-' in call['args'],
              f'{script} restricts protocols and uses a stdin header')
        for endpoint in ['http://localhost:8080/api.php', 'http://127.0.0.1:8080/api.php']:
            run(**{'SHORTURL_API_KEY': fixture_key, endpoint_variable: endpoint})
            check(capture.exists(), f'{script} preserves explicit loopback development support')

print(f'PASS: {checks} offline security checks (Apache filename rules and credential-safe shell clients).')
