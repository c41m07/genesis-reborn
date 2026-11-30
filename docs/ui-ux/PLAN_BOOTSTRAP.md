# Migration de l’interface vers Bootstrap — plan par lots

## Objectif

Un joueur retrouve les mêmes commandes et la même identité visuelle sur ordinateur et mobile, avec des formulaires, tableaux et panneaux cohérents dans les deux thèmes. Bootstrap devient la base de présentation de toutes les pages web du jeu et de l’administration. Le thème Genesis porte les couleurs, les illustrations, les icônes et les éléments de jeu spécifiques.

**État au 30 novembre 2026** — lots 0 à 3 réalisés sur `dev`, 4 lots sur 10. Le lot 4 couvre les pages publiques, le compte et l’aide. L’inventaire initial comptait 73 fichiers CSS et 303 gabarits HTML Twig, fragments compris. Encore compile les assets et Stimulus pilote les interactions.

| Lot | Résultat et travail prévu | Critère de fin |
| --- | --- | --- |
| **0 · Inventaire et références** (2/5) | Partir de [l’inventaire des interfaces](../INVENTAIRE_INTERFACES.md). Affecter chaque famille de routes à un lot, y compris erreurs, pages publiques et administration. Relever les styles partagés et les classes aussi utilisées par Stimulus ou les tests. Capturer la barre du jeu, Hauts faits, une fiche catalogue et Galaxie dans les deux thèmes. | Grille de suivi avec écran, lot, capture de référence et parcours à rejouer. Distinguer les courriels HTML, rendus par les clients de messagerie. |
| **1 · Socle Bootstrap et règle du dépôt** (3/5) | Installer Bootstrap 5.3.x comme dépendance locale avec version verrouillée et compilation [Encore](../../app/webpack.config.mjs). Créer une entrée de styles réservée au pilote et limiter les premières règles à sa zone de contenu. Relier la préférence clair/sombre existante aux variables Bootstrap. Cartographier les collisions, notamment `.badge`, `.progress` et les règles globales de Reboot. Appliquer la convention Bootstrap du dépôt. | Compilation reproductible. Une page témoin hors pilote et l’en-tête du pilote gardent leur rendu de référence. Les couleurs du pilote suivent la préférence du joueur après rechargement. |
| **2 · Pilote Hauts faits** (2/5) | Migrer la [page Hauts faits](../../app/templates/player/achievements.html.twig) avec grille, cartes, espacements et progression. Reprendre pour la coupe le gabarit et le trait du Wiki. | Depuis la coupe au clavier, consulter un titre débloqué, voir sa pastille s’acquitter et l’équiper. Contrôler les 32 paliers, le rendu clair/sombre et les largeurs de 320 à 1440 px. Valider la direction visuelle ici avant la généralisation. |
| **3 · Navigation commune** (4/5) | Migrer par tronçon la [structure commune](../../app/templates/base.html.twig), la barre supérieure, la barre des ressources, le sélecteur de colonie et les menus mobiles. Centraliser les boutons, badges et états de focus partagés. | Changer de colonie en 2 à 3 clics depuis une rubrique, garder son onglet et voir les ressources de la bonne planète. Tester les raccourcis avec et sans notification et les accès joueur/admin. |
| **4 · Pages publiques, compte et aide** (3/5) | Traiter l’accueil, l’inscription, la connexion, le choix d’univers, le profil, les préférences, le Wiki, le feedback, les patchnotes, les pages légales et d’erreur. Mutualiser les champs et messages de validation. | Accéder au jeu depuis l’accueil, corriger un formulaire au clavier, changer de thème puis retrouver une page du Wiki. Vérifier métadonnées et liens des pages publiques touchées. |
| **5 · Empire et économie** (4/5) | Migrer les vues empire et colonies, bâtiments, recherche, chantier, défenses, inventaire et Bourse. Commencer par une fiche catalogue, puis appliquer le modèle aux autres familles. | Saisir 291 puis utiliser Max. Lire chaque coût, lancer une construction sur données synthétiques et suivre la file après actualisation. Tester une offre de marché et un inventaire vide. |
| **6 · Guildes et vie du joueur** (4/5) | Migrer guildes, Hall, relations, diplomatie, messagerie, classements, quotidiennes, événements et campagnes. Réutiliser les listes, badges, formulaires et dialogues validés. | Comparer les vues membre, responsable et joueur sans guilde. Envoyer un convoi synthétique, consulter son rapport, puis vérifier les indicateurs de lecture et la navigation de retour. |
| **7 · Galaxie, flottes et combats** (5/5) | Traiter séparément la carte, la préparation de mission, le suivi des vols puis les rapports. Utiliser Bootstrap pour les panneaux et commandes entourant la carte. Le tracé, les coordonnées et les couches interactives restent des composants métier. | Préparer, envoyer et rappeler une flotte. Vérifier le convoi visible pour un membre autorisé, ouvrir un rapport et tester la carte tactile, les filtres et les actualisations pendant une saisie. |
| **8 · Administration** (4/5) | Commencer par navigation, listes et filtres, poursuivre par fiches joueur et univers, puis éditeurs, modération, événements et exploitation. Livrer ces groupes séparément si nécessaire. | Rechercher, filtrer, ouvrir une fiche puis revenir aux résultats. Vérifier un formulaire long et sa confirmation, au clavier et sur mobile, avec un compte autorisé et un compte à accès limité. |
| **9 · Retrait de l’ancien CSS et recette finale** (4/5) | Rapprocher les pages livrées de l’inventaire du lot 0. Retirer par famille les anciennes règles et leurs imports après recherche dans Twig, JavaScript et les fragments rendus. Consolider le thème et les styles spécifiques encore utiles. | Toutes les familles web sont pointées. Les parcours transversaux passent dans les deux thèmes. Compiler en production, vérifier la CI complète avant intégration selon le circuit du dépôt et consigner les exceptions CSS avec leur usage. |

### Critère de réussite de chaque lot

Suivre la [convention du dépôt](../../AGENTS.md). À écran, données, thème et largeur identiques, comparer les captures avant et après, en particulier la densité, les alignements, la typographie, les couleurs et les icônes. Employer d’abord le composant ou l’utilitaire Bootstrap, puis ajuster ses variables ou surcharger le composant si nécessaire. Avant de créer ou de conserver une règle CSS propre au jeu, préciser quelle limite de Bootstrap subsiste après surcharge. Dans le bilan du lot, indiquer le CSS personnalisé retiré et l’usage de celui qui reste. Garder un seul gestionnaire pour chaque interaction pilotée par Stimulus.

### Vérifications et reprise

Pour chaque lot, compiler avec `make assets`, vérifier les gabarits avec `make lint-static` et exercer le parcours dans la base navigateur isolée. Pour le pilote, utiliser `make test-browser 'BROWSER_ARGS=daily-reward-ui.spec.mjs -g "Hauts faits"'`. Pour la navigation, reprendre `common-shell-validation.spec.mjs`. Vérifier l’accès direct, le focus visible, le contraste, les états vides et le débordement à 320 et 390 px, puis comparer à l’ordinateur. Un changement de feuille commune impose aussi de rejouer un écran en attente de migration. Suivre les [consignes visuelles du jeu](GUIDE_INTERFACE.md).

Pour les essais spécialisés, reprendre `quantity-max.spec.mjs` (catalogues et fret), `live-refresh-focus.spec.mjs` (focus et réponse obsolète), `galaxy-canvas-click.spec.mjs` et `fleet-guild-map.spec.mjs` (carte), `public-seo.spec.mjs` (pages publiques) et `admin-list-keyboard.spec.mjs` (administration). Compléter la recette finale avec `ui-axe-audit.spec.mjs` et `ui-contrast-sampled.spec.mjs`.

Conserver un commit identifiable par étape livrable. En cas de régression, revenir sur le lot concerné. Inscrire dans le suivi les routes migrées, les tests exécutés et la prochaine famille à traiter pour permettre une reprise à la session suivante.

Le mode couleur de Bootstrap peut être appliqué à un composant. Reboot cible directement les éléments HTML et mérite un essai séparé avant d’étendre son chargement à toutes les pages. [Modes de couleur Bootstrap](https://getbootstrap.com/docs/5.3/customize/color-modes/) · [Reboot](https://getbootstrap.com/docs/5.3/content/reboot/)

### Inventaire de départ

La [liste des routes, gabarits et interactions](../INVENTAIRE_INTERFACES.md) décrit les parcours. Le tableau ci-dessous les rattache aux lots Bootstrap, y compris les écrans apparus depuis l’inventaire initial.

| Lot | Famille et points d’entrée | Styles ou contrats à suivre | Parcours témoin |
| --- | --- | --- | --- |
| 2 | Hauts faits, depuis la coupe ou directement | Grille du pilote dans `daily-reward-ui.css`, badge partagé avec l’administration, test des 32 paliers | Ouvrir la coupe au clavier et équiper un titre |
| 3 | Cadre commun, menu desktop/mobile, colonie active, barre des ressources | `base.html.twig`, `layout-structure.css`, `resource-strip.css`. Stimulus bascule `nav-open` et `nav-ready` sur le document | Changer de planète depuis un onglet |
| 4 | Accueil, sécurité, choix d’univers, compte et profils, aide, Wiki, feedback, légal, patchnotes, erreurs Symfony | Familles `entry-`, `account-`, `information-` et `wiki-workspace`. Inclure les formulaires Twig et les pages de refus | Inscription, validation de formulaire, préférences et retour |
| 5 | Empire, colonies, files, abandon, catalogues, arbre technologique, inventaire et marché | Familles `catalogue-`, `empire-`, `colony-`, `inventory-`, `market-`. Les onglets du catalogue s’appuient sur `.building-rank-tabs`, les identifiants de rang et les targets Stimulus | Ouvrir la fiche, remplir Quantité, Max et commander |
| 6 | Premiers pas, récompenses, Avent, défis, événements, profils de guilde, Hall et projets, diplomatie, messagerie et classement | Familles `guild-`, `social-`, `event-`, `daily-reward-`. Les cibles des notifications reçoivent des mises à jour après le rendu | Convoi au Hall et lecture du rapport |
| 7 | Galaxie, préparation, compositions et suivi de flotte, campagnes pirates, combat, simulateur et rapports | Familles `galaxy-`, `fleet-`, `report-`, `pirate-campaign`. Les tests de carte lisent les points dessinés sur `.gv2-canvas--galaxy` | Sélectionner un système puis suivre une mission |
| 8 | Console admin, éditeurs, exploitation et modération | Layout admin et familles `admin-*`. Les fragments et dialogues appartiennent au parcours de leur formulaire | Ouvrir une fiche depuis une liste filtrée et y revenir |
| 9 | Revue des styles partagés, fragments de chaque lot et routes restantes | Imports de `app/assets/app.js`, styles du thème clair chargés par Twig, macros et composants communs | Recette transversale et revue des usages avant retrait |

Les gabarits de `templates/emails` sont destinés aux clients de messagerie. Une réponse JSON, un endpoint temps réel ou un traitement sans HTML relève du test de la page qui le consomme.

**Lot 0 vérifié sur la base visuelle `74553648`.** Seize [captures de référence](captures/bootstrap/reference/) couvrent la barre du jeu, les Hauts faits, une fiche Bâtiments ouverte et Galaxie dans les deux thèmes. Le bureau est capturé à 1920 × 1080 et le téléphone à 390 × 844. Le compte synthétique participe à Omega, avec les paliers à zéro. La première carte mesure 255 px de large environ sur le bureau (six colonnes) et 358 px sur le téléphone (une colonne), avec 24 px de marge intérieure. Le thème est sélectionné dans les préférences du compte.

**Lot 1 vérifié.** Bootstrap 5.3.9 est verrouillé avec Sass et compilé par Encore dans l’entrée CSS `bootstrap-game`. Seul le contenu de Hauts faits charge cette feuille, sous `.genesis-bootstrap`, avec le thème effectivement enregistré par le joueur. Le test a contrôlé l’absence de cette entrée sur Galaxie et Bâtiments. Aucun Reboot global ni plugin JavaScript Bootstrap n’est chargé. Installation npm depuis le verrou, compilation de production et lint statique réussis. La comparaison des quatre zones de contenu de Hauts faits avant et après installation retrouve la même géométrie et les mêmes pixels (tolérance de 3 niveaux RVB). Sass signale la dépréciation des imports utilisés par Bootstrap 5.3.


**Lot 2 vérifié.** Les cartes Bootstrap et leurs utilitaires remplacent les trois règles CSS de la grille des hauts faits. Les variables de thème règlent les surfaces et les bordures. L’API des utilitaires Bootstrap fournit les colonnes de 19 rem, l’espacement compact des paliers et la couleur de la jauge native. L’en-tête et les boutons communs relèvent du lot 3.

| Pilote | Référence | Avec Bootstrap |
| --- | --- | --- |
| Sombre, 1920 × 1080 | [Avant](captures/bootstrap/reference/hauts-faits-dark-1920.webp) | [Après](captures/bootstrap/pilote/hauts-faits-dark-1920.webp) |
| Clair, 1920 × 1080 | [Avant](captures/bootstrap/reference/hauts-faits-light-1920.webp) | [Après](captures/bootstrap/pilote/hauts-faits-light-1920.webp) |
| Sombre, 390 × 844 | [Avant](captures/bootstrap/reference/hauts-faits-dark-390.webp) | [Après](captures/bootstrap/pilote/hauts-faits-dark-390.webp) |
| Clair, 390 × 844 | [Avant](captures/bootstrap/reference/hauts-faits-light-390.webp) | [Après](captures/bootstrap/pilote/hauts-faits-light-390.webp) |

Sur les PNG source, aucun pixel de la zone de contenu comparée ne dépasse 3 niveaux d’écart par canal RVB. Zone bureau de (300, 180) à (1920, 1080), zone mobile de (0, 163) à (390, 781). Les données dynamiques et barres de navigation entourant ces zones sont exclues de la mesure. La recette Playwright couvre aussi 320 et 1440 px, la consultation au clavier, la notification, les 32 paliers, une jauge de fret à 50 %, l’équipement du titre et le retrait du compteur. Compilation de production et lint statique réussis.

**Lot 3 — Navigation commune.** Les utilitaires Bootstrap remplacent les déclarations de placement et de dimensionnement des liens de navigation, des raccourcis, du sélecteur de colonie et des jauges. Le jeu garde le dessin des jauges de stock protégé et ses seuils de repli, qui dépendent de la place disponible pour les ressources et les commandes. Les fragments actualisés utilisent les mêmes classes que le premier rendu.

Les captures avant/après des menus ont été comparées dans les deux thèmes. Sur les liens latéraux (zone de 224 × 500 px, à partir de y = 280) aux largeurs de 320, 390, 768 et 1440 px et sur les 62 derniers pixels de la barre mobile à 320 et 390 px, aucun pixel ne dépasse la tolérance de 3 niveaux par canal RVB.

Les 13 scénarios navigateur ciblés ont réussi en base isolée, dont le changement de colonie dans Bâtiments avec maintien de la rubrique et actualisation du libellé des ressources, les six raccourcis selon les droits, le focus au clavier, le compteur des Hauts faits et les jauges en cas de pénurie. Compilation de production et lint statique réussis.
