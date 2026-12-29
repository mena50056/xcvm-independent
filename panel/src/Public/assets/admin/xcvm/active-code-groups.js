(function () {
    'use strict';
    const configNode = document.getElementById('active-code-groups-config');
    if (!configNode) return;
    const c = JSON.parse(configNode.textContent), t = c.labels, root = document.getElementById('active-code-groups');
    const find = id => document.getElementById(id), editor = find('active-code-group-form'), generator = find('active-code-group-generate-form');
    let groups = [], page = 0, listVersion = 0, generated = '', selectedGroup = null;
    const pageSize = 40;
    const node = (tag, className, text) => { const el = document.createElement(tag); if (className) el.className = className; if (text !== undefined) el.textContent = String(text); return el; };
    const paused = group => group.archived === true || group.archived === 1 || group.archived === '1';
    const can = (group, action) => group.origin === 'native' && group.capabilities?.[action] === true && (action === 'generate' ? c.canCreate : c.canEdit);
    function notice(message, error = false) { const el = find('acg-notice'); el.textContent = message; el.classList.toggle('error', error); el.hidden = false; }
    function busy(form, enabled) { form.querySelectorAll('button,input,select,textarea').forEach(el => { if (enabled) { el.dataset.acgDisabled = el.disabled ? '1' : '0'; el.disabled = true; } else { el.disabled = el.dataset.acgDisabled === '1'; delete el.dataset.acgDisabled; } }); }
    async function post(action, fields) {
        const body = new URLSearchParams({action, csrf: c.csrf, ...fields});
        const response = await fetch('./api', {method:'POST', credentials:'same-origin', headers:{'X-Requested-With':'XMLHttpRequest'}, body});
        let result; try { result = await response.json(); } catch (_) { throw new Error(t.failed); }
        if (!response.ok || result.result !== true) {const common={INVALID_REQUEST:t.invalid_request,NO_PERMISSIONS:t.no_permissions,INVALID_GROUP:t.invalid_group};throw new Error(common[result.error] || (typeof result.message === 'string' && result.message.trim() !== '' && result.message.length <= 500 ? result.message : t.failed + (typeof result.error === 'string' && /^[A-Z0-9_]+$/.test(result.error) ? ' (' + result.error + ')' : '')));}
        return result;
    }
    const request = (sub, data = {}) => post(c.groupsAction, {sub, data:JSON.stringify(data)});
    function metrics() {
        const all = groups.reduce((out, g) => { for (const key of ['total','stock','active','expired']) out[key] += Number(g.counts?.[key]) || 0; return out; }, {total:0,stock:0,active:0,expired:0});
        const target = find('acg-metrics'); target.replaceChildren();
        for (const [key, value] of [['group_count',groups.length],...Object.entries(all)]) { const item = node('div','acg-metric'); item.append(node('strong','',value.toLocaleString()),node('span','',t[key])); target.append(item); }
    }
    function button(label, action, id, className = 'btn-label-secondary') { const el = node('button','btn btn-sm ' + className,label); el.type = 'button'; el.dataset.action = action; el.dataset.id = String(id); return el; }
    function render() {
        const list = find('acg-list'); list.replaceChildren();
        const pages = Math.max(1, Math.ceil(groups.length / pageSize)); page = Math.min(page,pages-1);
        for (const group of groups.slice(page*pageSize,(page+1)*pageSize)) {
            const row = node('article','acg-row'), top = node('div','acg-row-top'), copy = node('div');
            copy.append(node('h3','',group.name),node('p','',String(group.owner_name || t.none)+' · '+String(group.package_name || t.none)));
            const type = t[group.lookup_type] || t.code;
            copy.append(node('p','',type + (group.lookup_type !== 'code' && group.family_key ? ' · '+group.family_key : ' · '+String(group.code_length)+' / '+(t[group.code_format] || group.code_format))));
            top.append(copy,node('span','acg-tag'+(paused(group)?' paused':''),paused(group)?t.paused:t.current));row.append(top);
            const counts = node('div','acg-row-counts');
            for (const key of ['total','stock','active','expired','disabled']) {const stat=node('span');stat.append(node('strong','',Number(group.counts?.[key] || 0).toLocaleString()),document.createTextNode(t[key]));counts.append(stat);}row.append(counts);
            const actions = node('div','acg-actions'), inventory=node('a','btn btn-sm btn-label-secondary',t.inventory);inventory.href='active_codes?group_id='+encodeURIComponent(group.id);actions.append(inventory);
            if (can(group,'generate')&&!paused(group)) actions.append(button(t.generate,'generate',group.id,'btn-primary'));
            if (can(group,'edit')) actions.append(button(t.edit,'edit',group.id));
            if (can(group,'archive')) actions.append(button(paused(group)?t.unarchive:t.archive,'archive',group.id));
            if (can(group,'delete')&&Number(group.counts?.total || 0)===0) actions.append(button(t.delete,'delete',group.id,'btn-label-danger'));
            row.append(actions);list.append(row);
        }
        if (!groups.length) list.append(node('p','acg-empty',t.empty));
        find('acg-page').textContent=groups.length?String(page+1)+' / '+String(pages):'0';find('acg-previous').disabled=page===0;find('acg-next').disabled=page>=pages-1;metrics();
    }
    async function refresh() {
        const version=++listVersion, archived=find('acg-filter').value;
        find('acg-list').setAttribute('aria-busy','true');
        try {const result=await request('list',{archived:archived==='all'?'all':archived==='archived',search:find('acg-search').value});if(version!==listVersion)return;if(!Array.isArray(result.groups))throw new Error(t.failed);groups=result.groups;page=0;render();}
        catch(error){if(version===listVersion){notice(error.message,true);find('acg-list').replaceChildren(node('p','acg-empty',t.failed));}}
        finally {if(version===listVersion)find('acg-list').removeAttribute('aria-busy');}
    }
    function syncEditor() { const hardware=editor.elements.lookup_type.value!=='code';find('acg-family-field').hidden=!hardware;editor.elements.family_key.required=hardware;find('acg-code-settings').hidden=hardware; }
    function edit(group = null) {
        selectedGroup=group;editor.reset();editor.elements.id.value=group?.id || 0;
        for(const field of ['name','owner_id','package_id','lookup_type','family_key','code_format','code_length'])if(editor.elements[field]&&group&&group[field]!==null&&group[field]!==undefined)editor.elements[field].value=String(group[field]);
        if(!group&&editor.elements.owner_id)editor.elements.owner_id.value=String(c.actorId);
        find('acg-editor-title').textContent=group?t.edit:t.new;find('acg-editor').hidden=false;syncEditor();find('acg-editor').scrollIntoView({block:'nearest',behavior:'smooth'});editor.elements.name.focus({preventScroll:true});
    }
    function chooseGeneration(group) {
        if(!can(group,'generate')||paused(group)){notice(t.generation_unavailable,true);return;}
        generator.reset();generator.elements.id.value=String(group.id);const hardware=group.lookup_type!=='code';
        const mode=(c.packages||[]).find(p=>Number(p.id)===Number(group.package_id)),trialOnly=!!mode&&mode.is_trial===true&&mode.is_official!==true;generator.elements.is_trial.checked=trialOnly;generator.elements.is_trial.disabled=trialOnly||!(mode?.is_trial===true||c.forceTrial===true);
        find('acg-generation-summary').textContent=group.name+' · '+group.package_name+' · '+(t[group.lookup_type]||t.code);find('acg-quantity-field').hidden=hardware;generator.elements.num_codes.required=!hardware;
        find('acg-identities-field').hidden=!hardware;generator.elements.identities.required=hardware;find('acg-generate').hidden=false;find('acg-generate').scrollIntoView({block:'nearest',behavior:'smooth'});(hardware?generator.elements.identities:generator.elements.num_codes).focus({preventScroll:true});
    }
    find('acg-list').addEventListener('click',async event=>{
        const target=event.target.closest('button[data-action]');if(!target)return;const group=groups.find(g=>Number(g.id)===Number(target.dataset.id));if(!group)return;
        if(target.dataset.action==='edit'){edit(group);return;}if(target.dataset.action==='generate'){chooseGeneration(group);return;}
        const action=target.dataset.action;if(!can(group,action)||!['archive','delete'].includes(action))return;
        if((action==='delete'&&!confirm(t.delete_confirm))||(action==='archive'&&!paused(group)&&!confirm(t.archive_confirm)))return;
        target.disabled=true;try{await request(action,{id:Number(group.id),archived:!paused(group)});notice(action==='delete'?t.deleted:t.saved);await refresh();}catch(error){notice(error.message,true);}finally{target.disabled=false;}
    });
    editor.addEventListener('submit',async event=>{
        event.preventDefault();if(!editor.reportValidity())return;
        const data={id:Number(editor.elements.id.value),name:editor.elements.name.value,package_id:Number(editor.elements.package_id.value),lookup_type:editor.elements.lookup_type.value,family_key:editor.elements.lookup_type.value==='code'?null:editor.elements.family_key.value,code_format:editor.elements.code_format.value,code_length:Number(editor.elements.code_length.value)};
        if(c.admin)data.owner_id=Number(editor.elements.owner_id.value);busy(editor,true);
        try{const result=await request('save',data);notice(t.saved);if(result.data?.group)selectedGroup=result.data.group;await refresh();find('acg-editor').hidden=true;}catch(error){notice(error.message,true);}finally{busy(editor,false);}
    });
    generator.addEventListener('submit',async event=>{
        event.preventDefault();if(!generator.reportValidity())return;const id=Number(generator.elements.id.value),group=groups.find(g=>Number(g.id)===id);if(!group||!can(group,'generate')||paused(group)){notice(t.group_required,true);return;}
        const data={id,batch_name:generator.elements.batch_name.value,is_trial:generator.elements.is_trial.checked?1:0};if(group.lookup_type==='code')data.num_codes=Number(generator.elements.num_codes.value);else data.identities=generator.elements.identities.value;
        busy(generator,true);try{const result=await request('generate',data),codes=result.data?.codes;if(!Array.isArray(codes))throw new Error(t.failed);generated=codes.map(row=>typeof row==='string'?row:String(row.code??row.activation_code??'')).join('\n');find('acg-result-text').value=generated;find('acg-result-inventory').href='active_codes?group_id='+id;find('acg-results').hidden=false;notice(t.generated);await refresh();find('acg-results').scrollIntoView({block:'nearest',behavior:'smooth'});}catch(error){notice(error.message,true);}finally{busy(generator,false);}
    });
    find('acg-copy').addEventListener('click',async()=>{try{await navigator.clipboard.writeText(generated);notice(t.copied);}catch(_){find('acg-result-text').focus();find('acg-result-text').select();document.execCommand('copy');notice(t.copied);}});
    find('acg-download').addEventListener('click',()=>{const url=URL.createObjectURL(new Blob([generated+'\n'],{type:'text/plain;charset=utf-8'}));const a=node('a');a.href=url;a.download='activation-codes.txt';document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);});
    find('acg-new')?.addEventListener('click',()=>edit());find('acg-cancel').addEventListener('click',()=>{find('acg-editor').hidden=true;});editor.elements.lookup_type.addEventListener('change',syncEditor);
    find('acg-refresh').addEventListener('click',refresh);find('acg-filter').addEventListener('change',refresh);let timer;find('acg-search').addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(refresh,250);});
    find('acg-previous').addEventListener('click',()=>{page=Math.max(0,page-1);render();});find('acg-next').addEventListener('click',()=>{page++;render();});
    const gateway=find('active-code-gateway-form');
    async function gatewayStatus() {
        if(!gateway)return;
        try{const response=await fetch('./api?action=active_code_gateway',{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}),result=await response.json();if(!response.ok||result.result!==true||!result.gateway)throw new Error(t.gateway_unavailable);
            const state=result.gateway;gateway.elements.enabled.checked=state.enabled===true;gateway.elements.enabled.disabled=state.external_selected===true||state.available===false;gateway.elements.wire_key.value='';find('acg-key-status').textContent=state.key_configured?t.gateway_key_set:t.gateway_key_missing;find('acg-gateway-status').textContent=state.enabled?t.gateway_enabled:t.gateway_disabled;
            const warning=find('acg-gateway-warning');warning.hidden=!state.external_selected&&state.available!==false;warning.textContent=state.external_selected?t.gateway_external:t.gateway_unavailable;
        }catch(error){find('acg-gateway-status').textContent=t.gateway_unavailable;notice(error.message,true);}
    }
    gateway?.addEventListener('submit',async event=>{event.preventDefault();const data={enabled:gateway.elements.enabled.checked?'1':'0',wire_key:gateway.elements.wire_key.value};busy(gateway,true);try{await post('active_code_gateway',data);gateway.elements.wire_key.value='';notice(t.gateway_saved);}catch(error){notice(error.message,true);}finally{busy(gateway,false);await gatewayStatus();}});
    syncEditor();refresh();gatewayStatus();
})();
