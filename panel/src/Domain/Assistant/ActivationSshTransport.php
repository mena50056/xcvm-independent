<?php
declare(strict_types=1);
namespace XcVm\Domain\Assistant;
use XcVm\Cli\Commands\SshSession;
use XcVm\Domain\Server\InstallCredentials;

/** Root channel restricted by its caller to the activation-only installer. */
class ActivationSshTransport {
    private mixed $connection;private mixed $sftp;public readonly string $fingerprint;
    public function __construct(string $host,int $port,string $password,?string $pin) {
        $this->connection=SshSession::open($host,$port,$error);if(!$this->connection)throw new \RuntimeException('ssh_connection');
        try{
            $key=InstallCredentials::normalizeHostKey((string)ssh2_fingerprint($this->connection,SSH2_FINGERPRINT_SHA1|SSH2_FINGERPRINT_HEX));
            if($key===null||($pin!==null&&!hash_equals($pin,$key)))throw new \RuntimeException('ssh_fingerprint');
            $this->fingerprint=$key;
            if(!@ssh2_auth_password($this->connection,'root',$password))throw new \RuntimeException('ssh_authentication');
            $this->sftp=@ssh2_sftp($this->connection);if(!$this->sftp)throw new \RuntimeException('transfer_failed');
        }catch(\Throwable $e){$this->close();throw $e;}
    }
    public function send(string $local,string $remote): void {
        if(!is_file($local)||is_link($local))throw new \RuntimeException('transfer_failed');
        $reader=fopen($local,'rb');$writer=@fopen('ssh2.sftp://'.intval($this->sftp).$remote,'wb');
        if(!$reader||!$writer){if(is_resource($reader))fclose($reader);if(is_resource($writer))fclose($writer);throw new \RuntimeException('transfer_failed');}
        try{$bytes=stream_copy_to_stream($reader,$writer);}finally{fclose($reader);fclose($writer);}
        if($bytes!==filesize($local)||!ssh2_sftp_chmod($this->sftp,$remote,0600))throw new \RuntimeException('transfer_failed');
        $actual=trim($this->run('sha256sum '.escapeshellarg($remote).' | cut -d " " -f1',30));
        if(!hash_equals((string)hash_file('sha256',$local),$actual))throw new \RuntimeException('transfer_failed');
    }
    public function run(string $command,int $timeout=45): string {
        $marker='__ACTIVATION_'.bin2hex(random_bytes(12)).'__';
        $wrapped='bash -lc '.escapeshellarg("set -euo pipefail\n".$command).'; rc=$?; printf '.escapeshellarg("\n".$marker.'%d'."\n").' "$rc"';
        $out=ssh2_exec($this->connection,$wrapped);if(!$out)throw new \RuntimeException('installer_failed');$err=ssh2_fetch_stream($out,SSH2_STREAM_STDERR);
        stream_set_blocking($out,false);stream_set_blocking($err,false);$body='';$until=microtime(true)+$timeout;
        try{while(!feof($out)||!feof($err)){$chunk=stream_get_contents($out);if(is_string($chunk))$body=substr($body.$chunk,-65536);stream_get_contents($err);if(microtime(true)>$until)throw new \RuntimeException('remote_timeout');usleep(20000);}}
        finally{fclose($err);fclose($out);}
        if(!preg_match('/'.preg_quote($marker,'/').'(\d+)\s*$/',$body,$match)||(int)$match[1]!==0)throw new \RuntimeException('installer_failed');
        return (string)preg_replace('/\n?'.preg_quote($marker,'/').'\d+\s*$/','',$body);
    }
    public function close(): void {if(isset($this->connection)&&$this->connection&&function_exists('ssh2_disconnect'))@ssh2_disconnect($this->connection);$this->connection=false;}
}
