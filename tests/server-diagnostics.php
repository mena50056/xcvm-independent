<?php
declare(strict_types=1);
require dirname(__DIR__).'/runtime/ServerDiagnostics.php';

// All measurements come from private fixtures; no host process, service, socket
// or filesystem statistic is sampled by this test.
$root=sys_get_temp_dir().'/server-diagnostics-'.bin2hex(random_bytes(8));
mkdir($root,0700);$checks=0;
function diagnosticsCheck(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'PASS '.$label.PHP_EOL;}
function diagnosticsNear(mixed $actual,float $expected,float $epsilon=.02):bool{return is_numeric($actual)&&abs((float)$actual-$expected)<=$epsilon;}
function diagnosticsWrite(string $path,string $value):void{if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);file_put_contents($path,$value);}
function diagnosticsCleanup(string $path):void{
    if(!str_starts_with($path,sys_get_temp_dir().'/server-diagnostics-'))throw new RuntimeException('FIXTURE_PATH_GUARD');
    if(is_dir($path)&&!is_link($path)){foreach(scandir($path) as $name)if($name!=='.'&&$name!=='..')diagnosticsCleanup($path.'/'.$name);rmdir($path);}else unlink($path);
}
function diagnosticsProcess(int $pid,string $name,int $user,int $system,int $start,int $rss):string{
    // Fields after comm start at field3/state; only stat fields are provided.
    $fields=array_fill(0,22,'0');$fields[0]='S';$fields[1]='1';$fields[11]=(string)$user;$fields[12]=(string)$system;$fields[17]='1';$fields[19]=(string)$start;$fields[21]=(string)$rss;
    return $pid.' ('.$name.') '.implode(' ',$fields)."\n";
}
function diagnosticsCpu(bool $second=false):string{
    return $second
        ? "cpu 180 0 90 1120 90 30 60 70 0 0\ncpu0 90 0 45 560 45 15 30 35 0 0\ncpu1 90 0 45 560 45 15 30 35 0 0\nprocs_running 2\n"
        : "cpu 100 0 50 700 50 20 30 50 0 0\ncpu0 50 0 25 350 25 10 15 25 0 0\ncpu1 50 0 25 350 25 10 15 25 0 0\nprocs_running 1\n";
}
function diagnosticsDisk(int $reads,int $readSectors,int $readMs,int $writes,int $writeSectors,int $writeMs,int $busyMs):string{
    return "8 0 sda $reads 0 $readSectors $readMs $writes 0 $writeSectors $writeMs 0 $busyMs $busyMs\n".
           "8 1 sda1 $reads 0 $readSectors $readMs $writes 0 $writeSectors $writeMs 0 $busyMs $busyMs\n".
           "7 0 loop0 $reads 0 $readSectors $readMs $writes 0 $writeSectors $writeMs 0 $busyMs $busyMs\n";
}
try{
    $proc=$root.'/proc';$sys=$root.'/sys';
    diagnosticsWrite($proc.'/stat',diagnosticsCpu());
    diagnosticsWrite($proc.'/cpuinfo',"processor : 0\nmodel name : Fixture CPU\n\nprocessor : 1\nmodel name : Fixture CPU\n");
    diagnosticsWrite($proc.'/loadavg',"1.25 0.75 0.25 2/90 9999\n");
    diagnosticsWrite($proc.'/uptime',"12345.67 20000.00\n");
    diagnosticsWrite($proc.'/sys/kernel/osrelease',"fixture-kernel\n");
    diagnosticsWrite($proc.'/meminfo',"MemTotal: 100000 kB\nMemAvailable: 40000 kB\nMemFree: 20000 kB\nBuffers: 5000 kB\nCached: 15000 kB\nSReclaimable: 2000 kB\nShmem: 1000 kB\nSwapTotal: 12000 kB\nSwapFree: 9000 kB\n");
    diagnosticsWrite($root.'/os-release',"NAME=Fixture\nPRETTY_NAME=\"Fixture Linux 1\"\nID=fixture\n");
    diagnosticsWrite($proc.'/123/stat',diagnosticsProcess(123,'fixture-worker',30,20,900,10));
    diagnosticsWrite($proc.'/123/cmdline',"do-not-read\0https://user:SECRET_SENTINEL@example.invalid/media\0");
    diagnosticsWrite($proc.'/diskstats',diagnosticsDisk(100,2000,500,50,1000,250,800));
    diagnosticsWrite($proc.'/self/mountinfo',"24 1 8:1 / / rw,relatime - ext4 /dev/sda1 rw\n");
    foreach(['8:0','8:1','7:0'] as $device)mkdir($sys.'/dev/block/'.$device,0700,true);
    diagnosticsWrite($sys.'/dev/block/8:1/partition',"1\n");
    foreach(['rx_bytes'=>1000,'tx_bytes'=>2000,'rx_errors'=>2,'tx_errors'=>3,'rx_dropped'=>4,'tx_dropped'=>5] as $key=>$value)diagnosticsWrite($sys.'/class/net/eth0/statistics/'.$key,(string)$value);
    diagnosticsWrite($sys.'/class/net/eth0/operstate',"up\n");diagnosticsWrite($sys.'/class/net/eth0/speed',"1000\n");
    $fsCalls=$serviceCalls=0;
    $fs=static function()use(&$fsCalls):array{$fsCalls++;return [['mount'=>'/','type'=>'ext4','total_bytes'=>1000000,'used_bytes'=>250000,'available_bytes'=>700000,'used_percent'=>25.0,'inodes_used_percent'=>12.0]];};
    $services=static function()use(&$serviceCalls):array{$serviceCalls++;return [['id'=>'database','state'=>'active','substate'=>'running'],['id'=>'web','state'=>'<forged>','substate'=>'dead'],['id'=>'untrusted;SECRET_SENTINEL','state'=>'active','substate'=>'running']];};
    $collector=new IndependentServerDiagnostics(['proc_root'=>$proc,'sys_root'=>$sys,'os_release'=>$root.'/os-release','architecture'=>'fixture-arch','clock_ticks'=>100,'page_size'=>4096,'filesystem_probe'=>$fs,'service_probe'=>$services]);
    $first=$collector->collect(1000.0);
    diagnosticsCheck(($first['schema']??null)===1&&($first['sampled_at']??null)==1000,'Diagnostic schema and sample time are explicit');
    diagnosticsCheck($first['cpu']['total_percent']===null&&$first['cpu']['work_percent']===null,'A first CPU sample is unknown instead of a fabricated zero');
    diagnosticsCheck($first['system']['logical_cpus']===2&&$first['system']['architecture']==='fixture-arch'&&$first['system']['os_name']==='Fixture Linux 1','System information comes from the sampled fixture and reports logical cores');
    diagnosticsCheck($first['memory']['total_bytes']===100000*1024&&$first['memory']['available_bytes']===40000*1024&&$first['memory']['used_bytes']===60000*1024,'Memory KiB are converted to bytes and used memory excludes available cache');
    diagnosticsCheck($first['memory']['swap_total_bytes']===12000*1024&&$first['memory']['swap_used_bytes']===3000*1024,'Swap capacity and actual usage use bytes');
    diagnosticsCheck($first['cpu']['load']===[1.25,.75,.25]&&$first['cpu']['running']===1,'Load averages and runnable processes remain separate from CPU percentage');
    diagnosticsCheck(count($first['network'])===1&&$first['network'][0]['rx_bps']===null&&$first['network'][0]['tx_bps']===null,'First network counters do not masquerade as a measured transfer rate');
    diagnosticsCheck(count($first['disks'])===1&&$first['disks'][0]['name']==='sda1'&&$first['disks'][0]['read_bps']===null,'Disk IO uses the mounted device without counting its parent and unmounted loop device twice');
    diagnosticsCheck($fsCalls===1&&$serviceCalls===1&&$first['filesystems'][0]['available_bytes']===700000,'Storage probes preserve usable free bytes and are performed once initially');
    diagnosticsCheck(!str_contains(json_encode($first,JSON_THROW_ON_ERROR),'SECRET_SENTINEL'),'Process arguments and their source credentials never appear in telemetry');
    $serviceMap=array_column($first['services'],null,'id');
    diagnosticsCheck(count($serviceMap)===2&&$serviceMap['database']['state']==='active'&&$serviceMap['web']['state']==='unknown','Only fixed service identifiers are exposed and invalid states become unknown');
    diagnosticsWrite($proc.'/stat',diagnosticsCpu(true));
    diagnosticsWrite($proc.'/123/stat',diagnosticsProcess(123,'fixture-worker',90,60,900,12));
    diagnosticsWrite($proc.'/diskstats',diagnosticsDisk(120,2040,700,60,1020,350,1300));
    diagnosticsWrite($sys.'/class/net/eth0/statistics/rx_bytes','11000');diagnosticsWrite($sys.'/class/net/eth0/statistics/tx_bytes','22000');
    $second=$collector->collect(1010.0);
    diagnosticsCheck(diagnosticsNear($second['cpu']['total_percent'],28.125)&&diagnosticsNear($second['cpu']['work_percent'],25.0),'CPU work excludes VM steal and IO wait while the total busy indicator retains steal');
    diagnosticsCheck(diagnosticsNear($second['cpu']['steal_percent'],3.125)&&diagnosticsNear($second['cpu']['iowait_percent'],6.25)&&diagnosticsNear($second['cpu']['idle_percent'],65.625),'VM contention and disk wait are measured independently');
    diagnosticsCheck(count($second['cpu']['cores'])===2&&diagnosticsNear($second['cpu']['cores'][0]['percent'],28.125),'Per-core values are delta percentages rather than lifetime ticks');
    diagnosticsCheck(diagnosticsNear($second['network'][0]['rx_bps'],1000)&&diagnosticsNear($second['network'][0]['tx_bps'],2000)&&$second['network'][0]['rx_errors']===2&&$second['network'][0]['tx_drops']===5,'Interface transfer rates use the elapsed sample time and keep error/drop counters');
    diagnosticsCheck(diagnosticsNear($second['disks'][0]['read_bps'],2048)&&diagnosticsNear($second['disks'][0]['write_bps'],1024)&&diagnosticsNear($second['disks'][0]['read_iops'],2)&&diagnosticsNear($second['disks'][0]['write_iops'],1),'Disk sectors and operation deltas are converted to rates without counting partitions twice');
    diagnosticsCheck(diagnosticsNear($second['disks'][0]['await_ms'],10)&&diagnosticsNear($second['disks'][0]['util_percent'],5),'Disk wait and utilization are based on elapsed IO counters');
    $process=array_values(array_filter($second['processes'],static fn($r)=>$r['pid']===123))[0]??null;
    diagnosticsCheck($process!==null&&diagnosticsNear($process['cpu_core_percent'],10)&&diagnosticsNear($process['cpu_host_percent'],5)&&$process['rss_bytes']===12*4096,'One-core process CPU is distinguished from its share of a two-core server');
    diagnosticsCheck($fsCalls===1&&$serviceCalls===1,'Storage and service subprocess probes are cached across ten-second process samples');
    diagnosticsWrite($proc.'/123/stat',diagnosticsProcess(123,'fixture-worker',150,100,900,15));
    $cached=$collector->collect(1011.0);
    diagnosticsCheck($cached['processes_sampled_at']===$second['processes_sampled_at']&&$cached['processes']===$second['processes'],'Process enumeration is cached for ten seconds');
    diagnosticsWrite($proc.'/stat',"cpu 1 0 1 1 1 0 0 0\ncpu0 1 0 1 1 1 0 0 0\ncpu1 0 0 0 0 0 0 0 0\n");
    diagnosticsWrite($sys.'/class/net/eth0/statistics/rx_bytes','10');diagnosticsWrite($sys.'/class/net/eth0/statistics/tx_bytes','20');
    diagnosticsWrite($proc.'/diskstats',diagnosticsDisk(1,2,1,1,2,1,1));
    $reset=$collector->collect(1020.0);
    diagnosticsCheck($reset['cpu']['total_percent']===null&&$reset['network'][0]['rx_bps']===null&&$reset['disks'][0]['read_bps']===null,'Counter resets are reported as unknown rather than negative load or impossible bandwidth');
    $collector->collect(1030.0);
    diagnosticsCheck($fsCalls===2&&$serviceCalls===2,'Storage and service probes refresh at their thirty-second cache deadline');
    $missing=new IndependentServerDiagnostics(['proc_root'=>$root.'/missing-proc','sys_root'=>$root.'/missing-sys','os_release'=>$root.'/missing-os','clock_ticks'=>100,'page_size'=>4096,'filesystem_probe'=>static fn()=>[],'service_probe'=>static fn()=>[]]);
    $unknown=$missing->collect(2000.0);
    diagnosticsCheck($unknown['cpu']['total_percent']===null&&$unknown['memory']['total_bytes']===null&&$unknown['network']===[]&&$unknown['disks']===[],'Unavailable collectors retain unknown values instead of reporting a healthy zero');
    echo json_encode(['accepted'=>true,'server_diagnostics_checks'=>$checks,'fixture_only'=>true,'network_used'=>false,'production_touched'=>false]).PHP_EOL;
}finally{diagnosticsCleanup($root);}
