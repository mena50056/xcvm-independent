<?php
declare(strict_types=1);
namespace Horus\Manager;
require_once __DIR__.'/Common.php';
require_once dirname(__DIR__,2).'/panel/src/Core/Auth/Totp.php';

/** Called while owner.lock is held. Secrets are returned only during enrollment. */
final class Security {
    public function __construct(private string $state) {}
    private function key(bool $create=false): string {
        $path=$this->state.'/security-key.json';
        if(!file_exists($path)&&!is_link($path)&&$create)Common::write($path,['key'=>base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))]);
        if(!is_file($path)||is_link($path))throw new \RuntimeException('SECURITY_KEY_REQUIRED');
        $key=base64_decode((string)(Common::read($path,1024)['key']??''),true);
        if($key===false||strlen($key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES)throw new \RuntimeException('SECURITY_KEY_REQUIRED');
        return $key;
    }
    public function seal(string $secret): string {
        $key=$this->key(true);$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox($secret,$nonce,$key));
    }
    public function open(string $sealed): string {
        $raw=base64_decode($sealed,true);
        if($raw===false||strlen($raw)<SODIUM_CRYPTO_SECRETBOX_NONCEBYTES+SODIUM_CRYPTO_SECRETBOX_MACBYTES)throw new \RuntimeException('INVALID_SECURITY_STATE');
        $secret=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$this->key());
        if($secret===false)throw new \RuntimeException('SECURITY_KEY_REQUIRED');return $secret;
    }
    public static function recoveryHash(string $code): string {return hash('sha256',strtoupper(str_replace(['-',' '],'',trim($code))));}
    public static function recoveryCodes(): array {
        $codes=[];for($i=0;$i<10;$i++)$codes[]=implode('-',str_split(strtoupper(bin2hex(random_bytes(10))),5));return $codes;
    }
    /** Consume under owner.lock; persist the changed account before granting access. */
    public function consume(array &$account,mixed $code,bool $recovery=false): bool {
        if(empty($account['mfa']['secret'])||!is_string($code)||strlen($code)>64)return false;
        if($recovery){
            if(!preg_match('/^[A-F0-9]{20}$/D',strtoupper(str_replace(['-',' '],'',trim($code)))))return false;$hash=self::recoveryHash($code);
            foreach($account['mfa']['recovery']??[] as $i=>$stored)if(hash_equals($stored,$hash)){array_splice($account['mfa']['recovery'],$i,1);return true;}return false;
        }
        $step=\XcVm\Core\Auth\Totp::match($this->open($account['mfa']['secret']),trim($code),time(),(int)($account['mfa']['last_step']??0));
        if($step===null)return false;$account['mfa']['last_step']=$step;return true;
    }
}
