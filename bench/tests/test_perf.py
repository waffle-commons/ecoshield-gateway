"""Tests de la campagne de mesure (bench/scripts/perf-run.sh, perf-report.py et leurs relevés).

  * deux machines : la charge part d'ici, et tout ce qui touche Docker passe par SSH, chez le client ;
  * une série ne se réécrit pas, et un voisin bruyant arrête la campagne avant la première mesure ;
  * un seuil franchi est un résultat, un k6 en échec arrête tout, et aucun relevé ne survit à la campagne ;
  * le monolithe se compare seul, et la campagne dit s'il garde sa connexion PostgreSQL ouverte ;
  * une marche qui n'a pas tenu son débit accuse le sujet, ou le générateur, sur le processeur relevé.

    python3 bench/tests/test_perf.py

unittest de la bibliothèque standard, doublures de k6, docker, ssh, curl et nc sur le PATH : ni Docker, ni réseau.
"""
from __future__ import annotations

import contextlib
import importlib.util
import io
import json
import os
import signal
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPTS = ROOT / 'bench' / 'scripts'

# Chaque doublure consigne son nom, la machine où elle tourne, et ses arguments.
STUB = r'''#!/usr/bin/env python3
import json, os, sys, time
name, argv = os.path.basename(sys.argv[0]), sys.argv[1:]
with open(os.environ['STUB_CALLS'], 'a') as calls:
    calls.write(json.dumps([name, os.environ.get('STUB_SIDE', 'generator'), argv]) + '\n')
if name == 'ssh':
    os.environ['STUB_SIDE'] = 'client'
    os.execvp('bash', ['bash', '-c', argv[-1]])
elif name == 'k6':
    if argv[0] == 'version':
        print('k6 v2.3.0 (doublure)')
    if argv[-1].startswith('bench/k6/scenarios/'):
        time.sleep(float(os.environ.get('STUB_K6_SECONDS', '0')))
        sys.exit(int(os.environ.get('STUB_K6_EXIT', '0')))
elif name == 'docker' and argv[0] == 'ps':
    print(os.environ.get('STUB_CONTAINERS', 'ecoshield-gateway\necoshield-legacy-fpm'))
elif name == 'docker' and argv[0] == 'stats':
    print('12.5MiB / 1GiB')
elif name == 'docker' and 'psql' in argv:
    print(os.environ.get('STUB_CONNECTIONS', ''))
elif name == 'docker' and argv[0] == 'logs':
    print(os.environ.get('STUB_LOGS', '{}'))
elif name == 'docker':
    print('{}')
elif name == 'nc':
    # Une réponse par requête terminée par une ligne vide : `STUB_ANSWERS` au plus, aucune par défaut.
    sys.stdout.write('HTTP/1.1 200 OK\r\n\r\n' * int(os.environ.get('STUB_ANSWERS', '0')))
elif name == 'curl':
    print('{"heap_bytes":1,"heap_real_bytes":2,"peak_bytes":3,"peak_real_bytes":4}')
'''


def report_module():
    # Aucun fichier compilé dans le dépôt : l'arbre de travail reste propre après les tests.
    sys.dont_write_bytecode = True
    spec = importlib.util.spec_from_file_location('perf_report', SCRIPTS / 'perf-report.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


class CampaignTest(unittest.TestCase):
    def setUp(self) -> None:
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.out = self.root / 'run'
        self.calls_file = self.root / 'calls.jsonl'
        stubs = self.root / 'stubs'
        stubs.mkdir()
        for name in ('k6', 'docker', 'ssh', 'curl', 'nc'):
            (stubs / name).write_text(STUB)
            (stubs / name).chmod(0o755)
        self.env = {**os.environ, 'PATH': f"{stubs}:{os.environ['PATH']}", 'STUB_CALLS': str(self.calls_file),
                    'OUT': str(self.out), 'SETTLE': '0', 'STEP_DURATION': '1s'}

    def campaign(self, mode: str, **env: str) -> subprocess.CompletedProcess:
        return subprocess.run(['bash', str(SCRIPTS / 'perf-run.sh'), mode], env={**self.env, **env},
                              capture_output=True, text=True, timeout=60)

    def calls(self, name: str) -> list[tuple[str, list[str]]]:
        lines = self.calls_file.read_text().splitlines() if self.calls_file.exists() else []
        return [(side, argv) for stub, side, argv in map(json.loads, lines) if stub == name]

    def test_the_load_leaves_from_here_and_docker_answers_on_the_client(self) -> None:
        done = self.campaign('full', CLIENT='ubuntu@10.0.0.10', TARGET='http://10.0.0.10:8099',
                             LEGACY_TARGET='http://10.0.0.10:8098', LADDER_WORKLOADS='dbread', VUS_STEPS='8',
                             MEMSCALE_SUBJECTS='dbread')
        # Rien ne répond ici à la socket brute : la requête témoin n'est pas servie, donc rien n'est établi.
        self.assertEqual(1, done.returncode, done.stderr)
        self.assertEqual({'client'}, {side for side, _ in self.calls('docker')})
        self.assertEqual({'generator'}, {side for side, _ in self.calls('k6')})
        for _, argv in self.calls('ssh'):
            self.assertEqual('ubuntu@10.0.0.10', argv[-2])
        for _, argv in self.calls('k6'):
            if argv[0] == 'run':
                self.assertIn('TARGET=http://10.0.0.10:8099', argv)
                self.assertIn('LEGACY_TARGET=http://10.0.0.10:8098', argv)
                self.assertIn(f'RESULTS={self.out}', argv)
        self.assertIn(['-w', '4', '10.0.0.10', '8099'], [argv for _, argv in self.calls('nc')])
        self.assertIn("rien n est établi", (self.out / 'perf-perimeter-raw.txt').read_text())
        for name in ('perf-machine-client.json', 'perf-machine-generator.json', 'perf-ladder-dbread-cpu-client.csv',
                     'perf-ladder-dbread-cpu-generator.csv', 'perf-rss-gateway.csv', 'PERF-REPORT.md'):
            self.assertTrue((self.out / name).is_file(), name)

    def test_on_one_machine_nothing_goes_through_ssh(self) -> None:
        done = self.campaign('soak', TARGET='http://localhost:8099', STUB_K6_SECONDS='1.5')
        self.assertEqual(0, done.returncode, done.stderr)
        self.assertEqual([], self.calls('ssh'))
        self.assertTrue((self.out / 'perf-machine-client.json').is_file())
        self.assertFalse((self.out / 'perf-machine-generator.json').exists())
        self.assertRegex((self.out / 'perf-rss-gateway.csv').read_text(), r'(?m)^\d+,13107200,1073741824$')
        self.assertRegex((self.out / 'perf-heap.csv').read_text(), r'(?m)^\d+,1,2,3,4$')

    def test_every_request_of_the_harness_announces_a_trusted_host(self) -> None:
        self.campaign('soak', CLIENT='ubuntu@10.0.0.10', TARGET='http://10.0.0.10:8099')
        self.assertNotEqual([], self.calls('curl'))
        for _, argv in self.calls('curl'):
            self.assertIn('Host: localhost', argv)

    def test_the_monolith_compares_alone_and_its_connections_are_counted(self) -> None:
        refused = 'FATAL:  sorry, too many clients already'
        done = self.campaign('compare', CLIENT='ubuntu@10.0.0.10', TARGET='http://10.0.0.10:8099',
                             LADDER_WORKLOADS='legacydb', MEMSCALE_SUBJECTS='legacydb', VUS_STEPS='8,16',
                             STUB_CONNECTIONS='64,100', STUB_LOGS=f'{refused}\nLOG:  checkpoint\n{refused}')
        self.assertEqual(0, done.returncode, done.stderr)
        scenarios = [argv[-1].rsplit('/', 1)[1] for _, argv in self.calls('k6')
                     if argv[-1].startswith('bench/k6/scenarios/')]
        self.assertEqual(['ladder.js', 'memscale.js', 'memscale.js'], scenarios)
        self.assertEqual({'client'}, {side for side, _ in self.calls('docker')})
        self.assertEqual(['phase,open,max', 'ladder-legacydb,64,100', 'memscale-legacydb-c8,64,100',
                          'memscale-legacydb-c16,64,100', 'refused,2,'],
                         (self.out / 'perf-connections.csv').read_text().splitlines())

    def test_a_base_elsewhere_leaves_no_connection_record(self) -> None:
        done = self.campaign('compare', LADDER_WORKLOADS='legacydb', MEMSCALE_SUBJECTS='legacydb', VUS_STEPS='8')
        self.assertEqual(0, done.returncode, done.stderr)
        self.assertFalse((self.out / 'perf-connections.csv').exists())

    def test_ember_s_record_follows_the_campaign_when_the_stack_has_one(self) -> None:
        for case, names in {'avec': 'ecoshield-gateway\necoshield-ember', 'sans': 'ecoshield-gateway'}.items():
            with self.subTest(case):
                out = self.root / case
                done = self.campaign('soak', CLIENT='ubuntu@10.0.0.10', TARGET='http://10.0.0.10:8099',
                                     STUB_CONTAINERS=names, OUT=str(out))
                self.assertEqual(0, done.returncode, done.stderr)
                self.assertEqual(case == 'avec', (out / 'perf-ember.jsonl').exists())
        self.assertIn(('client', ['logs', 'ecoshield-ember']), self.calls('docker'))

    def test_a_series_is_never_overwritten(self) -> None:
        self.out.mkdir()
        (self.out / 'perf-soak.json').write_text('{}')
        done = self.campaign('soak')
        self.assertEqual(1, done.returncode)
        self.assertIn('une série ne se réécrit pas', done.stderr)
        self.assertEqual([], self.calls('k6'))

    def test_a_noisy_neighbour_stops_the_campaign_unless_it_is_a_declared_trial(self) -> None:
        names = 'ecoshield-gateway\nvoisin'
        done = self.campaign('soak', STUB_CONTAINERS=names)
        self.assertEqual(1, done.returncode)
        self.assertIn('voisin', done.stderr)
        self.assertEqual([], [argv for _, argv in self.calls('k6') if argv[0] == 'run'])

        done = self.campaign('soak', STUB_CONTAINERS=names, TRIAL='1')
        self.assertEqual(0, done.returncode, done.stderr)
        self.assertIn('Essai du harnais, rien à publier', (self.out / 'PERF-REPORT.md').read_text())

    def test_a_crossed_threshold_is_a_result_and_a_broken_k6_stops_the_campaign(self) -> None:
        done = self.campaign('ladder', LADDER_WORKLOADS='dbread legacydb', STUB_K6_EXIT='99')
        self.assertEqual(0, done.returncode, done.stderr)
        self.assertTrue((self.out / 'perf-ladder-legacydb-k6.txt').is_file())

        done = self.campaign('ladder', LADDER_WORKLOADS='dbread legacydb', STUB_K6_EXIT='107',
                             OUT=str(self.root / 'casse'))
        self.assertNotEqual(0, done.returncode)
        self.assertFalse((self.root / 'casse' / 'perf-ladder-legacydb-k6.txt').exists())

    def test_a_failed_perimeter_fails_the_run_after_its_report(self) -> None:
        self.assertEqual(0, self.campaign('perimeter', STUB_ANSWERS='1').returncode)
        for case, env in {'k6': {'STUB_ANSWERS': '1', 'STUB_K6_EXIT': '99'}, 'muette': {'STUB_ANSWERS': '0'},
                          'desync': {'STUB_ANSWERS': '2'}}.items():
            with self.subTest(case):
                done = self.campaign('perimeter', OUT=str(self.root / case), **env)
                self.assertEqual(1, done.returncode)
                self.assertTrue((self.root / case / 'PERF-REPORT.md').is_file())


class SamplersTest(unittest.TestCase):
    def test_the_processor_sampler_stops_when_asked(self) -> None:
        with subprocess.Popen(['bash', str(SCRIPTS / 'sample-cpu.sh'), '1'], stdout=subprocess.PIPE, text=True) as run:
            if Path('/proc/stat').exists():
                time.sleep(2.5)
                run.send_signal(signal.SIGTERM)
            output, _ = run.communicate(timeout=5)
        header, *rows = output.splitlines()
        self.assertEqual('epoch,busy_pct', header)
        if Path('/proc/stat').exists():
            self.assertNotEqual([], rows)
            for row in rows:
                self.assertRegex(row, r'^\d+,(100|\d{1,2})$')


class ReportTest(unittest.TestCase):
    def setUp(self) -> None:
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.out = Path(folder.name)
        self.report = report_module()

    def rendered(self) -> str:
        with contextlib.redirect_stdout(io.StringIO()) as page:
            self.report.main(str(self.out))
        return page.getvalue()

    def test_the_generator_s_processor_decides_who_gave_way(self) -> None:
        reading = self.report.ladder_reading
        self.assertEqual('held', reading(0, 12.0, 30.0))
        self.assertEqual('subject', reading(40, 300.0, 30.0))
        self.assertEqual('generator', reading(0, 12.0, 80.0))
        # Sans relevé : la latence du sujet.
        self.assertEqual('subject', reading(40, 1000.0, None))
        self.assertEqual('generator', reading(40, 300.0, None))

    def test_a_step_is_read_over_its_own_window(self) -> None:
        def step(rate: int, count: int, dropped: int) -> dict:
            tag = f'{{scenario:rate_{rate}}}'
            return {f'http_req_duration{tag}': {'med': 4.0, 'p(95)': 9.0, 'p(99)': 20.0},
                    f'http_req_failed{tag}': {'rate': 0}, f'http_reqs{tag}': {'count': count},
                    f'dropped_iterations{tag}': {'count': dropped}}

        self.write_ladder(step(100, 2000, 0) | step(200, 3000, 1000), [
            {'rate': 100, 'from': 5, 'seconds': 20}, {'rate': 200, 'from': 30, 'seconds': 20}])
        # La préchauffe de la seconde marche (25 à 30 s) ne compte pas : 99 % n'apparaît nulle part.
        self.write_cpu('client', [(10, 40), (20, 40), (27, 99), (35, 97), (45, 97)])
        self.write_cpu('generator', [(10, 10), (20, 12), (27, 99), (35, 30), (45, 34)])
        page = self.rendered()
        self.assertRegex(page, r'\| 100 req/s \| 100[^|]*\|.*\| 40[^|]*/ 11 % \| débit tenu \|')
        self.assertRegex(page, r'\| 200 req/s \| 150[^|]*\|.*\| 97[^|]*/ 32 % \| \*\*sujet saturé\*\* \|')

    def test_the_topology_names_both_machines_and_what_bounds_the_stack(self) -> None:
        host = {'cpu': 'AMD EPYC', 'physical_cpus': 1, 'logical_cpus': 2, 'memory_bytes': 4 * 1024 ** 3,
                'distribution': 'Ubuntu 24.04 LTS'}
        (self.out / 'perf-machine-client.json').write_text(json.dumps({
            'host': host, 'docker': {'server_version': '29', 'cpus': 2, 'memory_bytes': 4 * 1024 ** 3},
            'threads': {'total': 20, 'workers': 16, 'regular': 4},
            'containers': {'ecoshield-gateway': {'image_id': 'sha256:0123456789abcdef', 'built_from': {'a': 'c' * 40},
                                                 'nano_cpus': 0, 'memory_bytes': 0, 'env': {'MAX_REQUESTS': '9'}},
                           'ecoshield-legacy-fpm': {'image_id': 'sha256:fedcba9876543210', 'nano_cpus': 10 ** 9,
                                                    'memory_bytes': 512 * 1024 ** 2}}}))
        (self.out / 'perf-machine-generator.json').write_text(json.dumps({'host': host | {'logical_cpus': 4}}))
        page = self.rendered()
        self.assertIn('Générateur, **sur une autre machine** | AMD EPYC · 1 cœurs physiques / 4 logiques · 4 Gio', page)
        self.assertIn('**16 workers** résidents + 4 ordinaires', page)
        self.assertIn('| `ecoshield-gateway` | sans borne · image `0123456789ab` · commits `cccccccccccc` |', page)
        self.assertIn('| `ecoshield-legacy-fpm` | 1 vCPU · 0.5 Gio · image `fedcba987654` |', page)

    def test_the_topology_says_whether_the_monolith_keeps_its_connection(self) -> None:
        for value, reading in {'0': 'une par requête', '1': 'gardée ouverte par chaque processus'}.items():
            with self.subTest(value):
                (self.out / 'perf-machine-client.json').write_text(json.dumps({'host': {}, 'containers': {
                    'ecoshield-legacy-fpm': {'image_id': 'sha256:fedcba9876543210', 'env': {'DB_PERSISTENT': value}}}}))
                self.assertRegex(self.rendered(), rf'\| Connexion PostgreSQL du monolithe \| [^|]*{reading}[^|]*\|')

    def test_the_connections_are_read_against_the_server_s_limit(self) -> None:
        record = self.out / 'perf-connections.csv'
        record.write_text('phase,open,max\nladder-legacydb,64,100\nmemscale-legacydb-c64,80,100\nrefused,0,\n')
        page = self.rendered()
        self.assertIn('| `memscale-legacydb-c64` | 80 | 100 |', page)
        self.assertIn('Aucune connexion refusée', page)
        record.write_text('phase,open,max\nladder-legacydb,100,100\nrefused,7,\n')
        self.assertIn('**7 connexions refusées**', self.rendered())

    def write_ladder(self, metrics: dict, steps: list[dict]) -> None:
        (self.out / 'perf-ladder-dbread.json').write_text(json.dumps({
            'metrics': metrics, 'state': {'testRunDurationMs': 50_000}, 'bench': {'steps': steps},
            'setup_data': {'started_ms': 1_000_000_000}}))

    def write_cpu(self, side: str, points: list[tuple[int, int]]) -> None:
        rows = '\n'.join(f'{1_000_000 + second},{busy}' for second, busy in points)
        (self.out / f'perf-ladder-dbread-cpu-{side}.csv').write_text(f'epoch,busy_pct\n{rows}\n')


if __name__ == '__main__':
    sys.exit(unittest.main())
