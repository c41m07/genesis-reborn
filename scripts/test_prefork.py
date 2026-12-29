"""Comparer localement les images construites avec docker/prod/Dockerfile."""
import argparse
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import secrets
import subprocess
import tempfile
import time

from test_http_load import ROOT, OVERRIDE, ACTIVE_SERVICES, Session, measure, sql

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


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('image')
    parser.add_argument('workers', type=int, choices=[16, 24, 150])
    parser.add_argument('--limit', action='store_true')
    parser.add_argument('--no-probe', action='store_true')
    args = parser.parse_args()
    if not args.image.startswith('local/') or not all(c.isalnum() or c in '-_./:' for c in args.image):
        parser.error('Image locale requise.')
    subprocess.run(['docker', 'image', 'inspect', args.image], stdout=subprocess.DEVNULL, check=True)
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
