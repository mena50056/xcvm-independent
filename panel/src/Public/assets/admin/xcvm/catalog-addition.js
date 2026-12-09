/* Local library settings. Provider URLs and stored secrets never enter this editor. */
(function () {
    'use strict';
    const kinds = ['live', 'movie', 'series', 'episode'];
    const own = (object, key) => Object.prototype.hasOwnProperty.call(object || {}, key);
    const clone = value => JSON.parse(JSON.stringify(value));
    const plain = value => !!value && typeof value === 'object' && !Array.isArray(value);
    const emptyDefaults = () => Object.fromEntries(kinds.map(kind => [kind, {}]));
    function effective(defaults, item, fields = []) {
        const result = Object.assign({}, clone(defaults || {}), clone(item || {}));
        if (own(item, 'mode')) for (const field of fields) if (field.modes && !field.modes.includes(item.mode) && !own(item, field.key)) delete result[field.key];
        for (const route of ['category', 'bouquet']) if (own(item, route + '_mode') && item[route + '_mode'] === 'source' && !own(item, route + '_ids')) delete result[route + '_ids'];
        return result;
    }
    function selectionPatch(item, included) {
        const model = new ProfileModel(item.settings, item.secret_fields);
        model.set('include', !!included);
        return {kind: item.kind, id: String(item.id), ...model.payload()};
    }
    function selectionChunks(items) {
        const chunks = []; let chunk = [];
        const size = value => { const text = JSON.stringify(value); return typeof TextEncoder === 'function' ? new TextEncoder().encode(text).length : text.length * 3; };
        for (const item of items) {
            if (chunk.length && (chunk.length >= 50 || size([...chunk, item]) > 120000)) { chunks.push(chunk); chunk = []; }
            chunk.push(item);
        }
        if (chunk.length) chunks.push(chunk);
        return chunks;
    }
    const neutral = value => value === false || value === 0 || value === '' || (Array.isArray(value) && !value.length);
    const secretKeys = value => Array.isArray(value) ? value : Object.keys(value || {}).filter(key => value[key]);

    class ProfileModel {
        constructor(profile = {}, secrets = []) {
            this.values = plain(profile) ? clone(profile) : {};
            this.savedSecrets = new Set(secretKeys(secrets));
            for (const key of this.savedSecrets) if (!own(this.values, key)) this.values[key] = '';
            this.clears = new Set();
            this.changed = false;
        }
        has(key) { return own(this.values, key); }
        set(key, value) { this.values[key] = clone(value); this.clears.delete(key); this.changed = true; }
        inherit(key) { delete this.values[key]; this.savedSecrets.delete(key); this.clears.delete(key); this.changed = true; }
        clear(key, value = '') { this.values[key] = value; this.savedSecrets.delete(key); this.clears.add(key); this.changed = true; }
        payload() { return {settings: clone(this.values), clear_secrets: [...this.clears]}; }
    }

    function normalizeValue(field, value) {
        const invalid = () => { const error = new Error('Invalid addition setting'); error.field = field.key; throw error; };
        switch (field.type) {
            case 'boolean': if (typeof value !== 'boolean') invalid(); return value;
            case 'integer': case 'number': {
                if (value === '' || !['number', 'string'].includes(typeof value) || !Number.isFinite(Number(value))) invalid();
                if (typeof value === 'string' && !(field.type === 'integer' ? /^-?(?:0|[1-9][0-9]{0,10})$/ : /^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/).test(value)) invalid();
                const number = Number(value);
                if ((field.type === 'integer' && !Number.isInteger(number)) || number < field.min || number > field.max) invalid();
                return number;
            }
            case 'enum': if (!field.options?.includes(value)) invalid(); return value;
            case 'string': case 'text':
                if (typeof value !== 'string' || Array.from(value).length > field.max || /[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/u.test(value) || /[\uD800-\uDFFF]/u.test(Array.from(value).filter(char => char.length === 1).join('')) || (field.type === 'string' && /[\r\n\t]/.test(value))) invalid();
                if (field.key === 'name' && !value.trim()) invalid();
                if (field.key === 'movie_subtitles' && value !== '' && !/^s:[1-9][0-9]{0,9}:\/[^\u0000-\u001f\u007f]*$/.test(value)) invalid();
                return value;
            case 'ids': {
                if (!Array.isArray(value) || value.length > field.max || value.some(id => !Number.isInteger(id) || id < 1 || id > 2147483647) || new Set(value).size !== value.length) invalid();
                return [...value];
            }
            case 'servers': {
                if (!Array.isArray(value) || value.length > field.max) invalid();
                const nodes = new Map();
                for (const node of value) {
                    if (!plain(node) || Object.keys(node).some(key => !['id', 'parent_id', 'on_demand'].includes(key)) || !Number.isInteger(node.id) || node.id < 1 || node.id > 2147483647 || !Number.isInteger(node.parent_id) || node.parent_id < 0 || node.parent_id > 2147483647 || typeof node.on_demand !== 'boolean' || nodes.has(node.id)) invalid();
                    nodes.set(node.id, node);
                }
                for (const node of nodes.values()) { const seen = new Set([node.id]); let parent = node.parent_id; while (parent) { if (!nodes.has(parent) || seen.has(parent)) invalid(); seen.add(parent); parent = nodes.get(parent).parent_id; } }
                return clone(value);
            }
            case 'restart':
                if (Array.isArray(value) && !value.length) return [];
                if (!plain(value) || Object.keys(value).some(key => !['days', 'at'].includes(key)) || !Array.isArray(value.days) || value.days.length > 7 || value.days.some(day => !['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'].includes(day)) || new Set(value.days).size !== value.days.length || typeof value.at !== 'string' || !/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/.test(value.at)) invalid();
                return clone(value);
            case 'push':
                if (Array.isArray(value) && !value.length) return [];
                if (!plain(value) || Object.keys(value).length > 100) invalid();
                for (const [id, urls] of Object.entries(value)) if (!/^[1-9][0-9]*$/.test(id) || Number(id) > 2147483647 || !Array.isArray(urls) || urls.length > 20 || urls.some(url => typeof url !== 'string' || !/^rtmps?:\/\/[^\s]+$/i.test(url) || Array.from(url).length > 4096)) invalid();
                return clone(value);
            default: invalid();
        }
    }

    window.CatalogAdditionUI = {ProfileModel, normalizeValue, effective, emptyDefaults, selectionPatch, selectionChunks};
    window.CatalogAddition = {create};

    function create(config) {
        const $ = id => document.getElementById('cm-' + id);
        const t = config.t;
        const node = (tag, text, cls) => { const result = document.createElement(tag); if (text !== undefined) result.textContent = String(text); if (cls) result.className = cls; return result; };
        const button = (text, action, cls = 'btn btn-outline-secondary btn-sm') => { const result = node('button', text, cls); result.type = 'button'; result.disabled = state.pending || state.externalBusy; result.addEventListener('click', action); return result; };
        const option = (value, text) => { const result = node('option', text); result.value = String(value); return result; };
        const fieldLabel = field => t('additionField_' + (field.labelKey || field.key));
        const list = value => Array.isArray(value) ? value : plain(value) ? Object.entries(value).map(([id, row]) => plain(row) ? {id, ...row} : {id, name: String(row)}) : [];
        const label = row => String(row.name ?? row.server_name ?? row.profile_name ?? row.category_name ?? row.bouquet_name ?? row.epg_name ?? row.title ?? ('#' + row.id));
        const state = {choices: null, choicesPromise: null, kind: 'live', models: {}, editors: {}, defaultsDirty: false, draft: null, draftJob: null, pending: false, externalBusy: false, serial: 0, page: null, itemKind: 'live', item: null, itemEditor: null, closed: false, selection: null};
        const defaultsHome = $('defaults-panel').parentNode, defaultsAnchor = document.createComment('library defaults');
        defaultsHome.insertBefore(defaultsAnchor, $('defaults-panel'));
        let searchTimer;

        function errorText(error) {
            const code = String(error?.code || '');
            if (/ADDITION_EMPTY/.test(code)) return t('additionEmptySelection');
            if (/BUSY|RUNNING|LOCKED/.test(code)) return t('additionBusy');
            if (/STALE|VERSION|REVISION|DRAFT|TOKEN/.test(code)) return t('additionStale');
            if (/SERVER_REQUIRED/.test(code)) return t('additionServerRequired');
            if (/VOD_MAIN/.test(code)) return t('additionVodMainHelp');
            if (/SERVER|REFERENCE/.test(code)) return t('additionReferenceError');
            if (/INCOMPATIBLE/.test(code)) return t('additionModeError');
            if (/SESSION|CSRF|FORBIDDEN|PERMISSION/.test(code)) return t('errorSession');
            if (/LIMIT|LARGE|SIZE/.test(code)) return t('errorFormSize');
            return t('additionError');
        }
        function renderLock() {
            const value = state.pending || state.externalBusy;
            for (const target of [$('addition-review'), $('defaults-panel'), $('item-editor')]) {
                if (!target) continue;
                target.setAttribute('aria-busy', String(value));
                for (const control of target.querySelectorAll('button,input,select,textarea')) control.disabled = value || control.dataset.additionLocked === 'true';
            }
            for (const editor of Object.values(state.editors)) editor.restrict(value);
            state.itemEditor?.restrict(value);
            $('items-prev').disabled = value || !state.page || !state.page.offset;
            $('items-next').disabled = value || !state.page || state.page.offset + state.page.limit >= state.page.total;
            $('start-copy').disabled = value || !state.draft || state.selection?.included === 0;
            $('include-page').disabled = value || !state.page?.items?.some(item => !item.included && !item.parent_excluded);
            $('exclude-page').disabled = value || !state.page?.items?.some(item => item.included);
        }
        function busy(value) { state.pending = value; renderLock(); config.onBusy?.(value); }
        async function perform(action) {
            if (state.pending) return;
            busy(true);
            try { return await action(); } catch (error) {
                if ($('item-editor').open) { $('item-notice').hidden = false; $('item-notice').textContent = errorText(error); $('item-notice').focus({preventScroll: true}); }
                else config.notice(errorText(error), 'error', true);
                return null;
            }
            finally { busy(false); }
        }
        async function choices() {
            if (state.choices) return state.choices;
            if (!state.choicesPromise) state.choicesPromise = config.api('addition_choices').then(value => {
                if (!plain(value?.schema?.kinds)) throw new Error('Invalid addition schema');
                state.choices = value; renderDefaults(); return value;
            }).catch(error => { state.choicesPromise = null; throw error; });
            return state.choicesPromise;
        }
        function definitions(kind, item) { return (state.choices?.schema?.kinds?.[kind]?.fields || []).filter(field => item || !field.item_only); }
        function itemsFor(field, kind) {
            if (field.key === 'category_ids') return list(state.choices.categories?.[kind === 'episode' ? 'series' : kind]);
            if (field.key === 'bouquet_ids') return list(state.choices.bouquets);
            if (field.key === 'adaptive_link') return list(state.choices.streams);
            return [];
        }
        function fallback(field, defaults) {
            if (own(defaults, field.key)) return defaults[field.key];
            if (own(field, 'default')) return field.default;
            if (['ids', 'servers', 'restart', 'push'].includes(field.type)) return [];
            if (field.type === 'boolean') return false;
            if (['integer', 'number'].includes(field.type)) return Math.max(0, Number(field.min || 0));
            return '';
        }
        function format(field, value, configured = false) {
            if (field.secret) return t(configured || (value != null && value !== '' && !neutral(value)) ? 'additionSecretSaved' : 'additionNotSet');
            if (value === undefined || value === null || value === '') return t('additionNotSet');
            if (typeof value === 'boolean') return t(value ? 'additionOn' : 'additionOff');
            if (field.key === 'mode') return t('additionMode_' + value);
            if (field.type === 'enum' && ['source', 'append', 'replace'].includes(value)) return t('additionRoute_' + value);
            if (field.type === 'servers') return value.length ? value.map(server => label(list(state.choices.servers).find(row => Number(row.id) === server.id) || {id: server.id})).join(', ') : t('additionNotSet');
            if (field.type === 'ids') return value.length ? t('additionSelectedCount', {count: value.length}) : t('additionNotSet');
            if (field.type === 'restart') return Array.isArray(value) ? t('additionOff') : value.days.map(day => t('additionDay_' + day)).join(', ') + ' · ' + value.at;
            if (field.key === 'movie_subtitles') { const parts = /^s:([0-9]+):(\/.*)$/.exec(value); if (parts) return label(list(state.choices.servers).find(row => Number(row.id) === Number(parts[1])) || {id: parts[1]}) + ' · ' + parts[2]; }
            return String(value);
        }

        function choicePicker(container, field, values, rows, changed) {
            const selected = new Set((Array.isArray(values) ? values : []).map(Number));
            let page = 0;
            const search = node('input', undefined, 'form-control'); search.type = 'search'; search.placeholder = t('additionSearchChoices'); search.setAttribute('aria-label', t('additionSearchChoices'));
            const choicesBox = node('div', undefined, 'cm-option-choices'); const footer = node('div', undefined, 'cm-option-pagination');
            const status = node('span', undefined, 'cm-meta');
            const previous = button(t('reviewPrevious'), () => { page--; render(); }); const next = button(t('reviewNext'), () => { page++; render(); });
            function render() {
                const filtered = rows.filter(row => label(row).toLocaleLowerCase(config.lang).includes(search.value.toLocaleLowerCase(config.lang)));
                page = Math.max(0, Math.min(page, Math.max(0, Math.ceil(filtered.length / 50) - 1)));
                choicesBox.replaceChildren();
                for (const row of filtered.slice(page * 50, page * 50 + 50)) {
                    const entry = node('label', undefined, 'cm-option-check'); const input = node('input'); input.type = 'checkbox'; input.checked = selected.has(Number(row.id)); input.dataset.choiceId = String(row.id); input.dataset.modeDisabled = String(!!row.disabled && !input.checked); input.disabled = input.dataset.modeDisabled === 'true';
                    input.addEventListener('change', () => { if (input.checked && selected.size >= (field.max || 500)) { input.checked = false; config.notice(t('errorLimit'), 'warning'); return; } input.checked ? selected.add(Number(row.id)) : selected.delete(Number(row.id)); changed([...selected]); render(); });
                    entry.append(input, node('span', label(row))); choicesBox.append(entry);
                }
                previous.disabled = !page; next.disabled = (page + 1) * 50 >= filtered.length;
                status.textContent = t('additionSelectedCount', {count: selected.size}) + ' · ' + t('additionChoicePage', {page: page + 1, total: Math.max(1, Math.ceil(filtered.length / 50))});
            }
            search.addEventListener('input', () => { page = 0; render(); }); footer.append(status, previous, next);
            container.append(search, choicesBox, footer);
            if (!rows.length) {
                const add = node('input', undefined, 'form-control'); add.type = 'number'; add.min = '1'; add.max = '2147483647'; add.placeholder = t('additionEnterId');
                const chips = node('div', undefined, 'cm-option-chips');
                function renderChips() { chips.replaceChildren(); for (const id of selected) chips.append(button('#' + id + ' ×', () => { selected.delete(id); changed([...selected]); renderChips(); render(); })); }
                container.append(add, button(t('additionAddId'), () => { const id = Number(add.value); if (Number.isInteger(id) && id > 0 && id <= 2147483647 && selected.size < (field.max || 500)) { selected.add(id); add.value = ''; changed([...selected]); renderChips(); render(); } }), chips); renderChips();
            }
            render(); return () => [...selected];
        }

        function editor(container, kind, model, defaults = {}, item = false, onChange = () => {}) {
            const records = new Map(); container.replaceChildren();
            const fields = definitions(kind, item);
            function value(field) { return model.has(field.key) ? model.values[field.key] : item && field.key === 'name' ? state.item?.name || '' : fallback(field, defaults); }
            function changed(field, next) {
                model.set(field.key, next);
                if (field.key === 'mode') {
                    for (const other of fields) if (other.modes && !other.modes.includes(next) && model.has(other.key)) model.inherit(other.key);
                    renderAgain();
                } else if ((field.key === 'category_mode' || field.key === 'bouquet_mode') && next === 'source') {
                    model.inherit(field.key.replace('_mode', '_ids')); renderAgain();
                } else restrict();
                onChange();
            }
            function selectChoices(field) {
                if (field.key === 'transcode_profile_id') return list(state.choices.transcode_profiles);
                if (field.key === 'epg_id') return list(state.choices.epg);
                if (['tv_archive_server_id', 'vframes_server_id'].includes(field.key)) return list(state.choices.servers);
                return null;
            }
            function makeControl(field, body, initial) {
                if (field.key === 'movie_subtitles') {
                    const parts = /^s:([0-9]+):(\/.*)$/.exec(String(initial || ''));
                    const serverLabel = node('label', undefined, 'cm-field'), pathLabel = node('label', undefined, 'cm-field');
                    serverLabel.append(node('span', t('additionSubtitleServer'))); pathLabel.append(node('span', t('additionSubtitlePath')));
                    const server = node('select', undefined, 'form-select'); server.append(option('', t('additionChooseServer')));
                    for (const row of list(state.choices.servers)) if (Number(row.enabled ?? 1) === 1 && Number(row.server_type || 0) === 0) server.append(option(row.id, label(row)));
                    server.value = parts?.[1] || '';
                    const path = node('input', undefined, 'form-control'); path.type = 'text'; path.dir = 'ltr'; path.maxLength = 4096; path.placeholder = '/subtitles/movie.srt'; path.value = parts?.[2] || '';
                    const read = () => path.value ? 's:' + server.value + ':' + path.value : '';
                    server.addEventListener('change', () => changed(field, read())); path.addEventListener('input', () => changed(field, read()));
                    serverLabel.append(server); pathLabel.append(path); body.append(serverLabel, pathLabel, node('p', t('additionSubtitleHelp'), 'cm-meta')); return read;
                }
                if (field.type === 'ids') return choicePicker(body, field, initial, itemsFor(field, kind), next => changed(field, next));
                if (field.type === 'servers') {
                    let selected = Array.isArray(initial) ? clone(initial) : [];
                    const picker = node('div'), assignments = node('div', undefined, 'cm-server-assignments'); body.append(picker, assignments);
                    const mode = model.values.mode ?? defaults.mode ?? 'direct';
                    const available = list(state.choices.servers);
                    for (const server of selected) if (!available.some(row => Number(row.id) === server.id)) available.push({id: server.id, name: '#' + server.id, enabled: 0});
                    const eligible = available.map(row => ({...row, disabled: Number(row.enabled ?? 1) !== 1 || Number(row.server_type || 0) !== 0 || !!Number(row.timeshift_only || 0) || (!!field.protected_main_only && mode === 'protected' && !Number(row.is_main || 0))}));
                    if (field.protected_main_only && mode === 'protected') body.prepend(node('p', t('additionVodMainHelp'), 'cm-meta'));
                    function draw() {
                        assignments.replaceChildren();
                        const mode = model.values.mode ?? defaults.mode ?? 'direct';
                        for (const server of selected) {
                            const row = node('div', undefined, 'cm-server-assignment'); row.append(node('strong', label(eligible.find(entry => Number(entry.id) === server.id) || {id: server.id})));
                            const parentLabel = node('label', undefined, 'cm-field'); parentLabel.append(node('span', t('additionServerParent')));
                            const parent = node('select', undefined, 'form-select'); parent.append(option(0, t('additionSourceRoot')));
                            for (const other of selected) if (other.id !== server.id && (mode === 'relay' || other.id === server.parent_id)) parent.append(option(other.id, label(eligible.find(entry => Number(entry.id) === other.id) || {id: other.id})));
                            parent.value = String(server.parent_id); parent.addEventListener('change', () => { server.parent_id = Number(parent.value); changed(field, selected); }); parentLabel.append(parent); row.append(parentLabel);
                            if (kind === 'live') { const demandLabel = node('label', undefined, 'cm-option-check'); const demand = node('input'); demand.type = 'checkbox'; demand.checked = server.on_demand; demand.dataset.modeDisabled = String(mode === 'protected' && !server.on_demand); demand.disabled = demand.dataset.modeDisabled === 'true'; demand.addEventListener('change', () => { server.on_demand = demand.checked; changed(field, selected); draw(); }); demandLabel.append(demand, node('span', t('additionOnDemand'))); row.append(demandLabel); }
                            assignments.append(row);
                        }
                    }
                    choicePicker(picker, {max: 100}, selected.map(row => row.id), eligible, ids => { selected = ids.map(id => selected.find(row => row.id === id) || {id, parent_id: 0, on_demand: false}); changed(field, selected); draw(); }); draw();
                    return () => clone(selected);
                }
                if (field.type === 'restart') {
                    const days = new Set(Array.isArray(initial?.days) ? initial.days : []); const dayBox = node('div', undefined, 'cm-option-days');
                    const time = node('input', undefined, 'form-control'); time.type = 'time'; time.value = initial?.at || '06:00'; time.setAttribute('aria-label', t('additionRestartAt'));
                    const read = () => days.size ? {days: [...days], at: time.value} : [];
                    for (const day of ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']) { const entry = node('label', undefined, 'cm-option-check'), input = node('input'); input.type = 'checkbox'; input.checked = days.has(day); input.addEventListener('change', () => { input.checked ? days.add(day) : days.delete(day); changed(field, read()); }); entry.append(input, node('span', t('additionDay_' + day))); dayBox.append(entry); }
                    time.addEventListener('input', () => changed(field, read())); body.append(dayBox, time); return read;
                }
                if (field.type === 'push') {
                    let entries = plain(initial) ? Object.entries(initial).flatMap(([id, urls]) => urls.map(url => ({id, url}))) : [];
                    const rows = node('div', undefined, 'cm-push-rows'); body.append(rows);
                    const read = () => { const result = {}; for (const entry of entries) if (entry.id || entry.url) (result[entry.id] ||= []).push(entry.url); return Object.keys(result).length ? result : []; };
                    function draw() { rows.replaceChildren(); entries.forEach((entry, index) => { const row = node('div', undefined, 'cm-push-row'); const server = node('select', undefined, 'form-select'); server.append(option('', t('additionChooseServer'))); for (const available of list(state.choices.servers)) server.append(option(available.id, label(available))); server.value = entry.id; const url = node('input', undefined, 'form-control'); url.type = 'password'; url.autocomplete = 'new-password'; url.placeholder = 'rtmps://server/app/key'; url.value = entry.url; server.addEventListener('change', () => { entry.id = server.value; changed(field, read()); }); url.addEventListener('input', () => { entry.url = url.value; changed(field, read()); }); row.append(server, url, button(t('additionRemove'), () => { entries.splice(index, 1); changed(field, read()); draw(); })); rows.append(row); }); }
                    body.append(button(t('additionAddDestination'), () => { entries.push({id: '', url: ''}); draw(); })); draw();
                    return () => !entries.length && model.savedSecrets.has(field.key) && !model.clears.has(field.key) ? '' : read();
                }
                const available = selectChoices(field);
                let input;
                if (field.type === 'enum' || available) {
                    input = node('select', undefined, 'form-select');
                    if (available) { input.append(option(0, t('additionNone'))); for (const row of available) input.append(option(row.id ?? row.profile_id, label(row))); if (Number(initial) > 0 && !available.some(row => Number(row.id ?? row.profile_id) === Number(initial))) { const missing = option(initial, t('additionMissingChoice', {id: initial})); missing.disabled = true; input.append(missing); } }
                    else for (const entry of field.options || []) input.append(option(entry, field.key === 'mode' ? t('additionMode_' + entry) : ['source', 'append', 'replace'].includes(entry) ? t('additionRoute_' + entry) : entry || t('additionOriginalContainer')));
                    input.value = String(initial);
                } else if (field.type === 'boolean') { input = node('input'); input.type = 'checkbox'; input.checked = !!initial; input.className = 'form-check-input'; }
                else {
                    input = node(field.type === 'text' ? 'textarea' : 'input', undefined, 'form-control');
                    if (field.type === 'text') input.rows = 3;
                    else input.type = field.secret ? 'password' : ['integer', 'number'].includes(field.type) ? 'number' : 'text';
                    if (field.max !== undefined && ['string', 'text'].includes(field.type)) input.maxLength = field.max * 2;
                    if (['integer', 'number'].includes(field.type)) { input.min = field.min; input.max = field.max; input.step = field.type === 'integer' ? '1' : '0.000001'; }
                    input.value = field.secret ? '' : String(initial ?? '');
                    if (field.secret) { input.autocomplete = 'new-password'; input.placeholder = t(model.savedSecrets.has(field.key) ? 'additionSecretKeep' : 'additionSecretEnter'); }
                }
                input.dataset.additionField = field.key; input.setAttribute('aria-label', fieldLabel(field));
                const read = () => field.type === 'boolean' ? input.checked : ['integer', 'number'].includes(field.type) ? input.value === '' ? '' : Number(input.value) : input.value;
                input.addEventListener(field.type === 'boolean' || input.tagName === 'SELECT' ? 'change' : 'input', () => changed(field, read())); body.append(input); return read;
            }
            for (const group of ['selection', 'delivery', 'routing', 'metadata', 'epg', 'processing', 'source']) {
                const definitions = fields.filter(field => field.group === group); if (!definitions.length) continue;
                const section = node('details', undefined, 'cm-option-group'); section.open = group === 'delivery' || group === 'routing'; section.append(node('summary', t('additionGroup_' + group)));
                if (group === 'delivery') section.append(node('p', t(kind === 'live' ? 'additionDeliveryLiveHelp' : 'additionDeliveryHelp'), 'cm-meta'));
                const grid = node('div', undefined, 'cm-option-grid'); section.append(grid);
                for (const field of definitions) {
                    const box = node('div', undefined, 'cm-option-field'); box.dataset.optionKey = field.key;
                    const heading = node('div', undefined, 'cm-option-heading'); heading.append(node('strong', fieldLabel(field)));
                    const toggleLabel = node('label', undefined, 'cm-option-check'), toggle = node('input'); toggle.type = 'checkbox'; toggle.checked = model.has(field.key); toggle.dataset.additionCustom = field.key; toggleLabel.append(toggle, node('span', t(item ? 'additionCustomize' : 'additionSetDefault'))); heading.append(toggleLabel);
                    const origin = node('p', undefined, 'cm-meta'), body = node('div', undefined, 'cm-option-body'), warning = node('p', undefined, 'cm-option-warning'); warning.hidden = true;
                    const read = makeControl(field, body, value(field));
                    if (kind === 'episode' && field.key === 'tmdb_id') body.append(node('p', t('additionEpisodeTmdbHelp'), 'cm-meta'));
                    if (field.secret) { const clear = button(t('additionClearSecret'), () => { model.clear(field.key, field.type === 'push' ? [] : ''); toggle.checked = true; renderAgain(); onChange(); }); clear.dataset.additionClear = field.key; heading.append(clear); }
                    toggle.addEventListener('change', () => { if (toggle.checked) model.set(field.key, read()); else model.inherit(field.key); restrict(); onChange(); });
                    box.append(heading, origin, body, warning); grid.append(box); records.set(field.key, {field, box, toggle, body, origin, read, warning});
                }
                container.append(section);
            }
            function renderAgain() { const replacement = editor(container, kind, model, defaults, item, onChange); Object.assign(result, replacement); }
            function restrict(locked = false) {
                const mode = model.values.mode ?? defaults.mode ?? 'direct';
                for (const record of records.values()) {
                    const {field, toggle, body, origin, warning} = record;
                    const unavailable = field.modes && !field.modes.includes(mode);
                    const routingUnavailable = (field.key === 'category_ids' || field.key === 'bouquet_ids') && (model.values[field.key.replace('_ids', '_mode')] ?? defaults[field.key.replace('_ids', '_mode')] ?? 'source') === 'source';
                    const parentBlocked = item && field.key === 'include' && state.item?.parent_excluded;
                    toggle.disabled = locked || parentBlocked; toggle.checked = model.has(field.key);
                    for (const control of body.querySelectorAll('input,select,textarea,button')) control.disabled = locked || parentBlocked || !toggle.checked || !!unavailable || routingUnavailable || control.dataset.modeDisabled === 'true';
                    const defaultSecret = secretKeys(state.draft?.default_secret_fields?.[kind]).includes(field.key);
                    const shown = toggle.checked ? model.values[field.key] : own(defaults, field.key) ? defaults[field.key] : item && field.key === 'name' ? state.item?.name : field.default;
                    origin.textContent = t(toggle.checked ? 'additionCustomValue' : 'additionInheritedValue') + ': ' + format(field, !toggle.checked && unavailable ? undefined : shown, toggle.checked ? model.savedSecrets.has(field.key) : defaultSecret);
                    warning.hidden = !(toggle.checked && (unavailable || routingUnavailable)); warning.textContent = t(routingUnavailable ? 'additionRouteHelp' : 'additionModeHelp');
                }
            }
            function readProfile() {
                for (const {field, read, warning} of records.values()) {
                    if (!model.has(field.key)) continue;
                    let current = model.values[field.key];
                    if (field.secret && model.savedSecrets.has(field.key) && current === '' && !model.clears.has(field.key)) continue;
                    if (field.secret && model.clears.has(field.key)) current = field.type === 'push' ? [] : '';
                    try { model.values[field.key] = normalizeValue(field, current); }
                    catch (error) { warning.hidden = false; warning.textContent = t('additionInvalidField', {field: fieldLabel(field)}); const section = warning.closest('details'); if (section) section.open = true; warning.scrollIntoView({block: 'nearest'}); throw error; }
                }
                const resolved = effective(defaults, model.values, fields), mode = resolved.mode ?? 'direct';
                for (const field of fields) if (own(resolved, field.key) && field.modes && !field.modes.includes(mode) && !neutral(resolved[field.key])) { const error = new Error('Incompatible addition mode'); error.code = 'MIRROR_ADDITION_INCOMPATIBLE'; throw error; }
                return model.payload();
            }
            const result = {restrict, read: readProfile, model}; restrict(state.pending || state.externalBusy); return result;
        }

        function renderDefaults() {
            if (!state.choices) return;
            const tabs = $('defaults-tabs'); tabs.replaceChildren();
            for (const kind of kinds) { const tab = button(t('kind_' + kind), () => { state.kind = kind; renderDefaults(); }); tab.dataset.defaultKind = kind; tab.setAttribute('aria-pressed', String(kind === state.kind)); if (kind === state.kind) tab.className = 'btn btn-primary btn-sm'; tabs.append(tab); }
            $('defaults-kind-note').textContent = t(state.kind === 'series' ? 'additionSeriesHelp' : state.kind === 'episode' ? 'additionEpisodesHelp' : 'additionDefaultsHelp');
            const model = state.models[state.kind] ||= new ProfileModel();
            state.editors = {[state.kind]: editor($('defaults-fields'), state.kind, model, {}, false, () => { state.defaultsDirty = true; $('defaults-dirty').hidden = false; syncSelectionMode(); })};
            $('defaults-loading').hidden = true;
            syncSelectionMode();
        }
        function scopedKinds() { return config.getSelectedTypes().filter(kind => kinds.includes(kind)); }
        function syncSelectionMode() {
            const values = scopedKinds().map(kind => state.models[kind]?.values.include ?? true);
            $('selection-mode').value = values.every(Boolean) ? 'all' : values.every(value => !value) ? 'only' : 'mixed';
        }
        function selectionSummary(value) {
            if (!plain(value) || !['included', 'excluded', 'total'].every(key => Number.isInteger(Number(value[key])) && Number(value[key]) >= 0)) return null;
            return {included: Number(value.included), excluded: Number(value.excluded), total: Number(value.total), kinds: value.kinds || {}};
        }
        function renderSelection() {
            $('selection-summary').textContent = state.selection ? t('additionSelectionSummary', state.selection) : t('additionSelectionPending');
            $('start-copy').disabled = state.pending || state.externalBusy || !state.draft || state.selection?.included === 0;
        }
        function readDefaults() {
            for (const editor of Object.values(state.editors)) editor.read();
            for (const kind of kinds) for (const field of definitions(kind, false)) {
                const model = state.models[kind]; if (!model?.has(field.key)) continue;
                const value = model.values[field.key];
                if (field.secret && model.savedSecrets.has(field.key) && (value === '' || (Array.isArray(value) && !value.length)) && !model.clears.has(field.key)) continue;
                normalizeValue(field, value);
            }
            return Object.fromEntries(kinds.map(kind => [kind, state.models[kind]?.payload().settings || {}]));
        }
        function defaultClears() { return Object.fromEntries(kinds.map(kind => [kind, [...(state.models[kind]?.clears || [])]])); }
        function draftDefaults(reply) {
            state.models = Object.fromEntries(kinds.map(kind => [kind, new ProfileModel(reply.defaults?.[kind] || {}, reply.default_secret_fields?.[kind] || [])]));
            state.defaultsDirty = false; $('defaults-dirty').hidden = true; renderDefaults();
        }
        async function saveDefaults() {
            if (!state.defaultsDirty || !state.draft) return;
            const serial = state.serial, reply = await config.api('addition_save', {draft: state.draft.draft, version: state.draft.version, defaults: readDefaults(), clear_default_secrets: defaultClears(), apply_existing: $('apply-existing').checked});
            if (serial !== state.serial) return;
            state.draft = reply; draftDefaults(reply);
            state.selection = selectionSummary(reply.selection) || state.selection; renderSelection();
        }
        async function page(offset = 0) {
            if (!state.draft) return;
            const requestSerial = state.serial;
            await saveDefaults();
            if (requestSerial !== state.serial || !state.draft) return;
            const serial = state.serial, input = {draft: state.draft.draft, kind: state.itemKind, offset, limit: 50, search: $('item-search').value.trim()};
            if ($('item-customized').checked) input.customized = true;
            const reply = await config.api('addition_items', input); if (serial !== state.serial) return;
            if (!Array.isArray(reply?.items) || reply.items.length > 50) throw new Error('Invalid addition page');
            state.page = reply; renderItems();
            state.selection = selectionSummary(reply.selection) || state.selection; renderSelection();
        }
        function renderItems() {
            const rows = $('items-rows'); rows.replaceChildren();
            for (const item of state.page?.items || []) {
                const row = node('tr'); row.dataset.itemKey = item.kind + ':' + item.id;
                const selection = node('td'); selection.dataset.label = t('additionIncludeItem');
                const check = node('input'); check.type = 'checkbox'; check.checked = !!item.included; check.disabled = !!item.parent_excluded || state.pending || state.externalBusy; check.dataset.additionLocked = String(!!item.parent_excluded); check.dataset.itemInclude = String(item.id); check.dataset.itemKind = item.kind; check.setAttribute('aria-label', t('additionIncludeNamed', {name: item.name || item.id}));
                check.addEventListener('change', async () => { const result = await perform(async () => { await updateSelection([item], check.checked); return true; }); if (!result) check.checked = !!item.included; });
                selection.append(check); if (item.parent_excluded) selection.append(node('small', t('additionParentExcluded'), 'cm-parent-excluded')); row.append(selection);
                const cells = [String(item.position ?? '—'), item.name || '—', t('kind_' + item.kind), t(Object.keys(item.settings || {}).length || secretKeys(item.secret_fields).length ? 'additionCustomized' : 'additionInherited')];
                cells.forEach((value, index) => { const cell = node('td', value); cell.dataset.label = t(['position', 'additionItemName', 'contentType', 'additionSettings'][index]); row.append(cell); });
                const action = node('td'); action.dataset.label = t('additionActions'); action.append(button(t('additionEditItem'), () => perform(() => openItem(item)), 'btn btn-outline-primary btn-sm')); row.append(action); rows.append(row);
            }
            $('items-empty').hidden = !!state.page?.items?.length;
            $('items-page').textContent = t('additionItemPage', {from: state.page?.total ? state.page.offset + 1 : 0, to: Math.min((state.page?.offset || 0) + (state.page?.items?.length || 0), state.page?.total || 0), total: state.page?.total || 0});
            $('items-prev').disabled = !state.page?.offset; $('items-next').disabled = !state.page || state.page.offset + state.page.limit >= state.page.total;
        }
        function renderEffective() {
            if (!state.itemEditor || !state.item) return;
            const rows = $('item-effective'); rows.replaceChildren(); const resolved = effective(state.draft.defaults?.[state.item.kind] || {}, state.itemEditor.model.values, definitions(state.item.kind, true));
            if (state.item.parent_excluded) resolved.include = false;
            for (const field of definitions(state.item.kind, true)) {
                if (!own(resolved, field.key)) continue;
                const custom = state.itemEditor.model.has(field.key), secret = custom ? state.itemEditor.model.savedSecrets.has(field.key) : secretKeys(state.draft.default_secret_fields?.[state.item.kind]).includes(field.key);
                const row = node('div'); row.append(node('span', fieldLabel(field)), node('strong', format(field, resolved[field.key], secret)), node('small', t(custom ? 'additionCustomized' : 'additionInherited'))); rows.append(row);
            }
        }
        async function openItem(item) {
            const dirty = state.defaultsDirty; await saveDefaults(); if (dirty) { await page(state.page?.offset || 0); item = state.page.items.find(row => row.kind === item.kind && String(row.id) === String(item.id)) || item; } state.item = item;
            $('item-notice').hidden = true; $('item-notice').textContent = '';
            $('item-title').textContent = item.name || t('additionEditItem');
            $('item-existing').hidden = !item.existing;
            $('item-parent-excluded').hidden = !item.parent_excluded;
            state.itemEditor = editor($('item-fields'), item.kind, new ProfileModel(item.settings, item.secret_fields), state.draft.defaults?.[item.kind] || {}, true, renderEffective);
            renderEffective(); $('item-editor').showModal();
        }
        function closeItem() { if (state.itemEditor) { for (const input of $('item-fields').querySelectorAll('input[type=password],textarea')) input.value = ''; } $('item-editor').close(); state.item = null; state.itemEditor = null; }
        async function saveItem(reset = false) {
            if (!state.item || !state.itemEditor) return;
            const serial = state.serial;
            const settings = reset ? {settings: null, clear_secrets: []} : state.itemEditor.read();
            const reply = await config.api('addition_save', {draft: state.draft.draft, version: state.draft.version, items: [{kind: state.item.kind, id: String(state.item.id), ...settings}]});
            if (serial !== state.serial) return;
            state.draft = reply; closeItem(); await page(state.page?.offset || 0); config.notice(t('additionItemSaved'), 'success');
        }
        async function updateSelection(items, include) {
            const serial = state.serial;
            await saveDefaults();
            if (serial !== state.serial || !state.draft) return;
            const patches = items.filter(item => !include || !item.parent_excluded).map(item => selectionPatch(item, include));
            for (const chunk of selectionChunks(patches)) {
                const reply = await config.api('addition_save', {draft: state.draft.draft, version: state.draft.version, items: chunk});
                if (serial !== state.serial) return;
                state.draft = reply; state.selection = selectionSummary(reply.selection) || state.selection;
            }
            await page(state.page?.offset || 0);
        }
        async function openDraft(sourceId, job, initial = null) {
            await choices();
            if (!job?.plan?.token || job.state !== 'succeeded' || job.operation !== 'preview') return;
            const serial = ++state.serial; const reply = await config.api('addition_draft', {id: sourceId, job_id: String(job.id), token: job.plan.token});
            if (serial !== state.serial) return;
            if (!/^[a-f0-9]{32}$/.test(reply?.draft || '') || !Number.isInteger(reply.version)) throw new Error('Invalid addition draft');
            state.draft = reply; state.draftJob = String(job.id); state.closed = false;
            state.selection = selectionSummary(reply.selection); renderSelection();
            $('apply-existing').checked = !!reply.apply_existing;
            if (initial) { state.models = initial.models; state.defaultsDirty = true; await saveDefaults(); } else draftDefaults(reply);
            $('apply-existing').checked = !!state.draft.apply_existing;
            $('addition-review').hidden = false; $('addition-review').dataset.draftState = 'draft';
            $('addition-review').insertBefore($('defaults-panel'), $('addition-review').querySelector('.cm-item-toolbar'));
            const allowed = config.getSelectedTypes(); state.itemKind = allowed.includes('live') ? 'live' : allowed.includes('movie') ? 'movie' : 'series';
            $('item-kind').value = state.itemKind; $('item-search').value = ''; $('item-customized').checked = false;
            await page(); $('addition-review').scrollIntoView({block: 'start', behavior: 'smooth'});
        }
        function snapshot() { readDefaults(); return {models: state.models}; }
        function reset(defaults = {}, secrets = {}) {
            state.serial++; state.draft = null; state.draftJob = null; state.page = null; state.closed = false; state.selection = null;
            state.models = Object.fromEntries(kinds.map(kind => [kind, new ProfileModel(defaults?.[kind] || {}, secrets?.[kind] || [])]));
            state.defaultsDirty = false; $('defaults-dirty').hidden = true; $('addition-review').hidden = true;
            defaultsHome.insertBefore($('defaults-panel'), defaultsAnchor.nextSibling);
            $('apply-existing').checked = false;
            renderDefaults();
        }
        $('defaults-save').addEventListener('click', () => perform(async () => { await saveDefaults(); if (state.draft) await page(state.page?.offset || 0); config.notice(t(state.draft ? 'additionDefaultsSaved' : 'additionDefaultsPending'), 'success'); }));
        $('selection-mode').addEventListener('change', () => perform(async () => { const include = $('selection-mode').value === 'all'; for (const kind of scopedKinds()) (state.models[kind] ||= new ProfileModel()).set('include', include); state.defaultsDirty = true; $('defaults-dirty').hidden = false; renderDefaults(); if (state.draft) await page(); }));
        $('include-page').addEventListener('click', () => perform(() => updateSelection(state.page?.items || [], true)));
        $('exclude-page').addEventListener('click', () => perform(() => updateSelection(state.page?.items || [], false)));
        $('item-kind').addEventListener('change', () => perform(async () => { state.itemKind = $('item-kind').value; await page(); }));
        $('item-search').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => perform(() => page()), 300); });
        $('item-customized').addEventListener('change', () => perform(() => page()));
        $('items-prev').addEventListener('click', () => perform(() => page(Math.max(0, (state.page?.offset || 0) - 50))));
        $('items-next').addEventListener('click', () => perform(() => page((state.page?.offset || 0) + 50)));
        $('item-save').addEventListener('click', () => perform(() => saveItem()));
        $('item-reset').addEventListener('click', () => perform(() => saveItem(true)));
        $('item-cancel').addEventListener('click', closeItem);
        $('item-editor').addEventListener('cancel', event => { if (state.pending || state.itemEditor?.model.changed) { event.preventDefault(); $('item-notice').hidden = false; $('item-notice').textContent = t('additionCloseHelp'); $('item-notice').focus({preventScroll: true}); } });
        $('apply-existing').addEventListener('change', () => { state.defaultsDirty = true; $('defaults-dirty').hidden = false; });
        $('start-copy').addEventListener('click', () => perform(async () => { await saveDefaults(); if (!state.draft) return; if (state.selection?.included === 0) { config.notice(t('additionEmptySelection'), 'warning', true); return; } const reply = await config.api('addition_apply', {draft: state.draft.draft, version: state.draft.version}); state.draft = null; $('addition-review').hidden = true; await config.onApply(reply); }));
        return {load: () => perform(choices), reset, snapshot, openDraft: (sourceId, job, initial) => perform(() => openDraft(sourceId, job, initial)), refreshLock: value => { state.externalBusy = !!value; renderLock(); }, hasDraftFor: job => state.draftJob === String(job?.id) && !!state.draft, defaults: readDefaults};
    }
})();
