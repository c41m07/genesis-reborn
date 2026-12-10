#!/usr/bin/env python3
"""Sauvegarde avant livraison et rotation après contrôle HTTPS."""
import argparse
from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
import fcntl
import gzip
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile
from urllib.parse import parse_qs, urlsplit

SCRIPTS = Path(__file__).resolve().parent
PROJECT = "genesis_reborn_prod"
DATABASE = "genesis_v2"
ROOT = Path("/opt/docker-compose/genesis-reborn")
NAME = re.compile(r"deploy-(\d{8}T\d{6}Z)-([1-9]\d*)-([1-9]\d*)")
TABLE = re.compile(r"[A-Za-z0-9_]+")
REQUIRED = {"player", "planet", "player_universe", "doctrine_migration_versions"}


class BackupError(ValueError):
    """Erreur descriptive pouvant être affichée sans contenu de la base."""


def require(condition, message):
    if not condition:
        raise BackupError(message)


def command(args, error, **kwargs):
    result = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, **kwargs)
    require(result.returncode == 0, error)
    return result.stdout


@contextmanager
def archive_directory(base, create=False, name="deploy-backups"):
    root = base / name
    if create:
        root.mkdir(mode=0o700, exist_ok=True)
    require(root.resolve() == root and root.is_dir(), "Chemin des sauvegardes ambigu.")
    info = root.stat()
    require(info.st_uid == os.geteuid() and stat.S_IMODE(info.st_mode) == 0o700,
            "Le dossier des sauvegardes doit être privé (0700) et appartenir au compte de livraison.")
    fd = os.open(root, os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield root
    finally:
        os.close(fd)


def database_url_matches(url):
    parsed = urlsplit(url)
    return (parsed.scheme in {"mysql", "mysql2"} and parsed.hostname == "database"
            and parsed.port in (None, 3306) and parsed.path == "/" + DATABASE
            and set(parse_qs(parsed.query, keep_blank_values=True)) <= {"serverVersion", "charset"})


def check_config(dc, project):
    config = json.loads(command([*dc, "config", "--format", "json"], "Configuration Compose indisponible."))
    require(config["name"] == project and config["services"]["database"]["environment"]["MARIADB_DATABASE"] == DATABASE
            and database_url_matches(config["services"]["app"]["environment"]["DATABASE_URL"]),
            "La configuration applicative ne vise pas la base attendue.")
    return config


def check_target(dc, project):
    config = check_config(dc, project)
    app = command([*dc, "ps", "--all", "-q", "app"], "Service app introuvable.").decode().strip()
    require(re.fullmatch(r"[a-f0-9]{12,64}", app), "Impossible d’identifier un unique conteneur app installé.")
    data = json.loads(command(["docker", "inspect", app], "Inspection de la cible impossible."))[0]["Config"]
    env = dict(item.split("=", 1) for item in data["Env"])
    require(data["Labels"].get("com.docker.compose.project") == config["name"]
            and data["Labels"].get("com.docker.compose.service") == "app"
            and database_url_matches(env.get("DATABASE_URL", "")), "Le conteneur app installé vise une autre cible.")


@contextmanager
def stable_schema(dc):
    # La même session conserve BLOCK_DDL pendant l’inventaire et le dump transactionnel.
    client = [*dc, "exec", "-T", "database", "sh", "-ec",
              'test "$MARIADB_DATABASE" = "$1"; export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; '
              'exec mariadb -uroot --skip-reconnect --batch --skip-column-names --unbuffered "$1"', "sh", DATABASE]
    with subprocess.Popen(client, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True) as db:
        try:
            db.stdin.write("SET SESSION lock_wait_timeout=15; BACKUP STAGE START; BACKUP STAGE BLOCK_DDL;\n"
                           "SELECT TABLE_NAME, TABLE_TYPE, COALESCE(ENGINE,'-'), "
                           "COALESCE(DATA_LENGTH,0)+COALESCE(INDEX_LENGTH,0) FROM information_schema.TABLES "
                           "WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME; SELECT 'inventory-end';\n")
            db.stdin.flush()
            tables = []
            size = 0
            for line in db.stdout:
                if line.rstrip() == "inventory-end":
                    break
                row = line.rstrip().split("\t")
                require(len(row) == 4 and TABLE.fullmatch(row[0]) and row[1:3] == ["BASE TABLE", "InnoDB"],
                        "Schéma hors du périmètre InnoDB validé. Sauvegarde suspendue.")
                tables.append(row[0])
                size += int(row[3])
            else:
                raise BackupError("Base inattendue, verrou DDL indisponible ou inventaire interrompu.")
            require(REQUIRED <= set(tables), "Les tables de référence de Genesis sont absentes.")
            yield tables, size
            db.stdin.write("BACKUP STAGE END; SELECT 'released';\n")
            db.stdin.flush()
            require(db.stdout.readline().strip() == "released", "La session de protection du schéma a été perdue.")
        finally:
            # La fermeture de la connexion libère aussi le verrou lors d’un échec.
            db.stdin.close()


def verify_dump(archive, tables):
    command([sys.executable, str(SCRIPTS / "backup-tools.py"), "verify", "--archive", str(archive)],
            "Empreinte SHA-256 ou manifeste invalide.")
    found = set()
    use = False
    # Une ligne INSERT peut contenir un gros BLOB. Lire son préfixe puis la sauter par blocs.
    with gzip.open(archive, "rb") as stream:
        while prefix := stream.readline(4096):
            if prefix.startswith(b"USE "):
                require(prefix.rstrip() == b"USE `genesis_v2`;", "Base du dump inattendue.")
                use = True
            match = re.match(rb"CREATE TABLE `([A-Za-z0-9_]+)` \(", prefix)
            if match:
                found.add(match[1].decode("ascii"))
            while prefix and not prefix.endswith(b"\n"):
                prefix = stream.readline(65536)
    require(use and REQUIRED <= found and found == set(tables), "Le dump ne reproduit pas l’inventaire du schéma.")


def checked_dump(staging, dc, env):
    check_target(dc, env["GENESIS_PROJECT"])
    with stable_schema(dc) as (tables, size):
        # Une écriture ENOSPC reste possible après cette estimation.
        require(shutil.disk_usage(staging).free >= size + 64 * 1024**2, "Espace disque insuffisant avant le dump.")
        command(["bash", str(SCRIPTS / "db-backup.sh"), "--defer-prune"],
                "Échec du dump MariaDB, de la compression ou de la vérification initiale.",
                env=dict(env, BACKUP_DIR=str(staging)))
    archives = list(staging.glob("*.sql.gz"))
    require(len(archives) == 1, "Inventaire des archives temporaires ambigu.")
    archive = archives[0]
    verify_dump(archive, tables)
    return archive, tables


def daily(root, dc, env):
    # Le SQL et son empreinte deviennent visibles ensemble, après comparaison
    # de l’archive tar. Un dump interrompu laisse la dernière copie en place.
    with tempfile.TemporaryDirectory(prefix=".incomplete-", dir=root) as work:
        staging = Path(work)
        archive, _ = checked_dump(staging, dc, env)
        bundle = staging / "nouvelle.tar"
        members = [archive.name, archive.name + ".sha256"]
        command(["tar", "-cf", bundle, "--", *members], "Création de la copie quotidienne impossible.", cwd=staging)
        command(["tar", "-df", bundle, "--", *members], "Copie quotidienne différente du dump vérifié.", cwd=staging)
        with bundle.open("rb") as stream:
            os.fsync(stream.fileno())
        bundle.replace(root / "derniere.tar")
        fd = os.open(root, os.O_DIRECTORY)
        try:
            os.fsync(fd)
        finally:
            os.close(fd)


def create(root, run, dc, env):
    require(re.fullmatch(r"[1-9]\d*-[1-9]\d*", run), "Référence de workflow invalide.")
    with tempfile.TemporaryDirectory(prefix=".incomplete-", dir=root) as work:
        staging = Path(work)
        archive, tables = checked_dump(staging, dc, env)
        project = env["GENESIS_PROJECT"]
        (staging / f".genesis-{project}.lock").unlink()
        (staging / f"status-{project}.json").unlink()
        name = "deploy-" + datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ") + "-" + run
        manifest = {"format": 1, "workflow": "deploy", "project": project, "database": DATABASE,
                    "name": name, "archive": archive.name, "tables": tables}
        (staging / "completed.json").write_text(json.dumps(manifest) + "\n")
        dest = root / name
        require(not os.path.lexists(dest), "Cette sauvegarde existe déjà.")
        staging.rename(dest)
        return name


def verified_copy(path, project):
    marker = path / "completed.json"
    require(not path.is_symlink() and path.is_dir() and not marker.is_symlink()
            and marker.is_file() and marker.stat().st_size <= 1024**2, "Copie automatique non reconnue.")
    data = json.loads(marker.read_text())
    require(data.get("format") == 1 and data.get("workflow") == "deploy" and data.get("name") == path.name
            and data.get("project") == project and data.get("database") == DATABASE, "Provenance de la copie incertaine.")
    filename = data["archive"]
    require(re.fullmatch(r"genesis-" + re.escape(project) + r"-\d{8}T\d{6}Z-[a-zA-Z0-9]{12}\.sql\.gz", filename),
            "Nom d’archive invalide.")
    files = [filename, filename + ".sha256", "completed.json"]
    require({item.name for item in path.iterdir()} == set(files), "Contenu inattendu dans une copie automatique.")
    verify_dump(path / filename, data["tables"])
    return files


def rotate(root, keep, dry_run, project=PROJECT, now=None):
    now = now or datetime.now(timezone.utc)
    copies = []
    for path in root.iterdir():
        match = NAME.fullmatch(path.name)
        if not match:
            continue
        stamp = datetime.strptime(match[1], "%Y%m%dT%H%M%SZ").replace(tzinfo=timezone.utc)
        require(stamp <= now, "Date de sauvegarde future. Rotation suspendue.")
        copies.append((stamp, int(match[2]), int(match[3]), path, verified_copy(path, project)))
    copies.sort(reverse=True)
    if keep is not None:
        require(any(row[3].name == keep for row in copies), "La copie de cette livraison manque à l’inventaire.")
    for stamp, _, _, path, files in copies[2:]:
        if path.name == keep or stamp >= now - timedelta(days=14):
            continue
        print(("Simulation, retirer " if dry_run else "Retrait de ") + path.name)
        if not dry_run:
            for name in files:
                (path / name).unlink()
            path.rmdir()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="action", required=True)
    commands.add_parser("create").add_argument("run")
    commands.add_parser("rotate").add_argument("keep")
    commands.add_parser("daily")
    commands.add_parser("simulate")
    commands.add_parser("preflight")
    commands.add_parser("candidate").add_argument("compose_file", type=Path)
    args = parser.parse_args()
    os.umask(0o077)
    if args.action == "daily":
        # Cron ne reçoit pas les variables du workflow de déploiement.
        os.environ["APP_IMAGE"] = (ROOT / "deployed-image.txt").read_text().strip()
        os.environ["APP_ENV_FILE"] = str(ROOT / ".env.prod")
    env = dict(os.environ, GENESIS_PROJECT=PROJECT, GENESIS_COMPOSE_FILE=str(ROOT / "compose.prod.yaml"),
               GENESIS_ENV_FILE=str(ROOT / ".env.prod"))
    dc = ["docker", "compose", "--project-directory", str(ROOT), "-p", PROJECT, "--env-file",
          env["GENESIS_ENV_FILE"], "-f", env["GENESIS_COMPOSE_FILE"]]
    if args.action == "daily":
        with archive_directory(ROOT, create=True, name="daily-backups") as root:
            daily(root, dc, env)
        print("Sauvegarde quotidienne vérifiée.")
        return
    if args.action == "candidate":
        check_config([*dc[:-1], str(args.compose_file)], PROJECT)
        return
    if args.action == "preflight":
        check_target(dc, PROJECT)
        with stable_schema(dc) as (tables, size):
            location = ROOT / "deploy-backups"
            require(shutil.disk_usage(location if location.is_dir() else ROOT).free >= size + 64 * 1024**2,
                    "Espace disque insuffisant avant le dump.")
            print(f"Cible et verrou vérifiés sur {len(tables)} tables InnoDB. Espace estimé disponible.")
        return
    if args.action == "simulate" and not os.path.lexists(ROOT / "deploy-backups"):
        print("Aucune sauvegarde de livraison dans le dossier dédié.")
        return
    with archive_directory(ROOT, args.action == "create") as root:
        if args.action == "create":
            print(create(root, args.run, dc, env))
        else:
            rotate(root, getattr(args, "keep", None), args.action == "simulate")


if __name__ == "__main__":
    try:
        main()
    except (OSError, EOFError, ValueError, KeyError, TypeError) as error:
        # Les erreurs de parsing peuvent contenir des extraits de configuration ou du SQL.
        message = str(error) if isinstance(error, BackupError) else "Inventaire, stockage ou connexion indisponible."
        print("Sauvegarde de livraison : " + message, file=sys.stderr)
        sys.exit(1)
