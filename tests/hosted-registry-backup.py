"""Run the actual backup wrapper against a real registry and check safe retention."""
import datetime,importlib.util,os,pathlib,subprocess,tempfile
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('registry_backup',ROOT/'deployment/backup_hosted_registry.py');backup=importlib.util.module_from_spec(spec);spec.loader.exec_module(backup)
with tempfile.TemporaryDirectory(prefix='horus-registry-backup-') as tmp:
    root=pathlib.Path(tmp);state=root/'registry';destination=root/'backups'
    subprocess.run(['php','-r',"require $argv[1].'/hosted-ui/server/RegistryStore.php';$r=new HorusUiRegistry($argv[2]);$r->create('SER1','https://192.0.2.10');",str(ROOT),str(state)],check=True)
    destination.mkdir(mode=0o700);old=destination/'registry-20200101T000000000000Z.sqlite';old.write_text('expired');oldKey=pathlib.Path(str(old)+'.master.key');oldKey.write_text('expired');os.utime(old,(0,0));os.utime(oldKey,(0,0));unrelated=destination/'keep-me.txt';unrelated.write_text('unrelated')
    result=backup.backup(ROOT,state,destination,php='php',retain_days=14)
    assert result.is_file() and pathlib.Path(str(result)+'.master.key').is_file() and (result.stat().st_mode&0o777)==0o600
    assert not old.exists() and not oldKey.exists() and unrelated.exists()
    print('PASS Registry backup wrapper creates a consistent private pair and retains unrelated files')
