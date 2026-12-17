# Réglages et études d’équilibrage

## Historique : kit T1 et ancien barème quotidien

Le kit T1 de la première planète des nouveaux comptes et l’ancien barème quotidien
expérimental constituaient un même lot. Stocks initiaux : 5 000 métal, nano,
hydrogène et antimatière, 0 électricité. Le reste des dotations existantes,
des capacités et des taux reste inchangé. Le barème `daily_reward_experiment` reste
disponible aux relectures de simulation historique : le retrait joueur accorde
maintenant les [bonus temporaires](REGLES.md#bonus-quotidiens-temporaires).

| Jour de retrait | Métal | Nano |
| --- | ---: | ---: |
| J1 | 500 | 250 |
| J2 | 750 | 400 |
| J3 | 1 000 | 500 |
| J4 | 1 250 | 650 |
| J5 | 1 500 | 750 |
| J6 | 1 750 | 900 |
| J7 | 2 500 | 1 250 |

Le simulateur historique décrit ci-dessous reste une référence avec le kit
10 000, pas une prédiction automatique avec le nouveau kit. Un rejeu contrôlé
de l’arbre b503f120, en Omega ×1 position 5 et cadences fixes, a comparé le kit
T1 sans prime au kit de référence : 56 h 06 min 15 s au lieu de 48 h 06 min 15 s
à trois sessions de 30 min ; 72 h 06 min 15 s au lieu de 56 h 06 min 15 s à
trois sessions de 15 min. La première centrale démarre à H0 sans électricité.
Avec le barème expérimental et une autre priorité d’achats, le même modèle a
atteint 48 h 06 min 15 s à 00 h et 08 h Europe/Paris, mais pas à 22 h (56 h
06 min 15 s). Il ne s’agit pas d’une garantie : les horaires des retraits et les
fenêtres de jeu changent le résultat. Aucun système saisonnier n’est livré
par ce lot. Les effets compétitifs, le cumul J7 et les échanges restent à
mesurer avant de fixer les montants.

## Rejeu du 28 novembre 2026 — laboratoire

Avec le laboratoire Basique à 4 800 métal, 2 600 nano et 30 minutes au niveau 1, le scénario de première colonisation en Omega ×1 atteint la position 6 en 37 h 47 min 23 s si chaque action démarre dès que possible. Avec trois connexions par jour, l’arrivée a lieu après 56 h 06 min 15 s, aussi bien pour des sessions de 15 minutes que de 30 minutes.

Le test d’intégration `testFreshEmpireCanColonizeWithThreeHalfHourSessionsPerDay` rejoue les sessions de 30 minutes depuis l’inscription, avec le kit réel et les services de jeu. Le joueur lance Protocoles de colonisation à 40 h, commande le colonisateur à 48 h et l’envoie à 56 h. L’horloge du test vérifie l’acquisition de la deuxième planète à 56 h 06 min 15 s.

## Rejeu du 25 novembre 2026

Avec les nouveaux prix et productions, le scénario de première colonisation ci-dessous atteint la position 6 en 33 h 11 min 59 s lorsque chaque action est lancée dès que possible. À trois sessions de 30 minutes par jour, le laboratoire de niveau 2 permet de lancer Protocoles de colonisation à 32 h, pour 28 154 secondes et 47 000 électricité. L’arrivée a lieu à 48 h 06 min 15 s. Les résultats du 19 novembre qui suivent décrivent l’ancienne grille.

## Première colonisation — 19 novembre 2026

Rejouer les parcours hors base avec `make -s console CMD=app:balance:simulate-colonization`.
La sortie JSON contient les dates de lancement et de fin de chaque opération,
leurs coûts et le carburant réservé. Le scénario utilise le kit d’inscription
d’Omega ×1, en position 5, avec une centrale B5, des mines métal/nano B3 et les
prérequis financés du laboratoire B2, de la batterie et du chantier B2.
La cible est la position 6 libre du système de départ, déjà découvert. Le vol
dure 6 min 15 s et réserve 3 H, sans rival ni interception. Aucun don, raid,
événement, boost ou stock ajouté. La comparaison rétablit les 80 h sur ce
même catalogue pour la colonne « avant ». Le parcours achète uniquement
des profils Basiques, identiques de part et d’autre de la bascule.

Les sessions commencent à l’inscription puis toutes les 24, 12 ou 8 h.
Seuls les lancements attendent une connexion. La production, les opérations payées
et le vol continuent entre les sessions. Chaque file simulée lance une opération
à la fois, sans achat anticipé des niveaux en attente. Le jeu permet ces achats,
ce qui peut raccourcir certaines attentes. Les choix de construction sont fixes.

| Cadence | Avant, sessions de 15 min | Après, 15 min | Avant, sessions de 30 min | Après, 30 min |
| --- | ---: | ---: | ---: | ---: |
| 1 connexion/j | 312 h 06 | 168 h 06 | 288 h 06 | 144 h 06 |
| 2 connexions/j | 240 h 06 | 84 h 06 | 216 h 06 | 72 h 06 |
| 3 connexions/j | 208 h 06 | 56 h 06 | 200 h 06 | 48 h 06 |
| Actions dès que possible | 178 h 44 | 33 h 52 | 178 h 44 | 33 h 52 |

À trois sessions de 30 min, la recherche est lancée à 32 h, le colonisateur à
40 h et le vol à 48 h. Avec 15 min, le premier niveau de chantier entamé à
16 h occupe encore la file à la fin de la session. Le deuxième niveau est lancé
à 24 h, la batterie à 32 h et la recherche (46 800 E) à 40 h. Le colonisateur
est lancé à 48 h et l’arrivée suit la connexion de 56 h. La cible est compatible
avec le scénario de 30 min, avec huit heures d’écart selon la fenêtre de présence.

Le parcours navigateur de colonisation couvre un compte déjà équipé. La mise en
file anticipée, la concurrence et des horaires de connexion plus réalistes
restent à comparer.

## Équilibrage des prix Basiques et Intermédiaires

Mesures du 18 novembre 2026 sur B48/52, I35/35/30 et S25/35/30/10.
À vitesse ×1 en position 5, le parcours économique jusqu’aux niveaux cibles
B25/I10 passe de 134,3 h à 114,1 h. Les attentes de métal et de nano passent
respectivement de 14,6 h et 99,9 h à 51,2 h et 54,4 h.

Depuis la même infrastructure, le financement de 100 chasseurs Intermédiaires
passe de 3,6 h d’attente de nano à 4,8 h d’attente d’antimatière. Dans le parcours
jusqu’au Supérieur 10, son premier accès passe de 81,8 h à 65,7 h. Une flotte
composée de 50 chasseurs, 10 frégates et 2 cuirassés Supérieurs demande 21,4 h
d’attente d’antimatière et 0,8 h d’hydrogène avec la nouvelle grille.

Les simulations sont hors base et excluent raids, échanges et carburant des
flottes actives. Les attentes par ressource peuvent se chevaucher entre
files. Les prix détaillés et les budgets conservés sont dans [COUTS.md](COUTS.md).

## Répartition retenue le 16 novembre 2026, référence historique

Après les études, l’utilisateur retient B40/60, I30/50/20 et S25/35/30/10.
Cette grille conservait exactement les 156 budgets de base et tous
les paramètres hors prix. Cette décision remplace les recommandations préalables
ci-dessous, conservées comme résultats datés. Les courbes et arrondis habituels restent
appliqués ; paiements existants et surcharges d’univers restent préservés.
Les résultats de validation et l’état de livraison sont dans le [suivi](PROGRESSION_CARBURANT_UNITES.md).

## Nouvelle proposition B/I/S — étude avant décision, 16 novembre 2026

L’[étude complémentaire](archives/SIMULATIONS_GRILLE_PROPOSEE.md) mesure B40/60, I30/50/20 et
S25/35/30/10, puis B50 avec les mêmes nouveaux I/S. La proposition complète augmente
les attentes nano puis antimatière et ralentit plusieurs objectifs, avec un gain sur
la reconstruction des défenses B. I30/50/20 seul présente un compromis distinct :
économie plus rapide et grande formation I plus lente. Les profils de base conservent
exactement leur valeur, y compris le budget impair du piège S grâce à H10.
La recommandation de compromis B actuel / I40/40/20 / S actuel reste distincte d’une
option privilégiant l’économie avec I30/50/20. Aucun réglage n’est activé ni publié.

## Comparaison séparée des prix — 16 novembre 2026

Le [complément par rang](archives/SIMULATIONS_COUTS_PAR_RANG.md) compare les prix courants,
B seul, I seul et B + I sur 108 parcours distincts. Le changement B provoque le retard
des premiers accès I dans les politiques testées. I seul conserve ces accès et améliore
les parcours économiques et la grande formation I ; c’est le candidat recommandé pour
une validation supplémentaire, B et S conservés. Les gains B sur colonies/reconstruction
restent documentés. Cette recommandation n’active aucun prix ; les arrondis et la
sensibilité à une production d’antimatière faible restent à traiter avant activation.

## Étude conjointe — lot 4 du 16 novembre 2026

Le [rapport reproductible](archives/SIMULATIONS_PROGRESSION_ECONOMIE.md) mesure 54 parcours
financés avec les nouveaux prérequis, durées, carburants et six profils civils,
ainsi que 36 devis de navigation et des combats à graines fixes. Le candidat
B50/50 et I40/40/20 accélère les colonies testées mais retarde certains accès I/S.
Les petites missions choisies laissent un surplus H ; des sorties répétées de
500 chasseurs peuvent encore attendre du carburant. La masse civile modifie le
ciblage, sans avantage démontré à budget comparable ; le plafond technique du
moteur de cette étude était de 5 000 unités. Voir les [limites actuelles](CADRAGE_OUTILS_STRATEGIQUES.md#limites-de-flotte-et-calcul). Les hypothèses et limites sont détaillées dans le rapport.
Aucun prix, rendement, contre ou plafond n’est modifié à partir de ces résultats.

## Unités civiles — lot 3 du 16 novembre 2026

Les six [profils économiques](UNITES_ECONOMIQUES.md) sont ajoutés sans changer les
statistiques, coûts ou contres des 150 profils existants. Les tirs visant ces
unités sans arme utilisent le coefficient neutre ×1 validé. La production locale
et ses limites sont testées ; les études historiques ci-dessous ne mesurent pas
cette nouvelle composition ni son effet de masse. Les simulations conjointes,
la reconstruction et le risque de surproduction d’hydrogène sont mesurés dans le rapport du lot 4 ci-dessus.
Le candidat B50/50 et I40/40/20 reste non activé.

## Durées et carburant — 15 novembre 2026

Les [grilles et mesures courantes](DUREES_CARBURANT.md) remplacent les anciennes
durées de départ des recherches, vaisseaux et défenses ainsi que le carburant
uniforme. Les statistiques, vitesses, soutes, réservoirs, productions, plafonds et
prix hors taxe électrique restent conservés. Les études datées ci-dessous gardent
leurs hypothèses historiques ; leurs délais ne valident pas cette nouvelle version.

Références datées des choix validés. Les décisions les plus récentes de
[DECISIONS.md](DECISIONS.md) et [REGLES.md](REGLES.md) priment sur les exemples
historiques. Les valeurs réellement appliquées sont dans `app/config/game/`,
avec les éventuelles surcharges d’univers. Aucun réglage n’est modifié par ce regroupement.

## Combat R14

### Équilibrage R14 — branche Alpha, 5 novembre 2026

R14 est adopté explicitement pour les tests Alpha. Il reprend le candidat final de l’étude, sans recalibrage pendant son intégration. Il couvre les neuf classes ci-dessous. Les statistiques et les prix des furtifs, corvettes, unités de soutien et défenses restent conservés ; les nouvelles mécaniques communes les concernent aussi.

#### Statistiques effectives au rang basique, sans recherche

| Classe | Structure | Bouclier | Attaque | Tirs | Précision | Tracking | Évasion | Signature | Secondaire : attaque × tirs |
|---|---:|---:|---:|---|---:|---:|---:|---:|---|
| Chasseur | 150 | 50 | 24 | 2–3 | 55 | 75 | 60 | 20 | — |
| Intercepteur | 215 | 40 | 35 | 1–3 | 30 | 85 | 75 | 18 | — |
| Chasseur lourd | 500 | 200 | 26 | 4–4 | 65 | 75 | 50 | 35 | — |
| Bombardier | 632 | 158 | 146 | 1–2 | 65 | 80 | 45 | 40 | — |
| Frégate | 1048 | 286 | 32 | 18–19 | 75 | 80 | 35 | 35 | — |
| Croiseur | 3509 | 1404 | 160 | 7–9 | 100 | 65 | 14 | 50 | 254 × 2 |
| Destroyer | 1600 | 600 | 467 | 2–4 | 100 | 70 | 8 | 45 | 100 × 6 |
| Cuirassé | 5079 | 2540 | 160 | 17–18 | 100 | 65 | 11 | 60 | 224 × 4 |
| Capital | 6349 | 3175 | 160 | 42–43 | 100 | 70 | 8 | 70 | 240 × 8 |

Les secondaires visent la catégorie `light` (chasseur, intercepteur, furtif), avec +50 points de précision avant le coefficient. Le chasseur lourd appartient à une autre catégorie. Pour le bombardier, la base brute d’attaque est 145,5 : l’arrondi supérieur par rang donne 146 / 219 / 328, avant recherche.

Structure, bouclier et dégâts suivent 1 / 1,5 / 2,25. Les autres valeurs de mobilité et les facteurs de coût/durée de rang restent séparés. Aucun tir rapide intrinsèque au rang n’est ajouté : seuls les effets technologiques existants en accordent.

#### Valeurs économiques de construction, sans recherche

Valeur = 2 × métal + 4 × nano + 8 × antimatière + hydrogène, calculée sur les coûts réellement arrondis de chaque ressource. Les profils complets sont dans `config/game/ships/*.yaml`, au format JSON. Les recherches de réduction des coûts s’appliquent ensuite normalement.

| Classe | Basique | Intermédiaire | Supérieur |
|---|---:|---:|---:|
| Chasseur | 6000 | 7504 | 9380 |
| Intercepteur | 7352 | 9198 | 11502 |
| Chasseur lourd | 14800 | 18506 | 23140 |
| Bombardier | 21502 | 26886 | 33608 |
| Frégate | 45560 | 56960 | 71198 |
| Croiseur | 121730 | 152180 | 190210 |
| Destroyer | 84222 | 105284 | 131602 |
| Cuirassé | 220502 | 275630 | 344544 |
| Capital | 377552 | 471944 | 589934 |

Un vaisseau survivant endommagé ne perd pas sa valeur de construction. Le carburant, le fret, le butin et les dommages de structure doivent être suivis séparément. Aucun coût de réparation n’est ajouté.

#### Coefficients de spécialisation

Le coefficient multiplie les dégâts et la chance de toucher, avec les bornes décrites plus bas. Toutes les autres relations entre les neuf classes, y compris contre elles-mêmes, valent 1. Il n’y a aucune faiblesse réciproque automatique. Les relations vers les classes extérieures sont conservées, hors le bonus anti-défenses au sol ajouté au bombardier aux trois rangs.

| Tireur | Cibles et coefficients |
|---|---|
| Chasseur | Intercepteur × 2.04, Bombardier × 2.42 |
| Intercepteur | Chasseur lourd × 2.35, Bombardier × 2.52 |
| Chasseur lourd | Destroyer × 4.03, Frégate × 4.44, Chasseur × 4.15 |
| Bombardier | Capital × 4.38, Destroyer × 4.16, Cuirassé × 4.35, Défenses au sol × 1.30 |
| Frégate | Intercepteur × 4.5, Bombardier × 4.6, Chasseur × 8 |
| Croiseur | Chasseur lourd × 6, Frégate × 4.59 |
| Destroyer | Croiseur × 5.31, Capital × 5.06, Cuirassé × 4.53 |
| Cuirassé | Croiseur × 4.5, Frégate × 7.3, Défenses au sol × 1.15 |
| Capital | Croiseur × 8, Cuirassé × 4.8, Défenses au sol × 1.30 |

Le groupe historique `fighters` garde ses trois membres (chasseur, furtif, intercepteur). Les neuf tireurs R14 utilisent désormais des relations explicites, ce qui permet de différencier les rôles de ces membres. La corvette conserve son groupe historique. Cela n’accorde pas de nouveaux rôles au furtif ou à la corvette.

Le coefficient ×1,30 est un premier réglage du rôle anti-sol, pas une mesure du métajeu. Dans un essai synthétique sans recherche, 52 Bombardiers basiques (valeur 1 118 104) affrontent une défense de valeur 1 038 376, approximativement moitié tourelles, moitié chasseurs et intercepteurs. Sur 32 mêmes graines, ils ne gagnent aucune bataille et subissent des pertes intégrales à ×1,00, ×1,30 et ×1,40. La fraction moyenne de valeur adverse détruite passe de 13,7 % à 17,5 % puis 17,8 %. Aux rangs intermédiaire et supérieur, l’écart entre ×1,30 et ×1,40 reste inférieur à un point dans ce scénario. Les résultats justifient le réglage plus prudent mais ne préjugent pas d’autres budgets, compositions, recherches ou rangs mêlés.

#### Mécaniques appliquées

- Chance de base = borne 15–95(précision + tracking + correction de l’arme − évasion − 15). Puis borne 15–95(base × coefficient), puis ajout de 30 points par écart de rang et nouvelle borne 15–95.
- Lors d’un choix de cible, les unités dont la structure ou le bouclier est entamé sont prioritaires. La signature pondère ensuite les cibles admissibles. La cible principale est conservée pendant la salve tant qu’elle survit.
- Puissance de toute la salve = ((structure + bouclier restants)/(structure + bouclier initiaux))², mesurée au début du tour du tireur.
- Bouclier positif : recharge de 5 % du maximum en fin de round. Bouclier épuisé : aucune recharge pendant cette bataille. La restauration après combat reste inchangée.
- Sous 25 % de structure, le prochain tir qui touche teste avant ses dégâts une explosion : probabilité = max(0, 1 − structure/(0,25 × structure initiale)). Exemples : 0 % à 25 % de structure ; 20 % à 20 % ; 60 % à 10 %. Le tir qui fait entrer dans la zone critique ne déclenche pas lui-même cette explosion.
- Les tirs supplémentaires de recherche s’appliquent aux tirs principaux et secondaires, sans récursion. Les excédents de dégâts restent perdus.
- Dix rounds maximum ; élimination possible avant la limite. Si les deux camps subsistent à la limite, le défenseur gagne officiellement. Les états individuels ne sont pas persistés entre batailles.

Une escorte est une partie du budget remplacée par d’autres vaisseaux adaptés. Il n’existe pas de protection automatique des alliés, d’interposition, d’interception de missiles ou de bonus de commandement ajouté par R14.

#### Vérification et limites

Le fichier `tests/Fixtures/combat-r14.json` conserve les entrées figées et les empreintes des résultats complets de 192 combats calculés avec le simulateur de référence de l’étude : six compositions, quatre graines distinctes, deux positions, deux profils de recherche et deux couples de rangs. Ces 192 combats ne représentent donc pas 192 graines indépendantes. Les tests vérifient aussi les coûts réels et les statistiques de neuf classes × trois rangs × trois profils de recherche, ainsi que les 81 coefficients. Les graines de cette vérification servent à contrôler la transposition du moteur, pas à certifier un nouvel équilibre.

L’étude économique préalable portait notamment sur 439 configurations à demi-budget ; son minimum de rendement moyen observé était de 1,4153 valeur adverse détruite par valeur propre détruite, pour un filtre proposé de 1,25. Ce résultat moyen ne garantit pas chaque bataille, notamment dans les petits combats. Le métajeu, les configurations non échantillonnées, les furtifs, corvettes et défenses restent à mesurer en Alpha.

Les surcharges de catalogue propres à chaque univers sont conservées : elles peuvent remplacer les prix et statistiques R14. Les constructions déjà payées conservent leurs coûts enregistrés. Les combats déjà commencés gardent leurs instantanés de statistiques et coefficients, mais ne possèdent pas de version du moteur : terminer les batailles actives avant de déployer cette version pour éviter de recalculer leurs anciens rounds avec les nouvelles mécaniques.

L’intégration n’effectue aucune migration, réinitialisation d’univers ni modification de sauvegarde. Les temps, prérequis, carburants, cargaisons, vitesses, noms et assets sont conservés.

Candidat final SHA-256 : `0fd323710f8a7fbe5b5b12d99e52524988d390fc55b96e85fe576720f0e066c4`.

##### Contrôles lors de l’intégration

- `make validate` : réussi.
- Tests ciblés R14, simulateur, contres, progression de rang et isolation des surcharges : **23 tests réussis, 7 407 assertions**, dont la concordance des 192 journaux complets.
- `make test` : **158 tests, 5 erreurs et 14 échecs**. Une copie témoin externe du catalogue et du moteur précédents reproduit les mêmes tests en échec, avec 5 erreurs et 18 échecs avant actualisation des attentes de combat. Aucun nouveau test en échec n’est introduit par R14. Les problèmes restants concernent notamment les boosts/files, les prérequis, des attentes de recherche et l’entrée dans un combat pour le test de butin ; ils ne sont pas corrigés dans cette intégration.
- `make lint` : syntaxe PHP, YAML/JSON, Twig, injection des services et mapping Doctrine réussis. La dernière étape échoue car le schéma de la base n’est pas synchronisé. Aucune migration n’a été exécutée.
- `git diff --check` : réussi. Aucune modification d’interface apportée par R14 ; compilation front et tests navigateur non relancés pour ce changement.

La transposition de R14 est contrôlée ; la branche complète ne peut pas être présentée comme entièrement validée tant que ces vérifications générales restent rouges.

##### Fichiers du changement R14

- Moteur : `src/Service/Combat/CombatSimulator.php`, `src/Service/Catalog/GameCatalog.php`.
- Catalogue : `config/game/combat_modifiers.yaml` et, dans `config/game/ships/`, `fighter.yaml`, `interceptor.yaml`, `heavy_fighter.yaml`, `bomber.yaml`, `frigate.yaml`, `cruiser.yaml`, `destroyer.yaml`, `battleship.yaml`, `capital.yaml`.
- Tests : `tests/Service/CombatSimulatorTest.php`, `tests/Service/CombatCountersTest.php`, `tests/Service/BalanceMechanicsTest.php`, `tests/Integration/CatalogBalanceTest.php`, `tests/Service/R14RegressionTest.php`, `tests/Fixtures/combat-r14.json`.
- Documentation : `docs/DECISIONS.md`, `docs/REGLES.md`, `docs/BALANCING_R14.md`.

## Production des bâtiments

### Production et progression des bâtiments — 18 novembre 2026

Les valeurs ci-dessous sont les bases du 18 novembre. Les débits actuels incluent la croissance composée de la production et, depuis le 28 novembre, celle de la consommation électrique. [Formules par rang](REGLES.md#progression-économique-par-rang).

Le doublement initial de la production de nano et de sa consommation électrique
nominale a été annulé. À position 5 dans un univers ×1, les deux débits sont
de 180, 270 et 405 par niveau et par heure, à plein rendement. La production
passive de référence est de 10 nano/h. Les règles de pénurie, de saturation et
les surcharges d’univers continuent de s’appliquer. Lors d’un déploiement, la
production en attente depuis le dernier calcul enregistré utilise les nouveaux
débits de référence. Les nouveaux déblocages sont détaillés dans la [grille courante](DEBLOCAGES.md#bâtiments--13).

Le piège à antimatière consomme directement 90 électricité/h par niveau Basique
pour une production de 90 AM/h à vitesse ×1. Ses 360 H/h représentent
90 électricité/h de plus lorsqu’ils viennent d’une raffinerie à plein rendement.
Le total de référence est de 2 électricité par AM, comme pour 8 H, 4 M ou 2 N.

### Référence historique — production du 9 novembre 2026

L’utilisateur confirme le candidat et son rythme après comparaison avec le catalogue actuel. Le lot est préparé sur `codex/equilibrage-production-basique`, issue de `dev`, sans fusion ni déploiement. Valeurs à vitesse ×1, position 5, à plein rendement et hors production passive :

| Producteur Basique | Production/h/niveau | Consommation/h/niveau | Prix niveau 1 | Durée niveau 1 |
|---|---:|---|---|---:|
| Métal | 360 M | 180 électricité | 480 M + 160 N | 1 min |
| Nano | 180 N | 180 électricité | 480 M + 160 N | 1 min |
| Hydrogène | 720 H | 180 électricité | 480 M + 160 N | 1 min |
| Antimatière | 90 A | 180 électricité + 360 H | 360 M + 120 N | 2 min |
| Centrale | 1 080 électricité | Aucune | 1 440 M + 480 N | 2 min |

Le ratio nominal est métal / nano / antimatière / hydrogène = 4 / 2 / 1 / 8. Les pondérations économiques M2/N4/A8/H1 sont conservées. Le réacteur consomme **4 H par A produite**. Les bonus de position restent en place : les rapports bruts ne sont donc pas exacts à toutes les positions. Les coûts électriques suivent le facteur de position de la ressource produite, comme avant.

Les facteurs existants sont conservés : production et consommations ×1 / ×1,5 / ×2,25 ; durées ×1 / ×1,25 / ×1,5625. Les prix séparés du réacteur et de la centrale sont déclinés depuis leur nouveau budget Basique avec ×1,25 et ×1,5625 pour maintenir l’intérêt des rangs. Les recettes gardent les parts économiques T1 M60/N40 ; T2 M45/N45/A10 ; T3 M30/N45/A20/H5, avec conservation exacte du budget entier et arrondis conjoints. Les autres profils de prix restent inchangés, y compris leurs anciens écarts d’arrondis.

Budgets réacteur : 1 200 / 1 500 / 1 875. Budgets centrale : 4 800 / 6 000 / 7 500. Les détails par ressource sont dans [COUTS](COUTS.md). La vérification avancée est une déclinaison mécanique des facteurs existants ; elle ne prétend pas constituer une étude complète des stratégies Intermédiaires/Supérieures.

Les courbes des coûts et des durées, les prérequis, les stockages et les bonus de recherche sont conservés. Les coûts et durées déjà enregistrés en file ne sont pas recalculés. Les surcharges d’univers restent prioritaires. Aucune migration, modification de compte, stock ou niveau n’est exécutée par ce lot. Lors d’une future bascule d’environnement, la production différée doit être prise en compte avant le changement de paramètres : cette étude ne simule pas une date d’activation au milieu d’une période hors connexion.

#### Résultats de l’étude, avant implémentation

648 cas déterministes sur 24 h : catalogue actuel/candidat, niveaux 20/40/80, neuf positions, vitesses ×1/×40, niveaux égaux/centrale à moitié/réacteur doublé, capacités réelles ou diagnostiques très grandes. Stocks initialement vides. Le moteur et les calculateurs originaux sont utilisés avec des surcharges en mémoire, sans base de données. Les 24 découpages horaires par cas concordent avec le calcul sur un jour (écart maximal 1,58×10⁻⁷ unité).

À niveaux égaux, le candidat fonctionne à 100 % sur toutes les positions ; le catalogue précédent manque fortement d’hydrogène (réacteur vers 12,6–13 % en position 5 sans réserve). Au niveau 80, le candidat fournit notamment 29 070 H/h nets et 29 340 électricité/h nets en position 5, production passive incluse et sans plafond atteint. Une centrale sous-dimensionnée ralentit encore les usines ; un réacteur doublé peut être limité par l’hydrogène en position 1.

| Objectif : cinq bâtiments chacun au niveau indiqué | Ancien ×1 | Nouveau ×1 | Nouveau ×40 |
|---|---:|---:|---:|
| 20 | 9 h 05 | 8 h 40 | 13 min 52 s |
| 40 | 4,17 j | 3,98 j | 2 h 24 min 49 s |
| 80 | 88,16 j | 84,16 j | 50 h 32 min 51 s |

Ces temps cumulent les constructions dans une seule file, sans réduction, attente de ressources, recherche, prérequis ou stockage. Ils ne décrivent pas le délai réel d’une partie et ne supposent pas une stratégie optimisée de centrale. L’utilisateur confirme explicitement ce rythme, soit environ 4,5 % de moins qu’avant à 80. Avec le génie civil Basique 25 déjà disponible pendant tout le calcul, le cumul à 80 est d’environ 61,54 jours à ×1 ; l’acquisition de cette recherche n’est pas incluse.

L’amortissement marginal en valeur au niveau 80, avant coût d’installation des soutiens et hors plafonnement, est d’environ 17,70 jours pour les trois producteurs directs et 26,54 jours pour le réacteur (hydrogène consommé déduit). Ce n’est pas un délai de financement en ressources identiques. Le prix de la centrale 80 exige au moins un dépôt de métal Basique 1 ; avec le seul stockage initial, métal et hydrogène saturent rapidement, surtout en ×40.

#### Preuve de transposition

`app/tests/Fixtures/producer-balance-2026-11-09.json` conserve les paramètres antérieurs et les résultats du candidat calculés avant l’application. Les nouveaux tests confrontent le catalogue livré à 30 devis, 108 cas économiques de bord (positions 1/5/9, deux vitesses, pénuries et capacités), leur rejeu horaire et 12 cumuls de construction. Les tests des études du 5 novembre rejouent leurs paramètres historiques avec le moteur courant via `ProducerBalanceReference` ; leurs assertions et leurs fixtures restent conservées. Les autres catalogues et profils de combat ne changent pas.

Vérifications initiales du lot : `make validate`, `make lint`, `make test` (exécution complète : **481 tests PHP, 208 799 assertions, puis 13 tests Python**) et `cd app && npm run build` réussissent. Les 34 tests ciblés réussissent aussi (20 348 assertions), avant la suite complète. `make test-browser BROWSER_ARGS="catalogue-details.spec.mjs --output=/tmp/producer-browser-results"` réussit : **un scénario ciblé parcourant les 150 fiches sur ordinateur et mobile**, pas une exécution de toute la suite navigateur. Les contrôles concernés de contenu, ouverture/fermeture des dialogues, navigation clavier et adaptation aux tailles d’écran sont couverts par ce test ; aucun template, contrôle de formulaire ou contraste n’est changé. Cela ne constitue pas un audit RGAA. `git diff --check` réussit. Les résultats locaux ne constituent pas une validation de la CI GitHub.

Fichiers du lot :

- Catalogues : `app/config/game/buildings/mine_metal.yaml`, `mine_nano.yaml`, `mine_hydrogen.yaml`, `mine_antimatter.yaml`, `power_plant.yaml` et `app/config/game/rules.yaml` ; format JSON conservé.
- Référence figée et tests : `app/tests/Fixtures/producer-balance-2026-11-09.json`, `app/tests/Support/ProducerBalanceReference.php`, `app/tests/Service/ProducerBalanceTest.php`, `BuildingBalanceTest.php`, `CatalogCostCompositionTest.php`, `CatalogueDetailsTest.php` et `app/tests/Integration/CatalogBalanceTest.php`.
- Documentation : `README.md`, `docs/REGLES.md`, `docs/DECISIONS.md`, `docs/COUTS.md`, `docs/EQUILIBRAGE.md` et `docs/FEUILLE_DE_ROUTE.md`.

Les travaux locaux présents avant ce lot (documents Work indexés et captures de l’interface) sont laissés en place. Aucun service applicatif, template, migration ou mécanisme de combat n’est modifié. La publication sur dev est ensuite demandée explicitement ; aucune fusion vers Alpha ni déploiement n’est effectué.

#### Publication sur dev — 9 novembre 2026

La publication est préparée dans une copie isolée depuis origin/dev (1b02f4f), incluant les nouveaux travaux d’administration et d’événements arrivés pendant les contrôles. Seuls les vingt fichiers de cet équilibrage, ses tests et sa documentation sont sélectionnés. Les autres documents locaux indexés et les captures sont exclus.

Sur cette intégration finale, make validate, make lint, make test (**522 tests PHP, 208 936 assertions, puis 13 tests Python**), npm run build et git diff --check réussissent. Les contrôles PHP utilisent des bases jetables ; le domaine Mercure attendu par les tests HTTP est fourni explicitement sans modifier la configuration du jeu.

La suite navigateur complète sur la base 9ac0033 termine avec **121 succès sur 122**. Son seul échec était l’attente d’un prix en millions pour une centrale 150, devenue moins chère. Le scénario prépare désormais une centrale 200 et conserve son assertion sur les millions, sans l’assouplir. Les deux scénarios d’onglets réussissent après correction. Sur la dernière base 1b02f4f, **15 scénarios ciblés supplémentaires réussissent**, couvrant événements, catalogue, onglets et parcours joueurs concernés. Ce sont des résultats consolidés après reprise ciblée, pas une suite complète réussie d’un seul passage sur la dernière base. Le test corrigé app/tests/browser/building-tabs.spec.mjs est inclus dans le commit. Ces vérifications locales ne constituent pas une validation de la CI GitHub.

### Historique du 5 novembre — cadence A et centrale ×2

> Historique : la répartition des ressources et les délais de progression de ce bilan sont remplacés, lorsqu’ils diffèrent, par la [grille commune avec hydrogène T3](COUTS.md). Les moteurs, courbes et statistiques restent conservés.

La décision utilisateur valide une cadence de remboursement d’environ 2–3 semaines pour une amélioration de mine de métal T1 vers le niveau 80 en univers normal, puis la centrale ×2 avec intérêt à développer ses rangs T2/T3. Les paramètres ci-dessous sont intégrés pour les tests Alpha.

#### Paramètres appliqués

| Paramètre | T1 | T2 | T3 |
|---|---:|---:|---:|
| Production des producteurs | ×1 | ×1,5 | ×2,25 |
| Consommation électrique et intrants industriels | ×1 | ×1,5 | ×2,25 |
| Durée de construction, facteur de rang | ×1 | ×1,25 | ×1,5625 |
| Stockage ajouté par niveau | ×1 | ×1,25 | ×1,5625 |

La centrale produit **0,2 électricité/s/niveau basique**, soit 720/h, contre 360/h auparavant. Ses niveaux T2 et T3 apportent respectivement 1 080 et 1 620/h en univers normal à la position de référence. Le facteur propre à la production est configuré dans `building_production_tier_factors` ; il ne remplace pas le facteur partagé des coûts, durées, recherches, vitesses ou stockages.

Les productions de base métal/nano/hydrogène et antimatière restent conservées. Le réacteur consomme toujours 8 H par A produite. Les bonus et plafonds des laboratoires, chantiers et bunkers restent conservés.

#### Courbe des coûts des producteurs

| Niveau atteint | Multiplicateur par rapport au niveau précédent |
|---|---:|
| 2 à 20 | ×1,12 |
| 21 à 40 | ×1,09 |
| 41 à 80 | ×1,035 |
| 81 à 120 | ×1,015 |
| Après 120 | ×1,01 |

Cette courbe, `production_building_cost`, concerne uniquement les bâtiments ayant une ressource de production : métal, nano, hydrogène, antimatière et électricité. Les profils de coûts par rang et les arrondis supérieurs de chaque ressource restent utilisés. Les prix du premier niveau et ceux jusqu’au niveau 40 ne sont pas changés par la nouvelle courbe. Les réductions de recherche s’appliquent normalement.

Les stockages, laboratoires, chantiers et bunkers conservent la courbe `building_cost`. Les recherches et leurs courbes propres restent conservées. Les temps de construction ne sont pas abaissés avec les prix.

#### Usines et stockage plein

Une usine de métal, nano ou antimatière dont la sortie ne peut plus être stockée suspend sa production et ses consommations. Le calcul s’arrête au moment d’un remplissage ou d’un épuisement, puis recalcule les activités pour le temps restant.

Un stockage d’hydrogène plein ne coupe pas l’approvisionnement immédiat du réacteur : la raffinerie fournit le débit utile restant après la production gratuite de base. Sans besoin en aval, elle cesse sa consommation électrique. La centrale continue à alimenter les usines quand le stockage électrique est plein. Les débits affichés n’ajoutent pas les excédents qui ne peuvent pas être stockés.

Les petits résidus numériques proches de zéro ou d’un plafond sont normalisés à une tolérance de 10⁻⁷ unité pour éviter d’abandonner une période de production. Si le calcul ne progresse pas ou ne peut pas intégrer toute la période dans sa borne de segments, il signale explicitement l’échec au lieu de retourner un résultat incomplet. Le rendement de secours électrique reste de 10 % et ne permet pas de fabriquer de l’antimatière sans hydrogène.

#### Résultats de référence

Mine de métal T1 vers le niveau 80, position 5, univers normal, sans réduction de coût par recherche :

- Prix proposé de la mine : **152 890 métal**, soit 305 780 unités économiques.
- Gain nominal : **360 métal/h**, soit 720 unités économiques/h.
- Remboursement nominal de la mine seule après livraison : **17,70 jours**.
- En allouant la capacité électrique ajoutée dans le plan de référence utilisant les centrales T1/T2/T3 : **18,22 jours**.
- Pour la même amélioration en T3, la méthode avec allocation électrique donne **14,80 jours**.

L’allocation électrique est un outil de comparaison : le joueur achète des niveaux entiers de centrale. Les prérequis, les stockages et les délais de financement ne sont pas tous imputés au seul dernier niveau. Une colonie conservant uniquement des centrales T1 n’a pas le même rendement : la progression des rangs énergétiques est utile. Les positions, les pénuries, le stockage saturé et les usages de ressources peuvent changer les résultats. Ces délais ne sont pas des garanties pour toutes les situations.

Une trajectoire financée depuis les stocks initiaux, sans bâtiment ni recherche, atteint les trois mines métal/nano/hydrogène au niveau 80 en **25,11 jours en normal**, ou **15,07 h en Alpha ×40**, avec développement énergétique T2/T3. Elle utilise une planète en position 5, un réacteur niveau 1, aucun raid ni échange, et lance immédiatement chaque action possible, une par une. Ce n’est pas une stratégie optimale ni une promesse de temps de progression pour un joueur réel. Le délai d’accès au niveau est distinct du remboursement de sa dernière amélioration.

#### Vérifications de l’intégration

- Le fichier `tests/Fixtures/building-balance-a.json` fige les références calculées hors dépôt avant modification : **450 mesures nominales, 64 simulations et 18 contrôles historiques de coûts**, avec empreintes de provenance.
- Les tests comparent les vrais coûts, durées, gains, consommations, stocks et débits du code intégré à ces références. Ils contrôlent aussi l’égalité entre calcul continu et pas horaires, les surcharges d’univers, les stockages pleins et les consommations utiles en aval.
- Les **quatre trajectoires centrale ×2** ont été rejouées avec le code réellement intégré, en pas horaires : **1 260 achats** retrouvent les coûts, prérequis, délais et stocks du candidat, avec un écart maximal de stock inférieur à 2 × 10⁻¹⁰ unité.
- Le bloc des gains et la fiche détaillée utilisent les nouveaux facteurs et affichent leurs consommations nominales. Un test contrôle notamment les 1 620 électricité/h du niveau T3 de centrale et les 6 480 H/h d’un niveau T3 de réacteur.
- `make validate` réussi. Syntaxe PHP, JSON/YAML, Twig, injection et mapping Doctrine réussis dans `make lint`. La dernière étape reste en échec sur le schéma de base désynchronisé ; aucune migration exécutée.
- `make test` : **180 tests, 14 échecs et 6 erreurs restantes**, dont des problèmes déjà observés sur les boosts, prérequis, recherches et espionnage. La branche globale n’est pas entièrement verte. Les tests ciblés de ce changement passent.
- Le test d’intégration du réservoir sans fret utilise désormais une Sonde, dont la soute reste nulle, plutôt qu’un Chasseur doté de la soute validée précédemment.

#### Données existantes et limites

Les prix et durées des constructions déjà payées restent enregistrés ; il n’y a ni remboursement automatique ni réécriture des files. Les surcharges de catalogue par univers restent prioritaires et peuvent masquer les nouvelles valeurs de base. Aucune migration ni remise à zéro de sauvegarde n’est effectuée.

Les productions sont recalculées avec les règles chargées au moment de la lecture ou de la matérialisation. Il n’existe pas de version historique des règles de production : lors d’un déploiement sur un univers actif, la période écoulée depuis sa dernière matérialisation peut être recalculée avec les nouveaux paramètres. La transition d’un univers actif doit être organisée séparément ; elle n’est pas automatisée ici.

Les simulations ne valident pas encore le métajeu complet : plusieurs planètes, rythmes de connexion humains, files prépayées, pillage, coûts militaires, équilibre des pénuries et durée de vie réelle des univers restent à mesurer en Alpha.

#### Fichiers de ce changement

- Paramètres : `config/game/rules.yaml`, `config/game/buildings/power_plant.yaml` (format JSON conservé).
- Calculs et présentation : `src/Service/Catalog/GameCatalog.php`, `src/Service/Colony/ResourceService.php`, `src/Service/Colony/FactoryEconomy.php`, `src/Service/Colony/CatalogueDetails.php`.
- Tests : `tests/Service/BuildingBalanceTest.php`, `tests/Fixtures/building-balance-a.json`, `tests/Service/FactoryEconomyTest.php`, `tests/Service/CatalogueDetailsTest.php`, `tests/Integration/CatalogBalanceTest.php`, `tests/Integration/GamePersistenceTest.php`.
- Documentation : `docs/DECISIONS.md`, `docs/REGLES.md`, le présent document.

Les profils de ressources des vaisseaux ont ensuite été modifiés par décision distincte, à budget économique avant recherche conservé : voir [SHIP_COSTS_2026-11-05.md](COUTS.md). Les références historiques des tests restent figées ; leurs assertions de prix naval utilisent le nouveau fichier de référence.

## Vitesses et autonomie

### Mobilité par rôle et autonomie — 5 novembre 2026

La dernière décision utilisateur remplace la référence « Chasseur le plus lent » : **Capital → Cuirassé → Colonie → Transport → Bombardier → Destroyer → Croiseur → Frégate → Chasseur lourd → Chasseur → Corvette → Furtif → Intercepteur → Sonde**. Cet ordre s’applique dans un système et entre systèmes, à rang/recherches comparables.

Les plafonds de référence sont désormais attribués au Capital : 1 h pour le plus long déplacement entre planètes d’un même système et environ 12 h pour le plus long trajet entre systèmes. La Sonde conserve ses plafonds de référence de 1 min et de 3 min. Ces références sont au rang basique, sans recherche, départ à 100 %, univers normal. Les recherches, les rangs et l’accélération des univers restent applicables ; un départ volontairement ralenti peut dépasser ces durées.

#### Profils appliqués et durées maximales par aller

Le retour utilise la même durée enregistrée. Les stationnements, combats et délais de traitement sont supplémentaires. Les vitesses sont les deux indices utilisés par le moteur pour les segments locaux et hyperspatiaux.

| Classe, du plus lent au plus rapide | Vitesse locale | Vitesse entre systèmes | Maximum local | Maximum entre systèmes |
|---|---:|---:|---|---|
| Capital | 80 | 392 | 1 h   | 11 h 59 min 27 s |
| Cuirassé | 88 | 436 |  54 min 33 s | 10 h 48 min 12 s |
| Colonie | 96 | 476 |  50 min  | 9 h 53 min 49 s |
| Transport | 104 | 515 |  46 min 10 s | 9 h 8 min 43 s |
| Bombardier | 112 | 555 |  42 min 52 s | 8 h 29 min 14 s |
| Destroyer | 120 | 594 |  40 min  | 7 h 55 min 42 s |
| Croiseur | 128 | 634 |  37 min 30 s | 7 h 25 min 45 s |
| Frégate | 136 | 674 |  35 min 18 s | 6 h 59 min 20 s |
| Chasseur lourd | 144 | 713 |  33 min 20 s | 6 h 36 min 20 s |
| Chasseur | 152 | 753 |  31 min 35 s | 6 h 15 min 19 s |
| Corvette | 176 | 872 |  27 min 17 s | 5 h 24 min 6 s |
| Furtif | 192 | 1056 |  25 min  | 4 h 33 min 13 s |
| Intercepteur | 224 | 1320 |  21 min 26 s | 3 h 41 min 47 s |
| Sonde | 4800 | 305471 |  1 min  |  3 min  |

Les vitesses conservent les facteurs de rang 1 / 1,25 / 1,5625, avec arrondi supérieur, puis la recherche de propulsion. Une flotte utilise la vitesse effective la plus faible de sa composition pour chaque segment. La hiérarchie est vérifiée aux trois rangs ; des rangs ou recherches différents peuvent naturellement changer l’ordre entre deux unités.

#### Distances, minimums et référence maximale

La géométrie est conservée : écart de positions × 10 dans un système ; sortie et entrée des systèmes, puis distance euclidienne des coordonnées de carte × 100 entre systèmes. Le nombre inscrit dans les coordonnées A:40/A:80 ne mesure pas à lui seul une distance.

Durée brute = (distance normale / vitesse locale + distance hyperspatiale / vitesse intersystèmes) × 3600 × multiplicateur d’univers / pourcentage de départ. Le résultat est arrondi à la seconde supérieure, puis borné à **60 secondes minimum**. Une flotte exclusivement composée de sondes voyageant dans le même système dispose d’un minimum de **30 secondes**. Ajouter une autre classe rétablit le minimum de 60 secondes. Les sondes entre systèmes restent soumises au minimum de 60 secondes. Ces minimums sont appliqués après tous les bonus et multiplicateurs.

Sur la grille maximale de 100 systèmes, le maximum local entre planètes est position 1 → 9. Le maximum intersystèmes correspond notamment à A:1 → A:100, de position 1 à position 1 : 180 unités de distance normale et environ 3 818,38 unités hyperspatiales. Les plafonds sont respectés sans écrêter artificiellement les durées. L’indice entier du Capital donne 11 h 59 min 27 s, soit 33 secondes sous 12 h ; la Sonde atteint 180 secondes.

En Alpha ×40, le maximum intersystèmes de référence prend 18 min en Capital et 1 min en Sonde. Les déplacements locaux les plus longs prennent alors 90 secondes en Capital et 30 secondes en Sonde. Les surcharges de catalogue propres aux univers restent conservées et peuvent remplacer les valeurs de base.

#### Réservoirs et autonomie

**Les 14 classes possèdent un réservoir dédié de 16 000 H au rang basique.** Aux rangs intermédiaire et supérieur, il contient respectivement 20 000 H et 25 000 H avant recherche. La recherche de réservoir continue d’augmenter ces capacités. Les soutes restent distinctes des réservoirs et entièrement disponibles pour le fret quand le réservoir finance le trajet. Leurs capacités ont ensuite été validées séparément : voir la section « Soutes des vaisseaux » dans [REGLES.md](REGLES.md).

Les consommations actuelles sont identiques pour toutes les classes : **0,5 H par unité de distance normale**, **2 H par unité hyperspatiale** et **0,3 H par heure de stationnement**. Il en résulte un même besoin maximal pour chaque vaisseau :

- Aller-retour le plus long : **15 453,5065 H** à 100 %, sans stationnement.
- Marge d’un réservoir basique plein : **546,4935 H**, environ 3,5 % du besoin.
- Avec la réserve des dix minutes de combat : **15 453,5565 H**, toujours sous 16 000 H.

Le jeu utilise la politique de carburant proportionnelle au pourcentage de départ : partir à 100 % est donc le cas le plus coûteux. Les tests couvrent également les départs à 10 % et à 50 %. Aucun tarif par distance n’est modifié ici ; la consommation totale n’augmente pas parce qu’un vaisseau voyage plus lentement. Des consommations distinctes selon le rôle nécessiteraient une décision d’équilibrage séparée.

La capacité ne crée pas de carburant : le stock d’hydrogène nécessaire doit être disponible au départ. Le jeu continue de réserver le besoin calculé de la mission ; il ne charge pas automatiquement chaque réservoir au maximum. Un long stationnement consomme en supplément et peut dépasser la marge. Les flottes déjà parties conservent leur durée et leur réserve enregistrées.

#### Couverture des distances et vérifications

Le contrôle visite toutes les paires de planètes de la grille maximale générée et des cartes JSON du projet :

| Carte | Paires de planètes |
|---|---:|
| Grille générée : 100 systèmes × 9 planètes | 404 550 |
| Carte importée Omega | 3 240 |
| Carte importée Turbo | 2 080 |
| Total | **409 870** |

Ces paires correspondent à **872 distances distinctes**, regroupées uniquement lorsque les distances locales et hyperspatiales sont identiques. Les durées des 14 classes sont contrôlées dans les deux sens, soit **24 416 devis**. L’autonomie est vérifiée sur toutes ces distances, pour chaque classe et aux trois rangs, avec la réserve de combat. Les tests vérifient que le carburant ne prend aucune place dans la soute, que la recherche de réservoir augmente l’autonomie, et qu’une flotte mixte conserve sa capacité de fret.

Cette couverture concerne les déplacements entre planètes de ces cartes et la grille maximale permise actuellement. Elle ne prétend pas couvrir des coordonnées modifiées directement en base ou des surcharges personnalisées. L’exploration vise un bord de système conventionnel à la position 10, qui n’est pas une planète : les plafonds locaux entre planètes ne lui sont pas appliqués artificiellement. Les trajets intergalaxies restent non définis par le moteur.

- `make validate` réussi.
- **19 tests ciblés, 172 902 assertions réussies** : déplacements, couverture des cartes, autonomie, ordre des classes aux trois rangs, caractéristiques affichées avec recherche et concordance des combats R14.
- `make test` : **171 tests, 5 erreurs et 14 échecs préexistants**, sans nouveau test en échec. Les contrôles ciblés ci-dessus passent.
- `make lint` : syntaxe PHP, configuration JSON/YAML, Twig, injection des services et mapping Doctrine réussis. La dernière étape échoue encore sur le schéma de base désynchronisé ; aucune migration exécutée.
- `git diff --check` réussi. Aucune compilation d’assets nécessaire.

#### Fichiers concernés

Les 14 fiches `config/game/ships/*.yaml` restent au format JSON ; seules leurs deux vitesses, leur capacité de carburant et la note de réservoir sont ajustées dans cette dernière décision. Les coûts, consommations, caractéristiques de combat R14, durées de construction, prérequis et assets sont conservés. Les capacités de fret font l’objet d’une décision ultérieure distincte dans [REGLES.md](REGLES.md).

Tests : `tests/Service/MovementCalculatorTest.php`, `tests/Service/MovementMapCoverageTest.php`. Décisions et règles : `docs/DECISIONS.md`, `docs/REGLES.md` et le présent document. Le calculateur de déplacement conserve les minimums adoptés précédemment et ne nécessite pas de nouvelle modification.

## Production passive et stocks — 10 novembre 2026

Les nouveaux stocks, capacités de base et productions passives sont définis dans [les règles](REGLES.md#ressources-initiales-et-production-passive--décision-du-10-novembre-2026). Ils remplacent les valeurs de départ précédentes uniquement après une bascule explicite. Cette décision ne change pas les productions ni consommations des usines documentées ici. Aucun stock existant n’est réinitialisé ; les surplus sont conservés.

## Cadres de gain par niveau — vérification du 16 novembre 2026

Les cadres verts des 13 bâtiments et 19 recherches affichent le gain du seul
niveau proposé, comparé à son niveau précédent. Le niveau proposé tient déjà
compte de la file. Un laboratoire niveau 1 avec les niveaux 2, 3 et 4 en attente
compare donc 4 → 5, sans cumuler les gains 1 → 5. Les autres rangs détenus restent
inclus dans les rendements décroissants ; les niveaux réels ne sont pas modifiés.

| Famille de cadres | Résultat de la vérification |
|---|---|
| Cinq producteurs et leurs consommations | Comparaison par niveau déjà correcte, conservée |
| Cinq stockages | Correction : capacité du seul niveau proposé |
| Laboratoire et chantier | Correction : réduction supplémentaire du seul niveau proposé |
| Bunker | Correction : structure supplémentaire du seul niveau proposé |
| Dix-neuf recherches, tous types d’effets | Comparaison par niveau déjà correcte, conservée et testée |

Les 96 profils bâtiment/recherche sont caractérisés. Les prix, durées, effets
réellement acquis et opérations en file restent inchangés. Les débits de mines
restent des gains nominaux locaux ; la simulation des stocks applique toujours
les contraintes de production réelles.
