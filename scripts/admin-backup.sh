#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/.."
: "${GENESIS_PROJECT:?Précisez le projet Compose à sauvegarder.}"
: "${GENESIS_COMPOSE_FILE:?Précisez le fichier Compose.}"
: "${GENESIS_ENV_FILE:?Précisez le fichier environnement.}"
: "${BACKUP_DIR:?Précisez le dossier privé des archives.}"
[[ "$GENESIS_PROJECT" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || exit 2
umask 077
mkdir -p -- "$BACKUP_DIR"
# Un seul lecteur de la demande, y compris si deux passages du planificateur se chevauchent.
exec 9>"$BACKUP_DIR/.panel-$GENESIS_PROJECT.lock"
flock -n 9 || exit 0
panel=(docker compose -p "$GENESIS_PROJECT" --env-file "$GENESIS_ENV_FILE" -f "$GENESIS_COMPOSE_FILE" exec -T --user www-data app php bin/console app:backup:panel)
ticket="$("${panel[@]}" poll)"
[[ "$ticket" != idle ]] || exit 0
[[ "$ticket" =~ ^[a-f0-9]{32}$ ]] || exit 2
if bash scripts/db-backup.sh; then
    "${panel[@]}" ok "$ticket"
else
    "${panel[@]}" failed "$ticket"
    exit 1
fi
