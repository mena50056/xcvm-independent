"""Exercise original setup routing before MAIN pairing, with isolated tenant states."""
import contextlib
import json
import os
import pathlib
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parents[1]


def check(ok, label):
    if not ok:
        raise AssertionError(label)
    print('PASS ' + label, flush=True)


@contextlib.contextmanager
def server(state, panel):
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]
    env = dict(os.environ, HORUS_UI_STATE=str(state), HORUS_UI_BASE_PATH='/' + panel)
    with (state / 'server.log').open('wb') as log:
        process = subprocess.Popen(['php', '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}', str(ROOT / 'hosted-ui/full/router.php')], cwd=ROOT, env=env, stdout=log, stderr=log)
        origin = f'http://127.0.0.1:{port}'
        try:
            for _ in range(100):
                if process.poll() is not None:
                    raise RuntimeError('Setup test server exited: ' + (state / 'server.log').read_text(errors='replace'))
                try:
                    with urllib.request.urlopen(origin + '/' + panel + '/control/', timeout=1):
                        break
                except OSError:
                    time.sleep(.05)
            else:
                raise RuntimeError('Setup test server did not start')
            yield origin
        finally:
            process.terminate()
            process.wait(timeout=5)


with tempfile.TemporaryDirectory(prefix='horus-branding-routes-') as directory:
    work = pathlib.Path(directory)
    branded, original = work / 'AZIPTV', work / 'SER2'
    branded.mkdir()
    original.mkdir()
    (branded / 'branding.json').write_text(json.dumps({'schema': 1, 'panel': 'AZIPTV', 'name': 'AZIPTV', 'mark': 'aziptv'}), encoding='utf-8')
    with server(branded, 'AZIPTV') as origin:
        with urllib.request.urlopen(origin + '/AZIPTV/control/') as response:
            html = response.read().decode()
        check('<title>AZIPTV · Client center</title>' in html and 'WELCOME TO AZIPTV' in html and 'data-panel-brand-name="AZIPTV"' in html, 'AZIPTV identity is in the initial setup HTML before MAIN exists')
        check('@@BRAND' not in html and 'data-panel-brand-custom="true"' in html, 'Setup placeholders are fully server rendered')
        logo = re.search(r'<link rel="icon" type="image/svg\+xml" href="([^"]+)"', html).group(1)
        with urllib.request.urlopen(origin + logo) as response:
            svg = response.read()
            check(response.headers.get_content_type() == 'image/svg+xml' and svg == (ROOT / 'panel/src/Public/assets/admin/xcvm/aziptv-mark.svg').read_bytes(), 'The exact allowlisted AZIPTV logo serves through the tenant control route')
        for language in ('en', 'ar', 'fr', 'es'):
            with urllib.request.urlopen(origin + '/AZIPTV/control/assets/i18n/' + language + '.json') as response:
                words = json.load(response)
            check(all('AZIPTV' in words[key].replace('{brand}', 'AZIPTV') for key in ('pageTitle', 'welcome')), language + ' preserves custom identity in welcome and title')
            check('Horus' in words['import_help'] or 'حورس' in words['import_help'], language + ' retains product names in technical migration guidance')
        for path in ('/SER2/control/', '/AZIPTV/control/assets/unapproved.svg', '/AZIPTV/control/assets/branding.json'):
            try:
                urllib.request.urlopen(origin + path)
            except urllib.error.HTTPError as error:
                check(error.code == 404, 'Other tenant and non-allowlisted assets stay unavailable: ' + path)
            else:
                raise AssertionError('Unexpected access: ' + path)
    with server(original, 'SER2') as origin:
        with urllib.request.urlopen(origin + '/SER2/control/') as response:
            html = response.read().decode()
        check('data-panel-brand-custom="false"' in html and 'WELCOME TO HORUS' in html and '/SER2/control/assets/horus.svg' in html and 'AZIPTV' not in html, 'An independent tenant retains Horus identity')
