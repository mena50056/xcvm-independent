<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Data-only, private staging store. Incoming SQL never reaches a database driver. */
final class Stage {
    private \PDO $db;
    private \PDOStatement $insert;
    private int $batch=0;
    private int $accepted=0;
    public function __construct(private string $file) {
        if(is_link($file)||!is_dir(dirname($file))||is_link(dirname($file)))throw new \RuntimeException('MIGRATION_PRIVATE_PATH');
        $mask=umask(0077);try{$this->db=new \PDO('sqlite:'.$file,null,null,[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION]);chmod($file,0600);
            $this->db->exec('PRAGMA journal_mode=WAL;PRAGMA synchronous=FULL;PRAGMA busy_timeout=5000;CREATE TABLE IF NOT EXISTS source_tables(name TEXT PRIMARY KEY,columns_json TEXT NOT NULL,rows_count INTEGER NOT NULL DEFAULT 0);CREATE TABLE IF NOT EXISTS source_rows(table_name TEXT NOT NULL,n INTEGER NOT NULL,body TEXT NOT NULL,PRIMARY KEY(table_name,n)) WITHOUT ROWID;');
            $this->insert=$this->db->prepare('INSERT INTO source_rows VALUES(?,?,?)');
        }finally{umask($mask);}
    }
    public static function identifier(string $name): string {if(!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D',$name))throw new \RuntimeException('MIGRATION_IDENTIFIER');return strtolower($name);}
    public function path(): string {return $this->file;}
    public function table(string $name,array $columns): void {
        $name=self::identifier($name);if(!$columns||count($columns)>1024)throw new \RuntimeException('MIGRATION_COLUMNS');$columns=array_map(self::identifier(...),$columns);if(count($columns)!==count(array_unique($columns)))throw new \RuntimeException('MIGRATION_COLUMNS');
        $q=$this->db->prepare('SELECT columns_json FROM source_tables WHERE name=?');$q->execute([$name]);$old=$q->fetchColumn();$json=json_encode($columns,JSON_THROW_ON_ERROR);
        if($old!==false){if($old!==$json)throw new \RuntimeException('MIGRATION_COLUMNS_CHANGED');return;}
        if((int)$this->db->query('SELECT count(*) FROM source_tables')->fetchColumn()>=512)throw new \RuntimeException('MIGRATION_TABLE_LIMIT');$this->db->prepare('INSERT INTO source_tables(name,columns_json) VALUES(?,?)')->execute([$name,$json]);
    }
    public function columns(string $name): array {$q=$this->db->prepare('SELECT columns_json FROM source_tables WHERE name=?');$q->execute([self::identifier($name)]);$raw=$q->fetchColumn();return $raw===false?[]:json_decode($raw,true,8,JSON_THROW_ON_ERROR);}
    public function add(string $name,array $row,int $number): void {
        if(!$this->db->inTransaction())$this->db->beginTransaction();$raw=json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if(strlen($raw)>16777216||++$this->accepted>5000000)throw new \RuntimeException('MIGRATION_ROW_LIMIT');if(strlen($raw)>65536&&disk_free_space(dirname($this->file))<1073741824+strlen($raw)*4)throw new \RuntimeException('MIGRATION_DISK_SPACE');
        $this->insert->execute([$name,$number,$raw]);if(++$this->batch>=1000)$this->flush();
    }
    public function flush(): void {if(disk_free_space(dirname($this->file))<1073741824)throw new \RuntimeException('MIGRATION_DISK_SPACE');if($this->db->inTransaction()){$this->db->exec('UPDATE source_tables SET rows_count=(SELECT COALESCE(MAX(n),0) FROM source_rows WHERE table_name=source_tables.name)');$this->db->commit();}$this->batch=0;}
    public function inventory(): array {$this->flush();return array_map(static fn($r)=>['name'=>$r['name'],'columns'=>json_decode($r['columns_json'],true,8,JSON_THROW_ON_ERROR),'rows'=>(int)$r['rows_count']],$this->db->query('SELECT * FROM source_tables ORDER BY name')->fetchAll(\PDO::FETCH_ASSOC));}
    public function rows(string $table): \Generator {$q=$this->db->prepare('SELECT n,body FROM source_rows WHERE table_name=? ORDER BY n');$q->execute([self::identifier($table)]);while($row=$q->fetch(\PDO::FETCH_ASSOC))yield (int)$row['n']=>json_decode($row['body'],true,32,JSON_THROW_ON_ERROR);}
    public function __destruct(){if(isset($this->db)&&$this->db->inTransaction())$this->db->rollBack();}
}
