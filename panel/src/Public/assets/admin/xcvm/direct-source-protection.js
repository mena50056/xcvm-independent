(function (global) {
    'use strict';

    function normalize(directSource, directProxy, action) {
        var source = !!directSource, proxy = !!directProxy;
        if (action === 'source' && !source) proxy = false;
        else if (proxy) source = true;
        return {direct_source: source, direct_proxy: proxy};
    }

    function inspect(nodes, serverIds) {
        var allowed = new Set((serverIds || []).map(String));
        var ids = [], seen = new Set(), invalid = false;
        (Array.isArray(nodes) ? nodes : []).forEach(function (node) {
            if (node && String(node.id) === 'source' && String(node.parent) === '#') return;
            if (!node || !/^[1-9][0-9]*$/.test(String(node.id))) {
                invalid = true;
                return;
            }
            var id = String(node.id);
            ids.push(id);
            if (!allowed.has(id) || seen.has(id) || String(node.parent) !== 'source') invalid = true;
            seen.add(id);
        });
        return {
            ids: ids,
            valid: ids.length > 0 && !invalid,
            error: invalid ? 'direct_proxy_server_invalid' : (ids.length ? null : 'direct_proxy_server_required')
        };
    }

    function savedItemId(value) {
        if (typeof value !== 'string' && typeof value !== 'number') return null;
        var text = String(value);
        if (!/^[1-9][0-9]{0,9}$/.test(text) || Number(text) > 2147483647) return null;
        return text;
    }

    function bind(config) {
        var form = config.form;
        var source = form.querySelector('#direct_source');
        var proxy = form.querySelector('#direct_proxy');
        var status = form.querySelector('#direct-protection-status');
        var statusText = status && status.querySelector('[data-protection-status]');
        var messages = config.messages || {};
        var automaticMain = false;

        function tree() {
            try { return config.tree(); } catch (_) { return null; }
        }
        function selection() {
            var instance = tree(), nodes = [];
            if (instance) {
                try { nodes = instance.get_json('source', {flat: true}); } catch (_) {}
            }
            return inspect(nodes, config.serverIds);
        }
        function openServers() {
            var tab = form.querySelector('[data-bs-target="#tab-server"]');
            if (tab && global.bootstrap && global.bootstrap.Tab) global.bootstrap.Tab.getOrCreateInstance(tab).show();
            var container = form.querySelector('#server_tree');
            if (container) {
                container.setAttribute('tabindex', '-1');
                container.focus({preventScroll: true});
                container.scrollIntoView({block: 'center', behavior: 'smooth'});
            }
        }
        function errorMessage(code) {
            return messages[code === 'direct_proxy_server_invalid' ? 'invalid' : 'required'] || '';
        }
        function refresh() {
            if (!status) return;
            status.hidden = !proxy.checked;
            if (!proxy.checked) return;
            var current = selection();
            statusText.textContent = current.valid
                ? (automaticMain ? messages.mainSelected : String(messages.selected || '').replace('{count}', current.ids.length))
                : errorMessage(current.error);
            status.classList.toggle('text-warning', !current.valid);
            status.classList.toggle('text-body-secondary', current.valid);
        }
        function apply(action) {
            var state = normalize(source.checked, proxy.checked, action);
            source.checked = state.direct_source;
            proxy.checked = state.direct_proxy;
            if (state.direct_source) {
                var symlink = form.querySelector('#movie_symlink');
                if (symlink) symlink.checked = false;
            }
            if (config.update) config.update();
            if (action === 'proxy' && proxy.checked) {
                var instance = tree(), current = selection();
                if (instance && current.error === 'direct_proxy_server_required' && config.mainId > 0) {
                    var main = instance.get_node(String(config.mainId));
                    if (main && instance.move_node(main.id, 'source', 'last') !== false) automaticMain = true;
                }
            }
            if (!proxy.checked) automaticMain = false;
            refresh();
        }
        function validate() {
            apply('init');
            if (!proxy.checked) return true;
            var current = selection();
            if (current.valid) return true;
            if (config.notify) config.notify(errorMessage(current.error));
            openServers();
            return false;
        }
        function handleResponse(response) {
            var code = response && response.data && response.data.error;
            if (code === 'direct_proxy_cache_failed') {
                var savedId = savedItemId(response.data.insert_id);
                var edit = form.querySelector('input[name="edit"]');
                // A failed cache refresh follows a successful database write.
                // Retrying a new form must edit that row instead of adding it again.
                if (savedId && (!edit || !savedItemId(edit.value))) {
                    if (!edit) {
                        edit = (form.ownerDocument || global.document).createElement('input');
                        edit.type = 'hidden';
                        edit.name = 'edit';
                        form.appendChild(edit);
                    }
                    edit.value = savedId;
                }
                if (config.notify) config.notify(messages.cacheFailed);
                if (status) {
                    status.hidden = false;
                    statusText.textContent = messages.cacheFailed;
                    status.classList.add('text-warning');
                    status.classList.remove('text-body-secondary');
                }
                return true;
            }
            if (code !== 'direct_proxy_server_required' && code !== 'direct_proxy_server_invalid') return false;
            if (config.notify) config.notify(errorMessage(code));
            openServers();
            return true;
        }

        source.addEventListener('change', function () { apply('source'); });
        proxy.addEventListener('change', function () { apply('proxy'); });
        var choose = form.querySelector('[data-protection-servers]');
        if (choose) choose.addEventListener('click', openServers);
        if (global.jQuery) {
            global.jQuery(form.querySelector('#server_tree')).on('ready.jstree changed.jstree move_node.jstree', function () {
                automaticMain = false;
                refresh();
            });
        }
        apply('init');
        return {validate: validate, handleResponse: handleResponse, refresh: refresh};
    }

    global.DirectSourceProtection = {normalize: normalize, inspect: inspect, bind: bind};
})(typeof window !== 'undefined' ? window : globalThis);
