/* Compare HTML in this tab only. Do not execute markup or load its resources. */
(() => {
    'use strict';
    const panel = document.getElementById('eidothea-cache');
    if (!panel) return;
    const cfg = window.EidotheaCache;
    const audit = window.HeliosAudit;
    const field = panel.querySelector('#eidothea-cache-url');
    const check = panel.querySelector('#eidothea-cache-check');
    const recheck = panel.querySelector('#eidothea-cache-recheck');
    const result = panel.querySelector('#eidothea-cache-result');
    const maxBytes = 2000000;
    let previous;

    const signal = headers => {
        for (const name of ['cf-cache-status', 'x-litespeed-cache', 'x-cache-status', 'x-proxy-cache', 'x-cache']) {
            const match = (headers.get(name) || '').match(/^(?:TCP_)?(HIT|MISS|BYPASS|DYNAMIC|STALE|EXPIRED|REVALIDATED)(?:\s|,|$)/i);
            if (match) return {name, status: match[1].toUpperCase()};
        }
        return {};
    };

    const references = (html, page, uploads) => {
        const base = new URL(uploads);
        if (base.origin !== location.origin) return {files: []};
        const prefix = base.pathname.replace(/\/?$/, '/');
        const template = document.createElement('template');
        template.innerHTML = html;
        if (template.content.querySelector('meta[name="woo-coming-soon-page"][content="yes"], .wp-block-woocommerce-coming-soon')) {
            return {files: [], comingSoon: true};
        }
        const relative = template.content.querySelector('base[href]')?.getAttribute('href');
        const root = relative ? new URL(relative, page) : page;
        const nodes = template.content.querySelectorAll('img, picture source');
        if (nodes.length > 1000) throw new RangeError();
        const files = new Set();
        for (const node of nodes) {
            const srcset = node.getAttribute('srcset') || '';
            const urls = srcset.split(',').map(part => part.trim().split(/\s+/)[0]);
            urls.push(node.getAttribute('src'));
            for (const raw of urls) {
                if (!raw || raw.length > 2048) continue;
                let url;
                try { url = new URL(raw, root); } catch { continue; }
                if (url.origin !== location.origin || !url.pathname.startsWith(prefix) ||
                    !/\.(?:avif|webp|jpe?g|gif|png)$/i.test(url.pathname)) continue;
                files.add(url.pathname);
                if (files.size > 500) throw new RangeError();
            }
        }
        return {files: [...files].sort()};
    };

    async function readPage(page, uploads, anonymous, abort) {
        const response = await fetch(page, {
            mode: 'same-origin', redirect: 'error', signal: abort,
            credentials: anonymous ? 'omit' : 'same-origin',
            cache: anonymous ? 'default' : 'no-store',
            referrerPolicy: 'no-referrer', headers: {Accept: 'text/html'},
        });
        if (response.status !== 200 || !/^text\/html(?:;|$)/i.test(response.headers.get('content-type') || '') ||
            Number(response.headers.get('content-length')) > maxBytes) throw new Error();
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let size = 0, html = '';
        while (true) {
            const {done, value} = await reader.read();
            if (done) break;
            size += value.byteLength;
            if (size > maxBytes) throw new Error();
            html += decoder.decode(value, {stream: true});
        }
        const age = response.headers.get('age');
        return {...references(html + decoder.decode(), page, uploads), ...signal(response.headers),
            age: /^\d{1,10}$/.test(age || '') ? age : null};
    }

    function compare(guest, admin) {
        const guestOnly = guest.files.filter(file => !admin.files.includes(file));
        const adminOnly = admin.files.filter(file => !guest.files.includes(file));
        const stale = ['HIT', 'STALE'].includes(guest.status) && adminOnly.some(file =>
            /\.helios\.(?:avif|webp)$/i.test(file) && guest.files.includes(file.replace(/\.helios\.(?:avif|webp)$/i, '')));
        return {guestOnly, adminOnly, stale, changed: !!(guestOnly.length || adminOnly.length)};
    }

    function show(page, guest, admin, again) {
        const diff = compare(guest, admin);
        const signature = JSON.stringify([diff.guestOnly, diff.adminOnly]);
        const message = (tag, text) => {
            const line = document.createElement(tag);
            line.textContent = text;
            result.append(line);
        };
        result.replaceChildren();
        const empty = !guest.files.length && !admin.files.length;
        if (again && previous?.page === page && previous.changed && !empty) {
            if (!diff.changed) message('strong', cfg.resolved);
            else if (signature === previous.signature) message('strong', cfg.persists);
        }
        if (diff.stale) message('p', cfg.stale);
        message('p', empty ? cfg.empty : diff.changed ? cfg.different : cfg.same);
        for (const [label, row, only, files] of [[cfg.guest, guest, cfg.guestOnly, diff.guestOnly],
            [cfg.admin, admin, cfg.adminOnly, diff.adminOnly]]) {
            const status = row.status ? row.name + ' ' + row.status : cfg.unknown;
            message('strong', label);
            message('p', [cfg.count + ' ' + row.files.length, status,
                row.age === null ? '' : cfg.age + ' ' + row.age].filter(Boolean).join(' · '));
            if (files.length) {
                message('p', only + ' (' + files.length + ')');
                for (const file of files.slice(0, 10)) message('code', file.split('/').pop());
                if (files.length > 10) message('p', cfg.list);
            }
        }
        previous = {page, signature, changed: diff.changed};
        recheck.hidden = false;
    }

    async function run(again) {
        if (check.disabled) return;
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 25000);
        check.disabled = recheck.disabled = field.readOnly = true;
        result.textContent = cfg.working;
        try {
            const response = await fetch(audit.url, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                body: new URLSearchParams({action: 'eidothea_cache_page', nonce: audit.nonce, page: field.value.trim()}),
            });
            if (response.status === 400) {
                result.textContent = cfg.bad;
                return;
            }
            const json = await response.json();
            if (!json.success) throw new Error();
            const {page, uploads} = json.data;
            const target = new URL(page);
            if (target.origin !== location.origin || target.username || target.password || target.search || target.hash) throw new Error();
            const guest = await readPage(page, uploads, true, controller.signal);
            if (guest.comingSoon) {
                result.textContent = cfg.comingSoon;
                previous = null;
                recheck.hidden = true;
                return;
            }
            const admin = await readPage(page, uploads, false, controller.signal);
            show(page, guest, admin, again);
        } catch (error) {
            result.textContent = error instanceof RangeError ? cfg.limit : cfg.error;
        } finally {
            clearTimeout(timer);
            controller.abort();
            check.disabled = recheck.disabled = field.readOnly = false;
        }
    }
    field.addEventListener('input', () => {
        previous = null;
        recheck.hidden = true;
        result.replaceChildren();
    });
    field.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); run(false); }
    });
    check.addEventListener('click', () => run(false));
    recheck.addEventListener('click', () => run(true));
})();
