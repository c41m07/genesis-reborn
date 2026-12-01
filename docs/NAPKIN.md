# Carnet de reprise de Genesis Reborn

Ce carnet garde des réflexes réutilisables, pas l’historique des tâches. Il complète [AGENTS.md](../AGENTS.md), sans le remplacer. Ajouter une entrée seulement si elle peut éviter une erreur confirmée dans un autre chantier.

## Vérification et livraison

- **Contrôles de brouillon.** Un résultat vert sur un brouillon ne prouve pas que les contrôles requis de fusion ont tourné. À faire à la place : vérifier chaque résultat sur le dernier commit d’une PR prête à relire. Voir [Branches, livraison et CI](../AGENTS.md#branches-livraison-et-ci).
- **Traitements différés.** Un test du service seul ne prouve pas que l’effet final atteint le joueur. À faire à la place : vérifier l’entrée réelle et le worker, puis rejouer la même demande et vérifier qu’elle n’a pas de deuxième effet. Voir [Choisir les vérifications du lot](../AGENTS.md#choisir-les-vérifications-du-lot).
- **Clic de production.** Chronométrer la soumission et le rendu de sa redirection. Mesurer aussi le devis seul pour repérer quel aller-retour fait attendre le joueur. Voir [le protocole de mesure](LATENCE_PARCOURS_JOUEURS.md).
