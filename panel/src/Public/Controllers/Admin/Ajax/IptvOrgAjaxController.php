<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Auth\Authorization;
use XcVm\Domain\Stream\IptvOrgCatalog;
use XcVm\Domain\Server\ServerRepository;

final class IptvOrgAjaxController extends BaseAjaxController {
    public function index(): never {
        if (!Authorization::check('adv','add_stream') && !Authorization::check('adv','edit_stream')) { http_response_code(403); $this->fail(['error'=>'PERMISSION_DENIED']); }
        header('Cache-Control: no-store');
        $op=$_POST['op']??$_GET['op']??'status';
        if (!is_string($op)) $this->failure('INVALID_REQUEST',400);
        $catalog=IptvOrgCatalog::app();
        try {
            if (in_array($op,['refresh','probe'],true)) {
                if (($_SERVER['REQUEST_METHOD']??'')!=='POST') $this->failure('POST_REQUIRED',405);
                $csrf=$_POST['csrf']??null;
                if (!is_string($csrf) || empty($_SESSION['horus_iptv_csrf']) || !hash_equals($_SESSION['horus_iptv_csrf'],$csrf)) $this->failure('INVALID_CSRF',403);
            }
            if ($op==='probe') {
                global $rServers;
                $id=filter_var($_POST['server_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$id || empty($rServers[$id]['server_online']) || empty($rServers[$id]['enabled']) || (int)($rServers[$id]['server_type']??0)!==0) $this->failure('SELECT_ONLINE_SERVER',400);
                if (defined('SERVER_ID') && $id!==(int)SERVER_ID && !empty($rServers[$id]['serve_only'])) {
                    $node=\XcVm\Domain\Cluster\NodeRegistry::byServer($id);
                    $features=explode(',',(string)($node['features']??''));
                    if (in_array('native_stream_controls',$features,true) && !in_array('native_source_probe',$features,true)) $this->failure('AGENT_UPDATE_REQUIRED',409);
                }
                $source=$catalog->source(self::input('source_id'));
                if (($_SESSION['horus_iptv_probe_at']??0)>microtime(true)-2) $this->failure('PROBE_BUSY',429);
                $_SESSION['horus_iptv_probe_at']=microtime(true);
                $ua=self::input('user_agent',1024); $headers=self::input('headers',4096);
                if (preg_match('/[\r\n\x00]/',$ua) || str_contains($headers,"\0")) $this->failure('INVALID_HEADERS',400);
                if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
                set_time_limit(40);
                $proxy=self::input('proxy',2048); $cookies=self::input('cookies',4096);
                $result=ServerRepository::probeSource($id,$source['url'],$ua?:null,$proxy?:null,$cookies?:null,$headers?:null);
                $streams=$result['data']['streams']??[];
                if (!is_array($streams) || !$streams) $this->failure('PROBE_NO_MEDIA',422);
                $video=$audio=null;
                foreach($streams as $stream) {
                    if (($stream['codec_type']??'')==='video' && !$video) $video=['codec'=>(string)($stream['codec_name']??''),'width'=>(int)($stream['width']??0),'height'=>(int)($stream['height']??0)];
                    if (($stream['codec_type']??'')==='audio' && !$audio) $audio=['codec'=>(string)($stream['codec_name']??'')];
                }
                $this->ok(['probe'=>['server_id'=>$id,'checked_at'=>time(),'video'=>$video,'audio'=>$audio]]);
            }
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            if ($op==='refresh') $this->ok(['status'=>$catalog->queueRefresh(!empty($_POST['force']))]);
            if ($op==='status') $this->ok(['status'=>$catalog->status()]);
            if ($op==='search') $this->ok($catalog->search(self::input('q',160),self::input('country',2),max(1,(int)($_GET['page']??1))));
            if ($op==='channel') $this->ok($catalog->channel(self::input('channel_id',160)));
            $this->failure('INVALID_REQUEST',400);
        } catch (\InvalidArgumentException $error) { $this->failure($error->getMessage(),400); }
        catch (\Throwable $error) { $this->failure(in_array($error->getMessage(),['CATALOG_NOT_READY','CATALOG_STORAGE_FAILED'],true)?$error->getMessage():'CATALOG_UNAVAILABLE',503); }
    }

    private static function input(string $key,int $max=160): string {
        $value=$_POST[$key]??$_GET[$key]??'';
        if (!is_string($value) || strlen($value)>$max) throw new \InvalidArgumentException('INVALID_REQUEST');
        return $value;
    }
    private function failure(string $code,int $status): never { http_response_code($status); $this->fail(['error'=>$code]); }
}
