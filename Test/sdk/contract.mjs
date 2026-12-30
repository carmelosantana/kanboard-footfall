// The contract every app SDK keeps, checked against a real HTTP server. Run through run.sh, which builds the driver
// for one language and passes its name and start command as a JSON array in SDK_DRIVER.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import http from 'node:http';
import { createInterface } from 'node:readline';
import test from 'node:test';

const [name, ...command] = JSON.parse(process.env.SDK_DRIVER);
const KEY = 'FF-A-abcdefghij0123456789';
const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

/** One server and one fresh app process. A reply is a status, 'cut' (drop the connection) or [status, delay in ms]. */
async function setup(t, replies = []) {
    const sent = [];
    const server = http.createServer(async (request, response) => {
        let body = '';
        try {
            for await (const chunk of request.setEncoding('utf8')) {
                body += chunk;
            }
        } catch {
            return; // The app gave up halfway: not a request it finished.
        }
        // Footfall reads at most 16 KB, and an SDK drops what gets a 413.
        const size = Buffer.byteLength(body);
        const reply = replies.shift() ?? (size > 16384 ? 413 : 202);
        sent.push({ size, at: Date.now(), method: request.method, url: request.url, headers: request.headers, body: JSON.parse(body) });
        if (reply === 'cut') {
            request.socket.destroy();
            return;
        }
        const [status, delay] = Array.isArray(reply) ? reply : [reply, 0];
        await sleep(delay);
        response.writeHead(status, { 'Content-Type': 'application/json' }).end('{}');
    });
    await new Promise((ready) => server.listen(0, '127.0.0.1', ready));
    const app = spawn(command[0], command.slice(1), { stdio: ['pipe', 'pipe', 'inherit'] });
    const lines = createInterface({ input: app.stdout })[Symbol.asyncIterator]();
    /** Each line is a JSON command; the driver answers "ok" once the SDK call returned. */
    const run = async (...calls) => {
        app.stdin.write(calls.map((call) => JSON.stringify(call) + '\n').join(''));
        for (const call of calls) {
            assert.equal((await lines.next()).value, 'ok', JSON.stringify(call));
        }
    };
    const until = async (count, ms = 5000) => {
        for (const end = Date.now() + ms; sent.length < count && Date.now() < end;) {
            await sleep(20);
        }
        assert.equal(sent.length, count, `${count} requests within ${ms} ms`);
    };
    const start = (appKey = KEY) => ({ do: 'start', endpoint: `http://127.0.0.1:${server.address().port}/footfall/api/app`, appKey });
    t.after(() => {
        app.stdin.end();
        app.kill();
        server.closeAllConnections();
        server.close();
    });
    await run(start());
    return { run, sent, until, start };
}

const screens = (count, from = 0) => Array.from({ length: count }, (_, i) => ({ do: 'screen', name: '/s' + (from + i) }));
const names = (sent) => sent.flatMap(({ body }) => body.events.map((event) => event.name));
const flush = { do: 'flush' };

test(name, { concurrency: true }, async (t) => {
    const it = (title, run) => t.test(title, { timeout: 90000 }, run);

    await Promise.all([
        it('sends screens and events with the system fields and the app key', async (t) => {
            const { run, sent, until } = await setup(t);
            const before = Date.now();
            await run({ do: 'screen', name: 'home' }, { do: 'event', name: 'purchase', props: { plan: 'pro "ü" \\ \n', revenue: 9.5, n: 2, ok: true } }, flush);
            await until(1);
            const [{ method, url, headers, body }] = sent;
            assert.deepEqual([method, url, headers['app-key']], ['POST', '/footfall/api/app', KEY]);
            assert.match(headers['content-type'], /^application\/json/);
            assert.equal(headers.cookie, undefined);
            assert.deepEqual(Object.keys(body.system).sort(), ['appVersion', 'debug', 'locale', 'model', 'os', 'osVersion']);
            assert.equal(body.system.debug, true);
            assert.notEqual(body.system.os, '');
            assert.match(body.system.locale, /^[A-Za-z]{2,3}(-[A-Za-z0-9]+)*$/);
            for (const event of body.events) {
                assert.ok(Number.isInteger(event.ts) && event.ts >= before - 5 && event.ts <= Date.now() + 5, 'ts is in milliseconds');
                delete event.ts;
            }
            assert.deepEqual(body.events, [
                { type: 'screen', name: '/home' },
                { type: 'event', name: 'purchase', screen: '/home', props: { plan: 'pro "ü" \\ \n', revenue: 9.5, n: 2, ok: true } },
            ]);
        }),

        it('sends at once when 25 are queued, and flush sends the rest in batches of 25', async (t) => {
            const { run, sent, until } = await setup(t);
            await run(...screens(25));
            await until(1);
            await run(...screens(12, 25), flush);
            await until(2);
            assert.deepEqual(sent.map(({ body }) => body.events.length), [25, 12]);
            assert.deepEqual(names(sent), screens(37).map((s) => s.name));
        }),

        it('keeps the batch on 429, 5xx and network errors, and drops it on another 4xx', async (t) => {
            const { run, sent, until } = await setup(t, [429, 503, 'cut', 400]);
            await run({ do: 'screen', name: '/a' });
            for (let i = 1; i <= 4; i++) {
                // On Linux, Swift notices a dropped connection only at its timeout, and ignores a flush until then.
                for (let tries = 0; sent.length < i && tries < 14; tries++) {
                    await run(flush);
                    await sleep(1000);
                }
                await until(i);
                await sleep(200);
            }
            await run({ do: 'screen', name: '/b' }, flush);
            await until(5);
            assert.deepEqual(names(sent), ['/a', '/a', '/a', '/a', '/b']);
        }),

        it('waits for the timer after a failure, twice as long after the second', async (t) => {
            const { run, sent, until } = await setup(t, [429, 503]);
            await run(...screens(60));
            await until(1);
            await sleep(1500);
            assert.equal(sent.length, 1, 'More events do not send while the server refuses.');
            await until(2, 12000);
            await sleep(12000);
            assert.equal(sent.length, 2, 'The second wait is 20 seconds.');
            await until(5, 12000);
            assert.deepEqual(names(sent.slice(2)), screens(60).map((s) => s.name));
        }),

        it('sends on its own after ten seconds', async (t) => {
            const { run, sent, until } = await setup(t);
            await run({ do: 'screen', name: '/a' });
            await sleep(5000);
            assert.equal(sent.length, 0);
            await until(1, 8000);
        }),

        it('keeps the newest 500 and loses none of them when the cap trims a batch in flight', async (t) => {
            const { run, sent, until } = await setup(t, [[202, 1500]]);
            await run(...screens(25));
            await until(1);
            await run(...screens(510, 25));
            await sleep(2500);
            await run(flush);
            await sleep(1500);
            const got = names(sent);
            assert.equal(new Set(got).size, got.length, 'Nothing is sent twice.');
            assert.deepEqual(got.slice(-500), screens(500, 35).map((s) => s.name));
        }),

        it('trims props to 30 plain values and never loses a batch to an unusable one', async (t) => {
            const { run, sent, until } = await setup(t);
            await run({ do: 'odd' }, flush);
            await until(1);
            const [{ props }] = sent[0].body.events;
            assert.equal(Object.keys(props).length, 30);
            assert.ok(Object.values(props).every((value) => value === 'x'.repeat(500)), 'NaN, infinity and nested values are left out.');
        }),

        it('splits a batch that would be over 16 KB, counted in bytes', async (t) => {
            const { run, sent, until } = await setup(t);
            const events = Array.from({ length: 25 }, (_, i) => ({ do: 'event', name: 'e' + i, props: { plan: 'ü'.repeat(500), n: i } }));
            await run(...events);
            await until(2);
            assert.ok(sent.every(({ size }) => size <= 16384), 'sizes: ' + sent.map(({ size }) => size));
            assert.deepEqual(names(sent), events.map((e) => e.name));
        }),

        it('keeps an event whose props alone are over 16 KB, with the props that fit', async (t) => {
            const { run, sent, until } = await setup(t);
            await run({ do: 'big' }, { do: 'screen', name: '/next' }, flush);
            await until(1);
            assert.ok(sent[0].size <= 16384, 'size: ' + sent[0].size);
            assert.deepEqual(names(sent), ['big', '/next']);
            const { props } = sent[0].body.events[0];
            assert.ok(Object.keys(props).length > 10);
            assert.equal(props.revenue, 9.5, 'A small prop still fits after large ones.');
        }),

        it('does nothing for empty names or after stop, and a new start begins empty', async (t) => {
            const { run, sent, until, start } = await setup(t);
            await run({ do: 'screen', name: '' }, { do: 'event', name: '', props: {} }, flush);
            await run({ do: 'screen', name: '/old' }, { do: 'stop' }, { do: 'screen', name: '/late' }, flush);
            await sleep(800);
            assert.equal(sent.length, 0);
            await run(start(), { do: 'screen', name: '/first' }, start('FF-A-second'), { do: 'event', name: 'x', props: {} }, flush);
            await until(1);
            assert.equal(sent[0].headers['app-key'], 'FF-A-second');
            assert.deepEqual(sent[0].body.events.map((e) => [e.name, e.screen]), [['x', '/']]);
        }),
    ]);
});
