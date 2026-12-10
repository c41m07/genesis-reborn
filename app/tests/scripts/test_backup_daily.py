import gzip
import hashlib
import os
import runpy
import tarfile
from unittest.mock import patch
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[3]
INSTALLER = ROOT / "scripts/install-daily-backup.sh"


class DailyArchiveTest(unittest.TestCase):
    def test_only_a_verified_bundle_replaces_the_last_copy(self):
        module = runpy.run_path(str(ROOT / "scripts/deploy-backup.py"))
        daily = module["daily"]

        def write_dump(stage, dc, payload):
            archive = stage / "fixture.sql.gz"
            archive.write_bytes(gzip.compress(payload))
            checksum = hashlib.sha256(archive.read_bytes()).hexdigest()
            (stage / "fixture.sql.gz.sha256").write_text(checksum + "  fixture.sql.gz\n")
            return archive, []

        with tempfile.TemporaryDirectory() as temp, patch.dict(daily.__globals__, checked_dump=write_dump):
            root = Path(temp)
            saved = root / "derniere.tar"
            for payload in (b"premier", b"second"):
                daily(root, [], payload)
                with tarfile.open(saved) as bundle:
                    self.assertEqual(["fixture.sql.gz", "fixture.sql.gz.sha256"], bundle.getnames())
                    self.assertEqual(payload, gzip.decompress(bundle.extractfile("fixture.sql.gz").read()))
            previous = saved.read_bytes()
            real_command = module["command"]

            def fail_compare(args, error, **kwargs):
                if args[:2] == ["tar", "-df"]:
                    raise module["BackupError"](error)
                return real_command(args, error, **kwargs)

            with patch.dict(daily.__globals__, command=fail_compare), self.assertRaises(module["BackupError"]):
                daily(root, [], b"invalide")
            self.assertEqual(previous, saved.read_bytes())
            self.assertEqual([saved], list(root.iterdir()))


class DailyScheduleTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.installer = self.root / "install.sh"
        self.installer.write_text(INSTALLER.read_text().replace("/opt/docker-compose/genesis-reborn", temp.name))
        for name, body in {
            "systemctl": 'case "$3" in cron.service) exit "${CRON_STATUS:-0}";; *) exit "${TIMER_STATUS:-1}";; esac',
            "crontab": '''if [ "$1" = -l ]; then
                if [ -f refused ]; then echo "access denied" >&2; exit 1; fi
                if [ -f installed ]; then cat installed; exit 0; fi
                echo "no crontab for $(id -un)" >&2; exit 1
            fi
            cp "$1" installed''',
        }.items():
            tool = self.root / name
            tool.write_text("#!/bin/sh\n" + body)
            tool.chmod(0o700)
        scripts = self.root / "deploy-tools/scripts"
        scripts.mkdir(parents=True)
        (scripts / "deploy-backup.py").write_text("""
import sys
from pathlib import Path
assert sys.argv[1:] == ["daily"]
if Path("dump-failed").exists():
    sys.exit(1)
with Path("runs").open("a") as runs:
    runs.write("dump\\n")
Path("daily-backups").mkdir(exist_ok=True)
Path("daily-backups/derniere.tar").write_bytes(b"fixture")
""")
        self.installed = self.root / "installed"
        self.foreign = 'MAILTO=""\n15 4 * * * /example/unrelated\n'

    def install(self, **env):
        return subprocess.run(["bash", self.installer], cwd=self.root, capture_output=True,
                              env=dict(os.environ, PATH=str(self.root) + ":" + os.environ["PATH"], **env))

    def test_install_idempotence_and_utc_trigger(self):
        self.installed.write_text(self.foreign)
        result = self.install()
        self.assertEqual(0, result.returncode, result.stderr)
        first = self.installed.read_text()
        self.assertTrue(first.startswith(self.foreign))
        entry, = [line for line in first.splitlines() if line.endswith("# genesis-reborn-daily-backup")]
        self.assertEqual(0, self.install().returncode)
        self.assertEqual(first, self.installed.read_text())
        self.assertEqual(["dump"], (self.root / "runs").read_text().splitlines())
        self.assertTrue(entry.startswith("* * * * * "))
        # Debian cron retire l'antislash avant chaque % transmis au shell.
        command = entry.split(" ", 5)[5].replace(r"\%", "%").replace("/usr/bin/date", "./date")
        date = self.root / "date"
        date.write_text('#!/bin/sh\n[ "$1" = -u ] && [ "$2" = +%H:%M ] && echo "$HOUR"\n')
        date.chmod(0o700)
        for hour in ("00:59", "01:00", "01:01"):
            subprocess.run(["sh", "-c", command], cwd=self.root, env=dict(os.environ, HOUR=hour))
        self.assertEqual(["dump", "dump"], (self.root / "runs").read_text().splitlines())

    def test_failed_first_dump_and_unreadable_crontab_preserve_tasks(self):
        self.installed.write_text(self.foreign)
        for marker in ("dump-failed", "refused"):
            (self.root / marker).touch()
            self.assertNotEqual(0, self.install().returncode)
            self.assertEqual(self.foreign, self.installed.read_text())
            (self.root / marker).unlink()
        self.assertNotEqual(0, self.install(CRON_STATUS="1").returncode)
        self.assertFalse((self.root / "runs").exists())

    def test_new_crontab_and_existing_systemd_timer(self):
        self.assertEqual(0, self.install().returncode)
        self.assertEqual(1, self.installed.read_text().count("# genesis-reborn-daily-backup"))
        self.assertEqual(0, self.install(TIMER_STATUS="0").returncode)
        self.assertNotIn("# genesis-reborn-daily-backup", self.installed.read_text())
        self.assertEqual(["dump"], (self.root / "runs").read_text().splitlines())
