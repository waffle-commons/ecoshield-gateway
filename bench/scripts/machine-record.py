#!/usr/bin/env python3
"""bench/scripts/machine-record.py — la fiche d'une machine du banc, en JSON sur la sortie.

perf-run.sh l'exécute sur chaque machine d'une campagne : celle qui génère la charge, et celle qui porte la pile
quand elles sont distinctes (par SSH, le script lu sur l'entrée standard, donc rien à installer). La topologie est
un résultat, pas un détail d'exécution : un chiffre de latence sans la capacité des deux camps ne se rejoue pas.

    machine-record.py [--stack]

`--stack` ajoute Docker, les conteneurs de la pile (image, commits, bornes) et le pool FrankenPHP qui tourne. Une
commande qui échoue laisse son champ vide : la fiche ne fait jamais échouer une campagne.
"""
from __future__ import annotations

import datetime
import json
import os
import pathlib
import platform
import resource
import subprocess
import sys

CONTAINERS = ('ecoshield-gateway', 'ecoshield-legacy-fpm', 'ecoshield-legacy-nginx', 'ecoshield-redis',
              'ecoshield-postgres')
GATEWAY = 'ecoshield-gateway'
# Les réglages qui font le sujet : ceux de la passerelle, et la connexion du monolithe.
RECORDED_ENV = {
    GATEWAY: ('WORKER_COUNT', 'PHP_NUM_THREADS', 'MAX_REQUESTS', 'ECOSHIELD_DIAGNOSTICS', 'APP_ENV'),
    'ecoshield-legacy-fpm': ('DB_PERSISTENT', 'FPM_MAX_CHILDREN'),
}
COMMIT_LABELS = ('io.waffle-commons.umbrella', 'org.opencontainers.image.revision')


def output(*command: str) -> str:
    try:
        done = subprocess.run(command, capture_output=True, text=True, timeout=30)
    except (OSError, subprocess.TimeoutExpired):
        return ''
    return done.stdout.strip() if done.returncode == 0 else ''


def document(text: str):
    try:
        return json.loads(text)
    except json.JSONDecodeError:
        return None


def number(text: str) -> int:
    return int(text) if text.isdigit() else 0


def read(path: str) -> str:
    try:
        return pathlib.Path(path).read_text().strip()
    except OSError:
        return ''


def field(text: str, name: str) -> list[str]:
    """Les valeurs d'un champ de /proc (`nom : valeur`)."""
    return [line.split(':', 1)[1].strip() for line in text.splitlines() if line.split(':', 1)[0].strip() == name]


def host() -> dict:
    facts = {'os': f'{platform.system()} {platform.release()}', 'logical_cpus': os.cpu_count() or 0,
             'ulimit_n': resource.getrlimit(resource.RLIMIT_NOFILE)[0]}
    if platform.system() == 'Darwin':
        return facts | {
            'model': output('sysctl', '-n', 'hw.model'), 'cpu': output('sysctl', '-n', 'machdep.cpu.brand_string'),
            'physical_cpus': number(output('sysctl', '-n', 'hw.physicalcpu')),
            'memory_bytes': number(output('sysctl', '-n', 'hw.memsize')),
            'distribution': 'macOS ' + output('sw_vers', '-productVersion'),
            'somaxconn': output('sysctl', '-n', 'kern.ipc.somaxconn'),
        }
    cpuinfo = read('/proc/cpuinfo')
    cores = {(core, package) for core, package in zip(field(cpuinfo, 'core id'), field(cpuinfo, 'physical id'))}
    memory = field(read('/proc/meminfo'), 'MemTotal')
    release = dict(line.split('=', 1) for line in read('/etc/os-release').splitlines() if '=' in line)
    return facts | {
        'model': read('/sys/class/dmi/id/product_name'), 'cpu': next(iter(field(cpuinfo, 'model name')), ''),
        'physical_cpus': len(cores), 'memory_bytes': int(memory[0].split()[0]) * 1024 if memory else 0,
        'distribution': release.get('PRETTY_NAME', '').strip('"'), 'somaxconn': read('/proc/sys/net/core/somaxconn'),
    }


def container(name: str) -> dict:
    inspected = document(output('docker', 'inspect', name))
    if not isinstance(inspected, list) or not inspected:
        return {}
    config, limits = inspected[0].get('Config') or {}, inspected[0].get('HostConfig') or {}
    environment = dict(entry.split('=', 1) for entry in config.get('Env') or [] if '=' in entry)
    labels = config.get('Labels') or {}
    facts = {
        'image': config.get('Image'), 'image_id': inspected[0].get('Image'),
        'built_from': {label: labels[label] for label in COMMIT_LABELS if label in labels},
        'nano_cpus': limits.get('NanoCpus') or 0, 'memory_bytes': limits.get('Memory') or 0,
    }
    if name in RECORDED_ENV:
        facts['env'] = {key: environment[key] for key in RECORDED_ENV[name] if key in environment}
    return facts


def threads() -> dict:
    """Le pool qui tourne, compté par l'API d'admin : `num_threads` ne compte plus les workers depuis FrankenPHP 1.13."""
    page = document(output('docker', 'exec', GATEWAY, 'curl', '-fsS', 'http://localhost:2019/frankenphp/threads'))
    states = page.get('ThreadDebugStates') if isinstance(page, dict) else None
    if not states:
        return {}
    workers = sum(1 for state in states if state.get('Name', '').startswith('Worker'))
    return {'total': len(states), 'workers': workers, 'regular': len(states) - workers}


def stack() -> dict:
    info = document(output('docker', 'info', '--format', '{{json .}}')) or {}
    return {
        'docker': {'server_version': info.get('ServerVersion'), 'cpus': info.get('NCPU'),
                   'memory_bytes': info.get('MemTotal'), 'system': info.get('OperatingSystem')},
        'containers': {name: facts for name in CONTAINERS if (facts := container(name))},
        'threads': threads(),
    }


def main(argv: list[str]) -> int:
    record = {'captured_at': datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ'),
              'host': host()}
    if '--stack' in argv:
        record |= stack()
    print(json.dumps(record, indent=2, ensure_ascii=False))
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
