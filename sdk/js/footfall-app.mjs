// Footfall app SDK for JavaScript runtimes: React Native, Electron, Tauri, or any app with fetch.
// MIT licence. Events wait in memory only and are sent in batches of up to 25 events and 16 KB; nothing identifies the person across launches.

const BATCH = 25;
// Footfall reads at most 16,384 bytes and refuses the rest, which would lose the whole batch.
const BODY_MAX = 16000;
const PROPS_MAX = 15360;
const QUEUE_MAX = 500;
const INTERVAL = 10000;
const BACKOFF_MAX = 300000;

function screenPath(name) {
    return '/' + String(name).replace(/^\/+/, '');
}

/** The length of a text in UTF-8, without TextEncoder, which older React Native lacks. */
function bytes(text) {
    let n = 0;
    for (const char of text) {
        const code = char.codePointAt(0);
        n += code < 0x80 ? 1 : code < 0x800 ? 2 : code < 0x10000 ? 3 : 4;
    }
    return n;
}

/** Up to 30 plain values, leaving out what does not fit in PROPS_MAX. */
function cleanProps(props) {
    const out = {};
    let room = PROPS_MAX;
    for (const [key, value] of Object.entries(props || {})) {
        if (typeof value !== 'string' && typeof value !== 'boolean' && !Number.isFinite(value)) {
            continue;
        }
        const kept = typeof value === 'string' ? value.slice(0, 500) : value;
        const size = bytes(JSON.stringify({ [key]: kept }));
        if (size > room) {
            continue;
        }
        room -= size;
        out[key] = kept;
        if (Object.keys(out).length >= 30) {
            break;
        }
    }
    return out;
}

/**
 * @param {object} options endpoint and appKey are required; appVersion, os, osVersion, model, locale and debug describe
 *   the app. fetch, setTimeout, clearTimeout and now can be replaced, for tests or unusual runtimes.
 */
export function createClient(options) {
    const doFetch = options.fetch || globalThis.fetch.bind(globalThis);
    const later = options.setTimeout || globalThis.setTimeout.bind(globalThis);
    const cancel = options.clearTimeout || globalThis.clearTimeout.bind(globalThis);
    const now = options.now || (() => Date.now());
    const system = {
        appVersion: String(options.appVersion || ''),
        os: String(options.os || ''),
        osVersion: String(options.osVersion || ''),
        model: String(options.model || ''),
        locale: String(options.locale || globalThis.navigator?.language || ''),
        debug: options.debug === true,
    };
    const head = `{"system":${JSON.stringify(system)},"events":[`;
    let queue = []; // { json, size } of each event
    let timer = null;
    let current = '/';
    let stopped = false;
    let sending = null;
    let failures = 0;

    function clearTimer() {
        if (timer !== null) {
            cancel(timer);
            timer = null;
        }
    }

    function schedule() {
        if (timer === null && !stopped) {
            const delay = failures > 0 ? Math.min(BACKOFF_MAX, INTERVAL * (2 ** (failures - 1))) : INTERVAL;
            timer = later(() => {
                timer = null;
                return flush();
            }, delay);
        }
    }

    function push(event) {
        if (stopped) {
            return;
        }
        const json = JSON.stringify(event);
        queue.push({ json, size: bytes(json) });
        if (queue.length > QUEUE_MAX) {
            queue = queue.slice(queue.length - QUEUE_MAX);
        }
        if (queue.length >= BATCH && failures === 0) {
            flush();
        } else {
            schedule();
        }
    }

    /** The oldest events that fit in one request, and always at least one. */
    function nextBatch() {
        let size = bytes(head) + 2;
        let n = 0;
        while (n < queue.length && n < BATCH && (n === 0 || size + queue[n].size + 1 <= BODY_MAX)) {
            size += queue[n++].size + 1;
        }
        return queue.slice(0, n);
    }

    /** Sends what is queued. 429, 5xx and network errors keep the batch for the next try; other 4xx drop it. */
    async function flush() {
        if (sending) {
            return sending;
        }
        sending = (async () => {
            while (queue.length && !stopped) {
                const batch = nextBatch();
                let status = 0;
                try {
                    const reply = await doFetch(options.endpoint, {
                        method: 'POST',
                        credentials: 'omit',
                        headers: { 'Content-Type': 'application/json', 'App-Key': options.appKey },
                        body: head + batch.map(({ json }) => json).join(',') + ']}',
                    });
                    status = reply.status;
                } catch {
                    status = 0;
                }
                if (status === 0 || status === 429 || status >= 500) {
                    failures++;
                    clearTimer();
                    schedule();
                    break;
                }
                failures = 0;
                // The cap may have trimmed the queue while this batch was in flight: remove exactly what was sent.
                const done = new Set(batch);
                queue = queue.filter((event) => !done.has(event));
            }
            if (!queue.length) {
                clearTimer();
            }
        })();
        try {
            await sending;
        } finally {
            sending = null;
        }
    }

    return {
        screen(name) {
            if (typeof name !== 'string' || name === '') {
                return;
            }
            current = screenPath(name);
            push({ type: 'screen', name: current, ts: now() });
        },
        event(name, props) {
            if (typeof name !== 'string' || name === '') {
                return;
            }
            push({ type: 'event', name, screen: current, props: cleanProps(props), ts: now() });
        },
        flush,
        size: () => queue.length,
        stop() {
            stopped = true;
            queue = [];
            clearTimer();
        },
    };
}

let shared = null;

/** The one-line API: Footfall.start({...}), Footfall.screen('/home'), Footfall.event('purchase', { plan: 'pro' }). */
export const Footfall = {
    start(options) {
        shared?.stop();
        shared = createClient(options);
        return shared;
    },
    screen: (name) => shared?.screen(name),
    event: (name, props) => shared?.event(name, props),
    flush: () => shared?.flush(),
    stop: () => shared?.stop(),
};

export default Footfall;
