<?php
declare(strict_types=1);
namespace Horus\Lifecycle;
require_once __DIR__.'/Types.php';
require_once dirname(__DIR__,2).'/runtime/ConnectProtocol.php';

/** Private vendor state. Secrets stay sealed; SQL backups never enter this store. */
final class Store {
    private \PDO $db;
    private string $key;
    public function __construct(public readonly string $directory) {
        \HorusConnectProtocol::directory($directory);
        if(is_file($directory.'/jobs.sqlite')&&(!is_file($directory.'/master.key')||!is_file($directory.'/worker.key')))throw new \RuntimeException('CONTROL_MASTER_KEY_MISSING');
        foreach(['master.key'=>32,'worker.key'=>SODIUM_CRYPTO_BOX_KEYPAIRBYTES] as $name=>$size){
            $path=$directory.'/'.$name;
            if(!is_file($path)){$f=fopen($path,'x');chmod($path,0600);fwrite($f,$name==='worker.key'?sodium_crypto_box_keypair():random_bytes(32));fclose($f);}
            if(is_link($path)||(fileperms($path)&0077)!==0||filesize($path)!==$size)throw new \RuntimeException('PRIVATE_CONTROL_KEY_REQUIRED');
        }
        $this->key=(string)file_get_contents($directory.'/master.key');
        $this->db=new \PDO('sqlite:'.$directory.'/jobs.sqlite',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($directory.'/jobs.sqlite',0600);
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=FULL; PRAGMA busy_timeout=5000; CREATE TABLE IF NOT EXISTS jobs(id TEXT PRIMARY KEY,panel TEXT NOT NULL,document TEXT NOT NULL); CREATE TABLE IF NOT EXISTS consumed(id TEXT PRIMARY KEY,at INTEGER NOT NULL); CREATE TABLE IF NOT EXISTS bindings(panel TEXT PRIMARY KEY,ip TEXT UNIQUE NOT NULL,document TEXT NOT NULL); CREATE TABLE IF NOT EXISTS confirmation_limits(scope TEXT PRIMARY KEY,failures INTEGER NOT NULL,started INTEGER NOT NULL)');
        $columns=array_column($this->db->query('PRAGMA table_info(jobs)')->fetchAll(\PDO::FETCH_ASSOC),'name');if(!in_array('state',$columns,true)){$this->db->exec("ALTER TABLE jobs ADD COLUMN state TEXT; UPDATE jobs SET state=json_extract(document,'$.state')");}
        $this->db->exec('CREATE INDEX IF NOT EXISTS jobs_state ON jobs(state); CREATE INDEX IF NOT EXISTS jobs_panel ON jobs(panel)');
    }
    public function publicKey(): string {return base64_encode(sodium_crypto_box_publickey((string)file_get_contents($this->directory.'/worker.key')));}
    public function decode(array $envelope,string $macKey): array {
        $cipher=base64_decode($envelope['sealed']??'',true);
        if($cipher===false||strlen($cipher)>131072||!hash_equals(hash_hmac('sha256',$cipher,$macKey),(string)($envelope['mac']??'')))throw new \RuntimeException('INVALID_CONTROL_ENVELOPE');
        $plain=sodium_crypto_box_seal_open($cipher,(string)file_get_contents($this->directory.'/worker.key'));
        if($plain===false)throw new \RuntimeException('INVALID_CONTROL_ENVELOPE');
        $request=json_decode($plain,true,20,JSON_THROW_ON_ERROR);Types::id($request['id']??null);
        if(abs(time()-(int)($request['at']??0))>300)throw new \RuntimeException('CONTROL_REQUEST_EXPIRED');
        return $request;
    }
    public function once(string $id): bool {
        $q=$this->db->prepare('INSERT OR IGNORE INTO consumed VALUES(?,?)');$q->execute([Types::id($id),time()]);return $q->rowCount()===1;
    }
    /** Decrypt a one-request password proof; pool-owned MACs cannot replace it. */
    public function openConfirmation(array $request): string {
        $cipher=is_string($request['confirmation']??null)?base64_decode($request['confirmation'],true):false;
        if($cipher===false||strlen($cipher)<SODIUM_CRYPTO_BOX_SEALBYTES||strlen($cipher)>8192||!is_array($request['data']??null)||!is_int($request['at']??null)||abs(time()-$request['at'])>300)throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');
        $plain=sodium_crypto_box_seal_open($cipher,(string)file_get_contents($this->directory.'/worker.key'));
        if($plain===false)throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');
        try{
            $proof=json_decode($plain,true,8,JSON_THROW_ON_ERROR);
            $expected=['protocol'=>'HORUS-CLIENT-CONFIRM-V1','id'=>$request['id']??null,'panel'=>$request['panel']??null,'actor'=>$request['actor']??null,'version'=>$request['version']??null,'operation'=>$request['operation']??null,'data_sha256'=>hash('sha256',\HorusConnectProtocol::json($request['data'])),'at'=>$request['at']];
            if(!is_array($proof)||count($proof)!==count($expected)+1||!is_string($proof['password']??null)||strlen($proof['password'])<1||strlen($proof['password'])>1024||str_contains($proof['password'],"\0"))throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');
            foreach($expected as $name=>$value)if(!array_key_exists($name,$proof)||$proof[$name]!==$value)throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');
            return $proof['password'];
        }catch(\Throwable){throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');}
        finally{sodium_memzero($plain);unset($proof);}
    }
    /** Shared root-private throttling covers both maintenance and account reset. */
    public function confirmRequestPassword(array $request,\HorusUiRegistry $registry): void {
        $panel=$request['panel']??'';$actor=$request['actor']??'';$version=$request['version']??'';
        if(!is_string($panel)||!preg_match('/^[A-Z][A-Z0-9_]{0,23}$/D',$panel)||!is_string($actor)||!preg_match('/^[A-Za-z0-9_.@-]{1,80}$/D',$actor)||!is_string($version)||!preg_match('/^[a-f0-9]{32}$/D',$version)||!in_array($request['operation']??'', ['maintenance','account_password','confirm'],true))throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');
        $scope=hash_hmac('sha256',$panel."\0".$actor,$this->key);$now=time();$password='';$valid=false;
        $this->db->exec('BEGIN IMMEDIATE');
        try{
            $q=$this->db->prepare('SELECT failures,started FROM confirmation_limits WHERE scope=?');$q->execute([$scope]);$limit=$q->fetch(\PDO::FETCH_ASSOC);$failures=$limit&&(int)$limit['started']>$now-900?(int)$limit['failures']:0;$started=$failures?(int)$limit['started']:$now;
            if($failures>=10){$this->db->exec('COMMIT');throw new \RuntimeException('CONFIRM_PASSWORD_RATE_LIMIT');}
            try{$password=$this->openConfirmation($request);$valid=$registry->confirmControlPassword($panel,$actor,$version,$password);}catch(\Throwable){$valid=false;}finally{if($password!=='')sodium_memzero($password);}
            if($valid){$q=$this->db->prepare('DELETE FROM confirmation_limits WHERE scope=?');$q->execute([$scope]);}
            else{$q=$this->db->prepare('INSERT INTO confirmation_limits VALUES(?,?,?) ON CONFLICT(scope) DO UPDATE SET failures=excluded.failures,started=excluded.started');$q->execute([$scope,$failures+1,$started]);}
            $this->db->exec('COMMIT');
        }catch(\Throwable $e){try{$this->db->exec('ROLLBACK');}catch(\Throwable){}throw $e;}
        if(!$valid)throw new \RuntimeException('CONFIRM_PASSWORD_REQUIRED');
    }
    public function seal(string $value): string {$n=random_bytes(24);return base64_encode($n.sodium_crypto_secretbox($value,$n,$this->key));}
    public function open(string $value): string {$b=base64_decode($value,true);$v=$b!==false&&strlen($b)>=40?sodium_crypto_secretbox_open(substr($b,24),substr($b,0,24),$this->key):false;if($v===false)throw new \RuntimeException('CONTROL_SECRET');return $v;}
    public function save(array $job): void {$job['updated']=time();$q=$this->db->prepare('INSERT INTO jobs(id,panel,document,state) VALUES(?,?,?,?) ON CONFLICT(id) DO UPDATE SET document=excluded.document,state=excluded.state');$q->execute([Types::id($job['id']),$job['panel'],\HorusConnectProtocol::json($job),$job['state']]);}
    public function job(string $id): array {$q=$this->db->prepare('SELECT document FROM jobs WHERE id=?');$q->execute([Types::id($id)]);$s=$q->fetchColumn();if(!$s)throw new \RuntimeException('JOB_NOT_FOUND');return json_decode($s,true,32,JSON_THROW_ON_ERROR);}
    public function latest(string $panel): ?array {$q=$this->db->prepare('SELECT document FROM jobs WHERE panel=? ORDER BY rowid DESC LIMIT 1');$q->execute([$panel]);$s=$q->fetchColumn();return $s?json_decode($s,true,32,JSON_THROW_ON_ERROR):null;}
    public function history(string $panel): array {
        $q=$this->db->prepare('SELECT document FROM jobs WHERE panel=? ORDER BY rowid DESC LIMIT 20');$q->execute([$panel]);$out=[];
        foreach($q->fetchAll(\PDO::FETCH_COLUMN) as $raw)$out[]=array_intersect_key(json_decode($raw,true,32,JSON_THROW_ON_ERROR),array_flip(['id','action','ip','state','phase','created','updated','error','rollback']));return $out;
    }
    public function pending(bool $plans=false): array {$states=$plans?"'queued','running','recovering','awaiting_confirmation','needs_attention'":"'queued','running','recovering'";return array_map(static fn($r)=>json_decode($r[0],true,32,JSON_THROW_ON_ERROR),$this->db->query("SELECT document FROM jobs WHERE state IN ($states) ORDER BY rowid")->fetchAll(\PDO::FETCH_NUM));}
    public function binding(string $panel): ?array {$q=$this->db->prepare('SELECT document FROM bindings WHERE panel=?');$q->execute([$panel]);$s=$q->fetchColumn();return $s?json_decode($s,true,32,JSON_THROW_ON_ERROR):null;}
    public function reserve(string $panel,string $ip): void {$q=$this->db->prepare('SELECT panel FROM bindings WHERE ip=?');$q->execute([$ip]);$owner=$q->fetchColumn();if($owner!==false&&$owner!==$panel)throw new \RuntimeException('SERVER_ALREADY_ASSIGNED');}
    public function bind(string $panel,array $binding): void {$this->reserve($panel,$binding['ip']);$q=$this->db->prepare('INSERT INTO bindings VALUES(?,?,?) ON CONFLICT(panel) DO UPDATE SET ip=excluded.ip,document=excluded.document');$q->execute([$panel,$binding['ip'],\HorusConnectProtocol::json($binding)]);}
}
