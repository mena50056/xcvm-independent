<?php
declare(strict_types=1);
namespace XcVm\Domain\Activation;

use XcVm\Core\Util\AtomicFile;
use XcVm\Domain\Server\ProxyKey;

/** MAIN-owned policy and independent grants; no subscriber or source records are changed. */
final class ActivationProfiles {
    public function __construct(private ?\PDO $db,private string $directory) {}
    public static function app(): self {
        $db=\XcVm\Infrastructure\Database\DatabaseFactory::get();$db->query('SELECT 1');
        return new self($db->dbh,CONFIG_PATH.'horus_activation');
    }
    private static function fail(string $code): never {throw new \RuntimeException($code);}
    private function read(): array {
        $file=$this->directory.'/registry.json';if(!is_file($file))return ['schema'=>1,'next_id'=>1,'nodes'=>[],'history'=>[]];
        if(is_link($file)||(fileperms($file)&0077)!==0||filesize($file)>4194304)self::fail('PRIVATE_ACTIVATION_REGISTRY_REQUIRED');
        $data=json_decode((string)file_get_contents($file),true,48,JSON_THROW_ON_ERROR);
        if(($data['schema']??0)!==1||!is_array($data['nodes']??null))self::fail('INVALID_ACTIVATION_REGISTRY');
        // Existing registries predate the explicit client listener protocol; they remain HTTPS.
        foreach($data['nodes'] as &$node)foreach($node['routes'] as &$route){if(!array_key_exists('protocol',$route))$route['protocol']='https';if(!in_array($route['protocol'],['http','https'],true))self::fail('INVALID_ACTIVATION_PROTOCOL');}unset($node,$route);
        return $data;
    }
    private function change(callable $callback): mixed {
        if(!is_dir($this->directory)&&!mkdir($this->directory,0700,true))self::fail('ACTIVATION_STORAGE_FAILED');
        if(is_link($this->directory))self::fail('PRIVATE_ACTIVATION_REGISTRY_REQUIRED');
        $lock=fopen($this->directory.'/registry.lock','c');if(!$lock)self::fail('ACTIVATION_STORAGE_FAILED');chmod($this->directory.'/registry.lock',0600);flock($lock,LOCK_EX);
        try{$data=$this->read();$result=$callback($data);$encoded=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);if(strlen($encoded)>4194304)self::fail('ACTIVATION_STORAGE_LIMIT');if(!AtomicFile::write($this->directory.'/registry.json',$encoded,0600,true))self::fail('ACTIVATION_STORAGE_FAILED');return $result;}finally{flock($lock,LOCK_UN);fclose($lock);}
    }
    private function query(string $sql,array $values=[]): \PDOStatement {if(!$this->db)self::fail('MAIN_DATABASE_REQUIRED');$q=$this->db->prepare($sql);$q->execute($values);return $q;}
    public static function host(string $host): string {
        $host=strtolower($host);if(filter_var($host,FILTER_VALIDATE_IP))return inet_ntop(inet_pton($host));
        if(strlen($host)>253||!preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D',$host))self::fail('INVALID_ACTIVATION_HOST');
        foreach(explode('.',$host) as $label)if($label===''||strlen($label)>63||$label[0]==='-'||str_ends_with($label,'-'))self::fail('INVALID_ACTIVATION_HOST');return $host;
    }
    private static function ids(mixed $values): array {if(!is_array($values)||!array_is_list($values)||count($values)>128)self::fail('INVALID_ACTIVATION_SCOPE');$out=[];foreach($values as $id){if(!is_int($id)||$id<1||$id>2147483647||isset($out[$id]))self::fail('INVALID_ACTIVATION_SCOPE');$out[$id]=$id;}return array_values($out);}
    public static function route(array $r): array {
        $allowed=['id','name','host','port','path','protocol','backend','scope','group_ids','context_id','pool_ids','key_ref','enabled','tls_certificate'];if(array_diff(array_keys($r),$allowed))self::fail('INVALID_ACTIVATION_ROUTE_FIELD');
        $id=$r['id']??'';if($id==='')$id=bin2hex(random_bytes(12));if(!is_string($id)||!preg_match('/^[a-f0-9]{24}$/D',$id))self::fail('INVALID_ACTIVATION_ROUTE');
        $name=$r['name']??'';$host=$r['host']??'';$port=$r['port']??8444;$path=$r['path']??'';$protocol=array_key_exists('protocol',$r)?$r['protocol']:'https';$backend=$r['backend']??'';$scope=$r['scope']??'all';$enabled=$r['enabled']??false;
        if(!in_array($protocol,['http','https'],true))self::fail('INVALID_ACTIVATION_PROTOCOL');
        if(!is_string($name)||strlen($name)>100||preg_match('/[\x00-\x1f\x7f]/',$name)||!is_string($host)||!is_int($port)||$port<1||$port>65535||!is_string($path)||strlen($path)>200||!preg_match('~^/[A-Za-z0-9][A-Za-z0-9_./-]*$~D',$path)||str_contains($path,'..')||str_contains($path,'//')||!is_bool($enabled)||!in_array($backend,['native_rest','native_trend_v1','imported_trend_v1'],true)||!in_array($scope,['all','groups'],true))self::fail('INVALID_ACTIVATION_ROUTE');
        if(preg_match('~^/(?:horus_xc|admin|cluster|horus-connect|horus-activation|horus-proxy|xc_fanout[^/]*|live|movie|series|play|auth|vauth|hls|key|config|bin|playlist|status|nginx_status|timeshift|epg|metrics|api/reseller)(?:/|$)~',$path)||in_array($path,['/get.php','/player_api.php','/playlist.php','/xmltv.php','/api/playlist','/enigma2.php'],true))self::fail('RESERVED_ACTIVATION_PATH');
        $groups=self::ids($r['group_ids']??[]);$pools=self::ids($r['pool_ids']??[]);$context=$r['context_id']??null;$key=$r['key_ref']??null;$certificate=$r['tls_certificate']??'auto';
        if(!is_string($certificate)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',$certificate)||$key!==null&&(!is_string($key)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',$key)))self::fail('INVALID_ACTIVATION_KEY_REFERENCE');
        if($backend==='imported_trend_v1') {if(!is_string($context)||!preg_match('/^[A-Za-z0-9_-]{24,96}$/D',$context)||$groups||$scope==='groups'&&!$pools||$scope==='all'&&$pools)self::fail('INVALID_ACTIVATION_SCOPE');$key??='legacy';}
        elseif($context!==null||$pools||$scope==='groups'&&!$groups||$scope==='all'&&$groups)self::fail('INVALID_ACTIVATION_SCOPE');
        if($backend==='native_rest'&&$key!==null)self::fail('REST_HAS_NO_WIRE_KEY');if($backend==='native_trend_v1')$key??='native';
        return ['id'=>$id,'name'=>$name,'host'=>self::host($host),'port'=>$port,'path'=>$path,'protocol'=>$protocol,'backend'=>$backend,'scope'=>$scope,'group_ids'=>$groups,'context_id'=>$context,'pool_ids'=>$pools,'key_ref'=>$key,'enabled'=>$enabled,'tls_certificate'=>$certificate];
    }
    public function list(): array {return array_values($this->read()['nodes']);}
    public function get(int $id): array {$node=$this->read()['nodes'][$id]??null;if(!is_array($node))self::fail('INVALID_ACTIVATION_NODE');return $node;}
    public function history(int $id): array {$this->get($id);return $this->read()['history'][$id]??[];}
    public function diagnose(int $id): array {$n=$this->get($id);return ['id'=>$id,'enabled'=>$n['enabled'],'desired_revision'=>$n['revision'],'applied_revision'=>$n['applied_revision'],'ready'=>$n['ready']&&$n['applied_revision']===$n['revision'],'last_seen_at'=>$n['last_seen_at'],'last_error'=>$n['last_error'],'routes'=>count($n['routes'])];}
    public function save(int $id,array $input,string $baseRevision,array $actor=[]): array {
        if(array_diff(array_keys($input),['name','server_id','server_ip','enabled','routes','limits']))self::fail('INVALID_ACTIVATION_NODE_FIELD');
        return $this->change(function(array &$data)use($id,$input,$baseRevision,$actor):array {
            $old=$id?($data['nodes'][$id]??null):null;if($id&&!is_array($old))self::fail('INVALID_ACTIVATION_NODE');if(($old['revision']??'')!==$baseRevision)self::fail('ACTIVATION_PROFILE_CONFLICT');
            $name=$input['name']??$old['name']??'';$server=$input['server_id']??$old['server_id']??null;$ip=$input['server_ip']??$old['server_ip']??'';$enabled=$input['enabled']??$old['enabled']??false;$routes=$input['routes']??$old['routes']??[];
            if(!is_string($name)||trim($name)===''||strlen($name)>100||preg_match('/[\x00-\x1f\x7f]/',$name)||!is_bool($enabled)||!is_string($ip)||!filter_var($ip,FILTER_VALIDATE_IP)||$server!==null&&(!is_int($server)||$server<1)||!is_array($routes)||!array_is_list($routes)||count($routes)>64)self::fail('INVALID_ACTIVATION_NODE');
            $ip=inet_ntop(inet_pton($ip));$role='activation';$knownAuthorities=[$ip];if($server!==null){$row=$this->query('SELECT * FROM servers WHERE id=? LIMIT 1',[$server])->fetch(\PDO::FETCH_ASSOC);if(!$row||inet_ntop(inet_pton($row['server_ip']))!==$ip)self::fail('INVALID_EXISTING_ACTIVATION_NODE');$role=(int)$row['is_main']===1?'main':((int)$row['server_type']===1?'proxy':'node');foreach(explode(',',(string)($row['domain_name']??'')) as $domain){$parts=parse_url(str_contains($domain,'://')?$domain:'https://'.$domain);if(is_array($parts)&&!empty($parts['host'])){try{$knownAuthorities[]=self::host(trim($parts['host'],'[]'));}catch(\Throwable){}}}if(filter_var($row['private_ip']??'',FILTER_VALIDATE_IP))$knownAuthorities[]=self::host($row['private_ip']);}
            if($old&&($old['server_id']!==$server||$old['server_ip']!==$ip))self::fail('ACTIVATION_NODE_IDENTITY_IMMUTABLE');
            foreach($data['nodes'] as $other)if($other['id']!==$id&&($other['server_ip']===$ip||$server!==null&&$other['server_id']===$server))self::fail('DUPLICATE_ACTIVATION_NODE');
            $normalized=[];$used=[];$listeners=[];foreach($routes as $r){if(!is_array($r))self::fail('INVALID_ACTIVATION_ROUTE');$r=self::route($r);$identity=$r['protocol'].'://'.$r['host'].':'.$r['port'].$r['path'];if(isset($used[$identity])||isset($used[$r['id']]))self::fail('DUPLICATE_ACTIVATION_ROUTE');$used[$identity]=$used[$r['id']]=true;
                if(isset($listeners[$r['port']])&&$listeners[$r['port']]!==$r['protocol'])self::fail('ACTIVATION_LISTENER_PROTOCOL_CONFLICT');$listeners[$r['port']]=$r['protocol'];
                if($role==='main'&&in_array($r['host'],$knownAuthorities,true)&&in_array($r['path'],['/api/active','/api/login','/api/active_codes','/api/active_code','/active_codes.php','/active_code.php'],true)){
                    // Only an explicit cleartext client listener may replace its exact HTTP redirect.
                    $httpPort=(string)($row['http_broadcast_port']??'');
                    if($r['protocol']!=='http'||!ctype_digit($httpPort)||(int)$httpPort<1||$r['port']!==(int)$httpPort)self::fail('DEFAULT_ACTIVATION_ROUTE_RESERVED');
                }
                foreach($r['group_ids'] as $group)if(!$this->query('SELECT id FROM activation_code_groups WHERE id=? LIMIT 1',[$group])->fetchColumn())self::fail('INVALID_ACTIVATION_GROUP');
                if($r['backend']==='imported_trend_v1'&&!$this->query('SELECT context_id FROM horus_master_activation_contexts WHERE context_id=? AND enabled=1 LIMIT 1',[$r['context_id']])->fetchColumn())self::fail('INVALID_IMPORTED_ACTIVATION_CONTEXT');
                if($r['pool_ids']&&$this->db?->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql')foreach($r['pool_ids'] as $pool)if(!$this->query("SELECT c.source_id FROM horus_master_activation_contexts x JOIN horus_master_activation_contracts c ON c.import_scope=x.import_scope AND c.source_namespace=x.source_namespace WHERE x.context_id=? AND JSON_UNQUOTE(JSON_EXTRACT(c.body,'$.raw_pool.id'))=? LIMIT 1",[$r['context_id'],(string)$pool])->fetchColumn())self::fail('INVALID_IMPORTED_ACTIVATION_POOL');
                if($enabled&&$r['enabled']&&$r['backend']!=='native_rest'&&$this->wireKey($r)===null)self::fail('ACTIVATION_WIRE_KEY_REQUIRED');
                $normalized[]=$r;
            }
            if($role!=='main'&&count(array_unique(array_column($normalized,'port')))>8)self::fail('ACTIVATION_LISTENER_LIMIT');
            $limits=$input['limits']??$old['limits']??['max_concurrency'=>16,'requests_per_second'=>20,'burst'=>40,'timeout_seconds'=>20];$ranges=['max_concurrency'=>[1,64],'requests_per_second'=>[1,100],'burst'=>[1,200],'timeout_seconds'=>[1,30]];
            if(!is_array($limits)||array_diff(array_keys($limits),array_keys($ranges)))self::fail('INVALID_ACTIVATION_LIMITS');foreach($ranges as $key=>[$min,$max])if(!is_int($limits[$key]??null)||$limits[$key]<$min||$limits[$key]>$max)self::fail('INVALID_ACTIVATION_LIMITS');
            if(!$id){$id=$data['next_id']++;if($id>2147483647||count($data['nodes'])>=128)self::fail('ACTIVATION_NODE_LIMIT');}
            $node=['id'=>$id,'name'=>trim($name),'server_id'=>$server,'server_ip'=>$ip,'enabled'=>$enabled,'generation'=>$old['generation']??1,'revision'=>bin2hex(random_bytes(32)),'config_version'=>($old['config_version']??0)+1,'install_mode'=>$server===null?'fresh':'existing','target_role'=>$role,'routes'=>$normalized,'limits'=>$limits,'applied_revision'=>$old['applied_revision']??'','ready'=>false,'last_seen_at'=>$old['last_seen_at']??0,'last_error'=>'','updated_at'=>time(),'history_count'=>($old['history_count']??0)+1];
            $data['nodes'][$id]=$node;$data['history'][$id][]= ['at'=>time(),'actor_id'=>(int)($actor['id']??0),'action'=>$old?'save':'create','revision'=>$node['revision'],'enabled'=>$enabled,'route_count'=>count($normalized),'before'=>$old?['name'=>$old['name'],'enabled'=>$old['enabled'],'routes'=>$old['routes'],'limits'=>$old['limits']]:null,'after'=>['name'=>$node['name'],'enabled'=>$enabled,'routes'=>$normalized,'limits'=>$limits]];$data['history'][$id]=array_slice($data['history'][$id],-100);return $node;
        });
    }
    public function acknowledge(int $id,array $report): bool {
        return $this->change(function(array &$data)use($id,$report):bool{$n=$data['nodes'][$id]??null;if(!$n||($report['revision']??$report['applied_revision']??'')!==$n['revision']||($report['config_version']??null)!==$n['config_version']||!is_bool($report['ready']??null)||!is_string($report['error']??'')||strlen($report['error']??'')>100||preg_match('/[^A-Za-z0-9_. -]/',$report['error']??''))return false;$applied=$report['applied_revision']??($report['ready']?$n['revision']:$n['applied_revision']);if(!is_string($applied)||$applied!==''&&!preg_match('/^[a-f0-9]{64}$/D',$applied))return false;$n['applied_revision']=$applied;$n['ready']=$report['ready']&&$applied===$n['revision'];$n['last_error']=$report['error']??'';$n['last_seen_at']=time();$data['nodes'][$id]=$n;return true;});
    }
    public function rotateKey(int $id,array $actor=[]): array {return $this->change(function(array &$data)use($id,$actor):array{if(!isset($data['nodes'][$id]))self::fail('INVALID_ACTIVATION_NODE');$n=&$data['nodes'][$id];$n['generation']++;$n['config_version']++;$n['revision']=bin2hex(random_bytes(32));$n['enabled']=false;$n['ready']=false;$n['applied_revision']='';$n['updated_at']=time();$n['history_count']++;$data['history'][$id][]=['at'=>time(),'actor_id'=>(int)($actor['id']??0),'action'=>'rotate_key','revision'=>$n['revision']];$data['history'][$id]=array_slice($data['history'][$id],-100);return $n;});}
    private function secret(bool $create=false): ?string {
        $path=$this->directory.'/secret';if(!is_file($path)){if(!$create)return null;$this->change(static function(array &$data)use($path):null{if(!is_file($path)&&!AtomicFile::write($path,bin2hex(random_bytes(32)),0600,true))self::fail('ACTIVATION_STORAGE_FAILED');return null;});}
        if(is_link($path)||(fileperms($path)&0077)!==0)self::fail('PRIVATE_ACTIVATION_KEY_REQUIRED');$value=trim((string)file_get_contents($path));return preg_match('/^[a-f0-9]{64}$/D',$value)?hex2bin($value):null;
    }
    public function key(int $id,int $generation): ?string {try{$n=$this->get($id);}catch(\Throwable){return null;}$secret=$this->secret();return $secret!==null&&$n['generation']===$generation?ProxyKey::derive($secret,$id,$generation):null;}
    public function storeKey(string $ref,string $key): void {if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',$ref)||$key===''||strlen($key)>1024||preg_match('/[\x00-\x1f\x7f]/',$key))self::fail('INVALID_ACTIVATION_WIRE_KEY');$this->change(static fn(array &$data):null=>null);if(!is_dir($this->directory.'/keys'))mkdir($this->directory.'/keys',0700);if(!AtomicFile::write($this->directory.'/keys/'.$ref.'.key',$key,0600,true))self::fail('ACTIVATION_STORAGE_FAILED');}
    public function wireKey(array $route): ?string {
        $ref=$route['key_ref'];$path=$this->directory.'/keys/'.$ref.'.key';if(is_file($path)&&!is_link($path)&&(fileperms($path)&0077)===0){$key=(string)file_get_contents($path);return $key!==''&&strlen($key)<=1024?$key:null;}
        if($ref==='legacy'){$c=\XcVm\Domain\Migration\MasterActivationRuntime::configuration();return is_array($c)&&$c['context_id']===$route['context_id']?$c['wire_key']:null;}
        if($ref==='native'&&$this->db){$q=$this->query('SELECT wire_key FROM activation_code_gateway WHERE id=1 AND enabled=1');$key=$q->fetchColumn();return is_string($key)&&$key!==''?$key:null;}return null;
    }
    public function wire(int $id): array {$n=$this->get($id);$routes=[];$ports=['http'=>[],'https'=>[]];foreach($n['routes'] as $r){$ports[$r['protocol']][]=$r['port'];if($n['enabled']&&$r['enabled'])$routes[]=['route_id'=>$r['id'],'host'=>$r['host'],'port'=>$r['port'],'path'=>$r['path'],'protocol'=>$r['protocol'],'tls_certificate'=>$r['tls_certificate'],'revision'=>$n['revision'],'request_body_limit'=>$r['backend']==='native_rest'?16384:32768];}return ['schema'=>1,'node_id'=>$id,'generation'=>$n['generation'],'revision'=>$n['revision'],'config_version'=>$n['config_version'],'enabled'=>$n['enabled'],'install_mode'=>$n['install_mode'],'target_role'=>$n['target_role'],'listen_host'=>'0.0.0.0','http_ports'=>array_values(array_unique($ports['http'])),'https_ports'=>array_values(array_unique($ports['https'])),'tls'=>['mode'=>'provided','cert_file'=>'/opt/horus_activation/tls/server.crt','key_file'=>'/opt/horus_activation/tls/server.key'],'routes'=>$routes,'limits'=>$n['limits']];}
    private function mainOrigin(): string {
        $main=$this->query('SELECT * FROM servers WHERE is_main=1 LIMIT 1')->fetch(\PDO::FETCH_ASSOC);if(!$main)self::fail('MAIN_SERVER_REQUIRED');
        $candidate=trim(explode(',',(string)($main['domain_name']??''))[0]);$parts=$candidate===''?[]:parse_url(str_contains($candidate,'://')?$candidate:'https://'.$candidate);$host=self::host(is_array($parts)&&!empty($parts['host'])?trim($parts['host'],'[]'):$main['server_ip']);$port=(int)($main['https_broadcast_port']??443);if($port<1||$port>65535)self::fail('HTTPS_MAIN_ORIGIN_REQUIRED');return 'https://'.(str_contains($host,':')?'['.$host.']':$host).($port===443?'':':'.$port);
    }
    public function enrollment(int $id,array $connection=[]): array {$n=$this->get($id);$secret=$this->secret(true);if(!$secret)self::fail('ACTIVATION_KEY_UNAVAILABLE');$origin=$connection['main_url']??$this->mainOrigin();$url=parse_url($origin);if(!is_array($url)||($url['scheme']??'')!=='https'||empty($url['host'])||isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment'])||!in_array($url['path']??'',['','/'],true))self::fail('HTTPS_MAIN_ORIGIN_REQUIRED');return ['schema'=>1,'node_id'=>$id,'generation'=>$n['generation'],'key'=>bin2hex(ProxyKey::derive($secret,$id,$n['generation'])),'main_url'=>rtrim($origin,'/'),'main_ca'=>$connection['main_ca']??''];}
    public function match(string $host,int $port,string $path,?int $nodeId=null,?string $protocol='https'): ?array {if($protocol!==null&&!in_array($protocol,['http','https'],true))return null;foreach($this->read()['nodes'] as $n){if($nodeId!==null?$n['id']!==$nodeId:$n['target_role']!=='main')continue;foreach($n['routes'] as $r)if(($protocol===null||$r['protocol']===$protocol)&&$r['host']===$host&&$r['port']===$port&&$r['path']===$path)return ['node'=>$n,'route'=>$r];}return null;}
    public function options(): array {
        $servers=$this->query('SELECT id,server_name,server_ip,is_main,server_type FROM servers ORDER BY is_main DESC,id LIMIT 512')->fetchAll(\PDO::FETCH_ASSOC);$groups=$this->query('SELECT id,name,owner_id FROM activation_code_groups ORDER BY id LIMIT 1000')->fetchAll(\PDO::FETCH_ASSOC);$contexts=[];$pools=[];
        try{$contexts=$this->query('SELECT context_id,source_namespace,import_scope FROM horus_master_activation_contexts WHERE enabled=1 ORDER BY context_id LIMIT 128')->fetchAll(\PDO::FETCH_ASSOC);
            if($this->db?->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql'){
                $rows=$this->query("SELECT x.context_id,JSON_UNQUOTE(JSON_EXTRACT(c.body,'$.raw_pool.id')) pool_id,MAX(JSON_UNQUOTE(JSON_EXTRACT(c.body,'$.raw_pool.name'))) pool_name FROM horus_master_activation_contexts x JOIN horus_master_activation_contracts c ON c.import_scope=x.import_scope AND c.source_namespace=x.source_namespace WHERE x.enabled=1 GROUP BY x.context_id,pool_id LIMIT 1000")->fetchAll(\PDO::FETCH_ASSOC);
                foreach($rows as $p)if(ctype_digit((string)$p['pool_id'])&&(int)$p['pool_id']>0)$pools[]=['context_id'=>$p['context_id'],'id'=>(int)$p['pool_id'],'name'=>is_string($p['pool_name'])&&$p['pool_name']!==''&&$p['pool_name']!=='null'?mb_substr($p['pool_name'],0,100):'Pool #'.$p['pool_id']];
            }
            foreach($contexts as &$c){$c=['id'=>$c['context_id'],'context_id'=>$c['context_id'],'label'=>$c['source_namespace'].' · '.substr($c['context_id'],0,8),'source_namespace'=>$c['source_namespace']];}unset($c);
        }catch(\PDOException){}
        return ['servers'=>array_map(static fn($r)=>['id'=>(int)$r['id'],'name'=>$r['server_name'],'ip'=>$r['server_ip'],'kind'=>(int)$r['is_main']===1?'main':((int)$r['server_type']===1?'proxy':'node')],$servers),'native_groups'=>array_map(static fn($r)=>['id'=>(int)$r['id'],'name'=>$r['name'],'owner_id'=>(int)$r['owner_id']],$groups),'imported_contexts'=>$contexts,'imported_pools'=>$pools];
    }
}
