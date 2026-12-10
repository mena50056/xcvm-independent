<?php
declare(strict_types=1);

/** Bounded, read-only Linux telemetry. Process arguments and service logs are never read. */
final class IndependentServerDiagnostics {
    public const SERVICES = ['web'=>'nginx','database'=>'mariadb','redis'=>'redis-server','management'=>'horus-main-management','monitor'=>'xcvm-independent-monitor','streaming'=>'xcvm-independent-lab','connections'=>'xcvm-independent-signals','fanout'=>'xcvm-independent-fanout','fanout_sync'=>'xcvm-independent-fanout-sync','library'=>'xcvm-catalog-mirror'];
    private string $proc;
    private string $sys;
    private array $options;
    private ?array $previous = null;
    private array $processPrevious = [];
    private array $processes = [];
    private array $services = [];
    private array $filesystems = [];
    private array $mounts = [];
    private ?float $processAt = null;
    private ?float $staticAt = null;
    private ?float $servicesAt = null;
    private ?float $storageAt = null;
    private array $system = [];
    private int $ticks;
    private int $pageSize;
    private ?int $running = null;
    public function __construct(array $options = []) {
        $this->options=$options;$this->proc=rtrim((string)($options['proc_root']??'/proc'),'/');$this->sys=rtrim((string)($options['sys_root']??'/sys'),'/');
        $this->ticks=(int)($options['clock_ticks']??$this->constant('CLK_TCK',100));
        $this->pageSize=(int)($options['page_size']??$this->constant('PAGESIZE',4096));
    }
    private function read(string $path,int $max=1048576): ?string {
        if(!is_file($path)||!is_readable($path))return null;
        $value=@file_get_contents($path,false,null,0,$max+1);return is_string($value)&&strlen($value)<=$max?$value:null;
    }
    private function text(mixed $value,int $max=160): string {
        return mb_substr(preg_replace('/[\x00-\x1f\x7f]/u',' ',(string)$value)??'',0,$max,'UTF-8');
    }
    private function command(array $args,float $limit=.5): ?string {
        if(!function_exists('proc_open'))return null;
        $pipes=[];$process=@proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($process))return null;
        fclose($pipes[0]);stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);$body='';$deadline=microtime(true)+$limit;$ok=false;
        do{$body.=(string)stream_get_contents($pipes[1]);$status=proc_get_status($process);if(!$status['running']){$ok=$status['exitcode']===0;break;}if(strlen($body)>65536)break;usleep(5000);}while(microtime(true)<$deadline);
        if($status['running']??false)proc_terminate($process);
        $body.=(string)stream_get_contents($pipes[1]);fclose($pipes[1]);fclose($pipes[2]);proc_close($process);
        return $ok&&strlen($body)<=65536?$body:null;
    }
    private function constant(string $key,int $fallback): int {
        $result=$this->command(['/usr/bin/getconf',$key]);return $result!==null&&preg_match('/^[0-9]+\s*$/D',$result)&&(int)$result>0?(int)$result:$fallback;
    }
    private function cpu(): array {
        $out=[];$this->running=null;foreach(explode("\n",$this->read($this->proc.'/stat')??'') as $line){$p=preg_split('/\s+/',trim($line));if(preg_match('/^cpu[0-9]*$/D',$p[0]??'')&&count($p)>=9)$out[$p[0]]=array_map('intval',array_slice($p,1,8));elseif(($p[0]??'')==='procs_running'&&isset($p[1])&&ctype_digit($p[1]))$this->running=(int)$p[1];}return $out;
    }
    private function cpuDelta(?array $old,?array $new): array {
        $empty=array_fill_keys(['total_percent','work_percent','user_percent','system_percent','softirq_percent','steal_percent','iowait_percent','idle_percent'],null);
        if($old===null||$new===null||count($old)!==8||count($new)!==8)return $empty;
        $d=[];foreach($new as $i=>$n){if($n<$old[$i])return $empty;$d[]=$n-$old[$i];}$total=array_sum($d);if($total<=0)return $empty;
        $percent=static fn(float|int $value):float=>round(max(0,min(100,100*$value/$total)),2);
        return ['total_percent'=>$percent($total-$d[3]-$d[4]),'work_percent'=>$percent($total-$d[3]-$d[4]-$d[7]),'user_percent'=>$percent($d[0]+$d[1]),'system_percent'=>$percent($d[2]+$d[5]),'softirq_percent'=>$percent($d[6]),'steal_percent'=>$percent($d[7]),'iowait_percent'=>$percent($d[4]),'idle_percent'=>$percent($d[3])];
    }
    private function memory(): array {
        $m=[];foreach(explode("\n",$this->read($this->proc.'/meminfo')??'') as $line)if(preg_match('/^([A-Za-z_]+):\s+([0-9]+)\s+kB$/D',$line,$match))$m[$match[1]]=(int)$match[2]*1024;
        $total=$m['MemTotal']??null;$available=$m['MemAvailable']??null;$swap=$m['SwapTotal']??null;
        return ['total_bytes'=>$total,'available_bytes'=>$available,'used_bytes'=>$total!==null&&$available!==null?max(0,$total-$available):null,'cache_bytes'=>isset($m['Cached'])?max(0,$m['Cached']+($m['SReclaimable']??0)-($m['Shmem']??0)):null,'swap_total_bytes'=>$swap,'swap_used_bytes'=>$swap!==null&&isset($m['SwapFree'])?max(0,$swap-$m['SwapFree']):null];
    }
    private function mountRows(): array {
        $rows=[];$seen=[];
        foreach(explode("\n",$this->read($this->proc.'/self/mountinfo')??'') as $line){$parts=explode(' - ',$line,2);if(count($parts)!==2)continue;$left=explode(' ',$parts[0]);$right=explode(' ',$parts[1]);if(count($left)<5||count($right)<2||!preg_match('/^[0-9]+:[0-9]+$/D',$left[2]))continue;
            $mount=preg_replace_callback('/\\\\([0-7]{3})/',static fn($m)=>chr(octdec($m[1])),$left[4]);$type=$right[0];
            if($mount!=='/'&&(!str_starts_with($right[1],'/dev/')||in_array($type,['tmpfs','devtmpfs','squashfs'],true)))continue;
            if(isset($seen[$left[2]]))continue;$seen[$left[2]]=true;$rows[]=['mount'=>$this->text($mount,256),'type'=>$this->text($type,32),'device'=>$left[2]];
            if(count($rows)>=16)break;
        }return $rows;
    }
    private function storage(float $now): void {
        if($this->storageAt!==null&&$now>=$this->storageAt&&$now-$this->storageAt<30)return;
        $this->mounts=$this->mountRows();$rows=[];
        if(isset($this->options['filesystem_probe']))$rows=($this->options['filesystem_probe'])();
        else {
            $inodes=[];$body=$this->command(['/usr/bin/df','-i','--output=itotal,iavail,target'],.3);
            foreach(explode("\n",$body??'') as $line)if(preg_match('/^\s*([0-9]+)\s+([0-9]+)\s+(.+)$/D',$line,$m)&&(int)$m[1]>0)$inodes[trim($m[3])]=round(max(0,(int)$m[1]-(int)$m[2])*100/(int)$m[1],2);
            foreach($this->mounts as $mount){$total=@disk_total_space($mount['mount']);$free=@disk_free_space($mount['mount']);if($total===false||$free===false||$total<=0)continue;$used=max(0,$total-$free);$rows[]=['mount'=>$mount['mount'],'type'=>$mount['type'],'total_bytes'=>(int)$total,'used_bytes'=>(int)$used,'available_bytes'=>(int)$free,'used_percent'=>round($used*100/$total,2),'inodes_used_percent'=>$inodes[$mount['mount']]??null];}
        }
        $this->filesystems=[];foreach(array_slice(is_array($rows)?$rows:[],0,16) as $row){if(!is_array($row))continue;$safe=['mount'=>$this->text($row['mount']??'',256),'type'=>$this->text($row['type']??'',32)];foreach(['total_bytes','used_bytes','available_bytes','used_percent','inodes_used_percent'] as $key)$safe[$key]=isset($row[$key])&&is_numeric($row[$key])&&is_finite((float)$row[$key])&&$row[$key]>=0?(str_ends_with($key,'percent')?min(100,(float)$row[$key]):(int)$row[$key]):null;$this->filesystems[]=$safe;}$this->storageAt=$now;
    }
    private function diskCounters(): array {
        $allowed=array_column($this->mounts,'device');$out=[];
        foreach(explode("\n",$this->read($this->proc.'/diskstats')??'') as $line){$p=preg_split('/\s+/',trim($line));if(count($p)<14)continue;$device=$p[0].':'.$p[1];if(!in_array($device,$allowed,true)||!file_exists($this->sys.'/dev/block/'.$device))continue;if(!preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$p[2]))continue;
            $out[$device]=['name'=>$p[2],'read'=>(int)$p[3],'read_sectors'=>(int)$p[5],'read_ms'=>(int)$p[6],'write'=>(int)$p[7],'write_sectors'=>(int)$p[9],'write_ms'=>(int)$p[10],'io_ms'=>(int)$p[12]];
        }return $out;
    }
    private function networkCounters(): array {
        $out=[];$lines=explode("\n",$this->read($this->proc.'/net/dev')??'');
        if(count($lines)<2)foreach(array_slice(glob($this->sys.'/class/net/*')?:[],0,32) as $path){$name=basename($path);$values=array_fill(0,16,0);$valid=true;foreach([0=>'rx_bytes',8=>'tx_bytes',2=>'rx_errors',3=>'rx_dropped',10=>'tx_errors',11=>'tx_dropped'] as $index=>$key){$raw=trim($this->read($path.'/statistics/'.$key,64)??'');if(!ctype_digit($raw)){$valid=false;break;}$values[$index]=(int)$raw;}if($valid)$lines[]=$name.': '.implode(' ',$values);}
        foreach($lines as $line){if(!str_contains($line,':'))continue;[$name,$values]=explode(':',$line,2);$name=trim($name);if($name==='lo'||!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D',$name))continue;$p=preg_split('/\s+/',trim($values));if(count($p)<16)continue;
            $speed=trim($this->read($this->sys.'/class/net/'.$name.'/speed',64)??'');$state=trim($this->read($this->sys.'/class/net/'.$name.'/operstate',64)??'unknown');
            $out[$name]=['name'=>$name,'rx'=>(int)$p[0],'tx'=>(int)$p[8],'rx_errors'=>(int)$p[2],'rx_drops'=>(int)$p[3],'tx_errors'=>(int)$p[10],'tx_drops'=>(int)$p[11],'speed_mbps'=>ctype_digit($speed)&&(int)$speed>0?(int)$speed:null,'state'=>in_array($state,['up','down','unknown','dormant','lowerlayerdown','notpresent'],true)?$state:'unknown'];if(count($out)>=16)break;
        }return $out;
    }
    private function rate(?array $old,array $new,string $key,?float $elapsed,float $factor=1): ?float {
        if($old===null||$elapsed===null||$elapsed<=0||!isset($old[$key],$new[$key])||$new[$key]<$old[$key])return null;return round(($new[$key]-$old[$key])*$factor/$elapsed,2);
    }
    private function processRows(float $now,int $cores): void {
        if($this->processAt!==null&&$now>=$this->processAt&&$now-$this->processAt<10)return;
        $current=[];$rows=[];$elapsed=$this->processAt===null?null:$now-$this->processAt;$paths=glob($this->proc.'/[0-9]*/stat')?:[];
        // Process name/stat only: source URLs, passwords and command arguments are not collected.
        foreach(array_slice($paths,0,4096) as $path){$pid=(int)basename(dirname($path));$raw=$this->read($path,8192);if($raw===null)continue;$end=strrpos($raw,')');$begin=strpos($raw,'(');if($end===false||$begin===false)continue;$p=preg_split('/\s+/',trim(substr($raw,$end+1)));if(count($p)<22)continue;
            $tick=(int)$p[11]+(int)$p[12];$start=(int)$p[19];$current[$pid]=['ticks'=>$tick,'start'=>$start];$old=$this->processPrevious[$pid]??null;$cpu=$old&&$old['start']===$start&&$tick>=$old['ticks']&&$elapsed!==null&&$elapsed>0&&$this->ticks>0?round(100*($tick-$old['ticks'])/$this->ticks/$elapsed,2):null;
            $rows[]=['pid'=>$pid,'name'=>$this->text(substr($raw,$begin+1,$end-$begin-1),64),'cpu_core_percent'=>$cpu,'cpu_host_percent'=>$cpu!==null&&$cores>0?round($cpu/$cores,2):null,'rss_bytes'=>max(0,(int)$p[21]*$this->pageSize)];
        }
        usort($rows,static fn($a,$b)=>($b['cpu_host_percent']??-1)<=>($a['cpu_host_percent']??-1)?:$b['rss_bytes']<=>$a['rss_bytes']);$this->processes=array_slice($rows,0,10);$this->processPrevious=$current;$this->processAt=$now;
    }
    private function serviceRows(float $now): void {
        if($this->servicesAt!==null&&$now>=$this->servicesAt&&$now-$this->servicesAt<30)return;
        if(isset($this->options['service_probe']))$rows=($this->options['service_probe'])();
        else {
            $rows=[];$body=$this->command(array_merge(['/usr/bin/systemctl','show','--no-pager','--property=Id,ActiveState,SubState'],array_map(static fn($s)=>$s.'.service',array_values(self::SERVICES))),.5);
            foreach(preg_split('/\n\s*\n/',$body??'') as $block){$fields=[];foreach(explode("\n",trim($block)) as $line)if(str_contains($line,'=')){[$key,$value]=explode('=',$line,2);$fields[$key]=$value;}$unit=preg_replace('/\.service$/','',$fields['Id']??'');$id=array_search($unit,self::SERVICES,true);if($id!==false)$rows[]=['id'=>$id,'state'=>$fields['ActiveState']??'unknown','substate'=>$fields['SubState']??'unknown'];}
        }
        $states=['active','inactive','failed','activating','deactivating','reloading','not-found','unknown'];$substates=['running','dead','exited','failed','start','start-pre','start-post','stop','stop-sigterm','auto-restart','listening','waiting','unknown'];$safe=[];
        foreach(is_array($rows)?$rows:[] as $row){$id=$row['id']??null;if(!is_string($id)||!isset(self::SERVICES[$id])||isset($safe[$id]))continue;$safe[$id]=['id'=>$id,'state'=>in_array($row['state']??null,$states,true)?$row['state']:'unknown','substate'=>in_array($row['substate']??null,$substates,true)?$row['substate']:'unknown'];}
        $this->services=array_values($safe);$this->servicesAt=$now;
    }
    private function staticSystem(float $now,int $cores): void {
        if($this->staticAt!==null&&$now>=$this->staticAt&&$now-$this->staticAt<300){$this->system['logical_cpus']=$cores?:null;return;}
        $os=[];foreach(explode("\n",$this->read((string)($this->options['os_release']??'/etc/os-release'),16384)??'') as $line)if(preg_match('/^([A-Z_]+)=(.*)$/D',$line,$m))$os[$m[1]]=trim($m[2],"\"'");
        preg_match('/^(?:model name|Hardware)\s*:\s*(.+)$/m',$this->read($this->proc.'/cpuinfo')??'',$model);
        $this->system=['os_name'=>$this->text($os['PRETTY_NAME']??$os['NAME']??''),'kernel'=>$this->text(trim($this->read($this->proc.'/sys/kernel/osrelease',256)??'')),'architecture'=>$this->text($this->options['architecture']??php_uname('m'),32),'cpu_model'=>$this->text($model[1]??''),'logical_cpus'=>$cores?:null];$this->staticAt=$now;
    }
    public function collect(?float $now=null): array {
        $now??=microtime(true);$cpu=$this->cpu();$cores=count($cpu)-isset($cpu['cpu']);$cores=max(0,$cores);$this->storage($now);$net=$this->networkCounters();$disk=$this->diskCounters();
        $elapsed=$this->previous===null?null:$now-$this->previous['at'];$previous=$elapsed!==null&&$elapsed>0?$this->previous:null;
        $metrics=$this->cpuDelta($previous['cpu']['cpu']??null,$cpu['cpu']??null);$load=preg_split('/\s+/',trim($this->read($this->proc.'/loadavg',256)??''));$metrics['load']=array_map(static fn($i)=>isset($load[$i])&&is_numeric($load[$i])?(float)$load[$i]:null,[0,1,2]);$metrics['running']=$this->running??(isset($load[3])&&preg_match('/^([0-9]+)\/[0-9]+$/D',$load[3],$m)?(int)$m[1]:null);$metrics['cores']=[];
        foreach($cpu as $key=>$values)if($key!=='cpu')$metrics['cores'][]=['id'=>(int)substr($key,3),'percent'=>$this->cpuDelta($previous['cpu'][$key]??null,$values)['total_percent']];
        $network=[];foreach($net as $name=>$row){$old=$previous['net'][$name]??null;$row['rx_bps']=$this->rate($old,$row,'rx',$elapsed);$row['tx_bps']=$this->rate($old,$row,'tx',$elapsed);unset($row['rx'],$row['tx']);$network[]=$row;}
        $disks=[];foreach($disk as $device=>$row){$old=$previous['disk'][$device]??null;$read=$this->rate($old,$row,'read',$elapsed);$write=$this->rate($old,$row,'write',$elapsed);$ms=$old&&$row['read_ms']>=$old['read_ms']&&$row['write_ms']>=$old['write_ms']?$row['read_ms']-$old['read_ms']+$row['write_ms']-$old['write_ms']:null;$ops=$old&&$row['read']>=$old['read']&&$row['write']>=$old['write']?$row['read']-$old['read']+$row['write']-$old['write']:null;$util=$this->rate($old,$row,'io_ms',$elapsed,.1);
            $disks[]=['name'=>$row['name'],'read_bps'=>$this->rate($old,$row,'read_sectors',$elapsed,512),'write_bps'=>$this->rate($old,$row,'write_sectors',$elapsed,512),'read_iops'=>$read,'write_iops'=>$write,'await_ms'=>$ms!==null&&$ops!==null&&$ops>0?round($ms/$ops,2):($old&&$ops===0?0:null),'util_percent'=>$util===null?null:min(100,$util)];}
        $this->staticSystem($now,$cores);$this->processRows($now,$cores);$this->serviceRows($now);$system=$this->system;$uptime=explode(' ',trim($this->read($this->proc.'/uptime',256)??''))[0];$system['uptime_seconds']=is_numeric($uptime)?(int)(float)$uptime:null;
        $result=['schema'=>1,'sampled_at'=>(int)$now,'system'=>$system,'cpu'=>$metrics,'memory'=>$this->memory(),'filesystems'=>$this->filesystems,'disks'=>$disks,'network'=>$network,'processes'=>$this->processes,'processes_sampled_at'=>$this->processAt===null?null:(int)$this->processAt,'services'=>$this->services,'services_sampled_at'=>$this->servicesAt===null?null:(int)$this->servicesAt];
        $this->previous=['at'=>$now,'cpu'=>$cpu,'net'=>$net,'disk'=>$disk];return $result;
    }
}
