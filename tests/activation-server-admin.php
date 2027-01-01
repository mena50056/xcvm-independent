<?php
declare(strict_types=1);
if(($argv[1]??'')==='case'){
    class ActivationJobsFixture {
        public static function activation(array $input): array {
            return ['called'=>true,'operation'=>$input['operation'],'scrubbed'=>!isset($_POST['root_password'],$_REQUEST['root_password'])&&!isset($_POST['wire_key'],$_REQUEST['wire_key']),'keys'=>array_keys($input)];
        }
    }
    class_alias(ActivationJobsFixture::class,'XcVm\\Domain\\Management\\Jobs');
    $base=__DIR__.'/../panel/src/';
    require $base.'Core/Auth/Authorization.php';require $base.'Public/Controllers/ActivationServersUi.php';require $base.'Public/Controllers/Admin/Ajax/BaseAjaxController.php';require $base.'Public/Controllers/Admin/Ajax/ActivationServersAjaxController.php';
    $case=$argv[2];$db=(object)['fixture'=>true];$rUserInfo=['id'=>1,'member_group_id'=>1];$rPermissions=['is_admin'=>1,'advanced'=>[]];
    $_SESSION=['activation_servers_csrf'=>str_repeat('a',64)];$_SERVER=['REQUEST_METHOD'=>'POST','HTTP_X_REQUESTED_WITH'=>'XMLHttpRequest'];$_GET=[];$_POST=['sub'=>'save','csrf'=>str_repeat('a',64),'id'=>'0','revision'=>'','profile'=>'{"name":"Fixture","server_id":null,"server_ip":"9.9.9.9","enabled":false,"routes":[]}'];
    if($case==='reseller')$rPermissions['is_admin']=0;
    if($case==='restricted'){$rUserInfo['member_group_id']=2;$rPermissions['advanced']=['servers','add_server'];}
    if($case==='csrf')$_POST['csrf']='bad';
    if($case==='xhr')unset($_SERVER['HTTP_X_REQUESTED_WITH']);
    if($case==='array')$_POST['id']=['1'];
    if($case==='invalid-json')$_POST['profile']='[';
    if($case==='list-post')$_POST=['sub'=>'list'];
    if($case==='unknown')$_POST['sub']='shell';
    if($case==='secret'){$_POST=['sub'=>'key','csrf'=>str_repeat('a',64),'key_ref'=>'fixture','wire_key'=>'ONLY_FIXTURE_SECRET'];$_REQUEST=$_POST;}
    if($case==='root'){$_POST=['sub'=>'install_prepare','csrf'=>str_repeat('a',64),'root_password'=>'ONLY_FIXTURE_SECRET'];$_REQUEST=$_POST;}
    if($case==='read'){$_SERVER['REQUEST_METHOD']='GET';$_POST=[];$_GET=['sub'=>'list'];}
    if(in_array($case,['reconcile','reconcile-accept','reconcile-csrf','read-reconcile'],true)){$_POST=['sub'=>$case==='reconcile-accept'?'install_reconcile_accept':'install_reconcile','csrf'=>$case==='reconcile-csrf'?'bad':str_repeat('a',64),'job_id'=>str_repeat('b',32),'token'=>'review-token'];if($case==='read-reconcile'){$_SERVER['REQUEST_METHOD']='GET';$_GET=$_POST;$_POST=[];}}
    (new XcVm\Public\Controllers\Admin\Ajax\ActivationServersAjaxController())->index();
}
$checks=0;
foreach(['reseller','restricted','csrf','xhr','array','invalid-json','list-post','unknown','secret','root','read','valid','reconcile','reconcile-accept','reconcile-csrf','read-reconcile'] as $case){
    $pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'case',$case],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    if($exit!==0)throw new RuntimeException($case.': '.$error);
    if($case==='xhr'){if($output!=='')throw new RuntimeException('Non-XHR dispatched');$checks++;continue;}
    $reply=json_decode($output,true,16,JSON_THROW_ON_ERROR);$allowed=in_array($case,['secret','root','read','valid','reconcile','reconcile-accept'],true);
    if(($reply['result']??null)!==$allowed||($allowed&&empty($reply['called']))||(!$allowed&&isset($reply['called'])))throw new RuntimeException($case.': unexpected capability dispatch');$checks++;
    if(in_array($case,['secret','root'],true)&&empty($reply['scrubbed']))throw new RuntimeException($case.': unsanitized request globals');
    if(str_contains($output,'ONLY_FIXTURE_SECRET'))throw new RuntimeException($case.': response secret');$checks++;
}
echo 'PASS activation actual AJAX authorization/CSRF/dispatch: '.$checks." checks\n";
