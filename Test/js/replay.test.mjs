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

function client({ replies = {}, record } = {}) {
    const requests = [];
    const store = new Map();
    const intervals = [];
    let stopped = 0;
    let options;
    const env = {
        site: 'site-id',
        host: () => 'site.example',
        path: () => '/pricing',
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
    };
    return { replay: replayClient(env), env, requests, store, intervals, options: () => options, stopped: () => stopped };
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
