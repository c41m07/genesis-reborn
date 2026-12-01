# Défense de Northpol

**État : en développement.** Ce document distingue le contrat validé du parcours restant à brancher. Aucun événement n’est publié ni activé par ce socle.

## Contrat validé

- L’administration programme l’événement par univers. Pour une édition commençant le 18 décembre, douze vagues PNJ se succèdent du 18 au 23, à 12 h 30 et 20 h 30, heure de Paris. Les joueurs défendent la même destination d’événement. La dernière vague est la plus difficile et compte une fois, comme les autres.
- Northpol est sauvée à partir de neuf victoires. Une vague non résolue ne doit pas être prise pour une défaite, ni permettre l’expédition anticipée des récompenses.
- Pour chaque joueur, une contribution effective compte au plus une fois par vague, même s’il engage plusieurs flottes et même si la vague est perdue. Seuls les paliers de deux, trois et quatre contributions ouvrent une récompense, une fois, au meilleur palier.
- En cas de succès collectif, le convoi nominal part le 24 à 9 h et arrive le 25 à 0 h, heure de Paris. Le joueur doit pouvoir voir la cargaison et le temps restant ; sa connexion n’est pas nécessaire pour le départ ni pour la réception.

## Socle et raccordements

**Critère observable :** dans une édition de recette programmée depuis l’administration, un joueur qui a contribué à deux vagues voit son convoi après au moins neuf victoires collectives. Le convoi est livré une seule fois à l’échéance, même si le joueur se déconnecte et si le message est rejoué. Un joueur qui a simplement envoyé du fret et n’a pas compté dans le combat ne reçoit rien.

| Périmètre | Référence et travail restant |
| --- | --- |
| Programmation et publication | Le socle `NorthpolSchedule` calcule le calendrier civil et convertit les instants en UTC. L’administration devra lui passer la fenêtre effective du moteur et refuser un départ prévu au plus tard au dernier round de la dernière vague ; cette borne ne vaut pas preuve que le worker a clôturé les combats. Prolonger l’entrée administrative Événements et l’aperçu/confirmation existants, en s’appuyant sur le parcours Avent pour l’outbox. Ne pas lancer un événement sur simple consultation. |
| Destination, flottes et résultat | NorthpolBattle utilise le moteur de combat commun à partir d’un instantané serveur : flottes des joueurs en défense, PNJ en attaque. Il restitue le résultat, les pertes et les dégâts cumulés par joueur, même avec plusieurs flottes. Reste à constituer l’instantané durable à la coupure, appliquer les pertes et organiser le retour, sans planète jouable ni effets PvP. Le rapport final devra expliquer l’issue et les pertes. |
| Crédit et convoi | `NorthpolOutcome` détermine le palier après les douze résultats. Le registre le restitue dans une lecture cohérente et strictement réservée à l’empire concerné ; cette lecture ne crée ni droit ni convoi. Le traitement ne doit pas déduire une contribution d’une simple arrivée : vérifier des dégâts effectivement infligés aux PNJ. Étudier les garanties du convoi protégé pirate pour la remise et la reprise, sans réutiliser ses identifiants de campagne. |
| Persistance et reprise | Le registre Doctrine prépare douze vagues par édition (univers et date de début), sans déclencher le jeu. Sous verrou de vague, il consigne le résultat et un crédit par empire contributeur dans la même transaction. Une redélivrance ne remplace ni le résultat ni les crédits. La migration n’active rien. Restent à brancher les workers, le droit unique par édition et joueur, la redélivrance des convois et les départs/livraisons sans session. Si les entrées au moment de la coupure ne sont pas reconstructibles, conserver la vague non résolue et documenter la procédure de reprise avant de permettre l’envoi des convois. Si le départ nominal a été dépassé mais que les douze résultats deviennent ensuite valides, le traitement de reprise doit conserver un seul droit par bénéficiaire. |
| Interface | Choisir le parcours joueur et admin à partir de `DESIGN.md` et du skill du dépôt. Faire valider les nouvelles vues avant de les intégrer. Si un classement est proposé, montrer les noms et scores uniquement aux contributeurs ; ne pas confondre cet accès avec les deux vagues requises pour une récompense. |

Les compositions, le seuil exact de contribution, les quantités de récompense et la conduite à tenir en cas de stockage plein ou de colonie disparue restent à calibrer et à confirmer. Les réglages de recette n’ont pas vocation à être publiés. Aucun changement de règle sur l’Avent, le PvP ou les campagnes pirates.

**Complexité :** 5/5 pour l’ensemble (combat, flottes, règlement différé et versement), 3/5 pour le socle pur de calendrier et de palier. Tester d’abord les bornes horaires et de résultat, puis le parcours de bout en bout sur une base isolée. Inclure deux univers, les arrivées pile à l’heure et après, les contributions concurrentes, une vague non résolue et le retard de worker. Planification de production non vérifiable depuis le dépôt.
