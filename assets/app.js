(() => {
  'use strict';
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
  const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
  const base = document.body.dataset.base;
  const icon = name => `<svg class="icon" aria-hidden="true"><use href="${escape(base)}/assets/icons.svg#${name}"></use></svg>`;
  const number = value => new Intl.NumberFormat().format(value ?? 0);
  const date = value => value ? String(value).replace('T', ' ').replace('Z', '') : 'Never';
  let csrf = $('meta[name="csrf-token"]').content;
  let settings;
  let currentView = document.body.dataset.view;
  const state = {page: 1, pages: 1, links: new Map(), statsLink: null, request: 0};
  const names = {links: 'Links', stats: 'Statistics', api: 'API keys', settings: 'Settings'};

  function savedTheme() { try { return localStorage.getItem('shorturl-theme'); } catch { return null; } }
  const theme = savedTheme();
  if (theme === 'dark' || theme === 'light') document.documentElement.dataset.theme = theme;
  function updateThemeButtons() {
    const light = document.documentElement.dataset.theme === 'light';
    $$('.theme-toggle').forEach(button => button.setAttribute('aria-label', `Switch to ${light ? 'dark' : 'light'} mode`));
  }
  $$('.theme-toggle').forEach(button => button.addEventListener('click', () => {
    const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next;
    try { localStorage.setItem('shorturl-theme', next); } catch { /* Theme still works when storage is unavailable. */ }
    updateThemeButtons();
  }));
  updateThemeButtons();
  if (document.body.dataset.authenticated !== 'true') return;

  async function api(resource, {method = 'GET', body, query = {}, id} = {}) {
    const url = new URL(document.body.dataset.api);
    url.searchParams.set('resource', resource);
    if (id !== undefined) url.searchParams.set('id', id);
    for (const [key, value] of Object.entries(query)) if (value !== null && value !== '') url.searchParams.set(key, value);
    const response = await fetch(url, {
      method, credentials: 'same-origin', headers: {'Accept':'application/json', 'Content-Type':'application/json', 'X-CSRF-Token':csrf},
      ...(body !== undefined ? {body: JSON.stringify(body)} : {})
    });
    let result;
    try { result = await response.json(); } catch { throw new Error('The server returned an unexpected response. Check PHP and web-server logs.'); }
    if (!response.ok || !result.success) throw new Error(result.error?.message || 'The request could not be completed.');
    return result;
  }
  function toast(message, error = false) {
    const box = $('#toast');
    box.textContent = message;
    box.classList.toggle('error', error);
    box.setAttribute('role', error ? 'alert' : 'status');
    box.hidden = false;
    if (box.getBoundingClientRect().bottom < 0) box.scrollIntoView({block:'start'});
  }
  function report(error, form) {
    if (form?.closest('dialog')) {
      let box = $('.form-error', form);
      if (!box) { box = document.createElement('p'); box.className = 'form-error'; box.setAttribute('role','alert'); form.append(box); }
      box.textContent = error.message;
      box.hidden = false;
    } else toast(error.message, true);
  }
  function submit(form, handler) {
    form.addEventListener('invalid', event => {
      const details = event.target.closest('details');
      if (details) details.open = true;
    }, true);
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = $('button[type="submit"]', form);
      const errorBox = $('.form-error', form);
      if (errorBox) errorBox.hidden = true;
      button.disabled = true;
      button.setAttribute('aria-busy','true');
      try { await handler(new FormData(form), form); } catch (error) { report(error, form); }
      finally { button.disabled = false; button.removeAttribute('aria-busy'); }
    });
  }
  async function copy(value) {
    try {
      await navigator.clipboard.writeText(value);
    } catch {
      const active = document.activeElement;
      const field = document.createElement('textarea');
      field.value = value; field.className = 'sr-only'; field.readOnly = true;
      (document.querySelector('dialog[open]') || document.body).append(field);
      field.select();
      const copied = document.execCommand('copy');
      field.remove(); active?.focus();
      if (!copied) throw new Error('Clipboard is unavailable. Select and copy the link manually.');
    }
    toast('Copied to clipboard.');
  }
  async function confirmAction(title, message, label = 'Confirm') {
    const dialog = $('#confirm-dialog');
    $('#confirm-title').textContent = title;
    $('#confirm-message').textContent = message;
    $('#confirm-accept').textContent = label;
    return new Promise(resolve => {
      let accepted = false;
      $('#confirm-accept').onclick = () => { accepted = true; dialog.close(); };
      $('#confirm-cancel').onclick = () => dialog.close();
      dialog.addEventListener('close', () => resolve(accepted), {once:true});
      dialog.showModal();
      $('#confirm-cancel').focus();
    });
  }
  $$('[data-close-dialog]').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));

  async function overview() {
    const {data} = await api('stats');
    $$('[data-metric]').forEach(node => { node.textContent = number(data.summary[node.dataset.metric]); });
    $('#nav-count').textContent = number(data.summary.links);
  }
  async function loadLinks() {
    const request = ++state.request;
    $('#links-body').setAttribute('aria-busy','true');
    try {
      const result = await api('links', {query:{page:state.page, q:$('#search').value, status:$('#status-filter').value, sort:$('#sort-filter').value}});
      if (request !== state.request) return;
      state.links = new Map(result.data.map(link => [String(link.id), link]));
      state.pages = result.pagination.pages;
      if (state.page > state.pages) { state.page = state.pages; await loadLinks(); return; }
      $('#link-count').textContent = number(result.pagination.total);
      $('#links-body').innerHTML = result.data.length ? result.data.map(link => {
        const host = new URL(link.url).hostname;
        const action = (name, label, symbol, extra = '') => `<button type="button" class="icon-button ${extra}" data-action="${name}" data-id="${link.id}" title="${escape(label)}" aria-label="${escape(label)} for ${escape(link.short)}">${icon(symbol)}</button>`;
        return `<tr><td class="short-cell"><a class="short-name" href="${escape(link.shortLink)}" target="_blank" rel="noopener noreferrer" title="${escape(link.shortLink)}">/${escape(link.short)}</a><span class="short-title">${escape(link.title || host)}</span></td><td class="destination" title="${escape(link.url)}"><a href="${escape(link.url)}" target="_blank" rel="noopener noreferrer">${escape(link.url)}</a><small>${link.expires_at ? `Expires ${escape(date(link.expires_at))} UTC` : 'No expiration'}</small></td><td><span class="status ${link.status}">${escape(link.status[0].toUpperCase()+link.status.slice(1))}</span></td><td class="numeric">${number(link.clicks)}</td><td>${escape(link.created_at.slice(0,10))}</td><td><div class="row-actions">${action('copy','Copy link','copy')}${action('stats','View analytics','chart')}${action('edit','Edit link','edit')}${action('toggle',link.is_active?'Disable link':'Enable link',link.is_active?'pause':'play')}${action('delete','Delete link','trash','danger-icon')}</div></td></tr>`;
      }).join('') : `<tr><td colspan="6" class="empty"><strong>${$('#search').value || $('#status-filter').value !== 'all' ? 'No matching links' : 'Your next connection starts here.'}</strong>${$('#search').value || $('#status-filter').value !== 'all' ? 'Try another search or status.' : 'Create your first short link above, or bring a few with bulk create.'}</td></tr>`;
      const {page, per_page:perPage, total} = result.pagination;
      $('#page-info').textContent = total ? `${number((page-1)*perPage+1)}–${number(Math.min(page*perPage,total))} of ${number(total)} links` : '0 links';
      $('#prev-page').disabled = page <= 1;
      $('#next-page').disabled = page >= state.pages;
    } finally {
      if (request === state.request) $('#links-body').removeAttribute('aria-busy');
    }
  }
  async function refreshLinks() { await Promise.all([loadLinks(), overview()]); }
  submit($('#create-form'), async (form, element) => {
    const expiry = form.get('expires_at');
    const {data} = await api('links', {method:'POST', body:{url:form.get('url'),short:form.get('short'),title:form.get('title'),expires_at:expiry ? `${expiry}:00Z` : null}});
    $('#created-url').textContent = data.shortLink;
    $('#created-url').href = data.shortLink;
    $('#copy-created').dataset.value = data.shortLink;
    $('#created-result').hidden = false;
    element.reset();
    state.page = 1;
    toast(data.reused ? 'An active link already exists for this destination. Ready to share.' : 'Short link created. Ready to share.');
    await refreshLinks();
  });
  $('#copy-created').addEventListener('click', () => copy($('#copy-created').dataset.value).catch(report));
  submit($('#search-form'), async () => { state.page = 1; await loadLinks(); });
  ['#status-filter','#sort-filter'].forEach(selector => $(selector).addEventListener('change', () => { state.page = 1; loadLinks().catch(report); }));
  $('#search').addEventListener('search', () => { state.page = 1; loadLinks().catch(report); });
  $('#prev-page').addEventListener('click', () => { if (state.page > 1) { state.page--; loadLinks().catch(report); } });
  $('#next-page').addEventListener('click', () => { if (state.page < state.pages) { state.page++; loadLinks().catch(report); } });
  $('#links-body').addEventListener('click', async event => {
    const button = event.target.closest('[data-action]');
    if (!button || button.disabled) return;
    const link = state.links.get(button.dataset.id);
    if (!link) return;
    button.disabled = true;
    try {
      switch (button.dataset.action) {
        case 'copy': await copy(link.shortLink); break;
        case 'stats': state.statsLink = link.id; await navigate('stats'); break;
        case 'edit': {
          const form = $('#edit-form');
          for (const key of ['id','url','title','redirect_code']) form.elements[key].value = link[key];
          form.elements.expires_at.value = link.expires_at?.slice(0,16) || '';
          form.elements.is_active.checked = link.is_active;
          $('#edit-short').textContent = link.shortLink;
          $('#edit-error').hidden = true;
          $('#edit-dialog').showModal();
          break;
        }
        case 'toggle':
          await api('links',{method:'PATCH',id:link.id,body:{is_active:!link.is_active}});
          toast(`/${link.short} ${link.is_active?'disabled':'enabled'}.`);
          await refreshLinks();
          break;
        case 'delete':
          if (await confirmAction('Delete this link?', `/${link.short} will stop redirecting. Its click history will remain in analytics.`, 'Delete link')) {
            await api('links',{method:'DELETE',id:link.id});
            toast('Link deleted. Click history retained.');
            await refreshLinks();
          }
      }
    } catch (error) { report(error); } finally { button.disabled = false; }
  });
  submit($('#edit-form'), async form => {
    await api('links',{method:'PATCH',id:form.get('id'),body:{url:form.get('url'),title:form.get('title'),expires_at:form.get('expires_at')?`${form.get('expires_at')}:00Z`:null,redirect_code:Number(form.get('redirect_code')),is_active:form.has('is_active')}});
    $('#edit-dialog').close(); toast('Link updated.'); await refreshLinks();
  });
  $('#open-bulk').addEventListener('click', () => { $('#bulk-results').hidden = true; $('#bulk-dialog').showModal(); });
  submit($('#bulk-form'), async (form, element) => {
    const urls = String(form.get('urls')).split(/\r?\n/).map(url=>url.trim()).filter(Boolean);
    if (urls.length < 1 || urls.length > 100) throw new Error('Enter between 1 and 100 destination URLs.');
    const url = new URL(document.body.dataset.api); url.searchParams.set('route','links/bulk');
    const response = await fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({links:urls.map(url=>({url}))})});
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.error?.message || 'Bulk creation failed.');
    const {created,errors} = result.data;
    $('#bulk-results').innerHTML = `<strong>${number(created.length)} created / reused · ${number(errors.length)} need attention</strong>` + created.map(row=>`<div>Line ${row.index+1}: <a href="${escape(row.link.shortLink)}" target="_blank" rel="noopener noreferrer">${escape(row.link.shortLink)}</a></div>`).join('') + errors.map(row=>`<div class="bulk-error">Line ${row.index+1}: ${escape(row.message)}</div>`).join('');
    $('#bulk-results').hidden = false;
    element.elements.urls.value = errors.map(row=>urls[row.index]).join('\n');
    state.page = 1; await refreshLinks();
  });

  function renderChart(rows) {
    const width=900, height=190, left=40, right=18, top=12, bottom=32;
    const max = Math.max(4,...rows.map(row=>row.clicks));
    const x = index => left + index/Math.max(1,rows.length-1)*(width-left-right);
    const y = value => top+(1-value/max)*(height-top-bottom);
    const points = rows.map((row,index)=>`${x(index)},${y(row.clicks)}`).join(' ');
    const grid = [0,1,2,3,4].map(step=>{ const value=Math.round(max*step/4); return `<line x1="${left}" x2="${width-right}" y1="${y(value)}" y2="${y(value)}" class="chart-grid"/><text x="${left-10}" y="${y(value)+3}" text-anchor="end">${value}</text>`; }).join('');
    const marks = [...new Set([0,Math.floor((rows.length-1)/3),Math.floor((rows.length-1)*2/3),rows.length-1])].map(index=>`<text x="${x(index)}" y="${height-8}" text-anchor="${index===0?'start':index===rows.length-1?'end':'middle'}">${rows[index].day.slice(5)}</text>`).join('');
    $('#chart').innerHTML = `<svg viewBox="0 0 ${width} ${height}" role="presentation" preserveAspectRatio="none">${grid}<polygon class="chart-area" points="${left},${y(0)} ${points} ${x(rows.length-1)},${y(0)}"/><polyline class="chart-line" points="${points}"/>${marks}</svg>`;
    $('#chart').setAttribute('aria-label',`${number(rows.reduce((sum,row)=>sum+row.clicks,0))} clicks over ${rows.length} days. Open View daily data for exact values.`);
    $('#daily-body').innerHTML = rows.map(row=>`<tr><td>${row.day}</td><td>${number(row.clicks)}</td></tr>`).join('');
  }
  function rankList(selector, rows, field) {
    $(selector).innerHTML = rows.length ? rows.map(row=>`<div class="rank-row"><span title="${escape(row[field])}">${escape(row[field])}</span><strong>${number(row.c)}</strong></div>`).join('') : '<p class="muted small">No clicks in this period yet.</p>';
  }
  async function loadStats() {
    const {data} = await api('stats',{query:{days:$('#stats-days').value,link_id:state.statsLink}});
    $('#stats-clicks').textContent = number(data.summary.total_clicks);
    $('#stats-unique').textContent = number(data.summary.unique_visitors);
    $('#stats-today').textContent = number(data.summary.clicks_today);
    $('#stats-subtitle').textContent = data.link ? `Activity for /${data.link.short}` : 'Clicks and recent activity for your short links.';
    $('#clear-stats-filter').hidden = !state.statsLink;
    renderChart(data.daily);
    rankList('#top-links',data.topShorts,'short'); rankList('#top-countries',data.topCountries,'country'); rankList('#top-referrers',data.referrers,'referrer');
    $('#recent-body').innerHTML = data.recent.length ? data.recent.map(row=>`<tr><td>${escape(date(row.ts))}</td><td class="mono accent">/${escape(row.short)}</td><td title="${escape(row.referrer)}">${escape(row.referrer || 'Direct / unknown')}</td><td>${escape(row.country || 'Unknown')}</td><td>${escape(row.ip || 'Not stored')}</td></tr>`).join('') : '<tr><td colspan="5" class="empty">Your next click will appear here.</td></tr>';
  }
  $('#stats-days').addEventListener('change',()=>loadStats().catch(report));
  $('#clear-stats-filter').addEventListener('click',()=>{state.statsLink=null;loadStats().catch(report);});

  async function loadKeys() {
    const {data} = await api('keys');
    $('#keys-body').innerHTML = data.length ? data.map(key=>`<tr><td>${escape(key.name)}</td><td class="mono">${escape(key.prefix)}…</td><td>${key.scopes.map(escape).join(' · ')}</td><td>${escape(date(key.last_used_at))}</td><td><button type="button" class="text-button" data-revoke="${key.id}">Revoke<span class="sr-only"> ${escape(key.name)}</span></button></td></tr>`).join('') : '<tr><td colspan="5" class="empty">Create an API key to connect your first script.</td></tr>';
  }
  submit($('#key-form'),async(form,element)=>{
    const {data} = await api('keys',{method:'POST',body:{name:form.get('name'),scopes:form.getAll('scopes')}});
    $('#new-key-token').value = data.token;
    $('#new-key-result').hidden = false;
    element.reset(); await loadKeys(); toast('API key created. Copy it now; only its hash is stored.');
  });
  $('#copy-key').addEventListener('click',()=>copy($('#new-key-token').value).catch(report));
  $('#keys-body').addEventListener('click',async event=>{
    const button=event.target.closest('[data-revoke]');
    if (!button) return;
    try {
      if (await confirmAction('Revoke this API key?','Connected clients using this key will lose access immediately.','Revoke key')) {
        await api('keys',{method:'DELETE',id:button.dataset.revoke});
        $('#new-key-token').value = ''; $('#new-key-result').hidden = true;
        await loadKeys(); toast('API key revoked.');
      }
    } catch(error){report(error);}
  });
  $('#api-example').textContent = `curl -X POST '${base}/api/v1/links' \\\n  -H 'Authorization: Bearer YOUR_API_KEY' \\\n  -H 'Content-Type: application/json' \\\n  -H 'Idempotency-Key: my-first-link' \\\n  -d '{"url":"https://example.com",\n       "short":"hello"}'`;

  function fillSettings(data) {
    settings = data;
    const form = $('#settings-form');
    for (const input of [...form.elements]) {
      if (!input.name || !input.name.includes('.') || input.type === 'password') continue;
      const value = input.name.split('.').reduce((object,key)=>object?.[key],data);
      if (value !== undefined) {
        if (input.type === 'checkbox') input.checked = value;
        else input.value = value;
      }
    }
    const mysql = data.database.driver === 'mysql';
    $('#database-mode').textContent = mysql ? 'MySQL / MariaDB' : 'SQLite · default';
    $('#migrate-mysql').disabled = mysql;
    $('#tracking-status').textContent = data.analytics.enabled ? 'Enabled' : 'Paused';
    $('#storage-label').textContent = `${data.database.driver.toUpperCase()} CONNECTED`;
    $('#create-form').elements.short.disabled = !data.generation.allow_custom;
    $('#create-form').elements.short.placeholder = data.generation.allow_custom ? 'your-name' : 'Automatic names only';
    previewGeneration();
  }
  function previewGeneration() {
    const form = $('#settings-form');
    const alphabet = form.elements['generation.alphabet'].value || 'abc123';
    const length = Math.min(48,Math.max(3,Number(form.elements['generation.min_length'].value)||6));
    const prefix = form.elements['generation.prefix'].value;
    let sample = '';
    for(let i=0;i<length;i++) sample += alphabet[(i*13+7)%alphabet.length];
    $('#generation-preview').textContent = `/${prefix}${sample}`;
  }
  $('#settings-form').addEventListener('input',event=>{if(event.target.name.startsWith('generation.'))previewGeneration();});
  submit($('#settings-form'), async(form, element)=>{
    const body={};
    for(const input of [...element.elements]) {
      if (!input.name || (!input.name.includes('.') && !input.name.endsWith('password'))) continue;
      if (input.type === 'password' && !input.value) continue;
      const path=input.name.split('.');
      let target=body;
      for(const key of path.slice(0,-1)) {target[key]??={};target=target[key];}
      target[path.at(-1)] = input.type==='checkbox'?input.checked:input.type==='number'||input.name==='generation.redirect_code'?Number(input.value):input.value;
    }
    const {data}=await api('settings',{method:'PATCH',body});
    if(data.csrf_token){csrf=data.csrf_token;$$('input[name="csrf"]').forEach(field=>field.value=csrf);}
    fillSettings(data);
    $$('input[type="password"]',element).forEach(field=>field.value='');
    toast('Settings saved to config.json. New links will use these defaults.');
    if (body.site?.base_url && body.site.base_url.replace(/\/$/,'') !== base) {
      toast('Settings saved. Reloading at the new public base URL…');
      window.location.assign(`${body.site.base_url.replace(/\/$/,'')}/dashboard.php?view=settings`);
    }
  });
  $('#migrate-mysql').addEventListener('click',async()=>{
    try {
      if(await confirmAction('Import SQLite into MySQL?', 'This copies all links, click history, API keys, and request records to your saved MySQL connection, then switches the active database. Save connection changes first. The target database must be empty.', 'Import & switch')) {
        $('#migrate-mysql').disabled=true;
        await api('database',{method:'POST',body:{action:'migrate_mysql'}});
        fillSettings((await api('settings')).data);
        toast('Import complete. MySQL is now active. Your SQLite source is retained.');
      }
    }catch(error){report(error);}finally{$('#migrate-mysql').disabled=settings?.database.driver==='mysql';}
  });

  async function navigate(view, push=true) {
    if(!names[view])view='links';
    currentView=view;
    $$('.view').forEach(section=>section.hidden=section.id!==`view-${view}`);
    $$('[data-view-link]').forEach(link=>{
      const selected=link.dataset.viewLink===view;
      link.classList.toggle('active',selected);
      if(selected)link.setAttribute('aria-current','page');else link.removeAttribute('aria-current');
    });
    $('#breadcrumb').textContent=names[view];
    document.title=`${settings?.site.name||'shortURL'} · ${names[view]}`;
    if(push){const url=new URL(location.href);url.searchParams.set('view',view);history.pushState({view},'',url);}
    if(view!=='api'){$('#new-key-token').value='';$('#new-key-result').hidden=true;}
    if(view==='links')await refreshLinks();
    if(view==='stats')await loadStats();
    if(view==='api')await loadKeys();
    if(view==='settings')fillSettings((await api('settings')).data);
  }
  $$('[data-view-link]').forEach(link=>link.addEventListener('click',event=>{
    if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
    event.preventDefault();navigate(link.dataset.viewLink).catch(report);
  }));
  window.addEventListener('popstate',()=>navigate(new URL(location.href).searchParams.get('view')||'links',false).catch(report));
  (async()=>{
    fillSettings((await api('settings')).data);
    await navigate(currentView,false);
  })().catch(report);
})();
