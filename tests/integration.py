#!/usr/bin/env python3
"""Dependency-free entrypoint checks: python3 tests/integration.py.

Uses isolated PHP CLI processes and temporary data. A real HTTP server is still
needed to check response headers, Apache rewriting, and browser rendering.
"""
import concurrent.futures
import json
import os
from pathlib import Path
import sqlite3
import subprocess
import tempfile
from datetime import datetime, timezone

ROOT = Path(__file__).resolve().parents[1]
checks = 0


def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1


with tempfile.TemporaryDirectory(prefix='shorturl-test-') as directory:
    work = Path(directory)
    env = {**os.environ, 'SHORTURL_CONFIG': str(work / 'config.json'),
           'SHORTURL_DATA_DIR': str(work / 'storage'), 'SHORTURL_LEGACY_DIR': directory}
    stamp = datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
    original = json.dumps({'legacy': {'url': 'https://example.com/legacy', 'created': stamp},
                           'unsafe': {'url': 'javascript:alert(1)', 'created': stamp}})
    (work / 'urls.json').write_text(original)
    legacy = sqlite3.connect(work / 'visits.sqlite')
    legacy.execute('CREATE TABLE visits (id INTEGER PRIMARY KEY, short TEXT, url TEXT, ip TEXT, country TEXT, city TEXT, ts TEXT)')
    legacy.execute('INSERT INTO visits VALUES (1, ?, ?, ?, ?, ?, ?)',
                   ('legacy', 'https://example.com/legacy', '203.0.113.8', 'United States', 'Keyser', stamp))
    legacy.commit()
    legacy.close()

    def request(script='api.php', method='GET', query=None, body=None, form=None,
                token=None, session=None, csrf=None, raw_body=None, extra_headers=None, uri=None,
                script_name=None, php_options=None):
        headers = extra_headers or {}
        if token:
            headers['Authorization'] = f'Bearer {token}'
        if csrf:
            headers['X-CSRF-Token'] = csrf
        payload = {'script': script, 'method': method, 'query': query or {}, 'headers': headers}
        for key, value in [('body', body), ('form', form), ('session', session), ('raw_body', raw_body), ('uri', uri), ('script_name', script_name)]:
            if value is not None:
                payload[key] = value
        result = subprocess.run(['php', *(php_options or []), '-d', 'display_errors=0', '-d', 'error_reporting=32767',
                                 str(ROOT / 'tests/request.php')], input=json.dumps(payload),
                                capture_output=True, text=True, cwd=ROOT, env=env, timeout=30)
        before, marker, after = result.stderr.partition('TEST_META:')
        if not marker or result.returncode != 0:
            raise AssertionError(f'PHP failed: {result.stderr}\n{result.stdout[:800]}')
        meta = json.loads(after.strip())
        if before.strip() and not (meta['status'] >= 500 and before.strip().startswith(('shortURL:', 'shortURL installer: ', 'shortURL installer configuration: '))):
            raise AssertionError(f'Unexpected PHP diagnostic: {result.stderr}')
        try:
            output = json.loads(result.stdout)
        except json.JSONDecodeError:
            output = result.stdout
        return meta['status'], output, meta

    def db_query(sql, values=()):
        with sqlite3.connect(work / 'storage/shorturl.sqlite') as connection:
            return connection.execute(sql, values).fetchall()

    # Install first; no database is created just by displaying setup.
    code, _, root_meta = request('index.php')
    check(code == 303 and 'Location: https://short.example.test/install.php' in root_meta['headers'], 'fresh homepage sends visitors to installation')
    code, _, _ = request('dashboard.php')
    check(code == 303, 'dashboard is gated until installation')
    code, html, meta = request('install.php')
    check(code == 200 and 'Set up shortURL' in html, 'dedicated setup page renders')
    check('id="install-form"' in html and 'Your server is ready' in html, 'installer shows form and readiness checks')
    check(not (work / 'config.json').exists(), 'viewing the installer does not publish configuration')
    check(not (work / 'storage/shorturl.sqlite').exists(), 'viewing the installer does not initialize data')
    setup_key_path = work / 'storage/setup-key'
    setup_key = setup_key_path.read_text().strip()
    check(len(setup_key) == 64 and setup_key not in html, 'installation key is private and never rendered in the setup page')
    check(setup_key_path.stat().st_mode & 0o077 == 0, 'installation key has private file permissions')
    setup_command = subprocess.run(['php', 'bin/console.php', 'setup:key'], capture_output=True, text=True, cwd=ROOT, env=env, timeout=15)
    check(setup_command.returncode == 0 and setup_command.stdout.strip() == setup_key, 'local CLI retrieves the existing installation key without rotating it')
    check(not (work / 'storage/shorturl.sqlite').exists(), 'retrieving the installation key does not initialize data')
    code, data, _ = request(query={'resource': 'links'})
    check(code == 503 and data['error']['code'] == 'setup_required', 'API locked until installed')
    code, _, _ = request('install.php', 'POST', form={'csrf': 'bad'})
    check(code == 403, 'installer requires CSRF')
    install_form = {
        'csrf': meta['csrf'], 'setup_key': setup_key, 'site_name': 'Test shortURL', 'username': 'admin',
        'password': 'a-test-password-2026', 'password_confirm': 'a-test-password-2026',
        'base_url': 'https://short.example.test', 'default_theme': 'light'}
    code, html, _ = request('install.php', 'POST', session=meta['session'], form={**install_form, 'setup_key': ''})
    check(code == 403 and not (work / 'config.json').exists(), 'public setup and valid CSRF alone cannot claim the administrator account')
    code, _, _ = request('install.php', 'POST', session=meta['session'], form={**install_form, 'setup_key': '0' * 64})
    check(code == 403 and not (work / 'storage/shorturl.sqlite').exists(), 'wrong installation key leaves the database uncreated')
    code, _, _ = request('install.php', 'POST', session=meta['session'], form={**install_form, 'password': 'invalid\0password', 'password_confirm': 'invalid\0password'})
    check(code == 422 and not (work / 'config.json').exists(), 'null-byte setup password returns validation error instead of a server exception')
    code, _, _ = request('install.php', 'POST', session=meta['session'], form={**install_form, 'password_confirm': 'mismatch'})
    check(code == 422 and not (work / 'config.json').exists(), 'password mismatch leaves configuration uncreated')
    check(not (work / 'storage/shorturl.sqlite').exists(), 'invalid setup leaves the database uncreated')
    code, html, _ = request('install.php', 'POST', session=meta['session'], form={**install_form, 'base_url': 'javascript:alert(1)'})
    check(code == 422 and 'site_name' in html, 'invalid URL stays on editable installation screen')
    code, _, meta = request('install.php', 'POST', session=meta['session'], form=install_form)
    check(code == 303 and 'Location: https://short.example.test/dashboard.php' in meta['headers'], 'installation signs in and opens the dashboard')
    session, csrf = meta['session'], meta['csrf']
    settings = json.loads((work / 'config.json').read_text())
    check(settings['site']['name'] == 'Test shortURL' and settings['site']['default_theme'] == 'light', 'installer saves site identity and theme')
    check(settings['database']['driver'] == 'sqlite', 'installation uses SQLite automatically')
    check(db_query('SELECT short FROM links') == [('legacy',)], 'valid legacy link migrated; unsafe URL skipped')
    check(db_query('SELECT COUNT(*) FROM visits')[0][0] == 1, 'legacy click history migrated')
    check((work / 'urls.json').read_text() == original, 'original JSON untouched')
    check('a-test-password-2026' not in (work / 'config.json').read_text(), 'password stored as hash')
    check(settings['secret'] and settings['admin']['password_hash'], 'setup initializes authentication and secret')
    check(not setup_key_path.exists(), 'successful installation removes the installation key')
    check(meta['cookies'][-1]['options']['domain'] == '' and meta['cookies'][-1]['options']['secure'], 'administrator handoff reissues a host-only secure cookie')
    check((work / 'config.json').stat().st_mode & 0o077 == 0, 'config file is private')
    code, html, _ = request('dashboard.php', session=session)
    check(code == 200 and 'Link library' in html and 'id="settings-form"' in html, 'management UI renders after installation')
    check('Setup complete.' in html, 'first dashboard visit confirms successful setup')
    check('Custom name, title, or expiry' in html and 'API guide and examples' in html, 'dashboard groups optional controls')
    code, html, _ = request('dashboard.php', session=session)
    check('Setup complete.' not in html, 'welcome message appears only once')
    check(db_query('SELECT COUNT(*) FROM visits')[0][0] == 1, 'migration is idempotent')
    before = (work / 'config.json').read_text()
    code, html, _ = request('install.php')
    check(code == 303 and 'install-form' not in html, 'completed installation hides the installer')
    code, _, _ = request('install.php', 'POST', form={**install_form, 'site_name': 'Overwrite attempt'})
    check(code == 303 and (work / 'config.json').read_text() == before, 'installer cannot overwrite a completed configuration')
    setup_command = subprocess.run(['php', 'bin/console.php', 'setup:key'], capture_output=True, text=True, cwd=ROOT, env=env, timeout=15)
    check(setup_command.returncode == 1 and not setup_key_path.exists(), 'installation key command is disabled after installation')
    (work / 'config.json').write_text(json.dumps({**settings, 'site': {**settings['site'], 'base_url': 'http://short.example.test'}}))
    code, _, cookie_meta = request('dashboard.php', php_options=['-d', 'session.cookie_domain=.example.test', '-d', 'session.cookie_lifetime=86400'])
    check(code == 200 and cookie_meta['cookie_params']['domain'] == '', 'session cookie does not inherit a shared parent domain from PHP hosting')
    check(cookie_meta['cookie_params']['lifetime'] == 0 and cookie_meta['cookie_params']['secure'], 'HTTPS transport keeps cookies secure even with an HTTP canonical URL')
    check(cookie_meta['cookie_params']['httponly'] and cookie_meta['cookie_params']['samesite'] == 'Strict', 'session cookies retain HttpOnly and Strict SameSite flags')
    check(cookie_meta['trans_sid'] == '0' and cookie_meta['display_errors'] == '0', 'session URL rewriting and public PHP diagnostics are disabled')
    (work / 'config.json').write_text(before)

    def admin(resource, method='GET', body=None, item=None, extra=None):
        query = {'resource': resource}
        if item is not None:
            query['id'] = str(item)
        query.update(extra or {})
        return request(method=method, query=query, body=body, session=session, csrf=csrf)

    code, _, _ = admin('settings', 'PATCH', {'site': {'base_url': ''}})
    check(code == 422 and (work / 'config.json').read_text() == before, 'installed canonical URL cannot be cleared to trust an arbitrary Host header')

    code, _, _ = request(method='POST', query={'resource': 'keys'}, session=session,
                         body={'name': 'no-csrf', 'scopes': ['links:read']})
    check(code == 403, 'session mutations require CSRF')
    code, data, _ = admin('keys', 'POST', {'name': 'integration', 'scopes': ['links:read', 'links:write', 'stats:read']})
    key_id, token = data['data']['id'], data['data']['token']
    check(code == 201 and token.startswith('su_'), 'scoped API key created')
    check(token not in str(db_query('SELECT * FROM api_keys')), 'raw API token never stored')
    code, data, _ = admin('keys')
    check('token' not in data['data'][0] and 'key_hash' not in data['data'][0], 'listing keys never reveals hashes or tokens')
    code, data, _ = admin('keys', 'POST', {'name': 'read only', 'scopes': ['links:read']})
    read_token = data['data']['token']
    code, data, _ = request(query={'resource': 'links'}, token=read_token)
    check(code == 200 and data['pagination']['total'] == 1, 'read key can list links')
    code, _, _ = request(method='POST', query={'resource': 'links'}, token=read_token, body={'url': 'https://example.com'})
    check(code == 403, 'read key cannot create links')
    code, _, _ = request(query={'resource': 'stats'}, token=read_token)
    check(code == 403, 'read key cannot read stats without scope')
    code, _, _ = request(query={'resource': 'settings'}, token=token)
    check(code == 401, 'API token cannot access administrator settings')
    code, _, _ = request(query={'resource': 'links'})
    check(code == 401, 'anonymous list denied')
    code, _, _ = request(query={'resource': 'links'}, extra_headers={'X-API-Key': token})
    check(code == 200, 'X-API-Key header is supported')

    def create(body, **kwargs):
        return request(method='POST', query={'resource': 'links'}, body=body, token=token, **kwargs)

    code, data, _ = create({'url': 'https://example.com/path?q=hello', 'short': 'Hello_2026', 'title': '<script>unsafe</script>'})
    link = data['data']
    check(code == 201 and link['shortLink'] == 'https://short.example.test/Hello_2026', 'custom short URL created')
    code, data, _ = create({'url': 'https://example.com/other', 'short': 'Hello_2026'})
    check(code == 409 and data['error']['code'] == 'short_exists', 'collision returns 409 and does not overwrite')
    code, _, _ = create({'url': 'https://example.com', 'short': 'hello_2026'})
    check(code == 201, 'short names remain case sensitive')
    for bad_url in ['javascript:alert(1)', 'data:text/html,hello', 'https://user:pass@example.com', 'https://example.com/\r\nHeader:x', 'not a url']:
        code, _, _ = create({'url': bad_url})
        check(code == 422, f'unsafe URL rejected: {bad_url!r}')
    for short in ['api', 'storage', 'dashboard', 'install', 'EXTENSIONS', 'BACKUPS', 'two words', '../escape']:
        code, _, _ = create({'url': 'https://example.com', 'short': short})
        check(code == 422, f'reserved/invalid short rejected: {short}')
    code, data, _ = create({'url': 'https://example.com/random'})
    check(code == 201 and settings['generation']['min_length'] <= len(data['data']['short']) <= settings['generation']['max_length'], 'configured random generation range')
    code, data, _ = create({'url': 'https://example.com/zero', 'short': '0'})
    check(code == 201 and data['data']['short'] == '0', 'numeric zero custom name is preserved')
    code, _, _ = create({'url': 'https://example.com/null', 'is_active': None})
    check(code == 422, 'null is not accepted as a boolean')
    code, _, _ = request(method='POST', query={'resource': 'links'}, token=token, raw_body='{broken')
    check(code == 400, 'malformed JSON returns 400')
    code, data, _ = request(method='POST', query={'resource': 'links'}, token=token, raw_body='{}')
    check(code == 422 and data['error']['code'] == 'invalid_url', 'empty JSON object receives field validation')
    code, _, _ = create({'url': 'https://example.com', 'title': 'x' * 1048576})
    check(code == 413, 'oversized body rejected')
    code, _, _ = create({'url': 'https://example.com', 'expires_at': '2027-02-30T10:00:00Z'})
    check(code == 422, 'impossible expiry rejected')
    code, _, _ = create({'url': 'https://example.com', 'expires_at': '2027-01-01T10:00'})
    check(code == 422, 'expiry requires timezone')
    code, data, _ = create({'url': 'https://example.com/time', 'expires_at': '2027-01-01T10:00:00+02:00'})
    check(code == 201 and data['data']['expires_at'] == '2027-01-01T08:00:00Z', 'expiry timezone normalized')

    # Idempotent retries and collisions under concurrent entrypoint processes.
    idem_headers = {'Idempotency-Key': 'same-operation'}
    code, first, _ = create({'url': 'https://example.com/idempotent'}, extra_headers=idem_headers.copy())
    code, retry, _ = create({'url': 'https://example.com/idempotent'}, extra_headers=idem_headers.copy())
    check(first['data']['id'] == retry['data']['id'], 'idempotent retry returns same link')
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        results = list(pool.map(lambda _: create({'url': 'https://example.com/concurrent-retry'}, extra_headers={'Idempotency-Key': 'parallel-retry'}), range(4)))
    check(all(row[0] == 201 for row in results) and len({row[1]['data']['id'] for row in results}) == 1, 'concurrent idempotent requests create one link')
    code, _, _ = create({'url': 'https://example.com/different'}, extra_headers=idem_headers.copy())
    check(code == 409, 'idempotency body mismatch returns conflict')
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        results = list(pool.map(lambda _: create({'url': 'https://example.com/concurrent', 'short': 'concurrent'}), range(4)))
    check(sorted(row[0] for row in results) == [201, 409, 409, 409], 'concurrent collision creates exactly one link')

    # Search, pagination, update, and redirect analytics.
    code, data, _ = request(query={'resource': 'links', 'q': 'Hello_2026', 'per_page': '1'}, token=token)
    check(code == 200 and len(data['data']) == 1 and data['pagination']['total'] == 2, 'search and pagination work')
    code, data, _ = request(query={'resource': 'links', 'q': '%'}, token=token)
    check(code == 200 and data['pagination']['total'] == 0, 'SQL LIKE wildcards escaped')
    code, _, _ = request(query={'resource': 'links', 'page': '0'}, token=token)
    check(code == 422, 'invalid pagination rejected')
    code, data, _ = request(method='PATCH', query={'resource': 'links', 'id': str(link['id'])},
                            token=token, body={'url': 'https://example.org/new', 'title': 'Updated', 'redirect_code': 307})
    check(code == 200 and data['data']['url'] == 'https://example.org/new', 'link updated')
    code, _, redirect_meta = request('index.php', query={'short': 'Hello_2026'}, extra_headers={'Referer': 'https://ref.example/private?secret=token'})
    check(code == 307, 'custom redirect status applied')
    check('Referrer-Policy: no-referrer' in redirect_meta['headers'], 'short-link redirects suppress referrer disclosure')
    row = db_query('SELECT ip, visitor_hash, referrer FROM visits WHERE link_id = ?', (link['id'],))[0]
    check(row[0] is None and len(row[1]) == 64 and row[2] == 'https://ref.example', 'private local visitor tracking')
    visits = db_query('SELECT COUNT(*) FROM visits')[0][0]
    code, _, _ = request('index.php', 'HEAD', query={'short': 'Hello_2026'})
    check(code == 307 and db_query('SELECT COUNT(*) FROM visits')[0][0] == visits, 'HEAD redirects without inflating clicks')
    code, _, _ = request('index.php', 'POST', query={'short': 'Hello_2026'})
    check(code == 405, 'redirect rejects non-read methods')
    code, data, _ = request(query={'resource': 'stats', 'link_id': str(link['id']), 'days': '7'}, token=token)
    check(code == 200 and data['data']['summary']['total_clicks'] == 1 and len(data['data']['daily']) == 7, 'per-link stats and complete daily series')
    request(method='PATCH', query={'resource': 'links', 'id': str(link['id'])}, token=token, body={'is_active': False})
    code, _, _ = request('index.php', query={'short': 'Hello_2026'})
    check(code == 410, 'disabled link returns 410')
    code, _, _ = create({'url': 'https://example.com/expired', 'short': 'expired-test', 'expires_at': '2020-01-01T00:00:00Z'})
    code, _, _ = request('index.php', query={'short': 'expired-test'})
    check(code == 410, 'expired link returns 410')
    code, data, _ = request(query={'resource': 'links', 'status': 'expired'}, token=token)
    check(code == 200 and any(row['short'] == 'expired-test' for row in data['data']), 'expiry filter works')
    code, _, _ = request('index.php', query={'short': 'missing'})
    check(code == 404, 'missing link returns 404')

    # Bulk partial failures, API aliases, JSON configuration, deduplication.
    code, data, _ = request(method='POST', query={'route': 'links/bulk'}, token=token,
                            body={'links': [{'url': 'https://example.com/bulk'}, {'url': 'bad'}]})
    check(code == 200 and len(data['data']['created']) == 1 and data['data']['errors'][0]['index'] == 1, 'bulk reports per-item errors')
    code, data, _ = request('url.php', 'POST', token=token, body={'url': 'https://example.com/alias'})
    check(code == 201 and data['shortLink'] == data['data']['shortLink'], 'creation alias preserves original response fields')
    code, _, _ = request('url.php', query={'url': 'https://example.com', 'key': token})
    check(code == 405, 'legacy GET creation disabled by default')
    code, data, _ = admin('settings', 'PATCH', {'generation': {'prefix': 'go-', 'min_length': 4, 'max_length': 4, 'alphabet': 'abcd', 'deduplicate': True}})
    check(code == 200, 'settings updated through authenticated dashboard API')
    code, data, _ = create({'url': 'https://example.com/configurable'})
    check(code == 201 and data['data']['short'].startswith('go-') and len(data['data']['short']) == 7, 'JSON generation settings applied')
    reuse_id = data['data']['id']
    code, data, _ = create({'url': 'https://example.com/configurable'})
    check(code == 200 and data['data']['reused'] and data['data']['id'] == reuse_id, 'optional destination deduplication')
    code, _, _ = admin('settings', 'PATCH', {'generation': {'alphabet': 'aa'}})
    check(code == 422, 'invalid JSON settings do not save')
    check(json.loads((work / 'config.json').read_text())['generation']['alphabet'] == 'abcd', 'invalid settings leave configuration intact')
    code, data, _ = admin('settings')
    check('secret' not in data['data'] and 'admin' not in data['data'] and 'password' not in data['data']['database']['mysql'], 'settings response redacts secrets')
    admin('settings', 'PATCH', {'generation': {'allow_custom': False}})
    code, _, _ = create({'url': 'https://example.com/no-custom', 'short': 'custom'})
    check(code == 422, 'custom name policy enforced by API')
    admin('settings', 'PATCH', {'api': {'allow_legacy_get': True}})
    code, data, _ = request('url.php', query={'url': 'https://example.com/legacy-api', 'key': token})
    check(code == 201 and data['success'], 'explicit legacy compatibility mode works')
    admin('settings', 'PATCH', {'api': {'allow_legacy_get': False}, 'analytics': {'enabled': False}})
    visits = db_query('SELECT COUNT(*) FROM visits')[0][0]
    request('index.php', query={'short': 'legacy'})
    check(db_query('SELECT COUNT(*) FROM visits')[0][0] == visits, 'tracking can be disabled without affecting redirects')
    with sqlite3.connect(work / 'storage/shorturl.sqlite') as connection:
        connection.execute("INSERT INTO visits (short, url, ts) VALUES ('old', 'https://example.com', '2000-01-01T00:00:00Z')")
    admin('settings', 'PATCH', {'analytics': {'enabled': True, 'retention_days': 1}})
    request('index.php', query={'short': 'legacy'})
    check(db_query("SELECT COUNT(*) FROM visits WHERE short = 'old'")[0][0] == 0, 'configured retention removes old history')
    check(db_query('SELECT COUNT(*) FROM visits WHERE link_id = ?', (link['id'],))[0][0] == 1, 'retention preserves recent history')
    code, _, _ = request(method='DELETE', query={'resource': 'links', 'id': str(link['id'])}, token=token)
    check(code == 200 and db_query('SELECT COUNT(*) FROM visits WHERE link_id = ?', (link['id'],))[0][0] == 1, 'deleting link preserves stats')
    code, _, _ = request('index.php', query={'short': 'Hello_2026'})
    check(code == 404, 'deleted link no longer redirects')
    code, _, _ = admin('database', 'POST', {'action': 'migrate_mysql'})
    check(code in (422, 500) and json.loads((work / 'config.json').read_text())['database']['driver'] == 'sqlite', 'failed optional MySQL import keeps SQLite active')

    # Revocation, rate limits, session expiry, authentication.
    code, _, _ = admin('keys', 'DELETE', item=key_id)
    code, _, _ = request(query={'resource': 'links'}, token=token)
    check(code == 401, 'revoked key rejected immediately')
    code, data, _ = admin('keys', 'POST', {'name': 'limited', 'scopes': ['links:read']})
    limited = data['data']['token']
    admin('settings', 'PATCH', {'api': {'requests_per_minute': 1}})
    code1, _, _ = request(query={'resource': 'links'}, token=limited)
    code2, _, _ = request(query={'resource': 'links'}, token=limited)
    check(code1 == 200 and code2 == 429, 'API key rate limit enforced')
    code, _, _ = admin('settings', 'PATCH', {'new_password': ' replacement-test-2026 ', 'current_password': 'wrong'})
    check(code == 403, 'password change verifies current password')
    code, data, _ = admin('settings', 'PATCH', {'new_password': 'invalid\0password', 'current_password': 'a-test-password-2026'})
    check(code == 422 and data['error']['code'] == 'invalid_password', 'null-byte password changes are rejected without changing credentials')
    code, data, new_meta = admin('settings', 'PATCH', {'new_password': ' replacement-test-2026 ', 'current_password': 'a-test-password-2026'})
    check(code == 200 and data['data']['csrf_token'] != csrf, 'password change rotates session and CSRF token')
    code, _, _ = admin('settings')
    check(code == 401, 'old session invalid after password change')
    code, _, login_meta = request('dashboard.php')
    code, _, login_meta = request('dashboard.php', 'POST', session=login_meta['session'], form={
        'action': 'login', 'csrf': login_meta['csrf'], 'username': 'admin', 'password': ' replacement-test-2026 '})
    check(code == 303, 'updated password signs in with whitespace preserved')
    code, _, _ = request('dashboard.php', 'POST', session=login_meta['session'], form={'action': 'logout', 'csrf': login_meta['csrf']})
    check(code == 303, 'administrator can sign out')

    # Development router protects persistence and private implementation files.
    for uri in ['/config.json', '/config.json.bak', '/storage/setup-key', '/storage/shorturl.sqlite-wal', '/app/bootstrap.php', '/.git/config', '/urlgen.sh', '/tests/integration.py',
                '/private.JSON', '/export.SQLITE3-WAL', '/export.sqlite-wal.bak', '/settings.json~', '/config-local.ini', '/export.db.old', '/urlgen.sh~', '/api.php.bak', '/router.php/path-info']:
        code, _, _ = request('router.php', uri=uri)
        check(code == 403, f'development router protects {uri}')
    status = subprocess.run(['php', 'bin/console.php', 'status'], capture_output=True, text=True, cwd=ROOT, env=env, timeout=15)
    check(status.returncode == 0 and json.loads(status.stdout)['links'] > 0, 'CLI status works')

    # Failed installations remain recoverable and never publish a partial account.
    saved_env = env
    with tempfile.TemporaryDirectory(prefix='shorturl-installer-errors-') as faults:
        fault_dir = Path(faults)
        env = {**os.environ, 'SHORTURL_CONFIG': str(fault_dir / 'config.json'),
               'SHORTURL_DATA_DIR': str(fault_dir / 'storage'), 'SHORTURL_LEGACY_DIR': faults}
        code, html, _ = request('install.php', php_options=['-n'])
        check(code == 503 and 'Enable the PHP PDO and PDO SQLite' in html, 'missing SQLite extension produces a useful setup screen')
        check('disabled' in html and not (fault_dir / 'config.json').exists(), 'missing requirements disable installation')
        status = subprocess.run(['php', 'bin/console.php', 'status'], capture_output=True, text=True, cwd=ROOT, env=env, timeout=15)
        check(status.returncode == 0 and not json.loads(status.stdout)['configured'], 'CLI status identifies an uninstalled site')
        check(not (fault_dir / 'storage/shorturl.sqlite').exists(), 'pre-install status does not initialize a database')
        (fault_dir / 'config.json').write_text('{broken JSON')
        code, html, _ = request('install.php')
        check(code == 503 and 'Existing configuration will not be overwritten.' in html, 'invalid JSON is explained by the installer')
        code, _, metadata = request('dashboard.php')
        check(code == 303 and any(header.endswith('/install.php') for header in metadata['headers']), 'broken configuration routes the dashboard to recovery')
        check((fault_dir / 'config.json').read_text() == '{broken JSON', 'invalid configuration preserved')
        (fault_dir / 'config.json').unlink()
        (fault_dir / 'storage').mkdir(exist_ok=True)
        (fault_dir / 'storage/sessions').write_text('not a directory')
        code, html, _ = request('install.php')
        check(code == 503 and 'A few things need attention' in html and 'disabled' in html, 'blocked session storage is reported before setup')
        (fault_dir / 'storage/sessions').unlink()
        env['SHORTURL_CONFIG'] = str(fault_dir / 'missing-parent/config.json')
        code, html, _ = request('install.php')
        check(code == 503 and 'Allow the PHP service account to create and replace config.json' in html, 'unavailable configuration directory is actionable')
        env['SHORTURL_CONFIG'] = str(fault_dir / 'config.json')
        (fault_dir / 'urls.json').write_text('{broken legacy JSON')
        code, _, setup_meta = request('install.php', script_name='/go/install.php')
        check(code == 200, 'installer supports a subdirectory')
        form = {**install_form, 'csrf': setup_meta['csrf'], 'setup_key': (fault_dir / 'storage/setup-key').read_text().strip(), 'base_url': 'https://short.example.test/go'}
        code, html, _ = request('install.php', 'POST', form=form, session=setup_meta['session'], script_name='/go/install.php')
        check(code == 500 and 'Installation could not finish.' in html, 'failed import is shown inside a retryable setup form')
        check(not (fault_dir / 'config.json').exists(), 'failed database initialization does not create administrator credentials')
        (fault_dir / 'urls.json').write_text(json.dumps({'restored': {'url': 'https://example.com/restored'}}))
        code, _, setup_meta = request('install.php', 'POST', form=form, session=setup_meta['session'], script_name='/go/install.php')
        check(code == 303 and 'Location: https://short.example.test/go/dashboard.php' in setup_meta['headers'], 'repaired setup succeeds and uses subdirectory redirects')
        code, data, _ = request(query={'resource': 'links'}, session=setup_meta['session'])
        check(code == 200 and data['data'][0]['shortLink'] == 'https://short.example.test/go/restored', 'setup retry imports links once with the correct base path')
        check(json.loads((fault_dir / 'config.json').read_text())['admin']['username'] == 'admin', 'retry completes administrator configuration')
    with tempfile.TemporaryDirectory(prefix='shorturl-installer-race-') as race_dir:
        env = {**os.environ, 'SHORTURL_CONFIG': str(Path(race_dir) / 'config.json'),
               'SHORTURL_DATA_DIR': str(Path(race_dir) / 'storage'), 'SHORTURL_LEGACY_DIR': race_dir}
        setup_sessions = [request('install.php')[2] for _ in range(4)]
        race_setup_key = (Path(race_dir) / 'storage/setup-key').read_text().strip()
        def competing_setup(entry):
            index, metadata = entry
            return request('install.php', 'POST', session=metadata['session'], form={
                **install_form, 'csrf': metadata['csrf'], 'setup_key': race_setup_key, 'username': f'admin{index}', 'site_name': f'Site {index}'})
        with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
            attempts = list(pool.map(competing_setup, enumerate(setup_sessions)))
        check(all(result[0] in (303, 409) for result in attempts), 'simultaneous installers finish or detect the completed installation')
        completed = json.loads((Path(race_dir) / 'config.json').read_text())
        winner = int(completed['admin']['username'][-1])
        check(completed['site']['name'] == f'Site {winner}', 'concurrent installer publishes one coherent configuration')
        dashboards = [request('dashboard.php', session=result[2]['session'])[1] for result in attempts]
        check(sum('Link library' in html for html in dashboards) == 1, 'only the winning installer session becomes administrator')
    env = saved_env

print(f'PASS: {checks} integration checks (isolated PHP entrypoints; no network or production data).')
