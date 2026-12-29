<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/Migration/LegacyMasterRequest.php';
use XcVm\Domain\Migration\LegacyMasterRequest;

$key='synthetic-fixture-key-only';$tests=0;
$referenceXor=static function(string $data,string $key):string{$out='';for($i=0;$i<strlen($data);$i++)$out.=$data[$i]^$key[$i%strlen($key)];return $out;};
$frame=static fn(string $json):string=>strtr(base64_encode($referenceXor($json,$key)),['+'=>'!','/'=>')','='=>'(']);
$base=['mode'=>'active','code'=>' 00MiXeD9 ','mac'=>'AA:bb:00:11:22:33','sn'=>' SN-001 ','model'=>'جهاز تجريبي'];
$check=static function(bool $ok,string $label)use(&$tests):void{if(!$ok)throw new RuntimeException('Legacy codec mismatch: '.$label);$tests++;};
$reject=static function(string $payload,string $expected,string $testKey='synthetic-fixture-key-only')use($check):void{try{LegacyMasterRequest::parseEncoded($payload,$testKey);}catch(RuntimeException $error){$check($error->getMessage()===$expected,'rejected malformed request');return;}throw new RuntimeException('Malformed legacy request accepted');};
$json=json_encode($base,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$original=serialize($base);
$check(LegacyMasterRequest::parseEncoded($frame($json),$key)===$base&&serialize($base)===$original,'reference request and exact strings');
foreach(['active','app_active','category','channel','movie','series','episode'] as $mode){$request=array_replace($base,['mode'=>$mode]);$check(LegacyMasterRequest::parseEncoded($frame(json_encode($request,JSON_THROW_ON_ERROR)),$key)===$request,'allowed legacy mode');}
$selectors=$base+['cat_id'=>'0001','cat_type'=>'live','id'=>2,'series_id'=>'3','from'=>0,'lenght'=>'0010'];
$check(LegacyMasterRequest::parseEncoded($frame(json_encode($selectors,JSON_THROW_ON_ERROR)),$key)===$selectors,'selector values and types preserved');
$minimal=$base;unset($minimal['model']);$minimal['mac']=$minimal['sn']='';$check(LegacyMasterRequest::parseEncoded($frame(json_encode($minimal)),$key)===$minimal,'optional model and empty identifiers');
foreach([0,123,PHP_INT_MAX] as $numeric){$request=array_replace($base,['code'=>$numeric]);$parsed=LegacyMasterRequest::parseEncoded($frame(json_encode($request,JSON_THROW_ON_ERROR)),$key);$check($parsed===$request&&is_int($parsed['code'])&&(string)$parsed['code']===(string)$numeric,'integer code preserved with lookup cast outside parser');}
$response=['status'=>200,'message'=>'تجربة','items'=>[['id'=>1,'enabled'=>true],null]];$before=serialize($response);
$encoded=LegacyMasterRequest::encodeResponse($response,$key);$check($encoded===$referenceXor(json_encode($response,JSON_THROW_ON_ERROR),$key)&&serialize($response)===$before,'raw response framing and source preservation');
$check(json_decode($referenceXor($encoded,$key),true,512,JSON_THROW_ON_ERROR)===$response,'legacy response interoperability');
foreach(['','@@==',"AAAA\n",'AAAA=','AAAA!','AB((','AAAA===='] as $bad)$reject($bad,'LEGACY_MASTER_BASE64');
$reject($frame('{"mode":'),'LEGACY_MASTER_JSON');$reject($frame('[]'),'LEGACY_MASTER_OBJECT');
$reject($frame('{"mode":"active","mode":"movie","code":"fixed","mac":"","sn":""}'),'LEGACY_MASTER_DUPLICATE_FIELD');
$reject($frame('{"mo\u0064e":"active","mode":"movie","code":"fixed","mac":"","sn":""}'),'LEGACY_MASTER_DUPLICATE_FIELD');
foreach(['password','username','import_scope','scope','namespace','source_namespace','_active_v2_section_id','unknown'] as $field)$reject($frame(json_encode($base+[$field=>'forbidden'])),'LEGACY_MASTER_FIELD');
foreach([true,null,1.5,[],(object)['nested'=>1]] as $bad)$reject($frame(json_encode(array_replace($base,['code'=>$bad]))),'LEGACY_MASTER_TYPE');
foreach(["bad\0code","bad\ncode","bad\tcode","bad\x7fcode","bad\u{0085}code"] as $bad)$reject($frame(json_encode(array_replace($base,['code'=>$bad]))),'LEGACY_MASTER_VALUE');
$request=$base;unset($request['sn']);$reject($frame(json_encode($request)),'LEGACY_MASTER_REQUIRED');
$reject($frame(json_encode(array_replace($base,['mode'=>'ACTIVE']))),'LEGACY_MASTER_MODE');
$reject($frame(json_encode(array_replace($base,['code'=>'']))),'LEGACY_MASTER_CODE');
$reject($frame(json_encode(array_replace($base,['code'=>str_repeat('x',256)]))),'LEGACY_MASTER_CODE');
$reject($frame(json_encode(array_replace($base,['code'=>-1]))),'LEGACY_MASTER_CODE');
$reject($frame('{"mode":"active","code":9223372036854775808,"mac":"","sn":""}'),'LEGACY_MASTER_TYPE');
$reject($frame(json_encode($base+['from'=>-1])),'LEGACY_MASTER_SELECTOR');
$reject($frame(json_encode($base+['id'=>'1e3'])),'LEGACY_MASTER_SELECTOR');
$reject(str_repeat('A',21852),'LEGACY_MASTER_BASE64');$reject($frame($json),'LEGACY_MASTER_CONFIGURED_KEY','');
$reject($frame($json),'LEGACY_MASTER_JSON','different-synthetic-key');
$large=['value'=>str_repeat('x',3145728)];$check(strlen(LegacyMasterRequest::encodeResponse($large,$key))===strlen(json_encode($large)),'three MiB response exceeds request cap safely');unset($large);
$maximum=['value'=>str_repeat('x',4194304-strlen('{"value":""}'))];$maximumEncoded=LegacyMasterRequest::encodeResponse($maximum,$key);$check(strlen($maximumEncoded)===4194304&&json_decode($referenceXor($maximumEncoded,$key),true,512,JSON_THROW_ON_ERROR)===$maximum,'exact four MiB response boundary interoperates');unset($maximum,$maximumEncoded);
try{LegacyMasterRequest::encodeResponse(['value'=>str_repeat('x',4194305-strlen('{"value":""}'))],$key);throw new LogicException('Large response accepted');}catch(RuntimeException $error){$check($error->getMessage()==='LEGACY_MASTER_RESPONSE_SIZE','one byte beyond response cap rejected');}
try{LegacyMasterRequest::encodeResponse(['object'=>new stdClass()],$key);throw new LogicException('Response object accepted');}catch(RuntimeException $error){$check($error->getMessage()==='LEGACY_MASTER_RESPONSE','response contains JSON data only');}
$quoted=array_replace($base,['model'=>'quoted "field": value \\ exact']);$check(LegacyMasterRequest::parseEncoded($frame(json_encode($quoted)),$key)===$quoted,'string punctuation is not a conflicting key');
$payload=$frame($json);$query=['json'=>$payload];$form=['json'=>$payload];$envelope=json_encode(['json'=>$payload],JSON_THROW_ON_ERROR);$inputBefore=serialize([$query,$form,$envelope]);
$check(LegacyMasterRequest::payload($query,[],'','')===$payload,'GET query envelope');
$check(LegacyMasterRequest::payload($query,[],'application/json','')===$payload,'query with JSON content type and no body');
$check(LegacyMasterRequest::payload($query,[],'application/json'," \r\n ")===$payload,'query with blank JSON body');
$check(LegacyMasterRequest::payload([],$form,'application/x-www-form-urlencoded','json='.rawurlencode($payload))===$payload,'POST form envelope');
foreach(['application/json','application/json; charset=utf-8','Application/JSON','application/vnd.fixture+json','text/json'] as $contentType)$check(LegacyMasterRequest::payload([],[],$contentType,$envelope)===$payload,'JSON envelope content type');
$check(LegacyMasterRequest::payload($query,$form,'application/json',$envelope)===$payload,'identical transport inputs accepted');
$escapedEnvelope=' { "json" : "\\u'.sprintf('%04x',ord($payload[0])).substr($payload,1).'" } ';
$check(LegacyMasterRequest::payload([],[],'application/json',$escapedEnvelope)===$payload,'escaped JSON string preserves payload');
$check(LegacyMasterRequest::payload([],[],'application/json',str_replace('"json"','"jso\\u006e"',$envelope))===$payload,'escaped envelope key decodes to json');
$check(serialize([$query,$form,$envelope])===$inputBefore,'envelope inputs unchanged');
$rejectEnvelope=static function(array $query,array $form,string $type,string $body)use($check):void{try{LegacyMasterRequest::payload($query,$form,$type,$body);}catch(RuntimeException $error){$check($error->getMessage()==='LEGACY_MASTER_ENVELOPE','ambiguous or malformed envelope rejected');return;}throw new RuntimeException('Invalid legacy envelope accepted');};
$rejectEnvelope([],[],'','');$rejectEnvelope(['json'=>''],[],'','');
$rejectEnvelope($query,['json'=>'different'],'','');
$rejectEnvelope($query,[],'application/json','{"json":"different"}');
foreach([null,0,[],true] as $bad)$rejectEnvelope(['json'=>$bad],[],'','');
foreach(['{}','{"json":null}','{"json":[]}','{"json":1}','{"json":true}','{"json":"x","json":"x"}','{"json":"x","jso\\u006e":"x"}','{"json":"x","context":"other"}','{"json":"x"','{"other":"x"}'] as $bad)$rejectEnvelope([],[],'application/json',$bad);
$rejectEnvelope($query,[],'application/json','malformed');
$rejectEnvelope([],[],'application/json',str_repeat(' ',32769));
$rejectEnvelope(['json'=>str_repeat('A',21849)],[],'','');
$check(LegacyMasterRequest::parseEncoded(LegacyMasterRequest::payload([],[],'application/json',$envelope),$key)===$base,'JSON envelope to original request parser interoperability');
echo 'PASS '.$tests.' pure legacy request/response cases; synthetic key only; no database or network'.PHP_EOL;
