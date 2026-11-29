# Reprendre la refactorisation

Reprise vérifiée le 29 novembre 2026 sur `origin/dev` à `9c4c2ab3`. Le [rapport d’audit](AUDIT_REFACTORISATION.md) conserve les preuves, les mesures et les critères de recette de chaque lot.

## État vérifié

| Travail | Référence | État à cet arrêt |
|---|---|---|
| Audit initial | `dev` à `17ed7266` | Inventaire transversal et lectures ciblées terminés. |
| Lint PHP et quantités | [PR #212](https://github.com/c41m07/genesis-reborn/pull/212), branche `refactor/lint-et-formatage-quantites`, commits `5c2d2796` et `733ec30b` | Fusionnés sur `dev` à `023cfb4d`. Périmètre clos. Contrôles locaux consignés dans le rapport. |
| Rapports et reprise | [PR #213](https://github.com/c41m07/genesis-reborn/pull/213), branche `docs/audit-refactorisation`, premier commit documentaire `cee7094f`, base `origin/dev` à `023cfb4d` | Intégrée sur dev à `5cb1f931`. Point de reprise commun aux lots. |
| Rotations administratives | [PR #214](https://github.com/c41m07/genesis-reborn/pull/214), branche `refactor/vues-rotations-admin`, révision `261c687a`, base `023cfb4d` | Fusionnée sur dev à `a498d966`. Le bilan de recette figure dans le rapport. |
| Bannières de la Bourse | [PR #215](https://github.com/c41m07/genesis-reborn/pull/215), branche `refactor/bannieres-bourse`, révision applicative `4bd584a1` | Intégrée dans dev après les contrôles locaux, CI sautée. Recette dans le rapport. |
| Durée de rotation absente | [PR #216](https://github.com/c41m07/genesis-reborn/pull/216), branche `fix/duree-absente-rotation`, révision applicative `e71d6a09`, base `79330f9d` | Intégré à dev après les contrôles locaux, CI sautée. Recette dans le rapport. |
| Compilations des assets en CI | [PR #217](https://github.com/c41m07/genesis-reborn/pull/217), branche `chore/mesure-assets-ci`, mesures `23abe54c`, base `121a1138` | Étude terminée. Trois exécutions existantes et six compilations locales. Workflow conservé. |
| Formulaire des modèles de projets de guilde | [PR #218](https://github.com/c41m07/genesis-reborn/pull/218), branche `refactor/contexte-formulaire-projet-guilde`, révision applicative `11e89ca1`, base `23a20d8a` | Fusionnée sur dev à `40187c4c`. Donnée inutilisée retirée du formulaire. Le plafond de récompenses reste affiché dans la liste. |
| Hall | [PR #202](https://github.com/c41m07/genesis-reborn/pull/202), branche `feature/hall-operations`, tête `dc622954` | Brouillon ouvert à cet arrêt. Le combat attend son intégration. Le Hall modifie aussi docs/README.md et WORKER_NOTIFIER.md. Reprendre l’indexation des deux rapports après libération de l’index. |

## Prochaine action

Les lots indépendants identifiés dans le suivi sont traités. Le prochain lot porte sur la requête des arrivées de flottes. Vérifier d’abord l’intégration de la [PR Hall #202](https://github.com/c41m07/genesis-reborn/pull/202) dans dev. Sa révision examinée modifie CombatEventService.php, FleetService.php, le gabarit du Hall, le guide du worker et l’index documentaire. Si elle est toujours ouverte, conserver le report demandé.

Après son intégration, partir du nouveau dev sur une branche dédiée. Mesurer le traitement d’un round sur une base jetable, avec peu puis beaucoup de flottes vers la même planète, dans les cas zéro et une arrivée échue. Consigner requêtes, temps SQL, temps serveur et mémoire à conditions identiques avant d’envisager une optimisation. Le [rapport](AUDIT_REFACTORISATION.md) précise les garanties de rejeu et de concurrence à vérifier. Reprendre aussi les liens vers les deux rapports dans l’index documentaire lorsque ce fichier sera libre.

## À chaque « continue »

1. Relire [AGENTS.md](../AGENTS.md), le rapport et ce suivi. Utiliser le skill ponytail. Vérifier branche, commit, modifications locales, dev distant et état réel des PR, y compris leurs fichiers. Retrouver les deux documents sur la branche documentaire si sa PR est encore ouverte.
2. Reprendre le premier lot disponible sur une branche dédiée depuis le dernier dev. Passer au suivant si une décision manque ou si une PR ouverte touche aux mêmes fichiers. Conserver les preuves déjà acquises.
3. Pour le combat, attendre le Hall, ouvrir un lot séparé et commencer par la mesure avec peu et beaucoup de flottes. Obtenir l’accord du propriétaire avant tout changement de règle, schéma, données persistées, format historique, verrou ou contrat de worker. Utiliser uniquement des données synthétiques isolées pour les essais.
4. Vérifier depuis les entrées réelles. Pour un gain de performance, comparer avant/après à conditions identiques. Consigne du propriétaire du 29 novembre pour ce chantier : après réussite des contrôles locaux pertinents, fusionner chaque lot indépendant dans dev en sautant la CI. Consigner les contrôles locaux et la révision intégrée. Cette autorisation concerne dev uniquement.
5. À chaque arrêt, y compris en cours de lot, compléter le rapport puis actualiser ici la date, la branche, la révision, la PR, le travail terminé, les vérifications acquises, le blocage éventuel et la prochaine action avec son critère de clôture. Si la PR documentaire est encore ouverte, y conserver un point de reprise unique.
