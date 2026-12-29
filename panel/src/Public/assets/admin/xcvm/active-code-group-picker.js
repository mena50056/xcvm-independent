(function(){
 'use strict';
 function boot(){
  const section=document.getElementById('active-code-group-picker');if(!section)return;
  const form=section.closest('form'),select=document.getElementById('generation-group-id'),identities=document.getElementById('generation-group-identities');
  const groups=JSON.parse(document.getElementById('active-code-group-picker-config').textContent).groups;
  const fields=['package_id','created_by','code_format','code_length'],saved=new Map();let grouped=false,quantityBeforeHardware=null;
  function change(el){if(window.jQuery)window.jQuery(el).trigger('change');else el.dispatchEvent(new Event('change',{bubbles:true}));}
  function sync(){
   const group=groups.find(row=>Number(row.id)===Number(select.value));
   if(!group){if(grouped){for(const [el,state]of saved){el.disabled=state.disabled;el.value=state.value;if(state.selectedIndex!==undefined)el.selectedIndex=state.selectedIndex;change(el);}saved.clear();}form.querySelectorAll('[data-group-mirror]').forEach(el=>el.remove());grouped=false;}
   else{
    for(const key of fields){const el=form.querySelector('[name="'+key+'"]:not([data-group-mirror])');if(!el)continue;if(!saved.has(el))saved.set(el,{value:el.value,disabled:el.disabled,selectedIndex:el.tagName==='SELECT'?el.selectedIndex:undefined});const value=String(key==='created_by'?group.owner_id:group[key]);
     if(el.tagName==='SELECT'&&!Array.from(el.options).some(o=>o.value===value))el.add(new Option(value,value));el.value=value;change(el);el.disabled=true;
     let mirror=form.querySelector('[data-group-mirror="'+key+'"]');if(!mirror){mirror=document.createElement('input');mirror.type='hidden';mirror.name=key;mirror.dataset.groupMirror=key;form.append(mirror);}mirror.value=value;
    }grouped=true;
   }
   const hardware=!!group&&group.lookup_type!=='code';identities.required=hardware;identities.disabled=!hardware;document.getElementById('generation-group-identities-field').hidden=!hardware;document.getElementById('generation-group-help').hidden=!group;
   const qty=form.elements.num_codes;if(hardware){if(quantityBeforeHardware===null)quantityBeforeHardware={value:qty.value,readOnly:qty.readOnly};qty.readOnly=true;countIdentities();}else if(quantityBeforeHardware!==null){qty.value=quantityBeforeHardware.value;qty.readOnly=quantityBeforeHardware.readOnly;quantityBeforeHardware=null;change(qty);}
  }
  function countIdentities(){const count=identities.value.split(/\r?\n/).filter(value=>value!=='').length;form.elements.num_codes.value=String(Math.max(1,count));change(form.elements.num_codes);}
  select.addEventListener('change',sync);identities.addEventListener('input',countIdentities);sync();
 }
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
})();
