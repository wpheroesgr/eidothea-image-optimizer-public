(function () {
    "use strict";

    if (typeof HeliosAdmin === "undefined") {
        return;
    }

    const state = {
        processing: false,
        paused: false,
    };

    const post = async (action, body = {}) => {
        const payload = new URLSearchParams({
            action,
            nonce: HeliosAdmin.nonce,
            ...body,
        });

        const response = await fetch(HeliosAdmin.ajaxUrl, {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
            },
            body: payload.toString(),
        });

        const json = await response.json();

        if (!json || typeof json.success === "undefined") {
            throw new Error(HeliosAdmin.strings.unexpected);
        }

        if (!json.success) {
            const failure = new Error((json.data && json.data.message) || HeliosAdmin.strings.requestFailed);
            failure.code = json.data && json.data.code;
            failure.data = json.data;
            throw failure;
        }

        return json.data;
    };

    const setButtonState = (button, loading, label) => {
        if (!button) {
            return;
        }

        if (!button.dataset.originalLabel) {
            button.dataset.originalLabel = button.textContent;
        }

        button.disabled = loading;
        button.classList.toggle("is-working", loading);
        button.textContent = loading ? label : button.dataset.originalLabel;
    };

    const updateDashboardMetrics = (counts) => {
        if (!counts) {
            return;
        }

        if (typeof counts.downloadsHtml === "string") {
            document.querySelectorAll("[data-helios-download-summary]").forEach((node) => {
                const details = node.querySelector("details");
                const focused = details && details.querySelector("summary") === document.activeElement;
                node.innerHTML = counts.downloadsHtml;
                const updatedDetails = node.querySelector("details");
                if (updatedDetails && details) {
                    updatedDetails.open = details.open;
                    if (focused) {
                        updatedDetails.querySelector("summary").focus({ preventScroll: true });
                    }
                }
            });
        }

        const labels = {
            "source-total": counts.sourceTotalLabel,
            "total-saved": counts.savedTotalLabel,
            "current-total": counts.currentTotalLabel,
        };

        Object.keys(labels).forEach((name) => {
            document.querySelectorAll("[data-helios-" + name + "]").forEach((node) => {
                node.textContent = labels[name] || "";
            });
        });

        const gauge = document.querySelector("[data-helios-gauge]");
        if (gauge) {
            const percent = counts.currentPercent;
            const rays = gauge.querySelectorAll("[data-helios-ray]");
            gauge.style.setProperty("--helios-level", String(percent));
            gauge.querySelector("[data-helios-current-percent]").textContent = percent + "%";
            rays.forEach((ray, index) => {
                ray.classList.toggle("is-lit", percent > 0 && percent >= index / (rays.length - 1) * 100);
            });
        }
    };

    /** The media window keeps its own copy of the panel and would show the old one again. */
    const rememberPanel = (attachmentId, field) => {
        const form = field.closest(".compat-item");
        const model = form && window.wp && window.wp.media && window.wp.media.attachment ? window.wp.media.attachment(Number(attachmentId)) : null;
        const compat = model && model.get("compat");
        if (compat) {
            model.set({ compat: { ...compat, item: form.innerHTML } }, { silent: true });
        }
    };

    const updateAttachmentUi = (attachmentId, payload, field) => {
        const row = document.querySelector('tr[id="post-' + attachmentId + '"]');

        if (row) {
            const metricCell = row.querySelector(".column-helios_optimization");
            if (metricCell && payload.metricHtml) {
                metricCell.innerHTML = payload.metricHtml;
            }
        }

        if (field && payload.panelHtml) {
            field.innerHTML = payload.panelHtml;
            rememberPanel(attachmentId, field);
        }

        updateDashboardMetrics(payload.counts);
    };

    const renderBulkState = (payload) => {
        const consoleNode = document.querySelector("[data-helios-bulk-console]");
        if (!consoleNode || !payload) {
            return;
        }

        const label = consoleNode.querySelector("[data-helios-bulk-label]");
        const summary = consoleNode.querySelector("[data-helios-bulk-summary]");
        const progress = consoleNode.querySelector("[data-helios-bulk-progress]");
        const progressBar = consoleNode.querySelector("[data-helios-bulk-progressbar]");
        const progressGroup = consoleNode.querySelector("[data-helios-bulk-progress-group]");
        const counts = consoleNode.querySelector("[data-helios-bulk-counts]");
        const errors = consoleNode.querySelector("[data-helios-bulk-errors]");
        const errorList = consoleNode.querySelector("[data-helios-bulk-error-list]");

        if (label && typeof payload.statusLabel === "string" && label.textContent !== payload.statusLabel) {
            label.textContent = payload.statusLabel;
        }

        if (summary && typeof payload.summary === "string" && summary.textContent !== payload.summary) {
            summary.textContent = payload.summary;
        }

        const lastProgress = consoleNode.querySelector("[data-helios-bulk-last-progress]");
        if (lastProgress && typeof payload.lastProgressText === "string") {
            lastProgress.hidden = !payload.lastProgressText;
            lastProgress.textContent = payload.lastProgressText;
        }

        // A failed request says nothing about progress, so the last known numbers stay.
        if (typeof payload.total !== "undefined") {
            const percent = String(payload.progressPercent || 0);

            if (progressGroup) {
                progressGroup.hidden = payload.status !== "running" && payload.status !== "paused";
            }

            if (progress) {
                progress.style.width = percent + "%";
            }

            if (progressBar) {
                progressBar.setAttribute("aria-valuenow", percent);
            }

            if (counts) {
                counts.textContent = payload.countsText;
            }

            if (errors) {
                errors.textContent = payload.errorText;
                const panel = consoleNode.querySelector("[data-helios-failures]");
                const rows = consoleNode.querySelector("[data-helios-failure-rows]");
                if (panel && rows && typeof payload.failureHtml === "string") {
                    panel.hidden = !payload.errorsTotal;
                    if (panel.hidden) panel.open = false;
                    if (rows.dataset.html !== payload.failureHtml) {
                        rows.dataset.html = payload.failureHtml;
                        rows.innerHTML = payload.failureHtml;
                    }
                }
            }
        }

        const attention = document.querySelector("[data-helios-attention]");
        if (attention && typeof payload.attentionHtml === "string" && attention.dataset.html !== payload.attentionHtml) {
            attention.dataset.html = payload.attentionHtml;
            attention.innerHTML = payload.attentionHtml;
        }

        // Screen readers announce every change here, so identical errors are left alone.
        // Image problems have their own list; only a failed request belongs here.
        const messages = payload.status === "error" && Array.isArray(payload.errors) ? payload.errors : [];
        if (errorList && errorList.dataset.messages !== JSON.stringify(messages)) {
            errorList.dataset.messages = JSON.stringify(messages);
            errorList.classList.toggle("is-hidden", messages.length === 0);
            errorList.replaceChildren(...messages.map((message) => {
                const line = document.createElement("p");
                line.textContent = message;
                return line;
            }));
        }

        // Offer only what makes sense right now.
        const visible = {
            start: payload.status !== "running" && payload.status !== "paused" && (payload.status !== "error" || payload.retryStart),
            pause: payload.status === "running",
            resume: payload.status === "paused" || (payload.status === "error" && !payload.retryStart),
        };
        const hadFocus = document.activeElement && document.activeElement.closest(".helios-bulk-console__actions");
        Object.keys(visible).forEach((name) => {
            const button = consoleNode.querySelector("[data-helios-bulk-" + name + "]");
            if (button) {
                button.hidden = !visible[name];
                if (name === "start" && payload.counts && payload.counts.remaining === 0) {
                    button.hidden = true;
                }
            }
        });
        if (hadFocus && document.activeElement.hidden !== false) {
            const next = consoleNode.querySelector(".helios-bulk-console__actions button:not([hidden]):not([disabled])");
            if (next) {
                next.focus();
            }
        }

        updateDashboardMetrics(payload.counts);
    };

    const renderBulkFailure = (message, retryStart = false) => {
        renderBulkState({
            status: "error",
            statusLabel: HeliosAdmin.strings.failed,
            summary: message,
            errors: [message],
            retryStart,
        });
    };

    let bulkMetricsAt = Date.now();
    const refreshBulkMetrics = async (force = false) => {
        if (!force && Date.now() - bulkMetricsAt < 30000) return;
        bulkMetricsAt = Date.now();
        try {
            const metrics = await post("helios_bulk_metrics");
            // A pause command can arrive while totals are being read.
            if (state.paused && metrics.status === "running") return;
            renderBulkState(metrics);
        } catch (_) {
            // The queue remains usable when the optional dashboard refresh fails.
        }
    };

    const processBulkQueue = async () => {
        if (state.processing || state.paused) {
            return;
        }

        state.processing = true;

        try {
            const payload = await post("helios_bulk_process");
            state.failures = 0;
            renderBulkState(payload);
            await refreshBulkMetrics(payload.isComplete);

            if (!payload.isComplete && payload.status === "running" && !state.paused) {
                window.setTimeout(() => {
                    state.processing = false;
                    processBulkQueue();
                }, Math.min(60000, Math.max(150, Number(payload.nextDelay) || 150)));
                return;
            }
        } catch (error) {
            // Cron may be holding the queue, or one request may have timed out. Progress is
            // checkpointed per image, so keep following it instead of giving up.
            state.failures = error.code === "busy" ? 0 : (state.failures || 0) + 1;

            if (state.failures < 4) {
                window.setTimeout(async () => {
                    try {
                        const payload = await post("helios_bulk_status");
                        renderBulkState(payload);
                        if (payload.isComplete) await refreshBulkMetrics(true);
                        state.processing = false;

                        if (payload.status === "running") {
                            processBulkQueue();
                        }
                    } catch (ignored) {
                        // Still unreachable: count it as another failure instead of looking busy forever.
                        state.processing = false;
                        processBulkQueue();
                    }
                }, 3000);
                return;
            }

            renderBulkFailure(error.message);
        }

        state.processing = false;
    };

    const wireBulkConsole = () => {
        const consoleNode = document.querySelector("[data-helios-bulk-console]");
        if (!consoleNode) {
            return;
        }

        const startButton = consoleNode.querySelector("[data-helios-bulk-start]");
        const pauseButton = consoleNode.querySelector("[data-helios-bulk-pause]");
        const resumeButton = consoleNode.querySelector("[data-helios-bulk-resume]");

        post("helios_bulk_status").then((payload) => {
            // The initial dashboard already has totals and a button state for idle jobs.
            if (payload.status === "idle") return;
            renderBulkState(payload);

            if (payload.status === "running") {
                processBulkQueue();
            } else if (payload.isComplete) {
                refreshBulkMetrics(true);
            }
        }).catch(() => {});

        const selected = () => Array.from(consoleNode.querySelectorAll("[data-helios-retry-id]:checked"), input => input.value);
        consoleNode.addEventListener("change", event => {
            if (!event.target.matches("[data-helios-retry-id]")) return;
            const button = consoleNode.querySelector("[data-helios-retry-selected]");
            if (button) button.disabled = !selected().length || state.retrying;
        });
        consoleNode.addEventListener("click", async event => {
            const button = event.target.closest("[data-helios-retry-selected]");
            if (!button || state.retrying || state.processing) return;
            const ids = selected();
            if (!ids.length) return;
            if (state.dirty) {
                showView("helios-settings");
                return;
            }
            button.disabled = state.retrying = true;
            try {
                const payload = await post("helios_bulk_retry_selected", {
                    ids: ids.join(","), revision: button.dataset.heliosRetrySelected,
                });
                state.paused = false;
                state.failures = 0;
                renderBulkState(payload);
                await processBulkQueue();
            } catch (error) {
                const notice = consoleNode.querySelector("[data-helios-bulk-error-list]");
                notice.classList.remove("is-hidden");
                notice.textContent = error.message;
                delete notice.dataset.messages;
            } finally {
                state.retrying = false;
                button.disabled = !selected().length;
            }
        });

        if (startButton) {
            startButton.addEventListener("click", async () => {
                if (state.dirty) {
                    const summary = consoleNode.querySelector("[data-helios-bulk-summary]");
                    const save = document.querySelector("[data-helios-settings-form] [type=submit]");
                    showView("helios-settings");
                    if (summary) {
                        summary.textContent = HeliosAdmin.strings.saveFirst;
                    }
                    if (save) {
                        save.focus();
                    }
                    return;
                }

                setButtonState(startButton, true, HeliosAdmin.strings.starting);
                state.paused = false;
                state.failures = 0;

                try {
                    const payload = await post("helios_bulk_start");
                    setButtonState(startButton, false);
                    renderBulkState(payload);
                    if (payload.isComplete) await refreshBulkMetrics(true);
                    else processBulkQueue();
                } catch (error) {
                    setButtonState(startButton, false);
                    renderBulkFailure(error.message, true);
                }
            });
        }

        document.addEventListener("click", (event) => {
            const retry = event.target.closest("[data-helios-bulk-retry]");
            if (retry && startButton) {
                retry.disabled = true;
                startButton.click();
                window.setTimeout(() => {
                    retry.disabled = false;
                }, 2000);
                consoleNode.focus({ preventScroll: true });
            }
        });

        if (pauseButton) {
            pauseButton.addEventListener("click", async () => {
                state.paused = true;

                try {
                    renderBulkState(await post("helios_bulk_pause"));
                } catch (error) {
                    // The queue is still running: say so and keep following it.
                    state.paused = false;
                    const summary = consoleNode.querySelector("[data-helios-bulk-summary]");
                    if (summary) {
                        summary.textContent = error.message;
                    }
                    processBulkQueue();
                }
            });
        }

        if (resumeButton) {
            resumeButton.addEventListener("click", async () => {
                state.paused = false;
                state.failures = 0;

                try {
                    const payload = await post("helios_bulk_resume");
                    renderBulkState(payload);

                    if (!payload.isComplete && payload.status === "running") {
                        processBulkQueue();
                    }
                } catch (error) {
                    const summary = consoleNode.querySelector("[data-helios-bulk-summary]");
                    if (summary) {
                        summary.textContent = error.message;
                    }
                }
            });
        }
    };

    const wireImageReview = () => {
        const showSelection = (review, side) => {
            const select = review.querySelector('[data-helios-compare-side="' + side + '"]');
            const image = review.querySelector('[data-helios-compare-image="' + side + '"]');
            const choice = select.selectedOptions[0];
            if (!image || !choice || !choice.dataset.src) return;
            if (image.getAttribute("src") !== choice.dataset.src) image.src = choice.dataset.src;
            image.alt = choice.dataset.label;
        };

        const comparisons = new WeakSet();
        document.addEventListener("toggle", async (event) => {
            const review = event.target;
            if (!review.matches("[data-helios-visual-compare]") || !review.open || comparisons.has(review)) return;
            comparisons.add(review);
            const status = review.querySelector("[data-helios-compare-status]");
            status.textContent = HeliosAdmin.strings.workingPreview;
            try {
                const data = await post("helios_image_comparison", { attachment_id: review.dataset.heliosVisualCompare });
                const options = Object.keys(data.items);
                status.textContent = options.length ? "" : data.unavailable;
                if (!options.length) return;
                review.querySelectorAll("[data-helios-compare-side]").forEach((select) => {
                    Array.from(select.options).forEach((option) => {
                        const item = data.items[option.value];
                        option.disabled = !item;
                        option.dataset.src = item ? item.url : "";
                        option.textContent = option.dataset.label + " · " + (item ? item.description : data.unavailable);
                    });
                    const order = select.dataset.heliosCompareSide === "left" ? ["original", "current"] : ["avif", "webp", "current"];
                    select.value = order.find((format) => options.includes(format)) || options[0];
                    showSelection(review, select.dataset.heliosCompareSide);
                });
                review.querySelector("[data-helios-compare-tools]").hidden = false;
            } catch (error) {
                status.textContent = error.message;
                comparisons.delete(review);
            }
        }, true);

        // These controls belong to Helios, not WordPress's auto-saving media form.
        document.addEventListener("change", (event) => {
            const control = event.target;
            const review = control.closest("[data-helios-visual-compare]");
            const quality = control.closest("[data-helios-image-quality]");
            if (review || quality) event.stopPropagation();
            if (review && control.dataset.heliosCompareSide) showSelection(review, control.dataset.heliosCompareSide);
            if (quality && control.matches("[data-helios-quality-preset]")) {
                quality.querySelector("[data-helios-quality-fields]").hidden = control.value !== "custom";
            }
        }, true);

        document.addEventListener("input", (event) => {
            const control = event.target;
            const setting = control.dataset.heliosCompareRange;
            if (!setting) return;
            const stage = control.closest("[data-helios-visual-compare]").querySelector(".helios-compare__stage");
            stage.style.setProperty("--helios-" + setting, setting === "zoom" ? Number(control.value) / 100 : control.value + "%");
        });

        document.addEventListener("click", async (event) => {
            const sample = event.target.closest("[data-helios-quality-sample]");
            if (sample) {
                const editor = sample.closest("[data-helios-image-quality]");
                const example = editor.querySelector("[data-helios-quality-example]");
                const images = example.querySelector("[data-helios-sample-images]");
                const status = example.querySelector("[data-helios-sample-status]");
                const select = example.querySelector("[data-helios-select-suggestion]");
                example.hidden = false;
                images.hidden = true;
                select.hidden = true;
                sample.disabled = true;
                status.textContent = HeliosAdmin.strings.workingPreview;
                try {
                    const data = await post("helios_quality_sample", { attachment_id: sample.dataset.heliosQualitySample });
                    status.textContent = data.reason;
                    images.querySelector("[data-helios-sample-original]").src = data.original;
                    images.querySelector("[data-helios-sample-output]").src = "data:" + data.mime + ";base64," + data.preview;
                    select.dataset.preset = data.preset;
                    images.hidden = false;
                    select.hidden = false;
                } catch (error) {
                    status.textContent = error.message;
                } finally {
                    sample.disabled = false;
                }
                return;
            }

            const suggestion = event.target.closest("[data-helios-select-suggestion]");
            if (suggestion) {
                const editor = suggestion.closest("[data-helios-image-quality]");
                const preset = editor.querySelector("[data-helios-quality-preset]");
                preset.value = suggestion.dataset.preset;
                preset.dispatchEvent(new Event("change", { bubbles: true }));
                preset.focus();
                return;
            }

            const button = event.target.closest("[data-helios-save-quality]");
            if (!button) return;
            const editor = button.closest("[data-helios-image-quality]");
            const preset = editor.querySelector("[data-helios-quality-preset]").value;
            const status = editor.querySelector("[data-helios-quality-status]");
            const fields = [...editor.querySelectorAll("[data-helios-quality-value]")];
            if (preset === "custom" && fields.some((input) => !input.reportValidity())) return;
            button.disabled = true;
            try {
                const data = await post("helios_save_image_quality", {
                    attachment_id: button.dataset.heliosSaveQuality,
                    preset,
                    ...Object.fromEntries(fields.map((input) => [input.dataset.heliosQualityValue, input.value])),
                });
                status.textContent = data.message;
            } catch (error) {
                status.textContent = error.message;
            } finally {
                button.disabled = false;
            }
        });
    };

    const wireMediaActions = () => {
        document.addEventListener("click", async (event) => {
            const optimizeTrigger = event.target.closest("[data-helios-optimize-row]");
            const restoreTrigger = event.target.closest("[data-helios-restore-row]");
            const chooseTrigger = event.target.closest("[data-helios-choose]");
            const trigger = optimizeTrigger || restoreTrigger || chooseTrigger;

            if (!trigger) {
                return;
            }

            event.preventDefault();

            const attachmentId = trigger.getAttribute("data-attachment-id");

            if (!attachmentId) {
                return;
            }

            if (chooseTrigger && chooseTrigger.dataset.heliosChoose === "older" && !window.confirm(HeliosAdmin.strings.useOlder)) {
                return;
            }

            const isRestore = Boolean(restoreTrigger);
            const action = chooseTrigger ? "helios_choose_original" : (isRestore ? "helios_restore_attachment" : "helios_optimize_attachment");
            const details = chooseTrigger ? {
                keep: chooseTrigger.dataset.heliosChoose,
                current: chooseTrigger.dataset.current,
                older: chooseTrigger.dataset.older,
            } : {};
            const loadingLabel = chooseTrigger ? HeliosAdmin.strings.choosing : isRestore ? HeliosAdmin.strings.restoring : HeliosAdmin.strings.optimizing;
            const doneLabel = isRestore ? HeliosAdmin.strings.restored : HeliosAdmin.strings.optimized;
            const failLabel = isRestore ? HeliosAdmin.strings.requestFailed : HeliosAdmin.strings.failed;

            // Another image may be selected by the time the answer arrives, so only this panel is updated.
            const panelNow = trigger.closest(".helios-panel");
            const field = panelNow ? panelNow.parentElement : null;
            const inPanel = Boolean(field);
            const report = (data, message) => {
                setButtonState(trigger, false);
                siblings.forEach((button) => {
                    button.disabled = false;
                });
                if (!inPanel) {
                    trigger.textContent = message;
                    return;
                }
                // The panel may have been redrawn: announce inside the new one and keep the keyboard there.
                const panel = field.querySelector(".helios-panel");
                const status = panel ? panel.querySelector("[data-helios-panel-status]") : null;
                const explained = panel && panel.querySelector(".helios-media-note");
                if (status) {
                    status.textContent = data && data.panelHtml && explained && message === explained.textContent ? HeliosAdmin.strings.unchanged : message;
                }
                if (panel && panel.isConnected && !panel.contains(document.activeElement)) {
                    const next = panel.querySelector("[data-helios-choose], .helios-panel__actions button");
                    if (next) {
                        next.focus();
                    }
                }
            };

            setButtonState(trigger, true, loadingLabel);
            // One decision at a time.
            const siblings = chooseTrigger ? Array.from(trigger.closest(".helios-choose").querySelectorAll("[data-helios-choose]")).filter((button) => button !== trigger) : [];
            siblings.forEach((button) => {
                button.disabled = true;
            });

            try {
                const payload = await post(action, {
                    attachment_id: attachmentId,
                    ...details,
                });

                updateAttachmentUi(attachmentId, payload, field);
                report(payload, doneLabel);
            } catch (error) {
                if (error.data && error.data.panelHtml) {
                    updateAttachmentUi(attachmentId, error.data, field);
                }
                report(error.data, error.message || failLabel);
            }
        });
    };

    const showView = (id) => {
        document.querySelectorAll(".helios-view").forEach((view) => {
            view.hidden = view.id !== id;
        });
        document.querySelectorAll("[data-helios-tab]").forEach((tab) => {
            if (tab.dataset.heliosTab === id) {
                tab.setAttribute("aria-current", "page");
            } else {
                tab.removeAttribute("aria-current");
            }
        });
    };

    /** Without JavaScript every view stays visible and the links are ordinary anchors. */
    const wireViews = () => {
        const root = document.querySelector(".helios-admin");
        if (!root) {
            return;
        }

        const fromHash = () => {
            const target = window.location.hash.length > 1 ? document.getElementById(window.location.hash.slice(1)) : null;
            return target ? target.closest(".helios-view") : null;
        };
        let first = fromHash();

        try {
            first = first || document.getElementById(window.sessionStorage.getItem("helios-view"));
            window.sessionStorage.removeItem("helios-view");
        } catch (ignored) {
            // Private browsing: start from the overview.
        }

        showView(first ? first.id : "helios-snapshot");
        if (first) {
            // The browser jumped to the anchor before the other views were hidden.
            const top = () => window.requestAnimationFrame(() => {
                if (window.location.hash === "#helios-first-run") {
                    document.getElementById("helios-first-run")?.focus();
                } else if (window.location.hash === "#helios-settings-profile") {
                    const profile = document.getElementById("helios-settings-profile");
                    if (profile) {
                        profile.open = true;
                        profile.focus({ preventScroll: true });
                        profile.scrollIntoView({ block: "start" });
                    }
                } else {
                    window.scrollTo(0, 0);
                }
            });
            top();
            window.addEventListener("load", top);
        }

        root.addEventListener("click", (event) => {
            const link = event.target.closest('a[href^="#helios-"]');
            const target = link ? document.getElementById(link.hash.slice(1)) : null;
            const view = target ? target.closest(".helios-view") : null;
            if (!view) {
                return;
            }

            event.preventDefault();
            showView(view.id);
            if (window.location.hash !== link.hash) {
                window.history.pushState(null, "", link.hash);
            }
            if (!link.dataset.heliosTab) {
                target.focus({ preventScroll: true });
                window.scrollTo(0, 0);
            }
        });
        window.addEventListener("popstate", () => {
            const view = fromHash();
            showView(view ? view.id : "helios-snapshot");
        });
    };

    const wireSettingsForm = () => {
        const form = document.querySelector("[data-helios-settings-form]");
        if (!form) {
            return;
        }

        const choice = (name) => form.querySelector('input[type="radio"][name$="[' + name + ']"]:checked');
        const field = (name) => document.getElementById("helios-" + name);
        const toggleAll = (selector, hidden) => {
            document.querySelectorAll(selector).forEach((node) => {
                node.hidden = hidden;
            });
        };
        const snapshot = () => new URLSearchParams(new FormData(form)).toString();
        const saved = snapshot();

        const update = () => {
            state.dirty = snapshot() !== saved;
            toggleAll("[data-helios-dirty]", !state.dirty);
            toggleAll("[data-helios-custom-quality]", choice("preset").value !== "custom");
            toggleAll("[data-helios-rewrite-note]", choice("delivery_mode").value !== "rewrite");
            toggleAll("[data-helios-nothing-to-do]", field("enable_webp").checked || field("enable_avif").checked || field("keep_original").checked);

            const formats = ["webp", "avif"].filter((name) => field("enable_" + name).checked).map((name) => name.toUpperCase().replace("WEBP", "WebP"));
            const summary = {
                formats: formats.join(", ") || HeliosAdmin.strings.none,
                originals: field("keep_original").checked ? HeliosAdmin.strings.kept : HeliosAdmin.strings.notTouched,
            };
            ["preset", "upload_mode", "delivery_mode"].forEach((name) => {
                summary[name] = choice(name).dataset.heliosLabel;
            });
            document.querySelectorAll("[data-helios-sum]").forEach((node) => {
                node.textContent = summary[node.dataset.heliosSum];
            });
        };

        form.addEventListener("input", update);
        form.addEventListener("change", update);
        form.addEventListener("submit", () => {
            state.submitting = true;
            // WordPress returns to the bare page address after saving.
            try {
                window.sessionStorage.setItem("helios-view", "helios-settings");
            } catch (ignored) {
                // Private browsing: the overview opens instead.
            }
        });
        // A field inside a closed section cannot show its own validation message.
        form.addEventListener("invalid", (event) => {
            const section = event.target.closest("details");
            if (section) {
                section.open = true;
            }
        }, true);
        window.addEventListener("beforeunload", (event) => {
            if (state.dirty && !state.submitting) {
                event.preventDefault();
                event.returnValue = "";
            }
        });
        // Some browsers restore edited values after the page has loaded.
        window.addEventListener("pageshow", () => {
            state.submitting = false;
            update();
        });
        update();
    };

    const wireRules = () => {
        document.addEventListener("click", async (event) => {
            const copy = event.target.closest("[data-helios-copy]");
            const check = event.target.closest("[data-helios-check-access]");

            if (copy) {
                const code = copy.parentElement.querySelector("textarea");
                let copied = false;

                try {
                    await navigator.clipboard.writeText(code.value);
                    copied = true;
                } catch (ignored) {
                    // The clipboard API needs HTTPS; selecting still works everywhere.
                    code.focus();
                    code.select();
                    copied = document.execCommand("copy");
                }

                if (copied) {
                    const label = copy.dataset.label || copy.textContent;
                    copy.dataset.label = label;
                    copy.textContent = HeliosAdmin.strings.copied;
                    window.setTimeout(() => {
                        copy.textContent = label;
                    }, 2000);
                }
            }

            if (check) {
                const region = check.closest("[data-helios-access]");
                setButtonState(check, true, HeliosAdmin.strings.checking);

                try {
                    const payload = await post("helios_check_access");
                    region.innerHTML = payload.html;
                    const again = region.querySelector("[data-helios-check-access]");
                    (again || document.getElementById("helios-backups")).focus();
                } catch (error) {
                    setButtonState(check, false);
                    check.textContent = error.message;
                }
            }
        });
    };

    const wirePrune = () => {
        const button = document.querySelector("[data-helios-prune]");
        const days = document.getElementById("helios-prune-days");
        const status = document.querySelector("[data-helios-prune-status]");
        if (!button || !days || !status) {
            return;
        }

        button.addEventListener("click", async () => {
            // An empty field must never be treated as zero, which means every backup.
            if (!/^\d+$/.test(days.value) || !days.checkValidity()) {
                status.textContent = HeliosAdmin.strings.pruneInvalid;
                days.focus();
                return;
            }

            const age = String(Number(days.value));
            const question = age === "0" ? HeliosAdmin.strings.pruneAll : HeliosAdmin.strings.pruneConfirm.replace("%s", age);
            if (!window.confirm(question)) {
                return;
            }

            button.disabled = true;
            status.textContent = HeliosAdmin.strings.pruneWorking;

            try {
                let after = 0;
                let freed = 0;
                let done = false;

                while (!done) {
                    const payload = await post("helios_prune", { days: age, after: String(after) });
                    freed += payload.freed;
                    after = payload.after;
                    done = payload.done;

                    const total = document.querySelector("[data-helios-backup-total]");
                    if (total && payload.backupText) {
                        total.textContent = payload.backupText;
                    }
                }

                const size = (freed / 1048576).toLocaleString(document.documentElement.lang || undefined, { maximumFractionDigits: 1 });
                status.textContent = HeliosAdmin.strings.pruneDone.replace("%s", size);
            } catch (error) {
                status.textContent = error.message;
            }

            button.disabled = false;
        });
    };

    const wireLibraryReview = () => {
        const scan = document.querySelector("[data-helios-library-scan]");
        if (!scan) return;
        const buttons = Array.from(scan.querySelectorAll("[data-helios-scan-next]"));
        const status = scan.querySelector("[data-helios-scan-status]");
        const refresh = scan.querySelector("[data-helios-scan-refresh]");
        buttons.forEach((button) => button.addEventListener("click", async () => {
            buttons.forEach((control) => { control.disabled = true; });
            status.textContent = HeliosAdmin.strings.libraryScanWorking;
            let restart = button.dataset.heliosScanNext;
            try {
                for (let count = 0; count < 10; count += 1) {
                    const data = await post("helios_library_scan", { restart });
                    restart = "0";
                    status.textContent = data.complete ? HeliosAdmin.strings.libraryScanComplete : data.message;
                    if (data.complete) {
                        buttons[0].hidden = true;
                        break;
                    }
                    buttons[0].hidden = false;
                }
                refresh.hidden = false;
                buttons[1].hidden = false;
            } catch (error) {
                status.textContent = error.message;
                buttons[1].hidden = false;
            } finally {
                buttons.forEach((control) => { control.disabled = false; });
            }
        }));
    };

    wireLibraryReview();
    wirePrune();
    wireViews();
    wireSettingsForm();
    wireRules();
    wireBulkConsole();
    wireMediaActions();
    wireImageReview();
})();
