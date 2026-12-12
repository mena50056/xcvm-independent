<?php

if (!defined('MAIN_HOME')) { exit(); }
require_once dirname(rtrim(MAIN_HOME, '/\\'), 2) . '/runtime/ui-shared/Branding.php';
$rPanelBrand = \Horus\Ui\Branding::publicData();

// Bootstrap 5 (new-UI) reseller login — shares the XC_VM "Core Access" HUD design
// with the admin login (single-look dark + red). Auth/flood/redirect handling is
// done by the reseller controller before this view is included; here we only
// render. Assets resolve to the admin tree (the reseller code's nginx assets alias points at Public/assets/admin).
$rBrand = $rPanelBrand['name'];
$rStatusMessages = [
    STATUS_FAILURE         => 'login_message_1',
    STATUS_INVALID_CODE    => 'login_message_2',
    STATUS_NOT_RESELLER    => 'login_message_3',
    STATUS_DISABLED        => 'login_message_4',
    STATUS_INVALID_CAPTCHA => 'login_message_5',
];
$rYears = (date('Y') === '2025') ? '2025' : '2025–' . date('Y');
$rRecaptcha = (bool)($rSettings['recaptcha_enable'] ?? false);
$rLoginLang = \XcVm\Core\Localization\Translator::current();
$rLoginRtl = \XcVm\Core\Localization\Translator::isRtl($rLoginLang);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($rLoginLang, ENT_QUOTES, 'UTF-8'); ?>" dir="<?= $rLoginRtl ? 'rtl' : 'ltr'; ?>">

<head>
    <meta charset="UTF-8">
    <?php require __DIR__ . '/../layouts/horus_head.php'; ?>
    <title data-id="login"><?= htmlspecialchars($rBrand, ENT_QUOTES) ?> | <?= $language::get('login') ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <link rel="icon" type="image/svg+xml" href="<?= htmlspecialchars($rPanelBrand['logo'], ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="assets/xcvm/login.css">
<link rel="stylesheet" href="assets/xcvm/horus-brand.css?v=<?= (int) filemtime(MAIN_HOME . 'Public/assets/admin/xcvm/horus-brand.css'); ?>">
</head>

<body>
    <div class="background"></div>
    <div class="grid"></div>

    <div class="page">
        <div class="stage">
            <section class="login-panel">
                <span class="panel-frame" aria-hidden="true"></span>

                <div class="panel-logo"><img class="horus-login-mark" src="<?= htmlspecialchars($rPanelBrand['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($rPanelBrand['name'], ENT_QUOTES, 'UTF-8') ?>" width="68" height="68">
                    <div class="panel-logo-main"><?= htmlspecialchars($rBrand, ENT_QUOTES) ?></div>
                    <div class="panel-title"><?= $language::get('reseller_access') ?></div>
                </div>

                <?php if (isset($_STATUS) && isset($rStatusMessages[$_STATUS])): ?>
                    <div class="panel-alert" role="alert">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9" />
                            <path d="M12 8v5M12 16h.01" />
                        </svg>
                        <span><?= $language::get($rStatusMessages[$_STATUS]) ?></span>
                    </div>
                <?php endif; ?>

                <?php if (!empty($rMaintenance)): ?>
                    <div class="panel-alert" role="alert">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="9" />
                            <path d="M12 8v5M12 16h.01" />
                        </svg>
                        <span><?= htmlspecialchars($rMaintenance, ENT_QUOTES) ?></span>
                    </div>
                <?php elseif ($rTwoFactor !== null || $rRecovery !== null): ?>
                    <?php require MAIN_HOME . 'Public/Views/layouts/login_2fa.php'; ?>
                <?php else: ?>
                <form id="loginForm" method="POST" action="./login">
                    <input type="hidden" name="referrer" value="<?= $referrer ?? '' ?>">

                    <div class="form-group">
                        <div class="input-wrapper">
                            <span class="input-icon user" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="8" r="4" />
                                    <path d="M4 20c0-4 4-6 8-6s8 2 8 6" />
                                </svg>
                            </span>
                            <input type="text" name="username" id="username" autocomplete="username" required autofocus
                                placeholder="<?= htmlspecialchars($language::get('username'), ENT_QUOTES) ?>">
                        </div>

                        <div class="input-wrapper">
                            <span class="input-icon password" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="5" y="11" width="14" height="9" rx="2" />
                                    <path d="M8 11V8a4 4 0 0 1 8 0v3" />
                                </svg>
                            </span>
                            <input type="password" name="password" id="password" autocomplete="current-password" required
                                placeholder="<?= htmlspecialchars($language::get('password'), ENT_QUOTES) ?>">

                            <button type="button" class="show-password" id="showPassword" aria-label="Show password">
                                <svg class="eye-on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z" />
                                    <circle cx="12" cy="12" r="3" />
                                </svg>
                                <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M3 3l18 18" />
                                    <path d="M10.6 10.6a3 3 0 0 0 4.2 4.2" />
                                    <path d="M9.4 5.2A10 10 0 0 1 12 5c6.5 0 10 6 10 6a17 17 0 0 1-3.3 3.9M6.1 6.1A17 17 0 0 0 2 12s3.5 6 10 6a10 10 0 0 0 3.3-.5" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <?php if ($rRecaptcha): ?>
                        <div class="recaptcha-wrap">
                            <div class="g-recaptcha" id="verification" data-callback="recaptchaCallback" data-expired-callback="recaptchaExpired" data-sitekey="<?= htmlspecialchars($rSettings['recaptcha_v2_site_key'], ENT_QUOTES) ?>"></div>
                        </div>
                    <?php endif; ?>

                    <button class="login-button" type="submit" id="login_button" name="login" <?= $rRecaptcha ? 'disabled' : '' ?>>
                        <?= $language::get('login') ?>
                        <span class="arrow">→</span>
                    </button>
                </form>
                <?php endif; ?>

                <span class="panel-divider" aria-hidden="true"></span>

                <div class="panel-foot">
                    <div class="horus-login-rights" dir="auto"><?= htmlspecialchars(\Horus\Ui\Branding::rights(\XcVm\Core\Localization\Translator::current()), ENT_QUOTES, 'UTF-8') ?></div><details class="horus-login-licenses"><summary>عن النظام والتراخيص</summary><?= \XcVm\Core\Util\AdminHelpers::getAttribution() ?></details>
                </div>
            </section>

            <div class="panel-glow" aria-hidden="true">
                <span class="g-left"></span>
                <span class="g-top"></span>
                <span class="g-bl"></span>
                <span class="g-blh"></span>
                <span class="g-br"></span>
                <span class="g-brh"></span>
                <span class="g-tl"></span>
                <span class="g-tr"></span>
                <span class="e e-topl"></span>
                <span class="e e-topr"></span>
                <span class="e e-lv1"></span>
                <span class="e e-rv1"></span>
                <span class="e e-rv2"></span>
                <span class="e e-botl"></span>
                <span class="g-ticks"><i></i><i></i><i></i><i></i></span>
                <span class="g-plus p1"></span>
                <span class="g-plus p2"></span>
            </div>
        </div>
    </div>

    <script>
        (function () {
            "use strict";

            var password = document.getElementById("password");
            var showPassword = document.getElementById("showPassword");

            if (password && showPassword) {
                showPassword.addEventListener("click", function () {
                    var reveal = password.type === "password";
                    password.type = reveal ? "text" : "password";
                    showPassword.classList.toggle("revealed", reveal);
                    showPassword.setAttribute("aria-label", reveal ? "Hide password" : "Show password");
                });
            }
        })();
    </script>

    <?php if ($rRecaptcha): ?>
        <script src="https://www.google.com/recaptcha/api.js" async defer></script>
        <script>
            function recaptchaCallback() { var b = document.getElementById('login_button'); if (b) { b.disabled = false; } }
            function recaptchaExpired() { var b = document.getElementById('login_button'); if (b) { b.disabled = true; } }
        </script>
    <?php endif; ?>
</body>

</html>
