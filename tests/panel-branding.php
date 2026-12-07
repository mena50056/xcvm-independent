<?php
declare(strict_types=1);
require dirname(__DIR__) . '/runtime/ui-shared/Branding.php';
use Horus\Ui\Branding;

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
    echo 'PASS ' . $message . PHP_EOL;
}

$root = sys_get_temp_dir() . '/horus-branding-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
$directories = [];
$originalState = getenv('HORUS_UI_STATE');
$originalBase = getenv('HORUS_UI_BASE_PATH');
$valid = ['schema' => 1, 'panel' => 'AZIPTV', 'name' => 'AZIPTV', 'mark' => 'aziptv'];
function state(array|string|null $payload, string $base = '/AZIPTV'): string
{
    global $root, $directories;
    $directory = $root . '/' . count($directories);
    mkdir($directory, 0700);
    $directories[] = $directory;
    if ($payload !== null) file_put_contents($directory . '/branding.json', is_array($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $payload);
    putenv('HORUS_UI_STATE=' . $directory);
    putenv('HORUS_UI_BASE_PATH=' . $base);
    return $directory;
}

try {
    state(null);
    check(Branding::publicData() === ['name' => 'حورس', 'logo' => 'assets/xcvm/horus-mark.svg', 'custom' => false], 'Missing private branding preserves the original panel identity');
    check(Branding::logo(true) === '/AZIPTV/control/assets/horus.svg', 'Default setup logo keeps its tenant path');
    state($valid);
    $custom = Branding::publicData();
    check($custom['name'] === 'AZIPTV' && $custom['custom'] && preg_match('~^/AZIPTV/control/assets/aziptv-mark\.svg\?v=[a-f0-9]{12}$~D', $custom['logo']) === 1, 'AZIPTV uses the fixed local logo with a content revision');
    check(Branding::publicData(true) === $custom, 'Native and setup screens share the same branded logo');
    putenv('HORUS_UI_BASE_PATH=/SER2');
    check(!Branding::customized() && Branding::name() === 'حورس', 'Changing tenant cannot reuse another tenant identity');
    foreach ([
        ['schema' => '1'], ['panel' => 'SER2'], ['name' => '<img src=x>'],
        ['name' => "AZIPTV\n"], ['name' => ' AZIPTV'], ['name' => str_repeat('A', 65)],
        ['name' => str_repeat('ح', 65)], ['mark' => '../../private'], ['mark' => 'https://example.com/logo.svg'],
    ] as $change) {
        state(array_replace($valid, $change));
        check(!Branding::customized(), 'Invalid branding is rejected: ' . (string) array_key_first($change));
    }
    foreach (['{broken', str_repeat(' ', 4097), '{"schema":1,"name":null}', 'null'] as $raw) {
        state($raw);
        check(!Branding::customized(), 'Malformed or oversized private data falls back safely');
    }
    state(array_replace($valid, ['name' => str_repeat('ح', 64), 'mark' => 'horus']));
    check(Branding::customized() && Branding::name() === str_repeat('ح', 64) && Branding::logo() === 'assets/xcvm/horus-mark.svg', 'Unicode names respect the character limit and logo allowlist');
    state($valid, '/AZIPTV/../SER2');
    check(!Branding::customized() && Branding::logo(true) === '/control/assets/horus.svg', 'An invalid tenant path never enters an asset URL');
    $target = state($valid);
    $linked = state(null);
    if (@symlink($target . '/branding.json', $linked . '/branding.json')) {
        check(!Branding::customized(), 'Symlinked private branding is rejected');
    }
} finally {
    putenv($originalState === false ? 'HORUS_UI_STATE' : 'HORUS_UI_STATE=' . $originalState);
    putenv($originalBase === false ? 'HORUS_UI_BASE_PATH' : 'HORUS_UI_BASE_PATH=' . $originalBase);
    foreach ($directories as $directory) {
        if (is_file($directory . '/branding.json') || is_link($directory . '/branding.json')) unlink($directory . '/branding.json');
        rmdir($directory);
    }
    rmdir($root);
}
