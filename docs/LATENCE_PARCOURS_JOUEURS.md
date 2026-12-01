# Latence de Flottes et de la production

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

## Revue transversale et mesures restantes

La revue a recherché les lectures répétées en boucle, données chargées avant filtrage, calculs de score globaux et actualisations concurrentes dans les sources PHP, Twig et JavaScript. Les vérifications de bout en bout portent sur les parcours du tableau. Pour reprendre l’analyse au-delà de ces mesures :

| Parcours repéré | Contrôle à effectuer |
| --- | --- |
| Actualisation des fragments de colonie (`ColonyController::liveRegions`) | Mesurer le temps de rendu de chaque région sur une réponse où une seule région change. Vérifier la fraîcheur des autres fragments avant de différer leur préparation. |
| Vacances et listes de guildes | Comparer les lectures et la mémoire avec un historique court puis long, et avec plusieurs guildes. Contrôler les droits de visibilité sur les mêmes données. |
| Clic Construire lent par intermittence sur le VPS | Sur un clic lent, relever dans l’onglet Réseau du navigateur les durées du POST et du GET de redirection, puis corréler l’heure avec l’attente PHP et les verrous MariaDB. Si le réseau se termine vite, mesurer le rendu et le traitement des fragments dans le navigateur. |

Les cas de non-régression couvrent les destinations cachées ou hors univers, les refus d’attaque, l’évolution de la protection et l’occupation d’une seule colonie du commandant. Le test de recherche compare deux volumes et borne l’augmentation des lectures. Les suites de production couvrent aussi les doubles soumissions et les files concurrentes. Le retour arrière consiste à retirer le lot de code et à recompiler ses assets. Le schéma et les formats persistés restent compatibles.
