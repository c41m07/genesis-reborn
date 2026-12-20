"""Charge HTTP sur une pile locale jetable, sans cible externe ni compte existant."""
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


def wave(pool, users, offset):
    gate = threading.Barrier(len(users), timeout=30)

    def visit(index):
        page = PAGES[(index + offset) % len(PAGES)]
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
                max_ms=round(times[-1]))


def lock_counters(compose):
    # La base jetable est réservée à cette série. Ces relevés se font hors des vagues chronométrées.
    output = compose('exec', '-T', 'database-test', 'sh', '-ec',
                     'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -u "$MARIADB_USER" -N -e "$1"',
                     'sh', "SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits', 'Innodb_row_lock_time')")
    values = {name.lower(): int(value) for name, value in (line.split() for line in output.splitlines())}
    return values['innodb_row_lock_waits'], values['innodb_row_lock_time']


def exercise(port, data, compose):
    users = [Session(port, i, data['planets'][f'Volume{i}']) for i in range(100)]
    with concurrent.futures.ThreadPoolExecutor(4) as pool:
        list(pool.map(lambda user: user.login(data['password']), users))
    print('100 profils distincts vérifiés, 20 planètes chacun.', flush=True)
    start = time.perf_counter()
    if users[0].request('/classement')[0] != 200:
        raise RuntimeError('Échec du premier classement.')
    print('Premier classement (ms)', round(1000 * (time.perf_counter() - start)), flush=True)
    failed = False
    with concurrent.futures.ThreadPoolExecutor(100) as pool:
        for size in (10, 50, 100):
            # Un passage de chauffe par palier, puis cinq départs synchronisés, sans temps de réflexion.
            warm = wave(pool, users[:size], 0)
            if any(row[3] != 200 for row in warm):
                print('Échec de chauffe', size, collections.Counter(row[3] for row in warm))
                failed = True
            rows = []
            duration = 0
            spread = 0
            overlap = size
            waits, wait_ms = lock_counters(compose)
            for offset in range(1, 6):
                batch = wave(pool, users[:size], offset)
                starts = [row[1] for row in batch]
                spread = max(spread, max(starts) - min(starts))
                # Borne basse observée côté client, avant la toute première réponse de chaque vague.
                first_end = min(row[2] for row in batch)
                overlap = min(overlap, sum(t < first_end for t in starts))
                duration += max(row[2] for row in batch) - min(starts)
                rows.extend(batch)
            end_waits, end_ms = lock_counters(compose)
            failed |= any(row[3] != 200 for row in rows)
            print(json.dumps(dict(simultanes=size, depart_ms=round(spread * 1000),
                                  attentes_innodb=end_waits - waits, attente_cumulee_ms=end_ms - wait_ms,
                                  en_vol_min=overlap, reponses_par_s=round(len(rows) / duration, 1),
                                  **summarize(rows))), flush=True)
            if size == 100:
                for path in PAGES:
                    selection = [r for r in rows if r[0] == path]
                    print(path, json.dumps(summarize(selection)))
    if failed:
        raise SystemExit(1)


def main():
    name = 'genesis-load-' + secrets.token_hex(6)
    with tempfile.TemporaryDirectory() as temp:
        config = Path(temp) / 'load.yaml'
        config.write_text(OVERRIDE)
        command = ['docker', 'compose', '--env-file', '.env.local', '-p', name, '-f', 'compose.yaml',
                   '-f', 'compose.browser-test.yaml', '-f', str(config), '--profile', 'test']

        def compose(*args):
            return subprocess.check_output(command + list(args), cwd=ROOT, text=True,
                                           env=dict(os.environ, BROWSER_HOST=name + '.localhost', BROWSER_ROUTER=name))

        try:
            compose('up', '-d', '--no-build', '--wait', 'database-test', 'app')
            port = int(compose('port', 'app', '80').strip().split(':')[-1])
            data = compose('exec', '-T', '--user', 'www-data', 'app', 'php', '-d',
                           'memory_limit=512M', 'tests/Support/http_load.php')
            exercise(port, json.loads(data), compose)
        finally:
            compose('down', '--volumes')


if __name__ == '__main__':
    main()
