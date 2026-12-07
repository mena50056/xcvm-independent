<?php
declare(strict_types=1);

namespace Horus\Ui;

/** Local, tenant-scoped presentation data. It never contacts MAIN. */
final class Branding
{
    private static function base(): string
    {
        $base = (string) getenv('HORUS_UI_BASE_PATH');
        return preg_match('~^/[A-Z][A-Z0-9_]{0,23}$~D', $base) ? $base : '';
    }

    private static function configuration(): ?array
    {
        static $snapshots = [];
        $base = self::base();
        $state = (string) getenv('HORUS_UI_STATE');
        $key = $state . "\0" . $base;
        if (array_key_exists($key, $snapshots)) {
            return $snapshots[$key];
        }
        $snapshots[$key] = null;
        if ($base === '' || $state === '') {
            return null;
        }
        $file = rtrim($state, '/\\') . '/branding.json';
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $raw = @file_get_contents($file, false, null, 0, 4097);
        if ($raw === false || strlen($raw) > 4096) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['schema'] ?? null) !== 1
            || !is_string($data['panel'] ?? null) || '/' . $data['panel'] !== $base
            || !is_string($data['name'] ?? null) || $data['name'] !== trim($data['name'])
            || !preg_match('~\A[\p{L}\p{N}][\p{L}\p{N} ._-]{0,63}\z~u', $data['name'])
            || !in_array($data['mark'] ?? null, ['horus', 'aziptv'], true)) {
            return null;
        }
        return $snapshots[$key] = ['name' => $data['name'], 'mark' => $data['mark']];
    }

    public static function name(): string
    {
        return self::configuration()['name'] ?? 'حورس';
    }

    public static function customized(): bool
    {
        return self::configuration() !== null;
    }

    public static function logo(bool $control = false): string
    {
        if ((self::configuration()['mark'] ?? 'horus') === 'aziptv') {
            static $revision;
            $revision ??= substr((string) @hash_file('sha256', dirname(__DIR__, 2) . '/panel/src/Public/assets/admin/xcvm/aziptv-mark.svg'), 0, 12);
            return self::base() . '/control/assets/aziptv-mark.svg?v=' . $revision;
        }
        return $control ? self::base() . '/control/assets/horus.svg' : 'assets/xcvm/horus-mark.svg';
    }

    /** Values still require escaping for the HTML or JSON context they enter. */
    public static function publicData(bool $control = false): array
    {
        return ['name' => self::name(), 'logo' => self::logo($control), 'custom' => self::customized()];
    }
}
