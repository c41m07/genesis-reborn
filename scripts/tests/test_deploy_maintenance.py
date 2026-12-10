"""Recette sans VPS : injecter Docker et le HTTPS du domaine."""
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

DEPLOY = Path(__file__).resolve().parents[1] / "deploy.sh"
DOCKER = r"""#!/usr/bin/env bash
if [[ $1 == image ]]; then
    if [[ ${!#} == *Labels* ]]; then
        [[ ${FAIL_AT:-} == revision ]] || printf '%040d\n' 0
    else
        printf 'sha256:%064d\n' 1
    fi
    exit 0
fi
if [[ $1 == inspect ]]; then
    [[ ${FAIL_AT:-} == running_image ]] || printf 'sha256:%064d\n' 1
    exit 0
fi
while [[ $1 != -f ]]; do shift; done
shift 2
echo "$*" >> "$SEQ"
case "$*" in
    "config --environment") echo 'APP_DOMAIN=game.example.test';;
    "ps --status running -q maintenance") [[ ${FAIL_AT:-} != existing ]] || echo 'already-running';;
    "up -d --no-deps --wait --wait-timeout 45 maintenance") touch maintenance.on;;
    "stop maintenance") rm -f maintenance.on;;
    "stop app") rm -f game.on;;
    "up -d --wait --wait-timeout 180 app") touch game.on;;
    "ps --status running -q "*) printf '%064d\n' 2;;
    "pull") [[ ${FAIL_AT:-} != pull ]] || exit 12;;
    run\ *) [[ ${FAIL_AT:-} != migration ]] || exit 13;;
    "up -d --wait --wait-timeout 180 worker simulation-worker relay notifier")
        [[ ${FAIL_AT:-} != workers ]] || exit 14;;
esac
"""
CURL = """#!/usr/bin/env bash
while (($#)); do
    case "$1" in
        --dump-header) headers=$2; shift;;
        --output) body=$2; shift;;
    esac
    shift
done
if [[ -f maintenance.on ]]; then
    echo 'https:maintenance' >> "$SEQ"
    if [[ "${FAIL_AT:-}" == traffic || "${FAIL_AT:-}" == existing ]]; then
        printf '200'; : > "$headers"; echo ok > "$body"; exit
    fi
    echo 'X-Genesis-Maintenance: active' > "$headers"
    echo '<title>Maintenance en cours | Genesis Reborn</title>' > "$body"
    printf '503'
else
    echo 'https:game' >> "$SEQ"
    : > "$headers"
    if [[ "${FAIL_AT:-}" == public || ! -f game.on ]]; then
        printf '502'; : > "$body"; exit
    fi
    printf '200'; echo ok > "$body"
fi
"""


class DeployMaintenanceTest(unittest.TestCase):
    def simulate(self, failure=""):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "game.on").touch()
            if failure == "existing":
                (root / "maintenance.on").touch()
            script = root / "deploy.sh"
            script.write_text(DEPLOY.read_text().replace(
                "cd /opt/docker-compose/genesis-reborn", 'cd "$(dirname "$0")"'
            ))
            for name, content in {"docker": DOCKER, "curl": CURL, "sleep": "#!/bin/sh\nexit 0\n"}.items():
                command = root / name
                command.write_text(content)
                command.chmod(0o755)
            tools = root / "deploy-tools/scripts"
            tools.mkdir(parents=True)
            (tools / "install-daily-backup.sh").write_text(
                'echo daily:install >> "$SEQ"\n[[ ${FAIL_AT:-} != daily ]]\n'
            )
            (tools / "deploy-backup.py").write_text("""
import os, sys
action = sys.argv[1]
with open(os.environ['SEQ'], 'a') as trace:
    print('backup:' + action, file=trace)
if os.environ.get('FAIL_AT') == action:
    sys.exit(12)
if action == 'create':
    print('deploy-20261207T010000Z-123-1')
""")
            image = "ghcr.io/example/genesis@" + "sha256:" + "1" * 64
            env = dict(os.environ, PATH=f"{root}:{os.environ['PATH']}", FAIL_AT=failure, SEQ=str(root / "seq"))
            run = subprocess.run(["bash", str(script), image, "123-1", "0" * 40], env=env, capture_output=True, timeout=10)
            return run, (root / "seq").read_text().splitlines(), {
                state: (root / state).exists() for state in ("game.on", "maintenance.on", "deployed-image.txt")
            }

    def test_round_trip(self):
        run, seq, state = self.simulate()
        self.assertEqual(0, run.returncode, run.stderr)
        order = ["pull", "backup:create", "https:maintenance", "stop app", "stop worker simulation-worker relay notifier",
                 "up -d --wait --wait-timeout 180 worker simulation-worker relay notifier",
                 "up -d --wait --wait-timeout 180 app", "stop maintenance", "https:game", "backup:rotate", "daily:install"]
        self.assertEqual(sorted(seq.index(step) for step in order), [seq.index(step) for step in order])
        self.assertEqual({"game.on": True, "maintenance.on": False, "deployed-image.txt": True}, state)

    def test_preflight_leaves_game_online(self):
        for failure in ("pull", "revision", "candidate", "create", "traffic", "existing"):
            with self.subTest(failure=failure):
                run, seq, state = self.simulate(failure)
                self.assertNotEqual(0, run.returncode)
                self.assertNotIn("daily:install", seq)
                self.assertNotIn("backup:rotate", seq)
                if failure in ("pull", "revision", "candidate", "create"):
                    self.assertNotIn("up -d --no-deps --wait --wait-timeout 45 maintenance", seq)
                self.assertNotIn("stop app", seq)
                self.assertTrue(state["game.on"])
                self.assertEqual(failure == "existing", state["maintenance.on"])
                self.assertFalse(state["deployed-image.txt"])

    def test_failures_hold_maintenance(self):
        for failure in ("migration", "workers", "running_image", "public"):
            with self.subTest(failure=failure):
                run, seq, state = self.simulate(failure)
                self.assertNotEqual(0, run.returncode)
                self.assertEqual({"game.on": False, "maintenance.on": True, "deployed-image.txt": False}, state)
                self.assertNotIn("daily:install", seq)
                self.assertNotIn("backup:rotate", seq)
                self.assertEqual(2, seq.count("up -d --no-deps --wait --wait-timeout 45 maintenance"))

    def test_schedule_failure_reports_error_after_game_is_online(self):
        run, seq, state = self.simulate("daily")
        self.assertEqual(6, run.returncode)
        self.assertTrue(state["game.on"])
        self.assertFalse(state["maintenance.on"])
        self.assertLess(seq.index("https:game"), seq.index("daily:install"))

    def test_rotation_failure_keeps_verified_game_online(self):
        run, seq, state = self.simulate("rotate")
        self.assertEqual(5, run.returncode)
        self.assertTrue(state["game.on"])
        self.assertFalse(state["maintenance.on"])
        self.assertTrue(state["deployed-image.txt"])
        self.assertLess(seq.index("https:game"), seq.index("backup:rotate"))


if __name__ == "__main__":
    unittest.main()
