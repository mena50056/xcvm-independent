<?php
/** Authorized preview document; routing and tokens are prepared by its controller. */
$asset=static fn(string $file): string => substr(hash_file('sha256',MAIN_HOME.'Public/assets/admin/horus/'.$file),0,12);
$text=static fn(string $arText,string $enText): string => htmlspecialchars($ar?$arText:$enText,ENT_QUOTES,'UTF-8');
?>
<!doctype html>
<html lang="<?= $ar?'ar':'en'; ?>" dir="<?= $ar?'rtl':'ltr'; ?>">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <title><?= $text('معاينة حورس','Horus Preview'); ?></title>
    <link rel="stylesheet" href="assets/vendor/libs/videojs/video-js.min.css">
    <link rel="stylesheet" href="assets/horus/admin-preview.css?v=<?= $asset('admin-preview.css'); ?>">
</head>
<body>
    <main class="preview" aria-label="<?= $text('معاينة البث','Stream preview'); ?>">
        <header><span class="brand" aria-hidden="true">ح</span><div><strong>HORUS <span>حورس</span></strong><h1 id="preview-name"><?= $text('معاينة البث','Stream preview'); ?></h1></div><span id="preview-time" class="time" hidden></span></header>
        <section class="stage">
            <video id="horus-preview-video" class="video-js vjs-big-play-centered" controls preload="none" muted playsinline aria-label="<?= $text('مشغل المعاينة','Preview player'); ?>"></video>
            <div id="preview-status" class="status" role="status" aria-live="polite">
                <span id="preview-spinner" class="spinner" aria-hidden="true"></span>
                <strong id="preview-title"><?= $text('جارٍ التحقق من جاهزية البث','Checking stream readiness'); ?></strong>
                <p id="preview-detail"></p>
                <button id="preview-retry" type="button" hidden><?= $text('إعادة المحاولة','Try again'); ?></button>
            </div>
        </section>
        <footer><span id="preview-route"></span><span><?= $text('المعاينة لا تغيّر إعدادات القناة','Preview preserves channel settings'); ?></span></footer>
    </main>
    <script type="application/json" id="preview-config"><?= $previewJson; ?></script>
    <script src="assets/vendor/libs/videojs/video.min.js"></script>
    <script src="assets/horus/admin-preview.js?v=<?= $asset('admin-preview.js'); ?>"></script>
</body>
</html>
