# Voraclys, le Dévoreur de mondes

## Programmer et observer une apparition

Dans **Administration → Événements → Créer un événement guidé**, choisir **Apparition de Voraclys**. Sélectionner l’univers, saisir les coordonnées affichées dans Galaxie et le créneau dans le fuseau de son compte, relire l’aperçu puis confirmer. Deux apparitions du même univers peuvent se succéder. Leurs créneaux ne peuvent pas se chevaucher. L’annulation utilise le parcours guidé existant.

Au début du créneau, **Événements → Localiser Voraclys dans Galaxie** ouvre la fiche du système. Dans les dispositions Spirale et Grille, sa silhouette violette indique sa position. Sans cible, il séjourne une heure dans chaque système, puis parcourt le trajet vers le suivant en dix minutes. Le tracé se met à jour sur la carte ouverte. Pendant la migration, les assauts sont fermés et toute flotte qui manque le contact rentre. Elle ouvre la même fiche au clavier ou au toucher. **Liste des systèmes** permet également de chercher « Voraclys » et d’observer la créature sans explorer les planètes du secteur.

Dans la vue du système solaire, le Léviathan se déplace entre les orbites. **Pause** fige son mouvement et la préférence de réduction des animations est respectée. Une poursuite entre deux systèmes se suit sur la carte galactique.

Dans la vue générale, **À surveiller** annonce l’arrivée dans un système où vous possédez une colonie, puis indique jusqu’à quand le Léviathan y stationne. Une poursuite visant votre colonie apparaît aussi dans **Alertes urgentes**, avec l’heure d’impact et un lien vers la défense.

La fiche illustrée de chaque apparition s’ouvre depuis **Événements et bonus**. La canonnière de la *Traverse* raconte le premier assaut, de la première écaille touchée au Souffle sur les croiseurs. Son journal suit les survivants jusqu’à l’interception et au relais des batteries de leur colonie. La fiche réunit le statut public, le calendrier et les conséquences propres à la chasse.

## Ouvrir une chasse

Dans le même assistant, cocher **Ouvrir les assauts pour cette apparition**. Choisir les trois morsures, le sort de la colonie et sa remise en état. Renseigner les PV, le Souffle, les délais et les valeurs des effets sélectionnés. La conséquence du choix apparaît sous chaque sélecteur. « Comparer les cinq effets » donne accès aux descriptions, y compris sans JavaScript. L’aperçu rappelle les effets et les valeurs saisis. La confirmation fige ces règles pour la chasse entière.

| Décision | Cinq possibilités |
| --- | --- |
| Première morsure | Pillage des soutes · Soif d’hydrogène · Frappe sur les remparts · Parasite violet · Tribut |
| Deuxième morsure | Crocs dans les mines · Brèche orbitale · Chant gravitationnel · Rupture des dépôts · Acharnement |
| Troisième morsure | Dernier festin · Mue du Léviathan · Fracture du noyau · Dévoration orbitale · Cocon de Voraclys |
| Sort de la colonie | Monde balafré · Monde ravagé · Colonie sous rationnement · Évacuation orbitale · Monde infesté |
| Remise en état | Reconstruction gratuite · Reprise progressive · Pont humanitaire · Chantier de guilde · Reconquête en deux étapes |

Avec **Parasite violet** en première morsure, saisir un débit horaire pour chaque réserve visée. Zéro ou un champ vide épargne la réserve. Par exemple, avec 100 métal/h et 20 antimatière/h, si la colonie n’a que 7 unités d’antimatière, le parasite prend jusqu’à 100 de métal et 7 d’antimatière. L’aperçu, les risques de la chasse et la colonie affichent ces débits. Chaque unité effectivement absorbée compte pour la Mue, y compris l’électricité.

L’aperçu refuse une fracture du noyau associée à une colonie immédiatement fonctionnelle ou rationnée. Un monde infesté et une reconquête en deux étapes nécessitent un cocon. Le cocon est incompatible avec un monde immédiatement fonctionnel. Par exemple, **Tribut → Chant gravitationnel → Cocon** fonctionne avec **Monde infesté** et **Reconquête en deux étapes**.

## Modifier une apparition publiée

Dans **Administration → Événements**, ouvrir **Modifier les réglages de [l’apparition]** pour une apparition à venir. Pour une apparition déjà visible, ce lien se trouve dans sa fiche d’édition. Choisir le moment d’application et vérifier l’aperçu avant de confirmer :

- **Cette apparition, avant engagement** : fonctionne pour un Léviathan en patrouille tant qu’aucun vol à destination de l’apparition ni combat n’est engagé. Pour l’apparition initiale encore à venir, il est aussi possible de changer les dates et le système, dans le même univers et sans chevauchement. Le type observation/chasse, l’univers, les horaires de transit et le calendrier après la première apparition publique ne sont pas modifiés.
- **La prochaine patrouille, si elle a lieu** : prépare les nouveaux réglages sans changer le siège, les flottes, les échéances, les morsures, les stocks, les dégâts et le cocon de la chasse actuelle. Le basculement se fait une fois, dans la transaction qui crée la nouvelle patrouille. Si Voraclys est vaincu ou ne repart pas avant la fin de son créneau, les modifications ne prennent pas effet. L’administration peut annuler une modification en attente avant ce basculement. Pour un cocon déjà en orbite, éditer la nouvelle patrouille et non l’apparition historique qui conserve les droits de reconquête.
- **PV et récupération** : choisir de garder les PV absolus (dans la limite du nouveau maximum), de garder le pourcentage de vie, ou de fixer explicitement un nouveau pourcentage non nul. Le repos acquis jusqu’au basculement utilise l’ancien taux ; le nouveau taux de 0 à 100 %/h s’applique ensuite. La récupération historique reste à 1 %/h en l’absence d’un réglage. Le Souffle, les trois morsures, leurs durées et paramètres, le sort et la remise en état se règlent avec les combinaisons admises à la publication. Les règles techniques héritées de riposte et d’interception ne sont pas modifiées.

Une flotte qui part entre l’aperçu et la confirmation fait refuser l’application immédiate. Un devis de vol doit être recalculé après une modification immédiate, même si seuls les PV ont changé. Une modification simplement mise en attente ne bloque pas les devis du siège en cours. Un formulaire périmé n’écrase pas une autre modification. Aucun jeton du siège, rapport, dommage colonial, droit ou récompense existants n’est remplacé.

## Calibrage T3

L’assistant propose **1 000 000 000 PV**, un **Souffle de 10 %** et **10 h de poursuite**. Ce sont les valeurs initiales du formulaire. L’aperçu indique les valeurs choisies pour l’apparition.

Sur Oméga, la flotte de référence comprend 6 000 chasseurs de patrouille, 2 000 croiseurs, 1 200 destroyers, 600 cuirassés et 200 vaisseaux capitaux, tous de rang supérieur. Les huit recherches de combat sont au niveau 25 dans chacun des trois rangs. Les essais utilisent le moteur de Voraclys sur des données synthétiques, avec 24 tirages identiques entre barèmes. Une première flotte attaque seule. Après 10 h de régénération, le siège oppose la créature soit aux survivants, soit à deux ou trois flottes neuves de même composition. Chaque défense dure au maximum dix rounds. Les essais excluent les défenses fixes, les départs supplémentaires et les morsures.

| PV au départ | Premier assaut | Survivants seuls au siège | Deux flottes neuves au siège | Trois flottes neuves au siège |
| --- | --- | --- | --- | --- |
| 1 million | Victoire au round 1 | — | — | — |
| 750 millions | 456 M PV restants | 261 M PV restants | Victoire au round 9 | Victoire au round 6 |
| 1 milliard | 706 M PV restants | 536 M PV restants | 216 M PV restants | Victoire au round 9 |

Ce calibrage historique utilise les assauts antérieurs au cycle des trois attaques. Les PV indiqués sont les médianes arrondies. Les victoires indiquées se produisent dans les 24 tirages. Au barème proposé, la première flotte perd 542 vaisseaux. La régénération rend ensuite 100 millions de PV à la créature. Les trois flottes victorieuses perdent au total 1 140 vaisseaux au siège. La composition des flottes et les défenses planétaires peuvent changer l’issue d’une apparition en jeu.

## Engager la flotte et secourir la colonie

1. Dans la fiche du système sur **Galaxie**, ouvrir **Préparer un assaut**. Choisir sa colonie, ses vaisseaux et leur vitesse. Dès la composition, l’avertissement nomme le port exposé et détaille les trois morsures avec les chiffres de cette apparition. Avec JavaScript, **Trajet aller et hydrogène** affiche la durée de l’aller et le coût en hydrogène de l’aller-retour et du combat. Si le stock de la colonie ne suffit pas, la préparation indique la quantité manquante. Modifier la vitesse ou la composition actualise cette estimation sans réserver de ressources. Le devis reste nécessaire avant de confirmer et ajoute les dégâts potentiels et les pertes estimées.
2. Confirmer l’envoi. La flotte peut être rappelée avant le contact. Le premier assaut arrivé détermine la colonie poursuivie si Voraclys survit. Le classement du commandant n’intervient pas.
3. Le commandant ciblé retrouve Voraclys dans **Flottes entrantes**, avec la colonie, le compte à rebours et le lien vers les secours. Suivre aussi la poursuite dans **Galaxie**. Le système menacé est visible dans l’univers. Le propriétaire et les alliés qui ont découvert ce système peuvent consulter la colonie et envoyer des secours. Une poursuite engagée peut dépasser la fin du créneau d’apparition.
4. Si Voraclys atteint le système, le siège commence. Les défenses planétaires actives et les flottes engagées peuvent le blesser. Le Souffle frappe les vaisseaux volontaires de la classe ayant la plus grande valeur totale. La fiche de la colonie permet de suivre les morsures, les échéances et les actions disponibles.

Les dégâts potentiels sont exprimés en PV et en pourcentage des **PV restants au moment du devis**. Celui-ci présente dix essais avec la même flotte, les mêmes recherches et la même fenêtre. Il affiche la part des essais où la cible tombe à zéro, les dégâts médians, la plage des pertes et un rapport par essai (effectifs par rang et rounds). Survivre à la fenêtre sans détruire la cible n’est pas une victoire. Les salves de Voraclys reprennent les règles de la chasse ; les tirs des vaisseaux sont estimés par groupe, avec tirage agrégé pour les gros effectifs, sans reproduire exactement une bataille réelle. Le devis ne lance aucun combat. À pleine vie, sur la flotte T3 de référence et avec un Souffle de 10 %, cet exemple projette 276 millions de PV retirés (27,60 %) sur dix tours. Le cocon utilise ses propres PV et ne souffle pas. Les renforts, les défenses au sol, les explosions critiques et les changements de situation pendant le trajet sortent de cette estimation. Un devis peut être modifié avant la confirmation.

Dans **Rapports → Combat**, chaque engagement terminé conserve un bilan personnel des tirs, pertes, rounds et de la vitalité de la cible. Une défense inclut le propriétaire de la colonie. Le rapport du premier assaut situe le système de contact. L’accès et l’archivage sont propres à chaque empire. Les combats achevés avant l’installation restent dans le journal de l’époque. La migration `Version20261203171000` crée les rapports et leurs avis de lecture. Sur une base existante, appliquer après sauvegarde vérifiée et accord explicite.

Pour les nouvelles chasses, Voraclys riposte après les tirs des joueurs s’il est encore vivant. Le **Fouet de queue** porte **25 coups** aux tours **1, 4, 7 et 10**. La **Morsure des crocs violets** porte **12 coups** aux tours **2, 5 et 8**. Chaque coup tire un modèle au hasard parmi les modèles engagés, avec la même probabilité et la possibilité de retoucher le même. Chaque impact vaut respectivement **1/25** ou **1/12** du pourcentage du Souffle, appliqué à l’effectif du modèle touché au début de la salve. Aux tours **3, 6 et 9**, le **Souffle du Léviathan** frappe une fois la classe de plus grande valeur totale, à **10 %** par défaut. Les pertes de toute la salve sont arrondies une seule fois au vaisseau supérieur. Le cocon reste passif. Les apparitions déjà publiées conservent leur rythme.

La régénération est continue, à **1 % de la vie maximale par heure hors combat par défaut**. Douze heures de repos font passer une créature à 40 % de vitalité à 52 %. Les rounds suspendent la récupération. Le cocon possède ses propres PV.

## Intercepter la poursuite

Depuis le signal dans Galaxie ou la fiche de chasse, **Intercepter Voraclys** prépare une mission vers le système public. Il suffit de participer à l’univers. Le devis indique le trajet, le carburant et les tours disponibles avant l’impact. Une flotte qui arriverait à l’impact ou plus tard ne peut plus partir. Les droits sur le nom et les coordonnées de la colonie restent réservés au propriétaire ou à ses alliés autorisés.

Les intercepteurs combattent ensemble pendant dix tours au plus. Les défenses planétaires et les secours à quai attendent le siège. Le Souffle ne riposte qu’aux tours 3, 6 et 9. En cas de victoire la poursuite s’arrête. Si l’heure d’impact arrive, le combat en approche cesse avant tout tir simultané. Les survivants rentrent et les défenseurs déjà présents prennent le relais. Chaque intercepteur peut relire ses rounds dans **Rapports → Combat**. Les dégâts en approche comptent comme contribution à la défense. Les apparitions publiées avant cette option conservent leur définition.

### Simulation des salves et de l’interception

Comparaison sur les mêmes 24 tirages, avec les flottes T3, recherches et hypothèses du calibrage ci-dessus. À 1 milliard de PV et 10 % de Souffle, le premier assaut retire 276,3 millions de PV (médiane) et perd environ 1 800 vaisseaux. Sans interception, deux flottes neuves laissent 271,9 millions de PV au siège. Trois gagnent au tour 10 avec 4 880 pertes médianes au siège. Quatre gagnent au tour 7 avec environ 4 400 pertes.

Si une flotte neuve de 10 000 T3 intercepte après cinq heures de poursuite, elle perd 542 vaisseaux et laisse Voraclys à 479,1 millions de PV. Les dix minutes de combat suspendent la régénération. Après les quatre heures et cinquante minutes restantes, il arrive avec 527,5 millions de PV. Deux autres flottes neuves le vainquent au tour 10 dans les 24 essais, avec 3 255 pertes au siège. Les pertes de chaque engagement sont comptées séparément.

## Victoire, dévoration et remise en état

Si Voraclys meurt à temps, l’initiateur ayant infligé des dégâts obtient **Brise-croc de Voraclys**. Chaque autre commandant ayant infligé des dégâts en défense obtient **Garde du dernier rempart**. Le rapport personnel récapitule la participation. Le titre peut ensuite être équipé dans le profil.

Une morsure qui dévore des stocks prélève sur les réserves disponibles quand le serveur la traite. Une dépense déjà validée reste acquise si le traitement a pris du retard.

À la troisième morsure **Cocon de Voraclys**, les nouvelles chasses vident une seule fois les stocks présents d’électricité et d’hydrogène, fractions comprises. Les productions et livraisons suivantes restent soumises aux règles ordinaires du monde, dont la perturbation éventuelle du **Monde infesté**. Le repère du cocon dans Galaxie ouvre le système. Un second repère tourne autour de la planète porteuse. Un observateur sans exploration voit son numéro d’orbite et le cocon. Il ne reçoit aucune découverte. La destruction du cocon retire le signal.

La dévoration applique le sort annoncé. Le propriétaire retrouve la situation de son monde depuis la colonie. Selon l’édition, il peut lancer une reconstruction gratuite, choisir une ressource prioritaire, accélérer les travaux par des convois ou libérer le monde de son cocon. Le cocon reste un objectif de reconstruction après la fin de la chasse aux titres.

Si Voraclys survit et que le créneau initial est encore ouvert, la troisième morsure est suivie d’un départ immédiat vers le système suivant (dix minutes de transit invulnérable), sauf pour la Mue qui conserve ses dix minutes de dernière défense. Sans modification préparée pour sa prochaine patrouille, le Léviathan repart avec la vitalité acquise à la fin du siège et récupère au taux prévu par son apparition (1 %/h par défaut). À son prochain contact, il peut poursuivre la colonie de départ du nouveau premier assaillant. Les dégâts et le chantier du monde précédent restent liés au siège précédent. Le Cocon reste visible et destructible sur ce monde, même pendant une autre poursuite.

Le prochain contact dispose d’une fiche distincte afin de garder ses flottes, rapports et dégâts séparés du siège précédent. L’annulation administrative d’une fiche de siège arrête également ses patrouilles suivantes dans la même apparition. Le créneau de l’événement ne se prolonge pas.

## Recette du premier lot sur dev

Le scénario navigateur publie une apparition depuis l’assistant sur une base éphémère, puis ouvre son repère depuis le tiroir Événements. Sur ordinateur (1 920 px, thème sombre, spirale) et mobile (390 px, thème clair, grille), le titre et la vitalité sont visibles après sélection. Une blessure synthétique à 40 % suivie de trente minutes de repos affiche 40,5 %. Le système reste inexploré. Le signal est absent avant l’ouverture, après la fin et dans l’autre univers.

Le test de l’assistant couvre aussi la confirmation répétée et le refus des créneaux qui se chevauchent. Le test de vitalité couvre le plafond, le combat, la mort et une heure écoulée pendant le changement d’heure.

## Recette de la chasse

Sur une base éphémère, l’assistant conserve les cinq choix après une incompatibilité, puis publie les réglages corrigés. Le parcours navigateur part de Galaxie, confirme le devis et suit l’arrivée, le premier round traité par le worker et le titre visible dans le profil. Le formulaire de chasse est testé avec et sans JavaScript. Le choix de la première production à rétablir est exercé depuis la colonie, au clavier, sur ordinateur et mobile.

Les tests d’intégration font arriver deux flottes en concurrence et rejouent les messages. Ils couvrent le rappel avant contact, la défense à l’échéance d’une morsure, les titres des participants, la mue, le cocon, les stocks retenus et leur restitution, les convois de secours et la reprise de production. Une réparation d’édition conserve les effets d’une autre chasse encore active. Les cas de changement de propriétaire et d’archivage vérifient la levée du siège et le retour des survivants.
