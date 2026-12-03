# Voraclys, le Dévoreur de mondes

## Programmer et observer une apparition

Dans **Administration → Événements → Créer un événement guidé**, choisir **Apparition de Voraclys**. Sélectionner l’univers, saisir les coordonnées affichées dans Galaxie et le créneau UTC, relire l’aperçu puis confirmer. Deux apparitions du même univers peuvent se succéder. Leurs créneaux ne peuvent pas se chevaucher. L’annulation utilise le parcours guidé existant.

Au début du créneau, **Événements → Localiser Voraclys dans Galaxie** ouvre la fiche du système. Sa silhouette violette reste attachée au système dans les dispositions Spirale et Grille. Elle ouvre la même fiche au clavier ou au toucher. **Liste des systèmes** permet également de chercher « Voraclys » et d’observer la créature sans explorer les planètes du secteur.

L’apparition utilise les événements programmés existants et leur fenêtre de visibilité. Elle débute à pleine vie. Le calcul de vitalité repart de la vie au repos et du temps réellement écoulé : à 40 %, douze heures hors combat donnent 52 %. En combat, la vie reste figée entre les résolutions de dégâts. Aucune action du premier lot ne blesse Voraclys. [Règles](REGLES.md#voraclys-dans-galaxie).

## Suivi de la chasse

| Lot | Résultat attendu par le joueur | Critère de clôture |
| --- | --- | --- |
| Apparition et observation | L’admin choisit le système. Un membre de l’univers reconnaît Voraclys sur la carte et consulte sa vitalité. | Vérifier les bornes du créneau, les deux dispositions de carte, le clavier, le mobile, les systèmes inconnus et l’isolation entre univers. |
| Premier assaut et poursuite | Le devis nomme la colonie exposée. Si Voraclys survit au premier combat, Galaxie trace sa route vers la colonie de départ. | Fixer les PV maximum, les dégâts et le Souffle violet. Tester rappel avant contact, deux arrivées simultanées, conservation des blessures, gel et reprise de la régénération, préavis et rejeu du message. |
| Défense et dévoration | Les alliés peuvent secourir la colonie. Les morsures successives peuvent endommager ses stocks et ses installations. | Fixer le délai d’approche (24 h proposées), l’intervalle entre morsures, les pertes et une reconstruction possible avec des stocks vides. Vérifier la priorité d’un secours arrivant à l’échéance, le changement de propriétaire et la fin du créneau en pleine poursuite. |
| Titres et rapport | Le chasseur et les défenseurs peuvent gagner respectivement **Brise-croc de Voraclys** et **Garde du dernier rempart**. | Arrêter les conditions de contribution et attribuer chaque titre une fois, même après rejeu du dernier round. |

Les combats, la poursuite, la dévoration, la reconstruction et les titres constituent les prochains lots. Le classement du joueur ne déclenche aucune apparition.

## Recette du premier lot sur dev

Le scénario navigateur publie une apparition depuis l’assistant sur une base éphémère, puis ouvre son repère depuis le tiroir Événements. Sur ordinateur (1 920 px, thème sombre, spirale) et mobile (390 px, thème clair, grille), le titre et la vitalité sont visibles après sélection. Une blessure synthétique à 40 % suivie de trente minutes de repos affiche 40,5 %. Le système reste inexploré. Le signal est absent avant l’ouverture, après la fin et dans l’autre univers.

Le test de l’assistant couvre aussi la confirmation répétée et le refus des créneaux qui se chevauchent. Le test de vitalité couvre le plafond, le combat, la mort et une heure écoulée pendant le changement d’heure.
