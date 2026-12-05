"""Linux CI integration: real PHP lint and file writes as the panel account.

Runs only in an ephemeral GitHub Actions runner, never on an installed panel.
"""
import hashlib
import io
import json
import os
import pathlib
import pwd
import shutil
import subprocess
import tarfile
import tempfile
from unittest.mock import patch
import update_worker as worker


def installer_checks(base,root,state,account):
    deployment=root/'deployment';deployment.mkdir(mode=0o755);deployment.chmod(0o755)
    for name in worker.INSTALLER_HELPERS:
        path=deployment/name;path.write_bytes(('# trusted helper '+name+'\n').encode());path.chmod(0o644)
    (deployment/'repository.json').write_text(json.dumps({'repository':worker.REPOSITORY,'release':'v0.1.0-lab.4'}))
    key=root/'.runtime-state/main/master.key';key.parent.mkdir(parents=True)
    key.parent.chmod(0o755);key.parent.parent.chmod(0o755)
    identity=b'isolated MAIN identity for installer tests';key.write_bytes(identity);key.chmod(0o600);os.chown(key,account.pw_uid,account.pw_gid)
    stage=base/'installer-stage';stage.mkdir()
    def bundle(tag,extra=None,platform_list=None,include_platform=True):
        binary=b'\x7fELF\x02'+bytes(13)+b'\x3e\x00'+bytes(12)
        entries={name:binary for name in worker.NODE_BINARIES}
        entries.update({'deployment/'+name:(deployment/name).read_bytes() for name in worker.INSTALLER_HELPERS})
        metadata={'role':'node','platform':'ubuntu-22.04-amd64','repository':worker.REPOSITORY,'version':tag,'source_commit':'a'*40,'source_sha256':'b'*64,'runtime_sha256':{name:hashlib.sha256(binary).hexdigest() for name in worker.NODE_BINARIES}}
        if platform_list is not None:metadata['supported_platforms']=platform_list
        if not include_platform:entries.pop('deployment/platforms.py',None)
        agent={'repository':worker.REPOSITORY,'tag':tag,'asset':'xc_agent-linux-amd64.gz','sha256':'c'*64,'binary_sha256':hashlib.sha256(binary).hexdigest()}
        entries['release.json']=json.dumps(metadata).encode();entries['deployment/native-agent.json']=json.dumps(agent).encode()
        if extra:entries.update(extra)
        output=io.BytesIO()
        with tarfile.open(fileobj=output,mode='w:gz') as archive:
            for name,content in entries.items():
                member=tarfile.TarInfo(name);member.size=len(content);archive.addfile(member,io.BytesIO(content))
        return output.getvalue(),metadata
    raw,metadata=bundle('v0.1.0-lab.5')
    manifest={**metadata,'node_installer':{'asset':worker.NODE_ASSET,'sha256':hashlib.sha256(raw).hexdigest()}}
    with patch.object(worker,'ROOT',root),patch.object(worker,'STATE',state),patch.object(worker,'get',return_value=raw):
        prepared=worker.prepare_installer({'assets':{worker.NODE_ASSET:'installer'}},manifest,stage)
        worker.publish_installer(prepared)
    marker=state/'installer.json';old_marker=marker.read_bytes()
    public=base/'IndependentLbInstall.php';public.write_bytes(pathlib.Path(__file__).resolve().parents[1].joinpath('panel/src/Cli/Commands/IndependentLbInstall.php').read_bytes());public.chmod(0o644)
    php='require '+json.dumps(str(public))+r'; echo json_encode(\XcVm\Cli\Commands\IndependentLbInstall::releasePlan('+json.dumps(str(root))+','+json.dumps(str(state))+'));'
    def plan():return subprocess.run(['runuser','-u','xcvm_lab','--',shutil.which('php'),'-n','-r',php],capture_output=True,text=True)
    result=plan();assert result.returncode==0,result.stderr;assert json.loads(result.stdout)['version']=='v0.1.0-lab.5'
    assert set(json.loads(result.stdout)['helper_names'])==worker.LEGACY_INSTALLER_HELPERS
    # New explicit platform support requires and transfers the fifth helper.
    modern,modern_metadata=bundle('v0.1.0-lab.5',platform_list=['ubuntu-22.04-amd64','ubuntu-24.04-amd64'])
    modern_manifest={**modern_metadata,'node_installer':{'asset':worker.NODE_ASSET,'sha256':hashlib.sha256(modern).hexdigest()}}
    with patch.object(worker,'ROOT',root),patch.object(worker,'STATE',state),patch.object(worker,'get',return_value=modern):
        upgraded=worker.prepare_installer({'assets':{worker.NODE_ASSET:'installer'}},modern_manifest,stage)
        assert set(upgraded['helpers'])==worker.INSTALLER_HELPERS
        worker.publish_installer(upgraded)
    assert plan().returncode==0 and set(json.loads(plan().stdout)['helper_names'])==worker.INSTALLER_HELPERS
    worker.atomic(marker,old_marker)
    missing,missing_metadata=bundle('v0.1.0-lab.5',platform_list=['ubuntu-22.04-amd64','ubuntu-24.04-amd64'],include_platform=False)
    with patch.object(worker,'ROOT',root),patch.object(worker,'STATE',state),patch.object(worker,'get',return_value=missing):
        try:worker.prepare_installer({'assets':{worker.NODE_ASSET:'installer'}},{**missing_metadata,'node_installer':{'asset':worker.NODE_ASSET,'sha256':hashlib.sha256(missing).hexdigest()}},stage)
        except ValueError as error:assert 'platform installer helper' in str(error)
        else:raise AssertionError('New multi-platform installer accepted without its platform helper')
    # A legacy marker cannot omit a dependency introduced by installed helpers.
    installer=deployment/'install.py';previous=installer.read_bytes();installer.write_bytes(b'from platforms import host\n')
    legacy_marker=json.loads(old_marker);legacy_marker['helpers']['install.py']=hashlib.sha256(installer.read_bytes()).hexdigest();worker.atomic(marker,json.dumps(legacy_marker).encode())
    assert plan().returncode!=0
    installer.write_bytes(previous);worker.atomic(marker,old_marker)
    key.write_bytes(b'a different fresh MAIN identity');result=plan();assert result.returncode==0 and json.loads(result.stdout)=={'version':'v0.1.0-lab.4'};key.write_bytes(identity)
    path=pathlib.Path(json.loads(old_marker)['agent_manifest']);original=path.read_bytes();path.write_bytes(b'changed')
    assert plan().returncode!=0;path.write_bytes(original)
    unsafe,ignored=bundle('v0.1.0-lab.5',{'../escape':b'untrusted'})
    with patch.object(worker,'ROOT',root),patch.object(worker,'STATE',state),patch.object(worker,'get',return_value=unsafe):
        bad={**manifest,'node_installer':{'asset':worker.NODE_ASSET,'sha256':hashlib.sha256(unsafe).hexdigest()}}
        try:worker.prepare_installer({'assets':{worker.NODE_ASSET:'installer'}},bad,stage)
        except ValueError:pass
        else:raise AssertionError('Unsafe installer archive accepted')
    # A failure publishing the final version must roll back the installer marker,
    # even though the immutable new image was already stored successfully.
    raw,metadata=bundle('v0.1.0-lab.6');name='panel/src/Core/update_probe.php';content=b'<?php echo "next";';payload=base/'next-code.tar.gz'
    with tarfile.open(payload,'w:gz') as archive:
        member=tarfile.TarInfo(name);member.size=len(content);archive.addfile(member,io.BytesIO(content))
    manifest={**metadata,'schema':1,'role':'main','kind':'code-only','from_versions':['v0.1.0-lab.5'],'database_migrations':[],'files':{name:hashlib.sha256(content).hexdigest()},'sha256':hashlib.sha256(payload.read_bytes()).hexdigest(),'node_installer':{'asset':worker.NODE_ASSET,'sha256':hashlib.sha256(raw).hexdigest()}}
    def get(url,*args,**kwargs):return json.dumps(manifest).encode() if url=='manifest' else raw if url=='installer' else payload.read_bytes()
    atomic=worker.atomic;before=(root/name).read_bytes()
    def fail_version(path,data,*args,**kwargs):
        if pathlib.Path(path)==state/'version.json':raise OSError('Injected final publication failure')
        return atomic(path,data,*args,**kwargs)
    with patch.object(worker,'ROOT',root),patch.object(worker,'STATE',state),patch.object(worker,'get',side_effect=get),patch.object(worker,'atomic',side_effect=fail_version),patch.object(worker,'stop_web'),patch.object(worker,'restart'),patch.object(worker,'health'):
        try:worker.apply_update({'version':manifest['version'],'assets':{worker.MANIFEST:'manifest',worker.PAYLOAD:'payload',worker.NODE_ASSET:'installer'}},'v0.1.0-lab.5')
        except OSError:pass
        else:raise AssertionError('Failed installer publication was accepted')
    assert marker.read_bytes()==old_marker and (root/name).read_bytes()==before
    assert json.loads((state/'version.json').read_text())['version']=='v0.1.0-lab.5'
    print('PASS: verified installer publication, unprivileged PHP selection, fresh MAIN identity isolation, corruption/traversal refusal and coupled rollback')


def main():
    if os.environ.get('GITHUB_ACTIONS') != 'true' or os.geteuid() != 0:
        raise SystemExit('This integration test is restricted to root in ephemeral GitHub Actions')
    try:
        pwd.getpwnam('xcvm_lab')
        raise RuntimeError('Test account already exists')
    except KeyError:
        pass
    subprocess.run(['useradd', '--system', '--no-create-home', 'xcvm_lab'], check=True)
    account = pwd.getpwnam('xcvm_lab')
    try:
        with tempfile.TemporaryDirectory(prefix='xcvm-update-ci-') as temp:
            base = pathlib.Path(temp)
            base.chmod(0o755)
            root, state = base / 'panel', base / 'updates'
            root.mkdir(mode=0o755)
            state.mkdir(mode=0o755)
            name = 'panel/src/Core/update_probe.php'
            target = root / name
            target.parent.mkdir(parents=True)
            target.write_bytes(b'<?php echo "before";')
            binary = root / 'panel/src/bin/php/bin/php'
            binary.parent.mkdir(parents=True)
            binary.symlink_to(shutil.which('php'))
            for parent, dirs, files in os.walk(root):
                os.chown(parent, account.pw_uid, account.pw_gid)
                for file in files:
                    path = pathlib.Path(parent) / file
                    if not path.is_symlink():
                        os.chown(path, account.pw_uid, account.pw_gid)
            secret = root / 'php.ini'
            secret.write_bytes(b'private configuration')
            secret.chmod(0o600)
            content = b'<?php echo "after";'
            # Protected runtime scripts are root-owned; application trees remain
            # writable only as the application account, never as root.
            os.chown(root,0,0)
            runtime=root/'runtime/router.php';runtime.parent.mkdir(mode=0o755)
            runtime.write_bytes(b'<?php echo "old runtime";')
            payload = base / 'payload.tar.gz'
            with tarfile.open(payload, 'w:gz') as archive:
                member = tarfile.TarInfo(name)
                member.size = len(content)
                archive.addfile(member, io.BytesIO(content))
                member=tarfile.TarInfo('runtime/router.php');member.size=len(content)
                archive.addfile(member,io.BytesIO(content))
            manifest = {'schema': 1, 'role': 'main', 'repository': worker.REPOSITORY, 'kind': 'code-only',
                        'version': 'v0.1.0-lab.5', 'from_versions': ['v0.1.0-lab.4'], 'database_migrations': [],
                        'sha256': hashlib.sha256(payload.read_bytes()).hexdigest(),
                        'files': {name: hashlib.sha256(content).hexdigest()}}
            candidate = {'version': manifest['version'], 'assets': {worker.MANIFEST: 'manifest', worker.PAYLOAD: 'payload'}}
            manifest['files']['runtime/router.php']=hashlib.sha256(content).hexdigest()
            def get(url, *args, **kwargs):
                return json.dumps(manifest).encode() if url == 'manifest' else payload.read_bytes()
            extract=worker.extract_checked
            checked_staging=[]
            def private_extract(*args):
                extract(*args)
                directory=args[2];staged=directory/name
                assert directory.parent.stat().st_mode&0o777==0o700
                assert directory.stat().st_mode&0o777==0o700
                assert staged.stat().st_mode&0o777==0o600
                assert staged.read_bytes()==content
                # Reproduce the original failure with the real application user.
                denied=subprocess.run(['runuser','-u','xcvm_lab','--',str(binary),'-n','-l',str(staged)],capture_output=True)
                assert denied.returncode!=0,'The regression fixture must be unreadable to the application account'
                checked_staging.append(directory)
            with patch.object(worker, 'ROOT', root), patch.object(worker, 'STATE', state), \
                 patch.object(worker, 'get', side_effect=get), patch.object(worker, 'extract_checked',side_effect=private_extract), patch.object(worker, 'stop_web'), patch.object(worker, 'restart'), patch.object(worker, 'health'):
                state.chmod(0o700)
                previous_mask=os.umask(0o077)
                try:worker.apply_update(candidate, 'v0.1.0-lab.4')
                finally:os.umask(previous_mask)
                assert checked_staging
                assert target.read_bytes() == content
                assert target.stat().st_uid == account.pw_uid
                assert runtime.read_bytes()==content and runtime.stat().st_uid==0
                assert secret.read_bytes() == b'private configuration' and secret.stat().st_uid == 0
                assert state.stat().st_mode&0o777==0o700
                assert os.geteuid() == 0
            state.chmod(0o755)
            print('PASS: real unprivileged PHP stdin lint under umask077/private staging, application writes and preserved private configuration')
            installer_checks(base,root,state,account)
    finally:
        subprocess.run(['userdel', 'xcvm_lab'], check=True)


if __name__ == '__main__':
    main()
