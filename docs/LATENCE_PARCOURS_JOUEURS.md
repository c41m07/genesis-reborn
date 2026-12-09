# Latence de Flottes et de la production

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
