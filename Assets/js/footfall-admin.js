'use strict';

document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-footfall-copy]');
    if (!button) return;

    const tag = document.getElementById(button.dataset.footfallCopy);
    const status = button.parentElement.querySelector('[data-footfall-copy-status]');
    if (!tag || !status) return;

    try {
        await navigator.clipboard.writeText(tag.textContent);
        status.textContent = status.dataset.copied;
    } catch {
        status.textContent = status.dataset.copyFailed;
    }
});

(() => {
    const steps = ['preflight', 'download', 'decompress', 'verify', 'activate'];

    function megabytes(bytes) {
        return (bytes / 1048576).toFixed(1);
    }

    function stepMarks(state) {
        if (state.steps) return state.steps;

        const current = steps.indexOf(state.step);
        return Object.fromEntries(steps.map((step, index) => {
            let mark = 'todo';
            if (state.status === 'installed' || index < current) mark = 'done';
            if (index === current && state.status === 'running') mark = 'now';
            if (index === current && state.status === 'failed') mark = 'fail';
            return [step, mark];
        }));
    }

    function nextDelay(startedAt, now) {
        return Math.max(400, 400 + startedAt - now);
    }

    function renderProgress(root, state) {
        const marks = stepMarks(state);
        for (const item of root.querySelectorAll('[data-geo-step]')) {
            const mark = marks[item.dataset.geoStep];
            item.dataset.state = mark;
            item.querySelector('[data-geo-mark]').textContent = item.parentElement.dataset[mark];
            item.ariaCurrent = mark === 'now' ? 'step' : null;
        }

        const bytes = root.querySelector('[data-geo-bytes]');
        const progress = root.querySelector('progress');
        const format = state.total > 0 ? bytes.dataset.format : bytes.dataset.unknownFormat;
        bytes.textContent = format.replace('__bytes__', megabytes(state.bytes)).replace('__total__', megabytes(state.total));
        if (state.total > 0) {
            progress.max = state.total;
            progress.value = state.bytes;
        } else {
            progress.removeAttribute('value');
        }
    }

    async function tickUntilDone(root) {
        const continueForm = root.querySelector('[data-geo-continue]');
        continueForm.hidden = true;
        let errors = 0;

        while (errors < 3) {
            const startedAt = Date.now();
            try {
                const response = await fetch(root.dataset.tickUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-Csrf-Token': root.dataset.csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: '{}',
                });
                if (!response.ok) throw new Error('Tick request failed');

                const state = await response.json();
                renderProgress(root, state);
                errors = 0;
                if (state.status !== 'running') {
                    location.reload();
                    return;
                }
            } catch {
                errors++;
            }
            if (errors < 3) {
                await new Promise((resolve) => setTimeout(resolve, nextDelay(startedAt, Date.now())));
            }
        }

        continueForm.hidden = false;
    }

    if (globalThis.__FOOTFALL_TEST__ === true) {
        globalThis.__footfallAdminTest = { megabytes, stepMarks, nextDelay };
    }

    document.addEventListener('DOMContentLoaded', () => {
        const root = document.querySelector('[data-footfall-geo][data-status="running"]');
        if (root) tickUntilDone(root);
    });
})();
