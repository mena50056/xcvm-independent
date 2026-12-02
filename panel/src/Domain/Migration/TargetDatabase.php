<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

final class TargetDatabase {
    private array $schema=[];
    public function __construct(public readonly \PDO $pdo) {$pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);if($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)!=='mysql')throw new \RuntimeException('MIGRATION_MYSQL_REQUIRED');$pdo->exec("SET SESSION sql_mode=CONCAT_WS(',',@@sql_mode,'STRICT_ALL_TABLES')");}
    public function schema(bool $refresh=false): array {
        if($refresh)$this->schema=[];
        if($this->schema)return $this->schema;
        $q=$this->pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count(Profiles::TABLES),'?')).')');$q->execute(Profiles::TABLES);
        foreach($q->fetchAll(\PDO::FETCH_ASSOC) as $table){$name=$table['TABLE_NAME'];$cols=[];$primary=null;$primaryCount=0;$p=$this->pdo->query('SHOW FULL COLUMNS FROM `'.$name.'`');foreach($p->fetchAll(\PDO::FETCH_ASSOC) as $c){$cols[$c['Field']]=['type'=>$c['Type'],'nullable'=>$c['Null']==='YES','default'=>$c['Default'],'extra'=>$c['Extra'],'collation'=>$c['Collation']];if($c['Key']==='PRI'){$primaryCount++;if(str_contains($c['Extra'],'auto_increment'))$primary=$c['Field'];}}
            if($primary&&$primaryCount===1)$this->schema[$name]=['primary'=>$primary,'engine'=>$table['ENGINE'],'columns'=>$cols];
        }ksort($this->schema);return $this->schema;
    }
    public function fingerprint(array $tables): string {
        sort($tables);$out=[];$schema=$this->schema();foreach($tables as $t){if(!isset($schema[$t]))throw new \RuntimeException('MIGRATION_TARGET_TABLE');$pk=$schema[$t]['primary'];$out[$t]=$this->pdo->query('SELECT COUNT(*) AS n,COALESCE(MAX(`'.$pk.'`),0) AS m FROM `'.$t.'`')->fetch(\PDO::FETCH_ASSOC);}
        return hash('sha256',json_encode([$schema,$out],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }
    public function matching(string $table,array $row): ?int {
        $fields=match($table){'users'=>['username'],'lines'=>['username','password'],'mag_devices','enigma2_devices'=>['mac'],'activation_codes'=>['activation_code'],default=>[]};if(!$fields)return null;$pk=$this->schema()[$table]['primary'];$where=[];$args=[];
        foreach($fields as $field){if(!isset($row[$field])||$row[$field]==='')return null;$where[]=($field==='password'?'BINARY ':'').'`'.$field.'` = '.($field==='password'?'BINARY ':'').'?';$args[]=$row[$field];}
        $q=$this->pdo->prepare('SELECT `'.$pk.'` FROM `'.$table.'` WHERE '.implode(' AND ',$where).' ORDER BY `'.$pk.'` LIMIT 1');$q->execute($args);$id=$q->fetchColumn();return $id===false?null:(int)$id;
    }
    public function exists(string $table,int $id): bool {$schema=$this->schema();if(!isset($schema[$table]))return false;$q=$this->pdo->prepare('SELECT 1 FROM `'.$table.'` WHERE `'.$schema[$table]['primary'].'`=?');$q->execute([$id]);return (bool)$q->fetchColumn();}
    public function identity(string $table,array $row): ?string {
        if($table==='lines'&&isset($row['username'],$row['password']))return hash('sha256',$this->collated('lines','username',(string)$row['username']).'|'.hash('sha256',(string)$row['password']));
        $field=match($table){'users'=>'username','mag_devices','enigma2_devices'=>'mac','activation_codes'=>'activation_code',default=>null};if($field===null||!isset($row[$field]))return null;$collation=$this->schema()[$table]['columns'][$field]['collation'];$value=(string)$row[$field];
        return $this->collated($table,$field,$value);
    }
    private function collated(string $table,string $field,string $value): string {
        $collation=$this->schema()[$table]['columns'][$field]['collation'];
        if(!is_string($collation)||!preg_match('/^[a-zA-Z0-9_]+$/D',$collation))return hash('sha256',$value);$charset=explode('_',$collation)[0];if(!str_contains($collation,'nopad'))$value=rtrim($value,' ');$q=$this->pdo->prepare('SELECT HEX(WEIGHT_STRING(CONVERT(? USING '.$charset.') COLLATE '.$collation.'))');$q->execute([$value]);return hash('sha256',(string)$q->fetchColumn());
    }
    public function validate(string $table,array $row): void {
        $schema=$this->schema()[$table]??null;if(!$schema)throw new \RuntimeException('MIGRATION_TARGET_TABLE');if(strtolower($schema['engine'])!=='innodb')throw new \RuntimeException('MIGRATION_TRANSACTION_REQUIRED');
        foreach($schema['columns'] as $field=>$definition)if($field!==$schema['primary']&&!$definition['nullable']&&$definition['default']===null&&!str_contains(strtolower($definition['extra']),'generated')&&!array_key_exists($field,$row))throw new \RuntimeException('MIGRATION_REQUIRED_VALUE');
        foreach($row as $col=>$value){if($col===$schema['primary']||isset(Profiles::RELATIONS[$table][$col]))continue;$d=$schema['columns'][$col]??null;if(!$d||!Profiles::allowedColumn($table,$col))throw new \RuntimeException('MIGRATION_MAPPING_COLUMN');
            if($value===null){if(!$d['nullable'])throw new \RuntimeException('MIGRATION_REQUIRED_VALUE');continue;}if(!is_scalar($value)||is_bool($value))throw new \RuntimeException('MIGRATION_VALUE_TYPE');$value=(string)$value;
            if(preg_match('/^(?:tinyint|smallint|mediumint|int|bigint)\b/i',$d['type'])&&!preg_match('/^-?\d+$/D',$value))throw new \RuntimeException('MIGRATION_NUMERIC_VALUE');
            if(preg_match('/^(tinyint|smallint|mediumint|int|bigint)\b/i',$d['type'],$integer)){
                $unsigned=str_contains(strtolower($d['type']),'unsigned');$negative=str_starts_with($value,'-');$digits=ltrim(ltrim($value,'-'),'0')?:'0';$bounds=['tinyint'=>['127','128','255'],'smallint'=>['32767','32768','65535'],'mediumint'=>['8388607','8388608','16777215'],'int'=>['2147483647','2147483648','4294967295'],'bigint'=>['9223372036854775807','9223372036854775808','18446744073709551615']];$limit=$bounds[strtolower($integer[1])][$unsigned?2:($negative?1:0)];
                if($unsigned&&$negative&&$digits!=='0'||strlen($digits)>strlen($limit)||strlen($digits)===strlen($limit)&&strcmp($digits,$limit)>0)throw new \RuntimeException('MIGRATION_NUMERIC_RANGE');
            }
            if(preg_match('/^(?:decimal|float|double)\b/i',$d['type'])&&(!is_numeric($value)||!is_finite((float)$value)))throw new \RuntimeException('MIGRATION_NUMERIC_VALUE');
            if(preg_match('/^(?:var)?char\((\d+)\)/i',$d['type'],$m)&&preg_match_all('/./us',$value)>(int)$m[1])throw new \RuntimeException('MIGRATION_TEXT_LENGTH');
            $bytes=match(strtolower($d['type'])){'tinytext'=>255,'text'=>65535,'mediumtext'=>16777215,default=>null};if($bytes!==null&&strlen($value)>$bytes)throw new \RuntimeException('MIGRATION_TEXT_LENGTH');
            if(preg_match('/^decimal\((\d+),(\d+)\)/i',$d['type'],$m)){if(!preg_match('/^[+-]?(\d+)(?:\.(\d*))?$/D',$value,$n)||strlen(ltrim($n[1],'0'))>(int)$m[1]-(int)$m[2]||strlen(rtrim($n[2]??'','0'))>(int)$m[2])throw new \RuntimeException('MIGRATION_DECIMAL_PRECISION');}
            if(preg_match('/^utf8(?:mb3)?_/',(string)$d['collation'])&&preg_match('/[\x{10000}-\x{10FFFF}]/u',$value))throw new \RuntimeException('MIGRATION_TARGET_CHARSET');
        }
    }
    public function writable(array $tables): void {
        $schema=$this->schema(true);foreach($tables as $t){if(!isset($schema[$t])||strtolower($schema[$t]['engine'])!=='innodb')throw new \RuntimeException('MIGRATION_TRANSACTION_REQUIRED');}
        $q=$this->pdo->prepare('SELECT count(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('.implode(',',array_fill(0,count($tables),'?')).')');$q->execute($tables);if((int)$q->fetchColumn())throw new \RuntimeException('MIGRATION_TARGET_TRIGGER');
        $q=$this->pdo->prepare('SELECT count(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');$q->execute($tables);if((int)$q->fetchColumn())throw new \RuntimeException('MIGRATION_TARGET_FOREIGN_KEYS');
    }
}
