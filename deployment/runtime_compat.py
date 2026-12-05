"""Native distribution packages and verified bundled-runtime readiness.

The PHP runtime does not link to a particular ICU SONAME. Ubuntu supplies the
libraries needed by its own libxml2/curl packages; never mix distribution apt
repositories or alias one library ABI to another to satisfy the runtime.
"""
import argparse
import hashlib
import json
import os
import pathlib
import re
import subprocess

from platforms import host, require_release

ABI = 'no-debug-non-zts-20230831'
PHP = 'panel/src/bin/php/bin/php'
EXTENSIONS = 'panel/src/bin/php/lib/php/extensions/' + ABI
GO = ('panel/src/bin/xc_agent/xc_agent', 'panel/src/bin/xc_fanout/xc_fanout')
MODULES = ('igbinary.so', 'redis.so', 'ssh2.so', 'maxminddb.so', 'opcache.so')


def packages(version, role):
    """Return only packages native to an explicitly supported release."""
    if version not in ('22.04', '24.04') or role not in ('main', 'node'):
        raise ValueError('SUPPORTED_UBUNTU_AND_ROLE_REQUIRED')
    noble = version == '24.04'
    result = ['ca-certificates', 'ffmpeg', 'libssl3t64' if noble else 'libssl3',
              'sudo', 'python3', 'python3-venv', 'openssl']
    if role == 'main':
        result += ['libonig5', 'libzip4t64' if noble else 'libzip4', 'libsodium23',
                   'libmaxminddb0', 'libssh2-1t64' if noble else 'libssh2-1', 'libxml2',
                   'libcurl3t64-gnutls' if noble else 'libcurl3-gnutls', 'libsqlite3-0',
                   'libpng16-16t64' if noble else 'libpng16-16', 'libjpeg-turbo8',
                   'libfreetype6', 'libxslt1.1', 'libicu74' if noble else 'libicu70']
    return result


def verified_files(root, role):
    """Do not execute a binary or load an extension absent from the manifest."""
    root = pathlib.Path(root)
    if role not in ('main', 'node') or root.is_symlink():
        raise ValueError('VERIFIED_RUNTIME_REQUIRED')
    manifest = root / 'release.json'
    if manifest.is_symlink():
        raise ValueError('VERIFIED_RUNTIME_REQUIRED')
    release = json.loads(manifest.read_text())
    runtime = release.get('runtime_sha256', {})
    if release.get('role') != role or not isinstance(runtime, dict):
        raise ValueError('VERIFIED_RUNTIME_REQUIRED')
    required = set(GO)
    if role == 'main':
        required.add(PHP)
        required.update(EXTENSIONS + '/' + name for name in MODULES)
        if release.get('migration_runtime') is not None:
            required.update(EXTENSIONS + '/' + name for name in ('pdo_sqlite.so', 'zip.so'))
    if not required <= runtime.keys():
        raise ValueError('VERIFIED_RUNTIME_MODULE_MISSING')
    for name, digest in runtime.items():
        if not isinstance(name, str) or not isinstance(digest, str) or not re.fullmatch('[a-f0-9]{64}', digest):
            raise ValueError('INVALID_RUNTIME_CHECKSUM')
        rel = pathlib.PurePosixPath(name)
        if rel.is_absolute() or '..' in rel.parts or '\\' in name or not (name.startswith('panel/src/bin/') or name == 'runtime/bin/horus-management'):
            raise ValueError('INVALID_RUNTIME_PATH')
        path = root / rel
        if any(part.is_symlink() for part in [path, *path.parents] if part != root.parent) or not path.is_file():
            raise ValueError('RUNTIME_FILE_OR_PARENT_CHANGED')
        if path.stat().st_mode & 0o022:
            raise ValueError('RUNTIME_FILE_WRITABLE_BY_OTHERS')
        if hashlib.sha256(path.read_bytes()).hexdigest() != digest:
            raise ValueError('RUNTIME_CHECKSUM_CHANGED')
        header = path.read_bytes()[:20]
        if len(header) < 20 or header[:6] != b'\x7fELF\x02\x01' or header[18:20] != b'\x3e\x00':
            raise ValueError('AMD64_ELF_RUNTIME_REQUIRED')
    return release


PHP_SMOKE = r'''
$required=['bcmath','ctype','curl','dom','fileinfo','gd','igbinary','mbstring','mysqli','openssl','pcntl','PDO','pdo_mysql','posix','redis','session','SimpleXML','sockets','sodium','ssh2','maxminddb','xsl','Zend OPcache'];
$checks=['php_abi'=>PHP_VERSION_ID>=80300&&PHP_VERSION_ID<80400,'modules'=>!array_diff($required,get_loaded_extensions())];
$checks['mysql_driver']=in_array('mysql',PDO::getAvailableDrivers(),true);
$checks['curl']=is_string(curl_version()['version']??null);
$doc=new DOMDocument();$checks['xml']=$doc->loadXML('<horus><ready/></horus>');
$checks['mbstring']=mb_strlen('حورس','UTF-8')===4;
$checks['gd']=(bool)imagecreatetruecolor(1,1);
$key=sodium_crypto_secretbox_keygen();$nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
$checks['sodium']=sodium_crypto_secretbox_open(sodium_crypto_secretbox('ready',$nonce,$key),$nonce,$key)==='ready';
$checks['openssl']=openssl_decrypt(openssl_encrypt('ready','aes-256-gcm',$key,OPENSSL_RAW_DATA,str_repeat('x',12),$tag),'aes-256-gcm',$key,OPENSSL_RAW_DATA,str_repeat('x',12),$tag)==='ready';
if($argv[1]==='migration'){
 $db=new PDO('sqlite::memory:');$db->exec('CREATE TABLE ready (id INTEGER)');$db->exec('INSERT INTO ready VALUES(1)');$checks['sqlite']=(int)$db->query('SELECT id FROM ready')->fetchColumn()===1;
 $name=tempnam(sys_get_temp_dir(),'horus-runtime-');
 try{$zip=new ZipArchive();$checks['zip_open']=$zip->open($name,ZipArchive::OVERWRITE)===true;if($checks['zip_open']){$zip->addFromString('ready.txt','ready');$zip->close();$zip=new ZipArchive();$checks['zip_read']=$zip->open($name)===true&&$zip->getFromName('ready.txt')==='ready';$zip->close();}}
 finally{if(is_string($name)&&is_file($name))unlink($name);}
}
echo json_encode(['version'=>PHP_VERSION,'checks'=>$checks],JSON_THROW_ON_ERROR);
exit(in_array(false,$checks,true)?1:0);
'''


def check(root, role):
    platform = host()
    release = verified_files(root, role)
    require_release(release, platform['platform'])
    root = pathlib.Path(root)
    environment = dict(os.environ, PHP_INI_SCAN_DIR='', LC_ALL='C')
    for name, arguments in [(GO[0], ['version']), (GO[1], ['-version'])]:
        result = subprocess.run([str(root / name), *arguments], check=True, capture_output=True,
                                text=True, timeout=15, env=environment)
        if not result.stdout.strip():
            raise ValueError('NATIVE_RUNTIME_NOT_READY')
    result = {'platform': platform['platform'], 'role': role, 'runtime_checksums': True, 'native_runtime': True}
    if role == 'main':
        arguments = [str(root / PHP), '-n', '-d', 'display_errors=stderr', '-d', 'log_errors=0',
                     '-d', 'memory_limit=128M', '-d', 'extension_dir=' + str(root / EXTENSIONS)]
        for name in MODULES:
            arguments += ['-d', ('zend_extension=' if name == 'opcache.so' else 'extension=') + str(root / EXTENSIONS / name)]
        migration = release.get('migration_runtime') is not None
        if migration:
            for name in ('pdo_sqlite.so', 'zip.so'):
                arguments += ['-d', 'extension=' + str(root / EXTENSIONS / name)]
        arguments += ['-r', PHP_SMOKE, '--', 'migration' if migration else 'base']
        ready = subprocess.run(arguments, check=True, capture_output=True, text=True, timeout=30, env=environment)
        data = json.loads(ready.stdout)
        if ready.stderr.strip() or not data.get('checks') or not all(value is True for value in data['checks'].values()):
            raise ValueError('PHP_RUNTIME_NOT_READY')
        result.update(php_version=data['version'], php_checks=data['checks'])
    return result


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('operation', choices=['packages', 'check'])
    parser.add_argument('--role', choices=['main', 'node'], required=True)
    parser.add_argument('--root', default='/opt/horus_xc')
    args = parser.parse_args()
    if args.operation == 'packages':
        print(' '.join(packages(host()['version'], args.role)))
    else:
        print(json.dumps(check(args.root, args.role)))


if __name__ == '__main__':
    main()
