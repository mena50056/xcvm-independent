<?php
declare(strict_types=1);
namespace Horus\Ui\Main;

/** Persistent, private application data connection. No SQL credentials leave MAIN. */
final class Database {
    private array $connections=[];
    public function __construct(private \Closure $factory) {}
    public function connection(bool $migration=false): \PDO {
        $key=$migration?'migration':'main';return $this->connections[$key]??=$this->factory->__invoke($migration);
    }
    public function run(string $operation,array $args): mixed {
        $pdo=$this->connection(!empty($args['migration']));
        if($operation==='database.execute') {
            $sql=$args['sql']??null;if(!is_string($sql)||strlen($sql)>1048576)throw new \InvalidArgumentException('SQL_SIZE');
            $options=$args['options']??[];if(!is_array($options))throw new \InvalidArgumentException('INVALID_OPTIONS');
            $statement=$pdo->prepare($sql,$options);
            foreach($args['bindings']??[] as $binding){if(!is_array($binding)||count($binding)!==3||!is_int($binding[0])&&!is_string($binding[0]))throw new \InvalidArgumentException('INVALID_BINDING');$statement->bindValue($binding[0],$binding[1],(int)$binding[2]);}
            $params=$args['params']??null;$success=$params===null?$statement->execute():$statement->execute($params);
            $sets=[];
            do {
                $columns=[];for($index=0;$index<$statement->columnCount();$index++){$metadata=$statement->getColumnMeta($index)?:[];$columns[]=$metadata['name']??(string)$index;}
                $sets[]=['columns'=>$columns,'rows'=>$columns?$statement->fetchAll(\PDO::FETCH_NUM):[],'count'=>$statement->rowCount()];
            }while($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql'&&$statement->nextRowset());
            $statement->closeCursor();return ['success'=>$success,'sets'=>$sets,'last_id'=>$pdo->lastInsertId()];
        }
        if($operation==='database.call') {
            $method=$args['method']??'';$arguments=$args['args']??[];
            if(!in_array($method,['beginTransaction','commit','rollBack','inTransaction','lastInsertId','quote','getAttribute','setAttribute','errorCode','errorInfo','exec'],true)||!is_array($arguments))throw new \InvalidArgumentException('DATABASE_METHOD_DENIED');
            return $pdo->$method(...$arguments);
        }
        throw new \InvalidArgumentException('DATABASE_OPERATION_DENIED');
    }
    public function rollback(): void {foreach($this->connections as $pdo)if($pdo->inTransaction())$pdo->rollBack();}
}
