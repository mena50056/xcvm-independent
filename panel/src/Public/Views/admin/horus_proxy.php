<?php
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Util\LayoutRenderer;
$ar=($rUserInfo['lang']??'')==='ar';
$t=static fn($en,$arabic)=>$ar?$arabic:$en;
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
$asset=static fn($name)=>'./assets/horus/'.$name.'?v='.filemtime(MAIN_HOME.'Public/assets/admin/horus/'.$name);
$installWords=[
 'en'=>[
  'open'=>'Install via root SSH','title'=>'Install this proxy','close'=>'Close','help'=>'Use a fresh dedicated Ubuntu 22.04 or 24.04 server. Your saved ports, hosts and upstream routes are used for this installation.',
  'ip'=>'Proxy IP address','port'=>'SSH port','user'=>'SSH username','password'=>'SSH password','fingerprint'=>'Expected SSH fingerprint (optional)','tls'=>'Public HTTPS certificate',
  'tlsLater'=>'Configure trusted public TLS separately','tlsPublic'=>'Request an IP certificate and automatic renewal','tlsHelp'=>'Public IP certificates require port 80 to be reachable. Review the certificate terms in the plan before confirming.',
  'fresh'=>'This is a fresh server dedicated to this proxy.','prepare'=>'Check connection and review','review'=>'Review installation','hostKey'=>'SSH host fingerprint','ports'=>'Saved listener ports','hosts'=>'Saved host routes','revision'=>'Saved configuration revision',
  'impact'=>'The installer adds proxy packages and services on this target. Existing MAIN and load-balancer services are not restarted. Firewall access and public HTTPS must be checked before viewers use the proxy.',
  'reviewed'=>'I reviewed the target, SSH fingerprint, certificate notes and service impact.','confirm'=>'Confirm and install','cancel'=>'Cancel plan','progress'=>'Installation progress','saveFirst'=>'Save your configuration changes before starting installation.',
  'working'=>'Contacting the server…','queued'=>'Queued','running'=>'Installing and verifying…','succeeded'=>'Proxy installation verified','failed'=>'Installation stopped','attention'=>'Installation needs attention','cancelled'=>'Plan cancelled','expired'=>'Plan expired','unknown'=>'Result needs review',
  'requestFailed'=>'The request could not be confirmed. Refresh the installation status before trying again.','badSession'=>'Your session changed. Reload this page.','sshFailed'=>'SSH login was rejected. Check the current root password.','freshFailed'=>'The target is not a fresh server. Existing data was not replaced.','profileChanged'=>'The saved proxy configuration changed. Save and review a new plan.','targetBusy'=>'An installation already exists for this target. Review its status.','tlsFailed'=>'Review the public certificate, listening ports and provider firewall.','done'=>'The background task finished. Review the proxy status and diagnostics below.','job'=>'Task','phase'=>'Current step','refresh'=>'Refresh installation status','newPlan'=>'Review another installation','cancelFailed'=>'Cancellation could not be confirmed. Keep this plan and refresh its status.'
 ],
 'ar'=>[
  'open'=>'تنصيب عبر root وSSH','title'=>'تنصيب هذا البروكسي','close'=>'إغلاق','help'=>'استخدم سيرفرًا فارغًا مخصصًا يعمل بـUbuntu 22.04 أو 24.04. سيستخدم التنصيب البورتات والهوستات والسيرفرات الخلفية المحفوظة.',
  'ip'=>'عنوان IP للبروكسي','port'=>'منفذ SSH','user'=>'اسم مستخدم SSH','password'=>'كلمة مرور SSH','fingerprint'=>'بصمة SSH المتوقعة (اختياري)','tls'=>'شهادة HTTPS العامة',
  'tlsLater'=>'ضبط شهادة عامة موثوقة لاحقًا','tlsPublic'=>'طلب شهادة IP وتجديدها تلقائيًا','tlsHelp'=>'شهادة IP العامة تحتاج إتاحة منفذ 80. راجع شروط إصدار الشهادة في الخطة قبل التأكيد.',
  'fresh'=>'هذا سيرفر فارغ مخصص لهذا البروكسي.','prepare'=>'فحص الاتصال ومراجعة الخطة','review'=>'مراجعة التنصيب','hostKey'=>'بصمة مضيف SSH','ports'=>'بورتات الاستماع المحفوظة','hosts'=>'توجيهات الهوستات المحفوظة','revision'=>'نسخة الإعدادات المحفوظة',
  'impact'=>'المثبّت يضيف حزم البروكسي وخدماته على هذا السيرفر. لا يعيد تشغيل خدمات المين أو اللودات الحالية. راجع الجدار الناري وشهادة HTTPS العامة قبل استخدام المشاهدين للبروكسي.',
  'reviewed'=>'راجعت السيرفر وبصمة SSH وملاحظات الشهادة وتأثير التنصيب على الخدمات.','confirm'=>'تأكيد وبدء التنصيب','cancel'=>'إلغاء الخطة','progress'=>'تقدم التنصيب','saveFirst'=>'احفظ تعديلات إعدادات البروكسي قبل بدء التنصيب.',
  'working'=>'جارٍ الاتصال بالسيرفر…','queued'=>'في الانتظار','running'=>'جارٍ التنصيب والتحقق…','succeeded'=>'تم التحقق من تنصيب البروكسي','failed'=>'توقف التنصيب','attention'=>'التنصيب يحتاج مراجعة','cancelled'=>'أُلغيت الخطة','expired'=>'انتهت صلاحية الخطة','unknown'=>'النتيجة تحتاج مراجعة',
  'requestFailed'=>'تعذر تأكيد نتيجة الطلب. حدّث حالة التنصيب قبل إعادة المحاولة.','badSession'=>'تغيرت الجلسة. أعد تحميل الصفحة.','sshFailed'=>'رُفض تسجيل دخول SSH. راجع كلمة مرور root الحالية.','freshFailed'=>'السيرفر ليس فارغًا. لم تُستبدل البيانات الموجودة.','profileChanged'=>'تغيرت إعدادات البروكسي المحفوظة. احفظها وراجع خطة جديدة.','targetBusy'=>'توجد مهمة تنصيب لهذا السيرفر بالفعل. راجع حالتها.','tlsFailed'=>'راجع الشهادة العامة والبورتات والجدار الناري لدى مزود السيرفر.','done'=>'انتهت المهمة الخلفية. راجع حالة البروكسي ونتائج التشخيص.','job'=>'المهمة','phase'=>'الخطوة الحالية','refresh'=>'تحديث حالة التنصيب','newPlan'=>'مراجعة تنصيب آخر','cancelFailed'=>'تعذر تأكيد الإلغاء. احتفظ بالخطة وحدّث حالتها.'
 ],
 'fr'=>[
  'open'=>'Installer via SSH root','title'=>'Installer ce proxy','close'=>'Fermer','help'=>'Utilisez un serveur dédié vierge sous Ubuntu 22.04 ou 24.04. Les ports, hôtes et routes enregistrés seront utilisés.',
  'ip'=>'Adresse IP du proxy','port'=>'Port SSH','user'=>'Utilisateur SSH','password'=>'Mot de passe SSH','fingerprint'=>'Empreinte SSH attendue (facultatif)','tls'=>'Certificat HTTPS public',
  'tlsLater'=>'Configurer un certificat public fiable séparément','tlsPublic'=>'Demander un certificat IP avec renouvellement automatique','tlsHelp'=>'Le port 80 doit être accessible pour un certificat IP public. Lisez les conditions du certificat dans le plan.',
  'fresh'=>'Ce serveur est vierge et dédié à ce proxy.','prepare'=>'Vérifier la connexion et le plan','review'=>'Vérifier l’installation','hostKey'=>'Empreinte du serveur SSH','ports'=>'Ports enregistrés','hosts'=>'Routes des hôtes enregistrées','revision'=>'Révision enregistrée',
  'impact'=>'L’installation ajoute les paquets et services du proxy sur cette cible. Les services MAIN et des répartiteurs existants ne redémarrent pas. Vérifiez le pare-feu et le HTTPS public avant utilisation.',
  'reviewed'=>'J’ai vérifié la cible, l’empreinte SSH, les conditions du certificat et l’impact sur les services.','confirm'=>'Confirmer et installer','cancel'=>'Annuler le plan','progress'=>'Progression de l’installation','saveFirst'=>'Enregistrez la configuration avant de lancer l’installation.',
  'working'=>'Connexion au serveur…','queued'=>'En attente','running'=>'Installation et vérification…','succeeded'=>'Installation du proxy vérifiée','failed'=>'Installation arrêtée','attention'=>'Installation à vérifier','cancelled'=>'Plan annulé','expired'=>'Plan expiré','unknown'=>'Résultat à vérifier',
  'requestFailed'=>'La réponse n’a pas pu être confirmée. Actualisez l’état avant de réessayer.','badSession'=>'Votre session a changé. Rechargez la page.','sshFailed'=>'Connexion SSH refusée. Vérifiez le mot de passe root actuel.','freshFailed'=>'Le serveur n’est pas vierge. Les données existantes n’ont pas été remplacées.','profileChanged'=>'La configuration enregistrée a changé. Enregistrez et vérifiez un nouveau plan.','targetBusy'=>'Une installation existe déjà pour cette cible. Vérifiez son état.','tlsFailed'=>'Vérifiez le certificat public, les ports et le pare-feu du fournisseur.','done'=>'La tâche en arrière-plan est terminée. Vérifiez l’état et les diagnostics du proxy.','job'=>'Tâche','phase'=>'Étape actuelle','refresh'=>'Actualiser l’installation','newPlan'=>'Vérifier une autre installation','cancelFailed'=>'L’annulation n’a pas pu être confirmée. Conservez le plan et actualisez son état.'
 ],
 'es'=>[
  'open'=>'Instalar mediante SSH root','title'=>'Instalar este proxy','close'=>'Cerrar','help'=>'Usa un servidor dedicado vacío con Ubuntu 22.04 o 24.04. Se utilizarán los puertos, hosts y rutas guardados.',
  'ip'=>'IP del proxy','port'=>'Puerto SSH','user'=>'Usuario SSH','password'=>'Contraseña SSH','fingerprint'=>'Huella SSH esperada (opcional)','tls'=>'Certificado HTTPS público',
  'tlsLater'=>'Configurar un certificado público de confianza por separado','tlsPublic'=>'Solicitar un certificado IP con renovación automática','tlsHelp'=>'El puerto 80 debe ser accesible para un certificado IP público. Revisa las condiciones del certificado en el plan.',
  'fresh'=>'Este servidor está vacío y dedicado a este proxy.','prepare'=>'Comprobar conexión y revisar','review'=>'Revisar instalación','hostKey'=>'Huella del servidor SSH','ports'=>'Puertos guardados','hosts'=>'Rutas de hosts guardadas','revision'=>'Revisión guardada',
  'impact'=>'La instalación añade paquetes y servicios del proxy en este destino. No reinicia los servicios actuales de MAIN ni de los balanceadores. Comprueba el cortafuegos y el HTTPS público antes de usarlo.',
  'reviewed'=>'He revisado el destino, la huella SSH, las condiciones del certificado y el impacto en los servicios.','confirm'=>'Confirmar e instalar','cancel'=>'Cancelar plan','progress'=>'Progreso de instalación','saveFirst'=>'Guarda la configuración antes de iniciar la instalación.',
  'working'=>'Conectando al servidor…','queued'=>'En espera','running'=>'Instalando y verificando…','succeeded'=>'Instalación del proxy verificada','failed'=>'Instalación detenida','attention'=>'La instalación requiere revisión','cancelled'=>'Plan cancelado','expired'=>'Plan caducado','unknown'=>'El resultado requiere revisión',
  'requestFailed'=>'No se pudo confirmar la respuesta. Actualiza el estado antes de intentarlo de nuevo.','badSession'=>'Tu sesión ha cambiado. Recarga la página.','sshFailed'=>'Acceso SSH rechazado. Comprueba la contraseña root actual.','freshFailed'=>'El servidor no está vacío. Los datos existentes no se sustituyeron.','profileChanged'=>'La configuración guardada ha cambiado. Guarda y revisa un plan nuevo.','targetBusy'=>'Ya existe una instalación para este destino. Revisa su estado.','tlsFailed'=>'Comprueba el certificado público, los puertos y el cortafuegos del proveedor.','done'=>'La tarea en segundo plano ha terminado. Revisa el estado y diagnóstico del proxy.','job'=>'Tarea','phase'=>'Paso actual','refresh'=>'Actualizar instalación','newPlan'=>'Revisar otra instalación','cancelFailed'=>'No se pudo confirmar la cancelación. Conserva el plan y actualiza su estado.'
 ]
];
$installExtras=[
 'en'=>['hostKeyFailed'=>'The SSH fingerprint did not match. Verify the target key before reviewing a new plan.','phases'=>['queued'=>'Waiting for the installer','preflight'=>'Checking the fresh server','registering'=>'Preparing the proxy identity','installing'=>'Installing proxy packages and services','verifying'=>'Verifying applied settings and ports','tls'=>'Preparing the public certificate','finished'=>'Background task finished','worker_interrupted'=>'The worker result needs review']],
 'ar'=>['hostKeyFailed'=>'بصمة SSH لا تطابق المتوقع. تحقق من هوية السيرفر قبل مراجعة خطة جديدة.','phases'=>['queued'=>'في انتظار المثبّت','preflight'=>'فحص السيرفر الفارغ','registering'=>'تجهيز هوية البروكسي','installing'=>'تنصيب حزم البروكسي وخدماته','verifying'=>'التحقق من الإعدادات المطبّقة والبورتات','tls'=>'تجهيز الشهادة العامة','finished'=>'انتهت المهمة الخلفية','worker_interrupted'=>'نتيجة العامل تحتاج مراجعة']],
 'fr'=>['hostKeyFailed'=>'L’empreinte SSH ne correspond pas. Vérifiez la clé de la cible avant de revoir un plan.','phases'=>['queued'=>'En attente de l’installateur','preflight'=>'Vérification du serveur vierge','registering'=>'Préparation de l’identité du proxy','installing'=>'Installation des paquets et services','verifying'=>'Vérification des paramètres et des ports','tls'=>'Préparation du certificat public','finished'=>'Tâche terminée','worker_interrupted'=>'Le résultat doit être vérifié']],
 'es'=>['hostKeyFailed'=>'La huella SSH no coincide. Verifica la clave del destino antes de revisar otro plan.','phases'=>['queued'=>'Esperando al instalador','preflight'=>'Comprobando el servidor vacío','registering'=>'Preparando la identidad del proxy','installing'=>'Instalando paquetes y servicios','verifying'=>'Verificando ajustes y puertos','tls'=>'Preparando el certificado público','finished'=>'Tarea finalizada','worker_interrupted'=>'El resultado requiere revisión']]
];
$installLocale=array_key_exists($rUserInfo['lang']??'en',$installWords)?$rUserInfo['lang']:'en';
$installWords=array_replace($installWords[$installLocale],$installExtras[$installLocale]);
$installTlsWords=[
 'en'=>['enableForTls'=>'Enable the saved proxy profile before requesting a public IP certificate.','port80ForTls'=>'Save HTTP port 80 in the proxy profile before requesting a public IP certificate.','installedDisabled'=>'Installed and synchronized. The proxy remains disabled according to your saved configuration.','upstreams'=>'Saved upstream servers','capacity'=>'Connection limit'],
 'ar'=>['enableForTls'=>'فعّل إعدادات البروكسي المحفوظة قبل طلب شهادة IP عامة.','port80ForTls'=>'احفظ منفذ HTTP رقم 80 ضمن إعدادات البروكسي قبل طلب شهادة IP عامة.','installedDisabled'=>'تم التنصيب والمزامنة. البروكسي ما زال معطلًا طبقًا لإعداداتك المحفوظة.','upstreams'=>'السيرفرات الخلفية المحفوظة','capacity'=>'الحد الأقصى للاتصالات'],
 'fr'=>['enableForTls'=>'Activez la configuration enregistrée avant de demander un certificat IP public.','port80ForTls'=>'Enregistrez le port HTTP 80 avant de demander un certificat IP public.','installedDisabled'=>'Installé et synchronisé. Le proxy reste désactivé selon votre configuration enregistrée.','upstreams'=>'Serveurs sources enregistrés','capacity'=>'Limite de connexions'],
 'es'=>['enableForTls'=>'Activa la configuración guardada antes de solicitar un certificado IP público.','port80ForTls'=>'Guarda el puerto HTTP 80 antes de solicitar un certificado IP público.','installedDisabled'=>'Instalado y sincronizado. El proxy sigue desactivado según tu configuración guardada.','upstreams'=>'Servidores de origen guardados','capacity'=>'Límite de conexiones']
];
$installWords=array_replace($installWords,$installTlsWords[$installLocale]);
$installNoteWords=[
 'en'=>[
  'savedProfile'=>'Uses the existing saved proxy profile, listener ports, hosts, upstream routes and enabled or disabled state. No duplicate proxy is created.',
  'freshProxy'=>'The target must be a fresh dedicated Ubuntu 22.04 or 24.04 x86_64 server. Existing installations and occupied ports are refused.',
  'passwordSecret'=>'The root password is encrypted temporarily, never sent to the AI, and removed when execution starts, the plan is cancelled or it expires.',
  'sshFingerprint'=>'Verify the captured SSH fingerprint before confirming. Execution trusts this key and stops if it changes.',
  'partialFailure'=>'A partial failure requires manual inspection of installed packages, applied settings and ports. There is no automatic retry or data reset; failed verification may disable this proxy.',
  'publicTLS'=>'Confirmation requests an ACME public IP certificate with automatic renewal and accepts the certificate terms. Port 80 must be reachable from the public Internet.',
  'localTLS'=>'The initial HTTPS certificate is generated locally. Configure a trusted certificate before expecting public HTTPS monitoring to report healthy.'
 ],
 'ar'=>[
  'savedProfile'=>'يستخدم ملف البروكسي الحالي وبورتات الاستماع والهوستات والتوجيهات الخلفية وحالة التفعيل أو التعطيل المحفوظة. لا ينشئ بروكسي مكررًا.',
  'freshProxy'=>'يجب أن يكون الهدف سيرفرًا فارغًا مخصصًا يعمل بـUbuntu 22.04 أو 24.04 بمعمارية x86_64. تُرفض التثبيتات الموجودة والبورتات المشغولة.',
  'passwordSecret'=>'تُشفّر كلمة مرور root مؤقتًا، ولا تُرسل إلى الذكاء الاصطناعي، وتُحذف عند بدء التنفيذ أو إلغاء الخطة أو انتهاء صلاحيتها.',
  'sshFingerprint'=>'تحقق من بصمة SSH الملتقطة قبل التأكيد. يثق التنفيذ بهذه البصمة ويتوقف إذا تغيرت.',
  'partialFailure'=>'الفشل الجزئي يحتاج مراجعة يدوية للحزم المثبتة والإعدادات المطبقة والبورتات. لا توجد إعادة محاولة تلقائية أو تصفير للبيانات؛ وقد يتعطل هذا البروكسي إذا فشل التحقق.',
  'publicTLS'=>'بالتأكيد تطلب شهادة IP عامة عبر ACME مع التجديد التلقائي وتوافق على شروط إصدارها. يجب أن يكون منفذ 80 متاحًا من الإنترنت العام.',
  'localTLS'=>'شهادة HTTPS الأولية مولّدة محليًا. اضبط شهادة موثوقة قبل توقع ظهور فحص HTTPS العام بحالة سليمة.'
 ],
 'fr'=>[
  'savedProfile'=>'Utilise le profil de proxy existant, les ports d’écoute, les hôtes, les routes vers les sources et l’état activé ou désactivé enregistrés. Aucun proxy en double n’est créé.',
  'freshProxy'=>'La cible doit être un serveur dédié vierge Ubuntu 22.04 ou 24.04 x86_64. Les installations existantes et les ports occupés sont refusés.',
  'passwordSecret'=>'Le mot de passe root est chiffré temporairement, jamais envoyé à l’IA, puis supprimé au démarrage, à l’annulation ou à l’expiration du plan.',
  'sshFingerprint'=>'Vérifiez l’empreinte SSH capturée avant de confirmer. L’exécution fait confiance à cette clé et s’arrête si elle change.',
  'partialFailure'=>'Un échec partiel exige une inspection manuelle des paquets installés, des paramètres appliqués et des ports. Aucun nouvel essai automatique ni réinitialisation des données ; un échec de vérification peut désactiver ce proxy.',
  'publicTLS'=>'La confirmation demande un certificat IP public ACME avec renouvellement automatique et accepte les conditions du certificat. Le port 80 doit être accessible depuis Internet.',
  'localTLS'=>'Le certificat HTTPS initial est généré localement. Configurez un certificat de confiance avant d’attendre un état sain de la surveillance HTTPS publique.'
 ],
 'es'=>[
  'savedProfile'=>'Utiliza el perfil de proxy existente, los puertos de escucha, los hosts, las rutas a servidores de origen y el estado activado o desactivado guardados. No crea un proxy duplicado.',
  'freshProxy'=>'El destino debe ser un servidor dedicado vacío con Ubuntu 22.04 o 24.04 x86_64. Se rechazan las instalaciones existentes y los puertos ocupados.',
  'passwordSecret'=>'La contraseña root se cifra temporalmente, nunca se envía a la IA y se elimina al iniciar la ejecución, cancelar el plan o caducar.',
  'sshFingerprint'=>'Verifica la huella SSH capturada antes de confirmar. La ejecución confía en esa clave y se detiene si cambia.',
  'partialFailure'=>'Un fallo parcial requiere revisar manualmente los paquetes instalados, los ajustes aplicados y los puertos. No hay reintento automático ni borrado de datos; una verificación fallida puede desactivar este proxy.',
  'publicTLS'=>'Al confirmar solicitas un certificado IP público ACME con renovación automática y aceptas sus condiciones. El puerto 80 debe ser accesible desde Internet.',
  'localTLS'=>'El certificado HTTPS inicial se genera localmente. Configura un certificado de confianza antes de esperar un estado correcto en la supervisión HTTPS pública.'
 ]
];
$installWords=array_replace($installWords,$installNoteWords[$installLocale]);
$it=static fn($key)=>$e($installWords[$key]??$key);
?>
<link rel="stylesheet" href="<?= $e($asset('proxy.css')) ?>">
<section class="hp" id="horus-proxy" dir="<?= $ar?'rtl':'ltr' ?>">
 <header class="hp-hero"><div><span class="hp-eyebrow"><?= $e(\Horus\Ui\Branding::name()) ?> · PROXY CONTROL</span><h1><?= $t('Your streaming edge','بوابة البث الخاصة بك') ?></h1><p><?= $t('One proxy. Multiple ports. Routes that you control.','بروكسي واحد، بورتات متعددة، وتوجيه تتحكم فيه بالكامل.') ?></p></div><a href="./proxies" class="btn btn-outline-light"><?= $t('All proxies','كل البروكسيات') ?></a></header>
 <div class="hp-status" aria-live="polite"><span id="hp-state" class="hp-pill">—</span><span id="hp-sync"></span><button type="button" class="btn btn-sm btn-outline-primary" id="hp-refresh"><?= $t('Refresh','تحديث') ?></button></div>
 <div id="hp-message" role="alert" hidden></div>
 <form id="hp-form">
  <div class="hp-grid">
   <main>
    <section class="hp-card"><div class="hp-heading"><span>01</span><h2><?= $t('Identity & upstreams','الهوية والسيرفرات الخلفية') ?></h2></div>
     <div class="hp-fields"><label><?= $t('Proxy name','اسم البروكسي') ?><input class="form-control" name="name" required maxlength="150"></label><label><?= $t('Proxy IP address','عنوان IP للبروكسي') ?><input class="form-control" name="server_ip" dir="ltr" required <?= $proxyId?'readonly':'' ?>></label></div>
     <label class="hp-toggle"><input type="checkbox" name="enabled"> <?= $t('Enable traffic after installation','السماح بمرور الاتصالات بعد التثبيت') ?></label>
     <div class="hp-fields"><label><?= $t('Available upstream servers','السيرفرات الخلفية المتاحة') ?><select name="parent_ids" class="form-select" multiple size="4"><?php foreach($proxyParents as $parent): ?><option value="<?= (int)$parent['id'] ?>"><?= $e($parent['server_name']) ?> · <?= $e($parent['server_ip']) ?></option><?php endforeach ?></select></label><label><?= $t('Default upstream','السيرفر الخلفي الافتراضي') ?><select name="default_parent_id" class="form-select"><?php foreach($proxyParents as $parent): ?><option value="<?= (int)$parent['id'] ?>"><?= $e($parent['server_name']) ?></option><?php endforeach ?></select><small><?= $t('A host without an explicit route uses this server.','الدومين بدون توجيه مخصص يستخدم هذا السيرفر.') ?></small></label></div>
    </section>
    <section class="hp-card"><div class="hp-heading"><span>02</span><h2><?= $t('Ports & host routing','البورتات وتوجيه الهوستات') ?></h2></div>
     <div class="hp-fields"><label>HTTP<input name="http_ports" class="form-control" dir="ltr" placeholder="80, 8080, 8880"><small><?= $t('Comma-separated. First port is the advertised port.','افصل بفاصلة؛ أول بورت يستخدم في روابط البانل.') ?></small></label><label>HTTPS<input name="https_ports" class="form-control" dir="ltr" placeholder="443, 8443"><small><?= $t('TLS 1.2 / 1.3. Ports must not overlap.','TLS 1.2 / 1.3، بدون تكرار بين القائمتين.') ?></small></label></div>
     <div class="hp-host-heading"><h3><?= $t('Hostnames','الهوستات') ?></h3><button type="button" class="btn btn-sm btn-outline-primary" id="hp-add-host">+ <?= $t('Add host','إضافة هوست') ?></button></div><div id="hp-hosts"></div>
     <p class="hp-note"><?= $t('Choose Default for domain aliases, or select a different upstream per domain. DNS must point to the proxy.','اختر الافتراضي لعدة دومينات لنفس السيرفر، أو خصص سيرفرًا مختلفًا لكل دومين. يجب توجيه DNS إلى البروكسي.') ?></p>
     <div class="hp-toggles"><label><input type="checkbox" name="allow_ip_access"> <?= $t('Allow access by IP','السماح بالدخول بالـIP') ?></label><label><input type="checkbox" name="reject_unknown_hosts"> <?= $t('Reject unknown hosts','رفض الهوستات غير المعروفة') ?></label><label><input type="checkbox" name="http2"> HTTP/2</label><label><input type="checkbox" name="prefer_https"> <?= $t('Prefer HTTPS for generated URLs','تفضيل HTTPS في روابط المشاهدة') ?></label><label><input type="checkbox" name="allow_admin"> <?= $t('Allow admin pages through proxy','السماح بصفحات الإدارة عبر البروكسي') ?></label></div>
    </section>
    <section class="hp-card"><div class="hp-heading"><span>03</span><h2><?= $t('Capacity & protection','السعة والحماية') ?></h2></div><div class="hp-fields hp-limits">
    <?php $labels=['connection_limit'=>['Total concurrent requests','إجمالي الطلبات المتزامنة'],'per_ip_connections'=>['Concurrent requests per IP (0 = off)','الطلبات المتزامنة لكل IP (0 تعطيل)'],'requests_per_second'=>['Requests / second per IP (0 = off)','طلبات في الثانية لكل IP (0 تعطيل)'],'request_burst'=>['Request burst','هامش زيادة الطلبات'],'worker_connections'=>['Connections per worker','اتصالات كل عامل'],'worker_processes'=>['Workers (0 = automatic)','عدد العمال (0 تلقائي)'],'connect_timeout'=>['Upstream connect timeout (s)','مهلة الاتصال بالسيرفر (ثانية)'],'read_timeout'=>['Upstream idle read timeout (s)','مهلة خمول قراءة البث (ثانية)'],'send_timeout'=>['Send timeout (s)','مهلة الإرسال (ثانية)'],'keepalive_timeout'=>['Keep-alive timeout (s)','مهلة الاتصال المستمر (ثانية)'],'header_timeout'=>['Header timeout (s)','مهلة ترويسة الطلب (ثانية)'],'client_body_mb'=>['Maximum body (MB)','أقصى حجم للطلب (MB)']];
    foreach(\XcVm\Core\Proxy\ProxyProfile::LIMITS as $key=>[$min,$max,$default]): ?><label><?= $e($t(...$labels[$key])) ?><input class="form-control" type="number" name="<?= $key ?>" min="<?= $min ?>" max="<?= $max ?>" required></label><?php endforeach ?></div>
    <p class="hp-note"><?= $t('Nginx counts simultaneous requests; an HTTP/2 connection may carry several. Rate limits are disabled by default for player compatibility.','Nginx يحسب الطلبات المتزامنة؛ اتصال HTTP/2 قد يحمل أكثر من طلب. حدود معدل الطلبات معطلة افتراضيًا لتوافق المشغلات.') ?></p></section>
    <section class="hp-card"><div class="hp-heading"><span>04</span><h2><?= $t('Monitoring & incidents','المراقبة وتنبيهات الأعطال') ?></h2></div>
     <label class="hp-toggle"><input type="checkbox" name="monitor_enabled"> <?= $t('Automatically check every confirmed port','فحص كل البورتات المطبّقة تلقائيًا') ?></label>
     <div class="hp-fields"><?php $monitorLabels=['monitor_interval'=>['Check interval (seconds)','الفاصل بين الفحوص (ثانية)'],'monitor_timeout'=>['Timeout per port (seconds)','مهلة كل بورت (ثانية)'],'monitor_failures'=>['Failures before an alert','مرات الفشل قبل التنبيه'],'monitor_recoveries'=>['Successes before recovery','مرات النجاح لتأكيد التعافي'],'certificate_warning_hours'=>['Certificate warning (hours before expiry)','التنبيه قبل انتهاء الشهادة (ساعة)']];foreach(\XcVm\Core\Proxy\ProxyProfile::MONITOR_LIMITS as $key=>[$min,$max,$default]): ?><label><?= $e($t(...$monitorLabels[$key])) ?><input class="form-control" type="number" name="<?= $key ?>" min="<?= $min ?>" max="<?= $max ?>" required></label><?php endforeach ?></div>
     <details><summary><?= $t('Private certificate authority for diagnostics','شهادة CA خاصة بفحص البروكسي') ?></summary><label class="mt-3"><?= $t('Public CA PEM (blank = system trust)','شهادة CA العامة بصيغة PEM (فارغ = الشهادات الموثوقة للنظام)') ?><textarea class="form-control" name="monitor_ca" rows="4" dir="ltr" placeholder="-----BEGIN CERTIFICATE-----"></textarea></label><p class="hp-note"><?= $t('For a private test certificate only. TLS name and certificate checks always remain enabled.','للشهادات التجريبية الخاصة. يظل التحقق من اسم السيرفر وصلاحية الشهادة مفعّلًا دائمًا.') ?></p></details>
     <?php if($proxyId): ?><a class="btn btn-outline-primary mt-3" href="./proxies?monitor=<?= $proxyId ?>"><?= $t('Open monitoring & history','فتح المراقبة وسجل الإعدادات') ?></a><?php endif ?>
    </section>
    <details class="hp-card"><summary><?= $t('Advanced network & upstream TLS','الشبكة المتقدمة وشهادات السيرفرات الخلفية') ?></summary><div class="hp-fields mt-3"><label><?= $t('Trusted forwarding networks only','شبكات موثوقة لتمرير IP المشاهد فقط') ?><textarea name="trusted_proxies" class="form-control" dir="ltr" placeholder="203.0.113.0/24"></textarea></label><label><?= $t('Optional local outbound bind IP','IP محلي اختياري للاتصال بالسيرفر الخلفي') ?><input name="outbound_bind_ip" class="form-control" dir="ltr"></label></div><p class="hp-note"><?= $t('Leave trusted networks empty for direct viewers. Only list your actual CDN / reverse proxy.','اترك الشبكات فارغة للمشاهدين المباشرين. أضف فقط شبكات CDN أو البروكسي العكسي الذي تديره.') ?></p>
    <?php foreach($proxyParents as $parent): $pid=(int)$parent['id']; ?><details class="hp-upstream" data-upstream="<?= $pid ?>"><summary><?= $e($parent['server_name']) ?> · TLS</summary><label><?= $t('Certificate name (blank = server IP)','اسم الشهادة (فارغ = IP السيرفر)') ?><input class="form-control" data-tls-name="<?= $pid ?>" dir="ltr"></label><label><?= $t('Additional public CA / certificate PEM','شهادة CA أو شهادة عامة إضافية PEM') ?><textarea class="form-control" data-ca="<?= $pid ?>" rows="4" dir="ltr" placeholder="-----BEGIN CERTIFICATE-----"></textarea></label></details><?php endforeach ?></details>
   </main>
   <aside><section class="hp-card hp-deploy"><span class="hp-eyebrow">EDGE AGENT</span><h2><?= $t('Save → install → verify','احفظ ← ثبّت ← تحقق') ?></h2><p><?= $t('Saving creates a desired revision. Applied means a running nginx worker has confirmed that revision.','الحفظ ينشئ نسخة إعدادات مطلوبة. «مطبّق» تعني أن عامل Nginx يعمل بها وأكد تفعيلها.') ?></p><button class="btn btn-primary w-100" id="hp-save" type="submit"><?= $t('Save configuration','حفظ الإعدادات') ?></button>
   <?php if(Authorization::isFullAdmin()): ?><button class="btn btn-primary w-100 mt-2" id="hp-install-open" type="button" <?= $proxyId?'':'disabled' ?>><?= $it('open') ?></button><button class="btn btn-outline-primary w-100 mt-2" id="hp-package" type="button" <?= $proxyId?'':'disabled' ?>><?= $t('Download private installer','تحميل حزمة التثبيت الخاصة') ?></button><?php endif ?>
   <p class="hp-note mt-3"><?= $t('The package contains a private key for this proxy only. Keep it private. Install on a separate Ubuntu 22.04 / 24.04 server.','الحزمة تحتوي على مفتاح خاص بهذا البروكسي فقط. احفظها بسرية وثبّتها على سيرفر منفصل Ubuntu 22.04 / 24.04.') ?></p>
   <p class="hp-note"><?= $t('Auto certificates use a local CA for testing. For public HTTPS, place a trusted certificate and key under /opt/horus_proxy/tls/ and enter their alias per host.','شهادات auto تستخدم CA محلية للتجربة. لـHTTPS عام، ضع الشهادة الموثوقة والمفتاح داخل /opt/horus_proxy/tls/ واكتب اسمهما في خانة الشهادة للهوست.') ?></p><code id="hp-revision"></code></section></aside>
  </div>
 </form>
 <?php if(Authorization::isFullAdmin()): ?>
 <dialog id="hp-install-dialog" class="hp-install-dialog" aria-labelledby="hp-install-title">
  <div class="hp-install-heading"><h2 id="hp-install-title"><?= $it('title') ?></h2><button type="button" id="hp-install-close" class="btn btn-sm btn-outline-secondary" aria-label="<?= $it('close') ?>">×</button></div>
  <p class="hp-note"><?= $it('help') ?></p><p id="hp-install-message" class="hp-install-message" role="alert" hidden></p>
  <form id="hp-install-form" autocomplete="off">
   <section id="hp-install-details">
    <div class="hp-fields"><label><?= $it('ip') ?><input id="hp-install-ip" class="form-control" dir="ltr" readonly></label><label><?= $it('port') ?><input id="hp-install-port" name="ssh_port" class="form-control" type="number" min="1" max="65535" value="22" required></label></div>
    <div class="hp-fields"><label><?= $it('user') ?><input id="hp-install-user" name="root_username" class="form-control" value="root" readonly autocomplete="username"></label><label><?= $it('password') ?><input id="hp-install-password" name="root_password" class="form-control" type="password" autocomplete="current-password" maxlength="512" required></label></div>
    <label><?= $it('fingerprint') ?><input id="hp-install-fingerprint" name="expected_hostkey" class="form-control" dir="ltr" maxlength="128" placeholder="SHA1:… / 40 hex"></label>
    <label class="mt-3"><?= $it('tls') ?><select id="hp-install-tls" name="tls_mode" class="form-select"><option value="later"><?= $it('tlsLater') ?></option><option value="public_ip"><?= $it('tlsPublic') ?></option></select></label><p class="hp-note"><?= $it('tlsHelp') ?></p>
    <label class="hp-install-check"><input id="hp-install-fresh" type="checkbox" required> <?= $it('fresh') ?></label>
    <button id="hp-install-prepare" class="btn btn-primary" type="submit"><?= $it('prepare') ?></button>
   </section>
  </form>
  <section id="hp-install-review" hidden><h3><?= $it('review') ?></h3><dl id="hp-install-plan" class="hp-install-plan"></dl><ul id="hp-install-notes" class="hp-note"></ul><p class="hp-install-impact"><?= $it('impact') ?></p><label class="hp-install-check"><input id="hp-install-reviewed" type="checkbox"> <?= $it('reviewed') ?></label><div class="hp-install-actions"><button id="hp-install-confirm" class="btn btn-primary" type="button"><?= $it('confirm') ?></button><button id="hp-install-cancel" class="btn btn-outline-secondary" type="button"><?= $it('cancel') ?></button></div></section>
  <section id="hp-install-progress" hidden><h3><?= $it('progress') ?></h3><p id="hp-install-state" role="status" aria-live="polite"></p><dl id="hp-install-progress-meta" class="hp-install-plan"></dl><p id="hp-install-result" class="hp-note"></p><div class="hp-install-actions"><button id="hp-install-status" class="btn btn-outline-primary" type="button"><?= $it('refresh') ?></button><button id="hp-install-new" class="btn btn-outline-secondary" type="button" hidden><?= $it('newPlan') ?></button></div></section>
 </dialog>
 <?php endif ?>
</section>
<script type="application/json" id="hp-data"><?= json_encode(['id'=>$proxyId,'profile'=>$profile,'revision'=>$profileRevision,'csrf'=>$_SESSION['horus_proxy_csrf'],'ar'=>$ar,'install_words'=>$installWords,'parents'=>array_map(static fn($r)=>['id'=>(int)$r['id'],'name'=>$r['server_name']],$proxyParents)],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?></script>
<?php LayoutRenderer::renderFooter('admin'); ?>
<script src="<?= $e($asset('proxy.js')) ?>" defer></script>
</body></html>
