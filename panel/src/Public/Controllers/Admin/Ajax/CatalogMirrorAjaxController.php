<?php
declare(strict_types=1);
namespace XcVm\Public\Controllers\Admin\Ajax;

use XcVm\Core\Auth\Authorization;
use XcVm\Domain\External\CatalogMirror;

final class CatalogMirrorAjaxController extends BaseAjaxController
{
    public function index(): never
    {
        header('Cache-Control: no-store');
        if (!Authorization::isFullAdmin()) $this->reject('MIRROR_FORBIDDEN', 403);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $this->reject('MIRROR_POST_REQUIRED', 405);
        $this->requireXhr();
        $token = $_POST['csrf'] ?? null;
        if (!is_string($token) || !is_string($_SESSION['catalog_mirror_csrf'] ?? null)
            || !hash_equals($_SESSION['catalog_mirror_csrf'], $token)) $this->reject('MIRROR_CSRF', 403);
        $sub = $_POST['sub'] ?? '';
        $raw = $_POST['data'] ?? '{}';
        if (!is_string($sub) || !in_array($sub, ['overview','save','preview','start','sync','status'], true)
            || !is_string($raw) || strlen($raw) > 16384) $this->reject('MIRROR_INVALID_REQUEST', 400);
        try {
            $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($input)) $this->reject('MIRROR_INVALID_REQUEST', 400);
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $result = match ($sub) {
                'overview' => CatalogMirror::overview(),
                'save' => CatalogMirror::save($input),
                'preview' => CatalogMirror::preview(self::sourceId($input)),
                'start' => CatalogMirror::start(self::sourceId($input), self::text($input, 'token', 128)),
                'sync' => CatalogMirror::sync(self::sourceId($input)),
                'status' => CatalogMirror::job(self::text($input, 'id', 64)),
            };
            $this->ok(['data' => $result]);
        } catch (\JsonException|\InvalidArgumentException $error) {
            $this->reject(self::errorCode($error, 'MIRROR_INVALID_REQUEST'), 400);
        } catch (\Throwable $error) {
            $this->reject(self::errorCode($error, 'MIRROR_UNAVAILABLE'), 409);
        }
    }

    private static function sourceId(array $input): int
    {
        $id = $input['id'] ?? null;
        if (!(is_int($id) || is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id))
            throw new \InvalidArgumentException('MIRROR_INVALID_SOURCE');
        return (int) $id;
    }

    private static function text(array $input, string $key, int $limit): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || $value === '' || strlen($value) > $limit)
            throw new \InvalidArgumentException('MIRROR_INVALID_REQUEST');
        return $value;
    }

    private static function errorCode(\Throwable $error, string $fallback): string
    {
        return preg_match('/^MIRROR_[A-Z0-9_]{1,80}$/D', $error->getMessage()) ? $error->getMessage() : $fallback;
    }

    private function reject(string $error, int $status): never
    {
        http_response_code($status); $this->fail(['error' => $error]);
    }
}
