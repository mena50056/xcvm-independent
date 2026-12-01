<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';

final class Auth {
    public function __construct(private string $state,private string $base) {}
    public function start(): void {
        if(($_SERVER['HTTPS']??'')!=='on')throw new \HorusConnectError(400,'HTTPS_REQUIRED');
        Common::directory($this->state.'/sessions');session_save_path($this->state.'/sessions');
        ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','1800');
        session_name('HORUS_PLATFORM_OWNER');session_set_cookie_params(['lifetime'=>0,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);session_start();
        $now=time();if(($_SESSION['seen']??0)<$now-1800||($_SESSION['created']??0)<$now-28800){$_SESSION=['created'=>$now,'seen'=>$now,'csrf'=>bin2hex(random_bytes(24))];session_regenerate_id(false);}
        $_SESSION['seen']=$now;$_SESSION['csrf']??=bin2hex(random_bytes(24));
    }
    public function account(bool $required=true): ?array {
        $account=Common::read($this->state.'/owner.json',8192);
        $valid=!empty($account['enabled'])&&hash_equals((string)($account['version']??''),(string)($_SESSION['version']??'invalid'))&&($account['username']??null)===($_SESSION['username']??null);
        if(!$valid){if($required)throw new \HorusConnectError(401,'OWNER_LOGIN_REQUIRED');return null;}return $account;
    }
    private function rate(string $purpose,callable $check): bool {
        $dir=$this->state.'/limits';Common::directory($dir);$path=$dir.'/'.hash('sha256',$purpose.':'.($_SERVER['REMOTE_ADDR']??'')).'.json';$lock=fopen($path.'.lock','c');chmod($path.'.lock',0600);flock($lock,LOCK_EX);
        try{$r=is_file($path)?Common::read($path,8192):['since'=>time(),'failures'=>0];if($r['since']<time()-900)$r=['since'=>time(),'failures'=>0];if($r['failures']>=10)throw new \HorusConnectError(429,'LOGIN_RATE_LIMIT');$ok=(bool)$check();if($ok){if(is_file($path))unlink($path);}else{$r['failures']++;Common::write($path,$r);}return $ok;}
        finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function login(array $data): void {
        $username=$data['username']??null;$password=$data['password']??null;
        if(!is_string($username)||!is_string($password)||strlen($username)>80||strlen($password)>256)throw new \HorusConnectError(401,'INVALID_LOGIN');
        $a=Common::read($this->state.'/owner.json',8192);
        if(!$this->rate('login',fn()=>password_verify($password,$a['password_hash'])&&hash_equals($a['username'],$username)&&!empty($a['enabled'])))throw new \HorusConnectError(401,'INVALID_LOGIN');
        // Keep the old anonymous/stale record so in-flight requests cannot issue
        // a replacement anonymous cookie after the new authenticated cookie.
        session_regenerate_id(false);$_SESSION=['username'=>$a['username'],'version'=>$a['version'],'created'=>time(),'seen'=>time(),'csrf'=>bin2hex(random_bytes(24))];
    }
    public function confirm(mixed $password): void {$a=$this->account();if(!is_string($password)||strlen($password)>256||!$this->rate('confirm',fn()=>password_verify($password,$a['password_hash'])))throw new \HorusConnectError(403,'CONFIRM_PASSWORD_REQUIRED');}
    public function changePassword(string $password): void {
        if(strlen($password)<12||strlen($password)>256)throw new \HorusConnectError(400,'PASSWORD_LENGTH');
        $lock=fopen($this->state.'/owner.lock','c');chmod($this->state.'/owner.lock',0600);flock($lock,LOCK_EX);
        try{$a=$this->account();$a['password_hash']=password_hash($password,PASSWORD_DEFAULT);$a['version']=bin2hex(random_bytes(16));Common::write($this->state.'/owner.json',$a);session_regenerate_id(false);$_SESSION['version']=$a['version'];$_SESSION['csrf']=bin2hex(random_bytes(24));}
        finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    public function logout(): void {$_SESSION=['created'=>time(),'seen'=>time(),'csrf'=>bin2hex(random_bytes(24))];session_write_close();setcookie('HORUS_PLATFORM_OWNER','',['expires'=>1,'path'=>$this->base.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);}
}
