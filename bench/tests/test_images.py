"""Tests des deux constructeurs d'images d'une mesure : bin/export-image.sh et bench/legacy-symfony/image.sh.

  * l'image vient du dernier commit : un changement qui n'est pas commité reste dehors, et le script le dit ;
  * elle porte les commits dont elle vient en étiquettes, et son identifiant est consigné ;
  * un dossier qui existe est refusé avant toute construction.

    python3 bench/tests/test_images.py

unittest de la bibliothèque standard, dépôts git jetables, doublures de docker et de l'outil d'export : ni Docker,
ni réseau.
"""
from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
GIT_ENV = {'GIT_CONFIG_GLOBAL': os.devnull, 'GIT_CONFIG_NOSYSTEM': '1', 'GIT_AUTHOR_NAME': 'test',
           'GIT_AUTHOR_EMAIL': 'test@example.invalid', 'GIT_COMMITTER_NAME': 'test',
           'GIT_COMMITTER_EMAIL': 'test@example.invalid'}

DOCKER_STUB = r'''#!/usr/bin/env python3
import json, os, sys
from pathlib import Path
argv = sys.argv[1:]
with open(os.environ['STUB_CALLS'], 'a') as calls:
    calls.write(json.dumps(argv) + '\n')
if argv[0] == 'build':
    marker = Path(argv[-1], os.environ['STUB_MARKER'])
    Path(os.environ['STUB_CALLS'] + '.built').write_text(marker.read_text())
else:
    print('sha256:feed')
'''

# L'outil d'export du monorepo : il copie la passerelle à son commit, et consigne l'image.
EXPORT_STUB = r'''#!/usr/bin/env python3
import json, os, subprocess, sys
from pathlib import Path
argv = sys.argv[1:]
if argv[0] == 'export':
    option = lambda name: argv[argv.index(name) + 1]
    out, gateway = Path(option('--gateway-out')), option('--gateway')
    out.mkdir(parents=True)
    sha = subprocess.run(['git', '-C', gateway, 'rev-parse', option('--gateway-commit')], capture_output=True, text=True).stdout.strip()
    archive = subprocess.run(['git', '-C', gateway, 'archive', sha], capture_output=True).stdout
    subprocess.run(['tar', '-x', '-C', str(out)], input=archive, check=True)
    packages = [argv[i + 1] for i, word in enumerate(argv) if word == '--only']
    (out / 'EXPORT-MANIFEST.json').write_text(json.dumps({'umbrella': {'sha': 'u' * 40}, 'gateway': {'sha': sha}, 'only': packages}))
else:
    Path(argv[argv.index('--record') + 1]).write_text('{}')
'''


def git(repo: Path, *args: str) -> str:
    return subprocess.run(['git', '-C', str(repo), '-c', 'core.hooksPath=' + os.devnull, *args], check=True,
                          capture_output=True, text=True, env={**os.environ, **GIT_ENV}).stdout.strip()


class ImagesTest(unittest.TestCase):
    def setUp(self) -> None:
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name).resolve()
        self.gateway = self.root / 'passerelle'
        self.calls = self.root / 'calls.jsonl'
        for script in ('bin/export-image.sh', 'bench/legacy-symfony/image.sh'):
            (self.gateway / script).parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(ROOT / script, self.gateway / script)
        self.write('bench/legacy-symfony/bootstrap.sh', '#!/usr/bin/env bash\ntrue\n').chmod(0o755)
        self.write('legacy/php-fpm/www.conf', '[www]\n')
        self.write('composer.json', json.dumps({'require': {
            'php': '^8.5', 'waffle-commons/http': '*', 'waffle-commons/contracts': '*'}}))
        self.write('src/app.txt', 'commité')
        self.write('bench/legacy-symfony/app.txt', 'commité')
        git(self.gateway, 'init', '-q')
        git(self.gateway, 'add', '-A')
        git(self.gateway, 'commit', '-q', '-m', 'fixture')
        self.sha = git(self.gateway, 'rev-parse', 'HEAD')

        self.write('../monorepo/bench/scripts/clean-export.py', EXPORT_STUB).chmod(0o755)
        self.write('../stubs/docker', DOCKER_STUB).chmod(0o755)

    def write(self, name: str, text: str) -> Path:
        path = self.gateway / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text, encoding='utf-8')
        return path

    def build(self, script: str, marker: str, out: Path) -> subprocess.CompletedProcess:
        return subprocess.run(['bash', str(self.gateway / script), str(out)], capture_output=True, text=True, timeout=60,
                              env={**os.environ, **GIT_ENV, 'PATH': f"{self.root / 'stubs'}:{os.environ['PATH']}",
                                   'WAFFLE_UMBRELLA': str(self.root / 'monorepo'), 'STUB_CALLS': str(self.calls),
                                   'STUB_MARKER': marker})

    def test_an_image_comes_from_the_last_commit_and_says_which(self) -> None:
        for script, marker, record in (('bin/export-image.sh', 'src/app.txt', 'image-check.json'),
                                       ('bench/legacy-symfony/image.sh', 'bench/legacy-symfony/app.txt', 'image.txt')):
            with self.subTest(script):
                self.calls.unlink(missing_ok=True)
                self.write(marker, 'pas encore commité')
                out = self.root / Path(script).stem
                done = self.build(script, marker, out)
                self.assertEqual(0, done.returncode, done.stderr)
                self.assertIn('ne sont pas commités', done.stderr)
                self.assertEqual('commité', Path(f'{self.calls}.built').read_text())
                build = json.loads(self.calls.read_text().splitlines()[0])
                self.assertIn(f'org.opencontainers.image.revision={self.sha}', build)
                self.assertTrue((out / record).is_file())
                git(self.gateway, 'checkout', '-q', '--', marker)

    def test_the_gateway_s_image_names_both_commits_and_takes_only_its_own_packages(self) -> None:
        out = self.root / 'export'
        self.assertEqual(0, self.build('bin/export-image.sh', 'src/app.txt', out).returncode)
        self.assertIn('io.waffle-commons.umbrella=' + 'u' * 40, json.loads(self.calls.read_text().splitlines()[0]))
        self.assertEqual(['contracts', 'http'], json.loads((out / 'gateway' / 'EXPORT-MANIFEST.json').read_text())['only'])

    def test_an_existing_folder_is_refused_before_anything_is_built(self) -> None:
        for script in ('bin/export-image.sh', 'bench/legacy-symfony/image.sh'):
            with self.subTest(script):
                self.assertNotEqual(0, self.build(script, 'src/app.txt', self.root).returncode)
                self.assertFalse(self.calls.exists())


if __name__ == '__main__':
    sys.exit(unittest.main())
