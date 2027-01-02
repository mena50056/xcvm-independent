<?php
declare(strict_types=1);
namespace XcVm\Domain\Assistant;

/** Fixed read-only target evidence. It deliberately never opens enrollment or TLS key files. */
final class ActivationReconciliation {
    public static function command(): string {
        $python=<<<'PY'
import hashlib,json,os,pathlib,re,stat,subprocess
root=pathlib.Path('/opt/horus_activation')
def private_json(path,maximum=1048576,root_owned=False):
    if path.is_symlink() or not path.is_file(): raise ValueError('UNSAFE_STATUS_FILE')
    s=path.stat()
    if s.st_mode&0o077 or s.st_size>maximum or root_owned and s.st_uid!=0: raise ValueError('UNSAFE_STATUS_FILE')
    value=json.loads(path.read_text(encoding='utf-8'))
    if not isinstance(value,dict): raise ValueError('INVALID_STATUS_FILE')
    return value
def revision(value):
    if not isinstance(value,str) or not re.fullmatch('[a-f0-9]{64}',value): raise ValueError('INVALID_STATUS_REVISION')
    return value
try:
    machine=pathlib.Path('/etc/machine-id').read_text(encoding='ascii').strip()
    if not re.fullmatch('[a-f0-9]{32}',machine): raise ValueError('INVALID_MACHINE_ID')
    service=subprocess.run(['systemctl','show','--property=LoadState,ActiveState','horus-activation.service'],capture_output=True,text=True,timeout=3)
    status=dict(line.split('=',1) for line in service.stdout.splitlines() if '=' in line)
    active=status.get('ActiveState','unknown')
    if active not in ('active','inactive','failed','activating','deactivating'): active='unknown'
    result={'schema':1,'machine_id':machine,'service_state':active,'load_state':status.get('LoadState','unknown')}
    if not os.path.lexists(root):
        result.update(install_state='absent',safe_to_close=service.returncode==0 and status.get('LoadState')=='not-found' and active=='inactive')
    else:
        if root.is_symlink() or not root.is_dir() or root.stat().st_uid!=0 or root.stat().st_mode&0o022: raise ValueError('UNOWNED_INSTALL_ROOT')
        owner=private_json(root/'installation-owner.json',32768,True)
        if owner.get('managed_by')!='horus-activation-installer-v1': raise ValueError('UNOWNED_INSTALL_ROOT')
        state=root/'state'
        if state.is_symlink() or not state.is_dir(): raise ValueError('UNSAFE_STATE_DIRECTORY')
        config=private_json(state/'config.json')
        if type(owner.get('node_id')) is not int or config.get('node_id')!=owner['node_id'] or owner.get('machine_id')!=machine: raise ValueError('INSTALLATION_IDENTITY_MISMATCH')
        digest={}
        for name in ('activation_agent.py','activation_config.py','install_activation.py','build_activation_package.py'):
            file=root/name
            if file.is_symlink() or not file.is_file() or file.stat().st_uid!=0 or file.stat().st_mode&0o022 or file.stat().st_size>1048576: raise ValueError('UNSAFE_CODE_FILE')
            digest[name]=hashlib.sha256(file.read_bytes()).hexdigest()
        code_hash=hashlib.sha256(json.dumps(digest,sort_keys=True,separators=(',',':')).encode()).hexdigest()
        if code_hash!=owner.get('code_sha256'): raise ValueError('INSTALLED_CODE_MISMATCH')
        if type(config.get('config_version')) is not int or config['config_version']<1: raise ValueError('INVALID_CONFIG_VERSION')
        listeners={name:config.get(name,[]) for name in ('http_ports','https_ports')}
        for ports in listeners.values():
            if not isinstance(ports,list) or any(type(p) is not int or not 1<=p<=65535 for p in ports): raise ValueError('INVALID_STATUS_PORTS')
        ports=listeners['http_ports']+listeners['https_ports']
        if not ports or len(ports)>8 or len(set(ports))!=len(ports): raise ValueError('INVALID_STATUS_PORTS')
        result.update(install_state='owned',node_id=owner['node_id'],main_origin=owner.get('main_origin'),configured_revision=revision(config.get('revision')),config_version=config['config_version'],code_sha256=code_hash,listeners=ports,http_listeners=listeners['http_ports'],https_listeners=listeners['https_ports'],safe_to_close=active in ('active','inactive','failed'))
        certificate=state/'tls/server.crt'
        if listeners['https_ports'] and certificate.is_file() and not certificate.is_symlink() and certificate.stat().st_size<=1048576:
            result['public_certificate_sha256']=hashlib.sha256(certificate.read_bytes()).hexdigest()
    print(json.dumps(result,separators=(',',':')))
except Exception as error:
    code=str(error) if re.fullmatch('[A-Z0-9_]{1,80}',str(error)) else 'STATUS_INSPECTION_FAILED'
    print(json.dumps({'schema':1,'install_state':'unverified','safe_to_close':False,'error':code},separators=(',',':')))
PY;
        return 'test "$(id -u)" = 0 && python3 -c '.escapeshellarg($python);
    }
    public static function validate(array $evidence,array $job): array {
        $data=$job['data'];$expectedOrigin=$data['review']['plan']['main_origin']??null;
        if(($evidence['schema']??null)!==1||!is_string($evidence['machine_id']??null)||!hash_equals($data['machine_id'],$evidence['machine_id']))throw new \RuntimeException('INSTALL_MACHINE_MISMATCH');
        if(($evidence['safe_to_close']??null)!==true||!in_array($evidence['install_state']??'',['owned','absent'],true))throw new \RuntimeException('INSTALL_RECONCILIATION_UNVERIFIED');
        if($evidence['install_state']==='owned'&&(($evidence['node_id']??null)!==$data['activation_id']||!is_string($expectedOrigin)||!is_string($evidence['main_origin']??null)||!hash_equals($expectedOrigin,$evidence['main_origin'])))throw new \RuntimeException('INSTALL_IDENTITY_MISMATCH');
        return array_intersect_key($evidence,array_flip(['schema','machine_id','service_state','load_state','install_state','node_id','main_origin','configured_revision','config_version','code_sha256','listeners','http_listeners','https_listeners','public_certificate_sha256','safe_to_close']));
    }
}
