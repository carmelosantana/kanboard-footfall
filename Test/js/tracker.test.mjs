import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall.js', import.meta.url), 'utf8');
const scriptPath = 'plugins/Footfall/Assets/js/footfall.js';
const collectQuery = '?controller=FootfallCollectController&action=collect&plugin=Footfall';

function loadTracker({ navigator = {}, localStorage = {}, storageThrows = false } = {}) {
    const calls = [];
    const listeners = {};
    const location = new URL('https://site.example/pricing?utm_source=newsletter&secret=1#top');
    const sandbox = {
        document: {
            currentScript: { src: 'https://kb.example/' + scriptPath, dataset: { site: 'site-id' } },
            referrer: 'https://news.example/article?secret=2#top',
            addEventListener(type, listener) { listeners[type] = listener; },
        },
        window: {
            addEventListener(type, listener) { listeners[type] = listener; },
        },
        navigator,
        history: {
            pushState(state, title, url) {
                assert.equal(this, sandbox.history);
                location.href = new URL(url, location).href;
                return 'original result';
            },
        },
        location,
        get localStorage() {
            if (storageThrows) {
                throw new Error('Storage unavailable');
            }
            return localStorage;
        },
        URL,
        URLSearchParams,
        fetch(url, options) {
            calls.push({ url, options, body: JSON.parse(options.body) });
            return Promise.resolve();
        },
        __FOOTFALL_TEST__: true,
    };
    const context = createContext(sandbox);
    const include = () => runInContext(script, context);
    include();
    const { window, history, __footfallTest } = sandbox;
    return { window, history, location, __footfallTest, calls, listeners, include };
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
        s: 'site-id', h: 'site.example', p: '/pricing', r: 'news.example', q: 'newsletter',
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
    assert.deepEqual(calls.map(({ body }) => body.p), ['/pricing', '/signup', '/pricing']);
});

test('reports views when pushState or popstate changes the path', () => {
    const { history, location, calls, listeners } = loadTracker();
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
        assert.equal(selector, '[data-footfall-event]');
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
