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
            $account=$this->account(false);$paired=$account&&!empty($account['main_url'])&&!empty($account['secret'])&&!empty($account['key_id']);$this->respond(['authenticated'=>(bool)$account,'csrf'=>$_SESSION['csrf'],'username'=>$account?$_SESSION['username']:null,'expires'=>$account['expires']??null,'paired'=>(bool)$paired,'panel'=>ltrim($this->base,'/')]);return;
        }
        if($method==='GET'&&$path==='/api/control/status'){ $account=$this->account(true);require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';$this->respond((new \Horus\Lifecycle\ClientQueue($this->state))->status()+['expires'=>$account['expires']]);return;}
        if($method!=='POST')throw new HorusConnectError(405,'POST_REQUIRED');
        if(($_SERVER['HTTP_ORIGIN']??'')!==$this->config['origin']||!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))throw new HorusConnectError(403,'INVALID_CSRF');
        if(strtolower(explode(';',$_SERVER['CONTENT_TYPE']??'')[0])!=='application/json')throw new HorusConnectError(415,'JSON_REQUIRED');
        $raw=(string)file_get_contents('php://input',false,null,0,HorusConnectProtocol::MAX_BODY+1);
        if(strlen($raw)>HorusConnectProtocol::MAX_BODY)throw new HorusConnectError(413,'REQUEST_TOO_LARGE');
        try{$data=json_decode($raw,true,24,JSON_THROW_ON_ERROR);}catch(JsonException){throw new HorusConnectError(400,'INVALID_JSON');}
        if(!is_array($data))throw new HorusConnectError(400,'INVALID_REQUEST');
        if($path==='/api/login'){$this->login($data,$ip);$this->respond(['authenticated'=>true,'csrf'=>$_SESSION['csrf']]);return;}
        if($path==='/api/logout'){$_SESSION=[];session_destroy();setcookie(HorusPanelPath::cookieName($this->base),'',['expires'=>1,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);$this->respond(['authenticated'=>false]);return;}
        if($path==='/api/control/request'){
            $this->account(true);require_once dirname(__DIR__).'/lifecycle/ClientQueue.php';
            $op=$data['operation']??'';$input=$data['data']??null;
            if(!is_string($op)||!is_array($input))throw new HorusConnectError(400,'INVALID_REQUEST');
            if($op==='confirm'){
                $this->confirmPassword($data['account_password']??null,$ip);
            }
            $queue=new \Horus\Lifecycle\ClientQueue($this->state);$id=$queue->send($op,$input,$_SESSION['username'],$_SESSION['version']);
            $this->respond(['request_id'=>$id]);return;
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
