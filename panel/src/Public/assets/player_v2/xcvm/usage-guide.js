'use strict';
/* Shared read-only reader. The server supplies only the authenticated application's scope. */
window.PanelUsageGuide = ({api, t, context, button}) => {
 let pages=[], selected='', generation=0, ready=false, previousFocus=null, previousOverflow='';
 const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;};
 const dialog=el('dialog',undefined,'usage-guide'), heading=el('h2'), close=el('button'), search=el('input'), nav=el('nav'), content=el('article'), status=el('p');
 const top=el('div',undefined,'usage-guide-top'), body=el('div',undefined,'usage-guide-body'), sidebar=el('aside');
 dialog.id='usage-guide';heading.id='usage-guide-title';dialog.setAttribute('aria-labelledby',heading.id);close.type='button';search.type='search';search.maxLength=200;status.setAttribute('role','status');
 nav.className='usage-guide-index';content.className='usage-guide-content';content.lang='ar';content.dir='rtl';
 top.append(heading,close);sidebar.append(search,nav);body.append(sidebar,content);dialog.append(top,status,body);document.body.append(dialog);
 const text=(key)=>t('guide_'+key);
 function label(){heading.textContent=text('title');close.textContent=text('close');search.placeholder=text('search');search.setAttribute('aria-label',text('search'));nav.setAttribute('aria-label',text('contents'));button.textContent=text('title');if(dialog.open&&pages.length)render();}
 function section(title,items,ordered=false){if(!items?.length)return;const section=el('section'),list=el(ordered?'ol':'ul');section.append(el('h3',title));for(const item of items)list.append(el('li',item));section.append(list);content.append(section);}
 function render(){
  const page=pages.find(p=>p.id===(selected||context()));status.hidden=!!page;status.textContent=page?'':text('missing');
  const query=search.value.trim().toLocaleLowerCase();nav.replaceChildren();let currentButton=null;for(const item of pages){if(query&&![item.title_ar,item.summary,item.category,...(item.steps||[]),...(item.fields||[]).flatMap(f=>[f.name,f.description])].some(v=>(v||'').toLocaleLowerCase().includes(query)))continue;const b=el('button',item.title_ar);b.type='button';b.lang='ar';b.dir='rtl';if(item.id===selected){b.setAttribute('aria-current','page');currentButton=b;}b.onclick=()=>{selected=item.id;render();content.scrollTop=0;};nav.append(b);}if(!nav.children.length)nav.append(el('p',text('empty')));currentButton?.scrollIntoView?.({block:'nearest',inline:'nearest'});
  if(!page){content.replaceChildren();return;}
  content.replaceChildren(el('p',page.category,'usage-guide-category'),el('h2',page.title_ar),el('p',page.summary));
  section('قبل البدء',page.prerequisites);section('طريقة الاستخدام',page.steps,true);
  if(page.fields?.length){const matchingFields=query?page.fields.filter(field=>[field.name,field.description].some(value=>(value||'').toLocaleLowerCase().includes(query))):[];const fields=matchingFields.length?matchingFields:page.fields;const section=el('section'),list=el('dl');section.append(el('h3','الحقول والخيارات'));for(const field of fields)list.append(el('dt',field.name),el('dd',field.description));section.append(list);content.append(section);}
  section('الإجراءات المتاحة',page.actions);section('كيف تتأكد من النتيجة',page.verification);section('حل المشكلات',page.troubleshooting);
  const related=(page.related||[]).map(id=>pages.find(p=>p.id===id)).filter(Boolean);if(related.length){const section=el('section',undefined,'usage-guide-related');section.append(el('h3','موضوعات مرتبطة'));for(const item of related){const b=el('button',item.title_ar);b.type='button';b.onclick=()=>{selected=item.id;search.value='';render();content.scrollTop=0;};section.append(b);}content.append(section);}
 }
 async function open(){
  if(!ready)return;previousFocus=document.activeElement;selected=context();search.value='';pages=[];content.replaceChildren();nav.replaceChildren();status.hidden=false;status.textContent=text('loading');body.hidden=true;previousOverflow=document.body.style.overflow;document.body.style.overflow='hidden';dialog.showModal();
  const current=++generation;try{const data=await api('guide');if(current!==generation||!dialog.open||!ready)return;pages=Array.isArray(data.pages)?data.pages:[];if(!pages.length)throw Error(text('empty'));status.hidden=true;body.hidden=false;render();search.focus();}catch(e){if(current!==generation||!dialog.open||!ready)return;status.textContent=text('failed');}
 }
 close.onclick=()=>dialog.close();dialog.addEventListener('keydown',event=>{if(event.key==='Escape'){event.preventDefault();dialog.close();}});dialog.addEventListener('close',()=>{document.body.style.overflow=previousOverflow;generation++;pages=[];content.replaceChildren();nav.replaceChildren();if(previousFocus?.isConnected)previousFocus.focus();});
 search.addEventListener('input',render);button.addEventListener('click',open);window.addEventListener('hashchange',()=>{if(dialog.open&&ready){selected=context();search.value='';render();}});
 label();return {language:label,session(value){ready=!!value;button.hidden=!ready;if(!ready){generation++;pages=[];content.replaceChildren();nav.replaceChildren();if(dialog.open)dialog.close();}},open};
};
