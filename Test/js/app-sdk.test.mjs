import assert from 'node:assert/strict';
import test from 'node:test';
import { createClient } from '../../sdk/js/footfall-app.mjs';

function setup({ replies = [], options = {} } = {}) {
    const sent = [];
    const timers = [];
    const client = createClient({
        endpoint: 'https://kb.example/footfall/api/app',
        appKey: 'FF-A-abcdefghij0123456789',
        appVersion: '2.3.0',
        os: 'iOS',
        osVersion: '18.2',
        model: 'iPhone16,2',
        locale: 'de-AT',
        now: () => 1797116400123,
        fetch: async (url, init) => {
            sent.push({ url, init, body: JSON.parse(init.body) });
            const reply = replies.shift() ?? 202;
            if (reply instanceof Error) {
                throw reply;
            }
            return { status: reply };
        },
        setTimeout: (fn, ms) => { timers.push({ fn, ms }); return timers.length; },
        clearTimeout: (id) => { if (timers[id - 1]) timers[id - 1] = null; },
        ...options,
    });
    const tick = async () => {
        const pending = timers.splice(0);
        for (const item of pending) {
            if (item) {
                await item.fn();
            }
        }
    };
    return { client, sent, timers, tick };
}

test('sends screens and events with the system fields and the app key', async () => {
    const { client, sent } = setup();
    client.screen('home');
    client.event('purchase', { plan: 'pro', revenue: 9.5 });
    await client.flush();
    assert.equal(sent.length, 1);
    const [{ url, init, body }] = sent;
    assert.equal(url, 'https://kb.example/footfall/api/app');
    assert.equal(init.method, 'POST');
    assert.equal(init.headers['App-Key'], 'FF-A-abcdefghij0123456789');
    assert.equal(init.credentials, 'omit');
    assert.deepEqual(body.system, { appVersion: '2.3.0', os: 'iOS', osVersion: '18.2', model: 'iPhone16,2', locale: 'de-AT', debug: false });
    assert.deepEqual(body.events, [
        { type: 'screen', name: '/home', ts: 1797116400123 },
        { type: 'event', name: 'purchase', screen: '/home', props: { plan: 'pro', revenue: 9.5 }, ts: 1797116400123 },
    ]);
});

test('sends at once when 25 are queued, and in batches of 25', async () => {
    const { client, sent } = setup();
    for (let i = 0; i < 60; i++) {
        client.screen('/s' + i);
    }
    await client.flush();
    assert.deepEqual(sent.map(({ body }) => body.events.length), [25, 25, 10]);
});

test('keeps the batch on 429, 5xx and network errors, and drops it on other 4xx', async () => {
    const { client, sent } = setup({ replies: [429, 503, new Error('offline'), 202] });
    client.screen('/a');
    await client.flush();
    await client.flush();
    await client.flush();
    await client.flush();
    assert.deepEqual(sent.map(({ body }) => body.events.length), [1, 1, 1, 1], 'The same event is retried until sent.');
    await client.flush();
    assert.equal(sent.length, 4, 'Nothing left after a 202.');

    const dropped = setup({ replies: [400] });
    dropped.client.screen('/a');
    await dropped.client.flush();
    await dropped.client.flush();
    assert.equal(dropped.sent.length, 1);
});

test('the queue lives in memory, is capped and drops the oldest', async () => {
    const { client, sent } = setup({ replies: [503, 503, 503, 503, 503, 503, 503, 503, 503, 503] });
    for (let i = 0; i < 520; i++) {
        client.screen('/s' + i);
    }
    assert.equal(client.size(), 500);
    await client.flush();
    sent.length = 0;
    await client.flush();
    assert.equal(sent[0].body.events[0].name, '/s20');
});

test('flushes on a timer, and does nothing while stopped or for empty names', async () => {
    const { client, sent, tick, timers } = setup();
    client.screen('/a');
    assert.equal(timers.at(-1).ms, 10000);
    await tick();
    assert.equal(sent.length, 1);
    client.screen('');
    client.event('', {});
    client.stop();
    client.screen('/b');
    await client.flush();
    assert.equal(sent.length, 1);
});

// Footfall reads at most 16 KB, and a 413 drops the batch.
const size = ({ init }) => Buffer.byteLength(init.body);

test('splits a batch that would be over 16 KB, counted in bytes', async () => {
    const { client, sent } = setup();
    for (let i = 0; i < 25; i++) {
        client.event('e' + i, { plan: 'ü'.repeat(500), n: i });
    }
    await client.flush();
    assert.ok(sent.every((request) => size(request) <= 16384), 'sizes: ' + sent.map(size));
    assert.deepEqual(sent.flatMap(({ body }) => body.events.map((e) => e.name)), Array.from({ length: 25 }, (_, i) => 'e' + i));
    assert.equal(sent.length, 2);
    assert.equal(client.size(), 0);
});

test('keeps an event whose props alone are over 16 KB, with the props that fit', async () => {
    const { client, sent } = setup();
    client.event('big', { ...Object.fromEntries(Array.from({ length: 20 }, (_, i) => ['p' + i, 'ü'.repeat(500)])), revenue: 9.5 });
    client.screen('/next');
    await client.flush();
    assert.equal(sent.length, 1);
    assert.ok(size(sent[0]) <= 16384, 'size: ' + size(sent[0]));
    const [{ props }, next] = sent[0].body.events;
    assert.ok(Object.keys(props).length > 10);
    assert.equal(props.revenue, 9.5, 'A small prop still fits after large ones.');
    assert.equal(next.name, '/next');
});

test('debug builds are marked and props are trimmed to plain values', async () => {
    const { client, sent } = setup({ options: { debug: true } });
    client.event('x', { ok: true, n: 2, s: 'a'.repeat(600), nested: { no: 1 }, list: [1] });
    await client.flush();
    assert.equal(sent[0].body.system.debug, true);
    assert.deepEqual(sent[0].body.events[0].props, { ok: true, n: 2, s: 'a'.repeat(500) });
});

test('backs off exponentially on 429/5xx/network errors and does not retry on every event past batch size', async () => {
    const { client, sent, timers, tick } = setup({ replies: [429, 503, new Error('offline'), 202, 202] });
    for (let i = 0; i < 60; i++) {
        client.screen('/s' + i);
        await Promise.resolve();
        await Promise.resolve();
    }
    assert.equal(sent.length, 1, 'After a 429 failure, subsequent events must wait for the retry timer instead of firing per event.');
    assert.equal(timers.at(-1).ms, 10000);

    await tick(); // 2nd failure (503)
    assert.equal(sent.length, 2);
    assert.equal(timers.at(-1).ms, 20000);

    await tick(); // 3rd failure (offline)
    assert.equal(sent.length, 3);
    assert.equal(timers.at(-1).ms, 40000);

    await tick(); // 4th try succeeds (202), drains remaining batches
    assert.equal(client.size(), 0);
    // After recovery, the next event schedules the normal 10s interval again.
    client.screen('/after');
    assert.equal(timers.at(-1).ms, 10000);
});
