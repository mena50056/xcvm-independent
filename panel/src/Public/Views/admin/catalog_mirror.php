<?php
/** External libraries: tenant presentation only; source credentials remain on MAIN. */
use XcVm\Core\Localization\Translator;
use XcVm\Core\Util\LayoutRenderer;

require_once dirname(__DIR__, 5) . '/runtime/ui-shared/Branding.php';
$cmLanguage = Translator::current();
if (!in_array($cmLanguage, ['en', 'ar', 'fr', 'es'], true)) $cmLanguage = 'en';
$cmWords = json_decode((string) file_get_contents(MAIN_HOME . 'Public/assets/admin/xcvm/catalog-mirror-i18n/' . $cmLanguage . '.json'), true, 16, JSON_THROW_ON_ERROR);
$cmEscape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cmText = static fn(string $key): string => $cmEscape($cmWords[$key] ?? $key);
$cmAsset = static fn(string $file): string => 'assets/xcvm/' . $file . '?v=' . substr(hash_file('sha256', MAIN_HOME . 'Public/assets/admin/xcvm/' . $file), 0, 12);
?>
<link rel="stylesheet" href="<?= $cmEscape($cmAsset('catalog-mirror.css')) ?>">
<script defer src="<?= $cmEscape($cmAsset('catalog-mirror.js')) ?>"></script>
<section class="cm" id="catalog-mirror" aria-labelledby="cm-title">
    <header class="cm-hero">
        <div><span class="cm-eyebrow"><?= $cmEscape(\Horus\Ui\Branding::name()) ?> · <?= $cmText('eyebrow') ?></span><h1 id="cm-title"><?= $cmText('title') ?></h1><p><?= $cmText('intro') ?></p></div>
        <div class="cm-hero-symbol" aria-hidden="true"><i class="icon-base ti tabler-arrows-exchange"></i></div>
    </header>
    <div class="cm-policy-strip">
        <span><i class="icon-base ti tabler-list-numbers" aria-hidden="true"></i><?= $cmText('sameOrder') ?></span>
        <span><i class="icon-base ti tabler-photo" aria-hidden="true"></i><?= $cmText('tmdbOnly') ?></span>
        <span><i class="icon-base ti tabler-copy-check" aria-hidden="true"></i><?= $cmText('noDuplicates') ?></span>
    </div>
    <div id="cm-notice" class="cm-notice" role="status" tabindex="-1" hidden></div>
    <div class="cm-environment" aria-live="polite"><span id="cm-tmdb-status" class="cm-tag"><?= $cmText('checkingTmdb') ?></span><span class="cm-tag cm-tag-muted"><?= $cmText('redirectMode') ?></span><button id="cm-reload" class="cm-link" type="button"><i class="icon-base ti tabler-refresh" aria-hidden="true"></i><?= $cmText('refresh') ?></button></div>
    <p id="cm-tmdb-warning" class="cm-notice cm-warning" hidden><?= $cmText('tmdbHelp') ?></p>
    <p id="cm-proxy-warning" class="cm-notice cm-warning" hidden><?= $cmText('forcedProxy') ?></p>
    <div class="cm-layout">
        <aside class="cm-rail cm-card" aria-labelledby="cm-sources-title">
            <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('connectedLibraries') ?></span><h2 id="cm-sources-title"><?= $cmText('sources') ?></h2></div><button type="button" id="cm-new" class="cm-icon-button" aria-label="<?= $cmText('newSource') ?>" title="<?= $cmText('newSource') ?>"><i class="icon-base ti tabler-plus" aria-hidden="true"></i></button></div>
            <div id="cm-source-loading" class="cm-empty cm-quiet"><span class="cm-spinner" aria-hidden="true"></span><?= $cmText('loadingSources') ?></div>
            <div id="cm-sources" class="cm-sources" role="list"></div>
            <div id="cm-sources-empty" class="cm-empty" hidden><i class="icon-base ti tabler-plug" aria-hidden="true"></i><h3><?= $cmText('noSources') ?></h3><p><?= $cmText('noSourcesHelp') ?></p></div>
            <p class="cm-rail-note"><?= $cmText('sourceListHelp') ?></p>
        </aside>
        <div class="cm-workspace">
            <section id="cm-connect" class="cm-card cm-connect" aria-labelledby="cm-connect-title">
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('connectEyebrow') ?></span><h2 id="cm-connect-title"><?= $cmText('newSource') ?></h2><p><?= $cmText('formHelp') ?></p></div><button id="cm-cancel-edit" class="cm-link" type="button" hidden><?= $cmText('close') ?></button></div>
                <form id="cm-source-form" autocomplete="off">
                    <input name="id" type="hidden" value="">
                    <div class="cm-form-grid">
                        <label class="cm-field"><span><?= $cmText('sourceName') ?></span><input class="form-control" name="name" required maxlength="80" placeholder="<?= $cmText('sourceNamePlaceholder') ?>"><small><?= $cmText('sourceNameHelp') ?></small></label>
                        <label class="cm-field"><span><?= $cmText('sourceUrl') ?></span><input class="form-control" name="url" type="url" required maxlength="2048" inputmode="url" autocomplete="url" placeholder="https://provider.example:443" dir="ltr"><small><?= $cmText('sourceUrlHelp') ?></small></label>
                        <label class="cm-field"><span><?= $cmText('username') ?></span><input class="form-control" name="username" required maxlength="255" autocomplete="off" spellcheck="false" dir="ltr"><small id="cm-username-help"><?= $cmText('credentialsHelp') ?></small></label>
                        <label class="cm-field"><span><?= $cmText('password') ?></span><input class="form-control" name="password" type="password" required maxlength="512" autocomplete="new-password" dir="ltr"><small id="cm-password-help"><?= $cmText('passwordHelp') ?></small></label>
                        <label class="cm-field cm-schedule"><span><?= $cmText('syncEvery') ?></span><select class="form-select" name="refresh_minutes"><option value="15"><?= $cmText('every15') ?></option><option value="60" selected><?= $cmText('every60') ?></option><option value="360"><?= $cmText('every360') ?></option><option value="1440"><?= $cmText('every1440') ?></option><option value="0"><?= $cmText('manual') ?></option></select><small><?= $cmText('scheduleHelp') ?></small></label>
                    </div>
                    <div class="cm-connection-note"><i class="icon-base ti tabler-info-circle" aria-hidden="true"></i><p><?= $cmText('redirectHelp') ?></p></div>
                    <div class="cm-form-actions"><button id="cm-connect-copy" class="btn btn-primary" type="submit" name="intent" value="sync"><i class="icon-base ti tabler-copy" aria-hidden="true"></i><?= $cmText('connectCopy') ?></button><button class="btn btn-outline-secondary" type="submit" name="intent" value="preview"><?= $cmText('analyzeOnly') ?></button><small><?= $cmText('automaticHelp') ?></small></div>
                </form>
            </section>
            <section id="cm-detail" class="cm-card" aria-labelledby="cm-source-name" hidden>
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('selectedSource') ?></span><h2 id="cm-source-name" dir="auto"></h2><p id="cm-source-url" class="cm-origin" dir="ltr"></p></div><span id="cm-source-state" class="cm-tag"></span></div>
                <div id="cm-counts" class="cm-metrics"></div>
                <div class="cm-source-bottom"><span id="cm-last-sync" class="cm-meta"></span><div class="cm-inline-actions"><button id="cm-sync" class="btn btn-primary" type="button"><i class="icon-base ti tabler-refresh" aria-hidden="true"></i><?= $cmText('syncNow') ?></button><button id="cm-analyze" class="btn btn-outline-secondary" type="button"><?= $cmText('analyzeOnly') ?></button><button id="cm-edit" class="cm-link" type="button"><?= $cmText('editConnection') ?></button></div></div>
            </section>
            <section id="cm-job" class="cm-card cm-job" aria-labelledby="cm-job-title" hidden>
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('automaticTask') ?></span><h2 id="cm-job-title"></h2></div><span id="cm-job-state" class="cm-tag"></span></div>
                <p id="cm-job-phase" class="cm-job-phase" role="status" aria-live="polite"></p>
                <progress id="cm-progress" max="1" value="0" aria-label="<?= $cmText('progress') ?>"></progress><div class="cm-progress-line"><span id="cm-progress-value"></span><span id="cm-job-updated" class="cm-meta"></span></div>
                <div id="cm-job-counts" class="cm-job-counts"></div>
                <p id="cm-artwork-note" class="cm-notice cm-warning" hidden></p>
                <p id="cm-job-error" class="cm-notice cm-error" hidden></p>
            </section>
            <section id="cm-review" class="cm-card cm-review" aria-labelledby="cm-review-title" hidden>
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('reviewEyebrow') ?></span><h2 id="cm-review-title"><?= $cmText('reviewTitle') ?></h2><p><?= $cmText('reviewHelp') ?></p></div><span class="cm-tag cm-tag-warning"><?= $cmText('state_awaiting_approval') ?></span></div>
                <div class="cm-review-status"><strong id="cm-review-summary" aria-live="polite"></strong><button id="cm-review-refresh" class="cm-link" type="button"><i class="icon-base ti tabler-refresh" aria-hidden="true"></i><?= $cmText('reviewRefresh') ?></button></div>
                <p id="cm-review-loading" class="cm-meta"><?= $cmText('reviewLoading') ?></p>
                <p id="cm-review-empty" class="cm-meta" hidden><?= $cmText('reviewNoRows') ?></p>
                <div id="cm-review-table" class="cm-table-wrap" hidden><table class="cm-table cm-review-table"><thead><tr><th scope="col"><?= $cmText('position') ?></th><th scope="col"><?= $cmText('contentType') ?></th><th scope="col"><?= $cmText('reviewOriginal') ?></th><th scope="col"><?= $cmText('reviewProposed') ?></th><th scope="col"><?= $cmText('reviewDecision') ?></th></tr></thead><tbody id="cm-review-rows"></tbody></table></div>
                <div class="cm-review-pagination"><span id="cm-review-page" class="cm-meta"></span><div class="cm-inline-actions"><button id="cm-review-prev" class="btn btn-outline-secondary" type="button"><?= $cmText('reviewPrevious') ?></button><button id="cm-review-next" class="btn btn-outline-secondary" type="button"><?= $cmText('reviewNext') ?></button></div></div>
                <p id="cm-review-dirty" class="cm-meta" hidden><?= $cmText('reviewSaveFirst') ?></p>
                <div class="cm-review-footer"><p><?= $cmText('reviewApproveAllHelp') ?></p><button id="cm-review-all" class="btn btn-primary" type="button"><i class="icon-base ti tabler-checks" aria-hidden="true"></i><?= $cmText('reviewApproveAll') ?></button></div>
            </section>
            <section id="cm-plan" class="cm-card cm-plan" aria-labelledby="cm-plan-title" hidden>
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('libraryPreview') ?></span><h2 id="cm-plan-title"><?= $cmText('planTitle') ?></h2><p><?= $cmText('planHelp') ?></p></div><span class="cm-tag cm-tag-success"><?= $cmText('sameOrder') ?></span></div>
                <div id="cm-plan-counts" class="cm-metrics"></div>
                <div class="cm-table-wrap"><table class="cm-table"><thead><tr><th scope="col"><?= $cmText('position') ?></th><th scope="col"><?= $cmText('contentType') ?></th><th scope="col"><?= $cmText('category') ?></th></tr></thead><tbody id="cm-plan-categories"></tbody></table></div>
                <div class="cm-plan-actions"><p><?= $cmText('planAutomatic') ?></p><button id="cm-start" class="btn btn-primary" type="button"><?= $cmText('importAll') ?></button></div>
            </section>
            <div class="cm-explain-grid">
                <article><i class="icon-base ti tabler-list-numbers" aria-hidden="true"></i><h3><?= $cmText('orderTitle') ?></h3><p><?= $cmText('orderHelp') ?></p></article>
                <article><i class="icon-base ti tabler-photo-search" aria-hidden="true"></i><h3><?= $cmText('artTitle') ?></h3><p><?= $cmText('artHelp') ?></p></article>
                <article><i class="icon-base ti tabler-shield-check" aria-hidden="true"></i><h3><?= $cmText('syncTitle') ?></h3><p><?= $cmText('syncHelp') ?></p></article>
            </div>
        </div>
    </div>
</section>
<script type="application/json" id="catalog-mirror-data"><?= json_encode(['csrf' => (string) ($rMirrorCsrf ?? ''), 'lang' => $cmLanguage, 'words' => $cmWords, 'endpoint' => './api?action=catalog_mirror'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<?php LayoutRenderer::renderFooter('admin'); ?>
</body></html>
