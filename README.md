# Genesis Reborn

Genesis Reborn est un jeu de stratégie spatiale multijoueur par navigateur. Chaque joueur développe ses colonies, organise sa production et ses recherches, explore la galaxie et conduit des opérations de flotte dans des univers indépendants. L’Alpha sert aussi à observer la progression et les retours des joueurs avant de futures décisions d’équilibrage.

Le [guide de résilience](docs/RESILIENCE.md) décrit le plafond de concurrence Apache en production, la supervision hôte facultative, la reprise des transports et le combat final des occupations JcE.

L’orientation confirmée est une stratégie au rythme modéré ; les durées de progression restent des objectifs à mesurer pendant l’Alpha.

- **Premier démarrage** : [prérequis](#prérequis-locaux), [installation sur une base neuve](#installation-dun-nouveau-développeur) ou [installation mobile](#installer-le-jeu-sur-mobile).
- **Développement** : [commandes quotidiennes](#démarrage-et-travail-quotidien), [tests](#tests-et-qualité) et [contribution](#contribution-et-conventions).
- **Exploitation** : [déploiement](docs/DEPLOIEMENT.md), [sauvegardes et restauration](docs/SAUVEGARDES.md), [surveillance](docs/EXPLOITATION.md).
- **Références** : [index par sujet](docs/README.md), [règles du jeu](docs/REGLES.md), [décisions](docs/DECISIONS.md) et [feuille de route](docs/FEUILLE_DE_ROUTE.md).

## État du projet

Le tableau décrit les parcours du dépôt. Leur disponibilité peut dépendre de l’univers, des droits du compte et de la configuration de l’instance. Les [anciens bilans](docs/archives/README.md) ne prouvent pas qu’une version a été déployée.

| Parcours | Où retrouver les détails |
| --- | --- |
| Développer ses colonies, construire et lancer une recherche commune | [Prérequis par rang](docs/DEBLOCAGES.md), [recettes du catalogue](docs/CATALOGUE_COUTS_RP.md), [unités économiques](docs/UNITES_ECONOMIQUES.md) |
| Explorer la carte, envoyer ou rappeler une flotte | [Navigation intergalactique](docs/NAVIGATION_INTERGALACTIQUE.md), [destinations et stationnement](docs/DESTINATIONS_STATIONNEMENT.md), [flottes entrantes](docs/FLOTTES_ENTRANTES.md) |
| Préparer un combat, surveiller les PNJ ou lire un rapport | [Outils stratégiques](docs/CADRAGE_OUTILS_STRATEGIQUES.md), [combat](docs/REGLES.md#combat), [planètes PNJ](docs/REGLES.md#développement-des-planètes-pnj) |
| Échanger des ressources et jouer en groupe | [Bourses par galaxie](docs/BOURSE_DE_RESSOURCES.md), [guildes et alliances](docs/GUIDE_GUILDES_ALLIANCES.md), [messagerie](docs/MESSAGERIE_MARKDOWN.md) |
| Participer à une campagne ou à un événement | [Campagne pirate](docs/CAMPAGNE_PIRATE_PILOTE_LOCAL.md), [Voraclys](docs/VORACLYS.md), [Northpol](docs/DEFENSE_NORTHPOL.md), [Avent](docs/CALENDRIER_AVENT.md) |
| Gérer un univers, les comptes et les contenus | [Permissions](docs/ADMIN_PERMISSIONS.md), [support](docs/ADMIN_SUPPORT_COMPTES.md), [éditeurs](docs/EDITEURS_ADMIN.md), [Observatoire](docs/OBSERVATOIRE_PERFORMANCE.md) |

Dans les compositions de flotte, **0** à côté de **Max** vide uniquement la quantité du rang choisi. En [campagne pirate](docs/CAMPAGNE_PIRATE_PILOTE_LOCAL.md#choix-de-lescorte), l’escorte partage la limite de l’univers avec les pirates. Les cargos, colonisateurs, satellites et récolteurs d’hydrogène sont exclus de l’escorte. Pour [Voraclys](docs/VORACLYS.md), la préparation affiche la durée de l’aller et l’hydrogène nécessaire à toute la mission avant le devis, avec JavaScript.

Dans Bâtiments et Recherche, ouvrez **Affichage** pour masquer les rangs arrivés à leur plafond. Les extracteurs et la centrale acceptent jusqu’à 50 niveaux en Basique et en Intermédiaire. La [Navigation intergalactique](docs/NAVIGATION_INTERGALACTIQUE.md#progression-et-barème-validé) ouvre les traversées au niveau 1 et les accélère jusqu’au niveau 5, y compris pour les convois de Bourse.

## Installer le jeu sur mobile

Ouvrez le jeu en HTTPS. Dans Chrome sur Android, choisissez l’installation dans le menu ⋮. Dans Safari sur iPhone, touchez **Partager**, **Sur l’écran d’accueil**, puis **Ajouter**, avec **Ouvrir comme app web** activé si cette option est proposée. L’icône Genesis Reborn lance le jeu dans sa propre fenêtre. Jouer nécessite une connexion Internet.

## Voraclys dans Galaxie

Depuis **Événements → Localiser Voraclys dans Galaxie**, ouvrir la fiche du système pour suivre la patrouille ou préparer un assaut si la chasse est ouverte. Une colonie poursuivie apparaît dans **Flottes entrantes**. Les participants consultent leur bilan dans **Rapports → Combat**. Le [guide de Voraclys](docs/VORACLYS.md) détaille les morsures, l’interception, la reconstruction et les réglages administratifs.

## Technologies et versions

Ces versions décrivent les fichiers du dépôt, pas les services en cours d’exécution sur une instance distante.

| Élément | Déclaration ou verrouillage vérifié |
| --- | --- |
| PHP / Composer | `composer.json` annonce PHP `>=8.2`, mais DoctrineBundle verrouillé exige `^8.4` et PHPUnit `>=8.4.1`. Les images fournies utilisent PHP 8.4 et Composer 2. |
| Symfony | Contrainte `7.4.*`, FrameworkBundle verrouillé en `7.4.21`. |
| Doctrine / Twig | ORM `3.7.5`, DoctrineBundle `3.3.2`, Twig `3.30.0` dans `composer.lock`. |
| Interface | Twig, Stimulus `3.2.2`, Webpack Encore `7.2.0` et Babel `8.0.7` verrouillés. |
| Node.js | La CI et l’étape de compilation de l’image utilisent la branche 24. Pour cette branche, les contraintes Encore/Babel demandent au moins 24.11.0. |
| Services Docker | Images MariaDB `11.8`, RabbitMQ `4.3-management-alpine`, Mercure `v0.18`, avec références de digest dans Compose. Le proxy Traefik local est externe au projet. |
| Tests | PHPUnit `13.4.5`, Playwright `1.64.1`, axe et tests Python des scripts. |

Sources : [Composer](app/composer.json), [verrou PHP](app/composer.lock), [npm](app/package.json), [verrou JavaScript](app/package-lock.json), [Docker de développement](docker/dev/Dockerfile), [Docker de production](docker/prod/Dockerfile) et [CI](.github/workflows/ci.yml).

## Prérequis locaux

Le parcours documenté vise Linux ou Debian sous WSL, avec Git, un accès au dépôt et aux registres de dépendances, Docker accessible, le plugin `docker compose`, GNU Make, Bash, Python 3 et les utilitaires GNU utilisés par les scripts, dont `flock`. Utiliser Node **24.11 ou plus récent dans la branche 24**, avec npm. PHP et Composer sont fournis par le conteneur ; ils ne sont pas requis sur l’hôte pour les commandes Make ci-dessous.

Le Compose local attend deux réseaux externes, `traefik_network` et `mail_network`. Il ne crée ni Traefik ni le serveur SMTP : préparer un proxy Traefik avec fournisseur Docker et point d’entrée `web`, ainsi qu’un SMTP de développement joignable. L’exemple mail vise `mailhog:1025` ; adapter `MAILER_DSN` à votre installation. `make doctor` contrôle la présence des réseaux, pas le fonctionnement du proxy ou du SMTP.

## Installation d’un nouveau développeur

Exécuter cette séquence dans un **nouveau clone et une nouvelle base locale** :

```bash
git clone https://github.com/c41m07/genesis-reborn.git
cd genesis-reborn
git switch dev
make configure
```

`make configure` crée `.env` depuis [.env.example](.env.example) s’il manque et génère les secrets privés dans `.env.local`. Il conserve les valeurs existantes et ajoute une clé Mercure si nécessaire. Vérifier ensuite la configuration privée, le SMTP et, si nécessaire, `LOCAL_UID` / `LOCAL_GID` avant de construire l’image.

```bash
make doctor
make validate
make build
make install
make assets
docker compose --env-file .env.local up -d --wait app database rabbitmq mercure
make migrate
make import
make start
```

La première commande de démarrage prépare l’infrastructure et l’application. Les migrations et l’import précèdent le lancement des consommateurs : c’est aussi l’ordre utilisé en CI. `make start` démarre ensuite tous les services ; il n’applique aucune migration et ne charge aucune donnée automatiquement.

Ouvrir [l’adresse locale du jeu](http://genesis-reborn.localhost), puis créer un compte et suivre le lien reçu dans le SMTP de développement. Le proxy doit être configuré pour cette adresse. La base écoute sur `127.0.0.1:3309` par défaut depuis l’hôte ; les conteneurs utilisent `database:3306`.

## Configuration et variables d’environnement

Les fichiers `.env`, `.env.local`, `.env.prod` et les secrets sont exclus par [.gitignore](.gitignore) ; seuls les modèles sont versionnés. Ne pas publier leur contenu. Pour une installation neuve, partir du [modèle serveur](.env.prod.example). Avant une mise à jour, comparer les clés du modèle à celles du fichier privé selon le [guide de déploiement](docs/DEPLOIEMENT.md#mettre-à-jour-la-configuration-de-production).

| Variables | Usage |
| --- | --- |
| `APP_ENV`, `APP_DEBUG`, `APP_SECRET` | Environnement Symfony, débogage et secret applicatif. |
| `DATABASE_URL`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `DB_HOST_PORT` | Connexion MariaDB, secrets du service local et port d’accès depuis l’hôte. |
| `MESSENGER_TRANSPORT_DSN`, `RABBITMQ_PASSWORD` | Transport des traitements asynchrones. |
| `MAILER_DSN`, `MAILER_FROM`, `DEFAULT_URI` | Transport SMTP, expéditeur et URL absolue des liens, notamment ceux des mails. |
| `ADMIN_ACTIVATION_RECOVERY_ENABLED` | Mode de récupération admin éteint par défaut ; exige aussi le garde-fou admin existant et un fournisseur explicitement raccordé, absent du conteneur livré. Voir [la recette et les limites](docs/ADMIN_ACTIVATION_GENERATION.md). |
| `EMAIL_VERIFICATION_MIXED_READER_ENABLED` | Lecteur mixte de confirmation éteint par défaut et indépendant de l’envoi ; schéma versionné requis avant tout usage. Voir [la recette](docs/ADMIN_ACTIVATION_GENERATION.md). |
| `EMAIL_VERIFICATION_VERSIONED_WRITER_ENABLED` | Écrivain versionné d’inscription et de renvoi éteint par défaut. À activer seulement avec le lecteur mixte, un trousseau dédié et un SMTP direct TLS. Voir [le précontrôle et l’arrêt](docs/ADMIN_ACTIVATION_GENERATION.md#branchement-volontaire-de-lémission-publique). |
| `EMAIL_VERIFICATION_ACTIVE_KEY_ID`, `EMAIL_VERIFICATION_KEYS_JSON`, `EMAIL_VERIFICATION_SMTP_DSN` | Paramètres opérateur de l’émission versionnée uniquement, vides par défaut ; aucune valeur à versionner. `php bin/console app:email-verification:check-config` vérifie l’assemblage sans envoyer. |
| `EMPIRE_INACTIVITY_WARNINGS_ENABLED` | Valeur historique en l’absence de choix par univers. Les nouveaux envois exigent un univers autorisé et `--send`. Textes révisés validés et valeur `1` autorisée localement le 8 novembre 2026. Voir [EXPLOITATION.md](docs/EXPLOITATION.md#avertissements-dinactivité-j14j27). |
| `FORGOTTEN_EMPIRES_ENABLED` | Valeur historique du cycle d’inactivité, des vacances, des conversions PNJ et des occupations JcE, en l’absence de choix par univers. Valeur `1` autorisée localement le 8 novembre 2026. |
| `MERCURE_URL`, `MERCURE_PUBLIC_URL` | Adresse interne de publication et adresse accessible au navigateur. |
| `MERCURE_JWT_SECRET`, `MERCURE_JWT_ISSUER` | Signature et émetteur des jetons Mercure. |
| `LOCAL_UID`, `LOCAL_GID` | Identifiants utilisés lors de la construction et par les processus locaux ; défaut 1000. |
| `OPS_ALERT_*` | Activation, destination privée et seuils des alertes. Le [courriel sur les échecs](docs/EXPLOITATION.md#fonctionnement-et-seuils-retenus) détaille les workers et leur dernier échec récent. Envois désactivés par défaut. |

Le déploiement manuel associe le digest à une CI Alpha complète, vérifie la sauvegarde MariaDB avant la maintenance et applique la rotation après le contrôle HTTPS public. Il installe aussi la [sauvegarde quotidienne du VPS à 01 h UTC](docs/SAUVEGARDES.md#sauvegarde-quotidienne-sur-le-vps). [Chaîne de livraison et reprise](docs/DEPLOIEMENT.md#audit-du-7-décembre-2026).

Les variables de l’image et du proxy de production (`APP_IMAGE`, `APP_DOMAIN`, `TRAEFIK_CERTRESOLVER`, `SYMFONY_TRUSTED_PROXIES`) sont documentées dans [DEPLOIEMENT.md](docs/DEPLOIEMENT.md). Les paramètres de sauvegarde sont maintenus dans [SAUVEGARDES.md](docs/SAUVEGARDES.md). Aucun fournisseur SMTP de production ni destinataire privé n’est imposé par ce README.

Les huit fonctionnalités de jeu se choisissent dans **Admin → Univers**, à la création ou dans **Gérer → Règles de jeu**. Un choix enregistré s’applique à cet univers sans modification du fichier d’environnement ni redémarrage. Les cinq anciens paramètres d’ouverture restent des valeurs de repli pour les univers dont le réglage n’a pas encore été enregistré. [Fonctionnalités et valeurs par défaut](docs/REGLES.md#fonctionnalités-par-univers).

## Services Docker locaux

`make start` démarre huit services du jeu. L’application Web utilise `app`, MariaDB utilise `database` et les messages transitent par `rabbitmq`. Le consommateur `worker` traite les missions et les autres actions différées. Le consommateur `simulation-worker` traite les simulations de combat. Le relais `relay` transmet les événements du jeu et `notifier` publie les notifications via `mercure`.

En développement local (`APP_ENV=dev`), ajouter `?_debug_profile=1` à la page à diagnostiquer, par exemple `/carte-v2?_debug_profile=1`. La barre Symfony ouvre le profil de cette requête et le panneau Doctrine détaille les lectures SQL. Une installation existante récupère la dépendance avec `make install-php`. Le bundle est une dépendance Composer de développement. L’image Alpha utilise `--no-dev` et `APP_ENV=prod`. Les [mesures de Galaxie](docs/LATENCE_PARCOURS_JOUEURS.md) ont été prises hors collecte du profiler.

`make test-php` démarre aussi `database-test`, la base PHPUnit en mémoire du profil `test`. Après les essais, `make stop` arrête tous les services du projet, y compris cette base si elle existe. `make down` retire leurs conteneurs et conserve les volumes de données du jeu. Les tests navigateur utilisent un projet Compose temporaire distinct.

Compose génère les noms des conteneurs à partir du projet et du service. Le fichier facultatif `compose.override.yaml`, ignoré par Git, permet de personnaliser ces noms sur le poste de développement.

## Démarrage et travail quotidien

Après l’initialisation : `make start`. Utiliser `make status`, `make logs`, `make stop` pour suivre ou arrêter les services. `make stop` conserve les conteneurs et les données ; `make down` retire les conteneurs du projet et conserve les volumes de données.

| Commande | Fonction |
| --- | --- |
| `make help` | Liste des cibles réellement disponibles dans le [Makefile](Makefile). |
| `make console CMD=about` | Console Symfony dans l’application ; remplacer `about` par la commande voulue. |
| `make shell` | Terminal dans le conteneur applicatif. |
| `make assets` / `cd app && npm run build` | Compilation de production dans `app/public/build/` ; Make reste lancé à la racine. |
| Bootstrap 5.3.9 | Feuille de style locale compilée par Encore avec Sass. La navigation, le compte, l’aide, les interfaces économiques et sociales, Galaxie, Flottes, les rapports de mission et la console d’administration utilisent ses composants et utilitaires. Les écrans couverts figurent dans le [plan Bootstrap](docs/ui-ux/PLAN_BOOTSTRAP.md). |
| `make watch` / `cd app && npm run watch` | Recompilation de développement ; actualiser ensuite le navigateur. |
| `cd app && npm run dev` | Compilation de développement ponctuelle ; `npm run` liste les scripts déclarés. |

Après modification d’un service consommé par les processus persistants locaux, les redémarrer :

```bash
docker compose --env-file .env.local restart worker simulation-worker relay notifier
```

Chaque consommateur publie son propre témoin de santé. Docker vérifie séparément celui des missions et celui des simulations de combat.

Les pages publiques d’accueil, de compte et d’information juridique utilisent l’entrée CSS `public-pages`. Les pages du jeu conservent leurs feuilles de catalogue, de flotte, de wiki et de Bourse. Les deux parcours partagent le socle, le thème Bootstrap et la mise en page générale.

Relancer `make watch` après un changement de configuration Encore pour prendre en compte les nouvelles entrées. Compiler avant les tests navigateur : la compilation remplace les fichiers de `app/public/build/`. Les dépendances et résultats générés (`app/vendor/`, `app/node_modules/`, `app/var/`, `app/public/build/`, `app/test-results/`, `app/playwright-report/`, `output/` et les rapports de couverture) sont ignorés par Git. Les captures conservées comme documentation restent dans `docs/ui-ux/captures/`.

### Analyses économiques sans écriture

Les commandes suivantes utilisent le catalogue de la révision courante, pas les profils des [études archivées](docs/archives/README.md#historique-des-lots).

```bash
make -s console CMD=app:balance:simulate-colonization
make -s console CMD=app:balance:compare-operations
make -s console CMD="app:balance:compare-economy --section=all"
```

## Base de données et données de développement

[Les migrations](app/migrations) décrivent l’évolution du schéma. `make migrate` les applique à la base configurée : utiliser cette commande lors de l’initialisation locale ou après une évolution autorisée du schéma. Sur une base existante, obtenir un accord explicite et vérifier une sauvegarde avant toute migration, restauration ou import. La procédure serveur est distincte.

`make import` importe explicitement les cartes et univers de référence. `make seed-demo` est facultatif et réservé à `APP_ENV=dev` : il crée un compte de démonstration connu, ou conserve le compte existant et son mot de passe. Il ne remplace pas les migrations ni l’import. Les jeux de données de test sont sous [tests/Fixtures](app/tests/Fixtures) et dans les scénarios.

[Le guide des sauvegardes](docs/SAUVEGARDES.md) décrit `make backup`, `make restore`, la conservation de 14 jours par défaut, les contrôles d’échec et la restauration isolée. `make backup-status` consulte l’état sans créer de sauvegarde. `make test-backup` vérifie les comptes et la progression sur deux instances jetables distinctes.

## Tests et qualité

Le [suivi Rework V1](docs/REWORK_V1.md) décrit le chantier local de nettoyage,
ses mesures et ses vérifications. Les pages de colonie préparent uniquement le
catalogue affiché ; le guide technologique prépare son arbre séparément.
Les actualisations des colonies et de Flottes rendent des fragments partagés,
transmis en JSON compact et compressé lorsque le navigateur l’accepte.
Les contrôles de fiabilité comprennent des dépenses et des fins de commande
réellement concurrentes, avec deux connexions attendant le même verrou.
Pour les parcours navigateur, la préparation de la base jetable possède un
budget distinct de 60 secondes ; le délai du parcours reste de 60 secondes
(hors scénarios disposant déjà d’un délai spécifique). Les consommateurs sont
arrêtés avant la reconstruction du schéma, puis leur disponibilité est vérifiée.
Le rapport joint les durées de ces étapes. Le profil navigateur limite aussi
les schedulers RabbitMQ du serveur et de ses outils CLI, sans modifier le profil
habituel ou de production.

Pendant le développement, lancer les contrôles locaux adaptés au changement et `git diff --check` avant commit ou push. Une branche de travail peut être poussée sans exécuter toute la suite ; signaler les échecs et vérifications restant à faire.

Ouvrir les PR vers `dev` et `alpha` en brouillon pendant le développement : une CI légère contrôle le diff, Compose, PHP/Twig/YAML et le conteneur Symfony, compile les assets et lance les tests Python, sans base ni migration. Le passage en « prête à relire » lance la CI complète, obligatoire sur la dernière version avant fusion. Toute correction d’une PR prête relance la suite complète ; repasser en brouillon si le développement reprend. Les cinq contrôles complets requis ne sont pas créés par la CI légère.

Pendant la CI, le travail peut continuer sur un lot indépendant, avec une autre branche issue de `dev` actualisée. Préserver la branche testée ; les lots dépendants attendent son intégration. Les push seuls sur une branche de travail ou sur `dev` ne lancent pas de CI. Les push sur `alpha` lancent la CI complète. Le lancement manuel permet de choisir une catégorie ou la suite complète. Seule cette dernière peut publier sur une branche de livraison. Les [règles GitHub à vérifier pour protéger `dev`](docs/DEPLOIEMENT.md#protection-de-dev) sont distinctes du workflow.

La CI complète affiche un job de qualité et de compilation, cinq jobs PHPUnit
(Unitaires, Services, Contrôleurs, Intégration et schéma MariaDB, Rendu Twig),
un job de sauvegarde et restauration, et quatre catégories navigateur (Audits
d’interface, Administration, Empire et progression, Flottes et interactions).
Chaque catégorie se répartit en un à quatre jobs parallèles selon la durée estimée de ses fichiers. Chaque job navigateur restaure une copie de la même base
synthétique préparée une fois pour le commit. Les cinq contrôles GitHub
obligatoires valident le résultat de tous ces jobs avant fusion.

Pour reproduire les six contrôles localement, préparer Chromium depuis `app/` avec `npx playwright install --with-deps chromium`, puis lancer depuis la racine :

```bash
make validate
make lint
make test
make assets
BROWSER_PERSISTENCE=1 make test-browser
git diff --check
```

- `make assets` compile les assets de production en lançant `npm run build` depuis `app/`. Les layouts Twig chargent les styles de carte et d’administration dans leur rubrique. Stimulus charge les contrôleurs de la carte interactive et de l’arbre technologique à leur apparition.
- `make validate` valide le Compose local et le Compose de production avec son modèle, sans afficher les secrets.
- `make lint` contrôle PHP, Twig, YAML, le conteneur Symfony et le schéma Doctrine de la base configurée.
- `make lint-static` reprend les contrôles de `make lint` sans la validation du schéma SQL ; il peut s’exécuter sans base via un conteneur ponctuel, comme dans la CI légère.
- `make test` utilise `database-test` et `genesis_v2_test` en mémoire, un transport Messenger en mémoire et un transport mail nul ; il lance aussi les tests Python des sauvegardes. Lancer une seule suite PHP à la fois sur cette base. PHPUnit est limité à 512 Mo pour ce seul processus, sans changer PHP pour le jeu.
- `make test-php PHP_TEST_PATH=tests/Controller/PageSqlBudgetTest.php` vérifie les [budgets SQL des pages](docs/LATENCE_PARCOURS_JOUEURS.md), avec un scénario de 100 joueurs disposant chacun de 20 colonies.
- `make test-http-load` mesure la [charge HTTP simultanée](docs/LATENCE_PARCOURS_JOUEURS.md) sur dix parcours. Il exige l’image locale, les dépendances PHP de développement et les assets compilés. Exécuter seul sur une machine disponible. Le banc crée puis retire une pile Docker et sa base synthétique.
- `make test-http-load LOAD_ARGS=--isolate` ajoute des vagues distinctes sur Messages, Mes colonies, Guildes et Bourse. `make test-http-load LOAD_ARGS="--active 100"` ou `make test-http-load LOAD_ARGS="--active 200"` mesure les consultations pendant les livraisons de constructions, recherches et flottes. Chaque compte possède vingt colonies. Le mode actif utilise son propre RabbitMQ, son relais et son worker.
- `make test-php PHP_TEST_PATH=tests/Twig` lance une famille PHPUnit. `make test-python` lance les tests des scripts de sauvegarde.
- `make test-browser BROWSER_ARGS=--project=audits` sélectionne les audits d’interface.
- `make test-browser` prépare un projet Docker et une base jetables propres à l’exécution. `BROWSER_PERSISTENCE=1` ajoute la persistance temporaire nécessaire aux essais de redémarrage complet ; les volumes sont retirés en fin de test. Les mails et alertes externes y sont neutralisés. Chromium et le client HTTP Node de Playwright résolvent le nom propre au projet sur `127.0.0.1` pendant la recette. Le script npm `test:browser` seul ne prépare pas cet environnement.
- `make verify-install` prépare une installation temporaire, réinstalle les dépendances et vérifie que le compte démo et sa participation active sont conservés après redémarrage, avant de rejouer le seed et l’import. Son existence ne vaut pas preuve d’une exécution récente ; consulter le suivi pour les commandes réellement exécutées.

La réception SMTP réelle, la configuration et les parcours sur l’Alpha, la planification des sauvegardes et le stockage distant restent à vérifier sur serveur. Les essais perturbateurs utilisent les instances locales isolées. Les mesures d’équilibrage, les tests de charge et la revue d’accessibilité exhaustive restent ouverts ; les contrôles ciblés avec axe ne constituent pas une certification RGAA.

## Organisation des fichiers

```text
app/       sources, configuration Symfony, templates, assets, public,
           migrations, tests, manifestes/verrous et outils applicatifs
docker/    Dockerfiles, Apache et définitions Compose
docs/      règles, décisions, exploitation, conception et historique
scripts/   outils du dépôt, sauvegarde, déploiement et vérification
var/       archives opérationnelles privées (ignorées)
.github/   CI et déploiement
```

Les quatre fichiers Compose de base à la racine sont des liens vers `docker/`.
Les commandes existantes continuent de fonctionner depuis la racine ; les chemins
Compose sont relatifs à celle-ci. Pour viser directement `docker/compose.yaml`,
ajouter `--project-directory .`. Projets, réseaux et volumes gardent leurs noms.

Les modèles et secrets d’environnement restent à la racine pour Compose et Symfony.
`make configure` prépare les liens locaux `app/.env` et `app/.env.local` ; Compose
monte ces fichiers en lecture seule. Le runtime est dans `app/var/`, les sauvegardes
dans `var/backups/`. Les ressources de conception sont sous `docs/artwork/`,
les images servies sous `app/public/`. Le wiki lit les sources uniques de `docs/`,
montées en lecture seule en développement et copiées dans `/docs` en production.

## Exécution des grands combats

Les images Docker de développement et de production compilent le moteur C++20
avec zlib au moment de la construction et ne gardent pas le compilateur dans
l’image finale. En local, reconstruire l’image avec `make build` puis appliquer
les migrations sur la base de test avant de lancer un grand combat. Le moteur
historique reste en place pour les petits combats et pour les anciens rapports.

Les fragments du point de reprise sont stockés dans MariaDB, dans la même
transaction que le round et le prochain message. Ils sont retirés quand le
rapport final est écrit. Le JSON de l’événement ne contient que leurs références
et les compteurs du rapport. Un paquet RabbitMQ n’embarque ni les états d’unités
ni les fragments. Ne pas revenir à une version antérieure du moteur en cours
de combat pendant qu’il reste des points de reprise compacts en attente.

Voir aussi [la compilation locale et les tests de parité du moteur natif](app/native/README.md).

## Architecture générale

- `app/src/Controller/`, [templates/](app/templates) et [assets/](app/assets) : requêtes HTTP, rendu Twig et comportements Stimulus ; [public/](app/public) sert les fichiers accessibles au navigateur.
- `app/src/Service/`, `app/src/Entity/`, `app/src/Repository/` et `app/src/Manager/` : logique de jeu, données Doctrine et transactions.
- [config/game/](app/config/game) et [config/universes/](app/config/universes) : catalogues, règles configurées et données d’univers ; les décisions produit restent dans la documentation de référence.
- [compose.yaml](docker/compose.yaml), point d’entrée vers [docker/compose.yaml](docker/compose.yaml) : application PHP/Apache, MariaDB, RabbitMQ, Mercure, consommateurs `worker` et `simulation-worker`, relais `relay` et notificateur `notifier` ; Traefik et SMTP locaux sont fournis séparément.
- Le relais de gameplay actualise aussi les classements chaque jour à 00 h et 12 h, heure de Paris, dans la table `leaderboard_snapshot`. La migration `Version20261110010000` crée cette table sans modifier les données de jeu existantes. Après migration et déploiement, redémarrer le relais pour charger ce traitement ; aucune nouvelle crontab n’est nécessaire. Le premier calcul fournit la référence, sans évolution. Si le relais est arrêté à l’échéance, sa reprise ou la première lecture calcule l’état alors disponible, avec son heure réelle : les jours manqués ne sont pas reconstitués.
- Les événements persistés dans l’outbox sont transmis aux traitements asynchrones et aux notifications ; les files et états serveur permettent la progression sans navigateur ouvert.
- [scripts/](scripts) : configuration, exploitation et validations isolées ; [tests/](app/tests) : tests PHP, scripts et parcours Playwright.

## Accueil public et référencement

Les visiteurs disposent d’un accueil public sur `/` ; les joueurs connectés
conservent l’accès à leur colonie. Titres, descriptions, URL canoniques, Open Graph,
robots.txt et sitemap.xml sont générés côté serveur. Le sitemap référence l’accueil,
l’inscription et les quatre pages juridiques publiques ; la connexion reste en `noindex`.
`DEFAULT_URI` doit correspondre à l’origine HTTPS réelle ; voir [SEO et Search Console](docs/REFERENCEMENT.md).

## Pages juridiques

L’inscription indique que le jeu s’adresse aux personnes de 15 ans et plus. L’administrateur peut consulter les CGU alpha-1 validées pour les nouveaux comptes dans **Exploitation → Brouillons juridiques → CGU** (`/admin/juridique/cgu`). La case obligatoire s’active sur chaque instance après préparation de la base. [Version, prérequis et contrôle de l’activation](docs/BROUILLONS_JURIDIQUES.md#acceptation-à-linscription).

Le nom public de l’éditeur et du responsable des données se renseigne avec `LEGAL_PUBLISHER_NAME` dans `.env.local` (local) ou `.env.prod` (serveur), hors Git. En son absence, les pages restent disponibles et signalent l’identité manquante. Adresse et téléphone de publication restent à compléter ; ne pas annoncer une conformité juridique sur la seule présence de ces pages.

## Documentation de référence

[docs/README.md](docs/README.md) oriente vers une référence par sujet :
règles et décisions, feuille de route, architecture, exploitation, déploiement/sauvegardes,
SEO, interface et données d’équilibrage. Les anciens bilans et leur contexte
restent accessibles depuis [l’index des archives](docs/archives/README.md).

Le [guide technique du worker et du notifier](docs/WORKER_NOTIFIER.md) détaille
la chaîne outbox → RabbitMQ → traitements métier → Mercure, les transactions,
les contrats de messages, les abonnements privés et les scénarios de panne.

Le wiki utilise les sources `docs/wiki.json`, `docs/REGLES.md` et
`docs/DECISIONS.md`. Les administrateurs peuvent aussi ouvrir le [guide des éditeurs](docs/EDITEURS_ADMIN.md) depuis le wiki ou le panneau Contenus du jeu. `/wiki` ouvre l’accueil, `/wiki/chapitres/{chapter}` une page
de lecture et `/wiki/recherche?q=…` la recherche globale. Premiers pas, règles,
formules et exemples restent accessibles au clavier et sans JavaScript. Les
paramètres historiques `?chapter=` et `?q=` gardent une redirection utilisable ;
les anciennes ancres sont orientées côté navigateur ou repèrent les cartes de
chapitres dans l’accueil natif. Les PDF d’origine et leurs extractions textuelles sont
conservés ; les libellés du catalogue restent dans `docs/CATALOGUE_LABELS.csv`.

## Contribution et conventions

Lire [AGENTS.md](AGENTS.md), examiner l’état Git et préserver les changements présents. Partir de `dev` à jour, choisir le [préfixe de branche adapté au lot](AGENTS.md#branches-livraison-et-ci) et ouvrir une PR en brouillon vers `dev`. Utiliser des commits courts et explicites en français, des noms de variables en anglais et les conventions du code existant.

Mettre à jour le README dans le même lot lorsque changent l’architecture, les dépendances, les commandes ou les fonctionnalités documentées. Ne pas changer les règles ou l’équilibrage sans décision explicite, et conserver les logos et SVG d’identité. Distinguer dans chaque livraison ce qui a été vérifié localement, validé en CI, intégré à `dev` et effectivement déployé.
