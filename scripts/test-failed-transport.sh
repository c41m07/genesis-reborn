#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
project="genesis-failed-lab-$(date +%s)-$$"
compose=(docker compose --project-name "$project" -f compose.failed-lab.yaml)
trap '"${compose[@]}" down --volumes --remove-orphans' EXIT
"${compose[@]}" up -d --wait database rabbitmq
"${compose[@]}" run --rm --no-deps app sh -ec '
    php bin/console doctrine:migrations:migrate -n
    php bin/console doctrine:schema:validate
    php tests/operations/failed-broker.php
'
