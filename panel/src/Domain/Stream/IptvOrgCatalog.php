<?php
declare(strict_types=1);

namespace XcVm\Domain\Stream;

use XcVm\Core\Process\ProcessRunner;

/** Local, replaceable discovery data. Never writes streams or starts playback. */
final class IptvOrgCatalog {
    public const TTL = 43200;
    private const FILES = ['channels', 'feeds', 'logos', 'streams', 'countries', 'blocklist'];

    public function __construct(private string $directory) {}

    public static function app(): self { return new self(TMP_PATH . 'iptv-org-catalog'); }

    public static function normalise(string $value): string {
        $value = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        $value = strtr($value, ['أ'=>'ا', 'إ'=>'ا', 'آ'=>'ا', 'ى'=>'ي']);
        return trim((string) preg_replace('/[\p{M}\x{0640}]/u', '', $value));
    }

    public static function httpUrl(mixed $value): ?string {
        if (!is_string($value) || strlen($value)>4096 || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
        $url = parse_url($value);
        if (!$url || !in_array(strtolower($url['scheme']??''), ['http','https'], true) || empty($url['host']) || isset($url['user']) || isset($url['pass'])) return null;
        $host = strtolower(trim($url['host'], '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return null;
        } elseif (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host,'.') || preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+)){0,3}$/iD',$host) || preg_match('/\.(localhost|local|internal|test|invalid)\.?$/D', $host)) return null;
        return $value;
    }

    private static function text(mixed $value, int $max=256): string {
        if (!is_string($value)) return '';
        return substr((string) preg_replace('/[\x00-\x1f\x7f]/', '', $value), 0, $max);
    }

    private function ensureDirectory(): void {
        if (!is_dir($this->directory) && !mkdir($this->directory,0750,true) && !is_dir($this->directory)) throw new \RuntimeException('CATALOG_STORAGE_FAILED');
    }

    private static function atomic(string $path, array $data): void {
        $temp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            $json=json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            if (file_put_contents($temp,$json,LOCK_EX)!==strlen($json) || !chmod($temp,0640) || !rename($temp,$path)) throw new \RuntimeException('CATALOG_STORAGE_FAILED');
        } finally { if (is_file($temp)) unlink($temp); }
    }

    private function read(string $file): array {
        if (!is_file($file)) return [];
        $data=json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    public function status(): array {
        $meta=$this->read($this->directory.'/current.json');
        $state=$this->read($this->directory.'/state.json');
        $ready=isset($meta['snapshot']) && preg_match('/^[a-f0-9]{24}$/D',(string)$meta['snapshot']) && is_file($this->directory.'/'.$meta['snapshot'].'/channels.json');
        $busy=in_array($state['state']??'', ['queued','updating'],true) && ($state['attempted_at']??0)>time()-180;
        return ['ready'=>(bool)$ready, 'updating'=>$busy, 'updated_at'=>$ready?(int)$meta['updated_at']:null, 'stale'=>!$ready || (int)$meta['updated_at']<time()-self::TTL, 'channels'=>$ready?(int)$meta['channels']:0, 'sources'=>$ready?(int)$meta['sources']:0, 'error'=>($state['state']??'')==='error'?'CATALOG_REFRESH_FAILED':null, 'snapshot'=>$ready?$meta['snapshot']:null];
    }

    /** Called only after an authenticated first use, or by maintenance of an initialized catalog. */
    public function queueRefresh(bool $force=false): array {
        $this->ensureDirectory(); $lock=fopen($this->directory.'/queue.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) throw new \RuntimeException('CATALOG_STORAGE_FAILED');
        try {
            $status=$this->status(); $state=$this->read($this->directory.'/state.json');
            if ($status['updating'] || (!$force && !$status['stale']) || ($state['attempted_at']??0)>time()-60 || (!$force && ($state['state']??'')==='error' && ($state['attempted_at']??0)>time()-600)) return $status;
            self::atomic($this->directory.'/state.json',['state'=>'queued','attempted_at'=>time()]);
            $argv=[PHP_BIN]; if (php_ini_loaded_file()) $argv=array_merge($argv,['-c',php_ini_loaded_file()]);
            if (!ProcessRunner::start(array_merge($argv,[MAIN_HOME.'console.php','cron:iptv_org']))) self::atomic($this->directory.'/state.json',['state'=>'error','attempted_at'=>time()]);
            return $this->status();
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    public function initialized(): bool { return is_file($this->directory.'/current.json') || is_file($this->directory.'/state.json'); }

    private static function download(string $name): array {
        if (!in_array($name,self::FILES,true)) throw new \InvalidArgumentException('INVALID_CATALOG_FILE');
        $curl=curl_init('https://iptv-org.github.io/api/'.$name.'.json');
        $body='';
        curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>25, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_USERAGENT=>'Horus-IPTV-Catalog/1.0', CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body): int { if (strlen($body)+strlen($chunk)>32*1024*1024) return 0; $body.=$chunk; return strlen($chunk); }]);
        try {
            if (!curl_exec($curl) || curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) throw new \RuntimeException('CATALOG_DOWNLOAD_FAILED');
        } finally { curl_close($curl); }
        $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($data) || !array_is_list($data)) throw new \RuntimeException('INVALID_CATALOG_DATA');
        return $data;
    }

    /** Downloader injection makes malformed/failed update tests independent of the Internet. */
    public function refresh(?callable $download=null): array {
        $this->ensureDirectory(); $lock=fopen($this->directory.'/refresh.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) { if ($lock) fclose($lock); return $this->status(); }
        $stage=null;
        try {
            self::atomic($this->directory.'/state.json',['state'=>'updating','attempted_at'=>time()]);
            $data=[]; foreach(self::FILES as $name) $data[$name]=($download??self::download(...))($name);
            [$channels,$sources,$countries]=self::compile($data);
            if (!$channels || !$sources) throw new \RuntimeException('EMPTY_CATALOG_REFUSED');
            $snapshot=bin2hex(random_bytes(12)); $stage=$this->directory.'/'.$snapshot;
            if (!mkdir($stage,0750)) throw new \RuntimeException('CATALOG_STORAGE_FAILED');
            self::atomic($stage.'/channels.json',$channels); self::atomic($stage.'/sources.json',$sources);
            self::atomic($stage.'/countries.json',$countries);
            self::atomic($this->directory.'/current.json',['snapshot'=>$snapshot,'updated_at'=>time(),'channels'=>count($channels),'sources'=>count($sources)]);
            self::atomic($this->directory.'/state.json',['state'=>'ready','attempted_at'=>time()]);
            // Keep the preceding snapshot for readers that already opened it.
            $dirs=glob($this->directory.'/*',GLOB_ONLYDIR)?:[];
            usort($dirs,static fn($a,$b)=>filemtime($b)<=>filemtime($a));
            foreach(array_slice($dirs,2) as $old) if (preg_match('/^[a-f0-9]{24}$/D',basename($old)) && !is_link($old) && $old!==$stage) {
                foreach(['channels.json','sources.json','countries.json'] as $file) if (is_file($old.'/'.$file)) unlink($old.'/'.$file);
                @rmdir($old);
            }
            return $this->status();
        } catch (\Throwable $error) {
            self::atomic($this->directory.'/state.json',['state'=>'error','attempted_at'=>time()]);
            throw new \RuntimeException('CATALOG_REFRESH_FAILED',0,$error);
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    public static function compile(array $data): array {
        $blocked=[]; foreach($data['blocklist'] as $row) if (is_string($row['channel']??null)) $blocked[$row['channel']]=true;
        $channels=[]; foreach($data['channels'] as $row) {
            $id=self::text($row['id']??'',160); if ($id==='' || isset($blocked[$id]) || !empty($row['is_nsfw']) || !empty($row['closed'])) continue;
            $name=self::text($row['name']??''); if ($name==='') continue;
            $channels[$id]=['id'=>$id,'name'=>$name,'country'=>preg_match('/^[A-Z]{2}$/D',(string)($row['country']??''))?$row['country']:'','logo'=>'','languages'=>[], 'source_count'=>0,'search'=>self::normalise($id.' '.$name.' '.implode(' ',array_filter((array)($row['alt_names']??[]),'is_string')))];
        }
        $feeds=[]; foreach($data['feeds'] as $row) if (is_string($row['channel']??null) && is_string($row['id']??null)) $feeds[$row['channel'].'@'.$row['id']]=$row;
        foreach($data['logos'] as $row) if (isset($channels[$row['channel']??'']) && empty($channels[$row['channel']]['logo']) && ($logo=self::httpUrl($row['url']??null)) && str_starts_with($logo,'https://') && ($row['in_use']??true)) $channels[$row['channel']]['logo']=$logo;
        $sources=[];
        foreach($data['streams'] as $row) {
            $url=self::httpUrl($row['url']??null); if (!$url) continue;
            $channel=self::text($row['channel']??'',160);
            if ($channel!=='' && !isset($channels[$channel])) continue;
            if ($channel==='') {
                $channel='unmapped:'.substr(hash('sha256',$url),0,24); $name=self::text($row['title']??''); if ($name==='') continue;
                $channels[$channel]=['id'=>$channel,'name'=>$name,'country'=>'','logo'=>'','languages'=>[],'source_count'=>0,'search'=>self::normalise($name)];
            }
            $feed=self::text($row['feed']??'',160); $metadata=$feeds[$channel.'@'.$feed]??[];
            $ua=self::text($row['user_agent']??'',1024); $ref=self::httpUrl($row['referrer']??null)??'';
            $id=hash('sha256',json_encode([$channel,$feed,$url,$ua,$ref],JSON_THROW_ON_ERROR));
            if (isset($sources[$id])) continue;
            $sources[$id]=['id'=>$id,'channel'=>$channel,'url'=>$url,'title'=>self::text($row['title']??'')?:$channels[$channel]['name'],'feed'=>self::text($metadata['name']??$feed),'quality'=>self::text($row['quality']??'',40),'labels'=>array_values(array_intersect((array)($row['labels']??[]),['Geo-blocked','Not 24/7'])),'user_agent'=>$ua,'referrer'=>$ref];
            $languages=array_values(array_filter((array)($metadata['languages']??[]),static fn($v)=>is_string($v)&&preg_match('/^[a-z]{3}$/D',$v)));
            $channels[$channel]['languages']=array_values(array_unique(array_merge($channels[$channel]['languages'],$languages)));
            $channels[$channel]['source_count']++;
        }
        $channels=array_filter($channels,static fn($row)=>$row['source_count']>0);
        uasort($channels,static fn($a,$b)=>strnatcasecmp($a['name'],$b['name']));
        $countries=[]; foreach($data['countries'] as $row) if (preg_match('/^[A-Z]{2}$/D',(string)($row['code']??''))) $countries[$row['code']]=self::text($row['name']??$row['code']);
        return [$channels,$sources,$countries];
    }

    private function snapshot(): string {
        $status=$this->status(); if (!$status['ready']) throw new \RuntimeException('CATALOG_NOT_READY');
        return $this->directory.'/'.$status['snapshot'];
    }

    public function search(string $query='',string $country='',int $page=1): array {
        if (strlen($query)>160 || ($country!=='' && !preg_match('/^[A-Z]{2}$/D',$country)) || $page<1 || $page>5000) throw new \InvalidArgumentException('INVALID_SEARCH');
        $snapshot=$this->snapshot(); $tokens=preg_split('/\s+/u',self::normalise($query),-1,PREG_SPLIT_NO_EMPTY); $items=[];
        foreach($this->read($snapshot.'/channels.json') as $row) {
            if ($country!=='' && $row['country']!==$country) continue;
            foreach($tokens as $token) if (!str_contains($row['search'],$token)) continue 2;
            unset($row['search']); $items[]=$row;
        }
        return ['items'=>array_slice($items,($page-1)*20,20),'total'=>count($items),'page'=>$page,'more'=>count($items)>$page*20,'countries'=>$this->read($snapshot.'/countries.json'),'status'=>$this->status()];
    }

    public function channel(string $id): array {
        $snapshot=$this->snapshot(); $channels=$this->read($snapshot.'/channels.json');
        if (!isset($channels[$id])) throw new \InvalidArgumentException('CHANNEL_NOT_FOUND');
        $channel=$channels[$id]; unset($channel['search']);
        return ['channel'=>$channel,'sources'=>array_values(array_filter($this->read($snapshot.'/sources.json'),static fn($row)=>$row['channel']===$id))];
    }

    public function source(string $id): array {
        if (!preg_match('/^[a-f0-9]{64}$/D',$id)) throw new \InvalidArgumentException('SOURCE_NOT_FOUND');
        $sources=$this->read($this->snapshot().'/sources.json');
        if (!isset($sources[$id])) throw new \InvalidArgumentException('SOURCE_NOT_FOUND');
        return $sources[$id];
    }
}
