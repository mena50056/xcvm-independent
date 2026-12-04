"""Full GUI/backend boundaries and packaging, without touching running services."""
import hashlib,importlib.util,io,json,pathlib,sys,tarfile,tempfile,unittest
from unittest.mock import patch
ROOT=pathlib.Path(__file__).resolve().parents[1];sys.path.insert(0,str(ROOT/'deployment'))
import setup_full_ui,setup_main_management,build_headless_main,build_lifecycle_catalog,ui_mode,install,build_full_ui,setup_maintenance,maintenance_runtime
class RuntimeDeployment(unittest.TestCase):
    def test_full_GUI_package_carries_every_enrollment_kernel_dependency_as_verified_source(self):
        packaged=list(build_full_ui.sources());sources=dict(packaged);required={'deployment/'+name for name in setup_maintenance.KERNEL}
        self.assertEqual(len(packaged),len(sources));self.assertTrue(required<=set(sources))
        for name in required:
            self.assertTrue(sources[name].is_file());self.assertEqual(sources[name].suffix,'.py');self.assertTrue(maintenance_runtime.SystemBackend._gui_name(name))
        self.assertFalse(any(name.startswith(('panel/src/bin/','private/','.runtime-state/')) or name.endswith(('.key','.enc','.sqlite')) for name in sources))
        long_name='panel/src/vendor/mobiledetect/mobiledetectlib/standalone/deps/simple-cache/src/InvalidArgumentException.php'
        self.assertGreater(len(long_name.encode('utf-8')),100);self.assertTrue(sources[long_name].is_file());self.assertTrue(maintenance_runtime.SystemBackend._gui_name(long_name))
        selected=required|{long_name}
        release={'repository':'mena50056/xcvm-independent','version':'v0.1.0-lab.15','source_commit':'a'*40,'source_sha256':'b'*64}
        # Exercise the actual archive/manifest writer with the real dependency
        # and long vendor-path bytes. Only unrelated UI files and PHP reflection
        # generation are reduced; the strict runtime still refuses PAX headers.
        with tempfile.TemporaryDirectory() as temporary:
            archive=pathlib.Path(temporary)/'kernel.tar.gz'
            def proxies(arguments,**options):
                generated=pathlib.Path(arguments[arguments.index('--out')+1]);generated.mkdir();(generated/'map.php').write_text('<?php return [];')
            with patch.object(build_full_ui,'sources',return_value=[(n,sources[n]) for n in sorted(selected)]),patch.object(build_full_ui.subprocess,'run',side_effect=proxies):build_full_ui.build(archive,release=release)
            with tarfile.open(archive) as bundle:
                members=bundle.getmembers();self.assertEqual({member.name for member in members},selected|{'generated-proxies/map.php','full-ui-source.json'})
                self.assertTrue(all(member.isfile() and not member.pax_headers for member in members))
                manifest=json.load(bundle.extractfile('full-ui-source.json'))
                for name in selected:
                    data=bundle.extractfile(name).read();self.assertEqual(data,sources[name].read_bytes());self.assertEqual(manifest['source_sha256'][name],hashlib.sha256(data).hexdigest())
            backend=maintenance_runtime.SystemBackend.__new__(maintenance_runtime.SystemBackend)
            self.assertEqual(backend._prepare_gui(release,archive)['metadata'],manifest)
    def test_local_renderer_and_isolated_state(self):
        a=setup_full_ui.configuration('SER1','/opt/horus-ui/full-app','/var/lib/horus-ui/panels');b=setup_full_ui.configuration('SER2','/opt/horus-ui/full-app','/var/lib/horus-ui/panels')
        self.assertNotEqual(a['user'],b['user']);self.assertNotEqual(a['state'],b['state']);self.assertIn('hosted-ui/full/router.php',a['nginx_location']);self.assertNotIn('proxy_pass',a['nginx_location']);self.assertIn('fastcgi_next_upstream off',a['nginx_location']);self.assertIn('fastcgi_max_temp_file_size 0',a['nginx_location']);self.assertIn('proc_open',a['pool']);self.assertIn('posix_kill',a['pool']);self.assertIn('128m',a['nginx_location'])
        self.assertIn('client_body_buffer_size 1m;',a['nginx_location'])
    def test_main_transport_is_private_and_not_retried(self):
        c=setup_main_management.configuration('/opt/horus_xc','/private/main','/opt/php','192.0.2.1','xc_vm');self.assertIn('127.0.0.1:19081',c['service_unit']);self.assertIn('allow 192.0.2.1;',c['nginx_location']);self.assertIn('deny all;',c['nginx_location']);self.assertIn('proxy_next_upstream off',c['nginx_location']);self.assertIn('X-Horus-Transport-Peer $remote_addr',c['nginx_location']);self.assertNotIn('ollama',c['service_unit'])
        for kwargs in [{'peer':'any'},{'root':'/opt/root;bad'},{'workers':65},{'user':'root\nanything'}]:
            args=dict(root='/opt/horus_xc',state='/private/main',php='/opt/php',peer='192.0.2.1',user='xc_vm');args.update(kwargs)
            with self.assertRaises(ValueError):setup_main_management.configuration(**args)
    def test_headless_archive_keeps_media_and_pins_service(self):
        with tempfile.TemporaryDirectory() as directory:
            root=pathlib.Path(directory);source=root/'main.tgz';output=root/'headless.tgz';binary=root/'management';binary.write_bytes(b'\x7fELF\x02'+bytes(13)+b'\x3e\x00'+b'fixture')
            files={'release.json':json.dumps({'role':'main','version':'fixture'}).encode(),'runtime/ui-main/worker.php':b'backend','panel/src/Public/Controllers/Admin/SettingsController.php':b'admin','panel/src/Public/Views/reseller/login.php':b'GUI','panel/src/Public/Controllers/Reseller/ResellerLoginController.php':b'GUI','panel/src/Public/routes/reseller.php':b'GUI','panel/src/Public/Views/admin/login.php':b'GUI','panel/src/Public/routes/admin.php':b'admin-routes','panel/src/Public/Controllers/Api/PlayerApiController.php':b'player','runtime/router.php':b'media'}
            with tarfile.open(source,'w:gz') as archive:
                for name,data in files.items():item=tarfile.TarInfo(name);item.size=len(data);archive.addfile(item,io.BytesIO(data))
            build_headless_main.build(source,output,binary)
            with tarfile.open(output) as archive:
                names=archive.getnames();self.assertIn('panel/src/Public/Controllers/Api/PlayerApiController.php',names);self.assertIn('runtime/router.php',names);self.assertFalse(any('/Controllers/Admin/' in n or '/Views/admin/' in n or '/Controllers/Reseller/' in n or '/Views/reseller/' in n or n.endswith('/routes/reseller.php') or n.endswith('/routes/admin.php') for n in names));metadata=json.load(archive.extractfile('release.json'));self.assertEqual(metadata['management_profile'],'hosted-full');self.assertEqual(metadata['runtime_sha256']['runtime/bin/horus-management'],hashlib.sha256(binary.read_bytes()).hexdigest());install.validate_runtime(archive,metadata)
    def test_headless_ui_origin_validation(self):
        self.assertEqual(ui_mode.ui_origin('https://192.0.2.1/'),'https://192.0.2.1')
        for value in [None,'http://192.0.2.1','https://user@192.0.2.1','https://192.0.2.1/path','https://192.0.2.1\n']:
            with self.assertRaises(ValueError):ui_mode.ui_origin(value)
    def test_catalog_pins_the_embedded_installer_before_deriving_an_image(self):
        with tempfile.TemporaryDirectory() as directory:
            root=pathlib.Path(directory);source=root/'main.tgz';binary=root/'management';binary.write_bytes(b'\x7fELF\x02'+bytes(13)+b'\x3e\x00'+b'fixture')
            def package(installer):
                with tarfile.open(source,'w:gz') as archive:
                    for name,data in {'release.json':json.dumps({'role':'main','version':'fixture'}).encode(),'runtime/ui-main/worker.php':b'backend','deployment/install.py':installer}.items():
                        member=tarfile.TarInfo(name);member.size=len(data);archive.addfile(member,io.BytesIO(data))
            package(b'old installer')
            with self.assertRaisesRegex(ValueError,'matching MAIN release'):build_lifecycle_catalog.catalog(source,binary,root/'old')
            self.assertFalse((root/'old').exists())
            package((ROOT/'deployment/install.py').read_bytes());result=build_lifecycle_catalog.catalog(source,binary,root/'valid');self.assertEqual(result['profile'],'hosted-full');self.assertEqual(result['sha256'],hashlib.sha256(pathlib.Path(result['package']).read_bytes()).hexdigest())
if __name__=='__main__':unittest.main()
