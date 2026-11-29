# Reprendre la refactorisation

Base du premier lot de la revue ponytail : `origin/dev` à `eb9a8794` (fusion de la #230). Le [rapport d’audit](AUDIT_REFACTORISATION.md) conserve les preuves, les mesures et les critères de recette de chaque lot.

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
| Hall | [PR #202](https://github.com/c41m07/genesis-reborn/pull/202), tête `67929aa2` | Fusionnée dans dev à `48eb3749`. Liens vers les deux rapports ajoutés dans l’index. |
| Arrivées pendant un combat | [PR #220](https://github.com/c41m07/genesis-reborn/pull/220), branche `refactor/lecture-arrivees-combat`, base `48eb3749`, révision applicative `c240f19b` | Lot intégré à dev par la #220, CI sautée. Lecture de la première échéance, mesure sur 2 et 1 000 flottes et recette concurrente détaillées dans le rapport. |
| Profils des défenses | [PR #221](https://github.com/c41m07/genesis-reborn/pull/221), branche `refactor/lectures-profils-defenses`, base `a7e4da99`, code `bf54a625` | Recette locale réussie. Fusion vers dev avec CI sautée. Mesures à zéro, un et quatre types dans le rapport. |
| Signal du relais d’outbox | [PR #222](https://github.com/c41m07/genesis-reborn/pull/222), branche `docs/signal-relais-outbox`, base `1e03e04e`, guide `0067ed9c` | Guide aligné sur la commande. Neuf passages isolés, vérification en boucle et cinq tests d’intégration. Fusion vers dev avec CI sautée. |
| Placement du Hall | [PR #223](https://github.com/c41m07/genesis-reborn/pull/223), branche `refactor/condition-placement-hall`, base `016d7e39`, révision `2020bdfc` | Condition Twig simplifiée et refus d’un formulaire devenu obsolète vérifié au POST. Recette Playwright avant/après et tests d’intégration dans le rapport. Fusion vers dev avec CI sautée. |
| Relivraison des arrivées de combat | [PR #224](https://github.com/c41m07/genesis-reborn/pull/224), branche `docs/relivraison-arrivees-combat`, base `edc96597`, rapport `7030c234` | Recette AMQP réalisée. Reprise automatique sur un consommateur sain, épuisement des cinq tentatives sur le même consommateur après erreur et report du round reproduits. Lot documentaire vers dev, CI sautée. |
| Origine de l’erreur de l’arrivée | [PR #225](https://github.com/c41m07/genesis-reborn/pull/225), branche `docs/origine-erreur-arrivees`, base `fe3dc7fd`, rapport `2d221789` | Première erreur identifiée sur les deux schémas. Huit témoins sur migrations et 109 assertions. Rapport et guide intégrés sur dev avec CI sautée. |
| Reprise du worker | [PR #226](https://github.com/c41m07/genesis-reborn/pull/226), branche `fix/reprise-transaction-worker`, base `d2dbe6c6`, correctif `36bc650e` | Fusionné à `831bd578`. La première relivraison sur le même processus termine le combat dans les deux répétitions. [Résultats et limites](AUDIT_REFACTORISATION.md#reprise-sur-le-même-consommateur). |
| Interblocages lors de l’attribution de boosts | [PR #227](https://github.com/c41m07/genesis-reborn/pull/227), branche `docs/concurrence-flotte-boost`, base `831bd578`, diagnostic `b3b7f2ce` | Deux interblocages reproduits en local. Quatre essais, 62 assertions. Lot documentaire vers dev avec CI sautée. [Protocole et résultats](AUDIT_REFACTORISATION.md#interblocages-entre-départ-de-flotte-et-attribution-de-boost). |
| Clôture hebdomadaire | [PR #228](https://github.com/c41m07/genesis-reborn/pull/228), branche `fix/verrous-recompense-hebdomadaire`, base `6b450275`, code `0366b88d` | Accord reçu pour les deux correctifs. Rotation intégrée à `e767ab67`, CI sautée. |
| Récompense de combat | [PR #229](https://github.com/c41m07/genesis-reborn/pull/229), branche `fix/verrous-recompense-combat`, base `e767ab67`, code `cf079ca4` | Combat, quota, renforts et clôture hebdomadaire simultanée vérifiés. [Recettes finales](AUDIT_REFACTORISATION.md#correction-de-la-récompense-du-combat-ordinaire). Livraison vers dev avec CI sautée. |
| Échéance des renforts | [PR #230](https://github.com/c41m07/genesis-reborn/pull/230), branche `fix/renfort-echeance-round`, base `432bcb11`, code `8b701f61` | Règle A validée. [Recettes avant et après](AUDIT_REFACTORISATION.md#rattrapage-à-léchéance-dun-renfort). Livraison vers dev, CI sautée. |

## Prochaine action

L’audit initial et sa décision de gameplay sont clos. Pour la nouvelle série, le propriétaire demande un lot par « continue », un push direct vers `dev` après validation locale et un avis explicite à la fin du quatrième lot.

| Lot | État | Action |
|---|---|---|
| 1. Attribution des rangs | Terminé, branche `refactor/attribution-rangs-classement`, code `5eb10b30`, base `eb9a8794` | [Mesures et recette](AUDIT_REFACTORISATION.md#revue-ponytail--lot-1-sur-4-attribution-des-rangs). |
| 2. Vérification d’installation | Terminé le 29 novembre 2026, branche `fix/verification-persistance-installation`, base `5df90331`, code `15222399`. Push direct sur `dev`, sans PR ni CI. | [Recette nominale et perte simulée](AUDIT_REFACTORISATION.md#revue-ponytail--lot-2-sur-4-persistance-de-linstallation). |
| 3. Décompte des événements | Terminé le 29 novembre 2026, branche `fix/arret-decompte-evenements`, base `8e50f351`, code `666ec6a3`. Push direct sur `dev`, sans PR ni CI. | [Mesures et recette navigateur](AUDIT_REFACTORISATION.md#revue-ponytail--lot-3-sur-4-décompte-des-événements). |
| 4. Dépendances Symfony inutilisées | Terminé le 29 novembre 2026, branche `refactor/injections-rotation-univers`, base `cc68d409`, code `0f5342d6`. Push direct sur `dev`, sans PR ni CI. | [Validation du conteneur et des parcours](AUDIT_REFACTORISATION.md#revue-ponytail--lot-4-sur-4-dépendances-symfony-inutilisées). |

**Série close le 29 novembre 2026.** Les quatre lots sont livrés sur `dev`. Aucun lot en attente ni blocage à reprendre dans cette série.

## À chaque « continue »

1. Relire [AGENTS.md](../AGENTS.md), le rapport et ce suivi. Utiliser le skill ponytail. Vérifier branche, commit, modifications locales, dev distant et état réel des PR, y compris leurs fichiers. Retrouver les deux documents sur la branche documentaire si sa PR est encore ouverte.
2. Reprendre le premier lot disponible sur une branche dédiée depuis le dernier dev. Passer au suivant si une décision manque ou si une PR ouverte touche aux mêmes fichiers. Conserver les preuves déjà acquises.
3. Pour le combat, attendre le Hall, ouvrir un lot séparé et commencer par la mesure avec peu et beaucoup de flottes. Obtenir l’accord du propriétaire avant tout changement de règle, schéma, données persistées, format historique, verrou ou contrat de worker. Utiliser uniquement des données synthétiques isolées pour les essais.
4. Vérifier depuis les entrées réelles. Pour un gain de performance, comparer avant/après à conditions identiques. Consigne du propriétaire du 29 novembre pour ce chantier : après réussite des contrôles locaux pertinents, fusionner chaque lot indépendant dans dev en sautant la CI. Consigner les contrôles locaux et la révision intégrée. Cette autorisation concerne dev uniquement.
5. À chaque arrêt, y compris en cours de lot, compléter le rapport puis actualiser ici la date, la branche, la révision, la PR, le travail terminé, les vérifications acquises, le blocage éventuel et la prochaine action avec son critère de clôture. Si la PR documentaire est encore ouverte, y conserver un point de reprise unique.
