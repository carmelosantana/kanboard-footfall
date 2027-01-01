import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall.js', import.meta.url), 'utf8');

function load(dataset = { site: 'site-id' }) {
    const calls = [];
    const on = () => {};
    const sandbox = {
        document: {
            currentScript: { src: 'https://kb.example/plugins/Footfall/Assets/js/footfall.js', dataset },
            referrer: '', title: '', visibilityState: 'visible',
            documentElement: { scrollHeight: 2000, scrollWidth: 1000 }, addEventListener: on,
        },
        window: { addEventListener: on, scrollY: 0, innerHeight: 500 },
        screen: { width: 1440 },
        navigator: {},
        history: { pushState() {}, replaceState() {} },
        location: new URL('https://site.example/pricing'),
        setTimeout: () => 0, clearTimeout() {}, requestAnimationFrame: () => 0,
        URL, URLSearchParams, __FOOTFALL_TEST__: true,
        fetch(url, options) { calls.push({ url, body: JSON.parse(options.body) }); return Promise.resolve({ status: 204 }); },
    };
    sandbox.window.window = sandbox.window;
    runInContext(script, createContext(sandbox));
    return { sandbox, calls };
}

const plain = (value) => JSON.parse(JSON.stringify(value));

const { replayClient, pieces } = load().sandbox.__footfallTest ?? {};

function client({ replies = {}, record, exclude = [] } = {}) {
    const requests = [];
    const store = new Map();
    const intervals = [];
    const waiting = [];
    let at = '/pricing';
    let stopped = 0;
    let options;
    const env = {
        site: 'site-id',
        host: () => 'site.example',
        path: () => at,
        excluded: (path) => exclude.includes(path),
        storage: { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v), removeItem: (k) => store.delete(k) },
        request(path, body, keepalive) {
            requests.push({ path, body, keepalive });
            const reply = replies[path];
            const answer = typeof reply === 'function' ? reply(body) : reply;
            return Promise.resolve(answer ?? { status: 204, body: null });
        },
        load: () => Promise.resolve(record ?? ((opts) => { options = opts; return () => { stopped++; }; })),
        every(fn) { intervals.push(fn); return intervals.length; },
        clear(id) { if (id) intervals[id - 1] = null; },
        later(fn) { waiting.push(fn); return -waiting.length; },
        forget(id) { if (id) waiting[-id - 1] = null; },
    };
    const replay = replayClient(env);
    /** The address changes first, as in a browser; the tracker tells the client unless told = false. */
    const go = (path, told = true) => { at = path; if (told) replay.moved(); };
    /** The short wait after a move is over, and everything that follows from it. */
    const settle = async () => {
        waiting.splice(0).forEach((fn) => fn?.());
        for (let i = 0; i < 50; i++) await null;
    };
    return { replay, env, requests, store, intervals, options: () => options, stopped: () => stopped, go, settle };
}

const sent = (c) => c.requests.filter((r) => r.path === '/api/replay').flatMap((r) => JSON.parse(r.body.d).map((e) => e.timestamp));
const asked = (c) => c.requests.filter((r) => r.path === '/api/replay/start').map((r) => [r.body.p, r.body.t]);

/** A server that records, except on /account. */
function server(id = 'a'.repeat(32)) {
    let chunks = 0;
    return {
        '/api/replay/start': (body) => (body.p === '/account' ? { status: 403 } : { status: body.t ? 200 : 201, body: { t: body.t ?? id, q: chunks } }),
        '/api/replay': () => { chunks++; return { status: 204 }; },
    };
}

test('splits serialized events without breaking a surrogate pair', () => {
    const text = 'ab\u{1F600}cd';
    const parts = pieces(text, 3);
    assert.equal(parts.join(''), text);
    for (const part of parts) {
        assert.ok(part.length <= 3);
        assert.doesNotThrow(() => encodeURIComponent(part), 'No lone surrogate in ' + JSON.stringify(part));
    }
});

test('start asks the server, then records with everything masked and sends ordered chunks', async () => {
    const c = client({ replies: { '/api/replay/start': { status: 201, body: { t: 'a'.repeat(32), q: 0 } } } });
    assert.equal(await c.replay.start(), true);
    assert.deepEqual(plain(c.requests[0]), { path: '/api/replay/start', body: { s: 'site-id', h: 'site.example', p: '/pricing' } });
    assert.equal(c.store.get('footfallReplay'), 'a'.repeat(32));

    const options = c.options();
    assert.equal(options.maskAllInputs, true);
    assert.equal(options.maskTextSelector, '*');
    for (const tag of ['img', 'video', 'audio', 'canvas', 'svg', 'iframe']) {
        assert.match(options.blockSelector, new RegExp('(^|,)' + tag + '(,|$)'));
    }
    assert.equal(options.recordCanvas, false);
    assert.equal(options.collectFonts, false);
    assert.equal(options.inlineImages, false);

    options.emit({ type: 4, timestamp: 1 });
    options.emit({ type: 3, timestamp: 2, data: { source: 2, type: 2 } });
    await c.replay.flush();
    const chunks = c.requests.filter((r) => r.path === '/api/replay');
    assert.equal(chunks.length, 1);
    assert.deepEqual(plain({ ...chunks[0].body, d: undefined }), { t: 'a'.repeat(32), q: 0, c: 1, r: 0 });
    assert.deepEqual(JSON.parse(chunks[0].body.d), [{ type: 4, timestamp: 1 }, { type: 3, timestamp: 2, data: { source: 2, type: 2 } }]);
    assert.equal(c.intervals.length, 1, 'A timer flushes every few seconds.');
});

test('a resumed recording continues the server numbering and a large batch is split', async () => {
    const c = client({ replies: { '/api/replay/start': { status: 200, body: { t: 'b'.repeat(32), q: 7 } } } });
    c.store.set('footfallReplay', 'b'.repeat(32));
    await c.replay.start();
    assert.equal(c.requests[0].body.t, 'b'.repeat(32));
    c.options().emit({ type: 2, timestamp: 1, data: { text: 'x'.repeat(40000) } });
    await c.replay.flush(true);
    const chunks = c.requests.filter((r) => r.path === '/api/replay').map((r) => r.body);
    assert.deepEqual(chunks.map((b) => [b.q, b.m]), [[7, 1], [8, 1], [9, undefined]]);
    assert.equal(chunks.map((b) => b.d).join(''), JSON.stringify([{ type: 2, timestamp: 1, data: { text: 'x'.repeat(40000) } }]));
    assert.ok(c.requests.filter((r) => r.path === '/api/replay').every((r) => r.keepalive === true));
});

test('outside the sample nothing loads, and stop deletes what was recorded', async () => {
    let loaded = 0;
    const sampled = client({ replies: { '/api/replay/start': { status: 204, body: null } } });
    sampled.env.load = () => { loaded++; return Promise.resolve(null); };
    assert.equal(await sampled.replay.start(), false);
    assert.equal(loaded, 0);

    const c = client({ replies: { '/api/replay/start': { status: 201, body: { t: 'c'.repeat(32), q: 0 } } } });
    await c.replay.start();
    c.options().emit({ type: 4, timestamp: 1 });
    assert.equal(await c.replay.stop(), true);
    assert.equal(c.stopped(), 1);
    assert.deepEqual(plain(c.requests.at(-1).body), { t: 'c'.repeat(32) });
    assert.equal(c.requests.at(-1).path, '/api/replay/stop');
    assert.equal(c.store.has('footfallReplay'), false);
    await c.replay.flush();
    assert.equal(c.requests.filter((r) => r.path === '/api/replay').length, 0, 'Nothing is sent after stop.');
});

test('stop before the start reply arrives keeps the visit unrecorded', async () => {
    const replies = [];
    let loads = 0;
    const c = client({ replies: { '/api/replay/start': () => new Promise((resolve) => replies.push(resolve)) } });
    const load = c.env.load;
    c.env.load = () => { loads++; return load(); };
    const first = c.replay.start();
    assert.equal(await c.replay.stop(), true, 'There was a start to take back.');
    replies[0]({ status: 201, body: { t: 'e'.repeat(32), q: 0 } });
    assert.equal(await first, false);
    assert.equal(loads, 0);
    assert.equal(c.store.has('footfallReplay'), false);
    assert.deepEqual(c.requests.filter((r) => r.path === '/api/replay/stop').map((r) => r.body.t), ['e'.repeat(32)]);

    // Agreeing again while the first reply is still out records only the second one.
    const c2 = client({ replies: { '/api/replay/start': () => new Promise((resolve) => replies.push(resolve)) } });
    const a = c2.replay.start();
    await c2.replay.stop();
    const b = c2.replay.start();
    replies[2]({ status: 201, body: { t: 'b'.repeat(32), q: 0 } });
    assert.equal(await b, true);
    replies[1]({ status: 201, body: { t: 'a'.repeat(32), q: 0 } });
    assert.equal(await a, false);
    assert.equal(c2.store.get('footfallReplay'), 'b'.repeat(32));
    assert.equal(c2.stopped(), 0);
    assert.deepEqual(c2.requests.filter((r) => r.path === '/api/replay/stop').map((r) => r.body.t), ['a'.repeat(32)]);
});

test('stop while the recorder is loading never attaches it', async () => {
    let attach = 0;
    let loaded;
    const c = client({ replies: { '/api/replay/start': { status: 201, body: { t: 'f'.repeat(32), q: 0 } } } });
    c.env.load = () => new Promise((resolve) => { loaded = resolve; });
    const started = c.replay.start();
    await new Promise((resolve) => setTimeout(resolve));
    assert.equal(await c.replay.stop(), true);
    loaded(() => { attach++; return () => {}; });
    assert.equal(await started, false);
    assert.equal(attach, 0);
    assert.equal(c.requests.filter((r) => r.path === '/api/replay/stop').length, 1);
});

test('a refused chunk ends the recording', async () => {
    const c = client({ replies: { '/api/replay/start': { status: 201, body: { t: 'd'.repeat(32), q: 0 } }, '/api/replay': { status: 410 } } });
    await c.replay.start();
    c.options().emit({ type: 4, timestamp: 1 });
    await c.replay.flush();
    assert.equal(c.stopped(), 1);
    assert.equal(c.store.has('footfallReplay'), false);
});

test('the tracker offers footfall.replay only when the site turned replay on', async () => {
    const off = load();
    assert.equal(await off.sandbox.window.footfall.replay.start(), false);
    assert.equal(off.calls.filter((c) => c.url.includes('replay')).length, 0);

    const on = load({ site: 'site-id', replay: '' });
    on.sandbox.fetch = (url, options) => {
        on.calls.push({ url, body: JSON.parse(options.body) });
        return Promise.resolve({ status: 204, json: () => Promise.resolve(null) });
    };
    assert.equal(await on.sandbox.window.footfall.replay.start(), false, 'Not sampled.');
    const start = on.calls.find((c) => c.url.includes('replay'));
    assert.equal(start.url, 'https://kb.example/?controller=FootfallUmamiController&action=api&plugin=Footfall&p=/api/replay/start');
});

test('a page the site excluded is not recorded when it opens without a load', async () => {
    const c = client({ replies: server() });
    await c.replay.start();
    c.options().emit({ type: 4, timestamp: 1 });
    const before = c.options();

    c.go('/account');
    assert.equal(c.stopped(), 1, 'The recorder is off at once, before anyone is asked.');
    before.emit({ type: 3, timestamp: 2, data: { source: 0 } });
    await c.settle();
    assert.deepEqual(asked(c), [['/pricing', undefined], ['/account', 'a'.repeat(32)]]);
    assert.equal(c.options(), before, 'Nothing records there.');
    assert.deepEqual(sent(c), [1], 'What came before still counts.');

    c.go('/signup');
    await c.settle();
    assert.notEqual(c.options(), before, 'Recording goes on, from a new picture of the page.');
    c.options().emit({ type: 4, timestamp: 3 });
    await c.replay.flush();
    assert.deepEqual(asked(c).at(-1), ['/signup', 'a'.repeat(32)], 'In the same recording.');
    assert.deepEqual(c.requests.filter((r) => r.path === '/api/replay').map((r) => r.body.q), [0, 1]);
    assert.deepEqual(sent(c), [1, 3]);
});

test('an event of a new address is dropped even when nobody told the client', async () => {
    const c = client({ replies: server() });
    await c.replay.start();
    c.options().emit({ type: 4, timestamp: 1 });
    c.go('/account', false);
    c.options().emit({ type: 3, timestamp: 2, data: { source: 0 } });
    assert.equal(c.stopped(), 1);
    await c.settle();
    assert.deepEqual(sent(c), [1]);
});

test('stop on an excluded page deletes what was recorded before it', async () => {
    const c = client({ replies: server() });
    await c.replay.start();
    c.go('/account');
    await c.settle();
    assert.equal(await c.replay.stop(), true);
    assert.deepEqual(plain(c.requests.at(-1)), { path: '/api/replay/stop', body: { t: 'a'.repeat(32) }, keepalive: true });
    assert.equal(c.store.has('footfallReplay'), false);
    const count = c.requests.length;
    c.go('/signup');
    await c.settle();
    assert.equal(c.requests.length, count, 'After stop a new page asks nothing.');

    const waiting = client({ replies: server() });
    await waiting.replay.start();
    waiting.go('/signup');
    await waiting.replay.stop();
    await waiting.settle();
    assert.equal(asked(waiting).length, 1, 'Nor does a move that stop came after.');
});

test('the paths of data-exclude never ask, and recording starts on the first other page', async () => {
    const c = client({ replies: server(), exclude: ['/pricing', '/draft'] });
    assert.equal(await c.replay.start(), false);
    assert.equal(c.requests.length, 0);
    c.go('/signup');
    await c.settle();
    assert.deepEqual(asked(c), [['/signup', undefined]]);
    c.options().emit({ type: 4, timestamp: 1 });
    c.go('/draft');
    await c.settle();
    assert.equal(c.stopped(), 1);
    assert.equal(asked(c).length, 1);
    assert.deepEqual(sent(c), [1]);
});

test('a move before the start reply arrives attaches nothing to the new page until it is allowed', async () => {
    const replies = [];
    let loads = 0;
    const c = client({ replies: { '/api/replay/start': () => new Promise((resolve) => replies.push(resolve)) } });
    const load = c.env.load;
    c.env.load = () => { loads++; return load(); };
    const first = c.replay.start();
    c.go('/account');
    await c.settle();
    assert.equal(replies.length, 1, 'One question at a time, so that one visit is one recording.');
    replies[0]({ status: 201, body: { t: 'e'.repeat(32), q: 0 } });
    assert.equal(await first, false);
    await c.settle();
    assert.equal(loads, 0);
    assert.deepEqual(asked(c), [['/pricing', undefined], ['/account', 'e'.repeat(32)]]);
    replies[1]({ status: 403 });
    await c.settle();
    assert.equal(loads, 0);
    assert.equal(c.requests.some((r) => r.path === '/api/replay/stop'), false);
});

test('a move while the recorder loads attaches nothing, and moving quickly asks once', async () => {
    let attach = 0;
    const loaded = [];
    const c = client({ replies: server() });
    c.env.load = () => new Promise((resolve) => { loaded.push(() => resolve(() => { attach++; return () => {}; })); });
    const first = c.replay.start();
    for (let i = 0; i < 20; i++) await null;
    c.go('/account');
    loaded[0]();
    assert.equal(await first, false);
    assert.equal(attach, 0);
    c.go('/a');
    c.go('/b');
    await c.settle();
    loaded[1]();
    await c.settle();
    assert.equal(attach, 1);
    assert.deepEqual(asked(c).map(([p]) => p), ['/pricing', '/b']);
});

test('the tracker turns recording off in every way a page changes its address', async () => {
    const ways = {
        pushState: (s) => s.history.pushState({}, '', '/account'),
        replaceState: (s) => s.history.replaceState({}, '', '/account'),
        popstate: (s, listeners) => { s.location.pathname = '/account'; listeners.popstate.forEach((fn) => fn()); },
    };
    for (const [way, leave] of Object.entries(ways)) {
        const { sandbox } = load({ site: 'site-id', replay: '' });
        const listeners = {};
        const on = (type, fn) => (listeners[type] ??= []).push(fn);
        const to = (state, title, url) => { sandbox.location.href = new URL(url, sandbox.location).href; };
        let stopped = 0;
        delete sandbox.window.__footfallLoaded;
        Object.assign(sandbox.window, {
            addEventListener: on, rrwebRecord: () => {}, footfallRecord: () => () => { stopped++; },
        });
        sandbox.history = { pushState: to, replaceState: to };
        sandbox.setInterval = () => 1;
        sandbox.clearInterval = () => {};
        sandbox.fetch = () => Promise.resolve({ status: 201, json: () => Promise.resolve({ t: 'a'.repeat(32), q: 0 }) });
        runInContext(script, sandbox);
        assert.equal(await sandbox.window.footfall.replay.start(), true, way);
        leave(sandbox, listeners);
        assert.equal(stopped, 1, way);
    }
});

test('the tracker hands data-exclude to the replay', async () => {
    const { sandbox, calls } = load({ site: 'site-id', replay: '', exclude: '/pricing' });
    assert.equal(await sandbox.window.footfall.replay.start(), false);
    assert.equal(calls.length, 0);
});

const stops = (c) => c.requests.filter((r) => r.path === '/api/replay/stop').map((r) => r.body.t[0]);
const first = (id) => id.repeat(32);

/** Starts are answered with one id after another: a recording that is over is not gone on with. */
function rows(ids, replies = {}) {
    const left = [...ids];
    return { '/api/replay/start': (body) => (body.t ? { status: 200, body: { t: body.t, q: 0 } } : { status: 201, body: { t: first(left.shift()), q: 0 } }), ...replies };
}

test('stop deletes a recording that ended because it was full or an upload failed', async () => {
    for (const reply of [{ status: 413 }, { status: 507 }, () => Promise.reject(new Error('offline'))]) {
        const c = client({ replies: rows('ab', { '/api/replay': reply }) });
        await c.replay.start();
        c.options().emit({ type: 4, timestamp: 1 });
        await c.replay.flush();
        assert.equal(c.stopped(), 1);
        assert.deepEqual(stops(c), [], 'It stays while the visitor agrees.');
        assert.equal(await c.replay.stop(), true);
        assert.deepEqual(stops(c), ['a']);
        assert.equal(await c.replay.stop(), false, 'Nothing is left.');
        assert.equal(c.store.size, 0);
    }
});

test('stop deletes every recording of the visit, also those of earlier pages', async () => {
    const c = client({ replies: rows('ab', { '/api/replay': { status: 413 } }) });
    await c.replay.start();
    c.options().emit({ type: 4, timestamp: 1 });
    await c.replay.flush();
    await c.replay.start();
    const later = client({ replies: rows('c') });
    for (const [key, value] of c.store) later.store.set(key, value);
    assert.equal(await replayClient(later.env).stop(), true);
    assert.deepEqual(stops(later).sort(), ['a', 'b']);
    assert.equal(later.store.size, 0);

    // The server ends a recording by itself too, and the next start brings another one.
    const old = client({ replies: { '/api/replay/start': { status: 201, body: { t: first('d'), q: 0 } } } });
    old.store.set('footfallReplay', first('c'));
    await old.replay.start();
    await old.replay.stop();
    assert.deepEqual(stops(old).sort(), ['c', 'd']);
    const sampled = client({ replies: { '/api/replay/start': { status: 204, body: null } } });
    sampled.store.set('footfallReplay', first('e'));
    await sampled.replay.start();
    assert.equal(await sampled.replay.stop(), true);
    assert.deepEqual(stops(sampled), ['e']);
});

test('a deletion that failed is tried again, a few times and on the next page', async () => {
    let works = false;
    const c = client({ replies: rows('a', { '/api/replay/stop': () => (works ? { status: 204 } : { status: 500 }) }) });
    await c.replay.start();
    assert.equal(await c.replay.stop(), false, 'Not deleted yet, so it does not say so.');
    for (let i = 0; i < 9; i++) await c.settle();
    assert.equal(stops(c).length, 3, 'Not for ever.');
    assert.equal(c.store.has('footfallReplay'), false, 'And nothing records on with it.');

    works = true;
    replayClient(c.env);
    await c.settle();
    assert.equal(stops(c).length, 4);
    assert.equal(c.store.size, 0);
    replayClient(c.env);
    await c.settle();
    assert.equal(stops(c).length, 4);
});

test('a start that comes back after stop is deleted until that worked, without storage too', async () => {
    const replies = [];
    let works = false;
    const c = client({ replies: {
        '/api/replay/start': () => new Promise((resolve) => replies.push(resolve)),
        '/api/replay/stop': () => (works ? { status: 204 } : Promise.reject(new Error('offline'))),
    } });
    c.env.storage = null;
    const replay = replayClient(c.env);
    const starting = replay.start();
    await replay.stop();
    replies[0]({ status: 201, body: { t: first('a'), q: 0 } });
    assert.equal(await starting, false);
    works = true;
    await c.settle();
    await c.settle();
    assert.deepEqual(stops(c), ['a', 'a']);
});

test('a late refusal of an old recording leaves the new one alone', async () => {
    const waiting = [];
    const c = client({ replies: rows('ab', { '/api/replay': () => new Promise((resolve) => waiting.push(resolve)) }) });
    await c.replay.start();
    c.options().emit({ type: 4, timestamp: 1 });
    c.replay.flush();
    for (let i = 0; i < 5; i++) await null;
    await c.replay.stop();
    assert.equal(await c.replay.start(), true);
    waiting[0]({ status: 404 });
    for (let i = 0; i < 20; i++) await null;
    assert.equal(c.stopped(), 1, 'Only the first recorder.');
    assert.equal(c.store.get('footfallReplay'), first('b'));
});
