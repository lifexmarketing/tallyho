// Tests for assets/js/tallyho-click-ids.js in jsdom.
// Run: npm install --no-save jsdom@24 && node tests/click-ids.test.mjs
import { JSDOM } from 'jsdom';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import assert from 'node:assert/strict';

const here = dirname(fileURLToPath(import.meta.url));
const script = readFileSync(join(here, '..', 'assets', 'js', 'tallyho-click-ids.js'), 'utf8');

// Another plugin's copy of the shared helper that still honors DNT. Tallyho
// must ignore it and read GPC itself.
const helper = "(function(){if(typeof window.isTrackingOptOut==='function')return;window.isTrackingOptOut=function isTrackingOptOut(){try{if(navigator.globalPrivacyControl===true)return true;var d=[navigator.doNotTrack,window.doNotTrack,navigator.msDoNotTrack];for(var i=0;i<d.length;i++){if(d[i]==='1'||d[i]===1||d[i]==='yes')return true;}return false;}catch(e){return false;}};})();";

const trackers = [
  { param: 'gclid', cookie: 'tid_gclid', expiry: 90 },
  { param: 'fbclid', cookie: 'tid_fbclid', expiry: 30 },
];

const field = (param, value = '') => `<input type="hidden" data-trace-param="${param}" value="${value}">`;

function page({ url = 'https://example.test/', body = '', cookie = '', gpc = false, dnt, highlevel = false, config } = {}) {
  const dom = new JSDOM(`<!doctype html><html><head></head><body>${body}</body></html>`, { url, runScripts: 'outside-only' });
  const w = dom.window;
  if (gpc) Object.defineProperty(w.navigator, 'globalPrivacyControl', { value: true, configurable: true });
  if (dnt !== undefined) Object.defineProperty(w.navigator, 'doNotTrack', { value: dnt, configurable: true });
  for (const c of [].concat(cookie || [])) w.document.cookie = c;
  w.eval(helper);
  w.tallyhoClickIds = config || { trackers, highlevel };
  w.eval(script);
  return w;
}

const values = (w, param) => [...w.document.querySelectorAll(`input[data-trace-param="${param}"]`)].map((el) => el.value);
const tick = (ms = 0) => new Promise((r) => setTimeout(r, ms));

const tests = [];
const test = (name, fn) => tests.push([name, fn]);

test('captures click IDs from the URL into tid_ cookies', async () => {
  const w = page({ url: 'https://example.test/?gclid=G%2D1&fbclid=F1' });
  assert.match(w.document.cookie, /tid_gclid=G-1/);
  assert.match(w.document.cookie, /tid_fbclid=F1/);
});

test('fills fields from cookies and clears values baked into cached HTML', async () => {
  const w = page({ body: field('gclid', 'someone-else') + field('fbclid', 'stale'), cookie: 'tid_gclid=G-2; path=/' });
  await tick();
  assert.deepEqual(values(w, 'gclid'), ['G-2']);
  assert.deepEqual(values(w, 'fbclid'), ['']);
});

test('legacy unprefixed cookie is still read', async () => {
  const w = page({ body: field('gclid'), cookie: 'gclid=OLD; path=/' });
  await tick();
  assert.deepEqual(values(w, 'gclid'), ['OLD']);
});

test('fields added on gform/post_render are filled', async () => {
  const w = page({ cookie: 'tid_gclid=G-3; path=/' });
  await tick();
  w.document.body.insertAdjacentHTML('beforeend', field('gclid'));
  w.document.dispatchEvent(new w.Event('gform/post_render'));
  assert.deepEqual(values(w, 'gclid'), ['G-3']);
});

test('GPC: stores nothing, deletes earlier cookies, blanks fields', async () => {
  const w = page({
    url: 'https://example.test/?gclid=NEW',
    body: field('gclid', 'cached'),
    cookie: ['tid_gclid=G-OLD; path=/', 'gclid=handl-owned; path=/'],
    gpc: true,
  });
  await tick();
  assert.doesNotMatch(w.document.cookie, /tid_gclid=/);
  assert.doesNotMatch(w.document.cookie, /NEW/);
  assert.match(w.document.cookie, /gclid=handl-owned/, 'legacy cookie may belong to another plugin');
  assert.deepEqual(values(w, 'gclid'), ['']);
});

test('Do Not Track "1" is not honored, even when another helper checks it', async () => {
  const w = page({ url: 'https://example.test/?gclid=NEW', body: field('gclid'), dnt: '1' });
  await tick();
  assert.match(w.document.cookie, /tid_gclid=NEW/);
  assert.deepEqual(values(w, 'gclid'), ['NEW']);
});

test('malformed %-sequence does not halt the script', async () => {
  const w = page({ url: 'https://example.test/?gclid=%E0%A4%A', body: field('gclid') });
  await tick();
  assert.match(w.document.cookie, /tid_gclid=/);
  assert.equal(values(w, 'gclid').length, 1);
});

test('HighLevel: appends click IDs to src and lazy-load attributes', async () => {
  const w = page({
    highlevel: true,
    cookie: 'tid_gclid=G-4; path=/',
    body:
      '<iframe src="https://api.leadconnectorhq.com/widget/form/abc"></iframe>' +
      '<iframe data-lazy-src="https://link.msgsndr.com/x?a=1"></iframe>' +
      '<iframe src="https://evil.example/?u=leadconnectorhq.com"></iframe>',
  });
  await tick();
  const f = w.document.querySelectorAll('iframe');
  assert.equal(f[0].getAttribute('src'), 'https://api.leadconnectorhq.com/widget/form/abc?gclid=G-4');
  assert.equal(f[1].getAttribute('data-lazy-src'), 'https://link.msgsndr.com/x?a=1&gclid=G-4');
  assert.equal(f[2].getAttribute('src'), 'https://evil.example/?u=leadconnectorhq.com');
});

test('HighLevel: white-label domains are recognized by the embed path', async () => {
  const w = page({
    highlevel: true,
    cookie: 'tid_gclid=G-7; path=/',
    body:
      '<iframe src="https://updates.agency.example/widget/form/Foz1EPMKxYgDRh3Ulcc9"></iframe>' +
      '<iframe src="https://updates.agency.example/widget/booking/abc123"></iframe>' +
      '<iframe src="https://other.example/embed/widget/form/abc"></iframe>' +
      '<iframe src="https://other.example/widget/weather/abc"></iframe>',
  });
  await tick();
  const src = [...w.document.querySelectorAll('iframe')].map((f) => f.getAttribute('src').split('?')[1]);
  assert.deepEqual(src, ['gclid=G-7', 'gclid=G-7', undefined, undefined]);
});

test('HighLevel: iframes injected later are tagged once', async () => {
  const w = page({ highlevel: true, cookie: 'tid_gclid=G-5; path=/' });
  await tick();
  w.document.body.insertAdjacentHTML('beforeend', '<div><iframe src="https://app.gohighlevel.com/f"></iframe></div>');
  await tick(10);
  assert.equal(w.document.querySelector('iframe').getAttribute('src'), 'https://app.gohighlevel.com/f?gclid=G-5');
});

test('HighLevel: opted-out visitors get untouched iframes', async () => {
  const w = page({ highlevel: true, gpc: true, body: '<iframe src="https://app.gohighlevel.com/f"></iframe>' });
  await tick();
  assert.equal(w.document.querySelector('iframe').getAttribute('src'), 'https://app.gohighlevel.com/f');
});

test('HighLevel off: iframes untouched', async () => {
  const w = page({ cookie: 'tid_gclid=G-6; path=/', body: '<iframe src="https://app.gohighlevel.com/f"></iframe>' });
  await tick();
  assert.equal(w.document.querySelector('iframe').getAttribute('src'), 'https://app.gohighlevel.com/f');
});

test('no trackers configured: does nothing', async () => {
  const w = page({ url: 'https://example.test/?gclid=X', config: { trackers: [] } });
  assert.doesNotMatch(w.document.cookie, /tid_gclid/);
  assert.equal(w.tallyho, undefined);
});

let failed = 0;
for (const [name, fn] of tests) {
  try {
    await fn();
    console.log('ok   ' + name);
  } catch (e) {
    failed++;
    console.log('FAIL ' + name + '\n     ' + (e && e.message));
  }
}
console.log(failed ? `${failed} failed` : `all ${tests.length} passed`);
process.exit(failed ? 1 : 0);
