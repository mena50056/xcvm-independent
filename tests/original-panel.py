import importlib.util,json,pathlib,subprocess,tempfile,os,sys
ROOT=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('original_panel',ROOT/'deployment/original_panel.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
sys.path.insert(0,str(ROOT/'deployment'));from setup_ui_nginx import service_override,nginx_configuration
override=service_override('/opt/horus-ui/runtime/nginx/bin/nginx','/etc/nginx/horus-ui-main.conf');assert 'ExecStartPre=\nExecStartPre=' in override and 'ExecReload=\nExecReload=' in override and 'ollama' not in override
assert nginx_configuration('include /etc/nginx/modules-enabled/*.conf;\nhttp {include fastcgi_params;}')=='\nhttp {include fastcgi_params;}'
try:service_override('/unsafe;command','/etc/nginx/config')
except ValueError:pass
else:raise AssertionError('Unsafe UI runtime path accepted')
config=module.configuration('SER1','/opt/horus-ui/app','https://192.0.2.3','a'*64)
for token in ['auth_request /__horus_original_SER1','internal;','proxy_ssl_verify on;','proxy_next_upstream off;','/SER1/; Secure; SameSite=Strict','proxy_set_header X-Horus-Original-Viewer $remote_addr','sub_filter \'/horus_xc/\' \'/SER1/\''] :assert token in config
for args in [('SER1;return 200','/app','https://192.0.2.3','a'*64),('SER1','/app','http://192.0.2.3','a'*64),('SER1','/app','https://user:password@example.com','a'*64),('SER1','/app','https://example.com/path','a'*64),('SER1','/app','https://example.com','unsafe;')]:
 try:module.configuration(*args)
 except ValueError:pass
 else:raise AssertionError('Unsafe relay configuration accepted')
with tempfile.TemporaryDirectory(prefix='horus-original-access-') as tmp:
 state=pathlib.Path(tmp);state.chmod(0o700)
 def write(name,data):
  file=state/name;file.write_text(json.dumps(data));file.chmod(0o600)
 write('config.json',{'origin':'https://ui.example','base_path':'/SER1'})
 write('original.json',{'main_url':'https://192.0.2.3','base_path':'/SER1','subscription_account':'admin'})
 account={'enabled':True,'starts':1,'expires':4102444800,'main_url':'https://192.0.2.3'}
 def check(context='1',origin='https://ui.example'):
  code='$_SERVER["HORUS_ORIGINAL_ACCESS"]='+json.dumps(context)+';$_SERVER["HTTP_ORIGIN"]='+json.dumps(origin)+';require '+json.dumps(str(ROOT/'hosted-ui/server/OriginalAccess.php'))+';echo http_response_code();'
  return subprocess.check_output(['php','-r',code],env=dict(os.environ,HORUS_UI_STATE=str(state),HORUS_UI_BASE_PATH='/SER1'),text=True).strip()
 write('accounts.json',{'admin':account});assert check()=='204';assert check('0')=='404';assert check(origin='https://attacker.example')=='403'
 for change in [{'expires':1},{'enabled':False},{'starts':4102444800},{'main_url':'https://wrong.example'}]:
  write('accounts.json',{'admin':dict(account,**change)});assert check()=='403'
 write('accounts.json',{'admin':account});app=state/'app';(app/'hosted-ui/server').mkdir(parents=True);(app/'hosted-ui/server/OriginalAccess.php').write_text('<?php')
 settings=state/'settings.json';settings.write_text(json.dumps({'panel':'SER1','app':str(app),'main':'https://192.0.2.3','secret':'b'*64}));settings.chmod(0o600);fragment=state/'SER1.conf'
 module.install('ui',settings,state,fragment);assert fragment.stat().st_mode&0o777==0o600;assert json.loads((state/'original.json').read_text())['main_url']==account['main_url']
 module.install('ui',settings,state,fragment);assert list(state.glob('SER1.conf.before-original-*'));assert not list(state.glob('SER1.conf.before-original-*.conf'))
 settings.write_text(json.dumps({'ui_origin':'https://ui.example','peer_ips':['192.0.2.10'],'secret':'b'*64}));module.install('main',settings,state);assert (state/'original-ui.json').stat().st_mode&0o777==0o600
 settings.chmod(0o644)
 try:module.install('main',settings,state)
 except ValueError:pass
 else:raise AssertionError('Public key settings were accepted')
print('PASS Original-page relay TLS/config injection, per-panel subscription/pairing and Origin checks')
