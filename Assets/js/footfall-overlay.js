/*
 * Footfall heatmap overlay, loaded by footfall.js only when a page opens from Footfall's "Open on page" link. It draws
 * thresholded click counts on the elements they belong to, and scroll reach down the right edge, on a canvas that
 * lets every click through. Nothing here is sent anywhere; closing it removes every trace.
 */
(() => {
    'use strict';

    /** Cool blue for a little, hot red for the most clicked element. */
    function heatColor(share, alpha = 0.55) {
        const t = Math.max(0, Math.min(1, share));
        return 'hsla(' + Math.round(220 * (1 - t)) + ', 90%, 52%, ' + alpha + ')';
    }

    /** Visitors' selectors are data: a broken or missing one is skipped. */
    function find(doc, selector) {
        try {
            return doc.querySelector(selector);
        } catch {
            return null;
        }
    }

    /** reach[b] is the share of views that scrolled to b tenths; the tenth below that line was seen by reach[b + 1]. */
    function bands(reach) {
        if (!Array.isArray(reach) || reach.length !== 11) {
            return [];
        }
        const out = [];
        for (let i = 0; i < 10; i++) {
            out.push({ from: i / 10, to: (i + 1) / 10, pct: reach[i + 1] });
        }
        return out;
    }

    function apiUrl(ticket) {
        return ticket.api + '&token=' + encodeURIComponent(ticket.token);
    }

    if (globalThis.__FOOTFALL_TEST__ === true) {
        globalThis.__footfallOverlayTest = { heatColor, find, bands, apiUrl };
        return;
    }

    const ticket = window.__footfallOverlay;
    if (!ticket || document.getElementById('footfall-overlay')) {
        return;
    }

    const host = document.createElement('div');
    host.id = 'footfall-overlay';
    host.style.cssText = 'position:fixed;inset:0;z-index:2147483646;pointer-events:none';
    const root = host.attachShadow({ mode: 'open' });
    root.innerHTML = `<style>
        :host { all: initial; }
        canvas { position: fixed; inset: 0; width: 100vw; height: 100vh; pointer-events: none; }
        .panel { position: fixed; bottom: 16px; right: 16px; width: 300px; max-height: calc(100vh - 32px); overflow: auto; pointer-events: auto;
            background: #fff; color: #1d1d1f; border-radius: 10px; box-shadow: 0 8px 30px rgb(0 0 0 / .22); font: 13px/1.4 system-ui, -apple-system, "Segoe UI", sans-serif; }
        header { display: flex; align-items: center; gap: 8px; padding: 10px 12px; border-bottom: 1px solid #e5e5ea; }
        header b { flex: 1; font-size: 13px; }
        button { font: inherit; border: 1px solid #d9d9de; background: #f5f5f7; color: inherit; border-radius: 6px; padding: 2px 8px; cursor: pointer; }
        button:focus-visible, label:focus-within { outline: 2px solid #2f6fde; outline-offset: 2px; }
        .meta { padding: 8px 12px 0; color: #6e6e73; }
        .opts { display: flex; gap: 14px; padding: 8px 12px; }
        label { display: inline-flex; gap: 6px; align-items: center; }
        ol { list-style: none; margin: 0; padding: 0 0 6px; }
        li button { display: grid; grid-template-columns: 1fr auto; gap: 8px; width: 100%; border: 0; border-top: 1px solid #f0f0f3; border-radius: 0; background: none; padding: 6px 12px; text-align: left; }
        li button:hover { background: #f5f5f7; }
        li small { display: block; color: #6e6e73; font-family: ui-monospace, Menlo, monospace; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        li .rage { color: #c0392b; font-weight: 600; }
        li.gone { opacity: .5; }
        .note { padding: 8px 12px 12px; color: #6e6e73; }
        .panel.min > :not(header) { display: none; }
        .panel.min header { border-bottom: 0; }
        @media (prefers-color-scheme: dark) {
            .panel { background: #1c1c1f; color: #ececf1; }
            header, li button { border-color: #333338; }
            button { background: #2a2a2e; border-color: #3a3a40; }
            li button:hover { background: #2a2a2e; }
            .meta, li small, .note { color: #a1a1aa; }
        }
    </style>
    <canvas></canvas>
    <section class="panel" role="region" aria-label="Footfall heatmap">
        <header><b>Footfall heatmap</b><button type="button" class="fold" aria-expanded="true">Hide list</button><button type="button" class="close" aria-label="Close the heatmap">Close</button></header>
        <p class="meta">Loading&hellip;</p>
    </section>`;
    document.documentElement.appendChild(host);
    const canvas = root.querySelector('canvas');
    const panel = root.querySelector('.panel');
    const meta = root.querySelector('.meta');
    const ctx = canvas.getContext('2d');
    let shown = { clicks: true, scroll: true };
    let items = [];
    let reach = [];
    let frame = 0;

    function close() {
        cancelAnimationFrame(frame);
        window.removeEventListener('scroll', schedule, true);
        window.removeEventListener('resize', schedule);
        document.removeEventListener('keydown', onKey);
        host.remove();
        delete window.__footfallOverlay;
    }
    function onKey(event) {
        if (event.key === 'Escape') {
            close();
        }
    }
    root.querySelector('.close').addEventListener('click', close);
    const fold = root.querySelector('.fold');
    fold.addEventListener('click', () => {
        const folded = panel.classList.toggle('min');
        fold.textContent = folded ? 'Show list' : 'Hide list';
        fold.setAttribute('aria-expanded', String(!folded));
    });
    document.addEventListener('keydown', onKey);

    function schedule() {
        if (!frame) {
            frame = requestAnimationFrame(draw);
        }
    }

    function draw() {
        frame = 0;
        const dpr = window.devicePixelRatio || 1;
        const w = window.innerWidth;
        const h = window.innerHeight;
        if (canvas.width !== Math.round(w * dpr) || canvas.height !== Math.round(h * dpr)) {
            canvas.width = Math.round(w * dpr);
            canvas.height = Math.round(h * dpr);
        }
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, w, h);

        if (shown.scroll && reach.length) {
            const docH = Math.max(document.documentElement.scrollHeight, h);
            const top = window.scrollY;
            ctx.font = '600 11px system-ui, sans-serif';
            ctx.textAlign = 'left';
            for (const band of reach) {
                const y1 = band.from * docH - top;
                const y2 = band.to * docH - top;
                if (y2 < 0 || y1 > h) {
                    continue;
                }
                ctx.fillStyle = heatColor(band.pct / 100, 0.18);
                ctx.fillRect(w - 14, y1, 14, y2 - y1);
                ctx.fillStyle = 'rgba(0,0,0,.12)';
                ctx.fillRect(0, y1, w, 1);
                const label = Math.round(band.pct) + '% reached';
                const ty = Math.max(14, Math.min(h - 6, y1 + 14));
                ctx.fillStyle = 'rgba(29,29,31,.82)';
                ctx.fillRect(8, ty - 12, ctx.measureText(label).width + 10, 16);
                ctx.fillStyle = '#fff';
                ctx.fillText(label, 13, ty);
            }
        }

        if (shown.clicks) {
            const most = Math.max(1, ...items.map((item) => item.clicks));
            for (const item of items) {
                if (!item.el?.isConnected) {
                    continue;
                }
                const r = item.el.getBoundingClientRect();
                if (r.bottom < 0 || r.top > h || r.width === 0) {
                    continue;
                }
                const share = item.clicks / most;
                const cx = r.left + r.width / 2;
                const cy = r.top + r.height / 2;
                const radius = 18 + Math.sqrt(share) * 46;
                const glow = ctx.createRadialGradient(cx, cy, 0, cx, cy, radius);
                glow.addColorStop(0, heatColor(share, 0.75));
                glow.addColorStop(1, heatColor(share, 0));
                ctx.fillStyle = glow;
                ctx.fillRect(cx - radius, cy - radius, radius * 2, radius * 2);
                ctx.strokeStyle = item.rage > 0 ? 'rgba(192,57,43,.95)' : heatColor(share, 0.95);
                ctx.lineWidth = item.rage > 0 ? 2.5 : 1.5;
                ctx.strokeRect(r.left - 2, r.top - 2, r.width + 4, r.height + 4);
                const badge = String(item.clicks) + (item.rage > 0 ? ' \u00b7 ' + item.rage + ' rage' : '');
                ctx.font = '600 11px system-ui, sans-serif';
                ctx.textAlign = 'left';
                const bw = ctx.measureText(badge).width + 10;
                ctx.fillStyle = item.rage > 0 ? '#c0392b' : '#1d1d1f';
                ctx.fillRect(r.left - 2, r.top - 20, bw, 17);
                ctx.fillStyle = '#fff';
                ctx.fillText(badge, r.left + 3, r.top - 7);
            }
        }
    }

    function render(data) {
        const total = data.elements.reduce((sum, item) => sum + item.clicks, 0);
        items = data.elements.map((item) => ({ ...item, el: find(document, item.selector) }));
        reach = bands(data.reach);
        const found = items.filter((item) => item.el).length;
        meta.textContent = data.path + ' \u00b7 ' + total + ' clicks on ' + items.length + ' elements';

        const opts = document.createElement('div');
        opts.className = 'opts';
        for (const [key, text] of [['clicks', 'Clicks'], ['scroll', 'Scroll reach']]) {
            const label = document.createElement('label');
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = true;
            box.addEventListener('change', () => {
                shown = { ...shown, [key]: box.checked };
                schedule();
            });
            label.append(box, text);
            opts.appendChild(label);
        }
        const list = document.createElement('ol');
        for (const item of items) {
            const li = document.createElement('li');
            const button = document.createElement('button');
            button.type = 'button';
            const name = document.createElement('span');
            name.textContent = item.label || item.selector;
            const sel = document.createElement('small');
            sel.textContent = item.selector;
            name.appendChild(sel);
            const count = document.createElement('span');
            count.textContent = String(item.clicks);
            if (item.rage > 0) {
                const rage = document.createElement('span');
                rage.className = 'rage';
                rage.textContent = ' \u00b7 ' + item.rage + ' rage';
                count.appendChild(rage);
            }
            button.append(name, count);
            if (item.el) {
                button.addEventListener('click', () => item.el.scrollIntoView({ behavior: 'smooth', block: 'center' }));
            } else {
                li.className = 'gone';
                button.disabled = true;
                button.title = 'Not on this page as it looks now';
            }
            li.appendChild(button);
            list.appendChild(li);
        }
        const note = document.createElement('p');
        note.className = 'note';
        note.textContent = (found < items.length ? (items.length - found) + ' of these are not on the page as it looks now. ' : '')
            + 'Elements clicked by fewer than five people are not shown. Press Esc to close.';
        panel.append(opts, list, note);
        window.addEventListener('scroll', schedule, true);
        window.addEventListener('resize', schedule);
        schedule();
    }

    fetch(apiUrl(ticket), { credentials: 'omit', referrerPolicy: 'no-referrer', cache: 'no-store' })
        .then((reply) => reply.json().then((data) => ({ ok: reply.ok, data })))
        .then(({ ok, data }) => {
            if (!ok || !Array.isArray(data?.elements)) {
                meta.textContent = data?.message || 'This heatmap link has expired. Open it again from Footfall.';
                return;
            }
            render(data);
        })
        .catch(() => {
            meta.textContent = 'Footfall could not be reached.';
        });
})();
