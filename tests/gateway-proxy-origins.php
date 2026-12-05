<?php
declare(strict_types=1);

// Exercise the production projection without an autoloader, database, service
// extensions or the original panel's PHPUnit harness.
require __DIR__.'/../panel/src/Core/Gateway/GatewayPolicy.php';

use XcVm\Core\Gateway\GatewayPolicy;

$assertions=0;
$check=static function(bool $ok,string $message)use(&$assertions):void {
    $assertions++;
    if(!$ok)throw new RuntimeException($message);
};
$projection=new ReflectionMethod(GatewayPolicy::class,'proxyOrigins');
$project=static fn(array $servers):stdClass=>$projection->invoke(null,$servers);
$expectEmpty=static function(array $servers,string $message)use($project,$check):void {
    $map=$project($servers);
    $check($map instanceof stdClass&&json_encode($map,JSON_THROW_ON_ERROR)==='{}',$message);
};

// Both cached arrays and raw database JSON lists are valid. The exact peer IP
// is canonicalized to the same form as Go's net.ParseIP(peer).String().
$servers=[
    1=>['server_type'=>0,'enabled'=>0],
    2=>['server_type'=>'0','enabled'=>1],
    3=>['server_type'=>2,'enabled'=>1],
    20=>['server_type'=>1,'enabled'=>1,'server_ip'=>'203.0.113.20','parent_id'=>[3,1,'2',3,999,21],'proxy_key'=>'FAKE_PRIVATE_KEY_MUST_NOT_ESCAPE','password'=>'FAKE_PASSWORD_MUST_NOT_ESCAPE'],
    21=>['server_type'=>1,'enabled'=>0,'server_ip'=>'203.0.113.21','parent_id'=>[1]],
    22=>['server_type'=>'1','enabled'=>'1','server_ip'=>'2001:0DB8:0:0:0:0:0:1','parent_id'=>'[2,1,2]'],
    23=>['server_type'=>1,'enabled'=>true,'server_ip'=>'::ffff:203.0.113.20','parent_id'=>[2]],
];
$map=$project($servers);
$expected=['2001:db8::1'=>[1,2],'203.0.113.20'=>[1,2,3]];
$check(get_object_vars($map)===$expected,'Canonical registered proxy projection lost, duplicated or authorized an unknown origin');
$json=json_encode($map,JSON_THROW_ON_ERROR);
$check($json==='{"2001:db8::1":[1,2],"203.0.113.20":[1,2,3]}','Projection included credentials or attributes beyond exact peer addresses and origin IDs');
$check(!str_contains($json,'FAKE_')&&!str_contains($json,'password')&&!str_contains($json,'proxy_key'),'Private enrollment material escaped into the projection');
$check(json_encode($project(array_reverse($servers,true)),JSON_THROW_ON_ERROR)===$json,'Projection order or canonical duplicate merging depends on input row order');
$check(in_array(1,$map->{'203.0.113.20'},true),'Origin enabled flags incorrectly replaced the origin admission and lease checks');

// A malformed list must not be treated as a partly trusted authorization.
$invalidParents=[null,'not JSON','1','null','{}','{"0":1}',[],['x'=>1],[1,0],[1,-1],[1,true],[1,1.5],[1,'1junk'],[1,'01'],[1,(string)PHP_INT_MAX.'0'],[1,['id'=>1]],'[1,2.0]','[1,true]','[1,',"[\"\xff\"]"];
foreach($invalidParents as $parents) {
    $expectEmpty([1=>['server_type'=>0],2=>['server_type'=>0],10=>['server_type'=>1,'enabled'=>1,'server_ip'=>'203.0.113.10','parent_id'=>$parents]],'Malformed parent authorization was accepted');
}

$proxy=['server_type'=>1,'enabled'=>1,'server_ip'=>'203.0.113.10','parent_id'=>[1]];
$invalidPeers=[
    ['enabled'=>0],['enabled'=>'false'],['enabled'=>2],['enabled'=>null],
    ['server_type'=>0],['server_type'=>'1junk'],['server_type'=>true],['server_type'=>null],
    ['server_ip'=>'proxy.example'],['server_ip'=>'203.0.113.0/24'],['server_ip'=>'203.0.113.10:443'],
    ['server_ip'=>'[2001:db8::1]'],['server_ip'=>'fe80::1%eth0'],['server_ip'=>'203.000.113.10'],
    ['server_ip'=>' 203.0.113.10'],['server_ip'=>null],['server_ip'=>2130706433],
];
foreach($invalidPeers as $invalid) {
    $expectEmpty([1=>['server_type'=>0],10=>array_replace($proxy,$invalid)],'Disabled, invalid or non-proxy peer was authorized');
}
foreach([0,-1,'10junk',(string)PHP_INT_MAX.'0'] as $id) {
    $expectEmpty([1=>['server_type'=>0],$id=>$proxy],'Invalid registered proxy ID was accepted');
}

// A valid parent ID must resolve to a real non-proxy server row. Missing type,
// malformed IDs/types, proxy targets and stale IDs confer no authorization.
$known=[
    1=>['server_type'=>0],2=>[],3=>['server_type'=>1],4=>['server_type'=>'junk'],
    '5junk'=>['server_type'=>0],6=>['server_type'=>false],
    10=>array_replace($proxy,['parent_id'=>[999,6,5,4,3,2,1]]),
];
$check(get_object_vars($project($known))===['203.0.113.10'=>[1]],'Unknown or malformed origin rows granted access');
$expectEmpty([1=>['server_type'=>0],10=>array_replace($proxy,['parent_id'=>[999]])],'Unknown-only parent list authorized a peer');
$expectEmpty([1=>['server_type'=>1],10=>$proxy],'Proxy-to-proxy target granted origin access');
$expectEmpty([],'An empty native map serialized as an array instead of an object');

// Keep the real build() entry point wired to this exact production projection.
// Its other policy inputs are integration-tested in the original panel suite.
$build=new ReflectionMethod(GatewayPolicy::class,'build');
$lines=file($build->getFileName());
$source=implode('',array_slice($lines,$build->getStartLine()-1,$build->getEndLine()-$build->getStartLine()+1));
$check(preg_match('/[\'"]proxy_origins[\'"]\s*=>\s*self::proxyOrigins\(\s*\$rServers\s*\)/',$source)===1,'GatewayPolicy::build no longer includes the tested proxy origin projection');

echo "PASS: gateway proxy origins ({$assertions} assertions), canonical exact peers, enabled registration, strict parent lists, known origins, deterministic empty-object JSON and no secrets\n";
