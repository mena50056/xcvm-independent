"""Verified, MAIN-only PHP extensions for customer backup conversion."""
import hashlib,json,pathlib
from install import MIGRATION_ABI as ABI,MIGRATION_DIRECTORY as DIRECTORY,MIGRATION_MODULES as MODULES,MIGRATION_PHP as PHP,MIGRATION_SOURCES as SOURCES,migration_descriptor as descriptor,validate_migration_runtime as validate_archive
SERVICE='panel/src/Domain/Migration/MigrationService.php'

def sha(data):return hashlib.sha256(data).hexdigest()

def regular(path,limit):
    path=pathlib.Path(path)
    if path.is_symlink() or not path.is_file() or path.stat().st_size>limit:raise ValueError('Invalid migration runtime file')
    return path.read_bytes()

def load_bundle(directory,php_binary):
    directory=pathlib.Path(directory)
    if directory.is_symlink() or not directory.is_dir():raise ValueError('Migration runtime bundle directory required')
    value=json.loads(regular(directory/'manifest.json',65536));files={}
    for name in MODULES:
        data=regular(directory/name,32*1024*1024)
        if data[:5]!=b'\x7fELF\x02' or data[18:20]!=b'\x3e\x00':raise ValueError('Linux amd64 migration extension required')
        files[DIRECTORY+'/'+name]=data
    descriptor(value,{PHP:sha(php_binary),**{n:sha(data) for n,data in files.items()}})
    return files,value

def ini_lines(root,metadata):
    root=pathlib.Path(root);value=metadata.get('migration_runtime')
    if value is None:
        if (root/SERVICE).exists():raise ValueError('MAIN backup conversion runtime is missing')
        return ''
    descriptor(value,metadata.get('runtime_sha256',{}))
    for name in MODULES:
        if sha(regular(root/DIRECTORY/name,32*1024*1024))!=value['extensions'][name]:raise ValueError('Installed migration extension checksum mismatch')
    return '; MAIN-local backup conversion\n'+''.join('extension='+name+'\n' for name in MODULES)
