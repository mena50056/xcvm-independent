"""Build original GUI PHP, templates and assets without customer MAIN state/binaries."""
import argparse,gzip,hashlib,io,json,os,pathlib,subprocess,tarfile,tempfile
ROOT=pathlib.Path(__file__).resolve().parents[1]
DATA={'config','tmp','content','signals','storage','backups','bin','modules_archives','.module_backups'}
FORBIDDEN={'.git','node_modules','private','.runtime-state','__pycache__'}
def sources():
    for name in ['hosted-ui/server/UsageGuide.php','hosted-ui/public/assets/usage-guide.js','hosted-ui/public/assets/usage-guide.css']:
        yield name,ROOT/name
    for folder in ['panel/src','hosted-ui/full','hosted-ui/control','hosted-ui/lifecycle','hosted-ui/manager','hosted-ui/maintenance','runtime/ui-shared']:
        base=ROOT/folder
        for directory,dirs,names in os.walk(base,followlinks=False):
            dirs[:]=sorted(d for d in dirs if d not in FORBIDDEN and not (folder=='panel/src' and pathlib.Path(directory)==base and d in DATA) and not (pathlib.Path(directory)/d).is_symlink())
            for name in sorted(names):
                file=pathlib.Path(directory)/name;rel=file.relative_to(ROOT)
                if file.is_symlink() or not file.is_file() or file.suffix.lower() in {'.key','.enc','.pem','.log','.sqlite','.pyc','.sql'}:continue
                yield rel.as_posix(),file
    for name in ['hosted-ui/server/Gateway.php','hosted-ui/server/PanelPath.php','hosted-ui/server/RegistryStore.php','hosted-ui/server/manage_registry.php','runtime/StaticAssets.php','runtime/ConnectProtocol.php','deployment/repository.json','deployment/setup_full_ui.py','deployment/setup_hosted_panel.py','hosted-ui/FULL.md','hosted-ui/LIFECYCLE.md','deployment/lifecycle_remote.py','deployment/setup_lifecycle.php','hosted-ui/public/assets/horus.svg','hosted-ui/public/assets/cairo-panel-400.woff2','hosted-ui/public/assets/cairo-panel-700.woff2','hosted-ui/public/assets/Cairo-OFL.txt','NOTICE.md']:
        yield name,ROOT/name
    for name in ['deployment/setup_manager.py','deployment/setup_manager_monitor.py','deployment/manage_manager.php','deployment/manager_pool.py','hosted-ui/MANAGER.md']:
        yield name,ROOT/name
    yield 'LICENSE',ROOT/'LICENSE' if (ROOT/'LICENSE').is_file() else ROOT/'panel/LICENSE'
    yield 'hosted-ui/MIGRATION.md',ROOT/'hosted-ui/MIGRATION.md'
    yield 'hosted-ui/MAINTENANCE.md',ROOT/'hosted-ui/MAINTENANCE.md'
    for name in ['maintenance_coordinator.py','maintenance_runtime.py','signed_release.py','setup_maintenance.py','tenant_ui.py','update_worker.py','node_update.py','platforms.py']:
        yield 'deployment/'+name,ROOT/'deployment'/name
def build(output,php='php',release=None):
    output=pathlib.Path(output)
    if output.exists():raise ValueError('Use a new output archive')
    files=list(sources());manifest={}
    output.parent.mkdir(parents=True,exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='horus-ui-build-') as directory:
        generated=pathlib.Path(directory)/'generated-proxies'
        subprocess.run([php,str(ROOT/'deployment/build_ui_proxies.php'),'--out',str(generated)],check=True)
        files.extend(('generated-proxies/'+p.name,p) for p in sorted(generated.iterdir()))
        try:
            with output.open('xb') as raw,gzip.GzipFile(filename='',fileobj=raw,mode='wb',mtime=0) as gz,tarfile.open(fileobj=gz,mode='w',format=tarfile.GNU_FORMAT) as archive:
                for name,file in files:
                    data=file.read_bytes();manifest[name]=hashlib.sha256(data).hexdigest();item=tarfile.TarInfo(name);item.size=len(data);item.mode=0o644;item.mtime=0;archive.addfile(item,io.BytesIO(data))
                metadata={'schema':1,'role':'original-gui-php','main_html_relay':False,'backups_stored_on':'MAIN','source_sha256':manifest}
                if release is not None:metadata['release']=release
                data=json.dumps(metadata,sort_keys=True).encode();item=tarfile.TarInfo('full-ui-source.json');item.size=len(data);item.mode=0o644;archive.addfile(item,io.BytesIO(data))
        except BaseException:
            output.unlink(missing_ok=True);raise
    print('Original GUI archive SHA256: '+hashlib.sha256(output.read_bytes()).hexdigest())
if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--output',required=True,type=pathlib.Path);parser.add_argument('--php',default='php');args=parser.parse_args();build(args.output,args.php)
