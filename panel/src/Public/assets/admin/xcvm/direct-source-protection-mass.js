(function (global) {
    'use strict';

    function normalizeIntent(value, action) {
        var state = {
            sourceActive: !!value.sourceActive,
            source: !!value.source,
            proxyActive: !!value.proxyActive,
            proxy: !!value.proxy
        };
        if ((action === 'proxy' || action === 'proxyActive') && state.proxyActive && state.proxy) {
            state.sourceActive = true;
            state.source = true;
        } else if (state.sourceActive && !state.source) {
            state.proxyActive = true;
            state.proxy = false;
        } else if (state.proxyActive && state.proxy) {
            state.sourceActive = true;
            state.source = true;
        }
        return state;
    }

    function bind(config) {
        var form = config.form, messages = config.messages;
        var source = form.querySelector('#direct_source');
        var sourceActive = form.querySelector('#c_direct_source');
        var proxy = form.querySelector('#direct_proxy');
        var proxyActive = form.querySelector('#c_direct_proxy');
        var serversActive = form.querySelector('#c_server_tree');
        var serverType = form.querySelector('#server_type');
        var summary = form.querySelector('#mass-protection-summary');
        var mainButton = form.querySelector('#mass-protection-main');
        var mainHelp = form.querySelector('#mass-protection-main-help');
        var mainStatus = form.querySelector('#mass-server-change-summary');
        var sourceBeforeProtection = null;
        var protectionWasEnabled = false;

        function current() {
            return {sourceActive: sourceActive.checked, source: source.checked, proxyActive: proxyActive.checked, proxy: proxy.checked};
        }
        function tree() {
            try { return config.tree(); } catch (_) { return null; }
        }
        function nodes() {
            var instance = tree();
            if (!instance) return [];
            try { return instance.get_json('source', {flat: true}); } catch (_) { return []; }
        }
        function openTab(target) {
            var button = form.querySelector('[data-bs-target="' + target + '"]');
            if (button && global.bootstrap && global.bootstrap.Tab) global.bootstrap.Tab.getOrCreateInstance(button).show();
            var panel = form.querySelector(target);
            if (panel) {
                panel.setAttribute('tabindex', '-1');
                panel.focus({preventScroll: true});
                panel.scrollIntoView({block: 'center', behavior: 'smooth'});
            }
        }
        function notify(message) {
            if (config.notify) config.notify(message);
        }
        function refresh(action) {
            var enabled = proxyActive.checked && proxy.checked;
            if ((action === 'proxy' || action === 'proxyActive') && enabled && !protectionWasEnabled) {
                sourceBeforeProtection = {active: sourceActive.checked, checked: source.checked};
            }
            if (!enabled && protectionWasEnabled && sourceBeforeProtection) {
                sourceActive.checked = sourceBeforeProtection.active;
                source.checked = sourceBeforeProtection.checked;
                sourceBeforeProtection = null;
            }
            var state = normalizeIntent(current(), action);
            sourceActive.checked = state.sourceActive;
            source.checked = state.source;
            proxyActive.checked = state.proxyActive;
            proxy.checked = state.proxy;
            source.disabled = !state.sourceActive;
            proxy.disabled = !state.proxyActive;
            protectionWasEnabled = state.proxyActive && state.proxy;
            summary.textContent = !state.proxyActive ? messages.massUnchanged : (state.proxy ? messages.massEnableHelp : messages.massDisableHelp);
            if (mainButton) mainButton.hidden = !protectionWasEnabled || !(config.mainId > 0);
            if (mainHelp) mainHelp.hidden = !protectionWasEnabled || !(config.mainId > 0);
        }
        function sourceChanged(action) {
            sourceBeforeProtection = null;
            refresh(action);
        }
        function addMain() {
            if (!proxyActive.checked || !proxy.checked || !(config.mainId > 0)) return;
            var instance = tree(), main = instance && instance.get_node(String(config.mainId));
            if (!main || (String(main.parent) !== 'source' && instance.move_node(main.id, 'source', 'last') === false)) {
                notify(messages.massRequired);
                openTab('#movie-servers');
                return;
            }
            serversActive.checked = true;
            serversActive.dispatchEvent(new Event('change', {bubbles: true}));
            serverType.disabled = false;
            serverType.value = 'ADD';
            if (global.jQuery) global.jQuery(serverType).trigger('change.select2');
            if (mainStatus) {
                mainStatus.hidden = false;
                mainStatus.textContent = messages.massMainAdded;
            }
            openTab('#movie-servers');
        }
        function validate() {
            refresh('init');
            if (!proxyActive.checked || !proxy.checked || !serversActive.checked || serverType.value === 'DEL') return true;
            var intent = global.DirectSourceProtection.inspect(nodes(), config.serverIds);
            // ADD may keep existing assignments; the backend checks each movie's
            // final server set. Empty SET would remove all assignments outright.
            if (intent.error === 'direct_proxy_server_required' && serverType.value === 'ADD') return true;
            if (intent.valid) return true;
            notify(intent.error === 'direct_proxy_server_required' ? messages.massRequired : messages.invalid);
            openTab('#movie-servers');
            return false;
        }
        function prepare(data) {
            refresh('init');
            [['direct_source', sourceActive, source], ['direct_proxy', proxyActive, proxy]].forEach(function (field) {
                data.delete(field[0]);
                data.delete('c_' + field[0]);
                if (field[1].checked) {
                    data.set('c_' + field[0], '1');
                    if (field[2].checked) data.set(field[0], '1');
                }
            });
            return data;
        }
        function handleResponse(response) {
            var code = response && response.data && response.data.error;
            var text = {
                direct_proxy_server_required: messages.massRequired,
                direct_proxy_server_invalid: messages.invalid,
                direct_proxy_movies_only: messages.massMoviesOnly,
                direct_proxy_save_failed: messages.massSaveFailed,
                direct_proxy_cache_failed: messages.massCacheFailed,
                direct_proxy_followup_failed: messages.massFollowupFailed
            }[code];
            if (!text) return false;
            notify(text);
            if (code === 'direct_proxy_server_required' || code === 'direct_proxy_server_invalid') openTab('#movie-servers');
            if (code === 'direct_proxy_movies_only') openTab('#movie-selection');
            return true;
        }
        function clearMainStatus() {
            if (mainStatus) mainStatus.hidden = true;
        }

        source.addEventListener('change', function () { sourceChanged('source'); });
        sourceActive.addEventListener('change', function () { sourceChanged('sourceActive'); });
        proxy.addEventListener('change', function () { refresh('proxy'); });
        proxyActive.addEventListener('change', function () { refresh('proxyActive'); });
        serversActive.addEventListener('change', clearMainStatus);
        serverType.addEventListener('change', clearMainStatus);
        var treeElement = form.querySelector('#server_tree');
        if (treeElement && global.jQuery) global.jQuery(treeElement).on('move_node.jstree', clearMainStatus);
        if (mainButton) mainButton.addEventListener('click', addMain);
        refresh('init');
        return {validate: validate, prepare: prepare, handleResponse: handleResponse, refresh: refresh};
    }

    global.DirectSourceProtectionMass = {normalizeIntent: normalizeIntent, bind: bind};
})(typeof window !== 'undefined' ? window : globalThis);
