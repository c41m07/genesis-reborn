from pathlib import Path
import runpy
import unittest

matches = runpy.run_path(str(Path(__file__).resolve().parents[3] / "scripts/verify-release.py"))["matches"]


class ReleaseProofTest(unittest.TestCase):
    def test_exact_run_commit_and_digest(self):
        repo, sha, digest = "example/game", "1" * 40, "sha256:" + "2" * 64
        run = dict(path=".github/workflows/ci.yml", head_branch="alpha", head_sha=sha,
                   head_repository={"full_name": repo}, event="push", status="completed",
                   conclusion="success", id=12, run_attempt=2)
        receipt = [repo, sha, digest, "12", "2"]
        arguments = [sha, repo, sha, digest, "12"]
        self.assertTrue(matches(run, receipt, *arguments))
        for field, invalid in {"head_sha": "0"*40, "head_branch": "dev", "path": "other.yml",
                               "event": "pull_request", "status": "in_progress", "conclusion": "cancelled",
                               "id": 13, "run_attempt": 3, "head_repository": {"full_name": "other/repo"}}.items():
            with self.subTest(field=field):
                self.assertFalse(matches(dict(run, **{field: invalid}), receipt, *arguments))
        self.assertFalse(matches(run, receipt, "3"*40, *arguments[1:]))
        self.assertFalse(matches(run, [repo, sha, "sha256:" + "4"*64, "12", "2"], *arguments))
        self.assertFalse(matches(run, [], *arguments))
