<?php

/** Per-content relay UI configuration; contains no source or account details. */
$rProtectionLanguage = strtolower(explode('-', \XcVm\Core\Localization\Translator::current())[0]);
if (!in_array($rProtectionLanguage, ['en', 'ar', 'fr', 'es'], true)) {
    $rProtectionLanguage = 'en';
}
$rProtectionMessages = json_decode((string) file_get_contents(
    MAIN_HOME . 'Public/assets/admin/xcvm/direct-source-protection-i18n/' . $rProtectionLanguage . '.json'
), true);
$rProtectionServerIDs = [];
$rProtectionMainID = 0;
foreach (($rServers ?? []) as $rProtectionServer) {
    if ((int) ($rProtectionServer['enabled'] ?? 1) !== 1
        || (int) ($rProtectionServer['server_type'] ?? 0) !== 0
        || (int) ($rProtectionServer['timeshift_only'] ?? 0) !== 0) {
        continue;
    }
    $rProtectionServerID = (int) ($rProtectionServer['id'] ?? 0);
    if ($rProtectionServerID < 1) {
        continue;
    }
    $rProtectionServerIDs[] = $rProtectionServerID;
    if ((int) ($rProtectionServer['is_main'] ?? 0) === 1) {
        $rProtectionMainID = $rProtectionServerID;
    }
}
return [
    'messages' => $rProtectionMessages,
    'serverIds' => $rProtectionServerIDs,
    'mainId' => $rProtectionMainID,
];
