import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const tracker = readFileSync(new URL('../../Assets/js/footfall.js', import.meta.url), 'utf8');
const overlay = readFileSync(new URL('../../Assets/js/footfall-overlay.js', import.meta.url), 'utf8');
const TOKEN = 'eyJzIjoxfQ.' + 'A'.repeat(43);
const plain = (value) => JSON.parse(JSON.stringify(value));

function loadTracker(url) {
    const calls = [];
    const added = [];
    const location = new URL(url);
    const sandbox = {
        document: {
            currentScript: { src: 'https://kb.example/plugins/Footfall/Assets/js/footfall.js', dataset: { site: 'site-id' } },
            referrer: '', title: '', visibilityState: 'visible',
            documentElement: { scrollHeight: 2000, scrollWidth: 1000 },
            addEventListener() {},
            createElement: () => ({}),
            head: { appendChild: (el) => added.push(el) },
        },
        window: { addEventListener() {}, scrollY: 0, innerHeight: 500 },
        screen: { width: 1440 },
        navigator: { doNotTrack: '1' },
        history: { pushState() {}, replaceState(state, title, next) { location.href = new URL(next, location).href; } },
        location,
        setTimeout: () => 0, clearTimeout() {}, requestAnimationFrame: () => 0,
        URL, URLSearchParams,
        fetch(target, options) { calls.push({ target, body: options.body }); return Promise.resolve({ status: 204 }); },
    };
    sandbox.window.window = sandbox.window;
    runInContext(tracker, createContext(sandbox));
    return { sandbox, calls, added, location };
}

test('a heat link opens the overlay, strips the token from the address and counts nothing', () => {
    const { sandbox, calls, added, location } = loadTracker('https://site.example/pricing?x=1#footfall-heat=' + TOKEN);
    assert.equal(calls.length, 0, 'No page view for the person inspecting the page, even with Do Not Track.');
    assert.equal(location.hash, '');
    assert.equal(location.href, 'https://site.example/pricing?x=1');
    assert.equal(added.length, 1);
    assert.equal(added[0].src, 'https://kb.example/plugins/Footfall/Assets/js/footfall-overlay.js');
    assert.deepEqual(plain(sandbox.window.__footfallOverlay), {
        token: TOKEN, api: 'https://kb.example/?controller=FootfallUmamiController&action=api&plugin=Footfall&p=/api/heat',
    });
});

test('an ordinary fragment is left alone', () => {
    const { added, location } = loadTracker('https://site.example/pricing#footfall-heat=not-a-token');
    assert.equal(added.length, 0);
    assert.equal(location.hash, '#footfall-heat=not-a-token');
});

const sandbox = { __FOOTFALL_TEST__: true };
runInContext(overlay, createContext(sandbox));
const { heatColor, find, bands, apiUrl } = sandbox.__footfallOverlayTest;

test('heat runs from cool to hot with the share of the busiest element', () => {
    assert.match(heatColor(0), /^hsla\(220, /);
    assert.match(heatColor(1), /^hsla\(0, /);
    assert.equal(heatColor(2), heatColor(1));
});

test('a selector that does not parse or match is skipped, never thrown', () => {
    const doc = { querySelector(sel) { if (sel.includes('[')) { throw new Error('bad'); } return sel === '#buy' ? { id: 'buy' } : null; } };
    assert.deepEqual(plain(find(doc, '#buy')), { id: 'buy' });
    assert.equal(find(doc, 'div[unclosed'), null);
    assert.equal(find(doc, '.gone'), null);
});

test('scroll reach becomes ten bands with the share that got that far', () => {
    assert.deepEqual(plain(bands([100, 95, 90, 80, 70, 61, 50, 42, 30, 20, 9])), [
        { from: 0, to: 0.1, pct: 95 }, { from: 0.1, to: 0.2, pct: 90 }, { from: 0.2, to: 0.3, pct: 80 }, { from: 0.3, to: 0.4, pct: 70 },
        { from: 0.4, to: 0.5, pct: 61 }, { from: 0.5, to: 0.6, pct: 50 }, { from: 0.6, to: 0.7, pct: 42 }, { from: 0.7, to: 0.8, pct: 30 },
        { from: 0.8, to: 0.9, pct: 20 }, { from: 0.9, to: 1, pct: 9 },
    ]);
    assert.deepEqual(plain(bands([])), []);
});

test('the ticket goes in the query of the heat API', () => {
    assert.equal(apiUrl({ api: 'https://kb.example/?p=/api/heat', token: 'a.b' }), 'https://kb.example/?p=/api/heat&token=a.b');
});

test('scripts that run on customers\' pages are ASCII, whatever charset the page declares', () => {
    for (const source of [tracker, overlay]) {
        assert.equal(/[^\x00-\x7F]/.test(source), false);
    }
});
