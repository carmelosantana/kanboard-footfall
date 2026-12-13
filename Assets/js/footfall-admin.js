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
