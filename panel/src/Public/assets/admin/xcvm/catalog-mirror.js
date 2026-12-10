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
    const libraryKinds = ['live', 'movie', 'series'];
    function syncSchedule(value = 0) {
        const minutes = Number(value), automatic = [15, 60, 360, 1440].includes(minutes);
        return {automatic, minutes: automatic ? minutes : 60};
    }
    function contentTypes(value) {
        if (value === undefined || value === null) return [...libraryKinds];
        if (!Array.isArray(value) || value.some(kind => !libraryKinds.includes(kind)) || new Set(value).size !== value.length) return [];
        return libraryKinds.filter(kind => value.includes(kind));
    }
    function categoryFilter(value) {
        if (value === undefined || value === null) return {live: null, movie: null, series: null};
        if (typeof value !== 'object' || Array.isArray(value) || Object.keys(value).some(kind => !libraryKinds.includes(kind))) return null;
        const result = {};
        for (const kind of libraryKinds) {
            const ids = value[kind];
            if (ids === undefined || ids === null) { result[kind] = null; continue; }
            if (!Array.isArray(ids) || ids.length > 500 || ids.some(id => typeof id !== 'string' || !/^(?:0|[1-9][0-9]{0,17})$/.test(id)) || new Set(ids).size !== ids.length) return null;
            result[kind] = [...ids];
        }
        return result;
    }
    function hasEffectiveContent(types, filter) { return !!filter && contentTypes(types).some(kind => filter[kind] === null || filter[kind]?.length > 0); }
    function normalizeNameRules(value) {
        if (value === undefined || value === null) return [];
        if (!Array.isArray(value) || value.length > 25) return null;
        const result = [];
        for (const rule of value) {
            if (!rule || typeof rule !== 'object' || Object.keys(rule).length !== 3 || Object.keys(rule).some(key => !['find', 'replace', 'scope'].includes(key)) || !['all', ...libraryKinds, 'episode'].includes(rule.scope)) return null;
            for (const key of ['find', 'replace']) if (typeof rule[key] !== 'string' || Array.from(rule[key]).length > 128 || /[\u0000-\u001f\u007f]/u.test(rule[key]) || /[\uD800-\uDFFF]/u.test(Array.from(rule[key]).filter(char => char.length === 1).join(''))) return null;
            if (!rule.find.length) return null;
            result.push({find: rule.find, replace: rule.replace, scope: rule.scope});
        }
        return result;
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
    window.CatalogMirrorUI = {active, counts, progress, planFor, awaitingReview, CategoryReview, reviewKey, ActionGate, contentTypes, categoryFilter, hasEffectiveContent, normalizeNameRules, syncSchedule};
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
        const state = {sources: [], selected: null, job: null, busy: false, additionBusy: false, forcedProxy: false, pollTimer: null, polling: false, serial: 0, formOpen: true, loaded: false, review: null, reviewLoading: false, reviewQuiet: false, reviewRequest: 0, nameRules: [], rulePreviewVersion: 0, categoryFilter: categoryFilter(), categoryOptions: null, categorySearch: {}, categoryPages: {}};
        let pollDelay = 1500, destroyed = false, scheduleSourceId = null, scheduleDirty = false;
        let addition = null, additionSourceId = null, pendingAddition = null;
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
            if (/NAME_RESULT_EMPTY/.test(code)) return t('errorRulesEmptyResult');
            if (/NAME_RULE|NAME_PREVIEW/.test(code)) return t('errorRules');
            if (/CONTENT_TYPES/.test(code)) return t('errorContentTypes');
            if (/CATEGORY_FILTER/.test(code)) return t('errorCategoryFilter');
            if (/INPUT_TOO_LARGE/.test(code)) return t('errorFormSize');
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
            const payload = JSON.stringify(input);
            if (new TextEncoder().encode(payload).length > 131072) throw failure('INPUT_TOO_LARGE');
            const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), operation === 'categories' ? 90000 : 45000);
            try {
                const response = await fetch(config.endpoint + '&sub=' + encodeURIComponent(operation), {
                    method: 'POST', credentials: 'same-origin', redirect: 'follow', signal: controller.signal,
                    headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'},
                    body: new URLSearchParams({csrf: String(config.csrf || ''), sub: operation, data: payload})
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
        function setBusy(value) { state.busy = value; root.setAttribute('aria-busy', String(value || state.additionBusy)); renderControls(); }
        function perform(action) {
            return gate.run(async () => {
                setBusy(true); notice('');
                try { await action(); } catch (error) { notice(errorText(error), 'error', true); }
                finally { setBusy(false); }
            });
        }
        function adoptJob(result) {
            if (!result?.id || Number(result.source_id) !== Number(state.selected)) throw failure('SOURCE_CHANGED');
            state.serial++; stopPoll(); state.job = result; state.review = null; state.formOpen = false;
            const item = source(); if (item) item.job = result;
            pollDelay = 1500; render(); schedulePoll(500);
        }
        async function openAddition(job) {
            if (!addition || job?.operation !== 'preview' || job.state !== 'succeeded' || !job.plan?.token || addition.hasDraftFor(job)) return;
            await addition.openDraft(state.selected, job, pendingAddition?.source === Number(state.selected) ? pendingAddition.snapshot : null);
            if (addition.hasDraftFor(job)) pendingAddition = null;
        }
        addition = window.CatalogAddition.create({api, t, notice, lang, getSelectedTypes: () => state.formOpen ? selectedTypes() : contentTypes(source()?.content_types), onApply: adoptJob, onBusy: value => { state.additionBusy = value; root.setAttribute('aria-busy', String(state.busy || state.additionBusy)); renderSources(); renderControls(); }});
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
                    else if (result.state === 'succeeded') { notice(t(result.operation === 'preview' ? 'previewReady' : result.operation === 'sync' ? 'syncComplete' : 'importComplete'), 'success'); await openAddition(result); }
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
            if (additionSourceId !== (selected?.id ?? null)) {
                additionSourceId = selected?.id ?? null;
                addition.reset(selected?.addition_defaults || {}, selected?.addition_default_secret_fields || {});
            }
            state.loaded = true; render();
            if (active(state.job)) schedulePoll();
        }
        function selectSource(id) {
            if (state.busy || state.additionBusy) return;
            state.serial++; stopPoll(); state.selected = Number(id); state.job = currentJob(source()); state.review = null; state.formOpen = false; notice(''); render();
            additionSourceId = source()?.id ?? null; pendingAddition = null;
            addition.reset(source()?.addition_defaults || {}, source()?.addition_default_secret_fields || {});
            if (active(state.job)) schedulePoll(0);
            else void openAddition(state.job);
        }
        function scheduleLabel(item) {
            const schedule = syncSchedule(item.refresh_minutes);
            return schedule.automatic ? t('scheduleAutomatic', {interval: t('every' + schedule.minutes)}) : t('manual');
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
                const button = element('button', undefined, 'cm-source'); button.type = 'button'; button.setAttribute('aria-current', String(Number(item.id) === Number(state.selected))); button.disabled = state.busy || state.additionBusy;
                const symbol = element('span', undefined, 'cm-source-symbol'); symbol.append(icon('database-import'));
                const copy = element('span', undefined, 'cm-source-copy'); copy.append(element('strong', item.name || '—'), element('small', item.url || '—'));
                copy.firstChild.dir = 'auto'; copy.children[1].dir = 'ltr';
                const tag = element('span'); stateTag(tag, sourceLabel(item)); copy.append(tag, element('small', scheduleLabel(item), 'cm-source-schedule')); button.append(symbol, copy);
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
            const types = contentTypes(selected.content_types), filter = categoryFilter(selected.category_filter) || {live: [], movie: [], series: []};
            $('source-types').textContent = types.map(kind => t('kind_' + kind)).join(' · ');
            $('source-filter').textContent = types.map(kind => t('kind_' + kind) + ': ' + (filter[kind] === null ? t('categoriesAllShort') : t('categoriesSelectedCount', {count: number(filter[kind].length)}))).join(' · ');
            $('source-rules').textContent = t('rulesCount', {count: number(Array.isArray(selected.name_rules) ? selected.name_rules.length : 0)});
            $('source-schedule').textContent = scheduleLabel(selected);
            if (scheduleSourceId !== Number(selected.id) || !scheduleDirty) {
                const schedule = syncSchedule(selected.refresh_minutes);
                $('source-auto').checked = schedule.automatic; $('source-interval').value = String(schedule.minutes);
                scheduleSourceId = Number(selected.id); scheduleDirty = false;
            }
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
            for (const [key, label] of [['updated', 'itemsUpdated'], ['unchanged', 'itemsUnchanged']]) { if (!Object.prototype.hasOwnProperty.call(job.counts || {}, key)) continue; const entry = element('span', t(label)); entry.append(element('strong', number(job.counts[key]))); fragment.append(entry); }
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
        function selectedTypes() { return contentTypes([...form.querySelectorAll('[name="content_types[]"]:checked')].map(input => input.value)); }
        function invalidateRulePreview() { state.rulePreviewVersion++; $('rule-preview-result').hidden = true; renderFormSummary(); renderControls(); }
        function renderNameRules() {
            const fragment = document.createDocumentFragment();
            state.nameRules.forEach((rule, index) => {
                const row = element('div', undefined, 'cm-name-rule'); row.dataset.ruleIndex = String(index);
                const heading = element('div', undefined, 'cm-rule-heading'); heading.append(element('strong', t('rulesNumber', {count: number(index + 1)})));
                const actions = element('div', undefined, 'cm-rule-actions');
                for (const [action, symbol, label] of [['up', 'arrow-up', 'rulesMoveUp'], ['down', 'arrow-down', 'rulesMoveDown'], ['remove', 'trash', 'rulesRemove']]) {
                    const button = element('button', undefined, 'cm-icon-button'); button.type = 'button'; button.dataset['rule' + action[0].toUpperCase() + action.slice(1)] = String(index); button.setAttribute('aria-label', t(label)); button.title = t(label); button.append(icon(symbol));
                    button.addEventListener('click', () => {
                        if (state.busy) return;
                        if (action === 'remove') state.nameRules.splice(index, 1);
                        else { const next = index + (action === 'up' ? -1 : 1); if (next < 0 || next >= state.nameRules.length) return; [state.nameRules[index], state.nameRules[next]] = [state.nameRules[next], state.nameRules[index]]; }
                        invalidateRulePreview(); renderNameRules();
                    }); actions.append(button);
                }
                heading.append(actions); row.append(heading);
                const fields = element('div', undefined, 'cm-rule-fields');
                for (const key of ['find', 'replace']) {
                    const label = element('label', undefined, 'cm-field'), input = element('input', undefined, 'form-control');
                    label.append(element('span', t(key === 'find' ? 'rulesFind' : 'rulesReplace'))); input.type = 'text'; input.dir = 'auto'; input.maxLength = 256; input.value = rule[key]; input.required = key === 'find'; input.setAttribute('data-rule-' + key, ''); input.placeholder = t(key === 'find' ? 'rulesFindPlaceholder' : 'rulesReplacePlaceholder');
                    input.addEventListener('input', () => { rule[key] = input.value; invalidateRulePreview(); }); label.append(input); fields.append(label);
                }
                const label = element('label', undefined, 'cm-field'), select = element('select', undefined, 'form-select'); label.append(element('span', t('rulesScope'))); select.setAttribute('data-rule-scope', '');
                for (const kind of ['all', ...libraryKinds, 'episode']) { const option = element('option', t(kind === 'all' ? 'rulesScopeAll' : 'kind_' + kind)); option.value = kind; select.append(option); }
                select.value = rule.scope; select.addEventListener('change', () => { rule.scope = select.value; invalidateRulePreview(); }); label.append(select); fields.append(label); row.append(fields); fragment.append(row);
            });
            $('name-rules').replaceChildren(fragment); $('rules-empty').hidden = state.nameRules.length > 0; $('rules-count').textContent = t('rulesCount', {count: number(state.nameRules.length)}); renderControls();
        }
        function resetCategoryConnection() {
            const specific = form.querySelector('[name="category_scope"]:checked')?.value === 'specific';
            state.categoryFilter = specific ? {live: [], movie: [], series: []} : categoryFilter(); state.categoryOptions = null; state.categoryLoadedTypes = []; state.categorySearch = {}; state.categoryPages = {};
            $('category-reset').hidden = !specific; renderCategories(); renderFormSummary();
        }
        function renderCategoryRows(kind, section) {
            const all = state.categoryOptions?.[kind] || [], selected = state.categoryFilter[kind], query = String(state.categorySearch[kind] || '').toLocaleLowerCase(lang), filtered = all.filter(item => !query || String(item.name).toLocaleLowerCase(lang).includes(query));
            const pages = Math.max(1, Math.ceil(filtered.length / 50)), page = Math.min(pages - 1, amount(state.categoryPages[kind])); state.categoryPages[kind] = page;
            const start = page * 50, entries = filtered.slice(start, start + 50), list = section.querySelector('[data-category-list]'), focused = document.activeElement?.dataset?.categoryId;
            const fragment = document.createDocumentFragment();
            for (const item of entries) {
                const row = element('label', undefined, 'cm-category-row'), input = element('input'); input.type = 'checkbox'; input.dataset.categoryId = String(item.id); input.dataset.categoryKind = kind; input.checked = selected === null || selected.includes(String(item.id)); input.disabled = state.busy || (selected === null && all.length > 500);
                input.addEventListener('change', () => {
                    const next = new Set(state.categoryFilter[kind] === null ? all.map(item => String(item.id)) : state.categoryFilter[kind]); if (input.checked) next.add(String(item.id)); else next.delete(String(item.id));
                    if (next.size > 500) { input.checked = !input.checked; notice(t('categoriesLimit'), 'warning'); return; }
                    state.categoryFilter[kind] = [...next]; renderCategoryRows(kind, section); renderFormSummary();
                });
                const name = element('span', item.name || '—'); name.dir = 'auto'; row.append(input, name, element('small', number(item.position ?? all.indexOf(item) + 1))); fragment.append(row);
            }
            if (!entries.length) fragment.append(element('p', t('categoriesNoMatches'), 'cm-meta'));
            list.replaceChildren(fragment); section.querySelector('[data-category-count]').textContent = selected === null ? t('categoriesAllShort') : t('categoriesSelectedCount', {count: number(selected.length)});
            const available = new Set(all.map(item => String(item.id))), missing = selected === null ? 0 : selected.filter(id => !available.has(id)).length;
            section.querySelector('[data-category-note]').textContent = missing ? t('categoriesMissing', {count: number(missing)}) : selected === null && all.length > 500 ? t('categoriesClearFirst') : '';
            section.querySelector('[data-category-all]').checked = selected === null;
            section.querySelector('[data-category-page]').textContent = t('categoriesPage', {from: number(entries.length ? start + 1 : 0), to: number(start + entries.length), total: number(filtered.length)});
            for (const [selector, boundary] of [['[data-category-prev]', page === 0], ['[data-category-next]', page >= pages - 1]]) { const button = section.querySelector(selector); button.dataset.categoryBoundary = String(boundary); button.disabled = state.busy || boundary; }
            if (focused) for (const input of list.querySelectorAll('input')) if (input.dataset.categoryId === focused && !input.disabled) input.focus({preventScroll: true});
        }
        function renderCategories() {
            const specific = form.querySelector('[name="category_scope"]:checked')?.value === 'specific'; $('category-picker').hidden = !specific;
            const fragment = document.createDocumentFragment();
            for (const kind of selectedTypes()) {
                const section = element('section', undefined, 'cm-category-kind'); section.dataset.categoryKind = kind;
                const heading = element('div', undefined, 'cm-category-kind-heading'), count = element('span', undefined, 'cm-tag cm-tag-muted'); count.dataset.categoryCount = ''; heading.append(element('h4', t('kind_' + kind)), count); section.append(heading);
                if (!state.categoryOptions || !state.categoryLoadedTypes?.includes(kind)) { section.append(element('p', t('categoriesNotLoaded'), 'cm-meta')); count.textContent = state.categoryFilter[kind] === null ? t('categoriesAllShort') : t('categoriesSelectedCount', {count: number(state.categoryFilter[kind].length)}); fragment.append(section); continue; }
                const tools = element('div', undefined, 'cm-category-tools'), allLabel = element('label'), all = element('input'); all.type = 'checkbox'; all.dataset.categoryAll = kind; all.checked = state.categoryFilter[kind] === null; allLabel.append(all, element('span', t('categoriesSelectAll'))); all.addEventListener('change', () => { state.categoryFilter[kind] = all.checked ? null : []; renderCategoryRows(kind, section); renderFormSummary(); });
                const clear = element('button', t('categoriesClear'), 'cm-link'); clear.type = 'button'; clear.dataset.categoryClear = kind; clear.addEventListener('click', () => { state.categoryFilter[kind] = []; renderCategoryRows(kind, section); renderFormSummary(); }); tools.append(allLabel, clear); section.append(tools);
                const search = element('input', undefined, 'form-control cm-category-search'); search.type = 'search'; search.dataset.categorySearch = kind; search.value = state.categorySearch[kind] || ''; search.placeholder = t('categoriesSearch'); search.setAttribute('aria-label', t('categoriesSearchKind', {kind: t('kind_' + kind)})); search.addEventListener('input', () => { state.categorySearch[kind] = search.value; state.categoryPages[kind] = 0; renderCategoryRows(kind, section); }); section.append(search);
                const list = element('div', undefined, 'cm-category-list'); list.dataset.categoryList = ''; section.append(list);
                const note = element('p', undefined, 'cm-meta cm-category-note'); note.dataset.categoryNote = ''; section.append(note);
                const pagination = element('div', undefined, 'cm-category-pagination'), page = element('span', undefined, 'cm-meta'); page.dataset.categoryPage = ''; pagination.append(page);
                for (const [action, label] of [['prev', 'reviewPrevious'], ['next', 'reviewNext']]) { const button = element('button', t(label), 'cm-link'); button.type = 'button'; button.dataset['category' + action[0].toUpperCase() + action.slice(1)] = ''; button.addEventListener('click', () => { state.categoryPages[kind] = amount(state.categoryPages[kind]) + (action === 'prev' ? -1 : 1); renderCategoryRows(kind, section); }); pagination.append(button); } section.append(pagination); fragment.append(section); renderCategoryRows(kind, section);
            }
            $('category-groups').replaceChildren(fragment); renderControls();
        }
        function renderFormSummary() {
            const types = selectedTypes(), fragment = document.createDocumentFragment();
            if (hasEffectiveContent(types, state.categoryFilter)) $('category-reset').hidden = true;
            if (!types.length) fragment.append(element('li', t('errorContentTypes')));
            for (const kind of types) fragment.append(element('li', t('kind_' + kind) + ': ' + (state.categoryFilter[kind] === null ? t('categoriesAllShort') : t('categoriesSelectedCount', {count: number(state.categoryFilter[kind].length)}))));
            fragment.append(element('li', state.nameRules.length ? t('rulesCount', {count: number(state.nameRules.length)}) : t('rulesUnchanged'))); $('copy-summary').replaceChildren(fragment); renderControls();
        }
        function renderControls() {
            const selected = source(), working = active(state.job), busy = state.busy || state.additionBusy;
            for (const input of form.querySelectorAll('input,select,button')) input.disabled = busy;
            form.elements.refresh_minutes.disabled = busy || !form.elements.automatic_sync.checked;
            $('source-auto').disabled = busy || !selected;
            $('source-interval').disabled = busy || !selected || !$('source-auto').checked;
            $('save-schedule').disabled = busy || !selected || !scheduleDirty;
            const effective = hasEffectiveContent(selectedTypes(), state.categoryFilter);
            $('connect-copy').disabled = busy || !effective;
            form.querySelector('button[value="preview"]').disabled = busy || !effective;
            $('rule-add').disabled = busy || state.nameRules.length >= 25;
            $('rule-preview').disabled = busy || !String($('rule-sample').value).trim() || normalizeNameRules(state.nameRules) === null;
            for (const button of $('name-rules').querySelectorAll('[data-rule-up]')) button.disabled = busy || Number(button.dataset.ruleUp) === 0;
            for (const button of $('name-rules').querySelectorAll('[data-rule-down]')) button.disabled = busy || Number(button.dataset.ruleDown) >= state.nameRules.length - 1;
            $('load-categories').disabled = busy || !selectedTypes().length;
            for (const input of $('category-groups').querySelectorAll('[data-category-id]')) if (state.categoryFilter[input.dataset.categoryKind] === null && (state.categoryOptions?.[input.dataset.categoryKind]?.length || 0) > 500) input.disabled = true;
            for (const button of $('category-groups').querySelectorAll('[data-category-boundary]')) button.disabled = busy || button.dataset.categoryBoundary === 'true';
            $('load-categories').classList.toggle('cm-button-loading', state.categoryLoading === true);
            $('new').disabled = busy; $('reload').disabled = busy; $('cancel-edit').disabled = busy;
            $('sync').disabled = busy || working || !selected;
            $('analyze').disabled = busy || working || !selected;
            $('edit').disabled = busy || working || !selected;
            $('start').disabled = busy || working || !planFor(selected, state.job);
            for (const button of $('sources').querySelectorAll('button')) button.disabled = busy;
            const model = state.review, page = model?.page, reviewBusy = busy || state.reviewLoading;
            $('review-refresh').disabled = reviewBusy || !awaitingReview(state.job);
            $('review-all').disabled = reviewBusy || !page || !amount(page.pending) || !awaitingReview(state.job);
            $('review-prev').disabled = reviewBusy || !page || model.dirty() || amount(page.offset) === 0;
            $('review-next').disabled = reviewBusy || !page || model.dirty() || amount(page.offset) + page.items.length >= amount(page.total);
            for (const input of $('review-rows').querySelectorAll('input')) { const item = page?.items.find(item => reviewKey(item) === input.dataset.reviewKey); input.disabled = busy || (state.reviewLoading && !state.reviewQuiet) || item?.status !== 'pending'; }
            addition?.refreshLock(busy);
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
            const schedule = syncSchedule(item?.refresh_minutes); form.elements.automatic_sync.checked = schedule.automatic; form.elements.refresh_minutes.value = String(schedule.minutes);
            state.nameRules = normalizeNameRules(item?.name_rules) || []; state.categoryFilter = categoryFilter(item?.category_filter) || {live: [], movie: [], series: []}; state.categoryOptions = null; state.categoryLoadedTypes = []; state.categorySearch = {}; state.categoryPages = {};
            addition.reset(item?.addition_defaults || {}, item?.addition_default_secret_fields || {}); additionSourceId = item?.id ?? null; pendingAddition = null;
            for (const input of form.querySelectorAll('[name="content_types[]"]')) input.checked = contentTypes(item?.content_types).includes(input.value);
            form.querySelector('[name="category_scope"][value="' + (libraryKinds.some(kind => state.categoryFilter[kind] !== null) ? 'specific' : 'all') + '"]').checked = true;
            $('category-reset').hidden = true; $('rules-panel').open = state.nameRules.length > 0; invalidateRulePreview(); renderNameRules(); renderCategories(); renderFormSummary();
            $('username-help').textContent = t(item ? 'usernameKeep' : 'credentialsHelp'); $('password-help').textContent = t(item ? 'passwordKeep' : 'passwordHelp');
            $('connect-title').textContent = t(item ? 'editSource' : 'newSource'); state.formOpen = true; render(); form.elements.name.focus({preventScroll: true});
            $('connect').scrollIntoView({behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'nearest'});
        }
        async function queue(operation, input) {
            const result = await api(operation, input);
            if (!result || !result.id || Number(result.source_id) !== Number(state.selected)) throw failure('SOURCE_CHANGED');
            adoptJob(result); return result;
        }
        form.elements.automatic_sync.addEventListener('change', () => { renderControls(); });
        form.addEventListener('submit', event => {
            event.preventDefault(); if (!form.reportValidity()) return;
            const operation = 'preview';
            // FormData excludes disabled controls; capture the fields before the action gate locks them.
            const values = new FormData(form);
            const types = selectedTypes(), filters = categoryFilter(state.categoryFilter), rules = normalizeNameRules(state.nameRules);
            if (!types.length) { notice(t('errorContentTypes'), 'error', true); return; }
            if (!hasEffectiveContent(types, filters)) { notice(t('errorCategoryFilter'), 'error', true); return; }
            if (rules === null) { notice(t('errorRules'), 'error', true); return; }
            let additionSnapshot;
            try { additionSnapshot = addition.snapshot(); } catch { notice(t('additionInvalidOptions'), 'error', true); return; }
            perform(async () => {
                const input = {name: String(values.get('name') || '').trim(), url: String(values.get('url') || '').trim(), username: String(values.get('username') || ''), password: String(values.get('password') || ''), refresh_minutes: values.has('automatic_sync') ? Number(values.get('refresh_minutes')) : 0, enabled: true, name_rules: rules, content_types: types, category_filter: filters};
                if (values.get('id')) input.id = Number(values.get('id'));
                const saved = await api('save', input);
                // Successful save is the final point at which typed credentials are needed here.
                form.elements.password.value = ''; form.elements.username.value = ''; input.password = ''; input.username = '';
                if (!saved || !Number.isInteger(Number(saved.id)) || Number(saved.id) <= 0) throw failure('RESPONSE_INVALID');
                const index = state.sources.findIndex(item => Number(item.id) === Number(saved.id));
                if (index < 0) state.sources.push(saved); else state.sources[index] = saved;
                state.selected = Number(saved.id); state.job = currentJob(saved); state.loaded = true;
                additionSourceId = saved.id; pendingAddition = {source: Number(saved.id), snapshot: additionSnapshot};
                await queue(operation, {id: state.selected}); notice(t('sourceSaved'), 'success');
            });
        });
        form.addEventListener('keydown', event => {
            if (event.key !== 'Enter' || event.isComposing) return;
            if (event.target === $('rule-sample')) { event.preventDefault(); if (!$('rule-preview').disabled) $('rule-preview').click(); return; }
            if (event.target.closest('#cm-defaults-panel') && !['TEXTAREA', 'BUTTON'].includes(event.target.tagName)) { event.preventDefault(); return; }
            if (event.target.matches('[data-category-search],[data-rule-find],[data-rule-replace],[type="checkbox"],[type="radio"]')) event.preventDefault();
        });
        $('new').addEventListener('click', () => openForm());
        for (const input of form.querySelectorAll('[name="content_types[]"]')) input.addEventListener('change', () => { renderCategories(); renderFormSummary(); });
        for (const input of form.querySelectorAll('[name="category_scope"]')) input.addEventListener('change', () => { if (input.checked && input.value === 'all') state.categoryFilter = categoryFilter(); renderCategories(); renderFormSummary(); });
        for (const name of ['url', 'username', 'password']) form.elements[name].addEventListener('input', resetCategoryConnection);
        $('rule-add').addEventListener('click', () => { if (state.busy || state.nameRules.length >= 25) return; state.nameRules.push({find: '', replace: '', scope: 'all'}); $('rules-panel').open = true; invalidateRulePreview(); renderNameRules(); $('name-rules').querySelector('.cm-name-rule:last-child [data-rule-find]')?.focus({preventScroll: true}); });
        $('rule-sample').addEventListener('input', invalidateRulePreview); $('rule-sample-kind').addEventListener('change', invalidateRulePreview);
        $('rule-preview').addEventListener('click', () => {
            const rules = normalizeNameRules(state.nameRules), name = $('rule-sample').value, kind = $('rule-sample-kind').value, revision = state.rulePreviewVersion;
            if (rules === null) { notice(t('errorRules'), 'error', true); return; }
            if (!name.trim() || Array.from(name).length > 255) { notice(t('errorRulesSample'), 'error', true); return; }
            perform(async () => { const result = await api('name_preview', {rules, items: [{kind, name}]}); if (revision !== state.rulePreviewVersion) return; const item = result?.items?.[0]; if (!item || typeof item.original !== 'string' || typeof item.name !== 'string') throw failure('NAME_PREVIEW_INVALID'); $('rule-preview-original').textContent = item.original; $('rule-preview-name').textContent = item.name; $('rule-preview-result').hidden = false; });
        });
        $('load-categories').addEventListener('click', () => {
            if (!selectedTypes().length) { notice(t('errorContentTypes'), 'error', true); return; }
            if (!['url', 'username', 'password'].every(name => form.elements[name].reportValidity())) return;
            const values = new FormData(form), types = selectedTypes(), input = {id: Number(values.get('id') || 0), url: String(values.get('url') || '').trim(), username: String(values.get('username') || ''), password: String(values.get('password') || ''), content_types: types};
            perform(async () => { state.categoryLoading = true; renderControls(); try { const result = await api('categories', input); if (!result?.categories || typeof result.categories !== 'object') throw failure('SOURCE_FORMAT'); state.categoryOptions = {}; for (const kind of types) state.categoryOptions[kind] = (Array.isArray(result.categories[kind]) ? result.categories[kind] : []).map(item => ({id: String(item.id), name: String(item.name || ''), position: item.position})); state.categoryLoadedTypes = types; state.categoryPages = {}; renderCategories(); renderFormSummary(); } finally { input.username = ''; input.password = ''; state.categoryLoading = false; renderControls(); } });
        });
        for (const control of [$('source-auto'), $('source-interval')]) control.addEventListener('change', () => { scheduleDirty = true; renderControls(); });
        $('schedule-form').addEventListener('submit', event => {
            event.preventDefault(); if (!source() || state.busy || state.additionBusy || !scheduleDirty) return;
            const input = {id: state.selected, refresh_minutes: $('source-auto').checked ? Number($('source-interval').value) : 0};
            perform(async () => {
                const saved = await api('schedule', input);
                if (!saved || Number(saved.id) !== Number(input.id)) throw failure('RESPONSE_INVALID');
                const index = state.sources.findIndex(item => Number(item.id) === Number(saved.id));
                if (index < 0) throw failure('SOURCE_CHANGED');
                state.sources[index] = saved; scheduleDirty = false; render(); notice(t('scheduleSaved'), 'success');
            });
        });
        $('edit').addEventListener('click', () => { const selected = source(); if (selected && !active(state.job)) openForm(selected); });
        $('cancel-edit').addEventListener('click', () => { if (!state.busy) { form.elements.password.value = ''; form.elements.username.value = ''; state.formOpen = false; render(); } });
        $('reload').addEventListener('click', () => perform(async () => { await overview(); if (active(state.job)) schedulePoll(0); }));
        $('sync').addEventListener('click', () => { if (source() && !active(state.job)) perform(() => queue('sync', {id: state.selected})); });
        $('analyze').addEventListener('click', () => { if (source() && !active(state.job)) perform(() => queue('preview', {id: state.selected})); });
        $('start').addEventListener('click', () => { if (planFor(source(), state.job) && !active(state.job)) perform(() => openAddition(state.job)); });
        $('review-refresh').addEventListener('click', () => { if (!state.busy) void loadReview(state.review?.page?.offset || 0); });
        $('review-prev').addEventListener('click', () => { const model = reviewModel(); if (model?.page && !model.dirty()) void loadReview(Math.max(0, amount(model.page.offset) - 10)); });
        $('review-next').addEventListener('click', () => { const model = reviewModel(); if (model?.page && !model.dirty()) void loadReview(amount(model.page.offset) + 10); });
        $('review-all').addEventListener('click', () => approveCategories(true));
        document.addEventListener('visibilitychange', () => { if (!document.hidden && active(state.job)) schedulePoll(0); });
        window.addEventListener('pagehide', () => { destroyed = true; stopPoll(); });
        window.addEventListener('pageshow', event => { if (event.persisted) { destroyed = false; if (active(state.job)) schedulePoll(0); } });
        renderNameRules(); renderCategories(); renderFormSummary(); perform(async () => { await addition.load(); await overview(); await openAddition(state.job); });
    });
})();
