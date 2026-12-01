<?php
declare(strict_types=1);
namespace Horus\Ui\Frontend;

final class DatabaseFailure extends \PDOException {
    public function __construct(string $message,string $state,array $info=[]) {$this->message=$message;$this->code=$state;$this->errorInfo=$info;}
}

/** The original PDO consumers run here; the connection and transactions remain on MAIN. */
final class RemoteDatabase extends \PDO {
    private ?string $lastId=null;
    public function __construct(private \Closure $invoke,private bool $migration=false) {}
    public function request(string $operation,array $args): mixed {return ($this->invoke)($operation,['migration'=>$this->migration]+$args);}
    public function rememberId(?string $id): void {$this->lastId=$id;}
    public function prepare(string $query,array $options=[]): \PDOStatement|false {return new RemoteStatement($this,$query,$options);}
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): \PDOStatement|false {$statement=$this->prepare($query);if($fetchMode!==null)$statement->setFetchMode($fetchMode,...$fetchModeArgs);$statement->execute();return $statement;}
    public function exec(string $statement): int|false {$value=$this->request('database.call',['method'=>'exec','args'=>[$statement]]);$this->lastId=null;return $value;}
    public function beginTransaction(): bool {return $this->request('database.call',['method'=>'beginTransaction','args'=>[]]);}
    public function commit(): bool {return $this->request('database.call',['method'=>'commit','args'=>[]]);}
    public function rollBack(): bool {return $this->request('database.call',['method'=>'rollBack','args'=>[]]);}
    public function inTransaction(): bool {return $this->request('database.call',['method'=>'inTransaction','args'=>[]]);}
    public function lastInsertId(?string $name=null): string|false {return $this->request('database.call',['method'=>'lastInsertId','args'=>[$name]]);}
    public function quote(string $string,int $type=\PDO::PARAM_STR): string|false {return $this->request('database.call',['method'=>'quote','args'=>[$string,$type]]);}
    public function setAttribute(int $attribute,mixed $value): bool {return $this->request('database.call',['method'=>'setAttribute','args'=>[$attribute,$value]]);}
    public function getAttribute(int $attribute): mixed {return $this->request('database.call',['method'=>'getAttribute','args'=>[$attribute]]);}
    public function errorCode(): ?string {return $this->request('database.call',['method'=>'errorCode','args'=>[]]);}
    public function errorInfo(): array {return $this->request('database.call',['method'=>'errorInfo','args'=>[]]);}
}

final class RemoteStatement extends \PDOStatement {
    private array $bindings=[];
    private array $references=[];
    private array $sets=[];
    private int $set=0;
    private int $offset=0;
    private int $mode=\PDO::FETCH_BOTH;
    private array $modeArgs=[];
    private array $boundColumns=[];
    public function __construct(private RemoteDatabase $pdo,string $sql,private array $options=[]) {$this->queryString=$sql;}
    public function bindValue(string|int $param,mixed $value,int $type=\PDO::PARAM_STR): bool {$this->bindings[$param]=[$param,$value,$type];unset($this->references[$param]);return true;}
    public function bindParam(string|int $param,mixed &$var,int $type=\PDO::PARAM_STR,int $maxLength=0,mixed $driverOptions=null): bool {$this->references[$param]=[&$var,$type];unset($this->bindings[$param]);return true;}
    public function bindColumn(string|int $column,mixed &$var,int $type=\PDO::PARAM_STR,int $maxLength=0,mixed $driverOptions=null): bool {$this->boundColumns[$column]=[&$var,$type];return true;}
    public function execute(?array $params=null): bool {
        $bindings=$this->bindings;foreach($this->references as $key=>$binding)$bindings[$key]=[$key,$binding[0],$binding[1]];
        $result=$this->pdo->request('database.execute',['sql'=>$this->queryString,'options'=>$this->options,'bindings'=>array_values($bindings),'params'=>$params]);
        $this->sets=$result['sets'];$this->set=$this->offset=0;$this->pdo->rememberId($result['last_id']===false?null:(string)$result['last_id']);return (bool)$result['success'];
    }
    private function data(): array {return $this->sets[$this->set]??['columns'=>[],'rows'=>[],'count'=>0];}
    private function formatted(array $row,int $mode,array $args=[]): mixed {
        $columns=$this->data()['columns'];$assoc=[];foreach($columns as $index=>$name)$assoc[$name]=$row[$index];
        switch($mode) {
            case \PDO::FETCH_ASSOC:return $assoc;
            case \PDO::FETCH_NUM:return $row;
            case \PDO::FETCH_BOTH:return $assoc+$row;
            case \PDO::FETCH_OBJ:return (object)$assoc;
            case \PDO::FETCH_COLUMN:return $row[(int)($args[0]??0)]??false;
            case \PDO::FETCH_BOUND:foreach($this->boundColumns as $column=>&$binding)$binding[0]=is_int($column)?($row[$column-1]??null):($assoc[$column]??null);return true;
            default:throw new \InvalidArgumentException('Unsupported fetch mode '.$mode);
        }
    }
    public function fetch(int $mode=\PDO::FETCH_DEFAULT,int $cursorOrientation=\PDO::FETCH_ORI_NEXT,int $cursorOffset=0): mixed {
        if($cursorOrientation!==\PDO::FETCH_ORI_NEXT)throw new \InvalidArgumentException('Forward-only cursor');
        $row=$this->data()['rows'][$this->offset]??null;if($row===null)return false;$this->offset++;
        return $this->formatted($row,$mode===\PDO::FETCH_DEFAULT?$this->mode:$mode,$this->modeArgs);
    }
    public function fetchAll(int $mode=\PDO::FETCH_DEFAULT,mixed ...$args): array {
        if($mode===\PDO::FETCH_DEFAULT){$mode=$this->mode;if(!$args)$args=$this->modeArgs;}
        $rows=array_slice($this->data()['rows'],$this->offset);$this->offset+=count($rows);
        if($mode===\PDO::FETCH_KEY_PAIR){if(count($this->data()['columns'])!==2)throw new \PDOException('FETCH_KEY_PAIR requires two columns');$out=[];foreach($rows as $row)$out[$row[0]]=$row[1];return $out;}
        return array_map(fn($row)=>$this->formatted($row,$mode,$args),$rows);
    }
    public function fetchColumn(int $column=0): mixed {$row=$this->data()['rows'][$this->offset]??null;if($row===null)return false;$this->offset++;if(!array_key_exists($column,$row))throw new \ValueError('Invalid column');return $row[$column];}
    public function fetchObject(?string $class='stdClass',array $constructorArgs=[]): object|false {$row=$this->fetch(\PDO::FETCH_ASSOC);if($row===false)return false;$reflection=new \ReflectionClass($class??'stdClass');$object=$reflection->newInstanceWithoutConstructor();foreach($row as $key=>$value)$object->$key=$value;if($reflection->getConstructor())$reflection->getConstructor()->invokeArgs($object,$constructorArgs);return $object;}
    public function setFetchMode(int $mode,mixed ...$args): bool {$this->mode=$mode;$this->modeArgs=$args;return true;}
    public function rowCount(): int {return $this->data()['count'];}
    public function columnCount(): int {return count($this->data()['columns']);}
    public function closeCursor(): bool {$this->sets=[];$this->set=$this->offset=0;return true;}
    public function nextRowset(): bool {if(!isset($this->sets[$this->set+1]))return false;$this->set++;$this->offset=0;return true;}
    public function errorCode(): ?string {return '00000';}
    public function errorInfo(): array {return ['00000',null,null];}
    public function debugDumpParams(): ?bool {echo 'SQL: '.$this->queryString."\n";return null;}
    public function getIterator(): \Iterator {while(($row=$this->fetch())!==false)yield $row;}
}
