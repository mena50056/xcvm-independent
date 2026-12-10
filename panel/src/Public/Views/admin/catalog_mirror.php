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
<script defer src="<?= $cmEscape($cmAsset('catalog-addition.js')) ?>"></script>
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
                    <section class="cm-source-step" aria-labelledby="cm-step-connection"><div class="cm-step-heading"><span class="cm-step-number" aria-hidden="true">1</span><div><h3 id="cm-step-connection"><?= $cmText('stepConnection') ?></h3><p><?= $cmText('stepConnectionHelp') ?></p></div></div>
                    <div class="cm-form-grid">
                        <label class="cm-field"><span><?= $cmText('sourceName') ?></span><input class="form-control" name="name" required maxlength="80" placeholder="<?= $cmText('sourceNamePlaceholder') ?>"><small><?= $cmText('sourceNameHelp') ?></small></label>
                        <label class="cm-field"><span><?= $cmText('sourceUrl') ?></span><input class="form-control" name="url" type="url" required maxlength="2048" inputmode="url" autocomplete="url" placeholder="https://provider.example:443" dir="ltr"><small><?= $cmText('sourceUrlHelp') ?></small></label>
                        <label class="cm-field"><span><?= $cmText('username') ?></span><input class="form-control" name="username" required maxlength="255" autocomplete="off" spellcheck="false" dir="ltr"><small id="cm-username-help"><?= $cmText('credentialsHelp') ?></small></label>
                        <label class="cm-field"><span><?= $cmText('password') ?></span><input class="form-control" name="password" type="password" required maxlength="512" autocomplete="new-password" dir="ltr"><small id="cm-password-help"><?= $cmText('passwordHelp') ?></small></label>
                        <div class="cm-field cm-schedule"><label class="cm-schedule-toggle" for="cm-automatic-sync"><input id="cm-automatic-sync" type="checkbox" name="automatic_sync" aria-controls="cm-sync-interval"><span><?= $cmText('syncEnable') ?></span></label><label for="cm-sync-interval"><?= $cmText('syncEvery') ?></label><select id="cm-sync-interval" class="form-select" name="refresh_minutes" aria-describedby="cm-schedule-help" disabled><option value="15"><?= $cmText('every15') ?></option><option value="60" selected><?= $cmText('every60') ?></option><option value="360"><?= $cmText('every360') ?></option><option value="1440"><?= $cmText('every1440') ?></option></select><small id="cm-schedule-help"><?= $cmText('scheduleHelp') ?></small></div>
                    </div>
                    <div class="cm-connection-note"><i class="icon-base ti tabler-info-circle" aria-hidden="true"></i><p><?= $cmText('redirectHelp') ?></p></div>
                    </section>
                    <section class="cm-source-step" aria-labelledby="cm-step-content"><div class="cm-step-heading"><span class="cm-step-number" aria-hidden="true">2</span><div><h3 id="cm-step-content"><?= $cmText('stepContent') ?></h3><p><?= $cmText('stepContentHelp') ?></p></div></div>
                        <div class="cm-content-types">
                            <label class="cm-type-choice"><input type="checkbox" name="content_types[]" value="live" checked><span><strong><?= $cmText('count_live') ?></strong><small><?= $cmText('typeLiveHelp') ?></small></span></label>
                            <label class="cm-type-choice"><input type="checkbox" name="content_types[]" value="movie" checked><span><strong><?= $cmText('count_movie') ?></strong><small><?= $cmText('typeMovieHelp') ?></small></span></label>
                            <label class="cm-type-choice"><input type="checkbox" name="content_types[]" value="series" checked><span><strong><?= $cmText('count_series') ?></strong><small><?= $cmText('typeSeriesHelp') ?></small></span></label>
                        </div>
                        <div class="cm-category-scope"><label><input type="radio" name="category_scope" value="all" checked><span><?= $cmText('categoriesAll') ?></span></label><label><input type="radio" name="category_scope" value="specific"><span><?= $cmText('categoriesSpecific') ?></span></label></div>
                        <p class="cm-meta"><?= $cmText('typesPreserveHelp') ?></p>
                        <p id="cm-category-reset" class="cm-meta" hidden><?= $cmText('categoriesReset') ?></p>
                        <div id="cm-category-picker" class="cm-category-picker" hidden><div class="cm-category-load"><p><?= $cmText('categoriesLoadHelp') ?></p><button id="cm-load-categories" class="btn btn-outline-primary" type="button"><i class="icon-base ti tabler-list-search" aria-hidden="true"></i><?= $cmText('categoriesLoad') ?></button></div><div id="cm-category-groups"></div></div>
                    </section>
                    <section id="cm-defaults-panel" class="cm-source-step" aria-labelledby="cm-defaults-title">
                        <div class="cm-step-heading"><span class="cm-step-number" aria-hidden="true">3</span><div><h3 id="cm-defaults-title"><?= $cmText('additionDefaultsTitle') ?></h3><p><?= $cmText('additionDefaultsIntro') ?></p></div></div>
                        <div class="cm-selection-policy"><label class="cm-field"><span><?= $cmText('additionSelectionMode') ?></span><select class="form-select" id="cm-selection-mode"><option value="all"><?= $cmText('additionSelectionAll') ?></option><option value="only"><?= $cmText('additionSelectionOnly') ?></option><option value="mixed" disabled><?= $cmText('additionSelectionMixed') ?></option></select></label><p class="cm-meta"><?= $cmText('additionSelectionModeHelp') ?></p></div>
                        <div id="cm-defaults-tabs" class="cm-option-tabs" aria-label="<?= $cmText('contentType') ?>"></div>
                        <p id="cm-defaults-kind-note" class="cm-meta"></p><p id="cm-defaults-loading" class="cm-meta"><?= $cmText('additionLoadingChoices') ?></p>
                        <div id="cm-defaults-fields"></div>
                        <div class="cm-defaults-actions"><p id="cm-defaults-dirty" class="cm-meta" hidden><?= $cmText('additionUnsavedDefaults') ?></p><button id="cm-defaults-save" class="btn btn-outline-secondary" type="button"><?= $cmText('additionSaveDefaults') ?></button></div>
                    </section>
                    <details id="cm-rules-panel" class="cm-source-step cm-rules-panel"><summary class="cm-step-heading"><span class="cm-step-number" aria-hidden="true">4</span><span><span class="cm-step-title"><?= $cmText('stepNames') ?></span><span class="cm-step-description"><?= $cmText('stepNamesHelp') ?></span></span><span id="cm-rules-count" class="cm-tag cm-tag-muted"></span></summary>
                        <p class="cm-meta"><?= $cmText('rulesHow') ?></p><p class="cm-meta"><?= $cmText('rulesPreserveHelp') ?></p>
                        <div id="cm-name-rules" class="cm-name-rules"></div><p id="cm-rules-empty" class="cm-rules-empty"><?= $cmText('rulesEmpty') ?></p>
                        <button id="cm-rule-add" class="btn btn-outline-primary" type="button"><i class="icon-base ti tabler-plus" aria-hidden="true"></i><?= $cmText('rulesAdd') ?></button>
                        <div class="cm-rule-preview"><h4><?= $cmText('rulesPreviewTitle') ?></h4><p class="cm-meta"><?= $cmText('rulesPreviewHelp') ?></p><div class="cm-preview-fields"><label class="cm-field"><span><?= $cmText('rulesSample') ?></span><input id="cm-rule-sample" class="form-control" maxlength="510" placeholder="<?= $cmText('rulesSamplePlaceholder') ?>" dir="auto"></label><label class="cm-field"><span><?= $cmText('contentType') ?></span><select id="cm-rule-sample-kind" class="form-select"><option value="live"><?= $cmText('kind_live') ?></option><option value="movie"><?= $cmText('kind_movie') ?></option><option value="series"><?= $cmText('kind_series') ?></option><option value="episode"><?= $cmText('kind_episode') ?></option></select></label><button id="cm-rule-preview" class="btn btn-outline-primary" type="button"><?= $cmText('rulesPreview') ?></button></div><div id="cm-rule-preview-result" class="cm-preview-result" aria-live="polite" hidden><div><span><?= $cmText('rulesBefore') ?></span><strong id="cm-rule-preview-original" dir="auto"></strong></div><i class="icon-base ti tabler-arrow-right" aria-hidden="true"></i><div><span><?= $cmText('rulesAfter') ?></span><strong id="cm-rule-preview-name" dir="auto"></strong></div></div></div>
                    </details>
                    <div class="cm-copy-summary"><h3><?= $cmText('copySummary') ?></h3><ul id="cm-copy-summary"></ul><p><?= $cmText('copySummaryHelp') ?></p></div>
                    <div class="cm-form-actions"><button id="cm-connect-copy" class="btn btn-primary" type="submit" name="intent" value="sync"><i class="icon-base ti tabler-copy" aria-hidden="true"></i><?= $cmText('connectCopy') ?></button><button class="btn btn-outline-secondary" type="submit" name="intent" value="preview"><?= $cmText('analyzeOnly') ?></button><small><?= $cmText('automaticHelp') ?></small></div>
                </form>
            </section>
            <section id="cm-detail" class="cm-card" aria-labelledby="cm-source-name" hidden>
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('selectedSource') ?></span><h2 id="cm-source-name" dir="auto"></h2><p id="cm-source-url" class="cm-origin" dir="ltr"></p></div><span id="cm-source-state" class="cm-tag"></span></div>
                <p class="cm-meta" id="cm-counts-caption"><?= $cmText('lastCopyResults') ?></p>
                <div id="cm-counts" class="cm-metrics" aria-labelledby="cm-counts-caption"></div>
                <div class="cm-source-scope"><span id="cm-source-types"></span><span id="cm-source-filter"></span><span id="cm-source-rules"></span><span id="cm-source-schedule"></span></div>
                <details class="cm-schedule-panel"><summary><?= $cmText('scheduleManage') ?></summary><form id="cm-schedule-form"><div class="cm-schedule-controls"><label class="cm-schedule-toggle" for="cm-source-auto"><input id="cm-source-auto" type="checkbox" name="automatic_sync" aria-controls="cm-source-interval"><span><?= $cmText('syncEnable') ?></span></label><label class="cm-field" for="cm-source-interval"><span><?= $cmText('syncEvery') ?></span><select id="cm-source-interval" class="form-select" name="refresh_minutes" aria-describedby="cm-source-schedule-help"><option value="15"><?= $cmText('every15') ?></option><option value="60"><?= $cmText('every60') ?></option><option value="360"><?= $cmText('every360') ?></option><option value="1440"><?= $cmText('every1440') ?></option></select></label><button id="cm-save-schedule" class="btn btn-outline-primary" type="submit"><?= $cmText('scheduleSave') ?></button></div><p id="cm-source-schedule-help" class="cm-meta"><?= $cmText('scheduleActiveHelp') ?></p></form></details>
                <div class="cm-source-bottom"><span id="cm-last-sync" class="cm-meta"></span><div class="cm-inline-actions"><button id="cm-sync" class="btn btn-primary" type="button"><i class="icon-base ti tabler-refresh" aria-hidden="true"></i><?= $cmText('syncNow') ?></button><button id="cm-analyze" class="btn btn-outline-secondary" type="button"><?= $cmText('additionConfigure') ?></button><button id="cm-edit" class="cm-link" type="button"><?= $cmText('editConnection') ?></button></div></div>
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
                <div class="cm-plan-actions"><p><?= $cmText('planAutomatic') ?></p><button id="cm-start" class="btn btn-primary" type="button"><?= $cmText('additionReviewItems') ?></button></div>
            </section>
            <section id="cm-addition-review" class="cm-card cm-addition-review" aria-labelledby="cm-addition-title" hidden>
                <div class="cm-card-heading"><div><span class="cm-overline"><?= $cmText('additionDraftBadge') ?></span><h2 id="cm-addition-title"><?= $cmText('additionReviewTitle') ?></h2><p><?= $cmText('additionReviewHelp') ?></p></div></div>
                <p id="cm-selection-summary" class="cm-selection-summary" role="status" aria-live="polite"><?= $cmText('additionSelectionPending') ?></p><p class="cm-meta"><?= $cmText('additionExcludedHelp') ?></p>
                <div class="cm-item-toolbar">
                    <label class="cm-field"><span><?= $cmText('additionSearchItems') ?></span><input id="cm-item-search" class="form-control" type="search" maxlength="255" autocomplete="off"></label>
                    <label class="cm-field"><span><?= $cmText('contentType') ?></span><select id="cm-item-kind" class="form-select"><?php foreach (['live','movie','series','episode'] as $cmKind): ?><option value="<?= $cmKind ?>"><?= $cmText('kind_' . $cmKind) ?></option><?php endforeach; ?></select></label>
                    <label class="cm-option-check"><input type="checkbox" id="cm-item-customized"><span><?= $cmText('additionCustomizedOnly') ?></span></label>
                </div>
                <div class="cm-page-selection"><button id="cm-include-page" type="button" class="btn btn-outline-primary btn-sm"><?= $cmText('additionIncludePage') ?></button><button id="cm-exclude-page" type="button" class="btn btn-outline-secondary btn-sm"><?= $cmText('additionExcludePage') ?></button><small class="cm-meta"><?= $cmText('additionPageSelectionHelp') ?></small></div>
                <div class="cm-table-wrap cm-addition-table-wrap"><table class="cm-table cm-addition-table"><thead><tr><th><?= $cmText('additionIncludeItem') ?></th><th><?= $cmText('position') ?></th><th><?= $cmText('additionItemName') ?></th><th><?= $cmText('contentType') ?></th><th><?= $cmText('additionSettings') ?></th><th><?= $cmText('additionActions') ?></th></tr></thead><tbody id="cm-items-rows"></tbody></table></div>
                <p id="cm-items-empty" class="cm-meta" hidden><?= $cmText('additionNoItems') ?></p>
                <div class="cm-review-pagination"><span id="cm-items-page" class="cm-meta" aria-live="polite"></span><div class="cm-inline-actions"><button id="cm-items-prev" type="button" class="btn btn-outline-secondary"><?= $cmText('reviewPrevious') ?></button><button id="cm-items-next" type="button" class="btn btn-outline-secondary"><?= $cmText('reviewNext') ?></button></div></div>
                <div class="cm-apply-settings"><label class="cm-option-check"><input type="checkbox" id="cm-apply-existing"><span><?= $cmText('additionApplyExisting') ?></span></label><p class="cm-meta"><?= $cmText('additionApplyExistingHelp') ?></p></div>
                <div class="cm-plan-actions"><p><?= $cmText('additionApplyHelp') ?></p><button id="cm-start-copy" type="button" class="btn btn-primary"><?= $cmText('additionApplyCopy') ?></button></div>
            </section>
            <div class="cm-explain-grid">
                <article><i class="icon-base ti tabler-list-numbers" aria-hidden="true"></i><h3><?= $cmText('orderTitle') ?></h3><p><?= $cmText('orderHelp') ?></p></article>
                <article><i class="icon-base ti tabler-photo-search" aria-hidden="true"></i><h3><?= $cmText('artTitle') ?></h3><p><?= $cmText('artHelp') ?></p></article>
                <article><i class="icon-base ti tabler-shield-check" aria-hidden="true"></i><h3><?= $cmText('syncTitle') ?></h3><p><?= $cmText('syncHelp') ?></p></article>
            </div>
        </div>
    </div>
</section>
<dialog id="cm-item-editor" class="cm-item-dialog cm" aria-labelledby="cm-item-title">
    <div class="cm-item-dialog-heading"><div><span class="cm-overline"><?= $cmText('additionItemSettings') ?></span><h2 id="cm-item-title"></h2></div><button id="cm-item-cancel" type="button" class="btn btn-outline-secondary"><?= $cmText('additionDiscardClose') ?></button></div>
    <p id="cm-item-existing" class="cm-notice cm-warning" hidden><?= $cmText('additionExistingItemHelp') ?></p>
    <p id="cm-item-notice" class="cm-notice cm-error" role="alert" tabindex="-1" hidden></p>
    <p id="cm-item-parent-excluded" class="cm-notice cm-warning" hidden><?= $cmText('additionParentExcludedHelp') ?></p>
    <p class="cm-meta"><?= $cmText('additionInheritanceHelp') ?></p><div id="cm-item-fields"></div>
    <details class="cm-option-group"><summary><?= $cmText('additionEffectiveTitle') ?></summary><div id="cm-item-effective" class="cm-effective-values"></div></details>
    <div class="cm-item-dialog-footer"><button id="cm-item-reset" type="button" class="btn btn-outline-secondary"><?= $cmText('additionResetItem') ?></button><button id="cm-item-save" type="button" class="btn btn-primary"><?= $cmText('additionSaveItem') ?></button></div>
</dialog>
<script type="application/json" id="catalog-mirror-data"><?= json_encode(['csrf' => (string) ($rMirrorCsrf ?? ''), 'lang' => $cmLanguage, 'words' => $cmWords, 'endpoint' => './api?action=catalog_mirror'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<?php LayoutRenderer::renderFooter('admin'); ?>
</body></html>
