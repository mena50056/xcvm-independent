<?php
if (!defined('MAIN_HOME') || empty($GLOBALS['rUserInfo']['id']) || !in_array($scope, ['admin', 'reseller', 'player', 'player_v2'], true)) { return; }
// Derive from the trusted route prefix, without carrying record IDs or credentials.
$guideCode = (string) ($_SERVER['XC_CODE'] ?? '');
$guideBase = $guideCode !== '' ? '/' . implode('/', array_map('rawurlencode', explode('/', trim($guideCode, '/')))) . '/' : '/' . $scope . '/';
$guideConfig = ['base' => $guideBase, 'scope' => $scope];
?>
<link rel="stylesheet" href="<?= htmlspecialchars($guideBase, ENT_QUOTES) ?>assets/xcvm/usage-guide.css">
<script src="<?= htmlspecialchars($guideBase, ENT_QUOTES) ?>assets/xcvm/usage-guide.js" defer></script>
<script>
(function(config){
 function mount(){
  if(!window.PanelUsageGuide || document.querySelector('[data-panel-usage-guide]'))return;
  var target=document.querySelector('#navbar-collapse > ul.navbar-nav, #navbar-collapse ul.navbar-nav, .header__auth');
  if(!target && document.body.classList.contains('xm-modal-body')){target=document.createElement('div');target.className='panel-guide-toolbar';document.body.prepend(target);}
  if(!target)return;
  var button=document.createElement('button');button.type='button';button.dataset.panelUsageGuide='1';button.className='panel-guide-launch';button.textContent='دليل الاستخدام';button.dir='rtl';
  if(target.tagName==='UL'){var item=document.createElement('li');item.className='nav-item';item.appendChild(button);target.prepend(item);}else target.prepend(button);
  var labels={guide_title:'دليل الاستخدام',guide_close:'إغلاق',guide_search:'ابحث في الشرح المسموح لحسابك',guide_contents:'الفهرس',guide_empty:'لا يوجد شرح مطابق ضمن صلاحيات حسابك.',guide_missing:'شرح هذه الصفحة غير متاح ضمن صلاحيات حسابك. اختر موضوعًا من الفهرس.',guide_loading:'جارٍ تحميل الدليل…',guide_failed:'تعذر تحميل الدليل. راجع الاتصال وتسجيل الدخول ثم حاول مجددًا.'};
  window.PanelUsageGuide({button:button,t:function(key){return labels[key]||key;},context:function(){
   var path=decodeURIComponent(location.pathname).replace(/\/+$/,'').replace(/\.php$/,'');
   var route=path.startsWith(config.base)?path.slice(config.base.length):path.split('/').pop();
   route=route.replace(/\//g,'_')||(config.scope==='admin'||config.scope==='reseller'?'dashboard':'index');
   return config.scope+':'+route;
  },api:async function(){
   var response=await fetch(config.base+'usage_guide',{credentials:'same-origin',cache:'no-store',headers:{'X-Requested-With':'XMLHttpRequest'}});
   if(!response.ok)throw new Error('GUIDE_UNAVAILABLE');var data=await response.json();if(!Array.isArray(data.pages))throw new Error('GUIDE_UNAVAILABLE');return data;
  }}).session(true);
 }
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',mount,{once:true});else mount();
})(<?= json_encode($guideConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>);
</script>
