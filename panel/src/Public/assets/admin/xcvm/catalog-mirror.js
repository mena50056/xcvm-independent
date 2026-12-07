/* Native external-library workspace. The browser never downloads source catalogs or artwork. */
(function () {
    'use strict';
    const runningStates = new Set(['queued', 'running', 'awaiting_approval']);
    const countKeys = ['categories', 'live', 'movie', 'series', 'episode'];
    const active = job => !!job && runningStates.has(job.state);
    const amount = value => Number.isFinite(Number(value)) ? Math.max(0, Math.min(1000000000, Math.floor(Number(value)))) : 0;
    function counts(value = {}) {
        value = value && typeof value === 'object' ? value : {};
        return {categories: amount(value.categories), live: amount(value.live), movie: amount(value.movie ?? value.movies), series: amount(value.series), episode: amount(value.episode ?? value.episodes)};
    }
    function progress(job) {
        const total = amount(job?.progress?.total), done = amount(job?.progress?.done);
        return {total, done: total > 0 ? Math.min(done, total) : done, known: total > 0};
    }
    function planFor(source, job) {
        if (job && Number(job.source_id) === Number(source?.id) && job.state === 'succeeded' && job.plan?.token) return job.plan;
        return source?.plan?.token ? source.plan : null;
    }
    const awaitingReview = job => !!job && job.state === 'awaiting_approval';
    const reviewKey = item => String(item.kind) + ':' + String(item.id);
    class CategoryReview {
        constructor(jobId) { this.jobId = String(jobId); this.page = null; this.names = new Map(); }
        accept(page) {
            if (!page || String(page.job_id) !== this.jobId || !Array.isArray(page.items) || page.items.length > 10) return false;
            this.page = page;
            for (const item of page.items) if (item.status !== 'pending') this.names.delete(reviewKey(item));
            return true;
        }
        name(item) { return this.names.has(reviewKey(item)) ? this.names.get(reviewKey(item)) : String(item.name ?? item.source_name ?? ''); }
        edit(item, value) { this.names.set(reviewKey(item), String(value)); }
        dirty() { return !!this.page?.items.some(item => item.status === 'pending' && this.name(item) !== String(item.name ?? item.source_name ?? '')); }
        decisions(key = null) {
            return (this.page?.items || []).filter(item => item.status === 'pending' && (key === null || reviewKey(item) === key))
                .map(item => ({kind: String(item.kind), id: String(item.id), name: this.name(item).trim()}));
        }
        payload(all = false, key = null) {
            const decisions = this.decisions(key);
            if (!this.page?.token || (!all && !decisions.length) || decisions.length > 10) return null;
            if (decisions.some(item => !item.name || Array.from(item.name).length > 255 || /[\uD800-\uDFFF]/u.test(Array.from(item.name).filter(char => char.length === 1).join('')))) return null;
            const result = {id: this.jobId, token: String(this.page.token), decisions, all: !!all};
            return new TextEncoder().encode(JSON.stringify(result)).length <= 16384 ? result : null;
        }
    }
    class ActionGate {
        constructor() { this.pending = null; }
        run(action) {
            if (this.pending) return this.pending;
            this.pending = Promise.resolve().then(action).finally(() => { this.pending = null; });
            return this.pending;
        }
    }
    // Pure helpers support state/ordering regression checks without a browser fixture.
    window.CatalogMirrorUI = {active, counts, progress, planFor, awaitingReview, CategoryReview, reviewKey, ActionGate};
    document.addEventListener('DOMContentLoaded', function () {
        const root = document.getElementById('catalog-mirror'), data = document.getElementById('catalog-mirror-data');
        if (!root || !data) return;
        let config;
        try { config = JSON.parse(data.textContent); } catch { return; }
        const $ = id => document.getElementById('cm-' + id), words = config.words || {};
        const lang = ['en', 'ar', 'fr', 'es'].includes(config.lang) ? config.lang : 'en';
        const t = (key, values = {}) => Object.entries(values).reduce((value, [name, replacement]) => value.replaceAll('{' + name + '}', String(replacement)), words[key] || words.errorGeneric || 'Unable to complete this action.');
        const number = value => new Intl.NumberFormat(lang).format(amount(value));
        const element = (tag, text, className) => { const node = document.createElement(tag); if (text !== undefined) node.textContent = String(text); if (className) node.className = className; return node; };
        const icon = name => { const node = element('i', undefined, 'icon-base ti tabler-' + name); node.setAttribute('aria-hidden', 'true'); return node; };
        const form = $('source-form'), gate = new ActionGate();
        const state = {sources: [], selected: null, job: null, busy: false, forcedProxy: false, pollTimer: null, polling: false, serial: 0, formOpen: true, loaded: false, review: null, reviewLoading: false, reviewQuiet: false, reviewRequest: 0};
        let pollDelay = 1500, destroyed = false;
        const source = () => state.sources.find(item => Number(item.id) === Number(state.selected)) || null;
        function timestamp(value) {
            const epoch = Number(value);
            if (!Number.isFinite(epoch) || epoch <= 0) return '—';
            try { return new Intl.DateTimeFormat(lang, {dateStyle: 'medium', timeStyle: 'short'}).format(new Date(epoch < 1000000000000 ? epoch * 1000 : epoch)); } catch { return '—'; }
        }
        function notice(message, kind = '', focus = false) {
            const box = $('notice'); box.textContent = message || ''; box.hidden = !message;
            box.className = 'cm-notice' + (kind ? ' cm-' + kind : '');
            if (focus && message) box.focus({preventScroll: true});
        }
        function codeOf(error) { return typeof error?.code === 'string' ? error.code : ''; }
        function errorText(error) {
            const code = codeOf(error);
            if (/SESSION|CSRF|AUTHENTICATION_REQUIRED/.test(code)) return t('errorSession');
            if (/FORCED_PROXY|PROXY_REQUIRED|REDIRECT_POLICY/.test(code)) return t('forcedProxy');
            if (/PERMISSION|FORBIDDEN|FULL_ADMIN/.test(code)) return t('errorPermission');
            if (/NETWORK|TIMEOUT|ABORT/.test(code)) return t('errorNetwork');
            if (/AUTH|CREDENTIAL|LOGIN/.test(code)) return t('errorCredentials');
            if (/BUSY|RUNNING|LOCKED/.test(code)) return t('errorBusy');
            if (/REVIEW|APPROVAL/.test(code)) return t('errorReviewChanged');
            if (/PLAN|PREVIEW|REVISION/.test(code)) return t('errorPlan');
            if (/LIMIT|LARGE|TOO_MANY|QUOTA|SOURCE_SIZE/.test(code)) return t('errorLimit');
            if (/TMDB/.test(code)) return t('errorTmdb');
            if (/UNSUPPORTED_TEXT/.test(code)) return t('errorUnsupportedText');
            if (/CATEGORY_NAME/.test(code)) return t('errorReviewName');
            if (/PRIVATE|SSRF|URL|HOST|DNS/.test(code)) return t('errorUrl');
            if (/SOURCE_ID|SOURCE_NOT_FOUND/.test(code)) return t('errorSourceChanged');
            if (/SOURCE_NAME|SOURCE_INTERVAL/.test(code)) return t('errorValidation');
            if (/SOURCE|UPSTREAM|REMOTE|XTREAM|HTTP/.test(code)) return t('errorSource');
            if (/NAME|INPUT|INVALID|VALIDATION/.test(code)) return t('errorValidation');
            return t('errorGeneric');
        }
        function failure(code) { const error = new Error('Catalog request failed'); error.code = code; return error; }
        async function api(operation, input = {}) {
            const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 45000);
            try {
                const response = await fetch(config.endpoint + '&sub=' + encodeURIComponent(operation), {
                    method: 'POST', credentials: 'same-origin', redirect: 'follow', signal: controller.signal,
                    headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'},
                    body: new URLSearchParams({csrf: String(config.csrf || ''), sub: operation, data: JSON.stringify(input)})
                });
                if (response.status === 401 || (response.redirected && /\/login(?:[?#]|$)/.test(response.url))) throw failure('SESSION_EXPIRED');
                let answer;
                try { answer = await response.json(); } catch { throw failure(response.ok ? 'RESPONSE_INVALID' : 'NETWORK_FAILED'); }
                if (!response.ok || answer.result !== true) {
                    const code = typeof answer.error === 'string' && /^[A-Z][A-Z0-9_]{1,100}$/.test(answer.error) ? answer.error : 'REQUEST_FAILED';
                    throw failure(code);
                }
                return answer.data;
            } catch (error) {
                if (error.code) throw error;
                throw failure(error.name === 'AbortError' ? 'REQUEST_TIMEOUT' : 'NETWORK_FAILED');
            } finally { clearTimeout(timeout); }
        }
        function setBusy(value) { state.busy = value; root.setAttribute('aria-busy', String(value)); renderControls(); }
        function perform(action) {
            return gate.run(async () => {
                setBusy(true); notice('');
                try { await action(); } catch (error) { notice(errorText(error), 'error', true); }
                finally { setBusy(false); }
            });
        }
        function stopPoll() { clearTimeout(state.pollTimer); state.pollTimer = null; }
        function schedulePoll(delay = pollDelay) {
            stopPoll();
            if (destroyed || !active(state.job)) return;
            state.pollTimer = setTimeout(poll, delay);
        }
        async function poll() {
            if (destroyed || state.polling || !active(state.job)) return;
            if (document.hidden) { schedulePoll(5000); return; }
            const serial = state.serial, id = String(state.job.id); state.polling = true;
            try {
                const result = await api('status', {id});
                if (serial !== state.serial || id !== String(state.job?.id)) return;
                if (!result || String(result.id) !== id || Number(result.source_id) !== Number(state.selected)) throw failure('SOURCE_CHANGED');
                state.job = result; const selected = source(); if (selected) selected.job = result;
                pollDelay = awaitingReview(result) ? 8000 : 1500; renderSources(); renderSource(); renderJob(); renderPlan(); renderControls();
                if (awaitingReview(result)) await loadReview(state.review?.page?.offset || 0, true);
                if (active(result)) schedulePoll();
                else {
                    await overview(false);
                    if (serial !== state.serial) return;
                    if (result.state === 'failed') notice(errorText({code: result.error}), 'error');
                    else if (result.state === 'succeeded') notice(t(result.operation === 'preview' ? 'previewReady' : result.operation === 'sync' ? 'syncComplete' : 'importComplete'), 'success');
                }
            } catch (error) {
                if (serial !== state.serial) return;
                notice(errorText(error), 'error');
                if (!/SESSION|CSRF|PERMISSION|FORBIDDEN/.test(codeOf(error))) { pollDelay = Math.min(15000, Math.max(3000, pollDelay * 2)); schedulePoll(); }
            } finally { state.polling = false; if (serial !== state.serial && active(state.job)) schedulePoll(0); }
        }
        function currentJob(item) { return item?.job && typeof item.job === 'object' ? item.job : null; }
        async function overview(selectFirst = true) {
            const result = await api('overview');
            state.sources = Array.isArray(result?.sources) ? result.sources : [];
            state.forcedProxy = result?.redirect_policy?.forced_proxy === true;
            $('proxy-warning').hidden = !state.forcedProxy;
            const ready = result?.tmdb_ready === true;
            $('tmdb-status').textContent = t(ready ? 'tmdbReady' : 'tmdbMissing');
            $('tmdb-status').className = 'cm-tag ' + (ready ? 'cm-tag-success' : 'cm-tag-warning');
            $('tmdb-status').title = t('tmdbHelp');
            $('tmdb-warning').hidden = ready;
            if (!source() && selectFirst && state.sources.length) {
                state.selected = Number(state.sources[0].id); state.formOpen = false;
            }
            const selected = source(), latest = currentJob(selected);
            if (!selected) { state.selected = null; state.job = null; state.formOpen = true; }
            else if (latest) state.job = latest;
            state.loaded = true; render();
            if (active(state.job)) schedulePoll();
        }
        function selectSource(id) {
            if (state.busy) return;
            state.serial++; stopPoll(); state.selected = Number(id); state.job = currentJob(source()); state.review = null; state.formOpen = false; notice(''); render();
            if (active(state.job)) schedulePoll(0);
        }
        function sourceLabel(item) {
            const job = currentJob(item);
            return job && (active(job) || job.state === 'failed') ? job.state : item.last_synced ? 'ready' : 'not_copied';
        }
        function stateTag(node, value) {
            node.textContent = t('state_' + value);
            node.className = 'cm-tag ' + (value === 'failed' ? 'cm-tag-error' : value === 'awaiting_approval' ? 'cm-tag-warning' : ['succeeded', 'ready'].includes(value) ? 'cm-tag-success' : ['queued', 'running'].includes(value) ? '' : 'cm-tag-muted');
        }
        function renderSources() {
            const fragment = document.createDocumentFragment();
            for (const item of state.sources) {
                const row = element('div'); row.setAttribute('role', 'listitem');
                const button = element('button', undefined, 'cm-source'); button.type = 'button'; button.setAttribute('aria-current', String(Number(item.id) === Number(state.selected))); button.disabled = state.busy;
                const symbol = element('span', undefined, 'cm-source-symbol'); symbol.append(icon('database-import'));
                const copy = element('span', undefined, 'cm-source-copy'); copy.append(element('strong', item.name || '—'), element('small', item.url || '—'));
                copy.firstChild.dir = 'auto'; copy.children[1].dir = 'ltr';
                const tag = element('span'); stateTag(tag, sourceLabel(item)); copy.append(tag); button.append(symbol, copy);
                button.addEventListener('click', () => selectSource(item.id)); row.append(button); fragment.append(row);
            }
            $('sources').replaceChildren(fragment); $('sources-empty').hidden = !state.loaded || state.sources.length > 0; $('source-loading').hidden = state.loaded;
        }
        function renderMetrics(container, values, bouquet) {
            const normalized = counts(values), fragment = document.createDocumentFragment();
            for (const [key, value] of [['bouquet', bouquet], ...countKeys.map(key => [key, normalized[key]])]) {
                const tile = element('div', undefined, 'cm-metric'); tile.append(element('strong', number(value)), element('span', t('count_' + key))); fragment.append(tile);
            }
            container.replaceChildren(fragment);
        }
        function renderSource() {
            const selected = source(); $('detail').hidden = !selected;
            if (!selected) return;
            $('source-name').textContent = selected.name || '—'; $('source-url').textContent = selected.url || '—';
            stateTag($('source-state'), active(state.job) ? state.job.state : sourceLabel(selected));
            $('last-sync').textContent = selected.last_synced ? t('lastSync', {date: timestamp(selected.last_synced)}) : t('neverSynced');
            renderMetrics($('counts'), selected.counts || {}, selected.last_synced ? 1 : 0);
        }
        function renderJob() {
            const job = state.job; $('job').hidden = !job;
            if (!job) { renderReview(); return; }
            $('job-title').textContent = t(job.operation === 'preview' ? 'jobPreview' : job.operation === 'sync' ? 'jobSync' : 'jobImport');
            stateTag($('job-state'), ['queued', 'running', 'awaiting_approval', 'succeeded', 'failed'].includes(job.state) ? job.state : 'running');
            const phaseKey = 'phase_' + job.phase;
            $('job-phase').textContent = job.state === 'succeeded' ? t(job.operation === 'preview' ? 'previewReady' : 'phase_completed') : words[phaseKey] ? t(phaseKey) : t('progressUnknown');
            const waiting = awaitingReview(job), review = waiting ? state.review?.page || job.category_review : null;
            const point = waiting && amount(review?.total) ? {total: amount(review.total), done: Math.max(0, amount(review.total) - amount(review.pending)), known: true} : progress(job), bar = $('progress');
            if (point.known) { bar.max = point.total; bar.value = point.done; }
            else if (waiting) { bar.max = 1; bar.value = 0; }
            else if (job.state === 'succeeded') { bar.max = 1; bar.value = 1; }
            else { bar.max = 1; bar.removeAttribute('value'); }
            $('progress-value').textContent = waiting ? review ? t('reviewSummary', {pending: number(review.pending), total: number(review.total)}) : t('state_awaiting_approval') : point.known ? t('progressValue', {done: number(point.done), total: number(point.total)}) : t(job.state === 'succeeded' ? 'state_succeeded' : 'progressUnknown');
            $('job-updated').textContent = job.updated || job.updated_at ? t('updatedAt', {date: timestamp(job.updated || job.updated_at)}) : '';
            const fragment = document.createDocumentFragment(), normalized = counts(job.counts);
            for (const key of countKeys) { const entry = element('span', t('count_' + key)); entry.append(element('strong', number(normalized[key]))); fragment.append(entry); }
            for (const key of ['artwork_matched', 'artwork_pending']) { const entry = element('span', t(key === 'artwork_matched' ? 'artworkMatched' : 'artworkPending')); entry.append(element('strong', number(job.counts?.[key]))); fragment.append(entry); }
            $('job-counts').replaceChildren(fragment);
            const pendingArtwork = amount(job.counts?.artwork_pending);
            $('artwork-note').hidden = job.state !== 'succeeded' || !pendingArtwork;
            $('artwork-note').textContent = pendingArtwork ? t('artworkPendingHelp', {count: number(pendingArtwork)}) : '';
            $('job-error').hidden = job.state !== 'failed'; $('job-error').textContent = job.state === 'failed' ? errorText({code: job.error}) : '';
            renderReview();
        }
        function reviewModel() {
            if (!awaitingReview(state.job)) return null;
            if (!state.review || state.review.jobId !== String(state.job.id)) state.review = new CategoryReview(state.job.id);
            return state.review;
        }
        async function loadReview(offset = 0, quiet = false) {
            const model = reviewModel();
            if (!model || state.reviewLoading) return;
            const serial = state.serial, jobId = model.jobId, request = ++state.reviewRequest;
            state.reviewLoading = true; state.reviewQuiet = quiet; renderReview(); renderControls();
            try {
                const result = await api('review_categories', {id: jobId, offset: amount(offset), limit: 10});
                if (serial !== state.serial || String(state.job?.id) !== jobId || request !== state.reviewRequest) return;
                if (!model.accept(result)) throw failure('REVIEW_CHANGED');
                renderReview();
            } catch (error) {
                if (serial === state.serial && (!quiet || !model.page)) notice(errorText(error), 'error');
            } finally {
                if (request === state.reviewRequest) { state.reviewLoading = false; renderReview(); renderControls(); }
                if (serial !== state.serial && awaitingReview(state.job) && !reviewModel()?.page) void loadReview();
            }
        }
        function renderReview() {
            const model = reviewModel(), panel = $('review'); panel.hidden = !model;
            if (!model) return;
            const page = model.page, summary = page || state.job.category_review || {}, pending = amount(summary.pending), total = amount(summary.total);
            $('review-summary').textContent = t('reviewSummary', {pending: number(pending), total: number(total)});
            $('review-loading').hidden = !!page;
            $('review-empty').hidden = !page || !!page.items.length;
            $('review-table').hidden = !page || !page.items.length;
            $('review-dirty').hidden = !model.dirty();
            if (!page) { renderControls(); return; }
            const focused = document.activeElement, focusKey = focused?.dataset?.reviewKey, selection = focusKey ? [focused.selectionStart, focused.selectionEnd] : null;
            const fragment = document.createDocumentFragment();
            for (const [index, item] of page.items.entries()) {
                const row = element('tr'), rawKind = String(item.kind || '').replace(/^category_/, ''), kind = ['live', 'movie', 'series'].includes(rawKind) ? rawKind : 'live';
                const original = element('td', item.source_name || '—', 'cm-review-original'); original.dir = 'auto'; original.dataset.label = t('reviewOriginal');
                const proposed = element('td', undefined, 'cm-review-proposed'); proposed.dataset.label = t('reviewProposed');
                const input = element('input', undefined, 'form-control cm-review-input'); input.type = 'text'; input.value = model.name(item); input.dir = 'auto'; input.maxLength = 510; input.required = true;
                input.dataset.reviewKey = reviewKey(item); input.id = 'cm-review-name-' + index; input.setAttribute('aria-label', t('reviewNameFor', {name: item.source_name || '—'})); input.disabled = item.status !== 'pending' || state.busy || (state.reviewLoading && !state.reviewQuiet);
                input.addEventListener('input', () => { model.edit(item, input.value); $('review-dirty').hidden = !model.dirty(); renderControls(); }); proposed.append(input);
                const action = element('td', undefined, 'cm-review-action'); action.dataset.label = t('reviewDecision');
                if (item.status === 'pending') {
                    const button = element('button', t('reviewApprove'), 'btn btn-outline-primary'); button.type = 'button'; button.dataset.reviewApprove = reviewKey(item); button.disabled = state.busy || state.reviewLoading;
                    button.addEventListener('click', () => approveCategories(false, reviewKey(item))); action.append(button);
                } else action.append(element('span', t('reviewApproved'), 'cm-tag cm-tag-success'));
                const position = element('td', number(item.position ?? amount(page.offset) + index + 1)); position.dataset.label = t('position');
                const type = element('td', t('kind_' + kind)); type.dataset.label = t('contentType');
                row.append(position, type, original, proposed, action); fragment.append(row);
            }
            $('review-rows').replaceChildren(fragment);
            const offset = amount(page.offset), shown = page.items.length;
            $('review-page').textContent = t('reviewPage', {from: number(shown ? offset + 1 : 0), to: number(offset + shown), total: number(total)});
            if (focusKey) for (const input of $('review-rows').querySelectorAll('input')) if (input.dataset.reviewKey === focusKey && !input.disabled) { input.focus({preventScroll: true}); if (selection) input.setSelectionRange(...selection); }
            renderControls();
        }
        function approveCategories(all, key = null) {
            const model = reviewModel();
            if (!model || state.busy || state.reviewLoading) return;
            const input = model.payload(all, key);
            if (!input) { notice(t('errorReviewName'), 'error', true); return; }
            perform(async () => {
                const serial = ++state.serial; stopPoll();
                const result = await api('approve_categories', input);
                if (serial !== state.serial || !result || String(result.id) !== model.jobId || Number(result.source_id) !== Number(state.selected)) throw failure('REVIEW_CHANGED');
                for (const item of input.decisions) model.names.delete(reviewKey(item));
                state.job = result; const selected = source(); if (selected) selected.job = result;
                pollDelay = awaitingReview(result) ? 8000 : 1500;
                if (awaitingReview(result)) await loadReview(model.page?.offset || 0);
                render(); notice(t(awaitingReview(result) ? 'reviewSaved' : 'reviewComplete'), 'success'); schedulePoll();
            });
        }
        function renderPlan() {
            const plan = planFor(source(), state.job); $('plan').hidden = !plan;
            if (!plan) return;
            renderMetrics($('plan-counts'), plan.counts || {}, 1);
            const fragment = document.createDocumentFragment(), rows = Array.isArray(plan.categories) ? plan.categories : [];
            // Retain API order exactly. Never sort categories by labels or generated local IDs.
            for (const [index, item] of rows.entries()) {
                const row = element('tr'), kind = ['live', 'movie', 'vod', 'series', 'episode'].includes(item.kind) ? item.kind : 'live';
                const name = element('td', item.name || '—'); name.dir = 'auto';
                row.append(element('td', number(item.position ?? index + 1)), element('td', t('kind_' + kind)), name); fragment.append(row);
            }
            if (!rows.length) { const row = element('tr'), cell = element('td', t('noCategories')); cell.colSpan = 3; row.append(cell); fragment.append(row); }
            $('plan-categories').replaceChildren(fragment);
        }
        function renderControls() {
            const selected = source(), working = active(state.job), busy = state.busy;
            for (const input of form.querySelectorAll('input,select,button')) input.disabled = busy;
            $('connect-copy').disabled = busy || state.forcedProxy;
            $('new').disabled = busy; $('reload').disabled = busy; $('cancel-edit').disabled = busy;
            $('sync').disabled = busy || working || !selected || state.forcedProxy;
            $('analyze').disabled = busy || working || !selected;
            $('edit').disabled = busy || working || !selected;
            $('start').disabled = busy || working || state.forcedProxy || !planFor(selected, state.job);
            for (const button of $('sources').querySelectorAll('button')) button.disabled = busy;
            const model = state.review, page = model?.page, reviewBusy = busy || state.reviewLoading;
            $('review-refresh').disabled = reviewBusy || !awaitingReview(state.job);
            $('review-all').disabled = reviewBusy || !page || !amount(page.pending) || !awaitingReview(state.job);
            $('review-prev').disabled = reviewBusy || !page || model.dirty() || amount(page.offset) === 0;
            $('review-next').disabled = reviewBusy || !page || model.dirty() || amount(page.offset) + page.items.length >= amount(page.total);
            for (const input of $('review-rows').querySelectorAll('input')) { const item = page?.items.find(item => reviewKey(item) === input.dataset.reviewKey); input.disabled = busy || (state.reviewLoading && !state.reviewQuiet) || item?.status !== 'pending'; }
            for (const button of $('review-rows').querySelectorAll('button')) button.disabled = reviewBusy;
        }
        function render() {
            $('connect').hidden = !state.formOpen; $('cancel-edit').hidden = !state.selected;
            renderSources(); renderSource(); renderJob(); renderPlan(); renderControls();
            if (awaitingReview(state.job) && !reviewModel()?.page) void loadReview();
        }
        function openForm(item = null) {
            if (state.busy) return;
            form.reset(); form.elements.id.value = item ? String(item.id) : '';
            form.elements.name.value = item?.name || ''; form.elements.url.value = item?.url || '';
            form.elements.username.required = !item; form.elements.password.required = !item;
            const period = String(item?.refresh_minutes ?? 60); form.elements.refresh_minutes.value = ['0', '15', '60', '360', '1440'].includes(period) ? period : '60';
            $('username-help').textContent = t(item ? 'usernameKeep' : 'credentialsHelp'); $('password-help').textContent = t(item ? 'passwordKeep' : 'passwordHelp');
            $('connect-title').textContent = t(item ? 'editSource' : 'newSource'); state.formOpen = true; render(); form.elements.name.focus({preventScroll: true});
            $('connect').scrollIntoView({behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'nearest'});
        }
        async function queue(operation, input) {
            const result = await api(operation, input);
            if (!result || !result.id || Number(result.source_id) !== Number(state.selected)) throw failure('SOURCE_CHANGED');
            state.serial++; stopPoll(); state.job = result; state.review = null; state.formOpen = false;
            const item = source(); if (item) item.job = result;
            pollDelay = 1500; render(); schedulePoll(500);
        }
        form.addEventListener('submit', event => {
            event.preventDefault(); if (!form.reportValidity()) return;
            const operation = event.submitter?.value === 'preview' ? 'preview' : 'sync';
            if (state.forcedProxy && operation !== 'preview') { notice(t('forcedProxy'), 'warning', true); return; }
            // FormData excludes disabled controls; capture the fields before the action gate locks them.
            const values = new FormData(form);
            perform(async () => {
                const input = {name: String(values.get('name') || '').trim(), url: String(values.get('url') || '').trim(), username: String(values.get('username') || ''), password: String(values.get('password') || ''), refresh_minutes: Number(values.get('refresh_minutes')), enabled: true};
                if (values.get('id')) input.id = Number(values.get('id'));
                const saved = await api('save', input);
                // Successful save is the final point at which typed credentials are needed here.
                form.elements.password.value = ''; form.elements.username.value = ''; input.password = ''; input.username = '';
                if (!saved || !Number.isInteger(Number(saved.id)) || Number(saved.id) <= 0) throw failure('RESPONSE_INVALID');
                const index = state.sources.findIndex(item => Number(item.id) === Number(saved.id));
                if (index < 0) state.sources.push(saved); else state.sources[index] = saved;
                state.selected = Number(saved.id); state.job = currentJob(saved); state.loaded = true;
                await queue(operation, {id: state.selected}); notice(t('sourceSaved'), 'success');
            });
        });
        $('new').addEventListener('click', () => openForm());
        $('edit').addEventListener('click', () => { const selected = source(); if (selected && !active(state.job)) openForm(selected); });
        $('cancel-edit').addEventListener('click', () => { if (!state.busy) { form.elements.password.value = ''; form.elements.username.value = ''; state.formOpen = false; render(); } });
        $('reload').addEventListener('click', () => perform(async () => { await overview(); if (active(state.job)) schedulePoll(0); }));
        $('sync').addEventListener('click', () => { if (source() && !active(state.job) && !state.forcedProxy) perform(() => queue('sync', {id: state.selected})); });
        $('analyze').addEventListener('click', () => { if (source() && !active(state.job)) perform(() => queue('preview', {id: state.selected})); });
        $('start').addEventListener('click', () => { const plan = planFor(source(), state.job); if (plan && !active(state.job) && !state.forcedProxy) perform(() => queue('start', {id: state.selected, token: plan.token})); });
        $('review-refresh').addEventListener('click', () => { if (!state.busy) void loadReview(state.review?.page?.offset || 0); });
        $('review-prev').addEventListener('click', () => { const model = reviewModel(); if (model?.page && !model.dirty()) void loadReview(Math.max(0, amount(model.page.offset) - 10)); });
        $('review-next').addEventListener('click', () => { const model = reviewModel(); if (model?.page && !model.dirty()) void loadReview(amount(model.page.offset) + 10); });
        $('review-all').addEventListener('click', () => approveCategories(true));
        document.addEventListener('visibilitychange', () => { if (!document.hidden && active(state.job)) schedulePoll(0); });
        window.addEventListener('pagehide', () => { destroyed = true; stopPoll(); });
        window.addEventListener('pageshow', event => { if (event.persisted) { destroyed = false; if (active(state.job)) schedulePoll(0); } });
        perform(() => overview());
    });
})();
