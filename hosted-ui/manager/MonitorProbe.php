<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once dirname(__DIR__).'/full/Transport.php';

/** Exactly three read-only MAIN calls, plus a HEAD to the configured GUI origin. */
final class MonitorProbe {
    private static function serviceResult(mixed $reply): mixed {
        if(!is_array($reply)||!array_key_exists('result',$reply)||!is_array($reply['out']??null))throw new \RuntimeException('MONITOR_SERVICE_RESPONSE');
        return $reply['result'];
    }
    public static function gui(array $panel,array $config): array {
        if($panel['origin']!==$config['origin']||$panel['base_path']!=='/'.$panel['id'])return ['status'=>'error','reason'=>'configuration'];
        $start=microtime(true);$curl=curl_init($panel['origin'].$panel['base_path'].'/control');curl_setopt_array($curl,[CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>3,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'']);if(!empty($config['monitor_ui_ca']))curl_setopt($curl,CURLOPT_CAINFO,$config['monitor_ui_ca']);curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$error=curl_errno($curl);curl_close($curl);
        return ['status'=>$code===200&&$error===0?'online':'error','reason'=>in_array($error,[CURLE_SSL_CACERT,CURLE_SSL_PEER_CERTIFICATE,CURLE_SSL_CACERT_BADFILE,CURLE_SSL_CONNECT_ERROR],true)?'tls':($error===CURLE_OPERATION_TIMEDOUT?'timeout':($error!==0?'transport':($code===200?null:'http'))),'latency_ms'=>(int)round((microtime(true)-$start)*1000)];
    }
    public static function main(?array $binding,string $peer,string $caFile,int $timeout): array {
        if(!$binding)return ['main'=>['status'=>'not_paired','reason'=>null],'backup'=>['state'=>'unknown']];
        $transport=new \Horus\Ui\Frontend\Transport($binding+['ca_file'=>is_file($caFile)?$caFile:null],$peer,bin2hex(random_bytes(32)),static fn()=>['code_id'=>$binding['main_code_id']],['connect_seconds'=>min(3,$timeout),'read_seconds'=>$timeout,'frame_bytes'=>65536]);$start=microtime(true);
        try{
            $health=$transport->call('health');if(!is_array($health)||($health['role']??'')!=='main-data-worker'||($health['databases_local']??false)!==true)throw new \RuntimeException('MONITOR_BACKEND');
            $out=['main'=>['status'=>'online','reason'=>null,'latency_ms'=>(int)round((microtime(true)-$start)*1000)],'health'=>['php'=>$health['php']??null],'backup'=>['state'=>'unknown']];$disk=$health['volumes']['panel']??[];
            if(is_numeric($disk['total']??null)&&is_numeric($disk['free']??null)&&$disk['total']>0&&$disk['free']>=0&&$disk['free']<=$disk['total'])$out['health']['disk_free_percent']=round(100*$disk['free']/$disk['total'],1);
            try{
                $latest=self::serviceResult($transport->call('service.call',['class'=>'XcVm\\Core\\Backup\\BackupService','method'=>'newestBackup','args'=>[]]));
                $status=self::serviceResult($transport->call('service.call',['class'=>'XcVm\\Core\\Backup\\BackupIntegrity','method'=>'status','args'=>[]]));
                $state=is_array($status)&&in_array($status['state']??'', ['success','failed','partial','running'],true)?$status['state']:($latest===null?'none':(is_array($latest)&&isset($latest['timestamp'])?'success':'unknown'));
                if(($status['state']??'')==='restore_failed')$state='failed';
                $out['backup']=['state'=>$state,'timestamp'=>is_array($latest)&&is_int($latest['timestamp']??null)?$latest['timestamp']:null,'last_run_at'=>is_array($status)&&is_int($status['time']??null)?$status['time']:null];
            }catch(\Throwable){/* An older MAIN can be healthy while backup metadata is unavailable. */}
            return $out;
        }catch(\Throwable $e){$reason=match($e->getMessage()){'MAIN_TLS_LINK_UNAVAILABLE'=>'tls','MAIN_RUNTIME_TIMEOUT'=>'timeout','MAIN_RUNTIME_LINK_DENIED','RUNTIME_GRANT_REVOKED','MAIN_GUI_ACCESS_CODE_UNAVAILABLE'=>'denied','MONITOR_BACKEND','MAIN_BACKEND_DATA_UNAVAILABLE'=>'backend',default=>'protocol'};return ['main'=>['status'=>'error','reason'=>$reason]];}
        finally{$transport->close();}
    }
}
