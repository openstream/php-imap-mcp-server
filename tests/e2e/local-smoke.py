"""Loopback-only HTTP checks using disposable credentials. Never connects to IMAP."""
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request

root = Path(__file__).resolve().parents[2]
with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0))
    port = probe.getsockname()[1]
url = f'http://127.0.0.1:{port}'


def call(path='/', payload=None, token=None):
    headers = {'Accept': 'application/json, text/event-stream'}
    data = None
    if payload is not None:
        data = json.dumps(payload).encode()
        headers.update({'Content-Type': 'application/json', 'MCP-Protocol-Version': '2025-11-25'})
    if token:
        headers['Authorization'] = 'Bearer ' + token
    try:
        response = urllib.request.urlopen(urllib.request.Request(url + path, data=data, headers=headers), timeout=5)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.headers, response.read()


def check(ok, label):
    if not ok:
        raise RuntimeError(label)
    print('PASS ' + label)


with tempfile.TemporaryDirectory(prefix='mcp-mail-http-') as temporary:
    directory = Path(temporary)
    config = directory / 'config.php'
    env = dict(os.environ, PHP_IMAP_MCP_CONFIG=str(config))
    with (directory / 'server.log').open('wb') as log:
        server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', 'public', 'public/index.php'],
                                  cwd=root, env=env, stdout=log, stderr=log)
        try:
            for _ in range(50):
                if server.poll() is not None:
                    raise RuntimeError('PHP server failed to start')
                try:
                    status, _, _ = call()
                    break
                except urllib.error.URLError:
                    time.sleep(0.1)
            else:
                raise RuntimeError('PHP server startup timed out')
            check(status == 500, 'missing private config fails closed')
            generated = subprocess.run(['php', '-d', 'display_errors=stderr', 'tests/e2e/make-config.php', temporary, str(port)], cwd=root,
                                       check=True, capture_output=True, text=True)
            token = generated.stdout.strip()
            status, headers, _ = call()
            check(status == 401 and 'resource_metadata=' in headers.get('WWW-Authenticate', ''), 'OAuth challenge')
            status, _, body = call('/.well-known/oauth-protected-resource')
            check(status == 200 and json.loads(body)['resource'] == url + '/', 'public discovery')
            rpc = {'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list', 'params': {}}
            check(call(payload=rpc, token='invalid')[0] == 401, 'invalid token refused')
            status, _, body = call(payload=rpc, token=token)
            names = {tool['name'] for tool in json.loads(body)['result']['tools']}
            check(status == 200 and names == {'list_folders', 'search_emails', 'get_email', 'save_draft'}, 'four MCP tools over HTTP')
            rpc.update(method='tools/call', params={'name': 'save_draft', 'arguments': {}})
            status, _, body = call(payload=rpc, token=token)
            check(status == 200 and json.loads(body)['error']['code'] == -32602, 'invalid draft rejected before IMAP')
            status, _, _ = call('/authorize?response_type=code&client_id=unknown')
            check(status == 400, 'unknown OAuth client refused')
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()
