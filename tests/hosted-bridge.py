"""The MAIN bridge rejects unauthenticated input before database/bootstrap work."""
import json, os, pathlib, socket, subprocess, tempfile, time, urllib.error, urllib.request
ROOT=pathlib.Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory(prefix='horus-bridge-') as tmp:
    state=pathlib.Path(tmp)
    with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    with (state/'server.log').open('wb') as log:
        process=subprocess.Popen(['php','-d','display_errors=0','-S',f'127.0.0.1:{port}',str(ROOT/'runtime/router.php')],env=dict(os.environ,XCVM_LAB_STATE=str(state)),stdout=log,stderr=log)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(('127.0.0.1',port),.2):break
                except OSError:time.sleep(.05)
            def request(expected,body=None,ctype='application/json'):
                try:urllib.request.urlopen(urllib.request.Request(f'http://127.0.0.1:{port}/horus-connect/v1/rpc',data=body,headers={'Content-Type':ctype}));raise AssertionError('Unexpected bridge success')
                except urllib.error.HTTPError as e:assert e.code==expected;return json.load(e)['error']
            assert request(404,b'{}')=='NOT_ENABLED'
            (state/'connect').mkdir(mode=0o700);config=state/'connect/grants.json';config.write_text('{}');config.chmod(0o600)
            assert request(405)=='POST_REQUIRED';assert request(415,b'{}','text/plain')=='JSON_REQUIRED';assert request(401,b'{}')=='INVALID_SIGNATURE'
            assert request(413,b'a'*1048577)=='REQUEST_TOO_LARGE'
            print('PASS Disabled bridge, method/type/size and unsigned requests fail before MAIN/database bootstrap')
        finally:process.terminate();process.wait(timeout=5)
