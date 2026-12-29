# Documentation Genesis Reborn

Pour installer le projet ou lancer les tests, partir du [README du dépôt](../README.md).
La [feuille de route](FEUILLE_DE_ROUTE.md) indique ce qui reste à vérifier.
Les [archives](archives/README.md) conservent les anciennes mesures et les pilotes clos, pas les consignes d’exploitation.

[Jeu](#jeu-et-événements) · [Économie](#économie-et-progression) · [Administration](#administration-et-comptes) · [Exploitation](#développement-et-exploitation) · [Interface](#interface-et-recette) · [Sources](#sources-et-conservation)

## Jeu et événements

| Besoin | Référence |
| --- | --- |
| Comprendre les règles actuelles | [Règles du jeu](REGLES.md) |
| Retrouver un arbitrage produit | [Décisions produit](DECISIONS.md) |
| Comprendre la détection des sondes et les essais Alpha | [Espionnage](REGLES.md#espionnage) |
| Choisir une destination, déplacer une base et reprendre un stationnement | [Destinations et Stationnement](DESTINATIONS_STATIONNEMENT.md) |
| Comprendre les arrivées étrangères et leur visibilité | [Flottes entrantes](FLOTTES_ENTRANTES.md) |
| Simuler dix combats, préparer les compositions et utiliser la recherche avancée | [Cadrage des outils stratégiques](CADRAGE_OUTILS_STRATEGIQUES.md) |
| Relier deux galaxies | [Navigation et conditions](NAVIGATION_INTERGALACTIQUE.md) |
| Utiliser les crédits, le dépôt et les offres entre joueurs | [Bourse de ressources](BOURSE_DE_RESSOURCES.md) |
| Suivre les campagnes pirates et leurs récompenses | [Dossier, progression et titres](CAMPAGNE_PIRATE_PILOTE_LOCAL.md) |
| Programmer une chasse à Voraclys, engager une flotte et reconstruire la colonie | [Voraclys](VORACLYS.md) |
| Préparer l’événement coopératif Défense de Northpol | [Contrat et état du chantier](DEFENSE_NORTHPOL.md) |
| Préparer les cadeaux de décembre | [Calendrier de l’Avent](CALENDRIER_AVENT.md) |
| Utiliser les guildes, les relations personnelles, les traités et les projets collectifs | [Guide guildes et alliances](GUIDE_GUILDES_ALLIANCES.md) |
| Chiffrer les installations du Hall pour une guilde de 14 joueurs | [Barème Alpha validé](GUIDE_GUILDES_ALLIANCES.md#barème-alpha-validé-pour-14-joueurs) |
| Essayer les opérations avancées du Hall sans adopter un barème de production | [Recette du Hall](GUIDE_GUILDES_ALLIANCES.md#activer-les-opérations-sur-une-instance-de-recette) |
| Retrouver la revue, la fusion et les validations du chantier guildes | [Suivi guildes et alliances](GESTION_GUILDES_ALLIANCES.md) |
| Consulter les profils et personnaliser une guilde | [Profils et présentations](PROFILS_JOUEURS_GUILDES.md) |
| Utiliser Ctrl + Entrée et Markdown dans les nouveaux messages | [Messagerie et historique](MESSAGERIE_MARKDOWN.md) |
| Désigner le Centre de commandement et transmettre un MP officiel | [Procédure administrateur](MESSAGERIE_MARKDOWN.md#transmissions-du-centre-de-commandement) |

## Économie et progression

| Besoin | Référence |
| --- | --- |
| Comprendre le coût actuel d’une fiche | [Recettes RP](CATALOGUE_COUTS_RP.md) et [catalogue source](../app/config/game/) |
| Comprendre les déblocages par rang | [Déblocages initiaux](DEBLOCAGES.md) |
| Déployer récolteurs et satellites, comprendre leurs places et pertes | [Unités économiques](UNITES_ECONOMIQUES.md) |
| Comparer les durées, taxes électriques et carburants par classe | [Grilles et mesures du 15 novembre](DUREES_CARBURANT.md) |
| Comprendre la taxe électrique | [Étude par opération et par lot](ETUDE_COUT_ELECTRIQUE.md) |
| Consulter les profils de combat, production et vitesse | [Équilibrage](EQUILIBRAGE.md) |
| Rejouer la première colonisation à plusieurs cadences de connexion | [Simulation de colonisation](EQUILIBRAGE.md#première-colonisation--19-novembre-2026) |
| Suivre l’évolution de progression, carburant et unités économiques | [Lots, vérifications et activation](PROGRESSION_CARBURANT_UNITES.md) |
| Retrouver la grille avant les recettes RP | [Grille historique](COUTS.md) et [instantané utilisé par les tests](SAUVEGARDE_CATALOGUE_COUTS_AVANT_RP.md) |

## Administration et comptes

| Besoin | Référence |
| --- | --- |
| Utiliser le tableau de bord, les graphiques et les sauvegardes | [Tableau de bord](EDITEURS_ADMIN.md#tableau-de-bord) et [relais de sauvegarde](SAUVEGARDES.md#demandes-du-tableau-de-bord) |
| Éditer les titres, bannières, guides, missions et récompenses ou gérer un empire | [Éditeurs du panneau admin](EDITEURS_ADMIN.md) |
| Suivre la fiabilité, les devis et l’historique du catalogue admin | [Catalogue administratif](ADMIN_CATALOGUE_FIABILITE.md) |
| Suivre le diagnostic complémentaire des relais admin | [Exploitation administrative](ADMIN_EXPLOITATION_DIAGNOSTIC.md) |
| Consulter les guildes depuis l’administration | [Consultation des guildes](ADMIN_GUILDES_CONSULTATION.md) |
| Vérifier les accès et les données de compte | [Permissions](ADMIN_PERMISSIONS.md) et [diagnostic des comptes](ADMIN_SUPPORT_COMPTES.md) |
| Diagnostiquer un courriel manquant | [Courriels](DIAGNOSTIC_EMAILS.md), [activation versionnée](ADMIN_ACTIVATION_GENERATION.md) et [pilote isolé](FICHE_PILOTE_ACTIVATION_LOCALE.md) |
| Préparer les textes d’inscription | [Brouillons juridiques et activation](BROUILLONS_JURIDIQUES.md) |
| Interpréter les mesures de l’Observatoire | [Dépenses](OBSERVATOIRE_DEPENSES.md) et [performance](OBSERVATOIRE_PERFORMANCE.md) |
| Préparer la refonte de la console et ses récompenses | [Cadrage de l’administration, brouillon](REFONTE_ADMINISTRATION.md) |
| Rejouer les opérations de la console | [Recette intégrée](ADMIN_RECETTE_INTEGREE.md) et [recherche au clavier](ADMIN_ACCESSIBILITE_RECHERCHE.md) |

## Résilience du jeu

[Diagnostic, reprise et mesures du 29 décembre](RESILIENCE.md) · [Exploitation](EXPLOITATION.md) · [Workers](WORKER_NOTIFIER.md)

## Développement et exploitation

| Besoin | Référence |
| --- | --- |
| Comprendre les dossiers, .env, comptes, wiki et interfaces | [Architecture](ARCHITECTURE.md) |
| Installer et livrer sur le serveur | [Déploiement](DEPLOIEMENT.md) |
| Sauvegarder, contrôler et restaurer | [Sauvegardes](SAUVEGARDES.md) |
| Diagnostiquer processus, outbox, alertes et mesures | [Exploitation](EXPLOITATION.md) |
| Comprendre le worker, le notifier et les garanties de livraison | [Worker et notifier](WORKER_NOTIFIER.md) |
| Mesurer le coût SQL des pages et la charge HTTP simultanée | [Mesures, protections et pistes de diagnostic](LATENCE_PARCOURS_JOUEURS.md) |
| Régler le référencement et Search Console | [SEO](REFERENCEMENT.md) |
| Suivre le nettoyage progressif et reprendre le chantier | [Rework V1](REWORK_V1.md) |
| Préparer un lot et sa livraison | [Consignes du dépôt](../AGENTS.md), [carnet de reprise](NAPKIN.md) et [suivi Alpha](audits/SUIVI_ALPHA.md) |
| Compiler et comparer le moteur natif | [Guide du moteur](../app/native/README.md) |

## Interface et recette

| Besoin | Référence |
| --- | --- |
| Modifier l’interface | [Guide UI](ui-ux/GUIDE_INTERFACE.md) |
| Planifier la migration CSS écran par écran | [Plan Bootstrap par lots](ui-ux/PLAN_BOOTSTRAP.md) |
| Consulter les huit lots de navigation intégrés et leur recette finale | [Navigation et lots](NAVIGATION_PAGES_DEDIEES.md) |
| Retrouver toutes les routes, gabarits, interactions et variantes à examiner | [Inventaire des interfaces](INVENTAIRE_INTERFACES.md) |
| Choisir les propositions Figcraft et suivre la nouvelle refonte visuelle | [Refonte visuelle des interfaces](REFONTE_VISUELLE_INTERFACES.md) |
| Suivre les évolutions des interfaces et flottes | [Lots et décisions ouvertes](EVOLUTIONS_INTERFACES_FLOTTES.md) |
| Consulter le lot parcours UI/UX et ses validations locales | [Suivi des parcours](PARCOURS_UI_UX.md) |
| Rejouer les évolutions A à K | [Recette manuelle](RECETTE_EVOLUTIONS_INTERFACES.md) |
| Comparer les maquettes de la console à la recette | [Mise en œuvre Admin](ui-ux/MISE_EN_OEUVRE_MAQUETTES_ADMIN.md) |
| Recréer une illustration | [Prompts](ILLUSTRATIONS.md) |
| Retrouver les essais de fidélité | [Catalogue](ui-ux/FIDELITE_CATALOGUES.md), [états joueur](ui-ux/FIDELITE_JOUEUR_ETATS.md), [cœur du jeu](ui-ux/SUIVI_FIDELITE_MAQUETTES_COEUR.md) |
| Retrouver les maquettes de référence | [Audit](ui-ux/MAQUETTES_AUDIT_RECETTE.md), [joueur](ui-ux/MAQUETTES_JOUEUR_RECETTE.md), [public](ui-ux/RECETTE_MAQUETTES_04_PUBLIC.md), [social](ui-ux/RECETTE_MAQUETTES_SOCIAL.md) |
| Connaître le périmètre des audits | [Joueur](ui-ux/COUVERTURE_AUDIT_JOUEUR.md) et [UI/UX](ui-ux/COUVERTURE_AUDIT_UI_UX.md) |

## Sources et conservation

- Les [chapitres du wiki](wiki.json), les [règles](REGLES.md), les [décisions](DECISIONS.md) et le [guide des éditeurs](EDITEURS_ADMIN.md) sont copiés dans l’[image de production](../docker/prod/Dockerfile). Conserver leurs chemins et synchroniser le contenu concerné avec le code.
- Le [catalogue CSV](CATALOGUE_LABELS.csv) regroupe les libellés, descriptions et utilités. Les [textes d’origine](specifications/) et les [PDF](technic/) sont conservés à titre de référence.
- Nommer les guides en français, en majuscules sans accents, avec des traits de soulignement. Garder un nom stable pour les guides actifs. Lors d’un regroupement, vérifier les lecteurs applicatifs, tests et liens avant de déplacer le document ; reporter les anciennes références utiles dans [l’index des archives](archives/README.md).
