<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';
require_once __DIR__.'/PanelPath.php';

/** Vendor-side session gateway. Holds UI accounts and a scoped MAIN link; no business database. */
final class HorusHostedGateway {
    private array $config;
    private string $state;
    private string $base;
    public function __construct() {
        $this->state=(string)getenv('HORUS_UI_STATE');
        if(!$this->state)throw new HorusConnectError(503,'UI_NOT_CONFIGURED');
        $this->config=HorusConnectProtocol::load($this->state.'/config.json');
        $this->base=HorusPanelPath::configured();
        if($this->base!==($this->config['base_path']??''))throw new HorusConnectError(503,'PANEL_ROUTE_MISMATCH');
        if(!preg_match('~^https://[^/]+$~D',(string)($this->config['origin']??'')))throw new HorusConnectError(503,'HTTPS_ORIGIN_REQUIRED');
    }
    public function run(string $path): void {
        header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
        $ip=$_SERVER['REMOTE_ADDR']??'';
        $trusted=$this->config['trusted_proxies']??[];
        if(in_array($ip,$trusted,true)&&filter_var($_SERVER['HTTP_X_REAL_IP']??'',FILTER_VALIDATE_IP))$ip=$_SERVER['HTTP_X_REAL_IP'];
        $secure=($_SERVER['HTTPS']??'')==='on'||(in_array($_SERVER['REMOTE_ADDR']??'',$trusted,true)&&($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https');
        if(!$secure)throw new HorusConnectError(400,'HTTPS_REQUIRED');
        HorusConnectProtocol::directory($this->state.'/sessions');session_save_path($this->state.'/sessions');
        ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');
        session_name(HorusPanelPath::cookieName($this->base));session_set_cookie_params(['lifetime'=>0,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);session_start();
        $now=time();if(($_SESSION['seen']??0)<$now-1800||($_SESSION['created']??0)<$now-28800){$_SESSION=[];session_regenerate_id(true);$_SESSION['created']=$now;}
        $_SESSION['seen']=$now;$_SESSION['csrf']??=bin2hex(random_bytes(24));
        $method=$_SERVER['REQUEST_METHOD']??'';
        if($method==='GET'&&$path==='/api/session'){
            $this->respond($this->sessionView());return;
        }
        if($method==='GET'&&$path==='/api/guide'){
            $this->account(true);require_once __DIR__.'/UsageGuide.php';require_once dirname(__DIR__,2).'/runtime/ui-shared/Branding.php';
            $this->respond(HorusHostedUsageGuide::read('client',\Horus\Ui\Branding::name()));return;
        }
        if($method==='GET'&&$path==='/api/control/password-status'){$this->respond($this->passwordStatus());return;}
        if($method==='GET'&&$path==='/api/maintenance/status'){$this->account(true);require_once dirname(__DIR__).'/maintenance/ClientQueue.php';$this->respond((new \Horus\Maintenance\ClientQueue($this->state))->status());return;}
        if($method==='GET'&&$path==='/api/control/status'){
            $account=$this->account(true);require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';$status=(new \Horus\Lifecycle\ClientQueue($this->state))->status();
            // MAIN has no administrator UI in hosted mode. Deliver the tenant's GUI login.
            if(is_array($status['credentials']??null))$status['credentials']['url']=$this->config['origin'].$this->base.'/login';
            $this->respond(array_replace($status,['main_url'=>$account['main_url']??null,'ready'=>(bool)(!empty($account['main_url'])&&!empty($account['secret'])&&!empty($account['key_id'])),'expires'=>$account['expires'],'starts'=>$account['starts']??null,'username'=>$_SESSION['username'],'panel'=>ltrim($this->base,'/'),'password_updated'=>$account['password_updated']??null,'observations'=>$this->observations()]));return;
        }
        if($method!=='POST')throw new HorusConnectError(405,'POST_REQUIRED');
        if(($_SERVER['HTTP_ORIGIN']??'')!==$this->config['origin']||!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))throw new HorusConnectError(403,'INVALID_CSRF');
        if(strtolower(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])!=='application/json')throw new HorusConnectError(415,'JSON_REQUIRED');
        $raw=(string)file_get_contents('php://input',false,null,0,HorusConnectProtocol::MAX_BODY+1);
        if(strlen($raw)>HorusConnectProtocol::MAX_BODY)throw new HorusConnectError(413,'REQUEST_TOO_LARGE');
        try{$data=json_decode($raw,true,24,JSON_THROW_ON_ERROR);}catch(JsonException){throw new HorusConnectError(400,'INVALID_JSON');}
        if(!is_array($data))throw new HorusConnectError(400,'INVALID_REQUEST');
        if($path==='/api/login'){$this->login($data,$ip);$this->respond($this->sessionView());return;}
        if($path==='/api/logout'){$_SESSION=[];session_destroy();setcookie(HorusPanelPath::cookieName($this->base),'',['expires'=>1,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);$this->respond(['authenticated'=>false]);return;}
        if($path==='/api/maintenance/request'){
            $account=$this->account(true);$this->confirmPassword($data['account_password']??null,$ip);require_once dirname(__DIR__).'/maintenance/ClientQueue.php';
            $lock=$this->maintenanceLock();try{$this->migrationBarrier($account,$ip);$id=(new \Horus\Maintenance\ClientQueue($this->state))->request($data,$_SESSION['username'],$_SESSION['version']);}finally{flock($lock,LOCK_UN);fclose($lock);}
            $this->respond(['request_id'=>$id]);return;
        }
        if($path==='/api/control/migration'){$account=$this->account(true);$this->respond($this->migration($account,$data,$ip));return;}
        if($path==='/api/control/request'){
            $this->account(true);require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';
            $op=$data['operation']??'';$input=$data['data']??null;
            if(!is_string($op)||!in_array($op,['prepare','confirm','cancel','ack'],true)||!is_array($input))throw new HorusConnectError(400,'INVALID_REQUEST');
            if($op==='confirm'){
                $this->confirmPassword($data['account_password']??null,$ip);
            }
            $queue=new \Horus\Lifecycle\ClientQueue($this->state);
            $lock=$this->maintenanceLock();try{if(in_array($op,['prepare','confirm'],true))$this->migrationBarrier($this->account(true),$ip);$id=$queue->send($op,$input,$_SESSION['username'],$_SESSION['version'],$op==='confirm'?$data['account_password']:null);}finally{flock($lock,LOCK_UN);fclose($lock);}
            $this->respond(['request_id'=>$id]);return;
        }
        if($path==='/api/control/password'){
            $this->account(true);$this->confirmPassword($data['account_password']??null,$ip);$password=$data['new_password']??null;
            if(!is_string($password)||strlen($password)>256||preg_match_all('/./us',$password)<12||str_contains($password,"\0")||!defined('PASSWORD_ARGON2ID')&&strlen($password)>72)throw new HorusConnectError(400,'PASSWORD_POLICY');
            if(is_array($_SESSION['password_change']??null))throw new HorusConnectError(409,'ACCOUNT_CHANGE_PENDING');
            require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';$hash=password_hash($password,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);sodium_memzero($password);
            $id=(new \Horus\Lifecycle\ClientQueue($this->state))->send('account_password',['password_hash'=>$hash],$_SESSION['username'],$_SESSION['version'],$data['account_password']);
            $_SESSION['password_change']=['id'=>$id,'at'=>time()];$this->respond(['state'=>'pending']);return;
        }
        if($path!=='/api/rpc')throw new HorusConnectError(404,'NOT_FOUND');
        $account=$this->account(true);$request=HorusConnectProtocol::request($raw);HorusConnectProtocol::authorize($account,$request['operation']);
        // Release the session lock before network I/O so a probe never blocks listing/logout.
        session_write_close();$this->respond($this->relay($account,$raw,$ip));
    }
    private function account(bool $required): ?array {
        $accounts=HorusConnectProtocol::load($this->state.'/accounts.json');$name=$_SESSION['username']??'';$account=$accounts[$name]??null;
        if(!$account||empty($account['enabled'])||(int)($account['starts']??0)>time()||(int)($account['expires']??0)<=time()||!hash_equals((string)($account['session_version']??''),(string)($_SESSION['version']??'invalid'))){if($required)throw new HorusConnectError(401,'LOGIN_OR_SUBSCRIPTION_REQUIRED');return null;}
        return $account;
    }
    private function maintenanceLock() {
        $file=$this->state.'/client-maintenance.lock';if(is_link($file))throw new HorusConnectError(503,'CONTROL_UNAVAILABLE');$lock=fopen($file,'c');chmod($file,0600);if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new HorusConnectError(409,'MIGRATION_BUSY');return $lock;
    }
    private function migrationBarrier(array $account,string $ip): void {
        $file=$this->state.'/migration-active.json';if(!is_file($file))return;$marker=HorusConnectProtocol::load($file);
        try{$status=$this->migrationRelay($account,'status',['id'=>$marker['id']??''],$ip);}catch(HorusConnectError $e){if($e->getMessage()!=='MIGRATION_JOB')throw $e;unlink($file);return;}
        if(($status['id']??null)!==($marker['id']??null)||!in_array($status['state']??null,['uploading','uploaded','review','planned','failed','succeeded','cancelled','queued','analyzing','planning','applying'],true))throw new HorusConnectError(409,'MIGRATION_INVALID_RESPONSE');
        if(in_array($status['state']??'',['queued','analyzing','planning','applying'],true))throw new HorusConnectError(409,'MIGRATION_BUSY');unlink($file);
    }
    private function migration(array $account,array $request,string $ip): array {
        $op=$request['operation']??null;$data=$request['data']??[];
        if(!is_string($op)||!in_array($op,['features','list','status','create','chunk','seal','analyze','plan','apply','cancel','remove'],true)||!is_array($data))throw new HorusConnectError(400,'INVALID_REQUEST');
        if(in_array($op,['apply','remove'],true))$this->confirmPassword($request['account_password']??null,$ip);
        if($op==='remove'&&($data['confirmation']??null)!=='DELETE '.($data['id']??''))throw new HorusConnectError(400,'MIGRATION_CONFIRMATION');
        $lock=$this->maintenanceLock();
        try{
            if(!in_array($op,['features','list','status','cancel'],true)){
                require_once dirname(__DIR__).'/maintenance/ClientQueue.php';$maintenance=(new \Horus\Maintenance\ClientQueue($this->state))->status();
                if(in_array($maintenance['job']['state']??'', ['queued','running','recovering','needs_attention'],true))throw new HorusConnectError(409,'MIGRATION_MAINTENANCE_BUSY');
                require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';$status=(new \Horus\Lifecycle\ClientQueue($this->state))->status();
                if(in_array($status['job']['state']??'',['queued','running','recovering','needs_attention','awaiting_confirmation'],true)||(glob($this->state.'/control-request-*.json')?:[]))throw new HorusConnectError(409,'MIGRATION_SETUP_BUSY');
            }
            if($op==='apply'){
                if(!is_string($data['id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$data['id']))throw new HorusConnectError(400,'INVALID_REQUEST');
                $this->migrationBarrier($account,$ip);HorusConnectProtocol::write($this->state.'/migration-active.json',['id'=>$data['id']]);
            }
            $result=$this->migrationRelay($account,$op,$data,$ip);
            $marker=$this->state.'/migration-active.json';
            if(is_file($marker)&&($data['id']??null)===(HorusConnectProtocol::load($marker)['id']??null)&&($op==='remove'||in_array($result['state']??null,['uploading','uploaded','review','planned','failed','succeeded','cancelled'],true)))unlink($marker);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
        return $result;
    }
    private function migrationRelay(array $account,string $operation,array $data,string $ip): array {
        $file=$this->state.'/runtime.json';if(!is_file($file))throw new HorusConnectError(409,'MIGRATION_MAIN_REQUIRED');$link=HorusConnectProtocol::load($file);
        if(($link['main_url']??null)!==($account['main_url']??null)||empty($link['main_url'])||($link['origin']??null)!==$this->config['origin']||($link['base_path']??null)!==$this->base)throw new HorusConnectError(409,'MIGRATION_MAIN_REQUIRED');
        require_once dirname(__DIR__).'/full/Transport.php';$scope=hash('sha256',$link['origin'].'|'.$this->base.'|'.$link['key_id']);
        $transport=new \Horus\Ui\Frontend\Transport($link,$ip,hash('sha256',session_id()),static fn()=>['code_id'=>$link['main_code_id']??0],['connect_seconds'=>3,'read_seconds'=>30,'frame_bytes'=>4194304]);
        try{
            $reply=$transport->call('service.call',['class'=>'XcVm\\Domain\\Migration\\MigrationService','method'=>'request','args'=>[$scope,$operation,$data]]);
            if(!is_array($reply)||!array_key_exists('result',$reply)||!is_array($reply['result']))throw new \RuntimeException('MIGRATION_INVALID_RESPONSE');return $reply['result'];
        }catch(\Throwable $e){
            $message=$e->getMessage();if(str_contains($message,'BACKEND_CLASS_DENIED')||str_contains($message,'does not exist')||str_contains($message,'not found'))throw new HorusConnectError(409,'MIGRATION_UPDATE_REQUIRED');
            throw new HorusConnectError(str_starts_with($message,'MIGRATION_')?409:502,preg_match('/^MIGRATION_[A-Z0-9_]{1,65}$/D',$message)?$message:'MIGRATION_MAIN_UNAVAILABLE');
        }finally{$transport->close();}
    }
    private function sessionView(): array {
        $account=$this->account(false);return ['authenticated'=>(bool)$account,'csrf'=>$_SESSION['csrf'],'username'=>$account?$_SESSION['username']:null,'expires'=>$account['expires']??null,'starts'=>$account['starts']??null,'paired'=>(bool)($account&&!empty($account['main_url'])&&!empty($account['secret'])&&!empty($account['key_id'])),'panel'=>ltrim($this->base,'/'),'password_change_pending'=>isset($_SESSION['password_change'])];
    }
    private function passwordStatus(): array {
        $pending=$_SESSION['password_change']??null;if(!is_array($pending)){$this->account(true);return ['state'=>'idle'];}
        $name=$_SESSION['username']??'';$accounts=HorusConnectProtocol::load($this->state.'/accounts.json');$account=$accounts[$name]??null;
        if(!$account||empty($account['enabled'])||($account['starts']??0)>time()||($account['expires']??0)<=time()||($pending['at']??0)<time()-600)throw new HorusConnectError(401,'LOGIN_OR_SUBSCRIPTION_REQUIRED');
        $id=$pending['id']??'';if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new HorusConnectError(400,'INVALID_REQUEST');$file=$this->state.'/account-result-'.$id.'.json';
        if(!is_file($file))return ['state'=>'pending'];if(is_link($file)||filesize($file)>8192)throw new HorusConnectError(503,'CONTROL_UNAVAILABLE');$result=HorusConnectProtocol::load($file);
        $control=HorusConnectProtocol::load($this->state.'/control.json');$panel=$this->base!==''?ltrim($this->base,'/'):($control['panel']??'');
        if(($result['id']??'')!==$id||($result['panel']??'')!==$panel||($result['actor']??'')!==$name||!hash_equals((string)($_SESSION['version']??''),(string)($result['previous_version']??'')))throw new HorusConnectError(503,'CONTROL_UNAVAILABLE');
        if(($result['state']??'')==='succeeded'){
            if(!hash_equals((string)$account['session_version'],(string)($result['version']??'')))throw new HorusConnectError(401,'LOGIN_OR_SUBSCRIPTION_REQUIRED');
            $_SESSION=[];session_destroy();setcookie(HorusPanelPath::cookieName($this->base),'',['expires'=>1,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);return ['state'=>'succeeded'];
        }
        unset($_SESSION['password_change']);$this->account(true);return ['state'=>'failed','error'=>in_array($result['error']??'',['BUSY','ACCOUNT_CHANGED'],true)?$result['error']:'ACCOUNT_CHANGE_FAILED'];
    }
    private function observations(): ?array {
        $file=$this->state.'/client-health.json';if(!is_file($file)||is_link($file)||filesize($file)>32768)return null;
        try{$data=HorusConnectProtocol::load($file);if(($data['panel']??'')!==ltrim($this->base,'/'))return null;return $data;}catch(Throwable){return null;}
    }
    private function login(array $data,string $ip): void {
        $name=$data['username']??'';$password=$data['password']??'';
        if(!is_string($name)||!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',$name)||!is_string($password)||strlen($password)>1024)throw new HorusConnectError(401,'INVALID_LOGIN');
        $dir=$this->state.'/login-limits';HorusConnectProtocol::directory($dir);
        $file=$dir.'/'.hash('sha256',$ip).'.json';$lock=fopen($file.'.lock','c');chmod($file.'.lock',0600);flock($lock,LOCK_EX);
        try{
            $limit=is_file($file)?HorusConnectProtocol::load($file):['since'=>time(),'count'=>0];
            if($limit['since']<time()-900)$limit=['since'=>time(),'count'=>0];
            if($limit['count']>=10)throw new HorusConnectError(429,'LOGIN_RATE_LIMIT');
            ++$limit['count'];HorusConnectProtocol::write($file,$limit);
            $accounts=HorusConnectProtocol::load($this->state.'/accounts.json');$account=$accounts[$name]??[];
            $hash=$account['password_hash']??'$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
            $valid=password_verify($password,$hash);
            if(!$valid||empty($account['enabled'])||($account['starts']??0)>time()||($account['expires']??0)<=time())throw new HorusConnectError(401,'INVALID_LOGIN');
            session_regenerate_id(true);$_SESSION=['username'=>$name,'version'=>$account['session_version'],'created'=>time(),'seen'=>time(),'csrf'=>bin2hex(random_bytes(24))];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function confirmPassword(mixed $password,string $ip): void {
        $dir=$this->state.'/control-limits';HorusConnectProtocol::directory($dir);$file=$dir.'/'.hash('sha256',$ip.':'.$_SESSION['username']).'.json';$lock=fopen($file.'.lock','c');chmod($file.'.lock',0600);flock($lock,LOCK_EX);
        try{
            $limit=is_file($file)?HorusConnectProtocol::load($file):['since'=>time(),'count'=>0];if($limit['since']<time()-900)$limit=['since'=>time(),'count'=>0];
            if($limit['count']>=10)throw new HorusConnectError(429,'LOGIN_RATE_LIMIT');
            $accounts=HorusConnectProtocol::load($this->state.'/accounts.json');
            if(!is_string($password)||strlen($password)>1024||!password_verify($password,$accounts[$_SESSION['username']]['password_hash'])){++$limit['count'];HorusConnectProtocol::write($file,$limit);throw new HorusConnectError(403,'CONFIRM_PASSWORD_REQUIRED');}
            if(is_file($file))unlink($file);
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function relay(array $account,string $body,string $ip): array {
        $url=$account['main_url']??'';$parts=parse_url($url);
        if(!$parts||($parts['scheme']??'')!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!in_array($parts['path']??'',['','/'],true))throw new HorusConnectError(503,'INVALID_MAIN_CONFIG');
        $time=(string)time();$nonce=bin2hex(random_bytes(16));$id=$account['key_id'];
        $headers=['Content-Type: application/json','X-Horus-Key: '.$id,'X-Horus-Time: '.$time,'X-Horus-Nonce: '.$nonce,'X-Horus-Client: '.$ip,'X-Horus-Signature: '.HorusConnectProtocol::signature($account['secret'],$id,$time,$nonce,$ip,$body)];
        $ch=curl_init(rtrim($url,'/').HorusConnectProtocol::PATH);$response='';
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>120,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROXY=>'',CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response):int{if(strlen($response)+strlen($chunk)>4194304)return 0;$response.=$chunk;return strlen($chunk);}]);
        if(!empty($account['ca_file']))curl_setopt($ch,CURLOPT_CAINFO,$account['ca_file']);
        $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$transportError=curl_errno($ch);curl_close($ch);
        if(!$ok){error_log('Horus MAIN transport errno='.$transportError.' http='.$status);throw new HorusConnectError(502,'MAIN_UNREACHABLE_CHECK_STATE_BEFORE_RETRY');}
        $data=json_decode($response,true);
        if(!is_array($data)||!is_bool($data['ok']??null))throw new HorusConnectError(502,'INVALID_MAIN_RESPONSE');
        if(empty($data['ok'])){ $error=$data['error']??'';throw new HorusConnectError(in_array($status,[400,401,403,404,409,413,422,429,503],true)?$status:502,is_string($error)&&preg_match('/^[A-Z0-9_]{1,80}$/D',$error)?$error:'MAIN_REQUEST_FAILED');}
        return $data['data'];
    }
    private function respond(array $data): void {echo HorusConnectProtocol::json(['ok'=>true,'data'=>$data]);}
}
