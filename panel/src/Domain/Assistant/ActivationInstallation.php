<?php
declare(strict_types=1);
namespace XcVm\Domain\Assistant;

use XcVm\Domain\Activation\ActivationProfiles;
use XcVm\Domain\Server\InstallCredentials;
use XcVm\Core\Auth\{Authorization,AuthRepository};
use XcVm\Core\Process\ProcessRunner;

/** Inspect/review/confirm activation-only installation. Never registers or restarts a playback server. */
final class ActivationInstallation {
    public function __construct(private InstallationStore $store,private \PDO $db,private ?\Closure $transport=null,private ?\Closure $packageBuilder=null,private ?object $profilesOverride=null) {}
    private function profiles(): object {return $this->profilesOverride??ActivationProfiles::app();}
    private function actor(int $id): void {
        global $rUserInfo,$rPermissions;
        $query=$this->db->prepare('SELECT * FROM users WHERE id=?');$query->execute([$id]);$rUserInfo=$query->fetch(\PDO::FETCH_ASSOC);
        if(!$rUserInfo||!(int)$rUserInfo['status'])throw new \RuntimeException('permission_revoked');
        $rPermissions=AuthRepository::getPermissions((int)$rUserInfo['member_group_id']);
        if(is_string($rPermissions['advanced']??null))$rPermissions['advanced']=json_decode($rPermissions['advanced'],true)??[];
        if(!InstallationWizard::allowed()||!Authorization::check('adv','servers'))throw new \RuntimeException('permission_revoked');
    }
    private function current(int $id,string $revision,?int $generation=null): array {
        $node=$this->profiles()->get($id);
        if(!preg_match('/^[a-f0-9]{64}$/D',$revision)||!hash_equals($node['revision'],$revision)||($generation!==null&&(int)$node['generation']!==$generation))throw new \RuntimeException('profile_changed');
        if(($node['target_role']??'')==='main')throw new \RuntimeException('ACTIVATION_MAIN_LOCAL_ONLY');
        if(empty($node['routes']))throw new \RuntimeException('ACTIVATION_ROUTE_REQUIRED');
        if(!filter_var($node['server_ip'],FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))throw new \RuntimeException('INVALID_TARGET_IP');
        return $node;
    }
    private static function path(mixed $value): string {
        if(!is_string($value)||strlen($value)>512||!preg_match('~^/[A-Za-z0-9_./-]+$~D',$value)||in_array('..',explode('/',$value),true))throw new \RuntimeException('INVALID_TLS_FILE');return $value;
    }
    private function connection(array $data,string $password): object {return $this->transport?($this->transport)($data['ip'],$data['ssh_port'],$password,$data['fingerprint']??null):new ActivationSshTransport($data['ip'],$data['ssh_port'],$password,$data['fingerprint']??null);}
    private function available(string $ip,string $except=''): void {
        foreach($this->store->all() as $job)if($job['id']!==$except&&($job['data']['ip']??'')===$ip&&in_array($job['state'],['review','queued','running','unknown'],true)&&(in_array($job['state'],['running','unknown'],true)||($job['expires']??PHP_INT_MAX)>=time()))throw new \RuntimeException('INSTALL_TARGET_BUSY');
    }
    public function pending(int $actor): array {
        $pending=[];
        foreach($this->store->all() as $job)if(($job['data']['kind']??'')==='activation'&&$job['actor']===$actor&&in_array($job['state'],['review','queued','running','unknown'],true)&&(in_array($job['state'],['running','unknown'],true)||($job['expires']??0)>=time()))$pending[]=$this->public($job)['installation'];
        return $pending;
    }
    public function handle(array $input,int $actor): array {
        if(!InstallationWizard::allowed()||!Authorization::check('adv','servers'))throw new \RuntimeException('FORBIDDEN');
        $lock=$this->store->lock('wizard');
        try{
            $op=$input['operation']??'';
            if($op==='activation_install_prepare'){
                $id=filter_var($input['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new \RuntimeException('INVALID_ARGUMENTS');
                $node=$this->current($id,(string)($input['revision']??''));$this->available($node['server_ip']);
                $port=filter_var($input['ssh_port']??22,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
                $password=$input['root_password']??null;if(!$port||($input['root_username']??'root')!=='root'||!is_string($password)||$password===''||strlen($password)>512||str_contains($password,"\0"))throw new \RuntimeException('INVALID_ARGUMENTS');
                $expected=(string)($input['expected_hostkey']??'');$pin=$expected===''?null:InstallCredentials::normalizeHostKey($expected);if($expected!==''&&$pin===null)throw new \RuntimeException('INVALID_ARGUMENTS');
                $cert=$input['tls_cert_file']??'';$key=$input['tls_key_file']??'';
                $requiresTls=count(array_filter($node['routes'],static fn(array $route):bool=>($route['protocol']??'https')==='https'))>0;
                if($requiresTls){if(($cert==='')!==($key==='')||($node['install_mode']==='fresh'&&$cert===''))throw new \RuntimeException('INVALID_TLS_FILE');}
                else{$cert='';$key='';}
                $data=['kind'=>'activation','activation_id'=>$id,'profile_revision'=>$node['revision'],'profile_generation'=>(int)$node['generation'],'name'=>$node['name'],'ip'=>$node['server_ip'],'ssh_port'=>$port,'fingerprint'=>$pin,'tls_cert_file'=>$cert===''?'':self::path($cert),'tls_key_file'=>$key===''?'':self::path($key)];
                $job=['id'=>bin2hex(random_bytes(16)),'actor'=>$actor,'version'=>4,'state'=>'review','phase'=>'review','data'=>$data,'token'=>bin2hex(random_bytes(24)),'created_at'=>time(),'expires'=>time()+300];
                $remote=$this->connection($data,$password);
                try{
                    $job['data']['fingerprint']=$remote->fingerprint;$plan=$this->inspect($remote,$job,false);
                    if(empty($plan['ok'])||!empty($plan['conflicts']))throw new \RuntimeException('ACTIVATION_INSTALL_CONFLICT');
                    $job['data']['plan_sha256']=$plan['plan_sha256'];$job['data']['machine_id']=$plan['machine_id'];$job['data']['package_sha256']=$plan['package_sha256'];$job['data']['review']=$this->safePlan($plan);
                    $job['data']['review']['routes']=array_map(static fn(array $route):array=>array_intersect_key($route,array_flip(['name','host','protocol','port','path','backend','scope','group_ids','context_id','pool_ids','enabled'])),$node['routes']);
                    $this->current($id,$node['revision'],(int)$node['generation']);$this->actor($actor);
                    $job['secret']=$this->store->seal($password);$this->store->write($job);
                }finally{$remote->close();if($password!=='')sodium_memzero($password);}
                return $this->public($job);
            }
            $job=(new InstallationWizard($this->store,$this->db))->expire($this->store->read((string)($input['job_id']??'')));
            if(($job['data']['kind']??'')!=='activation'||$job['actor']!==$actor)throw new \RuntimeException('FORBIDDEN');
            if($op==='activation_install_status')return $this->public($job);
            if(!is_string($input['token']??null)||!hash_equals($job['token'],$input['token']))throw new \RuntimeException('STALE_PROPOSAL');
            if($op==='activation_install_reconcile'&&$job['state']==='unknown'){
                $node=$this->profiles()->get($job['data']['activation_id']);
                if($node['server_ip']!==$job['data']['ip'])throw new \RuntimeException('INSTALL_IDENTITY_MISMATCH');
                $password=$input['root_password']??null;if(!is_string($password)||$password===''||strlen($password)>512||str_contains($password,"\0"))throw new \RuntimeException('INVALID_ARGUMENTS');
                $this->actor($actor);$remote=$this->connection($job['data'],$password);
                try{$evidence=json_decode($remote->run(ActivationReconciliation::command(),30),true,16,JSON_THROW_ON_ERROR);$evidence=ActivationReconciliation::validate($evidence,$job);$this->actor($actor);}
                finally{$remote->close();sodium_memzero($password);}
                $job['reconciliation']=['evidence'=>$evidence,'profile_revision'=>$node['revision'],'inspected_at'=>time(),'expires'=>time()+300];$job['token']=bin2hex(random_bytes(24));unset($job['secret']);$this->store->write($job);return $this->public($job);
            }
            if($op==='activation_install_reconcile_accept'&&$job['state']==='unknown'){
                $review=$job['reconciliation']??null;$node=$this->profiles()->get($job['data']['activation_id']);
                if(!is_array($review)||($review['expires']??0)<time()||empty($review['evidence']['safe_to_close'])||!hash_equals($node['revision'],(string)$review['profile_revision']))throw new \RuntimeException('STALE_PROPOSAL');
                $this->actor($actor);$job['state']='reconciled';$job['phase']='reviewed_unknown';$job['result']='activation_reconciled';$job['finished_at']=time();$job['token']=bin2hex(random_bytes(24));unset($job['secret']);$this->store->write($job);return $this->public($job);
            }
            if($op==='activation_install_cancel'&&in_array($job['state'],['review','queued'],true)){$job['state']='cancelled';unset($job['secret']);}
            elseif($op==='activation_install_confirm'&&$job['state']==='review'){
                $this->current($job['data']['activation_id'],$job['data']['profile_revision'],$job['data']['profile_generation']);$this->available($job['data']['ip'],$job['id']);$this->actor($actor);
                if(empty($job['secret']))throw new \RuntimeException('INSTALL_CREDENTIALS');
                $job['state']='queued';$job['phase']='queued';$job['confirmed_at']=time();$job['expires']=time()+900;$job['token']=bin2hex(random_bytes(24));
            }else throw new \RuntimeException('STALE_PROPOSAL');
            $this->store->write($job);return $this->public($job);
        }finally{InstallationStore::unlock($lock);}
    }
    private function package(): string {
        if($this->packageBuilder)return ($this->packageBuilder)();
        $root=dirname(rtrim(MAIN_HOME,'/'),2);$path=tempnam($this->store->directory,'.activation-package-');if($path===false)throw new \RuntimeException('installer_failed');
        chmod($path,0600);[$exit]=ProcessRunner::capture(['/usr/bin/python3',$root.'/deployment/build_activation_package.py','--output',$path],65536);
        if($exit!==0||!is_file($path)||filesize($path)<100){@unlink($path);throw new \RuntimeException('installer_failed');}return $path;
    }
    private function inspect(object $remote,array $job,bool $apply): array {
        $d=$job['data'];$dir='/tmp/horus-activation-'.$job['id'];$config=$dir.'/private.json';$package=$this->package();$local=tempnam($this->store->directory,'.activation-config-');
        if($local===false){@unlink($package);throw new \RuntimeException('installer_failed');}
        try{
            $packageSha=hash_file('sha256',$package);
            if(!is_string($packageSha)||$apply&&!hash_equals((string)($d['package_sha256']??''),$packageSha))throw new \RuntimeException('profile_changed');
            $wire=$this->profiles()->wire($d['activation_id']);
            $payload=['enrollment'=>$this->profiles()->enrollment($d['activation_id']),'config'=>$wire];
            if($d['tls_cert_file']!=='')$payload['tls']=['mode'=>'provided','cert_file'=>$d['tls_cert_file'],'key_file'=>$d['tls_key_file']];
            chmod($local,0600);$json=json_encode($payload,JSON_THROW_ON_ERROR);unset($payload);
            try{if(file_put_contents($local,$json)!==strlen($json))throw new \RuntimeException('transfer_failed');}finally{sodium_memzero($json);}
            $remote->run('test "$(id -u)" = 0; command -v python3 >/dev/null; test ! -L '.escapeshellarg($dir).'; mkdir -p '.escapeshellarg($dir).'; chmod 700 '.escapeshellarg($dir));
            $remote->send($package,$dir.'/package.tar.gz');$remote->send($local,$config);
            $remote->run('tar -xzf '.escapeshellarg($dir.'/package.tar.gz').' -C '.escapeshellarg($dir));
            $command='trap '.escapeshellarg('rm -f '.escapeshellarg($config)).' EXIT; python3 '.escapeshellarg($dir.'/install_activation.py').' --plan-json '.escapeshellarg($config).' --root /opt/horus_activation';
            if($apply)$command.=' --apply --expected-plan-sha256 '.escapeshellarg($d['plan_sha256']).' --expected-machine-id '.escapeshellarg($d['machine_id']);
            $result=json_decode($remote->run($command,$apply?120:45),true,24,JSON_THROW_ON_ERROR);
            if(!is_array($result)||!is_bool($result['ok']??null))throw new \RuntimeException('installer_failed');
            if(!$apply&&(!preg_match('/^[a-f0-9]{64}$/D',(string)($result['plan_sha256']??''))||!preg_match('/^[a-f0-9]{32}$/D',(string)($result['machine_id']??''))))throw new \RuntimeException('installer_failed');
            $result['package_sha256']=$packageSha;return $result;
        }finally{@unlink($local);@unlink($package);try{$remote->run('rm -f '.escapeshellarg($config),15);}catch(\Throwable){}}
    }
    public function perform(array &$job,string $password): void {
        $d=$job['data'];$this->actor($job['actor']);$this->current($d['activation_id'],$d['profile_revision'],$d['profile_generation']);$this->available($d['ip'],$job['id']);
        $remote=$this->connection($d,$password);
        try{
            $this->actor($job['actor']);$this->current($d['activation_id'],$d['profile_revision'],$d['profile_generation']);
            $result=$this->inspect($remote,$job,true);
            if(empty($result['ok'])||empty($result['health'])||($result['applied_revision']??'')!==$d['profile_revision'])throw new \RuntimeException('installer_failed');
            // Readiness is ultimately reported by the signed agent ACK, never forged by this installer.
            $job['state']='succeeded';$job['result']='activation_installed';$job['applied_revision']=$result['applied_revision'];
        }finally{$remote->close();}
    }
    private function safePlan(array $plan): array {
        $allowed=['install_mode','target_role','listeners','main_origin','inventory_id','node_id','revision','config_version','machine_id','root','delivery','existing_playback_services','public_tls','certificate_file','code_sha256'];
        return ['plan'=>array_intersect_key((array)($plan['plan']??[]),array_flip($allowed)),'plan_sha256'=>$plan['plan_sha256'],'machine_id'=>$plan['machine_id'],'package_sha256'=>$plan['package_sha256'],'conflicts'=>array_values((array)($plan['conflicts']??[])),'impact'=>array_values((array)($plan['impact']??[]))];
    }
    private function public(array $job): array {
        $public=array_intersect_key($job,array_flip(['id','state','phase','token','created_at','confirmed_at','started_at','finished_at','result','applied_revision']));
        $public['plan']=$job['data']['review']??[];$public['fingerprint']=$job['data']['fingerprint'];$public['activation_id']=$job['data']['activation_id'];
        $public['ssh_port']=$job['data']['ssh_port'];$public['target_ip']=$job['data']['ip'];
        if(isset($job['reconciliation']))$public['reconciliation']=array_intersect_key($job['reconciliation'],array_flip(['evidence','inspected_at','expires']));
        return ['installation'=>$public];
    }
}
