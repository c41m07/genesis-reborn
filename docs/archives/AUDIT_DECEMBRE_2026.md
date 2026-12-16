# Genesis Reborn — contre-audit du 9 décembre 2026

Le changement de colonie pouvait transformer une préparation de stationnement en transport. Sur téléphone, il fallait aussi faire défiler chacun des quatre catalogues pour connaître le prix du premier article. Ces deux parcours ont servi de point de départ à la recette. La révision témoin est `b9e071eb` sur `dev`.

## Ce que voit le joueur

| Catalogue à 390 × 900 | Premier article | Haut du nom avant | Haut du nom après | Bas du premier prix après |
| --- | --- | ---: | ---: | ---: |
| Bâtiments | Centrale nucléaire | 949 px | 552 px | 753 px |
| Recherches | Architecture navale | 990 px | 552 px | 753 px |
| Chantier | Chasseur de patrouille | 990 px | 552 px | 798 px |
| Défenses | Canon laser anti-léger | 949 px | 552 px | 822 px |

Le menu fixe commence à 838 px sur cette fenêtre. Les files de la colonie et la barre des ressources restent accessibles. Le parcours de quantité du chantier et des défenses vérifie aussi la saisie de 291 et la commande Max.

## Périmètre du contre-audit

L’inventaire contient **284 routes Symfony**, dont la nouvelle entrée du sélecteur. La tournée Chromium a demandé **109 URL à deux largeurs** (390 et 1440 px), soit **218 visites**, avec des contextes visiteur, joueur et administrateur. Elle a reçu 208 réponses finales HTTP 200, huit 404 et deux 403. Les 404 concernent l’Avent absent, le Hall et son Centre indisponibles pour ce compte, ainsi que l’appel au sélecteur sans colonie. Les deux 403 correspondent aux candidatures de guilde sans autorisation. Les scénarios dédiés ouvrent aussi le Centre avec une guilde habilitée et un Hall construit.

Sur les 218 visites avec les assets de production figés, aucun débordement horizontal du document, aucune exception JavaScript, aucune image visible cassée et aucune cible ARIA ou ancre locale visible manquante n’ont été relevés. À 390 px, les 19 pages soumises à axe n’ont signalé aucune violation des règles automatisées sélectionnées. Les 33 relevés complémentaires sur onze parcours, à 390, 768 et 1440 px, examinent notamment les catalogues, le simulateur et les vues de flotte. La vérification manuelle de chaque critère RGAA, un lecteur d’écran et Safari sur iPhone restent hors de cette recette.

L’inventaire de code couvre 780 fichiers PHP applicatifs, 375 gabarits Twig, 73 contrôleurs Stimulus, 25 autres scripts JavaScript, 86 feuilles de style et 61 fichiers de configuration du catalogue. Le recensement distingue aussi 123 migrations, 249 fichiers de tests PHPUnit et 151 fichiers Playwright. La lecture détaillée cible les entrées réellement exercées, les contrôles d’accès, les requêtes groupées, les opérations différées et les états de formulaire.

**Les 2 436 cas PHPUnit du contre-audit du 9 décembre ont réussi après les rejeux ciblés**, contre 2 427 cas recensés lors du premier audit. Cela représente 449 cas contrôleur, 1 059 d’intégration, 364 de service, 19 de rendu Twig et 545 unitaires. Les pilotes de courriel de création et de récupération administrative ont utilisé une capture SMTP privée. Les deux tests qui ont nécessité un diagnostic sont décrits plus bas. Doctrine valide le schéma résultant de 123 migrations sur une base neuve. La compilation des assets, les contrôles de syntaxe et du conteneur, 23 tests Python d’outillage et trois tests JavaScript de quantité ont également réussi.

## Ce qui a été rejoué en dehors des écrans corrigés

| Domaine | Comportement vérifié sur les données de test |
| --- | --- |
| Économie des colonies | Les coûts et la production des bâtiments ont été comparés sur plusieurs rangs et positions. Le stock obtenu après une heure correspond au calcul de production. |
| Compte et administration | Un jeton de réinitialisation expiré est refusé. Le diagnostic d’un compte distingue jeton absent, expiré, actif et confirmé. Consulter le diagnostic préserve les jetons. |
| Flottes et combat | Le parcours navigateur envoie une sonde vers un PNJ puis ouvre son rapport privé. Le devis de flotte reçoit les trois rangs choisis avec et sans JavaScript. À Northpol, une flotte présentée deux fois ne tire qu’une fois. |
| Hall de guilde | Le test exerce la réserve de parts pendant le financement. Un Hall posé peut recevoir les matériaux du premier entrepôt. L’électricité reste exclue du stock partagé. |
| Bourse et récompenses | L’ouverture du marché par l’administrateur puis l’aller-retour du joueur passent par la file d’envoi et le gestionnaire. Deux demandes simultanées de récompense quotidienne aboutissent à un reçu et un objet d’inventaire. |
| Classement et progression | Un changement de formule reconstruit un classement existant et le compare au précédent. Le guide différencie un rang acquis, des prérequis remplis et un rang indisponible. |
| Pages publiques | Les tests de référencement contrôlent la liste des pages canoniques accessibles aux robots. La recette mobile admin vérifie la navigation au clavier et le repli sans JavaScript. |

Le relevé nominatif joint au rapport donne le fichier et le résultat de chaque cas. Pour vérifier ces exemples dans le dépôt, voir les [tests contrôleur](../../app/tests/Controller), [tests d’intégration](../../app/tests/Integration) et [parcours navigateur](../../app/tests/browser).

## Corrections et vérifications par lot

| Lot | Résultat et vérification | Revue |
| --- | --- | --- |
| 1. Changement de colonie | Compositions, Rapports et Stationner gardent la vue choisie. Le nouveau hangar et les stocks du Dépôt alimentent le devis. Le serveur refuse le vaisseau absent. Six transitions à 390 et 1920 px, avec des essais complémentaires pour la carte, le simulateur et les éléments verrouillés. | [PR 297](https://github.com/c41m07/genesis-reborn/pull/297) |
| 2. Suivi des missions | Northpol quitte le compteur des missions en cours après résolution. Les missions de Voraclys et du Hall gardent leurs états. L’exploitation distingue jeton manquant, retard et cumul des deux. | [PR 287](https://github.com/c41m07/genesis-reborn/pull/287) |
| 3. Séquenceur et transport | Les armes principales et secondaires peuvent chacune obtenir un tir supplémentaire pour un tir de base. Ce tir supplémentaire ne déclenche pas une nouvelle salve. Les fiches de transport distinguent la livraison à un tiers du transfert personnel intergalactique. | [PR 288](https://github.com/c41m07/genesis-reborn/pull/288) |
| 4. Plans du Hall | Le 31ᵉ plan est accessible en page 2 et par son lien direct. Les vérifications couvrent le lancement, son rejeu, la clôture du plan, le membre ordinaire et le Centre rival. | [PR 295](https://github.com/c41m07/genesis-reborn/pull/295) |
| 5. Recherche | Un message se retrouve par le nom historique qui y figure. Après une période inversée, les dates et filtres restent renseignés dans Messages et Rapports. Le parcours vérifie aussi l’anonymisation et la confidentialité des conversations. | [PR 289](https://github.com/c41m07/genesis-reborn/pull/289) |
| 6. Feedback | Un titre composé d’espaces renvoie au résumé avec le focus et garde le message. En thème clair, sans JavaScript, à 390 × 844, le titre est à 471 px entre la barre à 388 px et la navigation à 782 px. Les essais couvrent aussi clavier, toucher, thème sombre et ordinateur. | [PR 296](https://github.com/c41m07/genesis-reborn/pull/296) |
| 7. Catalogues | Le premier nom et le premier prix sont lisibles sur les quatre écrans à 390 × 900. Le volet Affichage regroupe les préférences et la file reste en tête. | [PR 291](https://github.com/c41m07/genesis-reborn/pull/291) |
| 8. Galaxie mobile | Le choix de vue et la recherche restent utilisables au clavier à 320 et 390 px. Le parcours de la carte vérifie aussi la sélection d’un système, les gestes sur le globe et le retour à la liste. | [PR 292](https://github.com/c41m07/genesis-reborn/pull/292) |
| 9. Textes et informations publiques | Les descriptions des recherches précisent le bénéfice du rang. Les Réservoirs contiennent davantage d’hydrogène. Seule la part qui dépasse leur capacité occupe de la place en soute et le trajet consomme autant d’hydrogène. L’aide au vaisseau de colonisation suit la mission choisie. Premiers pas garde son lien vers la mine. | [PR 293](https://github.com/c41m07/genesis-reborn/pull/293) |
| 10. Relations des flottes | Les trajets de 1, 10 et 50 propriétaires et leurs règles de visibilité ont été comparés sur la même carte. Une carte vide conserve le marqueur de combat indépendant et le filtre de guilde lorsqu’il est disponible. | [PR 290](https://github.com/c41m07/genesis-reborn/pull/290) |
| 11a. Pages publiques | La connexion charge quatre feuilles, 53 138 octets gzip contre 124 951. Les comparaisons de dix écrans à 390 et 1440 px, thèmes clair et sombre, incluent la géométrie des contrôles et les styles de focus. | [PR 294](https://github.com/c41m07/genesis-reborn/pull/294) |
| 11b. Rendu du chantier | Sur téléphone, le navigateur peut attendre que les cartes éloignées approchent pour calculer leur mise en page. Le satellite et le collecteur gardent leur hauteur réelle. Le HTML contient tous les rangs, prérequis, boutons et liens. | [PR 299](https://github.com/c41m07/genesis-reborn/pull/299) |
| 12. Fiabilité des tests | Les vérifications concurrentes du Hall utilisent le même barème dans les deux processus. Northpol utilise le DNS du projet de test et les scénarios Bourse sont séparés. Le contre-audit a aussi rendu déterministe le test de changement de barème sur Turbo. | [PR 298](https://github.com/c41m07/genesis-reborn/pull/298) |

Au terme du contre-audit, chacune des quinze PR a passé les cinq contrôles de la CI complète sur sa dernière révision. La branche d’ensemble a passé les mêmes contrôles sur `5d73c1b2`. La fusion locale des quinze branches reproduit exactement l’arbre de cette révision. Le suivi de l’intégration et des deux correctifs du 10 décembre se poursuit dans la PR 302. [CI des quinze lots](https://github.com/c41m07/genesis-reborn/actions/runs/48427650738) · [Revue de l’intégration, PR 302](https://github.com/c41m07/genesis-reborn/pull/302)

## Ce que la contre-revue a ajouté

- Le panorama multi-galaxie envoyait l’identifiant de la galaxie de référence lors du changement de colonie. Le formulaire transmet désormais le mode global.
- Le simulateur perdait le calcul affiché. Le sélecteur conserve sa clé et le contrôleur revalide l’accès. Le test fait réellement traiter la simulation par le worker.
- Les vaisseaux verrouillés disparaissaient si leur affichage avait été demandé depuis le lien du chantier. Le sélecteur transporte désormais les valeurs explicites 0 et 1. Une fiche ouverte et un ancien devis sont propres à la colonie d’origine.
- Sur la carte vide, charger les relations du lecteur ajoutait du travail même lorsque les guildes étaient désactivées. La même route passe de 87 à 83 commandes SQL, tout en conservant l’affichage d’une bataille observée.
- Après une commande au clavier, le premier élément de la file décalait le bouton de construction de 94 px sur mobile (94,5 px dans la CI). Le bouton avait conservé le focus, mais il quittait sa position sous le doigt. Sur la recette corrigée, son bord supérieur est resté à 497,27 px, filtre conservé. Une réponse arrivée après un changement de rubrique est écartée. [Parcours de commande](../../app/tests/browser/quantity-max.spec.mjs)
- Sur Turbo, la première construction du scénario de changement de barème pouvait se terminer avant le second achat. Le test utilise désormais une horloge fixe et vérifie aussi ce qui se produit une seconde plus tard. Deux exécutions indépendantes ont réussi avec dix assertions chacune.

Le pilote navigateur facultatif du Hall a révélé un autre décalage. Il attendait un premier don de 16 puis deux dons de 8. Son propre barème fixe un objectif de 32 et réserve 5 points à chacun des deux autres commandants. Le maximum correct est donc 22. Après les trois dons, le scénario cherchait aussi un Atelier absent de sa configuration de test. La recette corrigée finance et installe le Hall, ouvre l’Atelier et le Dépôt, puis retrouve la station sur la carte et ouvre le profil de guilde au clavier. Sur la branche livrée, elle passe en 35,1 s avec le délai d’origine de 60 s et ses douze captures. [PR 301](https://github.com/c41m07/genesis-reborn/pull/301)

## Exploitation et coûts de lecture

À 50 transports appartenant à 50 commandants distincts, la carte passe de **259 à 110 commandes SQL**. Avec un seul propriétaire pour les 50 transports, elle passe de **97 à 95**. Les deux versions rendent les 50 trajets. La comparaison emploie la même graine pour le tirage des colonies. Le premier audit comptait 253 commandes à 50 propriétaires avec un tirage libre. [Protocole et trois volumes](../LATENCE_PARCOURS_JOUEURS.md)

Le suivi des missions montre les défenses de Northpol en attente de leur vague ainsi que les opérations de Voraclys et du Hall. Dans Exploitation, une absence de jeton de départ et un dépassement du délai peuvent être lus séparément ou sur la même ligne. [Diagnostic d’exploitation](../ADMIN_EXPLOITATION_DIAGNOSTIC.md)

## Premier rendu du chantier et du guide

Médianes sur cinq ouvertures par condition à 390 × 900, entre la révision témoin et la version finale du chantier (`9f7c7e59`). Le premier affichage correspond au premier contenu peint (FCP). Le volume réseau inclut le document, les styles, les scripts et les images.

| Écran et cache | Premier contenu avant → après | Calcul de mise en page avant → après | Transfert avant → après |
| --- | ---: | ---: | ---: |
| Chantier, à froid | 1 948 → 1 384 ms | 1 331 → 643 ms | 2 073 058 → 1 547 011 octets |
| Chantier, à chaud | 1 700 → 932 ms | 1 222 → 294 ms | 60 569 → 144 293 octets |
| Guide, à froid | 1 296 → 928 ms | 495 → 453 ms | 22 855 122 → 22 856 035 octets |
| Guide, à chaud | 616 → 636 ms | 314 → 264 ms | 44 912 → 44 826 octets |

Le chantier conserve ses 13 227 éléments HTML (13 222 avant), le guide ses 3 842. La charge de la machine varie entre deux séries. Pendant la mise au point, un essai a alterné les deux variantes de mise en page sur le même chantier avec le cache désactivé, avant l’exception ajoutée pour les deux unités civiles. Sur trois passages par variante, différer la mise en page des cartes éloignées a ramené sa médiane de 1 432 à 629 ms. Le premier contenu est apparu à 1 944 ms contre 2 712 ms. Le test du dernier rang a vérifié que son titre restait visible et accessible sous les barres fixes, y compris via son lien direct sans JavaScript. À 390 × 900, le titre du Collecteur d’hydrogène apparaît entre 492 et 532 px, la barre du haut se terminant à 439 px. Échap rend le focus au bouton après lecture de la fiche.

À 390 × 1 000, le bouton d’un collecteur pouvait se retrouver à 1 070 px après un passage depuis la vue ordinateur. La hauteur provisoire de sa carte était de 492 px, contre 1 249 px une fois le contenu affiché. La version finale calcule immédiatement la hauteur des deux unités économiques. Le scénario vérifie que chacun des deux boutons entre complètement dans la fenêtre. Un essai distinct ouvre les derniers rangs de la sonde et du collecteur avec et sans JavaScript, puis vérifie que le titre reste découvert et que le focus revient à la fermeture de la fiche.

Sur la branche corrigée du chantier, un dernier essai a alterné cinq fois à froid, sur le même compte, le rendu immédiat de toutes les cartes et le rendu différé de 12 cartes sur 16. Le calcul de mise en page passe de 619 à 528 ms et le transfert de 2 073 330 à 1 248 057 octets. Le navigateur demande cinq illustrations au lieu de huit. Le premier contenu apparaît en 1 440 ms contre 708 ms sur le témoin. À chaud, le calcul de mise en page passe de 720 à 305 ms, avec environ 61 ko sur le réseau dans les deux cas. Le bénéfice mesuré porte sur la mise en page et les transferts à froid. Les mesures de première peinture varient selon les passages.

Les fiches du chantier restent dans le document pour le clavier et les liens directs, y compris sans JavaScript.

## Supervision du simulateur de combat

Le 9 décembre, l’arrêt du processus chargé des simulations pouvait passer inaperçu. Sur un même relevé synthétique, faire passer `simulation-worker` de `running` à `exited` laissait les huit conditions d’exploitation au vert. Le conteneur publiait bien un signal. La commande d’alerte et la synthèse administrative lisaient seulement ceux du worker de jeu, du relais d’événements et du notificateur.

La recette du 10 décembre a suivi l’arrêt puis le redémarrage du conteneur sur un volume de signaux partagé. Dès l’arrêt, la commande signale une alerte alors que le dernier signal, vieux de zéro seconde, apparaît encore comme récent sur la page Exploitation. À 150 secondes, la page indique « Signal ancien ». Après suppression du fichier, elle indique « Aucun signal ». Quand le conteneur disparaît aussi du relevé Docker, la commande passe son état à « inconnu » et alerte sur la collecte. Une fois le conteneur relancé, son nouveau signal rétablit l’état normal. Le worker de jeu est resté au vert aux six étapes. Le mode de simulation a enregistré zéro envoi.

Les 21 tests PHP de supervision et d’administration ont passé 160 assertions. Trois scénarios ont aussi exercé la commande du dépôt, dont l’arrêt réel de chacun des deux workers. Dans le Compose de production, les quatre processus écrivent leurs signaux sur un volume commun que l’application lit en lecture seule. [Essais d’arrêt et de reprise](../../app/tests/browser/operations-alerts.spec.mjs) · [Configuration des conteneurs](../../docker/compose.prod.yaml) · [Lecture des états et seuils](../EXPLOITATION.md)

## Guide technologique sur mobile

Le 9 décembre, le guide affichait des vignettes de 62 à 78 px de haut à partir des illustrations du catalogue. Les 157 originaux standards font 1448 × 1086 pixels. Certains avaient déjà une variante de 768 px. Lors des cinq ouvertures à froid à 390 × 900, le témoin et le cumul des quinze PR transféraient encore 50 images, soit **22 557 036 octets par ouverture en médiane**. Leur poids dépassait 500 fois celui du document HTML compressé. Les images restaient en cache sur les cinq passages suivants. À 390 × 844, 20 vignettes mesuraient 76 × 78 px après filtrage. Les 30 autres images, déjà téléchargées pour des cartes ensuite masquées, pesaient 15,54 Mo.

Le guide utilise des images WebP de 112 ou 336 px pour les cartes. Il demande les vignettes du domaine choisi quand leurs cartes approchent de l’écran. La bannière dispose aussi de versions de 384 et 768 px. Le contexte de construction Docker contient les 316 fichiers attendus, soit 3 160 352 octets pour l’ensemble du guide. Le manifeste référence les 157 originaux standards. Une illustration personnalisée conserve son chemin d’origine. [Générateur des variantes](../../app/bin/generate-guide-images.php) · [Gabarit du guide](../../app/templates/ui/technology_tree.html.twig)

La comparaison du 10 décembre reprend `/technologies` à 390 × 900, avec la même base de test, Chromium ralenti quatre fois pour le processeur et cinq ouvertures par état du cache. Les valeurs sont des médianes. Elles décrivent l’ouverture de la page sur ce compte de test, avant tout changement de domaine ou défilement.

| Transfert ou durée | Cumul du 9 décembre | Guide avec vignettes |
| --- | ---: | ---: |
| Images du catalogue, à froid | 22 557 036 octets pour 50 images | 32 428 octets pour 5 images |
| Page entière, à froid | 22 856 012 octets | 336 168 octets |
| Premier contenu affiché, à froid | 660 ms | 720 ms |
| Calcul de mise en page, à froid | 293 ms | 290 ms |
| Images du catalogue, à chaud | 0 octet | 0 octet |
| Page entière, à chaud | 44 817 octets | 50 819 octets |

À froid, les images du premier écran transfèrent **99,86 % d’octets en moins**. Le HTML compressé grossit de 43 193 à 47 700 octets. Cela explique une partie du surcoût au passage à chaud, quand les illustrations sont déjà dans le cache. Le premier contenu apparaît 60 ms plus tard à froid sur cette série. Les deux tests Twig contrôlent les variantes indexées ainsi que le repli vers une illustration personnalisée ou un article nouvellement ajouté. [Tests des illustrations du guide](../../app/tests/Twig/TechnologyGuideArtTest.php)

Sur téléphone, le scénario ouvre le domaine Flotte, recherche le Chasseur au rang supérieur et ouvre ses prérequis. Les vignettes se décodent, y compris celle d’un prérequis d’un autre domaine. Le lien direct rend le focus au titre de la fiche. Dans une session sans JavaScript, Entrée ouvre la carte native et son lien mène au bon rang du chantier. [Parcours Chromium du guide](../../app/tests/browser/technology-maps-ui.spec.mjs)

## Décisions qui nécessitent le propriétaire ou l’exploitant

- Les mentions légales, les CGU, la confidentialité et les cookies ont été comparés à leurs aperçus administratifs. Les divergences et leurs responsables figurent dans [le tableau de préparation juridique](../BROUILLONS_JURIDIQUES.md). Le propriétaire a validé le texte CGU alpha-1 le 10 décembre 2026. La collecte à l’inscription demande encore l’activation sur chaque instance. Les informations de l’hébergeur, les durées de conservation appliquées et les traceurs de production restent à vérifier.
- Pour la cadence des tâches du VPS et l’âge de la copie de sauvegarde hors site, **planification non vérifiable depuis le dépôt**. La restauration locale a comparé 118 tables sur deux instances jetables. [Procédure d’exploitation](../EXPLOITATION.md) · [Sauvegardes](../SAUVEGARDES.md)
