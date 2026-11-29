# Genesis Reborn : direction artistique

Ce document est une entrée courte inspirée du format [Awesome DESIGN.md](https://github.com/VoltAgent/awesome-design-md), pas un nouveau système graphique. Il décrit l’identité de Genesis Reborn et n’importe aucune charte de marque externe.

## Direction visuelle

- Science-fiction orbitale industrielle et crédible : bleu nuit, acier patiné, éclairages cyan froids et ambre sur les équipements. Préserver logos, SVG et illustrations d’identité. Les images installent le lieu et l’ambiance ; elles ne remplacent ni titre, ni information de jeu, ni action.
- Interface de stratégie dense mais lisible. Panneaux et séparateurs discrets, texte contrasté et alignements stables. Le cyan (`--accent`) sert aux liens et au focus ; l’or (`--gold`) met en valeur les actions là où le composant l’emploie déjà. Préserver le thème clair et ne jamais communiquer un état uniquement par la couleur.
- Pour les bandeaux illustrés, prendre le panorama de l’Avent comme référence de composition : silhouette identifiable, zone calme derrière le titre et pas de texte incrusté. Vérifier le recadrage sur mobile.

## Les six écrans de référence

Ces écrans ont été choisis par Kévin le 29 novembre 2026. Ils servent de repères pour les prochains travaux d’interface côté joueur. Les choix ci-dessous sont tirés du code et des recettes du dépôt ; ils ne valent pas validation de tous les états ni audit visuel de la version en ligne.

| Écran | Ce qui sert de modèle | À reprendre ailleurs quand c’est utile |
| --- | --- | --- |
| **Vue générale** | La [console de la colonie](app/templates/colony/show.html.twig) donne d’abord le contexte, puis sépare « À surveiller », files, flottes et journal. Les points d’empire restent distincts des données de la colonie active. | Un tableau de bord doit permettre de repérer ce qui demande une action et la prochaine échéance avant de lire l’historique. Préférer quelques panneaux nommés à une grille uniforme de chiffres. |
| **Bâtiments** | Le [catalogue commun](app/templates/colony/_catalog.html.twig) et ses [cartes](app/templates/ui/building_cards.html.twig) donnent un visage à chaque famille. Le rang et le niveau courant, le gain du prochain niveau, le coût, le délai et la commande se lisent ensemble. | Pour une amélioration, montrer ce que le joueur gagne **au prochain niveau** près de ce qu’il paie. Au niveau maximal, conserver l’effet acquis lorsqu’il est utile, sans prix, délai ni gain suivant fictifs. |
| **Recherche** | La même carte conserve ses repères, mais met l’effet de la technologie et les prérequis au premier plan. Le niveau et le rang consultés restent lisibles. | En cas de verrouillage, donner la condition manquante et reprendre, quand il existe, le lien vers l’élément précis et sa mise en évidence. Ne pas transformer une différence de contenu en nouveau modèle de carte. |
| **Chantier spatial** | Le visuel identifie la famille ; rang et effectif restent comparables. La quantité et **Max** sont près du titre, et le devis du lot reste distinct du prix à l’unité. L’état vide oriente vers les vaisseaux verrouillés ou le chantier d’assemblage. | Pour toute fabrication par lot : séparer le stock possédé, la quantité saisie, le maximum constructible et le prix total. **Max** remplit la saisie, sans lancer la commande. |
| **Défenses** | Même modèle de fabrication et mêmes repères que le Chantier, avec les caractéristiques propres aux défenses. | Présenter des informations comparables au même endroit, avec les mêmes libellés, unités et états. Ne pas déplacer le cadre du coût ou le bouton au changement de rang. |
| **Flottes → Préparer** | L’[assistant de préparation](app/templates/fleet/_available.html.twig) découpe une même mission en **Composition → Destination → Confirmation**. Le [tableau](app/templates/fleet/_ship_selection_table.html.twig) donne une famille par ligne, les trois rangs côte à côte, le stock près du champ et **Max** dans la même cellule. | Pour une action complexe : un choix clair par étape, un retour qui garde la saisie et une confirmation qui regroupe composition, destination, fret s’il y en a, coût et trajet. À stock nul, garder la cellule identifiable mais désactiver la saisie et **Max**. |

## Règles à réutiliser dans le jeu

- **Contexte visible.** Donner un titre clair, puis préciser la colonie ou l’univers quand cela change les données. Ne pas répéter la navigation principale dans le bandeau. Changer de colonie doit conserver la rubrique et l’onglet actifs autant que possible.
- **Densité maîtrisée.** Afficher l’état, le gain utile et l’action dès la première lecture. Replier les détails secondaires, jamais la raison d’un blocage ni une conséquence indispensable pour décider. Dans les catalogues illustrés, prendre les quatre cartes par ligne à largeur suffisante comme repère, pas comme grille obligatoire sur téléphone.
- **Même geste, même composant.** Réutiliser les cartes, onglets, boutons, badges, tableaux et détails de flotte existants. Un survol peut accélérer la lecture, mais la même information doit rester accessible au focus et au toucher. Ne pas donner à deux actions identiques des contrôles différents sans raison.
- **Chiffres comparables.** Respecter l’ordre réel du bandeau, défini dans le [guide d’interface](docs/ui-ux/GUIDE_INTERFACE.md#ordre-des-champs-de-ressources) : métal, nano, hydrogène, antimatière, électricité. Conserver le même ordre dans la lecture et au clavier ; tester les grands nombres, le zéro, les bornes de saisie et le recalcul du total.
- **Illustrations utiles.** Employer l’art du jeu pour situer une colonie ou reconnaître une famille, un objet ou un événement. Préférer un visuel propre au sujet à une bannière de remplissage. Vérifier le cadrage sur téléphone et garder titres, chiffres et actions en HTML.
- **États explicites.** Une couleur seule ne suffit pas. Indiquer pourquoi une action est indisponible, quoi faire quand la liste est vide et ce qui est en train d’être calculé. Garder les confirmations utiles et les protections existantes.

## Mettre en œuvre

1. Ouvrir le [guide d’interface](docs/ui-ux/GUIDE_INTERFACE.md) et le [skill genesis-ui-ux](.agents/skills/genesis-ui-ux/SKILL.md). Retrouver la maquette validée ou un écran comparable avant de créer une nouvelle variante.
2. Lire [les tokens existants](app/assets/styles/app.css) et réutiliser les composants et le [layout principal](app/templates/base.html.twig). Ne pas ajouter de palette brute, de duplicata de composant ou de framework pour traiter un écart local.
3. Comparer le rendu réel à la référence : ordinateur (1920 × 1080 par défaut), mobile, clair/sombre selon le parcours, focus visible et états vide/attente/erreur. Conserver les interactions et protections existantes. Suivre [AGENTS.md](AGENTS.md) pour la recette.

## Appliquer ce cadre à l’audit

Commencer par **Inventaire, Bourse, Rapports (combat, espionnage, transport et autres types)** et **Simulateur**. Inclure les sous-pages, modales et états utiles. Pour chaque proposition : nommer l’écran de référence et le composant repris, expliquer le problème joueur et la différence proposée. Si aucun modèle ne convient, présenter une maquette avant le code. Noter séparément les préférences à revalider ; la charte ne tranche pas une règle métier ni une fonctionnalité manquante.

Comparer le rendu réel sur ordinateur (1920 × 1080), téléphone (390 px et 320/360 px pour les écrans denses) et à une largeur intermédiaire si la disposition change. Vérifier les thèmes clair/sombre, la taille et la visibilité des actions, le clavier, l’absence de débordement global et la conservation de la saisie en cas d’erreur ou de retour à l’étape précédente. Joindre les états réellement comparés ; signaler ceux qui restent à voir.

Sources complémentaires : [fidélité des catalogues](docs/ui-ux/FIDELITE_CATALOGUES.md), [recette Vue générale et Flottes](docs/ui-ux/SUIVI_FIDELITE_MAQUETTES_COEUR.md) et [mise en œuvre des maquettes](docs/REFONTE_VISUELLE_INTERFACES.md).
