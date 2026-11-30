<?php

namespace XcVm\Public\Controllers\Admin;

use XcVm\Core\Cluster\ViewerKey;
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\NetworkUtils;
use XcVm\Domain\Server\ServerRepository;
use XcVm\Domain\Stream\AdminPreview;
use XcVm\Domain\Stream\StreamRepository;
use XcVm\Domain\Cluster\NodeRegistry;

/**
 * PlayerEmbedController — Встроенный плеер для просмотра потоков.
 *
 * Плеер открывается из admin UI (stream_view, live_connections и т.д.)
 * в popup/iframe. Имеет собственный HTML-документ (не layout header/footer).
 *
 * @renders public/Views/admin/preview.php
 *
 * @package XC_VM_Public_Controllers_Admin
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class PlayerEmbedController extends BaseAdminController {
	public function index() {
		$this->requirePermission();
		if (!Authorization::check('adv','player')) {http_response_code(403);return;}
		header('Cache-Control: no-store, private');
		header('Referrer-Policy: no-referrer');
		header('X-Content-Type-Options: nosniff');
		global $rUserInfo;
		$ar=str_starts_with(strtolower((string)($rUserInfo['lang']??'en')),'ar');
		$preview=$this->describe();
		if (isset($_GET['status'])) {
			header('Content-Type: application/json; charset=UTF-8');
			echo json_encode($preview,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
			return;
		}
		$params=array_intersect_key($_GET,array_flip(['id','type','container','start','duration']));
		$config=['initial'=>$preview,'endpoint'=>'player?status=1&'.http_build_query($params),'ar'=>$ar];
		$previewJson=json_encode($config,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
		require MAIN_HOME . 'Public/Views/admin/preview.php';
	}

	private function describe(): array {
		global $db;
		$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
		$type=$_GET['type']??'live';
		if (!$id || !is_string($type) || !in_array($type,['live','timeshift','movie','series'],true)) return ['state'=>'invalid_request'];
		$stream=StreamRepository::getById($id);
		if (!$stream) return ['state'=>'not_found'];
		$expected=['live'=>[1,3,4],'timeshift'=>[1,3,4],'movie'=>[2],'series'=>[5]];
		if (!in_array((int)$stream['type'],$expected[$type],true)) return ['state'=>'invalid_request'];
		$token=['session_id'=>session_id(),'expires'=>time()+14400,'stream_id'=>$id,'ip'=>NetworkUtils::getUserIP()];
		if ($type==='timeshift') {
			$start=$_GET['start']??'';$duration=$_GET['duration']??'';
			if (!is_string($start) || !preg_match('/^[0-9T:_. -]{1,32}$/D',$start) || !is_scalar($duration) || !ctype_digit((string)$duration) || (int)$duration<1 || (int)$duration>10080) return ['state'=>'invalid_request'];
			$token['start']=$start;$token['duration']=(int)$duration;
		}
		$container='mp4';
		if ($type==='movie' || $type==='series') {
			$container=$_GET['container']??($stream['target_container']?:'mp4');
			if (!is_string($container) || !preg_match('/^[A-Za-z0-9]{1,12}$/D',$container)) return ['state'=>'invalid_request'];
			$token['container']=$container;
		}
		$db->query('SELECT server_id,pid,monitor_pid,stream_status,to_analyze,on_demand FROM streams_servers WHERE stream_id = ?;', $id);
		$rows=$db->get_rows();$servers=ServerRepository::getAll();
		$selected=AdminPreview::select($stream,$rows,$servers,$type,AdminHelpers::issecure()?'https':'http');
		$out=['state'=>$selected['state'],'name'=>(string)$stream['stream_display_name'],'stream_id'=>$id];
		if ($selected['state']!=='ready') return $out;
		$sid=$selected['server_id'];
		if ($type==='live' && !empty($servers[$sid]['serve_only'])) {
			$node=NodeRegistry::byServer($sid);
			if (!in_array('native_admin_preview',explode(',',(string)($node['features']??'')),true)) return ['state'=>'agent_update_required','name'=>$out['name'],'stream_id'=>$id];
		}
		$opaque=ViewerKey::mint(json_encode($token),$servers,$sid,SettingsManager::getAll());
		$handler=$type==='live'?'live':($type==='timeshift'?'timeshift':'vod');
		$out['url']=$selected['route']['base'].'admin/'.$handler.'?'.http_build_query(['uitoken'=>$opaque]+($type==='live'?['extension'=>'m3u8']:[]));
		$out['proxied']=$selected['route']['proxied'];$out['on_demand']=$selected['on_demand'];
		$out['mime']=in_array($type,['live','timeshift'],true)?'application/x-mpegURL':(['webm'=>'video/webm','ogg'=>'video/ogg','ogv'=>'video/ogg'][$container]??'video/mp4');
		return $out;
	}
}
