<?php
declare(strict_types=1);
namespace XcVm\Domain\Backup;

/** The independent core's identity and keys must travel together, inside the encrypted bundle only. */
final class IndependentRecovery {
    public static function files(string $state, string $config): array {
        $files = []; $total = 0; $roots = [realpath($state), realpath($config)];
        if (in_array(false, $roots, true)) throw new \RuntimeException('INVALID_RECOVERY_DIRECTORY');
        $add = static function (string $source, string $name, bool $required = false) use (&$files, &$total,$roots): void {
            if (!file_exists($source) && !$required) return;
            $real=realpath($source);
            if ($real === false || !array_filter($roots,static fn($root)=>str_starts_with($real,$root.DIRECTORY_SEPARATOR))) throw new \RuntimeException('INVALID_RECOVERY_PATH');
            if (!is_file($source) || is_link($source) || !is_readable($source) || filesize($source) > 8 * 1024 * 1024) throw new \RuntimeException('RECOVERY_FILE_UNREADABLE');
            $bytes = file_get_contents($source);
            if ($bytes === false || ($total += strlen($bytes)) > 32 * 1024 * 1024) throw new \RuntimeException('RECOVERY_BUNDLE_LIMIT');
            $files[$name] = $bytes;
        };
        if (is_link($state) || is_link($config)) throw new \RuntimeException('INVALID_RECOVERY_DIRECTORY');
        foreach (['master.key', 'identity.json', 'config.enc', 'root.enc', 'panel.enc'] as $name) $add($state . '/' . $name, 'independent/state/' . $name, in_array($name, ['master.key','identity.json','config.enc'], true));
        if (strlen($files['independent/state/master.key']) !== 32) throw new \RuntimeException('INVALID_RECOVERY_MASTER_KEY');
        foreach (['management.json','ui-runtime/grants.json'] as $name) $add($state . '/' . $name, 'independent/state/' . $name);
        // Imported Master compatibility is selected by a MAIN-only file; its
        // application key is deliberately absent from the SQL context tables.
        // Preserve only this known configuration, never sessions or debug files.
        $master = $state . '/master-activation';
        $masterConfig = $master . '/config.json';
        if (is_link($master) || is_link($masterConfig) || (file_exists($master) && !is_dir($master))) throw new \RuntimeException('INVALID_RECOVERY_DIRECTORY');
        if (file_exists($masterConfig)) {
            if (filesize($masterConfig) > 32768) throw new \RuntimeException('RECOVERY_MASTER_CONFIGURATION_LIMIT');
            if (DIRECTORY_SEPARATOR === '/' && (fileperms($masterConfig) & 0077) !== 0) throw new \RuntimeException('RECOVERY_MASTER_CONFIGURATION_PERMISSIONS');
            $add($masterConfig, 'independent/state/master-activation/config.json');
        }
        $mirror = $state . '/catalog-mirror';
        if (is_link($mirror)) throw new \RuntimeException('INVALID_RECOVERY_DIRECTORY');
        if (file_exists($mirror . '/source.key') || file_exists($mirror . '/sources.recovery.json')) {
            foreach (['source.key','sources.recovery.json'] as $name) $add($mirror . '/' . $name, 'independent/state/catalog-mirror/' . $name, true);
            if (strlen($files['independent/state/catalog-mirror/source.key']) !== 32) throw new \RuntimeException('INVALID_RECOVERY_SOURCE_KEY');
        }
        foreach (['proxy_secret', 'proxy_main_url', 'assistant.json', 'modules.php'] as $name) $add($config . '/' . $name, 'independent/config/' . $name);
        $proxy = $config . '/horus_proxy';
        if (is_link($proxy)) throw new \RuntimeException('INVALID_RECOVERY_DIRECTORY');
        foreach (glob($proxy . '/*.json') ?: [] as $path) {
            // Pending restart operations and live monitor samples are deliberately not replayed on recovery.
            if (preg_match('/^[1-9][0-9]*(?:\.applied)?\.json$/D', basename($path))) $add($path, 'independent/config/horus_proxy/' . basename($path));
        }
        foreach (glob($proxy . '/history/*/*.json') ?: [] as $path) {
            if (preg_match('/^[1-9][0-9]*$/D', basename(dirname($path))) && preg_match('/^[a-zA-Z0-9_-]+\.json$/D', basename($path))) $add($path, 'independent/config/horus_proxy/history/' . basename(dirname($path)) . '/' . basename($path));
        }
        $manifest = ['version'=>1, 'kind'=>'horus-independent-main', 'files'=>array_map(static fn($bytes)=>hash('sha256',$bytes), $files),
            'restore'=>['state'=>'XCVM_LAB_STATE', 'config'=>'MAIN_HOME/config', 'database'=>'Restore the paired SQL export into an isolated database first.', 'tls'=>'Provision TLS and services separately; verify proxy origin trust before switching traffic.']];
        if (isset($files['independent/state/master-activation/config.json'])) $manifest['restore']['master_activation'] = 'Restore master-activation/config.json under XCVM_LAB_STATE with owner-only permissions, then set HORUS_MASTER_ACTIVATION_CONFIG to its absolute path on MAIN services. Preserve the saved context and enabled state; SQL alone does not select or configure this imported backend.';
        $files['independent/manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
        return $files;
    }
}
