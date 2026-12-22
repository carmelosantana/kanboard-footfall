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
        clearTimeout: () => {},
        ...options,
    });
    const tick = async () => {
        const pending = timers.splice(0);
        for (const { fn } of pending) {
            await fn();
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

test('debug builds are marked and props are trimmed to plain values', async () => {
    const { client, sent } = setup({ options: { debug: true } });
    client.event('x', { ok: true, n: 2, s: 'a'.repeat(600), nested: { no: 1 }, list: [1] });
    await client.flush();
    assert.equal(sent[0].body.system.debug, true);
    assert.deepEqual(sent[0].body.events[0].props, { ok: true, n: 2, s: 'a'.repeat(500) });
});
