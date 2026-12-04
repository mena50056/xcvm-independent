<?php
declare(strict_types=1);
namespace Horus\Lifecycle;
require_once __DIR__.'/Types.php';
require_once __DIR__.'/Store.php';

/** Durable customer-account tasks share the lifecycle database, never a MAIN connection. */
final class AccountChanges {
    private \PDO $db;
    private Store $confirmations;
    public function __construct(string $state,private \HorusUiRegistry $registry,private string $snapshots) {
        $this->confirmations=new Store($state);
        $this->db=new \PDO('sqlite:'.$state.'/jobs.sqlite',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=5000;PRAGMA synchronous=FULL;CREATE TABLE IF NOT EXISTS account_changes(id TEXT PRIMARY KEY,panel TEXT NOT NULL,digest TEXT NOT NULL,document TEXT NOT NULL,state TEXT NOT NULL,updated INTEGER NOT NULL)');
    }
    public function accept(string $panel,array $request): void {
        $id=Types::id($request['id']??null);$data=$request['data']??[];$actor=$request['actor']??'';$version=$request['version']??'';$hash=$data['password_hash']??'';
        if(($request['panel']??null)!==$panel||($request['operation']??null)!=='account_password'||!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$panel)||!is_string($actor)||!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',$actor)||!is_string($version)||!preg_match('/^[a-f0-9]{32}$/D',$version)||!is_string($hash)||strlen($hash)>255||(password_get_info($hash)['algoName']??'unknown')==='unknown')throw new \RuntimeException('INVALID_ACCOUNT_CHANGE');
        $job=['id'=>$id,'panel'=>$panel,'actor'=>$actor,'previous_version'=>$version,'password_hash'=>$hash,'state'=>'pending'];$digest=hash('sha256',\HorusConnectProtocol::json($job));
        $q=$this->db->prepare('SELECT digest FROM account_changes WHERE id=?');$q->execute([$id]);$existing=$q->fetchColumn();
        if($existing!==false){if(!hash_equals($digest,(string)$existing))throw new \RuntimeException('IDEMPOTENCY_CONFLICT');return;}
        if(!$this->registry->controlAccount($panel,$actor,$version))throw new \RuntimeException('ACCOUNT_CHANGED');
        $this->confirmations->confirmRequestPassword($request,$this->registry);
        $job['root_confirmed']=true;
        $q=$this->db->prepare('INSERT OR IGNORE INTO account_changes VALUES(?,?,?,?,?,?)');$q->execute([$id,$panel,$digest,\HorusConnectProtocol::json($job),'pending',time()]);
        $q=$this->db->prepare('SELECT digest FROM account_changes WHERE id=?');$q->execute([$id]);if(!hash_equals($digest,(string)$q->fetchColumn()))throw new \RuntimeException('IDEMPOTENCY_CONFLICT');
    }
    public function process(): void {
        foreach($this->db->query("SELECT document FROM account_changes WHERE state='pending' ORDER BY rowid LIMIT 20")->fetchAll(\PDO::FETCH_COLUMN) as $raw){
            $job=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
            try{
                if($this->registry->controlAccount($job['panel'],$job['actor'],$job['previous_version'])){
                    $q=$this->db->prepare("SELECT 1 FROM jobs WHERE panel=? AND state IN ('queued','running','recovering','awaiting_confirmation','needs_attention') LIMIT 1");$q->execute([$job['panel']]);if($q->fetchColumn())throw new \RuntimeException('BUSY');
                }
                $receipt=$this->registry->changeControlPassword($job['id'],$job['panel'],$job['actor'],$job['previous_version'],$job['password_hash'],($job['root_confirmed']??false)===true);
                $username='horusui_'.strtolower($job['panel']);$owner=function_exists('posix_getpwnam')&&posix_getpwnam($username)?$username:null;
                // If export fails, the pending record survives. Replaying its registry receipt is safe.
                $this->registry->export($job['panel'],$this->snapshots,$owner);$job['version']=$receipt['version'];$job['state']='succeeded';
            }catch(\Throwable $e){
                if(!in_array($e->getMessage(),['BUSY','ACCOUNT_CHANGED','PANEL_NOT_FOUND','INVALID_ACCOUNT_CHANGE','IDEMPOTENCY_CONFLICT','CONFIRM_PASSWORD_REQUIRED'],true))continue;
                $job['state']='failed';$job['error']=in_array($e->getMessage(),['BUSY','ACCOUNT_CHANGED'],true)?$e->getMessage():'ACCOUNT_CHANGE_FAILED';
            }
            unset($job['password_hash']);$q=$this->db->prepare('UPDATE account_changes SET document=?,state=?,updated=? WHERE id=?');$q->execute([\HorusConnectProtocol::json($job),$job['state'],time(),$job['id']]);
        }
        // A crash after completion but before publication is repaired on the next pass.
        foreach($this->db->query("SELECT document FROM account_changes WHERE state<>'pending' ORDER BY rowid DESC LIMIT 200")->fetchAll(\PDO::FETCH_COLUMN) as $raw)$this->publish(json_decode($raw,true,12,JSON_THROW_ON_ERROR));
    }
    private function publish(array $job): void {
        $dir=$this->snapshots.'/'.$job['panel'];if(!is_dir($dir)||is_link($dir))return;$owner=stat($dir);$path=$dir.'/account-result-'.$job['id'].'.json';$body=\HorusConnectProtocol::json($job);
        if(is_file($path)&&!is_link($path)&&filesize($path)===strlen($body)&&file_get_contents($path)===$body)return;
        $tmp=$dir.'/.account-'.bin2hex(random_bytes(12));$f=fopen($tmp,'x');chmod($tmp,0600);
        try{if(fwrite($f,$body)!==strlen($body))throw new \RuntimeException('ACCOUNT_RESULT_WRITE');fflush($f);fsync($f);chown($tmp,$owner['uid']);chgrp($tmp,$owner['gid']);fclose($f);$f=null;if(!rename($tmp,$path))throw new \RuntimeException('ACCOUNT_RESULT_WRITE');}
        finally{if(is_resource($f))fclose($f);if(is_file($tmp))unlink($tmp);}
    }
}
