<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';

final class Store {
    private \PDO $db;
    public function __construct(public readonly string $directory) {
        Common::directory($directory);$file=$directory.'/worker.key';if(!is_file($file)){if(is_file($directory.'/jobs.sqlite'))throw new \RuntimeException('MANAGER_KEY_MISSING');$f=fopen($file,'x');chmod($file,0600);fwrite($f,sodium_crypto_box_keypair());fclose($f);}
        if(is_link($file)||(fileperms($file)&0077)!==0||filesize($file)!==SODIUM_CRYPTO_BOX_KEYPAIRBYTES)throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $this->db=new \PDO('sqlite:'.$directory.'/jobs.sqlite',null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($directory.'/jobs.sqlite',0600);$this->db->exec('PRAGMA journal_mode=WAL;PRAGMA synchronous=FULL;PRAGMA busy_timeout=5000;CREATE TABLE IF NOT EXISTS jobs(id TEXT PRIMARY KEY,hash TEXT NOT NULL,state TEXT NOT NULL,document TEXT NOT NULL)');
    }
    public function publicKey(): string {return base64_encode(sodium_crypto_box_publickey(file_get_contents($this->directory.'/worker.key')));}
    public function decode(array $envelope,string $key): array {
        $raw=base64_decode($envelope['sealed']??'',true);if($raw===false||strlen($raw)>65536||!hash_equals(hash_hmac('sha256',$raw,$key),(string)($envelope['mac']??'')))throw new \RuntimeException('INVALID_REQUEST');$plain=sodium_crypto_box_seal_open($raw,file_get_contents($this->directory.'/worker.key'));if($plain===false)throw new \RuntimeException('INVALID_REQUEST');$r=json_decode($plain,true,16,JSON_THROW_ON_ERROR);Common::id($r['id']??null);if(abs(time()-(int)($r['at']??0))>300)throw new \RuntimeException('REQUEST_EXPIRED');return $r;
    }
    public function accept(array $request): array {
        $hash=hash('sha256',\HorusConnectProtocol::json(array_diff_key($request,['at'=>true])));$q=$this->db->prepare('SELECT hash,document FROM jobs WHERE id=?');$q->execute([$request['id']]);$old=$q->fetch(\PDO::FETCH_ASSOC);
        if($old){if(!hash_equals($old['hash'],$hash))throw new \RuntimeException('IDEMPOTENCY_CONFLICT');return json_decode($old['document'],true,24,JSON_THROW_ON_ERROR);}
        $job=$request+['state'=>'queued','phase'=>'queued','created'=>time(),'updated'=>time()];$q=$this->db->prepare('INSERT INTO jobs VALUES(?,?,?,?)');$q->execute([$job['id'],$hash,$job['state'],\HorusConnectProtocol::json($job)]);return $job;
    }
    public function save(array $job): void {$job['updated']=time();$q=$this->db->prepare('UPDATE jobs SET state=?,document=? WHERE id=?');$q->execute([$job['state'],\HorusConnectProtocol::json($job),$job['id']]);}
    public function job(string $id): array {$q=$this->db->prepare('SELECT document FROM jobs WHERE id=?');$q->execute([Common::id($id)]);$raw=$q->fetchColumn();if($raw===false)throw new \RuntimeException('JOB_NOT_FOUND');return json_decode($raw,true,24,JSON_THROW_ON_ERROR);}
    public function pending(): array {return array_map(fn($r)=>json_decode($r[0],true,24,JSON_THROW_ON_ERROR),$this->db->query("SELECT document FROM jobs WHERE state IN ('queued','running') ORDER BY rowid")->fetchAll(\PDO::FETCH_NUM));}
    public function recent(): array {return array_map(fn($r)=>self::projection(json_decode($r[0],true,24,JSON_THROW_ON_ERROR)),$this->db->query('SELECT document FROM jobs ORDER BY rowid DESC LIMIT 30')->fetchAll(\PDO::FETCH_NUM));}
    public static function projection(array $job): array {return array_intersect_key($job,array_flip(['id','operation','panel','state','phase','error','created','updated','credentials_sealed','acknowledged','retry_job']));}
}
