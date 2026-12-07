<?php
declare(strict_types=1);
namespace XcVm\Domain\External\Mirror;

/** Fixed Xtream JSON operations; source artwork is never requested separately. */
final class Client {
    private const ACTIONS=['get_live_categories','get_vod_categories','get_series_categories','get_live_streams','get_vod_streams','get_series','get_series_info'];
    public function __construct(private array $credentials,private mixed $transport=null) {}
    public static function url(string $url): string {
        $parts=parse_url(trim($url));
        if(!is_array($parts)||!in_array(strtolower($parts['scheme']??''),['http','https'],true)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment']))throw new \RuntimeException('MIRROR_SOURCE_URL');
        $host=strtolower($parts['host']);$host=trim($host,'[]');
        if(!filter_var($host,FILTER_VALIDATE_IP)&&!preg_match('/\A(?=.{1,253}\z)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/D',$host))throw new \RuntimeException('MIRROR_SOURCE_URL');
        $port=$parts['port']??null;if($port!==null&&($port<1||$port>65535))throw new \RuntimeException('MIRROR_SOURCE_URL');
        $path=rtrim($parts['path']??'','/');if($path!==''&&(!preg_match('#\A/[A-Za-z0-9._~/%-]*\z#D',$path)||str_contains(rawurldecode($path),'..')))throw new \RuntimeException('MIRROR_SOURCE_URL');
        return strtolower($parts['scheme']).'://'.(str_contains($host,':')?'['.$host.']':$host).($port?':'.$port:'').$path;
    }
    public static function publicIp(string $ip): bool {
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return false;
        if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)){
            $n=(int)sprintf('%u',ip2long($ip));
            foreach([['100.64.0.0',10],['192.0.0.0',24],['192.0.2.0',24],['198.18.0.0',15],['198.51.100.0',24],['203.0.113.0',24],['224.0.0.0',4]] as [$base,$bits])if(($n&(-1<<(32-$bits)))===((int)sprintf('%u',ip2long($base))&(-1<<(32-$bits))))return false;
            return true;
        }
        $packed=inet_pton($ip);return is_string($packed)&&strlen($packed)===16&&ord($packed[0])>=0x20&&ord($packed[0])<=0x3f&&!str_starts_with(strtolower($ip),'2001:db8:')&&!str_starts_with(strtolower($ip),'2002:')&&!str_starts_with(strtolower($ip),'2001:0:');
    }
    private static function addresses(string $host): array {
        if(filter_var($host,FILTER_VALIDATE_IP))$ips=[$host];
        else{$ips=[];foreach(@dns_get_record($host,DNS_A|DNS_AAAA)?:[] as $row){$ip=$row['ip']??$row['ipv6']??null;if(is_string($ip))$ips[]=$ip;}}
        $ips=array_values(array_unique($ips));if(!$ips)throw new \RuntimeException('MIRROR_SOURCE_DNS');
        foreach($ips as $ip)if(!self::publicIp($ip))throw new \RuntimeException('MIRROR_SOURCE_PRIVATE');
        usort($ips,static fn($a,$b)=>strlen($a)<=>strlen($b));return $ips;
    }
    public function request(string $action='',array $extra=[]): array {
        if($action!==''&&!in_array($action,self::ACTIONS,true))throw new \RuntimeException('MIRROR_SOURCE_OPERATION');
        $params=['username'=>$this->credentials['username'],'password'=>$this->credentials['password']];if($action!=='')$params['action']=$action;
        if($action==='get_series_info')$params['series_id']=Normalizer::id($extra['series_id']??null);
        if($this->transport!==null){$value=($this->transport)($action,$extra);if(!is_array($value))throw new \RuntimeException('MIRROR_SOURCE_FORMAT');return $value;}
        $base=self::url($this->credentials['url']);$parts=parse_url($base);$host=trim($parts['host'],'[]');$port=$parts['port']??($parts['scheme']==='https'?443:80);$ip=self::addresses($host)[0];
        $body='';$tooLarge=false;$handle=curl_init($base.'/player_api.php?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
        curl_setopt_array($handle,[CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_USERAGENT=>'IPTV-Catalog/1.0',CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$body,&$tooLarge): int {if(strlen($body)+strlen($chunk)>32*1024*1024){$tooLarge=true;return 0;}$body.=$chunk;return strlen($chunk);}]);
        if(!filter_var($host,FILTER_VALIDATE_IP))curl_setopt($handle,CURLOPT_RESOLVE,[$host.':'.$port.':'.(str_contains($ip,':')?'['.$ip.']':$ip)]);
        $ok=curl_exec($handle);$code=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);curl_close($handle);
        if($tooLarge)throw new \RuntimeException('MIRROR_SOURCE_SIZE');if($code===401||$code===403)throw new \RuntimeException('MIRROR_SOURCE_AUTH');if($code>=300&&$code<400)throw new \RuntimeException('MIRROR_SOURCE_REDIRECT');if($ok===false||$code!==200)throw new \RuntimeException('MIRROR_SOURCE_UNAVAILABLE');
        try{$data=json_decode($body,true,64,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new \RuntimeException('MIRROR_SOURCE_FORMAT');}
        if(!is_array($data))throw new \RuntimeException('MIRROR_SOURCE_FORMAT');return $data;
    }
    public function authenticate(bool $requireLive=true): array {
        $data=$this->request();$user=$data['user_info']??null;if(!is_array($user)||(int)($user['auth']??0)!==1||!in_array(strtolower((string)($user['status']??'active')),['active'],true))throw new \RuntimeException('MIRROR_SOURCE_AUTH');
        $formats=$user['allowed_output_formats']??['ts','m3u8'];if(!is_array($formats))throw new \RuntimeException('MIRROR_SOURCE_FORMAT');$format=in_array('ts',$formats,true)?'ts':(in_array('m3u8',$formats,true)?'m3u8':null);if($format===null&&$requireLive)throw new \RuntimeException('MIRROR_SOURCE_CONTAINER');
        return ['output_format'=>$format,'max_connections'=>is_numeric($user['max_connections']??null)?max(0,(int)$user['max_connections']):null,'expires'=>is_numeric($user['exp_date']??null)?(int)$user['exp_date']:null,'connection_limit_shared'=>true];
    }
    public function media(string $kind,string $id,string $extension): string {
        if(!in_array($kind,['live','movie','episode'],true))throw new \RuntimeException('MIRROR_SOURCE_OPERATION');
        Normalizer::id($id);if(!preg_match('/\A[a-z0-9]{1,8}\z/D',$extension))throw new \RuntimeException('MIRROR_SOURCE_CONTAINER');
        return self::url($this->credentials['url']).'/'.($kind==='episode'?'series':$kind).'/'.rawurlencode($this->credentials['username']).'/'.rawurlencode($this->credentials['password']).'/'.$id.'.'.$extension;
    }
}
