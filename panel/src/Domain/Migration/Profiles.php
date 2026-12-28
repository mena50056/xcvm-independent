<?php
declare(strict_types=1);
namespace XcVm\Domain\Migration;

/** Explicit business-data capabilities. Infrastructure, keys and activity are never targets. */
final class Profiles {
    public const TABLES=['users_groups','users','streams_categories','epg','profiles','streams_series','streams','streams_episodes','bouquets','users_packages','lines','mag_devices','enigma2_devices','activation_codes','tickets','tickets_replies'];
    public const RELATIONS=[
        'users'=>['member_group_id'=>['users_groups','one'],'owner_id'=>['users','one'],'override_packages'=>['users_packages','keys'],'allowed_bouquets'=>['bouquets','list']],
        'streams_categories'=>['parent_id'=>['streams_categories','one']],
        'streams'=>['category_id'=>['streams_categories','list'],'epg_id'=>['epg','one'],'transcode_profile_id'=>['profiles','one']],
        'streams_series'=>['category_id'=>['streams_categories','list']],
        'streams_episodes'=>['series_id'=>['streams_series','one'],'stream_id'=>['streams','one']],
        'bouquets'=>['bouquet_channels'=>['streams','list'],'bouquet_movies'=>['streams','list'],'bouquet_radios'=>['streams','list'],'bouquet_series'=>['streams_series','list']],
        'users_packages'=>['groups'=>['users_groups','list'],'bouquets'=>['bouquets','list'],'addon_packages'=>['users_packages','list']],
        'lines'=>['member_id'=>['users','one'],'pair_id'=>['lines','one'],'bouquet'=>['bouquets','list'],'package_id'=>['users_packages','one']],
        'mag_devices'=>['user_id'=>['lines','one']], 'enigma2_devices'=>['user_id'=>['lines','one']],
        'activation_codes'=>['subscriber_id'=>['lines','one'],'created_by'=>['users','one'],'package_id'=>['users_packages','one'],'bouquets'=>['bouquets','list']],
        'tickets'=>['member_id'=>['users','one'],'user_id'=>['users','one']], 'tickets_replies'=>['ticket_id'=>['tickets','one'],'user_id'=>['users','one']],
    ];
    public static function detect(array $inventory): string {
        $tables=array_column($inventory,'columns','name');
        foreach(['code_active','code_grand'] as $name)if(isset($tables[$name])&&!array_diff(['id','code','active','user_id','expire_date'],$tables[$name])&&(isset($tables['pools_active'])||isset($tables['pool_grand']))&&(isset($tables['reg_users'])||isset($tables['member_groups'])))return 'xtream_master';
        if(isset($tables['reg_users'])||isset($tables['streaming_servers'])||isset($tables['member_groups']))return 'xtream';
        if(isset($tables['cluster_nodes'])||isset($tables['activation_codes']))return 'horus';if(isset($tables['migrations']))return 'xcvm';if(isset($tables['access_codes'])&&isset($tables['lines']))return 'xui';return 'custom';
    }
    public static function target(string $source,string $profile): ?string {
        if(in_array($profile,['xtream','xtream_master'],true)){$aliases=['reg_users'=>'users','members'=>'users','users'=>'lines','stream_categories'=>'streams_categories','categories'=>'streams_categories','series'=>'streams_series','series_episodes'=>'streams_episodes','member_groups'=>'users_groups','groups'=>'users_groups','packages'=>'users_packages','transcoding_profiles'=>'profiles','epg_sources'=>'epg'];if(isset($aliases[$source]))return $aliases[$source];}
        return in_array($source,self::TABLES,true)?$source:null;
    }
    public static function allowedColumn(string $table,string $column): bool {
        if(!in_array($table,self::TABLES,true))return false;
        if(in_array($column,['api_key','token','access_token','play_token','key_auth','private_key','ssh_password','root_password','custom_ffmpeg','custom_map','transcode_attributes','similar','ip','last_ip','local_ip','public_ip','updated','uuid','plex_uuid','external_push','reseller_dns','ui_prefs','theme','hue'],true))return false;
        return !preg_match('/(?:^|_)(?:pid|nonce|secret|session|token)(?:_|$)|^last_|^now_playing|^time_last_|^keep_alive/',$column);
    }
    public static function automatic(array $inventory,array $schema,string $profile): array {
        if(!in_array($profile,['xtream','xtream_master','xui','xcvm','horus','custom'],true))throw new \RuntimeException('MIGRATION_PROFILE');$out=[];$used=[];
        foreach($inventory as $table){$target=self::target($table['name'],$profile);if(!$target||!isset($schema[$target])||isset($used[$target])||!$table['rows'])continue;$columns=[];
            foreach($schema[$target]['columns'] as $name=>$definition){if(!self::allowedColumn($target,$name))continue;$candidates=[$name];if($name===$schema[$target]['primary'])$candidates=[$name,'id'];$candidates=array_merge($candidates,match($name){'movie_properties'=>['movie_propeties'],'release_date'=>['releasedate'],'is_mag'=>['can_gen_mag'],'is_e2'=>['can_gen_e2'],default=>[]});foreach($candidates as $candidate)if(in_array($candidate,$table['columns'],true)){$columns[$name]=$candidate;break;}}
            if(!isset($columns[$schema[$target]['primary']]))continue;$out[$table['name']]=['target'=>$target,'columns'=>$columns];$used[$target]=true;
        }return $out;
    }
    public static function row(string $target,array $source,array $mapping,string $profile,array|\Closure $streamTypes=[],?\Closure $outputs=null): array {
        $out=[];foreach($mapping as $field=>$column){if(!array_key_exists($column,$source))throw new \RuntimeException('MIGRATION_MAPPING_COLUMN');if(is_array($source[$column]))throw new \RuntimeException('MIGRATION_BINARY_VALUE');$out[$field]=$source[$column];}
        if($profile==='xtream'){
            if(in_array($target,['streams','streams_series'],true)&&isset($out['category_id'])&&!str_starts_with(ltrim((string)$out['category_id']),'['))$out['category_id']=json_encode((int)$out['category_id']>0?[(int)$out['category_id']]:[],JSON_THROW_ON_ERROR);
            if($target==='streams'&&isset($out['target_container'])&&str_starts_with(ltrim((string)$out['target_container']),'[')){$containers=json_decode($out['target_container'],true,8,JSON_THROW_ON_ERROR);$out['target_container']=$containers[0]??null;}
            if($target==='bouquets'&&isset($out['bouquet_channels'])){
                $ids=self::ids($out['bouquet_channels']);$out['bouquet_channels']=$out['bouquet_movies']=$out['bouquet_radios']='[]';$lists=['channels'=>[],'movies'=>[],'radios'=>[]];
                foreach($ids as $id){$type=$streamTypes instanceof \Closure?$streamTypes((string)$id):($streamTypes[(string)$id]??null);$key=match((int)$type){1,3=>'channels',2=>'movies',4=>'radios',default=>null};if($key===null)throw new \RuntimeException('MIGRATION_BOUQUET_STREAM_TYPE');$lists[$key][]=$id;}
                foreach($lists as $key=>$values)$out['bouquet_'.$key]=json_encode($values,JSON_THROW_ON_ERROR);
            }
            if($target==='users_groups'){
                $out['can_view_vod']=!empty($source['reset_stb_data'])?1:($out['can_view_vod']??0);
                // Legacy DECIMAL credits fit this integer field only when no
                // fractional value is lost. Keep strings to avoid overflow.
                if(is_string($out['minimum_trial_credits']??null)&&preg_match('/^(-?)([0-9]+)\.0+$/D',$out['minimum_trial_credits'],$credits)){
                    $digits=ltrim($credits[2],'0')?:'0';$out['minimum_trial_credits']=$digits==='0'?'0':$credits[1].$digits;
                }
            }
            if($target==='users_packages'){$out['is_line']=empty($source['only_mag'])&&empty($source['only_e2'])?1:0;$out['lock_device']=1;$out['check_compatible']=1;if(empty(json_decode((string)($out['output_formats']??'[]'),true)))$out['output_formats']='[1,2,3]';}
            if($target==='lines'){if(isset($source['output']))$out['allowed_outputs']=$source['output'];elseif($outputs){$formats=$outputs((string)($source['id']??''));if($formats)$out['allowed_outputs']=json_encode($formats,JSON_THROW_ON_ERROR);}}
        }
        if($target==='streams'){$out['enable_transcode']=0;$out['auto_restart']='[]';foreach(['tv_archive_pid','vframes_pid','tv_archive_server_id','vframes_server_id','direct_source','direct_proxy','allow_record'] as $field)$out[$field]=0;
            if(isset($out['stream_source'])){$url=trim((string)$out['stream_source']);if($url!==''&&!str_starts_with($url,'['))$out['stream_source']=json_encode([$url],JSON_THROW_ON_ERROR);$sources=json_decode((string)$out['stream_source'],true,16,JSON_THROW_ON_ERROR);if(!is_array($sources)||!array_is_list($sources)||count($sources)>1000||array_filter($sources,static fn($v)=>!is_string($v)))throw new \RuntimeException('MIGRATION_STREAM_SOURCE');}
        }
        if(in_array($target,['lines','users_packages'],true))$out['force_server_id']=0;
        if($target==='tickets'){$out['admin_read']=1;$out['user_read']=1;}
        if(in_array($target,['mag_devices','enigma2_devices'],true)){$out['lock_device']=1;if(isset($out['mac'])){if(!preg_match('/^(?:[a-f0-9]{2}:){5}[a-f0-9]{2}$/i',(string)$out['mac'])){$decoded=base64_decode((string)$out['mac'],true);if($decoded===false||!preg_match('/^(?:[a-f0-9]{2}:){5}[a-f0-9]{2}$/i',$decoded))throw new \RuntimeException('MIGRATION_MAC');$out['mac']=$decoded;}$out['mac']=strtoupper(trim((string)$out['mac']));}}
        return $out;
    }
    public static function ids(mixed $value): array {
        if($value===null||$value==='')return [];$ids=is_string($value)?json_decode($value,true,16,JSON_THROW_ON_ERROR):$value;if(!is_array($ids)||!array_is_list($ids)||count($ids)>100000)throw new \RuntimeException('MIGRATION_REFERENCE_JSON');foreach($ids as $id)if(!is_int($id)&&!is_string($id))throw new \RuntimeException('MIGRATION_REFERENCE_JSON');return $ids;
    }
}
