(function () {
    'use strict';

    function mergeReferer(headers, referer) {
        if (!referer) return headers;
        return String(headers || '').split(/\r\n|\n|\\r\\n/).filter(function (line) {
            return line.trim() && !/^\s*referer\s*:/i.test(line);
        }).concat(['Referer: ' + referer]).join('\r\n');
    }

    // Selection is a form edit only. All unrelated rows and fields survive it.
    function planSelection(rows, target, source, channel, fields, replaceMetadata, applyHeaders) {
        var url = new URL(source.url);
        if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error('INVALID_SOURCE');
        var next = rows.map(function (row) { return { id: row.id, value: row.value }; });
        var duplicate = next.findIndex(function (row) { return row.value.trim() === source.url; });
        if (duplicate !== -1) return { duplicate: duplicate, rows: next, fields: Object.assign({}, fields) };
        var index = target ? next.findIndex(function (row) { return row.id === target; }) : next.findIndex(function (row) { return !row.value.trim(); });
        if (target && index === -1) throw new Error('TARGET_CHANGED');
        if (index === -1) { index = next.length; next.push({ id: '', value: source.url }); }
        else next[index].value = source.url;
        var values = Object.assign({}, fields);
        if (!values.name.trim() || replaceMetadata) values.name = channel.name;
        if ((!values.logo.trim() || replaceMetadata) && channel.logo) values.logo = channel.logo;
        if (applyHeaders) {
            if (source.user_agent) values.user_agent = source.user_agent;
            values.headers = mergeReferer(values.headers, source.referrer);
        }
        return { duplicate: -1, rows: next, index: index, fields: values };
    }

    if (typeof module === 'object' && module.exports) { module.exports = { planSelection: planSelection, mergeReferer: mergeReferer }; return; }
    var root = document.getElementById('horus-iptv-org');
    if (!root || root.dataset.bound) return;
    root.dataset.bound = '1';
    var ar = root.dataset.lang === 'ar';
    function t(a, e) { return ar ? a : e; }
    function by(id) { return document.getElementById('hio-' + id); }
    var list = document.getElementById('sources-list'), selected = null, page = 1, sequence = 0, detailSequence = 0;
    var searchAbort, detailAbort, debounce, poll, probeBusy = false, rowCounter = 0, countriesFilled = false;
    var errorMessages = {
        PERMISSION_DENIED: t('ليس لديك صلاحية إدارة مصادر القنوات.', 'You do not have permission to manage channel sources.'),
        INVALID_CSRF: t('انتهت الجلسة. حدّث الصفحة بعد حفظ عملك.', 'Your session expired. Reload after preserving your edits.'),
        CATALOG_NOT_READY: t('الفهرس غير جاهز بعد. حدّث الفهرس ثم انتظر اكتمال التحميل.', 'The catalog is not ready. Refresh it and wait for the download.'),
        CATALOG_UNAVAILABLE: t('تعذر قراءة الفهرس. جرّب تحديثه.', 'The catalog could not be read. Try refreshing it.'),
        CATALOG_STORAGE_FAILED: t('تعذر حفظ الفهرس المحلي. راجع صلاحية مجلد الكاش.', 'The local catalog could not be saved. Check cache directory permissions.'),
        SELECT_ONLINE_SERVER: t('اختر سيرفرًا متصلًا لفحص المصدر.', 'Choose an online server to test this source.'),
        PROBE_NO_MEDIA: t('لم يصل صوت أو فيديو من السيرفر المحدد. راجع حالة المصدر وإعدادات HTTP.', 'No media was received on the selected server. Check source availability and HTTP settings.'),
        PROBE_BUSY: t('يوجد فحص قيد التنفيذ. انتظر ثم أعد المحاولة.', 'A source test is in progress. Wait and try again.'),
        AGENT_UPDATE_REQUIRED: t('وكيل اللود يحتاج تحديث دعم فحص المصادر. اختر سيرفرًا محدثًا أو حدّث الوكيل.', 'This LB agent needs the source-probe update. Choose an updated server or update its agent.'),
        SOURCE_NOT_FOUND: t('تغير الفهرس. اختر القناة والمصدر مرة أخرى.', 'The catalog changed. Select the channel and source again.'),
        CHANNEL_NOT_FOUND: t('القناة لم تعد متاحة في الفهرس. حدّث نتائج البحث.', 'This channel is no longer in the catalog. Refresh the results.')
    };
    function message(error) {
        if (error.name === 'AbortError') return t('انتهت مهلة الطلب. حاول مرة أخرى.', 'The request timed out. Try again.');
        return errorMessages[error.code] || t('تعذر إكمال الطلب. راجع الاتصال والجلسة وحاول مرة أخرى.', 'The request failed. Check your connection and session, then try again.');
    }
    function element(tag, cls, text) {
        var el = document.createElement(tag); if (cls) el.className = cls; if (text !== undefined) el.textContent = text; return el;
    }
    function feedback(text, failure) { by('feedback').textContent = text; by('feedback').className = 'hio-feedback ' + (failure ? 'hio-error' : 'hio-success'); }
    async function request(op, data, post, signal) {
        var controller = new AbortController(), timer = setTimeout(function () { controller.abort(); }, op === 'probe' ? 42000 : 15000);
        var abort = function () { controller.abort(); };
        if (signal) { if (signal.aborted) controller.abort(); else signal.addEventListener('abort', abort, { once: true }); }
        var params = new URLSearchParams(Object.assign({ op: op }, data || {}));
        var options = { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: controller.signal };
        var url = './api?action=iptv_org';
        if (post) { options.method = 'POST'; params.set('csrf', root.dataset.csrf); options.body = params; }
        else url += '&' + params.toString();
        try {
            var response = await fetch(url, options), result;
            try { result = await response.json(); } catch (_) { throw new Error('INVALID_RESPONSE'); }
            if (!response.ok || !result.result) { var error = new Error('REQUEST_FAILED'); error.code = result.error; throw error; }
            return result;
        } finally { clearTimeout(timer); if (signal) signal.removeEventListener('abort', abort); }
    }
    function showStatus(status) {
        var stamp = status.updated_at ? new Date(status.updated_at * 1000).toLocaleString(ar ? 'ar-EG' : 'en-GB') : '';
        by('status').textContent = status.updating ? t('جاري تحديث الفهرس في الخلفية…', 'Updating the catalog in the background…') :
            status.ready ? status.channels.toLocaleString() + t(' قناة متاحة · آخر تحديث: ', ' available channels · Updated: ') + stamp : t('الفهرس لم يُحمّل بعد.', 'The catalog has not been downloaded yet.');
        by('status').classList.toggle('hio-error', !!status.error);
        if (status.error) by('status').textContent += t(' · فشل التحديث الأخير؛ النسخة السابقة ما زالت متاحة.', ' · Last update failed; the previous snapshot remains available.');
        by('refresh').disabled = status.updating;
    }
    async function refresh(force) {
        clearTimeout(poll);
        try {
            var response = await request('refresh', { force: force ? '1' : '' }, true);
            showStatus(response.status);
            if (response.status.ready && (force || !by('results').querySelector('.hio-channel'))) search(false);
            if (response.status.updating) watchRefresh();
        } catch (error) { feedback(message(error), true); }
    }
    function watchRefresh() {
        var started = Date.now();
        async function check() {
            if (by('panel').hidden || Date.now() - started > 185000) return;
            try {
                var response = await request('status'); showStatus(response.status);
                if (response.status.updating) poll = setTimeout(check, 2000);
                else if (response.status.ready && !selected) search(false);
            } catch (error) { feedback(message(error), true); }
        }
        poll = setTimeout(check, 2000);
    }
    async function search(append) {
        clearTimeout(debounce);
        if (searchAbort) searchAbort.abort();
        searchAbort = new AbortController(); var current = ++sequence;
        if (!append) { page = 1; clearDetail(); }
        by('results').setAttribute('aria-busy', 'true'); by('more').disabled = true;
        try {
            var data = await request('search', { q: by('query').value, country: by('country').value, page: page }, false, searchAbort.signal);
            if (current !== sequence) return;
            showStatus(data.status);
            if (!countriesFilled) {
                Object.keys(data.countries).sort().forEach(function (code) { by('country').appendChild(new Option(data.countries[code] + ' · ' + code, code)); });
                countriesFilled = true;
            }
            if (!append) by('results').replaceChildren();
            data.items.forEach(function (channel) {
                var button = element('button', 'hio-channel'); button.type = 'button'; button.setAttribute('aria-pressed', 'false');
                if (channel.logo) { var image = element('img', 'hio-logo'); image.alt = ''; image.loading = 'lazy'; image.referrerPolicy = 'no-referrer'; image.src = channel.logo; image.addEventListener('error', function () { image.hidden = true; }); button.appendChild(image); }
                var text = element('span'); text.appendChild(element('strong', '', channel.name));
                text.appendChild(element('small', '', [channel.country, channel.languages.join(' / '), channel.source_count + t(' مصدر', ' sources')].filter(Boolean).join(' · ')));
                button.appendChild(text); button.addEventListener('click', function () { chooseChannel(channel.id, button); }); by('results').appendChild(button);
            });
            if (!data.items.length && !append) by('results').appendChild(element('p', 'hio-empty', t('لا توجد نتائج لهذا البحث.', 'No matching channels.')));
            by('more').hidden = !data.more;
        } catch (error) { if (current === sequence) { if (append) { page--; feedback(message(error),true); } else if (!searchAbort.signal.aborted) { by('results').replaceChildren(element('p', 'hio-empty', message(error))); by('more').hidden = true; } } }
        finally { if (current === sequence) { by('results').removeAttribute('aria-busy'); by('more').disabled = false; } }
    }
    function clearDetail() {
        ++detailSequence; if (detailAbort) detailAbort.abort(); selected = null; by('options').hidden = true;
        by('detail').replaceChildren(element('p', 'hio-empty', t('اختر قناة لعرض مصادرها وجوداتها.', 'Choose a channel to view its sources and qualities.')));
    }
    async function chooseChannel(id, button) {
        if (detailAbort) detailAbort.abort(); detailAbort = new AbortController(); var current = ++detailSequence;
        selected = null; by('options').hidden = true;
        by('results').querySelectorAll('button').forEach(function (item) { item.setAttribute('aria-pressed', String(item === button)); });
        by('detail').replaceChildren(element('p', 'hio-empty', t('جاري تحميل المصادر…', 'Loading sources…')));
        try {
            var data = await request('channel', { channel_id: id }, false, detailAbort.signal);
            if (current !== detailSequence) return;
            selected = data; by('detail').replaceChildren(); by('options').hidden = false; syncTargets();
            by('http').checked = root.dataset.edit !== '1' && !sourceRows().some(function (row) { return row.value.trim(); });
            by('http-note').hidden = !by('http').checked;
            data.sources.forEach(function (source) { renderSource(source, data.channel, current); });
            // Bring source choices into view on stacked mobile layouts.
            if (matchMedia('(max-width:900px)').matches) by('detail').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        } catch (error) { if (current === detailSequence && error.name !== 'AbortError') by('detail').replaceChildren(element('p', 'hio-empty', message(error))); }
    }
    function sourceRows() {
        var used = new Set();
        return Array.from(list.querySelectorAll('.source-row')).map(function (row) {
            if (!row.dataset.hioRow || used.has(row.dataset.hioRow)) row.dataset.hioRow = 'hio-row-' + (++rowCounter);
            used.add(row.dataset.hioRow); return { id: row.dataset.hioRow, value: row.querySelector('.src-input').value, node: row };
        });
    }
    function syncTargets() {
        var previous = by('target').value; by('target').replaceChildren(new Option(t('إضافة مصدر جديد / بديل', 'Add a new / backup source'), ''));
        sourceRows().forEach(function (row, index) { if (row.value.trim()) by('target').appendChild(new Option(t('استبدال المصدر رقم ', 'Replace source #') + (index + 1), row.id)); });
        if (Array.from(by('target').options).some(function (option) { return option.value === previous; })) by('target').value = previous;
    }
    function fields() {
        function val(id) { return document.getElementById(id).value; }
        return { name: val('stream_display_name'), logo: val('stream_icon'), user_agent: val('user_agent'), headers: val('headers') };
    }
    function plan(source, channel) { return planSelection(sourceRows(), by('target').value, source, channel, fields(), by('replace-meta').checked, by('http').checked); }
    function apply(source, channel) {
        try {
            var rows = sourceRows(), result = plan(source, channel);
            if (result.duplicate !== -1) { rows[result.duplicate].node.querySelector('.src-input').focus(); feedback(t('هذا الرابط موجود بالفعل ضمن المصادر.', 'This URL is already in the source list.'), true); return; }
            var input;
            if (result.index === rows.length) { window.addStream(source.url); input = list.querySelector('.source-row:last-child .src-input'); }
            else input = rows[result.index].node.querySelector('.src-input');
            input.value = source.url; input.dispatchEvent(new Event('input', { bubbles: true }));
            rows = sourceRows(); rows[result.index].node.querySelector('.src-info').replaceChildren();
            [['name','stream_display_name'],['logo','stream_icon'],['user_agent','user_agent'],['headers','headers']].forEach(function (pair) {
                var field = document.getElementById(pair[1]); if (field.value !== result.fields[pair[0]]) { field.value = result.fields[pair[0]]; field.dispatchEvent(new Event('input', { bubbles: true })); field.dispatchEvent(new Event('change', { bubbles: true })); }
            });
            syncTargets(); feedback(t('تم وضع المصدر في النموذج. أكمل الإعدادات ثم احفظ القناة.', 'The source was added to the form. Complete the settings, then save the channel.'), false);
        } catch (error) { feedback(error.message === 'TARGET_CHANGED' ? t('تغيرت قائمة المصادر. اختر المصدر المطلوب استبداله مجددًا.', 'The source list changed. Select the replacement target again.') : message(error), true); }
    }
    function renderSource(source, channel, generation) {
        var card = element('article', 'hio-source'); card.appendChild(element('strong', '', source.title));
        var badges = [source.feed, source.quality]; source.labels.forEach(function (label) { badges.push(label === 'Geo-blocked' ? t('محجوب جغرافيًا', 'Geo-blocked') : t('ليس طوال اليوم', 'Not 24/7')); });
        card.appendChild(element('p', '', badges.filter(Boolean).join(' · '))); card.appendChild(element('code', '', source.url));
        if (source.user_agent || source.referrer) {
            var requirements = element('details'); requirements.appendChild(element('summary', 'hio-note', t('إعدادات HTTP المقترحة', 'Suggested HTTP settings')));
            if (source.user_agent) requirements.appendChild(element('code', '', 'User-Agent: ' + source.user_agent));
            if (source.referrer) requirements.appendChild(element('code', '', 'Referer: ' + source.referrer));
            card.appendChild(requirements);
        }
        var actions = element('div', 'hio-source-actions'), use = element('button', 'btn btn-sm btn-primary', t('استخدام المصدر', 'Use source')), test = element('button', 'btn btn-sm btn-label-info', t('اختبار', 'Test'));
        use.type = test.type = 'button'; var status = element('div', 'hio-source-status'); status.setAttribute('role','status');
        use.addEventListener('click', function () { apply(source, channel); });
        test.addEventListener('click', async function () {
            if (probeBusy) return;
            if (!by('server').value) { feedback(errorMessages.SELECT_ONLINE_SERVER, true); by('server').focus(); return; }
            var config = fields(); if (by('http').checked) { if (source.user_agent) config.user_agent = source.user_agent; config.headers = mergeReferer(config.headers, source.referrer); }
            probeBusy = true; root.querySelectorAll('[data-hio-probe]').forEach(function (button) { button.disabled = true; });
            var serverId = by('server').value, serverName = by('server').selectedOptions[0].textContent;
            status.className = 'hio-source-status'; status.textContent = t('جاري الفحص على ', 'Testing on ') + serverName + '…';
            try {
                var result = await request('probe', { source_id: source.id, server_id: serverId, user_agent: config.user_agent, headers: config.headers, proxy: document.getElementById('http_proxy').value, cookies: document.getElementById('cookie').value }, true);
                if (generation !== detailSequence) return;
                var p = result.probe, parts = [serverName, new Date(p.checked_at * 1000).toLocaleTimeString()];
                if (p.video) parts.push(p.video.width + '×' + p.video.height + ' ' + p.video.codec);
                if (p.audio) parts.push(p.audio.codec);
                status.className = 'hio-source-status hio-success'; status.textContent = t('وصلت بيانات البث · ', 'Media received · ') + parts.join(' · ');
            } catch (error) { status.className = 'hio-source-status hio-error'; status.textContent = message(error); }
            finally { probeBusy = false; root.querySelectorAll('[data-hio-probe]').forEach(function (button) { button.disabled = false; }); }
        });
        test.dataset.hioProbe = '1'; test.disabled = probeBusy; actions.append(use, test); card.append(actions, status); by('detail').appendChild(card);
    }
    by('mode').addEventListener('change', function () {
        by('panel').hidden = this.value !== 'catalog';
        if (!by('panel').hidden) { refresh(false); by('query').focus(); }
        else { clearTimeout(poll); if (searchAbort) searchAbort.abort(); if (detailAbort) detailAbort.abort(); }
    });
    by('query').addEventListener('input', function () { clearTimeout(debounce); by('results').setAttribute('aria-busy','true'); clearDetail(); debounce = setTimeout(function () { search(false); }, 300); });
    by('query').addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); clearTimeout(debounce); search(false); } });
    by('country').addEventListener('change', function () { search(false); });
    by('refresh').addEventListener('click', function () { refresh(true); });
    by('more').addEventListener('click', function () { page++; search(true); });
    by('http').addEventListener('change', function () { by('http-note').hidden = !this.checked; });
    list.addEventListener('input', syncTargets);
    new MutationObserver(syncTargets).observe(list, { childList: true });
    window.addEventListener('pagehide', function () { clearTimeout(poll); clearTimeout(debounce); if (searchAbort) searchAbort.abort(); if (detailAbort) detailAbort.abort(); });
}());
