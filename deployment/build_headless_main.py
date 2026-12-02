"""Derive a MAIN release without admin/reseller MVC source; preserve subscriber/media code."""
import argparse,gzip,hashlib,io,json,pathlib,tarfile
EXCLUDED=('panel/src/Public/Views/admin/','panel/src/Public/Controllers/Admin/','panel/src/Public/Views/reseller/','panel/src/Public/Controllers/Reseller/','panel/src/Public/Views/layouts/admin/','panel/src/Public/Views/layouts/reseller/')
EXACT={'panel/src/Public/routes/reseller.php','panel/src/Public/routes/admin.php','panel/src/Public/Views/layouts/admin.php'}
def build(source,output,management_binary):
    source=pathlib.Path(source);output=pathlib.Path(output)
    if output.exists() or source.resolve()==output.resolve():raise ValueError('Choose a new headless archive path')
    binary=pathlib.Path(management_binary).read_bytes()
    if binary[:5]!=b'\x7fELF\x02' or binary[18:20]!=b'\x3e\x00':raise ValueError('Linux amd64 management binary required')
    with tarfile.open(source) as original:
        metadata=json.load(original.extractfile('release.json'))
        if metadata.get('role')!='main':raise ValueError('A verified MAIN release is required')
        if 'runtime/ui-main/worker.php' not in original.getnames():raise ValueError('Build MAIN from the full-runtime source before deriving headless assets')
        metadata['management_profile']='hosted-full';metadata['parent_archive_sha256']=hashlib.sha256(source.read_bytes()).hexdigest()
        metadata.setdefault('runtime_sha256',{})['runtime/bin/horus-management']=hashlib.sha256(binary).hexdigest()
        output.parent.mkdir(parents=True,exist_ok=True)
        try:
            with output.open('xb') as raw,gzip.GzipFile(filename='',fileobj=raw,mode='wb',mtime=0) as gz,tarfile.open(fileobj=gz,mode='w') as target:
                for item in original:
                    name=item.name.removeprefix('./');path=pathlib.PurePosixPath(name)
                    if path.is_absolute() or '..' in path.parts or item.issym() or item.islnk():raise ValueError('Unsafe source member')
                    if name in EXACT or name=='runtime/bin/horus-management' or name.startswith(EXCLUDED) or not item.isfile():continue
                    data=json.dumps(metadata,sort_keys=True).encode() if name=='release.json' else original.extractfile(item).read()
                    copy=tarfile.TarInfo(name);copy.size=len(data);copy.mode=item.mode&0o777;copy.mtime=0;target.addfile(copy,io.BytesIO(data))
                item=tarfile.TarInfo('runtime/bin/horus-management');item.size=len(binary);item.mode=0o755;target.addfile(item,io.BytesIO(binary))
        except BaseException:output.unlink(missing_ok=True);raise
    print('Headless MAIN archive SHA256: '+hashlib.sha256(output.read_bytes()).hexdigest())
if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--source',type=pathlib.Path,required=True);p.add_argument('--output',type=pathlib.Path,required=True);p.add_argument('--management-binary',type=pathlib.Path,required=True);a=p.parse_args();build(a.source,a.output,a.management_binary)
