<?php

namespace XcVm\Public\Controllers\Api;

use XcVm\Core\Audit\AdminAudit;
use XcVm\Core\Auth\ApiTokens;
use XcVm\Core\Auth\BruteforceGuard;
use XcVm\Core\Config\DomainResolver;
use XcVm\Core\Config\Maintenance;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\DatabaseHandler;
use XcVm\Domain\Line\ActiveCodeService;

/**
 * ActiveCodeApiController — Unified REST API for Smart Activation Codes
 *
 * Provides:
 * 1. Admin API & Reseller API Management (when api_key is provided)
 * 2. Client Device Authentication & Delayed Countdown Activation (when code is provided)
 * 3. Non-destructive Code Status Inspection (action=check)
 *
 * Endpoints:
 * - /api/active_codes or /api/active_code
 * - /active_codes.php or /active_code.php
 *
 * @package XC_VM_Public_Controllers_Api
 */
class ActiveCodeApiController extends BaseApiController {
	public function index() {
		set_time_limit(0);

		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
		header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Api-Key');

		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
			http_response_code(200);
			exit();
		}

		global $db, $rSettings, $rServers;
		$clientOnly = ($_SERVER['HORUS_ACTIVE_CODE_CLIENT_ONLY'] ?? '') === '1';
		if ($clientOnly && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			$this->deny = false;
			header('Allow: POST, OPTIONS');
			http_response_code(405);
			echo json_encode(['status'=>'ERROR','error_code'=>'METHOD_NOT_ALLOWED']);
			return;
		}
		if ($clientOnly && Maintenance::active(is_array($rSettings) ? $rSettings : [])) {
			$this->deny = false;
			http_response_code(503);
			echo json_encode(['status'=>'ERROR','error_code'=>'MAINTENANCE']);
			return;
		}
		if (!is_object($db)) {
			$db = new DatabaseHandler();
		}

		// Parse request payload across GET, POST, and raw JSON body
		$rawBody = $clientOnly ? @file_get_contents('php://input', false, null, 0, 16385) : @file_get_contents('php://input');
		if ($clientOnly && (strlen(is_string($rawBody) ? $rawBody : '') > 16384 || (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384)) {
			$this->deny = false;
			http_response_code(413);
			echo json_encode(['status'=>'ERROR','error_code'=>'REQUEST_TOO_LARGE']);
			return;
		}
		$jsonInput = !empty($rawBody) ? json_decode($rawBody, true) : [];
		if ($clientOnly && stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0
			&& (!is_array($jsonInput) || array_is_list($jsonInput) || json_last_error() !== JSON_ERROR_NONE)) {
			$this->deny = false;
			http_response_code(400);
			echo json_encode(['status'=>'ERROR','error_code'=>'INVALID_JSON']);
			return;
		}
		if (!is_array($jsonInput)) {
			$jsonInput = [];
		}

		$allData = array_merge($_GET, $_POST, $jsonInput);
		if ($clientOnly) {
			$allowed = ['action','code','activation_code','pin','c','mac','mac_address','device_id','device'];
			$management = array_diff(array_keys($allData), $allowed)
				|| !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || !empty($_SERVER['HTTP_X_API_KEY']);
			if ($management || (isset($allData['action']) && is_string($allData['action']) && !in_array($allData['action'], ['auth','check'], true))) {
				$this->deny = false;
				http_response_code(403);
				echo json_encode(['status'=>'ERROR','error_code'=>'CLIENT_ACTION_ONLY']);
				return;
			}
			foreach ($allData as $field=>$value) {
				if (!is_string($value) || strlen($value) > 100 || preg_match('/[\\x00-\\x1f\\x7f]/', $value)) {
					$this->deny = false;
					http_response_code(400);
					echo json_encode(['status'=>'ERROR','error_code'=>'INVALID_CLIENT_FIELD']);
					return;
				}
			}
			// Valid client JSON is a flat object of strings. Its lexical string
			// tokens must be exactly one key and one value per decoded entry.
			// Extra tokens expose duplicate keys, including escaped spellings.
			if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0) {
				preg_match_all('~"(?:[^"\\\\]|\\\\.)*"~s', (string)$rawBody, $tokens);
				if (count($tokens[0]) !== count($jsonInput) * 2) {
					$this->deny = false;
					http_response_code(400);
					echo json_encode(['status'=>'ERROR','error_code'=>'AMBIGUOUS_CLIENT_JSON']);
					return;
				}
			}
		}

		// Extract API Key from query, body, or HTTP Authorization header
		$apiKey = trim((string) ($allData['api_key'] ?? ''));
		if (empty($apiKey)) {
			$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
			if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $m)) {
				$apiKey = trim($m[1]);
			} elseif (!empty($_SERVER['HTTP_X_API_KEY'])) {
				$apiKey = trim($_SERVER['HTTP_X_API_KEY']);
			}
		}

		$action = trim((string) ($allData['action'] ?? 'auth'));
		$start = max(0, intval($allData['start'] ?? 0));
		$limit = max(1, min(500, intval($allData['limit'] ?? 50)));

		$showColumns = !empty($allData['show_columns']) ? explode(',', (string) $allData['show_columns']) : null;
		$hideColumns = !empty($allData['hide_columns']) ? explode(',', (string) $allData['hide_columns']) : null;

		// ═════════════════════════════════════════════════════════════════════════
		// MODE A: Management API (Admin API or Reseller API via api_key)
		// ═════════════════════════════════════════════════════════════════════════
		if (!empty($apiKey)) {
			$this->deny = false;

			// 1. Try Administrator Authentication
			AdminAPIWrapper::$db = &$db;
			AdminAPIWrapper::$rKey = $apiKey;
			if (AdminAPIWrapper::createSession()) {
				$this->handleAdminAction($action, $allData, $start, $limit, $showColumns, $hideColumns);
				exit();
			}

			// 2. Try Reseller Authentication
			ResellerAPIWrapper::$db = &$db;
			ResellerAPIWrapper::$rKey = $apiKey;
			if (ResellerAPIWrapper::createSession()) {
				$this->handleResellerAction($action, $allData, $start, $limit, $showColumns, $hideColumns);
				exit();
			}

			// Invalid API key
			$this->deny = true;
			http_response_code(401);
			echo json_encode([
				'status' => 'STATUS_FAILURE',
				'error' => 'Invalid or expired API key.',
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			exit();
		}

		// ═════════════════════════════════════════════════════════════════════════
		// MODE B: Client Device & Subscriber Operations (via activation code)
		// ═════════════════════════════════════════════════════════════════════════
        $answer = \XcVm\Domain\Activation\NativeClientEngine::run($allData, null, null, $clientOnly);
        $this->deny = $answer['deny'];
        if ($this->deny && ($allData['action'] ?? 'auth') !== 'check') BruteforceGuard::checkBruteforce(null, null, (string) ($allData['code'] ?? $allData['activation_code'] ?? $allData['pin'] ?? $allData['c'] ?? ''));
        http_response_code($answer['status']);
        echo json_encode($answer['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit();
    }

	/** The full action name of each short one this endpoint also takes. */
	private const ACTION_NAMES = [
		'list' => 'get_active_codes', 'get_codes' => 'get_active_codes', 'get' => 'get_active_code', 'details' => 'get_active_code',
		'generate' => 'generate_active_codes', 'create' => 'create_active_code', 'edit' => 'edit_active_code', 'update' => 'edit_active_code',
		'delete' => 'delete_active_code', 'enable' => 'enable_active_code', 'disable' => 'disable_active_code', 'reset_device' => 'reset_active_code_device',
		'mass' => 'mass_active_codes', 'batches' => 'get_active_codes_batches', 'export' => 'export_active_code_batch',
	];

	/**
	 * Dispatch Admin Active Code actions.
	 */
	protected function handleAdminAction(string $action, array $data, int $start, int $limit, ?array $showColumns, ?array $hideColumns): void {
		// The admin action trail, under the action's full name.
		$rName = self::ACTION_NAMES[$action] ?? $action;
		if (!ApiTokens::isRead($rName)) {
			AdminAudit::start('api', $rName, $GLOBALS['rAdminUserInfo'] ?? [], $data);
		}
		switch ($action) {
			case 'get_active_codes':
			case 'list':
			case 'get_codes':
				echo json_encode(AdminAPIWrapper::getActiveCodes($start, $limit, $data, $showColumns, $hideColumns), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'get_active_code':
			case 'get':
			case 'details':
				$idOrCode = ActiveCodeService::reference($data['id'] ?? null, $data['code'] ?? null);
				echo json_encode(AdminAPIWrapper::getActiveCode($idOrCode), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'generate_active_codes':
			case 'create_active_code':
			case 'generate':
			case 'create':
				echo json_encode(AdminAPIWrapper::generateActiveCodes($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'edit_active_code':
			case 'edit':
			case 'update':
				$id = (int) ($data['id'] ?? 0);
				unset($data['id']);
				echo json_encode(AdminAPIWrapper::editActiveCode($id, $data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'delete_active_code':
			case 'delete':
				$id = (int) ($data['id'] ?? 0);
				echo json_encode(AdminAPIWrapper::deleteActiveCode($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'enable_active_code':
			case 'enable':
				$id = (int) ($data['id'] ?? 0);
				echo json_encode(AdminAPIWrapper::enableActiveCode($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'disable_active_code':
			case 'disable':
				$id = (int) ($data['id'] ?? 0);
				echo json_encode(AdminAPIWrapper::disableActiveCode($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'reset_active_code_device':
			case 'reset_device':
				$idOrCode = ActiveCodeService::reference($data['id'] ?? null, $data['code'] ?? null);
				echo json_encode(AdminAPIWrapper::resetActiveCodeDevice($idOrCode), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'mass_active_codes':
			case 'mass':
				$subAction = (string) ($data['sub_action'] ?? $data['action_type'] ?? '');
				$ids = $data['ids'] ?? [];
				echo json_encode(AdminAPIWrapper::massActiveCodes($subAction, $ids, $data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'get_active_codes_batches':
			case 'batches':
				$batchName = !empty($data['batch_name']) ? (string) $data['batch_name'] : null;
				echo json_encode(AdminAPIWrapper::getActiveCodesBatches($batchName), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'export_active_code_batch':
			case 'export':
				$batchName = (string) ($data['batch_name'] ?? '');
				$format = (string) ($data['format'] ?? 'json');
				echo json_encode(AdminAPIWrapper::exportActiveCodeBatch($batchName, $format), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			default:
				echo json_encode([
					'status' => 'STATUS_FAILURE',
					'error' => "Invalid or unrecognized admin active code action: '{$action}'"
				], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;
		}
	}

	/**
	 * Dispatch Reseller Active Code actions.
	 */
	protected function handleResellerAction(string $action, array $data, int $start, int $limit, ?array $showColumns, ?array $hideColumns): void {
		// Maintenance mode: a reseller's key is refused with the panel.
		if (Maintenance::active(SettingsManager::getAll())) {
			http_response_code(503);
			echo json_encode(['status' => 'STATUS_FAILURE', 'error' => Maintenance::message(SettingsManager::getAll())], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			return;
		}
		// A token runs only what its scope allows (ApiTokens::allows()), judged by the
		// action's full name. The admin path's wrapper methods ask it themselves
		// (AdminApiController::permitted()).
		if (!ApiTokens::allows(self::ACTION_NAMES[$action] ?? $action)) {
			echo json_encode(['status' => 'STATUS_NO_PERMISSIONS'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
			return;
		}
		switch ($action) {
			case 'get_active_codes':
			case 'list':
			case 'get_codes':
				echo json_encode(ResellerAPIWrapper::getActiveCodes($start, $limit, $data, $showColumns, $hideColumns), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'get_active_code':
			case 'get':
			case 'details':
				$idOrCode = ActiveCodeService::reference($data['id'] ?? null, $data['code'] ?? null);
				echo json_encode(ResellerAPIWrapper::getActiveCode($idOrCode), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'generate_active_codes':
			case 'create_active_code':
			case 'generate':
			case 'create':
				echo json_encode(ResellerAPIWrapper::generateActiveCodes($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'edit_active_code':
			case 'edit':
			case 'update':
				$id = (int) ($data['id'] ?? 0);
				unset($data['id']);
				echo json_encode(ResellerAPIWrapper::editActiveCode($id, $data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'delete_active_code':
			case 'delete':
				$id = (int) ($data['id'] ?? 0);
				echo json_encode(ResellerAPIWrapper::deleteActiveCode($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'enable_active_code':
			case 'enable':
				$id = (int) ($data['id'] ?? 0);
				echo json_encode(ResellerAPIWrapper::enableActiveCode($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'disable_active_code':
			case 'disable':
				$id = (int) ($data['id'] ?? 0);
				echo json_encode(ResellerAPIWrapper::disableActiveCode($id), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'reset_active_code_device':
			case 'reset_device':
				$idOrCode = ActiveCodeService::reference($data['id'] ?? null, $data['code'] ?? null);
				echo json_encode(ResellerAPIWrapper::resetActiveCodeDevice($idOrCode), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'mass_active_codes':
			case 'mass':
				$subAction = (string) ($data['sub_action'] ?? $data['action_type'] ?? '');
				$ids = $data['ids'] ?? [];
				echo json_encode(ResellerAPIWrapper::massActiveCodes($subAction, $ids, $data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'get_active_codes_batches':
			case 'batches':
				$batchName = !empty($data['batch_name']) ? (string) $data['batch_name'] : null;
				echo json_encode(ResellerAPIWrapper::getActiveCodesBatches($batchName), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			case 'export_active_code_batch':
			case 'export':
				$batchName = (string) ($data['batch_name'] ?? '');
				$format = (string) ($data['format'] ?? 'json');
				echo json_encode(ResellerAPIWrapper::exportActiveCodeBatch($batchName, $format), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;

			default:
				echo json_encode([
					'status' => 'STATUS_FAILURE',
					'error' => "Invalid or unrecognized reseller active code action: '{$action}'"
				], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
				break;
		}
	}
}
