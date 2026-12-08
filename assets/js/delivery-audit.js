/* Same-origin administrator observation. No scripts or tokens are injected into public pages. */
(() => {
    'use strict';
    const cfg = window.HeliosAudit;
    const button = document.getElementById('helios-audit-start');
    if (!cfg || !button) return;
    const status = document.getElementById('helios-audit-status');
    const results = document.getElementById('helios-audit-results');
    const host = document.getElementById('helios-audit-frame');
    const save = document.getElementById('helios-baseline-save');
    const recheck = document.getElementById('helios-baseline-recheck');
    const remove = document.getElementById('helios-baseline-remove');
    const baselineStatus = document.getElementById('helios-baseline-status');
    const baselineResults = document.getElementById('helios-baseline-results');
    let hasBaseline = !recheck.disabled;
    const post = async (action, data) => {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 25000);
        try {
            const r = await fetch(cfg.url, {method:'POST',credentials:'same-origin',signal:controller.signal,body:new URLSearchParams({action,nonce:cfg.nonce,...data})});
            const json = await r.json();
            if (!json.success) throw new Error(json.data?.message || cfg.failed);
            return json.data;
        } finally { clearTimeout(timer); }
    };
    const urls = value => [...String(value || '').matchAll(/url\(\s*["']?([^\s()"']+)["']?\s*\)/gi)].map(m=>m[1]);
    const widths = value => String(value || '').split(',').slice(0, 32).flatMap(item => {
        const match = item.trim().match(/\s(\d{1,5})w$/);
        return match ? [Number(match[1])] : [];
    });
    const responsiveReferences = (doc, resources) => {
        const names = new Set();
        let complete = true;
        let scanned = 0;
        const inspect = input => {
            if (!input) return;
            if (input.length > 32768 || names.size > 80) { complete = false; return; }
            // Decode URL escapes alongside unescaped values from srcset, styles and resource timing.
            let value = input;
            try { value = decodeURIComponent(value); } catch (_) { /* Keep malformed URLs as-is. */ }
            for (const match of value.matchAll(/([^\s"'<>/?#(),]+-helios-responsive-(?:480|768|960|1280|1600)\.(?:jpe?g|png|webp))(?:\.helios\.(?:webp|avif))?/gi)) {
                names.add(match[1]);
                if (names.size > 80) { complete = false; return; }
            }
        };
        const walker = doc.createTreeWalker(doc.documentElement, 1);
        let element;
        while ((element = walker.nextNode())) {
            if (++scanned > 3000 || !complete) { complete = false; break; }
            for (const item of element.attributes) inspect(item.value);
            if (element.tagName === 'STYLE') inspect(element.textContent);
        }
        for (const url of resources.keys()) inspect(url);
        return { referenceScanComplete: complete, responsiveFiles: [...names].slice(0, 80) };
    };
    const observePreload = (win, image, selected, candidates, timings) => {
        if (!selected || image?.tagName !== 'IMG') return '';
        const transfers = timings.filter(entry => entry.transferSize > 0);
        const selectedTransfers = transfers.filter(entry => entry.name === selected);
        if (!selectedTransfers.length) return '';

        const doc = win.document;
        const alternatives = new Set(candidates.filter(Boolean));
        // A theme may preload the fallback URL stripped from an otherwise valid Helios source.
        for (const url of alternatives) {
            const fallback = url.replace(/\.helios\.(?:avif|webp)(?=[?#]|$)/i, '');
            if (fallback !== url) alternatives.add(fallback);
        }
        const preloads = [...doc.querySelectorAll('link[rel~="preload"][as="image"]')].slice(0, 40);
        for (const link of preloads) {
            if (link.media && !win.matchMedia(link.media).matches) continue;
            const sourceSet = link.getAttribute('imagesrcset');
            const sources = sourceSet ? sourceSet.split(',').slice(0, 32).map(item =>
                absolute(item.trim().split(/\s+/)[0], doc.baseURI)) : [link.href];
            for (const url of sources) {
                if (!alternatives.has(url) || !transfers.some(entry => entry.name === url && entry.initiatorType === 'link')) continue;
                if (url === selected && selectedTransfers.length > 1) return 'duplicate';
                if (url !== selected && selectedTransfers.some(entry => entry.initiatorType === 'img') &&
                    ![...doc.images].some(other => other !== image && other.currentSrc === url)) return 'conflict';
            }
        }
        return '';
    };
    const observe = (win, lcp) => {
        const doc = win.document;
        const timings = win.performance.getEntriesByType('resource');
        const resources = new Map(timings.map(entry => [entry.name, entry]));
        const rows = [];
        const lcpElement = lcp?.element;
        const lcpUrl = lcp?.url || (lcpElement?.tagName === 'IMG' ? lcpElement.currentSrc : '');
        const lcpStart = lcp?.startTime || 0;
        const add = el => {
            const rect = el.getBoundingClientRect();
            if (rect.width <= 0 || rect.height <= 0 || !el.getClientRects().length || win.getComputedStyle(el).visibility !== 'visible') return;
            const isImage = el.tagName === 'IMG';
            const inline = /background-image\s*:/i.test(el.getAttribute('style') || '');
            if (!isImage && !inline && !(el === lcpElement && lcpUrl)) return;
            let selected = '', image = '', candidates = [], sizes = '', candidateWidths = [];
            if (isImage) {
                selected = el.currentSrc || '';
                image = el.src || '';
                const sources = el.parentElement?.tagName === 'PICTURE' ? [...el.parentElement.querySelectorAll('source')].slice(0, 8) : [];
                const active = sources.find(node => (!node.media || win.matchMedia(node.media).matches) &&
                    node.srcset.split(',').slice(0, 32).some(item => absolute(item.trim().split(/\s+/)[0], doc.baseURI) === selected));
                const selectedSet = active || el;
                sizes = (selectedSet.sizes || '').slice(0, 256);
                candidateWidths = widths(selectedSet.srcset);
                candidates = [el.src];
                for (const node of [el, ...sources]) {
                    for (const item of (node.srcset || '').split(',').slice(0, 8)) {
                        candidates.push(absolute(item.trim().split(/\s+/)[0], doc.baseURI));
                    }
                }
            } else {
                candidates = urls(win.getComputedStyle(el).backgroundImage).slice(0, 8).map(url => absolute(url, doc.baseURI));
                const requested = [...new Set(candidates.filter(url => resources.has(url)))];
                selected = el === lcpElement && lcpUrl ? lcpUrl : (requested.length === 1 ? requested[0] : '');
            }
            const resource = resources.get(selected);
            rows.push({
                kind: isImage ? 'img' : 'background', selected: selected.length <= 2048 ? selected : '',
                image: image.length <= 2048 ? image : '', slot: el.id.slice(0, 101),
                contentType: (resource?.contentType || '').slice(0, 32),
                candidates: [...new Set(candidates.filter(Boolean))].slice(0, 4).filter(url => url.length <= 330),
                requested: !!resource, encodedBytes: resource?.encodedBodySize || null,
                rendered: [Math.round(rect.width), Math.round(rect.height)],
                intrinsic: isImage ? [el.naturalWidth, el.naturalHeight] : [],
                sizes, candidateWidths, artDirected: isImage && !!el.parentElement?.matches('picture') &&
                    [...el.parentElement.querySelectorAll('source[media]')].some(node => node.media),
                backgroundFit: inline ? win.getComputedStyle(el).backgroundSize.slice(0, 40) : '',
                zoom: !!el.closest('.woocommerce-product-gallery, .zoom, [data-zoom-image], [data-large_image]') || (!!el.closest('a[href]') && /\.(?:png|jpe?g|webp|avif)(?:[?#]|$)/i.test(el.closest('a[href]').href)),
                lazy: isImage && el.loading === 'lazy', priority: isImage ? el.getAttribute('fetchpriority') : '',
                lcp: !!lcpUrl && el === lcpElement && selected === lcpUrl,
                preload: el === lcpElement && selected === lcpUrl ? observePreload(win, el, selected, candidates, timings) : '',
                discovery: resource && lcpStart ? Math.max(0, resource.startTime - (win.performance.getEntriesByType('navigation')[0]?.responseStart || 0)) : null,
                download: resource && lcpStart ? resource.duration : null,
                renderDelay: resource && lcpStart ? Math.max(0, lcpStart - resource.responseEnd) : null,
            });
        };
        if (lcpElement && lcpUrl) add(lcpElement);
        const walker = doc.createTreeWalker(doc.body || doc.documentElement, 1);
        let element, visited = 0;
        while (rows.length < 6 && (element = walker.nextNode()) && ++visited <= 1000) {
            if (element === lcpElement && lcpUrl) continue;
            if (element.tagName === 'IMG' || element.hasAttribute('style')) add(element);
        }
        return { rows, ...responsiveReferences(doc, resources), dpr: win.devicePixelRatio || 1,
            coverage: rows.length >= 6 || visited > 1000 || rows.some(row => !row.selected || !row.requested) ? 'partial' : 'observed', lcp: {
            kind: lcpUrl ? 'image' : (lcpElement ? 'text' : 'unknown'), time: lcpStart,
        } };
    };
    const absolute = (value, base) => {
        if (!value) return '';
        try { return new URL(value, base).href; } catch (_) { return ''; }
    };
    const sample = (url, width, height) => new Promise(resolve => {
        const frame = document.createElement('iframe');
        frame.title = cfg.frameTitle;
        frame.style.cssText = `display:block;width:${width}px;height:${height}px;max-width:none;border:0`;
        frame.setAttribute('sandbox', 'allow-same-origin allow-scripts');
        let done = false, loaded = false, observer, candidate, settle;
        const finish = () => {
            if (done) return;
            done = true;
            let evidence = { rows: [], coverage: 'unavailable', lcp: { kind: 'unknown' } };
            try {
                if (frame.contentWindow.location.href === url && frame.contentWindow.innerWidth === width && frame.contentWindow.innerHeight === height) {
                    const records = observer?.takeRecords() || [];
                    candidate = records[records.length - 1] || candidate;
                    frame.contentWindow.stop();
                    evidence = observe(frame.contentWindow, candidate);
                    if (!loaded) evidence.coverage = 'partial';
                }
            } catch (_) { /* Inaccessible or navigated documents remain untested. */ }
            observer?.disconnect();
            clearTimeout(timer);
            clearTimeout(settle);
            frame.remove();
            resolve({ ...evidence, width, height });
        };
        const timer = setTimeout(finish, 10000);
        frame.addEventListener('load', () => {
            try {
                const win = frame.contentWindow;
                if (win.location.href !== url) return;
                loaded = true;
                observer = new win.PerformanceObserver(list => {
                    const entries = list.getEntries();
                    candidate = entries[entries.length - 1] || candidate;
                });
                observer.observe({ type: 'largest-contentful-paint', buffered: true });
            } catch (_) { /* Browsers without LCP entries report unknown. */ }
            settle = setTimeout(finish, 1600);
        }, { once: true });
        frame.src = url;
        host.replaceChildren(frame);
    });
    results.addEventListener('click', async event => {
        const control = event.target.closest('[data-helios-size]');
        if (!control) return;
        const message = control.nextElementSibling;
        control.disabled = true;
        message.textContent = cfg.working;
        try {
            const result = await post('helios_audit_size', { attachment: control.dataset.heliosAttachment, width: control.dataset.heliosSize });
            message.textContent = result.message;
        } catch (error) {
            message.textContent = error.message || cfg.failed;
            control.disabled = false;
        }
    });
    const busy = active => {
        button.disabled = save.disabled = active;
        recheck.disabled = remove.disabled = active || !hasBaseline;
    };
    const updateBaseline = output => {
        document.getElementById('helios-baseline-summary').innerHTML = output.baseline;
        hasBaseline = true;
    };
    const runAudit = async mode => {
        const message = mode === 'audit' ? status : baselineStatus;
        const output = mode === 'audit' ? results : baselineResults;
        busy(true);
        message.textContent = cfg.working;
        try {
            const run=await post('helios_audit_start',{mode,pages:document.getElementById('helios-audit-pages').value});
            output.replaceChildren();
            for (const url of run.unavailable) {
                const item = document.createElement('p');
                item.textContent = cfg.unavailable + ' ' + url;
                output.append(item);
            }
            for (const page of run.pages) {
                message.textContent=cfg.working+' '+page;
                const observations = [];
                for (const [width, height] of [[390, 844], [1366, 768]]) {
                    observations.push(await sample(page, width, height));
                }
                const report=await post('helios_audit_record',{token:run.token,page,observations:JSON.stringify(observations)});
                // Server builds and escapes this administrator-only report.
                output.insertAdjacentHTML('beforeend',report.html);
                if (report.baseline) updateBaseline(report);
            }
            message.textContent=mode === 'save' ? cfg.saved : cfg.finished;
        } catch (e) { message.textContent=e.message || cfg.failed; }
        finally { host.replaceChildren(); busy(false); }
    };
    button.addEventListener('click', () => runAudit('audit'));
    save.addEventListener('click', () => runAudit('save'));
    recheck.addEventListener('click', () => runAudit('recheck'));
    remove.addEventListener('click', async () => {
        busy(true);
        try {
            updateBaseline(await post('helios_baseline_remove', {}));
            hasBaseline = false;
            baselineResults.replaceChildren();
            baselineStatus.textContent = cfg.removed;
        } catch (error) {
            baselineStatus.textContent = error.message || cfg.failed;
        } finally { busy(false); }
    });
})();
