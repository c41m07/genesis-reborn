# Sauvegardes et restauration isolée

## Instantanés publics des rapports

Le volume Compose de production `shared_reports` conserve les fiches explicitement partagées dans `/app/var/rapports-partages/prod`. Pour maintenir les liens lors d’une restauration, sauvegarder ce volume séparément du dump SQL et préserver les noms de fichier ainsi que les droits de l’utilisateur web. La clé secrète de l’application permet de retrouver le même lien depuis la fiche privée. Les instantanés de test résident dans un répertoire distinct.

## Périmètre et état vérifié

Les scripts sauvegardent la base MariaDB de l’application : comptes, mots de passe hachés, appartenances aux univers, ressources, niveaux, flottes, files et données sociales, y compris les images jointes aux messages. Ils ne sauvegardent ni les fichiers de configuration privée, ni les images applicatives, ni les volumes RabbitMQ/Mercure. Conserver séparément la version du code ou le digest d’image et les secrets nécessaires, hors du dépôt.

Une restauration a été réellement exécutée sur une nouvelle instance locale isolée : 38 tables comparées intégralement par empreinte des lignes, source inchangée, compte vérifié et mot de passe contrôlé, ressources, bâtiments, recherche, vaisseaux, file en cours et outbox identiques. Ce résultat valide les données de ce scénario, pas un PRA complet de l’Alpha ni une reprise de tous les traitements asynchrones.

## Prérequis et configuration

Exécuter depuis Debian/WSL ou un hôte Linux avec Bash, Python 3 (bibliothèque standard), Docker Compose, gzip, sha256sum, mktemp et flock. Les identifiants de base restent dans le fichier d’environnement privé du déploiement ; les scripts utilisent les variables du conteneur database sans inscrire de secret dans le dépôt. Aucun fournisseur de stockage distant ni emplacement serveur n’est supposé.

| Variable de l’environnement du job hôte | Défaut | Rôle |
|---|---|---|
| `GENESIS_PROJECT` | `genesis_reborn_v2` | Projet Compose ciblé ; le préciser pour un autre environnement. |
| `GENESIS_COMPOSE_FILE` | `compose.yaml` | Configuration du projet sauvegardé/restauré. |
| `GENESIS_ENV_FILE` | `.env.local` | Fichier utilisé par Compose, sans être sourcé par le shell. |
| `BACKUP_DIR` | `var/backups` dans le dépôt | Dossier privé dédié aux archives ; éventuellement un stockage monté. |
| `BACKUP_RETENTION_DAYS` | `14` | Conservation de 14 périodes de 24 heures, configurable. |
| `BACKUP_MAX_AGE_SECONDS` | `129600` | Ancienneté maximale du dernier succès : 36 heures. |
| `BACKUP_MAX_RUN_SECONDS` | `3600` | Détecter un job resté en cours au-delà d’une heure, sans le tuer. |

Ces paramètres de job doivent être exportés par le planificateur ou fournis à la commande. Les ajouter dans le fichier env_file de Compose ne les exporte pas automatiquement dans le shell hôte. Les changements de seuil de conservation n’affectent aucune règle de jeu.

## Créer et conserver une sauvegarde

`make backup` lance le script réel de sauvegarde. Choisir explicitement les paramètres du projet avant de le lancer sur un environnement hébergé. Le dump utilise `--single-transaction`, les routines, événements et déclencheurs. Coordonner les migrations et autres changements de schéma avec l’opérateur ; ne pas en lancer pendant le dump. L’import contient un remplacement de la base nommée, donc il est destructif pour la cible de restauration.

Le dossier est privé (0700), les archives et manifestes sont en 0600. Un verrou empêche deux sauvegardes simultanées du même projet dans ce dossier. Le nom associe date UTC et suffixe aléatoire ; deux exécutions la même seconde ne s’écrasent plus. Le gzip temporaire est vérifié avant publication. Le manifeste SHA-256 doit désigner exactement le fichier choisi et son contenu ; il ne peut plus valider un autre fichier à la place.

La rétention s’exécute uniquement après création et vérification d’une nouvelle archive. Elle retire les paires archive/manifeste validées du seul projet, directement dans le dossier configuré, dont la date de modification dépasse le délai. Elle conserve toujours la nouvelle archive, même si sa date paraît ancienne. Les fichiers étrangers et liens symboliques ne sont pas supprimés. Une ancienne archive au checksum invalide interrompt la rétention avant ses suppressions et rend le job en échec ; elle n’est pas effacée pour masquer l’incident. Les fichiers incomplets restent à examiner manuellement.

Le statut JSON privé `status-<projet>.json` conserve dernière tentative, dernier succès et nom de la dernière archive. Une panne ne fait pas disparaître le dernier succès. Les erreurs sont remontées par le code de sortie et les journaux ; les fichiers temporaires de la tentative sont nettoyés.

## Demandes du tableau de bord

Un administrateur ouvre **Admin → Sauvegardes**. Une demande acceptée crée une entrée dans le journal avec son auteur. Le serveur réalise le dump avec le même script, les mêmes contrôles et la même rétention que `make backup`. La page affiche le résultat des demandes du panneau et la date de leur dernier succès. Les sauvegardes périodiques autonomes restent suivies par `make backup-status`.

Pour activer le bouton sur une instance, l’exploitant installe un passage par minute de `bash scripts/admin-backup.sh` sur l’hôte Docker, depuis le dépôt déployé. Fournir explicitement les quatre variables du job. Utiliser le même dossier privé pour tous les passages de ce projet et pour les archives à conserver ensemble. Exemple à adapter dans la crontab de l’exploitant avec sortie vers son journal privé :

```cron
* * * * * cd /chemin/du/projet && GENESIS_PROJECT=genesis_reborn_prod GENESIS_COMPOSE_FILE=compose.prod.yaml GENESIS_ENV_FILE=.env.prod BACKUP_DIR=/chemin/prive/sauvegardes bash scripts/admin-backup.sh >> /chemin/prive/sauvegardes.log 2>&1
```

Le premier passage rend la demande disponible. Chaque passage relève au plus une demande. Le verrou hôte reste pris jusqu’au résultat de l’archive. Une même demande est consommée une fois. Le service web enregistre uniquement la demande et lit un petit état dans le volume privé `operations_state`. Les archives et les accès Docker restent sur l’hôte.

Après trois minutes sans relevé, l’interface suspend les nouvelles demandes. À la reprise, une demande restée en attente pendant l’interruption expire. Une tentative démarrée dont le résultat a été perdu est signalée comme inconnue. Vérifier les archives avec `make backup-status` avant de redemander une sauvegarde. Pour désactiver la fonction, retirer le passage du planificateur et laisser finir la tentative en cours.

Le panneau affiche la réussite après vérification de l’archive par le script. Les médias sur disque et le broker ont leur propre procédure. Toute restauration suit la procédure isolée ci-dessous. Planification non vérifiable depuis le dépôt.

## Sauvegarde quotidienne sur le VPS

À la première livraison qui contient cette fonction, le déploiement crée une copie de la base MariaDB dès que le jeu est revenu en ligne, puis inscrit une tâche dans la crontab du compte de déploiement. Elle se déclenche à **01 h 00 UTC** si le VPS et le service Debian `cron` tournent. Le compte doit pouvoir utiliser `crontab` et Docker. Si l’installation échoue, le workflow le signale et le site reste en ligne. Les livraisons suivantes conservent une seule tâche. Si l’ancien minuteur `genesis-sauvegarde-quotidienne.timer` est déjà actif et activé au démarrage, il continue d’assurer la sauvegarde.

La tâche partage le verrou des déploiements et attend jusqu’à une heure si une livraison est en cours. Elle contrôle la base ciblée, l’inventaire des tables, la compression et l’empreinte SHA-256, puis compare le fichier tar au dump vérifié. Elle remplace ensuite `daily-backups/derniere.tar` en une seule opération. En cas d’échec avant ce remplacement, la copie précédente reste disponible. Les archives de pré-déploiement conservent leur propre rotation. La copie quotidienne couvre les données SQL et reste sur le VPS.

Après la livraison, utiliser le compte de déploiement pour vérifier l’installation. Après le premier passage de 01 h UTC, le journal indique le résultat et la date du fichier confirme le renouvellement (planification non vérifiable depuis le dépôt).

```bash
cd /opt/docker-compose/genesis-reborn || exit 1
crontab -l | grep -F genesis-reborn-daily-backup
TZ=UTC stat -c '%y %n' daily-backups/derniere.tar
cat daily-backups/derniere-execution.log
```

Pour tester la restauration, extraire le dump et son manifeste dans un répertoire privé, puis suivre la procédure sur instance isolée ci-dessous.

```bash
cd /opt/docker-compose/genesis-reborn || exit 1
destination=$(mktemp -d)
tar -xf daily-backups/derniere.tar -C "$destination"
(cd "$destination" && sha256sum --check -- *.sha256)
```

## Suivi des sauvegardes produites par make backup

`BACKUP_DIR=... GENESIS_PROJECT=... make backup-status` contrôle le statut et, pour un succès récent, la présence et le checksum de l’archive. L’outil Python renvoie 0 pour un succès récent vérifié, 1 pour un échec/ancienneté excessive/job trop long, 2 si les données sont inconnues ou invalides, et 3 pour un job normalement en cours. Make traduit les retours non nuls en son propre code d’erreur : consulter aussi le relevé JSON.

Pour réutiliser les [alertes par courriel](EXPLOITATION.md), fournir `BACKUP_DIR` et `GENESIS_PROJECT` au job hôte `operations-check.sh`, avec les limites ci-dessus si nécessaire. Un échec ou un succès trop ancien devient une alerte de sauvegarde, un état invalide reste inconnu avec alerte de diagnostic. Un job normalement en cours ne déclenche ni alerte ni rétablissement prématuré ; l’incident précédent est conservé jusqu’à un succès vérifié. Les règles existantes de rappels horaires, rétablissement, simulation et activation privée restent applicables.

## Restaurer uniquement sur une instance séparée pour vérifier

1. Utiliser le même code ou une version explicitement compatible avec les migrations du dump. Créer un projet Compose neuf, un réseau et une base distincts, sans port public. Ne pas réutiliser un projet de production ni ses volumes.
2. Ne lancer que database, avec `event_scheduler=OFF`. Garder app et les consommateurs arrêtés. Si une commande PHP ponctuelle est nécessaire, forcer `MAILER_DSN=null://null` et `OPS_ALERT_ENABLED=0`, sans démarrer les dépendances ni un job d’alertes.
3. Vérifier provenance et âge de l’archive ; conserver son manifeste à côté. Fournir `BACKUP_FILE`, `RESTORE_CONFIRM` égal au projet neuf, `GENESIS_PROJECT`, `GENESIS_COMPOSE_FILE` et `GENESIS_ENV_FILE` puis lancer `bash scripts/db-restore.sh`. Le script vérifie gzip et SHA-256 avant le moindre import. Ne jamais faire cette vérification sur la production.
4. Comparer les comptes, hachages de mots de passe et statut de vérification, les appartenances, stocks et progression. Vérifier le schéma, les contraintes et le planificateur toujours désactivé. Préserver le diagnostic et ne pas démarrer les consommateurs avant analyse des événements en cours.

`make test-backup` automatise ce scénario sur deux projets générés uniquement par le test, avec préfixes stricts et bases en tmpfs. Il applique les migrations sur la source neuve, crée des données de référence, appelle les vrais scripts, restaure sur la cible neuve et compare les lignes des 38 tables présentes lors de l’essai. Il vérifie notamment le compte et son mot de passe, métal 12 345,5, bâtiment niveau 3, recherche niveau 2, sept vaisseaux et une opération en attente. Seule database reste active pendant les comparaisons ; aucun consommateur ni mail réel. Le test nettoie uniquement ses deux projets et signale un échec de nettoyage. Les images déjà préparées sont requises : aucun téléchargement automatique d’image n’est demandé par ce test.

Les 13 tests Python des scripts sont inclus dans `make test` ; le test de restauration est également ajouté au lot PHP de la CI. Les contrôles locaux ne constituent pas une validation GitHub ni de l’Alpha.

## Limites de reprise

Une base restaurée peut contenir des opérations dont le message a déjà quitté l’outbox pour RabbitMQ. Le dump SQL ne restaure pas les messages du broker. La comparaison de données ne prouve donc pas la poursuite automatique de ces opérations. Le runbook historique affirmait une reconstruction possible sans en fournir une commande générale vérifiée ; ne pas déduire que cette reconstruction est livrée. Prévoir une analyse et une réconciliation contrôlées, avec tests de doublons, avant une reprise complète après perte du transport. Le chantier G doit examiner cette reprise ; aucune opération de ce type n’a été exécutée sur l’Alpha.

### Recette : reprise avec un RabbitMQ vierge

Objectif : distinguer les publications encore récupérables depuis MariaDB de
celles déjà sorties de l'outbox. Cette recette complète `make test-backup`, qui
vérifie les données sans consommateur.

1. Sur la même révision, utiliser deux projets Compose neufs, séquentiels si
   le créneau l'exige : aucun port publié ni réseau partagé, base tmpfs,
   planificateur SQL désactivé, SMTP nul et alertes désactivées. Utiliser les
   vrais scripts ci-dessus avec un dossier d'archives privé. Le projet cible
   dispose d'un broker neuf ; son volume ne vient pas du dump. Vérifier la
   sélection du transport AMQP : l'environnement Symfony `test` utilise en
   revanche un transport en mémoire.
2. Préparer le relevé quotidien du classement sur la source avant toute
   commande de la recette, avec une participation fictive. Rester dans le
   même jour civil Europe/Paris jusqu'à la fin : un nouveau relevé peut
   synchroniser les files avant même le worker et fausser la comparaison.
   Créer deux constructions fictives A et B sur deux participations
   distinctes, pour que le règlement d'une file ne termine pas aussi
   l'autre. Sur la source, commencer par B : après son échéance, lancer
   une passe `app:outbox:relay --kind=events`, sans worker. Observer une
   publication dans la file AMQP source, puis vérifier en SQL la disparition
   de l'outbox B sans clôture ni crédit. Créer ensuite A et vérifier que la
   commande et sa ligne d'outbox restent en SQL, sans nouvelle passe avant
   le dump. Utiliser des quantités connues et un scénario sans autres
   opérations. Noter les échéances en UTC.
3. Restaurer le dump et vérifier son manifeste. Sur la cible, avant tout
   relais, worker ou écran qui synchronise les files, vérifier par lecture
   SQL que A et B sont dues et non créditées, que seule A a une ligne
   d'outbox et qu'AMQP est vide après création des files. Les deux échéances
   doivent être atteintes avant la passe de validation.
4. Lancer une passe `app:outbox:relay --kind=events`, puis
   `messenger:consume async` avec limites de durée et de messages. Vérifier
   la clôture d'A, son crédit exact et la disparition de sa ligne SQL ;
   B reste due, non créditée et sans publication recréée. Répéter les passes
   bornées sur la cible vide : aucun crédit supplémentaire pour A, aucun
   changement pour B. Une absence en SQL seule ne prouve pas l'envoi de B :
   c'est l'observation du broker source qui établit la publication dans
   cette recette.
5. Consigner le SHA, le transport sélectionné, les échéances UTC, les
   quantités et les comptes de messages, sans afficher de jeton ni de
   configuration privée. Supprimer uniquement les ressources et fichiers
   créés par la recette et vérifier leur absence.

Le scénario est limité aux commandes de construction. Elle ne définit aucune
réémission pour B, ne remplace pas les réconciliations déjà présentes et
n'autorise aucune reconstruction globale.

#### Résultat observé le 24 novembre 2026

Recette exécutée sur le code `678eb22b6310528696158780ef2dbc672c8d9a0a`
avec MariaDB et AMQP réels, dans deux projets jetables séquentiels. Les
deux commandes de bâtiment proviennent du service métier natif ; elles
ne concernent aucun compte réel. A et B visaient chacune le passage de la
mine de métal du niveau 0 au niveau 1.

| Point de contrôle | File AMQP | A | B |
| --- | --- | --- | --- |
| Source avant sauvegarde | 1 tâche prête (B) | Échue, outbox présente, niv. 0 | Échue, outbox retirée, niv. 0 |
| Cible avant les processus de jeu | Vide | Échue, outbox présente, niv. 0 | Échue, outbox absente, niv. 0 |
| Cible après relais, worker et seconde passe vide | Vide | Clôturée, outbox absente, niv. 1 | Échue, outbox absente, niv. 0 |

Un premier passage avec un classement encore à calculer a effectivement
terminé B avant le démarrage du worker. La preuve du tableau isole les
deux voies en réalisant d'abord le classement quotidien par le relais
normal, sans le désactiver. Les deux projets, leurs volumes/réseaux et le
dump privé de la recette ont été supprimés. Cette recette ne démontre
ni une restauration de production ni une reprise automatique des tâches
déjà sorties de l'outbox.

## Images des guildes

Les archives SQL ne contiennent pas les logos et bannières. Sauvegarder séparément le volume logique Compose `guild_media`, en conservant les noms des fichiers, en même temps que la base contenant leurs références dans `guild_profile`. Une sauvegarde de la base seule ne permet pas de restaurer les images.

Toute restauration doit coordonner ces deux sauvegardes et rétablir les droits du dossier privé pour l’utilisateur web de l’image déployée. Ne pas supprimer le volume lors d’une mise à jour. Aucune sauvegarde ou restauration de production n’est revendiquée par l’ajout de cette documentation. Les tests de persistance utilisent uniquement leurs propres volumes jetables.

## Sauvegarde avant déploiement

Le workflow transfère ses outils avec la version candidate. Le script prend le verrou de déploiement du VPS, vérifie les configurations Compose candidate et installée, le conteneur applicatif et la base du service `database` de `genesis_reborn_prod`. Une connexion MariaDB conserve `BACKUP STAGE BLOCK_DDL` pendant l’inventaire et le dump transactionnel. Les écritures ordinaires InnoDB restent possibles. Un moteur non pris en charge, une vue, un verrou indisponible ou perdu, une identité de base inattendue ou un espace estimé insuffisant interrompent la livraison avant la maintenance. Le point de reprise est celui du dump à chaud. Les écritures acceptées entre ce point et la maintenance peuvent manquer lors d’une restauration.

Dans `/opt/docker-compose/genesis-reborn/deploy-backups/` (0700), chercher le dossier `deploy-<UTC>-<run_id>-<tentative>` indiqué dans le journal de livraison. Chaque dossier terminé contient le SQL compressé, son manifeste SHA-256 et `completed.json`. Le script de sauvegarde existant vérifie le succès du dump et de la compression. Le workflow relit gzip, compare l’empreinte et les noms de toutes les tables avec l’inventaire verrouillé avant de renommer le dossier temporaire. Une archive validée en production n’a pas, de ce seul fait, été restaurée. Une copie sur le VPS seul reste vulnérable à la perte de cet hôte.

Pour une répétition autorisée sur le VPS, placer les quatre scripts du lot (`db-backup.sh`, `backup-tools.py`, `db-restore.sh`, `deploy-backup.py`) dans un répertoire privé, sous un même dossier `scripts/`. Depuis la racine du projet Compose, sélectionner le digest en service, puis utiliser le chemin réel vers ce lot. Les commandes suivantes ne démarrent ni maintenance, ni dump, ni suppression. Le premier contrôle prend brièvement le verrou DDL.

```bash
cd /opt/docker-compose/genesis-reborn
export APP_IMAGE="$(cat deployed-image.txt)"
python3 deploy-tools/scripts/deploy-backup.py preflight
python3 deploy-tools/scripts/deploy-backup.py simulate
```

La simulation relit toutes les copies reconnues. Après un déploiement réussi, la rotation applique le même inventaire sous verrou exclusif, conserve au moins les deux plus récentes et celle du déploiement courant et retire uniquement les copies terminées de plus de 14 jours. Une copie reconnue incohérente suspend toute suppression. Les sauvegardes manuelles, les dossiers incomplets et les autres mécanismes gardent leur propre stockage. La planification quotidienne est non vérifiable depuis le dépôt.

Pour répéter une restauration, copier uniquement le couple `.sql.gz` / `.sha256` vers un hôte de test privé, créer un projet Compose et un volume MariaDB **jetables**, puis appliquer la procédure de restauration isolée ci-dessus avec le projet, le fichier Compose et l’environnement de cette cible. Le dump contient `DROP DATABASE` et `USE genesis_v2` et doit donc être importé sur une instance MariaDB isolée. `make test-backup` exerce cette procédure sur des données synthétiques, compare les tables et contrôle la progression du compte restauré. Aucune restauration automatique ne suit un échec de livraison.
