# Latence des parcours et budgets SQL

## Concurrence et livraison des files — 20 décembre 2026

### Effet des deux changements

La référence est `4c226663`. Sur les pages qui synchronisent les files, deux empires peuvent maintenant lire le même univers en parallèle. Le verrou de participation reste exclusif. Si une échéance ou une recherche à démarrer exige le traitement complet, la consultation reprend les verrous exclusifs et revérifie les droits. Le [détail des garanties](ARCHITECTURE.md) décrit également la capture des déblocages, maintenue même sur une file vide.

`PageSqlBudgetTest` couvre les 125 URL et variantes de la campagne Doctrine ci-dessous avec les mêmes profils, le même débogage et le même protocole. Sur quatorze parcours sans commande échue, la lecture groupée économise 4 commandes à une colonie, 15 à douze et 23 à vingt. Les totaux à chaud passent de 3 749 à 3 693, de 3 951 à 3 741 et de 4 507 à 4 185 pour les seules URL joueur. Les autres comptes de commandes restent stables. Le budget de croissance entre une et douze colonies autorise quatre commandes supplémentaires, sans supplément par planète.

| Parcours à 20 colonies | Commandes avant → après | SQL (ms) | Serveur (ms) |
| --- | ---: | ---: | ---: |
| Vue générale | 129 → 106 | 44 → 54 | 91 → 130 |
| Ressources | 54 → 31 | 17 → 14 | 39 → 40 |
| Bâtiments | 106 → 83 | 44 → 42 | 269 → 292 |
| Arbre technologique | 99 → 76 | 40 → 39 | 150 → 201 |
| Flottes | 100 → 77 | 43 → 46 | 94 → 98 |
| Boîtes | 107 → 84 | 36 → 67 | 75 → 170 |
| Classement, témoin inchangé | 82 → 82 | 46 → 97 | 229 → 500 |

Les temps des séries successives varient fortement, y compris sur le témoin. En HTTP sans débogage, les cinq vagues mixtes à 100 sessions donnent successivement 191, 0 et 0 attentes de lignes InnoDB pour la référence, le verrou partagé seul et les deux changements. Le p95 passe de 4,07 à 5,39 puis 6,49 s. Ces séries établissent la réduction de contention. Elles ne démontrent aucun gain de latence.

### Comparaison alternée à 100 sessions

Le [relevé de concurrence](audits/concurrence-2026-12-20.csv) contient 9 500 GET chronométrés, tous HTTP 200. Pour le total, compter les lignes de parcours `mixte` et les séries `isole`. Les autres lignes détaillent les mêmes vagues par URL. Une cellule vide indique une donnée non mesurée.

Pour réduire le biais de charge de l’hôte, deux serveurs Apache locaux ont utilisé la même base de 100 empires et les sources respectives de la référence et du candidat. Après connexion et chauffe de chaque serveur, huit paires de vagues de 100 sessions alternent l’ordre des versions. Les deux vagues d’une paire répartissent les mêmes joueurs sur les mêmes dix destinations. Ce contrôle complémentaire a été réalisé séparément des commandes Makefile. Les valeurs sont les médianes des huit indicateurs par version, sauf les attentes qui sont cumulées.

| Indicateur | Avant | Après |
| --- | ---: | ---: |
| Attentes de lignes InnoDB | 299 | 0 |
| Temps d’attente cumulé | 288,12 s | 0 s |
| Médiane HTTP | 3,27 s | 3,18 s |
| p95 HTTP | 5,23 s | 4,72 s |
| Réponses par seconde | 18,25 | 19,93 |

Le p95 baisse dans six paires sur huit. Les médianes de Flottes (4,25 → 2,34 s), de la vue générale (4,32 → 3,22 s), de Bâtiments (4,62 → 3,96 s) et de Technologies (4,12 → 3,12 s) baissent. Quatre autres parcours ralentissent en charge mixte, soit la Bourse (2,30 → 3,02 s), la carte V2 (2,73 → 3,54 s), le classement (3,40 → 3,76 s) et Mes colonies (2,54 → 2,88 s). Chaque destination ne représente que dix GET par vague. Ces écarts appellent une mesure sur un hôte stable.

### Diagnostic de quatre pages à 100 sessions

`make test-http-load LOAD_ARGS=--isolate` ajoute cinq vagues par page après les paliers mixtes. Chaque ligne représente 500 GET à chaud avec vingt colonies par joueur. Aucune attente de verrou de ligne InnoDB n’a été observée sur ces quatre séries, avant comme après.

| Page | Médiane après (s) | p95 après (s) | CPU Apache et PHP (ms/GET) | CPU MariaDB (ms/GET) |
| --- | ---: | ---: | ---: | ---: |
| Messages | 3,23 | 4,50 | 276 | 49 |
| Mes colonies | 3,17 | 4,08 | 296 | 49 |
| Guildes | 2,90 | 3,84 | 263 | 44 |
| Bourse | 2,71 | 3,73 | 251 | 46 |

Le temps processeur est estimé par différence des compteurs `cpu.stat` de chaque conteneur, divisée par le nombre de GET. Il inclut l’activité de fond et les relevés. Le coût processeur du serveur web est environ six fois celui de la base. Pour distinguer attente avant traitement, préparation Symfony, hydratation Doctrine et rendu Twig, il reste à profiler ces étapes séparément. Ces résultats ne permettent pas d’attribuer les secondes d’attente à une requête SQL particulière.

### Constructions, recherches et missions pendant les consultations

Exécuter séparément `make test-http-load LOAD_ARGS="--active 100"` puis `make test-http-load LOAD_ARGS="--active 200"`. Le banc prépare par les services métier une mine de métal 10 → 11, une recherche et un stationnement de deux transports par joueur. Sur la base jetable uniquement, il recale les échéances et les messages associés entre 5 et 14 secondes après la chauffe. Un relais outbox, RabbitMQ et un consommateur Messenger fonctionnent pendant les cinq vagues mixtes. Les ordres sont préparés avant les vagues. Les requêtes HTTP chronométrées sont des consultations, sans rafale de soumissions POST.

| Joueurs | Planètes | HTTP 200 | Médiane | p95 | Maximum | Réponses/s | Attentes InnoDB | Attente cumulée |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 2 000 | 500/500 | 3,53 s | 5,79 s | 8,14 s | 17,5 | 290 | 259,44 s |
| 200 | 4 000 | 1 000/1 000 | 8,99 s | 13,52 s | 17,29 s | 13,9 | 598 | 1 887,57 s |

Tous les clients avaient démarré avant la première réponse de chaque vague. Le premier classement, hors vagues, prend 6,79 puis 19,15 s. Au contrôle suivant les vagues, il reste respectivement 22 et 62 ordres, 68 et 140 vols. Après traitement, chaque univers compte une mine améliorée, une recherche acquise et un rapport de stationnement par joueur. Aucun ordre, vol en transit ou message outbox de file ou de flotte ne subsiste. Les compteurs de traitement et de publication ne signalent aucune erreur. Les 355 puis 664 exécutions Messenger incluent les autres travaux déclenchés.

Avec les écritures, l’attente cumulée augmente plus vite que le volume de requêtes. Les compteurs couvrent toutes les tables et des attentes simultanées. Isoler les verrous par traitement et mesurer le retard entre échéance et livraison avant d’envisager un changement des transactions d’écriture. Les mesures locales ne prédisent pas la capacité du VPS. Mémoire par requête, volume réseau et rendu navigateur sous charge non mesurés. Un retour au code précédent ne nécessite aucune reprise de données.

## Doctrine, prérequis et charge simultanée — 20 décembre 2026

### Coût d’une visite

Le [relevé des 125 URL et variantes](audits/doctrine-2026-12-20.csv) distingue le code de référence `4d722cca`, la lecture des niveaux sans chargement de tous les objets bâtiment et la version incluant aussi la préparation des prérequis. Les trois séries utilisent le même test `PageSqlBudgetTest` en mode `PAGE_SQL=measure`, PHP 8.4.26, MariaDB 11.8 et le noyau Symfony de test avec débogage. Le fichier conserve le premier passage puis la médiane des cinq suivants, le temps SQL, le temps serveur et les octets du corps de réponse. Les onze pages publiques, visitées avant inscription, ne figurent qu’une fois par version. Le temps de rendu navigateur et la mémoire par URL ne sont pas mesurés.

Chaque cellule de temps cumule les médianes à chaud pour une visite de chaque URL du profil. Les nombres médians de commandes MariaDB restent identiques pour chaque URL. Les gains portent essentiellement sur les traitements PHP.

| Profil | URL | Commandes | SQL avant → après (ms) | Serveur avant → niveaux seuls → avec prérequis (ms) |
| --- | ---: | ---: | ---: | ---: |
| Public | 11 | 0 | 0 → 0 | 41 → 62 → 37 |
| Joueur, 1 colonie | 60 | 3 749 | 1 200 → 1 223 | 3 058 → 3 125 → 3 047 |
| Joueur, 12 colonies | 60 | 3 951 | 1 326 → 1 269 | 3 561 → 3 602 → 3 338 |
| Joueur, 100 empires de 20 colonies | 69 | 4 507 | 1 503 → 1 459 | 4 541 → 4 136 → 3 936 |
| Administration, 1 empire de 12 colonies | 36 | 315 | 91 → 104 | 386 → 433 → 442 |
| Administration, 100 empires de 20 colonies | 45 | 414 | 146 → 132 | 626 → 605 → 552 |

Le premier classement du grand univers passe de 7 418 à 5 275 puis 3 433 ms pour 3 500 commandes à chaque étape. Le temps SQL vaut respectivement 966, 917 et 936 ms. À chaud, la vue générale passe de 107 à 76 ms, les bâtiments de 188 à 152 ms, les technologies de 148 à 124 ms et les flottes de 82 à 64 ms. Plusieurs résultats augmentent, dont Premiers pas de 50 à 64 ms, la fiche administrative du joueur de 42 à 59 ms et la carte V2 de 88 à 92 ms. Les séries courtes et la variabilité SQL ne permettent pas d’attribuer tous les écarts au code.

### Reproduire les vagues HTTP

Après la configuration locale, préparer au besoin l’image avec `make build`, les dépendances avec `make install` et les assets avec `make assets`. Lancer `make test-http-load` seul sur une machine disponible. Le [script Python](../scripts/test_http_load.py) démarre Apache et MariaDB sur un projet Compose aléatoire. Le seul port publié écoute sur la boucle locale. La [préparation PHP](../app/tests/Support/http_load.php) refuse une base non vide et vérifie les 100 comptes de 20 colonies. Les 2 000 colonies ont chacune trois bâtiments basiques de niveau 10. Les identifiants de connexion sont éphémères. La pile est retirée en fin d’essai, y compris si un contrôle échoue.

Les 100 utilisateurs se connectent par le formulaire puis ouvrent leur profil pour vérifier leur identité. Le premier classement est mesuré séparément, après connexion. Pour chaque palier de 10, 50 ou 100 sessions distinctes, une vague chauffe les pages, puis cinq vagues démarrent sur une barrière commune. Chaque session envoie un GET par vague sans temps de réflexion. Les destinations tournent entre vue générale, bâtiments, technologies, flottes, carte V2, Bourse, guildes, messages, colonies et classement. Le client lit le corps entier sans suivre les redirections. Un échec HTTP, une réponse vide en charge ou une erreur de transport fait échouer le banc.

Le débit divise le nombre de réponses par la somme des durées des vagues. Le p95 est le temps sous lequel arrivent 95 % des réponses. `depart_ms` mesure le plus grand écart entre départs et `en_vol_min` le nombre minimal de requêtes déjà parties à la première réponse. Les compteurs globaux InnoDB sont relevés après la chauffe et à la fin de chaque palier sur la base dédiée. Les attentes se chevauchent, leur somme peut dépasser le temps écoulé.

### Résultats de charge

Le [détail des vagues et des dix parcours](audits/charge-http-2026-12-20.csv) regroupe trois séries alternées avant et après sur Docker local, avec 12 processeurs logiques, l’image PHP Apache de développement, `APP_ENV=prod` et le débogage coupé. La référence reprend les sources PHP de `4d722cca` avec le même banc. Chaque valeur du tableau est la médiane des trois mesures du palier, y compris pour les p95 et les maxima. Les 4 800 GET chronométrés ont renvoyé un corps non vide avec HTTP 200. La médiane du premier classement passe de 6 617 à 3 131 ms.

| Sessions | GET par série | Médiane (ms) | p95 (ms) | Maximum (ms) | Réponses/s |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 10 | 50 | 220 → 209 | 379 → 307 | 404 → 343 | 26,0 → 32,0 |
| 50 | 250 | 821 → 850 | 1 443 → 1 214 | 1 732 → 1 368 | 33,6 → 41,1 |
| 100 | 500 | 1 553 → 1 735 | 2 940 → 2 477 | 3 227 → 2 732 | 32,3 → 39,3 |

Sur les trois séries finales, les 100 requêtes de chaque vague sont parties avant la première réponse, avec au plus 86 ms entre les départs. Le débit plafonne dès 50 sessions sur ces paliers. À 100, les temps médians de la vue générale (2 354 → 1 960 ms), des bâtiments (2 372 → 2 211), des technologies (2 465 → 2 079) et des flottes (2 224 → 2 023) diminuent. Ceux de la carte, de la Bourse, des guildes, des messages, des colonies et du classement augmentent. La liste des colonies passe de 876 à 1 513 ms et son p95 de 2 006 à 2 161 ms. Ces mesures décrivent la charge mixte pendant des rafales synchronisées. Elles ne suffisent pas à attribuer un ralentissement à une requête donnée.

**Attentes en base.** La première référence précède le relevé du chevauchement. Pendant la deuxième paire d’essais, un sondage séparé des tables `INNODB_LOCK_WAITS` et `INNODB_LOCKS` relève jusqu’à 24 transactions distinctes en attente d’un verrou exclusif sur la clé primaire de `universe` après optimisation. La troisième paire inclut les compteurs du script. Sur les 500 GET à 100 sessions, les attentes de lignes passent de 193 à 188 et leur durée cumulée de 217,33 à 130,66 s. Ces compteurs couvrent toutes les tables. `QueueService::synchronize` appelle `ActionGuard::lockMembershipForProcessing` avant la capture et la vérification des colonies. Cette première campagne conservait les verrous d’origine. La campagne de concurrence en tête de document détaille les changements suivants.

Cette première campagne exclut les connexions du chronométrage, le JavaScript, les ressources statiques, les workers, le temps de réflexion et les actions concurrentes d’écriture des joueurs. Le débit mesuré en local ne prédit pas la capacité du VPS. Les budgets SQL et les tests de comportement sont les garde-fous en CI. Les durées locales servent au diagnostic. Aucun changement de schéma ni de format persistant n’est nécessaire pour revenir au code précédent.

## Budgets SQL des pages — 20 décembre 2026

L’inventaire des contrôleurs enregistre 194 routes applicatives acceptant GET. Les 192 du noyau de test sont complétées par le dossier pirate et son rapport de reconnaissance, disponibles en développement et en production. La comparaison porte sur un cas par route et quatre onglets supplémentaires. Elle comprend des pages, des fragments, des fichiers et des réponses JSON.

- Le [relevé principal](audits/sql-pages-2026-12-20.csv) contient 106 URL ou variantes, soit 102 routes distinctes. Il couvre 11 URL publiques, 60 côté joueur et 35 côté administration. Il sépare le premier passage de la médiane des cinq suivants.
- Le [relevé complémentaire](audits/sql-fiches-2026-12-20.csv) couvre les 92 autres routes sur le grand univers. Les noms et les chemins remplacent les liens privés. Le statut est identique avant et après sur chaque passage. Sur les deux séries réunies, 189 routes répondent en 200, quatre redirigent comme prévu et la page d’accès refusé renvoie 403.
- Le [test HTTP permanent](../app/tests/Controller/PageSqlBudgetTest.php) vérifie 125 URL ou variantes, dont les 106 initiales et 19 cas ajoutés après l’inventaire. Les autres cas du relevé complémentaire ont été exercés séparément. La couverture des routes ne garantit pas celle de toutes leurs combinaisons de paramètres, de droits ou d’états. Les soumissions POST restent hors de ce relevé.

### Résultat selon la taille de l’univers

Somme des médianes à chaud pour une visite de chaque parcours du profil. Les 11 URL publiques restent à zéro commande SQL. Sur chaque profil joueur, 54 des 60 parcours exécutent moins de commandes, les six autres restent stables. En administration, le gain se concentre sur les deux pages de statistiques.

| Profil | Commandes SQL | Temps SQL cumulé | Temps serveur cumulé |
| --- | ---: | ---: | ---: |
| 1 joueur, 1 colonie | 4 098 → 3 749 | 1 214 → 1 304 ms | 2 906 → 3 350 ms |
| 1 joueur, 12 colonies | 4 456 → 3 953 | 1 363 → 1 243 ms | 3 534 → 3 267 ms |
| 100 joueurs de 20 colonies | 5 619 → 4 016 | 1 557 → 1 223 ms | 4 393 → 3 654 ms |
| Administration, 12 colonies | 525 → 293 | 137 → 73 ms | 430 → 310 ms |
| Administration, 2 000 colonies | 803 → 333 | 204 → 90 ms | 524 → 338 ms |

Une seconde série sur le petit univers, en mesurant la version optimisée en premier, retrouve exactement les mêmes nombres de commandes. À une colonie, le cumul serveur passe cette fois de 2 728 à 2 642 ms et le SQL de 1 136 à 1 076 ms. Le sens de la variation change entre les séries, donc aucun gain de durée fiable sur ce profil. À douze colonies, le cumul serveur passe de 3 492 à 3 102 ms dans cette seconde série.

Le recalcul des scores reste à environ 7,5 s malgré 2 505 commandes économisées. Le temps hors exécution SQL domine encore cette ouverture. La synchronisation conserve les 2 000 lectures verrouillées des planètes.

### Résultats sur 100 joueurs de 20 colonies

Les durées sont en millisecondes. La ligne de recalcul porte sur un premier passage par version. Les autres lignes utilisent les médianes à chaud.

| Parcours | Commandes SQL | Temps SQL | Temps serveur |
| --- | ---: | ---: | ---: |
| Registre | 100 → 74 | 30.0 → 21.2 | 76.7 → 58.8 |
| Vue générale | 178 → 129 | 41.7 → 33.9 | 105.6 → 89.7 |
| Bâtiments | 161 → 106 | 41.2 → 31.5 | 195.8 → 187.6 |
| Flottes | 149 → 100 | 40.5 → 27.4 | 110.3 → 74.1 |
| Galaxie V2 | 93 → 87 | 31.4 → 26.8 | 93.7 → 79.9 |
| Bourse | 99 → 74 | 28.8 → 20.1 | 60.7 → 43.1 |
| Guilde | 98 → 73 | 26.7 → 22.5 | 57.4 → 48.0 |
| Premiers pas | 95 → 70 | 25.2 → 23.0 | 50.8 → 48.3 |
| Classement | 87 → 82 | 40.9 → 35.9 | 313.9 → 258.6 |
| Classement avec recalcul | 6005 → 3500 | 1402.2 → 975.8 | 7529.3 → 7500.8 |
| Mesures administratives | 278 → 43 | 76.7 → 17.6 | 127.0 → 38.6 |

### Fiches et parcours complémentaires

Sur les 92 routes supplémentaires, la somme des médianes à chaud passe de 4 427 à 3 253 commandes. Trente-neuf routes en exécutent moins et 53 restent stables. Les temps cumulés passent de 1 201 à 970 ms pour le SQL et de 2 764 à 2 439 ms pour le serveur. Une baisse du nombre de commandes ne garantit pas une baisse du temps de réponse de chaque fiche. Le projet de guilde passe par exemple de 100 à 75 commandes et de 55 à 63 ms.

| Parcours | Commandes SQL | Temps serveur à chaud |
| --- | ---: | ---: |
| Fiche administrative du joueur, Hall actif | 204 → 23 | 98,7 → 36,5 ms |
| Abandon de colonie, affichage de la confirmation | 177 → 129 | 94,7 → 80,9 ms |
| Devis de flotte | 172 → 124 | 101,1 → 86,7 ms |
| Aperçu d’annulation en file | 164 → 116 | 93,8 → 77,8 ms |
| Rapport de combat | 127 → 103 | 76,6 → 71,9 ms |
| Campagne pirate | 112 → 87 | 60,4 → 58,9 ms |

La fiche administrative exécutait `ResourceService::snapshot` pour chaque planète. Le traçage identifie vingt séries de lectures des niveaux, ressources, unités et files. Les lectures de guilde, de carburant réservé, de bonus, d’événements et de vacances se répétaient également. `AdminPlayerController::show` sélectionne désormais les planètes de chaque participation dans son univers, dans l’ordre des identifiants. `individualSnapshots` réutilise les lectures par propriétaire et conserve la capacité initiale du Hall pour chaque projection indépendante. Sans Hall, la fiche passe de 184 à 22 commandes sur vingt colonies. Le plafond de 28 laisse cinq commandes au-delà des 23 mesurées avec Hall.

Les cas complémentaires proviennent d’une campagne ponctuelle sur une copie isolée de l’application. Les données synthétiques incluent un Hall actif, des ordres en attente, des rapports privés, des images, un bonus temporaire, des événements et des brouillons en session. La création de guilde utilise un autre commandant sans guilde. Le devis est rejoué séparément avec la nouvelle clé délivrée à chaque consultation. La campagne et les deux rapports pirates utilisent un noyau Symfony `dev` avec client de test, session isolée et la même base PHPUnit. Le refus du rapport de campagne sous `test` est exclu de la comparaison. L’horloge de ces trois parcours est celle du noyau de développement. Les données de préparation spécifiques à cette campagne ponctuelle ne sont pas incluses dans le test permanent.

### Diagnostic initial du premier classement avant optimisation Doctrine

Trois passages instrumentés séparément dans `DailyLeaderboard::refresh` attribuent 6,07 à 6,23 s au rattrapage des files des 100 empires et 0,24 à 0,28 s aux totaux des scores. Ces durées internes ne couvrent pas la page entière. Le calcul des changements Doctrine lors des validations successives occupe 2,70 à 2,81 s du rattrapage. Le nombre d’objets suivis passe de 293 après le premier empire à 8 609 après le dernier. Une mesure détaillée attribue aussi 2,19 s à la capture des déblocages du catalogue.

Une expérience hors du code livré a limité la lecture des bâtiments aux identifiants, types, rangs et niveaux pendant cette boucle. Sur trois exécutions par version en alternant l’ordre, la médiane du recalcul interne passe de 6,74 à 5,16 s et les objets suivis en fin de boucle de 8 609 à 2 609. Les contenus des classements joueur et guilde et les déblocages sont identiques sur cette fixture. Cette expérience a motivé les contrôles de modifications en mémoire, de livraisons échues et de concurrence du lot Doctrine décrit en début de document. Le relais d’événements appelle déjà `DailyLeaderboard::tick`. Un GET peut encore rattraper une période manquante.

### Mesures intermédiaires

Chaque ligne compare une étape avec la précédente sur le même scénario. Le premier regroupement des découvertes a notamment révélé une régression sur la carte. La lecture directe des identifiants par univers l’a corrigée à l’étape suivante.

| Étape et parcours | Commandes SQL | Temps SQL | Temps serveur |
| --- | ---: | ---: | ---: |
| Bandeau sur Premiers pas | 95 → 70 | 25.2 → 21.0 | 50.8 → 45.0 |
| Découvertes chargées avant les systèmes sur Galaxie V2 | 93 → 117 | 31.4 → 36.0 | 93.7 → 97.7 |
| Identifiants des systèmes découverts sur Galaxie V2 | 117 → 87 | 36.0 → 29.0 | 97.7 → 84.0 |
| Relevé économique et technologies sur Bâtiments | 136 → 129 | 35.5 → 35.8 | 167.4 → 178.1 |
| Projections groupées des mesures administratives | 278 → 43 | 93.3 → 19.0 | 164.7 → 39.2 |
| Verrou et hydratation des colonies au recalcul | 6000 → 3900 | 1388.1 → 1016.2 | 7169.0 → 6939.5 |
| Identités et totaux du relevé au recalcul | 3900 → 3700 | 1016.2 → 981.3 | 6939.5 → 7190.5 |
| File de recherche et vacances au recalcul | 3700 → 3500 | 981.3 → 975.8 | 7190.5 → 7500.8 |
| Même correction et sélecteur commun de Flottes | 103 → 100 | 37.9 → 27.4 | 110.3 → 74.1 |

### Reproduire sur une pile de développement dédiée

Le test recrée le schéma de la base PHPUnit jetable. Il active le financement du Hall dans son noyau Symfony avec `GuildHallFixture` pour ouvrir la page quel que soit le réglage de la machine. Ne pas le lancer pendant une autre suite sur la même base. Le premier appel ci-dessous vérifie les plafonds. Le second active les mesures et le dernier recherche les doublons.

```bash
make test-php PHP_TEST_PATH=tests/Controller/PageSqlBudgetTest.php
make test-php PHP_TEST_PATH=tests/Controller/PageSqlBudgetTest.php EXEC="docker compose --env-file .env.local exec -T -e PAGE_SQL=measure --user $(id -u):$(id -g) app"
make test-php PHP_TEST_PATH=tests/Controller/PageSqlBudgetTest.php EXEC="docker compose --env-file .env.local exec -T -e PAGE_SQL=trace --user $(id -u):$(id -g) app"
```

- `PAGE` indique le nombre de colonies du joueur, le chemin synthétique, le statut HTTP, les commandes MariaDB, les opérations Doctrine, les millisecondes SQL puis serveur, les octets de réponse et l’indice du passage. Le premier passage porte le numéro 0. Le compteur de session `Questions` exclut les sondes de mesure et inclut les transactions. Le temps SQL additionne les durées du pilote, hors hydratation PHP.
- `DUP` compte les répétitions au-delà de la première exécution d’un SELECT identique sur la même connexion, paramètres et types compris. `SERIES` indique les appelants ayant au moins trois lectures distinctes sur une table. Les piles sont limitées à cinq appels applicatifs, sans arguments, texte SQL ni valeurs. Ce traçage se fait séparément du chronométrage.
- Les plafonds à chaud sont regroupés par type de page. La marge de quelques commandes couvre les lectures conditionnelles. Sur les pages sans ordre à traiter, le passage de 1 à 12 colonies autorise désormais quatre commandes supplémentaires au total. Le plafond de 3 650 pour le premier calcul du classement réserve 150 commandes au-delà des 3 500 mesurées. Aucun seuil de temps en CI.

### Conditions et portée

Référence `6b6d58d5`, PHP 8.4.26, MariaDB isolée, Symfony test avec débogage et collecte Doctrine. Même ordre des GET, même jeu synthétique recréé par version, horloge au 20 décembre 2026 à 10 h UTC puis une seconde par clic. Le navigateur Symfony garde sa session et le noyau, avec remise à zéro de l’identité Doctrine à chaque GET. Le chronomètre encadre l’appel HTTP simulé, y compris le travail du client de test. Le premier passage inclut les initialisations nécessaires à la page, sans purge générale des caches MariaDB et PHP.

Le petit univers passe d’une à douze colonies pour un commandant. Le grand contient exactement 100 joueurs de 20 colonies chacun, vérifiés en SQL, avec stocks, trois bâtiments par colonie, quatre galaxies supplémentaires et des systèmes étrangers découverts. Les GET du grand univers utilisent un joueur puis le profil administrateur. Les 25 premières colonies de l’Observatoire appartiennent à cinq empires. Les coûts de cette page dépendent encore du nombre de propriétaires distincts.

Les durées locales varient avec la charge. Sont non mesurés le débit de 100 utilisateurs simultanés, la mémoire par page, le transfert réseau compressé, le rendu navigateur et les performances de production. Les octets du CSV sont ceux du corps brut. Les sommes de commandes représentent une visite de chaque URL à poids égal, sans pondération par la fréquentation réelle.

### Appelants et limites de réutilisation

| Lecture | Appelants observés | Traitement |
| --- | --- | --- |
| Colonies, découvertes et technologies | `GameShell::get`, `ColonyController::mapData`, `FleetVisibility::incoming` et `forMap`, `ColonyView::data`, `FleetPageView::prepare` | Un même rendu partage `EmpireView`. Les identifiants découverts sont filtrés dans l’univers. Sans flotte candidate, le panneau évite découvertes et radar. |
| Guilde et vacances | `RelationResolver::guildMembership`, `SocialMessageService::unreadGuildCount`, `PlayerProtection::at` et `GameShell::resourceStrip` | Le compteur et le menu utilisent la même adhésion active. Le bandeau récupère la période complète si la protection indique des vacances. |
| Niveaux, inventaires, événements et bonus | `ColonyView::data`, `ResourceService::snapshot` et `catalogueContext` | Un relevé économique après synchronisation alimente le catalogue et ses devis d’affichage. |
| Stocks et niveaux de l’Observatoire | `UniverseMetricsService::resourceMetrics` et `ResourceService::snapshot` | Lecture par page puis calculs par propriétaire, avec le même solde de Hall au début de chaque projection individuelle. |
| Colonies, vacances et recherches | `CatalogAccess::captureLocked`, `QueueService::settleMembershipLocked`, `startNextResearch` et `GameManager::lock` | Réemploi de la liste sous verrou. Chaque planète est verrouillée et hydratée en une lecture courante. La première recherche vient de la file déjà triée. Toute modification impose une nouvelle lecture. |
| Identités et protections | `DailyLeaderboard::refresh` et `LeaderboardService::scoreRows` | Les pseudos sont chargés en lot pour les ex æquo. Les protections sont calculées à la consultation et restent exclues du relevé figé. |

Les lectures de visite, les contrôles d’action et les relectures après verrou ou synchronisation restent indépendants. Une égalité du SQL et des paramètres ne garantit pas la validité du résultat à un autre instant. Le retour arrière consiste à retirer les changements applicatifs, sans conversion de données.

## Vérification de l’attaque au clic — 7 décembre 2026

Sur `/carte-v2`, les planètes découvertes présentent le raccourci d’attaque. La préparation vérifie la destination lorsque le joueur l’ouvre. Le bandeau continue de calculer la protection du joueur connecté.

Comparaison avec `aabe94ae`, sur la même base MariaDB isolée et le même compte de la recette Flottes, avec 24 commandants découverts supplémentaires. PHP 8.4 et Symfony en mode test avec les traces Doctrine activées. Après une ouverture de chauffe par version, les cinq GET authentifiés passent de 339 à 112 requêtes SQL. Leur durée médiane côté serveur passe de 182 à 98 ms. Les requêtes liées aux scores passent de 17 à 8, les huit restantes servant au bandeau commun. Le temps de rendu navigateur et la latence en production sont non mesurés dans cette comparaison.

## Ouverture de Galaxie avant le déplacement du contrôle — 7 décembre 2026

Mesure du GET authentifié `/carte-v2` depuis `05df6274`. La comparaison conserve la même MariaDB jetable, les mêmes comptes, colonies et découvertes, et une horloge fixe. PHP 8.4, Symfony en environnement test sans débogage, cache applicatif et OPcache chauds. Après un premier GET de chauffe pour chaque compte et version, médiane de sept ouvertures. Le compteur de session MariaDB compte les instructions du traitement Symfony, hors sondes de mesure. Le temps serveur va de l’entrée dans le noyau Symfony au retour de la réponse HTML.

| Compte synthétique | Temps serveur médian | Requêtes SQL | Navigation jusqu’au premier dessin de la carte |
| --- | ---: | ---: | ---: |
| 3 systèmes connus, 20 planètes, 5 autres commandants | 163 → 137 ms | 197 → 138 | 557 → 481 ms |
| 48 systèmes connus, 297 planètes, 25 autres commandants | 431 → 234 ms | 999 → 391 | 931 → 679 ms |

La dernière colonne provient d’une série distincte de sept navigations Chromium locales à chaud, à 1 440 × 900. Le marqueur est la seconde animation frame suivant le premier dessin du canvas de Galaxie. Les HTML non compressés occupent environ 200 et 891 ko dans les deux versions. Les listes de systèmes, de planètes et de liens Attaquer correspondent avant et après (9 et 121 liens).

Un passage de diagnostic distinct attribue au calcul des scores 56 puis 216 lectures selon le compte, contre 24 dans les deux cas après correction, bandeau compris. Les recherches individuelles d’occupation passent de 28 et 417 à zéro dans ce scénario. La carte partage les occupations lues par groupes de 250 planètes. Dans cette version, elle résolvait les interdictions et les cas propres à la planète, puis chargeait en lot les scores des défenseurs encore à départager. Les devis et départs relisent les règles sur le serveur. Les latences réseau, la charge et les durées de production restent non mesurées.

## Parcours vérifiés le 1er décembre 2026

Le scénario Flottes cherche un commandant par pseudo dans les destinations découvertes. Dans le chantier spatial, le joueur saisit une quantité puis utilise Max. Dans Bâtiments, il lance une mine et attend le retour sur la page qui affiche sa file.

| Parcours | Lectures SQL avant → après | Temps serveur médian avant → après (ms) |
| --- | ---: | ---: |
| Attaque, recherche du commandant protégé (1 planète) | 29 → 22 | 35,4 → 14,0 |
| Attaque, même recherche (16 planètes) | 359 → 22 | 224,9 → 17,0 |
| Attaque, liste complète (cible à 16 planètes) | 445 → 67 | 265,5 → 31,0 |
| Espionnage, recherche (16 planètes) | 135 → 8 | 52,6 → 9,7 |
| Attaque, pseudo introuvable | 7 → 5 | 17,3 → 5,7 |
| Bâtiments, page entière | 101 → 81 | 189,9 → 157,7 |
| Max, devis d’une sonde | 47 → 39 | 37,0 → 27,4 |
| Construire une mine, soumission puis redirection | 145 → 120 | 234,4 → 172,3 |
| Fragment du bandeau de ressources | 54 → 40 | 47,6 → 37,5 |

Mesures locales sur les routes Symfony authentifiées, au même emplacement, sur le même serveur PHP de test et la même base MariaDB isolée. La référence est `dev` à la révision `56665916`. La comparaison alterne trois séries par version. Chaque valeur est la médiane des médianes de trois passages à chaud, cinq pour la construction. Le premier passage de chaque série est écarté et les entités Doctrine sont détachées entre les requêtes. Le mode de débogage et l’horloge de jeu sont identiques. Les 35 planètes découvertes sont les mêmes quand le commandant passe de 1 à 16 planètes. Sa protection interdit l’attaque sur toutes ses colonies. Espionnage renvoie les 16 suggestions attendues.

Le compteur de session MariaDB mesure les SELECT. Pour Construire, la mesure commence à la soumission du vrai formulaire et se termine après le rendu de la redirection. Chaque passage vérifie la présence d’une seule construction puis annule la transaction de test. Temps SQL seul, mémoire par requête, octets transférés, latence du VPS et rendu sur l’appareil du joueur sont non mesurés. Les médianes à chaud ne décrivent pas les pointes de 2 à 3 secondes rapportées par les joueurs.

## Changements et droits

- Flottes recherche les pseudos parmi les propriétaires de planètes découvertes dans l’univers du joueur. Le serveur vérifie la mission et l’occupation propre à chaque planète. Pour une seule liste, les décisions communes aux colonies du même commandant sont réutilisées. Un envoi ou un nouveau chargement relit les droits. Le champ de recherche seul ne déclenche plus de devis de trajet.
- Le score d’un seul empire suffit pour sa protection. Son calcul inclut les bâtiments, recherches, unités, flottes et cargos du couloir commercial selon le barème du classement. Le contrôle d’attaque et le bandeau utilisent cette lecture ciblée.
- La production groupe les niveaux de bâtiment utiles aux prérequis, réutilise la file déjà lue dans l’opération et recalcule les prérequis lorsqu’une échéance modifie les niveaux. Une soumission vérifie sous les verrous existants la propriété, les ressources et la capacité disponibles. Le jeton de requête protège le rejeu.
- Si le joueur appuie sur Max pendant le devis de la quantité saisie, ce devis fournit aussi le coût et la durée du maximum. Le test navigateur compte les appels et vérifie que le formulaire affiche le maximum obtenu. Un clic sur Construire recharge toujours la page de production après confirmation.

## Lot 1 — Concurrence entre le bandeau et le clic

Le 1er décembre 2026, sur la révision `db93a4dc`, le rafraîchissement du bandeau a ajouté environ 80 ms au devis Max et 91 ms au parcours Construire quand les deux requêtes utilisaient la même session du joueur.

| Scénario HTTP | Max (ms) | Construire, POST (ms) | Construire, POST et page de retour (ms) |
| --- | ---: | ---: | ---: |
| Clic seul | 84 | 84 | 241 |
| Bandeau simultané, même session | 164 | 156 | 332 |
| Bandeau simultané, autre session du même joueur | 90 | 96 | 284 |

### Protocole reproductible

1. Sur une instance Compose de test isolée, importer les univers dans une base MariaDB neuve. Démarrer l’application sous Apache avec plusieurs processus, `APP_ENV=prod`, `APP_DEBUG=0`, des sessions PHP sur fichiers et le transport de courriel neutralisé. Garder les consommateurs asynchrones arrêtés pendant les mesures pour isoler les deux requêtes. Le poste de mesure accède à Apache par HTTP sur l’interface de boucle locale.
2. Préparer un compte synthétique confirmé avec une colonie, le chantier spatial Basique niveau 1 et des ressources. Ouvrir deux sessions par le formulaire de connexion et vérifier qu’elles sélectionnent la même colonie. Conserver un instantané de cette base de mesure.
3. Pour Max, demander `/planetes/{id}/construction-maximum?group=ships&slug=probe&tier=basic&quantity=2147483647` et vérifier une réponse 200 avec un maximum positif. Pour Construire, repartir de l’instantané, charger Bâtiments, soumettre le formulaire de la mine de métal Basique avec son jeton et sa clé, suivre la redirection puis vérifier la confirmation et la présence d’une seule commande.
4. Comparer les trois scénarios en tournant leur ordre à chaque série. Pour les deux essais simultanés, utiliser des connexions HTTP distinctes et envoyer le clic 2 ms après l’envoi de `GET /planetes/{id}/ressources`. Vérifier le succès des deux requêtes et le chevauchement effectif. Écarter une première série de chauffe et retenir la médiane des sept suivantes. Relever `SHOW GLOBAL STATUS LIKE 'Innodb_row_lock_waits'` sur la base isolée avant et après chaque essai.

Le compteur InnoDB est resté stable pour chaque clic seul et chaque paire dans une même session. Avec deux sessions du même compte, il a augmenté dans six essais sur sept pour chacune des actions. Comme témoin indépendant, le banc a maintenu le verrou du fichier de la première session pendant 150 ms sur cinq paires supplémentaires. Le devis Max a alors pris 228 ms en médiane avec cette session et 82 ms avec la seconde. Ces observations établissent une sérialisation des requêtes d’une même session sur cette configuration et montrent que deux sessions distinctes peuvent aussi se disputer un verrou de données du même empire. Le temps de chaque verrou MariaDB reste non mesuré.

Le parcours le plus long de cette série a duré 364 ms. Le réseau du joueur, le rendu JavaScript, la charge des autres joueurs, celle des workers et les pointes de 2 à 3 secondes sur le VPS restent à mesurer. La comparaison porte sur le chevauchement de requêtes à code identique. Pour le lot de production, le POST de construction et sa page de retour doivent être chronométrés séparément avec ce même scénario.

## Lot 2 — Vue générale et classement

Comparaison locale sur la même base synthétique restaurée avant chaque série, en environnement Symfony de test. Médianes de trois séries de cinq GET authentifiés à chaud. La vue générale passe de 131 à 113 SELECT (95,8 à 94,1 ms), le classement des joueurs de 134 à 80 (83,9 à 93,1 ms) et celui des guildes de 90 à 71 (69,9 à 54,7 ms). Le classement des joueurs effectue moins de lectures ; sa durée médiane locale a augmenté dans ces séries.
Les points et le rang de la vue générale, les lignes du classement, les relations et les boucliers de protection correspondent à la référence, y compris après suppression des catégories de rang absentes des anciens instantanés.

## Lot 3 — Compteurs du menu et défis

Sur la fixture du lot 2, le menu d’un joueur ayant 10 contacts et 100 messages passe de 10 058 à 216 octets de JSON non compressé et de 15 à 11 SELECT (13,9 à 8,8 ms). Le mode détaillé de la messagerie conserve les 10 058 octets, ses contacts et ses 15 lectures. Les compteurs, le texte du tiroir et les rangs des défis restent identiques.
Avec un puis six défis actifs, la vue générale passe de 101 puis 113 SELECT à 100 dans les deux cas. Ses médianes locales sont respectivement de 79,8 à 90,7 ms et de 93,6 à 78,4 ms. Les requêtes groupées stabilisent le nombre de lectures quand les défis se multiplient. Référence `30dac4ec`, même protocole à chaud que pour le lot 2.

## Lot 4 — Confirmation de construction dans le catalogue

Avec JavaScript, l’ordre du catalogue envoie le formulaire existant et reçoit dans la même réponse la confirmation, les files, les ressources et les cartes recalculées. Le serveur lit ces fragments après la transaction. Si le joueur reste sur la commande, l’URL reprend l’ancre de la carte achetée. Une file ouverte au clavier affiche la recherche et sa colonie d’origine dès la confirmation. Le niveau d’un bâtiment terminé s’actualise aussi lorsque le bouton d’amélioration garde le focus. La réponse évite de préparer les vols, la messagerie et le reste du menu. Les formulaires guidés et le parcours sans JavaScript conservent leur redirection. Une nouvelle activation pendant la requête en cours n’envoie pas de deuxième ordre. En cas de perte de réponse, l’interface propose de relire la page. Les contrôles applicables à la soumission et le reçu transactionnel restent communs aux deux parcours.

Mesure du 1er décembre 2026 avec la fixture et le protocole HTTP du lot 1. Deux instances distinctes ont servi au témoin du lot 1 (`db93a4dc`) et au candidat. Le candidat intègre aussi les travaux des lots 2 et 3. Les deux colonnes ci-dessous comparent les modes sur le même code candidat. Le client alterne leur ordre, restaure la même base avant chaque clic et vérifie une seule commande après la confirmation. Médianes de sept séries après chauffe, en millisecondes du départ du POST à la fin de la réception des données. La charge du poste a varié entre les lots.

| Construire une mine de métal Basique | Formulaire classique avec page de retour | Formulaire avec réponse ciblée |
| --- | ---: | ---: |
| Clic seul | 438 | 263 |
| Bandeau simultané, même session | 440 | 251 |
| Bandeau simultané, autre session du même joueur | 415 | 234 |

Le clic seul demande deux requêtes HTTP en mode classique et une en mode ciblé. Trois paires supplémentaires avec compression HTTP ont transféré en médiane 38,0 ko et 31,5 ko de corps de réponse, redirection comprise. Après décompression, le client reçoit respectivement environ 602 ko et 592 ko. Les cartes sont recalculées ensemble pour que chaque quantité constructible, disponibilité et coût tienne compte de la dépense. Le temps de mise à jour visuelle sur l’appareil du joueur et les pointes du VPS restent non mesurés.

Le parcours HTTP vérifie la protection CSRF, le refus après dépense du stock et le rejeu du jeton. Des ordres simultanés ne produisent qu’un débit par achat accepté. Chromium a vérifié le double clic, deux achats successifs, le formulaire sans JavaScript, le filtre du catalogue, le focus et la saisie d’une autre quantité, ainsi que l’abandon d’une confirmation arrivée après un changement de rubrique.

## Lot 5 — Trafic affiché sur le radar

Le radar d’une galaxie affichait les mêmes 12 trajectoires avant et après le changement. À partir du lot 4, sans flotte extérieure, la route passe de 33 à 22 SELECT et de 38,0 à 30,7 ms. Avec 256 flottes privées supplémentaires d’un autre commandant circulant dans une autre galaxie du même univers, elle passe de 33 à 22 SELECT et de 84,2 à 38,6 ms. Les lignes envoyées par MariaDB passent de 334 à 78 dans ce second cas et restent à 78 dans le premier. Elles incluent les lectures communes à la requête.
Les mesures portent sur le GET authentifié `/flottes/surveillance`, avec la même galaxie et la même horloge sur une base isolée. Les temps sont les médianes de trois séries de cinq passages à chaud. Les règles de visibilité et les trajets spéciaux dont les coordonnées sont archivées sont vérifiés sur la route réelle.

## Lot 6 — Tableau et détails des planètes

Sur le tableau de l’empire, une colonie passe de 68 à 63 SELECT (42,5 à 43,5 ms), huit de 127 à 62 (78,8 à 55,3 ms) et seize de 197 à 60 (109,9 à 57,3 ms). Ces médianes proviennent de trois paires de séries alternées de cinq passages à chaud sur la même base. La référence est `d24d1b0e`. Le gain de temps apparaît sur les empires de plusieurs planètes.
La route conserve les stocks, les plafonds, les cadences et le gel en vacances, y compris avec 120 périodes historiques. Les tests contrôlent les détails privés, les écritures de vacances avant validation de la transaction et les événements de production. Chromium a exercé les détails au clavier, au survol et au toucher.

## Lot 7 — Historique des cours de la Bourse

À l’ouverture de la station, les quatre tendances sur 24 h sont identiques et le HTML non compressé passe de 149 015 à 79 607 octets. La requête passe de 62 à 60 SELECT et de 54,9 à 48,0 ms. Lorsque le joueur ouvre l’historique, le fragment supplémentaire représente 65 870 octets, 14 SELECT et 18,2 ms. Le lien sans JavaScript donne aussi accès aux graphiques.
La comparaison alterne trois séries à chaud de chaque version depuis `120399be`, avec des cours et des ventes synthétiques. Les huit graphiques (7 et 30 jours), les 120 lignes horodatées et les états de tendance correspondent à la référence. Les tests incluent la borne exacte de 24 h, la fermeture du marché et le refus lorsque la participation change.

## Lot 8 — Fichiers chargés par page

Sur un premier accès dans Chromium, les volumes suivants additionnent les corps compressés des fichiers JavaScript et CSS compilés. La référence est `2aca4014`. Chaque page ouvre un contexte neuf, avec les mêmes préférences et la même version du navigateur.

| Écran | Octets avant | Octets après | Fichiers avant → après |
| --- | ---: | ---: | ---: |
| Bâtiments | 239 376 | 196 141 | 12 → 14 |
| Classement | 237 022 | 193 787 | 10 → 12 |
| Administration | 235 856 | 203 886 | 10 → 13 |
| Observatoire | 235 856 | 203 886 | 10 → 13 |
| Liste des systèmes | 237 022 | 203 173 | 10 → 13 |
| Galaxie V2 | 237 022 | 225 281 | 10 → 14 |
| Arbre technologique | 238 835 | 200 807 | 12 → 15 |

Le navigateur demande quelques fichiers de plus et reçoit moins d’octets sur chacun des sept écrans. Lors d’un rechargement immédiat des deux cartes et de l’arbre, tous les fichiers compilés proviennent du cache navigateur pour les deux versions. Le temps d’affichage sur les appareils des joueurs reste non mesuré.
Les 28 vues couvrent 390 et 1 440 px, thèmes clair et sombre. Les 16 452 valeurs CSS comparées sur les éléments de référence sont identiques et aucune vue ne déborde horizontalement. Les deux cartes et l’arbre fonctionnent aussi en limitant les scripts à la même origine dans la recette isolée. Les tests navigateur couvrent le clavier, les filtres et les parcours natifs.

## Mesures restant à effectuer

| Parcours | Contrôle d’exploitation |
| --- | --- |
| Pic intermittent de 2 à 3 secondes sur le VPS | Sur un clic lent, relever l’heure, l’action, le type d’appareil et les phases réseau du devis Max ou du POST Construire. Corréler le délai avant le premier octet avec le temps PHP et les attentes de verrou de session ou de base. Si la réponse est déjà reçue, mesurer le temps jusqu’à l’affichage du résultat dans le navigateur. |
| Autres actualisations automatiques de colonie | Identifier le signal en cause et les régions effectivement mises à jour. Mesurer leur coût de préparation, le volume transféré et l’application dans le navigateur lorsqu’une seule région a changé. |
| Publication du classement des guildes | Comparer la durée et les lectures du traitement de publication avec plusieurs volumes de guildes et de membres. Les mesures du lot 2 portent sur la consultation du classement publié. |

Les cas de non-régression couvrent les destinations cachées ou hors univers, les refus d’attaque, l’évolution de la protection et l’occupation d’une seule colonie du commandant. Le test de recherche compare deux volumes et borne l’augmentation des lectures. Les suites de production couvrent aussi les doubles soumissions et les files concurrentes. Le retour arrière consiste à retirer le lot de code et à recompiler ses assets. Le schéma et les formats persistés restent compatibles.

## Carte Galaxie et feuilles publiques — 9 décembre 2026

Mesure de Galaxie sur une base MariaDB jetable. Le client Symfony ouvre `/carte-v2?galaxy=…` avec un commandant connecté qui reçoit les transports. Chaque série contient successivement 1, 10 et 50 vols. Le tirage des colonies utilise la même graine pseudo-aléatoire (271828) dans les deux versions. Après un premier passage, on vide l’identité Doctrine puis on compte les commandes SQL de la même connexion jusqu’à la réponse HTML, lectures et écritures comprises. La sonde de comptage est soustraite.

| Propriétaires des vols | Avant, 1 / 10 / 50 vols | Après, 1 / 10 / 50 vols |
| --- | --- | --- |
| Un seul | 97 / 97 / 97 | 95 / 95 / 95 |
| Un par vol | 97 / 124 / 259 | 95 / 95 / 110 |

Les quatre séries renvoient respectivement 1, 10 et 50 trajets. La carte relit les relations diplomatiques en lot à chaque réponse. Avec le tirage libre du premier audit, la série à 50 propriétaires passait par 253 commandes. Le nombre varie avec les systèmes et planètes découverts. Les temps de réponse sous charge sur ce poste ne permettent pas de conclure sur la latence. Le [test de visibilité Galaxie](../app/tests/Controller/GalaxyFleetVisibilityTest.php) couvre le changement de volume, les relations, la révocation d’un lien, la composition des flottes et les origines inconnues.

Sur le même protocole, une carte sans vol actif dans un univers aux guildes désactivées passe de 87 commandes avec la première lecture groupée à 83 après le traitement du cas vide. Le filtre reste disponible aux membres si les guildes sont activées. Les marqueurs des combats observés sont conservés.

À l’ouverture de la connexion, les feuilles du build de production local représentent **53 138 octets gzip** après séparation de l’entrée publique, contre **124 951 octets** auparavant (cache vide, compression gzip niveau 9, somme des fichiers CSS locaux référencés dans le HTML). La mesure inclut le socle, la mise en page générale et Bootstrap. Sur dix pages publiques à 390 et 1440 px, on a substitué les anciennes feuilles jeu et wiki/Bourse à l’entrée publique, en conservant le même HTML et le même socle. Le contrôle porte sur les dimensions, les positions et les styles des éléments visibles dans les deux thèmes, focus compris. La taille sur le réseau de production et le temps de rendu sur un téléphone physique restent non mesurés.
