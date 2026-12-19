---
name: genesis-ui-ux
description: "Auditer ou harmoniser l’UI et l’UX de Genesis Reborn à partir des écrans du jeu : cohérence graphique, navigation, maquettes comparables, responsive et accessibilité. Ne pas utiliser pour une demande exclusivement métier ou infrastructure."
---

# UX/UI de Genesis Reborn

- Identifier l’objectif du joueur et la preuve observable de réussite. Vérifier que les sources de design et les décisions s’appliquent à l’écran et à la version étudiés.
- Comparer la page réelle à rôle, état et dimensions équivalents. Distinguer les observations des hypothèses et préciser les limites d’accès.
- Si une méthode échoue, en essayer une autre dans le même périmètre et terminer les vérifications possibles. Demander l’accord du propriétaire avant de remplacer le livrable prévu.
- Un audit ou une maquette n’autorise ni action de jeu, ni modification du code, ni publication. Pour une correction demandée, vérifier le résultat sur le parcours réel.

## Retrouver l’identité réelle

- Lire `docs/ui-ux/GUIDE_INTERFACE.md` et, si utile au parcours, `docs/NAVIGATION_PAGES_DEDIEES.md`. Pour une page déjà revue, retrouver le lot et les choix validés dans `docs/REFONTE_VISUELLE_INTERFACES.md` et les rapprocher du rendu actuel : une décision propre à un écran ne devient pas une règle globale. Vérifier `docs/DECISIONS.md` et `docs/REGLES.md` si un geste, un état ou un droit est incertain.
- Vérifier la cascade selon `app/assets/app.js`, les tokens dans `app/assets/styles/app.css`, la typographie dans `game-typography.css` et le clair dans `wireframe-theme.css`. Reprendre le langage SF sombre et sobre : fond bleu nuit, panneaux et séparateurs, cyan `--accent` pour liens et focus, or `--gold` pour l’accent d’action là où il existe. Vérifier les couleurs et tailles calculées de la page plutôt que réappliquer une palette brute. Conserver le thème clair et les états sémantiques.
- Réutiliser les compositions de `app/templates/base.html.twig` ou `app/templates/admin/layout.html.twig`, les icônes de `app/templates/ui/macros.html.twig`, les cartes, onglets, filtres, tableaux et boutons existants. Préserver logos, SVG d’identité et illustrations de jeu utiles. Garder une densité stratégique lisible : l’admin et le jeu partagent leurs fondations, pas forcément leur densité ou navigation. Pas de React, de réécriture ni de nouveau design system pour corriger une incohérence locale.

## Observer et comparer

1. Prendre une référence de la vraie page et d’un écran comparable. Noter route, version/surface, rôle, thème, colonie/univers utile, état et dimensions **réelles du viewport CSS**. Commencer à **1920 × 1080** pour une revue ou maquette desktop, sauf taille demandée ; préciser recadrage, export ou échelle sans les faire passer pour la taille du viewport. Si accès, taille ou rendu indisponibles, qualifier la limite et ne pas inventer de capture.
2. Rejouer le geste qui motive la demande. Selon le risque, montrer état nominal, vide, attente, refus/erreur et retour après action ; pour actions persistantes, seulement sur copie autorisée à données synthétiques. Comparer : repère dans le shell, hiérarchie titres/actions, taille et rythme des textes, densité et alignements, usage cyan/or, lisibilité des coûts/temps, lisibilité des statuts et focus, intérêt des illustrations, comportement tactile et menus/panneaux qui masquent une action. Distinguer **constat vérifié**, **risque à vérifier** et **préférence** ; indiquer preuve, impact et ce qui marche déjà.
3. Pour une demande de conception, montrer la référence actuelle et comparer les options utiles sur le même scénario. Préciser leurs compromis et le choix recommandé. Identifier les captures réelles, les maquettes et les prototypes, ainsi que les limites de vérification.

## Recette et livraison

- Pour une tâche courante, noter l’écran de départ et compter les clics ou touchers jusqu’à la validation, ouverture des menus et confirmation comprises. Faire le décompte sur ordinateur et sur mobile. Si le parcours dépasse 5 clics, repérer ce qui peut être regroupé ou supprimé pour revenir à 4 ou 5 clics au plus.
- Pour un menu concerné, changer de planète depuis la rubrique ouverte en 2 ou 3 clics au plus. Vérifier à la fois la rubrique, l’onglet et les données affichées après le changement. Par exemple, depuis Bâtiments sur la planète A, sélectionner la planète B doit afficher ses bâtiments dans le même onglet, sans passage par la vue générale.

- Prioriser les écrans et états concernés : desktop, tablette (repère 768 px), mobile (390 px, 320/360 si le risque le justifie), sombre/clair. Si le brief actif impose aussi 1440 px, le couvrir. Tester la structure des titres et l’ordre du focus au clavier, Tab/Maj+Tab, Entrée/Espace et Échap si applicable, retour du focus, noms accessibles, textes/contrastes, zones tactiles, absence de défilement horizontal de page et de contrôle masqué. Préserver alternatives d’image, mouvement réduit et les parcours natifs sans JS qui existent. Un test automatisé ne prouve pas à lui seul la conformité RGAA.
- Après validation et demande d’implémentation, travailler en lot local dédié dans la pile Symfony/Twig/Stimulus/CSS. Garder URL, permissions, contexte, retours d’erreur, saisies, actualisations, règles et valeurs du jeu. Vérifier le ou les consommateurs communs du composant et mesurer seulement si une amélioration de performance est annoncée. Suivre les contrôles du dépôt et comparer avant/après dans les mêmes conditions.
- Dire clairement ce qui change pour le joueur, ce qui est conservé, ce qui a été vérifié et les limites restantes. Rattacher les captures ou états testés aux actions effectivement observées ; ne pas annoncer fusion ou mise en ligne sur la seule base d’une maquette ou de tests locaux.
