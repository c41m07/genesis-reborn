# Navigation intergalactique — préparation technique

La navigation se règle par univers. La carte individuelle affiche les segments parcourus dans sa galaxie. En vue globale, les portes sont repérées par leurs coordonnées A:0, B:0, etc. Le trajet personnel relie les deux portes et le journal affiche « En transit » durant la traversée. La progression entre galaxies est schématique.

## Résultat attendu du premier lot joueur

Une fois la seconde galaxie créée et ouverte par l’administration, un joueur ayant
recherché **Navigation intergalactique** peut choisir un système de l’autre
galaxie, voir un devis de trajet et de carburant propre à cette destination, puis
suivre le vol et le retour. Deux planètes avec les mêmes numéros de système et de
position dans deux galaxies différentes ne sont jamais assimilées. La fermeture
des nouveaux départs ne bloque ni l’arrivée, ni le rappel, ni la récupération
des flottes déjà envoyées.

Depuis le 19 décembre 2026, **Navigation intergalactique** est
une recherche permanente à cinq niveaux sur un seul rang, accessible après **Réseau de
propulsion interstellaire** (`vector_propulsion:superior`) niveau **5**. La
traversée de référence est de **2 000 UA dans les deux sens**. Les missions
incluent l’exploration, la colonisation, le transport et le stationnement entre
propres colonies, **ainsi que l’attaque**. Pour un nouvel empire, le jeu tire au sort une galaxie accessible disposant
d’une place, puis une planète libre hors PNJ dans cette galaxie. La protection débutant habituelle
s’applique dans les deux sens, sans changement du combat à l’intérieur d’une galaxie. Les règles existantes de
découverte, de planète colonisable et de limite de colonies s’appliquent en plus.
Les matériaux du niveau 1 ont la même valeur totale que le niveau 5 de
Propulsion Supérieure. La recette de la Navigation garde son métal pour les
balises, son nano pour le guidage, son antimatière pour la calibration et son
hydrogène pour les essais de traversée. Sa durée reste de 12 h avant
modificateurs et l’électricité est calculée sur sa propre durée effective.
L’ouverture des missions non validées est hors périmètre. Aucune valeur de test
ne constitue un réglage de jeu. Chaque paire de galaxies du même univers dispose d’une liaison directe de 2 000 UA par défaut.

## Contrats de frontière

- **Administration** : distinguer la génération (non visible par les joueurs),
  l’ouverture des nouveaux trajets et l’éligibilité comme lieu de départ pour
  les nouveaux empires. Identifiants d’univers, de galaxies et de systèmes
  persistants ; nom d’affichage de la galaxie non utilisé dans les calculs.
  Une traversée relie les centres de deux galaxies distinctes d’un même univers. Chaque porte utilise le point physique (0, 0) de sa propre galaxie. Le corridor
  doit avoir un identifiant et une révision, modifiés uniquement pour les
  nouveaux devis.
- **Devis et envoi** : utiliser le même service de droits pour filtrer les
  destinations, ouvrir un lien profond, établir un devis et confirmer le départ.
  Filtrer avant d’exposer les détails d’un système. Avant tout débit, sous les
  verrous du départ, revérifier univers, droits, progression, trajet ouvert,
  composition et fret. Signer l’identifiant/la révision, les deux extrémités, les
  segments, la durée et les paramètres de prix ; à signature devenue obsolète,
  redemander une confirmation et ne rien débiter. Réutiliser le parcours
  transactionnel de Flottes, ses reçus et le contrôle de prix existant.
- **Trajet** : garder `FleetNavigation` et ses contrats `version: 1` et anciens
  vols tels quels pour les mouvements déjà permis. Version 2 fige les segments
  locaux `spiral-v1`, la traversée (A → B ou B → A, distance indépendante des
  identifiants et coordonnées), les secondes et la part de réserve de chaque
  segment. Une flotte en traversée est « en transit », sans position fictive sur
  l’une des cartes. Les segments de retour actifs sont distincts du trajet
  accepté. Établir la durée de bout en bout ; ne pas répéter le minimum de trajet
  pour chaque segment. Le noyau exprime la traversée en unités équivalentes de
  trajet hyperspatial, sans fixer sa valeur ni la convertir en tarif final.
- **Règlement** : reprendre les règles d’aller-retour, la réserve dédiée et
  le stockage de Flottes ; distinguer réservoir et soute, réserver sans double
  débit. Un rappel rebrousse le chemin parcouru, y compris au milieu du corridor,
  et le retour ordinaire inverse le trajet gelé après l’arrivée. En cas de port
  perdu, un trajet de repli peut utiliser le corridor accepté même s’il est
  désormais fermé aux départs. Retenir une colonie possédée et joignable, et
  revérifier sa propriété à l’arrivée. Aucun emprunt sur le fret d’hydrogène ;
  aucune perte d’unités ou de fret si aucun retour n’est finançable. Conserver
  les procédures de flotte en attente et les notifications, avec jeton renouvelé
  et rejet des anciens messages pour interdire les effets en double.

## Branchement de recette et verrou d’ouverture

Points de convergence : sélecteurs de `DestinationCatalogue` et préparation
des cartes, `FleetService::quote/send`, `FleetRecallPlanner`,
`FleetStationing` et règlement de l’arrivée/du retour par le worker.
Le devis confirmé, l’arrivée, le retour et le rappel sur l’origine sont
raccordés pour le banc de recette. Une nouvelle configuration ne doit jamais
relancer un ancien départ, ni modifier un devis ou des délais v1.

La case **Navigation intergalactique** ouvre la recherche et les départs dans l’univers choisi. Un univers historique sans choix explicite utilise la valeur de `INTERGALACTIC_DEPARTURES_ENABLED`. Le serveur conserve dans
`Universe::gameSettings['intergalactic_corridors']` une liste d’entrées
`{id, revision, first_system_id, second_system_id, distance, open}`. Les IDs
et la révision sont des entiers positifs, les deux systèmes appartiennent à
deux galaxies du même univers et `distance` est une valeur numérique positive
pour une paire réglée explicitement. Les deux systèmes identifient les galaxies concernées. Les nouveaux devis passent par leurs portes centrales. Sans entrée pour cette paire, la liaison directe mesure 2 000 UA. Une entrée fermée bloque les nouveaux départs sur cette liaison. Toute modification
du corridor incrémente sa révision. La preuve d’accès est
`PlayerTechnology(intergalactic_navigation, basic, level >= 1)` pour le joueur
dans cet univers. Cette preuve est attribuée par la file de recherche normale,
après l’échéance. Le catalogue garde la fiche connue pour les points et les
commandes historiques, mais n’autorise pas d’achat tant que le lot est fermé.

L’aperçu administratif n’écrit rien. Sa confirmation crée la
galaxie, le corridor ouvert de 2 000 UA, la liste des galaxies de départ et l’audit dans une seule transaction sous verrou d’univers, après
persistance des systèmes de la nouvelle galaxie. Si un raccordement est fermé ou si le
drapeau des départs est coupé, les nouvelles inscriptions ne basculent pas
vers une galaxie devenue inaccessible. Les flottes déjà planifiées conservent
leurs trajets et les empires existants restent en place.

En production, un administrateur peut ouvrir une galaxie après avoir enregistré **Navigation intergalactique** dans cet univers, vérifié l’aperçu et confirmé. Le serveur relit le choix sous verrou avant de modifier la carte. Pour les anciens univers, la variable historique seule ne donne pas cette autorisation.
Une attaque utilise le combat ordinaire et le retour prévu ; aucun droit
d’espionnage, de conquête, d’orbite ou de renfort intergalactique n’est créé.

Recette obligatoire avant ouverture :

1. Depuis Admin dans un univers déjà joué, ouvrir B et vérifier qu’un nouvel empire
   peut commencer en A ou en B lorsque les deux disposent de places. Saturer A et
   vérifier que le prochain empire commence en B. Le second envoi du formulaire
   d’ouverture ne doit pas ajouter de doublon.
2. Depuis Flottes, confirmer que les destinations restent indisponibles sans
   recherche et que le refus direct n’écrit ni vol ni débit. Après déblocage,
   comparer devis, débit, réserves et rapports pour chaque mission permise,
   d’A vers B et de B vers A ; vérifier transports vers tiers, espionnage
   et URL d’un autre univers interdits. Tester l’attaque découverte et autorisée
   et les refus (protection débutant, vacances, diplomatie, cible devenue
   inéligible) ; les alertes et vues intergalactiques doivent apparaître pour les
   mêmes joueurs et selon les mêmes seuils que les attaques existantes.
3. Fermer les nouveaux départs avant, pendant et après une traversée : tester
   l’aller déjà prévu, le retour, le rappel, la perte d’une colonie et l’absence
   de repli ; rejouer les messages et tester des décisions concurrentes pour
   confirmer qu’aucune flotte, cargaison ou livraison n’est doublée.
4. Vérifier Galaxie et Flottes (dont clavier/mobile) : coordonnées non ambiguës,
   aucun secteur fictif en transit, progression et échéances correctes. Comparer
   aux vols v1 avant/après, puis exercer la recette en MariaDB isolée. Marquer
   les règles de jeu et le carnet des décisions avec les valeurs validées lors
   du branchement, pas celles des tests.

## Progression et barème provisoire

Le compte conserve sa recherche `intergalactic_navigation` au rang Basique. Son premier niveau reste lié au prix de Propulsion Supérieure 5. À vitesse ×1, avant laboratoire, cette propulsion coûte 366 509 unités pondérées et dure 14 013 s. La Navigation garde ce budget et ses 12 h de calibration. Le profil de spécialisation de la propulsion et le profil majeur de la Navigation et de l’ingénierie navale augmentent tous de 35 % par palier jusqu’au niveau 5. L’ingénierie navale Supérieure passe par exemple de 1 407 à 4 671 s entre les niveaux 1 et 5.

Les niveaux 2 à 5 reprennent provisoirement ce profil majeur pour les matériaux et la durée. Pour chaque niveau, le budget de départ est multiplié par 1,35 puissance (niveau − 1), puis arrondi au supérieur. L’hydrogène absorbe le reliquat de la recette. Les durées et taxes ci-dessous sont celles du devis ×1 sans réduction, avec l’arrondi existant à la seconde supérieure et 100 unités d’électricité par minute commencée.

| Niveau | Métal | Nano | Antimatière | Hydrogène | Électricité | Durée de recherche | Temps entre portes |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 44 425 | 33 319 | 11 106 | 55 535 | 72 000 | 12 h | ×1 |
| 2 | 59 974 | 44 980 | 14 993 | 74 976 | 97 300 | 16 h 12 min 1 s | ×0,75 |
| 3 | 80 965 | 60 723 | 20 241 | 101 213 | 131 300 | 21 h 52 min 13 s | ×0,5625 |
| 4 | 109 303 | 81 977 | 27 325 | 136 636 | 177 200 | 29 h 31 min 29 s | ×0,421875 |
| 5 | 147 559 | 110 669 | 36 889 | 184 456 | 239 200 | 39 h 51 min 30 s | ×0,31640625 |

Le N2 offre le premier gain de 25 % après le déblocage. Le N3 économise encore 18,75 points du temps initial et laisse un peu plus de la moitié de la traversée. Le N4 passe sous cette moitié avec 14,0625 points supplémentaires. Le N5 ramène le trajet entre portes sous le tiers avec 10,546875 points de plus. Le coût augmente alors que le gain absolu diminue. Cette progression conserve l’intérêt d’une base dans la galaxie cible. Vérifier ce compromis sur dev avant validation définitive.

Pour un vol, le calcul pondère la traversée avant l’arrondi et le minimum de la durée totale. Pour un convoi, le temps de traversée conserve son minimum habituel et s’ajoute aux 30 minutes locales par sens. Les replis utilisent le niveau figé au départ, avec le niveau 1 par défaut pour les anciens trajets.

## Mesures historiques du 4 décembre

Échantillon calculé sur le catalogue versionné : un vaisseau, vitesse de mission
100 %, sans boost, exploration de l’entrée de système pour la sonde, départ et
arrivée en position 5 pour cargo/colonisateur, aux deux accès du corridor.
Propulsion B/I/S `10/8/5` pour l’exemple (+10,06 %). Le temps est celui de
l’aller, l’hydrogène est réservé pour l’aller-retour, sans mise en orbite.
Les multiplicateurs `1` et `0,01` sont ceux des univers versionnés
`omega-1` (standard) et `turbo-1` (laboratoire), **non ceux d’AlphaTest**.

| Distance candidate | Vaisseau | Omega · aller | Turbo · aller | H réservé A/R |
| --- | --- | ---: | ---: | ---: |
| 500 UA | Sonde Sup. | 1 min | 1 min | 41 |
| 500 UA | Colonisateur Bas. | 1 h 54 min | 1 min 09 s | 630 |
| 500 UA | Cargo de ligne Bas. | 1 h 45 min | 1 min 04 s | 420 |
| 1 000 UA | Sonde Sup. | 1 min | 1 min | 81 |
| 1 000 UA | Colonisateur Bas. | 2 h 51 min | 1 min 43 s | 1 230 |
| 1 000 UA | Cargo de ligne Bas. | 2 h 38 min | 1 min 35 s | 820 |

Le tableau conserve les essais du 4 décembre. La décision du 5 décembre porte la traversée de référence à 2 000 UA afin de favoriser les attaques lancées depuis la galaxie de la cible. Les temps du tableau correspondent aux distances indiquées dans chaque ligne.

## Vérifications d’intégration à ne pas sauter

- Flottes conserve la signature du corridor dans le devis et la vérifie au départ. Depuis Galaxie, choisir le rang d’une sonde confirme une exploration. Pour une destination distante, le serveur calcule le devis au clic, puis le vérifie sous verrou avant l’envoi. La colonisation distante conserve sa confirmation dans le préparateur.
- Combat : `CombatEventService::canAttack` est réutilisé au devis, sous les
  verrous du départ et à l’arrivée, avec les conventions de protection, de
  pacte, d’occupation et de score déjà appliquées. À la résolution, les
  survivants reprennent le trajet figé ; l’ouverture courante du corridor
  n’intervient pas. Le préavis existant est calculé par `AttackDetection` depuis
  la chronologie de la flotte. La notification v2 au contact ne révèle pas
  l’origine non découverte. `FleetVisibility` et
  `GuildRelayProjection` lisent des jambes v1 (`hyper`) : introduire la
  projection v2 locale et sélectionner la route active, pas le mouvement
  aller pour un retour ou un repli. Aucun point projeté dans le corridor ;
  ne pas déduire une origine ou des trajets antérieurs d’un contact détecté
  dans un système connu.
- Flotte en repli : à l’échéance, seul le carburant réservé après règlement du
  trajet permet de rejoindre une colonie possédée des deux côtés du corridor
  figé. Si aucune n'est atteignable, la flotte conserve ses unités et son fret
  dans l'état « En attente » et peut reprendre depuis Flottes. Pour le rappel
  en vol dont le port est déjà perdu, le calcul compare les sorties physiques
  depuis les deux extrémités du tronçon actif, puis prépare le retour admissible
  le plus rapide vers la colonie choisie. Le tronçon partiel peut porter
  `start_fraction` et, pour une colonie située au milieu d'un tronçon normal,
  `end_fraction`. Les coordonnées de la colonie réelle sont `return_target`.
  Un rappel sans réserve suffisante ne change ni l'itinéraire ni le fret :
  à l'échéance, le règlement peut replier ou mettre en attente la flotte au
  point d'arrivée réel. Si la colonie de repli est à son tour perdue,
  le reliquat de carburant du rappel reste disponible pour un autre repli.
  Aucun de ces parcours ne relit l'état courant d'ouverture et les anciens
  jetons d'arrivée ou de rappel ne peuvent pas régler un second trajet.
