import contextlib, importlib.util, json, os, pathlib, re, shutil, socket, subprocess, tarfile, tempfile, time, urllib.error, urllib.request
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('hosted_build',ROOT/'deployment/build_hosted_ui.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
with tempfile.TemporaryDirectory(prefix='horus-ui-package-') as tmp:
    work=pathlib.Path(tmp);source=work/'source';shutil.copytree(ROOT/'hosted-ui',source/'hosted-ui');(source/'runtime').mkdir();shutil.copyfile(ROOT/'runtime/ConnectProtocol.php',source/'runtime/ConnectProtocol.php');shutil.copyfile(ROOT/'LICENSE' if (ROOT/'LICENSE').is_file() else ROOT/'panel/LICENSE',source/'LICENSE');shutil.copyfile(ROOT/'NOTICE.md',source/'NOTICE.md');(source/'deployment').mkdir()
    for name in module.DEPLOY_FILES:shutil.copyfile(ROOT/'deployment'/name,source/'deployment'/name)
    for name in module.SHARED_FILES:
        target=source/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/name,target)
    for name in module.BRAND_ASSETS:
        relative=pathlib.Path('panel/src/Public/assets/admin/xcvm')/name;target=source/relative;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(ROOT/relative,target)
    (source/'hosted-ui/server/accidental-credentials.txt').write_text('DO-NOT-DISTRIBUTE');module.ROOT=source;archive=work/'ui.tar.gz';module.build(archive)
    with tarfile.open(archive) as bundle:
        names=set(bundle.getnames());assert names==set(['hosted-ui/'+p for p in module.UI_FILES]+['hosted-ui/public/assets/'+p for p in module.ASSETS+module.BRAND_ASSETS]+['deployment/'+p for p in module.DEPLOY_FILES]+module.SHARED_FILES+['LICENSE','NOTICE.md'])
        assert not any('DO-NOT-DISTRIBUTE' in bundle.extractfile(name).read().decode(errors='ignore') for name in names)
        assert 'runtime/HostedStreams.php' not in names and not any('panel/src' in name for name in names)
        for name in module.BRAND_ASSETS:assert bundle.extractfile('hosted-ui/public/assets/'+name).read()==(ROOT/'panel/src/Public/assets/admin/xcvm'/name).read_bytes()
        installed=work/'installed';bundle.extractall(installed,filter='data')
    try:module.build(archive)
    except ValueError:pass
    else:raise AssertionError('Existing distribution overwritten')
    print('PASS Allowlisted UI-only distribution contains notices, no private state or customer backend')

    @contextlib.contextmanager
    def gateway(panel,brand=None):
        state=work/('state-'+panel);state.mkdir(mode=0o700)
        if brand is not None:(state/'branding.json').write_text(json.dumps(brand),encoding='utf-8')
        with socket.socket() as listener:listener.bind(('127.0.0.1',0));port=listener.getsockname()[1]
        with (state/'php.log').open('wb') as log:
            process=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{port}',str(installed/'hosted-ui/server/router.php')],env=dict(os.environ,HORUS_UI_STATE=str(state),HORUS_UI_BASE_PATH='/'+panel),stdout=log,stderr=log)
            origin=f'http://127.0.0.1:{port}'
            try:
                for _ in range(100):
                    if process.poll() is not None:raise AssertionError('Packaged gateway exited')
                    try:
                        with socket.create_connection(('127.0.0.1',port),.2):break
                    except OSError:time.sleep(.05)
                yield origin
            finally:process.terminate();process.wait(timeout=5)

    for panel,brand,mark in [('AZIPTV',{'schema':1,'panel':'AZIPTV','name':'AZIPTV','mark':'aziptv'},'aziptv-mark.svg'),('SER2',None,'panel-mark.svg')]:
        with gateway(panel,brand) as origin:
            with urllib.request.urlopen(origin+'/'+panel+'/streams') as response:html=response.read().decode()
            assert '<title>'+panel+' — إدارة البث</title>' in html and 'مرحبًا بك في '+panel in html
            assert '@@' not in html and 'HORUS' not in html and 'حورس' not in html and 'Horus' not in html
            logo=re.search(r'<link rel="icon" href="([^"]+)"',html).group(1)
            assert re.fullmatch('/'+panel+r'/assets/'+re.escape(mark)+r'\?v=[a-f0-9]{12}',logo)
            with urllib.request.urlopen(origin+logo) as response:assert response.headers.get_content_type()=='image/svg+xml' and response.read()==(ROOT/'panel/src/Public/assets/admin/xcvm'/mark).read_bytes()
            with urllib.request.urlopen(origin+'/'+panel+'/assets/NOTICE.txt') as response:assert response.read()==(ROOT/'hosted-ui/public/assets/NOTICE.txt').read_bytes()
            for asset in ['branding.json','unapproved.svg']:
                try:urllib.request.urlopen(origin+'/'+panel+'/assets/'+asset)
                except urllib.error.HTTPError as error:assert error.code==404
                else:raise AssertionError('Non-public gateway asset exposed')
        print('PASS Standalone gateway package renders '+panel+' before JavaScript, serves its exact logo, preserves notices and rejects private assets')
