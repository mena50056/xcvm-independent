<?php
declare(strict_types=1);
namespace XcVm\Domain\Line;

use XcVm\Infrastructure\Database\DatabaseAware;

/** Native code grouping metadata; subscription ownership stays in activation_codes/lines. */
final class ActiveCodeGroupService {
    use DatabaseAware;
    private static function result(string $status,string $message,array $extra=[]): array {return ['status'=>$status,'message'=>$message]+$extra;}
    private static function integer(mixed $value): bool {return is_int($value)&&$value>=0&&$value<=2147483647||is_string($value)&&preg_match('/^[0-9]{1,10}$/D',$value)===1&&(float)$value<=2147483647;}
    private static function owners(array $actor): array {return array_values(array_unique(array_filter(array_map('intval',array_merge([(int)($actor['id']??0)],(array)($actor['reports']??[]))),static fn(int $id):bool=>$id>0)));}
    private static function accessible(array $row,array $actor,bool $admin): bool {return $admin||in_array((int)$row['owner_id'],self::owners($actor),true);}
    private static function dto(array $row,array $actor,bool $admin): array {
        foreach(['id','owner_id','package_id','code_length','created_at','updated_at'] as $field)$row[$field]=(int)$row[$field];
        $row['archived']=(bool)$row['archived'];$row['origin']='native';$row['group_id']=$row['id'];
        $row['counts']=[];foreach(['total','stock','active','disabled','expired'] as $key){$row['counts'][$key]=(int)($row[$key.'_count']??0);unset($row[$key.'_count']);}
        $allowed=self::accessible($row,$actor,$admin);$row['capabilities']=['edit'=>$allowed,'archive'=>$allowed,'delete'=>$allowed&&$row['counts']['total']===0,'generate'=>$allowed&&!$row['archived']&&($admin||$row['owner_id']===(int)($actor['id']??0))];return $row;
    }
    public static function listGroups(array $actor,bool $isAdmin,array $filters=[]): array {
        foreach(['id','owner_id'] as $field)if(isset($filters[$field])&&!self::integer($filters[$field]))return [];
        $where=[];$args=[];
        if(!$isAdmin){$ids=self::owners($actor);if(!$ids)return [];$where[]='g.owner_id IN ('.implode(',',$ids).')';}
        if(isset($filters['id'])){$where[]='g.id=?';$args[]=(int)$filters['id'];}
        if(!empty($filters['owner_id'])){$where[]='g.owner_id=?';$args[]=(int)$filters['owner_id'];}
        if(($filters['archived']??false)!=='all'){$where[]='g.archived=?';$args[]=(int)in_array($filters['archived']??false,[true,1,'1'],true);}
        if(is_string($filters['search']??null)&&$filters['search']!==''){$where[]='g.name LIKE ?';$args[]='%'.substr($filters['search'],0,128).'%';}
        $valid='l.id IS NOT NULL AND l.admin_enabled=1 AND l.is_activecode=1 AND l.is_mag=0 AND l.is_e2=0 AND a.created_by=cg.owner_id AND l.member_id=cg.owner_id';
        $redeemed='a.status=2 AND a.activated_at IS NOT NULL AND a.activated_at>0 AND a.activated_at<=UNIX_TIMESTAMP() AND l.enabled=1 AND '.$valid;
        $stock='a.status=1 AND a.activated_at IS NULL AND l.exp_date IS NULL AND '.$valid;
        $sql='SELECT g.*,u.username AS owner_name,p.package_name,p.official_duration,p.official_duration_in,p.trial_duration,p.trial_duration_in,COALESCE(s.total_count,0) total_count,COALESCE(s.stock_count,0) stock_count,COALESCE(s.active_count,0) active_count,COALESCE(s.disabled_count,0) disabled_count,COALESCE(s.expired_count,0) expired_count FROM activation_code_groups g LEFT JOIN users u ON u.id=g.owner_id LEFT JOIN users_packages p ON p.id=g.package_id LEFT JOIN (SELECT a.group_id,COUNT(*) total_count,SUM('.$stock.') stock_count,SUM('.$redeemed.' AND (l.exp_date IS NULL OR l.exp_date>UNIX_TIMESTAMP())) active_count,SUM(CASE WHEN ('.$stock.') OR ('.$redeemed.') THEN 0 ELSE 1 END) disabled_count,SUM('.$redeemed.' AND l.exp_date IS NOT NULL AND l.exp_date<=UNIX_TIMESTAMP()) expired_count FROM activation_codes a LEFT JOIN `lines` l ON l.id=a.subscriber_id LEFT JOIN activation_code_groups cg ON cg.id=a.group_id WHERE a.group_id IS NOT NULL GROUP BY a.group_id) s ON s.group_id=g.id'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY g.id DESC LIMIT 1000';
        return array_map(static fn(array $row):array=>self::dto($row,$actor,$isAdmin),self::db()->fetchAll($sql,...$args)?:[]);
    }
    public static function getGroup(int $id,array $actor,bool $isAdmin): ?array {if($id<1)return null;return self::listGroups($actor,$isAdmin,['id'=>$id,'archived'=>'all'])[0]??null;}
    private static function package(int $id,array $actor,bool $admin): ?array {
        $package=self::db()->fetchOne('SELECT * FROM users_packages WHERE id=? LIMIT 1',$id);
        if(!$package)return null;
        if(!$admin&&(empty($package['is_line'])||!in_array((int)($actor['member_group_id']??0),array_map('intval',json_decode((string)($package['groups']??'[]'),true)?:[]),true)))return null;
        return $package;
    }
    private static function mutation(callable $action): array {
        $pdo=self::db()->dbh??null;
        if(!$pdo instanceof \PDO||$pdo->inTransaction())return self::result('ERROR','Native group transaction unavailable.');
        try{$pdo->beginTransaction();$result=$action();if(($result['status']??null)!=='SUCCESS'){$pdo->rollBack();return $result;}$pdo->commit();return $result;}
        catch(\Throwable $error){if($pdo->inTransaction())$pdo->rollBack();return self::result('ERROR','Native group change failed.');}
    }
    public static function save(array $data,array $actor,bool $isAdmin): array {
        foreach(['id','owner_id','package_id','code_length'] as $field)if(array_key_exists($field,$data)&&!self::integer($data[$field]))return self::result('ERROR','Invalid group field types.');
        foreach(['name','lookup_type','code_format','family_key'] as $field)if(array_key_exists($field,$data)&&!is_string($data[$field])&&!($field==='family_key'&&$data[$field]===null))return self::result('ERROR','Invalid group field types.');
        $id=(int)($data['id']??0);
        $result=self::mutation(static function()use($data,$actor,$isAdmin,&$id):array{
            $db=self::db();$old=$id?$db->fetchOne('SELECT * FROM activation_code_groups WHERE id=? FOR UPDATE',$id):null;
            if($id&&(!$old||!self::accessible($old,$actor,$isAdmin)))return self::result('ERROR','Group not found or access denied.');
            $owner=(int)($data['owner_id']??$old['owner_id']??$actor['id']??0);
            if(!$isAdmin&&$owner!==(int)($old['owner_id']??$actor['id']??0))return self::result('ERROR','Group owner cannot be reassigned.');
            if($owner<1||!$db->fetchOne('SELECT id FROM users WHERE id=? LIMIT 1',$owner))return self::result('ERROR','Invalid native owner.');
            $name=trim((string)($data['name']??$old['name']??''));$package=(int)($data['package_id']??$old['package_id']??0);$type=(string)($data['lookup_type']??$old['lookup_type']??'code');$family=trim((string)($data['family_key']??$old['family_key']??''));$format=(string)($data['code_format']??$old['code_format']??'alphanumeric');$length=(int)($data['code_length']??$old['code_length']??10);
            if($name===''||strlen($name)>128||preg_match('/[\x00-\x1f\x7f]/',$name)||!in_array($type,['code','mac','serial'],true)||!in_array($format,['numeric','alphanumeric'],true)||$length<6||$length>24||strlen($family)>100||preg_match('/[\x00-\x20\x7f]/',$family))return self::result('ERROR','Invalid group fields.');
            if($type!=='code'&&($family===''||strcasecmp($family,'null')===0))return self::result('ERROR','Hardware groups require an application family token.');
            if(!self::package($package,$actor,$isAdmin))return self::result('ERROR','Invalid or unavailable package.');
            if($old&&$db->fetchOne('SELECT id FROM activation_codes WHERE group_id=? LIMIT 1',$id)&&($owner!==(int)$old['owner_id']||$type!==$old['lookup_type']||$family!==(string)($old['family_key']??'')))return self::result('ERROR','Owner and lookup identity cannot change while the group contains codes.');
            $now=time();
            if($id)$ok=$db->query('UPDATE activation_code_groups SET name=?,owner_id=?,package_id=?,lookup_type=?,family_key=?,code_format=?,code_length=?,updated_at=? WHERE id=?',$name,$owner,$package,$type,$family===''?null:$family,$format,$length,$now,$id);
            else{$ok=$db->query('INSERT INTO activation_code_groups(name,owner_id,package_id,lookup_type,family_key,code_format,code_length,archived,created_at,updated_at) VALUES(?,?,?,?,?,?,?,0,?,?)',$name,$owner,$package,$type,$family===''?null:$family,$format,$length,$now,$now);$id=(int)$db->last_insert_id();}
            return $ok?self::result('SUCCESS','Group saved.'):self::result('ERROR','Unable to save group.');
        });
        if($result['status']==='SUCCESS')$result['group']=self::getGroup($id,$actor,$isAdmin);return $result;
    }
    public static function archive(int $id,array $actor,bool $isAdmin,bool $archived=true): array {
        $result=self::mutation(static function()use($id,$actor,$isAdmin,$archived):array{
            $db=self::db();$row=$db->fetchOne('SELECT * FROM activation_code_groups WHERE id=? FOR UPDATE',$id);
            if(!$row||!self::accessible($row,$actor,$isAdmin))return self::result('ERROR','Group not found or access denied.');
            return $db->query('UPDATE activation_code_groups SET archived=?,updated_at=? WHERE id=?',(int)$archived,time(),$id)?self::result('SUCCESS','Generation availability updated.'):self::result('ERROR','Unable to archive group.');
        });
        if($result['status']==='SUCCESS')$result['group']=self::getGroup($id,$actor,$isAdmin);return $result;
    }
    public static function delete(int $id,array $actor,bool $isAdmin): array {
        return self::mutation(static function()use($id,$actor,$isAdmin):array{
            $db=self::db();$row=$db->fetchOne('SELECT * FROM activation_code_groups WHERE id=? FOR UPDATE',$id);
            if(!$row||!self::accessible($row,$actor,$isAdmin))return self::result('ERROR','Group not found or access denied.');
            if($db->fetchOne('SELECT id FROM activation_codes WHERE group_id=? LIMIT 1',$id))return self::result('ERROR','A group containing codes must be archived instead of deleted.');
            return $db->query('DELETE FROM activation_code_groups WHERE id=?',$id)?self::result('SUCCESS','Empty group deleted.'):self::result('ERROR','Unable to delete group.');
        });
    }
    /** Canonical identity for newly managed native hardware codes, never for imported originals. */
    public static function canonicalIdentity(string $value,string $type): ?string {
        if($type==='mac'){$value=trim($value);if(in_array(strtolower(str_replace(':','',$value)),[str_repeat('0',12),str_repeat('f',12)],true))return null;return preg_match('/^(?:[a-fA-F0-9]{12}|(?:[a-fA-F0-9]{2}:){5}[a-fA-F0-9]{2})$/D',$value)?strtoupper(str_replace(':','',$value)):null;}
        if($type==='serial'){$value=trim($value);if(strcasecmp($value,'null')===0)return null;return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,49}$/D',$value)?strtoupper($value):null;}
        return null;
    }
    /** Internal generation policy, re-read under the native transaction before charging. */
    public static function generationPlan(int $id,array $data,array $actor,bool $isAdmin,bool $lock=false): array {
        if(isset($data['num_codes'])&&!self::integer($data['num_codes'])||isset($data['batch_name'])&&!is_string($data['batch_name']))return self::result('ERROR','Invalid generation field types.');
        $db=self::db();$row=$db->fetchOne('SELECT * FROM activation_code_groups WHERE id=?'.($lock?' FOR UPDATE':''),$id);
        if(!$row||!self::accessible($row,$actor,$isAdmin)||!$isAdmin&&(int)$row['owner_id']!==(int)($actor['id']??0))return self::result('ERROR','Generation is restricted to the group owner.');
        if(!in_array($row['lookup_type'],['code','mac','serial'],true)||$row['lookup_type']!=='code'&&(!is_string($row['family_key'])||$row['family_key']===''))return self::result('ERROR','Invalid native group identity.');
        if((int)$row['archived']!==0)return self::result('ERROR','Archived groups cannot generate codes.');
        if(!self::package((int)$row['package_id'],$actor,$isAdmin))return self::result('ERROR','Invalid or unavailable group package.');
        $identities=[];$quantity=max(1,min(500,(int)($data['num_codes']??1)));
        if($row['lookup_type']!=='code'){
            $values=$data['identities']??[];if(is_string($values))$values=preg_split('/\r\n|\r|\n/',$values);if(!is_array($values)||!array_is_list($values))return self::result('ERROR','Provide hardware identities.');
            foreach($values as $value){if(!is_string($value))return self::result('ERROR','Invalid hardware identity.');if(trim($value)==='')continue;$canonical=self::canonicalIdentity($value,$row['lookup_type']);if($canonical===null||isset($identities[$canonical]))return self::result('ERROR','Invalid or duplicate hardware identity.');if($db->fetchOne('SELECT id FROM activation_codes WHERE activation_code=? LIMIT 1',$canonical))return self::result('ERROR','A hardware identity already exists.');$identities[$canonical]=true;}
            $identities=array_map('strval',array_keys($identities));$quantity=count($identities);if($quantity<1||$quantity>500)return self::result('ERROR','Provide between one and 500 distinct identities.');
        }
        $batch=isset($data['batch_name'])?(string)$data['batch_name']:('GROUP-'.$id);if(strlen($batch)>100||preg_match('/[\x00-\x1f\x7f]/',$batch))return self::result('ERROR','Invalid batch label.');
        $settings=['num_codes'=>$quantity,'package_id'=>(int)$row['package_id'],'created_by'=>(int)$row['owner_id'],'code_format'=>$row['code_format'],'code_length'=>(int)$row['code_length'],'batch_name'=>$batch];
        return self::result('SUCCESS','Generation plan verified.',['group'=>$row,'settings'=>$settings,'identities'=>$identities]);
    }
    public static function generate(int $id,array $data,array $actor,bool $isAdmin): array {$data['group_id']=$id;return ActiveCodeService::generateCodes($data,$actor,$isAdmin);}
}
