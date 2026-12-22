import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall.js', import.meta.url), 'utf8');
const scriptPath = 'plugins/Footfall/Assets/js/footfall.js';
const collectQuery = '?controller=FootfallCollectController&action=collect&plugin=Footfall';

const views = (calls) => calls.filter(({ body }) => body.x === undefined);

function loadTracker({ navigator = {}, localStorage = {}, storageThrows = false, dataset = { site: 'site-id' }, globals = {}, windowProps = {}, url = 'https://site.example/pricing?utm_source=newsletter&secret=1#top' } = {}) {
    const calls = [];
    const handlers = {};
    const listeners = {};
    const timers = [];
    const observers = {};
    const on = (type, listener) => {
        (handlers[type] ??= []).push(listener);
        listeners[type] = (event) => handlers[type].forEach((h) => h(event));
    };
    const location = new URL(url);
    const sandbox = {
        document: {
            currentScript: { src: 'https://kb.example/' + scriptPath, dataset },
            referrer: 'https://news.example/article?secret=2#top',
            title: 'Pricing',
            visibilityState: 'visible',
            documentElement: { scrollHeight: 2000, scrollWidth: 1000 },
            addEventListener: on,
        },
        window: { addEventListener: on, scrollY: 0, innerHeight: 500, ...windowProps },
        screen: { width: 1440 },
        navigator,
        history: {
            pushState(state, title, url) {
                assert.equal(this, sandbox.history);
                location.href = new URL(url, location).href;
                return 'original result';
            },
            replaceState(state, title, url) {
                location.href = new URL(url, location).href;
            },
        },
        location,
        get localStorage() {
            if (storageThrows) {
                throw new Error('Storage unavailable');
            }
            return localStorage;
        },
        setTimeout(fn) { timers.push(fn); return timers.length; },
        clearTimeout(id) { timers[id - 1] = null; },
        PerformanceObserver: class {
            constructor(callback) { this.callback = callback; }
            observe({ type }) { observers[type] = this.callback; }
        },
        performance: { getEntriesByType: (type) => (type === 'navigation' ? [{ responseStart: 120.4 }] : []) },
        URL,
        URLSearchParams,
        fetch(url, options) {
            calls.push({ url, options, body: JSON.parse(options.body) });
            return Promise.resolve();
        },
        __FOOTFALL_TEST__: true,
        ...globals,
    };
    sandbox.window.window = sandbox.window;
    const context = createContext(sandbox);
    const include = () => runInContext(script, context);
    include();
    const { window, history, document, __footfallTest } = sandbox;
    const flushTimers = () => timers.splice(0).forEach((fn) => fn && fn());
    const observe = (type, entries) => observers[type]?.({ getEntries: () => entries });
    return { window, history, document, location, __footfallTest, calls, listeners, include, flushTimers, observe, sandbox };
}

test('derives the collect URL for root and subdirectory installs', () => {
    const { collectUrl } = loadTracker().__footfallTest;
    assert.equal(collectUrl('https://kb.example/' + scriptPath), 'https://kb.example/' + collectQuery);
    assert.equal(collectUrl('https://kb.example/sub/' + scriptPath), 'https://kb.example/sub/' + collectQuery);
});

test('payload includes only the page path, host, site and optional attribution and event fields', () => {
    const { payload } = loadTracker().__footfallTest;
    const page = new URL('https://site.example/pricing?utm_source=newsletter&secret=1#top');
    const body = payload('site-id', page, 'https://news.example/story?secret=2#private', 'signup');
    assert.deepEqual({ ...body }, {
        s: 'site-id', h: 'site.example', p: '/pricing', r: 'news.example', q: 'newsletter', n: 'signup',
    });

    const barePage = new URL('https://site.example/');
    for (const referrer of ['https://site.example/old', 'invalid', 'about:blank', '']) {
        assert.deepEqual({ ...payload('site-id', barePage, referrer) }, {
            s: 'site-id', h: 'site.example', p: '/',
        });
    }
});

test('sends one cookieless POST on load', () => {
    const { calls } = loadTracker();
    assert.equal(calls.length, 1);
    const [{ url, options, body }] = calls;
    assert.equal(url, 'https://kb.example/' + collectQuery);
    assert.equal(options.method, 'POST');
    assert.equal(options.credentials, 'omit');
    assert.equal(options.referrerPolicy, 'strict-origin');
    assert.equal(options.mode, 'no-cors');
    assert.equal(options.keepalive, true);
    assert.deepEqual(body, {
        s: 'site-id', h: 'site.example', p: '/pricing', r: 'news.example', q: 'newsletter', w: 1440, i: 'Pricing',
    });
});

test('omits an empty utm_source from the payload', () => {
    const { payload } = loadTracker().__footfallTest;
    const page = new URL('https://site.example/pricing?utm_source=');
    assert.deepEqual({ ...payload('site-id', page, '') }, {
        s: 'site-id', h: 'site.example', p: '/pricing',
    });
});

test('including the tracker twice reports each view once', () => {
    const { history, calls, include } = loadTracker();
    include();
    history.pushState({}, '', '/signup');
    history.pushState({}, '', '/pricing');
    assert.deepEqual(views(calls).map(({ body }) => body.p), ['/pricing', '/signup', '/pricing']);
});

test('reports views when pushState or popstate changes the path', () => {
    const loaded = loadTracker();
    const { history, location, listeners } = loaded;
    const calls = { get length() { return views(loaded.calls).length; } };
    Object.defineProperty(calls, 1, { get: () => views(loaded.calls)[1] });
    Object.defineProperty(calls, 2, { get: () => views(loaded.calls)[2] });
    assert.equal(history.pushState({}, '', '/signup'), 'original result');
    assert.equal(calls.length, 2);
    assert.equal(calls[1].body.p, '/signup');
    history.pushState({}, '', '/signup?private=1#top');
    assert.equal(calls.length, 2);

    location.pathname = '/pricing';
    listeners.popstate();
    assert.equal(calls.length, 3);
    assert.equal(calls[2].body.p, '/pricing');
    listeners.popstate();
    assert.equal(calls.length, 3);
});

test('reports explicit and delegated click events', () => {
    const { window, calls, listeners } = loadTracker();
    window.footfall('signup');
    assert.equal(calls[1].body.n, 'signup');

    listeners.click({ target: { closest(selector) {
        assert.equal(selector, '[data-footfall-event],[data-umami-event]');
        return { dataset: { footfallEvent: 'demo' } };
    } } });
    assert.equal(calls[2].body.n, 'demo');
});

test('opts out for DNT, GPC and local storage, and tolerates unavailable storage', () => {
    for (const options of [
        { navigator: { doNotTrack: '1' } },
        { navigator: { globalPrivacyControl: true } },
        { localStorage: { footfallIgnore: '1' } },
    ]) {
        const { calls, window, listeners } = loadTracker(options);
        assert.equal(calls.length, 0);
        assert.equal(window.footfall, undefined);
        assert.deepEqual(listeners, {});
    }

    assert.equal(loadTracker({ storageThrows: true }).calls.length, 1);
    assert.equal(loadTracker({ localStorage: { get footfallIgnore() { throw new Error('Denied'); } } }).calls.length, 1);
});


test('accepts Umami tags: data-website-id, data-umami-event attributes and window.umami.track', () => {
    const { window, calls, listeners } = loadTracker({ dataset: { websiteId: 'f6794da1-c243-4ad9-a580-1b8946c46369' } });
    assert.equal(calls[0].body.s, 'f6794da1-c243-4ad9-a580-1b8946c46369');

    window.umami.track('signup', { plan: 'pro', seats: 3 });
    assert.deepEqual([calls[1].body.n, { ...calls[1].body.d }], ['signup', { plan: 'pro', seats: 3 }]);
    window.umami.track();
    assert.equal(calls[2].body.n, undefined, 'track() with no name is a page view.');
    window.footfall('upgrade', { from: 'free' });
    assert.deepEqual({ ...calls[3].body.d }, { from: 'free' });

    listeners.click({ target: { closest: () => ({ dataset: { umamiEvent: 'buy', umamiEventPlan: 'pro', umamiEventCurrencyCode: 'EUR', other: 'x' } }) } });
    assert.deepEqual([calls[4].body.n, { ...calls[4].body.d }], ['buy', { plan: 'pro', currencyCode: 'EUR' }]);
});

test('an existing window.umami is left alone', () => {
    const umami = { track() {} };
    assert.equal(loadTracker({ windowProps: { umami } }).window.umami, umami);
});

test('sends language, screen width, title, tag, the other UTM fields and a paid-click flag', () => {
    const { calls } = loadTracker({
        url: 'https://site.example/?utm_source=ads&utm_medium=cpc&utm_campaign=winter&gclid=abc123',
        dataset: { site: 'site-id', tag: 'beta' },
        navigator: { language: 'de-AT' },
    });
    const body = calls[0].body;
    assert.deepEqual({ ...body.u }, { medium: 'cpc', campaign: 'winter' });
    assert.equal(body.q, 'ads');
    assert.deepEqual([body.k, body.l, body.w, body.t, body.i], [1, 'de-AT', 1440, 'beta', 'Pricing']);
    assert.equal(JSON.stringify(body).includes('abc123'), false, 'The click id value is never sent.');
});

test('debounces replaceState, and auto page views can be turned off', () => {
    const { history, calls, flushTimers } = loadTracker();
    history.replaceState({}, '', '/a');
    history.replaceState({}, '', '/b');
    assert.equal(views(calls).length, 1);
    flushTimers();
    assert.deepEqual(views(calls).map(({ body }) => body.p), ['/pricing', '/b']);

    const manual = loadTracker({ dataset: { site: 'site-id', autoPageview: 'false' } });
    manual.history.pushState({}, '', '/next');
    assert.equal(views(manual.calls).length, 0);
    manual.window.umami.track();
    assert.equal(views(manual.calls)[0].body.p, '/next');
});

test('skips excluded paths and lets a before-send hook change or cancel a hit', () => {
    const excluded = loadTracker({ url: 'https://site.example/admin/users', dataset: { site: 'site-id', exclude: '/admin/*, /draft' } });
    assert.equal(excluded.calls.length, 0);
    excluded.history.pushState({}, '', '/draft');
    assert.equal(excluded.calls.length, 0);
    excluded.history.pushState({}, '', '/drafts');
    assert.equal(excluded.calls.length, 1);

    const seen = [];
    const hooked = loadTracker({ dataset: { site: 'site-id', beforeSend: 'shape' } });
    hooked.window.shape = (type, hit) => { seen.push(type); return hit.n === 'secret' ? false : { ...hit, p: '/masked' }; };
    hooked.window.footfall('secret');
    hooked.window.footfall('ok');
    assert.deepEqual(seen, ['event', 'event']);
    assert.deepEqual(hooked.calls.slice(1).map(({ body }) => [body.n, body.p]), [['ok', '/masked']]);
});

test('sends one page-leave beacon with web vitals', () => {
    const { calls, listeners, observe, document } = loadTracker();
    observe('largest-contentful-paint', [{ startTime: 900 }, { startTime: 1234.56 }]);
    observe('layout-shift', [{ value: 0.05, hadRecentInput: false }, { value: 0.5, hadRecentInput: true }, { value: 0.01 }]);
    observe('paint', [{ name: 'first-contentful-paint', startTime: 600 }]);
    observe('event', [{ duration: 40 }, { duration: 180 }]);
    document.visibilityState = 'hidden';
    listeners.visibilitychange();
    listeners.pagehide();
    const beacons = calls.filter(({ body }) => body.x === 1);
    assert.equal(beacons.length, 1);
    assert.deepEqual({ ...beacons[0].body.v }, { lcp: 1235, cls: 0.06, fcp: 600, inp: 180, ttfb: 120 });
    assert.equal(beacons[0].body.p, '/pricing');
    assert.equal(beacons[0].body.c, undefined, 'No clicks without data-heatmaps.');
});

test('with data-heatmaps, records element clicks, rage clicks and scroll depth, and flushes on navigation', () => {
    const { calls, listeners, history, sandbox } = loadTracker({ dataset: { site: 'site-id', heatmaps: '' } });
    const button = {
        tagName: 'BUTTON', id: 'buy', classList: [], textContent: '  Buy\n now  ', getAttribute: () => null,
        parentElement: { tagName: 'MAIN', id: '', classList: ['shop'], parentElement: null },
    };
    const field = { tagName: 'INPUT', id: '', classList: ['email'], value: 'me@example.com', getAttribute: () => null, parentElement: button.parentElement };
    const click = (el, x, y) => listeners.click({ target: { closest: (sel) => (sel.includes('data-umami-event') ? null : el) }, pageX: x, pageY: y, timeStamp: 1000 });
    click(button, 150, 520);
    click(button, 150, 520);
    click(button, 151, 520);
    click(field, 990, 10);
    sandbox.window.scrollY = 1100;
    listeners.scroll();
    history.pushState({}, '', '/next');

    const beacon = calls.find(({ body }) => body.x === 1).body;
    assert.equal(beacon.p, '/pricing', 'Clicks belong to the page they happened on.');
    assert.deepEqual(beacon.c.map((c) => [...c]), [
        ['#buy', 'Buy now', 3, 10, 0],
        ['#buy', 'Buy now', 3, 10, 0],
        ['#buy', 'Buy now', 3, 10, 1],
        ['main.shop>input.email', '', 19, 0, 0],
    ]);
    assert.equal(beacon.y, 8);
    assert.equal(JSON.stringify(beacon).includes('me@example.com'), false, 'Typed values are never read.');
    assert.equal(views(calls).at(-1).body.p, '/next');
});

test('coalesces scroll depth with requestAnimationFrame, stops at band 10, and samples pending scroll on flush', () => {
    let scrollHeightReads = 0;
    const rafs = [];
    const { calls, listeners, history, sandbox } = loadTracker({
        dataset: { site: 'site-id', heatmaps: '' },
        globals: {
            requestAnimationFrame: (fn) => { rafs.push(fn); return rafs.length; },
            cancelAnimationFrame: (id) => { rafs[id - 1] = null; },
        },
    });
    Object.defineProperty(sandbox.document.documentElement, 'scrollHeight', {
        get() { scrollHeightReads++; return 2000; },
    });
    // Many scroll events in one frame should schedule at most one rAF and trigger zero sync scrollHeight reads.
    sandbox.window.scrollY = 400;
    for (let i = 0; i < 20; i++) {
        listeners.scroll();
    }
    assert.equal(scrollHeightReads, 0, 'Scroll listener must not read scrollHeight synchronously.');
    assert.equal(rafs.filter(Boolean).length, 1);

    // Running the frame reads scrollHeight once.
    rafs.splice(0).forEach((fn) => fn && fn());
    assert.equal(scrollHeightReads, 1);

    // Reaching band 10 stops any further scrollHeight reads on subsequent scroll events.
    sandbox.window.scrollY = 1600;
    listeners.scroll();
    rafs.splice(0).forEach((fn) => fn && fn());
    assert.equal(scrollHeightReads, 2);
    sandbox.window.scrollY = 1700;
    listeners.scroll();
    listeners.scroll();
    assert.equal(rafs.filter(Boolean).length, 0, 'No rAF scheduled once band 10 is reached.');
    assert.equal(scrollHeightReads, 2);

    // Flush sends band 10.
    history.pushState({}, '', '/next');
    const beacon = calls.find(({ body }) => body.x === 1).body;
    assert.equal(beacon.y, 10);
});

test('disconnects PerformanceObservers after vitals flush and ignores hadRecentInput-only shifts', () => {
    let disconnects = 0;
    const observers = {};
    const { calls, listeners, document } = loadTracker({
        globals: {
            PerformanceObserver: class {
                constructor(callback) { this.callback = callback; }
                observe({ type }) { observers[type] = { cb: this.callback, disconnected: false }; this.type = type; }
                disconnect() { disconnects++; if (observers[this.type]) observers[this.type].disconnected = true; }
            },
        },
    });
    // FCP disconnects its own paint observer immediately.
    observers.paint.cb({ getEntries: () => [{ name: 'first-contentful-paint', startTime: 500 }] });
    assert.equal(observers.paint.disconnected, true);

    // Flush vitals once on hidden -> disconnects remaining observers.
    document.visibilityState = 'hidden';
    listeners.visibilitychange();
    assert.equal(disconnects, 4);
    assert.equal(calls.filter(({ body }) => body.x === 1).length, 1);

    // Even if a late hadRecentInput shift fires on a fresh tracker with no ttfb, it must not trigger a beacon.
    const fresh = loadTracker({
        globals: { performance: { getEntriesByType: () => [] } },
    });
    fresh.observe('layout-shift', [{ value: 0.5, hadRecentInput: true }]);
    fresh.document.visibilityState = 'hidden';
    fresh.listeners.visibilitychange();
    assert.equal(fresh.calls.filter(({ body }) => body.x === 1).length, 0);
});

test('stops running closest() once 30 clicks are buffered and bounds label() DOM traversal', () => {
    const { listeners, __footfallTest } = loadTracker({ dataset: { site: 'site-id', heatmaps: '' } });
    let closestCalls = 0;
    const el = { tagName: 'BUTTON', id: 'b', classList: [], textContent: 'Go', getAttribute: () => null, parentElement: null };
    for (let i = 0; i < 40; i++) {
        listeners.click({
            target: { closest: (sel) => { if (sel.includes('data-umami-event')) return null; closestCalls++; return el; } },
            pageX: 10, pageY: 10, timeStamp: i * 2000,
        });
    }
    assert.equal(closestCalls, 30, 'Heatmap click handler must check the 30-click cap before running closest().');

    // Bounded label() traversal on a DOM-like tree must stop after 40 chars without reading el.textContent or inputs.
    let readWholeTextContent = false;
    let visitedTail = false;
    const container = {
        tagName: 'MAIN',
        getAttribute: () => null,
        get textContent() { readWholeTextContent = true; return 'should not read'; },
        childNodes: [
            { nodeType: 1, tagName: 'TEXTAREA', getAttribute: () => null, childNodes: [{ nodeType: 3, nodeValue: 'secret typed text' }] },
            { nodeType: 3, nodeValue: '  Hello   world, this heading is longer than forty characters in total  ' },
            { get nodeType() { visitedTail = true; return 3; }, nodeValue: 'never reached' },
        ],
    };
    assert.equal(__footfallTest.label(container), 'Hello world, this heading is longer than');
    assert.equal(readWholeTextContent, false);
    assert.equal(visitedTail, false);
});

test('heatmap labels and selectors leave the browser without addresses or long numbers', () => {
    const { __footfallTest } = loadTracker();
    const text = (value) => ({ tagName: 'A', childNodes: [{ nodeType: 3, nodeValue: value }] });
    assert.equal(__footfallTest.label(text('Mail alice@example.com or 0123456')), 'Mail or #');
    assert.equal(__footfallTest.label({ tagName: 'A', getAttribute: () => 'alice@example.com' }), '');
    assert.equal(__footfallTest.selector({ id: 'account-12345', tagName: 'A', classList: ['u-99887', 'btn'], parentElement: null }), 'a.btn');
});
