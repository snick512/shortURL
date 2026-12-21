(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  let connected = false;
  let working = false;

  function message(text, error = false) {
    $('status').textContent = text;
    $('status').classList.toggle('error-text', error);
    $('status').setAttribute('role', error ? 'alert' : 'status');
  }

  function controls() {
    $('copy-page').disabled = !connected || working;
    $('copy-entered').disabled = !connected || working;
    $('destination').disabled = working;
    $('custom-short').disabled = working;
  }

  function showResult(result) {
    if (result.shortUrl) {
      $('short-url').value = result.shortUrl;
      $('result').hidden = false;
    }
    if (result.ok && result.copied) message('Short link copied. Ready to paste.');
    else message(result.error?.message || 'The link could not be shortened.', true);
  }

  async function run(command) {
    if (working) return;
    let short;
    try { short = ShortURL.customShortName($('custom-short').value); }
    catch (error) { message(ShortURL.publicError(error).message, true); $('custom-short').focus(); return; }
    working = true;
    controls();
    $('result').hidden = true;
    $('short-url').value = '';
    message('Creating your short link…');
    try {
      const result = await chrome.runtime.sendMessage({target: 'background', ...command, short});
      if (!result) throw new Error();
      showResult(result);
      if (result.ok) $('custom-short').value = '';
    } catch { message('The extension could not complete the request. Reopen it and try again.', true); }
    finally { working = false; controls(); }
  }

  $('copy-page').addEventListener('click', () => run({type: 'COPY_PAGE'}));
  $('url-form').addEventListener('submit', event => {
    event.preventDefault();
    const url = $('destination').value;
    run({type: 'COPY_URL', url});
  });
  $('copy-again').addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText($('short-url').value);
      await chrome.runtime.sendMessage({target: 'background', type: 'CLEAR_RECOVERY'});
      message('Short link copied.');
    } catch {
      $('short-url').focus(); $('short-url').select();
      message('Use your browser’s Copy command on the selected short link.', true);
    }
  });
  $('options').addEventListener('click', () => chrome.runtime.openOptionsPage());

  // Opening this popup does NOT query tabs or inspect the current page. These
  // reads concern only extension configuration and an explicitly triggered job.
  (async () => {
    await chrome.storage.local.setAccessLevel({accessLevel: 'TRUSTED_CONTEXTS'});
    const data = await chrome.storage.local.get(ShortURL.SETTINGS_KEY);
    const saved = data[ShortURL.SETTINGS_KEY];
    connected = Boolean(saved?.endpoint && saved?.apiKey);
    ShortURL.applyTheme(saved?.theme);
    $('setup-note').hidden = connected;
    if (connected) {
      try { $('server-label').textContent = new URL(saved.endpoint).host; } catch { connected = false; $('setup-note').hidden = false; }
    }
    controls();
    const response = await chrome.runtime.sendMessage({target: 'background', type: 'STATUS'});
    if (response?.status?.shortUrl) showResult({ok: true, copied: false, shortUrl: response.status.shortUrl, error: response.status.error});
    else if (response?.status?.phase === 'error') message(response.status.error?.message || 'The last action could not finish.', true);
    else if (response?.status?.phase === 'working') message('A short link is being created.');
  })().catch(() => message('Open connection settings to configure shortURL.', true));
})();
