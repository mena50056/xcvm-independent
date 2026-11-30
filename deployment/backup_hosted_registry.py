"""Consistent, private vendor-registry backups; never touches a customer MAIN."""
import argparse,datetime,pathlib,re,subprocess,os

def backup(app,state,destination,php='php8.3',retain_days=14):
    app=pathlib.Path(app);state=pathlib.Path(state);destination=pathlib.Path(destination)
    if not destination.is_absolute() or destination==pathlib.Path('/') or retain_days<1:raise ValueError('Use a private absolute backup directory and positive retention')
    destination.mkdir(mode=0o700,parents=True,exist_ok=True)
    if destination.is_symlink() or destination.stat().st_mode&0o077:raise ValueError('Backup directory must be private (0700)')
    stamp=datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%S%fZ');out=destination/('registry-'+stamp+'.sqlite')
    subprocess.run([php,str(app/'hosted-ui/server/manage_registry.php'),'--state',str(state),'--command','backup','--out',str(out)],check=True)
    cutoff=datetime.datetime.now(datetime.timezone.utc).timestamp()-retain_days*86400
    # Only our own exact filename pair, directly inside the verified directory.
    for path in destination.iterdir():
        if re.fullmatch(r'registry-\d{8}T\d{12}Z\.sqlite',path.name) and path.is_file() and not path.is_symlink() and path.stat().st_mtime<cutoff:
            key=path.with_name(path.name+'.master.key')
            if key.is_file() and not key.is_symlink():key.unlink();path.unlink()
    print('Private UI-registry backup completed: '+out.name)
    return out

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--app-root',default='/opt/horus-ui/app');p.add_argument('--state',default='/var/lib/horus-ui/registry');p.add_argument('--destination',default='/var/lib/horus-ui/backups');p.add_argument('--php',default='php8.3');p.add_argument('--retain-days',type=int,default=14);a=p.parse_args();backup(a.app_root,a.state,a.destination,a.php,a.retain_days)
