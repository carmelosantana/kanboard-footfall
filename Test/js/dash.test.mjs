import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall-dash.js', import.meta.url), 'utf8');

function loadDash({ hasNow = true, liveUrl = '/live' } = {}) {
    const listeners = {};
    const intervals = [];
    const rafs = [];
    let jsonParses = 0;
    let qsaCalls = 0;
    let tipSets = 0;
    let minsInnerHtmlSets = 0;

    const rows = [
        { cells: [{ innerHTML: 'Day' }, { innerHTML: 'Visitors' }, { innerHTML: 'Prev' }, { innerHTML: 'Change' }] },
        { cells: [{ innerHTML: 'May 1' }, { innerHTML: '10' }, { innerHTML: '8' }, { innerHTML: '+25%' }] },
        { cells: [{ innerHTML: 'May 2' }, { innerHTML: '20' }, { innerHTML: '10' }, { innerHTML: '+100%' }] },
        { cells: [{ innerHTML: 'May 3' }, { innerHTML: '30' }, { innerHTML: '15' }, { innerHTML: '+100%' }] },
    ];
    const cross = { hidden: true, style: {}, firstChild: { style: {} }, lastChild: { hidden: true, style: {} } };
    const tip = {
        hidden: true,
        style: {},
        _html: '',
        get innerHTML() { return this._html; },
        set innerHTML(v) { tipSets++; this._html = v; },
    };
    const plot = {
        dataset: { chart: JSON.stringify({ y: [10, 50, 100], z: [8, 25, 50] }) },
        classList: { contains: (c) => c === 'ff-plot' },
        firstChild: { getBoundingClientRect: () => ({ left: 0, width: 300 }) },
        parentNode: { querySelectorAll: () => { qsaCalls++; return rows; } },
        querySelector: (sel) => (sel === '.ff-cross' ? cross : tip),
        closest: (sel) => (sel === '.ff-plot' ? plot : null),
    };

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
        JSON: {
            parse(s) { jsonParses++; return JSON.parse(s); },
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
        plot, tip, cross, listeners, intervals, flushRaf, barNodes, activeEl,
        setFetchReply: (v) => { fetchReply = v; },
        counts: () => ({ jsonParses, qsaCalls, tipSets, minsInnerHtmlSets }),
    };
}

test('caches chart metadata and skips tooltip DOM writes when pointer stays in the same bucket', () => {
    const { plot, listeners, flushRaf, counts } = loadDash();
    const move = (x) => listeners.pointermove.forEach((fn) => fn({ target: plot, clientX: x }));

    // 10 moves within bucket 0, then 10 moves within bucket 2.
    for (let x = 0; x < 10; x++) {
        move(x);
        flushRaf();
    }
    for (let x = 280; x < 290; x++) {
        move(x);
        flushRaf();
    }
    assert.deepEqual(counts(), { jsonParses: 1, qsaCalls: 1, tipSets: 2, minsInnerHtmlSets: 0 });
});

test('does not schedule a realtime poll timer when the realtime card is absent', () => {
    const { intervals } = loadDash({ hasNow: false });
    assert.equal(intervals.length, 0);
});

test('updates realtime minute bars in place when bar count matches', async () => {
    const { intervals, flushRaf, setFetchReply, barNodes, activeEl, counts } = loadDash({ hasNow: true });
    assert.equal(intervals.length, 1);
    setFetchReply({ active: 7, per_minute: [1, 2, 4], recent: [] });
    intervals[0].fn();
    await new Promise((r) => setTimeout(r, 0));
    flushRaf();
    assert.equal(activeEl.textContent, '7');
    assert.equal(counts().minsInnerHtmlSets, 0);
    assert.deepEqual(barNodes.map((b) => b.style['--h']), ['25%', '50%', '100%']);
});
