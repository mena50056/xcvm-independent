"""Exercise root-only recovery in a disposable tree; no services or system users change."""
import json,os,pathlib,pwd,subprocess,tempfile,unittest
ROOT=pathlib.Path(__file__).resolve().parents[1]

@unittest.skipUnless(os.geteuid()==0,'Run as root in isolated QA/CI')
class OwnerRecovery(unittest.TestCase):
    def test_password_reset_preserves_mfa_and_explicit_breakglass_clears_it(self):
        with tempfile.TemporaryDirectory(prefix='horus-owner-recovery-') as work:
            root=pathlib.Path(work);web=root/'web';web.mkdir(mode=0o700);owner=pwd.getpwnam('nobody');os.chown(web,owner.pw_uid,owner.pw_gid);receipts=root/'receipts';receipts.mkdir(mode=0o700)
            args=['php',str(ROOT/'deployment/manage_manager.php'),'--state',str(root/'worker'),'--web-state',str(web),'--owner','nobody']
            def run(name,*flags):return subprocess.run(args+['--receipt',str(receipts/name)]+list(flags),capture_output=True,text=True)
            self.assertEqual(run('initial.json').returncode,0);path=web/'owner.json';account=json.loads(path.read_text());first=account['version']
            account['mfa']={'secret':'encrypted-test-value','last_step':123,'recovery':['one-way-test-hash']};path.write_text(json.dumps(account));factor=account['mfa'];unchanged=path.read_bytes()
            self.assertNotEqual(run('refused.json').returncode,0);self.assertEqual(path.read_bytes(),unchanged);self.assertFalse((receipts/'refused.json').exists())
            self.assertEqual(run('reset.json','--reset').returncode,0);reset=json.loads(path.read_text());self.assertEqual(reset['mfa'],factor);self.assertNotEqual(reset['version'],first);self.assertEqual(path.stat().st_uid,owner.pw_uid);self.assertEqual(path.stat().st_mode&0o777,0o600)
            before=path.read_bytes();self.assertNotEqual(run('invalid.json','--reset-mfa').returncode,0);self.assertEqual(path.read_bytes(),before)
            self.assertEqual(run('breakglass.json','--reset','--reset-mfa').returncode,0);recovered=json.loads(path.read_text());self.assertNotIn('mfa',recovered);self.assertNotEqual(recovered['version'],reset['version']);self.assertEqual((receipts/'breakglass.json').stat().st_mode&0o777,0o600)
            verify="exit(password_verify(json_decode(file_get_contents($argv[1]),true)['password'],json_decode(file_get_contents($argv[2]),true)['password_hash'])?0:1);"
            self.assertEqual(subprocess.run(['php','-r',verify,str(receipts/'breakglass.json'),str(path)],capture_output=True).returncode,0)

if __name__=='__main__':unittest.main()
