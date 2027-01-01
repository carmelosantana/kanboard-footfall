(() => {
    'use strict';

    if (window.__footfallLoaded) {
        return;
    }

    const UTM = ['medium', 'campaign', 'content', 'term'];
    const CLICK_IDS = ['gclid', 'gbraid', 'wbraid', 'dclid', 'fbclid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id', 'yclid'];
    const EVENT = '[data-footfall-event],[data-umami-event]';
    const TARGET = 'a,button,input,select,textarea,label,summary,[role=button],[onclick]';
    const NAME = /^[A-Za-z][\w-]{0,40}$/;
    /** Likely an account, order or phone number. */
    const LONG_NUMBER = /\d{4,}/;

    function collectUrl(src) {
        const marker = src.indexOf('plugins/Footfall/');
        if (marker === -1) {
            return '';
        }
        return src.slice(0, marker) + '?controller=FootfallCollectController&action=collect&plugin=Footfall';
    }

    function payload(site, loc, referrer, name, env) {
        const hit = { s: site, h: loc.hostname, p: loc.pathname };
        if (referrer) {
            try {
                const host = new URL(referrer).hostname;
                if (host && host !== loc.hostname) {
                    hit.r = host;
                }
            } catch {
                // An unparseable referrer supplies no attribution.
            }
        }
        if (loc.search) {
            const query = new URLSearchParams(loc.search);
            const source = query.get('utm_source');
            if (source) {
                hit.q = source;
            }
            const utm = {};
            for (const key of UTM) {
                const val = query.get('utm_' + key);
                if (val) {
                    utm[key] = val;
                }
            }
            if (Object.keys(utm).length) {
                hit.u = utm;
            }
            // Only that a paid click id was present, never its value.
            if (CLICK_IDS.some((key) => query.has(key))) {
                hit.k = 1;
            }
        }
        if (env) {
            if (env.lang) {
                hit.l = String(env.lang);
            }
            if (env.width > 0) {
                hit.w = Math.round(env.width);
            }
            if (env.tag) {
                hit.t = String(env.tag);
            }
            if (env.title) {
                hit.i = String(env.title).slice(0, 190);
            }
        }
        if (name !== undefined) {
            hit.n = name;
            if (env?.props && typeof env.props === 'object' && Object.keys(env.props).length) {
                hit.d = env.props;
            }
        }
        return hit;
    }

    function allowed(nav, storage) {
        if (nav.doNotTrack === '1' || nav.globalPrivacyControl) {
            return false;
        }
        try {
            return storage?.footfallIgnore !== '1';
        } catch {
            return true;
        }
    }

    function excluded(path, rules) {
        return rules.some((rule) => (rule.endsWith('/*') ? path.startsWith(rule.slice(0, -1)) || path === rule.slice(0, -2) : path === rule));
    }

    /** data-umami-event-plan="pro" becomes { plan: 'pro' }. */
    function eventProps(dataset) {
        const props = {};
        for (const key of Object.keys(dataset)) {
            if (key.length > 10 && key.startsWith('umamiEvent')) {
                props[key[10].toLowerCase() + key.slice(11)] = dataset[key];
            }
        }
        return props;
    }

    function part(el) {
        if (el.id && NAME.test(el.id) && !LONG_NUMBER.test(el.id)) {
            return '#' + el.id;
        }
        const classes = [...(el.classList || [])].filter((c) => NAME.test(c) && !LONG_NUMBER.test(c)).slice(0, 2);
        return String(el.tagName).toLowerCase() + classes.map((c) => '.' + c).join('');
    }

    /** A short selector: the element, and its parent unless the element has an id. */
    function selector(el) {
        const own = part(el);
        const parent = el.parentElement;
        if (own.startsWith('#') || !parent || /^(BODY|HTML)$/.test(parent.tagName)) {
            return own.slice(0, 160);
        }
        return (part(parent) + '>' + own).slice(0, 160);
    }

    const UNSAFE_TEXT = /^(INPUT|TEXTAREA|SELECT|SCRIPT|STYLE)$/;

    function isEditable(el) {
        const editable = el.getAttribute?.('contenteditable');
        return /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) || (editable != null && editable !== 'false');
    }

    /** Without email addresses and long numbers, as the server also does. */
    function redact(text) {
        return text.replace(/[^\s@]+@[^\s@]+/g, '').replace(/\d{4,}/g, '#').replace(/\s+/g, ' ').trim().slice(0, 40);
    }

    /** Visible text of a link or button, never what someone typed. Stops after 40 chars on large containers. */
    function label(el) {
        if (isEditable(el)) {
            return '';
        }
        const aria = el.getAttribute?.('aria-label');
        if (aria) {
            return redact(aria);
        }
        if (!el.childNodes) {
            return redact(el.textContent || '');
        }
        let out = '';
        const stack = [...el.childNodes].reverse();
        while (stack.length && out.length <= 41) {
            const node = stack.pop();
            if (node?.nodeType === 3) {
                const s = String(node.nodeValue || '').replace(/\s+/g, ' ');
                if (s !== ' ' || out) {
                    out += s;
                }
            } else if (node?.nodeType === 1 && !UNSAFE_TEXT.test(node.tagName) && !isEditable(node) && node.childNodes) {
                for (let i = node.childNodes.length - 1; i >= 0; i--) {
                    stack.push(node.childNodes[i]);
                }
            }
        }
        return redact(out);
    }

    const PIECE = 16000;
    const REPLAY_KEY = 'footfallReplay';
    const REPLAY_PAST = 'footfallReplayPast';
    const REPLAY_GONE = 'footfallReplayGone';
    // M0: every text node and input masked; media, canvas, SVG and frames left out as blank boxes.
    const MASK = {
        maskAllInputs: true,
        maskTextSelector: '*',
        blockSelector: 'img,picture,video,audio,canvas,svg,iframe,frame,object,embed',
        recordCanvas: false,
        collectFonts: false,
        inlineImages: false,
        recordCrossOriginIframes: false,
        slimDOMOptions: 'all',
        sampling: { mousemove: 100, scroll: 150, media: 800, input: 'last' },
    };

    /** Slices of at most size UTF-16 units (48 KiB of UTF-8), never splitting a surrogate pair. */
    function pieces(text, size = PIECE) {
        const out = [];
        for (let i = 0; i < text.length;) {
            let end = Math.min(i + size, text.length);
            const code = text.charCodeAt(end - 1);
            if (end < text.length && code >= 0xd800 && code <= 0xdbff) {
                end--;
            }
            out.push(text.slice(i, end));
            i = end;
        }
        return out;
    }

    /**
     * Session replay, started by the site after consent: footfall.replay.start() and .stop(). The server decides
     * whether this visitor is recorded; the recorder loads only then. Chunks go one at a time, in order.
     * Each path is asked about, also one that opens without a load: the site may have excluded it.
     * The id of a recording is kept until that is deleted, also when it is over, so that stop() can delete it.
     */
    function replayClient(env) {
        let token = null;
        let seq = 0;
        let buffer = [];
        let stopRecording = null;
        let timer = 0;
        let clicks = 0;
        let rage = 0;
        let burst = [];
        let starting = null;
        let round = 0; // stop() ends the round, so a start reply that comes later is taken back
        let turn = 0; // each question, move and end: only the recorder of the latest one is heard
        let page; // the path last asked about
        let agreed = false;
        let pause = 0;
        let sending = Promise.resolve();

        const past = new Set(read(REPLAY_PAST)); // over, and there as long as the visitor agrees
        const gone = new Set(read(REPLAY_GONE)); // the visitor took the consent back; the server did not confirm yet

        function read(key) {
            try {
                return (env.storage?.getItem(key) || '').split(' ').filter(Boolean);
            } catch {
                return [];
            }
        }

        function write(key, ids) {
            try {
                if (ids.length) {
                    env.storage?.setItem(key, ids.join(' '));
                } else {
                    env.storage?.removeItem(key);
                }
            } catch {
                // Storage may be denied; what is known then ends with the page.
            }
        }

        function known() {
            return token || read(REPLAY_KEY)[0];
        }

        /** The recording is over, but not the consent. */
        function over(id) {
            if (id) {
                past.add(id);
                write(REPLAY_PAST, [...past]);
            }
            write(REPLAY_KEY, []);
        }

        /** Deletes what was taken back, and tries again a few times, and once more on the next page. */
        async function clean(tries = 3) {
            write(REPLAY_GONE, [...gone]);
            for (const id of [...gone]) {
                try {
                    const reply = await env.request('/api/replay/stop', { t: id }, true);
                    if (reply?.status === 204) {
                        gone.delete(id);
                        write(REPLAY_GONE, [...gone]);
                    }
                } catch {
                    // Tried again below.
                }
            }
            if (gone.size && tries > 1) {
                env.later(() => clean(tries - 1), 10000);
            }
        }

        function detach() {
            turn++;
            stopRecording?.();
            stopRecording = null;
            env.clear(timer);
            timer = 0;
        }

        function halt() {
            detach();
            buffer = [];
            token = null;
            starting = null;
            agreed = false;
        }

        function emit(event) {
            if (env.path() !== page) {
                moved();
                return;
            }
            buffer.push(event);
            if (event.type === 3 && event.data?.source === 2 && event.data.type === 2) {
                clicks++;
                burst = burst.filter((t) => event.timestamp - t < 1000);
                burst.push(event.timestamp);
                if (burst.length === 3) {
                    rage++;
                }
            }
            if (buffer.length >= 1000) {
                flush();
            }
        }

        function flush(final) {
            if (!token || !buffer.length) {
                return sending;
            }
            const current = token;
            const parts = pieces(JSON.stringify(buffer));
            const counts = { c: Math.min(clicks, 1000), r: Math.min(rage, clicks, 1000) };
            buffer = [];
            clicks = rage = 0;
            parts.forEach((d, i) => {
                const body = { t: current, q: seq++, d };
                if (i < parts.length - 1) {
                    body.m = 1;
                } else {
                    body.c = counts.c;
                    body.r = counts.r;
                }
                sending = sending.then(async () => {
                    if (token !== current) {
                        return;
                    }
                    const reply = await env.request('/api/replay', body, final ? true : undefined).catch(() => null);
                    if (reply?.status !== 204 && token === current) {
                        halt();
                        over(current);
                    }
                });
            });
            return sending;
        }

        async function ask() {
            const mine = round;
            const now = ++turn;
            const path = env.path();
            page = path;
            env.forget(pause);
            if (env.excluded(path)) {
                return false;
            }
            try {
                if (token) {
                    await sending; // The server counts the chunks it has.
                    if (now !== turn) {
                        return false;
                    }
                }
                const body = { s: env.site, h: env.host(), p: path };
                const resume = known();
                if (resume) {
                    body.t = resume;
                }
                const reply = await env.request('/api/replay/start', body);
                const t = reply?.body?.t;
                if (mine !== round) {
                    if (typeof t === 'string') {
                        gone.add(t);
                        await clean();
                    }
                    return false;
                }
                if ((reply?.status !== 200 && reply?.status !== 201) || typeof t !== 'string') {
                    if (reply?.status === 204) {
                        halt();
                        over(resume);
                    }
                    // After a 403 the recording stays known: stop() deletes it, an allowed page goes on with it.
                    return false;
                }
                if (resume && resume !== t) {
                    over(resume);
                }
                token = t;
                seq = Number.isInteger(reply.body.q) ? reply.body.q : 0;
                write(REPLAY_KEY, [token]);
                if (now !== turn) {
                    return false;
                }
                const record = await env.load();
                if (now !== turn) {
                    return false;
                }
                if (typeof record !== 'function') {
                    halt();
                    return false;
                }
                if (env.path() !== path) {
                    moved();
                    return false;
                }
                stopRecording = record({ ...MASK, emit: (event) => { if (now === turn) { emit(event); } } }) || null;
                timer = env.every(() => flush(), 5000);
                return true;
            } catch {
                return false;
            }
        }

        function start() {
            agreed = true;
            if (!starting) {
                const request = ask();
                starting = request;
                request.then((on) => {
                    if (!on && starting === request) {
                        starting = null;
                    }
                });
            }
            return starting;
        }

        /** The page changed its address without a load: recording is off until the server allows the new path. */
        function moved() {
            if (!agreed || env.path() === page) {
                return;
            }
            flush();
            detach();
            const now = turn;
            env.forget(pause);
            pause = env.later(async () => {
                await starting; // A question still out may bring the recording to go on with.
                if (now === turn) {
                    starting = null;
                    start();
                }
            }, 300);
        }

        /** True when there was something and all of it is deleted. */
        async function stop() {
            const pending = starting !== null;
            [known(), ...past].forEach((id) => id && gone.add(id));
            const some = pending || gone.size > 0;
            round++;
            env.forget(pause);
            halt();
            past.clear();
            const cleaned = clean();
            write(REPLAY_PAST, []);
            write(REPLAY_KEY, []);
            await cleaned;
            return some && gone.size === 0;
        }

        if (gone.size) {
            clean();
        }

        return { start, stop, flush, moved };
    }

    function loadScript(src, name) {
        return new Promise((resolve) => {
            if (window[name]) {
                resolve(window[name]);
                return;
            }
            const el = document.createElement('script');
            el.src = src;
            el.async = true;
            el.onload = () => resolve(window[name] || null);
            el.onerror = () => resolve(null);
            document.head.appendChild(el);
        });
    }

    function start() {
        let storage;
        try {
            storage = globalThis.localStorage;
        } catch {
            // The browser may deny access to localStorage itself.
        }

        const script = document.currentScript;
        const data = script?.dataset || {};
        const site = data.site || data.websiteId;
        // "Open on page" from Footfall: draw the heatmap over this page instead of counting the visit.
        const heatLink = /^#footfall-heat=([A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43})$/.exec(location.hash || '');
        const kanboard = script?.src ? script.src.slice(0, script.src.indexOf('plugins/Footfall/')) : '';
        if (heatLink && kanboard && script.src.includes('plugins/Footfall/')) {
            window.__footfallLoaded = true;
            history.replaceState(history.state ?? null, '', location.pathname + location.search);
            window.__footfallOverlay = { token: heatLink[1], api: kanboard + '?controller=FootfallUmamiController&action=api&plugin=Footfall&p=/api/heat' };
            const el = document.createElement('script');
            el.src = kanboard + 'plugins/Footfall/Assets/js/footfall-overlay.js';
            el.async = true;
            document.head.appendChild(el);
            return;
        }
        if (!allowed(navigator, storage) || !site) {
            return;
        }
        const url = collectUrl(script.src);
        if (!url) {
            return;
        }
        window.__footfallLoaded = true;
        const auto = data.autoPageview !== 'false' && data.autoTrack !== 'false';
        const rules = (data.exclude || '').split(',').map((rule) => rule.trim()).filter((rule) => rule.startsWith('/'));
        const heatmaps = data.heatmaps !== undefined;

        function post(body) {
            fetch(url, {
                method: 'POST',
                mode: 'no-cors',
                credentials: 'omit',
                // Never the page's path or query. no-referrer would also blank the Origin the collector checks.
                referrerPolicy: 'strict-origin',
                keepalive: true,
                body: JSON.stringify(body),
            }).catch(() => {});
        }

        function send(name, props) {
            if (excluded(location.pathname, rules)) {
                return;
            }
            let hit = payload(site, location, document.referrer, name, {
                lang: navigator.language, width: globalThis.screen?.width, tag: data.tag, title: document.title, props,
            });
            const hook = data.beforeSend && window[data.beforeSend];
            if (typeof hook === 'function') {
                hit = hook(name === undefined ? 'pageview' : 'event', hit);
                if (!hit) {
                    return;
                }
            }
            post(hit);
        }

        function track(name, props) {
            if (typeof name === 'string' && name !== '') {
                send(name, props);
            } else {
                send();
            }
        }
        window.footfall = track;
        const base = script.src.slice(0, script.src.indexOf('plugins/Footfall/'));
        const replay = data.replay === undefined ? null : replayClient({
            site,
            host: () => location.hostname,
            path: () => location.pathname,
            excluded: (path) => excluded(path, rules),
            storage: (() => {
                try {
                    return globalThis.sessionStorage;
                } catch {
                    return null;
                }
            })(),
            request: (path, body, keepalive) => fetch(base + '?controller=FootfallUmamiController&action=api&plugin=Footfall&p=' + path, {
                method: 'POST',
                credentials: 'omit',
                referrerPolicy: 'strict-origin',
                keepalive: keepalive === true,
                body: JSON.stringify(body),
            }).then(async (reply) => ({ status: reply.status, body: reply.status === 200 || reply.status === 201 ? await reply.json() : null })),
            // The recorder starts only through Footfall's wrapper, which cleans each event; without it nothing records.
            load: () => loadScript(base + 'plugins/Footfall/Assets/vendor/rrweb/record.min.js', 'rrwebRecord')
                .then((lib) => (lib ? loadScript(base + 'plugins/Footfall/Assets/js/footfall-recorder.js', 'footfallRecord') : null)),
            every: (fn, ms) => setInterval(fn, ms),
            clear: (id) => clearInterval(id),
            later: (fn, ms) => setTimeout(fn, ms),
            forget: (id) => clearTimeout(id),
        });
        track.replay = {
            start: () => (replay ? replay.start() : Promise.resolve(false)),
            stop: () => (replay ? replay.stop() : Promise.resolve(false)),
        };
        if (!window.umami) {
            window.umami = { track, identify() {} };
        }

        // The page-leave beacon: web vitals once per load, then clicks and scroll depth per page.
        let vitals = {};
        let clicks = [];
        let band;
        let page = location.pathname;
        let scrollPending = heatmaps;
        let scrollRaf = 0;
        const recent = [];
        const observers = [];

        function sampleScroll() {
            scrollPending = false;
            const root = document.documentElement;
            const depth = Math.min(10, Math.floor(((window.scrollY + window.innerHeight) / (root.scrollHeight || 1)) * 10));
            band = Math.max(band ?? 0, depth);
        }

        function flush() {
            if (scrollRaf) {
                cancelAnimationFrame(scrollRaf);
                scrollRaf = 0;
            }
            if (heatmaps && scrollPending) {
                sampleScroll();
            }
            const body = { s: site, h: location.hostname, p: page, x: 1 };
            if (Object.keys(vitals).length) {
                body.v = vitals;
                observers.splice(0).forEach((obs) => obs.disconnect?.());
            }
            if (heatmaps && clicks.length) {
                body.c = clicks;
            }
            if (heatmaps && band !== undefined) {
                body.y = band;
            }
            vitals = {};
            clicks = [];
            band = undefined;
            if ((body.v || body.c || body.y !== undefined) && !excluded(page, rules)) {
                post(body);
            }
        }

        function measure(type, read) {
            try {
                const obs = new PerformanceObserver((list) => read(list.getEntries(), obs));
                obs.observe({ type, buffered: true, durationThreshold: 40 });
                observers.push(obs);
            } catch {
                // Older browsers lack some entry types.
            }
        }
        let shift = 0;
        measure('largest-contentful-paint', (entries) => { vitals.lcp = Math.round(entries[entries.length - 1].startTime); });
        measure('layout-shift', (entries) => {
            let changed = false;
            for (const entry of entries) {
                if (!entry.hadRecentInput) {
                    shift += entry.value;
                    changed = true;
                }
            }
            if (changed) {
                vitals.cls = Math.round(shift * 10000) / 10000;
            }
        });
        measure('paint', (entries, obs) => {
            const paint = entries.find((entry) => entry.name === 'first-contentful-paint');
            if (paint) {
                vitals.fcp = Math.round(paint.startTime);
                obs.disconnect?.();
                const idx = observers.indexOf(obs);
                if (idx !== -1) {
                    observers.splice(idx, 1);
                }
            }
        });
        measure('event', (entries) => {
            for (const entry of entries) {
                vitals.inp = Math.max(vitals.inp || 0, Math.round(entry.duration));
            }
        });
        try {
            const nav = performance.getEntriesByType('navigation')[0];
            if (nav?.responseStart > 0) {
                vitals.ttfb = Math.round(nav.responseStart);
            }
        } catch {
            // No navigation timing.
        }

        document.addEventListener('click', (event) => {
            const link = event.target?.closest?.(EVENT);
            if (link) {
                const name = link.dataset.footfallEvent || link.dataset.umamiEvent;
                track(name, eventProps(link.dataset));
            }
        });
        if (heatmaps) {
            document.addEventListener('click', (event) => {
                if (clicks.length >= 30) {
                    return;
                }
                const el = event.target?.closest?.(TARGET) || event.target;
                if (!el?.tagName) {
                    return;
                }
                const root = document.documentElement;
                const sel = selector(el);
                const now = event.timeStamp || 0;
                recent.push([sel, now]);
                const same = recent.filter(([s, t]) => s === sel && now - t < 1000).length;
                recent.splice(0, recent.length - 5);
                clicks.push([
                    sel,
                    label(el),
                    Math.max(0, Math.min(19, Math.floor((event.pageX / (root.scrollWidth || 1)) * 20))),
                    Math.max(0, Math.min(400, Math.floor(event.pageY / 50))),
                    same >= 3 ? 1 : 0,
                ]);
            }, true);
            const onScroll = () => {
                if (band === 10) {
                    return;
                }
                scrollPending = true;
                if (typeof requestAnimationFrame === 'function') {
                    if (!scrollRaf) {
                        scrollRaf = requestAnimationFrame(() => {
                            scrollRaf = 0;
                            if (scrollPending) {
                                sampleScroll();
                            }
                        });
                    }
                } else {
                    sampleScroll();
                }
            };
            window.addEventListener('scroll', onScroll, { passive: true });
        }
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden') {
                flush();
            }
        });
        window.addEventListener('pagehide', flush);
        window.addEventListener('pagehide', () => replay?.flush(true));

        function pathChanged() {
            replay?.moved();
            if (page !== location.pathname) {
                flush();
                page = location.pathname;
                if (auto) {
                    send();
                }
            }
        }

        let timer;
        const pushState = history.pushState;
        history.pushState = function (...args) {
            const result = pushState.apply(this, args);
            pathChanged();
            return result;
        };
        const replaceState = history.replaceState;
        history.replaceState = function (...args) {
            const result = replaceState.apply(this, args);
            replay?.moved();
            clearTimeout(timer);
            timer = setTimeout(pathChanged, 300);
            return result;
        };
        window.addEventListener('popstate', pathChanged);
        if (auto) {
            send();
        }
    }

    start();
    if (globalThis.__FOOTFALL_TEST__ === true) {
        globalThis.__footfallTest = { collectUrl, payload, allowed, selector, label, excluded, replayClient, pieces };
    }
})();
