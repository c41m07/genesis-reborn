"""Charge HTTP sur une pile locale jetable, sans cible externe ni compte existant."""
import argparse
import collections
import concurrent.futures
import http.client
import http.cookies
import json
import math
import os
from pathlib import Path
import re
import secrets
import statistics
import subprocess
import tempfile
import threading
import time
import urllib.parse

ROOT = Path(__file__).resolve().parents[1]
PAGES = ('/planetes/{id}', '/planetes/{id}?section=buildings', '/technologies',
         '/flottes', '/carte-v2', '/bourse', '/guildes', '/messages', '/planetes', '/classement')
# L'URL du serveur Apache vient du même bootstrap que celle du processus de préparation.
OVERRIDE = """
services:
  app:
    networks: !override [backend]
    labels: !override []
    depends_on: !override {}
    ports: !override ["127.0.0.1::80"]
    environment:
      APP_ENV: prod
      APP_DEBUG: "0"
      MESSENGER_TRANSPORT_DSN: "in-memory://"
      GENESIS_LOAD_FIXTURE: "1"
    command:
      - sh
      - -ec
      - |
        DATABASE_URL=$$(php -r 'require "tests/bootstrap.php"; echo str_replace("/genesis_v2?", "/genesis_v2_test?", $$_ENV["DATABASE_URL"]);')
        export DATABASE_URL
        exec apache2-foreground
"""


# Seuls le relais des événements et le consommateur de jeu communiquent avec ce broker éphémère.
ACTIVE_SERVICES = """
  rabbitmq:
    environment:
      RABBITMQ_DEFAULT_PASS: ${LOAD_BROKER_PASSWORD}
  worker: &activity
    depends_on: !override {}
    restart: "no"
    environment:
      APP_ENV: prod
      APP_DEBUG: "0"
      APP_PERFORMANCE_SAMPLE_PERCENT: "100"
      MAILER_DSN: "null://null"
      OPS_ALERT_ENABLED: "0"
      MESSENGER_TRANSPORT_DSN: "amqp://genesis:${LOAD_BROKER_PASSWORD}@rabbitmq:5672/%2f/genesis_v2"
    entrypoint:
      - sh
      - -ec
      - |
        DATABASE_URL=$$(php -r 'require "tests/bootstrap.php"; echo str_replace("/genesis_v2?", "/genesis_v2_test?", $$_ENV["DATABASE_URL"]);')
        export DATABASE_URL
        exec "$$@"
      - sh
  relay:
    <<: *activity
"""

# Même calendrier sur toutes les machines, décalé à la fin de la chauffe avant toute publication.
RELEASE = """
START TRANSACTION;
SET @start = UTC_TIMESTAMP();
UPDATE queue_item SET queued_at = @start, started_at = @start,
  duration_seconds = IF(queue_type = 'building', 5, 10) + MOD(player_universe_id, 5);
UPDATE fleet SET departure_at = @start, travel_seconds = 5 + MOD(player_universe_id, 10),
  arrival_at = TIMESTAMPADD(SECOND, travel_seconds, @start) WHERE status = 'traveling';
UPDATE outbox_message o JOIN queue_item q ON q.id=o.target_id AND q.dispatch_token=o.token
  SET o.due_at=TIMESTAMPADD(SECOND, q.duration_seconds, q.started_at) WHERE o.kind='queue';
UPDATE outbox_message o JOIN fleet f ON f.id=o.target_id AND f.dispatch_token=o.token
  SET o.due_at=f.arrival_at WHERE o.kind='fleet';
COMMIT;
"""

PROGRESS = """
SELECT (SELECT COUNT(*) FROM queue_item),
       (SELECT COUNT(*) FROM fleet WHERE status='traveling'),
       (SELECT COUNT(*) FROM outbox_message WHERE kind IN ('fleet','queue')),
       (SELECT COUNT(DISTINCT p.owner_id) FROM planet_building b JOIN planet p ON p.id=b.planet_id
          WHERE b.slug='mine_metal' AND b.level=11),
       (SELECT COUNT(*) FROM player_technology WHERE slug='engineering_foundations' AND level=1),
       (SELECT COUNT(DISTINCT sender_id) FROM transport_report WHERE status='stationed'),
       (SELECT COUNT(*) FROM transport_report WHERE status='stationed'),
       (SELECT COALESCE(SUM(observations),0) FROM performance_bucket WHERE metric='worker_execute'),
       (SELECT COALESCE(SUM(observations),0) FROM performance_bucket WHERE metric IN ('worker_error','broker_error'));
"""


def sql(compose, query):
    return compose('exec', '-T', 'database-test', 'sh', '-ec',
                   'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u "$MARIADB_USER" genesis_v2_test -N -e "$1"',
                   'sh', query)


def progress(compose):
    values = list(map(int, sql(compose, PROGRESS).split()))
    print('Activité', json.dumps(dict(zip(
        ('ordres', 'vols', 'outbox', 'mines', 'recherches', 'joueurs_stationnes', 'rapports', 'traitements', 'erreurs'),
        values, strict=True))), flush=True)
    return values


def finish_activity(compose, size):
    deadline = time.monotonic() + 300
    state = progress(compose)
    if state[7] == 0:
        raise RuntimeError('Aucun traitement Messenger constaté pendant les vagues.')
    while state[:7] != [0, 0, 0, size, size, size, size] or state[7] < 3 * size:
        if time.monotonic() > deadline:
            raise RuntimeError('Les livraisons ne correspondent pas aux départs.')
        time.sleep(5)
        state = progress(compose)
    if state[8]:
        raise RuntimeError('Échecs de traitement ou de publication détectés sur le banc.')


class Session:
    def __init__(self, port, index, planet):
        self.port = port
        self.name = f'Volume{index}'
        self.planet = planet
        self.cookies = http.cookies.SimpleCookie()

    def request(self, path, form=None):
        headers = {'Host': 'genesis-reborn.localhost',
                   'Cookie': '; '.join(f'{k}={v.value}' for k, v in self.cookies.items())}
        body = None
        if form:
            body = urllib.parse.urlencode(form)
            headers['Origin'] = 'http://' + headers['Host']
            headers['Content-Type'] = 'application/x-www-form-urlencoded'
        client = http.client.HTTPConnection('127.0.0.1', self.port, timeout=90)
        try:
            client.request('POST' if form else 'GET', path.format(id=self.planet), body, headers)
            response = client.getresponse()
            for key, value in response.getheaders():
                if key.lower() == 'set-cookie':
                    self.cookies.load(value)
            return response.status, response.read()
        finally:
            client.close()

    def login(self, password):
        status, page = self.request('/connexion')
        token = re.search(rb'name="_csrf_token" value="([^"]+)"', page)
        if status != 200 or not token:
            raise RuntimeError(f'Connexion indisponible (HTTP {status}).')
        status, _ = self.request('/connexion', {'_csrf_token': token[1].decode(),
                                 '_username': self.name.lower() + '@example.test', '_password': password})
        code, profile = self.request('/profil')
        if status not in (302, 303) or code != 200 or not re.search(self.name.encode() + rb'(?![0-9])', profile):
            raise RuntimeError(f'Profil de test inaccessible après connexion ({status}, {code}).')


def wave(pool, users, offset, path=None):
    gate = threading.Barrier(len(users), timeout=30)

    def visit(index):
        page = path or PAGES[(index + offset) % len(PAGES)]
        gate.wait()
        start = time.perf_counter()
        try:
            code, content = users[index].request(page)
            if code == 200 and not content:
                code = 'vide'
        except (OSError, http.client.HTTPException) as error:
            code = type(error).__name__
        return page, start, time.perf_counter(), code

    return list(pool.map(visit, range(len(users))))


def summarize(rows):
    times = sorted((end - start) * 1000 for _, start, end, _ in rows)
    return dict(requetes=len(rows), statuts=dict(collections.Counter(r[3] for r in rows)),
                mediane_ms=round(statistics.median(times)), p95_ms=round(times[math.ceil(.95 * len(times)) - 1]),
                p99_ms=round(times[math.ceil(.99 * len(times)) - 1]),
                max_ms=round(times[-1]))


def cpu_usage(compose):
    # Compteurs du groupe de contrôle du conteneur, indépendants du nombre de processus Apache.
    result = {}
    for service in ('app', 'database-test'):
        output = compose('exec', '-T', service, 'sh', '-ec',
                         'if test -r /sys/fs/cgroup/cpu.stat; then cat /sys/fs/cgroup/cpu.stat; fi')
        for line in output.splitlines():
            if line.startswith('usage_usec '):
                result[service] = int(line.split()[1])
    return result


def lock_counters(compose):
    # La base jetable est réservée à cette série. Ces relevés se font hors des vagues chronométrées.
    output = sql(compose, "SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits', 'Innodb_row_lock_time')")
    values = {name.lower(): int(value) for name, value in (line.split() for line in output.splitlines())}
    return values['innodb_row_lock_waits'], values['innodb_row_lock_time']


def exercise(port, data, compose, args):
    count = args.active or 100
    users = [Session(port, i, data['planets'][f'Volume{i}']) for i in range(count)]
    with concurrent.futures.ThreadPoolExecutor(4) as pool:
        list(pool.map(lambda user: user.login(data['password']), users))
    print(f'{count} profils distincts vérifiés, 20 planètes chacun.', flush=True)
    start = time.perf_counter()
    if users[0].request('/classement')[0] != 200:
        raise RuntimeError('Échec du premier classement.')
    print('Premier classement (ms)', round(1000 * (time.perf_counter() - start)), flush=True)
    failed = False
    with concurrent.futures.ThreadPoolExecutor(count) as pool:
        if args.active:
            compose('up', '-d', '--no-build', '--no-deps', '--wait', 'worker')
            failed = measure(pool, users, compose, active=True)
            finish_activity(compose, count)
        else:
            for size in (10, 50, 100):
                failed |= measure(pool, users[:size], compose)
            if args.isolate:
                for path in ('/messages', '/planetes', '/guildes', '/bourse'):
                    failed |= measure(pool, users, compose, path)
    if failed:
        raise SystemExit(1)


def measure(pool, users, compose, path=None, active=False, before_waves=None):
    size = len(users)
    failed = False
    # Un passage de chauffe par palier, puis cinq départs synchronisés, sans temps de réflexion.
    warm = wave(pool, users, 0, path)
    if any(row[3] != 200 for row in warm):
        print('Échec de chauffe', size, collections.Counter(row[3] for row in warm))
        failed = True
    rows = []
    duration = 0
    spread = 0
    overlap = size
    if active:
        expected = [2 * size, size, 3 * size, 0, 0, 0, 0, 0, 0]
        if progress(compose) != expected:
            raise RuntimeError('Échéances invalides avant publication.')
        sql(compose, RELEASE)
        compose('up', '-d', '--no-deps', '--no-build', 'relay')
    cpu = cpu_usage(compose)
    waits, wait_ms = lock_counters(compose)
    if before_waves:
        before_waves()
    for offset in range(1, 6):
        batch = wave(pool, users, offset, path)
        starts = [row[1] for row in batch]
        spread = max(spread, max(starts) - min(starts))
        # Borne basse observée côté client, avant la toute première réponse de chaque vague.
        first_end = min(row[2] for row in batch)
        overlap = min(overlap, sum(t < first_end for t in starts))
        duration += max(row[2] for row in batch) - min(starts)
        rows.extend(batch)
    end_waits, end_ms = lock_counters(compose)
    end_cpu = cpu_usage(compose)
    cpu_ms = {k: round((end_cpu[k] - cpu[k]) / 1000 / len(rows), 2) for k in cpu.keys() & end_cpu.keys()}
    failed |= any(row[3] != 200 for row in rows)
    print(json.dumps(dict(parcours=path or 'mixte', simultanes=size, depart_ms=round(spread * 1000),
                          attentes_innodb=end_waits - waits, attente_cumulee_ms=end_ms - wait_ms,
                          cpu_ms_par_get=cpu_ms, en_vol_min=overlap, reponses_par_s=round(len(rows) / duration, 1),
                          **summarize(rows))), flush=True)
    if size >= 100 and path is None:
        for route in PAGES:
            selection = [r for r in rows if r[0] == route]
            print(route, json.dumps(summarize(selection)))
    return failed


def main():
    parser = argparse.ArgumentParser()
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--active', type=int, choices=[100, 200], help='Constructions, recherches et stationnements avec Messenger')
    modes.add_argument('--isolate', action='store_true', help='Ajouter quatre paliers de 100 sessions par page')
    args = parser.parse_args()
    name = 'genesis-load-' + secrets.token_hex(6)
    with tempfile.TemporaryDirectory() as temp:
        config = Path(temp) / 'load.yaml'
        config.write_text(OVERRIDE + (ACTIVE_SERVICES if args.active else ''))
        password = secrets.token_hex(24)
        command = ['docker', 'compose', '--env-file', '.env.local', '-p', name, '-f', 'compose.yaml',
                   '-f', 'compose.browser-test.yaml', '-f', str(config), '--profile', 'test']

        def compose(*args):
            return subprocess.check_output(command + list(args), cwd=ROOT, text=True,
                                           env=dict(os.environ, LOAD_BROKER_PASSWORD=password, BROWSER_HOST=name + '.localhost', BROWSER_ROUTER=name))

        try:
            services = ['database-test', 'app']
            if args.active:
                services.append('rabbitmq')
            compose('up', '-d', '--no-build', '--wait', *services)
            port = int(compose('port', 'app', '80').strip().split(':')[-1])
            data = compose('exec', '-T', '--user', 'www-data', 'app', 'php', '-d',
                           'memory_limit=512M', 'tests/Support/http_load.php', str(args.active or 100),
                           'active' if args.active else 'idle')
            exercise(port, json.loads(data), compose, args)
        finally:
            compose('down', '--volumes')


if __name__ == '__main__':
    main()
