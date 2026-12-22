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
        if (el.id && NAME.test(el.id)) {
            return '#' + el.id;
        }
        const classes = [...(el.classList || [])].filter((c) => NAME.test(c)).slice(0, 2);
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

    /** Visible text of a link or button, never what someone typed. Stops after 40 chars on large containers. */
    function label(el) {
        if (isEditable(el)) {
            return '';
        }
        const aria = el.getAttribute?.('aria-label');
        if (aria) {
            return aria.replace(/\s+/g, ' ').trim().slice(0, 40);
        }
        if (!el.childNodes) {
            return (el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 40);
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
        return out.replace(/\s+/g, ' ').trim().slice(0, 40);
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

        function pathChanged() {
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
        globalThis.__footfallTest = { collectUrl, payload, allowed, selector, label, excluded };
    }
})();
