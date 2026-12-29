import fcntl
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from scripts import host_monitor as monitor


class HostMonitorTest(unittest.TestCase):
    def test_idle_maintenance_does_not_hide_a_stopped_service_or_oom(self):
        def sample(service, status):
            def docker(*args, **kwargs):
                if args[0] == 'ps':
                    return 'web app\nother ' + service
                if args[0] == 'inspect':
                    return '0 false running' if args[-1] == 'web' else status
                if args[0] == 'exec' and args[1] == 'web':
                    return 'BusyWorkers: 2' if args[2] == 'php' else '100\n200\noom_kill 0'
                return '' if args[0] == 'events' else None
            with patch.object(monitor, 'docker', side_effect=docker), patch.object(monitor, 'read', return_value='some avg10=0'):
                report, _ = monitor.collect('isolated', {}, 200)
                return report['statuses']
        self.assertEqual('ok', sample('maintenance', '0 false exited')['collection'])
        self.assertEqual('unknown', sample('worker', '0 false exited')['collection'])
        self.assertEqual('unknown', sample('maintenance', None)['collection'])
        self.assertEqual('alert', sample('maintenance', '0 true exited')['oom'])

    def test_boundaries_and_loss(self):
        state = {}
        def alerts(now, memory, errors, count=20, oom=False):
            return monitor.evaluate(state, now, memory, errors, count, oom)
        self.assertEqual('ok', alerts(0, 512, 1)['memory'])
        self.assertEqual('ok', alerts(1, 511, 1)['http'])
        self.assertEqual('pending', alerts(61, 511, 2)['memory'])
        self.assertEqual('pending', alerts(120, 511, 2)['memory'])
        self.assertEqual('alert', alerts(121, 511, 2)['memory'])
        self.assertEqual('ok', alerts(122, 511, 2, 19)['http'])
        self.assertEqual('alert', alerts(123, 511, 2, 20)['http'])
        self.assertEqual('alert', alerts(124, 511, 0, oom=True)['oom'])
        self.assertEqual({'memory':'unknown','http':'unknown','oom':'unknown'}, alerts(125, None, None, None, None))
        self.assertEqual('pending', alerts(126, 511, 0)['memory'])
        self.assertEqual('ok', alerts(127, 512, 0)['memory'])

    def test_unavailable_never_recovers_active_incident(self):
        state = {}
        self.assertEqual(['oom alert'], monitor.transitions(state, {'oom':'alert'}, 0))
        self.assertEqual([], monitor.transitions(state, {'oom':'alert'}, 5))
        self.assertEqual(['oom unknown'], monitor.transitions(state, {'oom':'unknown'}, 10))
        self.assertEqual(['oom recovered'], monitor.transitions(state, {'oom':'ok'}, 15))
        self.assertEqual([], monitor.transitions(state, {'oom':'ok'}, 16))

    def test_private_data_and_probes(self):
        result = monitor.http_summary('gr_http 2026-12-01T10:00:00+0000 200 42 app_health\n'
            'gr_http 2026-12-01T10:01:00+0000 503 4242 app_fleets\nGET /?secret=1\n')
        self.assertEqual((1, 1, 1), (result['requests'], result['errors'], result['health']))
        self.assertNotIn('secret', json.dumps(result))

    def test_lock(self):
        with tempfile.TemporaryDirectory() as tmp, (Path(tmp)/'monitor.lock').open('w') as stream:
            fcntl.flock(stream, fcntl.LOCK_EX)
            with patch.object(monitor, 'collect') as collect:
                self.assertEqual(0, monitor.run(Path(tmp), 'isolated-test', True))
                collect.assert_not_called()

    def test_outage_and_pagination(self):
        state = {}
        with patch.object(monitor, 'docker', side_effect=[
            None, 'état=pending\ncursor=26', 'cursor=0', 'cursor=0'
        ]) as docker:
            self.assertEqual('alert', monitor.recover('app', state, 0))
            self.assertEqual('alert', monitor.recover('app', state, 119))
            self.assertEqual(1, docker.call_count)
            self.assertEqual('alert', monitor.recover('app', state, 120))
            self.assertEqual('alert', monitor.recover('app', state, 180))
            self.assertIn('--after-id=26', docker.call_args.args)
            self.assertEqual('alert', monitor.recover('app', state, 299))
            self.assertEqual('ok', monitor.recover('app', state, 300))

    def test_relay_outage_backs_off_only_between_complete_cycles(self):
        state = {}
        with patch.object(monitor, 'docker', side_effect=[
            'état=pending\ncursor=25', 'cursor=0', 'état=pending\ncursor=0', 'cursor=0'
        ]) as docker:
            for now, retry in [(0, 60), (60, 180), (180, 420)]:
                self.assertEqual('alert', monitor.recover('app', state, now))
                self.assertEqual(retry, state['retry'])
            self.assertEqual('alert', monitor.recover('app', state, 419))
            self.assertEqual(3, docker.call_count)
            self.assertEqual('ok', monitor.recover('app', state, 420))
            self.assertEqual(480, state['retry'])

    def test_interrupted_candidate_does_not_block_the_next_page(self):
        state = {}
        with patch.object(monitor, 'docker', side_effect=['état=unavailable\ncursor=5', 'cursor=0']) as docker:
            self.assertEqual('alert', monitor.recover('app', state, 0))
            self.assertEqual(120, state['retry'])
            self.assertEqual('alert', monitor.recover('app', state, 120))
            self.assertIn('--after-id=5', docker.call_args.args)

    def test_immediate_oom_and_next_collection_share_the_alert(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            with patch.object(monitor.subprocess, 'Popen') as events, patch('builtins.print') as output:
                events.return_value.__enter__.return_value.stdout = ['1000', '2000']
                monitor.watch_oom(folder, 'isolated')
                self.assertEqual(1, output.call_count)
            sample = {'statuses': {'oom': 'ok'}, 'http': {}}
            with patch.object(monitor, 'collect', return_value=(sample, None)), patch('builtins.print'):
                self.assertEqual(1, monitor.run(folder, 'isolated', False))
                self.assertEqual([], sample['notifications'])
