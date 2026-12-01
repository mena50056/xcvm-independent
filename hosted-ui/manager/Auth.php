<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Security.php';
require_once __DIR__.'/Sessions.php';

final class Auth {
    private Sessions $sessions;
    private Security $security;
    public function __construct(private string $state,private string $base) {$this->security=new Security($state);}
    public function start(): void {
        if(($_SERVER['HTTPS']??'')!=='on')throw new \HorusConnectError(400,'HTTPS_REQUIRED');
        Common::directory($this->state.'/sessions');session_save_path($this->state.'/sessions');
        ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','1800');
        session_name('HORUS_PLATFORM_OWNER');session_set_cookie_params(['lifetime'=>0,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);session_start();
        $this->sessions=new Sessions($this->state);$now=time();
        if(($_SESSION['seen']??0)<$now-1800||($_SESSION['created']??0)<$now-28800){$_SESSION=['created'=>$now,'seen'=>$now,'csrf'=>bin2hex(random_bytes(24))];session_regenerate_id(false);}
        $_SESSION['seen']=$now;$_SESSION['csrf']??=bin2hex(random_bytes(24));
    }
    public function account(bool $required=true): ?array {
        $account=Common::read($this->state.'/owner.json',8192);
        $valid=!empty($account['enabled'])&&hash_equals((string)($account['version']??''),(string)($_SESSION['version']??'invalid'))&&($account['username']??null)===($_SESSION['username']??null);
        $valid=$valid&&$this->sessions->valid((string)($_SESSION['owner_session']??''),$account['version']);
        if(!$valid){if($required)throw new \HorusConnectError(401,'OWNER_LOGIN_REQUIRED');return null;}return $account;
    }
    private function locked(callable $work): mixed {
        $lock=fopen($this->state.'/owner.lock','c');chmod($this->state.'/owner.lock',0600);flock($lock,LOCK_EX);
        try{return $work();}finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function rate(string $purpose,callable $check): bool {
        // Factor guesses are bounded across the entire owner account, including different IPs.
        $scope=$purpose==='factor'?'platform-owner':($_SERVER['REMOTE_ADDR']??'');
        $dir=$this->state.'/limits';Common::directory($dir);$path=$dir.'/'.hash('sha256',$purpose.':'.$scope).'.json';$lock=fopen($path.'.lock','c');chmod($path.'.lock',0600);flock($lock,LOCK_EX);
        try{$r=is_file($path)?Common::read($path,8192):['since'=>time(),'failures'=>0];if($r['since']<time()-900)$r=['since'=>time(),'failures'=>0];if($r['failures']>=10)throw new \HorusConnectError(429,'LOGIN_RATE_LIMIT');$ok=(bool)$check();if($ok){if(is_file($path))unlink($path);}else{$r['failures']++;Common::write($path,$r);}return $ok;}
        finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function establish(array $a): void {
        // Retain stale records: an in-flight old request must not replace the new cookie.
        session_regenerate_id(false);$_SESSION=['username'=>$a['username'],'version'=>$a['version'],'created'=>time(),'seen'=>time(),'csrf'=>bin2hex(random_bytes(24))];
        $_SESSION['owner_session']=$this->sessions->create($a['version']);
    }
    public function login(array $data): array {
        return $this->locked(function()use($data){
            $username=$data['username']??null;$password=$data['password']??null;
            if(!is_string($username)||!is_string($password)||strlen($username)>80||strlen($password)>256)throw new \HorusConnectError(401,'INVALID_LOGIN');
            $a=Common::read($this->state.'/owner.json',8192);
            if(!$this->rate('login',fn()=>password_verify($password,$a['password_hash'])&&hash_equals($a['username'],$username)&&!empty($a['enabled'])))throw new \HorusConnectError(401,'INVALID_LOGIN');
            if(!empty($a['mfa']['secret'])){
                session_regenerate_id(false);$_SESSION=['pending_version'=>$a['version'],'pending_until'=>time()+300,'created'=>time(),'seen'=>time(),'csrf'=>bin2hex(random_bytes(24))];return $this->status();
            }
            $this->establish($a);$this->sessions->event('signed_in');return $this->status();
        });
    }
    public function status(): array {
        $a=$this->account(false);return ['authenticated'=>(bool)$a,'username'=>$a['username']??null,'csrf'=>$_SESSION['csrf'],'challenge'=>!$a&&!empty($_SESSION['pending_version'])&&($_SESSION['pending_until']??0)>=time()];
    }
    private function consume(array &$a,array $data): void {
        if(!$this->rate('factor',function()use(&$a,$data){return $this->security->consume($a,$data['code']??null,($data['recovery']??false)===true);}))throw new \HorusConnectError(403,'INVALID_FACTOR');
    }
    public function challenge(array $data): array {
        return $this->locked(function()use($data){
            $a=Common::read($this->state.'/owner.json',8192);
            if(empty($a['enabled'])||($_SESSION['pending_until']??0)<time()||!hash_equals($a['version'],(string)($_SESSION['pending_version']??'')))throw new \HorusConnectError(403,'CHALLENGE_EXPIRED');
            $this->consume($a,$data);Common::write($this->state.'/owner.json',$a);$this->establish($a);$this->sessions->event(($data['recovery']??false)===true?'recovery_used':'signed_in');return $this->status();
        });
    }
    public function confirm(mixed $password): void {$a=$this->account();if(!is_string($password)||strlen($password)>256||!$this->rate('confirm',fn()=>password_verify($password,$a['password_hash'])))throw new \HorusConnectError(403,'CONFIRM_PASSWORD_REQUIRED');}
    private function rotate(array $a,string $event): void {
        $a['version']=bin2hex(random_bytes(16));Common::write($this->state.'/owner.json',$a);$this->establish($a);$this->sessions->event($event);
    }
    public function changePassword(string $password,array $data=[]): void {
        if(strlen($password)<12||strlen($password)>256)throw new \HorusConnectError(400,'PASSWORD_LENGTH');
        $this->locked(function()use($password,$data){$a=$this->account();$this->confirm($data['account_password']??null);if(!empty($a['mfa']['secret']))$this->consume($a,$data);$a['password_hash']=password_hash($password,PASSWORD_DEFAULT);$this->rotate($a,'password_changed');});
    }
    public function overview(): array {
        $a=$this->account();return ['enabled'=>!empty($a['mfa']['secret']),'recovery_remaining'=>count($a['mfa']['recovery']??[]),'sessions'=>$this->sessions->listing($_SESSION['owner_session'],$a['version']),'events'=>$this->sessions->events(),'idle_seconds'=>1800,'absolute_seconds'=>28800,'session_limit'=>20];
    }
    public function enroll(array $data): array {
        return $this->locked(function()use($data){
            $a=$this->account();$this->confirm($data['account_password']??null);if(!empty($a['mfa']['secret']))throw new \HorusConnectError(409,'MFA_ALREADY_ENABLED');
            $secret=\XcVm\Core\Auth\Totp::newSecret();$_SESSION['enrollment']=['secret'=>$this->security->seal($secret),'until'=>time()+600,'version'=>$a['version']];
            return ['secret'=>$secret,'uri'=>\XcVm\Core\Auth\Totp::uri($secret,$a['username'],'Horus Platform'),'expires'=>$_SESSION['enrollment']['until']];
        });
    }
    public function updateSecurity(string $operation,array $data): array {
        return $this->locked(function()use($operation,$data){
            $a=$this->account();$this->confirm($data['account_password']??null);$codes=null;
            if($operation==='enable'){
                if(!empty($a['mfa']['secret']))throw new \HorusConnectError(409,'MFA_ALREADY_ENABLED');$pending=$_SESSION['enrollment']??[];
                if(($pending['until']??0)<time()||($pending['version']??'')!==$a['version'])throw new \HorusConnectError(403,'ENROLLMENT_EXPIRED');
                $a['mfa']=['secret'=>$pending['secret'],'last_step'=>0,'recovery'=>[]];$this->consume($a,$data);$codes=Security::recoveryCodes();$a['mfa']['recovery']=array_map(Security::recoveryHash(...),$codes);$this->rotate($a,'two_factor_enabled');
            }else{
                if(empty($a['mfa']['secret']))throw new \HorusConnectError(409,'MFA_NOT_ENABLED');$this->consume($a,$data);
                if($operation==='disable'){unset($a['mfa']);$this->rotate($a,'two_factor_disabled');}
                elseif($operation==='recovery'){$codes=Security::recoveryCodes();$a['mfa']['recovery']=array_map(Security::recoveryHash(...),$codes);$this->rotate($a,'recovery_regenerated');}
                else throw new \HorusConnectError(400,'INVALID_REQUEST');
            }
            return ['csrf'=>$_SESSION['csrf'],'codes'=>$codes,'security'=>$this->overview()];
        });
    }
    public function revoke(array $data): array {
        return $this->locked(function()use($data){
            $a=$this->account();$this->confirm($data['account_password']??null);$id=$data['id']??null;
            if($id!=='others'&&(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)))throw new \HorusConnectError(400,'INVALID_REQUEST');
            if(!empty($a['mfa']['secret'])){$this->consume($a,$data);Common::write($this->state.'/owner.json',$a);}
            if($id==='others'){$this->sessions->revokeOthers($_SESSION['owner_session']);$this->sessions->event('other_sessions_ended');}else{$this->sessions->revoke($id);$this->sessions->event('session_ended');}
            return ['signed_out'=>$id===($_SESSION['owner_session']??null)];
        });
    }
    public function cancelEnrollment(): void {$this->account();unset($_SESSION['enrollment']);}
    public function logout(): void {
        if(!empty($_SESSION['owner_session'])){$this->sessions->revoke($_SESSION['owner_session']);$this->sessions->event('signed_out');}
        $_SESSION=['created'=>time(),'seen'=>time(),'csrf'=>bin2hex(random_bytes(24))];session_write_close();setcookie('HORUS_PLATFORM_OWNER','',['expires'=>1,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }
}
