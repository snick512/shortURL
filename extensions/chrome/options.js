(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  let previous = null;
  let working = false;

  function message(text, error = false) {
    $('save-status').textContent = text;
    $('save-status').classList.toggle('error-text', error);
    $('save-status').setAttribute('role', error ? 'alert' : 'status');
  }

  function busy(value) {
    working = value;
    $('save').disabled = value; $('forget').disabled = value;
    $('save').setAttribute('aria-busy', String(value));
  }

  $('show-key').addEventListener('change', () => { $('api-key').type = $('show-key').checked ? 'text' : 'password'; });
  $('theme').addEventListener('change', () => ShortURL.applyTheme($('theme').value));
  $('settings-form').addEventListener('submit', async event => {
    event.preventDefault();
    if (working) return;
    let settings;
    try { settings = ShortURL.settingsFromInput($('endpoint').value, $('api-key').value, $('theme').value); }
    catch (error) { message(ShortURL.publicError(error).message, true); return; }
    busy(true);
    try {
      // Request permission directly in the submit gesture, before any awaits
      // unrelated to permissions. No request is made to the API while saving.
      const granted = await chrome.permissions.request({origins: [ShortURL.hostPermission(settings.endpoint)]});
      if (!granted) throw new ShortURL.UserError('permission_required', 'Server access was not granted. Your previous connection has not changed.');
      await chrome.storage.local.setAccessLevel({accessLevel: 'TRUSTED_CONTEXTS'});
      await chrome.storage.local.set({[ShortURL.SETTINGS_KEY]: settings});
      const old = previous;
      previous = settings;
      $('endpoint').value = settings.endpoint;
      $('api-key').value = settings.apiKey;
      if (old?.endpoint && ShortURL.hostPermission(old.endpoint) !== ShortURL.hostPermission(settings.endpoint)) {
        await chrome.permissions.remove({origins: [ShortURL.hostPermission(old.endpoint)]});
      }
      await chrome.runtime.sendMessage({target: 'background', type: 'RESET'});
      message('Connection saved. Your server will be contacted only when you choose a copy command.');
    } catch (error) { message(ShortURL.publicError(error).message, true); }
    finally { busy(false); }
  });

  $('forget').addEventListener('click', async () => {
    if (working) return;
    busy(true);
    try {
      await chrome.runtime.sendMessage({target: 'background', type: 'RESET'});
      await chrome.storage.local.remove(ShortURL.SETTINGS_KEY);
      const granted = await chrome.permissions.getAll();
      if (granted.origins?.length) await chrome.permissions.remove({origins: granted.origins});
      previous = null;
      $('settings-form').reset();
      $('api-key').type = 'password';
      ShortURL.applyTheme('dark');
      message('Connection and API key removed from this profile. Existing links on your server remain available.');
    } catch { message('The connection could not be fully removed. Check Chrome’s extension site-access settings.', true); }
    finally { busy(false); }
  });

  busy(true);
  (async () => {
    await chrome.storage.local.setAccessLevel({accessLevel: 'TRUSTED_CONTEXTS'});
    const data = await chrome.storage.local.get(ShortURL.SETTINGS_KEY);
    previous = data[ShortURL.SETTINGS_KEY] || null;
    if (previous) {
      $('endpoint').value = previous.endpoint || '';
      $('api-key').value = previous.apiKey || '';
      $('theme').value = previous.theme === 'light' ? 'light' : 'dark';
    }
    ShortURL.applyTheme(previous?.theme);
  })().catch(() => message('Stored settings could not be loaded. Reopen this page and try again.', true)).finally(() => busy(false));
})();
