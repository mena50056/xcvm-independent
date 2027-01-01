<?php
declare(strict_types=1);
namespace XcVm\Domain\Activation;
use XcVm\Domain\Line\ActiveCodeService;
use XcVm\Core\Config\DomainResolver;

/** Client-only native REST engine, shared with the existing public controller. */
final class NativeClientEngine {
    public static function run(array $data, ?ActivationScope $scope=null, ?string $playbackOrigin=null, bool $groupedOnly=true): array {
        $action=$data['action']??'auth';
        if(!is_string($action)||!in_array($action,['check','auth'],true))return ['status'=>403,'deny'=>false,'payload'=>['status'=>'ERROR','error_code'=>'CLIENT_ACTION_ONLY']];
        $code=trim((string)($data['code']??$data['activation_code']??$data['pin']??$data['c']??''));
        if($code==='')return ['status'=>400,'deny'=>true,'payload'=>['status'=>'ERROR','user_info'=>['auth'=>0],'message'=>'Missing activation code or API key. Please provide "code" or "api_key".']];
        $eligibleId=null;if($groupedOnly){
            $db=$GLOBALS['db']??null;$pdo=$db->dbh??null;$eligible=false;
            $sql='SELECT a.id FROM activation_codes a JOIN activation_code_groups g ON g.id=a.group_id JOIN `lines` l ON l.id=a.subscriber_id WHERE a.activation_code=? AND a.created_by=g.owner_id AND l.member_id=g.owner_id AND l.is_activecode=1 AND l.is_mag=0 AND l.is_e2=0 LIMIT 1';
            if(is_object($db)&&method_exists($db,'fetchOne')){$row=$db->fetchOne($sql,strtoupper($code));$eligible=!empty($row);$eligibleId=$eligible?(int)$row['id']:null;}
            elseif($pdo instanceof \PDO){$q=$pdo->prepare($sql);$q->execute([strtoupper($code)]);$value=$q->fetchColumn();$eligible=$value!==false;$eligibleId=$eligible?(int)$value:null;}
            if(!$eligible)return ['status'=>200,'deny'=>true,'payload'=>['status'=>'ERROR','error_code'=>'INVALID_CODE','user_info'=>['auth'=>0],'message'=>'Activation unavailable.']];
        }
        if($scope!==null&&($scope->route['backend']!=='native_rest'||!$scope->nativeCode($code)))return ['status'=>200,'deny'=>true,'payload'=>['status'=>'ERROR','error_code'=>'INVALID_CODE','user_info'=>['auth'=>0],'message'=>'Activation unavailable.']];
        if($action==='check'){$result=ActiveCodeService::checkCode($code);return ['status'=>200,'deny'=>empty($result['valid']),'payload'=>$result];}
        $device=['mac'=>trim((string)($data['mac']??$data['mac_address']??'')),'device_id'=>trim((string)($data['device_id']??$data['device']??'')),'ip'=>$_SERVER['REMOTE_ADDR']??'','user_agent'=>$_SERVER['HTTP_USER_AGENT']??''];
        $result=ActiveCodeService::activateCode($code,$device,$scope?->groups(),$groupedOnly,$eligibleId);
        if(($result['status']??'')!=='SUCCESS')return ['status'=>200,'deny'=>true,'payload'=>['status'=>'ERROR','error_code'=>$result['status']??'ERROR','user_info'=>['auth'=>0],'message'=>$result['message']??'Activation failed.']];
        return ['status'=>200,'deny'=>false,'payload'=>self::format($result,$playbackOrigin)];
    }
    public static function format(array $res, ?string $playbackOrigin=null): array {
        global $rSettings,$rServers;
		$username = $res['line']['username'] ?? $res['credentials']['username'] ?? '';
		$password = $res['line']['password'] ?? $res['credentials']['password'] ?? '';
		$maxConnections = strval($res['line']['max_connections'] ?? $res['max_connections'] ?? '1');
		$codeDetails = $res['code_details'] ?? [];

		$serverId = defined('SERVER_ID') ? SERVER_ID : 1;
		$domainName = DomainResolver::resolve($serverId);
		$domain = parse_url($domainName, PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost');
		$protocol = $rServers[$serverId]['server_protocol'] ?? 'http';
		$port = strval($rServers[$serverId]['http_broadcast_port'] ?? 80);
		$httpsPort = strval($rServers[$serverId]['https_broadcast_port'] ?? 443);
		$rtmpPort = strval($rServers[$serverId]['rtmp_port'] ?? 25462);

		$serverUrl = $protocol . '://' . $domain . ($port != '80' && $port != '443' ? ':' . $port : '');
		if (!empty($codeDetails['dns_base'])) {
			$serverUrl = rtrim($codeDetails['dns_base'], '/');
		}

		if ($playbackOrigin !== null) {
			$serverUrl = rtrim($playbackOrigin, '/');
			$origin = parse_url($serverUrl); $domain = $origin['host']; $protocol = $origin['scheme'];
			$port = (string) ($origin['port'] ?? ($protocol === 'https' ? 443 : 80));
			$httpsPort = $protocol === 'https' ? $port : $httpsPort;
		}

		$m3uTs = $serverUrl . '/get.php?username=' . urlencode($username) . '&password=' . urlencode($password) . '&type=m3u_plus&output=ts';
		$m3uHls = $serverUrl . '/get.php?username=' . urlencode($username) . '&password=' . urlencode($password) . '&type=m3u_plus&output=m3u8';

		$output = [
			'status' => 'SUCCESS',
			'user_info' => [
				'username' => $username,
				'password' => $password,
				'message' => $rSettings['message_of_day'] ?? 'Welcome to IPTV',
				'auth' => 1,
				'status' => 'Active',
				'exp_date' => !empty($res['exp_date']) ? strval($res['exp_date']) : null,
				'exp_formatted' => $res['exp_formatted'] ?? ($res['exp_date_formatted'] ?? ''),
				'is_trial' => strval($codeDetails['is_trial'] ?? '0'),
				'active_cons' => '0',
				'created_at' => strval($codeDetails['created_at'] ?? time()),
				'max_connections' => $maxConnections,
				'allowed_output_formats' => ['m3u8', 'ts', 'rtmp']
			],
			'server_info' => [
				'version' => defined('XC_VM_VERSION') ? XC_VM_VERSION : '1.0.0',
				'url' => $domain,
				'port' => $port,
				'https_port' => $httpsPort,
				'server_protocol' => $protocol,
				'rtmp_port' => $rtmpPort,
				'timestamp_now' => time(),
				'time_now' => date('Y-m-d H:i:s'),
				'timezone' => ($rSettings['force_epg_timezone'] ?? false) ? 'UTC' : ($rSettings['default_timezone'] ?? 'UTC'),
				'process' => true
			],
			'active_code' => [
				'code' => $res['code'],
				'batch_name' => $codeDetails['batch_name'] ?? '',
				'package_name' => $res['package_name'] ?? 'Premium IPTV',
				'status' => 'Active',
				'is_new_activation' => $res['is_new_activation'] ?? false,
			],
			'playlists' => [
				'm3u_ts' => $m3uTs,
				'm3u_hls' => $m3uHls,
			],
			'player_api_url' => $serverUrl . '/player_api.php?username=' . urlencode($username) . '&password=' . urlencode($password),
			'web_player_url' => $res['web_player_url'] ?? null,
		];

        return $output;
    }
}
