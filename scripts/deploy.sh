#!/usr/bin/env bash
set -euo pipefail
cd /opt/docker-compose/genesis-reborn
exec 9>.deploy.lock
flock -n 9 || { echo 'Un déploiement est déjà en cours.' >&2; exit 1; }
image=${1:?Une image GHCR avec digest est requise}
[[ "$image" =~ ^ghcr\.io/[a-z0-9._/-]+@sha256:[a-f0-9]{64}$ ]]
export APP_IMAGE="$image"
dc=(docker compose --env-file .env.prod -f compose.prod.yaml)
"${dc[@]}" config --quiet
"${dc[@]}" pull
"${dc[@]}" up -d --wait database rabbitmq mercure
echo 'Site OFF : début de la maintenance.'
"${dc[@]}" stop app

# Si le redémarrage partiel échoue, ne pas laisser le HTTP servir une version dégradée.
ensure_site_stays_off() {
    local status=$?
    if (( status != 0 )); then
        echo 'Déploiement interrompu : le site reste en maintenance.' >&2
        "${dc[@]}" stop app || echo 'Impossible de confirmer l’arrêt du site ; vérifier le VPS.' >&2
    fi
}
trap ensure_site_stays_off EXIT

"${dc[@]}" stop worker simulation-worker relay notifier
"${dc[@]}" run --rm --no-deps --user www-data app php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" up -d --wait --wait-timeout 180 worker simulation-worker relay notifier
"${dc[@]}" up -d --wait --wait-timeout 180 app
"${dc[@]}" ps
printf '%s\n' "$image" > deployed-image.txt
trap - EXIT
echo 'Site ON : services redémarrés et contrôles Docker réussis.'
