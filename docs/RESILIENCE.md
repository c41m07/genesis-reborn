# Résilience du jeu — lot local du 29 décembre 2026

## Ce que les incidents montrent

D’après les relevés transmis, le 27 décembre la pression mémoire apparaît à
02 h 45 min 15 s UTC. Sur 3,83 Gio sans swap, le noyau tue MariaDB à 03 h 43 min 30 s
et les connexions reprennent douze secondes plus tard. Il y avait 75 processus
Apache. Les maxima de 2 461,61 Mio et 112 tâches ne sont pas horodatés. Additionner
les RSS compterait plusieurs fois les pages partagées. Les 5xx passent de 0/1 710
à 22/83 puis 38/54. Les journaux bruts et leur fuseau sont indisponibles ici.
127 requêtes par minute ne donnent ni la concurrence ni le nombre de joueurs.
La première cause des lenteurs reste inconnue.

L’arrivée manquante de 02 h 56 min 01 s précède l’arrêt de la base de 47 min 29 s.
Le transport suivant, huit secondes après, a abouti. Une outbox et une file d’échec
vides après coup ne suffisent pas à établir une perte. La mission clôturée par
rappel administratif reste close, sans rejeu ni crédit. Le 28 décembre, la présence
de 5 défenses et 5 vaisseaux face à 530 occupants a été constatée après
11 h 57 min 11 s UTC. On ignore les effectifs exacts à l’échéance. Le test recrée
ces quantités sur une autre planète avec un ordre de destruction.

## Mise en service future après autorisation

Aucune opération sur le VPS n’a été effectuée. Planification non vérifiable depuis
le dépôt. Contrôler le projet Compose réel, les minuteurs et crontabs existants,
les tâches concurrentes, la version de Docker, les droits et le canal local avant
activation. Préserver le précédent paquet, la référence immuable de l’image, le
Compose et les réglages. Pour toute base existante, obtenir une autorisation
explicite et une [sauvegarde vérifiée](SAUVEGARDES.md) avant migration. Estimer la
durée de création des index sur copie. Suivre la [procédure de livraison](DEPLOIEMENT.md)
en maintenance, anciens consommateurs arrêtés. Appliquer les deux migrations
20261229010000 puis 20261229020000 avant de redémarrer les consommateurs et le web
de la même version. Vérifier le schéma, les signaux, les files et les prévisualisations.
Ne programmer aucune reprise historique en masse.

Exemples pour Bash depuis le répertoire déployé, avec APP_IMAGE déjà exportée
au digest contrôlé et le projet vérifié. Garder les sorties détaillées en accès
restreint. Ne jamais afficher le Compose interpolé avec ses secrets.

```bash
cd /opt/docker-compose/genesis-reborn
dc=(docker compose --env-file .env.prod -f compose.prod.yaml)
"${dc[@]}" config --quiet
"${dc[@]}" ps --all
"${dc[@]}" exec -T app apache2ctl -t
"${dc[@]}" exec -T app apache2ctl -M | grep mpm
"${dc[@]}" exec -T app printenv APACHE_MAX_REQUEST_WORKERS
"${dc[@]}" exec -T app cat /etc/apache2/mods-enabled/mpm_prefork.conf
docker inspect --format '{{.Name}} {{.HostConfig.Memory}} {{.RestartCount}} {{.State.OOMKilled}}' $("${dc[@]}" ps -q)
console=("${dc[@]}" exec -T --user www-data app php bin/console)
"${console[@]}" app:transports:recover
"${console[@]}" app:occupations:resume --limit=100 --after-id=0
bash deploy-tools/scripts/operations-check.sh
```

### Transport ordinaire

Prévisualiser sans écriture. $FLOTTE désigne un trajet actif à examiner et
$REVISION l’empreinte affichée pour cette sélection. En cas de doute sur la cause,
examiner le relais, les échecs et le rapport avant d’agir. Ne pas inscrire de
jeton dans une commande. Dans l’administration, Exploitation ouvre la fiche.
La reprise exige le droit d’intervention, un motif, la confirmation, le formulaire
CSRF valide et la version courante. Elle laisse un reçu et une trace d’audit.

```bash
"${console[@]}" app:transports:recover --id="$FLOTTE"
"${console[@]}" app:transports:recover --apply --id="$FLOTTE" --revision="$REVISION"
```

Le seuil est celui de chaque univers, cinq minutes par défaut, strictement dépassé.
Une publication en attente est conservée. Vérifier le relais si elle persiste.
Un jeton absent ou une destination incohérente nécessitent une investigation.
Le traitement automatique parcourt les identifiants par pages de 25 et revient au
début en fin de cycle. Après chaque republication, le prochain contrôle utile
attend 60, 120 puis 240 secondes. Après trois reprises, seule l’intervention
ciblée reste possible. L’échéance normale du retour ouvre un nouveau compteur.
Le relais et RabbitMQ peuvent fournir plusieurs exemplaires. La transaction
d’arrivée protège les effets. Aucun rappel automatique ni correction de stock.

### Occupation

Les anciennes occupations futures conservent leur échéance. Celles déjà échues
lors de la migration restent en état `legacy`, y compris si un ancien message
arrive ou si un lot `--apply` est lancé. Prévisualiser les lots avec le curseur
indiqué, contrôler l’univers, l’ordre, la génération, les retours et le combat.
Utiliser l’identifiant **de l’occupation** et sa propre empreinte. Une adoption
peut engager immédiatement une bataille, détruire une planète ou consommer le
colonisateur. Valider chaque dossier avant de lancer la seconde commande.

```bash
"${console[@]}" app:occupations:resume --after-id="$CURSEUR" --limit=100
"${console[@]}" app:occupations:resume --apply --id="$OCCUPATION" --revision="$REVISION"
```

Un combat dans son délai est une attente prévue. S’il a dépassé son échéance,
la reprise ciblée peut republier le round existant. Vérifier de nouveau la fiche
après résolution. Un retour hostile est réexaminé à échéance ou sous une minute.
Une échéance de contrôle dépassée de plus d’une minute, un retour déjà en retard,
une occupation historique ou un jeton manquant apparaissent dans Exploitation.
Vérifier ensuite le rapport de conquête, les survivants et le propriétaire.

### Supervision facultative

Le paquet prévoit les scripts sous `deploy-tools/scripts`. Ils nécessitent Python 3,
Docker et un compte d’exploitation autorisé. L’accès au socket Docker est privilégié.
Réserver le répertoire à un seul projet. Exécuter d’abord une collecte sans reprise.

```bash
install -d -m 700 /var/lib/genesis-monitor
monitor=(python3 deploy-tools/scripts/host_monitor.py --project genesis_reborn_prod --state /var/lib/genesis-monitor)
"${monitor[@]}"
"${monitor[@]}" --watch-oom
```

La dernière commande est un processus continu à superviser séparément avec
redémarrage sur échec. Il émet immédiatement un événement JSON local en cas
d’arrêt mémoire Docker. Le passage périodique vérifie aussi l’historique Docker,
l’état après redémarrage et les hausses de `oom_kill`. L’historique Docker est
borné. Archiver les événements noyau sur l’hôte en complément. Une absence de
mesures donne `unknown`. Un retour confirmé donne `recovered`. La page de
maintenance arrêtée après la livraison n’a plus de cgroup à relever. Seul cet
arrêt attendu est ignoré, après contrôle de l’absence de signal OOM.

Après accord, installer ces lignes une seule fois dans la crontab du compte
autorisé, avec le PATH Docker et la référence APP_IMAGE du paquet actif dans
l’environnement de la seconde ligne. Conserver les sorties dans le journal local
et vérifier les notifications sur un incident synthétique. Le premier contrôle
dispose de son propre verrou. Le second s’exécute en simulation.

```cron
* * * * * cd /opt/docker-compose/genesis-reborn && python3 deploy-tools/scripts/host_monitor.py --project genesis_reborn_prod --state /var/lib/genesis-monitor | logger -t genesis-host
* * * * * cd /opt/docker-compose/genesis-reborn && flock -n /var/lib/genesis-monitor/operations.lock bash deploy-tools/scripts/operations-check.sh 2>&1 | logger -t genesis-operations
```

Ajouter `--recover` après le chemin d’état de la première ligne pour activer le
lot automatique. Le retirer pour l’arrêter. Une indisponibilité de la commande
déclenche une alerte et espace les essais de deux à quinze minutes. La session
MariaDB du lot automatique rend la main dès qu’un verrou InnoDB est occupé.
Le passage suivant continue après cette flotte et la réexamine au tour suivant.
Un message déjà présent n’est pas republié. Si le relais laisse une publication
en retard, le moniteur alerte et attend de deux à quinze minutes entre les tours
complets, sans ralentir la pagination en cours. En cas de panne prolongée vérifier les signaux
du relais et le plus ancien message. Les notifications hôte sont dans
`notifications`. Le courrier applicatif requiert séparément `OPS_ALERT_ENABLED`,
`OPS_ALERT_TO` et `--send` selon le [guide](EXPLOITATION.md). Pour désactiver
l’ensemble, retirer les deux lignes et arrêter l’écouteur. Conserver le répertoire
pour le curseur et la déduplication.

| Réglage | Valeur initiale et portée |
| --- | --- |
| OPS_MEMORY_MIB, OPS_MEMORY_SECONDS | Sous 512 Mio pendant 120 s, échantillon chaque minute |
| OPS_HTTP_PERCENT, OPS_HTTP_SECONDS, OPS_HTTP_MIN | Strictement plus de 5 % de 5xx en 120 s sur au moins 20 requêtes hors santé |
| OPS_ALERT_REMINDER_SECONDS | 3 600 s entre rappels, à configurer séparément sur l’hôte et dans Symfony |
| OPS_ALERT_STALLED_COUNT, OPS_ALERT_EXHAUSTED_COUNT | Une occupation sans progression ou un transport au plafond dans Symfony |
| OPS_ALERT_RELAY_SECONDS | 300 s de retard de publication |

Avant de recréer un conteneur, exporter sous accès restreint `monitor.json`
(dernier relevé et dix premières erreurs captées) et les séries du journal local.

```bash
umask 077
cp /var/lib/genesis-monitor/monitor.json ./monitor-avant.json
journalctl -t genesis-host --since '30 minutes ago' --utc > ./mesures-avant.log
```

Le journal Apache `gr_http` contient l’heure avec décalage, le statut final %>s,
la durée %D en microsecondes et la route Symfony ou un tiret si elle manque.
La santé est comptée séparément. Le statut Apache est sondé sur la boucle locale
du conteneur, port 8081. Le proxy seul peut voir certaines 502, 503 ou 504 avant
Apache. Recouper en UTC les volumes par statut et route, la durée, les processus
occupés, les erreurs PHP, les temps SQL, les attentes InnoDB, la pression mémoire,
les événements cgroup et les heures de sauvegarde et traitements programmés.
Écarter URL, paramètres, identifiants, IP et jetons des exports. Le temps client
inclut l’attente avant Apache. %D ne permet pas de l’isoler à lui seul.

## Réserve facultative de 2 Gio

Aucun swap créé. Sur le VPS seulement et après autorisation, examiner
`swapon --show --bytes`, `free -h`, `findmnt -T /var`, `df -h /var`, `lsblk -f`,
`/etc/fstab` et les restrictions de l’hébergeur. Vérifier la marge disque après
allocation de 2 Gio en tenant compte des sauvegardes. Exiger les privilèges
d’administration et un système de fichiers compatible. Sur Btrfs, stockage réseau,
volume compressé ou à copie sur écriture, suspendre cette procédure et choisir la
méthode native validée par l’hébergeur.

Sur ext4 local compatible, vérifier que le fichier et son entrée fstab n’existent
pas. Sous root, créer exclusivement un fichier non creux privé, préparer la zone,
l’activer, puis vérifier sa taille et son mode.

```bash
(
  set -eu
  umask 077
  dd if=/dev/zero of=/var/swap-genesis bs=1M count=2048 oflag=excl conv=fsync
  chmod 600 /var/swap-genesis
  mkswap /var/swap-genesis
  swapon /var/swap-genesis
  swapon --show --bytes
  stat -c '%a %U %s' /var/swap-genesis
)
```

Sauvegarder fstab, y ajouter une seule ligne `/var/swap-genesis none swap sw 0 0`,
vérifier avec `findmnt --verify` et contrôler à la prochaine maintenance après
redémarrage. Suivre `vmstat 1` et la pression mémoire. Des échanges soutenus
peuvent ralentir le jeu. Conserver les protections OOM et les réglages du noyau.
Pour revenir en arrière, attendre assez de mémoire libre pour absorber la zone
utilisée avec marge, retirer uniquement cette entrée, lancer
`swapoff /var/swap-genesis` et vérifier son absence avec `swapon --show` avant
suppression du fichier. Si la désactivation échoue, conserver le fichier et
rétablir l’entrée.

## Retour arrière

1. **Web.** Exporter les relevés. Retirer le fichier de test mémoire s’il était
   chargé. Pour corriger seulement la concurrence, ajuster
   `APACHE_MAX_REQUEST_WORKERS` puis recréer uniquement `app` en maintenance.
   Un retour à 150 rétablit l’exposition au pic initial.
2. **Supervision.** Retirer les planifications et arrêter le service d’écoute.
   Archiver l’état et conserver les preuves. Les services de jeu peuvent rester en ligne.
3. **Transport.** Suspendre `--recover`. Conserver outbox, broker, jetons et
   compteurs. Les anciens consommateurs comprennent encore `FleetArrived`.
   Ils ne remettent pas les compteurs à zéro. Après une période sous l’ancienne
   image, réexaminer les trajets concernés avant de réactiver les reprises.
4. **Occupation.** Suspendre les commandes. Conserver le code compatible jusqu’à
   résolution des combats finaux ouverts et vérifier le journal, les récompenses
   et les retours. Une ancienne image ignorant le marqueur final pourrait traiter
   un nul selon la règle ordinaire ou traiter une occupation historique. Si l’état
   reste incertain, garder la maintenance et corriger en avant. Ne pas supprimer
   les colonnes, purger les files ou recharger une sauvegarde par-dessus des
   résultats acquis.

Après ces contrôles, restaurer le fichier Compose et les scripts archivés avec
l’environnement précédent. Depuis le répertoire déployé, avec les chemins et le
digest préalablement vérifiés, sous maintenance et après accord, utiliser pour
les services applicatifs compatibles les commandes suivantes.

```bash
install -m 644 "$ARCHIVE/compose.prod.yaml" compose.prod.yaml
export APP_IMAGE="$DIGEST_PRECEDENT"
"${dc[@]}" config --quiet
"${dc[@]}" pull app worker relay simulation-worker notifier
"${dc[@]}" up -d --wait --no-deps --force-recreate app worker relay simulation-worker notifier
"${dc[@]}" ps --all
```

Ne pas exécuter de migration descendante en exploitation. Les colonnes ajoutées
ont des valeurs par défaut ou acceptent NULL. Les états écrits sous l’ancienne
image nécessitent une nouvelle vérification ciblée lors de la remise en service.

## Bancs reproductibles

Dans deux copies locales propres, utiliser les mêmes dépendances, secrets fictifs,
données de test et versions Docker. Exécuter le script du lot pour les deux
images. Compiler depuis une archive Git aux permissions lisibles par www-data.
Les mesures de référence utilisent la version de départ du jeu. Le banc monte
la même sonde de statut en boucle locale. Il n’installe aucune limite de mémoire
sur un autre service que le simulateur et, en option, le web.

```bash
docker build -f docker/prod/Dockerfile -t local/genesis:avant "$COPIE_AVANT"
docker build -f docker/prod/Dockerfile -t local/genesis:apres .
python3 scripts/test_prefork.py local/genesis:avant 150
python3 scripts/test_prefork.py local/genesis:apres 24
python3 scripts/test_prefork.py local/genesis:apres 16
python3 scripts/test_prefork.py local/genesis:apres 24 --limit
python3 scripts/test_prefork.py local/genesis:apres 24 --no-probe
make test-http-load LOAD_ARGS="--active 100"
make test-http-load LOAD_ARGS="--active 200"
```

Le banc crée ses propres projets et supprime leurs volumes. Ne lancer qu’un
palier à la fois et vérifier MemAvailable avant de monter en charge. La fixture
de développement crée les profils. Le banc prefork exécute ensuite l’image de
production sans montage du code source, en prod sans débogage. Après connexion
de 100 profils de 20 colonies et chauffe de chaque palier, cinq vagues mesurent
10 accès, 100 accès, 50 avec verrou d’écriture de deux secondes sur universe
pendant la première vague, 50 avec simulation de 12 000 unités contre 12 000
dans le conteneur du simulateur, puis 10. Les temps sont ceux des GET clients.
L’attente InnoDB est cumulée sur les connexions. Les files d’attente réseau et le
temps d’envoi d’une flotte par POST ne sont pas mesurés séparément.

Le banc `--active` emploie l’image de développement en mode prod sans débogage,
donc son Apache conserve ses propres paramètres. Chaque profil engage un bâtiment,
une recherche et un stationnement avec échéances rapprochées. Il mesure cinq
vagues synchronisées de GET sans temps de réflexion, puis attend les traitements
Messenger. 100 et 200 sont les tailles des cohortes synthétiques.

## Mesures locales

Chaque ligne indique les temps client p50 / p95 / p99 en ms, le débit en réponses
par seconde et le nombre d’attentes de verrous InnoDB / leur durée cumulée en ms.
Cinq vagues par ligne, 1 100 GET par série, tous en HTTP 200. Les séries 150,
24 et 16 isolent d’abord les réglages Apache. Les séries « Lot » incluent les
changements métier et des essais concurrents sur le poste. Le ralentissement
y touche également les vagues nominales. Elles ne permettent pas d’attribuer
une différence de temps à la limite Docker ou à la sonde.

| Plafond | Phase | p50 / p95 / p99 | Débit | Attentes / ms |
| --- | --- | --- | --- | --- |
| 150 | Nominal | 193 / 304 / 382 | 32.2 | 0 / 0 |
| 150 | Pic | 1731 / 2603 / 2748 | 39.1 | 11 / 795 |
| 150 | SQL | 1099 / 2222 / 2271 | 29.2 | 27 / 1438 |
| 150 | Simulation | 1010 / 1565 / 1785 | 35.5 | 4 / 153 |
| 150 | Reprise | 180 / 283 / 335 | 34.3 | 1 / 3 |
| 24 | Nominal | 193 / 308 / 418 | 32.1 | 0 / 0 |
| 24 | Pic | 1250 / 2256 / 2495 | 44.0 | 4 / 25 |
| 24 | SQL | 905 / 2407 / 2522 | 33.7 | 4 / 65 |
| 24 | Simulation | 725 / 1120 / 1188 | 44.8 | 2 / 14 |
| 24 | Reprise | 179 / 272 / 309 | 35.9 | 0 / 0 |
| 16 | Nominal | 291 / 451 / 479 | 24.2 | 0 / 0 |
| 16 | Pic | 1533 / 2754 / 2985 | 36.0 | 5 / 42 |
| 16 | SQL | 1484 / 2691 / 2762 | 21.9 | 8 / 107 |
| 16 | Simulation | 1005 / 1588 / 1677 | 30.6 | 3 / 25 |
| 16 | Reprise | 195 / 308 / 315 | 33.2 | 0 / 0 |
| Lot 24 | Nominal | 220 / 374 / 473 | 27.4 | 2 / 4 |
| Lot 24 | Pic | 2224 / 3930 / 4134 | 25.7 | 16 / 837 |
| Lot 24 | SQL | 1666 / 3253 / 3617 | 19.2 | 5 / 267 |
| Lot 24 | Simulation | 1243 / 1849 / 2030 | 27.2 | 3 / 103 |
| Lot 24 | Reprise | 225 / 367 / 372 | 28.7 | 0 / 0 |
| Lot 24 + 1 Gio | Nominal | 693 / 1303 / 1396 | 8.9 | 1 / 9 |
| Lot 24 + 1 Gio | Pic | 2696 / 4981 / 5208 | 21.1 | 12 / 491 |
| Lot 24 + 1 Gio | SQL | 1552 / 2916 / 3059 | 20.8 | 10 / 84 |
| Lot 24 + 1 Gio | Simulation | 1401 / 2355 / 2480 | 22.0 | 1 / 63 |
| Lot 24 + 1 Gio | Reprise | 393 / 798 / 1039 | 15.0 | 0 / 0 |
| Lot 24 sans sonde | Nominal | 357 / 626 / 716 | 18.5 | 0 / 0 |
| Lot 24 sans sonde | Pic | 2377 / 4169 / 5051 | 23.7 | 13 / 799 |
| Lot 24 sans sonde | SQL | 1559 / 3371 / 3869 | 20.6 | 12 / 552 |
| Lot 24 sans sonde | Simulation | 1452 / 2286 / 2374 | 23.2 | 5 / 215 |
| Lot 24 sans sonde | Reprise | 220 / 366 / 471 | 27.9 | 0 / 0 |

Les maxima cgroup par service ci-dessous sont en Mio et peuvent survenir à des
instants différents. La sonde échantillonne toutes les 250 ms, déduit sa propre
requête et peut manquer un pic si tous les processus sont occupés. Aucun
redémarrage ni OOM constaté sur ces six services.

| Plafond | Occupés max | Web | Worker | Relais | Simulateur | MariaDB | RabbitMQ |
| --- | --- | --- | --- | --- | --- | --- | --- |
| 150 | 81 | 625 | 96 | 107 | 104 | 549 | 172 |
| 24 | 23 | 290 | 96 | 107 | 104 | 441 | 174 |
| 16 | 15 | 231 | 96 | 107 | 104 | 419 | 173 |
| Lot 24 | 23 | 286 | 96 | 107 | 104 | 441 | 173 |
| Lot 24 + 1 Gio | 23 | 293 | 96 | 107 | 104 | 434 | 172 |
| Lot 24 sans sonde | — | 292 | 96 | 107 | 104 | 438 | 178 |

La première répétition, avant correction du point de collecte des processus
occupés, donnait 292 / 310 / 371 ms de p95 nominal à 150 / 24 / 16 et 2 774 /
2 509 / 2 269 ms au pic. À 24, l’écart nominal est de +18 puis +4 ms au p95
et de +17 puis 0 ms à la médiane. Le p99 augmente de 54 puis 36 ms sur
50 requêtes. Le réglage 16 présente une pénalité nominale plus marquée.
Le choix de 24 reste provisoire pour le VPS. Il réduit la mémoire du web et
le p95 des pointes dans les deux séries de réglage, avec un retour au régime
initial. Il peut faire attendre des requêtes quand les 24 processus sont occupés,
notamment si la base ralentit. Le bénéfice ne s’étend pas à tous les percentiles.

Le test de limite donne 1 073 741 824 octets uniquement pour app, 805 306 368
pour simulation-worker et zéro limite explicite pour les autres services mesurés.
Le Compose de production résolu conserve aussi notifier hors de cette limite.
Le plafond de 1 Gio reste expérimental, via `docker/prod/memory-test.yaml`.
Le poste de 15,6 Gio ne reproduit ni un budget global de 3,83 Gio ni les autres
services du VPS. Les pics du proxy, du notifier et de Mercure en production
restent inconnus. Le coût net de la télémétrie reste à isoler à charge constante.
Les cinq vagues ne constituent pas une mesure de capacité soutenue.

### Activité avec Messenger

| Version | Profils | p50 / p95 / p99 | Débit | Attentes / ms | p95 Flottes | Rapports |
| --- | --- | --- | --- | --- | --- | --- |
| Base | 100 | 1851 / 3203 / 3551 | 29.9 | 283 / 98641 | 3372 | 100 |
| Lot sous charge concurrente | 100 | 3400 / 6199 / 7793 | 16.6 | 314 / 257541 | 7326 | 100 |
| Base | 200 | 3977 / 6350 / 6712 | 30.1 | 567 / 597773 | 6301 | 200 |
| Lot sous charge concurrente | 200 | 7912 / 12903 / 15836 | 15.8 | 607 / 1673689 | 15401 | 200 |
| Base répétée | 100 | 4002 / 6283 / 7119 | 14.9 | 303 / 298653 | 6553 | 100 |
| Lot répété | 100 | 2864 / 4557 / 5790 | 21.3 | 298 / 195182 | 5447 | 100 |
| Base répétée | 200 | 5887 / 10043 / 10842 | 20.2 | 580 / 1147613 | 9969 | 200 |
| Lot répété | 200 | 5663 / 9497 / 12426 | 20.7 | 582 / 1148827 | 11447 | 200 |

Les quatre paires ont terminé avec tous les rapports, zéro vol en attente et
zéro échec de traitement relevé. Les séries se sont succédé, avec une charge
CPU variable sur le poste, notamment les suites PHP et Chromium. Le premier
passage du lot est beaucoup plus lent. La répétition sous charge comparable
inverse le sens de la variation du p95 global aux deux volumes. À 200 profils,
le p99 et le p95 de Flottes augmentent encore. Les attentes de verrous cumulées
atteignent 1 149 s sur des connexions parallèles. Ce chiffre ne représente pas
l’attente individuelle. Aucun gain stable à 200 profils n’est démontré.

### Coût des pages et de la sélection

Extrait local de `PageSqlBudgetTest`, en mode `PAGE_SQL=measure` avec débogage
sur les deux versions. Les mesures se limitent aux trois routes indiquées,
sans changer les plafonds ni les contrôles d’accès. Une ouverture puis cinq
passages par version, trois fois, avec alternance de l’ordre des versions.
La fixture volumineuse vérifie 100 comptes de 20 colonies chacun. Les temps
médians sont en ms. La première ouverture ne garantit pas des caches froids.
Les quatre dernières colonnes concernent les passages à chaud. Le poids est la
taille HTML avant compression. Le rendu navigateur et le pic PHP par page ne
sont pas mesurés.

| Version | Colonies et chemin | Première ouverture | Commandes SQL | Temps SQL | Temps serveur | Octets |
| --- | --- | --- | --- | --- | --- | --- |
| Base | 1 × /flottes | 368.9 | 77 | 45.82 | 96.19 | 64088 |
| Base | 1 × /flottes/preparer | 183.4 | 79 | 46.29 | 96.18 | 64442 |
| Base | 12 × /flottes | 100.0 | 77 | 55.28 | 119.56 | 65209 |
| Base | 12 × /flottes/preparer | 102.0 | 79 | 64.25 | 135.73 | 65561 |
| Base | 12 × /admin/exploitation | 62.0 | 10 | 4.8 | 15.95 | 11013 |
| Base | 20 × /flottes | 160.9 | 77 | 54.38 | 126.17 | 66213 |
| Base | 20 × /flottes/preparer | 181.1 | 79 | 61.9 | 156.8 | 66564 |
| Base | 20 × /admin/exploitation | 22.1 | 10 | 4.19 | 15.64 | 11001 |
| Lot | 1 × /flottes | 398.4 | 77 | 48.17 | 107.76 | 64089 |
| Lot | 1 × /flottes/preparer | 157.7 | 79 | 52.91 | 109.94 | 64439 |
| Lot | 12 × /flottes | 100.1 | 77 | 56.49 | 123.12 | 65204 |
| Lot | 12 × /flottes/preparer | 157.4 | 79 | 63.02 | 141.29 | 65561 |
| Lot | 12 × /admin/exploitation | 70.9 | 12 | 7.53 | 29.99 | 11214 |
| Lot | 20 × /flottes | 183.8 | 77 | 45.6 | 115.6 | 66211 |
| Lot | 20 × /flottes/preparer | 145.2 | 79 | 63.54 | 167.04 | 66559 |
| Lot | 20 × /admin/exploitation | 19.3 | 12 | 5.06 | 18.87 | 11202 |

Les pages Flottes et Préparer sans occupation ne font aucune requête supplémentaire.
L’administration ajoute deux lectures pour le total et les 20 premières occupations.
Avec une occupation, le test `testPersonalMissionStepsStayBatchedAndPrivate`
vérifie la lecture groupée à 1 et 12 flottes et le refus pour un autre joueur.
Les relations des alliés sont obtenues en lot si nécessaire.

Sur MariaDB isolée, `ANALYZE SELECT` de la sélection des reprises sur une copie
temporaire du schéma de flotte avec 100 000 lignes, 1 000 participations et
1 000 transports en retard a utilisé l’index de participation et le filtre
`fleet_recovery_idx` (1 %). La sous-requête de présence utilise
`publication_target_idx` sur nature, cible et jeton. MariaDB utilise aussi une
table temporaire et un tri pour l’ordre des identifiants. Le coût reste à
surveiller si la proportion de trajets échus augmente.

### Comparaison des images reconstruites

L’image reconstruite depuis les commits applicatifs a démarré avec le MPM
prefork, Symfony en prod et le débogage désactivé. Les versions ont été éprouvées
successivement pendant les autres suites. Ces essais sous contention CPU montrent
pourquoi il faut comparer aussi des vagues alternées.

| Plafond | Phase | p50 / p95 / p99 | Débit | Attentes / ms |
| --- | --- | --- | --- | --- |
| Base 150 | Nominal | 214 / 344 / 425 | 27.9 | 0 / 0 |
| Base 150 | Pic | 2922 / 4675 / 5146 | 22.7 | 12 / 1148 |
| Base 150 | SQL | 1472 / 2816 / 3048 | 23.5 | 25 / 1253 |
| Base 150 | Simulation | 1555 / 2480 / 2679 | 21.2 | 13 / 1688 |
| Base 150 | Reprise | 309 / 469 / 546 | 21.7 | 0 / 0 |
| Lot 24 | Nominal | 470 / 728 / 800 | 13.7 | 1 / 18 |
| Lot 24 | Pic | 2225 / 4151 / 4784 | 24.6 | 10 / 362 |
| Lot 24 | SQL | 2008 / 3196 / 3538 | 17.5 | 3 / 363 |
| Lot 24 | Simulation | 1661 / 2645 / 2839 | 18.7 | 11 / 278 |
| Lot 24 | Reprise | 274 / 602 / 794 | 19.4 | 0 / 0 |
| Lot 24 sans sonde | Nominal | 435 / 612 / 825 | 16.3 | 0 / 0 |
| Lot 24 sans sonde | Pic | 1949 / 3723 / 3943 | 28.8 | 7 / 262 |
| Lot 24 sans sonde | SQL | 1519 / 2701 / 2815 | 21.0 | 15 / 838 |
| Lot 24 sans sonde | Simulation | 2731 / 4456 / 4985 | 12.1 | 22 / 2068 |
| Lot 24 sans sonde | Reprise | 832 / 1262 / 1431 | 7.8 | 2 / 51 |

| Plafond | Occupés max | Web | Worker | Relais | Simulateur | MariaDB | RabbitMQ |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Base 150 | 54 | 497 | 97 | 108 | 104 | 503 | 178 |
| Lot 24 | 23 | 300 | 97 | 107 | 104 | 438 | 171 |
| Lot 24 sans sonde | — | 283 | 96 | 107 | 105 | 419 | 176 |

### Comparaison nominale alternée

Après chauffe, deux serveurs web locaux partagent la base synthétique et le même
jeu de dix profils. Les sessions restent séparées. Chaque bloc alterne l’ordre
des versions à chaque vague, avec 20 vagues par serveur. La sonde de statut du
candidat fonctionne dans les deux blocs centraux. Le journal de route reste actif
sur le candidat. Le témoin à 150 utilise soit le code de départ, soit exactement
la même image pour isoler le plafond.

```bash
python3 scripts/test_prefork.py local/genesis:apres 24 --compare local/genesis:avant
python3 scripts/test_prefork.py local/genesis:apres 24 --compare local/genesis:apres
```

Les 4 800 GET ont tous répondu 200. Chaque triplet donne p50 / p95 / p99 en ms.
Le débit est indiqué dans l’ordre témoin puis candidat.

| Témoin | Sonde | 150 | 24 | Débits par seconde |
| --- | --- | --- | --- | --- |
| Base A | Non | 464 / 847 / 991 | 452 / 960 / 1283 | 13.9 → 13.7 |
| Base A | Oui | 454 / 727 / 960 | 416 / 744 / 822 | 14.6 → 15.8 |
| Base A | Oui | 293 / 490 / 541 | 320 / 502 / 636 | 22.0 → 20.7 |
| Base A | Non | 420 / 763 / 927 | 445 / 766 / 909 | 15.4 → 15.1 |
| Même image | Non | 400 / 640 / 799 | 387 / 638 / 713 | 17.1 → 16.2 |
| Même image | Oui | 298 / 469 / 528 | 302 / 495 / 592 | 22.0 → 21.2 |
| Même image | Oui | 276 / 595 / 833 | 287 / 557 / 766 | 21.2 → 22.0 |
| Même image | Non | 371 / 714 / 900 | 372 / 650 / 755 | 16.8 → 17.2 |
| Base B | Non | 365 / 616 / 728 | 353 / 607 / 828 | 18.3 → 18.8 |
| Base B | Oui | 365 / 632 / 753 | 362 / 605 / 665 | 17.5 → 17.8 |
| Base B | Oui | 293 / 474 / 570 | 270 / 556 / 687 | 22.9 → 22.3 |
| Base B | Non | 380 / 675 / 760 | 346 / 656 / 790 | 17.2 → 17.0 |

À image identique le p95 varie de −64 à +26 ms et la médiane de −13 à +11 ms.
Sur les deux comparaisons entre versions, le p95 monte dans cinq blocs et baisse
dans trois. La plus forte hausse est de 113 ms. Avec la sonde, les écarts de p95
entre versions vont de −27 à +82 ms, contre −19 à +113 ms sans sonde. Cette
dispersion ne permet pas de chiffrer isolément le coût de la sonde. La collecte
hôte prévue est beaucoup moins fréquente que l’échantillonnage du banc.
Le plafond de 24 ne présente pas de pénalité nominale systématique sur ce poste.
Un joueur peut néanmoins voir une ouverture de page plus lente en pointe.
Le départ de flotte fait l’objet d’une mesure distincte ci-dessous.

### Contrôle final sans autre suite de tests en parallèle

Après redémarrage de WSL, les essais ont été rejoués successivement sur les
copies de la base Git `3c6ecf1c` et du lot `d4204cd7`, avec des secrets de test
neufs et les mêmes scénarios. Le tableau suivant utilise l’image de développement
avec Messenger. Les 3 000 GET ont répondu 200. Les quatre passages se terminent
sans ordre, vol, ni publication en attente, avec tous les rapports et zéro échec.

| Version | Profils | p50 / p95 / p99 en ms | Débit | Attentes / ms | p95 Flottes | Rapports |
| --- | --- | --- | --- | --- | --- | --- |
| Base | 100 | 1540 / 2711 / 3046 | 39.3 | 272 / 91431 | 2958 | 100 |
| Lot | 100 | 1299 / 2186 / 2407 | 44.4 | 232 / 49761 | 2069 | 100 |
| Base | 200 | 3040 / 5163 / 6409 | 39.5 | 539 / 537788 | 5951 | 200 |
| Lot | 200 | 2813 / 4732 / 5470 | 42.5 | 566 / 486965 | 4911 | 200 |

Sur les images de production locales, les 2 200 GET ont répondu 200. Le banc
envoie de 10 à 100 requêtes simultanées, sans limitation globale de RAM.
Le simulateur conserve sa limite de 768 Mio. Aucun des six services mesurés
n’a redémarré ni signalé d’arrêt par manque de mémoire.

| Plafond | Phase | p50 / p95 / p99 en ms | Débit | Attentes / ms |
| --- | --- | --- | --- | --- |
| Base 150 | Nominal | 160 / 269 / 332 | 37.9 | 4 / 15 |
| Base 150 | Pic | 1128 / 1783 / 1838 | 56.4 | 8 / 137 |
| Base 150 | SQL | 744 / 2292 / 2348 | 40.2 | 3 / 44 |
| Base 150 | Simulation | 729 / 952 / 1010 | 51.9 | 2 / 16 |
| Base 150 | Reprise | 163 / 277 / 317 | 38.2 | 0 / 0 |
| Lot 24 | Nominal | 172 / 254 / 340 | 37.4 | 0 / 0 |
| Lot 24 | Pic | 1085 / 2072 / 2409 | 52.0 | 7 / 85 |
| Lot 24 | SQL | 699 / 2214 / 2329 | 41.4 | 8 / 148 |
| Lot 24 | Simulation | 585 / 904 / 990 | 54.9 | 2 / 11 |
| Lot 24 | Reprise | 163 / 247 / 297 | 39.8 | 0 / 0 |

| Plafond | Occupés max | Web | Worker | Relais | Simulateur | MariaDB | RabbitMQ |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Base 150 | 72 | 586 | 118 | 111 | 104 | 538 | 174 |
| Lot 24 | 23 | 287 | 104 | 108 | 104 | 439 | 173 |

Les pics mémoire sont en Mio. À 100 accès simultanés sur l’image de production,
le p95 augmente ici de 289 ms et le p99 de 571 ms. Un joueur peut donc attendre
plus longtemps pendant une pointe. Après la simulation, la médiane revient à
163 ms dans les deux cas. Avec dix accès simultanés, un dernier essai alterné
de 1 600 GET, tous en HTTP 200, donne les résultats suivants.

| Sonde | Base 150 en ms | Lot 24 en ms | Débits par seconde |
| --- | --- | --- | --- |
| Non | 185 / 293 / 326 | 170 / 284 / 313 | 36.5 → 37.6 |
| Oui | 199 / 324 / 415 | 195 / 304 / 359 | 32.2 → 33.2 |
| Oui | 203 / 301 / 355 | 185 / 287 / 312 | 33.3 → 34.8 |
| Non | 191 / 308 / 350 | 194 / 291 / 338 | 33.9 → 34.9 |

Sur ces quatre blocs, le p95 nominal baisse de 9 à 20 ms. Le choix de 24 préserve
la fluidité nominale observée et réduit de moitié le pic mémoire du web sur ce
passage. Les essais précédents montrent que la variation en pointe dépend de la
charge du poste. La capacité du VPS reste à mesurer.

### Départ d’une flotte depuis Chromium

Une instrumentation temporaire de la préparation de `fleet-workspace.spec.mjs`
a mesuré le même départ sur les deux copies isolées. Compte synthétique neuf,
un transporteur, 120 métal, vitesse à 10 %, destination possédée. Chaque essai
vérifie la redirection HTTP 302, le retour sur `/flottes` et la création du
trajet en base. Les 22 départs ont abouti. Après exclusion du premier passage
de chaque version, le tableau donne minimum / médiane / maximum en ms sur dix
départs successifs, sans autre suite ni charge simultanée.

| Mesure locale | Base | Lot |
| --- | --- | --- |
| Début de la requête POST jusqu’au premier octet de la réponse | 103 / 135 / 193 | 95 / 123,5 / 220 |
| Clic « Envoyer la flotte » jusqu’au retour sur la liste | 367 / 449 / 527 | 386 / 467 / 552 |

Le premier délai correspond à `request.timing().responseStart` du POST
`/flottes/envoyer`. Le second est chronométré autour de l’action Playwright
jusqu’à la vérification de l’URL et de `DOMContentLoaded`. Il inclut la
navigation et le temps d’automatisation. La médiane du parcours augmente de
18 ms et celle du POST baisse de 11,5 ms. Les plages se recoupent largement.
Cet échantillon ne démontre pas de ralentissement systématique. Il utilise
l’image de développement du banc navigateur. La latence du départ en pointe
sur l’image de production reste non mesurée.

## Vérifications des scénarios

- Deux processus PHP indépendants attendent une barrière avant d’appeler le
  handler avec le même jeton. Transport ordinaire, 100 métal livrés une fois,
  50 hydrogène ramenés puis en surplus, 20 vaisseaux au total, un seul rapport.
  Le rejeu de l’aller est sans effet sur le retour. La coupure de la connexion
  SQL avant le commit laisse zéro tentative. Après reconnexion, une tentative
  est inscrite. Une intervention entre sélection et verrou rend la sélection caduque.
- Le navigateur envoie une cargaison de 120 métal. Sur la base jetable, après
  interruption du relais et du worker, une reprise administrative laisse un reçu
  et une publication. Après redémarrage, RabbitMQ et le worker aboutissent au
  rapport « Livraison effectuée ». Les refus, le clavier et les largeurs 390 et
  1 920 px sont exercés. Aucun courrier externe envoyé.
- À 23 h 59 min 59 s, aucune bataille finale. Deux réveils concurrents après
  l’échéance donnent un seul combat en attente. Le test supprime le réveil de
  combat dans la base jetable, le reprogramme sur le même événement et rejoue
  la résolution. Un rapport pour cette bataille, deux combats au total avec
  la victoire fondatrice, destruction unique et survivants sur le retour.
  Les autres scénarios couvrent le nul final, le JcJ, le titulaire, les renforts,
  le retour annulé, la reconstruction et la reprise historique.
- Migrations exercées sur schéma vide puis sur une base synthétique de 146
  planètes après contrôle de la sauvegarde. Contrôle du mapping et du schéma
  Doctrine. L’adoption historique est testée séparément avec une occupation échue.
- Les contrôles ciblés englobent 131 tests PHP et 1 068 assertions puis une
  vérification de budget à 12 flottes avec 12 assertions. Les cinq scénarios
  Chromium de Flottes et Exploitation passent avec persistance. Les tests de
  scripts incluent 22 tests de sauvegarde, 9 du moniteur hôte et 5 de livraison
  simulée. Ces résultats ne valent ni certification RGAA ni validation du VPS.
- Avec un verrou de flotte détenu par une autre connexion, le premier essai
  a attendu les 10 secondes configurées pour le test. Après correction, le lot
  automatique passe le verrou et la page suivante publie pour la seconde flotte.
  Les deux compteurs valent respectivement 0 et 1. Le délai SQL initial est
  rétabli dans les deux sessions. Les 39 tests de flotte passent, avec 364 assertions.

### Suites locales

Les contrôles `make validate`, `make lint`, `make assets`, `make test` et
`git diff --check` ont réussi. PHPUnit recense 2 516 tests et 4 475 331 assertions,
sans échec et avec trois scénarios ignorés par défaut. La mesure optionnelle
de préparation de colonie passe séparément avec `REWORK_MEASURE=1`. Les deux
recettes facultatives de courriel d’activation restent hors de ce lot.
Les 30 tests Python de `make test` passent sur `d4204cd7`. Une nouvelle exécution
de `make test-python` couvre également le conteneur de maintenance arrêté, soit
31 tests au total.

La première exécution de Playwright s’est interrompue après 236 réussites.
Le journal temporaire perdu au redémarrage de WSL ne permet pas de préciser
la cause. La reprise intégrale sur `d4204cd7` couvre les 420 scénarios de
151 fichiers. Les 13 groupes ont terminé avec succès. La comparaison de leurs
résultats avec l’inventaire Playwright confirme que chaque scénario a réussi
exactement une fois dans cette reprise. Chaque groupe utilise
`BROWSER_PERSISTENCE=1 make test-browser` avec sa liste de fichiers dans
`BROWSER_ARGS`. Le groupe des cinq scénarios du Hall de guilde utilise seul
`GUILD_HALL_BROWSER_FIXTURE=1`. Aucune CI distante n’a été déclenchée.

## Texte de PR vers dev

**Limiter les pointes Apache, reprendre les transports et conclure les occupations JcE**

Cette modification sépare la configuration web de production et borne le traitement
simultané à 24 requêtes par défaut. Elle ajoute une supervision locale facultative,
une reprise des transports ordinaires avec leur jeton actif et une intervention
administrative auditée. Après 24 h, les occupants d’un empire oublié affrontent
une seule fois les forces encore présentes, une fois les retours attendus terminés.
Le rapport et les missions affichent l’étape suivante et le résultat.

Deux migrations additives sont requises. Examiner séparément chaque occupation
historique échue. La limite web de 1 Gio, le swap et les contrôles périodiques
restent à activer explicitement. Les risques à relire sont les verrous, le rejeu
des messages en vol et la compatibilité des combats déjà ouverts. Voir les
mesures, les preuves concurrentes et la procédure de retour arrière ci-dessus.
