# Éditer le jeu depuis la console

Dans le jeu, ouvrez Wiki → Guide des éditeurs. Le même guide est accessible depuis Animation → Contenus du jeu avec un compte administrateur.

## Règles des univers

Dans **Admin → Univers**, utilisez **Créer un univers** ou ouvrez **Gérer → Règles de jeu**. Les huit cases s’appliquent à l’univers du formulaire. Une navigation intergalactique autorisée permet ensuite d’utiliser **Ajouter une galaxie** sur la même page, y compris en production. L’aperçu présente le raccordement avant la confirmation. [Fonctionnalités et valeurs par défaut](REGLES.md#fonctionnalités-par-univers).

## Tableau de bord

Depuis **Admin → Vue d’ensemble**, les indicateurs ouvrent les comptes, les univers, les missions ou la file de modération. La zone **Créer et gérer** ouvre directement la rédaction d’une patchnote, l’assistant d’événement, l’éditeur de contenus ou la création d’un univers.

Dans une patchnote, **Relire la patchnote** affiche la saisie en cours avec ses sauts de ligne. Le statut, la date et l’enregistrement sont regroupés dans le panneau Publication. La confirmation de suppression rappelle le titre, la version, le statut et le résumé.

Sur une fiche joueur, chaque correction de stock rappelle le commandant, l’univers et la colonie près du bouton de validation. Les quantités à ajouter ou à retirer se mettent à jour pendant la saisie. Pour une transmission, l’aperçu présente le message et le nombre de comptes joignables avant l’envoi.

Le graphique présente les entrées du journal sur les sept derniers jours civils, aujourd’hui compris, dans le fuseau de votre compte. La répartition des missions compte les flottes actives au moment du relevé. Sélectionnez un état pour ouvrir la liste filtrée.

Dans **Gérer un univers**, utilisez les liens de la ligne concernée pour modifier la configuration, le catalogue ou les boîtes, examiner son économie et ses alertes. Dans **Retrouver un joueur**, saisissez son pseudo ou son adresse e-mail, puis ouvrez sa fiche pour retrouver ses participations et les interventions disponibles.

**Sauvegardes** ouvre la demande d’archive de toute la base. Le serveur doit avoir activé le relevé des demandes. Le [guide d’exploitation](SAUVEGARDES.md#demandes-du-tableau-de-bord) précise le périmètre et les résultats affichés.

Les quatre rubriques donnent un accès direct à une tâche courante. **Joueurs et modération** ouvre la recherche de comptes, **Univers et activité** la création d’un univers, **Animation** la préparation d’un événement et **Exploitation** le diagnostic. Depuis une fiche, le fil d’Ariane permet de remonter au compte, à l’univers ou à la rubrique concernée. Dans le diagnostic, les barres montrent la répartition des relais en attente par nature au moment du relevé.

## Animation → Contenus du jeu

Choisir **Titre de commandant**, **Bannière de profil**, **Bandeau de page** ou **Étape du guide**. Enregistrer le brouillon pour voir son aperçu. **Publier cette version** la rend disponible immédiatement, ou à la date saisie dans le fuseau des préférences du compte administrateur. L’historique donne l’auteur et la portée de chaque version. Ouvrir une ancienne version, la reprendre en brouillon puis la publier pour restaurer un texte ou une illustration.

Les titres et bannières de profil entrent dans le catalogue des comptes. Le texte d’obtention décrit la récompense. L’attribution se fait depuis la fiche du joueur ou un défi. Les bannières acceptent un visuel du jeu ou un PNG, JPEG ou WebP (5 Mo et 8 mégapixels maximum), avec des positions de cadrage ordinateur et mobile. Les images importées sont réencodées en WebP et sauvegardées en base.

Les bandeaux de la Bourse et du marché des joueurs et les textes de chaque étape de Premiers pas sont propres à l’univers choisi. La date effective de publication détermine la version affichée. Le fonctionnement et les conditions de validation du guide restent définis par les actions du jeu.

## Joueurs → Fiche joueur

- **Gérer les titres et bannières** permet d’attribuer ou retirer plusieurs éléments du compte ensemble. Le joueur les équipe dans son profil, avec deux titres et une bannière au maximum.
- **Activité et conversion de l’empire** indique la dernière visite et les jours d’absence hors vacances pour la participation choisie. Le marquage manuel applique les effets habituels de l’inactivité sur les protections, est visible dans le classement, hors vacances, et disparaît à la reprise ou sur retrait administratif. Il ne falsifie pas la dernière visite et ne déclenche pas la conversion automatique de J30.
- La conversion manuelle nécessite un motif et la confirmation explicite de la perte de contrôle. Le panneau présente les colonies, flottes, opérations et liens sociaux avant la décision. Une modification de cet état impose de relire l’aperçu. La conversion doit être activée dans l’environnement. Un combat en cours ou les vacances la bloquent.

## Animation → Événements → Assistant

Pour un défi collectif, choisir une récompense de boost, de boîte ou un lot de titres et bannières publiés. Fixer l’objectif collectif et la contribution individuelle minimale. Le traitement de clôture accorde la récompense aux participants éligibles du même univers. Le profil permet ensuite d’équiper les éléments.

Sur une annonce, un bonus ou une chasse Voraclys guidée en cours, ouvrir **Admin → Animation → Événements → Modifier le texte de …** (ou **Modifier le bonus …**) pour corriger le titre et la description publiés. Cette action est réservée aux administrateurs et ne change ni les dates, ni les effets, ni l’univers, ni l’état ou la progression lorsque seul le texte est enregistré. Après une édition concurrente, rouvrir le formulaire pour consulter le texte à jour. Les brouillons restent dans l'assistant ; les défis et les pages saisonnières ne sont pas modifiables par ce formulaire.

Dans **Production à venir**, un bonus guidé en cours peut changer de taux (0,01 à 500 %) ou de date de fin, qui doit rester future. Le formulaire montre le taux et l’échéance en place avant les nouveaux champs ; un motif et une confirmation sont requis. Le nouveau taux commence à l’heure de validation, sans recalcul rétroactif. Les périodes écoulées restent dues même après annulation ou retrait.
Dans **Défis et contributions**, la fiche d’un défi guidé ou d’une occurrence hebdomadaire planifiée ou en cours permet de corriger son titre et sa description, avec motif et confirmation. Un défi guidé peut aussi être prolongé avant sa clôture, jusqu’à trente jours au total et sans dépasser la fin de l’univers. Son annonce suit la modification. Les rotations programmées gardent leur calendrier et leurs conditions ; modifier le modèle ne touche que les semaines non encore programmées.

## Univers → Gérer

- **Ajouter une galaxie** permet de prévisualiser de 1 à 100 systèmes et leur nombre d’emplacements. La porte centrale de la nouvelle galaxie donne accès aux autres portes de l’univers. La paire choisie pour l’aperçu affiche ses deux coordonnées et la traversée de 2 000 UA. Lorsque la navigation est activée dans les règles de cet univers, un administrateur peut confirmer l’ouverture. L’opération est journalisée.
- **Créer une mission pirate** reprend un modèle de campagne. Modifier le signal, les effectifs par vaisseau et par rang, l’illustration et la conclusion. Chaque vague renseignée devient une rencontre successive, avec sa reconnaissance, son combat et son convoi. Utiliser le barème du catalogue ou fixer les quantités par vague. À la préparation et à la publication, chaque vague doit laisser au moins une place à l’escorte dans la limite de flotte de l’univers. Publier dans un univers de recette permet d’y jouer la mission. Les missions ajoutées deviennent accessibles après la première campagne depuis « Missions de l’univers ». Elles gardent leur ordre, leurs numéros de dossier et leurs dates de départ. Le joueur peut poursuivre la campagne principale en parallèle. Une reconnaissance engagée conserve ses données de combat et de récompense.
- **Bourse de ressources** regroupe les cibles de stock, le pourcentage de réassort du marchand, la taxe des offres, leur durée et le plafond de dépôt par empire. Simuler les réglages avant d’enregistrer. Le plafond comprend les offres et les transports réservés. Zéro signifie une capacité illimitée. Une diminution réserve les restrictions aux nouveaux apports.

Une offre conserve la date d’expiration annoncée à sa publication. Le vendeur choisit la colonie de retour. À l’échéance, le relais restitue les invendus dans la limite de sa capacité de stockage ; l’excédent est perdu. Si cette colonie a changé de propriétaire ou a disparu, le reliquat revient au dépôt du vendeur. Les offres historiques sans échéance gardent leurs conditions. Une annulation manuelle avant l’échéance rend les invendus au dépôt, comme précédemment.

## Exploitation

La migration `Version20261129100000` ajoute l’historique éditorial, les images, les reçus des récompenses cosmétiques, le marquage manuel et l’échéance des offres. Les publications datées sont résolues à la lecture. Le relais d’événements traite les offres échues par lots. Les images importées font partie des sauvegardes SQL. Appliquer la procédure de [sauvegarde](SAUVEGARDES.md) et obtenir un accord propre à chaque environnement existant avant la migration.

Après une modification de taux en cours, ne pas relancer une ancienne image qui ignore `production_effective_from` : elle ne lirait pas la même chronologie pour les colonies non synchronisées. Ce changement ne requiert pas de migration SQL.
