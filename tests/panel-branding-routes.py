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
from html.parser import HTMLParser

ROOT = pathlib.Path(__file__).resolve().parents[1]


def check(ok, label):
    if not ok:
        raise AssertionError(label)
    print('PASS ' + label, flush=True)


def no_platform_name(text):
    return re.search(r'\bhorus\b|حورس', text, re.IGNORECASE) is None


class CustomerText(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []

    def handle_data(self, data):
        self.parts.append(data)

    def handle_starttag(self, tag, attributes):
        for key, value in attributes:
            if key in ('alt', 'title', 'aria-label', 'placeholder', 'data-panel-brand-name'):
                self.parts.append(value or '')


def customer_text(html):
    parser = CustomerText()
    parser.feed(html)
    return ' '.join(parser.parts)


def verify_translation_helpers(words, brand):
    # Execute the actual lexical translation helpers, independently of page networking.
    control = (ROOT / 'hosted-ui/control/control.js').read_text(encoding='utf-8')
    translate = re.search(r' const t=(.+),error=code=>', control).group(1)
    error = 'code=>' + re.search(r',error=code=>(.+);', control).group(1)
    phase = re.search(r"textContent=(t\(words\['phase_'\+job\.phase\].+?);", control).group(1)
    helpers = []
    for file, prefix in (('migration.js', 'import_'), ('maintenance.js', 'maintenance_')):
        source = (ROOT / 'hosted-ui/control' / file).read_text(encoding='utf-8')
        expression = re.search(r't=(\(key,values=\{\}\)=>ctx\.t\([^;]+?\))(?=,el=|;)', source).group(1)
        helpers.append((expression, prefix))
    maintenance = (ROOT / 'hosted-ui/control/maintenance.js').read_text(encoding='utf-8')
    summary = re.search(r' const brandedSummary=(.+);', maintenance).group(1)
    script = '''const input=JSON.parse(require('fs').readFileSync(0,'utf8'));
const document={body:{dataset:{panelBrandName:input.brand}}},words=input.words;
const t=new Function('document','words','return ('+input.translate+')')(document,words);
for(const key of Object.keys(words)){const result=t(key);if(/\\bhorus\\b|حورس/iu.test(result)||result.includes('{brand}'))throw Error('Unbranded translation '+key);}
const error=new Function('t','words','return ('+input.error+')')(t,words);if(error('CURRENT_MAIN_VERSION_REQUIRED')!==t('e_CURRENT_MAIN_VERSION_REQUIRED'))throw Error('Error message bypasses branding');
const phase=new Function('t','words','job','return ('+input.phase+')');if(phase(t,words,{phase:'installing',state:'running'})!==t('phase_installing'))throw Error('Setup phase bypasses branding');
for(const [expression,prefix] of input.helpers){const fn=new Function('ctx','document','return ('+expression+')')({t},document);for(const key of Object.keys(words).filter(v=>v.startsWith(prefix))){if(fn(key.slice(prefix.length))!==t(key))throw Error('Module branding mismatch '+key);}}
const branded=new Function('document','return ('+input.summary+')')(document);if(branded('Horus / حورس release')!==input.brand+' / '+input.brand+' release')throw Error('Release summary branding mismatch');
'''
    result = subprocess.run(['node', '-e', script], input=json.dumps({'words': words, 'brand': brand, 'translate': translate, 'error': error, 'phase': phase, 'helpers': helpers, 'summary': summary}), capture_output=True, text=True, encoding='utf-8')
    if result.returncode:
        raise AssertionError(result.stderr)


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
        check(no_platform_name(customer_text(html)), 'Every initial customer label uses the tenant identity')
        check('value="horus" data-i18n="import_native">Native backup</option>' in html and '.horus' in html, 'Technical backup identifiers stay compatible behind neutral source labels')
        logo = re.search(r'<link rel="icon" type="image/svg\+xml" href="([^"]+)"', html).group(1)
        with urllib.request.urlopen(origin + logo) as response:
            svg = response.read()
            check(response.headers.get_content_type() == 'image/svg+xml' and svg == (ROOT / 'panel/src/Public/assets/admin/xcvm/aziptv-mark.svg').read_bytes(), 'The exact allowlisted AZIPTV logo serves through the tenant control route')
        for language in ('en', 'ar', 'fr', 'es'):
            with urllib.request.urlopen(origin + '/AZIPTV/control/assets/i18n/' + language + '.json') as response:
                words = json.load(response)
            check(all('AZIPTV' in words[key].replace('{brand}', 'AZIPTV') for key in ('pageTitle', 'welcome')), language + ' preserves custom identity in welcome and title')
            check(all(no_platform_name(value) for value in words.values()), language + ' customer catalog contains no platform name')
            check('{brand}' not in words['import_help'] and '{brand}' not in words['import_formats'] and words['import_native'], language + ' source backup descriptions stay neutral instead of relabelling their origin')
            verify_translation_helpers(words, 'AZIPTV')
            check(True, language + ' actual control, migration and maintenance translators keep the tenant brand')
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
        check('data-panel-brand-custom="true"' in html and 'WELCOME TO SER2' in html and '/SER2/control/assets/panel-mark.svg' in html and 'AZIPTV' not in html, 'An unconfigured customer tenant uses its own ID and neutral mark')
        check(no_platform_name(customer_text(html)), 'Customer tenants never fall back to platform identity')
        logo = re.search(r'<link rel="icon" type="image/svg\+xml" href="([^"]+)"', html).group(1)
        with urllib.request.urlopen(origin + logo) as response:
            svg = response.read()
            check(response.headers.get_content_type() == 'image/svg+xml' and svg == (ROOT / 'panel/src/Public/assets/admin/xcvm/panel-mark.svg').read_bytes(), 'Unconfigured tenants can load their exact neutral logo route')
