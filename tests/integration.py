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
                token=None, session=None, csrf=None, raw_body=None, extra_headers=None, uri=None):
        headers = extra_headers or {}
        if token:
            headers['Authorization'] = f'Bearer {token}'
        if csrf:
            headers['X-CSRF-Token'] = csrf
        payload = {'script': script, 'method': method, 'query': query or {}, 'headers': headers}
        for key, value in [('body', body), ('form', form), ('session', session), ('raw_body', raw_body), ('uri', uri)]:
            if value is not None:
                payload[key] = value
        result = subprocess.run(['php', '-d', 'display_errors=0', '-d', 'error_reporting=32767',
                                 str(ROOT / 'tests/request.php')], input=json.dumps(payload),
                                capture_output=True, text=True, cwd=ROOT, env=env, timeout=30)
        before, marker, after = result.stderr.partition('TEST_META:')
        if not marker or result.returncode != 0:
            raise AssertionError(f'PHP failed: {result.stderr}\n{result.stdout[:800]}')
        meta = json.loads(after.strip())
        if before.strip() and not (meta['status'] == 500 and before.strip().startswith('shortURL:')):
            raise AssertionError(f'Unexpected PHP diagnostic: {result.stderr}')
        try:
            output = json.loads(result.stdout)
        except json.JSONDecodeError:
            output = result.stdout
        return meta['status'], output, meta

    def db_query(sql, values=()):
        with sqlite3.connect(work / 'storage/shorturl.sqlite') as connection:
            return connection.execute(sql, values).fetchall()

    # First-run setup, automatic migration, and source preservation.
    code, html, meta = request('dashboard.php')
    check(code == 200 and 'Create administrator' in html, 'first-run setup renders')
    check(db_query('SELECT short FROM links') == [('legacy',)], 'valid legacy link migrated; unsafe URL skipped')
    check(db_query('SELECT COUNT(*) FROM visits')[0][0] == 1, 'legacy click history migrated')
    check((work / 'urls.json').read_text() == original, 'original JSON untouched')
    request('dashboard.php')
    check(db_query('SELECT COUNT(*) FROM visits')[0][0] == 1, 'migration is idempotent')
    code, data, _ = request(query={'resource': 'links'})
    check(code == 503 and data['error']['code'] == 'setup_required', 'API locked until configured')
    code, _, _ = request('dashboard.php', 'POST', form={'action': 'setup', 'csrf': 'bad'})
    check(code == 403, 'setup requires CSRF')
    code, _, meta = request('dashboard.php', 'POST', session=meta['session'], form={
        'action': 'setup', 'csrf': meta['csrf'], 'username': 'admin',
        'password': 'a-test-password-2026', 'password_confirm': 'a-test-password-2026',
        'base_url': 'https://short.example.test'})
    check(code == 303, 'administrator setup succeeds')
    session, csrf = meta['session'], meta['csrf']
    settings = json.loads((work / 'config.json').read_text())
    check('a-test-password-2026' not in (work / 'config.json').read_text(), 'password stored as hash')
    check(settings['secret'] and settings['admin']['password_hash'], 'setup initializes authentication and secret')
    check((work / 'config.json').stat().st_mode & 0o077 == 0, 'config file is private')
    code, html, _ = request('dashboard.php', session=session)
    check(code == 200 and 'Link library' in html and 'id="settings-form"' in html, 'management UI renders')

    def admin(resource, method='GET', body=None, item=None, extra=None):
        query = {'resource': resource}
        if item is not None:
            query['id'] = str(item)
        query.update(extra or {})
        return request(method=method, query=query, body=body, session=session, csrf=csrf)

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
    for short in ['api', 'storage', 'dashboard', 'two words', '../escape']:
        code, _, _ = create({'url': 'https://example.com', 'short': short})
        check(code == 422, f'reserved/invalid short rejected: {short}')
    code, data, _ = create({'url': 'https://example.com/random'})
    check(code == 201 and len(data['data']['short']) == 6, 'default random generation')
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
    code, _, _ = request('index.php', query={'short': 'Hello_2026'}, extra_headers={'Referer': 'https://ref.example/private?secret=token'})
    check(code == 307, 'custom redirect status applied')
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
    for uri in ['/config.json', '/config.json.bak', '/storage/shorturl.sqlite-wal', '/app/bootstrap.php', '/.git/config', '/urlgen.sh', '/tests/integration.py']:
        code, _, _ = request('router.php', uri=uri)
        check(code == 403, f'development router protects {uri}')
    status = subprocess.run(['php', 'bin/console.php', 'status'], capture_output=True, text=True, cwd=ROOT, env=env, timeout=15)
    check(status.returncode == 0 and json.loads(status.stdout)['links'] > 0, 'CLI status works')

print(f'PASS: {checks} integration checks (isolated PHP entrypoints; no network or production data).')
