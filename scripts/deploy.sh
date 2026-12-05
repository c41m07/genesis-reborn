#!/usr/bin/env bash
set -euo pipefail
cd /opt/docker-compose/genesis-reborn
exec 9>.deploy.lock
flock -n 9 || { echo 'Un déploiement est déjà en cours.' >&2; exit 1; }
image=${1:?Une image GHCR avec digest est requise}
[[ "$image" =~ ^ghcr\.io/[a-z0-9._/-]+@sha256:[a-f0-9]{64}$ ]]
export APP_IMAGE="$image"
dc=(docker compose --profile maintenance --env-file .env.prod -f compose.prod.yaml)
"${dc[@]}" config --quiet
domain=$("${dc[@]}" config --environment | sed -n 's/^APP_DOMAIN=//p')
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

"${dc[@]}" pull
"${dc[@]}" up -d --wait database rabbitmq mercure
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
"${dc[@]}" run --rm --no-deps --user www-data app php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" up -d --wait --wait-timeout 180 worker simulation-worker relay notifier
"${dc[@]}" up -d --wait --wait-timeout 180 app
"${dc[@]}" stop maintenance
wait_for_public_state game
"${dc[@]}" ps
printf '%s\n' "$image" > deployed-image.txt
echo 'Site ON : services redémarrés et contrôles Docker et HTTPS réussis.'
