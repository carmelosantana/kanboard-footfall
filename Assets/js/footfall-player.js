/* Footfall replay controls. Runs inside the sandboxed player document with rrweb's Replayer (window.rrwebReplay). */
(() => {
    'use strict';

    function clock(ms) {
        const total = Math.max(0, Math.floor(ms / 1000));
        const h = Math.floor(total / 3600);
        const m = Math.floor((total % 3600) / 60);
        const s = String(total % 60).padStart(2, '0');
        return h ? h + ':' + String(m).padStart(2, '0') + ':' + s : m + ':' + s;
    }

    /** Clicks as percentages along the recording; the third click within a second is a rage click. */
    function marks(events) {
        if (events.length < 2) {
            return [];
        }
        const first = events[0].timestamp;
        const span = Math.max(1, events[events.length - 1].timestamp - first);
        const out = [];
        let burst = [];
        for (const event of events) {
            if (event.type !== 3 || event.data?.source !== 2 || event.data.type !== 2) {
                continue;
            }
            burst = burst.filter((t) => event.timestamp - t < 1000);
            burst.push(event.timestamp);
            out.push({ at: Math.round(((event.timestamp - first) / span) * 1000) / 10, rage: burst.length === 3 });
        }
        return out;
    }

    if (globalThis.__FOOTFALL_TEST__ === true) {
        globalThis.__footfallPlayerTest = { clock, marks };
        return;
    }

    const $ = (id) => document.getElementById(id);
    const text = JSON.parse($('ff-text').textContent);
    let events = [];
    try {
        events = JSON.parse($('ff-events').textContent);
    } catch {
        events = [];
    }
    const stage = $('ff-stage');
    if (!window.rrwebReplay || events.length < 2) {
        stage.innerHTML = '';
        const none = document.createElement('p');
        none.className = 'none';
        none.textContent = text.none;
        stage.appendChild(none);
        document.querySelector('.bar').hidden = true;
        return;
    }

    const replayer = new window.rrwebReplay.Replayer(events, {
        root: stage,
        skipInactive: true,
        showWarning: false,
        showDebug: false,
        mouseTail: false,
        triggerFocus: false,
        UNSAFE_replayCanvas: false,
        pauseAnimation: true,
    });
    const total = replayer.getMetaData().totalTime;
    const seek = $('ff-seek');
    const play = $('ff-play');
    const now = $('ff-now');
    seek.max = String(total);
    $('ff-total').textContent = clock(total);
    const track = $('ff-track');
    for (const mark of marks(events)) {
        const dot = document.createElement('i');
        dot.style.left = mark.at + '%';
        if (mark.rage) {
            dot.className = 'rage';
        }
        track.appendChild(dot);
    }

    let playing = false;
    let frame = 0;
    function setPlaying(on) {
        playing = on;
        play.textContent = on ? text.pause : text.play;
        play.setAttribute('aria-pressed', String(on));
    }
    function tick() {
        const t = Math.min(total, replayer.getCurrentTime());
        seek.value = String(t);
        now.textContent = clock(t);
        frame = playing ? requestAnimationFrame(tick) : 0;
    }

    /** Scale the recorded viewport down to fit the stage, centred. */
    function fit() {
        const wrapper = stage.querySelector('.replayer-wrapper');
        const iframe = wrapper?.querySelector('iframe');
        if (!iframe) {
            return;
        }
        const w = iframe.offsetWidth || 1;
        const h = iframe.offsetHeight || 1;
        const scale = Math.min(1, stage.clientWidth / w, stage.clientHeight / h);
        wrapper.style.transform = 'scale(' + scale + ') translate(-50%, -50%)';
    }
    replayer.on('resize', fit);
    new ResizeObserver(fit).observe(stage);
    replayer.on('finish', () => {
        setPlaying(false);
        tick();
    });

    play.addEventListener('click', () => {
        if (playing) {
            replayer.pause();
            setPlaying(false);
            return;
        }
        const at = Number(seek.value) >= total ? 0 : Number(seek.value);
        replayer.play(at);
        setPlaying(true);
        cancelAnimationFrame(frame);
        tick();
    });
    seek.addEventListener('input', () => {
        const at = Number(seek.value);
        if (playing) {
            replayer.play(at);
        } else {
            replayer.pause(at);
        }
        now.textContent = clock(at);
    });
    $('ff-speed').addEventListener('change', (event) => replayer.setConfig({ speed: Number(event.target.value) || 1 }));
    $('ff-skip').addEventListener('change', (event) => replayer.setConfig({ skipInactive: event.target.checked }));
    replayer.pause(0);
    fit();
})();
