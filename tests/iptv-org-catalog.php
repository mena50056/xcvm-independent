<?php
declare(strict_types=1);
require dirname(__DIR__).'/panel/src/Domain/Stream/IptvOrgCatalog.php';
require dirname(__DIR__).'/panel/src/Core/Process/ProcessRunner.php';
use XcVm\Domain\Stream\IptvOrgCatalog;
use XcVm\Core\Process\ProcessRunner;

$root=sys_get_temp_dir().'/horus-iptv-'.bin2hex(random_bytes(8));mkdir($root,0700);
define('PHP_BIN','/fixture/php');define('MAIN_HOME','/fixture/panel/');
function check(bool $ok,string $name): void { if(!$ok)throw new RuntimeException($name);echo 'PASS '.$name.PHP_EOL; }
$data=['channels'=>[
    ['id'=>'News.eg','name'=>'الأخبار','country'=>'EG','alt_names'=>['Egypt News']],
    ['id'=>'Other.fr','name'=>'France News','country'=>'FR'],
    ['id'=>'Blocked.us','name'=>'Blocked','country'=>'US'],
    ['id'=>'Adult.us','name'=>'Adult','country'=>'US','is_nsfw'=>true],
    ['id'=>'Closed.us','name'=>'Closed','country'=>'US','closed'=>'2020-01-01'],
    ['id'=>'NoStream.eg','name'=>'No stream','country'=>'EG'],
], 'feeds'=>[['channel'=>'News.eg','id'=>'HD','name'=>'Main HD','languages'=>['ara']]],
'logos'=>[['channel'=>'News.eg','in_use'=>true,'url'=>'https://example.org/news.png']],
'streams'=>[
    ['channel'=>'News.eg','feed'=>'HD','title'=>'News HD','url'=>'https://example.org/news.m3u8','user_agent'=>"Source Agent\r\nInjected",'referrer'=>'https://example.org/','quality'=>'720p','labels'=>['Geo-blocked']],
    ['channel'=>'News.eg','feed'=>'HD','title'=>'duplicate','url'=>'https://example.org/news.m3u8','user_agent'=>"Source Agent\r\nInjected",'referrer'=>'https://example.org/'],
    ['channel'=>'Other.fr','url'=>'https://example.org/france.m3u8'],
    ['channel'=>'Blocked.us','url'=>'https://example.org/blocked'],['channel'=>'Adult.us','url'=>'https://example.org/adult'],['channel'=>'Closed.us','url'=>'https://example.org/closed'],
    ['channel'=>'News.eg','url'=>'http://127.0.0.1/private'],['channel'=>'News.eg','url'=>'file:///etc/passwd'],
    ['channel'=>null,'title'=>'Independent public source','url'=>'https://example.org/unmapped.m3u8']
], 'countries'=>[['code'=>'EG','name'=>'Egypt'],['code'=>'FR','name'=>'France']], 'blocklist'=>[['channel'=>'Blocked.us','reason'=>'dmca']]];
try {
    $catalog=new IptvOrgCatalog($root);check(!$catalog->status()['ready'],'cold catalog is explicitly unavailable');
    $status=$catalog->refresh(fn($file)=>$data[$file]);check($status['ready']&&$status['channels']===3&&$status['sources']===3,'only usable channels and unique public sources are indexed');
    check($catalog->search('اخبار')['total']===1,'Arabic search normalizes diacritics and alef variants');
    check($catalog->search('EGYPT NEWS')['total']===1,'alternative names and case-insensitive search');
    check($catalog->search('','FR')['total']===1,'country filtering');
    $detail=$catalog->channel('News.eg');check($detail['channel']['languages']===['ara']&&count($detail['sources'])===1,'feed languages and deduplicated source choices');
    $source=$detail['sources'][0];check($catalog->source($source['id'])['url']==='https://example.org/news.m3u8','opaque source ID resolves to the catalog URL');
    check(!str_contains($source['user_agent'],"\r")&&!str_contains($source['user_agent'],"\n"),'HTTP metadata cannot inject header lines');
    check($source['referrer']==='https://example.org/'&&$source['labels']===['Geo-blocked'],'source requirements and availability labels retained');
    foreach(['javascript:alert(1)','file:///tmp/private','http://127.0.0.1/','http://127.1/','http://0x7f.0.0.1/','https://[::1]/','https://name.local/','https://name.local./','https://user:pass@example.org/','https://example.org/with space'] as $url)check(IptvOrgCatalog::httpUrl($url)===null,'unsafe source URL rejected');
    $snapshot=$catalog->status()['snapshot'];
    try{$catalog->refresh(function(){throw new RuntimeException('Upstream failed');});throw new Exception('failure accepted');}catch(RuntimeException $e){check($e->getMessage()==='CATALOG_REFRESH_FAILED','failed update reported');}
    check($catalog->status()['snapshot']===$snapshot&&$catalog->search('اخبار')['total']===1,'failed refresh retains the preceding complete snapshot');
    try{$catalog->refresh(fn($file)=>[]);throw new Exception('empty update accepted');}catch(RuntimeException $e){}
    check($catalog->status()['snapshot']===$snapshot,'empty update cannot erase the catalog');
    $lock=fopen($root.'/refresh.lock','c');flock($lock,LOCK_EX);
    $catalog->refresh(function(){throw new Exception('parallel download attempted');});flock($lock,LOCK_UN);fclose($lock);check(true,'parallel refresh does not download again');
    $queued=new IptvOrgCatalog($root.'/queued');$calls=[];ProcessRunner::useRunner(function($argv)use(&$calls){$calls[]=$argv;return 0;});
    $queued->queueRefresh();$queued->queueRefresh(true);check(count($calls)===1&&end($calls[0])==='cron:iptv_org','first use queues one fixed background command');
    $more=$data;for($i=0;$i<43;$i++){$more['channels'][]=['id'=>'Many'.$i.'.us','name'=>'Many '.$i,'country'=>'US'];$more['streams'][]=['channel'=>'Many'.$i.'.us','url'=>'https://example.org/'.$i.'.m3u8'];}
    $catalog->refresh(fn($file)=>$more[$file]);$page=$catalog->search('Many','',2);check($page['total']===43&&count($page['items'])===20&&$page['more'],'pagination is bounded and retains the true match count');
    check($catalog->source($source['id'])['id']===$source['id'],'source IDs stay stable across catalog updates');
    foreach(['../outside',str_repeat('0',64)] as $id){try{$catalog->source($id);throw new Exception('unknown source accepted');}catch(InvalidArgumentException $e){check(true,'unknown source refused');}}
    echo "RESULT: catalog acceptance checks passed\n";
} finally {
    ProcessRunner::useRunner(null);
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}rmdir($root);
}
