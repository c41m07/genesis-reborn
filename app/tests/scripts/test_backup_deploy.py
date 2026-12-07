import gzip
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from datetime import datetime, timezone

spec = importlib.util.spec_from_file_location("deploy_backup", Path(__file__).resolve().parents[3] / "scripts/deploy-backup.py")
backup = importlib.util.module_from_spec(spec)
spec.loader.exec_module(backup)


class DeployBackups(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.now = datetime(2026, 12, 7, tzinfo=timezone.utc)

    def copy(self, stamp, run):
        name = f"deploy-{stamp}T000000Z-{run}-1"
        path = self.root / name
        path.mkdir()
        archive = path / f"genesis-{backup.PROJECT}-{stamp}T000000Z-Abcde1234567.sql.gz"
        tables = sorted(backup.REQUIRED)
        sql = "USE `genesis_v2`;\n" + "".join(f"CREATE TABLE `{table}` (\n" for table in tables)
        archive.write_bytes(gzip.compress(sql.encode()))
        Path(str(archive) + ".sha256").write_text(hashlib.sha256(archive.read_bytes()).hexdigest() + "  " + archive.name)
        (path / "completed.json").write_text(json.dumps({
            "format": 1, "workflow": "deploy", "project": backup.PROJECT, "database": backup.DATABASE,
            "name": name, "archive": archive.name, "tables": tables,
        }))
        return path

    def test_age_floor_simulation_and_foreign_files(self):
        old = self.copy("20261001", 1)
        manual = self.root / "avant-alpha-20261001"
        incomplete = self.root / ".incomplete-test"
        foreign = self.root / "other.sql.gz"
        for path in (manual, incomplete, foreign):
            path.touch()
        backup.rotate(self.root, old.name, False, now=self.now)
        second = self.copy("20261002", 2)
        backup.rotate(self.root, second.name, False, now=self.now)
        self.assertTrue(old.exists())
        recent = self.copy("20261201", 3)
        latest = self.copy("20261207", 4)
        backup.rotate(self.root, latest.name, True, now=self.now)
        self.assertTrue(old.exists())
        backup.rotate(self.root, latest.name, False, now=self.now)
        for path in (recent, latest, manual, incomplete, foreign):
            self.assertTrue(path.exists())
        self.assertFalse(old.exists())
        self.assertFalse(second.exists())

    def test_all_copies_checked_before_any_unlink(self):
        old = self.copy("20261001", 1)
        self.copy("20261002", 2)
        latest = self.copy("20261207", 3)
        archive = next(latest.glob("*.sql.gz"))
        archive.write_bytes(b"corrupt")
        with self.assertRaises(backup.BackupError):
            backup.rotate(self.root, latest.name, False, now=self.now)
        Path(str(archive)+".sha256").write_text(hashlib.sha256(archive.read_bytes()).hexdigest() + "  " + archive.name)
        with self.assertRaises(gzip.BadGzipFile):
            backup.rotate(self.root, latest.name, False, now=self.now)
        self.assertTrue(old.exists())

    def test_unexpected_content_and_symlink_refuse_rotation(self):
        old = self.copy("20261001", 1)
        recent = self.copy("20261201", 2)
        latest = self.copy("20261207", 3)
        (recent / "notes").touch()
        with self.assertRaises(backup.BackupError):
            backup.rotate(self.root, latest.name, False, now=self.now)
        self.assertTrue(old.exists())
        (recent / "notes").unlink()
        (self.root / "deploy-20261002T000000Z-5-1").symlink_to(latest)
        with self.assertRaises(backup.BackupError):
            backup.rotate(self.root, latest.name, False, now=self.now)
        self.assertTrue(old.exists())

    def test_short_space_and_dump_failure_do_not_publish(self):
        from contextlib import nullcontext
        from shutil import disk_usage
        for failure in ("space", "dump"):
            with self.subTest(failure=failure), patch.object(backup, "check_target"), patch.object(
                backup, "stable_schema", return_value=nullcontext((sorted(backup.REQUIRED), 1024))
            ), patch.object(backup.shutil, "disk_usage", return_value=type(disk_usage(self.root))(10**9, 0, 0 if failure=="space" else 10**9)), patch.object(
                backup, "command", side_effect=backup.BackupError("Dump en échec")
            ) as cmd:
                with self.assertRaisesRegex(backup.BackupError, "Espace disque|Dump en échec"):
                    backup.create(self.root, "1-1", [], dict(os.environ, GENESIS_PROJECT=backup.PROJECT))
                self.assertEqual(failure == "dump", cmd.called)
                self.assertEqual([], list(self.root.iterdir()))

    def test_target_and_schema(self):
        self.assertTrue(backup.database_url_matches("mysql://fixture@database:3306/genesis_v2?charset=utf8mb4"))
        for url in ("mysql://other/genesis_v2", "mysql://database/test", "mysql://database/genesis_v2?unix_socket=/tmp/mysql"):
            self.assertFalse(backup.database_url_matches(url))
        path = self.copy("20261207", 1)
        with self.assertRaises(backup.BackupError):
            backup.verify_dump(next(path.glob("*.sql.gz")), [*backup.REQUIRED, "autre_table"])
