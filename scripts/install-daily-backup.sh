#!/usr/bin/env bash
# Appelé par deploy.sh sous .deploy.lock, une fois le jeu revenu en ligne.
set -Eeuo pipefail
export LC_ALL=C
umask 077
cd /opt/docker-compose/genesis-reborn

temp=$(mktemp -d)
trap 'rm -rf -- "$temp"' EXIT
if ! crontab -l > "$temp/avant" 2> "$temp/erreur"; then
    if ! grep -Fxq "no crontab for $(id -un)" "$temp/erreur"; then
        echo 'Impossible de lire la crontab du compte de déploiement.' >&2
        exit 1
    fi
    : > "$temp/avant"
fi
# Éviter deux passages si l'ancien minuteur est installé et persistant.
marker=' # genesis-reborn-daily-backup$'
if systemctl is-active --quiet genesis-sauvegarde-quotidienne.timer &&
   systemctl is-enabled --quiet genesis-sauvegarde-quotidienne.timer; then
    if grep -q "$marker" "$temp/avant"; then
        sed "/$marker/d" "$temp/avant" > "$temp/apres"
        crontab "$temp/apres"
    fi
    echo 'Le minuteur quotidien systemd est déjà actif.'
    exit 0
fi
systemctl is-active --quiet cron.service || { echo 'Le service cron de Debian est inactif.' >&2; exit 1; }

# Le filtre UTC est évalué par cron, même si le fuseau du VPS change.
entry='* * * * * [ "$(/usr/bin/date -u +\%H:\%M)" = 01:00 ] && cd /opt/docker-compose/genesis-reborn && umask 077 && /usr/bin/flock -w 3600 .deploy.lock /usr/bin/python3 deploy-tools/scripts/deploy-backup.py daily > daily-backups/derniere-execution.log 2>&1 # genesis-reborn-daily-backup'
if [[ ! -s daily-backups/derniere.tar ]]; then
    python3 deploy-tools/scripts/deploy-backup.py daily
fi
if ! grep -Fxq "$entry" "$temp/avant" || [[ $(grep -c "$marker" "$temp/avant") != 1 ]]; then
    # Ne remplacer que notre entrée, conserver les variables et autres tâches.
    sed "/$marker/d" "$temp/avant" > "$temp/apres"
    printf '\n%s\n' "$entry" >> "$temp/apres"
    crontab "$temp/apres"
fi
crontab -l | grep -Fx "$entry" > /dev/null
echo 'Sauvegarde quotidienne programmée à 01 h 00 UTC.'
