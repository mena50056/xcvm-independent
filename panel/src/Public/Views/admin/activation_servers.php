<?php
use XcVm\Core\Util\LayoutRenderer;
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$t=static fn(string $k):string=>$e($activationText[$k]??$k);
$asset=static fn(string $f):string=>'assets/xcvm/'.$f.'?v='.substr(hash_file('sha256',MAIN_HOME.'Public/assets/admin/xcvm/'.$f),0,12);
?>
<link rel="stylesheet" href="<?= $e($asset('activation-servers.css')) ?>">
<script defer src="<?= $e($asset('activation-servers.js')) ?>"></script>
<section class="activation-center" id="activation-center" aria-labelledby="activation-title">
 <header class="activation-hero"><div><h1 id="activation-title"><?= $t('title') ?></h1><p><?= $t('intro') ?></p></div><button class="btn btn-primary" type="button" data-action="new"><?= $t('new') ?></button></header>
 <div id="activation-message" role="status" aria-live="polite"></div>
 <div class="activation-layout"><aside class="activation-panel"><div class="activation-toolbar"><h2><?= $t('saved') ?></h2><button class="btn btn-sm btn-outline-secondary" type="button" data-action="refresh"><?= $t('refresh') ?></button></div><div id="activation-nodes"></div></aside>
 <main class="activation-panel"><form id="activation-form"><div class="activation-grid"><label><?= $t('name') ?><input name="name" maxlength="80" required class="form-control"></label><label><?= $t('server') ?><select name="server_id" class="form-select"></select></label><label><?= $t('ip') ?><input name="server_ip" required class="form-control"></label><label class="activation-check"><input name="enabled" type="checkbox"> <?= $t('enabled') ?></label></div>
 <p class="activation-note" id="activation-target-notice"></p>
 <details><summary><?= $t('limits') ?></summary><div class="activation-grid" id="activation-limits"></div></details>
 <div class="activation-toolbar"><h2><?= $t('routes') ?></h2><button class="btn btn-sm btn-outline-primary" type="button" data-action="add-route"><?= $t('add_route') ?></button></div>
 <p class="activation-note"><?= $t('scope_notice') ?></p><p class="activation-note"><?= $t('ip_notice') ?></p><div id="activation-routes"></div>
 <div class="activation-toolbar"><button class="btn btn-primary" type="submit"><?= $t('save') ?></button><div id="activation-node-actions"></div></div></form>
 <pre id="activation-details" class="activation-details" hidden></pre></main></div>
 <details class="activation-panel activation-key"><summary><?= $t('key_title') ?></summary><form id="activation-key-form" class="activation-grid"><label><?= $t('key_ref') ?><input name="key_ref" class="form-control" maxlength="64" required autocomplete="off"></label><label><?= $t('wire_key') ?><input name="wire_key" class="form-control" type="password" required autocomplete="new-password"></label><button class="btn btn-outline-primary" type="submit"><?= $t('key_save') ?></button></form></details>
 <dialog id="activation-install"><div class="activation-toolbar"><h2><?= $t('install') ?></h2><button type="button" class="btn btn-sm btn-outline-secondary" data-action="close"><?= $t('close') ?></button></div>
 <p class="activation-note" id="activation-tls-notice"><?= $t('tls_notice') ?></p><p class="activation-note"><?= $t('impact') ?></p>
 <form id="activation-install-form"><div class="activation-grid"><label><?= $t('ssh_port') ?><input class="form-control" name="ssh_port" type="number" min="1" max="65535" value="22" required></label><label><?= $t('ssh_user') ?><input class="form-control" name="root_username" value="root" readonly></label><label><?= $t('ssh_password') ?><input class="form-control" name="root_password" type="password" required autocomplete="new-password"></label><label><?= $t('fingerprint') ?><input class="form-control" name="expected_hostkey" autocomplete="off"></label><label><?= $t('cert_file') ?><input class="form-control" name="tls_cert_file" placeholder="/etc/ssl/server.crt" required></label><label><?= $t('key_file') ?><input class="form-control" name="tls_key_file" placeholder="/etc/ssl/private/server.key" required></label></div><button type="submit" class="btn btn-primary"><?= $t('prepare') ?></button></form>
 <div id="activation-review" hidden><pre class="activation-details" id="activation-plan"></pre><label class="activation-check"><input type="checkbox" id="activation-reviewed"> <?= $t('reviewed') ?></label><div class="activation-toolbar"><button type="button" class="btn btn-primary" data-action="confirm"><?= $t('confirm') ?></button><button type="button" class="btn btn-outline-danger" data-action="cancel"><?= $t('cancel') ?></button></div></div><p id="activation-install-state" role="status" aria-live="polite"></p>
 </dialog>
</section>
<script type="application/json" id="activation-bootstrap"><?= json_encode(['text'=>$activationText,'csrf'=>$activationCsrf,'data'=>$activationData],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
