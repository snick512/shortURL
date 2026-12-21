/* All URL access and requests originate in explicit copy commands below. */
'use strict';
importScripts('shared.js');

const {SETTINGS_KEY, DEFAULT_TITLE, MENU, UserError} = ShortURL;
const storageReady = chrome.storage.local.setAccessLevel({accessLevel: 'TRUSTED_CONTEXTS'});
storageReady.catch(() => {});
let busy = false;
let activeRequest = null;
let status = {phase: 'idle'};
let recoveryTimer = null;

function menuCall(method, ...args) {
  return new Promise((resolve, reject) => {
    chrome.contextMenus[method](...args, () => {
      const error = chrome.runtime.lastError;
      if (error) reject(new Error('Context menu could not be configured.')); else resolve();
    });
  });
}

async function installMenus() {
  const contexts = ['page', 'link', 'frame', 'selection', 'editable', 'image', 'video', 'audio'];
  await menuCall('removeAll');
  await menuCall('create', {id: MENU.root, title: 'shortURL', contexts, documentUrlPatterns: ['https://*/*', 'http://*/*']});
  await menuCall('create', {id: MENU.link, parentId: MENU.root, title: 'Copy link URL', contexts: ['link'], targetUrlPatterns: ['https://*/*', 'http://*/*']});
  await menuCall('create', {id: MENU.selection, parentId: MENU.root, title: 'Copy selected URL', contexts: ['selection']});
  await menuCall('create', {id: MENU.page, parentId: MENU.root, title: 'Copy page URL', contexts});
  await menuCall('create', {id: 'shorturl-separator', parentId: MENU.root, type: 'separator', contexts});
  await menuCall('create', {id: MENU.options, parentId: MENU.root, title: 'Connection settings', contexts});
}

function clearRecovery() {
  if (recoveryTimer) clearTimeout(recoveryTimer);
  recoveryTimer = null;
  if (status.shortUrl) delete status.shortUrl;
}

async function displayStatus(next) {
  status = next;
  const captions = {idle: '', working: '…', copied: '✓', error: '!'};
  const colors = {idle: '#171a1c', working: '#9b80e8', copied: '#588422', error: '#b94848'};
  const title = next.phase === 'copied' ? 'shortURL — Short link copied' : next.phase === 'working' ? 'shortURL — Creating your short link' : next.phase === 'error' ? 'shortURL — Open the extension for help' : DEFAULT_TITLE;
  // Badges and titles never include a page URL or other browsing information.
  await Promise.allSettled([
    chrome.action.setBadgeText({text: captions[next.phase] || ''}),
    chrome.action.setBadgeBackgroundColor({color: colors[next.phase] || colors.idle}),
    chrome.action.setTitle({title})
  ]);
}

async function copyToClipboard(text) {
  // Modern Chrome can write directly from the worker. Older supported versions
  // use the bundled offscreen page, without injecting anything into a website.
  if (globalThis.navigator?.clipboard?.writeText) {
    try { await navigator.clipboard.writeText(text); return; } catch { /* Use the compatibility path below. */ }
  }
  const documentUrl = chrome.runtime.getURL('offscreen.html');
  const contexts = await chrome.runtime.getContexts({contextTypes: ['OFFSCREEN_DOCUMENT'], documentUrls: [documentUrl]});
  if (!contexts.length) {
    await chrome.offscreen.createDocument({url: 'offscreen.html', reasons: ['CLIPBOARD'], justification: 'Copy the short link explicitly requested by the user.'});
  }
  try {
    const response = await chrome.runtime.sendMessage({target: 'offscreen', type: 'COPY', text});
    if (!response?.ok) throw new Error('Clipboard write failed.');
  } finally {
    try { await chrome.offscreen.closeDocument(); } catch { /* It may already have closed. */ }
  }
}

async function configuredSettings() {
  await storageReady;
  const data = await chrome.storage.local.get(SETTINGS_KEY);
  const saved = data[SETTINGS_KEY];
  if (!saved?.endpoint || !saved?.apiKey) throw new UserError('not_configured', 'Connect your shortURL server in connection settings first.');
  const settings = ShortURL.settingsFromInput(saved.endpoint, saved.apiKey, saved.theme);
  if (!await chrome.permissions.contains({origins: [ShortURL.hostPermission(settings.endpoint)]})) {
    throw new UserError('permission_required', 'Server access was not granted or has been removed. Save your connection settings to grant it.');
  }
  return settings;
}

async function requestShortLink(url, short, settings, signal) {
  let response;
  try {
    response = await fetch(settings.endpoint, {
      method: 'POST',
      headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'Authorization': `Bearer ${settings.apiKey}`, 'Idempotency-Key': crypto.randomUUID()},
      body: JSON.stringify(short === '' ? {url} : {url, short}),
      credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', signal
    });
  } catch (error) {
    if (signal.aborted) throw new UserError('request_cancelled', 'The request timed out or was cancelled. Check your server before trying again.');
    throw new UserError('network_error', 'Could not reach the API directly. Check the saved address, HTTPS certificate, and server availability. API redirects are not followed.');
  }
  let payload;
  try { payload = await response.json(); } catch {
    if (!response.ok) throw ShortURL.apiError(response.status, null);
    throw new UserError('invalid_response', 'The server did not return a shortURL JSON response. Check the API address.');
  }
  if (!response.ok || payload?.success !== true) throw ShortURL.apiError(response.status, payload);
  const result = payload.data?.shortLink ?? payload.shortLink;
  try { return ShortURL.targetURL(result); } catch {
    throw new UserError('invalid_response', 'The server returned an invalid short link. Check its public base URL setting.');
  }
}

async function shortenAndCopy(value, customName = '') {
  if (busy) throw new UserError('busy', 'A short link is already being created. Wait for it to finish.');
  busy = true;
  clearRecovery();
  let timeout;
  let shortUrl = null;
  try {
    const url = ShortURL.targetURL(value);
    const short = ShortURL.customShortName(customName);
    const settings = await configuredSettings();
    await displayStatus({phase: 'working'});
    activeRequest = new AbortController();
    timeout = setTimeout(() => activeRequest?.abort(), 15000);
    shortUrl = await requestShortLink(url, short, settings, activeRequest.signal);
    clearTimeout(timeout);
    try { await copyToClipboard(shortUrl); } catch {
      const error = new UserError('clipboard_failed', 'Your short link was created, but Chrome could not copy it. Copy the link below; no new API request is needed.');
      await displayStatus({phase: 'error', error: ShortURL.publicError(error), shortUrl});
      // Only the already-created SHORT URL is retained for manual recovery.
      // It is erased in 60 seconds, on another action, or when the worker stops.
      recoveryTimer = setTimeout(() => { clearRecovery(); }, 60000);
      return {ok: true, copied: false, shortUrl, error: ShortURL.publicError(error)};
    }
    await displayStatus({phase: 'copied'});
    return {ok: true, copied: true, shortUrl};
  } catch (error) {
    const safe = ShortURL.publicError(error);
    await displayStatus({phase: 'error', error: safe});
    return {ok: false, error: safe};
  } finally {
    clearTimeout(timeout);
    activeRequest = null;
    busy = false;
    // No source URLs, response bodies, or keys are stored as job history.
  }
}

async function copyCurrentPage(customName = '') {
  if (busy) throw new UserError('busy', 'A short link is already being created. Wait for it to finish.');
  const short = ShortURL.customShortName(customName);
  // This function is called ONLY by an explicit Copy current page command.
  const tabs = await chrome.tabs.query({active: true, currentWindow: true});
  return shortenAndCopy(tabs[0]?.url, short);
}

function trustedPage(sender, page) {
  return sender.id === chrome.runtime.id && sender.url === chrome.runtime.getURL(page);
}

chrome.runtime.onInstalled.addListener(() => installMenus().catch(() => {}));
chrome.runtime.onStartup.addListener(() => installMenus().catch(() => {}));

chrome.contextMenus.onClicked.addListener((info) => {
  if (info.menuItemId === MENU.options) return chrome.runtime.openOptionsPage();
  // linkUrl and pageUrl are supplied by Chrome after the menu item is chosen.
  // Page copying deliberately uses the outer page URL, not a frame's URL.
  if (info.menuItemId === MENU.link) return shortenAndCopy(info.linkUrl).catch(() => {});
  if (info.menuItemId === MENU.selection) return shortenAndCopy(info.selectionText).catch(() => {});
  if (info.menuItemId === MENU.page) return shortenAndCopy(info.pageUrl).catch(() => {});
});

chrome.runtime.onMessage.addListener((message, sender, reply) => {
  if (!message || message.target !== 'background') return false;
  const popup = trustedPage(sender, 'popup.html');
  const options = trustedPage(sender, 'options.html');
  if (!popup && !options) { reply({ok: false, error: {code: 'untrusted_sender', message: 'This command is available only inside shortURL.'}}); return false; }
  const action = async () => {
    if (message.type === 'STATUS' && popup) return {ok: true, status: {...status}};
    if (message.type === 'COPY_PAGE' && popup) return copyCurrentPage(message.short);
    if (message.type === 'COPY_URL' && popup) return shortenAndCopy(message.url, message.short);
    if (message.type === 'CLEAR_RECOVERY' && popup) { clearRecovery(); await displayStatus({phase: 'copied'}); return {ok: true}; }
    if (message.type === 'RESET' && options) { activeRequest?.abort(); clearRecovery(); await displayStatus({phase: 'idle'}); return {ok: true}; }
    throw new UserError('unknown_command', 'This shortURL command is unavailable.');
  };
  action().then(reply, error => reply({ok: false, error: ShortURL.publicError(error)}));
  return true;
});
