<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';

/** Authoritative revocation registry; cookie IDs and authentication secrets are never stored. */
final class Sessions {
    private \PDO $db;
    public function __construct(string $state) {
        $file=$state.'/security.sqlite';clearstatcache(true,$file);
        if(is_link($file)||(file_exists($file)&&((lstat($file)['mode']&0077)!==0||!is_file($file))))throw new \RuntimeException('PRIVATE_STATE_REQUIRED');
        $mask=umask(0077);
        try{
            $this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);$this->db->exec('PRAGMA busy_timeout=5000');
            $this->db->exec('CREATE TABLE IF NOT EXISTS sessions(id TEXT PRIMARY KEY,sid_hash TEXT NOT NULL UNIQUE,version TEXT NOT NULL,ip TEXT NOT NULL,agent TEXT NOT NULL,created INTEGER NOT NULL,seen INTEGER NOT NULL,revoked INTEGER NOT NULL DEFAULT 0)');
            $this->db->exec('CREATE TABLE IF NOT EXISTS security_events(id INTEGER PRIMARY KEY AUTOINCREMENT,event TEXT NOT NULL,at INTEGER NOT NULL,ip TEXT NOT NULL)');
        }finally{umask($mask);}
    }
    private static function ip(): string {return filter_var($_SERVER['REMOTE_ADDR']??'',FILTER_VALIDATE_IP)?$_SERVER['REMOTE_ADDR']:'';}
    public function create(string $version): string {
        $id=bin2hex(random_bytes(16));$now=time();
        $this->db->prepare('INSERT INTO sessions(id,sid_hash,version,ip,agent,created,seen) VALUES(?,?,?,?,?,?,?)')->execute([$id,hash('sha256',session_id()),$version,self::ip(),substr(preg_replace('/[\x00-\x1f\x7f]/','',(string)($_SERVER['HTTP_USER_AGENT']??'')),0,320),$now,$now]);
        $this->db->prepare('DELETE FROM sessions WHERE version<>? OR revoked<>0 OR seen<? OR created<?')->execute([$version,$now-1800,$now-28800]);
        $this->db->exec('DELETE FROM sessions WHERE id IN(SELECT id FROM sessions ORDER BY created DESC,rowid DESC LIMIT -1 OFFSET 20)');return $id;
    }
    public function valid(string $id,string $version): bool {
        $q=$this->db->prepare('UPDATE sessions SET seen=? WHERE id=? AND sid_hash=? AND version=? AND revoked=0 AND seen>=? AND created>=?');$now=time();
        $q->execute([$now,$id,hash('sha256',session_id()),$version,$now-1800,$now-28800]);return $q->rowCount()===1;
    }
    public function listing(string $current,string $version): array {
        $q=$this->db->prepare('SELECT id,ip,agent,created,seen FROM sessions WHERE version=? AND revoked=0 AND seen>=? AND created>=? ORDER BY created DESC,rowid DESC');$q->execute([$version,time()-1800,time()-28800]);$rows=$q->fetchAll(\PDO::FETCH_ASSOC);
        foreach($rows as &$row){$row['current']=hash_equals($current,$row['id']);$row['expires']=min((int)$row['created']+28800,(int)$row['seen']+1800);}return $rows;
    }
    public function revoke(string $id): void {$this->db->prepare('UPDATE sessions SET revoked=1 WHERE id=?')->execute([$id]);}
    public function revokeOthers(string $current): void {$this->db->prepare('UPDATE sessions SET revoked=1 WHERE id<>?')->execute([$current]);}
    public function event(string $event): void {
        $this->db->prepare('INSERT INTO security_events(event,at,ip) VALUES(?,?,?)')->execute([$event,time(),self::ip()]);$this->db->exec('DELETE FROM security_events WHERE id NOT IN(SELECT id FROM security_events ORDER BY id DESC LIMIT 100)');
    }
    public function events(): array {return $this->db->query('SELECT event,at,ip FROM security_events ORDER BY id DESC LIMIT 25')->fetchAll(\PDO::FETCH_ASSOC);}
}
