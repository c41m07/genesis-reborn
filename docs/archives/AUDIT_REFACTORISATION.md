# Audit de refactorisation de Genesis Reborn

Première passe du 29 novembre 2026, sur `dev` à `17ed7266`. Les résultats ci-dessous datent de cette révision. Le [suivi de reprise](SUIVI_REFACTORISATION.md) donne l’état des branches et la prochaine action. La [PR #212](https://github.com/c41m07/genesis-reborn/pull/212) contient le diff des deux premiers lots et leur recette.

## Périmètre et méthode

L’inventaire portait sur 2 159 fichiers suivis, dont 589 sous `app/src`, 387 sous `app/tests`, 292 gabarits et 100 fichiers sous `app/migrations`. Les lectures détaillées ont ciblé des parcours et leurs usages indirects dans Symfony, Doctrine, les routes, Twig, Stimulus, les commandes, le routage des messages et les tests. L’inventaire est transversal. La lecture ligne par ligne et la couverture fonctionnelle de chaque fichier restent hors de cette passe.

Les vérifications ont suivi les quantités du bandeau au devis, les écrans d’administration, le marché, les arrivées de flottes, la préparation des défenses, les rapports privés et le relais d’outbox. Pour les données et l’économie, la lecture a identifié la matérialisation de la production avant les pertes, son recalcul après écriture et l’accès aux rapports par participation active. Ces opérations ont des effets distincts. La [PR Hall #202](https://github.com/c41m07/genesis-reborn/pull/202) a également été lue à `dc622954`. Ses 153 fichiers étaient distincts des quatre fichiers modifiés par la #212.

## Corrigé et intégré à dev

| Lot | Preuve et changement | Risque contrôlé |
|---|---|---|
| Lint PHP · `5c2d2796` | Le [Makefile](../../Makefile) lançait un processus par fichier. PHP 8.4 accepte plusieurs chemins par invocation. Le lint groupe désormais les mêmes 909 fichiers de src, tests et migrations. | Les chemins restent séparés par NUL. Un fichier invalide, avec des espaces dans son nom et placé entre deux fichiers valides, produit le code de sortie 124 dans les deux versions. |
| Quantités · `733ec30b` | Le [formateur de quantités](../../app/assets/quantity.js) reconstruisait le format français à chaque appel. Le bandeau, la construction et les flottes réutilisent les formats à zéro et deux décimales. Les autres précisions restent acceptées. | Le [test JavaScript](../../app/tests/scripts/quantity-format.test.mjs) vérifie le texte compact, la valeur exacte, le libellé accessible et l’alternance des précisions. Le [workflow CI](../../.github/workflows/ci.yml) l’exécute dans le job statique. |

### Mesures avant et après

| Scénario local | Avant | Après | Protocole |
|---|---:|---:|---|
| Syntaxe PHP sur 909 fichiers | 36,208 s | 0,258 s | PHP hôte 8.4.16, mêmes fichiers et options, caches chauds, médiane de trois passages alternés. Depuis `app`, comparer la ligne de lint du Makefile avec et sans `-n1`. |
| 3 000 actualisations de quantité dans Chromium | 158,6 ms | 11,2 ms | Même page vierge, cinq éléments span attachés au DOM. Pour i de 0 à 2 999, afficher i × 13,125 en alternant deux et zéro décimales. Un tour de chauffe puis médiane de sept tours, ordre des versions alterné. |

Sur les mêmes valeurs, les empreintes calculées sous Node sur le texte, le titre et le libellé accessible sont identiques avant et après. Temps de page complète, serveur, réseau et durée de CI non mesurés.

### Recette de la révision livrée

- `make lint-static` réussi, dont 80 fichiers YAML, 292 gabarits Twig et le conteneur Symfony. Compilation avec `make assets`, trois cas JavaScript et `git diff --check` réussis.
- `make test-browser BROWSER_ARGS=quantity-max.spec.mjs` réussi sur un projet Compose neuf et jetable. Les quatre scénarios couvrent Chantier, Défenses, coût insuffisant, flotte et fret, saisie, Max, clavier, mobile et repli sans JavaScript.
- Pendant l’audit, 69 tests PHP ciblés réussis avec 6 350 assertions, notamment en combat, navigation, économie et diagnostic d’outbox. Les 17 tests Python ont réussi. La découverte Playwright a réparti 370 scénarios sur 148 fichiers, chacun sélectionné une fois. Ce dernier contrôle porte sur la sélection des scénarios.
- Fusion de la #212 dans `dev` à `023cfb4d`, sur demande du propriétaire avant le résultat de la CI complète. Les deux commits peuvent être annulés séparément. Aucun changement de schéma.

## Bilan des prochains lots

L’ordre ci-dessous tient compte de la disponibilité des fichiers. La priorité de risque indique l’impact à examiner. Les deux premiers lots sont intégrés. Les bilans datés ci-dessous suivent les lots ultérieurs jusqu’à leur fusion.

| Priorité et état | Fichier et preuve | Action et critère de clôture |
|---|---|---|
| Basse · intégrée par la #214 | [AdminWeeklyRotationController.php](../../app/src/Controller/AdminWeeklyRotationController.php) calcule deux booléens complémentaires à partir de la route et de la méthode HTTP. | Conserver un seul choix de vue. Exercer liste, création, modification, anciens POST et refus entre univers avec AdminDedicatedPagesTest et admin-rotations-refonte.spec.mjs. Bénéfice de lisibilité. |
| Moyenne · traitée par la #215 | [EditorialExtension.php à la révision auditée](https://github.com/c41m07/genesis-reborn/blob/17ed7266/app/src/Twig/EditorialExtension.php) charge la bannière publiée depuis les gabarits market/index et market/players. | Examiner la préparation dans les deux réponses GET. Vérifier publication par univers, publication future, repli, marché fermé et aperçu admin avec ResourceMarketTest et le rendu des deux pages. Gain SQL non établi. |
| Haute · intégrée par la #220 | [CombatEventService.php](../../app/src/Service/Combat/CombatEventService.php) hydrate les flottes en trajet vers la planète pour déterminer si une arrivée est échue. | Premier travail du lot combat séparé après #202. Mesurer sur peu puis beaucoup de flottes en base synthétique isolée, avec zéro puis une arrivée échue. Fixer planète, instant, débogage et caches. Relever nombre de requêtes, temps SQL, temps serveur et mémoire. Évaluer ensuite une requête d’existence si le coût le justifie. Vérifier toutes les missions incluses, la borne exacte, deux arrivées concurrentes, le verrou, le nouveau jeton et le rejet de l’ancien avec CombatEventTest. |
| Haute · blocage reproduit sur instance jetable | Le même service reporte le round d’une seconde en présence d’une arrivée échue. Une arrivée définitivement en échec pourrait prolonger ce report. | Reproduire en environnement jetable avec worker et rejeu. Toute évolution de la règle de report attend une décision explicite. |
| Moyenne · traitée par la #221 | Le premier round relit les technologies et bâtiments pour chaque profil de défense non vide dans CombatEventService.php. | Mesurer avec plusieurs nombres de profils. Si le gain est établi, étudier une lecture au premier profil sous le verrou existant. Comparer rapports, bonus, renforts et instantanés historiques. |
| Haute · interblocage reproduit (voir le diagnostic en fin de rapport) | [FleetService.php](../../app/src/Service/Fleet/FleetService.php), CombatEventService.php et [BoostGrantService.php](../../app/src/Service/Boost/BoostGrantService.php) peuvent prendre planète et participation dans un ordre inverse. Aucun interblocage observé pendant l’audit. | Reproduire sur deux connexions MariaDB avec barrière. Vérifier résultat au rejeu et unicité de la récompense. Soumettre toute modification de verrou à validation. |
| Moyenne · guide corrigé par la #222 | [OutboxRelayCommand.php](../../app/src/Command/OutboxRelayCommand.php) peut rafraîchir le heartbeat malgré l’échec d’un cycle annexe. Le [guide du worker](../WORKER_NOTIFIER.md) décrit une interruption plus large et figure dans #202. | Simuler localement un échec par phase, observer la suite du lot et le signal d’exploitation, puis aligner le guide. Accord préalable pour modifier le contrat du worker. |
| Basse · placement traité par la #223 | Le [gabarit du Hall](../../app/templates/player/guild_hall.html.twig) répète deux conditions déjà incluses dans may_place par le contrôleur. Sur la branche Hall, les deux contrôles isDue de GuildAtelierShipmentSettlement encadrent une prise de verrous. | Revoir le code intégré avant toute simplification. Tester refus, financement et placement. Préserver la relecture sous verrou qui protège la livraison contre le rejeu. |
| Basse · étude terminée, workflow conservé | Dans le workflow CI, huit lots navigateur reconstruisent les assets d’une même révision. | Mesurer compilation et transfert d’un artefact commun. Vérifier le manifeste, la couverture et le temps total sur une CI complète. Gain de durée non mesuré. |

Ajouter à la suite de ce rapport le bilan daté de chaque lot repris, avec sa révision, les fichiers touchés, les mesures ou le bénéfice de lisibilité, les vérifications et les réserves.

## 29 novembre 2026 — Choix de vue des rotations administratives

[PR #214 fusionnée sur dev](https://github.com/c41m07/genesis-reborn/pull/214), révision `261c687a`, depuis `dev` à `023cfb4d`. Le [contrôleur](../../app/src/Controller/AdminWeeklyRotationController.php) utilise désormais le même booléen pour choisir la vue et les modèles à afficher. Le GET de la liste présente les modèles. La création, l’édition et un POST historique en erreur présentent le formulaire. Bénéfice de lisibilité, performance non mesurée.

Le [test HTTP](../../app/tests/Controller/AdminDedicatedPagesTest.php) soumet désormais les champs réels à l’ancienne URL de création. Il retrouve le nom saisi et le message d’erreur. La classe passe sur une base MariaDB éphémère dédiée, avec 195 assertions. Syntaxe PHP et diff contrôlés.

Trois scénarios Playwright réussis sur projets jetables. Les deux scénarios de [la recette des rotations](../../app/tests/browser/admin-rotations-refonte.spec.mjs) couvrent les trois pages à 390, 768 et 1440 px, les deux thèmes, le clavier, les contrôles axe et les formulaires sans JavaScript. Le [scénario d’édition périmée](../../app/tests/browser/admin-pages.spec.mjs) conserve la saisie après refus et obtient une réponse 404 pour le modèle d’un autre univers.

Une requête synthétique omettant entièrement le champ `duration_hours` a également été essayée avec le contrôleur de référence et avec le contrôleur modifié. Dans les deux cas, le rendu du formulaire en mode Twig strict échoue dans [weekly_rotation_form.html.twig](../../app/templates/admin/weekly_rotation_form.html.twig). Ce cas distinct du formulaire servi est à traiter dans un correctif dédié.

## 29 novembre 2026 — Bannières de la station et des ventes entre joueurs

[PR #215](https://github.com/c41m07/genesis-reborn/pull/215), révision applicative `4bd584a1`, base `a498d966`. Les deux contrôleurs demandent la bannière à [MarketPresentation](../../app/src/Service/Market/MarketPresentation.php) lors de la préparation du rendu. Les gabarits transmettent ce résultat au même fragment. Les deux seuls appels de l’extension Twig ont disparu. Le dépôt éditorial conserve ses filtres de destination, d’univers et de publication. La lecture côté administration reste celle de la révision sélectionnée. Le bénéfice porte sur la lisibilité du parcours de lecture. Gain de performance non mesuré.

Le [test HTTP de la Bourse](../../app/tests/Controller/ResourceMarketTest.php) couvre une station fermée avec une bannière publiée, le titre de repli du marché des joueurs quand seule une autre publication est visible dans un autre univers, la parution à l’heure prévue et l’aperçu du brouillon dans l’administration. La classe passe sur MariaDB éphémère avec 17 tests et 237 assertions. Le lint PHP, 292 gabarits Twig, 80 fichiers YAML et le conteneur Symfony passent également.

La recette [galaxie → station → Bourse](../../app/tests/browser/galaxy-market.spec.mjs) passe sur un projet Compose éphémère. Au premier essai, le manifeste local référençait deux bundles JavaScript absents et le marqueur de la station restait masqué. Après compilation avec `make assets` et contrôle des fichiers référencés, le même scénario passe sans modification du test. Fusion dans dev après les contrôles locaux, CI sautée sur demande du propriétaire.

## 29 novembre 2026 — Durée manquante sur un formulaire de rotation

[PR #216](https://github.com/c41m07/genesis-reborn/pull/216), base `dev` à `79330f9d`, correctif `e71d6a09`. Sur l’ancienne URL de création, soumettre le formulaire réel en retirant uniquement le champ de durée faisait échouer Twig lors de l’affichage de l’erreur. Le [gabarit](../../app/templates/admin/weekly_rotation_form.html.twig) affiche désormais une valeur vide si la clé manque. Le serveur continue d’exiger une durée entre 1 et 720 heures et la valeur initiale du formulaire de création reste 168 heures.

Sur MariaDB jetable, le [test HTTP](../../app/tests/Controller/AdminDedicatedPagesTest.php) échoue avant correction sur la clé absente. Après correction, il retrouve le champ vide, le message de validation et le nom déjà saisi. La classe passe avec 202 assertions. Le lint PHP, Twig, YAML et le conteneur Symfony passent. Correctif de rendu, performance non mesurée.

Les deux parcours Playwright des rotations passent sur base éphémère, dont les trois pages à 390, 768 et 1440 px dans les deux thèmes, l’activation au clavier et les erreurs de formulaire sans JavaScript. Fusion vers dev selon la consigne du chantier, CI sautée.

## 29 novembre 2026 — Coût des compilations dans les lots navigateur

**Décision à `121a1138`**. Conserver la compilation dans chaque lot navigateur. Le regroupement économiserait du calcul cumulé, mais les mesures disponibles ne démontrent pas que la suite finirait plus tôt. Le [workflow](../../.github/workflows/ci.yml) fait déjà dépendre tous les lots du job de référence. Y déplacer une compilation placerait sa durée et l’envoi des assets avant le départ des huit lots.

### Mesures dans GitHub Actions

Lecture des horodatages existants, du début de `make assets` à la confirmation de compilation Webpack. La dernière colonne va de la fin du journal du job de référence à la fin du dernier journal navigateur. Elle inclut l’attente de runners et l’ensemble des tests.

| Exécution | Compilations | Temps cumulé | Compilation du dernier lot à finir | Délai jusqu’à la fin du dernier lot |
|---|---:|---:|---:|---:|
| [#890](https://github.com/c41m07/genesis-reborn/actions/runs/46192556546) | 8 | 32,28 s | 4,47 s | 22 min 46 s |
| [#893](https://github.com/c41m07/genesis-reborn/actions/runs/46197276803) | 8 | 31,76 s | 4,53 s | 21 min 59 s |
| [#906](https://github.com/c41m07/genesis-reborn/actions/runs/46273693963) | 8 | 30,02 s | 4,11 s | 22 min 56 s |

### Coût local et intégrité

Copie isolée des sources à `121a1138` et des dépendances installées, Node 20.19.2, sortie sur tmpfs. Six appels à `make assets` avec les mêmes entrées. Le premier prend 7,94 s. Après ce passage, les médianes de cinq essais sont de **7,576 s** pour compiler, **26,8 ms** pour créer un ZIP Deflate niveau 6 et **4,8 ms** pour l’extraire dans un répertoire neuf. Les six fichiers totalisent **1 123 252 octets**, l’archive **227 743 octets**. À chaque passage, les empreintes SHA-256 des fichiers compilés et restaurés concordent avec la première compilation. Tous les chemins de `manifest.json` et `entrypoints.json` aboutissent après extraction.

Sur le run #906, l’artefact de référence existant pesait 19 760 octets. La simulation locale mesure la compression et la restitution des assets. Le surcoût réel d’envoi, des huit téléchargements et l’effet sur la dernière fin de lot restent non mesurés. Pour rouvrir la piste, comparer sur GitHub deux suites équivalentes avec et sans partage, ou fixer un objectif explicite de réduction des secondes de runner. Aucune nouvelle CI lancée pour cette étude.

## 29 novembre 2026 — Données du formulaire des projets de guilde

[PR #218](https://github.com/c41m07/genesis-reborn/pull/218), base `dev` à `23a20d8a`, révision applicative `11e89ca1`. Le [contrôleur administratif](../../app/src/Controller/AdminGuildProjectController.php) fournissait `projectRules` à deux vues. Le [gabarit de liste](../../app/templates/admin/guild_project_list.html.twig) appelle `maximumRecipients` pour afficher le plafond de récompenses. Le [formulaire](../../app/templates/admin/guild_projects.html.twig), sa mise en page et ses inclusions ne lisent pas cette variable. Son retrait du contexte de création et d’édition suffit. Bénéfice de lisibilité, performance non mesurée.

Le [test HTTP des pages administratives](../../app/tests/Controller/AdminDedicatedPagesTest.php) passe avec 202 assertions sur MariaDB jetable. Il exerce notamment l’ancienne URL d’édition et l’ajout ou le retrait d’un palier sur un brouillon. Syntaxe PHP et diff vérifiés.

Les deux [parcours navigateur](../../app/tests/browser/admin-projects-refonte.spec.mjs) passent sur un projet éphémère. La liste affiche le maximum attendu de cinq récompenses pour le modèle témoin. Les scénarios couvrent aussi les deux thèmes, les cinq ressources, les paliers, les erreurs de saisie, la version du modèle et la pagination sans JavaScript. Fusion locale vers dev après recette, CI sautée selon la consigne du chantier.

**Reprise du 29 novembre sur `9c4c2ab3`.** Depuis la fusion de la #218 à `40187c4c`, seul DESIGN.md a changé. GitHub indique que la [PR Hall #202](https://github.com/c41m07/genesis-reborn/pull/202) est ouverte en brouillon. Sa tête `dc622954` ne figure pas dans l’ascendance de dev. Aucun lot indépendant du tableau ne reste à exécuter. La mesure combat reste en attente de cette intégration.

## 29 novembre 2026 — Arrivées avant un round de combat

Le commit de fusion du [Hall #202](https://github.com/c41m07/genesis-reborn/pull/202), `48eb3749`, sert de référence à la [PR #220](https://github.com/c41m07/genesis-reborn/pull/220). Le [service de combat](../../app/src/Service/Combat/CombatEventService.php) chargeait toutes les flottes en trajet vers la planète pour décider si le tour devait attendre. Le [repository](../../app/src/Repository/GameRepository.php) ramène maintenant une seule valeur, la première échéance non nulle, toutes missions confondues. Le service compare cet instant UTC à l’horloge après la lecture. À l’égalité, il reporte le round, renouvelle le jeton et programme un message à une seconde.

### Mesure avant et après

Même gestionnaire `CombatEventDueHandler`, premier round dû à 12 h 01 UTC, deux sondes de chaque côté. Sur MariaDB jetable, 2 ou 1 000 transports synthétiques visent la planète à 12 h 02. Dans le scénario avec arrivée échue, le dernier transport arrive à 12 h 01. Chaque appel repart du même état par rollback, avec un EntityManager vidé, le même mode test/debug et PHP 8.4 limité à 512 Mio. Médianes de sept passages après un échauffement. Le temps serveur couvre l’appel du gestionnaire. Le temps SQL cumule les instructions via le profilage MariaDB. La mémoire est le surcroît de pic PHP pendant l’appel.

| Flottes | Échues | Serveur avant → après (ms) | SQL avant → après (ms) | Instructions SQL avant → après | Pic PHP avant → après (Kio) |
|---:|---:|---:|---:|---:|---:|
| 2 | 0 | 12,96 → 11,59 | 5,05 → 4,80 | 26 → 26 | 444,2 → 436,0 |
| 2 | 1 | 3,89 → 3,33 | 1,58 → 1,40 | 10 → 10 | 122,0 → 111,8 |
| 1000 | 0 | 50,85 → 11,69 | 6,03 → 4,96 | 26 → 26 | 3064,1 → 436,0 |
| 1000 | 1 | 44,49 → 3,48 | 2,95 → 1,63 | 10 → 10 | 2842,0 → 111,8 |

Le bénéfice apparaît surtout à 1 000 flottes grâce à la suppression de l’hydratation des entités. Les temps SQL varient selon le scénario. À froid, en production et sur un cycle complet de transport Messenger, le gain reste non mesuré.

### Recette et points ouverts

- [Suite de combat](../../app/tests/Integration/CombatEventTest.php) réussie sur la base jetable (21 tests, 292 assertions). Le test définitif de la lecture minimale a aussi été rejoué avec deux échéances distinctes (6 assertions). La suite couvre notamment l’arrivée à l’échéance, le rejeu, les renforts et le rapport final. Une première exécution avec la limite PHP par défaut de 128 Mio s’est interrompue sur le scénario à dix millions de vaisseaux. La suite complète a été exécutée avec 1 Gio.
- [Sortie de commandement du Hall](../../app/tests/Integration/GuildHallTest.php), deux variantes de retour à l’emplacement d’origine, 62 assertions réussies. Banc de mesure avant et après, 34 assertions à chaque fois.
- Concurrence exercée sur la référence et la version livrée. Deux processus PHP livrent deux messages distincts au même combat. Un verrou témoin retient les deux arrivées pendant l’appel du round. Vérifications sur les participants, leur round d’entrée, le renouvellement du jeton, l’unicité de l’outbox et le rejeu du tour. Dans les deux versions, une première livraison échoue avec `SAVEPOINT DOCTRINE_2 does not exist`. La nouvelle livraison explicite réussit, puis les rejeux gardent un seul participant par flotte et un seul round (12 assertions). Le redémarrage automatique par le transport reste à vérifier.
- Sur cette révision, le calcul du rattrapage consultait de nouveau l’horloge après les verrous. Le franchissement d’une minute entre les deux lectures a ensuite été reproduit et corrigé dans le [lot sur l’échéance des renforts](#rattrapage-à-léchéance-dun-renfort).
- Lint PHP des trois fichiers et `git diff --check` réussis. CI sautée conformément à la consigne du chantier. Prochaine mesure dans le [suivi](SUIVI_REFACTORISATION.md).

## 29 novembre 2026 — Niveaux des défenses au premier round

La [PR #221](https://github.com/c41m07/genesis-reborn/pull/221) part de `dev` à `a7e4da99`. Pour chaque type de tourelle de quantité positive, le [service de combat](../../app/src/Service/Combat/CombatEventService.php) relisait les technologies du propriétaire et les bâtiments de la planète. La révision `bf54a625` réutilise, pendant la préparation du même instantané, les technologies de la participation propriétaire et les niveaux de la forteresse locale. Le premier profil actif déclenche les lectures encore nécessaires. Un instantané déjà enregistré, y compris vide, conserve ses profils. La réparation en fin de combat garde sa propre lecture.

### Mesure du premier round

MariaDB jetable sur réseau dédié, PHP 8.4 en mode test/debug à 512 Mio. Deux sondes de chaque côté, graine 77, premier message `CombatEventDueHandler` à +60 secondes. La planète porte les quatre types de tourelles du catalogue, rang de base, de quantité zéro ou un. Chaque paire avant/après garde les mêmes données et le même message. Un passage d’échauffement puis sept mesures avec rollback, EntityManager vidé et ramasse-miettes entre appels. Le profilage MariaDB compte les instructions du gestionnaire, y compris les autres lectures du combat. Le temps serveur est celui de l’appel PHP. La mémoire est le supplément de pic PHP pendant cet appel.

| Types actifs | Instructions SQL | Lectures technologies et bâtiments | Serveur (ms) | SQL cumulé (ms) | Pic PHP (Kio) |
|---:|---:|---:|---:|---:|---:|
| 0 | 26 → 26 | 2 → 2 | 35,45 → 14,05 | 7,01 → 5,20 | 441,9 → 442,0 |
| 1 | 88 → 87 | 7 → 6 | 279,58 → 49,87 | 53,76 → 18,47 | 1162,5 → 1151,8 |
| 4 | 94 → 87 | 13 → 6 | 161,19 → 81,11 | 42,84 → 28,28 | 1256,8 → 1180,3 |

Valeurs médianes avant → après. Dans ce combat, le propriétaire fournit aussi une garnison. Avec quatre types actifs, sept lectures disparaissent. Le témoin sans tourelle active conserve 26 instructions et présente lui aussi une forte variation de durée sur la machine de test. Le gain attribuable en millisecondes et les performances en production restent non mesurés.

### Vérifications

Les 24 paires d’exécutions avant/après donnent des profils de défense persistés identiques, identifiants, ordre, quantités et caractéristiques compris. Le banc réalise 74 assertions sur chaque version. Le [test de rapport](../../app/tests/Integration/CombatEventTest.php) vérifie désormais les points de structure et l’attaque de deux types de tourelles avec la recherche d’armure du propriétaire et la forteresse locale. Ses deux variantes, avec et sans bonus PvP, passent déjà sur la référence (30 assertions). Sur la révision modifiée, la suite de combat passe avec 21 tests et 300 assertions, dont le rejeu d’un ancien jeton, les renforts et l’unicité du rapport final. Lint PHP des deux fichiers et `git diff --check` réussis. CI sautée selon la consigne du chantier.

## 29 novembre 2026 — Signal de vie du relais d’outbox

La [PR #222](https://github.com/c41m07/genesis-reborn/pull/222) corrige le [guide du worker](../WORKER_NOTIFIER.md) depuis `dev` à `1e03e04e`. Le guide indiquait qu’un échec des boosts ou du classement interrompait la publication. En réalité, la [commande](../../app/src/Command/OutboxRelayCommand.php) poursuit les cycles suivants. Le signal `relay` date du dernier lot d’outbox parcouru avec succès. En exploitation, une offre ou un classement en retard justifie donc aussi de lire les erreurs de cycle.

### Recette de la commande

MariaDB neuve sur un réseau Compose dédié, transport Messenger en mémoire et répertoire de signaux en mémoire. Avant chaque appel à `bin/console app:outbox:relay`, la recette crée une échéance de construction synthétique et antidate les deux fichiers de signal. Pour provoquer l’erreur d’une phase, elle rend temporairement sa table indisponible sur cette base jetable. Elle contrôle la sortie de la commande, le retrait de l’échéance et les dates de modification des deux signaux.

| Cas observé | Code | Échéance de construction | Signal |
|---|---:|---|---|
| Référence `events` | 0 | Transmise au transport de test | `relay` rafraîchi |
| Échec individuel du boost, du classement, des marchands ou de l’expiration (quatre appels) | 1 | Transmise dans chacun des quatre cas | `relay` rafraîchi |
| Quatre cycles en échec dans la même passe | 1 | Transmise après les quatre erreurs consignées dans cet ordre | `relay` rafraîchi |
| `notifications` avec les quatre tables métier indisponibles | 0 | Conservée pour `events` | Seul `notifier` rafraîchi |
| Table d’outbox indisponible | 1 | Conservée | Ancienne date |
| Mode inconnu | 2 | Conservée | Ancienne date |

En mode `--loop`, une expiration des offres en échec sur deux passages successifs a laissé le processus actif et son signal récent. Les [tests d’intégration du relais](../../app/tests/Integration/GamePersistenceTest.php) passent, soit cinq cas et 66 assertions. Ils couvrent le rollback Doctrine, l’envoi non confirmé, la panne Mercure et l’effet unique sur la construction après rejeu. Les cas de panne réseau utilisent des doublures de test. Aucune vérification sur une instance en exploitation. La modification porte sur le guide et les rapports. Aucune mesure de performance pour ce lot.

## 29 novembre 2026 — Affichage du placement du Hall

La [PR #223](https://github.com/c41m07/genesis-reborn/pull/223) part de `dev` à `016d7e39`. Le [contrôleur du Hall](../../app/src/Controller/GuildHallController.php) est l’unique point de rendu du [gabarit](../../app/templates/player/guild_hall.html.twig). Il calcule `may_place` pour le joueur et la guilde sélectionnés. La pose exige un commandant disponible, un financement intégral, les quorums de donateurs et de membres actuels, ainsi qu’un Hall encore à placer. Cette même décision commande déjà la recherche des sites proposés.

Le gabarit utilise maintenant `may_place` pour la disposition et pour le panneau de placement. Il répétait les conditions de disponibilité du joueur et de financement. Les messages de progression continuent d’utiliser leurs propres données. Le [service de placement](../../app/src/Service/Guild/GuildHallService.php) contrôle les droits et l’état du Hall lors de la soumission. Bénéfice de maintenance uniquement, performance non mesurée.

La [recette Playwright](../../app/tests/browser/guild-hall.spec.mjs) a été exercée avant et après la simplification sur deux projets Compose jetables avec le même schéma et le même barème de test (32 points, trois membres à huit points minimum). Le formulaire est absent tant que le financement est incomplet et pour le membre ordinaire après le dernier don. Le commandant le voit. Si le commandement change pendant que son formulaire reste ouvert, la soumission native avec confirmation et jeton de session valides est refusée. Une fois le commandement rétabli, le placement aboutit et le marqueur apparaît sur la carte. Le scénario contrôle aussi le clavier, les deux thèmes et les largeurs de 390 et 1 920 pixels.

La première exécution de référence a révélé un manifeste local pointant vers une feuille CSS absente. Les deux exécutions comparées emploient les mêmes assets recompilés en isolation. Le test attend désormais le titre exact « Dons d’installation clos », présent dans le gabarit de référence.

Les [tests d’intégration ciblés](../../app/tests/Integration/GuildHallTest.php) passent avec 14 tests et 60 assertions. Ils comprennent le seuil de 499 999 points sur 500 000, la perte de quorum, les refus de droits et d’univers et la revendication concurrente du même site. Syntaxe JavaScript, lint Twig, liens documentaires et `git diff --check` vérifiés. CI sautée selon la consigne du chantier.

## Relivraison de deux arrivées simultanées

**29 novembre 2026, base `edc96597`.** La #220 avait établi la reprise après une nouvelle livraison explicite. Cette recette suit deux [messages d’arrivée](../../app/src/MessageHandler/FleetArrivedHandler.php) sur le transport AMQP avec deux processus PHP distincts exécutant `messenger:consume async`. La nouvelle tentative de rang 1 réussit sur un autre consommateur. Lorsque les cinq tentatives reviennent au consommateur ayant subi la première erreur de savepoint, elles échouent toutes.

| Attribution de la nouvelle tentative | Observation Messenger | État durable lu depuis une connexion indépendante |
|---|---|---|
| Autre consommateur disponible | Deux envois initiaux. Une arrivée traitée d’emblée. Pour l’autre, échec au rang 0, republication automatique puis réception et réussite au rang 1 avec le même identifiant et le même jeton. | Avant tout rejeu manuel, un participant au round 1 et une dépense aller de 10 hydrogènes pour chacune des deux flottes. |
| Seul le consommateur ayant échoué reste disponible | Après le premier succès, arrêt contrôlé du consommateur sain. Le processus restant reçoit les rangs 1 à 5. Six échecs au total pour le même message. Une entrée dans `genesis_v2_failed`, aucune dans la file de travail après épuisement. | Flotte toujours `traveling`, aucune participation ni dépense de carburant pour cette flotte. Trois échéances successives du combat renouvellent le jeton et créent chacune une échéance valide. Le round reste à zéro et il n’existe encore aucun rapport. |

Dans le premier scénario, le rejeu volontaire des deux messages initiaux via RabbitMQ conserve une participation et une dépense par flotte. L’ancien jeton de combat reste sans effet, le premier round ne s’applique qu’une fois, puis la résolution et son rejeu laissent un seul rapport avec les deux renforts et un avis par destinataire. Les files de travail et d’échec sont vides. **38 assertions réussies.**

Dans le second scénario, une nouvelle soumission explicite du message d’origine à un processus neuf débloque le combat sur la base jetable. Les deux flottes ont alors chacune une participation et une dépense aller, et le combat produit un seul rapport et un avis par destinataire. La copie déjà en échec reste dans sa file. Cette reprise supervisée a été vérifiée séparément de la relivraison automatique. **43 assertions réussies.**

### Reproduction et limites

- Démarrer MariaDB et RabbitMQ dans un projet Compose privé avec stockage jetable. Conserver le routage, le transport d’échec et les délais du [fichier Messenger livré](../../app/config/packages/messenger.yaml). Le noyau de test utilise normalement un transport en mémoire. Pour cette recette, seule sa surcharge `when@test` a été retirée dans le conteneur et le DSN a désigné le broker jetable. Le type `AmqpTransport` et les files initialement vides ont été vérifiés.
- Préparer un combat synthétique avec une garnison et une flotte de deux sondes chacune, graine 77. Deux renforts du même attaquant, un chasseur chacun, réserve de 20 hydrogènes, arrivent à la première échéance. Garder l’horloge du jeu fixe. Prendre un verrou témoin sur l’univers depuis une connexion distincte et envoyer exactement deux `FleetArrived`. Attendre que les deux connexions des consommateurs soient engagées dans leur lecture verrouillée. Déclencher le round, vérifier son report avec renouvellement du jeton, puis libérer le verrou témoin.
- Observer par processus les événements Messenger de réception, d’échec, de republication et de réussite, avec identité de flotte, empreinte du jeton et rang du `RedeliveryStamp`. Comparer les effets persistés avant tout envoi volontaire. Faire avancer l’horloge et livrer les échéances de combat au véritable gestionnaire. Les arrivées et les nouvelles tentatives passent par RabbitMQ. Les ticks de combat sont déclenchés par le banc.
- Une seconde exécution du cas d’épuisement a relevé, entre les livraisons, la profondeur transactionnelle DBAL et `@@in_transaction` sur la même connexion. Après l’erreur `SAVEPOINT DOCTRINE_2 does not exist`, DBAL conserve le niveau 2 alors que MariaDB indique 0. Les échecs suivants mentionnent les savepoints 3 à 7. Le compteur serveur `Innodb_deadlocks` indiquait 0 sur cette instance. La cause initiale de la disparition du premier savepoint reste à établir.
- La première mise au point du banc a nécessité d’attendre la publication effective dans la file et d’éviter qu’un tube de journalisation non lu ralentisse les consommateurs. Les résultats ci-dessus proviennent des exécutions terminées avec ces deux corrections. La fréquence de l’incident en exploitation et les performances ne sont pas mesurées.

**Proposition soumise à décision.** Étudier une reprise sur connexion propre après un rollback incohérent, avant que le consommateur ne traite une autre livraison. Critère de validation du futur correctif : sur le scénario du consommateur unique restant, reprise automatique, file d’échec vide et mêmes effets uniques que sur le consommateur sain. Les transactions, les verrous, le contrat du worker et la règle de report du round nécessitent l’accord du propriétaire avant modification.

## Première erreur SQL lors du report d’un combat

**29 novembre 2026, base `fe3dc7fd`.** MariaDB rejette l’`INSERT INTO combat_participant` du renfort avec l’erreur **1020 / HY000** (« Record has changed since last read »). Les deux erreurs **1305 / 42000** sur `ROLLBACK TO SAVEPOINT DOCTRINE_2` viennent ensuite. La [recette précédente](#relivraison-de-deux-arrivées-simultanées) décrit les conséquences pour Messenger.

### Parcours observé

1. Le [gestionnaire d’arrivée](../../app/src/MessageHandler/FleetArrivedHandler.php) appelle [FleetService](../../app/src/Service/Fleet/FleetService.php). Dans la transaction, le consommateur acquiert le verrou sur la participation, effectue une lecture ordinaire de cette participation et attend le verrou d’univers détenu par la recette. La lecture ordinaire ouvre une vue des données en `REPEATABLE READ`.
2. Pendant cette attente, le [gestionnaire du combat](../../app/src/Service/Combat/CombatEventService.php) reporte le round. Il renouvelle le jeton du combat et enregistre la prochaine échéance en outbox. Cette transaction se termine avant que le consommateur ne poursuive son arrivée.
3. La synchronisation des files se termine normalement et libère ses savepoints. Ensuite, `joinAttack()` prépare le participant et la notification de renfort. Le [flush de la notification](../../app/src/Service/Notification/NotificationService.php) ouvre un nouveau savepoint 2. MariaDB accepte l’insertion de la dépense de carburant, puis refuse celle du participant. La dépense disparaît avec le rollback. Sur une connexion indépendante, la flotte est toujours en trajet, sans participant ni dépense aller.
4. Pour la connexion en échec sur le schéma migré, Performance Schema donne les instructions successives 93 à 97 : création du savepoint (succès), insertion du carburant (succès), insertion du participant (1020), puis deux tentatives de rollback vers le savepoint absent (1305). Au retour dans Messenger, DBAL indique un niveau de transaction de 2 et MariaDB indique `@@in_transaction = 0`.

### Témoins sur base migrée

| Flottes livrées | Écriture sur une connexion distincte | Arrivées validées | Arrivées en erreur 1020 |
|---:|---|---:|---:|
| 1 | Aucun report | 1 | 0 |
| 2 | Aucun report | 2 | 0 |
| 1 | Report avant la réception | 1 | 0 |
| 2 | Report avant la réception | 2 | 0 |
| 1 | Report pendant l’attente | 0 | 1 |
| 2 | Report pendant l’attente | 1 | 1 |
| 1 | Modification isolée du jeton pendant l’attente | 0 | 1 |
| 1 | Insertion isolée de l’échéance en outbox pendant l’attente | 1 | 0 |

Les deux derniers témoins séparent les écritures du report sur les seules données synthétiques. La modification de `combat_event.dispatch_token` pendant l’attente suffit à reproduire le conflit sur l’insertion du participant qui référence ce combat. La seule insertion en outbox laisse l’arrivée aboutir. Le jeton de combat et celui du message de flotte ont des fonctions distinctes. L’erreur survient lors de l’écriture SQL du participant.

Une seule arrivée suffit. Avec deux arrivées du même attaquant, la barrière observe un consommateur en attente sur `universe` et l’autre sur `player_universe`. Le compteur serveur `Innodb_deadlocks` reste à zéro. Aucune attribution de boost n’intervient dans ces essais. L’hypothèse d’un ordre de verrous inversé avec un boost reste un parcours distinct à examiner.

### Protocole et limites

SchemaTool a d’abord reproduit la séquence 1020 → 1305 → 1305. La série de huit témoins a ensuite utilisé une nouvelle instance MariaDB 11.8.9 et RabbitMQ jetables, avec toutes les migrations jusqu’à `Version20261129150000`. Chaque essai restaure la même référence synthétique puis prépare les acteurs. Niveau d’isolation `REPEATABLE READ`, `innodb_snapshot_isolation=1`, PHP 8.4 et vrais consommateurs `messenger:consume async`. Aucun réglage d’isolation n’a été modifié pour obtenir le résultat.

Le banc reprend la première échéance à +60 secondes et la graine 77 de la #224. Il compare les messages de première livraison et les lignes persistées avant la reprise différée. La trace serveur provient de `performance_schema.events_statements_history_long`, avec les collecteurs `events_statements_current` et `events_statements_history_long` actifs. La chronologie est triée par `EVENT_ID` sur la connexion en échec. Les empreintes SQL suffisent pour identifier les tables et les codes d’erreur.

Les huit témoins sur migrations passent avec 109 assertions de recette, y compris les cas où l’échec est attendu. Les fréquences en exploitation et le gain de performance restent non mesurés. La proposition de récupération du worker après un rollback incohérent reste soumise au propriétaire. Un futur correctif doit aussi repasser le témoin du report pendant l’attente, préserver le report, les jetons et les droits, et permettre une reprise sans double effet.

## Reprise sur le même consommateur

Correctif de fiabilité autorisé après la #225. La [PR #226](https://github.com/c41m07/genesis-reborn/pull/226) part de `dev` à `d2dbe6c6`. Le risque pour le joueur était de laisser une flotte en trajet et le premier round en attente après épuisement des tentatives.

| Vérification sur données synthétiques | Avant | Après |
|---|---|---|
| Rollback serveur entre deux transactions Doctrine imbriquées | Savepoint absent, profondeur DBAL de 2 pour 0 côté MariaDB après l’événement d’échec | Profondeur de 0, nouvelle session MariaDB et transaction suivante validée |
| Deux arrivées et report pendant leur attente, seul le consommateur en échec reste disponible pour la relivraison | Une flotte arrive. Pour l’autre, les quatre premières relivraisons échouent sur le même processus en 20 s et Messenger programme la cinquième. La #224 avait suivi ce cas jusqu’à épuisement des cinq tentatives | Deux passages indépendants réussis, 46 assertions chacun. Une relivraison sur le même processus avec le jeton d’origine suffit |
| État persistant après rejeu des deux arrivées et des échéances | Le premier round restait bloqué dans la #224 | Une participation au round 1 et une dépense de 10 hydrogènes par flotte, un combat résolu, un rapport, un avis par participant destinataire. Files de jeu et d’échec vides |

Même scénario avant et après sur MariaDB et RabbitMQ jetables, données synthétiques restaurées depuis le même schéma migré, même horloge et même graine. Le conflit initial reste reproductible. La correction porte sur la reprise après cet échec. La fréquence du conflit en exploitation et le gain de performance restent non mesurés.

[`WorkerTransactionRecoveryListener.php`](../../app/src/EventListener/WorkerTransactionRecoveryListener.php) intervient sur l’événement d’échec, avant les métriques et la décision de relivraison. Le conteneur de production confirme cet ordre. [Le test de régression](../../app/tests/Integration/WorkerTransactionRecoveryTest.php) vérifie aussi qu’un échec ordinaire conserve la connexion saine. Retour arrière possible en retirant le listener, sans conversion de données.

Contrôles locaux de la #226. Les deux nouveaux tests passent avec 12 assertions. Sur les 40 cas de combat, de récupération et d’outils stratégiques, 38 passent au premier lancement. Les deux autres échouent dans la préparation SchemaTool sur des tables laissées par le banc migré. Tous deux passent après recréation de la base jetable vide (35 assertions). Le conteneur Symfony de production passe le lint. CI sautée sur demande du propriétaire.

## Interblocages entre départ de flotte et attribution de boost

**Diagnostic sur `dev` à `831bd578`.** Deux transactions concurrentes peuvent chacune détenir la ligne attendue par l’autre. MariaDB interrompt alors l’une des actions (erreur 1213, SQLSTATE 40001). Lors des essais, cela a touché le combat dans le premier scénario et le départ demandé par le joueur dans le second.

| Attribution | Ordre établi par le code et par InnoDB | Effet observé |
|---|---|---|
| Boost de mission pour une attaque ordinaire gagnante | [CombatEventDueHandler](../../app/src/MessageHandler/CombatEventDueHandler.php) → [résolution](../../app/src/Service/Combat/CombatEventService.php) verrouille la planète, puis [grant](../../app/src/Service/Boost/BoostGrantService.php) demande la participation du vainqueur. Le [POST du départ](../../app/src/Controller/FleetController.php) appelle [send](../../app/src/Service/Fleet/FleetService.php), qui détient cette participation et demande la même planète comme cible. | Départ validé. MariaDB annule le combat. Le rollback du savepoint remonte une erreur 1305 qui enveloppe l’erreur 1213. |
| Boost hebdomadaire pour un lauréat | [La commande](../../app/src/Command/BoostEventsTickCommand.php) appelle [tick](../../app/src/Service/Boost/BoostEventService.php), qui détient le verrou de l’univers avant de récompenser le joueur. Le départ du lauréat détient sa participation puis demande cet univers dans [ActionGuard](../../app/src/Service/Colony/ActionGuard.php). | Événement clôturé. MariaDB annule le départ. La soumission HTTP échoue et peut être rejouée avec la même clé. |

### Recette reproductible sur données synthétiques

Restaurer pour chaque essai le même schéma MariaDB 11.8 migré jusqu’à `Version20261129150000`. Utiliser deux processus Symfony indépendants et une troisième connexion pour la barrière. Préparer le formulaire authentifié avant la barrière, puis soumettre `POST /flottes/envoyer` avec son CSRF, une sonde parmi quatre, vitesse 100 %, destination connue et clé de requête fixe. Conserver le même joueur, la même cible et la même horloge entre le témoin séquentiel et la variante concurrente.

1. **Combat.** Au 21 octobre 2026 à 12 h UTC, ouvrir une attaque ordinaire de deux chasseurs sur une planète adverse, avec une graine de 77. À 12 h 10, retenir l’univers sur la connexion témoin. Soumettre le départ d’espionnage du même attaquant vers cette planète et observer son attente sur l’univers. Lancer le handler du combat avec son jeton initial et observer son attente sur la participation. Libérer l’univers. Le rapport du dernier interblocage InnoDB montre les deux clés primaires attendues, `planet` et `player_universe`.
2. **Rotation.** Ouvrir l’événement combat le 9 novembre à 0 h UTC et enregistrer 5 000 points de dégâts pour le futur lauréat. Au 16 novembre à 0 h, retenir la ligne de cet événement. Lancer `app:boost-events:tick` et observer son attente sur la ligne retenue. Soumettre le départ du lauréat, attendre sa lecture verrouillée sur l’univers, puis libérer l’événement. InnoDB désigne les clés primaires de `player_universe` et `universe`.
3. **Rejeu.** Sur des connexions neuves, relancer les deux actions avec le jeton et la clé d’origine, puis les répéter. Vérifier une seule récompense pour le bénéficiaire et sa source, un rapport pour le combat ou un événement clôturé pour la rotation. Dans les deux cas vérifier une flotte d’espionnage en trajet, un reçu de départ, une échéance d’outbox avec le jeton de cette flotte, trois sondes restantes et le même stock d’hydrogène après le dernier rejeu.

La série finale totalise 62 assertions. Chacun des deux témoins séquentiels passe avec 14 assertions et zéro nouvel interblocage. Chacune des deux recettes concurrentes passe avec 17 assertions et une augmentation de 1 du compteur serveur `Innodb_deadlocks`, l’échec initial attendu faisant partie du diagnostic.

Le rejeu du diagnostic est explicite. La relivraison automatique testée dans la #226 concerne les messages Messenger. Une nouvelle soumission HTTP dépend du joueur. La fréquence de ces collisions en exploitation et les performances restent non mesurées.

**Décision à prendre.** Autoriser une correction de l’ordre des verrous pour ces deux parcours. Traiter séparément la résolution du combat et la distribution hebdomadaire, car les lignes concernées diffèrent. Le critère de clôture du correctif est que les deux actions concurrentes aboutissent, avec zéro nouvel interblocage et les mêmes effets uniques au rejeu. Préserver les contrôles d’accès, l’atomicité des récompenses et les gardes spécifiques à la conquête et à l’occupation.

## Correction de la clôture hebdomadaire

La [PR #228](https://github.com/c41m07/genesis-reborn/pull/228) corrige le second scénario de la #227, avec accord du propriétaire. La transaction verrouille les participations des contributeurs aux événements échus par identifiant, puis les univers et les événements. Elle relit la liste sous ces verrous avant la première écriture. Si une nouvelle participation est apparue pendant l’attente, elle libère les verrous et recommence. La programmation, la clôture et les récompenses sont validées ensemble.

Sur la même base synthétique migrée et avec le même départ HTTP que la #227, le témoin séquentiel passe avec 14 assertions. En concurrence, le POST attend la participation détenue par la rotation. Une fois la barrière sur l’événement levée, la commande et le POST aboutissent du premier coup. Le compteur d’interblocages varie de zéro, contre un avant correction. Les 18 assertions incluent le départ unique, la récompense et le stock après rejeu. Les suites WeeklyRotationTest et BoostSystemTest passent avec 19 tests et 215 assertions, dont le cas d’un second lauréat dont la contribution est validée pendant l’attente. Temps en exploitation et performances non mesurés.

## Correction de la récompense du combat ordinaire

La [PR #229](https://github.com/c41m07/genesis-reborn/pull/229) part de `dev` à `e767ab67`, après la #228. La résolution vérifie d’abord le jeton, l’échéance et les arrivées à traiter. Si un combat ordinaire a des bénéficiaires possibles, elle relève leurs identifiants puis libère le combat. La transaction suivante prend les participations par identifiant, puis le combat et la planète. Elle revérifie le jeton et les arrivées. Si un nouveau bénéficiaire est apparu, elle reprend avec la liste élargie avant toute attribution. Le résultat du combat détermine toujours qui reçoit la récompense. L’occupation garde son enregistrement des forces et son ordre de verrouillage propres.

| Recette | Résultat après les deux corrections |
|---|---|
| Deux témoins séquentiels et deux départs HTTP concurrents de la #227, sur le même schéma migré | Chacun des deux témoins passe avec 14 assertions. Chacune des deux variantes concurrentes passe avec 18 assertions. Les deux actions aboutissent au premier passage. Le compteur MariaDB augmente de zéro dans chaque variante, contre un avant. Le rejeu conserve un départ, le stock d’hydrogène et une récompense par source. |
| Une autre mission obtient le dernier boost quotidien pendant que le combat attend son propriétaire | Le combat se termine par une victoire et un seul rapport. Après rejeu, seul le boost de l’autre mission existe. Ce test de régression figure dans CombatEventTest. |
| Un combat contribue à 23 h 59 min 59 s UTC et la rotation clôture à minuit | Deux processus attendent respectivement la planète et le joueur. Après libération de la planète, les deux terminent. La clôture inclut les dégâts du combat en plus des 5 000 points initiaux. Un seul rapport, un boost de mission et un boost hebdomadaire après rejeu. Zéro nouvel interblocage, 13 assertions. |
| Deux renforts déjà échus et relivraison sur le même consommateur RabbitMQ | Le combat reporte le round. L’arrivée en échec reprend à la première relivraison, le combat se résout et les files se vident. La recette de la #226 passe avec 46 assertions. |

Les suites locales CombatEventTest, WeeklyRotationTest, OccupationCaptureTest, OccupationStartTest et PlanetOccupationTest passent avec 82 tests et 768 assertions. Le lint du conteneur Symfony de production et la syntaxe PHP des fichiers touchés passent également. La vérification porte sur la fiabilité. Un round avec des bénéficiaires possibles peut demander une transaction de lecture supplémentaire. Son coût en exploitation reste non mesuré.

## Rattrapage à l’échéance d’un renfort

Le propriétaire a retenu la règle A. Le rattrapage du combat s’arrête au dernier round couvert par le contrôle des arrivées. Les attaques, défenses et orbites déjà autorisées en vol conservent leur heure d’arrivée prévue lorsqu’un worker les traite en retard. La [PR #230](https://github.com/c41m07/genesis-reborn/pull/230) part de `dev` à `432bcb11`. [Décision](../DECISIONS.md#renforts-à-léchéance-dun-round--29-novembre-2026) et [règles](../REGLES.md).

| Scénario sur données synthétiques | Résultat observé |
|---|---|
| Contrôle à +119 s avec un défenseur en route pour +120 s. Le processus attend réellement le verrou de planète. L’horloge avance à +121 s avant la libération du verrou. | Sur la référence, deux rounds sont validés. Après correction, seul le premier est validé. Le message de combat suivant attend la livraison de la flotte. Le défenseur entre au deuxième round avec son heure prévue. Le premier round reste identique et un seul rapport est produit. |
| Arrivées traitées à +601 s pendant que le combat reste ouvert | L’attaque, la défense et l’orbite autorisée prévues à +600 s sont inscrites une fois au round 10, y compris après rejeu. Une défense prévue à +601 s repart sans inscription. |
| Arrivées simultanées et reprise sur le même consommateur RabbitMQ | La recette de la #226 passe avec 46 assertions. La relivraison termine l’arrivée et préserve l’unicité des effets. |
| Combat juste avant la clôture hebdomadaire | Les deux processus aboutissent. Les dégâts du dernier round comptent dans l’événement. La recette de la #229 passe avec 13 assertions. |

Les suites de combat, d’orbite et d’occupation passent sur MariaDB isolée avec 57 tests et 451 assertions. Les deux tests ciblés sur la révision livrée passent avec 47 assertions. Le conteneur Symfony de production passe le lint.

Ce lot tranche la dernière question de gameplay du suivi. Le changement porte sur l’ordre chronologique des actions. Les mesures de performance en exploitation restent hors de cette recette.

## Revue ponytail — lot 1 sur 4, attribution des rangs

Sur la base `eb9a8794`, [LeaderboardService](../../app/src/Service/Player/LeaderboardService.php) reparcourait les lignes du classement pour retrouver chaque participation après chacun des cinq tris. La révision `5eb10b30` utilise `uasort` pour conserver l’index de chaque ligne. Chaque rang est écrit directement à cet index. Le comparateur par score puis par pseudo et le tri final par points sont conservés.

| Joueurs synthétiques | Avant | Après |
|---:|---:|---:|
| 10 | 0,034 ms | 0,020 ms |
| 100 | 1,478 ms | 0,434 ms |
| 1 000 | 189,342 ms | 10,549 ms |

Médianes de 11 passages à chaud par version, avec ordre d’exécution alterné, sous PHP CLI 8.4.16, OPcache CLI désactivé. Le chronométrage couvre les cinq tris, l’attribution des rangs et le tri final. Données déterministes identiques avec identifiants non consécutifs, égalités de scores et pseudos de casse différente. Les tableaux complets des deux versions sont strictement identiques pour 0, 1, 10, 100 et 1 000 joueurs. Le coût SQL, le temps HTTP et le rendu navigateur restent non mesurés.

La [suite de classement](../../app/tests/Integration/DailyLeaderboardTest.php) couvre les relevés historiques, les rangs indépendants et le gel des scores. Une nouvelle régression vérifie aussi que les cinq rangs restent rattachés au bon joueur quand l’ordre alphabétique diffère de l’ordre des points. La recette HTTP sur MariaDB isolée exerce les routes authentifiées `/classement` et `/api/classement` avec deux joueurs classés et un troisième dans un autre univers.

Résultats locaux : la recette HTTP passe sur la référence (19 assertions). Sur la révision livrée, la suite et la recette HTTP passent ensemble avec 12 tests et 107 assertions. Push direct vers dev demandé par le propriétaire, CI non lancée.

## Revue ponytail — lot 2 sur 4, persistance de l’installation

Sur la base `5df90331`, [verify-install.sh](../../scripts/verify-install.sh) relançait [le seed démo](../../app/src/Command/SeedDemoCommand.php) après le redémarrage. Le seed peut recréer un compte absent ou sélectionner à nouveau sa participation. La commande pouvait donc annoncer une conservation alors qu’elle venait de réparer la perte.

La révision `15222399` lit les identifiants du compte démo, de sa participation active et de l’univers avant l’arrêt. La jointure vérifie que la participation appartient au compte et correspond à l’univers attendu. Après redémarrage, le script exige le même résultat avant de rejouer le seed et l’import.

Recette locale du 29 novembre 2026, depuis `make verify-install` sur deux installations vierges isolées :

- Avec les données intactes, le schéma est valide, les trois identifiants sont conservés et la commande aboutit.
- Dans la copie réservée au test négatif, une instruction SQL efface uniquement le lien vers la participation active après le redémarrage, juste avant la seconde lecture. La commande échoue avec le diagnostic de perte, avant le seed et le message de succès.

Ce contrôle porte sur le compte témoin et sa participation active. Le temps d’installation est non mesuré. CI non lancée.

## Revue ponytail — lot 3 sur 4, décompte des événements

Sur la base `8e50f351`, le [contrôleur du décompte](../../app/assets/controllers/event_countdown_controller.js) réécrivait « Événement terminé » chaque seconde jusqu’à la déconnexion du [tiroir](../../app/templates/ui/event_drawer.html.twig). La révision `666ec6a3` arrête le minuteur dès que le décompte atteint son état final, y compris lors du premier affichage. Une date illisible conserve le texte initial et annule le minuteur.

Le [test de régression Playwright](../../app/tests/browser/header-context.spec.mjs) passe par l’inscription, la sélection d’univers et la page de colonie. Il utilise une annonce synthétique, l’horloge de Chromium et un observateur des mutations du décompte. Il vérifie les libellés avant le début, pendant l’événement et à l’échéance, puis répète la mesure après rechargement à échéance dépassée. Chaque version utilise un bundle compilé avec `make assets` et une base jetable. Un contrôle JavaScript séparé exerce aussi la date invalide, la reconnexion avec des dates valides et la déconnexion.

Sur cinq secondes d’horloge navigateur, le nombre de mutations observées passe de **5 à 0** après la transition et de **5 à 0** au chargement d’un événement déjà terminé. Le temps CPU et le rendu global de la page restent non mesurés. Les quatre scénarios Playwright ciblés passent, dont le tiroir au clavier en thèmes clair et sombre à 320, 390, 768 et 1 440 px. CI non lancée.

## Revue ponytail — lot 4 sur 4, dépendances Symfony inutilisées

Sur la base `cc68d409`, la référence à l’EntityManager du [service de rotation](../../app/src/Service/Boost/WeeklyRotationService.php) et l’instance d’EmpireActivityService du [contexte d’univers](../../app/src/Service/Universe/UniverseContext.php) apparaissaient uniquement dans leurs constructeurs. Symfony instancie ces services par autowiring. La révision `0f5342d6` retire les deux paramètres et l’import Doctrine devenu inutile. Le contexte utilise toujours la constante `EmpireActivityService::REQUEST_ATTRIBUTE` pour transmettre la participation validée au suivi d’activité.

Le 29 novembre 2026, `lint:container` réussit en environnements Symfony `prod` et `test` dans un projet Compose isolé. Avec une base MariaDB jetable, `make test-php` réussit sur [WeeklyRotationTest](../../app/tests/Integration/WeeklyRotationTest.php), [AdminDedicatedPagesTest](../../app/tests/Controller/AdminDedicatedPagesTest.php), [GameplayAccessTest](../../app/tests/Controller/GameplayAccessTest.php) et [EmpireActivityTest](../../app/tests/Controller/EmpireActivityTest.php) : 36 tests et 502 assertions. Ils exercent notamment les formulaires HTTP d’administration, le rejeu et la concurrence des rotations, les refus entre joueurs et univers, ainsi que l’enregistrement d’activité pour la participation sélectionnée. Bénéfice de maintenance : deux dépendances en moins à fournir. Performance non mesurée. Push direct vers `dev`, CI non lancée.
