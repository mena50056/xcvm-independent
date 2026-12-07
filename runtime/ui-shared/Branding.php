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

    private static function customer(): bool
    {
        $base = (string) getenv('HORUS_UI_BASE_PATH');
        return self::base() !== '' || ($base === '' && (string) getenv('HORUS_UI_STATE') !== '');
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
            || preg_match('~horus|حورس~iu', $data['name'])
            || !in_array($data['mark'] ?? null, ['horus', 'aziptv'], true)) {
            return null;
        }
        return $snapshots[$key] = ['name' => $data['name'], 'mark' => $data['mark']];
    }

    public static function name(): string
    {
        $fallback = self::base() !== '' ? substr(self::base(), 1) : (self::customer() ? 'IPTV' : 'حورس');
        if (self::base() !== '' && preg_match('~horus|حورس~iu', $fallback)) $fallback = 'IPTV';
        return self::configuration()['name'] ?? $fallback;
    }

    public static function customized(): bool
    {
        return self::customer();
    }

    public static function logo(bool $control = false): string
    {
        if (self::customer()) {
            $asset = (self::configuration()['mark'] ?? null) === 'aziptv' ? 'aziptv-mark.svg' : 'panel-mark.svg';
            static $revisions = [];
            $file = dirname(__DIR__, 2) . '/panel/src/Public/assets/admin/xcvm/' . $asset;
            if (!is_file($file)) $file = dirname(__DIR__, 2) . '/hosted-ui/public/assets/' . $asset;
            $revisions[$asset] ??= substr((string) @hash_file('sha256', $file), 0, 12);
            return self::base() . '/control/assets/' . $asset . '?v=' . $revisions[$asset];
        }
        return $control ? self::base() . '/control/assets/horus.svg' : 'assets/xcvm/horus-mark.svg';
    }

    /** Values still require escaping for the HTML or JSON context they enter. */
    public static function publicData(bool $control = false): array
    {
        return ['name' => self::name(), 'logo' => self::logo($control), 'custom' => self::customized()];
    }

    /** Presentation copyright, independent of preserved third-party license notices. */
    public static function rights(string $language = 'en', ?int $year = null): string
    {
        $reserved = ['en' => 'All rights reserved.', 'ar' => 'جميع الحقوق محفوظة.',
            'fr' => 'Tous droits réservés.', 'es' => 'Todos los derechos reservados.'];
        return '© ' . ($year ?? (int) date('Y')) . ' ' . self::name() . ' — ' . ($reserved[$language] ?? $reserved['en']);
    }
}
