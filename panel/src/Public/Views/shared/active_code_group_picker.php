<?php
$pickerText=$rGroupText;$pickerEscape=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$pickerGroups=array_values(array_filter($rCodeGroups??[],static fn(array $g):bool=>!$g['archived']&&!empty($g['capabilities']['generate'])));
?>
<input type="hidden" name="csrf" value="<?= $pickerEscape($rGroupCsrf) ?>">
<section class="mb-4 p-3 border rounded-3" id="active-code-group-picker">
 <div class="d-flex justify-content-between gap-2 flex-wrap mb-2"><label class="form-label fw-semibold mb-0" for="generation-group-id"><?= $pickerEscape($pickerText['group_label']) ?></label><?php if(!empty($rGroupPickerCanManage)): ?><a href="active_code_groups" class="small"><?= $pickerEscape($pickerText['configure']) ?></a><?php endif; ?></div>
 <select class="form-select" name="group_id" id="generation-group-id"><option value="0"><?= $pickerEscape($pickerText['no_group']) ?></option><?php foreach($pickerGroups as $g): ?><option value="<?= (int)$g['id'] ?>"><?= $pickerEscape($g['name'].' · '.$g['package_name']) ?></option><?php endforeach; ?></select>
 <p class="form-text mb-0" id="generation-group-help" hidden><?= $pickerEscape($pickerText['group_selected'].' '.$pickerText['device_requirement']) ?></p>
 <label class="form-label mt-3 w-100" id="generation-group-identities-field" hidden><span><?= $pickerEscape($pickerText['identities']) ?></span><textarea class="form-control font-monospace mt-1" name="identities" id="generation-group-identities" rows="5" maxlength="32768" dir="ltr" spellcheck="false"></textarea><small class="text-muted"><?= $pickerEscape($pickerText['identities_help']) ?></small></label>
 <script id="active-code-group-picker-config" type="application/json"><?= json_encode(['groups'=>$pickerGroups],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
</section>
