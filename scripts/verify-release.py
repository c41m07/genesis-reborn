"""Contrôler le reçu du job publish avant d’accéder aux secrets du VPS."""
import json
import os
from pathlib import Path
import re
import sys


def matches(run, receipt, alpha, repository, sha, digest, run_id):
    return (
        re.fullmatch(r"[a-f0-9]{40}", sha) is not None
        and re.fullmatch(r"sha256:[a-f0-9]{64}", digest) is not None
        and alpha == sha == run.get("head_sha")
        and run.get("path") == ".github/workflows/ci.yml"
        and run.get("head_branch") == "alpha"
        and run.get("head_repository", {}).get("full_name") == repository
        and run.get("event") in {"push", "workflow_dispatch"}
        and run.get("status") == "completed" and run.get("conclusion") == "success"
        and str(run.get("id")) == run_id
        and receipt == [repository, sha, digest, run_id, str(run["run_attempt"])]
    )


if __name__ == "__main__":
    run = json.loads(Path(sys.argv[1]).read_text())
    receipt = Path(sys.argv[2]).read_text().splitlines()
    if not matches(run, receipt, os.environ["ALPHA_HEAD"], os.environ["GITHUB_REPOSITORY"],
                   os.environ["GITHUB_SHA"], os.environ["DIGEST"], os.environ["CI_RUN"]):
        sys.exit("Publication refusée pour cette livraison : vérifier la CI Alpha, sa tentative, son SHA et son digest.")
