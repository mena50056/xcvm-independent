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
        if (!is_string($sub) || !in_array($sub, ['overview','save','preview','start','sync','status','review_categories','approve_categories','name_preview','categories'], true)
            || !is_string($raw) || strlen($raw) > 131072) $this->reject('MIRROR_INVALID_REQUEST', 400);
        try {
            $shape = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
            if (!$shape instanceof \stdClass) $this->reject('MIRROR_INVALID_REQUEST', 400);
            $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($input)) $this->reject('MIRROR_INVALID_REQUEST', 400);
            if ($sub === 'approve_categories' && property_exists($shape, 'decisions') && !is_array($shape->decisions))
                $this->reject('MIRROR_INVALID_REVIEW', 400);
            self::optionsShape($shape);
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $result = match ($sub) {
                'overview' => CatalogMirror::overview(),
                'save' => CatalogMirror::save($input),
                'preview' => CatalogMirror::preview(self::sourceId($input)),
                'start' => CatalogMirror::start(self::sourceId($input), self::text($input, 'token', 128)),
                'sync' => CatalogMirror::sync(self::sourceId($input)),
                'status' => CatalogMirror::job(self::text($input, 'id', 64)),
                'review_categories' => CatalogMirror::categoryReview(self::jobId($input),
                    self::integer($input, 'offset', 0, 0, 2000000), self::integer($input, 'limit', 10, 1, 50)),
                'approve_categories' => self::approve($input),
                'name_preview' => CatalogMirror::previewNames($input),
                'categories' => CatalogMirror::categoryOptions($input),
            };
            $this->ok(['data' => $result]);
        } catch (\JsonException|\InvalidArgumentException $error) {
            $this->reject(self::errorCode($error, 'MIRROR_INVALID_REQUEST'), 400);
        } catch (\Throwable $error) {
            $this->reject(self::errorCode($error, 'MIRROR_UNAVAILABLE'), 409);
        }
    }

    /** Preserve JSON object/list distinctions before associative decoding erases them. */
    private static function optionsShape(\stdClass $shape): void
    {
        foreach (['name_rules' => 'MIRROR_NAME_RULES', 'rules' => 'MIRROR_NAME_RULES',
            'content_types' => 'MIRROR_CONTENT_TYPES', 'items' => 'MIRROR_NAME_PREVIEW'] as $key => $error) {
            if (property_exists($shape, $key) && !is_array($shape->$key))
                throw new \InvalidArgumentException($error);
        }
        if (property_exists($shape, 'category_filter')) {
            if (!$shape->category_filter instanceof \stdClass)
                throw new \InvalidArgumentException('MIRROR_CATEGORY_FILTER');
            foreach (get_object_vars($shape->category_filter) as $kind => $ids) {
                if (!in_array($kind, ['live','movie','series'], true) || ($ids !== null && !is_array($ids)))
                    throw new \InvalidArgumentException('MIRROR_CATEGORY_FILTER');
            }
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

    private static function jobId(array $input): string
    {
        $id = self::text($input, 'id', 32);
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new \InvalidArgumentException('MIRROR_INVALID_REVIEW');
        return $id;
    }

    private static function integer(array $input, string $key, int $default, int $minimum, int $maximum): int
    {
        $value = $input[$key] ?? $default;
        if (!(is_int($value) || is_string($value)) || !preg_match('/^(?:0|[1-9][0-9]{0,7})$/D', (string) $value)
            || (int) $value < $minimum || (int) $value > $maximum)
            throw new \InvalidArgumentException('MIRROR_INVALID_REVIEW');
        return (int) $value;
    }

    private static function approve(array $input): array
    {
        $id = self::jobId($input);
        $token = self::text($input, 'token', 128);
        $all = array_key_exists('all', $input) ? $input['all'] : false;
        $decisions = array_key_exists('decisions', $input) ? $input['decisions'] : [];
        if (!is_bool($all) || !is_array($decisions) || !array_is_list($decisions) || count($decisions) > 10
            || (!$all && !$decisions)) throw new \InvalidArgumentException('MIRROR_INVALID_REVIEW');
        $seen = [];
        foreach ($decisions as $index => $decision) {
            if (!is_array($decision) || count($decision) !== 3
                || !in_array($decision['kind'] ?? null, ['live','movie','series'], true)
                || !(is_int($decision['id'] ?? null) || is_string($decision['id'] ?? null))
                || !preg_match('/^(?:0|[1-9][0-9]{0,17})$/D', (string) $decision['id'])
                || !is_string($decision['name'] ?? null) || $decision['name'] === '' || strlen($decision['name']) > 1024)
                throw new \InvalidArgumentException('MIRROR_INVALID_REVIEW');
            $key = $decision['kind'] . ':' . $decision['id'];
            if (isset($seen[$key])) throw new \InvalidArgumentException('MIRROR_INVALID_REVIEW');
            $seen[$key] = true;
            $decisions[$index]['id'] = (string) $decision['id'];
        }
        return CatalogMirror::approveCategories($id, $decisions, $all, $token);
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
