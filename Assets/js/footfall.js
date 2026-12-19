(() => {
    'use strict';

    if (window.__footfallLoaded) {
        return;
    }

    function collectUrl(src) {
        const marker = src.indexOf('plugins/Footfall/');
        if (marker === -1) {
            return '';
        }
        return src.slice(0, marker) + '?controller=FootfallCollectController&action=collect&plugin=Footfall';
    }

    function payload(site, loc, referrer, name) {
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
        const source = new URLSearchParams(loc.search).get('utm_source');
        if (source) {
            hit.q = source;
        }
        if (name !== undefined) {
            hit.n = name;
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

    function start() {
        let storage;
        try {
            storage = globalThis.localStorage;
        } catch {
            // The browser may deny access to localStorage itself.
        }

        const script = document.currentScript;
        if (!allowed(navigator, storage) || !script?.dataset.site) {
            return;
        }
        const site = script.dataset.site;
        const url = collectUrl(script.src);
        if (!url) {
            return;
        }
        window.__footfallLoaded = true;

        function send(name) {
            fetch(url, {
                method: 'POST',
                mode: 'no-cors',
                credentials: 'omit',
                // Never the page's path or query. no-referrer would also blank the Origin the collector checks.
                referrerPolicy: 'strict-origin',
                keepalive: true,
                body: JSON.stringify(payload(site, location, document.referrer, name)),
            }).catch(() => {});
        }

        window.footfall = (name) => {
            if (typeof name === 'string') {
                send(name);
            }
        };
        document.addEventListener('click', (event) => {
            const link = event.target?.closest?.('[data-footfall-event]');
            if (link) {
                window.footfall(link.dataset.footfallEvent);
            }
        });

        let path = location.pathname;
        function trackPathChange() {
            if (path !== location.pathname) {
                path = location.pathname;
                send();
            }
        }

        const pushState = history.pushState;
        history.pushState = function (...args) {
            const result = pushState.apply(this, args);
            trackPathChange();
            return result;
        };
        window.addEventListener('popstate', trackPathChange);
        send();
    }

    start();
    if (globalThis.__FOOTFALL_TEST__ === true) {
        globalThis.__footfallTest = { collectUrl, payload, allowed };
    }
})();
