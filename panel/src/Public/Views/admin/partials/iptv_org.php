<?php
/** Embedded source discovery, shared by full-page and iframe add/edit forms. */
$hioArabic=str_starts_with(strtolower((string)($rUserInfo['lang']??'en')),'ar');
$hioText=static fn(string $ar,string $en): string => htmlspecialchars($hioArabic?$ar:$en,ENT_QUOTES,'UTF-8');
$hioAsset=static fn(string $file): string => substr(hash_file('sha256',MAIN_HOME.'Public/assets/admin/horus/'.$file),0,12);
?>
<link rel="stylesheet" href="assets/horus/iptv-org.css?v=<?= $hioAsset('iptv-org.css'); ?>">
<div id="horus-iptv-org" class="hio" dir="<?= $hioArabic?'rtl':'ltr'; ?>" data-lang="<?= $hioArabic?'ar':'en'; ?>" data-csrf="<?= htmlspecialchars((string)($_SESSION['horus_iptv_csrf']??''),ENT_QUOTES); ?>" data-edit="<?= $rIsEdit?'1':'0'; ?>">
    <label class="form-label" for="hio-mode"><?= $hioText('طريقة إضافة المصدر','Source entry method'); ?></label>
    <select class="form-select hio-mode" id="hio-mode">
        <option value="manual"><?= $hioText('إدخال رابط يدويًا','Enter a URL manually'); ?></option>
        <option value="catalog"><?= $hioText('البحث في IPTV-org','Search IPTV-org'); ?></option>
    </select>
    <section id="hio-panel" class="hio-panel" aria-label="IPTV-org" hidden>
        <div class="hio-heading"><div><strong><?= $hioText('ابحث عن مصدر القناة','Find a channel source'); ?></strong><p><?= $hioText('اختر المصدر ليظهر في النموذج، ثم أكمل الإعدادات واحفظ القناة كالمعتاد.','Choose a source to fill the form, then complete the settings and save as usual.'); ?></p></div><button type="button" class="btn btn-sm btn-label-secondary" id="hio-refresh"><?= $hioText('تحديث الفهرس','Refresh catalog'); ?></button></div>
        <div class="hio-filters">
            <div><label for="hio-query"><?= $hioText('اسم القناة','Channel name'); ?></label><input type="search" id="hio-query" class="form-control" maxlength="120" autocomplete="off" placeholder="<?= $hioText('اكتب اسم القناة…','Type a channel name…'); ?>"></div>
            <div><label for="hio-country"><?= $hioText('الدولة','Country'); ?></label><select class="form-select" id="hio-country"><option value=""><?= $hioText('كل الدول','All countries'); ?></option></select></div>
        </div>
        <p id="hio-status" class="hio-status" role="status" aria-live="polite"></p>
        <div class="hio-browser">
            <div><div id="hio-results" class="hio-results" aria-label="<?= $hioText('نتائج القنوات','Channel results'); ?>"></div><button type="button" class="btn btn-sm btn-label-secondary hio-more" id="hio-more" hidden><?= $hioText('عرض المزيد','Show more'); ?></button></div>
            <div id="hio-detail" class="hio-detail"><p class="hio-empty"><?= $hioText('اختر قناة لعرض مصادرها وجوداتها.','Choose a channel to view its sources and qualities.'); ?></p></div>
        </div>
        <div id="hio-options" class="hio-options" hidden>
            <div><label for="hio-target"><?= $hioText('إضافة أو استبدال','Add or replace'); ?></label><select class="form-select" id="hio-target"></select></div>
            <div><label for="hio-server"><?= $hioText('سيرفر فحص المصدر','Source test server'); ?></label><select class="form-select" id="hio-server"><option value=""><?= $hioText('اختر سيرفرًا متصلًا','Choose an online server'); ?></option>
            <?php foreach($rServers as $hioServer): if(!empty($hioServer['server_online']) && !empty($hioServer['enabled']) && (int)($hioServer['server_type']??0)===0): ?>
                <option value="<?= (int)$hioServer['id']; ?>"><?= htmlspecialchars((string)$hioServer['server_name'],ENT_QUOTES); ?></option>
            <?php endif; endforeach; ?></select></div>
            <label class="hio-check"><input type="checkbox" id="hio-replace-meta"> <?= $hioText('استبدال الاسم والشعار الحاليين ببيانات القناة','Replace the current name and logo with channel details'); ?></label>
            <label class="hio-check" id="hio-http-option"><input type="checkbox" id="hio-http"> <?= $hioText('تطبيق إعدادات HTTP المقترحة للمصدر','Apply the source’s suggested HTTP settings'); ?></label>
            <p class="hio-note" id="hio-http-note" hidden><?= $hioText('إعدادات HTTP مشتركة بين مصادر القناة. سيعرض الفحص الإعدادات التي سيستخدمها النموذج.','HTTP settings are shared by the channel’s sources. The test uses the settings that will be applied to the form.'); ?></p>
        </div>
        <p id="hio-feedback" class="hio-feedback" role="status" aria-live="polite"></p>
        <p class="hio-note"><?= $hioText('نتيجة الفحص تخص السيرفر المحدد ووقت الفحص. قد تكون بعض المصادر محجوبة جغرافيًا أو غير متاحة طوال اليوم.','Test results apply to the selected server and time. Some sources may be geo-blocked or unavailable around the clock.'); ?> <a href="https://github.com/iptv-org/iptv" target="_blank" rel="noopener noreferrer">IPTV-org</a></p>
    </section>
</div>
<script defer src="assets/horus/iptv-org.js?v=<?= $hioAsset('iptv-org.js'); ?>"></script>
