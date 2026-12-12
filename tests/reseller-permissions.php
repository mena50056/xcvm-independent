<?php
declare(strict_types=1);
/** Runtime boundary checks: isolated actors and read-only fake repositories, no server. */
namespace XcVm\Core\Config {
    final class SettingsManager { public static function get($key) { return $key==='default_entries'?25:($key==='channel_number_type'?'auto':false); } public static function getBool($key) {return false;} }
    final class DomainResolver { public static function resolve($id, $ssl=false, $servers=null) {if(defined('HORUS_FULL_UI') && HORUS_FULL_UI && !isset($servers[2]))throw new \RuntimeException('PROXY_SERVER_MAP_REQUIRED');return 'https://broadcast.example:8443/';} }
}
namespace XcVm\Infrastructure\Redis { final class RedisManager {} }
namespace XcVm\Core\Localization { final class Translator {public static function setLanguage($language) {$GLOBALS['language_writes'][]=$language;}} }
namespace XcVm\Infrastructure\Cache { final class CacheReader { public static function get($key) { return $GLOBALS['cache_fixture']??null; } } }
namespace XcVm\Infrastructure\Database {
    final class DatabaseFactory { public static function get() { return $GLOBALS['fixture_db']; } }
}
namespace XcVm\Core\Auth {
    final class Authorization { public static function check($type,$id) { return in_array((int)$id,$type==='line'?[100]:[10,11],true); } }
    final class ApiTokens { public static function userFor(...$args) { return 10; } public static function allows(...$args) { return true; } }
    final class AuthRepository {
        public static function getPermissions($id) { return ['is_reseller'=>1,'create_line'=>0,'create_sub_resellers'=>0]; }
        public static function getGroupPermissions($id) { return []; }
    }
}
namespace XcVm\Core\Util {
    final class NetworkUtils { public static function getUserIP() { return '127.0.0.1'; } }
    final class ImageUtils { public static function validateURL($url) {return null;} }
}
namespace XcVm\Domain\Epg { final class EpgService { public static function getStreamsEpg($channels,$start,$finish) {$GLOBALS['epg_hours']=($finish-$start)/3600;return [];} } }
namespace XcVm\Domain\User {
    final class UserRepository {
        public static function getRegisteredUserById($id) { return str_starts_with($GLOBALS['fixture_mode']??'','audit-') && (int)$id===11?['id'=>11,'member_group_id'=>3,'username'=>'Fixture child','credits'=>3.875]:$GLOBALS['rUserInfo']; }
        public static function getSubUsers($id) { return []; }
        public static function getLineById($id) { $GLOBALS['line_reads']++; return (int)$id===100?['id'=>100,'member_id'=>10,'package_id'=>1,'exp_date'=>4102444800]:null; }
    }
    final class UserCredits {
        public static function amounts($row) {return $row;}
        public static function transferAll($from,$to) {return 3.875;}
        public static function transfer($from,$to,$amount) {$GLOBALS['transferred_credits']=$amount;return true;}
        public static function balance($id) {return 5.625;}
    }
    final class GroupService { public static function reservedGroups() {return [1,2];} }
    final class UserService { public static function deleteRegisteredUser(...$args) {return $args[0]===11 && $args[3]===10;} }
    final class ResellerAPI {
        public static function amount($amount) {return round((float)$amount,4);}
        public static function editResellerProfile($data) {return ['status'=>$GLOBALS['fixture_mode']==='profile-failure'?0:1,'data'=>[]];}
    }
}
namespace XcVm\Domain\Line {
    final class PackageService {
        public static function getById($id) { return ['package_name'=>'Fixture package']; }
        public static function getAll($group,$type=null) {return $group===3?[1=>['id'=>1,'is_line'=>1,'is_mag'=>0,'is_e2'=>0,'is_official'=>1,'is_trial'=>0],2=>['id'=>2,'is_line'=>0,'is_mag'=>1,'is_e2'=>0,'is_official'=>1,'is_trial'=>0],3=>['id'=>3,'is_line'=>1,'is_mag'=>0,'is_e2'=>0,'is_official'=>0,'is_trial'=>1]]:[];}
    }
}
namespace XcVm\Domain\Server { final class ServerRepository {public static function getAll() {return [1=>['is_main'=>1],2=>['server_type'=>1]];}} }
namespace XcVm\Domain\Bouquet {
    final class ResellerBouquetPolicy {
        public static function allowed($user) {return null;}
        public static function forOwner($db,$owner) {return null;}
        public static function ids($value) {return [];}
        public static function filter($ids,$allowed) {return $ids;}
    }
}
namespace XcVm\Domain\Stream {
    final class CategoryService { public static function getAllByType($type) {return [];} }
    final class CategoryTemplateService {
        public static function getTemplateById($id) { return ['id'=>$id,'owner_id'=>$id===10?10:20,'is_system'=>$id===30?1:0,'name'=>'Fixture']; }
        public static function canAccessTemplate($template,$user,$admin) { $GLOBALS['access_checks']++; return $template['owner_id']===$user['id'] || $template['is_system']===1; }
        public static function getEditorCategories($id) { $GLOBALS['editor_reads']++; if($id===20)throw new \RuntimeException('FOREIGN_EDITOR_READ'); return []; }
    }
}
namespace XcVm\Public\Controllers\Reseller {
    function setcookie($name,$value,...$options) {$GLOBALS['preference_writes'][$name]=$value;return true;}
    class BaseResellerController {
        protected function requirePermission() {}
        protected function setTitle($title) {}
        protected function render($view,$data=[]) { echo json_encode(['view'=>$view,'editable'=>$data['canEdit']??false,'limit'=>$data['rLimit']??null,'streams'=>$data['rStreamIDs']??null]); }
    }
}
namespace {
    final class XC_Bootstrap { public const CONTEXT_ADMIN='admin'; public static function boot($context) {} }
    final class FixtureDatabase {
        public int $calls=0;
        private string $lastSql='';
        public function fetchOne($sql,...$args) {
            $this->calls++;
            if(!str_contains($sql,'`created_by` IN (10)'))throw new RuntimeException('MISSING_VOUCHER_OWNER_SCOPE');
            if(($GLOBALS['fixture_mode']??'')==='voucher-foreign')return null;
            return ['id'=>1,'package_id'=>1,'dns_base'=>($GLOBALS['fixture_mode']==='voucher-dns'?'http://custom.example':''),'sub_username'=>'user&name','sub_password'=>'p+&? word','batch_name'=>'Fixture','status'=>1,'is_trial'=>0,'line_max_conn'=>1,'max_connections'=>1,'sub_exp_date'=>null,'subscriber_id'=>99,'activated_at'=>null,'created_at'=>1,'mac'=>'','device_id'=>'','activation_code'=>'ABC123'];
        }
        public function query($sql,...$args) {$this->calls++;$this->lastSql=$sql;if(str_contains($sql,'INSERT INTO `users_logs`'))$GLOBALS['audit_rows'][]=$args; return true;}
        public function beginTransaction() {return true;}
        public function commit() {return true;}
        public function rollback() {return true;}
        public function get_col() {return 3.875;}
        public function num_rows() {return str_contains($this->lastSql,'users_packages')?1:0;}
        public function get_row() {if(str_contains($this->lastSql,'SUM(`credits`)'))return ['credits'=>'13.2500'];return str_contains($this->lastSql,'users_packages')?['id'=>1,'bouquets'=>'[]','cost_credits'=>1.75,'official_duration'=>1,'official_duration_in'=>'months','trial_duration'=>1,'trial_duration_in'=>'days','check_compatible'=>0]:['count'=>1];}
        public function get_rows() {if(!str_contains($this->lastSql,'`id` IN (7)'))throw new RuntimeException('UNSCOPED_EPG_QUERY');return [['id'=>7,'stream_display_name'=>'Fixture channel','stream_icon'=>'','tv_archive_duration'=>0,'tv_archive_server_id'=>0,'category_id'=>'[]']];}
    }
    function checked(bool $value,string $message): void { if(!$value)throw new RuntimeException($message); }
    $root=dirname(__DIR__);
    require $root.'/panel/src/Core/Http/RequestManager.php';
    require $root.'/panel/src/Core/Auth/PageAuthorization.php';
    use XcVm\Core\Auth\PageAuthorization;
    use XcVm\Core\Http\RequestManager;
    $fixtureMode=$argv[1]??null;
    if($fixtureMode!=='--fixture') {
        foreach(['active_code','active_codes','active_codes_batch','line','lines'] as $route) {
            checked(!PageAuthorization::checkResellerPermissions($route,[]),'Missing flag must deny '.$route);
            checked(PageAuthorization::checkResellerPermissions($route,['create_line'=>1]),'Line permission must allow '.$route);
        }
        foreach(['user','users','user_logs'] as $route) {
            checked(!PageAuthorization::checkResellerPermissions($route,[]),'Missing user permission must deny '.$route);
            checked(PageAuthorization::checkResellerPermissions($route,['create_sub_resellers'=>1]),'User permission must allow '.$route);
        }
        $GLOBALS['rPermissions']=['create_line'=>1];
        checked(!PageAuthorization::checkResellerPermissions('active_codes',['create_line'=>0]),'Explicit API actor must override ambient account');
        $cases=['deny-details','deny-mass','deny-batchAction','deny-exportTxt','deny-generate','table-codes','table-logs','table-api-key','template-foreign','template-own','template-shared','voucher-hosted','voucher-legacy','voucher-dns','voucher-foreign','preview-revoked','preview-private','preview-type','preview-foreign','preview-owner','preview-orig','preview-owned','preview-trial-wrong','preview-trial','epg-mobile-missing','epg-mobile-corrupt','epg-invalid-default','guide-negative','guide-large','dashboard-fractional','geo-invalid','geo-missing','profile-failure','profile-success','profile-partial','audit-delete','audit-transfer'];
        foreach($cases as $case) {
            $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'--fixture',$case],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            checked(is_resource($process),'Cannot launch fixture');fclose($pipes[0]);$output=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($process);
            checked($exit===0 && trim($error)==='','Fixture failed '.$case.': '.$error);
            $result=json_decode($output,true,32,JSON_THROW_ON_ERROR);
            if(str_starts_with($case,'deny-') || str_starts_with($case,'table-')) {
                checked($result['status']===403 && $result['db_calls']===0,'Revoked permission queried data: '.$case);
                checked(!str_contains($result['body'],'ABC123'),'Voucher leaked: '.$case);
            } elseif(str_starts_with($case,'preview-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                if(in_array($case,['preview-owned','preview-trial'],true)) {
                    checked($body['result']===true && $result['db_calls']===1,'Allowed package preview failed: '.$case);
                    checked($body['data']['cost_credits']===1.75,'Fractional package price changed');
                    if($case==='preview-owned')checked($body['data']['exp_date']===date('Y-m-d H:i',strtotime('+1 months',4102444800)),'Owned renewal expiry not used');
                } else {
                    checked($result['status']===403 && $result['db_calls']===0 && $body['result']===false,'Private package or foreign owner reached metadata query: '.$case);
                    if($case==='preview-foreign')checked($result['line_reads']===0,'Foreign line fetched before authorization');
                }
            } elseif(str_starts_with($case,'audit-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($body['result']===true && count($result['audit_rows'])===1,'Credit action failed');
                $audit=$result['audit_rows'][0];
                checked($audit[3]===($case==='audit-delete'?3.875:2) && $audit[4]===5.625,'Fractional credit audit lost precision');
                if($case==='audit-transfer')checked($result['transferred_credits']===2,'Existing whole-credit transfer policy changed');
            } elseif(str_starts_with($case,'geo-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($body['result']===false && !isset($body['data']) && $result['db_calls']===0,'Unavailable GeoIP did not fail safely');
                checked(!str_contains($body['error'],'Reader') && !str_contains($body['error'],'.mmdb'),'GeoIP exception details leaked');
            } elseif(str_starts_with($case,'profile-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($body['result']===($case!=='profile-failure'),'Wrong profile save result');
                checked($result['preference_writes']===($case==='profile-success'?['hue'=>'125','theme'=>'1']:[]),'Failed/partial profile changed cookies');
                checked($result['language_writes']===($case==='profile-success'?['ar']:[]),'Failed/partial profile changed locale');
            } elseif(str_starts_with($case,'guide-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($result['timezone']==='Europe/London' && $result['epg_hours']===($case==='guide-negative'?1:24),'EPG timezone/window not bounded');
                checked(count($body['Channels'])===1 && $body['Channels'][0]['Id']===7,'EPG escaped allowed channel IDs');
            } elseif($case==='dashboard-fractional') {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($body['credits']===13.25 && $body['credits_assigned']===2.5,'Fractional own credits distorted assigned balance');
            } elseif(str_starts_with($case,'epg-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($body['view']==='epg_view' && $body['streams']===[7] && $body['limit']===($case==='epg-invalid-default'?25:1000),'Mobile EPG or missing/corrupt order failed');
            } elseif($case==='template-foreign') {
                checked($result['access_checks']===1 && $result['editor_reads']===0 && $result['body']==='','Foreign template reached editor');
            } elseif(str_starts_with($case,'template-')) {
                $body=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                checked($result['editor_reads']===1 && $body['editable']===($case==='template-own'),'Accessible template edit state incorrect');
            } elseif($case==='voucher-foreign') {
                checked($result['status']===404 && $result['body']==='','Foreign voucher leaked');
            } else {
                $data=json_decode($result['body'],true,32,JSON_THROW_ON_ERROR);
                $expected=$case==='voucher-hosted'?'https://broadcast.example:8443':($case==='voucher-dns'?'http://custom.example':'https://gui.example');
                checked($data['portal_url']===$expected,'Wrong public broadcast host: '.$case);
                checked($data['port']===($case==='voucher-hosted'?8443:($case==='voucher-dns'?80:443)),'Wrong broadcast port: '.$case);
                parse_str((string)parse_url($data['m3u_ts'],PHP_URL_QUERY),$query);
                checked($query['username']==='user&name' && $query['password']==='p+&? word','Playlist credentials were not URL encoded');
            }
        }
        echo "PASS: ".count($cases)." runtime reseller cases plus page capabilities, API actor isolation, template ownership, voucher URLs, package ownership and mobile EPG\n";
        exit;
    }
    $mode=$argv[2];$GLOBALS['fixture_mode']=$mode;
    define('PHP_ERRORS',true);define('SERVER_ID',1);
    if($mode==='voucher-hosted')define('HORUS_FULL_UI',true);
    $_SERVER['HTTP_X_REQUESTED_WITH']='XMLHttpRequest';$_SERVER['HTTP_HOST']='gui.example';$_SERVER['HTTPS']='on';$_SERVER['SERVER_PORT']=443;
    $GLOBALS['rUserInfo']=['id'=>10,'reports'=>[10],'member_group_id'=>3,'timezone'=>'UTC'];
    $GLOBALS['rPermissions']=['is_reseller'=>1,'create_line'=>0,'create_sub_resellers'=>0];
    $GLOBALS['fixture_db']=new FixtureDatabase();$GLOBALS['access_checks']=0;$GLOBALS['editor_reads']=0;$GLOBALS['line_reads']=0;$GLOBALS['language_writes']=[];$GLOBALS['preference_writes']=[];$GLOBALS['audit_rows']=[];
    $temporary=sys_get_temp_dir().'/reseller-boundary-'.bin2hex(random_bytes(8));mkdir($temporary,0700);mkdir($temporary.'/Public/Views/admin',0700,true);
    file_put_contents($temporary.'/bootstrap.php','<?php');file_put_contents($temporary.'/Public/Views/admin/active_code_details.php','<?php echo json_encode($d);');
    define('MAIN_HOME',$temporary.'/');
    ob_start();register_shutdown_function(static function()use($temporary){$body=ob_get_clean();echo json_encode(['status'=>http_response_code()?:200,'body'=>$body,'db_calls'=>$GLOBALS['fixture_db']->calls,'access_checks'=>$GLOBALS['access_checks'],'editor_reads'=>$GLOBALS['editor_reads'],'line_reads'=>$GLOBALS['line_reads'],'epg_hours'=>$GLOBALS['epg_hours']??null,'timezone'=>date_default_timezone_get(),'preference_writes'=>$GLOBALS['preference_writes'],'language_writes'=>$GLOBALS['language_writes'],'audit_rows'=>$GLOBALS['audit_rows'],'transferred_credits'=>$GLOBALS['transferred_credits']??null]);unlink($temporary.'/Public/Views/admin/active_code_details.php');unlink($temporary.'/bootstrap.php');rmdir($temporary.'/Public/Views/admin');rmdir($temporary.'/Public/Views');rmdir($temporary.'/Public');rmdir($temporary);});
    require $root.'/panel/src/Infrastructure/Database/DatabaseAware.php';
    if(str_starts_with($mode,'deny-') || str_starts_with($mode,'voucher-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/BaseResellerAjaxController.php';
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/ActiveCodeAjaxController.php';
        if(str_starts_with($mode,'voucher-'))$GLOBALS['rPermissions']['create_line']=1;
        RequestManager::set(['id'=>1]);
        $method=str_starts_with($mode,'voucher-')?'details':substr($mode,5);
        (new \XcVm\Public\Controllers\Reseller\Ajax\ActiveCodeAjaxController())->$method();
    } elseif(str_starts_with($mode,'table-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/ResellerTableController.php';
        $request=['id'=>$mode==='table-logs'?'reg_user_logs':'active_codes','draw'=>1];
        if($mode==='table-api-key') {$request['api_key']='fixture-token';$GLOBALS['rPermissions']['create_line']=1;}
        RequestManager::set($request);(new \XcVm\Public\Controllers\Reseller\ResellerTableController())->index();
    } elseif(str_starts_with($mode,'preview-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/BaseResellerAjaxController.php';
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/LineAjaxController.php';
        $GLOBALS['rPermissions']['create_line']=$mode==='preview-revoked'?0:1;
        $request=['package_id'=>in_array($mode,['preview-trial','preview-trial-wrong'],true)?($mode==='preview-trial'?3:1):1];
        if($mode==='preview-private')$request['package_id']=999;
        if($mode==='preview-type')$request['package_id']=2;
        if($mode==='preview-owner')$request['member_id']=20;
        if(in_array($mode,['preview-foreign','preview-owned','preview-orig'],true))$request['user_id']=$mode==='preview-foreign'?200:100;
        if(in_array($mode,['preview-owned','preview-orig'],true))$request['orig_id']=$mode==='preview-orig'?2:1;
        RequestManager::set($request);$method=str_contains($mode,'trial')?'getPackageTrial':'getPackage';
        (new \XcVm\Public\Controllers\Reseller\Ajax\LineAjaxController())->$method();
    } elseif(str_starts_with($mode,'audit-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/BaseResellerAjaxController.php';
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/UserAjaxController.php';
        $GLOBALS['rPermissions']['create_sub_resellers']=1;$GLOBALS['rPermissions']['delete_users']=1;
        RequestManager::set($mode==='audit-delete'?['user_id'=>11,'sub'=>'delete']:['id'=>11,'credits'=>'2.9','reason'=>'Fixture transfer']);
        $method=$mode==='audit-delete'?'regUser':'adjustCredits';
        (new \XcVm\Public\Controllers\Reseller\Ajax\UserAjaxController())->$method();
    } elseif(str_starts_with($mode,'geo-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/BaseResellerAjaxController.php';
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/LineAjaxController.php';
        define('GEOLITE2C_BIN',$temporary.'/missing.mmdb');
        RequestManager::set(['ip'=>$mode==='geo-invalid'?'invalid-address':'192.0.2.1']);
        (new \XcVm\Public\Controllers\Reseller\Ajax\LineAjaxController())->ipWhois();
    } elseif(str_starts_with($mode,'profile-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/ResellerPostController.php';define('STATUS_SUCCESS',1);
        RequestManager::set($mode==='profile-partial'?['action'=>'edit_profile','email'=>'fixture@example.invalid']:['action'=>'edit_profile','email'=>'fixture@example.invalid','hue'=>125,'theme'=>1,'lang'=>'ar']);
        (new \XcVm\Public\Controllers\Reseller\ResellerPostController())->index();
    } elseif(str_starts_with($mode,'guide-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/BaseResellerAjaxController.php';
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/StreamAjaxController.php';
        $GLOBALS['rPermissions']['can_view_vod']=1;$GLOBALS['rPermissions']['stream_ids']=[7];
        RequestManager::set(['timezone'=>'Invalid/Zone','channels'=>'7,8','hours'=>$mode==='guide-negative'?-1:9999,'category'=>'']);
        (new \XcVm\Public\Controllers\Reseller\Ajax\StreamAjaxController())->getEpg();
    } elseif($mode==='dashboard-fractional') {
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/BaseResellerAjaxController.php';
        require $root.'/panel/src/Public/Controllers/Reseller/Ajax/StatsAjaxController.php';
        $GLOBALS['rUserInfo']['credits']='10.7500';
        (new \XcVm\Public\Controllers\Reseller\Ajax\StatsAjaxController())->dashboard();
    } elseif(str_starts_with($mode,'epg-')) {
        require $root.'/panel/src/Public/Controllers/Reseller/ResellerEpgViewController.php';
        $GLOBALS['rMobile']=true;$GLOBALS['rPermissions']['stream_ids']=[7];$GLOBALS['db']=$GLOBALS['fixture_db'];
        $GLOBALS['rRequest']=['entries'=>$mode==='epg-invalid-default'?0:999999999];
        $GLOBALS['cache_fixture']=$mode==='epg-mobile-corrupt'?'invalid':null;
        (new \XcVm\Public\Controllers\Reseller\ResellerEpgViewController())->index();
    } else {
        require $root.'/panel/src/Public/Controllers/Reseller/ResellerCategoryTemplateController.php';
        RequestManager::set(['id'=>$mode==='template-own'?10:($mode==='template-shared'?30:20)]);
        (new \XcVm\Public\Controllers\Reseller\ResellerCategoryTemplateController())->index();
    }
}
