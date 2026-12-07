"""Build the optional UI-only distribution, never customer runtime/private state."""
import argparse, gzip, hashlib, io, pathlib, tarfile
ROOT = pathlib.Path(__file__).resolve().parents[1]
UI_FILES = ['README.md','REGISTRY.md','ORIGINAL.md','nginx.conf.example','nginx-multiple.conf.example','registry-backup.service.example','registry-backup.timer.example','server/Gateway.php','server/OriginalAccess.php','server/PanelPath.php','server/RegistryStore.php','server/manage_registry.php','server/provision.php','server/router.php','public/index.html']
ASSETS = ['app.css','app.js','horus.svg','cairo-panel-400.woff2','cairo-panel-700.woff2','video.min.js','video-js.min.css','NOTICE.txt','Cairo-OFL.txt','Videojs-LICENSE.txt']
DEPLOY_FILES = ['setup_hosted_panel.py','backup_hosted_registry.py','ui_ip_tls.py','original_panel.py','setup_ui_nginx.py','proxy_nginx.py']
# Only these fixed presentation assets are copied from the original GUI. The
# gateway archive retains no panel/backend source tree or arbitrary local files.
BRAND_ASSETS = ['panel-mark.svg', 'aziptv-mark.svg']
SHARED_FILES = ['runtime/ConnectProtocol.php', 'runtime/ui-shared/Branding.php']
def build(output):
    if output.exists(): raise ValueError('Choose a new output path')
    files = [ROOT/'hosted-ui'/p for p in UI_FILES] + [ROOT/'hosted-ui/public/assets'/p for p in ASSETS]
    files += [ROOT/'deployment'/p for p in DEPLOY_FILES]
    files += [ROOT/p for p in SHARED_FILES]
    files += [ROOT/'panel/src/Public/assets/admin/xcvm'/p for p in BRAND_ASSETS]
    files += [ROOT/'NOTICE.md', ROOT/'LICENSE' if (ROOT/'LICENSE').is_file() else ROOT/'panel/LICENSE']
    output.parent.mkdir(parents=True, exist_ok=True)
    with output.open('xb') as raw, gzip.GzipFile(filename='', fileobj=raw, mode='wb', mtime=0) as compressed, tarfile.open(fileobj=compressed, mode='w') as archive:
        for path in sorted(files):
            if not path.is_file() or path.is_symlink(): raise ValueError('Required regular source file missing')
            rel=path.relative_to(ROOT)
            if set(rel.parts) & {'private', 'node_modules', '__pycache__', '.runtime-state'}: raise ValueError('Private path refused')
            if path.suffix in {'.json', '.key', '.pem', '.log', '.sqlite'}: raise ValueError('State/config refused')
            name='LICENSE' if rel.as_posix()=='panel/LICENSE' else rel.as_posix()
            if rel.as_posix() in {'panel/src/Public/assets/admin/xcvm/'+asset for asset in BRAND_ASSETS}:name='hosted-ui/public/assets/'+path.name
            data=path.read_bytes();item=tarfile.TarInfo(name);item.size=len(data);item.mode=0o644;item.mtime=0;archive.addfile(item,io.BytesIO(data))
    print('UI-only archive SHA256: '+hashlib.sha256(output.read_bytes()).hexdigest())
if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--output',required=True,type=pathlib.Path);build(parser.parse_args().output)
