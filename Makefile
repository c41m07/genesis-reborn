.DEFAULT_GOAL := help
DC = docker compose --env-file .env.local
EXEC = $(DC) exec -T --user $(shell id -u):$(shell id -g) app
.PHONY: help configure doctor validate build start stop down status logs shell console install install-php migrate import seed-demo test test-php test-python lint lint-schema lint-static assets watch verify-install test-browser test-http-load backup restore ops-check backup-status test-backup empires-warn empires-preview empires-convert occupations-resume
help: ## Afficher les commandes
	@awk 'BEGIN {FS = ":.*## "} /^[a-z-]+:.*## / {printf "%-16s %s\n", $$1, $$2}' $(MAKEFILE_LIST)
configure: ## Générer les secrets locaux sans écraser l'existant
	python3 scripts/configure.py
doctor: ## Vérifier Docker et les réseaux partagés
	docker compose version
	docker network inspect traefik_network mail_network --format '{{.Name}}'
validate: ## Valider Compose local et le modèle de production sans afficher les secrets
	$(DC) config --quiet
	APP_ENV_FILE=.env.prod.example docker compose --env-file .env.prod.example -f compose.prod.yaml config --quiet
build: ## Construire PHP Apache
	$(DC) build
start: doctor ## Démarrer sans migration ni import
	$(DC) up -d --wait
stop: ## Arrêter ce projet, conserver les données
	$(DC) --profile test stop
down: ## Retirer les conteneurs du projet, conserver les volumes
	$(DC) --profile test down
status: ## État du projet
	$(DC) ps
logs: ## Suivre les journaux
	$(DC) logs --tail=50 -f
shell: ## Shell PHP
	$(DC) exec --user $(shell id -u):$(shell id -g) app bash
console: ## Console Symfony, ex. make console CMD=about
	$(EXEC) php bin/console $(CMD)
install: install-php ## Installer les dépendances PHP et frontend verrouillées
	cd app && npm ci
install-php: ## Installer les dépendances PHP verrouillées
	$(DC) run --rm --no-deps --user $(shell id -u):$(shell id -g) app composer install --no-interaction
assets: ## Compiler les assets Encore
	cd app && npm run build
watch: ## Recompiler les assets à chaque modification (actualiser le navigateur)
	cd app && npm run watch
migrate: ## Appliquer les migrations sur la nouvelle base
	$(EXEC) php bin/console doctrine:migrations:migrate --no-interaction
import: ## Importer les cartes et univers de référence
	$(EXEC) php bin/console app:universe:import
seed-demo: ## Créer le compte de démonstration local
	$(EXEC) php bin/console app:seed-demo
test: test-php test-python ## Tests unitaires, HTTP et MariaDB isolée en mémoire
test-php: ## Exécuter PHPUnit (PHP_TEST_PATH facultatif)
	$(DC) --profile test up -d --wait database-test
	$(DC) exec -T --user root app chown -R $(shell id -u):$(shell id -g) var/cache
	$(EXEC) php -d memory_limit=512M bin/phpunit $(PHP_TEST_PATH)
test-python: ## Vérifier les sauvegardes et la supervision hôte
	python3 -m unittest discover -s app/tests/scripts -p "test_backup*.py"
	python3 -m unittest discover -s app/tests/scripts -p "test_host_monitor.py"
lint-static: ## Vérifier PHP, Twig, YAML et conteneur sans contrôler le schéma SQL
	$(EXEC) sh -c 'find src tests migrations -name "*.php" -print0 | xargs -0 php -l >/dev/null'
	$(EXEC) php bin/console lint:yaml config
	$(EXEC) php bin/console lint:twig templates
	$(EXEC) php bin/console lint:container
lint: lint-static lint-schema ## Vérifier PHP, Twig, YAML, conteneur et schéma
lint-schema: ## Vérifier le schéma Doctrine
	$(EXEC) php bin/console doctrine:schema:validate

test-http-load: ## Mesurer la charge isolée (LOAD_ARGS facultatif)
	python3 scripts/test_http_load.py $(LOAD_ARGS)
test-browser: ## Vérifier les parcours navigateur dans une base MariaDB éphémère isolée
	bash scripts/test-browser-isolated.sh $(BROWSER_ARGS)
verify-install: ## Vérifier une installation vierge isolée et la persistance après redémarrage
	bash scripts/verify-install.sh
backup: ## Sauvegarder la base active en archive gzip avec checksum
	bash scripts/db-backup.sh
restore: ## Restaurer BACKUP_FILE après confirmation RESTORE_CONFIRM=<projet Compose>
	bash scripts/db-restore.sh

ops-check: ## Contrôler les alertes depuis l’hôte (simulation ; OPS_ARGS=--send pour envoyer si activé)
	bash scripts/operations-check.sh $(OPS_ARGS)

empires-warn: ## Prévisualiser les avertissements d’inactivité J14/J27 sans envoi
	$(EXEC) php bin/console app:empires:warn-inactive $(WARN_ARGS)

empires-preview: ## Prévisualiser les empires à J30 et les opérations à traiter, sans écriture
	$(EXEC) php bin/console app:empires:preview-forgotten $(PREVIEW_ARGS)

empires-convert: ## Prévisualiser les conversions J30 ; CONVERT_ARGS=--apply pour appliquer si activées
	$(EXEC) php bin/console app:empires:convert-forgotten $(CONVERT_ARGS)

occupations-resume: ## Prévisualiser les contrôles à reprendre ; RESUME_ARGS=--apply pour reprogrammer si activé
	$(EXEC) php bin/console app:occupations:resume $(RESUME_ARGS)

backup-status: ## Détecter échec ou succès de sauvegarde vieux de plus de 36 heures
	python3 scripts/backup-tools.py check
test-backup: ## Vérifier sauvegarde et restauration sur deux instances jetables isolées
	python3 scripts/test-backup-restore.py
