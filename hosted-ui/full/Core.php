<?php
declare(strict_types=1);

/** UI compatibility surface. MAIN secrets and processes are never initialized here. */
final class XC_VM {
    public static function db_connect(bool $migrate=false): PDO {return \Horus\Ui\Frontend\Runtime::database($migrate);}
    public static function redis_connect(): Redis {return new Redis();}
    public static function config_server(): array {static $config;return $config??=\Horus\Ui\Frontend\Runtime::core('config_server');}
    public static function license_valid(): bool {return true;}
    public static function license_check(): bool {return true;}
    public static function verify_branding(): bool {return true;}
    public static function identity_present(): array {return self::__callStatic(__FUNCTION__,[]);}
    public static function install_id(): string {return self::__callStatic(__FUNCTION__,[]);}
    public static function env_fingerprint(): string {return self::__callStatic(__FUNCTION__,[]);}
    public static function panel_pk(): string {return self::__callStatic(__FUNCTION__,[]);}
    public static function cluster_info(): array {return self::__callStatic(__FUNCTION__,[]);}
    public static function cluster_session(string $record,string $uuid,bool $hard=false): array {return self::__callStatic(__FUNCTION__,func_get_args());}
    public static function cluster_pack(string $installId,?int $version=2): string {return self::__callStatic(__FUNCTION__,func_get_args());}
    public static function cluster_sign(string $tag,string $payload): string {return self::__callStatic(__FUNCTION__,func_get_args());}
    public static function cluster_verify(string $tag,string $payload,string $signature,string $key): bool {return self::__callStatic(__FUNCTION__,func_get_args());}
    public static function config_pack(string $installId,mixed $params,?string $key=null): string {return self::__callStatic(__FUNCTION__,func_get_args());}
    public static function cluster_last_error(): ?string {return null;}
    public static function __callStatic(string $method,array $args): mixed {return \Horus\Ui\Frontend\Runtime::core($method,$args);}
}

final class IndependentLabNetwork {
    public static function databasesLocal(): bool {
        return (bool) (\Horus\Ui\Frontend\Runtime::call('health')['databases_local'] ?? false);
    }
}
