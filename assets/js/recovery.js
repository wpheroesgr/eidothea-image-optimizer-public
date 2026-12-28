(() => {
    'use strict';
    const panel = document.getElementById('eidothea-recovery');
    if (!panel) return;
    const field = panel.querySelector('input');
    const check = panel.querySelector('#eidothea-recovery-check');
    const next = panel.querySelector('#eidothea-recovery-next');
    const result = panel.querySelector('[role=status]');
    let offset = 0;
    async function run(start) {
        field.disabled = check.disabled = true;
        next.hidden = true;
        result.textContent = panel.dataset.busy;
        try {
            const body = new URLSearchParams({
                action: 'eidothea_recovery', nonce: panel.dataset.nonce,
                attachment: field.value.trim(), offset: String(start)
            });
            const response = await fetch(window.ajaxurl, {method: 'POST', body});
            const payload = await response.json();
            if (!response.ok || !payload.success) throw new Error();
            result.replaceChildren(...payload.data.lines.map(line => {
                const p = document.createElement('p');
                p.textContent = line;
                return p;
            }));
            offset = payload.data.next;
            next.hidden = offset === null;
        } catch {
            result.textContent = panel.dataset.error;
        } finally {
            field.disabled = check.disabled = false;
        }
    }
    field.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); if (!check.disabled) run(0); }
    });
    field.addEventListener('input', () => { next.hidden = true; result.textContent = ''; });
    check.addEventListener('click', () => run(0));
    next.addEventListener('click', () => run(offset));
})();
