"""One-shot local OAuth/PKCE check. Tokens and IMAP credentials are never logged or saved."""
import argparse
import base64
import hashlib
from http.server import BaseHTTPRequestHandler, HTTPServer
import json
from pathlib import Path
import secrets
import ssl
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--production', metavar='URL',
                    help='Check this production MCP URL (e.g. https://mcp.example.com/mcp) with the '
                         'production-check client and system CA trust.')
parser.add_argument('--list-folders', action='store_true',
                    help='Also call the approved read-only list_folders tool; never read message contents.')
parser.add_argument('--check-managesieve', action='store_true',
                    help='Only list ManageSieve script names/capabilities; never fetch source or change rules.')
options = parser.parse_args()
RESOURCE = options.production or 'https://mcp-mail.ddev.site/mcp'
CALLBACK = 'http://127.0.0.1:8766/callback'
CLIENT = 'production-check' if options.production else 'local-check'
verifier = secrets.token_urlsafe(48)
challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip('=')
state = secrets.token_urlsafe(32)
ca = None if options.production else Path(subprocess.check_output(['mkcert', '-CAROOT'], text=True).strip()) / 'rootCA.pem'
opener = urllib.request.build_opener(
    urllib.request.ProxyHandler({}),
    urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(ca) if ca is not None else None)),
)
result = None


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass  # request URLs contain authorization codes

    def do_GET(self):
        global result
        parsed = urllib.parse.urlsplit(self.path)
        if parsed.path == '/callback':
            parameters = urllib.parse.parse_qs(parsed.query)
            if (parameters.get('state') != [state] or len(parameters.get('code', [])) != 1
                    or parameters.get('iss') != [RESOURCE]):
                self.send_error(400, 'Invalid callback')
                return
            if result is not None:
                self.send_error(409, 'Callback already used')
                return
            try:
                data = urllib.parse.urlencode({
                    'grant_type': 'authorization_code', 'client_id': CLIENT,
                    'redirect_uri': CALLBACK, 'code': parameters['code'][0],
                    'code_verifier': verifier, 'resource': RESOURCE,
                }).encode()
                token_request = urllib.request.Request(RESOURCE + '/token', data=data,
                                                      headers={'Content-Type': 'application/x-www-form-urlencoded'})
                with opener.open(token_request, timeout=30) as response:
                    token_data = json.load(response)
                rpc = json.dumps({'jsonrpc': '2.0', 'id': 1, 'method': 'tools/list', 'params': {}}).encode()
                request = urllib.request.Request(RESOURCE, data=rpc, headers={
                    'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream',
                    'MCP-Protocol-Version': '2025-11-25',
                    'Authorization': 'Bearer ' + token_data['access_token'],
                })
                with opener.open(request, timeout=15) as response:
                    payload = json.load(response)
                if 'result' not in payload or 'tools' not in payload['result']:
                    raise RuntimeError('No MCP result')
                if options.list_folders:
                    rpc = json.dumps({'jsonrpc': '2.0', 'id': 2, 'method': 'tools/call',
                                      'params': {'name': 'list_folders', 'arguments': {}}}).encode()
                    folder_request = urllib.request.Request(RESOURCE, data=rpc, headers=dict(request.headers))
                    with opener.open(folder_request, timeout=30) as response:
                        folders = json.load(response).get('result', {})
                    if folders.get('isError') or not isinstance(folders.get('structuredContent', {}).get('folders'), list):
                        raise RuntimeError('No folder result')
                    print('PASS authenticated list_folders: '
                          + str(len(folders['structuredContent']['folders'])) + ' folders; no messages read.', flush=True)
                result = 'OAuth sign-in and MCP tool list succeeded. No emails were read or changed.'
                if options.check_managesieve:
                    rpc = json.dumps({'jsonrpc': '2.0', 'id': 3, 'method': 'tools/call',
                                      'params': {'name': 'list_rules', 'arguments': {'names_only': True}}}).encode()
                    sieve_request = urllib.request.Request(RESOURCE, data=rpc, headers=dict(request.headers))
                    with opener.open(sieve_request, timeout=30) as response:
                        sieve = json.load(response).get('result', {})
                    inventory = sieve.get('structuredContent', {})
                    if (sieve.get('isError') or not isinstance(inventory.get('script_names'), list)
                            or 'scripts' in inventory):
                        raise RuntimeError('No names-only ManageSieve result')
                    runtime = inventory.get('runtime', {})
                    if options.production and (not runtime.get('php', '').startswith('8.4.')
                                               or runtime.get('sapi') in (None, 'cli', 'phpdbg')):
                        raise RuntimeError('Not the expected production web-PHP context')
                    print('PASS authenticated ManageSieve names-only: ' + json.dumps(inventory, ensure_ascii=True), flush=True)
                    result = 'ManageSieve sign-in succeeded. Only script names were read; no rules were changed.'
                del token_data
                print('PASS OAuth code exchange and authenticated tools/list; no tokens retained.', flush=True)
            except Exception:
                result = 'Der OAuth-Test ist fehlgeschlagen. Keine Zugangsdaten werden ausgegeben.'
                print('FAIL OAuth test; details intentionally omitted to protect credentials.', flush=True)
            self.send_response(303)
            self.send_header('Location', '/done')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Referrer-Policy', 'no-referrer')
            self.end_headers()
        elif parsed.path == '/done' and result is not None:
            self.send_response(200)
            self.send_header('Content-Type', 'text/html; charset=utf-8')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
            self.end_headers()
            self.wfile.write(('<!doctype html><html lang="en"><title>MCP check</title><h1>' + result + '</h1></html>').encode())
        else:
            self.send_error(404)


with HTTPServer(('127.0.0.1', 8766), Handler) as server:
    server.timeout = 1
    authorization_url = RESOURCE + '/authorize?' + urllib.parse.urlencode({
        'response_type': 'code', 'client_id': CLIENT, 'redirect_uri': CALLBACK,
        'state': state, 'code_challenge': challenge, 'code_challenge_method': 'S256',
        'resource': RESOURCE, 'scope': 'mail',
    })
    print('OPEN ' + authorization_url, flush=True)
    deadline = time.monotonic() + 1200
    completed_at = None
    while time.monotonic() < deadline:
        server.handle_request()
        if result is not None:
            completed_at = completed_at or time.monotonic()
            if time.monotonic() - completed_at > 30:
                break
