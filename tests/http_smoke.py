#!/usr/bin/env python3
"""Real HTTP smoke checks against an isolated temporary installation.

Requires local listening sockets. No requests go outside the test server.
"""
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def check(condition, message):
    if not condition:
        raise AssertionError(message)


with tempfile.TemporaryDirectory(prefix='shorturl-http-') as directory:
    work = Path(directory)
    env = {**os.environ, 'SHORTURL_CONFIG': str(work / 'config.json'),
           'SHORTURL_DATA_DIR': str(work / 'storage'), 'SHORTURL_LEGACY_DIR': directory}
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]
    base = f'http://127.0.0.1:{port}'
    with tempfile.TemporaryFile(mode='w+t') as log:
        server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', 'router.php'],
                                  cwd=ROOT, env=env, stdout=log, stderr=log)
        try:
            opener = urllib.request.build_opener(NoRedirect, urllib.request.ProxyHandler({}),
                                                  urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

            def send(path, method='GET', form=None, body=None, csrf=None, client=None):
                headers = {}
                data = None
                if form is not None:
                    data = urllib.parse.urlencode(form).encode()
                    headers['Content-Type'] = 'application/x-www-form-urlencoded'
                if body is not None:
                    data = json.dumps(body).encode()
                    headers['Content-Type'] = 'application/json'
                if csrf:
                    headers['X-CSRF-Token'] = csrf
                request = urllib.request.Request(base + path, data=data, headers=headers, method=method)
                try:
                    result = (client or opener).open(request, timeout=5)
                except urllib.error.HTTPError as error:
                    result = error
                return result.code, result.headers, result.read().decode()

            for attempt in range(60):
                try:
                    status, headers, html = send('/')
                    break
                except (urllib.error.URLError, ConnectionError):
                    if server.poll() is not None:
                        raise RuntimeError('The PHP development server could not start.')
                    time.sleep(.05)
            else:
                raise RuntimeError('The PHP development server did not become reachable.')
            check(status == 303 and headers['Location'] == base + '/install.php', 'Homepage redirects to installer')
            status, _, _ = send('/api/v1/links')
            check(status == 503, 'API remains closed before setup')
            status, headers, html = send('/install.php')
            check(status == 200 and 'Your server is ready' in html, 'Installer is ready over HTTP')
            check('HttpOnly' in headers['Set-Cookie'] and 'SameSite=Strict' in headers['Set-Cookie'], 'Installer session cookie is protected')
            check(not (work / 'config.json').exists() and not (work / 'storage/shorturl.sqlite').exists(), 'GET does not create config or database')
            csrf = re.search(r'name="csrf" value="([^"]+)"', html).group(1)
            setup_key = (work / 'storage/setup-key').read_text().strip()
            check(setup_key not in html, 'Installation key is not disclosed to public visitors')
            status, _, _ = send('/install.php', 'POST', form={'csrf': csrf, 'setup_key': '0' * 64})
            check(status == 403 and not (work / 'config.json').exists(), 'Public visitors cannot claim the installation')
            status, headers, _ = send('/install.php', 'POST', form={
                'csrf': csrf, 'setup_key': setup_key, 'site_name': 'HTTP test', 'base_url': base, 'username': 'admin',
                'password': 'temporary-test-password', 'password_confirm': 'temporary-test-password', 'default_theme': 'dark'})
            check(status == 303 and headers['Location'] == base + '/dashboard.php', 'POST redirects into dashboard')
            status, _, html = send('/dashboard.php')
            check(status == 200 and 'Setup complete.' in html and 'Link library' in html, 'Installer signs administrator in using real cookies')
            csrf = re.search(r'name="csrf-token" content="([^"]+)"', html).group(1)
            status, headers, text = send('/api/v1/links', 'POST', csrf=csrf, body={'url': 'https://example.com/document', 'short': 'http-test'})
            data = json.loads(text)
            check(status == 201 and data['data']['shortLink'] == base + '/http-test', 'Pretty API route creates a link')
            check(headers['Location'] == base + '/api.php?resource=links&id=' + str(data['data']['id']), 'Creation Location header identifies the resource')
            status, headers, _ = send('/http-test')
            check(status == 302 and headers['Location'] == 'https://example.com/document', 'Short link redirects to its destination')
            check(headers['Referrer-Policy'] == 'no-referrer', 'Short-link redirects do not disclose referrers')
            status, _, text = send('/api/v1/links/' + str(data['data']['id']))
            check(status == 200 and json.loads(text)['data']['clicks'] == 1, 'Native HTTP redirects are counted')
            before = (work / 'config.json').read_text()
            status, headers, _ = send('/install.php')
            check(status == 303 and headers['Location'] == base + '/dashboard.php' and (work / 'config.json').read_text() == before, 'Installer locks after completion')
            for path in ['/config.json', '/storage/setup-key', '/storage/shorturl.sqlite', '/app/installer.php', '/extensions/chrome/background.js', '/export.SQLITE-WAL', '/settings.json~', '/api.php.bak', '/router.php/path-info']:
                status, _, _ = send(path)
                check(status == 403, f'Private file blocked: {path}')
            guest = urllib.request.build_opener(NoRedirect, urllib.request.ProxyHandler({}))
            status, _, html = send('/dashboard.php', client=guest)
            check(status == 200 and '<h1>Sign in</h1>' in html and 'install-form' not in html, 'Installed dashboard presents sign-in to guests')
            print('PASS: HTTP installer, session cookies, admin handoff, API creation, redirects, tracking, and file protection.')
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait(timeout=5)
