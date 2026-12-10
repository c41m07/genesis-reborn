# Prompts des illustrations du catalogue

## Panoramas Horizon du 30 novembre 2026

Les cinq fonds originaux ont été générés pour Genesis Reborn à partir de références visuelles du jeu. La colonie au crépuscule, le site d’extraction, le laboratoire, le chantier orbital et la batterie planétaire occupent chacun une bande indépendante. Les fichiers WebP **horizon-colonie**, **horizon-batiments**, **horizon-recherche**, **horizon-chantier** et **horizon-defenses** se trouvent dans [les illustrations du jeu](../app/public/art/). Exports de 2 172 pixels de large et respectivement 158, 131, 125, 120 et 140 pixels de haut. Le cadrage CSS recentre la scène selon la largeur disponible. Titres, rangs et commandes restent des éléments HTML.

Le catalogue conserve les trois rangs illustrés de chacune de ses 52 familles. Tout nouvel item nécessite sa définition et sa silhouette avant production de ses trois vues.

## Illustrations des unités économiques — 16 novembre 2026

Six illustrations originales 4:3, une par rang de chaque famille, sont générées
avec l’outil image intégré à partir du prompt maître ci-dessous et de la direction
artistique des trois cargos existants. Métal graphite, joints industriels, cuivre
et voyants ambre, lumière cyan, vue trois-quarts et colonie à l’arrière-plan :
les rangs évoluent par leur construction, sans simple changement de couleur.

| Rang | Famille solaire | Famille hydrogène |
|---|---|---|
| Basique | Satellite héliocapteur : deux ailes photovoltaïques | Récolteur atmosphérique : filtre frontal et modules cryogéniques |
| Intermédiaire | Satellite solaire à concentration : quatre ailes et conversion renforcée | Récolteur atmosphérique orbital : double filtration et traitement renforcé |
| Supérieur | Satellite à couronne héliosolaire : couronne photovoltaïque fermée | Récolteur atmosphérique lourd : séparation intégrée et modules multiples |

Les [prompts complets et références](artwork/civil-2026-11-16/prompts.json) permettent
la reproduction : concaténer master_prompt, style_prompt et subject_prompt avec
un saut de ligne, puis utiliser la référence de rang précédent lorsqu’elle est indiquée.
Les PNG sources sont conservés dans output/imagegen/civil-2026-11-16/ (hors Git) ;
les six WebP livrés gardent leur résolution 1448 × 1086, qualité 90.
Les 150 illustrations précédentes et les SVG d’identité restent conservés.
Les deux pictogrammes civils SVG initiaux restent présents comme sources historiques ;
les cartes utilisent maintenant le chemin WebP habituel par slug et rang.
Les noms changent dans les fiches, pas les identifiants ni les capacités des unités.

## Navigation intergalactique

La [carte de recherche](../app/public/images/catalog/technologies/intergalactic_navigation__basic.webp) montre une table de navigation qui projette deux galaxies reliées par un corridor. Cette recherche existe uniquement au rang Basique. Le catalogue sert le visuel en 768 × 576 ou 1 448 × 1 086 pixels selon la taille de la carte.

## Format retenu

Les illustrations du catalogue sont servies depuis `app/public/images/catalog/`. Les ressources de conception restent sous `docs/artwork/`. Ces prompts servent à leur recréation ; préserver les illustrations actuellement utilisées.

- Concept art 3D de science-fiction réaliste et cinématique pour Genesis Reborn.
- Univers bleu nuit et noir, éclairage cyan/bleu, touches ambre discrètes.
- Une seule scène et un seul sujet principal par image, sans collage ni planche.
- Cadrage paysage 4:3, sujet centré, entièrement visible et lisible dans une carte.
- L’illustration remplit le cadre sans déformer le sujet.
- Aucun texte, label, chiffre, logo, interface, cadre ou filigrane.
- Les variantes Intermédiaire et Supérieur gardent la silhouette de base et gagnent en sophistication.

## Prompt maître

> Crée une illustration individuelle pour une carte du jeu de stratégie spatiale Genesis Reborn. Montre uniquement le sujet indiqué, dans une scène de concept art 3D réaliste et cinématique. Palette bleu nuit et noir, éclairages cyan/bleu, accents ambre discrets. Vue paysage panoramique, sujet centré, complet et immédiatement reconnaissable à petite taille. Utilise toute la surface du cadre sans étirer le sujet. Pas de planche, grille, collage, texte, libellé, chiffre, logo, interface, bordure ou filigrane. Le décor doit prolonger l’image jusqu’aux bords.

## Nommage et rangement

- Bâtiments : app/public/images/catalog/buildings/{slug}__{basic|intermediate|superior}.webp
- Vaisseaux : app/public/images/catalog/ships/{slug}__{basic|intermediate|superior}.webp
- Recherches : app/public/images/catalog/technologies/{slug}__{basic|intermediate|superior}.webp
- Défenses : app/public/images/catalog/defenses/{slug}__{basic|intermediate|superior}.webp

Les vaisseaux sont isolés dans l’espace avec une vue trois-quarts et des silhouettes distinctes. Les bâtiments et tourelles sont posés sur un sol planétaire. Les recherches montrent un équipement, une expérience ou une technologie représentative dans un laboratoire ou un environnement spatial. Les défenses gardent le même point de vue et gagnent en gabarit selon leur classe.

## Chargement actuel

Twig compose les chemins à partir de la catégorie, du slug et du rang. Une image
n’est pas inutilisée parce que son nom complet n’apparaît pas dans une recherche
textuelle. Les anciens constats d’avancement par atlas ne décrivent plus la
collection actuelle ; les preuves datées restent dans les audits.

### Vignettes du guide technologique

Le guide sert deux WebP pour chaque illustration du catalogue, en 112 et 336 pixels de large. Les cartes et les lignes de prérequis choisissent une taille selon la densité de l’écran. L’en-tête du laboratoire dispose aussi de versions en 384 et 768 pixels. Une fiche ouverte sur grand écran peut afficher l’original.

Avec JavaScript, les cartes du domaine et du rang affichés chargent leur image à l’approche du bord de l’écran. Une fiche ouverte par son lien charge son illustration et celles de ses prérequis, même si leurs domaines n’ont pas été visités. Sans JavaScript, chaque domaine conserve ses cartes dépliables, ses illustrations et ses liens vers le catalogue.

Après l’ajout ou le remplacement d’un original dans `app/public/images/catalog/`, régénérer les WebP et leur index depuis la racine du dépôt. Le conteneur PHP du projet fournit GD et son encodeur WebP.

```bash
docker compose run --rm --no-deps --user "$(id -u):$(id -g)" app php bin/generate-guide-images.php
```

Versionner les fichiers modifiés dans `app/public/images/catalog/guide/` et `app/config/guide-thumbnails.php` avec l’original. Si le catalogue indique une illustration personnalisée, le guide utilise directement cette URL. Un rang sans vignettes indexées garde son chemin d’origine et son lien vers la fiche.

Sur cinq premières ouvertures d’un guide de compte neuf à 390 × 900 dans Chromium, le transfert médian des illustrations passe de 22 557 036 à 32 428 octets. Le navigateur demande cinq images au lieu de cinquante. Sur les cinq rechargements à cache chaud de chaque version, ces images proviennent du cache. Le HTML compressé passe de 43 193 à 47 700 octets pour le rendu natif et la sélection des tailles. La première peinture à froid a pris 660 ms avant et 720 ms après sur le serveur de recette, avec un ralentissement CPU de facteur quatre.
