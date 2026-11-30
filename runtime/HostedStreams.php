<?php
declare(strict_types=1);

use XcVm\Core\Auth\Authorization;
use XcVm\Core\Auth\AuthRepository;
use XcVm\Core\Cluster\ViewerKey;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Http\ApiClient;
use XcVm\Domain\Cluster\NodeRegistry;
use XcVm\Domain\Server\ServerRepository;
use XcVm\Domain\Stream\AdminPreview;
use XcVm\Domain\Stream\IptvOrgCatalog;
use XcVm\Domain\Stream\StreamService;
use XcVm\Domain\Stream\StreamRepository;

/** Typed adapter to the existing MAIN domain services. Never an arbitrary API/SQL relay. */
final class HorusHostedStreams {
    private PDO $pdo;
    public const FIELDS=['stream_display_name','stream_icon','stream_source','category_id','bouquets','servers','on_demand','transcode_profile_id','custom_map','custom_ffmpeg','read_native','force_ffmpeg','direct_source','direct_proxy','stream_all','gen_timestamps','fps_restart','allow_record','rtmp_output','user_agent','http_proxy','cookie','headers','skip_ffprobe','force_input_acodec','max_height','epg_id','channel_id','epg_lang','epg_offset','delay_minutes','tv_archive_duration','tv_archive_server_id','restart_on_edit','days_to_restart','time_to_restart','notes','custom_sid','fps_threshold','probesize_ondemand','vframes_server_id','capture_server_id','llod','adaptive_link','title_sync','external_push'];
    private const BOOLEANS=['fps_restart','gen_timestamps','allow_record','rtmp_output','stream_all','direct_source','direct_proxy','read_native','force_ffmpeg','skip_ffprobe','restart_on_edit'];
    private const OPTIONS=[1=>'user_agent',2=>'http_proxy',17=>'cookie',19=>'headers',21=>'skip_ffprobe',20=>'force_input_acodec',22=>'max_height'];
    public function __construct(private array $grant) {
        global $db,$rUserInfo,$rPermissions,$rSettings,$rServers;
        $this->pdo=XC_VM::db_connect();
        $rUserInfo=$this->one('SELECT * FROM users WHERE id=?',[(int)$grant['actor_id']]);
        $rPermissions=$rUserInfo?AuthRepository::getPermissions((int)$rUserInfo['member_group_id']):[];
        $rPermissions['advanced']=json_decode((string)($rPermissions['allowed_pages']??''),true)?:[];
        if (!$rUserInfo || (int)$rUserInfo['status']!==1 || empty($rPermissions['is_admin'])) throw new HorusConnectError(403,'ACTOR_DISABLED');
        $rSettings=SettingsManager::getAll();$rServers=ServerRepository::getAll();
    }
    public function authorize(string $op,array $p): void {
        HorusConnectProtocol::authorize($this->grant,$op);
        $permission=match($op) {
            'streams.list','streams.options','session.status'=>'streams',
            'streams.detail','streams.control'=>'edit_stream',
            'streams.save'=>empty($p['id'])?'add_stream':'edit_stream',
            'streams.delete'=>'delete_stream','streams.preview'=>'player',
            'import.review','import.apply'=>'import_streams',default=>null
        };
        if ($permission && !Authorization::check('adv',$permission)) throw new HorusConnectError(403,'PERMISSION_DENIED');
        if (!$permission && !Authorization::check('adv','add_stream') && !Authorization::check('adv','edit_stream')) throw new HorusConnectError(403,'PERMISSION_DENIED');
        if ($op==='import.apply' && !Authorization::check('adv','add_stream')) throw new HorusConnectError(403,'PERMISSION_DENIED');
    }
    public function dispatch(string $op,array $p): array {
        return match($op) {
            'session.status'=>$this->identity(), 'streams.options'=>$this->options(),
            'streams.list'=>$this->listing($p),'streams.detail'=>$this->detail(self::id($p)),
            'streams.save'=>$this->save($p),'streams.control'=>$this->control($p),
            'streams.delete'=>$this->delete($p),'streams.preview'=>$this->preview(self::id($p)),
            'sources.probe'=>$this->probe($p),
            'catalog.status'=>IptvOrgCatalog::app()->status(),
            'catalog.search'=>IptvOrgCatalog::app()->search(self::string($p,'q',160),self::string($p,'country',2),max(1,min(1000,(int)($p['page']??1)))),
            'catalog.channel'=>IptvOrgCatalog::app()->channel(self::string($p,'channel_id',160)),
            'catalog.refresh'=>IptvOrgCatalog::app()->queueRefresh(false),
            'import.review'=>$this->review($p),'import.apply'=>$this->import($p),
            default=>throw new HorusConnectError(400,'INVALID_OPERATION')
        };
    }
    private function identity(): array {
        global $rUserInfo;
        $capabilities=[];
        foreach(HorusConnectProtocol::OPERATIONS as $op) try {$this->authorize($op,[]);$capabilities[]=$op;} catch(HorusConnectError) {}
        if(!in_array('streams.save',$capabilities,true)&&in_array('streams.save',$this->grant['operations'],true)&&Authorization::check('adv','edit_stream'))$capabilities[]='streams.save';
        $permissions=[];foreach(['add_stream','edit_stream','delete_stream'] as $permission)$permissions[$permission]=Authorization::check('adv',$permission);
        return ['name'=>$rUserInfo['username'],'instance'=>$this->grant['label']??'Horus MAIN','capabilities'=>$capabilities,'permissions'=>$permissions,'full_admin'=>Authorization::isFullAdmin()];
    }
    private function rows(string $sql,array $args=[]): array {$s=$this->pdo->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $args=[]): ?array {return $this->rows($sql,$args)[0]??null;}
    private static function id(array $p): int {$id=filter_var($p['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new HorusConnectError(400,'INVALID_ID');return $id;}
    private static function string(array $p,string $key,int $max=4096): string {
        $v=$p[$key]??'';if(!is_string($v)||strlen($v)>$max||str_contains($v,"\0"))throw new HorusConnectError(400,'INVALID_FIELD_'.strtoupper($key));return $v;
    }
    private static function ids(mixed $v,int $max=200): array {
        if(!is_array($v)||!array_is_list($v)||count($v)>$max)throw new HorusConnectError(400,'INVALID_ID_LIST');
        foreach($v as $id) if(!is_int($id)||$id<1)throw new HorusConnectError(400,'INVALID_ID_LIST');
        return array_values(array_unique($v));
    }
    private function stream(int $id): array {$r=$this->one('SELECT * FROM streams WHERE id=? AND type=1',[$id]);if(!$r)throw new HorusConnectError(404,'STREAM_NOT_FOUND');return $r;}
    private function serverRows(int $id): array {return $this->rows('SELECT server_id,parent_id,on_demand,pid,monitor_pid,stream_status,to_analyze FROM streams_servers WHERE stream_id=?',[$id]);}
    private function options(): array {
        $servers=[];foreach(ServerRepository::getAll() as $id=>$s) if((int)$s['server_type']===0)$servers[]=['id'=>(int)$id,'name'=>$s['server_name'],'online'=>(bool)$s['server_online'],'enabled'=>(bool)$s['enabled']];
        return ['servers'=>$servers,'categories'=>$this->rows("SELECT id,category_name AS name FROM streams_categories WHERE category_type='live' ORDER BY cat_order,id"),'bouquets'=>$this->rows('SELECT id,bouquet_name AS name FROM bouquets ORDER BY id'),'profiles'=>$this->rows('SELECT profile_id AS id,profile_name AS name FROM profiles ORDER BY profile_id'),'epg'=>$this->rows('SELECT id,epg_name AS name FROM epg ORDER BY id')];
    }
    private function listing(array $p): array {
        $limit=max(10,min(100,(int)($p['limit']??25)));$page=max(1,min(100000,(int)($p['page']??1)));$args=[];$where=['s.type=1'];
        $q=trim(self::string($p,'q',160));if($q!==''){$where[]='(s.stream_display_name LIKE ? OR s.id=?)';$args[]='%'.$q.'%';$args[]=(int)$q;}
        if(!empty($p['server_id'])){$where[]='EXISTS(SELECT 1 FROM streams_servers z WHERE z.stream_id=s.id AND z.server_id=?)';$args[]=(int)$p['server_id'];}
        $status=$p['status']??'';
        if($status==='running')$where[]='EXISTS(SELECT 1 FROM streams_servers z WHERE z.stream_id=s.id AND z.pid>0 AND z.stream_status=0)';
        elseif($status==='stopped')$where[]='NOT EXISTS(SELECT 1 FROM streams_servers z WHERE z.stream_id=s.id AND z.pid>0)';
        elseif($status!=='')throw new HorusConnectError(400,'INVALID_STATUS');
        $filter=implode(' AND ',$where);$total=(int)$this->one('SELECT COUNT(*) AS n FROM streams s WHERE '.$filter,$args)['n'];
        $page=min($page,max(1,(int)ceil($total/$limit)));$offset=($page-1)*$limit;
        $items=$this->rows("SELECT s.id,s.stream_display_name,s.category_id FROM streams s WHERE $filter ORDER BY s.id DESC LIMIT $limit OFFSET $offset",$args);
        // One bounded assignment query per page, rather than a query for each stream.
        $assigned=[];if($items){$ids=array_map('intval',array_column($items,'id'));foreach($this->rows('SELECT stream_id,server_id,pid,monitor_pid,stream_status,to_analyze,on_demand FROM streams_servers WHERE stream_id IN ('.implode(',',$ids).')') as $row)$assigned[(int)$row['stream_id']][]=$row;}
        foreach($items as &$item){$item['id']=(int)$item['id'];$item['servers']=$assigned[$item['id']]??[];}
        return ['items'=>$items,'total'=>$total,'page'=>$page,'limit'=>$limit];
    }
    private function detail(int $id): array {
        $raw=$this->stream($id);$out=array_intersect_key($raw,array_flip(self::FIELDS));
        foreach(['stream_source','category_id'] as $key)$out[$key]=json_decode((string)$raw[$key],true)?:[];
        $out['adaptive_link']=json_decode((string)($raw['adaptive_link']??''),true)?:[];
        $out['servers']=array_map(fn($r)=>['id'=>(int)$r['server_id'],'parent'=>(int)($r['parent_id']??0)],$this->serverRows($id));
        $out['on_demand']=array_map(fn($r)=>(int)$r['server_id'],array_values(array_filter($this->serverRows($id),fn($r)=>!empty($r['on_demand']))));
        $out['bouquets']=[];foreach($this->rows('SELECT id,bouquet_channels FROM bouquets') as $b)if(in_array($id,array_map('intval',json_decode((string)$b['bouquet_channels'],true)?:[]),true))$out['bouquets'][]=(int)$b['id'];
        foreach(self::OPTIONS as $n=>$field)$out[$field]='';
        foreach($this->rows('SELECT argument_id,value FROM streams_options WHERE stream_id=?',[$id]) as $row)if(isset(self::OPTIONS[$row['argument_id']]))$out[self::OPTIONS[$row['argument_id']]]=$row['value'];
        $auto=json_decode((string)($raw['auto_restart']??''),true)?:[];$out['days_to_restart']=$auto['days']??[];$out['time_to_restart']=$auto['at']??'';
        $out['id']=$id;return $out;
    }
    private function save(array $p): array {
        $id=empty($p['id'])?null:self::id($p);$fields=$p['fields']??null;
        if(!is_array($fields)||array_diff(array_keys($fields),self::FIELDS))throw new HorusConnectError(400,'INVALID_FIELDS');
        $old=$id?$this->detail($id):[];$data=array_replace($old,$fields);unset($data['id']);
        $name=trim(self::string($data,'stream_display_name',256));if($name==='')throw new HorusConnectError(400,'NAME_REQUIRED');$data['stream_display_name']=$name;
        $sources=$data['stream_source']??[];
        if(!is_array($sources)||!array_is_list($sources)||!count($sources)||count($sources)>20)throw new HorusConnectError(400,'SOURCE_REQUIRED');
        foreach($sources as $url)if(!is_string($url)||strlen($url)>4096||preg_match('/[\x00-\x20\x7f]/',$url)||!preg_match('~^(https?|rtmp|rtsp|rtp|udp|srt)://~i',$url))throw new HorusConnectError(400,'INVALID_SOURCE');
        $data['category_id']=self::ids($data['category_id']??[]);$data['bouquets']=self::ids($data['bouquets']??[]);
        $options=$this->options();foreach(['category_id'=>'categories','bouquets'=>'bouquets'] as $field=>$list)if(array_diff($data[$field],array_map('intval',array_column($options[$list],'id'))))throw new HorusConnectError(400,'UNKNOWN_SELECTION');
        $serverMap=[];foreach(ServerRepository::getAll() as $sid=>$server)if((int)$server['server_type']===0)$serverMap[(int)$sid]=$server;
        $tree=[];$parents=[];$servers=$data['servers']??[];
        if(!is_array($servers)||count($servers)>100)throw new HorusConnectError(400,'INVALID_SERVERS');
        foreach($servers as $server){if(!is_array($server))throw new HorusConnectError(400,'INVALID_SERVERS');$sid=self::id($server);$parent=(int)($server['parent']??0);if(!isset($serverMap[$sid])||isset($parents[$sid])||$sid===$parent||$parent<0)throw new HorusConnectError(400,'INVALID_SERVERS');$parents[$sid]=$parent;$tree[]=['id'=>(string)$sid,'parent'=>$parent?(string)$parent:'source'];}
        foreach($parents as $sid=>$parent){$seen=[$sid];while($parent){if(!array_key_exists($parent,$parents)||in_array($parent,$seen,true))throw new HorusConnectError(400,'INVALID_SERVER_TREE');$seen[]=$parent;$parent=$parents[$parent];}}
        $data['on_demand']=self::ids($data['on_demand']??[]);if(array_diff($data['on_demand'],array_keys($parents)))throw new HorusConnectError(400,'INVALID_ON_DEMAND');
        $data['server_tree_data']=HorusConnectProtocol::json($tree);unset($data['servers']);
        foreach(['transcode_profile_id','epg_id','epg_offset','delay_minutes','tv_archive_duration','tv_archive_server_id','max_height','fps_threshold','probesize_ondemand','vframes_server_id','capture_server_id','llod'] as $field)if(isset($data[$field])&&$data[$field]!==''){
            $n=filter_var($data[$field],FILTER_VALIDATE_INT);$maximum=$field==='probesize_ondemand'?100000000:($field==='llod'?2:100000);
            if($n===false||$n>$maximum||$n<($field==='epg_offset'?-168:0))throw new HorusConnectError(400,'INVALID_FIELD_'.strtoupper($field));$data[$field]=$n;
        }
        foreach(['channel_id'=>256,'epg_lang'=>32,'notes'=>8192,'custom_sid'=>150,'title_sync'=>64,'external_push'=>16384] as $field=>$max)if(isset($data[$field]))$data[$field]=self::string($data,$field,$max);
        if(!empty($data['title_sync'])&&!preg_match('/^[1-9][0-9]*_[1-9][0-9]*$/D',$data['title_sync']))throw new HorusConnectError(400,'INVALID_TITLE_SYNC');
        if(!empty($data['external_push'])){
            $push=json_decode($data['external_push'],true);if(!is_array($push)||count($push)>100)throw new HorusConnectError(400,'INVALID_EXTERNAL_PUSH');
            foreach($push as $pushSid=>$urls){if(!isset($serverMap[(int)$pushSid])||!is_array($urls)||count($urls)>20)throw new HorusConnectError(400,'INVALID_EXTERNAL_PUSH');foreach($urls as $url)if(!is_string($url)||strlen($url)>4096||!preg_match('~^rtmps?://[^\s]+$~iD',$url))throw new HorusConnectError(400,'INVALID_EXTERNAL_PUSH');}
        }
        foreach(self::BOOLEANS as $field)if(isset($data[$field])&&!in_array($data[$field],[0,1,'0','1',true,false,''],true))throw new HorusConnectError(400,'INVALID_BOOLEAN');
        if(isset($data['days_to_restart'])){
            if(!is_array($data['days_to_restart'])||count($data['days_to_restart'])>7)throw new HorusConnectError(400,'INVALID_RESTART_DAYS');
            foreach($data['days_to_restart'] as $day)if(!in_array($day,['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'],true))throw new HorusConnectError(400,'INVALID_RESTART_DAYS');
            $data['time_to_restart']=self::string($data,'time_to_restart',5);
            if($data['days_to_restart']&&!preg_match('/^(?:2[0-3]|[01][0-9]):[0-5][0-9]$/D',$data['time_to_restart']))throw new HorusConnectError(400,'INVALID_RESTART_TIME');
        }
        foreach(self::BOOLEANS as $field){if(empty($data[$field]))unset($data[$field]);else $data[$field]=1;}
        foreach(['user_agent'=>1024,'http_proxy'=>2048,'cookie'=>4096,'headers'=>8192,'custom_map'=>2048,'custom_ffmpeg'=>8192,'stream_icon'=>2048,'force_input_acodec'=>64] as $field=>$max)$data[$field]=self::string($data,$field,$max);
        if(preg_match('/[\r\n]/',$data['user_agent']))throw new HorusConnectError(400,'INVALID_USER_AGENT');
        // Preserve values the legacy service derives from separate form inputs.
        $data['adaptive_link']=self::ids($data['adaptive_link']??[]);
        if($id)$data['edit']=$id;
        $result=StreamService::process($data);
        if(($result['status']??null)!==STATUS_SUCCESS)throw new HorusConnectError(422,'STREAM_SAVE_REJECTED');
        return ['id'=>(int)$result['data']['insert_id']];
    }
    private function control(array $p): array {
        $ids=self::ids($p['ids']??[],100);if(!$ids||!in_array($p['action']??'', ['start','stop','restart'],true))throw new HorusConnectError(400,'INVALID_CONTROL');
        foreach($ids as $id)$this->stream($id);
        $data=['action'=>'stream','sub'=>$p['action']==='stop'?'stop':'start','stream_ids'=>$ids];
        if(!empty($p['server_id'])){$sid=(int)$p['server_id'];foreach($ids as $id)if(!in_array($sid,array_map('intval',array_column($this->serverRows($id),'server_id')),true))throw new HorusConnectError(400,'SERVER_NOT_ASSIGNED');$data['servers']=[$sid];}
        $result=json_decode((string)ApiClient::request($data,10),true);
        if(!is_array($result)||empty($result['result']))throw new HorusConnectError(502,'STREAM_CONTROL_FAILED');
        return ['accepted'=>true,'message'=>'Awaiting stream state confirmation'];
    }
    private function delete(array $p): array {$id=self::id($p);$this->stream($id);if(($p['confirm']??null)!==$id)throw new HorusConnectError(400,'DELETE_CONFIRMATION_REQUIRED');if(!StreamRepository::deleteStream($id,-1,false)||$this->one('SELECT id FROM streams WHERE id=?',[$id]))throw new HorusConnectError(502,'STREAM_DELETE_FAILED');return ['deleted'=>$id];}
    private function preview(int $id): array {
        $stream=$this->stream($id);$servers=ServerRepository::getAll();$selected=AdminPreview::select($stream,$this->serverRows($id),$servers,'live','https');
        $out=['state'=>$selected['state'],'name'=>$stream['stream_display_name'],'stream_id'=>$id];if($selected['state']!=='ready')return $out;
        $sid=$selected['server_id'];if(!empty($servers[$sid]['serve_only'])){ $node=NodeRegistry::byServer($sid);if(!in_array('native_admin_preview',explode(',',(string)($node['features']??'')),true))return array_replace($out,['state'=>'agent_update_required']);}
        $token=['session_id'=>'hosted-'.$this->grant['key_id'],'expires'=>time()+900,'stream_id'=>$id,'ip'=>$this->grant['client_ip']];
        $opaque=ViewerKey::mint(HorusConnectProtocol::json($token),$servers,$sid,SettingsManager::getAll());
        return $out+['url'=>$selected['route']['base'].'admin/live?'.http_build_query(['uitoken'=>$opaque,'extension'=>'m3u8']),'mime'=>'application/x-mpegURL','proxied'=>$selected['route']['proxied']];
    }
    private function probe(array $p): array {
        $sid=(int)($p['server_id']??0);$s=ServerRepository::getAll()[$sid]??null;if(!$s||empty($s['enabled'])||empty($s['server_online'])||(int)$s['server_type']!==0)throw new HorusConnectError(400,'SELECT_ONLINE_SERVER');
        $url=self::string($p,'url');if(!preg_match('~^https?://[^\s]+$~iD',$url))throw new HorusConnectError(400,'INVALID_SOURCE');
        $ua=self::string($p,'user_agent',1024);if(preg_match('/[\r\n]/',$ua))throw new HorusConnectError(400,'INVALID_HEADERS');
        $proxy=self::string($p,'http_proxy',2048);$cookie=self::string($p,'cookie',4096);$headers=self::string($p,'headers',8192);
        $result=ServerRepository::probeSource($sid,$url,$ua?:null,$proxy?:null,$cookie?:null,$headers?:null);$media=[];
        foreach($result['data']['streams']??[] as $row)$media[]=array_intersect_key($row,array_flip(['codec_type','codec_name','width','height','sample_rate']));
        if(!$media)throw new HorusConnectError(422,'PROBE_NO_MEDIA');return ['media'=>$media,'checked_at'=>time()];
    }
    private function review(array $p): array {
        $text=self::string($p,'text',524288);$entries=StreamService::parseM3U($text,false);if(count($entries)>200)throw new HorusConnectError(400,'IMPORT_MAX_200');$rows=[];
        foreach($entries as $entry){$tag=$entry->getExtTags()[0]??null;$rows[]=['name'=>$tag instanceof \M3uParser\Tag\ExtInf?$tag->getTitle():basename($entry->getPath()),'url'=>$entry->getPath()];}
        return ['items'=>$rows,'count'=>count($rows)];
    }
    private function import(array $p): array {
        $items=$p['items']??null;if(!is_array($items)||!array_is_list($items)||!count($items)||count($items)>200)throw new HorusConnectError(400,'IMPORT_MAX_200');
        $fields=$p['fields']??[];if(!is_array($fields))throw new HorusConnectError(400,'INVALID_FIELDS');
        // Add-only import. No channel matching, overwriting, source fallback or automatic start.
        unset($fields['restart_on_edit']);$results=[];
        foreach($items as $index=>$item){try{if(!is_array($item))throw new HorusConnectError(400,'INVALID_IMPORT_ROW');$row=$this->save(['fields'=>array_replace($fields,['stream_display_name'=>self::string($item,'name',256),'stream_source'=>[self::string($item,'url')]])]);$results[]=['row'=>$index,'ok'=>true,'id'=>$row['id']];}catch(HorusConnectError $e){$results[]=['row'=>$index,'ok'=>false,'error'=>$e->getMessage()];}}
        return ['items'=>$results];
    }
}
