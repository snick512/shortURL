'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {randomUUID} = require('node:crypto');
const {setImmediate: nextTurn} = require('node:timers');
const directory = path.resolve(__dirname, '..');
const source = file => fs.readFileSync(path.join(directory, file), 'utf8');
const fixture = {endpoint: 'https://short.example.test/go/api.php?resource=links', apiKey: 'su_disposable_test_key', theme: 'dark'};
const destination = 'https://example.test/article?keep=this#section';
const resultURL = 'https://short.example.test/go/abc123';
const tick = () => new Promise(resolve => nextTurn(resolve));
let count = 0;
function check(condition, label) { assert.ok(condition, label); count++; }
function event() { return {listeners: [], addListener(fn) { this.listeners.push(fn); }, async emit(...args) { return Promise.all(this.listeners.map(fn => fn(...args))); }}; }

function harness({settings = fixture, allowed = true, directClipboard = true, clipboardFails = false, status = 201, payload, fetchImpl} = {}) {
  let saved = settings ? JSON.parse(JSON.stringify(settings)) : undefined;
  let offscreen = false;
  let timerID = 0;
  const timers = new Map();
  const calls = {fetch: [], tabQueries: 0, clipboard: [], menus: [], storageWrites: [], removed: [], grants: [], titles: [], opened: 0, createdOffscreen: 0, closedOffscreen: 0};
  const chrome = {
    runtime: {id: 'shorturl-test', onInstalled: event(), onStartup: event(), onMessage: event(),
      getURL: file => `chrome-extension://shorturl-test/${file}`,
      getContexts: async () => offscreen ? [{}] : [],
      openOptionsPage: async () => { calls.opened++; },
      sendMessage: async message => {
        assert.equal(message.target, 'offscreen');
        if (clipboardFails) return {ok: false};
        calls.clipboard.push(message.text); return {ok: true};
      }},
    contextMenus: {onClicked: event(), removeAll(callback) { calls.menus.length = 0; callback(); },
      create(properties, callback) { assert.ok(properties.id, 'service-worker menu needs an ID'); calls.menus.push(properties); callback(); }},
    action: {setBadgeText: async () => {}, setBadgeBackgroundColor: async () => {}, setTitle: async value => { calls.titles.push(value.title); }},
    storage: {local: {setAccessLevel: async value => assert.equal(value.accessLevel, 'TRUSTED_CONTEXTS'),
      get: async () => ({shorturlSettings: saved}),
      set: async value => { calls.storageWrites.push(JSON.parse(JSON.stringify(value))); saved = value.shorturlSettings; },
      remove: async key => { assert.equal(key, 'shorturlSettings'); saved = undefined; }}},
    permissions: {contains: async () => allowed,
      request: async value => { calls.grants.push(value); return allowed; },
      remove: async value => { calls.removed.push(value); return true; },
      getAll: async () => ({origins: saved ? [new URL(saved.endpoint).origin+'/*'] : [new URL(fixture.endpoint).origin+'/*']})},
    tabs: {query: async () => {
      calls.tabQueries++;
      return [{get url() { return destination; }, get title() { throw new Error('Page title must not be read.'); }}];
    }},
    offscreen: {createDocument: async args => { assert.deepEqual(args.reasons, ['CLIPBOARD']); offscreen = true; calls.createdOffscreen++; },
      closeDocument: async () => { offscreen = false; calls.closedOffscreen++; }}
  };
  // Cross-realm arrays are intentionally normalized before structural checks.
  chrome.offscreen.createDocument = async args => { assert.equal(JSON.stringify(args.reasons), '["CLIPBOARD"]'); offscreen = true; calls.createdOffscreen++; };
  const context = vm.createContext({chrome, URL, AbortController,
    crypto: {randomUUID},
    navigator: directClipboard ? {clipboard: {writeText: async text => { if (clipboardFails) throw new Error('Unavailable'); calls.clipboard.push(text); }}} : {},
    setTimeout: (fn, ms) => { const id = ++timerID; timers.set(id, {fn, ms}); return id; }, clearTimeout: id => timers.delete(id),
    fetch: async (url, options) => {
      calls.fetch.push({url, options});
      if (fetchImpl) return fetchImpl(url, options);
      return {ok: status >= 200 && status < 300, status, json: async () => payload ?? {success: true, data: {shortLink: resultURL}}};
    },
    console: {log() { throw new Error('No logging of browsing data is allowed.'); }, error() { throw new Error('No logging of browsing data is allowed.'); }}
  });
  context.importScripts = file => vm.runInContext(source(file), context, {filename: file});
  vm.runInContext(source('background.js'), context, {filename: 'background.js'});
  const send = (message, sender = 'popup.html') => new Promise((resolve, reject) => {
    const listener = chrome.runtime.onMessage.listeners[0];
    const handled = listener({target: 'background', ...message}, {id: chrome.runtime.id, url: chrome.runtime.getURL(sender)}, resolve);
    if (!handled && message.target !== 'offscreen') { /* synchronous rejected commands may have already replied */ }
  });
  return {context, chrome, calls, send, timers, get saved() { return saved; }};
}

async function ui(file, h) {
  const elements = new Map();
  for (const match of source(file+'.html').matchAll(/\bid="([^"]+)"/g)) {
    elements.set(match[1], {value: '', hidden: false, disabled: false, checked: false, type: '', textContent: '', attributes: {}, events: new Map(),
      classList: {toggle() {}}, setAttribute(name,value) { this.attributes[name] = value; }, focus() {}, select() {},
      addEventListener(name, fn) { if (!this.events.has(name)) this.events.set(name, []); this.events.get(name).push(fn); },
      async emit(name) { await Promise.all((this.events.get(name) || []).map(fn => fn({preventDefault() {}}))); await tick(); }
    });
  }
  const get = id => { assert.ok(elements.has(id), `HTML control missing: ${id}`); return elements.get(id); };
  if (file === 'options') {
    get('settings-form').reset = () => { for (const element of elements.values()) { element.value = ''; element.checked = false; } get('theme').value='dark'; };
  }
  const ctx = vm.createContext({URL, document: {documentElement: {dataset: {}}, getElementById: get},
    chrome: {...h.chrome, runtime: {...h.chrome.runtime, sendMessage: message => h.send(message, file+'.html')}},
    navigator: {clipboard: {writeText: async text => h.calls.clipboard.push(text)}}});
  vm.runInContext(source('shared.js'), ctx);
  vm.runInContext(source(file+'.js'), ctx, {filename: file+'.js'});
  await tick();
  return {get, ctx};
}

async function run() {
  count = 0;
  const manifest = JSON.parse(source('manifest.json'));
  check(manifest.manifest_version === 3 && manifest.minimum_chrome_version === '116', 'Manifest V3 and minimum version');
  check(!manifest.content_scripts && !manifest.host_permissions && !manifest.externally_connectable, 'no content scripts, mandatory host grants, or external messaging');
  check(!manifest.permissions.some(permission => ['tabs','history','webNavigation','webRequest','scripting','clipboardRead','debugger'].includes(permission)), 'no passive observation or clipboard reading permissions');
  for (const icon of Object.values(manifest.icons)) check(fs.existsSync(path.join(directory,icon)), 'packaged icon exists');
  for (const script of ['background.js','shared.js','popup.js','options.js','offscreen.js']) new vm.Script(source(script), {filename:script});
  check(true, 'all extension JavaScript parses');

  let h = harness();
  await h.chrome.runtime.onInstalled.emit(); await h.chrome.runtime.onStartup.emit();
  check(h.calls.fetch.length === 0 && h.calls.tabQueries === 0 && h.calls.storageWrites.length === 0, 'startup and menu setup collect no URLs and make no requests');
  check(h.calls.menus.some(menu => menu.title === 'shortURL') && h.calls.menus.some(menu => menu.title === 'Copy link URL') && h.calls.menus.some(menu => menu.title === 'Copy page URL'), 'both explicit menu actions exist');
  const validate = h.context.ShortURL;
  for (const bad of ['javascript:alert(1)','file:///private/file','chrome://settings','https://user:secret@example.test','not a url']) {
    assert.throws(() => validate.targetURL(bad)); count++;
  }
  assert.throws(() => validate.targetURL('https://example.test/'+'é'.repeat(2000))); count++;
  check(validate.targetURL(destination) === destination, 'selected query and fragment preserved');
  check(validate.customShortName(undefined) === '' && validate.customShortName('   ') === '', 'blank custom name requests automatic generation');
  check(validate.customShortName('  Listen_0-live  ') === 'Listen_0-live' && validate.customShortName('0') === '0', 'custom names preserve case, allowed symbols, and zero');
  check(validate.customShortName('a'.repeat(64)).length === 64, 'maximum custom name length accepted');
  for (const bad of ['two words','/listen','https://short.example.test/listen','a'.repeat(65),'name?query',42,{}]) {
    assert.throws(() => validate.customShortName(bad)); count++;
  }
  check(validate.endpointURL('https://short.example.test/go/') === fixture.endpoint, 'base URL resolves without requiring rewrite rules');
  check(validate.endpointURL('https://short.example.test/go/url.php').endsWith('/url.php'), 'creation alias accepted');
  check(validate.endpointURL('https://short.example.test/go/api/v1/links/').endsWith('/api/v1/links'), 'pretty API endpoint accepted');
  check(validate.endpointURL('http://127.0.0.1:8098').startsWith('http://127.0.0.1:8098/api.php'), 'local HTTP development accepted');
  for (const bad of ['http://public.example.test','https://short.example.test/api.php?key=secret','https://short.example.test/#fragment','https://short.example.test/dashboard.php']) {
    assert.throws(() => validate.endpointURL(bad)); count++;
  }

  const input = {menuItemId: validate.MENU.link, linkUrl: destination, pageUrl: 'https://private.example.test/account', frameUrl: 'https://frame.example.test/', selectionText: 'do not send me'};
  await h.chrome.contextMenus.onClicked.emit(input);
  check(h.calls.fetch.length === 1 && h.calls.clipboard[0] === resultURL, 'link action shortens once and copies');
  const request = h.calls.fetch[0];
  check(request.url === fixture.endpoint && request.options.method === 'POST', 'request goes only to configured API');
  check(request.options.body === JSON.stringify({url: destination}), 'request includes only selected URL');
  check(request.options.headers.Authorization === 'Bearer '+fixture.apiKey && request.options.headers['Idempotency-Key'], 'scoped Bearer authentication and idempotency');
  check(request.options.credentials === 'omit' && request.options.redirect === 'error' && request.options.referrerPolicy === 'no-referrer' && request.options.cache === 'no-store', 'no cookies, redirect forwarding, referrer, or cache');
  check(h.calls.tabQueries === 0 && h.calls.storageWrites.length === 0, 'link action does not inspect current tab or save a history');
  check(h.calls.titles.every(title => !title.includes(destination)), 'badge titles do not record source URLs');
  const current = await h.send({type:'STATUS'});
  check(current.status.phase === 'copied' && !current.status.shortUrl && !current.status.url, 'successful background job retains no URL');
  check(h.calls.createdOffscreen === 0, 'modern clipboard path creates no hidden document');
  await h.chrome.contextMenus.onClicked.emit({...input, menuItemId: validate.MENU.page});
  check(JSON.parse(h.calls.fetch[1].options.body).url === input.pageUrl, 'page action uses outer page, not clicked link or frame');

  h = harness();
  await h.chrome.contextMenus.onClicked.emit({menuItemId:validate.MENU.selection,selectionText:destination,get pageUrl(){throw new Error('Selected URL action must not inspect its page.');}});
  check(h.calls.fetch.length === 1 && h.calls.tabQueries === 0 && JSON.parse(h.calls.fetch[0].options.body).url === destination, 'plain-text URL can be shortened without inspecting its page');
  await h.chrome.contextMenus.onClicked.emit({menuItemId:validate.MENU.selection,selectionText:'ordinary private text'});
  check(h.calls.fetch.length === 1, 'non-URL selected text never leaves the browser');

  h = harness();
  await h.chrome.contextMenus.onClicked.emit({menuItemId:validate.MENU.options,get pageUrl(){throw new Error('Settings must not inspect a page.');}});
  check(h.calls.opened === 1 && h.calls.fetch.length === 0 && h.calls.tabQueries === 0, 'settings menu does not read supplied page metadata');

  h = harness();
  const popup = await ui('popup', h);
  check(h.calls.tabQueries === 0 && h.calls.fetch.length === 0, 'opening popup does not read the page or send requests');
  await popup.get('copy-page').emit('click');
  check(h.calls.tabQueries === 1 && h.calls.fetch.length === 1 && h.calls.clipboard[0] === resultURL, 'explicit popup action reads current page and copies its short URL');
  check(!popup.get('result').hidden && popup.get('short-url').value === resultURL, 'popup displays the explicitly created result');

  h = harness();
  const customPopup = await ui('popup',h);
  customPopup.get('custom-short').value = '  Listen_0-live  ';
  check(h.calls.fetch.length === 0 && h.calls.tabQueries === 0, 'entering a custom name does not read a page or call the API');
  await customPopup.get('copy-page').emit('click');
  check(h.calls.tabQueries === 1 && h.calls.fetch[0].options.body === JSON.stringify({url:destination,short:'Listen_0-live'}), 'current page command passes validated custom name');
  check(customPopup.get('custom-short').value === '' && h.calls.storageWrites.length === 0, 'successful custom name is cleared without persistence');

  h = harness();
  const customManual = await ui('popup',h);
  customManual.get('destination').value = destination;
  customManual.get('custom-short').value = '0';
  await customManual.get('url-form').emit('submit');
  check(h.calls.tabQueries === 0 && h.calls.fetch[0].options.body === JSON.stringify({url:destination,short:'0'}), 'pasted URL accepts a custom name without inspecting the page');

  h = harness();
  const invalidCustom = await ui('popup',h);
  invalidCustom.get('custom-short').value = 'not/allowed';
  await invalidCustom.get('copy-page').emit('click');
  check(h.calls.fetch.length === 0 && h.calls.tabQueries === 0 && invalidCustom.get('status').textContent.includes('without a slash or domain'), 'invalid popup name blocks page access and request');
  const invalidWorker = await h.send({type:'COPY_PAGE',short:'not/allowed'});
  check(invalidWorker.error.code === 'invalid_short' && h.calls.tabQueries === 0 && h.calls.fetch.length === 0, 'worker revalidates custom names before querying a tab');
  check(!(await h.send({type:'COPY_URL',url:destination,short:[]})).ok && h.calls.fetch.length === 0, 'malformed message custom name is rejected before network access');

  h = harness({status:409,payload:{success:false,error:{code:'short_exists'}}});
  const duplicatePopup = await ui('popup',h);
  duplicatePopup.get('custom-short').value = 'taken';
  duplicatePopup.get('destination').value = destination;
  await duplicatePopup.get('url-form').emit('submit');
  check(duplicatePopup.get('status').textContent.includes('already in use') && duplicatePopup.get('custom-short').value === 'taken', 'collision explains the error and preserves the name for correction');
  check(h.calls.clipboard.length === 0 && h.calls.fetch.length === 1, 'collision never overwrites clipboard or retries automatically');
  for (const code of ['reserved_short','custom_names_disabled','invalid_short']) {
    h = harness({status:422,payload:{success:false,error:{code}}});
    check((await h.send({type:'COPY_URL',url:destination,short:'listen'})).error.code === code && h.calls.clipboard.length === 0, `server ${code} has a specific error without copying`);
  }

  h = harness();
  const manualPopup = await ui('popup',h);
  manualPopup.get('destination').value = destination;
  await manualPopup.get('url-form').emit('submit');
  check(h.calls.fetch.length === 1 && h.calls.tabQueries === 0 && JSON.parse(h.calls.fetch[0].options.body).url === destination, 'pasted URL does not inspect the active page');
  await manualPopup.get('copy-again').emit('click');
  check(h.calls.fetch.length === 1 && h.calls.clipboard.length === 2, 'copying the displayed result does not shorten it again');

  h = harness();
  const options = await ui('options', h);
  check(h.calls.fetch.length === 0 && h.calls.tabQueries === 0, 'opening settings does not read a page or contact API');
  options.get('endpoint').value = 'https://new.example.test/short'; options.get('api-key').value='su_new_test_key'; options.get('theme').value='light';
  await options.get('settings-form').emit('submit');
  check(h.calls.fetch.length === 0 && h.calls.tabQueries === 0, 'saving connection is not a test call or page inspection');
  check(h.saved.endpoint === 'https://new.example.test/short/api.php?resource=links' && h.saved.theme === 'light', 'settings normalize and save locally');
  check(h.calls.grants[0].origins[0] === 'https://new.example.test/*', 'permission requested only for chosen server host');
  check(h.calls.removed[0].origins[0] === 'https://short.example.test/*', 'old server host permission removed');
  check(h.calls.storageWrites.every(value => Object.keys(value).join() === 'shorturlSettings'), 'only configuration is persisted');
  await options.get('forget').emit('click');
  check(!h.saved && h.calls.fetch.length === 0 && h.calls.tabQueries === 0, 'forget clears saved credentials without any API calls');

  h = harness({allowed:false});
  const deniedOptions = await ui('options',h);
  deniedOptions.get('endpoint').value='https://other.example.test'; deniedOptions.get('api-key').value='su_other';
  await deniedOptions.get('settings-form').emit('submit');
  check(h.saved.endpoint === fixture.endpoint && h.calls.storageWrites.length === 0, 'denying host access preserves previous settings');

  h = harness({directClipboard:false});
  const fallback = await h.send({type:'COPY_URL',url:destination});
  check(fallback.copied && h.calls.createdOffscreen === 1 && h.calls.closedOffscreen === 1 && h.calls.clipboard[0] === resultURL, 'older Chrome clipboard fallback copies and closes');
  h = harness({clipboardFails:true});
  const failedCopy = await h.send({type:'COPY_URL',url:destination});
  check(failedCopy.ok && !failedCopy.copied && h.calls.fetch.length === 1, 'clipboard failure does not repeat the API request');
  check(h.calls.createdOffscreen === 1 && h.calls.closedOffscreen === 1, 'failed clipboard fallback still closes its document');
  const recovery = await h.send({type:'STATUS'});
  check(recovery.status.shortUrl === resultURL && !JSON.stringify(recovery).includes(destination), 'manual recovery retains only returned short URL');
  const expiration = [...h.timers.values()].find(timer => timer.ms === 60000);
  assert.ok(expiration); expiration.fn();
  check(!(await h.send({type:'STATUS'})).status.shortUrl, 'manual recovery is erased after its short lifetime');

  h = harness({settings:null});
  check(!(await h.send({type:'COPY_URL',url:destination})).ok && h.calls.fetch.length === 0, 'unconfigured extension never contacts a server');
  h = harness({allowed:false});
  check((await h.send({type:'COPY_URL',url:destination})).error.code === 'permission_required' && h.calls.fetch.length === 0, 'removed host permission blocks requests');
  for (const status of [401,403,404,422,429,503]) {
    h = harness({status,payload:{success:false,error:{code:status===403?'insufficient_scope':'failure',message:destination}}});
    const result = await h.send({type:'COPY_URL',url:destination});
    check(!result.ok && h.calls.clipboard.length === 0 && !JSON.stringify(result).includes(destination), `HTTP ${status} is handled without copying or retaining source URL`);
  }
  h = harness({payload:{success:true,shortLink:resultURL}});
  check((await h.send({type:'COPY_URL',url:destination})).copied, 'original url.php response fields supported');
  h = harness({payload:{success:true,data:{shortLink:'javascript:alert(1)'}}});
  check(!(await h.send({type:'COPY_URL',url:destination})).ok && h.calls.clipboard.length === 0, 'invalid server result is never copied');
  h = harness();
  check(!(await h.send({type:'COPY_URL',url:'chrome://settings'})).ok && h.calls.fetch.length === 0, 'restricted browser URLs stay local');
  check((await h.send({type:'COPY_URL',url:destination},'unexpected.html')).error.code === 'untrusted_sender' && h.calls.fetch.length === 0, 'untrusted message sender cannot trigger shortening');

  h = harness({fetchImpl:async()=>{throw new Error('Failed '+destination);}});
  const networkError = await h.send({type:'COPY_URL',url:destination});
  check(networkError.error.code === 'network_error' && !JSON.stringify(networkError).includes(destination), 'network failure retains no source URL');
  h = harness({fetchImpl:async()=>({ok:true,status:200,json:async()=>{throw new Error('Not JSON');}})});
  check((await h.send({type:'COPY_URL',url:destination})).error.code === 'invalid_response', 'HTML or malformed JSON is rejected');

  h = harness({fetchImpl:(_url,{signal})=>new Promise((_resolve,reject)=>signal.addEventListener('abort',()=>reject(new Error('Aborted'))))});
  const pendingTimeout = h.send({type:'COPY_URL',url:destination});
  await tick();
  const deadline = [...h.timers.values()].find(timer=>timer.ms===15000);
  assert.ok(deadline); deadline.fn();
  check((await pendingTimeout).error.code === 'request_cancelled' && h.calls.clipboard.length === 0, 'timed-out requests do not copy anything or retry');

  let release;
  h = harness({fetchImpl:()=>new Promise(resolve=>{release=resolve;})});
  const firstCopy = h.send({type:'COPY_URL',url:destination});
  await tick();
  const overlapping = await h.send({type:'COPY_URL',url:'https://other.example.test/'});
  check(overlapping.error.code === 'busy' && h.calls.fetch.length === 1, 'overlapping copy actions cannot race the clipboard');
  release({ok:true,status:201,json:async()=>({success:true,data:{shortLink:resultURL}})});
  check((await firstCopy).copied && h.calls.clipboard.length === 1, 'original in-flight copy finishes normally');

  let offscreenListener;
  const field={value:'',select(){}};
  let copiedText='';
  const offscreenContext=vm.createContext({URL,chrome:{runtime:{id:'shorturl-test',onMessage:{addListener(fn){offscreenListener=fn;}}}},document:{getElementById:()=>field,execCommand:command=>{assert.equal(command,'copy');copiedText=field.value;return true;}}});
  vm.runInContext(source('offscreen.js'),offscreenContext);
  let acknowledged;
  offscreenListener({target:'offscreen',type:'COPY',text:resultURL},{id:'shorturl-test'},result=>{acknowledged=result;});
  check(acknowledged.ok && copiedText === resultURL && field.value === '', 'offscreen document clears text immediately after copying');
  acknowledged = null;
  offscreenListener({target:'offscreen',type:'COPY',text:resultURL},{id:'another-extension'},result=>{acknowledged=result;});
  check(acknowledged === null && field.value === '', 'other extensions cannot write through the offscreen listener');
  offscreenListener({target:'offscreen',type:'COPY',text:'javascript:alert(1)'},{id:'shorturl-test'},result=>{acknowledged=result;});
  check(!acknowledged.ok && field.value === '', 'offscreen clipboard accepts only valid short URLs');

  return `PASS: ${count} Chrome extension checks (privacy, menus, popup, settings, API workflow, and clipboard).`;
}

module.exports = {run, harness};
if (require.main === module) run().then(console.log);
