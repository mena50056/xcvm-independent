"""Build a reproducible descriptor for MAIN's SQLite/ZIP modules; never installs services."""
import argparse,hashlib,json,os,pathlib,shutil,subprocess,tarfile
from migration_runtime import ABI,MODULES,SOURCES,regular

def build(php,source_archive,output):
    php=pathlib.Path(php).resolve();source_archive=pathlib.Path(source_archive);output=pathlib.Path(output)
    if output.exists() or output.is_symlink() or not output.is_absolute() or str(output)=='/':raise ValueError('Use a new absolute output directory')
    binary=regular(php,128*1024*1024);env=dict(os.environ,PHP_INI_SCAN_DIR='');env.pop('PHPRC',None)
    info=json.loads(subprocess.check_output([str(php),'-n','-r',"echo json_encode(['version'=>PHP_VERSION,'zts'=>(bool)PHP_ZTS,'debug'=>(bool)PHP_DEBUG]);"],env=env,text=True))
    if info['version'] not in SOURCES or info['zts'] or info['debug']:raise ValueError('Matching non-debug, non-ZTS MAIN PHP required')
    digest=hashlib.sha256(regular(source_archive,50*1024*1024)).hexdigest()
    if digest!=SOURCES[info['version']]:raise ValueError('Pinned official PHP source checksum mismatch')
    if shutil.disk_usage(output.parent).free<2*1024**3:raise ValueError('Build disk space is insufficient')
    for command in ['make','pkg-config','gcc']:
        if not shutil.which(command):raise ValueError('Missing build dependency: '+command)
    subprocess.run(['pkg-config','--exists','sqlite3','libzip'],check=True)
    output.mkdir(mode=0o700);work=output/'build';work.mkdir(mode=0o700);prefix='php-'+info['version']
    with tarfile.open(source_archive) as archive:
        total=0
        for item in archive:
            path=pathlib.PurePosixPath(item.name);total+=item.size
            if path.is_absolute() or '..' in path.parts or not path.parts or path.parts[0]!=prefix or not(item.isfile() or item.isdir()) or total>1024**3:raise ValueError('Unsafe PHP source member')
        archive.extractall(work)
    source=work/prefix
    with (output/'build.log').open('wb') as log:
        for argv in [['./configure','--prefix='+str(work/'build-only'),'--disable-all','--enable-cli','--enable-pdo','--with-pdo-sqlite=shared','--with-zip=shared','--without-pear'],['make','-j1','ext/pdo_sqlite/pdo_sqlite.la','ext/zip/zip.la']]:
            subprocess.run(['nice','-n','15',*argv],cwd=source,env=env,stdout=log,stderr=log,check=True,timeout=600)
    modules={}
    for name in MODULES:
        built=source/'ext'/name.removesuffix('.so')/'.libs'/name;data=regular(built,32*1024*1024);target=output/name;target.write_bytes(data);target.chmod(0o600);modules[name]=hashlib.sha256(data).hexdigest()
    check="if(!extension_loaded('pdo_sqlite')||!class_exists('ZipArchive'))exit(1);$p=new PDO('sqlite::memory:');$p->exec('CREATE TABLE probe(id INTEGER)');echo 'ready';"
    result=subprocess.run([str(php),'-n',*[arg for name in MODULES for arg in ['-d','extension='+str(output/name)]],'-r',check],env=env,text=True,capture_output=True,check=True,timeout=20)
    if result.stdout!='ready' or result.stderr:raise ValueError('Compiled modules failed the actual bundled PHP probe')
    manifest={'schema':1,'abi':ABI,'php':{**info,'binary_sha256':hashlib.sha256(binary).hexdigest()},'source_sha256':digest,'extensions':modules}
    (output/'manifest.json').write_text(json.dumps(manifest,sort_keys=True,indent=2)+'\n');(output/'manifest.json').chmod(0o600)
    return manifest

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--php',type=pathlib.Path,required=True);p.add_argument('--source-archive',type=pathlib.Path,required=True);p.add_argument('--output',type=pathlib.Path,required=True);a=p.parse_args();print(json.dumps(build(a.php,a.source_archive,a.output)))
