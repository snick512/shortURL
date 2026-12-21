'use strict';
// Run with: node extensions/chrome/tests/live-api.cjs
// Uses only temporary data, a loopback PHP server, and Node's built-in modules.
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const net = require('node:net');
const {spawn, execFileSync} = require('node:child_process');
const {harness} = require('./run.cjs');
const root = path.resolve(__dirname, '../../..');

async function run() {
  const directory = await fs.mkdtemp(path.join(os.tmpdir(), 'shorturl-chrome-api-'));
  let server;
  let exit;
  try {
    const listener = net.createServer();
    await new Promise((resolve,reject) => { listener.once('error',reject); listener.listen(0,'127.0.0.1',resolve); });
    const port = listener.address().port;
    await new Promise(resolve => listener.close(resolve));
    const base = `http://127.0.0.1:${port}`;
    const env = {...process.env, SHORTURL_CONFIG:path.join(directory,'config.json'), SHORTURL_DATA_DIR:path.join(directory,'storage'), SHORTURL_LEGACY_DIR:directory};
    const seed = String.raw`
      require $argv[1] . '/app/bootstrap.php';
      $settings = \ShortURL\config();
      $settings['site']['base_url'] = $argv[2];
      $settings['admin'] = ['username' => 'test-admin', 'password_hash' => password_hash('temporary-test-password', PASSWORD_DEFAULT)];
      $settings['secret'] = bin2hex(random_bytes(32));
      \ShortURL\save_config($settings);
      $key = \ShortURL\create_api_key(['name' => 'Chrome test', 'scopes' => ['links:write']]);
      echo $key['token'];
    `;
    const apiKey = execFileSync('php',['-r',seed,root,base],{cwd:root,env,encoding:'utf8',stdio:['ignore','pipe','pipe']}).trim();
    assert.ok(apiKey.startsWith('su_'));
    server = spawn('php',['-S',`127.0.0.1:${port}`,'router.php'],{cwd:root,env,stdio:['ignore','ignore','ignore']});
    exit = new Promise(resolve => { server.once('exit',resolve); server.once('error',resolve); });
    let reachable = false;
    for (let i=0;i<60;i++) {
      try { const result = await fetch(base+'/dashboard.php'); await result.text(); reachable=true; break; }
      catch { await new Promise(resolve => setTimeout(resolve,50)); }
    }
    assert.ok(reachable,'isolated PHP server starts');
    const target = 'https://example.com/extension-demo?keep=yes#section';
    let endpointNumber = 0;
    for (const endpoint of [`${base}/api.php?resource=links`,`${base}/api/v1/links`,`${base}/url.php`]) {
      const h = harness({settings:{endpoint,apiKey,theme:'dark'},fetchImpl:fetch});
      const result = await h.send({type:'COPY_URL',url:target});
      assert.ok(result.ok && result.copied, result.error?.message || 'API creation succeeds');
      assert.ok(result.shortUrl.startsWith(base+'/'));
      assert.equal(h.calls.clipboard[0],result.shortUrl);
      assert.equal(h.calls.fetch.length,1);
      assert.equal(h.calls.fetch[0].options.body,JSON.stringify({url:target}));
      const redirect = await fetch(result.shortUrl,{redirect:'manual'});
      assert.equal(redirect.status,302);
      assert.equal(redirect.headers.get('location'),target);
      await redirect.text();
      const customName = `Listen_${endpointNumber++}`;
      const custom = await h.send({type:'COPY_URL',url:target,short:customName});
      assert.ok(custom.ok && custom.copied, custom.error?.message);
      assert.equal(custom.shortUrl,base+'/'+customName);
      assert.equal(h.calls.fetch[1].options.body,JSON.stringify({url:target,short:customName}));
      const customRedirect = await fetch(custom.shortUrl,{redirect:'manual'});
      assert.equal(customRedirect.status,302);
      assert.equal(customRedirect.headers.get('location'),target);
      await customRedirect.text();
      const clipboardCount = h.calls.clipboard.length;
      const duplicate = await h.send({type:'COPY_URL',url:'https://example.com/other-destination',short:customName});
      assert.equal(duplicate.ok,false);
      assert.equal(duplicate.error.code,'short_exists');
      assert.equal(h.calls.clipboard.length,clipboardCount);
      const unchanged = await fetch(custom.shortUrl,{redirect:'manual'});
      assert.equal(unchanged.headers.get('location'),target,'collision leaves original destination untouched');
      await unchanged.text();
    }
    const h = harness({settings:{endpoint:base+'/api.php?resource=links',apiKey,theme:'dark'},fetchImpl:fetch});
    const reserved = await h.send({type:'COPY_URL',url:target,short:'api'});
    assert.equal(reserved.error.code,'reserved_short');
    const zero = await h.send({type:'COPY_URL',url:target,short:'0'});
    assert.equal(zero.shortUrl,base+'/0');
    const settingsFile = path.join(directory,'config.json');
    const settings = JSON.parse(await fs.readFile(settingsFile,'utf8'));
    settings.generation.allow_custom = false;
    await fs.writeFile(settingsFile,JSON.stringify(settings));
    const disabled = await h.send({type:'COPY_URL',url:target,short:'disabled-test'});
    assert.equal(disabled.error.code,'custom_names_disabled');
    const automatic = await h.send({type:'COPY_URL',url:target});
    assert.ok(automatic.ok && automatic.copied,'automatic names still work when custom names are disabled');
    const forbidden = await fetch(base+'/api.php?resource=links',{headers:{Authorization:`Bearer ${apiKey}`}});
    assert.equal(forbidden.status,403,'extension works with write-only scope, without read access');
    await forbidden.text();
    return 'PASS: real PHP API supports automatic/custom names, redirects, collision protection, reserved names, and custom-name settings across all three endpoint styles with links:write only.';
  } finally {
    if (server) { server.kill('SIGTERM'); await exit; }
    await fs.rm(directory,{recursive:true,force:true});
  }
}

module.exports = {run};
if (require.main === module) run().then(console.log);
