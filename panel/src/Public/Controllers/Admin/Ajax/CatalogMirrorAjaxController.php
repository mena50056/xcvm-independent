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
        if (!is_string($sub) || !in_array($sub, ['overview','save','schedule','preview','start','sync','status','review_categories','approve_categories','name_preview','categories','addition_choices','addition_draft','addition_items','addition_save','addition_apply'], true)
            || !is_string($raw) || strlen($raw) > 131072) $this->reject('MIRROR_INVALID_REQUEST', 400);
        try {
            $shape = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
            if (!$shape instanceof \stdClass) $this->reject('MIRROR_INVALID_REQUEST', 400);
            $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
            if (!is_array($input)) $this->reject('MIRROR_INVALID_REQUEST', 400);
            if ($sub === 'schedule' && (array_diff(array_keys($input), ['id','refresh_minutes'])
                || !is_int($input['refresh_minutes'] ?? null) || !in_array($input['refresh_minutes'], [0,15,60,360,1440], true)))
                $this->reject('MIRROR_SOURCE_INTERVAL', 400);
            if ($sub === 'approve_categories' && property_exists($shape, 'decisions') && !is_array($shape->decisions))
                $this->reject('MIRROR_INVALID_REVIEW', 400);
            self::optionsShape($shape);
            if (str_starts_with($sub, 'addition_')) self::additionShape($sub, $shape);
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            $result = match ($sub) {
                'overview' => CatalogMirror::overview(),
                'save' => CatalogMirror::save($input),
                'schedule' => CatalogMirror::schedule(self::sourceId($input), self::integer($input, 'refresh_minutes', -1, 0, 1440)),
                'preview' => CatalogMirror::preview(self::sourceId($input)),
                'start' => CatalogMirror::start(self::sourceId($input), self::text($input, 'token', 128)),
                'sync' => CatalogMirror::sync(self::sourceId($input)),
                'status' => CatalogMirror::job(self::text($input, 'id', 64)),
                'review_categories' => CatalogMirror::categoryReview(self::jobId($input),
                    self::integer($input, 'offset', 0, 0, 2000000), self::integer($input, 'limit', 10, 1, 50)),
                'approve_categories' => self::approve($input),
                'name_preview' => CatalogMirror::previewNames($input),
                'categories' => CatalogMirror::categoryOptions($input),
                'addition_choices' => CatalogMirror::additionChoices(),
                'addition_draft' => CatalogMirror::additionDraft(self::sourceId($input), self::text($input, 'job_id', 32), self::text($input, 'token', 128)),
                'addition_items' => CatalogMirror::additionItems($input),
                'addition_save' => CatalogMirror::additionSave($input),
                'addition_apply' => CatalogMirror::additionApply($input['draft'], $input['version']),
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

    private static function additionShape(string $sub, \stdClass $shape): void
    {
        $allowed = match ($sub) {
            'addition_choices' => [], 'addition_draft' => ['id','job_id','token'],
            'addition_items' => ['draft','kind','offset','limit','search','category','customized'],
            'addition_save' => ['draft','version','defaults','items','clear_default_secrets','apply_existing'],
            'addition_apply' => ['draft','version'],
        };
        if (array_diff(array_keys(get_object_vars($shape)), $allowed)) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        if (in_array($sub, ['addition_items','addition_save','addition_apply'], true)
            && (!is_string($shape->draft ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $shape->draft)))
            throw new \InvalidArgumentException('MIRROR_ADDITION_DRAFT');
        if (in_array($sub, ['addition_save','addition_apply'], true)
            && (!is_int($shape->version ?? null) || $shape->version < 1 || $shape->version > 2147483647))
            throw new \InvalidArgumentException('MIRROR_ADDITION_STALE');
        if ($sub === 'addition_draft' && (!is_string($shape->job_id ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $shape->job_id)))
            throw new \InvalidArgumentException('MIRROR_ADDITION_STALE');
        foreach (['apply_existing','customized'] as $key) if (property_exists($shape,$key) && !is_bool($shape->$key)) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        foreach (['offset'=>[0,2000000], 'limit'=>[1,50]] as $key=>$bounds) if (property_exists($shape,$key)
            && (!is_int($shape->$key) || $shape->$key < $bounds[0] || $shape->$key > $bounds[1])) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        if (property_exists($shape,'kind') && !in_array($shape->kind,['all','live','movie','series','episode'],true)) throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');
        foreach (['search'=>400,'category'=>18] as $key=>$limit) if (property_exists($shape,$key) && (!is_string($shape->$key) || strlen($shape->$key)>$limit)) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        if (property_exists($shape,'defaults')) {
            if (!$shape->defaults instanceof \stdClass) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
            foreach (get_object_vars($shape->defaults) as $kind=>$profile) {
                if (!in_array($kind,['live','movie','series','episode'],true) || !$profile instanceof \stdClass) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
                self::additionProfileShape($profile);
            }
        }
        if (property_exists($shape,'clear_default_secrets')) {
            if (!$shape->clear_default_secrets instanceof \stdClass) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
            foreach (get_object_vars($shape->clear_default_secrets) as $kind=>$keys) if (!in_array($kind,['live','movie','series','episode'],true) || !is_array($keys)) throw new \InvalidArgumentException('MIRROR_ADDITION_INVALID');
        }
        if (property_exists($shape,'items')) {
            if (!is_array($shape->items) || count($shape->items)>50) throw new \InvalidArgumentException('MIRROR_ADDITION_LIMIT');
            foreach ($shape->items as $item) {
                if (!$item instanceof \stdClass || array_diff(array_keys(get_object_vars($item)),['kind','id','settings','clear_secrets'])
                    || !in_array($item->kind ?? null,['live','movie','series','episode'],true) || !is_string($item->id ?? null)
                    || !preg_match('/^(?:0|[1-9][0-9]{0,17})$/D',$item->id) || !property_exists($item,'settings')
                    || ($item->settings !== null && !$item->settings instanceof \stdClass)
                    || (property_exists($item,'clear_secrets') && !is_array($item->clear_secrets))) throw new \InvalidArgumentException('MIRROR_ADDITION_ITEM');
                if ($item->settings !== null) self::additionProfileShape($item->settings);
            }
        }
    }

    private static function additionProfileShape(\stdClass $profile): void
    {
        foreach (['servers','category_ids','bouquet_ids','adaptive_link'] as $key)
            if (property_exists($profile,$key) && !is_array($profile->$key)) throw new \InvalidArgumentException('MIRROR_ADDITION_FIELD');
        if (isset($profile->servers)) foreach ($profile->servers as $node) if (!$node instanceof \stdClass) throw new \InvalidArgumentException('MIRROR_ADDITION_SERVER_INVALID');
        if (property_exists($profile,'auto_restart')) {
            $restart=$profile->auto_restart;
            if (!($restart instanceof \stdClass) && $restart !== []) throw new \InvalidArgumentException('MIRROR_ADDITION_FIELD');
            if ($restart instanceof \stdClass && property_exists($restart,'days') && !is_array($restart->days)) throw new \InvalidArgumentException('MIRROR_ADDITION_FIELD');
        }
        if (property_exists($profile,'external_push')) {
            $push=$profile->external_push;
            if (!($push instanceof \stdClass) && $push !== []) throw new \InvalidArgumentException('MIRROR_ADDITION_FIELD');
            if ($push instanceof \stdClass) foreach (get_object_vars($push) as $urls) if (!is_array($urls)) throw new \InvalidArgumentException('MIRROR_ADDITION_FIELD');
        }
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
