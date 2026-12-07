"""Real HTTP authorization/CSRF/envelope tests; no source or business database."""
import http.cookiejar,json,os,pathlib,socket,subprocess,tempfile,time,urllib.error,urllib.parse,urllib.request
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=r'''<?php
namespace XcVm\Core\Auth { final class Authorization { public static function isFullAdmin():bool{return ($_SERVER['HTTP_X_TEST_ROLE']??'')==='admin';}} }
namespace XcVm\Domain\External {
final class CatalogMirror {
 public static function overview():array{return ['sources'=>[],'tmdb_ready'=>true];}
 public static function save(array $data):array{return ['id'=>7,'name'=>$data['name']??'','has_password'=>($data['password']??'')==='SECRET_INPUT_SENTINEL'];}
 public static function preview(int $id):array{return ['operation'=>'preview','source_id'=>$id,'id'=>str_repeat('a',32)];}
 public static function start(int $id,string $token):array{return ['operation'=>'import','source_id'=>$id,'token_received'=>$token==='review-token'];}
 public static function sync(int $id):array{return ['operation'=>'sync','source_id'=>$id];}
 public static function job(string $id):array{return ['id'=>$id,'state'=>'running'];}
 public static function categoryReview(string $id,int $offset=0,int $limit=10):array{return ['job_id'=>$id,'token'=>'category-token','offset'=>$offset,'limit'=>$limit,'pending'=>1,'total'=>1,'items'=>[['kind'=>'live','id'=>'0','source_name'=>'Source category','name'=>'Source category','status'=>'pending','position'=>1]]];}
 public static function approveCategories(string $id,array $decisions=[],bool $all=false,string $token=''):array{return ['id'=>$id,'state'=>'queued','received_decisions'=>$decisions,'received_all'=>$all,'valid_token'=>$token==='category-token'];}
 public static function work():array{return ['unsafe_worker_executed'=>true];}
}}
namespace {
session_start();$_SESSION['catalog_mirror_csrf']='csrf-fixture';
require '__ROOT__/panel/src/Public/Controllers/Admin/Ajax/BaseAjaxController.php';
require '__ROOT__/panel/src/Public/Controllers/Admin/Ajax/CatalogMirrorAjaxController.php';
(new \XcVm\Public\Controllers\Admin\Ajax\CatalogMirrorAjaxController())->index();
}
'''
with tempfile.TemporaryDirectory(prefix='catalog-mirror-http-') as directory:
    work=pathlib.Path(directory);router=work/'router.php';router.write_text(PHP.replace('__ROOT__',ROOT.as_posix().replace("'","\\'")),encoding='utf-8')
    with socket.socket() as listener:listener.bind(('127.0.0.1',0));port=listener.getsockname()[1]
    with (work/'php.log').open('wb') as log:
        process=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{port}',str(router)],stdout=log,stderr=log)
        try:
            for _ in range(100):
                if process.poll() is not None:raise RuntimeError('Fixture server stopped')
                try:
                    with socket.create_connection(('127.0.0.1',port),.2):break
                except OSError:time.sleep(.05)
            else:raise RuntimeError('Fixture readiness timeout')
            client=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            def call(sub='overview',data=None,role='admin',csrf='csrf-fixture',method='POST',raw=None):
                values={'sub':sub,'data':json.dumps(data or {}) if raw is None else raw,'csrf':csrf}
                request=urllib.request.Request(f'http://127.0.0.1:{port}/api?action=catalog_mirror',data=urllib.parse.urlencode(values).encode() if method=='POST' else None,method=method,headers={'X-Test-Role':role,'X-Requested-With':'XMLHttpRequest','Content-Type':'application/x-www-form-urlencoded'})
                try:response=client.open(request,timeout=10)
                except urllib.error.HTTPError as error:response=error
                with response:
                    body=response.read().decode();assert 'SECRET_INPUT_SENTINEL' not in body
                    assert response.headers.get('Cache-Control')=='no-store'
                    return response.status,json.loads(body)
            for kwargs,status,code in [({'role':'reseller'},403,'MIRROR_FORBIDDEN'),({'method':'GET'},405,'MIRROR_POST_REQUIRED'),({'csrf':''},403,'MIRROR_CSRF'),({'csrf':'bad'},403,'MIRROR_CSRF'),({'sub':'work'},400,'MIRROR_INVALID_REQUEST'),({'raw':'{'},400,'MIRROR_INVALID_REQUEST'),({'sub':'preview','data':{'id':'1 OR 1=1'}},400,'MIRROR_INVALID_SOURCE'),({'sub':'status','data':{'id':[]}},400,'MIRROR_INVALID_REQUEST'),({'sub':'start','data':{'id':7}},400,'MIRROR_INVALID_REQUEST')]:
                actual,result=call(**kwargs);assert actual==status and result=={'result':False,'error':code},(kwargs,actual,result)
            print('PASS Full admin, POST, CSRF, operation allowlist and bounded typed inputs')
            for operation,data,expected in [('overview',{},'sources'),('save',{'name':'Library <literal>','password':'SECRET_INPUT_SENTINEL'},'has_password'),('preview',{'id':7},'operation'),('start',{'id':7,'token':'review-token'},'token_received'),('sync',{'id':7},'operation'),('status',{'id':'a'*32},'state')]:
                status,result=call(operation,data);assert status==200 and result['result'] is True and expected in result['data']
            print('PASS Every UI operation reaches the intended facade and secrets never enter a response')
            job='a'*32
            decision={'kind':'live','id':'0','name':'Approved <literal> name'}
            status,result=call('review_categories',{'id':job,'offset':0,'limit':10})
            assert status==200 and result['data']['job_id']==job and result['data']['items'][0]['id']=='0'
            status,result=call('approve_categories',{'id':job,'token':'category-token','decisions':[decision],'all':True})
            assert status==200 and result['data']['received_decisions']==[decision] and result['data']['received_all'] is True and result['data']['valid_token'] is True
            status,result=call('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,id=0)]})
            assert status==200 and result['data']['received_decisions']==[decision] and result['data']['received_all'] is False
            for sub,data,expected in [
                ('review_categories',{'id':'not-a-job'},'MIRROR_INVALID_REVIEW'),
                ('review_categories',{'id':job,'offset':True},'MIRROR_INVALID_REVIEW'),
                ('review_categories',{'id':job,'offset':-1},'MIRROR_INVALID_REVIEW'),
                ('review_categories',{'id':job,'limit':51},'MIRROR_INVALID_REVIEW'),
                ('review_categories',{'id':job,'limit':[]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job},'MIRROR_INVALID_REQUEST'),
                ('approve_categories',{'id':job,'token':'category-token'},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','all':'false'},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','all':True,'decisions':{}},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,kind='episode')]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,id='1 OR 1=1')]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,name=[])]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,name='x'*1025)]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,target_id=17)]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[decision,decision]},'MIRROR_INVALID_REVIEW'),
                ('approve_categories',{'id':job,'token':'category-token','decisions':[dict(decision,id=str(n+1)) for n in range(11)]},'MIRROR_INVALID_REVIEW'),
            ]:
                actual,result=call(sub,data);assert actual==400 and result=={'result':False,'error':expected},(sub,data,actual,result)
            for operation in ['review_categories','approve_categories']:
                for kwargs,status,code in [({'role':'reseller'},403,'MIRROR_FORBIDDEN'),({'csrf':'bad'},403,'MIRROR_CSRF'),({'method':'GET'},405,'MIRROR_POST_REQUIRED')]:
                    actual,result=call(operation,{'id':job,'token':'category-token','all':True},**kwargs)
                    assert actual==status and result=={'result':False,'error':code},(operation,kwargs,actual,result)
            print('PASS Category approval endpoints keep full-admin/CSRF/POST gates, typed pagination, bounded names and exact decision shapes')
        finally:
            process.terminate();process.wait(timeout=5)

# The GUI bridge denies worker-only/public helpers even to a full administrator.
with tempfile.TemporaryDirectory(prefix='catalog-mirror-rpc-') as directory:
    fixture=pathlib.Path(directory)/'rpc.php'
    fixture.write_text(r'''<?php
namespace XcVm\Domain\External {final class CatalogMirror {public static function overview():array{return ['ok'=>true];}public static function categoryReview(string $id,int $offset=0,int $limit=10):array{return ['review'=>$id];}public static function approveCategories(string $id,array $decisions=[],bool $all=false,string $token=''):array{return ['approved'=>$id];}public static function work():array{throw new \LogicException('WORKER_EXECUTED');}}}
namespace {require '__ROOT__/runtime/ui-main/Services.php';$r=new \ReflectionClass(\Horus\Ui\Main\Services::class);$service=$r->newInstanceWithoutConstructor();$r->getProperty('allowed')->setValue($service,['XcVm\\Domain\\External\\CatalogMirror'=>true]);
$r->getProperty('uiRoot')->setValue($service,'');$r->getProperty('mainRoot')->setValue($service,'/fixture-main');
foreach(['work','store','pdo','forcedProxy'] as $method){try{$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>$method,'args'=>[]]);throw new \LogicException('UNSAFE_METHOD_ALLOWED');}catch(\InvalidArgumentException $e){if($e->getMessage()!=='BACKEND_METHOD_DENIED')throw $e;}}
$value=$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>'overview','args'=>[]]);if(($value['result']['ok']??false)!==true)throw new \RuntimeException('READ_COMMAND_DENIED');foreach(['categoryReview','approveCategories'] as $method){$value=$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>$method,'args'=>[str_repeat('a',32)]]);if(!in_array(str_repeat('a',32),$value['result'],true))throw new \RuntimeException('APPROVAL_COMMAND_DENIED');}echo 'PASS GUI bridge exports user commands and refuses worker/internal entry points'.PHP_EOL;}
'''.replace('__ROOT__',ROOT.as_posix().replace("'","\\'")),encoding='utf-8')
    result=subprocess.run(['php',str(fixture)],capture_output=True,text=True,timeout=15)
    if result.returncode:raise RuntimeError(result.stdout+result.stderr)
    print(result.stdout.strip())
