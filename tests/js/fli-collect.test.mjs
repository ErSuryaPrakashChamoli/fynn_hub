/*
 * Behaviour test of the website snippet (resources/js/fli-collect.js), run
 * with `npm run test:js`. The snippet runs in a Node VM against a minimal
 * stand-in for the browser (document, storage, sendBeacon); real browsers
 * are not covered.
 */
import fs from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const source = fs.readFileSync(new URL('../../resources/js/fli-collect.js', import.meta.url), 'utf8');
const config = { site: 'site_TEST', endpoint: 'https://hub.test/api/v1/collect', experiments: [{ key: 'hero', variants: [{ key: 'a', weight: 50 }, { key: 'b', weight: 50 }] }] };
const code = source.replace('__FLI_CONFIG__', JSON.stringify(config));

function storage(seed = {}) {
    const map = new Map(Object.entries(seed));
    return { getItem: (k) => (map.has(k) ? map.get(k) : null), setItem: (k, v) => map.set(k, String(v)), removeItem: (k) => map.delete(k), map };
}

function load({ consentAttr = null, gpc = false, local = storage(), session = storage(), path = '/loans', search = '?utm_source=google&utm_campaign=q4&email=a@b.test', experimentNodes = ['hero'] } = {}) {
    const listeners = {};
    const beacons = [];
    const attributes = {};
    const timers = [];
    const on = (target) => (type, fn) => { (listeners[target + ':' + type] ||= []).push(fn); };
    const location = { pathname: path, search };
    const history = { pushState(state, title, url) { location.pathname = url; } };
    const sandbox = {
        window: null,
        document: {
            currentScript: { getAttribute: (name) => (name === 'data-consent' ? consentAttr : null) },
            referrer: 'https://www.google.com/',
            readyState: 'complete',
            visibilityState: 'visible',
            documentElement: { setAttribute: (k, v) => { attributes[k] = v; } },
            querySelectorAll: () => experimentNodes.map((key) => ({ getAttribute: () => key })),
            addEventListener: on('document'),
        },
        navigator: { globalPrivacyControl: gpc, sendBeacon: (url, blob) => { beacons.push({ url, blob }); return true; } },
        localStorage: local,
        sessionStorage: session,
        location,
        history,
        crypto: globalThis.crypto,
        Blob, URLSearchParams, JSON, Math, Date, Object, Array, String, Uint8Array, parseInt,
        setTimeout: (fn) => { timers.push(fn); return timers.length; },
        clearTimeout: () => {},
    };
    sandbox.window = sandbox;
    sandbox.window.addEventListener = on('window');
    vm.createContext(sandbox);
    vm.runInContext(code, sandbox);
    const fire = (target, type, event) => (listeners[target + ':' + type] || []).forEach((fn) => fn(event));
    const runTimers = () => { while (timers.length) timers.shift()(); };
    const events = async () => {
        const all = [];
        for (const beacon of beacons) {
            assert.equal(beacon.url, config.endpoint);
            assert.equal(beacon.blob.type, 'text/plain');
            const body = JSON.parse(await beacon.blob.text());
            assert.equal(body.site, 'site_TEST');
            assert.ok(body.events.length <= 20);
            all.push(...body.events);
        }
        return all;
    };
    return { sandbox, fire, runTimers, events, attributes, local, session, location };
}

function form(key, attrs = {}) {
    return { tagName: 'FORM', hasAttribute: (n) => n in attrs, getAttribute: (n) => (n === 'data-fli-form' ? key : attrs[n] ?? null) };
}

// 1. A visit: page view, experiment, CTA, two forms, one sent, then leaving.
const page = load();
const apply = form('apply');
const callback = form(null, { id: 'callback' });
const ignored = form('secret', { 'data-fli-ignore': '' });
page.fire('document', 'click', { target: { closest: () => ({ getAttribute: () => 'Apply now', textContent: 'x' }) } });
page.fire('document', 'focusin', { type: 'focusin', target: { form: apply, name: 'name' } });
page.fire('document', 'input', { type: 'input', target: { form: apply, name: 'mobile', value: '9876543210' } });
page.fire('document', 'input', { type: 'input', target: { form: apply, name: 'mobile', value: '98765432100' } });
page.fire('document', 'focusin', { type: 'focusin', target: { form: apply, name: 'pan' } });
page.fire('document', 'change', { type: 'change', target: { form: callback, name: 'time' } });
page.fire('document', 'input', { type: 'input', target: { form: ignored, name: 'x' } });
page.fire('document', 'submit', { target: callback });
page.fire('document', 'submit', { target: callback });
page.fire('window', 'pagehide', {});
page.runTimers();
let events = await page.events();
const summary = events.map((e) => [e.type, e.path, e.form ?? e.label ?? e.experiment ?? '', e.label && e.form ? e.label : '']);
assert.deepEqual(summary, [
    ['page_view', '/loans', '', ''],
    ['experiment_view', '/loans', 'hero', ''],
    ['cta_click', '/loans', 'Apply now', ''],
    ['form_start', '/loans', 'apply', ''],
    ['form_start', '/loans', 'callback', ''],
    ['form_submit', '/loans', 'callback', ''],
    ['form_abandon', '/loans', 'apply', 'pan'],
]);
assert.deepEqual(events[0].utm, { source: 'google', campaign: 'q4' });
assert.equal(events[0].referrer, 'https://www.google.com/');
assert.ok(!JSON.stringify(events).includes('9876543210'), 'never sends what was typed');
assert.ok(!JSON.stringify(events).includes('a@b.test'), 'never sends the query string');
assert.equal(new Set(events.map((e) => e.visitor)).size, 1);
assert.equal(new Set(events.map((e) => e.session)).size, 1);
assert.match(events[0].visitor, /^[0-9a-f]{32}$/);
assert.equal(events[1].variant, page.attributes['data-fli-hero']);
assert.equal(page.sandbox.FLI.variant('hero'), page.attributes['data-fli-hero']);
assert.equal(page.local.map.has('fli_vid'), false, 'no persistent ID without consent');
console.log('visit: ok');

// 2. SPA navigation reports the new page once.
page.sandbox.history.pushState({}, '', '/apply');
page.runTimers();
page.sandbox.history.pushState({}, '', '/apply');
page.runTimers();
events = await page.events();
assert.deepEqual(events.filter((e) => e.type === 'page_view').map((e) => e.path), ['/loans', '/apply']);
console.log('spa: ok');

// 3. Consent keeps the same visitor (and variant) across visits; withdrawing it forgets them.
const local = storage();
const first = load({ consentAttr: 'granted', local });
first.runTimers();
const firstVisitor = (await first.events())[0].visitor;
assert.equal(local.getItem('fli_vid'), firstVisitor);
const second = load({ consentAttr: 'granted', local, session: storage() });
second.runTimers();
assert.equal((await second.events())[0].visitor, firstVisitor, 'the same visitor on a later visit');
assert.equal(second.attributes['data-fli-hero'], first.attributes['data-fli-hero']);
const withoutConsent = load({ local, session: storage() });
withoutConsent.runTimers();
assert.notEqual((await withoutConsent.events())[0].visitor, firstVisitor, 'without consent the stored ID is not read');
withoutConsent.sandbox.FLI.consent(true);
const remembered = load({ local, session: storage() });
remembered.runTimers();
assert.equal(local.getItem('fli_consent'), 'granted');
assert.equal((await remembered.events())[0].visitor, local.getItem('fli_vid'), 'FLI.consent(true) is remembered');
remembered.sandbox.FLI.consent(false);
assert.equal(local.getItem('fli_vid'), null);
assert.equal(local.getItem('fli_consent'), null);
console.log('consent: ok');

// 4. Global Privacy Control overrides consent.
const gpcLocal = storage();
const gpc = load({ consentAttr: 'granted', gpc: true, local: gpcLocal });
gpc.runTimers();
assert.equal(gpcLocal.getItem('fli_vid'), null, 'the consent attribute does not override Global Privacy Control');
gpc.sandbox.FLI.consent(true);
gpc.sandbox.FLI.cta('After consent');
gpc.runTimers();
assert.equal(gpcLocal.getItem('fli_vid'), null, 'FLI.consent(true) does not override Global Privacy Control');
console.log('gpc: ok');

// 5. A new session after 30 minutes idle; the same one before.
const session = storage();
const a = load({ session });
a.runTimers();
const sessionA = (await a.events())[0].session;
session.setItem('fli_seen', String(Date.now() - 29 * 60000));
const b = load({ session });
b.runTimers();
assert.equal((await b.events())[0].session, sessionA);
session.setItem('fli_seen', String(Date.now() - 31 * 60000));
const c = load({ session });
c.runTimers();
assert.notEqual((await c.events())[0].session, sessionA);
console.log('sessions: ok');

// 6. Variants follow the weights, and experiments not shown are not counted.
const counts = { a: 0, b: 0 };
for (let i = 0; i < 4000; i++) {
    const run = load({ session: storage(), experimentNodes: [] });
    counts[run.attributes['data-fli-hero']]++;
    run.runTimers();
    assert.ok(!(await run.events()).some((e) => e.type === 'experiment_view'));
}
assert.ok(Math.abs(counts.a - 2000) < 150, JSON.stringify(counts));
console.log('weights: ok');

// 7. Batches of at most 20 events.
const busy = load();
for (let i = 0; i < 45; i++) {
    busy.sandbox.FLI.cta('Button ' + i);
}
busy.runTimers();
assert.equal((await busy.events()).length, 47);
console.log('batches: ok');

// 8. Loaded twice, it runs once.
const twice = load();
vm.runInContext(code, twice.sandbox);
twice.runTimers();
assert.equal((await twice.events()).filter((e) => e.type === 'page_view').length, 1);
console.log('loaded twice: ok');
