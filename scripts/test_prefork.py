"""Comparer localement les images construites avec docker/prod/Dockerfile."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import secrets
import socket
import subprocess
import tempfile
import time

from test_http_load import ROOT, OVERRIDE, ACTIVE_SERVICES, Session, measure, sql, summarize, wave

SIMULATE = r"""
require 'vendor/autoload.php';
$engine = new App\Service\Combat\CompactCombatEngine();
$units = [['slug'=>'fighter','category'=>'light','quantity'=>12000,'hp'=>100,'signature'=>1,
    'tracking'=>2,'evasion'=>2,'precision'=>80,'base_attack'=>10,'shots_min'=>1,'shots_max'=>1]];
$participants = [];
foreach (['attacker','defender'] as $i=>$role) {
    $participants[] = ['id'=>$i+1,'camp'=>$role,'role'=>$role,'arrival_round'=>1,'units'=>$units];
}
$until = time()+180;
do {
    $engine->simulate($participants, [], [], 10, 123);
} while (time() < $until && !is_file('/tmp/end-simulation'));
"""
SAMPLE = """
$until = time()+300;
while (time() < $until && !is_file('/tmp/end-sampling')) {
    $status = @file_get_contents('http://127.0.0.1:8081/server-status?auto');
    if (preg_match('/BusyWorkers: (\\d+)/', (string)$status, $m)) echo ($m[1]-1)."\\n";
    usleep(250000);
}
"""


def compare_nominal(compose, users, reference, password):
    """Alterner les versions dans les deux sens sur les mêmes comptes et la même base jetable."""
    port = subprocess.check_output(['docker', 'port', reference, '80/tcp'], text=True).strip()
    if not port.startswith('127.0.0.1:'):
        raise RuntimeError('Le témoin doit rester sur la boucle locale.')
    number = int(port.split(':')[-1])
    deadline = time.monotonic() + 30
    while True:
        try:
            with socket.create_connection(('127.0.0.1', number), timeout=1):
                break
        except OSError:
            if time.monotonic() >= deadline:
                raise
            time.sleep(.25)
    before = [Session(number, i, user.planet) for i, user in enumerate(users)]
    groups = {'avant': before, 'après': users}
    with ThreadPoolExecutor(4) as pool:
        list(pool.map(lambda user: user.login(password), before))
    with ThreadPoolExecutor(10) as pool, ThreadPoolExecutor(1) as jobs:
        for group in groups.values():
            if any(row[3] != 200 for row in wave(pool, group, 0)):
                raise RuntimeError('Échec de chauffe du témoin.')
        for probe in (False, True, True, False):
            if probe:
                compose('exec', '-T', 'app', 'rm', '-f', '/tmp/end-sampling')
                task = jobs.submit(compose, 'exec', '-T', 'app', 'php', '-r', SAMPLE)
            results = {label: [] for label in groups}
            duration = {label: 0.0 for label in groups}
            for offset in range(20):
                for label in (list(groups) if offset % 2 == 0 else list(reversed(groups))):
                    batch = wave(pool, groups[label], offset)
                    if any(row[3] != 200 for row in batch):
                        raise RuntimeError('Réponse invalide pendant la comparaison.')
                    duration[label] += max(row[2] for row in batch) - min(row[1] for row in batch)
                    results[label].extend(batch)
            if probe:
                compose('exec', '-T', 'app', 'touch', '/tmp/end-sampling')
                if not task.result().strip():
                    raise RuntimeError('Sonde indisponible.')
            for label, rows in results.items():
                print(json.dumps(dict(version=label, sonde=probe, debit=round(len(rows)/duration[label], 1),
                                      **summarize(rows))), flush=True)
                print('/flottes', json.dumps(summarize([row for row in rows if row[0] == '/flottes'])), flush=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('image')
    parser.add_argument('workers', type=int, choices=[16, 24, 150])
    parser.add_argument('--limit', action='store_true')
    parser.add_argument('--no-probe', action='store_true')
    parser.add_argument('--compare', help='Image locale de référence pour une comparaison nominale alternée')
    args = parser.parse_args()
    if args.compare and (args.no_probe or args.limit):
        parser.error('Comparer les images sans autre surcharge.')
    for image in [args.image] + ([args.compare] if args.compare else []):
        if not image.startswith('local/') or not all(c.isalnum() or c in '-_./:' for c in image):
            parser.error('Image locale requise.')
        subprocess.run(['docker', 'image', 'inspect', image], stdout=subprocess.DEVNULL, check=True)
    name = 'genesis-prefork-' + secrets.token_hex(6)
    env = dict(os.environ, BROWSER_HOST=name+'.localhost', BROWSER_ROUTER=name, LOAD_BROKER_PASSWORD=secrets.token_hex(24))
    with tempfile.TemporaryDirectory() as temp:
        config = Path(temp)/'load.yaml'
        config.write_text(OVERRIDE + ACTIVE_SERVICES + '\n  simulation-worker:\n    <<: *activity\n')
        base = ['docker', 'compose', '--env-file', '.env.local', '-p', name, '-f', 'compose.yaml',
                '-f', 'compose.browser-test.yaml', '-f', str(config), '--profile', 'test']

        def compose(*cmd):
            return subprocess.check_output(base+list(cmd), cwd=ROOT, env=env, text=True)

        try:
            compose('up', '-d', '--no-build', '--wait', 'database-test', 'rabbitmq')
            # Seule la fixture éphémère utilise vendor de développement et les classes de tests.
            data = json.loads(compose('run', '--rm', '--no-deps', '-T', '--user', 'www-data', 'app',
                                      'php', '-d', 'memory_limit=512M', 'tests/Support/http_load.php', '100', 'idle'))
            url = compose('run', '--rm', '--no-deps', '-T', 'app', 'php', '-r',
                          '''require "tests/bootstrap.php"; echo str_replace("/genesis_v2?", "/genesis_v2_test?", $_ENV["DATABASE_URL"]);''')
            override = Path(temp)/'prod.yaml'
            override.write_text(f"""
services:
  app:
    image: {args.image}
    env_file: !override [.env, .env.local]
    volumes: !override ["./docker/prod/status.conf:/etc/apache2/conf-enabled/gr-status.conf:ro"]
    command: [apache2-foreground]
    environment:
      DATABASE_URL: "{url}"
      APACHE_MAX_REQUEST_WORKERS: "{args.workers}"
  worker: &runtime
    image: {args.image}
    env_file: !override [.env, .env.local]
    volumes: !override []
    user: www-data
    entrypoint: !override ["docker-php-entrypoint"]
    environment:
      DATABASE_URL: "{url}"
  relay:
    <<: *runtime
  simulation-worker:
    <<: *runtime
    cpus: "1.0"
    mem_limit: 768m
""")
            base.extend(['-f', str(override)])
            if args.limit:
                base.extend(['-f', 'docker/prod/memory-test.yaml'])
            services = ['app', 'worker', 'relay', 'simulation-worker', 'database-test', 'rabbitmq']
            compose('up', '-d', '--no-deps', '--no-build', '--pull', 'never', '--wait', *services)
            port = int(compose('port', 'app', '80').strip().split(':')[-1])
            users = [Session(port, i, data['planets'][f'Volume{i}']) for i in range(100)]
            with ThreadPoolExecutor(4) as pool:
                list(pool.map(lambda u: u.login(data['password']), users))
            if args.compare:
                witness = Path(temp)/'reference.yaml'
                witness.write_text(f'services:\n  app:\n    image: {args.compare}\n    environment:\n      APACHE_MAX_REQUEST_WORKERS: "150"\n')
                reference = compose('-f', str(witness), 'run', '--rm', '-d', '--no-deps', '--pull', 'never',
                                    '-p', '127.0.0.1::80', 'app').strip()
                try:
                    compare_nominal(compose, users[:10], reference, data['password'])
                finally:
                    subprocess.run(['docker', 'stop', reference], check=True)
                return
            with ThreadPoolExecutor(100) as pool, ThreadPoolExecutor(3) as jobs:
                probe = None if args.no_probe else jobs.submit(compose, 'exec', '-T', 'app', 'php', '-r', SAMPLE)
                failed = False
                for phase, size in [('nominal', 10), ('pic', 100), ('sql', 50), ('simulation', 50), ('reprise', 10)]:
                    print(phase, flush=True)
                    lock = None
                    def delay():
                        nonlocal lock
                        lock = jobs.submit(sql, compose, 'LOCK TABLES universe WRITE; SELECT SLEEP(2); UNLOCK TABLES')
                        time.sleep(.5)
                    if phase == 'simulation':
                        sim = jobs.submit(compose, 'exec', '-T', 'simulation-worker', 'php', '-r', SIMULATE)
                    failed |= measure(pool, users[:size], compose, before_waves=delay if phase == 'sql' else None)
                    if phase == 'sql':
                        lock.result()
                    if phase == 'simulation':
                        compose('exec', '-T', 'simulation-worker', 'touch', '/tmp/end-simulation')
                        sim.result()
                if probe:
                    compose('exec', '-T', 'app', 'touch', '/tmp/end-sampling')
                    print('Occupés max hors sonde', max(map(int, probe.result().split()), default=None))
            for service in services:
                cid = compose('ps', '-q', service).strip()
                print(service, compose('exec', '-T', service, 'cat', '/sys/fs/cgroup/memory.peak').strip(),
                      subprocess.check_output(['docker','inspect','-f','{{.HostConfig.Memory}} {{.RestartCount}} {{.State.OOMKilled}}',cid], text=True).strip())
            if failed:
                raise SystemExit(1)
        finally:
            compose('down', '--volumes')


if __name__ == '__main__':
    main()
