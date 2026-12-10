/* Read-only server diagnostics. Reuses the server page's existing metrics poll. */
(function () {
    'use strict';
    const root = document.getElementById('server-diagnostics');
    const payload = document.getElementById('server-diagnostics-data');
    if (!root || !payload) return;
    let config;
    try { config = JSON.parse(payload.textContent); } catch (_) { return; }
    const words = config.words || {};
    const language = ['en', 'ar', 'fr', 'es'].includes(config.lang) ? config.lang : 'en';
    const formatter = new Intl.NumberFormat(language, {maximumFractionDigits: 2});
    const integer = new Intl.NumberFormat(language, {maximumFractionDigits: 0});
    const text = (key, values = {}) => String(words[key] || key).replace(/\{([A-Za-z0-9_]+)\}/g, (_, name) => String(values[name] ?? ''));
    const finite = value => typeof value === 'number' && Number.isFinite(value) && value >= 0;
    const number = value => finite(value) ? formatter.format(value) : text('unavailable');
    const percent = value => finite(value) ? number(Math.min(100, value)) + '%' : text('unavailable');
    const list = value => Array.isArray(value) ? value.filter(row => row && typeof row === 'object').slice(0, 256) : [];
    const label = value => typeof value === 'string' && value.trim() ? value : text('unavailable');
    const lookup = (names, key, fallback) => Object.prototype.hasOwnProperty.call(names, key) ? names[key] : fallback;
    const section = id => root.querySelector('[data-sd-section="' + id + '"]');
    const cache = new Map();
    let previous = null, previousMeta = {}, offset = 0;

    function node(tag, value, className) {
        const element = document.createElement(tag);
        if (value !== undefined) element.textContent = String(value);
        if (className) element.className = className;
        return element;
    }
    function isolate(value, direction = 'auto') { const element = node('bdi', value); element.dir = direction; return element; }
    function replace(id, signature, build) {
        const target = section(id);
        if (!target || cache.get(id) === signature) return;
        cache.set(id, signature);
        const opened = new Set([...target.querySelectorAll('details[open][data-sd-persist]')].map(element => element.dataset.sdPersist));
        target.replaceChildren(build());
        target.querySelectorAll('details[data-sd-persist]').forEach(element => { if (opened.has(element.dataset.sdPersist)) element.open = true; });
    }
    function bytes(value, rate = false) {
        if (!finite(value)) return text('unavailable');
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
        let index = 0, amount = value;
        while (amount >= 1024 && index < units.length - 1) { amount /= 1024; index++; }
        return number(amount) + ' ' + units[index] + (rate ? '/s' : '');
    }
    function throughput(value) { return finite(value) ? number(value / 125000) + ' Mbps' : text('unavailable'); }
    function duration(value) {
        if (!finite(value)) return text('unavailable');
        const days = Math.floor(value / 86400), hours = Math.floor(value / 3600) % 24, minutes = Math.floor(value / 60) % 60;
        return days ? text('durationDays', {days: integer.format(days), hours: integer.format(hours), minutes: integer.format(minutes)})
            : text('durationHours', {hours: integer.format(hours), minutes: integer.format(minutes)});
    }
    function age(epoch) { return finite(epoch) && epoch > 0 ? Math.max(0, Date.now() / 1000 + offset - epoch) : null; }
    function ageText(epoch) {
        const seconds = age(epoch);
        return seconds === null ? text('unavailable') : seconds < 2 ? text('justNow') : seconds < 60
            ? text('secondsAgo', {seconds: integer.format(Math.floor(seconds))})
            : text('minutesAgo', {minutes: integer.format(Math.floor(seconds / 60))});
    }
    function stateBadge(value, style = 'neutral') {
        const badge = node('span', value, 'sd-badge sd-badge-' + style);
        return badge;
    }
    function pairs(rows, className = 'sd-facts') {
        const dl = node('dl', undefined, className);
        rows.forEach(([key, value]) => { const row = node('div'), dd = node('dd'); dd.append(isolate(value)); row.append(node('dt', text(key)), dd); dl.append(row); });
        return dl;
    }
    function empty(key = 'unavailableHelp') { return node('p', text(key), 'sd-empty'); }
    function meter(title, value, colour) {
        const card = node('div', undefined, 'sd-meter');
        const header = node('div', undefined, 'sd-meter-heading'), metric = node('strong', percent(value)); metric.dir = 'ltr'; header.append(node('span', text(title)), metric);
        const track = node('div', undefined, 'sd-meter-track'), fill = node('span');
        if (finite(value)) { fill.style.width = Math.min(100, value) + '%'; fill.style.backgroundColor = colour; }
        track.append(fill); card.append(header, track); return card;
    }
    function table(headers, rows, caption) {
        if (!rows.length) return empty();
        const wrapper = node('div', undefined, 'sd-table-wrap'), table = node('table', undefined, 'sd-table');
        table.append(node('caption', text(caption), 'visually-hidden'));
        const head = node('thead'), tr = node('tr');
        headers.forEach(key => { const th = node('th', text(key)); th.scope = 'col'; tr.append(th); }); head.append(tr);
        const body = node('tbody');
        rows.forEach(values => { const row = node('tr'); values.forEach((value, index) => { const td = node('td'); td.dataset.label = text(headers[index]); if (value instanceof Node) td.append(value); else td.append(isolate(value)); row.append(td); }); body.append(row); });
        table.append(head, body); wrapper.append(table); return wrapper;
    }
    function knownState(state) {
        const names = {active: 'stateActive', inactive: 'stateInactive', failed: 'stateFailed', activating: 'stateStarting', deactivating: 'stateStopping', reloading: 'stateReloading', 'not-found': 'stateMissing', unavailable: 'unavailable', unknown: 'unavailable', up: 'stateUp', down: 'stateDown', dormant: 'stateDormant'};
        return text(lookup(names, state, 'unavailable'));
    }
    function serviceName(id) {
        const names = {web: 'serviceWeb', database: 'serviceDatabase', mariadb: 'serviceDatabase', mysql: 'serviceDatabase', redis: 'serviceRedis', 'redis-server': 'serviceRedis', nginx: 'serviceWeb', management: 'serviceManagement', panel_management: 'serviceManagement', 'horus-main-management': 'serviceManagement', streaming: 'serviceStreaming', php_fpm: 'serviceStreaming', 'xcvm-independent-lab': 'serviceStreaming', signals: 'serviceConnections', connections: 'serviceConnections', 'xcvm-independent-signals': 'serviceConnections', monitor: 'serviceMonitor', 'xcvm-independent-monitor': 'serviceMonitor', library: 'serviceLibrary', library_sync: 'serviceLibrary', catalog_mirror: 'serviceLibrary', 'xcvm-catalog-mirror': 'serviceLibrary', fanout: 'serviceFanout', 'xcvm-independent-fanout': 'serviceFanout', fanout_sync: 'serviceFanoutSync', 'xcvm-independent-fanout-sync': 'serviceFanoutSync'};
        return text(lookup(names, id, 'serviceOther'));
    }
    function processName(name) {
        if (typeof name !== 'string') return text('unavailable');
        if (/^horus-manage/i.test(name)) return text('serviceManagement');
        if (/^xc_fanout/i.test(name)) return text('serviceFanout');
        if (/XC_VM.*monitor/i.test(name)) return text('serviceMonitor');
        if (/XC_VM.*signals/i.test(name)) return text('serviceConnections');
        return /horus|XC_VM/i.test(name) ? text('processPanel') : label(name);
    }
    function cpuDetails(cpu = {}) {
        const fragment = document.createDocumentFragment(), meters = node('div', undefined, 'sd-meter-grid');
        [['cpuTotal', cpu.total_percent, 'var(--bs-primary, #696cff)'], ['cpuWork', cpu.work_percent, 'var(--bs-primary, #696cff)'], ['cpuIdle', cpu.idle_percent, 'var(--bs-success, #71dd37)'], ['cpuUser', cpu.user_percent, 'var(--bs-info, #03c3ec)'], ['cpuSystem', cpu.system_percent, 'var(--bs-secondary, #8592a3)'], ['cpuSoftirq', cpu.softirq_percent, 'var(--bs-info, #03c3ec)'], ['cpuSteal', cpu.steal_percent, 'var(--bs-warning, #ffab00)'], ['cpuIowait', cpu.iowait_percent, 'var(--bs-danger, #ff3e1d)']].forEach(row => meters.append(meter(...row)));
        fragment.append(meters, node('p', text('cpuBreakdownHelp'), 'sd-help'));
        const loads = Array.isArray(cpu.load) ? cpu.load : [];
        fragment.append(pairs([['loadOne', number(loads[0])], ['loadFive', number(loads[1])], ['loadFifteen', number(loads[2])], ['runningTasks', finite(cpu.running) ? integer.format(cpu.running) : text('unavailable')]], 'sd-facts sd-facts-inline'));
        const cores = list(cpu.cores);
        if (cores.length) {
            const details = node('details', undefined, 'sd-inner-details'); details.dataset.sdPersist = 'cores'; details.append(node('summary', text('perCore')));
            const grid = node('div', undefined, 'sd-core-grid');
            cores.forEach(core => { const cell = node('div', undefined, 'sd-core'), metric = node('strong', percent(core.percent)); metric.dir = 'ltr'; cell.append(node('span', text('core', {id: finite(core.id) ? integer.format(core.id) : '—'})), metric); const track = node('span', undefined, 'sd-core-track'), fill = node('span'); fill.style.width = finite(core.percent) ? Math.min(100, core.percent) + '%' : '0%'; track.append(fill); cell.append(track); grid.append(cell); });
            details.append(grid); fragment.append(details);
        }
        return fragment;
    }
    function libraryDetails(library) {
        if (!library || typeof library !== 'object') return empty('libraryUnavailable');
        const fragment = document.createDocumentFragment();
        const states = {queued: 'jobQueued', running: 'jobRunning', awaiting_approval: 'jobApproval', succeeded: 'jobSucceeded', failed: 'jobFailed', cancelled: 'jobCancelled'};
        const phases = {discover: 'phaseDiscover', review_categories: 'phaseReview', preflight: 'phasePreflight', content: 'phaseContent', catalog_cache: 'phaseCache', artwork: 'phaseArtwork', final_cache: 'phaseCache', completed: 'phaseCompleted'};
        const operations = {preview: 'operationPreview', import: 'operationImport', sync: 'operationSync'};
        const status = node('div', undefined, 'sd-library-status'); status.append(stateBadge(text(lookup(states, library.state, 'unavailable')), library.state === 'failed' ? 'danger' : library.state === 'succeeded' ? 'success' : 'neutral'), node('strong', text(lookup(phases, library.phase, 'unavailable')))); fragment.append(status);
        const facts = [['operation', text(lookup(operations, library.operation, 'unavailable'))], ['libraryProgress', finite(library.done) && finite(library.total) ? text('countOfTotal', {done: integer.format(library.done), total: integer.format(library.total)}) : text('unavailable')], ['libraryUpdated', ageText(library.updated)], ['librarySchedule', finite(library.refresh_minutes) ? library.refresh_minutes > 0 ? text('everyMinutes', {minutes: integer.format(library.refresh_minutes)}) : text('manual') : text('unavailable')]];
        if (library.preflight && finite(library.preflight.done) && finite(library.preflight.total)) facts.push(['libraryPreflight', text('countOfTotal', {done: integer.format(library.preflight.done), total: integer.format(library.preflight.total)})]);
        fragment.append(pairs(facts));
        if (finite(library.done) && finite(library.total) && library.total > 0) { const progress = node('progress'); progress.max = library.total; progress.value = Math.min(library.total, library.done); progress.setAttribute('aria-label', text('libraryProgress')); fragment.append(progress); }
        const counts = library.counts;
        if (counts && typeof counts === 'object') fragment.append(pairs([['live', finite(counts.live) ? integer.format(counts.live) : text('unavailable')], ['movies', finite(counts.movie) ? integer.format(counts.movie) : text('unavailable')], ['series', finite(counts.series) ? integer.format(counts.series) : text('unavailable')], ['episodes', finite(counts.episode) ? integer.format(counts.episode) : text('unavailable')]], 'sd-facts sd-facts-inline'));
        fragment.append(node('p', text('libraryHelp'), 'sd-help')); return fragment;
    }
    function render(diagnostics, meta = {}) {
        if (!meta || typeof meta !== 'object') meta = {};
        const failed = meta.error === true;
        if (finite(meta.server_epoch)) offset = meta.server_epoch - Date.now() / 1000;
        if (!failed) { previous = diagnostics && diagnostics.schema === 1 ? diagnostics : null; previousMeta = meta; }
        const data = previous;
        const currentMeta = failed ? {...previousMeta, error: true} : meta;
        const sampled = data?.sampled_at ?? currentMeta.last_check_ago;
        const sampleAge = age(sampled), offline = currentMeta.online === false, stale = sampleAge !== null && sampleAge > 30;
        const badge = root.querySelector('[data-sd-status]'), freshness = root.querySelector('[data-sd-freshness]');
        root.dataset.status = offline ? 'offline' : failed ? 'error' : !data ? 'unavailable' : stale ? 'stale' : 'fresh';
        if (badge) { badge.textContent = text(offline ? 'offline' : failed ? 'connectionError' : !data ? 'unavailable' : stale ? 'stale' : 'fresh'); badge.className = 'sd-badge sd-badge-' + (offline || failed ? 'danger' : stale ? 'warning' : data ? 'success' : 'neutral'); }
        if (freshness) freshness.textContent = text('sampled', {age: ageText(sampled)});
        const warning = root.querySelector('[data-sd-warning]');
        if (warning) { warning.hidden = !(offline || failed || stale || !data); warning.textContent = text(offline ? 'offlineHelp' : failed ? 'connectionErrorHelp' : stale ? 'staleHelp' : 'unavailableHelp'); }
        root.querySelectorAll('[data-sd-dynamic-age]').forEach(element => { element.textContent = ageText(Number(element.dataset.sdDynamicAge)); });
        if (!data) {
            ['system', 'cpu', 'memory', 'filesystems', 'disks', 'network', 'processes', 'services'].forEach(id => replace(id, 'missing', () => empty()));
        } else {
            const system = data.system || {}, cpu = data.cpu || {}, memory = data.memory || {};
            replace('system', JSON.stringify(system), () => pairs([['operatingSystem', label(system.os_name)], ['kernel', label(system.kernel)], ['architecture', label(system.architecture)], ['cpuModel', label(system.cpu_model)], ['logicalCpus', finite(system.logical_cpus) ? integer.format(system.logical_cpus) : text('unavailable')], ['uptime', duration(system.uptime_seconds)]]));
            replace('cpu', JSON.stringify(cpu), () => cpuDetails(cpu));
            replace('memory', JSON.stringify(memory), () => {
                const fragment = document.createDocumentFragment();
                const used = finite(memory.used_bytes) && finite(memory.total_bytes) && memory.total_bytes > 0 ? memory.used_bytes / memory.total_bytes * 100 : null;
                fragment.append(meter('memoryUsed', used, 'var(--bs-info, #03c3ec)'), pairs([['memoryTotal', bytes(memory.total_bytes)], ['memoryUsed', bytes(memory.used_bytes)], ['memoryAvailable', bytes(memory.available_bytes)], ['memoryCache', bytes(memory.cache_bytes)], ['swapTotal', bytes(memory.swap_total_bytes)], ['swapUsed', bytes(memory.swap_used_bytes)]])); return fragment;
            });
            replace('filesystems', JSON.stringify(data.filesystems), () => table(['mount', 'filesystemType', 'capacity', 'used', 'available', 'usage', 'inodes'], list(data.filesystems).map(row => [label(row.mount), label(row.type), bytes(row.total_bytes), bytes(row.used_bytes), bytes(row.available_bytes), percent(row.used_percent), percent(row.inodes_used_percent)]), 'filesystems'));
            replace('disks', JSON.stringify(data.disks), () => table(['device', 'readRate', 'writeRate', 'readIops', 'writeIops', 'diskAwait', 'diskUtil'], list(data.disks).map(row => [label(row.name), bytes(row.read_bps, true), bytes(row.write_bps, true), number(row.read_iops), number(row.write_iops), finite(row.await_ms) ? number(row.await_ms) + ' ms' : text('unavailable'), percent(row.util_percent)]), 'diskActivity'));
            replace('network', JSON.stringify(data.network), () => table(['interface', 'link', 'linkSpeed', 'networkReceive', 'networkSend', 'networkErrors', 'networkDrops'], list(data.network).map(row => [label(row.name), knownState(row.state), finite(row.speed_mbps) ? number(row.speed_mbps) + ' Mbps' : text('unavailable'), throughput(row.rx_bps), throughput(row.tx_bps), isolate(text('receiveSend', {receive: number(row.rx_errors), send: number(row.tx_errors)}), 'ltr'), isolate(text('receiveSend', {receive: number(row.rx_drops), send: number(row.tx_drops)}), 'ltr')]), 'network'));
            replace('processes', JSON.stringify([data.processes, data.processes_sampled_at]), () => {
                const fragment = document.createDocumentFragment(), ageLabel = node('span', ageText(data.processes_sampled_at)); ageLabel.dataset.sdDynamicAge = String(data.processes_sampled_at ?? '');
                const help = node('p', undefined, 'sd-help'); help.append(node('span', text('processCpuHelp') + ' '), ageLabel); fragment.append(help);
                fragment.append(table(['process', 'pid', 'hostCpu', 'coreCpu', 'residentMemory'], list(data.processes).slice(0, 12).map(row => [processName(row.name), finite(row.pid) ? integer.format(row.pid) : text('unavailable'), percent(row.cpu_host_percent), finite(row.cpu_core_percent) ? number(row.cpu_core_percent) + '%' : text('unavailable'), bytes(row.rss_bytes)]), 'processes')); return fragment;
            });
            replace('services', JSON.stringify([data.services, data.services_sampled_at]), () => {
                const fragment = document.createDocumentFragment(), ageLabel = node('span', ageText(data.services_sampled_at)); ageLabel.dataset.sdDynamicAge = String(data.services_sampled_at ?? '');
                const help = node('p', undefined, 'sd-help'); help.append(node('span', text('serviceHelp') + ' '), ageLabel); fragment.append(help);
                fragment.append(table(['service', 'state'], list(data.services).map(row => [serviceName(row.id), stateBadge(knownState(row.state), row.state === 'active' ? 'success' : row.state === 'failed' ? 'danger' : 'neutral')]), 'services')); return fragment;
            });
        }
        // A missing library snapshot must clear a previous MAIN job on old nodes.
        const library = failed ? previousMeta.library : meta.library;
        replace('library', JSON.stringify([library, Math.floor(Date.now() / 1000 / 10)]), () => libraryDetails(library));
    }
    window.ServerDiagnostics = {render};
    render(config.initial?.diagnostics, config.initial?.meta || {});
})();
