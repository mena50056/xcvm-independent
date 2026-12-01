<?php
declare(strict_types=1);
require dirname(__DIR__).'/hosted-ui/manager/Security.php';
require dirname(__DIR__).'/hosted-ui/manager/Sessions.php';
use Horus\Manager\Common;
use Horus\Manager\Security;
use Horus\Manager\Sessions;
use XcVm\Core\Auth\Totp;
function check(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
$state=sys_get_temp_dir().'/horus-owner-security-'.bin2hex(random_bytes(12));Common::directory($state);
try{
    $secret=Totp::base32Encode('12345678901234567890');
    // RFC 6238 Appendix B SHA-1 vectors, reduced to the configured six digits.
    foreach([59=>'287082',1111111109=>'081804',1111111111=>'050471',1234567890=>'005924',2000000000=>'279037',20000000000=>'353130'] as $time=>$code){
        check(Totp::code($secret,intdiv($time,30))===$code,'RFC SHA-1 vector');
        check(Totp::match($secret,$code,$time)===intdiv($time,30),'Accepted vector');
        check(Totp::match($secret,$code,$time,intdiv($time,30))===null,'Replay rejected');
    }
    $security=new Security($state);$sealed=$security->seal($secret);check($sealed!==$secret&&$security->open($sealed)===$secret,'Authenticated encryption round trip');
    $raw=base64_decode($sealed);$raw[30]=chr(ord($raw[30])^1);$rejected=false;try{$security->open(base64_encode($raw));}catch(RuntimeException){$rejected=true;}check($rejected,'Ciphertext authentication');
    $codes=Security::recoveryCodes();check(count(array_unique($codes))===10,'Ten random recovery codes');$account=['mfa'=>['secret'=>$sealed,'last_step'=>0,'recovery'=>array_map(Security::recoveryHash(...),$codes)]];
    check($security->consume($account,strtolower($codes[0]),true),'Recovery normalization');check(!$security->consume($account,$codes[0],true),'Recovery single use');check(count($account['mfa']['recovery'])===9,'Recovery consumed');
    rename($state.'/security-key.json',$state.'/saved-key.json');$rejected=false;try{$security->open($sealed);}catch(Throwable){$rejected=true;}check($rejected&&!file_exists($state.'/security-key.json'),'Missing key fails closed without replacing it');rename($state.'/saved-key.json',$state.'/security-key.json');
    session_id(bin2hex(random_bytes(16)));$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_USER_AGENT']="Device\nHeader";$sessions=new Sessions($state);$ids=[];
    for($i=0;$i<21;$i++){session_id(bin2hex(random_bytes(16)));$ids[]=$sessions->create('version');}
    $list=$sessions->listing($ids[20],'version');check(count($list)===20,'Active-session limit');check(!in_array($ids[0],array_column($list,'id'),true),'Oldest session evicted');check($sessions->valid($ids[20],'version'),'Current session authorized');
    $sessions->revokeOthers($ids[20]);check(count($sessions->listing($ids[20],'version'))===1,'Other sessions revoked');$sessions->revoke($ids[20]);check(!$sessions->valid($ids[20],'version'),'Current session revoked');
    for($i=0;$i<110;$i++)$sessions->event('signed_in');check(count($sessions->events())===25,'Bounded security history');
    check((fileperms($state.'/security.sqlite')&0077)===0,'Private SQLite file');
    echo "Owner security: RFC vectors, encryption, recovery, session limit and revocation passed\n";
}finally{
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($state,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($state);
}
