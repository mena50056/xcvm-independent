"""Build a separate GUI PHP profile from verified source; never restarts services."""
import argparse,hashlib,json,os,pathlib,shutil,subprocess,tarfile
VERSION='8.3.37'
SOURCE_SHA256='0237af84478b7a7649d3964153f1b8653d622550b846f56d63062de683fb86bb'
DEPENDENCIES=['build-essential','pkg-config','libxml2-dev','libsqlite3-dev','libssl-dev','libcurl4-openssl-dev','libonig-dev','zlib1g-dev','libzip-dev','libsodium-dev','libpng-dev','libjpeg-dev','libwebp-dev','libfreetype6-dev']
def build(root,archive,igbinary,igbinary_sha256,install_dependencies=False):
    root=pathlib.Path(root);archive=pathlib.Path(archive);igbinary=pathlib.Path(igbinary)
    if not root.is_absolute() or root.resolve()==pathlib.Path('/') or root.is_symlink():raise ValueError('Use a dedicated absolute GUI runtime root')
    if hashlib.sha256(archive.read_bytes()).hexdigest()!=SOURCE_SHA256:raise ValueError('Pinned PHP source checksum mismatch')
    if hashlib.sha256(igbinary.read_bytes()).hexdigest()!=igbinary_sha256 or igbinary_sha256==SOURCE_SHA256:raise ValueError('Verified PHP 8.3 igbinary module required')
    prefix=root/'runtime/php-full';work=root/'build/full-php';
    if prefix.exists() or prefix.is_symlink():raise ValueError('Existing full PHP profile is preserved; choose another root')
    work.mkdir(parents=True,exist_ok=True,mode=0o700);log=(work/'build.log').open('ab');env=dict(os.environ,DEBIAN_FRONTEND='noninteractive',NEEDRESTART_MODE='l',PHP_INI_SCAN_DIR='')
    def run(args,cwd=None,timeout=1800):
        result=subprocess.run(args,cwd=cwd,env=env,stdout=log,stderr=log,timeout=timeout)
        if result.returncode:raise RuntimeError('GUI PHP build failed; see '+str(work/'build.log'))
    if install_dependencies:run(['apt-get','-o','DPkg::Lock::Timeout=180','install','-y','--no-install-recommends',*DEPENDENCIES])
    source=work/('php-'+VERSION)
    if source.exists():raise ValueError('Existing build tree is preserved; use a clean build root')
    with tarfile.open(archive) as bundle:
        for item in bundle:
            path=pathlib.PurePosixPath(item.name)
            if path.is_absolute() or '..' in path.parts or not path.parts or path.parts[0]!='php-'+VERSION or item.issym() or item.islnk() or not (item.isfile() or item.isdir()):raise ValueError('Unsafe PHP source member')
        bundle.extractall(work)
    args=['./configure','--prefix='+str(prefix),'--with-config-file-path='+str(prefix/'etc'),'--disable-all','--enable-cli','--enable-fpm','--with-fpm-user=www-data','--with-fpm-group=www-data','--with-openssl','--with-curl','--with-zlib','--with-sodium','--enable-mbstring','--enable-session','--enable-filter','--enable-tokenizer','--enable-pdo','--with-pdo-sqlite','--with-sqlite3','--with-pdo-mysql=mysqlnd','--enable-mysqlnd','--enable-opcache','--enable-ctype','--enable-phar','--enable-posix','--enable-fileinfo','--with-iconv','--with-libxml','--enable-dom','--enable-simplexml','--enable-xml','--enable-xmlreader','--enable-xmlwriter','--enable-gd','--with-jpeg','--with-webp','--with-freetype','--with-zip']
    run(args,source);run(['nice','-n','15','make','-j2'],source);run(['make','install'],source)
    extensions=pathlib.Path(subprocess.check_output([str(prefix/'bin/php-config'),'--extension-dir'],text=True).strip());shutil.copyfile(igbinary,extensions/'igbinary.so');ini=prefix/'etc/php.ini';ini.parent.mkdir(parents=True,exist_ok=True)
    ini.write_text('date.timezone=UTC\nmemory_limit=256M\ndisplay_errors=Off\nlog_errors=On\nopenssl.cafile=/etc/ssl/certs/ca-certificates.crt\nopenssl.capath=/etc/ssl/certs\nextension='+str(extensions/'igbinary.so')+'\nzend_extension='+str(extensions/'opcache.so')+'\nopcache.enable=1\nopcache.validate_timestamps=1\n')
    check=pathlib.Path(__file__).resolve().parents[1]/'hosted-ui/full/check_runtime.php';run([str(prefix/'bin/php'),str(check)])
    print(json.dumps({'GUI_PHP':VERSION,'prefix':str(prefix),'existing_PHP_preserved':True,'services_restarted':False}))
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--root',default='/opt/horus-ui');p.add_argument('--source-archive',type=pathlib.Path,required=True);p.add_argument('--igbinary-extension',type=pathlib.Path,required=True);p.add_argument('--igbinary-sha256',required=True);p.add_argument('--install-build-deps',action='store_true');a=p.parse_args();build(a.root,a.source_archive,a.igbinary_extension,a.igbinary_sha256,a.install_build_deps)
