// Tests for assets/js/tallyho-highlevel.js (with tallyho.js) in jsdom.
// Run: npm install --no-save jsdom@24 && node tests/highlevel.test.mjs
import { JSDOM } from 'jsdom';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import assert from 'node:assert/strict';

const here = dirname(fileURLToPath(import.meta.url));
const read = (f) => readFileSync(join(here, '..', 'assets', 'js', f), 'utf8');
const listener = read('tallyho.js');
const highlevel = read('tallyho-highlevel.js');

const FORM = 'Foz1EPMKxYgDRh3Ulcc9';
const FORM2 = 'Lot0OuTRvl8uv4GonMCP';
const iframe = (src, attrs = '') => `<iframe src="${src}" ${attrs}></iframe>`;
const whiteLabel = iframe(`https://updates.agency.example/widget/form/${FORM}?gclid=x`, 'data-form-name="Newsletter  Signup Form"');
const own = iframe(`https://api.leadconnectorhq.com/widget/form/${FORM2}`, 'title="Get a Quote"');

// jsdom has no fake clock, so timers are run by hand.
function page({ body = whiteLabel, gpc = false, stored = {}, noStorage = false, config = { site: 'ab12cd', forms: { [FORM]: 'newsletter_signup' } } } = {}) {
  const w = new JSDOM(`<!doctype html><html><body>${body}</body></html>`, { url: 'https://example.test/', runScripts: 'outside-only' }).window;
  if (gpc) Object.defineProperty(w.navigator, 'globalPrivacyControl', { value: true, configurable: true });
  for (const [k, v] of Object.entries(stored)) w.sessionStorage.setItem(k, v);
  if (noStorage) Object.defineProperty(w, 'sessionStorage', { get() { throw new Error('blocked'); } });
  w.eval(listener);
  const timers = new Map();
  let n = 0;
  w.setTimeout = (fn, ms) => { timers.set(++n, { fn, ms }); return n; };
  w.clearTimeout = (id) => timers.delete(id);
  w.timers = timers;
  w.runTimers = () => { for (const [id, t] of [...timers]) { timers.delete(id); t.fn(); } };
  w.tallyhoHighLevel = config;
  w.eval(highlevel);
  return w;
}

const contact = ['set-sticky-contacts', '_ud', JSON.stringify({ email: 'jane@example.test', full_name: 'Jane Doe' }), 'LOC', 'CONTACTID'];
const success = (id = `inline-${FORM}`) => ['set-sticky-contacts', `embedded_iframe_${id}`, id, 'LOC', 'CONTACTID'];

function post(w, data, source) {
  const from = source === undefined ? w.document.querySelector('iframe').contentWindow : source;
  w.dispatchEvent(new w.MessageEvent('message', { data, source: from, origin: 'https://updates.agency.example' }));
}
const pushes = (w) => (w.dataLayer || []).filter((e) => e.event === 'tallyho_conversion');
const storage = (w) => Object.fromEntries(Object.keys(w.sessionStorage).map((k) => [k, w.sessionStorage.getItem(k)]));

const tests = [];
const test = (name, fn) => tests.push([name, fn]);

test('white-label form: one push with the full payload', () => {
  const w = page();
  post(w, contact);
  post(w, success());
  w.runTimers();
  const p = pushes(w);
  assert.equal(p.length, 1);
  const { entry_id, event_id, ...rest } = p[0];
  assert.deepEqual({ ...rest }, {
    event: 'tallyho_conversion',
    lx_source: 'highlevel',
    form_id: FORM,
    form_title: 'Newsletter Signup Form',
    conversion_name: 'newsletter_signup',
    delivery: 'iframe',
    meta_handled_by: '',
  });
  assert.match(entry_id, /^[a-z0-9]{20,40}$/);
  assert.equal(event_id, 'hl_ab12cd_' + entry_id);
  assert.equal(w.sessionStorage.getItem('tallyho_hl_pending'), null);
});

test('HighLevel domain, unnamed form: tracked with an empty conversion name', () => {
  const w = page({ body: own });
  post(w, success());
  w.runTimers();
  assert.equal(pushes(w)[0].form_id, FORM2);
  assert.equal(pushes(w)[0].form_title, 'Get a Quote');
  assert.equal(pushes(w)[0].conversion_name, '');
});

test('embed without form_embed.js (no iframe ID in the message) still counts', () => {
  const w = page();
  post(w, ['set-sticky-contacts', 'embedded_iframe_undefined', undefined, 'LOC', 'CONTACTID']);
  w.runTimers();
  assert.equal(pushes(w).length, 1);
});

test('contact details are never pushed or stored', () => {
  const w = page();
  post(w, contact);
  post(w, success());
  const held = JSON.stringify(storage(w));
  w.runTimers();
  const all = held + JSON.stringify(w.dataLayer) + JSON.stringify(storage(w));
  assert.doesNotMatch(all, /jane|Jane|CONTACTID/);
});

test('other HighLevel messages are ignored', () => {
  const w = page();
  for (const m of [contact, ['iframeLoaded'], ['fetch-sticky-contacts', 'LOC'], ['highlevel.setHeight', { height: 5 }], 'text', null, {}, ['set-sticky-contacts'], ['set-sticky-contacts', 5]]) post(w, m);
  w.runTimers();
  assert.equal(pushes(w).length, 0);
});

test('calendars and surveys are ignored, though calendars send the same message', () => {
  for (const kind of ['booking', 'survey', 'quiz']) {
    const w = page({ body: iframe(`https://api.leadconnectorhq.com/widget/${kind}/${FORM}`) });
    post(w, success());
    w.runTimers();
    assert.equal(pushes(w).length, 0, kind);
  }
});

test('messages from anything but a HighLevel form iframe are ignored', () => {
  const w = page({ body: iframe('https://ads.example/x') + whiteLabel });
  post(w, success());
  post(w, success(), w);
  post(w, success(), null);
  w.runTimers();
  assert.equal(pushes(w).length, 0);
});

test('repeated message for one submission pushes once', () => {
  const w = page();
  post(w, success());
  w.runTimers();
  post(w, success());
  w.runTimers();
  assert.equal(pushes(w).length, 1);
});

test('two forms submitted close together both push', () => {
  const w = page({ body: whiteLabel + own });
  const [a, b] = w.document.querySelectorAll('iframe');
  post(w, success(), a.contentWindow);
  post(w, success(), b.contentWindow);
  w.runTimers();
  assert.deepEqual([...pushes(w).map((p) => p.form_id)], [FORM, FORM2]);
});

test('iframe added after page load is tracked', () => {
  const w = page({ body: '' });
  w.document.body.innerHTML = whiteLabel;
  post(w, success());
  w.runTimers();
  assert.equal(pushes(w).length, 1);
});

test('redirect: held on the first page, pushed once by the next', () => {
  const w = page();
  post(w, success());
  w.dispatchEvent(new w.Event('beforeunload'));
  assert.equal(pushes(w).length, 0);
  assert.deepEqual([...w.timers.values()].map((t) => t.ms), [10000], 'short hold replaced by the long one');

  const next = page({ body: '', stored: storage(w) });
  const p = pushes(next);
  assert.equal(p.length, 1);
  assert.equal(p[0].delivery, 'redirect');
  assert.equal(p[0].conversion_name, 'newsletter_signup');

  const refreshed = page({ body: '', stored: storage(next) });
  assert.equal(pushes(refreshed).length, 0, 'refresh does not repeat it');
});

test('back button to the first page after a redirect does not push again', () => {
  const w = page();
  post(w, success());
  w.dispatchEvent(new w.Event('beforeunload'));
  const next = page({ body: '', stored: storage(w) });
  w.sessionStorage.clear();
  for (const [k, v] of Object.entries(storage(next))) w.sessionStorage.setItem(k, v);
  w.runTimers();
  assert.equal(pushes(w).length, 0);
});

test('navigation that never finishes still pushes on the first page', () => {
  const w = page();
  post(w, success());
  w.dispatchEvent(new w.Event('beforeunload'));
  w.runTimers();
  assert.equal(pushes(w).length, 1);
  assert.equal(pushes(page({ body: '', stored: storage(w) })).length, 0);
});

test('stale or unreadable stored conversion is dropped', () => {
  const data = { source: 'highlevel', form_id: FORM, entry_id: 'abcdefgh12345678' };
  for (const v of [JSON.stringify({ at: Date.now() - 121000, data }), JSON.stringify({ at: Date.now() + 60000, data }), 'garbage', 'null']) {
    const w = page({ body: '', stored: { tallyho_hl_pending: v } });
    assert.equal(pushes(w).length, 0);
    assert.equal(w.sessionStorage.getItem('tallyho_hl_pending'), null);
  }
});

test('Global Privacy Control: nothing pushed or stored, here or on the next page', () => {
  const w = page({ gpc: true });
  post(w, success());
  assert.deepEqual(storage(w), {});
  w.runTimers();
  assert.equal(pushes(w).length, 0);

  const before = page();
  post(before, success());
  assert.equal(pushes(page({ body: '', gpc: true, stored: storage(before) })).length, 0);
});

test('blocked sessionStorage: pushes right away', () => {
  const w = page({ noStorage: true });
  post(w, success());
  assert.equal(pushes(w).length, 1);
});

test('Gravity Forms still needs a numeric entry ID', () => {
  const w = page();
  assert.equal(w.tallyho.push({ source: 'gravityforms', entry_id: 'abcdefgh1234' }), false);
  assert.equal(w.tallyho.push({ source: 'highlevel', entry_id: '<script>x' }), false);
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
