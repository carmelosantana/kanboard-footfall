import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createContext, runInContext } from 'node:vm';

const script = readFileSync(new URL('../../Assets/js/footfall-player.js', import.meta.url), 'utf8');
const sandbox = { __FOOTFALL_TEST__: true };
runInContext(script, createContext(sandbox));
const { clock, marks } = sandbox.__footfallPlayerTest;
const plain = (value) => JSON.parse(JSON.stringify(value));

test('formats playback time as minutes and seconds, and hours when long', () => {
    assert.equal(clock(0), '0:00');
    assert.equal(clock(65400), '1:05');
    assert.equal(clock(3725000), '1:02:05');
    assert.equal(clock(-5), '0:00');
});

test('marks clicks and rage bursts along the timeline as a share of its length', () => {
    const click = (timestamp) => ({ type: 3, timestamp, data: { source: 2, type: 2 } });
    const events = [{ type: 4, timestamp: 1000 }, click(2000), { type: 3, timestamp: 2500, data: { source: 1 } }, click(6000), click(6300), click(6600), { type: 3, timestamp: 11000, data: { source: 3 } }];
    assert.deepEqual(plain(marks(events)), [
        { at: 10, rage: false }, { at: 50, rage: false }, { at: 53, rage: false }, { at: 56, rage: true },
    ]);
    assert.deepEqual(plain(marks([{ type: 4, timestamp: 5 }])), []);
});
