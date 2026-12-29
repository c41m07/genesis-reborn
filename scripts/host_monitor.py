"""Contrôle hôte indépendant de PHP et de MariaDB. Sortie JSON pour le collecteur local."""
import argparse
from collections import Counter
import fcntl
import json
import os
from pathlib import Path
import re
import subprocess
import time


def setting(name, default):
    return int(os.environ.get('OPS_' + name, default))


def evaluate(state, now, memory, errors, count, oom):
    low = memory is not None and memory < setting('MEMORY_MIB', 512)
    if not low or now - state.get('sample', now) > 90:
        state.pop('low', None)
    state['sample'] = now
    mem = 'unknown' if memory is None else 'ok'
    if low:
        elapsed = now - state.setdefault('low', now)
        mem = 'alert' if elapsed >= setting('MEMORY_SECONDS', 120) else 'pending'
    http = 'unknown'
    if count is not None:
        high = count >= setting('HTTP_MIN', 20) and errors * 100 > setting('HTTP_PERCENT', 5) * count
        http = 'alert' if high else 'ok'
    return {'memory': mem, 'http': http, 'oom': 'unknown' if oom is None else ('alert' if oom else 'ok')}


def transitions(state, statuses, now):
    messages = []
    for key, status in statuses.items():
        previous = state.setdefault('alerts', {}).setdefault(key, {})
        if status == 'pending':
            continue
        if status == 'ok':
            if previous.get('active') or previous.get('status') == 'unknown':
                messages.append(key + ' recovered')
            previous.clear()
            continue
        if status == 'alert':
            previous['active'] = True
        if status != previous.get('status') or now - previous['sent'] >= setting('ALERT_REMINDER_SECONDS', 3600):
            messages.append(key + ' ' + status)
            previous.update(sent=now, status=status)
    return messages


def http_summary(logs):
    counts = Counter()
    probes = Counter()
    first = []
    health = errors = maximum = 0
    for line in logs.splitlines():
        # Ne jamais transmettre une ligne libre, même si Apache ou PHP signale une erreur.
        match = re.fullmatch(r'gr_http ([0-9T:+-]+) (\d{3}) (\d{1,15}) ([\w.-]{1,120})', line)
        if not match:
            continue
        stamp, status, duration, route = match.groups()
        if route == 'app_health':
            probes[status] += 1
            health += 1
            continue
        counts[status] += 1
        maximum = max(maximum, int(duration))
        if status.startswith('5'):
            errors += 1
            if len(first) < 10:
                first.append(dict(at=stamp, status=status, us=int(duration), route=route))
    return dict(requests=sum(counts.values()), errors=errors, health=health, health_codes=probes, codes=counts, max_us=maximum, first=first)


def docker(*args, timeout=6):
    try:
        return subprocess.check_output(['docker', *args], text=True, errors='replace', timeout=timeout,
                                       stderr=subprocess.DEVNULL).strip()
    except subprocess.CalledProcessError as error:
        # Seule la commande de lot peut avoir sauvé un curseur avant un échec.
        if 'app:transports:recover' in args and 'état=unavailable' in (error.output or ''):
            return error.output
        return None
    except (OSError, subprocess.SubprocessError):
        return None


def read(path):
    try:
        return Path(path).read_text()
    except OSError:
        return ''


def collect(project, state, now):
    label = 'label=com.docker.compose.project=' + project
    containers = docker('ps', '-a', '--filter', label, '--format', '{{.ID}} {{.Label "com.docker.compose.service"}}')
    events = docker('events', '--since', str(state.get('since', now - 120)), '--until', str(now),
                    '--filter', label, '--filter', 'event=oom', '--format', '{{.TimeNano}}')
    oom = None
    if events is not None:
        state['since'] = now
        oom = bool(events)
    memory = re.search(r'MemAvailable:\s+(\d+)', read('/proc/meminfo'))
    available = int(memory[1]) // 1024 if memory else None
    services = {}
    app = None
    for line in (containers or '').splitlines():
        cid, service = line.split()
        if service == 'app':
            app = cid
        meta = docker('inspect', '-f', '{{.RestartCount}} {{.State.OOMKilled}} {{.State.Status}}', cid)
        # Le déploiement arrête la page de maintenance dès le retour du jeu.
        # Son cgroup disparaît alors normalement. Conserver toute trace d'arrêt mémoire.
        if service == 'maintenance' and meta and meta.endswith(' false exited'):
            continue
        values = docker('exec', cid, 'cat', '/sys/fs/cgroup/memory.current', '/sys/fs/cgroup/memory.peak',
                        '/sys/fs/cgroup/memory.events')
        entry = services[service] = {'cgroup': None, 'state': meta}
        if meta and ' true ' in meta:
            oom = True
        if values:
            current, peak, *items = values.splitlines()
            counters = {k: int(v) for k, v in (row.split() for row in items)}
            entry['cgroup'] = dict(current=int(current), peak=int(peak), events=counters)
            kills = counters.get('oom_kill', 0)
            history = state.setdefault('kills', {})
            if kills > history.get(cid, 0):
                oom = True
            history[cid] = kills
    logs = docker('logs', '--since', str(now - setting('HTTP_SECONDS', 120)), '--until', str(now), app) if app else None
    http = http_summary(logs) if logs is not None else {}
    probe = docker('exec', app, 'php', '-r',
                   'echo file_get_contents("http://127.0.0.1:8081/server-status?auto");', timeout=3) if app else ''
    busy = re.search(r'BusyWorkers: (\d+)', probe or '')
    samples = http.get('requests') if http.get('requests') or http.get('health') else None
    statuses = evaluate(state, now, available, http.get('errors'), samples, oom)
    pressure = read('/proc/pressure/memory').strip()
    statuses['collection'] = 'ok' if busy and pressure and services and all(
        s['cgroup'] for s in services.values()) else 'unknown'
    return dict(at=now, memory_mib=available, pressure=pressure or None, services=services, http=http,
                busy=max(0, int(busy[1])-1) if busy else None, statuses=statuses), app


def recover(app, state, now):
    if now < state.get('retry', 0):
        return state.get('recovery', 'pending')
    result = docker('exec', '--user', 'www-data', app, 'timeout', '-k', '2', '45', 'php', 'bin/console', 'app:transports:recover',
                    '--auto', '--after-id='+str(state.get('cursor', 0)), timeout=50) if app else None
    cursor = re.search(r'^cursor=(\d+)$', result or '', re.M)
    relay_delay = 60
    if cursor:
        state['cursor'] = int(cursor[1])
        state['delay'] = min(900, 2 * state.get('delay', 60)) if 'état=unavailable' in result else 60
        if 'état=pending' in result:
            state['relay_pending'] = True
        # Ne clore une alerte qu'après une passe complète sans anomalie.
        if re.search(r'état=(pending|exhausted|missing_token|invalid_destination|unavailable)', result):
            state['cycle_issue'] = True
            state['recovery'] = 'alert'
        if not state['cursor']:
            # Laisser passer les autres pages avant de temporiser pour un relais en retard.
            if state.pop('relay_pending', False):
                relay_delay = min(900, 2 * state.get('relay_delay', 60))
            state['relay_delay'] = relay_delay
            state['recovery'] = 'alert' if state.pop('cycle_issue', False) else 'ok'
        state.setdefault('recovery', 'pending')
    else:
        state['delay'] = min(900, 2 * state.get('delay', 60))
        state['recovery'] = 'alert'
    state['retry'] = now + max(state['delay'], relay_delay)
    return state['recovery']


def watch_oom(folder, project):
    """Réveil immédiat, indépendant de la base et des fenêtres de collecte."""
    folder.mkdir(mode=0o700, parents=True, exist_ok=True)
    label = 'label=com.docker.compose.project=' + project
    with (folder/'events.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 0
        with subprocess.Popen(['docker', 'events', '--filter', label, '--filter', 'event=oom',
                               '--format', '{{.TimeNano}}'], stdout=subprocess.PIPE, text=True) as events:
            for stamp in events.stdout:
                if not stamp.strip().isdigit():
                    continue
                now = int(time.time())
                marker = folder/'oom'
                if not marker.exists() or now - marker.stat().st_mtime >= setting('ALERT_REMINDER_SECONDS', 3600):
                    print(json.dumps(dict(at=now, notifications=['oom alert'])), flush=True)
                marker.touch()
    return 1


def run(folder, project, automatic):
    folder.mkdir(mode=0o700, parents=True, exist_ok=True)
    with (folder/'monitor.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 0
        file = folder/'monitor.json'
        state = json.loads(file.read_text()) if file.exists() else {'project': project}
        if state['project'] != project:
            raise ValueError('Répertoire de suivi réservé à un autre projet.')
        now = int(time.time())
        report, app = collect(project, state, now)
        marker = folder/'oom'
        if marker.exists():
            # L'écouteur a déjà annoncé l'incident. Le contrôle périodique constate aussi la fin.
            stamp = int(marker.stat().st_mtime)
            if stamp >= now - 120:
                report['statuses']['oom'] = 'alert'
                state.setdefault('alerts', {})['oom'] = dict(sent=stamp, status='alert', active=True)
            elif report['statuses']['oom'] == 'ok':
                marker.unlink(missing_ok=True)
        if automatic:
            report['statuses']['recovery'] = recover(app, state, now)
        report['notifications'] = transitions(state, report['statuses'], now)
        if report['http'].get('first') and not state.get('first'):
            state['first'] = report['http']['first']
        temp = folder/'monitor.tmp'
        temp.write_text(json.dumps(state | {'last': report}))
        temp.replace(file)
        print(json.dumps(report))
        return int('alert' in report['statuses'].values())


if __name__ == '__main__':
    os.umask(0o077)
    parser = argparse.ArgumentParser()
    parser.add_argument('--project', required=True)
    parser.add_argument('--state', required=True, type=Path)
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--recover', action='store_true')
    modes.add_argument('--watch-oom', action='store_true')
    args = parser.parse_args()
    if args.watch_oom:
        raise SystemExit(watch_oom(args.state, args.project))
    raise SystemExit(run(args.state, args.project, args.recover))
