"""Prepare one private, checksummed MAIN image for all self-service customers."""
import argparse,hashlib,json,os,pathlib,tarfile
from build_headless_main import build
from install import validate_archive,validate_runtime

def catalog(main,management,output):
    output=pathlib.Path(output)
    if not output.is_absolute() or output.is_symlink() or str(output)=='/':raise ValueError('Use a new private absolute catalog directory')
    with tarfile.open(main) as archive:
        validate_archive(archive);metadata=json.load(archive.extractfile('release.json'));validate_runtime(archive,metadata)
        embedded=archive.extractfile('deployment/install.py').read().replace(b'\r\n',b'\n')
        if embedded!=pathlib.Path(__file__).with_name('install.py').read_bytes().replace(b'\r\n',b'\n'):raise ValueError('Build a matching MAIN release with the current hosted-runtime installer first')
    if metadata.get('role')!='main':raise ValueError('A matching verified MAIN archive is required')
    output.mkdir(mode=0o700,parents=True,exist_ok=False)
    target=output/'hosted-main.tar.gz';build(main,target,management);target.chmod(0o600)
    with tarfile.open(target) as archive:validate_archive(archive);full=json.load(archive.extractfile('release.json'));validate_runtime(archive,full)
    document={'profile':'hosted-full','package':str(target),'sha256':hashlib.sha256(target.read_bytes()).hexdigest(),'version':full['version'],'source_commit':full.get('source_commit')}
    config=output/'catalog.json';config.write_text(json.dumps(document,indent=2)+'\n');config.chmod(0o600)
    return document

if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--main-release',type=pathlib.Path,required=True);parser.add_argument('--management-binary',type=pathlib.Path,required=True);parser.add_argument('--output',type=pathlib.Path,required=True);args=parser.parse_args();os.umask(0o077);print(json.dumps(catalog(args.main_release,args.management_binary,args.output)))
