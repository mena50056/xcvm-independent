<?php
declare(strict_types=1);
namespace Horus\Lifecycle;
require_once __DIR__.'/Driver.php';
require_once __DIR__.'/RemoteFailure.php';
require_once dirname(__DIR__).'/full/Transport.php';

/** Fixed SSH commands and verified packages only. Raw logs remain on customer MAIN. */
final class SshDriver implements Driver {
    public function __construct(private array $config,private \HorusUiRegistry $registry) {}
    private function connection(array $job,?string $password=null) {
        if(!extension_loaded('ssh2'))throw new \RuntimeException('SSH_CONNECTION');
        $connection=@ssh2_connect($job['ip'],(int)$job['ssh_port']);if(!$connection)throw new \RuntimeException('SSH_CONNECTION');
        $fingerprint=$this->key($connection);
        if($password!==null){if(!hash_equals((string)$job['fingerprint'],$fingerprint))throw new \RuntimeException('SSH_FINGERPRINT');if(!@ssh2_auth_password($connection,'root',$password))throw new \RuntimeException('SSH_AUTHENTICATION');}
        return $connection;
    }
    private function key($connection): string {$algorithm=defined('SSH2_FINGERPRINT_SHA256')?constant('SSH2_FINGERPRINT_SHA256'):SSH2_FINGERPRINT_SHA1;$key=strtolower((string)ssh2_fingerprint($connection,$algorithm|SSH2_FINGERPRINT_HEX));if(!preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D',$key))throw new \RuntimeException('SSH_CONNECTION');return $key;}
    private function close($connection): void {if(function_exists('ssh2_disconnect'))@ssh2_disconnect($connection);}
    private function run($connection,string $command,int $timeout=60): string {
        $marker='__HORUS_CONTROL_'.bin2hex(random_bytes(12)).'__';$wrapped='timeout --signal=TERM --kill-after=5 '.(int)$timeout.' bash -lc '.escapeshellarg("set -euo pipefail\n".$command).'; rc=$?; printf '.escapeshellarg("\n".$marker.'%d'."\n").' "$rc"';
        // Commands here return bounded metadata. Keep libssh2 blocking: switching an
        // exec stream to nonblocking leaves old SSH2 builds unable to start SCP.
        $stream=@ssh2_exec($connection,$wrapped);if(!$stream)throw new \RuntimeException('SSH_CONNECTION');$error=ssh2_fetch_stream($stream,SSH2_STREAM_STDERR);
        stream_set_blocking($stream,true);stream_set_blocking($error,true);@stream_set_timeout($stream,$timeout);@stream_set_timeout($error,$timeout);
        try{$out=stream_get_contents($stream,131073);stream_get_contents($error,131073);if(!is_string($out)||strlen($out)>131072)throw new \RuntimeException('SSH_CONNECTION');}
        finally{fclose($error);fclose($stream);}
        if(!preg_match('/'.preg_quote($marker,'/').'(\d+)\s*$/',$out,$m))throw new \RuntimeException('SSH_CONNECTION');
        if((int)$m[1]!==0)throw new \RuntimeException('INSTALLER_FAILED');
        return (string)preg_replace('/\n?'.preg_quote($marker,'/').'\d+\s*$/','',$out);
    }
    private function send($connection,string $local,string $remote,string $expected): void {
        if(!is_file($local)||is_link($local)||!hash_equals($expected,hash_file('sha256',$local))||!@ssh2_scp_send($connection,$local,$remote,0600))throw new \RuntimeException('PACKAGE_UNAVAILABLE');
        $actual=trim($this->run($connection,'sha256sum '.escapeshellarg($remote).' | cut -d " " -f1',120));if(!hash_equals($expected,$actual))throw new \RuntimeException('PACKAGE_UNAVAILABLE');
    }
    private function put($connection,array $data,string $remote): void {
        $local=tempnam($this->config['state'],'control-options-');chmod($local,0600);
        try{file_put_contents($local,\HorusConnectProtocol::json($data));$this->send($connection,$local,$remote,hash_file('sha256',$local));}finally{unlink($local);}
    }
    private function work(array $job): string {return '/root/horus-bootstrap/'.Types::id($job['id']);}
    private function script($connection,array $job): string {
        $remote=$this->work($job);$this->run($connection,'umask 077; install -d -m 700 /root/horus-bootstrap '.escapeshellarg($remote));
        foreach(['lifecycle_remote.py'=>'remote.py','platforms.py'=>'platforms.py'] as $name=>$target){$source=$this->config['app_root'].'/deployment/'.$name;$this->send($connection,$source,$remote.'/'.$target,hash_file('sha256',$source));}return $remote;
    }
    public function fingerprint(array $target): string {$connection=$this->connection($target);try{return $this->key($connection);}finally{$this->close($connection);}}
    public function inspect(array $job,string $password): array {
        $connection=$this->connection($job,$password);
        try{
            $remote=$this->script($connection,$job);$info=json_decode($this->run($connection,'python3 '.escapeshellarg($remote.'/remote.py').' --inspect '.escapeshellarg($job['ip'])),true,24,JSON_THROW_ON_ERROR);
            if(isset($info['error']))throw new \RuntimeException($info['error']);
            if($job['action']==='install'&&!empty($info['installed']))throw new \RuntimeException('FRESH_SERVER_REQUIRED');
            if($job['action']!=='install'&&empty($info['installed']))throw new \RuntimeException('CURRENT_MAIN_REQUIRED');
            if($job['action']==='connect'&&empty($info['runtime_ready']))throw new \RuntimeException('CURRENT_MAIN_VERSION_REQUIRED');
            if(($info['free_bytes']??0)<1073741824)throw new \RuntimeException('PACKAGE_UNAVAILABLE');
            return $info;
        }finally{$this->close($connection);}
    }
    public function execute(array $job,string $password,\Closure $checkpoint): array {
        $catalog=\HorusConnectProtocol::load($this->config['catalog']);
        if(!is_string($catalog['package']??null)||!preg_match('/^[a-f0-9]{64}$/D',$catalog['sha256']??'')||($catalog['profile']??'')!=='hosted-full')throw new \RuntimeException('PACKAGE_UNAVAILABLE');
        $connection=$this->connection($job,$password);$remote=$this->work($job);$p=null;foreach($this->registry->listing() as $row)if($row['id']===$job['panel'])$p=$row;if(!$p)throw new \RuntimeException('PANEL_CHANGED');
        try{
            $this->script($connection,$job);$exists=trim($this->run($connection,'if test -f '.escapeshellarg($remote.'/started.json').' || systemctl show '.escapeshellarg('horus-bootstrap-'.$job['id']).' -p LoadState --value | grep -qx loaded; then echo yes; else echo no; fi'))==='yes';
            if(!$exists){
                $checkpoint('uploading');if($job['action']!=='connect')$this->send($connection,$catalog['package'],$remote.'/main.tar.gz',$catalog['sha256']);
                $tenantRoot='/opt/horus-ui/tenants/'.$job['panel'].'/app';$uiRoot=$this->config['app_root'];
                if(isset($this->config['maintenance_config'])&&is_dir($tenantRoot)&&!is_link($tenantRoot)&&fileowner($tenantRoot)===0&&(fileperms($tenantRoot)&0022)===0)$uiRoot=$tenantRoot;
                $options=['job'=>$job['id'],'panel'=>$job['panel'],'ip'=>$job['ip'],'action'=>$job['action'],'instance'=>$job['plan']['instance']??null,'package_sha256'=>$catalog['sha256'],'origin'=>$p['origin'],'base_path'=>$p['base_path'],'ui_root'=>$uiRoot,'peer'=>$this->config['peer'],'test_tls'=>false];
                if(isset($this->config['test_tls'])){
                    $options['test_tls']=true;foreach(['crt','key'] as $extension){$local=$this->config['test_tls'][$extension];$this->send($connection,$local,$remote.'/test.'.$extension,hash_file('sha256',$local));}
                }
                $this->put($connection,$options,$remote.'/options.json');
                // A fixed unit name + durable started marker prevent a reconnect from repeating reset.
                $unit='horus-bootstrap-'.$job['id'];$command='systemd-run --unit='.escapeshellarg($unit).' --property=Type=exec --property=RuntimeMaxSec=3900 --property=TimeoutStopSec=900 --property=UMask=0077 -- /usr/bin/python3 '.escapeshellarg($remote.'/remote.py').' --work '.escapeshellarg($remote);
                $this->run($connection,'if ! systemctl show '.escapeshellarg($unit).' -p LoadState --value | grep -qx loaded; then '.$command.'; fi; printf \'{"started":true}\' > '.escapeshellarg($remote.'/started.json'));
            }
            $checkpoint('installing');$deadline=time()+3900;
            while(time()<$deadline){
                $raw=$this->run($connection,'if test -f '.escapeshellarg($remote.'/status.json').'; then cat '.escapeshellarg($remote.'/status.json').'; else echo \'{"state":"running","phase":"installing"}\'; fi');$status=json_decode($raw,true,8,JSON_THROW_ON_ERROR);$checkpoint($status['phase']??'installing');
                if(($status['state']??'')==='failed')throw new RemoteFailure($status['error']??'INSTALLER_FAILED',!empty($status['rollback']),!empty($status['needs_attention']));
                if(($status['state']??'')==='succeeded')break;
                $active=trim($this->run($connection,'systemctl show '.escapeshellarg('horus-bootstrap-'.$job['id']).' -p ActiveState --value'));
                if(!in_array($active,['active','activating','deactivating'],true)){
                    $this->run($connection,'python3 '.escapeshellarg($remote.'/remote.py').' --work '.escapeshellarg($remote).' --recover',850);
                }
                sleep(3);
            }
            if(($status['state']??'')!=='succeeded')throw new \RuntimeException('SSH_CONNECTION');
            $result=json_decode($this->run($connection,'cat '.escapeshellarg($remote.'/result.json')),true,24,JSON_THROW_ON_ERROR);$checkpoint('verifying');
            if(($result['main_url']??null)!=='https://'.$job['ip']||($result['grant']['protocol']??null)!=='horus-ui-core-v1'||($result['grant']['origin']??null)!==$p['origin']||($result['grant']['base_path']??null)!==$p['base_path']||!is_string($result['ca_pem']??null)||!openssl_x509_read($result['ca_pem']))throw new \RuntimeException('MAIN_HEALTH_FAILED');
            $ca=tempnam($this->config['state'],'main-trust-');chmod($ca,0600);file_put_contents($ca,$result['ca_pem']);
            try{
                $link=$result['grant']+['main_url'=>$result['main_url'],'ca_file'=>$ca];$transport=new \Horus\Ui\Frontend\Transport($link,$this->config['peer'],bin2hex(random_bytes(32)));
                try{$health=$transport->call('health');if(($health['role']??'')!=='main-data-worker'||!empty($health['gui_rendering']))throw new \RuntimeException('MAIN_HEALTH_FAILED');}
                finally{$transport->close();}
            }finally{unlink($ca);}
            $this->run($connection,'python3 '.escapeshellarg($remote.'/remote.py').' --work '.escapeshellarg($remote).' --activate');
            $result['_job']=$job['id'];return $result;
        }finally{$this->close($connection);}
    }
    public function activate(array $job,array $result): void {
        // Pairing was checked before execute and is serialized by the control worker lock.
        $current=$this->registry->controlBinding($job['panel']);$same=$current&&$current['main_url']===$result['main_url']&&$current['origin']===$result['grant']['origin']&&$current['base_path']===$result['grant']['base_path']&&hash_equals($current['key_id'],$result['grant']['key_id'])&&hash_equals($current['secret'],$result['grant']['secret']);
        if(!$same)$this->registry->pairRuntime($job['panel'],$result['main_url'],$result['grant'],$result['ca_pem'],(int)$job['revision']);
        $owner='horusui_'.strtolower($job['panel']);$this->registry->export($job['panel'],$this->config['snapshots'],function_exists('posix_getpwnam')&&posix_getpwnam($owner)?$owner:null);
        // Runtime credentials are never placed into the customer-visible job projection.
    }
}
