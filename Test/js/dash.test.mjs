import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall-dash.js', import.meta.url), 'utf8');

function loadDash({ hasNow = true, liveUrl = '/live' } = {}) {
    const listeners = {};
    const intervals = [];
    const rafs = [];
    let minsInnerHtmlSets = 0;

    const barNodes = Array.from({ length: 3 }, () => ({ style: { setProperty(k, v) { this[k] = v; } } }));
    const activeEl = { textContent: '' };
    const minsEl = {
        children: barNodes,
        set innerHTML(v) { minsInnerHtmlSets++; this._html = v; },
        get innerHTML() { return this._html || ''; },
    };
    const feedEl = { innerHTML: '' };
    const nowEl = hasNow ? {
        querySelector: (sel) => ({ '[data-live=active]': activeEl, '[data-live=mins]': minsEl, '[data-live=feed]': feedEl }[sel]),
    } : null;

    const root = {
        dataset: liveUrl ? { live: liveUrl } : {},
        addEventListener(type, fn) { (listeners[type] ??= []).push(fn); },
    };

    let fetchReply = null;
    const sandbox = {
        document: {
            hidden: false,
            getElementById: (id) => (id === 'footfall' ? root : (id === 'ff-now' ? nowEl : null)),
        },
        requestAnimationFrame(fn) { rafs.push(fn); return rafs.length; },
        cancelAnimationFrame(id) { rafs[id - 1] = null; },
        setInterval(fn, ms) { intervals.push({ fn, ms }); return intervals.length; },
        fetch: async () => ({ ok: true, json: async () => fetchReply }),
    };
    const ctx = createContext(sandbox);
    runInContext(script, ctx);

    const flushRaf = () => rafs.splice(0).forEach((fn) => fn && fn());
    return {
        listeners, intervals, flushRaf, barNodes, activeEl, feedEl,
        setFetchReply: (v) => { fetchReply = v; },
        minsInnerHtmlSets: () => minsInnerHtmlSets,
    };
}

test('leaves the chart readout to Harbor and only polls', () => {
    const { listeners } = loadDash();
    assert.deepEqual(Object.keys(listeners), ['click']);
});

test('does not schedule a realtime poll timer when the realtime card is absent', () => {
    const { intervals } = loadDash({ hasNow: false });
    assert.equal(intervals.length, 0);
});

test('updates realtime minute bars in place when bar count matches', async () => {
    const { intervals, flushRaf, setFetchReply, barNodes, activeEl, feedEl, minsInnerHtmlSets } = loadDash({ hasNow: true });
    assert.equal(intervals.length, 1);
    setFetchReply({ active: 7, per_minute: [1, 2, 4], recent: [{ kind: 'event', name: '<b>', path: '/a', country: 'US', device: 'mobile', ago: 5 }] });
    intervals[0].fn();
    await new Promise((r) => setTimeout(r, 0));
    flushRaf();
    assert.equal(activeEl.textContent, '7');
    assert.equal(minsInnerHtmlSets(), 0);
    assert.deepEqual(barNodes.map((b) => b.style['--h']), ['25%', '50%', '100%']);
    assert.match(feedEl.innerHTML, /<span class="kd-k ev">&lt;b&gt;<\/span><span class="kd-lab">\/a<\/span>/);
});
