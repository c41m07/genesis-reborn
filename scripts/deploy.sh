#!/usr/bin/env bash
set -euo pipefail
bundle=$(cd -- "$(dirname -- "$0")" && pwd -P)
cd /opt/docker-compose/genesis-reborn
exec 9>.deploy.lock
flock -n 9 || { echo 'Un déploiement est déjà en cours.' >&2; exit 1; }
image=${1:?Une image GHCR avec digest est requise}
[[ "$image" =~ ^ghcr\.io/[a-z0-9._/-]+@sha256:[a-f0-9]{64}$ ]]
run=${2:?Identifiant et tentative GitHub requis}
[[ "$run" =~ ^[1-9][0-9]*-[1-9][0-9]*$ ]]
revision=${3:?Commit Alpha requis}
[[ "$revision" =~ ^[a-f0-9]{40}$ ]]
export APP_IMAGE="$image"
tools="$bundle/deploy-tools/scripts"
candidate=(docker compose --project-directory "$PWD" -p genesis_reborn_prod --profile maintenance --env-file .env.prod -f "$bundle/compose.prod.yaml")

dc=(docker compose -p genesis_reborn_prod --profile maintenance --env-file .env.prod -f compose.prod.yaml)
"${candidate[@]}" config --quiet
domain=$("${candidate[@]}" config --environment | sed -n 's/^APP_DOMAIN=//p')
[[ "$domain" =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ ]]
public_url="https://$domain"
probe_dir=$(mktemp -d)
maintenance_window=0

finish_deploy() {
    local status=$?
    rm -rf -- "$probe_dir"
    if (( status != 0 && maintenance_window == 1 )); then
        echo 'Déploiement interrompu : conserver la page de maintenance.' >&2
        "${dc[@]}" up -d --no-deps --wait --wait-timeout 45 maintenance ||
            echo 'Impossible de confirmer la page de maintenance ; vérifier le VPS.' >&2
        "${dc[@]}" stop app ||
            echo 'Impossible de confirmer l’arrêt du site ; vérifier le VPS.' >&2
    fi
}
trap finish_deploy EXIT

wait_for_public_state() {
    local expected=$1 status
    for attempt in {1..20}; do
        if status=$(curl --silent --show-error --max-time 4 --header 'Cache-Control: no-cache' \
            --dump-header "$probe_dir/headers" --output "$probe_dir/body" --write-out '%{http_code}' \
            "$public_url/health"); then
            if [[ "$expected" == maintenance && "$status" == 503 ]] &&
                grep -qi '^X-Genesis-Maintenance: active' "$probe_dir/headers" &&
                grep -q '<title>Maintenance en cours | Genesis Reborn</title>' "$probe_dir/body"; then
                return 0
            fi
            if [[ "$expected" == game && "$status" == 200 && $(cat "$probe_dir/body") == ok ]]; then
                return 0
            fi
        fi
        sleep 2
    done
    echo "La vérification HTTPS a échoué (état attendu : $expected)." >&2
    return 1
}

"${candidate[@]}" pull
expected_id=$(docker image inspect "$image" --format '{{.Id}}')
[[ "$expected_id" =~ ^sha256:[a-f0-9]{64}$ ]]
if [[ $(docker image inspect "$image" --format '{{index .Config.Labels "org.opencontainers.image.revision"}}') != "$revision" ]]; then
    echo 'Le commit inscrit dans l’image ne correspond pas au candidat Alpha.' >&2
    exit 1
fi
# Sauvegarder avec le Compose installé, avant de remplacer les fichiers ou d’arrêter le jeu.
python3 "$tools/deploy-backup.py" candidate "$bundle/compose.prod.yaml"
backup=$(python3 "$tools/deploy-backup.py" create "$run")
echo "Sauvegarde validée pour la livraison $run : deploy-backups/$backup"

if [[ "$bundle" != "$PWD" ]]; then
    install -d deploy-tools/scripts maintenance
    install -m 755 "$bundle/deploy.sh" deploy.sh
    install -m 644 "$bundle/compose.prod.yaml" compose.prod.yaml
    install -m 644 "$bundle/maintenance/"{Caddyfile,index.html} maintenance/
    install -m 700 "$tools/"{db-backup.sh,deploy-backup.py,backup-tools.py,db-restore.sh,install-daily-backup.sh,host_monitor.py,operations-check.sh} deploy-tools/scripts/
fi
# Si Traefik ne publie pas la nouvelle page, ne pas couper le jeu.
previous_maintenance=$("${dc[@]}" ps --status running -q maintenance)
if ! "${dc[@]}" up -d --no-deps --wait --wait-timeout 45 maintenance ||
    ! wait_for_public_state maintenance; then
    if [[ -z "$previous_maintenance" ]]; then
        "${dc[@]}" stop maintenance || true
    fi
    exit 1
fi

maintenance_window=1
echo 'Site OFF : page de maintenance vérifiée en HTTPS.'
"${dc[@]}" stop app
"${dc[@]}" stop worker simulation-worker relay notifier
"${dc[@]}" up -d --wait database rabbitmq mercure
"${dc[@]}" run --rm --no-deps --user www-data app php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" up -d --wait --wait-timeout 180 worker simulation-worker relay notifier
"${dc[@]}" up -d --wait --wait-timeout 180 app
for service in app worker simulation-worker relay notifier; do
    id=$("${dc[@]}" ps --status running -q "$service")
    if [[ ! "$id" =~ ^[a-f0-9]{12,64}$ || $(docker inspect --format '{{.Image}}' "$id") != "$expected_id" ]]; then
        echo "Image en service inattendue pour $service." >&2
        exit 1
    fi
done
"${dc[@]}" stop maintenance
wait_for_public_state game
maintenance_window=0
"${dc[@]}" ps
printf '%s\n' "$image" > deployed-image.txt
echo 'Site ON : services redémarrés et contrôles Docker et HTTPS réussis.'
if ! python3 "$tools/deploy-backup.py" rotate "$backup"; then
    echo '::error::Site en ligne et déploiement terminé. La rotation des sauvegardes a échoué.' >&2
    exit 5
fi
# Le premier dump quotidien utilise le verrou déjà pris par cette livraison.
if ! bash deploy-tools/scripts/install-daily-backup.sh; then
    echo '::error::Site en ligne. Installation de la sauvegarde quotidienne non confirmée.' >&2
    exit 6
fi
