(() => {
    'use strict';
    const root = document.getElementById('activation-center');
    if (!root) return;
    const config = JSON.parse(document.getElementById('activation-bootstrap').textContent);
    const text = key => config.text[key] || key;
    const $ = id => document.getElementById(id);
    const form = $('activation-form'), routes = $('activation-routes'), dialog = $('activation-install');
    let nodes = config.data.nodes || [], options = config.data.options || {}, installationJobs = config.data.installations || [], current = null, job = null;
    let busy = false, statusTimer = null, leaving = false, statusBusy = false, navigationEpoch = 0;
    const element = (tag, value, className) => { const node = document.createElement(tag); if (value !== undefined) node.textContent = value; if (className) node.className = className; return node; };
    const button = (key, action, parent, className = 'btn btn-sm btn-outline-secondary') => { const node = element('button', text(key), className); node.type = 'button'; node.dataset.action = action; parent.append(node); return node; };
    const message = (value, error = false) => { $('activation-message').textContent = value; $('activation-message').setAttribute('role', error ? 'alert' : 'status'); };
    const field = (parent, key, value = '', type = 'text') => { const label = element('label', text(key)), input = document.createElement('input'); input.className = 'form-control'; input.name = key; input.type = type; if (type === 'checkbox') { input.checked = !!value; label.className = 'activation-check'; } else input.value = value; label.append(input); parent.append(label); return input; };
    const select = (parent, key, choices, selected = '', multiple = false) => { const label = element('label', text(key)), input = document.createElement('select'); input.name = key; input.className = 'form-select'; input.multiple = multiple; choices.forEach(choice => { const option = element('option', choice.label); option.value = String(choice.value); option.selected = multiple ? selected.map(String).includes(option.value) : String(selected) === option.value; input.append(option); }); label.append(input); parent.append(label); return input; };
    const values = selectNode => [...selectNode.selectedOptions].map(option => Number(option.value));
    const details = data => { $('activation-details').hidden = false; $('activation-details').textContent = JSON.stringify(data, null, 2); };
    async function request(operation, data = {}, read = false) {
        const parameters = new URLSearchParams({ sub: operation, ...data });
        if (!read) parameters.set('csrf', config.csrf);
        const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), operation === 'install_prepare' ? 90000 : 45000);
        try {
            const response = await fetch('./api?action=activation_servers' + (read ? '&' + parameters : ''), { method: read ? 'GET' : 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest', ...(read ? {} : { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' }) }, body: read ? undefined : parameters, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
            const answer = await response.json();
            if (!response.ok || answer.result !== true) throw new Error(answer.error || text('error'));
            return answer;
        } finally { clearTimeout(timeout); }
    }
    async function action(callback) {
        if (busy) return;
        busy = true; root.setAttribute('aria-busy', 'true');
        try { await callback(); } catch (error) { message(error.name === 'AbortError' ? text('unknown') : error.message, true); }
        finally { busy = false; root.removeAttribute('aria-busy'); }
    }
    function serverChoice() { return (options.servers || []).find(server => server.id === Number(form.elements.server_id.value)); }
    function defaultPort(protocol) { const server = serverChoice(), existing = server && server.kind !== 'main'; return protocol === 'http' ? existing ? 8081 : 80 : existing ? 8444 : 443; }
    function canonicalHost(value) { const host = value.trim(); try { return new URL('http://' + (host.includes(':') && !host.startsWith('[') ? '[' + host + ']' : host)).hostname.replace(/^\[|\]$/g, '').replace(/\.$/, '').toLowerCase(); } catch { return host.replace(/^\[|\]$/g, '').replace(/\.$/, '').toLowerCase(); } }
    const identity = route => JSON.stringify([canonicalHost(route.host), route.protocol || 'https', Number(route.port), route.path.trim()]);
    const nativeClientPaths = ['/api/active', '/api/login', '/api/active_codes', '/api/active_code', '/active_codes.php', '/active_code.php'];
    function requiresTls(node) { return (node && node.routes || []).some(route => (route.protocol || 'https') === 'https'); }
    function configureInstallTls(uncertain = false) {
        const needed = requiresTls(current), installForm = $('activation-install-form');
        $('activation-tls-notice').textContent = text(needed ? 'tls_notice' : 'http_install_notice');
        for (const name of ['tls_cert_file', 'tls_key_file']) { const input = installForm.elements[name]; input.parentElement.hidden = uncertain || !needed; input.disabled = uncertain || !needed; input.required = !uncertain && needed && current.install_mode === 'fresh'; if (!needed) input.value = ''; }
    }
    function updateTarget() {
        const server = serverChoice();
        if (server) form.elements.server_ip.value = server.ip;
        form.elements.server_ip.readOnly = !!server || !!current;
        form.elements.server_id.disabled = !!current;
        $('activation-target-notice').textContent = text(server && server.kind === 'main' ? 'main_notice' : 'port_notice');
        [...routes.children].forEach(card => card.activationTargetChanged && card.activationTargetChanged());
    }
    function addRoute(route = {}) {
        if (routes.children.length >= 64) return;
        const card = element('section', undefined, 'activation-route'); card.dataset.routeId = route.id || '';
        const toolbar = element('div', undefined, 'activation-toolbar'); card.append(toolbar);
        field(toolbar, 'enabled', route.enabled || false, 'checkbox'); const pairButton = button('same_route_http', 'pair-route', toolbar, 'btn btn-sm btn-outline-primary'); button('remove', 'remove-route', toolbar);
        const grid = element('div', undefined, 'activation-grid'); card.append(grid);
        field(grid, 'name', route.name || '').maxLength = 100;
        const host = field(grid, 'host', route.host || form.elements.server_ip.value); host.required = true;
        const protocol = select(grid, 'protocol', [{ value: 'https', label: 'HTTPS' }, { value: 'http', label: 'HTTP' }], route.protocol || 'https');
        let automaticPort = !route.port || Number(route.port) === defaultPort(protocol.value);
        const port = field(grid, 'port', route.port || defaultPort(protocol.value), 'number'); port.min = 1; port.max = 65535; port.required = true;
        const path = field(grid, 'path', route.path || '/activation'); path.required = true; path.maxLength = 200;
        const backend = select(grid, 'backend', ['native_rest', 'native_trend_v1', 'imported_trend_v1'].map(value => ({ value, label: value })), route.backend || 'native_rest');
        const scope = select(grid, 'scope', [{ value: 'all', label: text('all') }, { value: 'groups', label: text('selected') }], route.scope || 'all');
        const groups = select(grid, 'groups', (options.native_groups || []).map(group => ({ value: group.id, label: '#' + group.id + ' · ' + group.name })), route.group_ids || [], true);
        const contexts = select(grid, 'context', [{ value: '', label: text('choose') }, ...(options.imported_contexts || []).map(context => ({ value: context.context_id || context.id, label: context.label }))], route.context_id || '');
        const pools = select(grid, 'pools', [], route.pool_ids || [], true);
        const key = field(grid, 'key_ref', route.key_ref || ''), certificate = field(grid, 'certificate', route.tls_certificate || 'auto');
        certificate.maxLength = 64; key.maxLength = 64;
        const transportNotice = element('p', text('http_notice'), 'activation-note'); card.append(transportNotice);
        const preview = element('output', '', 'activation-route-url'); preview.dir = 'ltr'; preview.setAttribute('aria-label', text('url_preview')); card.append(preview);
        function updateUrl() { const standard = protocol.value === 'http' ? 80 : 443, authority = host.value.trim(), displayHost = authority.includes(':') && !authority.startsWith('[') ? '[' + authority + ']' : authority; preview.textContent = authority ? protocol.value + '://' + displayHost + (Number(port.value) === standard ? '' : ':' + port.value) + path.value.trim() : ''; const server = serverChoice(), replacesClientRedirect = server && server.kind === 'main' && nativeClientPaths.includes(path.value.trim()); transportNotice.textContent = text('http_notice') + (replacesClientRedirect ? ' ' + text('main_http_override') : ''); }
        function updateTransport() { if (automaticPort) port.value = defaultPort(protocol.value); certificate.parentElement.hidden = protocol.value !== 'https'; transportNotice.hidden = protocol.value !== 'http'; pairButton.textContent = text(protocol.value === 'http' ? 'same_route_https' : 'same_route_http'); updateUrl(); }
        protocol.addEventListener('change', updateTransport); port.addEventListener('input', () => { automaticPort = false; updateUrl(); }); host.addEventListener('input', updateUrl); path.addEventListener('input', updateUrl);
        card.activationTargetChanged = updateTransport;
        function updatePools(selected = []) { pools.replaceChildren(); (options.imported_pools || []).filter(pool => pool.context_id === contexts.value).forEach(pool => { const option = element('option', '#' + pool.id + ' · ' + pool.name); option.value = pool.id; option.selected = selected.map(String).includes(String(pool.id)); pools.append(option); }); }
        function updatePolicy() {
            const imported = backend.value === 'imported_trend_v1', limited = scope.value === 'groups';
            groups.parentElement.hidden = imported || !limited; contexts.parentElement.hidden = !imported; pools.parentElement.hidden = !imported || !limited;
            key.parentElement.hidden = backend.value === 'native_rest';
            contexts.required = imported;
            if (!key.value && backend.value === 'native_trend_v1') key.value = 'native';
            if (!key.value && imported) key.value = 'legacy';
        }
        backend.addEventListener('change', updatePolicy); scope.addEventListener('change', updatePolicy); contexts.addEventListener('change', () => updatePools());
        updatePools(route.pool_ids || []); updatePolicy(); updateTransport();
        card.querySelectorAll('[name]').forEach(input => { input.name = 'route_' + input.name; });
        routes.append(card);
        card.activationValue = () => {
            const imported = backend.value === 'imported_trend_v1', limited = scope.value === 'groups';
            const groupIds = !imported && limited ? values(groups) : [], poolIds = imported && limited ? values(pools) : [];
            if (limited && !(imported ? poolIds : groupIds).length) throw new Error(text('scope_notice'));
            return { id: card.dataset.routeId, name: grid.querySelector('[name=route_name]').value, host: host.value.trim(), protocol: protocol.value, port: Number(port.value), path: path.value.trim(), backend: backend.value, scope: scope.value, group_ids: groupIds, context_id: imported ? contexts.value : null, pool_ids: poolIds, key_ref: backend.value === 'native_rest' ? null : key.value.trim() || null, enabled: toolbar.querySelector('input').checked, tls_certificate: certificate.value.trim() || 'auto' };
        };
        card.activationIdentity = () => identity({ host: host.value, protocol: protocol.value, port: port.value, path: path.value });
        card.activationPair = () => {
            const invalid = [...card.querySelectorAll('input,select')].find(input => !input.checkValidity()); if (invalid) { invalid.reportValidity(); return; }
            const value = card.activationValue(), opposite = value.protocol === 'http' ? 'https' : 'http', peer = { ...value, id: '', protocol: opposite, port: defaultPort(opposite) };
            const server = serverChoice();
            if (opposite === 'https' && server && server.kind === 'main' && canonicalHost(value.host) === canonicalHost(server.ip) && nativeClientPaths.includes(value.path)) throw new Error(text('pair_main_reserved'));
            if ([...routes.children].some(other => other.activationIdentity() === identity(peer))) throw new Error(text('pair_exists'));
            if (!addRoute(peer)) throw new Error(text('route_limit')); message('');
        };
        return card;
    }
    function renderNodes() {
        const list = $('activation-nodes'); list.replaceChildren();
        if (!nodes.length) list.append(element('p', text('empty')));
        nodes.forEach(node => { const item = element('button', undefined, 'activation-node'); item.type = 'button'; item.dataset.action = 'edit'; item.dataset.id = node.id; item.setAttribute('aria-current', String(current && current.id === node.id || false)); item.append(element('strong', node.name), element('small', node.server_ip + ' · ' + text(node.ready && node.applied_revision === node.revision ? 'ready' : node.enabled ? 'pending' : 'offline'))); list.append(item); });
    }
    function edit(node) {
        current = node || null; form.reset(); form.elements.name.value = node ? node.name : ''; form.elements.server_ip.value = node ? node.server_ip : '';
        const serverSelect = form.elements.server_id; serverSelect.replaceChildren();
        [{ id: '', name: text('fresh') }, ...(options.servers || [])].forEach(server => { const option = element('option', server.name); option.value = server.id; option.selected = String(node && node.server_id || '') === String(server.id); serverSelect.append(option); });
        form.elements.enabled.checked = !!(node && node.enabled);
        routes.replaceChildren(); (node ? node.routes : []).forEach(addRoute);
        const limits = $('activation-limits'); limits.replaceChildren();
        const defaults = { max_concurrency: 16, requests_per_second: 20, burst: 40, timeout_seconds: 20 };
        Object.entries(defaults).forEach(([key, value]) => { const input = field(limits, key, node && node.limits ? node.limits[key] : value, 'number'); input.min = 1; input.max = { max_concurrency: 64, requests_per_second: 100, burst: 200, timeout_seconds: 30 }[key]; input.required = true; });
        const actions = $('activation-node-actions'); actions.replaceChildren();
        if (node) { button(node.enabled ? 'disable' : 'enable', 'toggle', actions); button('diagnose', 'diagnose', actions); button('history', 'history', actions); const pending = installationJobs.find(item => item.activation_id === node.id); button(node.target_role === 'main' ? 'local' : pending ? (pending.state === 'unknown' ? 'reconcile' : 'review') : 'install', node.target_role === 'main' ? 'apply_local' : 'install', actions); }
        $('activation-details').hidden = true; updateTarget(); renderNodes();
    }
    async function refresh(keep = true) { const answer = await request('list', {}, true); nodes = answer.nodes; options = answer.options; installationJobs = answer.installations || []; edit(keep && current ? nodes.find(node => node.id === current.id) : null); }
    function showJob(value) {
        job = value; installationJobs = installationJobs.filter(item => item.activation_id !== job.activation_id); if (['review', 'queued', 'running', 'unknown'].includes(job.state)) installationJobs.push(job);
        const uncertain = job.state === 'unknown';
        $('activation-review').hidden = false; $('activation-plan').textContent = JSON.stringify({ fingerprint: job.fingerprint, target_ip: job.target_ip, ssh_port: job.ssh_port, ...job.plan, ...(job.reconciliation ? { reconciliation: job.reconciliation } : {}) }, null, 2);
        $('activation-install-state').textContent = job.state === 'unknown' ? text('unknown') : job.state + (job.result ? ' · ' + job.result : '');
        dialog.querySelector('[data-action=confirm]').disabled = job.state !== 'review' && !(uncertain && job.reconciliation && job.reconciliation.evidence.safe_to_close);
        dialog.querySelector('[data-action=confirm]').textContent = text(uncertain ? 'reconcile_accept' : 'confirm');
        dialog.querySelector('[data-action=cancel]').disabled = !['review', 'queued'].includes(job.state);
        const installForm = $('activation-install-form'); installForm.hidden = !uncertain;
        installForm.querySelector('button[type=submit]').textContent = text(uncertain ? 'reconcile' : 'prepare');
        installForm.elements.ssh_port.readOnly = uncertain; installForm.elements.expected_hostkey.readOnly = uncertain;
        if (uncertain) { installForm.elements.ssh_port.value = job.ssh_port || 22; installForm.elements.expected_hostkey.value = job.fingerprint; }
        configureInstallTls(uncertain);
        renderNodes();
        scheduleStatus();
    }
    function stopStatus() { clearTimeout(statusTimer); statusTimer = null; }
    function scheduleStatus() { stopStatus(); if (!leaving && !document.hidden && job && ['queued', 'running'].includes(job.state)) statusTimer = setTimeout(pollStatus, 5000); }
    async function pollStatus() {
        if (statusBusy || leaving || document.hidden || !job) return;
        statusBusy = true;
        try { const answer = await request('install_status', { job_id: job.id }, true); showJob(answer.installation); }
        catch (error) { $('activation-install-state').textContent = error.message; }
        finally { statusBusy = false; scheduleStatus(); }
    }
    form.addEventListener('submit', event => { event.preventDefault(); action(async () => {
        const profile = { name: form.elements.name.value.trim(), server_id: form.elements.server_id.value ? Number(form.elements.server_id.value) : null, server_ip: form.elements.server_ip.value.trim(), enabled: form.elements.enabled.checked, routes: [...routes.children].map(card => card.activationValue()), limits: Object.fromEntries([...$('activation-limits').querySelectorAll('input')].map(input => [input.name, Number(input.value)])) };
        const answer = await request('save', { id: current ? current.id : 0, revision: current ? current.revision : '', profile: JSON.stringify(profile) });
        current = answer.node; await refresh(); message(text('saved'));
    }); });
    form.elements.server_id.addEventListener('change', updateTarget);
    $('activation-key-form').addEventListener('submit', event => { event.preventDefault(); action(async () => { const keyForm = event.target, key = keyForm.elements.wire_key.value; keyForm.elements.wire_key.value = ''; await request('key', { key_ref: keyForm.elements.key_ref.value, wire_key: key }); message(text('saved')); }); });
    $('activation-install-form').addEventListener('submit', event => { event.preventDefault(); action(async () => {
        const installForm = event.target, fields = Object.fromEntries(new FormData(installForm)); installForm.elements.root_password.value = '';
        const answer = job && job.state === 'unknown' ? await request('install_reconcile', { job_id: job.id, token: job.token, root_password: fields.root_password }) : await request('install_prepare', { id: current.id, revision: current.revision, ...fields }); delete fields.root_password; $('activation-reviewed').checked = false; showJob(answer.installation);
    }); });
    root.addEventListener('click', event => { const target = event.target.closest('[data-action]'); if (!target || busy) return; const op = target.dataset.action;
        if (op === 'new') return edit(null);
        if (op === 'edit') return edit(nodes.find(node => node.id === Number(target.dataset.id)));
        if (op === 'add-route') return addRoute();
        if (op === 'pair-route') return action(async () => target.closest('.activation-route').activationPair());
        if (op === 'remove-route') return target.closest('.activation-route').remove();
        if (op === 'close') { dialog.close(); return; }
        if (op === 'install') { job = installationJobs.find(item => item.activation_id === current.id) || null; stopStatus(); $('activation-review').hidden = true; $('activation-install-state').textContent = ''; $('activation-reviewed').checked = false; const installForm = $('activation-install-form'); installForm.hidden = false; installForm.elements.root_password.value = ''; installForm.elements.ssh_port.readOnly = false; installForm.elements.expected_hostkey.readOnly = false; installForm.querySelector('button[type=submit]').textContent = text('prepare'); configureInstallTls(); if (job) showJob(job); if (dialog.showModal) dialog.showModal(); else dialog.setAttribute('open', ''); return; }
        action(async () => {
            if (op === 'refresh') return refresh();
            if (op === 'toggle') { const answer = await request('toggle', { id: current.id, revision: current.revision, enabled: current.enabled ? '0' : '1' }); current = answer.node; await refresh(); return message(text('saved')); }
            if (['diagnose', 'history', 'apply_local'].includes(op)) return details(await request(op, { id: current.id, ...(op === 'apply_local' ? { revision: current.revision } : {}) }, op !== 'apply_local'));
            if (op === 'confirm') { if (!$('activation-reviewed').checked || !job || !['review', 'unknown'].includes(job.state)) return; showJob((await request(job.state === 'unknown' ? 'install_reconcile_accept' : 'install_confirm', { job_id: job.id, token: job.token })).installation); }
            if (op === 'cancel' && job) showJob((await request('install_cancel', { job_id: job.id, token: job.token })).installation);
        });
    });
    document.addEventListener('visibilitychange', () => { if (document.hidden) stopStatus(); else scheduleStatus(); });
    window.addEventListener('pagehide', () => { leaving = true; stopStatus(); });
    window.addEventListener('pageshow', () => { leaving = false; scheduleStatus(); });
    if (window.navigation && typeof window.navigation.addEventListener === 'function') window.navigation.addEventListener('navigate', event => { if (event.destination.sameDocument || event.downloadRequest != null) return; const owner = ++navigationEpoch; leaving = true; stopStatus(); if (event.signal) event.signal.addEventListener('abort', () => { if (owner === navigationEpoch) { leaving = false; scheduleStatus(); } }, { once: true }); });
    edit(null);
})();
