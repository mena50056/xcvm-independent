<?php
use XcVm\Core\Util\LayoutRenderer;
$t=$rGroupText;$e=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$actor=$GLOBALS['rUserInfo']??[];$scope=$rGroupIsAdmin?'admin':'reseller';
$packageModes=array_values(array_map(static fn(array $p):array=>['id'=>(int)$p['id'],'is_trial'=>!empty($p['is_trial']),'is_official'=>!empty($p['is_official'])],$rGroupPackages));
$config=['csrf'=>$rGroupCsrf,'labels'=>$t,'admin'=>$rGroupIsAdmin,'canCreate'=>$rGroupCanCreate,'canEdit'=>$rGroupCanEdit,'actorId'=>(int)($actor['id']??0),'actorName'=>(string)($actor['username']??''),'groupsAction'=>'active_code_groups','forceTrial'=>!empty($rGroupCanForceTrial),'packages'=>$packageModes];
?>
<link rel="stylesheet" href="assets/xcvm/active-code-groups.css?v=<?= (int)filemtime(MAIN_HOME.'Public/assets/admin/xcvm/active-code-groups.css') ?>">
<main class="acg" id="active-code-groups">
 <header class="acg-heading"><div><span class="acg-eyebrow"><?= $e($t['defaults']) ?></span><h1><?= $e($t['heading']) ?></h1><p><?= $e($t['intro']) ?></p></div><a class="btn btn-label-secondary" href="active_codes"><i class="ti tabler-list"></i><?= $e($t['inventory']) ?></a></header>
 <p class="acg-note"><i class="ti tabler-shield-check"></i><span><?= $e($t['native_notice']) ?></span></p>
 <div class="acg-notice" id="acg-notice" role="status" aria-live="polite" hidden></div>
 <div class="acg-metrics" id="acg-metrics" aria-live="polite"></div>
 <div class="acg-layout">
  <section class="acg-card acg-groups" aria-labelledby="acg-list-title">
   <div class="acg-card-heading"><h2 id="acg-list-title"><?= $e($t['groups']) ?></h2><?php if($rGroupCanCreate): ?><button class="btn btn-primary" type="button" id="acg-new"><i class="ti tabler-plus"></i><?= $e($t['new']) ?></button><?php endif; ?></div>
   <div class="acg-filters"><label class="visually-hidden" for="acg-search"><?= $e($t['search']) ?></label><input class="form-control" type="search" id="acg-search" placeholder="<?= $e($t['search']) ?>" maxlength="100"><label class="visually-hidden" for="acg-filter"><?= $e($t['groups']) ?></label><select class="form-select" id="acg-filter"><option value="all"><?= $e($t['all']) ?></option><option value="active"><?= $e($t['current']) ?></option><option value="archived"><?= $e($t['paused']) ?></option></select><button class="btn btn-label-secondary" type="button" id="acg-refresh" aria-label="<?= $e($t['refresh']) ?>"><i class="ti tabler-refresh"></i></button></div>
   <div id="acg-list" class="acg-list" aria-live="polite"><p class="acg-empty"><?= $e($t['loading']) ?></p></div>
   <nav class="acg-pagination" aria-label="<?= $e($t['groups']) ?>"><button class="btn btn-sm btn-label-secondary" type="button" id="acg-previous" aria-label="<?= $e($t['previous']) ?>">‹</button><span id="acg-page" class="text-muted"></span><button class="btn btn-sm btn-label-secondary" type="button" id="acg-next" aria-label="<?= $e($t['next']) ?>">›</button></nav>
  </section>
  <aside class="acg-edit-column">
   <section class="acg-card" id="acg-editor"<?= $rGroupCanCreate?'':' hidden' ?> aria-labelledby="acg-editor-title">
    <div class="acg-card-heading"><h2 id="acg-editor-title"><?= $e($t['new']) ?></h2><button class="btn btn-sm btn-label-secondary" type="button" id="acg-cancel"><?= $e($t['cancel']) ?></button></div>
    <form id="active-code-group-form">
     <input type="hidden" name="id" value="0">
     <label class="acg-field"><span><?= $e($t['name']) ?></span><input class="form-control" name="name" maxlength="100" required autocomplete="off"></label>
     <?php if($rGroupIsAdmin): ?><label class="acg-field"><span><?= $e($t['owner']) ?></span><select class="form-select" name="owner_id" required><?php foreach($rGroupOwners as $owner): ?><option value="<?= (int)$owner['id'] ?>"<?= (int)$owner['id']===(int)($actor['id']??0)?' selected':'' ?>><?= $e($owner['username']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
     <label class="acg-field"><span><?= $e($t['package']) ?></span><select class="form-select" name="package_id" required><option value=""><?= $e($t['select_package']) ?></option><?php foreach($rGroupPackages as $package): ?><option value="<?= (int)$package['id'] ?>"><?= $e($package['package_name']) ?></option><?php endforeach; ?></select></label>
     <label class="acg-field"><span><?= $e($t['type']) ?></span><select class="form-select" name="lookup_type"><option value="code"><?= $e($t['code']) ?></option><option value="mac"><?= $e($t['mac']) ?></option><option value="serial"><?= $e($t['serial']) ?></option></select></label>
     <label class="acg-field" id="acg-family-field" hidden><span><?= $e($t['family']) ?></span><input class="form-control" name="family_key" maxlength="100" dir="ltr" autocomplete="off" spellcheck="false"><small><?= $e($t['family_help']) ?></small></label>
     <div class="acg-form-row" id="acg-code-settings"><label class="acg-field"><span><?= $e($t['format']) ?></span><select class="form-select" name="code_format"><option value="numeric"><?= $e($t['numeric']) ?></option><option value="alphanumeric"><?= $e($t['alphanumeric']) ?></option></select></label><label class="acg-field"><span><?= $e($t['length']) ?></span><input class="form-control" type="number" name="code_length" value="10" min="6" max="24" required></label></div>
     <p class="acg-help"><?= $e($t['archive_help']) ?></p>
     <p class="acg-help"><?= $e($t['defaults_help'].' '.$t['future_only'].' '.$t['device_requirement']) ?></p><button class="btn btn-primary w-100" type="submit"><?= $e($t['save']) ?></button>
    </form>
   </section>
   <section class="acg-card" id="acg-generate" hidden aria-labelledby="acg-generation-title"><div class="acg-card-heading"><h2 id="acg-generation-title"><?= $e($t['generate']) ?></h2></div><p id="acg-generation-summary" class="acg-help"></p><form id="active-code-group-generate-form"><input name="id" type="hidden"><label class="acg-field" id="acg-quantity-field"><span><?= $e($t['quantity']) ?></span><input class="form-control" type="number" name="num_codes" value="1" min="1" max="500"></label><label class="acg-field" id="acg-identities-field" hidden><span><?= $e($t['identities']) ?></span><textarea class="form-control font-monospace" name="identities" rows="6" maxlength="32768" dir="ltr" spellcheck="false" autocomplete="off"></textarea><small><?= $e($t['identities_help']) ?></small></label><label class="acg-field"><span><?= $e($t['batch']) ?></span><input class="form-control" name="batch_name" maxlength="100" autocomplete="off"></label><label class="acg-check"><input class="form-check-input" type="checkbox" name="is_trial" id="acg-generation-trial"><span><?= $e($t['trial_codes']) ?></span></label><p class="acg-help mb-3"><?= $e($t['trial_help']) ?></p><button class="btn btn-primary w-100" type="submit"><?= $e($t['generate']) ?></button></form></section>
  </aside>
 </div>
 <section class="acg-card acg-results" id="acg-results" hidden aria-labelledby="acg-results-title"><div class="acg-card-heading"><h2 id="acg-results-title"><?= $e($t['result_codes']) ?></h2><a id="acg-result-inventory" class="btn btn-label-secondary" href="active_codes"><?= $e($t['inventory']) ?></a></div><label class="visually-hidden" for="acg-result-text"><?= $e($t['result_codes']) ?></label><textarea id="acg-result-text" class="form-control font-monospace" rows="7" readonly dir="ltr" spellcheck="false"></textarea><div class="acg-actions"><button class="btn btn-label-primary" type="button" id="acg-copy"><?= $e($t['copy']) ?></button><button class="btn btn-label-secondary" type="button" id="acg-download"><?= $e($t['download']) ?></button></div></section>
 <?php if($rGroupCanGateway): ?>
 <section class="acg-card acg-gateway" id="acg-gateway" aria-labelledby="acg-gateway-title"><div class="acg-card-heading"><h2 id="acg-gateway-title"><?= $e($t['gateway']) ?></h2><span class="acg-tag" id="acg-gateway-status" role="status"><?= $e($t['loading']) ?></span></div><p class="acg-help"><?= $e($t['gateway_intro']) ?></p><p class="acg-notice" id="acg-gateway-warning" hidden></p><form id="active-code-gateway-form"><label class="acg-check"><input class="form-check-input" type="checkbox" name="enabled"><span><?= $e($t['gateway_enable']) ?></span></label><label class="acg-field"><span><?= $e($t['gateway_key']) ?></span><input class="form-control" type="password" name="wire_key" autocomplete="new-password" maxlength="1024" spellcheck="false" dir="ltr"><small id="acg-key-status"><?= $e($t['gateway_key_missing']) ?></small><small><?= $e($t['gateway_keep']) ?></small></label><button class="btn btn-primary" type="submit"><?= $e($t['gateway_save']) ?></button></form></section>
 <?php endif; ?>
</main>
<script id="active-code-groups-config" type="application/json"><?= json_encode($config,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php LayoutRenderer::renderFooter($scope); ?>
<script src="assets/xcvm/active-code-groups.js?v=<?= (int)filemtime(MAIN_HOME.'Public/assets/admin/xcvm/active-code-groups.js') ?>" defer></script>
</body>
</html>
