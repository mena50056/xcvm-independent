"""Fresh image capability and ABI checks, without running fake modules or any host services."""
import gzip,hashlib,io,json,pathlib,tarfile,tempfile,unittest
import build
from migration_runtime import ABI,DIRECTORY,MODULES,PHP,SERVICE,SOURCES,load_bundle,ini_lines
from install import validate_archive,validate_runtime,migration_descriptor

def sha(value):return hashlib.sha256(value).hexdigest()
def archive(path,files):
    with tarfile.open(path,'w:gz') as out:
        for name,data in files.items():
            member=tarfile.TarInfo(name);member.size=len(data);out.addfile(member,io.BytesIO(data))

class MigrationRuntime(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory();self.root=pathlib.Path(self.temp.name);self.bundle=self.root/'modules';self.bundle.mkdir();self.php=b'php-fixture';self.elf=b'\x7fELF\x02'+bytes(13)+b'\x3e\x00'+b'fixture'
        self.manifest={'schema':1,'abi':ABI,'php':{'version':'8.3.36','zts':False,'debug':False,'binary_sha256':sha(self.php)},'source_sha256':SOURCES['8.3.36'],'extensions':{name:sha(self.elf+name.encode()) for name in MODULES}}
        for name in MODULES:(self.bundle/name).write_bytes(self.elf+name.encode())
        self.save()
    def tearDown(self):self.temp.cleanup()
    def save(self):(self.bundle/'manifest.json').write_text(json.dumps(self.manifest))
    def test_bound_to_exact_php_and_complete_modules(self):
        files,meta=load_bundle(self.bundle,self.php);self.assertEqual(set(files),{DIRECTORY+'/'+n for n in MODULES});self.assertEqual(meta,self.manifest)
        with self.assertRaisesRegex(ValueError,'bundled PHP'):load_bundle(self.bundle,b'other-php')
        (self.bundle/'zip.so').write_bytes(b'bad')
        with self.assertRaises(ValueError):load_bundle(self.bundle,self.php)
    def test_refuses_wrong_abi_source_and_missing_capability(self):
        for key,value in [('abi','wrong'),('source_sha256','0'*64)]:
            old=self.manifest[key];self.manifest[key]=value;self.save()
            with self.assertRaises(ValueError):load_bundle(self.bundle,self.php)
            self.manifest[key]=old
        self.save();self.manifest['extensions'].pop('zip.so');self.save()
        with self.assertRaises(ValueError):load_bundle(self.bundle,self.php)
    def test_missing_php_digest_never_counts_as_a_matching_binary(self):
        files,meta=load_bundle(self.bundle,self.php);runtime={n:sha(data) for n,data in files.items()};meta['php'].pop('binary_sha256')
        with self.assertRaisesRegex(ValueError,'bundled PHP'):migration_descriptor(meta,runtime)
    def test_release_validation_and_ini_are_main_only(self):
        files,meta=load_bundle(self.bundle,self.php);runtime={PHP:sha(self.php),**{n:sha(data) for n,data in files.items()}};metadata={'role':'main','runtime_sha256':runtime,'migration_runtime':meta};path=self.root/'main.tgz';archive(path,{SERVICE:b'service',PHP:self.php,**files})
        with tarfile.open(path) as package:validate_archive(package);validate_runtime(package,metadata)
        with tarfile.open(path) as package:
            with self.assertRaisesRegex(ValueError,'requires a verified'):validate_runtime(package,{'role':'main','runtime_sha256':runtime})
        with tarfile.open(path) as package:
            with self.assertRaises(ValueError):validate_runtime(package,{**metadata,'role':'node'})
        install=self.root/'installed'
        for name,data in files.items():p=install/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(data)
        self.assertIn('extension=pdo_sqlite.so',ini_lines(install,metadata));self.assertIn('extension=zip.so',ini_lines(install,metadata))
        (install/DIRECTORY/'zip.so').write_bytes(b'changed')
        with self.assertRaises(ValueError):ini_lines(install,metadata)
    def test_fresh_main_embeds_matching_credential_free_node(self):
        source=self.root/'source';(source/'deployment').mkdir(parents=True);(source/'deployment/repository.json').write_text(json.dumps({'repository':'owner/repo','release':'v13'}));(source/'deployment/native-agent.json').write_text(json.dumps({'binary_sha256':sha(b'agent')}))
        for name in ['install.py','fetch_release.py','platforms.py','bootstrap-main-ip.sh']:(source/'deployment'/name).write_text('fixture')
        p=source/SERVICE;p.parent.mkdir(parents=True);p.write_text('service')
        php=self.root/'php.tgz';tools=self.root/'tools.tgz';archive(php,{'bin/php/bin/php':self.php,**{'bin/php/lib/php/extensions/'+ABI+'/'+name:name.encode() for name in ['igbinary.so','redis.so','ssh2.so','maxminddb.so','opcache.so']}});archive(tools,{'bin/xc_agent/xc_agent':b'agent','bin/xc_fanout/xc_fanout':b'fanout'})
        with self.assertRaisesRegex(ValueError,'verified migration runtime bundle'):build.build(source,self.root/'missing',php,tools,'v13')
        out=self.root/'out';build.build(source,out,php,tools,'v13',migration_extensions=self.bundle)
        with tarfile.open(out/'xcvm-independent-main-linux-amd64.tar.gz') as package:
            metadata=json.load(package.extractfile('release.json'));validate_runtime(package,metadata);self.assertEqual(metadata['migration_runtime'],self.manifest);embedded=package.extractfile(metadata['node_package']['path']).read();self.assertEqual(sha(embedded),metadata['node_package']['sha256'])
            with tarfile.open(fileobj=io.BytesIO(embedded)) as node:
                info=json.load(node.extractfile('release.json'));self.assertEqual(info['version'],metadata['version']);self.assertNotIn('migration_runtime',info);self.assertFalse(any('/bin/php/' in n or n.endswith('php.ini') for n in node.getnames()))
        pinned=gzip.compress(b'agent',mtime=123);agent=self.root/'agent.gz';agent.write_bytes(pinned)
        (source/'deployment/native-agent.json').write_text(json.dumps({'binary_sha256':sha(b'agent'),'sha256':sha(pinned)}))
        build.build(source,self.root/'exact',php,tools,'v13',migration_extensions=self.bundle,native_agent_gzip=agent)
        self.assertEqual((self.root/'exact/xc_agent-linux-amd64.gz').read_bytes(),pinned)
        agent.write_bytes(gzip.compress(b'wrong-agent'))
        with self.assertRaisesRegex(ValueError,'binary mismatch'):build.build(source,self.root/'wrong',php,tools,'v13',migration_extensions=self.bundle,native_agent_gzip=agent)

if __name__=='__main__':unittest.main()
