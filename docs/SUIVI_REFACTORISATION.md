# Reprendre la refactorisation

Dernier point du 29 novembre 2026. Le [rapport d’audit](AUDIT_REFACTORISATION.md) conserve les preuves, les mesures et les critères de recette de chaque lot.

## État vérifié

| Travail | Référence | État à cet arrêt |
|---|---|---|
| Audit initial | `dev` à `17ed7266` | Inventaire transversal et lectures ciblées terminés. |
| Lint PHP et quantités | [PR #212](https://github.com/c41m07/genesis-reborn/pull/212), branche `refactor/lint-et-formatage-quantites`, commits `5c2d2796` et `733ec30b` | Fusionnés sur `dev` à `023cfb4d`. Périmètre clos. Contrôles locaux consignés dans le rapport. |
| Rapports et reprise | [PR #213](https://github.com/c41m07/genesis-reborn/pull/213) en brouillon, branche `docs/audit-refactorisation`, premier commit documentaire `cee7094f`, base `origin/dev` à `023cfb4d` | Lot documentaire. Les travaux applicatifs reprennent au prochain « continue ». |
| Hall | [PR #202](https://github.com/c41m07/genesis-reborn/pull/202), branche `feature/hall-operations`, tête `dc622954` | Brouillon ouvert à cet arrêt. Le combat attend son intégration. Le Hall modifie aussi docs/README.md et WORKER_NOTIFIER.md. Reprendre l’indexation des deux rapports après libération de l’index. |

## Prochaine action

Le premier lot disponible concerne les rotations administratives. Depuis un `dev` actualisé, vérifier que les PR ouvertes laissent libres le [contrôleur](../app/src/Controller/AdminWeeklyRotationController.php) et ses tests. Relever les vues et réponses des trois routes GET/POST, vérifier que les deux conditions sont complémentaires pour chacune, puis simplifier le choix liste/formulaire. Conserver CSRF, redirections, univers et réponses aux erreurs.

La recette cible [AdminDedicatedPagesTest.php](../app/tests/Controller/AdminDedicatedPagesTest.php) via `make test-php PHP_TEST_PATH=tests/Controller/AdminDedicatedPagesTest.php` sur une base de test jetable dédiée, puis [admin-rotations-refonte.spec.mjs](../app/tests/browser/admin-rotations-refonte.spec.mjs) via `make test-browser BROWSER_ARGS=admin-rotations-refonte.spec.mjs`. Si les fichiers sont occupés, examiner la préparation des bannières Bourse selon le rapport.

## À chaque « continue »

1. Relire [AGENTS.md](../AGENTS.md), le rapport et ce suivi. Utiliser le skill ponytail. Vérifier branche, commit, modifications locales, dev distant et état réel des PR, y compris leurs fichiers. Retrouver les deux documents sur la branche documentaire si sa PR est encore ouverte.
2. Reprendre le premier lot disponible sur une branche dédiée depuis le dernier dev. Passer au suivant si une décision manque ou si une PR ouverte touche aux mêmes fichiers. Conserver les preuves déjà acquises.
3. Pour le combat, attendre le Hall, ouvrir un lot séparé et commencer par la mesure avec peu et beaucoup de flottes. Obtenir l’accord du propriétaire avant tout changement de règle, schéma, données persistées, format historique, verrou ou contrat de worker. Utiliser uniquement des données synthétiques isolées pour les essais.
4. Vérifier depuis les entrées réelles. Pour un gain de performance, comparer avant/après à conditions identiques. Ouvrir une PR en brouillon vers dev et laisser la décision de fusion au propriétaire.
5. À chaque arrêt, y compris en cours de lot, compléter le rapport puis actualiser ici la date, la branche, la révision, la PR, le travail terminé, les vérifications acquises, le blocage éventuel et la prochaine action avec son critère de clôture. Si la PR documentaire est encore ouverte, y conserver un point de reprise unique.
