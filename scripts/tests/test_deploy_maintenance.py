"""Recette sans VPS : injecter Docker et le HTTPS du domaine."""
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

DEPLOY = Path(__file__).resolve().parents[1] / "deploy.sh"
DOCKER = r"""#!/usr/bin/env bash
shift 7
echo "$*" >> "$SEQ"
case "$*" in
    "config --environment") echo 'APP_DOMAIN=game.example.test';;
    "ps --status running -q maintenance") [[ ${FAIL_AT:-} != existing ]] || echo 'already-running';;
    "up -d --no-deps --wait --wait-timeout 45 maintenance") touch maintenance.on;;
    "stop maintenance") rm -f maintenance.on;;
    "stop app") rm -f game.on;;
    "up -d --wait --wait-timeout 180 app") touch game.on;;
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
            image = "ghcr.io/example/genesis@" + "sha256:" + "1" * 64
            env = dict(os.environ, PATH=f"{root}:{os.environ['PATH']}", FAIL_AT=failure, SEQ=str(root / "seq"))
            run = subprocess.run(["bash", str(script), image], env=env, capture_output=True, timeout=10)
            return run, (root / "seq").read_text().splitlines(), {
                state: (root / state).exists() for state in ("game.on", "maintenance.on", "deployed-image.txt")
            }

    def test_round_trip(self):
        run, seq, state = self.simulate()
        self.assertEqual(0, run.returncode, run.stderr)
        order = ["https:maintenance", "stop app", "stop worker simulation-worker relay notifier",
                 "up -d --wait --wait-timeout 180 worker simulation-worker relay notifier",
                 "up -d --wait --wait-timeout 180 app", "stop maintenance", "https:game"]
        self.assertEqual(sorted(seq.index(step) for step in order), [seq.index(step) for step in order])
        self.assertEqual({"game.on": True, "maintenance.on": False, "deployed-image.txt": True}, state)

    def test_preflight_leaves_game_online(self):
        for failure in ("pull", "traffic", "existing"):
            with self.subTest(failure=failure):
                run, seq, state = self.simulate(failure)
                self.assertNotEqual(0, run.returncode)
                self.assertNotIn("stop app", seq)
                self.assertTrue(state["game.on"])
                self.assertEqual(failure == "existing", state["maintenance.on"])
                self.assertFalse(state["deployed-image.txt"])

    def test_failures_hold_maintenance(self):
        for failure in ("migration", "workers", "public"):
            with self.subTest(failure=failure):
                run, seq, state = self.simulate(failure)
                self.assertNotEqual(0, run.returncode)
                self.assertEqual({"game.on": False, "maintenance.on": True, "deployed-image.txt": False}, state)
                self.assertEqual(2, seq.count("up -d --no-deps --wait --wait-timeout 45 maintenance"))


if __name__ == "__main__":
    unittest.main()
