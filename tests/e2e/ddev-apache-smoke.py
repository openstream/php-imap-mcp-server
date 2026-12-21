"""Exercise the actual DDEV Apache/FPM endpoint with a disposable fake account."""
import json
from pathlib import Path
import ssl
import subprocess
import urllib.error
import urllib.request

root = Path(__file__).resolve().parents[2]
config = root / 'config.php'
if config.exists():
    raise SystemExit('Refusing to replace existing config.php; use an isolated checkout.')
ca_root = subprocess.check_output(['mkcert', '-CAROOT'], text=True).strip()
context = ssl.create_default_context(cafile=str(Path(ca_root) / 'rootCA.pem'))
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=context))
base = 'https://mcp-mail.ddev.site'


def call(path='/mcp', payload=None, token=None):
    headers = {'Accept': 'application/json, text/event-stream'}
    data = None
    if payload is not None:
        data = json.dumps(payload).encode()
        headers.update({'Content-Type': 'application/json', 'MCP-Protocol-Version': '2025-11-25'})
    if token:
        headers['Authorization'] = 'Bearer ' + token
    try:
        response = opener.open(urllib.request.Request(base + path, data=data, headers=headers), timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.headers, response.read()


def check(ok, label):
    if not ok:
        raise RuntimeError(label)
    print('PASS ' + label)


check(call()[0] == 500, 'Apache fails closed without config')
try:
    generated = subprocess.run(['ddev', 'exec', 'php', 'tests/e2e/make-ddev-config.php'],
                               cwd=root, check=True, capture_output=True, text=True)
    token = generated.stdout.strip()
    status, headers, _ = call()
    check(status == 401 and 'resource_metadata=' in headers.get('WWW-Authenticate', ''), 'Apache OAuth challenge')
    status, _, body = call('/.well-known/oauth-protected-resource/mcp')
    check(status == 200 and json.loads(body)['resource'] == base + '/mcp', 'root protected-resource discovery')
    status, _, body = call('/.well-known/oauth-authorization-server/mcp')
    check(status == 200 and json.loads(body)['issuer'] == base + '/mcp', 'root authorization-server discovery')
    rpc = {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list', 'params': {}}
    check(call(payload=rpc, token='invalid')[0] == 401, 'Apache forwards invalid Authorization header')
    status, _, body = call(payload=rpc, token=token)
    names = {tool['name'] for tool in json.loads(body)['result']['tools']}
    check(status == 200 and names == {'list_folders', 'search_emails', 'get_email', 'save_draft'}, 'Apache forwards valid token to FPM')
    for private_path in ['/composer.json', '/.env', '/config.php', '/src/Application.php']:
        status, _, body = call(private_path)
        check(status != 200 and b'<?php' not in body, 'private file not served: ' + private_path)
finally:
    if config.exists() and config.read_text().startswith('<?php\n// DDEV synthetic HTTP test ONLY\n'):
        config.unlink()
check(call()[0] == 500, 'Apache config removed and endpoint disabled again')
