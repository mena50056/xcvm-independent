<?php
declare(strict_types=1);
/** Navigation and first-paint balances through the real reseller header/menu. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
define('MAIN_HOME', $root . '/panel/src/');
define('PAGE_NAME', 'dashboard');
define('XC_VM_VERSION', 'test');
putenv('HORUS_UI_BASE_PATH=/AZIPTV');putenv('HORUS_UI_STATE=' . sys_get_temp_dir() . '/aziptv-reseller-no-runtime-state');
require MAIN_HOME . 'vendor/autoload.php';
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Localization\Translator;
use XcVm\Core\Module\CoreResellerNavbarProvider;
function verifyResellerUI(bool $ok, string $why): void { if (!$ok) { throw new RuntimeException($why); } }
$rUserInfo = ['id'=>101,'username'=>'test_reseller','credits'=>123.4567,'theme'=>1,'ui_prefs'=>'{}'];
$rPermissions = ['is_reseller'=>1,'create_line'=>1,'create_mag'=>1,'create_enigma'=>1,'create_sub_resellers'=>1,'can_generate_trials'=>1,'can_view_vod'=>1,'reseller_client_connection_logs'=>1];
$rSettings = ['header_stats'=>0,'hide_active_codes'=>0];$rMobile = false;$rGenTrials = true;$_TITLE = 'Reseller';$_PAGE = 'dashboard';
$language=Translator::class;SettingsManager::set($rSettings);Translator::init(MAIN_HOME.'Core/Localization/lang');Translator::setLanguage('en');CoreResellerNavbarProvider::register();
ob_start();require MAIN_HOME . 'Public/Views/layouts/reseller/header.php';$header=(string)ob_get_clean();
verifyResellerUI(str_contains($header, '<span id="owner_credits">123.4567</span>'), 'Fractional credits lost during first paint');
verifyResellerUI(str_contains($header, '<title>AZIPTV | Reseller</title>'), 'Tenant identity missing');
verifyResellerUI(str_contains($header, 'reseller-review.css'), 'Reseller fit styles not shipped to header');
function activeHrefs(string $page, array $query): array {
    global $rSettings;$_GET=$query;
    $builder = new XcResellerMenuBuilder(false,$rSettings,Translator::class,$page);
    $doc=new DOMDocument();@$doc->loadHTML('<ul>'.$builder->renderInner().'</ul>');$path=new DOMXPath($doc);$links=[];
    foreach($path->query('//li[contains(concat(" ",normalize-space(@class)," ")," active ")]/a') as $anchor){$href=$anchor->getAttribute('href');if($href!=='javascript:void(0);')$links[]=$href;}
    return $links;
}
foreach(['line'=>'lines','mag'=>'mags','enigma'=>'enigmas','user'=>'users'] as $editor=>$list){
    verifyResellerUI(activeHrefs($editor,['id'=>'5'])===[$list], 'Edit form highlights Add instead of Manage: '.$editor);
    verifyResellerUI(activeHrefs($editor,[])===[$editor], 'New form lost Add highlight: '.$editor);
}
foreach(['line','mag','enigma'] as $editor){
    verifyResellerUI(activeHrefs($editor,['trial'=>'1'])===[$editor.'?trial=1'], 'Trial entry does not match trial form');
    verifyResellerUI(activeHrefs($editor,['id'=>'5','trial'=>'1'])!==[$editor.'?trial=1'], 'Editing cannot highlight trial creation');
}
verifyResellerUI(activeHrefs('ticket_view',['id'=>1])===['tickets'], 'Ticket conversation lost list context');
verifyResellerUI(activeHrefs('category_template',['id'=>1])===['category_templates'], 'Category editor lost list context');
$rPermissions['create_line']=0;
$restricted=activeHrefs('line',[]);verifyResellerUI($restricted===[], 'Hidden line permission still exposes its Add entry');
echo "PASS: reseller tenant identity, precise first-paint credits, add/edit/trial/sidebar contexts and permission-hidden navigation\n";
