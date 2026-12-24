#!/usr/bin/env python3
"""Exercise the deployment in disposable Git repositories, without SSH or real mail."""
import hashlib
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import unittest

PROJECT = Path(__file__).resolve().parents[2]
SCRIPT = PROJECT / 'bin/deploy-release.sh'


class DeploymentTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.base = Path(self.temp.name)
        self.remote = self.base / 'origin.git'
        self.root = self.base / 'app'
        self.git('init', '--bare', str(self.remote), cwd=self.base)
        self.git('clone', str(self.remote), str(self.root), cwd=self.base)
        self.git('checkout', '-b', 'main')
        self.git('config', 'user.email', 'test@example.invalid')
        self.git('config', 'user.name', 'Deployment test')
        shutil.copytree(PROJECT / 'public', self.root / 'public')
        (self.root / 'version.txt').write_text('one')
        self.git('add', '.')
        self.git('commit', '-m', 'Initial fixture')
        self.git('push', '-u', 'origin', 'main')
        self.revision = self.git('rev-parse', 'HEAD').strip()
        self.payload = self.archive()
        self.digest = hashlib.sha256(self.payload).hexdigest()
        (self.root / 'var').mkdir()
        (self.root / 'var/receipt.json').write_text('preserve this receipt')
        (self.root / 'config.php').write_text('<?php return [];')
        self.fakebin = self.base / 'bin'
        self.fakebin.mkdir()
        curl = self.fakebin / 'curl'
        curl.write_text('''#!/usr/bin/env python3
import json, os, pathlib, sys
args = sys.argv[1:]
code = os.environ.get('TEST_HTTP_CODE', '401')
body = {'jsonrpc': '2.0', 'error': {'message': 'Server configuration error' if code == '500' else 'Unauthorized'}}
pathlib.Path(args[args.index('--output') + 1]).write_text(json.dumps(body))
print(code, end='')
''')
        curl.chmod(0o755)

    def tearDown(self):
        self.temp.cleanup()

    def git(self, *args, cwd=None):
        return subprocess.run(['git', *args], cwd=cwd or self.root,
                              capture_output=True, text=True, check=True).stdout

    @staticmethod
    def archive():
        output = io.BytesIO()
        with tarfile.open(fileobj=output, mode='w:gz') as archive:
            data = b'''<?php
namespace Cartwright\\ImapMcp;
final class Application { public static function run(string $path): void { echo $path; } }
'''
            info = tarfile.TarInfo('vendor/autoload.php')
            info.size = len(data)
            archive.addfile(info, io.BytesIO(data))
        return output.getvalue()

    def deploy(self, revision=None, digest=None, code='401'):
        env = os.environ | {
            'MCP_DEPLOY_ROOT': str(self.root),
            'MCP_HEALTH_URL': 'https://mcp.example.com/mcp',
            'PATH': str(self.fakebin) + os.pathsep + os.environ['PATH'],
            'TEST_HTTP_CODE': code,
        }
        return subprocess.run(['sh', str(SCRIPT), revision or self.revision, digest or self.digest],
                              env=env, input=self.payload, capture_output=True)

    def assert_private_state_preserved(self):
        self.assertEqual('<?php return [];', (self.root / 'config.php').read_text())
        self.assertEqual('preserve this receipt', (self.root / 'var/receipt.json').read_text())

    def test_exact_git_revision_and_vendor_activate_together(self):
        result = self.deploy()
        self.assertEqual(0, result.returncode, result.stderr.decode())
        current = self.root / '.deploy/current'
        self.assertEqual('one', (current / 'version.txt').read_text())
        self.assertTrue((current / 'vendor/autoload.php').is_file())
        self.assertEqual(self.root / 'config.php', (current / 'config.php').resolve())
        self.assertEqual(self.root / 'var', (current / 'var').resolve())
        self.assert_private_state_preserved()
        self.assertFalse((self.root / '.deploy/deploy.lock').exists())

    def test_corrupt_archive_cannot_change_active_release(self):
        self.assertEqual(0, self.deploy().returncode)
        previous = os.readlink(self.root / '.deploy/current')
        self.assertNotEqual(0, self.deploy(digest='0' * 64).returncode)
        self.assertEqual(previous, os.readlink(self.root / '.deploy/current'))
        self.assert_private_state_preserved()

    def test_shared_private_paths_survive_a_different_webserver_root(self):
        self.assertEqual(0, self.deploy().returncode)
        # SSH's chroot and FastCGI see different absolute prefixes for the same app directory.
        web_root = self.base / 'web-visible-app'
        self.root.rename(web_root)
        current = web_root / '.deploy/current'
        self.assertEqual(web_root / 'config.php', (current / 'config.php').resolve())
        self.assertEqual('preserve this receipt', (current / 'var/receipt.json').read_text())
        self.assertEqual('<?php return [];', (current / 'config.php').read_text())

    def test_bootstrap_uses_physical_release_path_instead_of_cached_pointer(self):
        self.assertEqual(0, self.deploy().returncode)
        result = subprocess.run(['php', str(self.root / 'public/index.php')],
                                check=True, capture_output=True, text=True)
        expected = self.root / '.deploy' / os.readlink(self.root / '.deploy/current') / 'config.php'
        self.assertEqual(str(expected), os.path.normpath(result.stdout))

    def test_health_failure_restores_previous_release(self):
        self.assertEqual(0, self.deploy().returncode)
        previous = os.readlink(self.root / '.deploy/current')
        (self.root / 'version.txt').write_text('two')
        self.git('add', 'version.txt')
        self.git('commit', '-m', 'Second fixture')
        self.git('push', 'origin', 'main')
        revision = self.git('rev-parse', 'HEAD').strip()
        self.assertNotEqual(0, self.deploy(revision=revision, code='500').returncode)
        self.assertEqual(previous, os.readlink(self.root / '.deploy/current'))
        self.assert_private_state_preserved()

    def test_unconfigured_server_remains_explicitly_inactive(self):
        (self.root / 'config.php').unlink()
        result = self.deploy(code='500')
        self.assertEqual(0, result.returncode, result.stderr.decode())
        self.assertIn(b'OAuth is still unconfigured', result.stdout)
        self.assertFalse((self.root / 'config.php').exists())

    def test_superseded_build_does_not_replace_a_release(self):
        (self.root / 'version.txt').write_text('newer')
        self.git('add', 'version.txt')
        self.git('commit', '-m', 'Superseding revision')
        self.git('push', 'origin', 'main')
        result = self.deploy()
        self.assertEqual(0, result.returncode)
        self.assertIn(b'Build superseded', result.stdout)
        self.assertFalse((self.root / '.deploy/current').exists())

    def test_existing_lock_is_not_removed_or_bypassed(self):
        lock = self.root / '.deploy/deploy.lock'
        lock.mkdir(parents=True)
        self.assertNotEqual(0, self.deploy().returncode)
        self.assertTrue(lock.exists())
        self.assertFalse((self.root / '.deploy/current').exists())

    def test_invalid_identifiers_cannot_execute_commands(self):
        result = self.deploy(revision='a' * 39 + ';')
        self.assertEqual(2, result.returncode)
        self.assertFalse((self.root / '.deploy').exists())


if __name__ == '__main__':
    unittest.main(verbosity=2)
