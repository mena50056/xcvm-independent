<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';
require_once __DIR__.'/PanelPath.php';

/** Vendor-only database. Tenant PHP pools receive private snapshots, never database access. */
final class HorusUiRegistry {
    private PDO $db;
    private string $key;
    public function __construct(private string $directory) {
        if(!str_starts_with($directory,'/')||rtrim($directory,'/')==='')throw new RuntimeException('PRIVATE_REGISTRY_DIRECTORY_REQUIRED');
        if(is_dir($directory)&&(fileperms($directory)&0077)!==0)throw new RuntimeException('Use a private 0700 registry directory');
        HorusConnectProtocol::directory($directory);$keyFile=$directory.'/master.key';
        if(!is_file($keyFile)){
            if(is_file($directory.'/registry.sqlite'))throw new RuntimeException('REGISTRY_MASTER_KEY_MISSING');
            $f=fopen($keyFile,'x');chmod($keyFile,0600);fwrite($f,random_bytes(32));fclose($f);
        }
        if(is_link($keyFile)||(fileperms($keyFile)&0077)!==0)throw new RuntimeException('PRIVATE_MASTER_KEY_REQUIRED');
        $this->key=(string)file_get_contents($keyFile);if(strlen($this->key)!==32)throw new RuntimeException('INVALID_MASTER_KEY');
        $this->db=new PDO('sqlite:'.$directory.'/registry.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);chmod($directory.'/registry.sqlite',0600);
        if((int)$this->db->query('PRAGMA user_version')->fetchColumn()>2)throw new RuntimeException('NEWER_REGISTRY_SCHEMA_REQUIRES_NEWER_CODE');
        $this->db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON; PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS metadata(name TEXT PRIMARY KEY,value TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS panels(id TEXT PRIMARY KEY,origin TEXT NOT NULL,base_path TEXT UNIQUE NOT NULL,enabled INTEGER NOT NULL DEFAULT 1,starts INTEGER NOT NULL,expires INTEGER NOT NULL,main_url TEXT,key_id TEXT,secret_sealed TEXT,operations TEXT NOT NULL DEFAULT "[]",ca_pem TEXT,created INTEGER NOT NULL,updated INTEGER NOT NULL,revision INTEGER NOT NULL DEFAULT 1,exported_revision INTEGER NOT NULL DEFAULT 0);
            CREATE TABLE IF NOT EXISTS accounts(panel_id TEXT NOT NULL REFERENCES panels(id) ON DELETE CASCADE,username TEXT NOT NULL,password_hash TEXT NOT NULL,session_version TEXT NOT NULL,enabled INTEGER NOT NULL DEFAULT 1,created INTEGER NOT NULL,updated INTEGER NOT NULL,PRIMARY KEY(panel_id,username));
            CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY AUTOINCREMENT,at INTEGER NOT NULL,panel_id TEXT NOT NULL,action TEXT NOT NULL,subject TEXT);
            CREATE TABLE IF NOT EXISTS panel_customers(panel_id TEXT PRIMARY KEY REFERENCES panels(id),name TEXT NOT NULL DEFAULT "",contact TEXT NOT NULL DEFAULT "",notes TEXT NOT NULL DEFAULT "");
            ');
        $columns=array_column($this->db->query('PRAGMA table_info(panels)')->fetchAll(),'name');
        if(!in_array('runtime_kind',$columns,true))$this->db->exec("ALTER TABLE panels ADD COLUMN runtime_kind TEXT NOT NULL DEFAULT 'gateway'");
        if(!in_array('main_code_id',$columns,true))$this->db->exec('ALTER TABLE panels ADD COLUMN main_code_id INTEGER');
        $this->db->exec('PRAGMA user_version=2');
        $this->query('INSERT OR IGNORE INTO metadata(name,value) VALUES(?,?)',['master_key_id',hash('sha256',$this->key)]);
        if(!hash_equals($this->query('SELECT value FROM metadata WHERE name=?',['master_key_id'])->fetchColumn(),hash('sha256',$this->key)))throw new RuntimeException('REGISTRY_KEY_MISMATCH');
    }
    private function query(string $sql,array $args=[]): PDOStatement {$q=$this->db->prepare($sql);$q->execute($args);return $q;}
    private function audit(string $id,string $action,string $subject=''): void {$this->query('INSERT INTO audit(at,panel_id,action,subject) VALUES(?,?,?,?)',[time(),$id,$action,$subject]);}
    private function panel(string $id): array {$row=$this->query('SELECT * FROM panels WHERE id=?',[$id])->fetch();if(!$row)throw new RuntimeException('PANEL_NOT_FOUND');return $row;}
    private function changed(string $id): void {$this->query('UPDATE panels SET revision=revision+1,updated=? WHERE id=?',[time(),$id]);}
    private function transaction(callable $fn): mixed {$this->db->beginTransaction();try{$out=$fn();$this->db->commit();return $out;}catch(Throwable $e){$this->db->rollBack();throw $e;}}
    private static function origin(string $value): string {
        $p=parse_url($value);if(!$p||($p['scheme']??'')!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['query'])||isset($p['fragment'])||!in_array($p['path']??'',['','/'],true)||preg_match('/[\x00-\x20\x7f]/',$value))throw new RuntimeException('HTTPS_ORIGIN_REQUIRED');return rtrim($value,'/');
    }
    private static function days(int $days): void {if($days<1||$days>3650)throw new RuntimeException('SUBSCRIPTION_DAYS_1_TO_3650');}
    private static function username(string $username): void {if(!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',$username))throw new RuntimeException('INVALID_USERNAME');}
    private function credentials(string $id,string $username): array {
        self::username($username);$password=rtrim(strtr(base64_encode(random_bytes(21)),'+/','-_'),'=');
        $this->query('INSERT INTO accounts(panel_id,username,password_hash,session_version,enabled,created,updated) VALUES(?,?,?,?,1,?,?) ON CONFLICT(panel_id,username) DO UPDATE SET password_hash=excluded.password_hash,session_version=excluded.session_version,enabled=1,updated=excluded.updated',[$id,$username,password_hash($password,PASSWORD_DEFAULT),bin2hex(random_bytes(16)),time(),time()]);
        return ['panel'=>$id,'username'=>$username,'password'=>$password];
    }
    public function create(string $id,string $origin,int $days=30,string $username='admin'): array {
        HorusPanelPath::normalize('/'.$id);$origin=self::origin($origin);self::days($days);self::username($username);
        return $this->transaction(function()use($id,$origin,$days,$username){
            if($this->query('SELECT 1 FROM panels WHERE id=?',[$id])->fetchColumn())throw new RuntimeException('PANEL_EXISTS');
            $this->query('INSERT INTO panels(id,origin,base_path,starts,expires,created,updated) VALUES(?,?,?,?,?,?,?)',[$id,$origin,'/'.$id,time(),time()+$days*86400,time(),time()]);
            $login=$this->credentials($id,$username);$this->audit($id,'panel_created',$username);return $login+['url'=>$origin.'/'.$id.'/'];
        });
    }
    public function reset(string $id,string $username='admin'): array {
        $p=$this->panel($id);return $this->transaction(function()use($id,$username,$p){$login=$this->credentials($id,$username);$this->changed($id);$this->audit($id,'password_reset',$username);return $login+['url'=>$p['origin'].$p['base_path'].'/'];});
    }
    public function subscription(string $id,int $days,bool $enabled=true): void {
        $this->panel($id);self::days($days);$this->transaction(function()use($id,$days,$enabled){$this->query('UPDATE panels SET enabled=?,starts=?,expires=? WHERE id=?',[(int)$enabled,time(),time()+$days*86400,$id]);$this->changed($id);$this->audit($id,$enabled?'subscription_updated':'panel_disabled');});
    }
    public function rehost(string $id,string $origin): void {
        $this->panel($id);$origin=self::origin($origin);$this->transaction(function()use($id,$origin){$this->query('UPDATE panels SET origin=? WHERE id=?',[$origin,$id]);foreach($this->query('SELECT username FROM accounts WHERE panel_id=?',[$id])->fetchAll() as $a)$this->query('UPDATE accounts SET session_version=? WHERE panel_id=? AND username=?',[bin2hex(random_bytes(16)),$id,$a['username']]);$this->changed($id);$this->audit($id,'panel_rehosted');});
    }
    private function seal(string $id,string $secret): string {
        $iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($secret,'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,$iv,$tag,'HORUS-REGISTRY:'.$id,16);
        if($cipher===false)throw new RuntimeException('SECRET_ENCRYPTION_FAILED');return base64_encode($iv.$tag.$cipher);
    }
    private function unseal(string $id,string $value): string {
        $raw=base64_decode($value,true);if($raw===false||strlen($raw)<29)throw new RuntimeException('INVALID_SEALED_SECRET');
        $secret=openssl_decrypt(substr($raw,28),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'HORUS-REGISTRY:'.$id);
        if($secret===false)throw new RuntimeException('REGISTRY_KEY_OR_SECRET_INVALID');return $secret;
    }
    public function pair(string $id,string $main,array $grant,string $ca=''): void {
        $this->panel($id);$main=self::origin($main);
        if(!preg_match('/^[a-f0-9]{24}$/D',(string)($grant['key_id']??''))||!preg_match('/^[a-f0-9]{64}$/D',(string)($grant['secret']??''))||!is_array($grant['operations']??null)||array_diff($grant['operations'],HorusConnectProtocol::OPERATIONS))throw new RuntimeException('INVALID_INTEGRATION_EXPORT');
        if($ca!==''&&(!openssl_x509_read($ca)||strlen($ca)>131072))throw new RuntimeException('INVALID_MAIN_CA');
        $this->transaction(function()use($id,$main,$grant,$ca){$this->query("UPDATE panels SET main_url=?,key_id=?,secret_sealed=?,operations=?,ca_pem=?,runtime_kind='gateway',main_code_id=NULL WHERE id=?",[$main,$grant['key_id'],$this->seal($id,$grant['secret']),HorusConnectProtocol::json($grant['operations']),$ca,$id]);$this->changed($id);$this->audit($id,'main_paired');});
    }
    public function pairRuntime(string $id,string $main,array $grant,string $ca='',?int $expectedRevision=null): void {
        $panel=$this->panel($id);$main=self::origin($main);
        if(($grant['protocol']??'')!=='horus-ui-core-v1'||($grant['origin']??'')!==$panel['origin']||($grant['base_path']??'')!==$panel['base_path']||!preg_match('/^[a-f0-9]{24}$/D',(string)($grant['key_id']??''))||!preg_match('/^[a-f0-9]{64}$/D',(string)($grant['secret']??''))||!is_int($grant['main_code_id']??null)||$grant['main_code_id']<1)throw new RuntimeException('INVALID_RUNTIME_PAIRING');
        if($ca!==''&&(!openssl_x509_read($ca)||strlen($ca)>131072))throw new RuntimeException('INVALID_MAIN_CA');
        $this->transaction(function()use($id,$main,$grant,$ca,$expectedRevision){$q=$this->query("UPDATE panels SET main_url=?,key_id=?,secret_sealed=?,operations='[]',ca_pem=?,runtime_kind='full',main_code_id=? WHERE id=?".($expectedRevision===null?'':' AND revision=?'),array_merge([$main,$grant['key_id'],$this->seal($id,$grant['secret']),$ca,$grant['main_code_id'],$id],$expectedRevision===null?[]:[$expectedRevision]));if($q->rowCount()!==1)throw new RuntimeException('PANEL_CHANGED');$this->changed($id);$this->audit($id,'full_runtime_paired');});
    }
    public function listing(): array {return $this->query('SELECT id,origin,base_path,enabled,starts,expires,main_url,created,updated,revision,exported_revision FROM panels ORDER BY id')->fetchAll();}
    /** Root monitor inventory. Connection fingerprints change only when a binding changes. */
    public function monitorListing(): array {
        $rows=$this->query('SELECT id,origin,base_path,enabled,starts,expires,main_url,runtime_kind,key_id,main_code_id,ca_pem FROM panels ORDER BY id')->fetchAll();
        foreach($rows as &$row){$row['connection_version']=hash('sha256',HorusConnectProtocol::json(array_intersect_key($row,array_flip(['origin','base_path','main_url','runtime_kind','key_id','main_code_id','ca_pem']))));unset($row['key_id'],$row['main_code_id'],$row['ca_pem']);}return $rows;
    }
    /** Owner-console projection: no application grants, password hashes or database credentials. */
    public function managerListing(): array {
        return $this->query('SELECT p.id,p.origin,p.base_path,p.enabled,p.starts,p.expires,p.main_url,p.revision,p.exported_revision,COALESCE(c.name,\'\') AS customer,COALESCE(c.contact,\'\') AS contact,(SELECT username FROM accounts WHERE panel_id=p.id ORDER BY username LIMIT 1) AS username FROM panels p LEFT JOIN panel_customers c ON c.panel_id=p.id ORDER BY p.created DESC,p.id')->fetchAll();
    }
    public function managerDetail(string $id): array {$p=$this->panel($id);$q=$this->query('SELECT name AS customer,contact,notes FROM panel_customers WHERE panel_id=?',[$id])->fetch();return array_intersect_key($p,array_flip(['id','revision']))+($q?:['customer'=>'','contact'=>'','notes'=>'']);}
    public function managerAudit(): array {return $this->query("SELECT at,panel_id,action,subject FROM audit WHERE panel_id<>'*' ORDER BY id DESC LIMIT 100")->fetchAll();}
    /** A durable receipt makes retries after a worker crash safe, including password resets. */
    public function managerApply(string $job,string $operation,string $id,array $data,string $actor): array {
        if(!preg_match('/^[a-f0-9]{32}$/D',$job))throw new RuntimeException('INVALID_REQUEST');
        HorusPanelPath::normalize('/'.$id);
        $hash=hash('sha256',HorusConnectProtocol::json([$operation,$id,$data,$actor]));
        return $this->transaction(function()use($job,$operation,$id,$data,$actor,$hash){
            $key='manager:'.$job;$saved=$this->query('SELECT value FROM metadata WHERE name=?',[$key])->fetchColumn();
            if($saved!==false){$saved=json_decode($saved,true,16,JSON_THROW_ON_ERROR);if(!hash_equals($saved['hash'],$hash))throw new RuntimeException('IDEMPOTENCY_CONFLICT');return isset($saved['sealed'])?json_decode($this->unseal($key,$saved['sealed']),true,16,JSON_THROW_ON_ERROR):['panel'=>$id,'acknowledged'=>true];}
            if(!in_array($operation,['create','renew','period','suspend','activate','reset','customer'],true))throw new RuntimeException('INVALID_OPERATION');
            $result=['panel'=>$id];
            if($operation==='create'){
                $origin=self::origin((string)($data['origin']??''));$days=$data['days']??0;if(!is_int($days))throw new RuntimeException('SUBSCRIPTION_DAYS_1_TO_3650');self::days($days);$username=(string)($data['username']??'admin');self::username($username);
                if($this->query('SELECT 1 FROM panels WHERE id=?',[$id])->fetchColumn())throw new RuntimeException('PANEL_EXISTS');
                $this->query('INSERT INTO panels(id,origin,base_path,starts,expires,created,updated) VALUES(?,?,?,?,?,?,?)',[$id,$origin,'/'.$id,time(),time()+$days*86400,time(),time()]);
                $result['credentials']=$this->credentials($id,$username);$result['credentials']['url']=$origin.'/'.$id.'/control';
            }else{
                $p=$this->panel($id);
                if(isset($data['revision'])&&(int)$data['revision']!==(int)$p['revision'])throw new RuntimeException('PANEL_CHANGED');
                if(in_array($operation,['renew','period'],true)){
                    $days=$data['days']??0;if(!is_int($days))throw new RuntimeException('SUBSCRIPTION_DAYS_1_TO_3650');self::days($days);$expiry=($operation==='renew'?max(time(),(int)$p['expires']):time())+$days*86400;
                    if($expiry>time()+3650*86400)throw new RuntimeException('SUBSCRIPTION_DAYS_1_TO_3650');
                    $this->query('UPDATE panels SET expires=? WHERE id=?',[$expiry,$id]);
                }elseif(in_array($operation,['suspend','activate'],true))$this->query('UPDATE panels SET enabled=? WHERE id=?',[(int)($operation==='activate'),$id]);
                elseif($operation==='reset'){
                    $username=$this->query('SELECT username FROM accounts WHERE panel_id=? ORDER BY username LIMIT 1',[$id])->fetchColumn();if(!$username)throw new RuntimeException('ACCOUNT_NOT_FOUND');
                    $result['credentials']=$this->credentials($id,$username);$result['credentials']['url']=$p['origin'].$p['base_path'].'/control';
                }
                $this->changed($id);
            }
            if(in_array($operation,['create','customer'],true)){
                $values=[];foreach(['customer'=>240,'contact'=>320,'notes'=>4000] as $field=>$limit){$v=$data[$field]??'';if(!is_string($v)||strlen($v)>$limit||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$v))throw new RuntimeException('INVALID_CUSTOMER');$values[]=trim($v);}
                $this->query('INSERT INTO panel_customers(panel_id,name,contact,notes) VALUES(?,?,?,?) ON CONFLICT(panel_id) DO UPDATE SET name=excluded.name,contact=excluded.contact,notes=excluded.notes',[$id,...$values]);
            }
            $this->audit($id,'manager_'.$operation,substr($actor,0,80));
            $this->query('INSERT INTO metadata(name,value) VALUES(?,?)',[$key,HorusConnectProtocol::json(['hash'=>$hash,'sealed'=>$this->seal($key,HorusConnectProtocol::json($result))])]);
            return $result;
        });
    }
    public function managerAcknowledge(string $job): void {
        if(!preg_match('/^[a-f0-9]{32}$/D',$job))throw new RuntimeException('INVALID_REQUEST');
        $this->transaction(function()use($job){$key='manager:'.$job;$raw=$this->query('SELECT value FROM metadata WHERE name=?',[$key])->fetchColumn();if($raw!==false){$row=json_decode($raw,true,16,JSON_THROW_ON_ERROR);unset($row['sealed']);$this->query('UPDATE metadata SET value=? WHERE name=?',[HorusConnectProtocol::json($row),$key]);}});
    }
    public function auditLog(string $id): array {return $this->query('SELECT at,panel_id,action,subject FROM audit WHERE panel_id=? ORDER BY id DESC LIMIT 100',[$id])->fetchAll();}
    public function configureLifecycle(string $workerPublic): void {
        if(strlen(base64_decode($workerPublic,true)?:'')!==32)throw new RuntimeException('INVALID_WORKER_PUBLIC_KEY');
        $this->query('INSERT INTO metadata VALUES(?,?) ON CONFLICT(name) DO UPDATE SET value=excluded.value',['lifecycle_worker',$workerPublic]);
    }
    public function controlKey(string $id): string {$this->panel($id);return hash_hmac('sha256','HORUS-LIFECYCLE:'.$id,$this->key);}
    public function controlAccount(string $id,string $username,string $version): bool {
        $p=$this->panel($id);$a=$this->query('SELECT enabled,session_version FROM accounts WHERE panel_id=? AND username=?',[$id,$username])->fetch();
        return $a&&(bool)$a['enabled']&&(bool)$p['enabled']&&(int)$p['starts']<=time()&&(int)$p['expires']>time()&&hash_equals($a['session_version'],$version);
    }
    /** Root worker step-up authentication; exported pool hashes are not authority. */
    public function confirmControlPassword(string $id,string $username,string $version,string $password): bool {
        if(strlen($password)<1||strlen($password)>1024||str_contains($password,"\0"))return false;
        $hash=$this->query('SELECT a.password_hash FROM accounts a JOIN panels p ON p.id=a.panel_id WHERE a.panel_id=? AND a.username=? AND a.session_version=? AND a.enabled=1 AND p.enabled=1 AND p.starts<=? AND p.expires>?',[$id,$username,$version,time(),time()])->fetchColumn();
        return is_string($hash)&&password_verify($password,$hash);
    }
    /** Customer self-service; the root receipt prevents a retry from rotating twice. */
    public function changeControlPassword(string $job,string $id,string $username,string $version,string $passwordHash,bool $rootConfirmed=false): array {
        if(!preg_match('/^[a-f0-9]{32}$/D',$job)||!preg_match('/^[a-f0-9]{32}$/D',$version)||strlen($passwordHash)>255||(password_get_info($passwordHash)['algoName']??'unknown')==='unknown')throw new RuntimeException('INVALID_ACCOUNT_CHANGE');
        HorusPanelPath::normalize('/'.$id);self::username($username);
        $digest=hash('sha256',HorusConnectProtocol::json([$id,$username,$version,$passwordHash]));
        return $this->transaction(function()use($job,$id,$username,$version,$passwordHash,$digest,$rootConfirmed){
            $key='customer-password:'.$job;$saved=$this->query('SELECT value FROM metadata WHERE name=?',[$key])->fetchColumn();
            if($saved!==false){$receipt=json_decode($saved,true,8,JSON_THROW_ON_ERROR);if(!hash_equals($receipt['digest'],$digest))throw new RuntimeException('IDEMPOTENCY_CONFLICT');$current=$this->query('SELECT session_version FROM accounts WHERE panel_id=? AND username=?',[$id,$username])->fetchColumn();if(!is_string($current)||!hash_equals($receipt['version'],$current))throw new RuntimeException('ACCOUNT_CHANGED');return $receipt;}
            if(!$rootConfirmed)throw new RuntimeException('CONFIRM_PASSWORD_REQUIRED');
            if(!$this->controlAccount($id,$username,$version))throw new RuntimeException('ACCOUNT_CHANGED');
            $next=bin2hex(random_bytes(16));$this->query('UPDATE accounts SET password_hash=?,session_version=?,updated=? WHERE panel_id=? AND username=?',[$passwordHash,$next,time(),$id,$username]);
            $this->changed($id);$this->audit($id,'customer_password_changed',$username);
            $receipt=['digest'=>$digest,'version'=>$next];$this->query('INSERT INTO metadata(name,value) VALUES(?,?)',[$key,HorusConnectProtocol::json($receipt)]);return $receipt;
        });
    }
    /** Root worker only; the central registry is never accessible to PHP pools. */
    public function controlBinding(string $id): ?array {
        $p=$this->panel($id);if($p['runtime_kind']!=='full'||!$p['secret_sealed'])return null;
        return ['main_url'=>$p['main_url'],'origin'=>$p['origin'],'base_path'=>$p['base_path'],'key_id'=>$p['key_id'],'secret'=>$this->unseal($id,$p['secret_sealed']),'main_code_id'=>(int)$p['main_code_id'],'ca_pem'=>$p['ca_pem'],'revision'=>(int)$p['revision']];
    }
    private static function snapshot(string $file,string $data,?array $owner): void {
        $tmp=$file.'.'.bin2hex(random_bytes(8));$f=fopen($tmp,'x');chmod($tmp,0600);
        try {
            if(fwrite($f,$data)!==strlen($data))throw new RuntimeException('SNAPSHOT_WRITE_FAILED');fflush($f);fsync($f);
            if($owner&&(!chown($tmp,$owner['uid'])||!chgrp($tmp,$owner['gid'])))throw new RuntimeException('SNAPSHOT_OWNERSHIP_FAILED');
            fclose($f);$f=null;if(!rename($tmp,$file))throw new RuntimeException('SNAPSHOT_RENAME_FAILED');
        }finally{if(is_resource($f))fclose($f);if(is_file($tmp))unlink($tmp);}
    }
    public function export(string $id,string $snapshotsRoot,?string $owner=null): string {
        $this->db->exec('BEGIN IMMEDIATE');
        try {$result=$this->exportLocked($id,$snapshotsRoot,$owner);$this->db->exec('COMMIT');return $result;}
        catch(Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    private function exportLocked(string $id,string $snapshotsRoot,?string $owner): string {
        if(!str_starts_with($snapshotsRoot,'/')||rtrim($snapshotsRoot,'/')==='')throw new RuntimeException('PRIVATE_SNAPSHOT_DIRECTORY_REQUIRED');
        $u=$owner!==null?posix_getpwnam($owner):null;if($owner!==null&&!$u)throw new RuntimeException('PANEL_SYSTEM_USER_MISSING');
        $p=$this->panel($id);HorusPanelPath::normalize($p['base_path']);
        if(!is_dir($snapshotsRoot)&&!mkdir($snapshotsRoot,0711,true))throw new RuntimeException('SNAPSHOT_DIRECTORY_FAILED');
        if(is_link($snapshotsRoot)||(fileperms($snapshotsRoot)&0022)!==0)throw new RuntimeException('PRIVATE_SNAPSHOT_PARENT_REQUIRED');
        $dir=rtrim($snapshotsRoot,'/').'/'.$id;
        if(is_dir($dir)&&(fileperms($dir)&0077)!==0)throw new RuntimeException('Use a private 0700 panel state directory');
        HorusConnectProtocol::directory($dir);$accounts=[];$secret=$p['secret_sealed']?$this->unseal($id,$p['secret_sealed']):'';$operations=json_decode($p['operations'],true,32,JSON_THROW_ON_ERROR);
        foreach($this->query('SELECT * FROM accounts WHERE panel_id=? ORDER BY username',[$id])->fetchAll() as $a)$accounts[$a['username']]=['password_hash'=>$a['password_hash'],'session_version'=>$a['session_version'],'password_updated'=>(int)$a['updated'],'enabled'=>(bool)($a['enabled']&&$p['enabled']),'starts'=>(int)$p['starts'],'expires'=>(int)$p['expires'],'main_url'=>$p['main_url'],'ca_file'=>$p['ca_pem']?$dir.'/main-ca.crt':null,'key_id'=>$p['key_id'],'secret'=>$secret,'operations'=>$operations];
        self::snapshot($dir.'/config.json',HorusConnectProtocol::json(['origin'=>$p['origin'],'base_path'=>$p['base_path'],'trusted_proxies'=>[]]),$u?:null);
        if($p['ca_pem'])self::snapshot($dir.'/main-ca.crt',$p['ca_pem'],$u?:null);self::snapshot($dir.'/accounts.json',HorusConnectProtocol::json($accounts),$u?:null);
        if($p['runtime_kind']==='full')self::snapshot($dir.'/runtime.json',HorusConnectProtocol::json(['protocol'=>'horus-ui-core-v1','origin'=>$p['origin'],'base_path'=>$p['base_path'],'main_url'=>$p['main_url'],'key_id'=>$p['key_id'],'secret'=>$secret,'main_code_id'=>(int)$p['main_code_id'],'ca_file'=>$p['ca_pem']?$dir.'/main-ca.crt':null,'subscription_account'=>array_key_first($accounts)]),$u?:null);
        elseif(is_file($dir.'/runtime.json'))unlink($dir.'/runtime.json');
        $worker=$this->query('SELECT value FROM metadata WHERE name=?',['lifecycle_worker'])->fetchColumn();
        if($worker)self::snapshot($dir.'/control.json',HorusConnectProtocol::json(['panel'=>$id,'worker_public'=>$worker,'request_key'=>$this->controlKey($id)]),$u?:null);
        if($u){foreach([$dir,$dir.'/config.json',$dir.'/accounts.json',$dir.'/main-ca.crt'] as $file)if(file_exists($file)&&(!chown($file,$u['uid'])||!chgrp($file,$u['gid'])))throw new RuntimeException('SNAPSHOT_OWNERSHIP_FAILED');}
        $this->query('UPDATE panels SET exported_revision=? WHERE id=? AND revision=?',[$p['revision'],$id,$p['revision']]);return $dir;
    }
    public function backup(string $destination): void {
        if(!str_starts_with($destination,'/')||dirname($destination)==='/')throw new RuntimeException('PRIVATE_BACKUP_PATH_REQUIRED');
        if(file_exists($destination)||file_exists($destination.'.master.key'))throw new RuntimeException('BACKUP_EXISTS');
        $parent=dirname($destination);if(!is_dir($parent)&&!mkdir($parent,0700,true))throw new RuntimeException('BACKUP_DIRECTORY_FAILED');
        if(is_link($parent)||(fileperms($parent)&0077)!==0)throw new RuntimeException('PRIVATE_BACKUP_DIRECTORY_REQUIRED');
        $this->db->exec('VACUUM INTO '.$this->db->quote($destination));chmod($destination,0600);$f=fopen($destination.'.master.key','x');chmod($destination.'.master.key',0600);fwrite($f,$this->key);fclose($f);$this->audit('*','registry_backup');
    }
    public static function restore(string $backup,string $keyFile,string $destination): void {
        if(file_exists($destination))throw new RuntimeException('RESTORE_REQUIRES_NEW_DIRECTORY');
        if(!is_file($backup)||!is_file($keyFile)||strlen((string)file_get_contents($keyFile))!==32)throw new RuntimeException('INVALID_BACKUP');
        $db=new PDO('sqlite:'.$backup,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
        if($db->query('PRAGMA integrity_check')->fetchColumn()!=='ok'||!in_array((int)$db->query('PRAGMA user_version')->fetchColumn(),[1,2],true))throw new RuntimeException('INVALID_REGISTRY_BACKUP');
        if(!hash_equals($db->query("SELECT value FROM metadata WHERE name='master_key_id'")->fetchColumn(),hash_file('sha256',$keyFile)))throw new RuntimeException('REGISTRY_KEY_MISMATCH');
        HorusConnectProtocol::directory($destination);copy($backup,$destination.'/registry.sqlite');copy($keyFile,$destination.'/master.key');chmod($destination.'/registry.sqlite',0600);chmod($destination.'/master.key',0600);
        $r=new self($destination);foreach($r->db->query('SELECT id,secret_sealed FROM panels WHERE secret_sealed IS NOT NULL')->fetchAll() as $p)$r->unseal($p['id'],$p['secret_sealed']);
        $r->transaction(function()use($r){foreach($r->db->query('SELECT panel_id,username FROM accounts')->fetchAll() as $a)$r->query('UPDATE accounts SET session_version=? WHERE panel_id=? AND username=?',[bin2hex(random_bytes(16)),$a['panel_id'],$a['username']]);$r->db->exec('UPDATE panels SET revision=revision+1,exported_revision=0');$r->audit('*','registry_restored');});
    }
}
