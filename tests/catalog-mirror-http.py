"""Real HTTP authorization/CSRF/envelope tests; no source or business database."""
import http.cookiejar,json,os,pathlib,socket,subprocess,tempfile,time,urllib.error,urllib.parse,urllib.request
ROOT=pathlib.Path(__file__).resolve().parents[1]
PHP=r'''<?php
namespace XcVm\Core\Auth { final class Authorization { public static function isFullAdmin():bool{return ($_SERVER['HTTP_X_TEST_ROLE']??'')==='admin';}} }
namespace XcVm\Domain\External {
final class CatalogMirror {
 public static function overview():array{return ['sources'=>[],'tmdb_ready'=>true];}
 public static function save(array $data):array{return ['id'=>7,'name'=>$data['name']??'','has_password'=>($data['password']??'')==='SECRET_INPUT_SENTINEL','name_rules'=>$data['name_rules']??[],'content_types'=>$data['content_types']??['live','movie','series'],'category_filter'=>$data['category_filter']??['live'=>null,'movie'=>null,'series'=>null]];}
 public static function preview(int $id):array{return ['operation'=>'preview','source_id'=>$id,'id'=>str_repeat('a',32)];}
 public static function start(int $id,string $token):array{return ['operation'=>'import','source_id'=>$id,'token_received'=>$token==='review-token'];}
 public static function sync(int $id):array{return ['operation'=>'sync','source_id'=>$id];}
 public static function schedule(int $id,int $minutes):array{if(!in_array($minutes,[0,15,60,360,1440],true))throw new \RuntimeException('MIRROR_SOURCE_INTERVAL');return ['id'=>$id,'refresh_minutes'=>$minutes,'job'=>['id'=>'UNCHANGED_JOB']];}
 public static function job(string $id):array{return ['id'=>$id,'state'=>'running'];}
 public static function categoryReview(string $id,int $offset=0,int $limit=10):array{return ['job_id'=>$id,'token'=>'category-token','offset'=>$offset,'limit'=>$limit,'pending'=>1,'total'=>1,'items'=>[['kind'=>'live','id'=>'0','source_name'=>'Source category','name'=>'Source category','status'=>'pending','position'=>1]]];}
 public static function approveCategories(string $id,array $decisions=[],bool $all=false,string $token=''):array{return ['id'=>$id,'state'=>'queued','received_decisions'=>$decisions,'received_all'=>$all,'valid_token'=>$token==='category-token'];}
 public static function previewNames(array $input):array{return \XcVm\Domain\External\Mirror\NameRules::preview($input);}
 public static function categoryOptions(array $input):array{return ['categories'=>['live'=>[['id'=>'9','name'=>'Source <literal> category','position'=>1]],'movie'=>[],'series'=>[]],'content_types'=>\XcVm\Domain\External\Mirror\Selection::normalizeTypes($input['content_types']??['live','movie','series'])];}
 public static function additionChoices():array{return ['schema'=>['kinds'=>[]],'servers'=>[],'transcode_profiles'=>[],'categories'=>['live'=>[],'movie'=>[],'series'=>[]],'bouquets'=>[],'epg'=>[]];}
 public static function additionDraft(int $id,string $jobId,string $token):array{return ['draft'=>str_repeat('d',32),'version'=>1,'source_id'=>$id,'job_id'=>$jobId,'defaults'=>['live'=>[],'movie'=>[],'series'=>[],'episode'=>[]],'default_secret_fields'=>[],'apply_existing'=>false,'state'=>'open','applied_job'=>null];}
 public static function additionItems(array $input):array{return ['draft'=>$input['draft'],'version'=>1,'offset'=>$input['offset']??0,'limit'=>$input['limit']??25,'total'=>1,'items'=>[['kind'=>'movie','id'=>'7','name'=>'Source <literal> movie','position'=>1,'categories'=>['9'],'settings'=>[],'effective'=>[],'secret_fields'=>[],'origins'=>[],'existing'=>false]]];}
 public static function additionSave(array $input):array{return ['draft'=>$input['draft'],'version'=>$input['version']+1,'source_id'=>7,'job_id'=>str_repeat('b',32),'defaults'=>['live'=>[],'movie'=>[],'series'=>[],'episode'=>[]],'default_secret_fields'=>[],'apply_existing'=>$input['apply_existing']??false,'state'=>'open','applied_job'=>null];}
 public static function additionApply(string $draft,int $version):array{return ['id'=>str_repeat('c',32),'source_id'=>7,'state'=>'queued','operation'=>'import','received_version'=>$version];}
 public static function work():array{return ['unsafe_worker_executed'=>true];}
}}
namespace {
session_start();$_SESSION['catalog_mirror_csrf']='csrf-fixture';
require '__ROOT__/panel/src/Domain/External/Mirror/NameRules.php';
require '__ROOT__/panel/src/Domain/External/Mirror/Normalizer.php';
require '__ROOT__/panel/src/Domain/External/Mirror/Selection.php';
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
            def call(sub='overview',data=None,role='admin',csrf='csrf-fixture',method='POST',raw=None,xhr=True):
                values={'sub':sub,'data':json.dumps(data or {},ensure_ascii=False) if raw is None else raw,'csrf':csrf}
                headers={'X-Test-Role':role,'Content-Type':'application/x-www-form-urlencoded'}
                if xhr:headers['X-Requested-With']='XMLHttpRequest'
                request=urllib.request.Request(f'http://127.0.0.1:{port}/api?action=catalog_mirror',data=urllib.parse.urlencode(values).encode() if method=='POST' else None,method=method,headers=headers)
                try:response=client.open(request,timeout=10)
                except urllib.error.HTTPError as error:response=error
                with response:
                    body=response.read().decode();assert 'SECRET_INPUT_SENTINEL' not in body
                    assert response.headers.get('Cache-Control')=='no-store'
                    return response.status,json.loads(body) if body else None
            for kwargs,status,code in [({'role':'reseller'},403,'MIRROR_FORBIDDEN'),({'method':'GET'},405,'MIRROR_POST_REQUIRED'),({'csrf':''},403,'MIRROR_CSRF'),({'csrf':'bad'},403,'MIRROR_CSRF'),({'sub':'work'},400,'MIRROR_INVALID_REQUEST'),({'raw':'{'},400,'MIRROR_INVALID_REQUEST'),({'sub':'preview','data':{'id':'1 OR 1=1'}},400,'MIRROR_INVALID_SOURCE'),({'sub':'status','data':{'id':[]}},400,'MIRROR_INVALID_REQUEST'),({'sub':'start','data':{'id':7}},400,'MIRROR_INVALID_REQUEST')]:
                actual,result=call(**kwargs);assert actual==status and result=={'result':False,'error':code},(kwargs,actual,result)
            print('PASS Full admin, POST, CSRF, operation allowlist and bounded typed inputs')
            for operation,data,expected in [('overview',{},'sources'),('save',{'name':'Library <literal>','password':'SECRET_INPUT_SENTINEL'},'has_password'),('preview',{'id':7},'operation'),('start',{'id':7,'token':'review-token'},'token_received'),('sync',{'id':7},'operation'),('status',{'id':'a'*32},'state')]:
                status,result=call(operation,data);assert status==200 and result['result'] is True and expected in result['data']
            print('PASS Every UI operation reaches the intended facade and secrets never enter a response')
            for minutes in [0,15,60,360,1440]:
                status,result=call('schedule',{'id':7,'refresh_minutes':minutes})
                assert status==200 and result['data']=={'id':7,'refresh_minutes':minutes,'job':{'id':'UNCHANGED_JOB'}}
            for invalid in [None,True,15.5,'360',-1,1,1441]:
                status,result=call('schedule',{'id':7,'refresh_minutes':invalid})
                assert status in [400,409] and result['result'] is False,(invalid,status,result)
            for kwargs,status,code in [({'role':'reseller'},403,'MIRROR_FORBIDDEN'),({'csrf':'bad'},403,'MIRROR_CSRF'),({'method':'GET'},405,'MIRROR_POST_REQUIRED')]:
                actual,result=call('schedule',{'id':7,'refresh_minutes':0},**kwargs)
                assert actual==status and result=={'result':False,'error':code}
            print('PASS Optional scheduling preserves active-job response, fixed intervals and admin/POST/CSRF boundaries')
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
            rules=[{'find':'SOURCE ','replace':'عميل ','scope':'all'}]
            title_input={'rules':rules,'items':[{'kind':'live','name':'Source News'}]}
            status,result=call('name_preview',title_input)
            assert status==200 and result['data']=={'items':[{'kind':'live','original':'Source News','name':'عميل News'}]}
            status,result=call('categories',{'id':0,'url':'https://fixture.invalid','username':'PRIVATE_USER','password':'SECRET_INPUT_SENTINEL','content_types':['live']})
            assert status==200 and result['data']['categories']['live'][0]['id']=='9' and result['data']['content_types']==['live']
            saved_options={'name':'Library','name_rules':rules,'content_types':['live','series'],'category_filter':{'live':['9','0'],'movie':[],'series':None}}
            status,result=call('save',dict(saved_options,password='SECRET_INPUT_SENTINEL'))
            assert status==200 and all(result['data'][key]==saved_options[key] for key in ['name_rules','content_types','category_filter'])
            for operation in ['name_preview','categories']:
                for kwargs,status,code in [({'role':'reseller'},403,'MIRROR_FORBIDDEN'),({'csrf':'bad'},403,'MIRROR_CSRF'),({'method':'GET'},405,'MIRROR_POST_REQUIRED')]:
                    actual,result=call(operation,title_input if operation=='name_preview' else {'content_types':['live']},**kwargs)
                    assert actual==status and result=={'result':False,'error':code},(operation,kwargs,actual,result)
                actual,result=call(operation,title_input if operation=='name_preview' else {},xhr=False)
                assert actual==200 and result is None,'Non-XHR requests cannot execute a facade operation'
            for operation,data,expected in [
                ('save',{'name_rules':{}},'MIRROR_NAME_RULES'),
                ('save',{'name_rules':None},'MIRROR_NAME_RULES'),
                ('save',{'content_types':{}},'MIRROR_CONTENT_TYPES'),
                ('save',{'category_filter':[]},'MIRROR_CATEGORY_FILTER'),
                ('save',{'category_filter':{'live':{}}},'MIRROR_CATEGORY_FILTER'),
                ('save',{'category_filter':{'episode':None}},'MIRROR_CATEGORY_FILTER'),
                ('name_preview',{'rules':{},'items':[]},'MIRROR_NAME_RULES'),
                ('name_preview',{'rules':[],'items':{}},'MIRROR_NAME_PREVIEW'),
                ('categories',{'content_types':'live'},'MIRROR_CONTENT_TYPES'),
            ]:
                actual,result=call(operation,data);assert actual==400 and result=={'result':False,'error':expected},(operation,actual,result)
            status,result=call('name_preview',{'rules':[],'items':[{'kind':'category','name':'Invalid kind'}]})
            assert status==409 and result=={'result':False,'error':'MIRROR_NAME_PREVIEW'}
            status,result=call('save',raw='[]');assert status==400 and result['error']=='MIRROR_INVALID_REQUEST'
            status,result=call('save',raw=json.dumps({'padding':'x'*131073}));assert status==400 and result['error']=='MIRROR_INVALID_REQUEST'
            maximal={'name_rules':[{'find':'😀'*128,'replace':'ع'*128,'scope':'all'} for _ in range(25)],'content_types':['live','movie','series'],'category_filter':{kind:[str(900000000000000000+n) for n in range(500)] for kind in ['live','movie','series']}}
            assert len(json.dumps(maximal,ensure_ascii=False).encode())<=131072
            status,result=call('save',maximal);assert status==200 and len(result['data']['name_rules'])==25
            print('PASS Preview/category actions enforce full-admin, CSRF, POST/XHR and exact JSON list/object shapes; valid Unicode options fit the bounded body')
            draft='d'*32
            addition_calls=[('addition_choices',{},'schema'),('addition_draft',{'id':7,'job_id':'b'*32,'token':'preview-token'},'draft'),
                ('addition_items',{'draft':draft,'kind':'movie','offset':0,'limit':25,'search':'literal'},'items'),
                ('addition_save',{'draft':draft,'version':1,'defaults':{'live':{},'movie':{},'series':{},'episode':{}},'items':[{'kind':'movie','id':'7','settings':{'name':'Client movie'},'clear_secrets':[]}],'apply_existing':False},'version'),
                ('addition_apply',{'draft':draft,'version':2},'operation')]
            for operation,data,key in addition_calls:
                status,result=call(operation,data);assert status==200 and result['result'] is True and key in result['data'],(operation,status,result)
                for kwargs,expected,code in [({'role':'reseller'},403,'MIRROR_FORBIDDEN'),({'csrf':'bad'},403,'MIRROR_CSRF'),({'method':'GET'},405,'MIRROR_POST_REQUIRED')]:
                    actual,result=call(operation,data,**kwargs);assert actual==expected and result=={'result':False,'error':code},(operation,kwargs,actual,result)
                actual,result=call(operation,data,xhr=False);assert actual==200 and result is None,(operation,'non-XHR executed')
            malformed_additions=[
                ('addition_draft',{'id':7,'job_id':[],'token':'preview-token'}),
                ('addition_items',{'draft':draft,'kind':'unknown'}),
                ('addition_items',{'draft':draft,'limit':51}),
                ('addition_items',{'draft':draft,'offset':-1}),
                ('addition_items',{'draft':draft,'customized':'true'}),
                ('addition_save',{'draft':draft,'version':True}),
                ('addition_save',{'draft':draft,'version':1,'defaults':[]}),
                ('addition_save',{'draft':draft,'version':1,'defaults':{'live':[]}}),
                ('addition_save',{'draft':draft,'version':1,'defaults':{'unknown':{}}}),
                ('addition_save',{'draft':draft,'version':1,'items':{}}),
                ('addition_save',{'draft':draft,'version':1,'items':[{'kind':'movie','id':'7','settings':[]}]}),
                ('addition_save',{'draft':draft,'version':1,'items':[{'kind':'movie','id':'7','settings':{},'clear_secrets':{}}]}),
                ('addition_save',{'draft':draft,'version':1,'items':[{'kind':'movie','id':str(i+1),'settings':{}} for i in range(51)]}),
                ('addition_save',{'draft':draft,'version':1,'clear_default_secrets':[]}),
                ('addition_save',{'draft':draft,'version':1,'apply_existing':'false'}),
                ('addition_apply',{'draft':'../invalid','version':1}),
                ('addition_apply',{'draft':draft,'version':0}),
            ]
            for operation,data in malformed_additions:
                status,result=call(operation,data);assert status==400 and result['result'] is False and result['error'].startswith('MIRROR_'),(operation,data,status,result)
            status,result=call('addition_save',{'draft':draft,'version':1,'items':[{'kind':'movie','id':'7','settings':None}]})
            assert status==200 and result['result'] is True,'Removing an item override is a deliberate null, not a malformed empty list'
            print('PASS Addition actions keep admin/POST/XHR/CSRF gates, object/list identity, bounded paging and explicit inherit semantics')
        finally:
            process.terminate();process.wait(timeout=5)

# The GUI bridge denies worker-only/public helpers even to a full administrator.
with tempfile.TemporaryDirectory(prefix='catalog-mirror-rpc-') as directory:
    fixture=pathlib.Path(directory)/'rpc.php'
    fixture.write_text(r'''<?php
namespace XcVm\Domain\External {final class CatalogMirror {public static function overview():array{return ['ok'=>true];}public static function categoryReview(string $id,int $offset=0,int $limit=10):array{return ['review'=>$id];}public static function approveCategories(string $id,array $decisions=[],bool $all=false,string $token=''):array{return ['approved'=>$id];}public static function previewNames(array $input):array{return ['preview'=>true];}public static function categoryOptions(array $input):array{return ['categories'=>true];}public static function additionChoices():array{return ['addition'=>true];}public static function additionDraft(int $id,string $job,string $token):array{return ['addition'=>true];}public static function additionItems(array $input):array{return ['addition'=>true];}public static function additionSave(array $input):array{return ['addition'=>true];}public static function additionApply(string $draft,int $version):array{return ['addition'=>true];}public static function work():array{throw new \LogicException('WORKER_EXECUTED');}}}
namespace {require '__ROOT__/runtime/ui-main/Services.php';$r=new \ReflectionClass(\Horus\Ui\Main\Services::class);$service=$r->newInstanceWithoutConstructor();$r->getProperty('allowed')->setValue($service,['XcVm\\Domain\\External\\CatalogMirror'=>true]);
$r->getProperty('uiRoot')->setValue($service,'');$r->getProperty('mainRoot')->setValue($service,'/fixture-main');
foreach(['work','store','pdo','forcedProxy','sourceOptions'] as $method){try{$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>$method,'args'=>[]]);throw new \LogicException('UNSAFE_METHOD_ALLOWED');}catch(\InvalidArgumentException $e){if($e->getMessage()!=='BACKEND_METHOD_DENIED')throw $e;}}
$value=$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>'overview','args'=>[]]);if(($value['result']['ok']??false)!==true)throw new \RuntimeException('READ_COMMAND_DENIED');foreach(['categoryReview','approveCategories'] as $method){$value=$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>$method,'args'=>[str_repeat('a',32)]]);if(!in_array(str_repeat('a',32),$value['result'],true))throw new \RuntimeException('APPROVAL_COMMAND_DENIED');}foreach(['previewNames','categoryOptions'] as $method){$value=$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>$method,'args'=>[[]]]);if(!in_array(true,$value['result'],true))throw new \RuntimeException('SOURCE_OPTION_COMMAND_DENIED');}foreach(['additionChoices'=>[],'additionDraft'=>[7,str_repeat('b',32),'preview-token'],'additionItems'=>[[]],'additionSave'=>[[]],'additionApply'=>[str_repeat('d',32),1]] as $method=>$args){$value=$service->run('service.call',['class'=>'XcVm\\Domain\\External\\CatalogMirror','method'=>$method,'args'=>$args]);if(($value['result']['addition']??false)!==true)throw new \RuntimeException('ADDITION_COMMAND_DENIED');}echo 'PASS GUI bridge exports user commands and refuses worker/internal entry points'.PHP_EOL;}
'''.replace('__ROOT__',ROOT.as_posix().replace("'","\\'")),encoding='utf-8')
    result=subprocess.run(['php',str(fixture)],capture_output=True,text=True,timeout=15)
    if result.returncode:raise RuntimeError(result.stdout+result.stderr)
    print(result.stdout.strip())
