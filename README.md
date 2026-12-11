# Genesis Reborn

Les [156 profils de prérequis](docs/DEBLOCAGES.md) utilisent une grille commune
par rang, avec requalification explicite des accès existants. Pour les producteurs de métal, de nano, d’hydrogène et d’électricité,
l’Intermédiaire exige le bâtiment Basique 25. Le Supérieur exige Basique 50 et
Intermédiaire 25. Aux deux rangs avancés, la recherche industrielle du rang visé
doit atteindre 5 pour le métal, le nano et la centrale. La raffinerie exige
le niveau 3 dans chacun des trois rangs, dès le Basique. Le premier laboratoire Basique coûte 4 800 métal et 2 600 nano pour 30 min de construction à vitesse standard. Le laboratoire utilise la recherche du rang précédent et demande les deux rangs précédents
au niveau 10 pour son Supérieur ; les accès déjà acquis sont conservés. Le Piège à
antimatière se débloque avec le producteur d’hydrogène niveau 5 et la recherche
industrielle au niveau 5, tous deux du rang visé. Les [durées et
consommations de carburant](docs/DUREES_CARBURANT.md) sont révisées par famille,
avec conservation des commandes payées et des coefficients des missions lancées. Les missions ordinaires
sans port de retour atteignable restent [en attente de repli](docs/REGLES.md#port-dorigine-ou-de-retour-perdu)
sans consommer le fret ni les stocks des colonies. Une flotte qui termine un
stationnement génère un [rapport privé dans Économie](docs/REGLES.md#stationnement-sur-une-autre-colonie--14-novembre-2026),
avec sa composition et le fret livré ou perdu.
Les [unités économiques](docs/UNITES_ECONOMIQUES.md) ajoutent des récolteurs mobiles
et des satellites fixes, avec places par rang, réservations et production locale.
Chaque famille possède trois noms et trois illustrations propres aux rangs, selon la
[direction artistique du catalogue](docs/ILLUSTRATIONS.md).
Les cartes affichent leur production par unité active sur la colonie consultée,
avec les modificateurs locaux et la pause des vacances.
Leur livraison pendant un combat rejoint les renforts locaux avec toute la flotte.
Le [suivi de mission](docs/PROGRESSION_CARBURANT_UNITES.md) distingue les lots
préparés, leur intégration, leur activation et les décisions encore ouvertes.

Les cadres de gain des bâtiments et recherches comparent uniquement le niveau
proposé au précédent, sans cumuler les niveaux déjà en file. Les fiches reprennent
les mêmes noms d’effets et distinguent leurs plafonds cumulés. Au chantier et dans
les défenses, la fiche d’une unité armée détaille aussi son attaque moyenne par round.

Les [recettes RP du catalogue](docs/CATALOGUE_COUTS_RP.md) répartissent les matériaux selon la fonction de la fiche, en conservant le budget pondéré. La [sauvegarde des prix précédents](docs/SAUVEGARDE_CATALOGUE_COUTS_AVANT_RP.md) permet un retour ciblé. La taxe électrique conserve sa règle. Les recherches avancées exigent le niveau 5 du rang précédent de leur famille. Le prix d’entrée d’un rang de recherche reprend la valeur du seul niveau requis du rang précédent, avec une recette adaptée à son rôle. Après les cinq premiers niveaux, prix et durées suivent le profil de la famille. La production industrielle, la capacité des dépôts et les contributions du laboratoire, du chantier et du bunker se composent séparément par rang. [Formules et périmètre](docs/REGLES.md#progression-économique-par-rang).
La recherche Protocoles de colonisation passe à 8 h de base, avant bonus et multiplicateurs.
La [simulation de première colonisation](docs/EQUILIBRAGE.md#première-colonisation-19-novembre-2026)
se rejoue avec `make -s console CMD=app:balance:simulate-colonization`.
Les points pondèrent les matériaux aux prix courants, hors électricité. Voir les [règles du classement et des protections](docs/REGLES.md#classements-quotidiens).

Comparer les durées, la taxe électrique et les trajets sans écrire en base :
`make -s console CMD="app:balance:compare-operations"`. La sortie JSON couvre les
156 profils et des scénarios de trajet ; les hypothèses et limites sont dans
la [méthode de mesure](docs/DUREES_CARBURANT.md#mesure-reproductible-et-limites).

Comparer les parcours financés et le candidat de prix sans données de jeu :
`make -s console CMD="app:balance:compare-economy --section=all"`.
Le [rapport économique et militaire](docs/SIMULATIONS_PROGRESSION_ECONOMIE.md)
présente les 54 parcours, les combats et leurs limites avant le choix de la nouvelle
grille. B50/50 et I40/40/20 restent des alternatives d’étude en mémoire.
L’option `--candidate-tier=basic` ou `--candidate-tier=intermediate` isole un rang ;
le [comparatif par rang](docs/SIMULATIONS_COUTS_PAR_RANG.md) présente les quatre variantes.
`--candidate-profile=../docs/PROFIL_COUTS_PROPOSE.json` charge les pourcentages
explicites d’une étude ; la [nouvelle grille proposée](docs/SIMULATIONS_GRILLE_PROPOSEE.md)
compare aussi le Basique 40/60 au 50/50 avec les mêmes Intermédiaire et Supérieur.

Genesis Reborn est un jeu de stratégie spatiale multijoueur par navigateur. Chaque joueur développe ses colonies, organise sa production et ses recherches, explore la galaxie et conduit des opérations de flotte dans des univers indépendants. L’Alpha sert aussi à observer la progression et les retours des joueurs avant de futures décisions d’équilibrage.

L’orientation confirmée est une stratégie au rythme modéré ; les durées de progression restent des objectifs à mesurer pendant l’Alpha.

La [revue de l’interface Horizon](docs/REFONTE_VISUELLE_INTERFACES.md) décrit les parcours joueur et admin, les panoramas et le partage volontaire des rapports par lien.

## Installer le jeu sur mobile

Ouvrez le jeu en HTTPS. Dans Chrome sur Android, choisissez l’installation dans le menu ⋮. Dans Safari sur iPhone, touchez **Partager**, **Sur l’écran d’accueil**, puis **Ajouter**, avec **Ouvrir comme app web** activé si cette option est proposée. L’icône Genesis Reborn lance le jeu dans sa propre fenêtre. Jouer nécessite une connexion Internet.

## Voraclys dans Galaxie

L’assistant d’événements permet de programmer une observation ou une chasse. La vue générale signale les passages dans les systèmes de vos colonies et la poursuite dans les alertes urgentes. Un cocon est visible sur la carte et autour de sa planète. Dans les nouvelles chasses, la ponte absorbe les stocks d’électricité et d’hydrogène. Pour le Parasite violet, il permet de régler séparément le prélèvement horaire de chaque réserve. Il décrit chaque morsure dès sa sélection et permet de comparer les cinq effets. Il propose un calibrage modifiable pour une flotte mixte de 10 000 vaisseaux T3. Les nouvelles chasses alternent Fouet de queue, Morsure des crocs violets et Souffle du Léviathan. En poursuite, tout commandant de l’univers peut intercepter Voraclys sur l’approche du système avant l’impact, avec seulement le Souffle en riposte. La page Événements ouvre les fiches illustrées et les récits de Voraclys et Northpol. La vue solaire montre Voraclys en mouvement et Northpol en orbite pendant sa défense. Sans cible, le Léviathan reste une heure par système et parcourt sa galaxie par trajets publics et invulnérables de dix minutes. Après chaque troisième morsure, s’il survit et que le créneau est encore ouvert, il reprend sa patrouille avec ses PV restants et peut poursuivre un nouvel assaillant. Depuis le repère du Léviathan dans Galaxie, les commandants choisissent leurs vaisseaux avec un avertissement sur les trois morsures et un devis de dégâts potentiels. Le port ciblé voit le Léviathan dans Flottes entrantes et les participants retrouvent leur bilan dans Rapports → Combat. [Observer Voraclys et suivre la chasse](docs/VORACLYS.md).

L’administration peut ajuster les réglages d’une apparition déjà publiée avant tout engagement, ou préparer des réglages pour sa prochaine patrouille sans toucher au siège en cours.

## État du projet

Les quatre rubriques de la console reprennent les repères du tableau de bord jusque dans les fiches et les éditeurs. Le [tableau de bord d’administration](docs/EDITEURS_ADMIN.md#tableau-de-bord) réunit les actions de création, la recherche de joueurs, les catalogues par univers et le suivi graphique des interventions. L’écran Sauvegardes permet de demander une archive MariaDB lorsque le [relais de l’hôte](docs/SAUVEGARDES.md#demandes-du-tableau-de-bord) est actif.

- Administration : **Univers → Gérer → Ajouter une galaxie** permet de [préparer un aperçu sans modifier la carte existante](docs/FEUILLE_DE_ROUTE.md#extension-galactique--aperçu-admin--4-décembre-2026). L’administrateur peut confirmer l’ouverture en production si la navigation intergalactique est activée dans les règles de cet univers.

- Les [règles de protection et de riposte](docs/REGLES.md#protection-après-pertes-et-riposte) s’appliquent aux combats entre joueurs. Le centre de rapports permet de marquer la sélection comme lue et présente les détections de sondes. Le simulateur permet de charger une colonie en défense et d’inverser les camps hors scénario pirate. La colonie et le rapport suivent leur rôle, avec l’attaquant toujours à gauche et le défenseur à droite sur ordinateur.
- À la Bourse, composez le convoi par rang comme dans Flottes, choisissez la mission et vérifiez la destination avant de confirmer le devis. Le récapitulatif actualise le fret, la soute et le carburant. Les quatre catalogues mémorisent le rang consulté de chaque carte dans le navigateur. Analyse tactique présente les trois effets de son niveau sur chaque rang.

- Administration : [fiabilité du catalogue](docs/ADMIN_CATALOGUE_FIABILITE.md), avec source des valeurs, motif, confirmation, rejet des formulaires périmés, journal avant/après et comparaison de devis sans publication.

- Administration : la liste filtre les adresses confirmées ou en attente et la fiche joueur distingue confirmation, suspension et échéances des liens de compte, sans exposer de secret ni prétendre mesurer la réception des emails. [Diagnostic et limites](docs/ADMIN_SUPPORT_COMPTES.md).
- Administration : [diagnostic des relais](docs/ADMIN_EXPLOITATION_DIAGNOSTIC.md) en lecture seule, échéances par nature et limites des indicateurs explicites.
- Le Hall installé peut recevoir 1 % de la production nette de matériaux de chaque membre. Le partage personnel est activé par défaut. [Partage de production](docs/GUIDE_GUILDES_ALLIANCES.md#partage-de-production).
- Les détails du catalogue et les récapitulatifs de mission indiquent les points au prix catalogue du rang.
- Hall de guilde : le [Centre de commandement](docs/GUIDE_GUILDES_ALLIANCES.md#sorties-du-centre-de-commandement) coordonne les flottes autorisées par leurs propriétaires pendant une guerre active. Le parcours n’est proposé que dans un univers où le Hall est accessible et après construction du Centre.

- Administration : [consultation des guildes actives](docs/ADMIN_GUILDES_CONSULTATION.md), membres/direction, diplomatie et projets lancés, en lecture seule et par univers.


- Déblocages initiaux des bâtiments. Le chantier exige ses producteurs de métal et de nano au niveau 2 du même rang et les chantiers précédents au niveau 20. Le bunker demande ces producteurs au niveau 1 et les bunkers précédents au niveau 8. Les laboratoires avancés exigent les laboratoires des rangs précédents au niveau 10. L’hydrogène demande la recherche industrielle du rang au niveau 3, et l’antimatière au niveau 5. [Grille complète des déblocages](docs/DEBLOCAGES.md#bâtiments--13)

- Messagerie : panneaux de contacts et de conversation conservés, bulles reçues bleues et envoyées dorées, zone de rédaction en bas de la conversation sur ordinateur et mobile. La recherche reste sur sa page dédiée, avec retour vers la conversation sélectionnée. Ctrl + Entrée envoie dans les canaux privé, guilde et Global ; Entrée conserve les sauts de ligne. Les icônes Gras, Italique, Liste, Citation, Code et Lien mettent en forme le texte sélectionné. Une image PNG, JPEG ou WebP peut être jointe ou collée dans le champ, avec ou sans texte. Markdown sécurisé pour les nouveaux messages seulement, historique conservé en texte ; soumissions répétées protégées côté serveur. CommonMark est une dépendance Composer. [Guide et migration préparée](docs/MESSAGERIE_MARKDOWN.md).

- Profils et guildes : profils de joueurs consultables uniquement par les membres du même univers, avec pseudo, guilde/tag et scores/rangs quotidiens déjà publics ; liens depuis classement, messagerie et membres de guilde. Pages de guildes avec description, logo et bannière, modifiables uniquement par le commandant. Voir [le guide et la préparation de migration](docs/PROFILS_JOUEURS_GUILDES.md). GD (JPEG/PNG/WebP) est intégré aux images Docker ; les médias privés utilisent le volume de production `guild_media`, distinct de la sauvegarde SQL.
- Combats réels : le worker mémorise l’état après un round validé et reprend au suivant, avec les renforts éligibles. Un renfort prévu exactement à l’échéance rejoint ce round même si le serveur traite son arrivée en retard. Les grands combats résolvent les tirs individuellement, mais conservent les compteurs du rapport par flotte, type et rang, plutôt qu’un objet par tir. Les rapports historiques restent lisibles. [Cadence et règles des combats](docs/REGLES.md#combat).
- Outils stratégiques : simulateur de dix combats reproductibles pour une même configuration, avec estimation des victoires de l’attaquant, décompte de toutes les issues et bilans par camp/unité/rang (engagés, pertes rouges négatives, survivants), avec rounds et structures en détails repliables, sans pertes moyennes ni garantie de probabilité réelle ; 20 compositions personnelles par empire/univers, présentées en lignes, avec les trois rangs réunis par vaisseau sur mobile et une revue des disponibilités avant chargement ; recherche avancée paginée dans les messages et rapports. Voir [le suivi et les limites](docs/CADRAGE_OUTILS_STRATEGIQUES.md). Les gros scénarios restent en 1 contre 1 et s’exécutent sur un consommateur séparé. Les dix essais restent privés et accessibles par leur lien jusqu’à 24 heures, ou jusqu’au lancement d’un nouveau calcul différé. La limite s’applique à chaque flotte ; les défenses sont comptées séparément.

- **Mon compte** regroupe les identifiants et les préférences sur deux pages dédiées. Les joueurs qui possèdent des titres ou une bannière peuvent prévisualiser leur sélection avant de l’enregistrer dans leur profil.
- **Premiers pas** : aide sur les fiches ciblées et panneau non modal accessible par la flèche du bord droit sur les écrans de jeu, tant que le guide est actif et inachevé dans l’empire. Chaque geste pointe sur le vrai bouton dans une carte ou un bloc complet du jeu. « Voir en grand » agrandit cette carte dans le panneau, sans bloquer le reste du jeu. La flèche ouvre le panneau et charge les illustrations. Une légende indique ce qui valide l’étape. Le guide complet reste accessible depuis Préférences. Le parcours va de la mine à la première nouvelle colonie, sans blocage. Le Dépôt distingue la capacité du stock et sa part protégée ; une planète doit réellement être acquise pour terminer la colonisation. Le pilote rembourse sur demande 25 % des coûts payés (plafonnés) de deux commandes basiques de niveau 1 lancées depuis le guide ; il remplace également une sonde basique réellement perdue lors d’un vrai espionnage guidé sur PNJ, détecté ou non. L’exercice préalable reste distinct de la campagne pirate et utilise uniquement des unités fictives. À l’ouverture d’une page de jeu, seule la flèche apparaît. Vous pouvez désactiver le guide et le réactiver dans **Préférences**. Sur le guide complet : quatre cartes sur ordinateur, deux sur tablette et une sur mobile ; les remboursements disponibles restent à retirer quand vous le choisissez. Un remboursement refusé faute de place conserve la colonie bénéficiaire pour réessayer. L’espionnage guidé ne propose qu’une sonde basique et les mondes PNJ découverts compatibles ; l’espionnage ordinaire reste disponible dans Flottes.
- **Calendrier de l’Avent** : programmation par univers dans l’administration. Le bouton de Noël apparaît en haut du jeu pendant la période choisie. Les portes du 1er au 24 décembre sont rattrapables jusqu’à la fermeture et les nouveaux cadeaux de ressources ou de vaisseaux rejoignent l’inventaire en boîtes à ouvrir jusqu’au 31 décembre, heure de Paris. [Règles et pilote local](docs/CALENDRIER_AVENT.md). La page d’administration indique l’état et l’heure réelle du relevé d’ouverture ; elle rappelle la reprise manuelle seulement si l’édition reste ouverte.
- **Bourse de ressources** : une station au centre de chaque galaxie, avec ses propres réserves, cours, offres et dépôts. Les crédits sont communs à l’empire. Les convois protégés prennent 30 minutes par trajet local, plus le temps de traversée pour une autre galaxie. Le tableau des cours indique la tendance sur 24 h. Pour chaque ressource, un graphique sur 7 ou 30 jours compare l’indice de la station au prix moyen payé entre joueurs. Le marché des joueurs propose des offres à prix libre sur les marchandises déposées en station. Le vendeur paie la taxe de l’univers (2 % par défaut) sur la valeur totale à la publication et reçoit le prix intégral de chaque unité vendue. Les crédits figurent au classement de l’univers ; disponible uniquement après ouverture par un administrateur. Le repère au centre de chaque galaxie ouvre sa Bourse. Les trajets privés apparaissent dans Flottes en vol et sur la carte Galaxie. Pour une station distante, la vue globale trace le trajet de la colonie à sa porte, puis de porte à porte. Au retour, le surplus qui dépasse la capacité de stockage rejoint les boîtes de ressources du joueur. [Règles et exploitation](docs/BOURSE_DE_RESSOURCES.md).
- **Hauts faits** : la coupe près du Wiki indique les nouveaux titres. Huit catégories proposent quatre paliers chacune. Le titre spécial AlphaTesteur récompense les participants de l’univers AlphaTest. Les titres se portent depuis le profil. [Objectifs et seuils](docs/REGLES.md#hauts-faits-de-commandant).
- **Campagne pirate** : dossier privé sous Flottes dans le menu (lien de transition dans Événements), avec trois campagnes successives de vingt missions en cinq chapitres chacune. En T1, les pirates sont de rang basique. En T2, chaque mission ajoute aux vaisseaux intermédiaires les 524 basiques de la finale T1. En T3, chaque mission ajoute aux vaisseaux supérieurs ces 524 basiques et les 524 intermédiaires de la finale T2. Le choix de l’escorte reprend le tableau de Flottes : stocks et trois rangs côte à côte, Max dans la limite disponible. Après la reconnaissance, la mention « Efficace contre » indique sous chaque modèle disponible les pirates révélés contre lesquels il a un bonus. Seuls les vaisseaux admissibles de la colonie active peuvent partir. La reconnaissance utilise une sonde Basique en priorité, puis Intermédiaire, puis Supérieure selon le stock. La sonde, l’escorte et les retours suivent les trajets du jeu et apparaissent dans Flottes en vol. Le convoi protégé apparaît dans Flottes entrantes pour son bénéficiaire. Le journal de la carte Galaxie liste les mouvements privés et indique leur avancement ; la carte trace les trajets dont les deux systèmes sont connus, sinon elle ne marque que le système connu. Flottes affiche la composition des escortes et le fret réel des convois. Chaque finale débloque un titre de profil. La victoire ouvre la campagne suivante dans le même dossier. La station pirate apparaît dans la vue du système connu après remise du rapport. Chaque victoire ouvre la mission suivante sans attendre le convoi. Les reconnaissances, combats et trajets du convoi figurent dans Rapports. À l’arrivée, une boîte de ressources contenant toute la cargaison rejoint l’inventaire. Le joueur choisit la colonie au moment de l’ouvrir. Le repli des survivants rend les unités et la réserve attestées. La campagne est activée par défaut par univers ; l’Administration peut la suspendre sans interrompre les opérations déjà engagées. [Fonctionnement et exploitation](docs/CAMPAGNE_PIRATE_PILOTE_LOCAL.md). Le rapport d’espionnage reçu dans le dossier peut verrouiller le camp pirate dans le simulateur, avec les vaisseaux et les règles figés pour la rencontre.
- **Mes colonies** affiche sur chaque carte les points des bâtiments achevés de la planète, calculés aux prix de son univers et visibles par son propriétaire.
- **Flotte de l’empire** réunit les effectifs de toutes vos colonies et missions par famille et par rang, y compris les cargos de la Bourse et les escortes pirates. Dans Planètes, ouvrez l’onglet « Flotte de l’empire » à côté de « Suivi des colonies ». Le tableau partage ses catégories et son tri avec la préparation de mission et le choix de l’escorte pirate.
- Parcours : Flottes ouvre les missions de toutes vos colonies dans l’univers actif, avec pages distinctes pour préparer une mission, consulter les demandes d’orbite, gérer les réserves et stationnements, puis enregistrer ou charger des compositions. La préparation garde Composition → Destination → Confirmation et un résumé de trois missions de la colonie de départ. Le récapitulatif affiche la capacité de fret de la composition dès le choix des vaisseaux, puis le total disponible pour les ressources une fois le trajet estimé. Il suit le défilement sous la barre de ressources et affiche automatiquement la durée et l’arrivée estimée dans le fuseau du joueur dès le choix du trajet. Sa composition regroupe les vaisseaux par type, avec les trois rangs côte à côte, leur stock et un raccourci vers le maximum disponible dans la limite restante. Les stationnements en attente restent ceux de tout l’empire. Charger une composition sur une autre colonie sélectionne cette colonie sans envoyer de flotte. L’Inventaire sépare Boosts, Boîtes de ressources et Récompenses en attente sur des pages dédiées : stock et opération à accélérer rapprochés, boîtes en lignes avec leur destination, attente chronologique et capacité commune. Le menu mobile garde les compteurs et les formulaires restent utilisables sans JavaScript. Projets collectifs sépare Projets en cours, Projets disponibles et Historique : financement et minimums en lignes, fiche avec progression et don rapprochés sur grand écran, menus mobiles communs et minimums visibles avant lancement. Les formulaires restent accessibles sans JavaScript. Rapports conserve ses rubriques actuelles et ajoute la diplomatie : une demande manuelle d’orbite, d’alliance ou de paix personnelle, ou un traité de guilde, ajoute un rapport au destinataire, puis la réponse au proposant. L’acceptation automatique, l’expiration et le retrait ne sont pas des réponses. Dans une guilde, la demande va au commandant destinataire, puis la réponse va à l’auteur attesté de la demande s’il est encore membre ; les confirmations d’annulation et les retours aux rapports gardent leur contexte. Le témoin Rapports signale seulement les rapports nouveaux et accessibles de l’empire actif ; une fiche effectivement ouverte est marquée lue, ou manuellement sans JavaScript. L’archivage, le retour d’un transport et le Journal de bord ne créent pas de nouveaux rapports. [Suivi de navigation](docs/NAVIGATION_PAGES_DEDIEES.md).
- Les rapports d’espionnage indiquent le nom du propriétaire observé et leurs coordonnées ouvrent le système sur la carte. Dans Flottes, un avertissement en tête du récapitulatif de Conquête JcE indique le délai de capture après la victoire.
- Surveillance de guilde et d’orbite. Le Relais du Hall signale en jaune les départs contre un ennemi déclaré et les renforts en défense ou en orbite entre membres et avec leurs guildes alliées. Vue générale signale les attaques détectées contre ces colonies et ouvre le trajet sur Galaxie. Pour chaque vol couvert, les deux encarts donnent les totaux de vaisseaux et de points, l’heure prévue et le temps restant. Les avis privés d’espionnage se consultent dans Rapports. [Règles de surveillance](docs/REGLES.md#surveillance-des-colonies-menacées).
- Espionnage : le rang et les recherches déterminent séparément la détection et la précision du rapport. Les stocks et la présence de forces sont toujours relevés. Les rapports discrets peuvent fournir la composition par rang ou un relevé complet. Le simulateur distingue les absences confirmées des quantités et recherches inconnues. [Règles et probabilités](docs/REGLES.md#espionnage).
- Les quinze familles de recherche à bonus progressif donnent plus de poids au rang Supérieur. Pour les armes, les trois rangs terminés successivement portent le bonus de dégâts à environ 8 %, 16 % et 25 %. [Règles de progression](docs/REGLES.md).
- Réductions locales : le laboratoire accélère les recherches lancées sur sa colonie, et le chantier accélère les vaisseaux construits sur la sienne. Les deux plafonnent à 89,5 % aux rangs 25/25/25 pour les nouvelles commandes ; une durée nominale de 10 h passe à 1 h 03 min. Les bâtiments et défenses gardent leurs règles.
- Opérations : recherches, vaisseaux et défenses paient une fois `100 × ceil(durée effective / 60)` en électricité. Soit 100 E par minute entamée sur la commande entière ; un lot est arrondi une seule fois. Les accélérations ne recalculent pas le coût ; les annulations remboursent 25 % du paiement conservé, dans la place disponible. Les reconstructions automatiques suivent aussi cette règle.
- Catalogues : quatre cartes par ligne sur ordinateur, aperçu des gains visible et détails dépliables après l’action et véritable affichage en lignes avec « Vue condensée », mémorisé sur cet appareil. Les deux interrupteurs conservent le filtrage des éléments verrouillés. Jusqu’à cinq ressources occupent une rangée ; le bouton indisponible détaille chaque manque avec son nom complet et son montant. Les quantités de vaisseaux/défenses actualisent le prix et la durée du lot depuis le devis serveur. Le bandeau des trois files, des vols et des arrivées reste sous les ressources pendant le défilement. Jusqu’à 740 px, le volet Ressources ouvre et replie aussi les files ; les vols et arrivées restent visibles. Sans JavaScript, les détails des ressources et les files restent accessibles. Chaque cellule ouvre son détail ; les annulations passent par la vérification existante. Les panneaux ouverts, rangs et saisies modifiées sont préservés pendant les actualisations. Les consommations horaires restent rouges et négatives. Les illustrations verrouillées retrouvent leurs couleurs au survol ou au focus. Un lien direct encadre l’élément ciblé pendant cinq secondes, sans animation si les mouvements sont réduits.
- Le wiki propose un accueil, une page par chapitre et une recherche globale avec extraits et liens de lecture, utilisables sans JavaScript. Le sommaire sur ordinateur, le sélecteur mobile, les formules dépliables et le retour arrière sont conservés ; les anciennes ancres ouvrent la nouvelle page avec JavaScript et repèrent le lien du chapitre dans l’accueil sans JavaScript. Les classements joueurs et guildes conservent leurs tableaux et évolutions ; les points totaux suivent immédiatement le commandant. Sur mobile, les autres catégories sont consultables dans chaque ligne et le tableau des guildes défile jusqu’à la médiane des points. Depuis leur profil, les joueurs peuvent équiper jusqu’à deux titres. Chacun apparaît sous leur pseudo dans un badge de titre (doré par défaut), au classement et sur leur profil public. La bannière de Noël équipée décore aussi leur ligne du classement. Les badges distinguent les liens personnels, la même guilde, les guildes alliées et les pactes de défense ou de non-agression. « En vacances » et « Protégé » ouvrent leur échéance. « Inactif » apparaît à partir de 14 jours d’inactivité dans l’univers lorsque le suivi des empires oubliés est activé. Les profils publics présentent leurs cinq scores et rangs en lignes.
- Colonies : tableau des cinq stocks avec capacité, remplissage, production nette signée et délai estimé avant saturation ou épuisement. Ce délai reste lisible sur une ligne, y compris sur mobile où le tableau défile horizontalement. Le tableau donne aussi accès à chaque colonie et à ses commandes en file. Les projets collectifs ont une fiche dédiée à la progression et aux dons, accessible uniquement à leur guilde dans l’univers actif. Le bandeau propose une fiche économique par ressource au survol, au clavier ou au toucher : stock, production brute, production actuelle, consommation brute, consommation actuelle, solde net et délai estimé issus du moteur de production. Les besoins de production distinguent électricité et hydrogène ; les consommations électriques affichent leurs totaux brut et actuel, avec le détail par activité de production repliable, tous rangs cumulés. La ligne « Non stocké / h » est omise. Les fiches électricité et hydrogène récapitulent les usines qui les consomment. Les besoins bruts restent visibles lorsque le stockage est plein ; le gain stocké devient nul. Les pénuries et pauses modifient uniquement les valeurs actuelles. La vue générale garde le compteur et l’accès aux colonies ; leur liste détaillée reste sur Planètes. Bases métal et nano : 10/h chacun avant multiplicateurs ; base nulle pour électricité, antimatière et hydrogène ; production suspendue en vacances.
- Navigation : les raccourcis « Explorer la galaxie » ouvrent la carte interactive ; la liste des systèmes reste accessible. Le guide technologique se trouve dans Développement et les événements restent accessibles depuis Communauté, même sans événement actif.

**L’Alpha est hébergée, selon le propriétaire.** Son URL publique, sa version exécutée et sa configuration serveur restent à confirmer. Les changements intégrés à `dev` ne sont pas déclarés déployés : consulter [l’état du déploiement](docs/DEPLOIEMENT.md).

Le code comprend :

- Comptes, connexion, profils et préférences ; suppression définitive depuis `/profil`, avec mot de passe et confirmation, effacement des identifiants et conversion des empires en empires oubliés (historiques conservés) ; bienvenue et vérification d’adresse pour les nouveaux comptes, renvoi du lien et réinitialisation du mot de passe.
  - Ces trois mails disposent d’une présentation HTML sombre adaptée aux mobiles, avec une version texte de secours. Les modèles communs et leurs contenus sont dans `app/templates/emails/` ; les liens de confirmation (24 h) et de réinitialisation (1 h, usage unique) conservent leur fonctionnement.
  - Les échecs de transport des mails de compte sont retentés trois fois au total pendant la requête. Après échec de confirmation à l’inscription, le compte est conservé et le formulaire de renvoi est proposé. Les états et alertes sont journalisés sans adresse ni jeton ; voir [le diagnostic des emails](docs/DIAGNOSTIC_EMAILS.md).
  - Session expirée après 24 h sans requête au serveur ; case « Se souvenir de moi » facultative pendant 30 jours, annulée à la déconnexion. Un cookie de mémorisation valide permet de retrouver sa connexion après expiration de la session.
  - Mots de passe masqués par défaut, avec un bouton œil pour afficher ou masquer chaque champ.
  - Accueil avec aperçus du jeu et accès au compte dans des pages dédiées partageant la même présentation ; contexte illustré sur ordinateur, formulaire direct sur mobile. Les univers conservent leurs cartes et leurs neuf règles visibles avant la création ou la reprise d’un empire, avec les limites numériques complètes. Voir [le lot L8 A](docs/REFONTE_VISUELLE_INTERFACES.md).
- Feedback : formulaire avec contexte et capture facultative à côté sur ordinateur, puis empilés sur mobile. L’aperçu agrandissable reste local au navigateur ; le fichier envoyé reste privé, accessible à son auteur et aux administrateurs. Les patchnotes gardent leur résumé et leur détail dépliable. Les documents publics conservent leur contenu, avec navigation commune et ancres pour la longue page de confidentialité.
- Vue générale : alertes de la colonie avant la bannière, points et quatre raccourcis de l’empire regroupés ; accès aux bâtiments, à la recherche et aux chantiers depuis les files, puis suivi des arrivées et des vols personnels. Le journal affiche au plus cinq événements récents et les conserve à l’écran après consultation.
- Classements joueurs : en-têtes cliquables pour les points totaux (par défaut), bâtiments, recherche, flotte, nombre de planètes et crédits disponibles ; rang et variation propres à chaque catégorie, tri global croissant ou décroissant avant pagination de 50 lignes, catégorie et sens conservés entre pages et au retour d’un signalement. Les colonnes non interactives des guildes ne portent pas de flèche de tri. Scores et guildes figés entre les relevés de minuit et de midi, heure de Paris. Les écarts comparent les deux derniers calculs : dans le tableau joueur, (+N) en vert, (−N) en rouge, (=) si inchangé, (—) sans comparaison. Le bouton « Lire le classement » déplie les explications au-dessus du tableau. Les signes et libellés accessibles complètent les couleurs. Les protections de combat restent en temps réel. Le relais existant initialise et actualise les instantanés persistés ; une lecture rattrape aussi une échéance manquée. Nouveaux joueurs et guildes apparaissent au prochain calcul.
- Équilibrage des ressources : première planète à 10 000 de chaque ressource, colonies à 5 000 hors électricité selon le rang, stockage de base à 10 000 ; productions passives M10/E0/A0/H0/N10 par heure à position 5, univers ×1. Les règles s’appliquent directement au déploiement, sans date à configurer, y compris à toute la production en attente depuis le dernier calcul enregistré. Les stocks existants et leurs surplus sont conservés. Voir [les règles et la transition](docs/REGLES.md#ressources-initiales-et-production-passive--décision-du-10-novembre-2026).
- Pour débloquer un stockage, le producteur de la ressource doit atteindre le niveau 5 au même rang. Les stockages Intermédiaire et Supérieur exigent aussi le niveau 5 de chaque rang précédent du même stockage. Les nouvelles améliorations sont plafonnées à 5 en Basique et en Intermédiaire. Le Supérieur reste illimité. Voir [la grille des déblocages](docs/DEBLOCAGES.md#bâtiments--13).
- Interface partagée : les événements occupent leur propre zone sous la barre de ressources et défilent avec la page. Carte V2 : numéro, nom et statut des planètes alignés selon l’espace disponible ; les coordonnées des systèmes restent dans les panneaux et ne sont dessinées sur la carte qu’au survol ou au focus clavier d’un résultat de recherche de système.
- Trouver une guilde : la page initiale propose au plus six guildes actives de l’univers courant, avec accès à leur présentation publique. La recherche reste disponible.
- Chantier spatial sans vaisseau débloqué : le catalogue indique comment voir les prérequis des vaisseaux verrouillés et ouvre le chantier d’assemblage de la même colonie, avec ou sans JavaScript.
- Suivi des quatre catalogues : le bandeau des trois files utilise toute la largeur et commence par la file de la page. Les raccourcis Développement restent dans le menu principal. Les deux commandes de suivi des flottes conservent leurs détails, notamment les alertes hostiles, sous le bandeau. [Repères visuels et recette](docs/ui-ux/FIDELITE_CATALOGUES.md).
- Recherche : une file commune par joueur et par univers, accessible depuis toutes ses colonies, avec un plafond de 10 à l’ajout. Bâtiments et la file partagée Vaisseaux/Défenses ont chacun le même plafond par colonie. Les commandes déjà enregistrées, même au-delà de 10, poursuivent leur déroulement normal. Chaque ajout exige un laboratoire de niveau 1 du même rang sur la colonie choisie. Le déblocage du rang est partagé dans l’univers. Coûts et durée sont fixés à la commande, à partir des ressources et des bonus de la colonie de lancement. Les recherches déjà actives en parallèle sont conservées ; les suivantes attendent leur fin avant de se succéder.
- Cartes de catalogue : les onglets affichent en rouge les niveaux et les effectifs à zéro. Chaque coût présente l’icône de la ressource et son montant. Au chantier et dans les défenses, la quantité et le bouton Max se trouvent dans l’en-tête de la carte.
- Boutons Max : lots de vaisseaux et défenses selon les ressources disponibles, sans plafond fixe de 100, avec un champ numérique sans flèches qui affiche aussi les lots de trois chiffres et plus ; sélection des vaisseaux dans les stocks et la limite de flotte de l’univers ; fret par ressource selon les stocks, les autres chargements et la soute restante après réservation du carburant. Les saisies excessives sont réduites automatiquement et revérifiées côté serveur.
- Affichage des quantités, y compris les crédits du classement : format compact dès 10 000, avec deux décimales et les suffixes k, M, Md et Bn ; valeur exacte au survol (et au focus des abréviations). Les niveaux, coordonnées, rangs, dates, durées et champs de saisie gardent leur format habituel.
- Univers, colonies et ressources ; bâtiments, recherches, rangs et files de production ; progression traitée pendant la déconnexion.
  - Dans un ancien onglet, l’actualisation en direct garde l’affichage de sa colonie sans changer la sélection utilisée par les autres écrans. Le sélecteur et les liens directs continuent de permettre un changement volontaire.
  - « Suivi des colonies » sépare les files de bâtiments, la recherche commune et le chantier spatial (vaisseaux et défenses). Dans le bandeau des catalogues, chaque file en cours affiche le temps restant de la commande à gauche et celui de la file complète à droite. La première commande affiche son état, son niveau ou sa quantité et sa fin prévue uniquement si elle est réellement en cours. La recherche commune n’est détaillée qu’une fois, sur sa colonie d’origine si elle est encore possédée.
  - À position 5 en univers ×1, les bases horaires par niveau Basique sont de 360 métal, 180 nano, 720 hydrogène, 90 antimatière et 1 080 électricité. La production et la consommation électrique des extracteurs progressent chacune selon leur propre taux composé. Pour l’électricité, ce taux vaut 0,125 % par niveau Basique, 0,0625 % en Intermédiaire et 0,03125 % en Supérieur. Le piège consomme 4 hydrogènes par antimatière produite. [Formules par rang](docs/REGLES.md#progression-économique-par-rang).
  - Le guide technologique affiche les cartes du domaine choisi (Économie, Recherche, Flotte ou Défense). Les vignettes se chargent au fil du défilement. La recherche et les filtres par rang et par état actualisent le nombre de résultats de chaque domaine. Le rang Basique est sélectionné à l’ouverture. La sélection conserve les filtres ; les prérequis réels et étapes précédentes sont consultables dans la fiche, avec les déblocages regroupés par domaine et la prochaine étape conseillée. Un objectif peut être suivi dans ce navigateur, séparément par participation et colonie. Les accès permanents et les fiches sans JavaScript restent conservés.
  - Sur mobile, les cinq stocks restent visibles sur une seule ligne à droite de « Colonie active » sous forme compacte. Un clic sur la colonie déplie les stocks exacts, débits, rendements et jauges de stockage ; un second clic les replie.
  - Typographie du jeu harmonisée entre les thèmes : petits textes des catalogues et des files agrandis, champs de saisie à 16 px sur mobile et tablette, messages à 13 px. Les grands titres et les stocks mobiles compacts conservent leurs tailles.
  - Bâtiments, recherches, vaisseaux et défenses regroupés par famille avec trois onglets de rang. Le niveau ou la quantité figure aussi dans un badge à côté du rang, la flèche verte signale une commande disponible, et la fiche détaille les prérequis. Les éléments verrouillés restent filtrables localement. Les coûts sont abrégés en k/M (valeur exacte accessible). Quatre cartes par ligne sur grand écran, avec adaptation aux écrans plus étroits ; illustrations en noir et blanc pour les rangs verrouillés, en couleur au survol et au focus. « Prérequis manquants » déplie les liens vers les rangs requis sans agrandir la carte. Illustrations cadrées en 16/9 et affichées bord à bord sans bandes ; boutons d’amélioration, de recherche et de construction alignés en bas des cartes d’une même ligne. Les quantités à construire restent propres à chaque rang (1 à 100).
- Depuis une fiche planète, un rapport de vos sondes ou un rapport privé de combat, « Attaquer » préremplit la destination dans Flottes depuis la colonie active. Sur la carte, les conditions d’attaque sont vérifiées au clic. Pour explorer un système inconnu, choisir un rang envoie une sonde depuis la colonie active. Le voyage vers une autre galaxie exige la recherche terminée et un corridor ouvert. Le nombre de sondes d’espionnage présélectionnées est réglable dans les préférences.
- Carburant des flottes. Chaque départ ordinaire prélève la totalité du carburant sur la colonie. Au débarquement des nouveaux vols, le reliquat est crédité au silo de la colonie atteinte après le fret, dans la limite de sa capacité. Un avis distingue le carburant remboursé du carburant perdu.
- Les planètes PNJ natives et les empires oubliés financent leurs bâtiments, recherches et garnisons jusqu’au rang Supérieur grâce à une production brute ×5, aux durées normales de l’univers. Dès le niveau 5, un PNJ natif peut lancer un raid par 24 h contre la colonie admissible la moins défendue de sa galaxie. Chaque joueur dispose d’une seule place de raid PNJ reçu pour tout l’univers, réservée jusqu’à 24 h après l’impact. Les vaisseaux envoyés par le PNJ doivent représenter au moins la moitié des points de flotte de la cible. Une flotte peut piller un monde natif ou oublié, ou recevoir un ordre de conquête pour le coloniser ou le détruire. [Progression et limite des attaques](docs/REGLES.md#développement-des-planètes-pnj).
- Flottes, exploration, transport, colonisation, attaque, défense, mise en orbite, stationnement sur une autre colonie et espionnage ; combats persistés, conquête de planètes PNJ et rapports privés. Les rapports présentent un résumé puis les détails : tableaux de combat en vis-à-vis par round et type d’unité (effectifs, pertes et tirs), reconstruction des défenses après le verdict, renseignements d’espionnage en cadres par catégorie et bilan des transports. Les anciens combats sans historique de rounds conservent leur bilan disponible.
- Galaxie V2 : la Vue globale ouvre la carte avec les galaxies de l’univers côte à côte. Le journal rassemble les flottes visibles de toutes les galaxies. Après l’ouverture d’une extension, chaque galaxie accessible disposant d’une planète libre hors PNJ a la même chance d’accueillir la première planète d’un joueur. Chaque porte centrale (A:0, B:0…) communique directement avec les autres galaxies de l’univers, avec une traversée de référence de 2 000 UA. Le trajet d’une flotte personnelle apparaît dans le panorama et le journal affiche « En transit » durant la traversée. Le sélecteur isole une galaxie ; dézoomer au-delà de son cadrage revient au panorama. Deux dispositions au choix, Spirale réelle et Grille de repérage, avec préférence conservée par participation. La spirale fixe les distances des nouveaux devis et replis pour tous les joueurs ; changer de vue ne change ni durée ni carburant. Les vols déjà lancés gardent leurs valeurs figées. Zoom, déplacement, pincement, cadrage global et recentrage sur une colonie sont disponibles. Les numéros apparaissent au survol ou au focus clavier de la recherche ; les systèmes inconnus portent un grand « ? » jaune sur fond noir. Les neuf secteurs des systèmes explorés représentent les positions planétaires dans le sens horaire à partir de midi. Les relations suivent les couleurs du classement, les joueurs neutres sont gris et les places libres transparentes. Le centre vert signale un Hall installé, l’anneau vert une colonie personnelle. Les mouvements de flotte sont des flèches orientées. Les filtres et le journal restent autour de la carte. Sélectionner un système ouvre sa fiche sans déplacer ni zoomer la carte (à droite sur ordinateur, volet compact sur mobile) ; le bouton « Entrer dans le système » ouvre la vue orbitale d’un système cartographié. Les orbites animées du système solaire, les textures et les globes existants sont conservés ; le globe accepte rotation par glissement et zoom. Pause et mouvement réduit sont respectés. Les permissions et renseignements non découverts restent filtrés côté serveur. Voir la [décision de géographie](docs/DECISIONS.md) et le [suivi de recette locale](docs/REFONTE_VISUELLE_INTERFACES.md).
- Grades personnalisés de guilde : création et modification par le dirigeant, priorités et permissions déléguées pour l’attribution des grades inférieurs et la diplomatie de guilde. Le transfert du commandement et la dissolution restent réservés au dirigeant ; les alliances personnelles restent indépendantes. Les migrations `Version20261111010000` et `Version20261111173000` réconcilient les historiques existants avant utilisation. Voir le [suivi guildes et alliances](docs/GESTION_GUILDES_ALLIANCES.md).
- Hall de guilde : financement collectif et position 0 dans les systèmes connus. 500 000 points au total, dont trois donateurs à 50 000 points chacun, et trois membres actuels pour le placement. Le formulaire de création propose le Hall de guilde coché. Voir [le suivi et les décisions encore ouvertes](docs/GESTION_GUILDES_ALLIANCES.md#noyau-du-hall-de-guilde--chantier-non-ouvert).
- Relations personnelles : alliance réciproque, déclaration de rivalité sans guilde et paix acceptée par les deux joueurs. Les liens de guilde restent prioritaires ; la carte et le classement utilisent la relation effective. Un contrat terminé se distingue d’une proposition en attente.
- Diplomatie, guildes, messages, notifications, inventaire de boosts et événements. Le canal « Global », placé avant la guilde, permet aux joueurs de l’univers courant de discuter sans notifications, badges ni compteurs de messages non lus. Les conversations privées et de guilde s’ouvrent sur le dernier message ; les messages envoyés et reçus se distinguent par leur alignement, leur couleur et un libellé. Les deux boutons du menu mobile signalent les nouveautés d’administration, les messages et patchnotes non lus, ainsi que les nouvelles activités du journal jusqu’à sa consultation.
- Les badges rouges de **Guilde** et **Flottes** comptent respectivement les dossiers de recrutement et les demandes d’orbite reçues à traiter. Quand une réponse est attendue, le lien Flottes ouvre les demandes de la colonie concernée.
- Les nouvelles boîtes de convoi pirate et de surplus de Bourse expirent 24 heures après réception, même en attente. L’inventaire affiche le temps restant pour chacune.
- **Inventaire** signale les nouvelles boîtes de toutes origines dès leur attribution, les bonus quotidiens et les récompenses reçues en attente. Les onglets indiquent les nouveautés en plus du stock. Consulter l’onglet Boîtes marque les boîtes affichées comme vues, sans les ouvrir. Les autres cadeaux gardent leur notification. La lecture du rapport de transport est indépendante.
- Le contrôle des traitements signale aussi les voyages sans planification ou en retard au-delà du seuil de leur univers, même si les processus fonctionnent et la file est vide. Sur la fiche d’une flotte échue, un retour forcé avec motif et confirmation programme son retour sans exécuter la mission à destination ; les combats en cours restent protégés. Aucun rattrapage automatique n’est effectué.
- Interfaces Diplomatie, Profil et Inventaire réorganisées pour ordinateur et mobile :
  sans guilde, trois onglets « Créer une guilde », « Rejoindre une guilde » et « Relations commandants » ;
  avec guilde, cinq onglets « Ma guilde », « Membres », « Grades et permissions »,
  « Relations guildes » et « Relations commandants ». Les attributions de grades sont
  dans Membres ; le tag et le commandement restent dans Ma guilde. Dissoudre (commandant)
  ou quitter (membre) sont directement visibles dans Gestion de la guilde. Les projets,
  la galaxie et le classement sont regroupés ; Derniers échanges présente seulement
  les trois messages les plus récents sans les marquer lus. Les membres voient
  leur présence dans cet univers : En ligne en vert (activité depuis moins de cinq minutes),
  Hors ligne en rouge, à l’ouverture ou à l’actualisation de la liste. Mon compte ouvre Mes identifiants
  (`/profil`) et relie Préférences (`/profil/preferences`), Mode vacances
  (`/profil/vacances`) et Suppression du compte (`/profil/supprimer`). Les
  identifiants, préférences et suppression concernent tous les univers ; les
  vacances concernent seulement l’empire de l’univers sélectionné. Le changement
  de mot de passe reste facultatif dans Mes identifiants ; l’enregistrement ferme
  toujours la session. Sur grand écran, champs et confirmation sont côte à côte ;
  ils s’empilent sur mobile, avec le menu commun repliable. Les préférences restent
  enregistrées en une fois et les formulaires fonctionnent sans JavaScript.
  Les anciennes adresses et actions restent utilisables.
  L’inventaire ouvre Boosts (`/boosts`), puis relie Boîtes de ressources
  (`/inventaire/boites`) et Récompenses en attente (`/inventaire/recompenses`).
  La capacité commune reste visible ; la file d’attente est paginée par 25. Un sélecteur
  choisit l’opération et un dialogue permet d’examiner, annuler ou confirmer l’utilisation.
  Sans JavaScript, les formulaires natifs restent disponibles avec les mêmes contrôles serveur.
  La [recette des évolutions A à K](docs/RECETTE_EVOLUTIONS_INTERFACES.md) accompagne la revue sur dev.
- Les récompenses quotidiennes deviennent des [bonus temporaires d’inventaire](docs/REGLES.md#bonus-quotidiens-temporaires) : conservation sans péremption, cinq heures d’effet, un seul bonus actif et remplacement sur confirmation. À droite de Guide techno, un cadre violet affiche son effet et le décompte. Un anneau autour de l’éclair représente la part de durée restante. Le cycle du compte et son changement de jour à minuit (Europe/Paris) sont conservés.
- Depuis l’inventaire, un boost peut accélérer une construction, une recherche ou une production active de l’empire ; les commandes en attente et les vacances restent exclues. Les missions de flotte ne sont plus des cibles, y compris pour les boosts gagnés lors de missions à risque. Les missions déjà accélérées gardent leur échéance et leur historique.
- Le fuseau choisi dans **Préférences** s’applique aux horaires du jeu, aux saisies de planification et aux affichages administratifs. Les instants sont enregistrés en UTC. Les noms affichés identifient les univers et les objets du catalogue. La création d’un univers attribue automatiquement sa clé interne.
- Console d’administration avec une navigation principale à cinq entrées, un accueil synthétique et quatre pages de rubrique en cartes (`/admin/rubriques/{group}`) : joueurs et modération, univers et activité, animation, exploitation. Les fiches disposent d’un fil d’Ariane ; une sous-navigation relie les rubriques du groupe et les outils d’un même univers. Les nouveautés des signalements, de la sécurité et des feedbacks sont comptées par administrateur ; ouvrir l’accueil ne les marque pas comme consultées. Les feedbacks archivés sont masqués par défaut.
- Surveillance `/admin/flottes` : missions actives et historique, recherche par joueur ou cible, filtres, actualisation et fiches détaillées. Les transports y sont réunis ; les rapports et consultations sont journalisés. Les nouveaux départs conservent un instantané sans reconstruire les anciennes missions.
- Surveillance directe : huit colonnes sur ordinateur, fiches complètes sur tablette et téléphone. L’état courant, les unités et leur quantité, le fret et les avertissements restent lisibles ; le départ conservé et les interventions se déplient sur place. Les alertes présentent leurs accès aux dossiers ; les seuils actuels restent visibles lorsque leur formulaire est replié. Filtres, pagination et formulaires gardent leur fonctionnement sans JavaScript.
- Exploitation administrative : tableaux sur ordinateur et fiches sur tablette/mobile, avec détails du journal dépliables. Les filtres de sécurité portent sur les 50 incidents affichés ; l’examen reste utilisable sans JavaScript. Le journal conserve ses recherches, sa pagination et les deux exports CSV, avec les mêmes libellés lisibles à l’écran et dans les détails exportés. Le relevé des traitements propose une actualisation explicite, sans relance automatique ; les quatre brouillons juridiques gardent leur texte et leur accès privé.
- Patchnotes administratives : liste filtrée, création, modification et confirmation de suppression dans des pages dédiées. Rédaction en pleine largeur puis statut et date dans le fuseau du compte ; saisies conservées après refus, mêmes limites de titre/version/résumé à la création et à la modification. La confirmation reste utilisable sans JavaScript. Les brouillons et les notes programmées restent masqués jusqu’à leur publication. Le badge joueur suit le même ordre que la liste : date de publication, puis identifiant pour départager deux notes publiées au même instant.
- Joueurs, journal, feedbacks, patchnotes et événements administratifs : listes de 50 éléments par page avec accès à l’historique complet. Les filtres Joueurs et Journal recherchent dans tous les résultats et gardent la saisie au focus ; sans JavaScript, le bouton Rechercher reste disponible. Le journal propose l’export des lignes visibles et de tous les résultats filtrés.
- Console directe : accueil avec quatre indicateurs, priorités et accès rapides, puis missions et événements sur toute la largeur. La liste des joueurs garde six colonnes sur ordinateur ; sur tablette et téléphone, chaque compte présente directement son courriel, sa présence, son état, son rôle et ses actions. Recherche, confirmations et protections existantes sont conservées.
- Modération : signalements ouverts par défaut, avec recherche limitée aux messages signalés. La vue « Clos » présente les décisions de modération des messages et des joueurs, paginées par catégorie, sans remettre une affaire en traitement ni marquer les signalements ouverts comme consultés. Les feedbacks gardent leurs cinq filtres et leur pagination ; le raccourci vers les archives conserve les filtres et revient à la première page. Sur ordinateur, le suivi se trouve auprès du contenu ; sur mobile, il vient après la description, la capture privée et le contexte. Les notes internes restent réservées aux administrateurs.
- Alertes `/admin/surveillance` et dossiers `/admin/dossiers` : seuils par univers, notes conservées, états ouvert/en examen/clos, recherche et pagination. Les alertes restent des indices à examiner, sans sanction automatique.
- Dossiers : résultats en lignes avec état, univers et date, contexte de participation/flotte visible lorsqu’il filtre la liste. Sur ordinateur, observations et historique sont accompagnés du formulaire de suivi ; sur mobile, celui-ci vient après les notes. Création, filtres et suivi restent utilisables sans JavaScript ; une création refusée conserve son titre et ses observations.
- Fiches `/admin/joueurs/{id}` : six repères d’activité en cartes par univers, puis colonies en lignes avec leurs outils de ressources et d’attribution de vaisseaux dépliables sur place. Présence estimée depuis moins de cinq minutes, dernière activité et temps de jeu par univers (aujourd’hui, sept jours UTC, total depuis le début du suivi). Aucun historique antérieur n’est inventé ; les onglets concurrents ne multiplient pas le temps. Stocks/capacités, motif obligatoire et confirmation restent associés à chaque correction ; les formulaires fonctionnent aussi sans JavaScript.
- Gestion des univers : fiches par deux sur grand écran, repères auprès de la création, puis calendrier à gauche des règles. Sur tablette et téléphone, la lecture revient sur une colonne. Recherche, pagination, brouillons après refus, calendrier dans le fuseau de l’Admin, paramètres des univers fermés et confirmation de suppression conservent leurs contrôles existants ; les formulaires restent utilisables sans JavaScript.
- Observatoire : dans Administration → Univers → Mesures, le relevé en lecture seule présente les possessions actuelles des participations pilotées, la charge des files par catégorie et les jalons conservés de la campagne pirate. Ces mesures sont limitées à l’univers consulté et ne reconstruisent pas un historique absent.
- Mesures et catalogues : progression et attentes côte à côte, ressources en fiches et entrées du catalogue par deux sur grand écran. L’édition rapproche les coûts des trois rangs et indique les bornes de chaque champ ; tablette et téléphone reviennent sur une colonne. Observations en lecture seule, données indisponibles distinctes de zéro, recherche globale et formulaires d’équilibrage restent inchangés.
- Modèles de boîtes : plafonds regroupés en tête, puis trois formats côte à côte sur ordinateur et l’un sous l’autre sur tablette et téléphone. Les vingt quantités, le motif et la confirmation restent dans un seul formulaire utilisable sans JavaScript ; une erreur conserve aussi la confirmation soumise. Les boîtes déjà gagnées et les récompenses annoncées gardent leur contenu.
- Interventions administratives : ajout/retrait de ressources par colonie dans les capacités de stockage, ajustement des échéances et rappel des flottes éligibles. Motif, confirmation, contrôle des doubles envois et journal avant/après ; les combats et occupations restent protégés.
- Événements administratifs : liste en pleine largeur, statuts et types en français, trois modèles guidés décrits et aperçu continu avant confirmation. Les réglages restent visibles dans leur page dédiée ; annulation guidée et retrait se déplient sur l’événement, avec leurs motifs et confirmations. Création avancée, historique et pagination restent utilisables sans JavaScript.
- Une annonce, un bonus ou une chasse Voraclys guidée et en cours permet de corriger son titre et sa description, sans toucher à son calendrier ni à sa progression. La modification est journalisée.
- Un bonus guidé en cours peut également changer de taux et de date de fin future. Le nouveau taux n’est appliqué qu’à partir de son enregistrement ; aucun stock n’a besoin d’être synchronisé d’abord.
- L’annulation ou le retrait d’un bonus de production commencé préserve la production déjà acquise dans les colonies, y compris à leur prochaine synchronisation. Le bonus cesse à l’arrêt ; le retrait archive en outre la fiche.
- [Éditeurs du panneau admin](docs/EDITEURS_ADMIN.md) : titres et bannières, attribution en lot, marquage des empires, missions pirates par univers, réglages commerciaux et publication datée des textes et visuels.
- Administration → Animation → Transmissions du Centre de commandement : désignation du compte officiel existant, aperçu et envoi privé à un joueur ou à tous les comptes joignables. L’expéditeur est hors classement individuel. [Procédure et reçu de diffusion](docs/MESSAGERIE_MARKDOWN.md#transmissions-du-centre-de-commandement).
- Assistant `/admin/events/assistant` : bonus temporaires de production, annonces et défis collectifs par univers, avec réglages conservés, aperçu et confirmation. Les objectifs suivent les découvertes, dégâts ou livraisons entre ses propres colonies. L’administration suit les contributions individuelles dans `/admin/defis` ; les joueurs consultent leurs défis depuis `/evenements`. La fiche d’un défi affiche le classement uniquement à ceux qui y ont contribué, avec rang personnel, score et ex æquo ; les récompenses ne changent pas. L’encart Événements est dans la barre supérieure après le Guide, avant les raccourcis. Il conserve son titre et son compteur fermé, et son ouverture se superpose aux ressources sans agrandir la barre. Juste à droite du sélecteur d’univers, le Guide techno indique le prérequis manquant le plus proche pour l’objectif suivi sur la colonie active, avec ses niveaux acquis et requis. Cliquer sur le prérequis affiché ouvre sa fiche exacte, au bon rang, avec la mise en évidence du catalogue. Sans prérequis affiché ou sans JavaScript, le lien ouvre le Guide technologique. L’encart ne vérifie ni la file ni les ressources. Les événements et rotations de l’univers courant présentent objectif, contribution et classement pertinent. Les boutons de suppression retirent les éléments démarrés des listes courantes avec arrêt des effets futurs et conservation des contributions/récompenses ; seuls les éléments jamais démarrés sont réellement supprimés. Les historiques des retraits restent accessibles dans l’administration.
- Modèles de projets de guilde : liste en pleine largeur, identité puis paliers successifs et minimums dans un seul formulaire. Les cinq ressources sont présentées par ligne sur ordinateur, par deux sur tablette et en colonne sur téléphone. Ajout et retrait conservent le brouillon, même avant le choix de l’univers ; les erreurs et versions périmées gardent les saisies. L’univers reste figé en modification et les projets déjà lancés conservent leurs conditions.
- Défis administratifs : liste en pleine largeur avec filtres d’univers/état et historique des retraits. La fiche garde le suivi puis les contributions : tableau sur ordinateur, fiches sur tablette et mobile. Les deux listes restent paginées par cinquante. Les annulations se déplient avec motif et confirmation, également sans JavaScript ; les contributions et récompenses acquises sont conservées. [Réalisation L10L A et vérifications](docs/REFONTE_VISUELLE_INTERFACES.md).

- Rotations hebdomadaires : liste en pleine largeur et formulaire dans le fil, avec identité, conditions d’attribution, puis durée et motif. L’activation rapide se déplie séparément et conserve le motif à l’ouverture/fermeture. Les formulaires restent utilisables sans JavaScript. `/admin/rotations` permet de créer des modèles par univers et de les activer/désactiver, sans changer les occurrences déjà programmées. L’annulation conserve la semaine réservée, les contributions et les récompenses acquises ; une occurrence annulée n’est pas recréée même si les modèles changent. Les paramètres existants restent le défaut tant qu’aucun réglage d’univers n’est enregistré.
- Sur la fiche d’un défi ou d’une rotation planifiée ou en cours, l’extension « Modifier l’occurrence » corrige le texte sans changer les récompenses. Seuls les défis guidés peuvent être prolongés, sans perdre les contributions. Les modèles et les occurrences des rotations restent séparés.
- Filtres des catalogues : bâtiments par fonction, recherches par effet, vaisseaux par classe/rôle (une soute ne les classe plus tous en transport), défenses par classe ciblée. Dans Bâtiments, Recherche et Chantier spatial, les cartes suivent l’ordre des filtres et chaque catégorie a son pictogramme. La préparation de mission et le choix de l’escorte pirate reprennent ceux du chantier. Le résumé redondant en tête de la liste des planètes est retiré.
- Inventaire commun de 100 objets, boosts et boîtes confondus, avec attente dans l’ordre d’attribution. Un défi donne au maximum un objet par participant éligible : boost OU boîte. Le contenu annoncé est figé ; le joueur choisit une colonie du même univers. Les vacances bloquent l’ouverture. Si un entrepôt manque de place, le joueur peut accepter le surplus perdu après consultation du détail par ressource. Les modèles et plafonds de boîtes sont réglables par univers.
- Le [cadrage de l’administration](docs/REFONTE_ADMINISTRATION.md) précise les règles, accès et contrôles. Quatre migrations additives, Version20261109010000 à Version20261109040000, préparent ces fonctions. Leur publication sur Dev ne vaut pas application sur une base existante ni déploiement.
- Quatre pages juridiques publiques (`/mentions-legales`, `/cgu`, `/confidentialite`, `/cookies`), accessibles depuis le pied de page, avec métadonnées et indexation autorisée ; incluses dans le sitemap. Leur présence ne vaut pas conformité juridique.
- Aperçu privé des quatre brouillons juridiques dans l’administration (`/admin/juridique`), réservé aux administrateurs ; ces textes ne sont pas encore publiés.
- Wiki connecté et compte à rebours dans les dernières 24 heures avant la fermeture d’un univers.

Les jauges distinguent le stock protégé du stock exposé au pillage : remplissage vert jusqu’au seuil protégé, puis doré, avec un repère fixe. Le seuil actuellement documenté est de 10 % de la capacité. Les règles et leurs décisions restent centralisées dans [REGLES.md](docs/REGLES.md) et [DECISIONS.md](docs/DECISIONS.md).

Chantier en développement : empires oubliés après 30 jours d'inactivité,
mode vacances et occupation de 24 heures avant capture JcE. Le premier lot ajoute
la dernière visite par univers et le calcul des échéances à 14 et 30 jours ; la
migration `Version20261107180000` a été appliquée sur la base locale le 7 novembre
2026 après accord et sauvegarde ; son application reste explicite sur les autres
environnements.
Les visites réussies de pages de jeu comptent comme activité ; les actualisations
automatiques de ressources, requêtes JSON et pages de compte n'y contribuent pas.
Les anciennes participations sans date connue restent non initialisées jusqu'à
leur première visite ; elles sont exclues du traitement tant que cette date est inconnue.
Les avertissements par courriel à J14/J27 sont préparés avec un historique
par univers et période ; leurs deux textes ont été validés le 7 novembre 2026. La commande
`make empires-warn` prévisualise les éligibles sans écriture ni envoi, après
application de la migration `Version20261107220000` (appliquée localement le
7 novembre 2026 après accord et sauvegarde).
Les envois sont désactivés par défaut dans les exemples. En local, le cycle complet
et les avertissements sont activés après accord le 8 novembre 2026 ; la crontab de
`caim` exécute leur traitement quotidien à 00 h, heure de Paris.
La suspension des protections débutant/après pertes dès J14 suit le choix **Empires oubliés** de l’univers. Historiquement, elle est activée localement ; les exemples restent à `0`. Une reprise d'activité rétablit uniquement
les protections encore valables, sans renouveler leurs échéances. Contre un joueur actif, le ratio d’attaque passe de 5:1 à 10:1 à 50 000 points, puis disparaît à 500 000. Chaque commandant dispose de 3 attaques et chaque guilde de 6 contre ce joueur sur 24 h. Le statut « Inactif » suspend ces limites. [Règles et exceptions](docs/REGLES.md#attaques-entre-joueurs). Les alliances et le stock protégé restent applicables.
Le socle des vacances prépare les périodes et les limites de 48 h minimum,
90 jours maximum et 15 jours entre activations. La migration d'historique
`Version20261107230000` a été appliquée localement après accord et sauvegarde
le 7 novembre 2026. La suspension/reprise économique est raccordée au service
interne : stocks et consommations figés, files reportées sans perte du travail
acquis, reprise au terme réel ou à l'expiration des 90 jours. Les préférences
proposent l'activation avec confirmation, les dates de sortie et le délai entre
deux périodes. Les files affichent leur progression figée et les catalogues
retirent les commandes de construction pendant la pause. Le mode reste masqué
et indisponible lorsque le cycle des empires oubliés est désactivé dans l’univers.
Le service exige le retour de toutes les flottes avant les vacances et bloque
les nouveaux départs. Les empires en vacances sont protégés contre attaques,
espionnage et nouveaux stationnements ; un transport refusé revient avec sa
cargaison. Les stations déjà acceptées terminent leur durée normale. Les anciennes
demandes d’orbite en attente après l’arrivée sont renvoyées à l’activation ;
les nouvelles demandes encore en trajet sont revérifiées à l’arrivée.
L'inactivité et les avertissements déduisent les vacances réelles : consulter le
jeu pendant une pause ne remet pas le compteur à zéro, et les courriels reprennent
aux seuils ajustés sans répéter J14. `make empires-preview` liste sans écriture
les empires arrivés à J30, leurs flottes, files, combats et liens sociaux à traiter.
Le traitement se parcourt par lots avec `PREVIEW_ARGS="--limit=100 --after-id=0"`.
La commande n'exécute aucune transformation et ne fournit aucune option d'application.
Le détachement de l'identité est préparé : l'empire oublié n'a plus de joueur
propriétaire, mais garde son identifiant et une référence historique à l'ancien
propriétaire. Une nouvelle inscription démarre sans hériter de ses recherches
ou déblocages. La migration `Version20261108010000` a été appliquée sur la base
locale le 8 novembre 2026 après accord et vérification de la sauvegarde ; elle
reste nécessaire avant utilisation de cette version sur les autres environnements.
Les anciens accès sont refusés et les commandes déjà payées peuvent se terminer
automatiquement. Un service interne prépare désormais la conversion J30 sous
verrou, avec report en cas de combat, rappel des flottes et fin des liens sociaux.
Il conserve un journal unique, transmet la direction des guildes au plus ancien
membre actif ou archive leur historique. La migration `Version20261108020000`
a été appliquée localement le 8 novembre 2026 après accord et vérification de la
sauvegarde, sans conversion ni archivage réel. La commande `make empires-convert`
prévisualise désormais les conversions par lots, sans écriture ni envoi par défaut.
Le mode `CONVERT_ARGS="--apply --all"` permet un passage complet après activation
explicitement autorisée ; il reste refusé avec le drapeau désactivé. Les combats
reportés n'empêchent pas de traiter les lots suivants. Chaque empire est revérifié
sous verrou ; une erreur interrompt le lot et indique le curseur de reprise, tout
en conservant les conversions précédentes. La planification quotidienne est installée localement depuis le 8 novembre 2026.
Le parcours complet est couvert par les tests isolés. Le socle d'occupation
prépare les états, le délai fixe de 24 heures, le comptage des réservations et
l'historique des changements d'occupant. Le démarrage après victoire est raccordé
derrière le drapeau d'activation : flotte maintenue sur place pendant 24 heures. Seul l’ordre de colonisation réserve une place et exige un vaisseau de colonisation survivant.
Le devis prévoit 24 heures de carburant de stationnement ; une conquête non
occupante libère cette réserve pour son retour. Le transfert définitif est codé
dans un service déclenché par les tâches différées, derrière le drapeau d'activation : il attend la fin des
combats et la défaite des forces PNJ restantes ou de retour, puis conserve
bâtiments et stocks, annule les commandes non terminées sans remboursement et
consomme un seul vaisseau de colonisation. Les recherches et déblocages de l'ancien
empire ne sont pas transmis. Les renforts de l'occupant et de ses alliés sont
raccordés, sans remise à zéro du délai. Ils réservent le carburant du temps
restant, avec au minimum une fenêtre de combat, puis récupèrent la part inutilisée.
Les occupations peuvent être contestées sans protection débutant ni limite
d'écart de score, en respectant les alliances. PNJ, occupant et rivaux combattent
dans des camps distincts avec leurs recherches propres. Un occupant victorieux
conserve son délai ; une reprise par conquête recommence 24 heures.
Les cartes classique et interactive proposent désormais la conquête des empires
oubliés, affichent l'échéance des occupations et les liens de renfort/contestation
selon les alliances. La carte permet aussi de préparer une conquête avec une flotte armée quand toutes les places sont prises.
La migration de suivi des renforts `Version20261108040000` a été appliquée localement
après accord et vérification de la sauvegarde le 8 novembre 2026, sans déplacer de
flotte. Le début d'occupation programme son contrôle à l'échéance ; une victoire
conservant l'occupation programme un nouvel examen sans modifier son délai.
Un combat ouvert ou des forces hostiles empêchent toujours la capture.
`make occupations-resume` prévisualise les occupations actives, sans écriture.
Après activation explicitement autorisée, `RESUME_ARGS=--apply` permet de
reprogrammer leurs contrôles après interruption ; les messages périmés et rejoués
ne peuvent pas capturer deux fois. Aucun nouveau processus n'est lancé par ce lot.
Depuis la migration de compatibilité `Version20261111173000`, une référence
par planète conserve les modèles, rangs et effectifs à la conversion, retours
compris, hors commandes déjà payées. Après chaque combat, le chantier reprend au
bout de cinq minutes, avec les coûts et durées normaux prélevés sur les stocks
locaux. La réparation partielle des défenses est déduite du manque. La garnison peut ensuite se renforcer au-delà de la référence. Les unités finançables les moins
coûteuses en valeur économique sont prioritaires, puis les plus rapides.
Le travail payé est suspendu en combat, sans progression, puis repris sans second
paiement. La reconstruction continue sous occupation ; les forces hostiles doivent
être vaincues avant capture. La capture arrête le mécanisme et annule le travail
restant sans remboursement. Les messages utilisent le relais et le worker existants,
sans nouveau processus. Les anciens empires oubliés sans référence développent leurs colonies à partir de leur état actuel. Cette migration doit être appliquée avant de charger cette version des
services ; aucune synchronisation globale du schéma n'est nécessaire.
Le passage quotidien est fixé à 00 h, heure de Paris, avec adaptation été/hiver.
Après 30 jours effectifs, la conversion devient éligible au premier minuit suivant
(ou au même instant si le seuil tombe déjà à minuit). Le joueur conserve l'accès
jusqu'à la transformation effective ; une visite préalable réinitialise l'inactivité.
Le mode d'envoi quotidien utilise `--send --all` pour traiter tous les lots.
Le traitement J30 et les avertissements sont activés et planifiés localement ;
aucune mise en service distante n'est réalisée.
La [procédure de mise en service](docs/EXPLOITATION.md#empires-oubliés--procédure-de-mise-en-service-préparée-le-8-novembre-2026)
précise les prévisualisations, les services à recharger et le passage quotidien à minuit,
avec les précautions d'activation. Les rapports suivent les fins et remplacements
d'occupation depuis leur historique ; le verdict et les récompenses distinguent
le camp du joueur du camp PNJ.
Sans activation, la capture immédiate actuelle est
conservée. La migration `Version20261108030000` a été appliquée localement le
8 novembre 2026 après accord et vérification de la sauvegarde, sans créer
d'occupation. Les règles à développer
et les lots sont consignés dans les [décisions](docs/DECISIONS.md#empires-oubliés-vacances-et-occupation-jce--décisions-du-7-novembre-2026)
et la [feuille de route](docs/FEUILLE_DE_ROUTE.md#empires-oubliés--chantier-validé-le-7-novembre-2026).

### Exécution des grands combats

Les images Docker de développement et de production compilent le moteur C++20
avec zlib au moment de la construction et ne gardent pas le compilateur dans
l’image finale. En local, reconstruire l’image avec `make build` puis appliquer
les migrations sur la base de test avant de lancer un grand combat. Le moteur
historique reste en place pour les petits combats et pour les anciens rapports.

Les fragments du point de reprise sont stockés dans MariaDB, dans la même
transaction que le round et le prochain message. Ils sont retirés quand le
rapport final est écrit. Le JSON de l’événement ne contient que leurs références
et les compteurs du rapport. Un paquet RabbitMQ n’embarque ni les états d’unités
ni les fragments. Ne pas revenir à une version antérieure du moteur en cours
de combat pendant qu’il reste des points de reprise compacts en attente.

## Technologies et versions

Les contraintes déclarées, les versions verrouillées et les observations d’exécution sont distinctes.

| Élément | Déclaration ou verrouillage vérifié |
| --- | --- |
| PHP / Composer | `composer.json` annonce PHP `>=8.2`, mais DoctrineBundle verrouillé exige `^8.4` et PHPUnit `>=8.4.1`. Les images fournies utilisent PHP 8.4 et Composer 2. |
| Symfony | Contrainte `7.4.*`, FrameworkBundle verrouillé en `7.4.21`. |
| Doctrine / Twig | ORM `3.7.5`, DoctrineBundle `3.3.2`, Twig `3.30.0` dans `composer.lock`. |
| Interface | Twig, Stimulus `3.2.2`, Webpack Encore `7.2.0` et Babel `8.0.7` verrouillés. |
| Node.js | La CI et l’étape de compilation de l’image utilisent la branche 24. Pour cette branche, les contraintes Encore/Babel demandent au moins 24.11.0. |
| Services Docker | Images MariaDB `11.8`, RabbitMQ `4.3-management-alpine`, Mercure `v0.18`, avec références de digest dans Compose. Le proxy Traefik local est externe au projet. |
| Tests | PHPUnit `13.4.5`, Playwright `1.64.1`, axe et tests Python des scripts. |

Sources : [Composer](app/composer.json), [verrou PHP](app/composer.lock), [npm](app/package.json), [verrou JavaScript](app/package-lock.json), [Docker de développement](docker/dev/Dockerfile), [Docker de production](docker/prod/Dockerfile) et [CI](.github/workflows/ci.yml).

Observation locale du 7 novembre 2026 : PHP **8.4.26**, Symfony **7.4.21**, Composer **2.10.3**, Python **3.13.5**, plugin Compose **5.6.0** ; l’image Node disponible contient **24.21.0 / npm 11.19.0**. Le poste hôte contient aussi Node **20.19.2 / npm 9.2.0** : une compilation réussie sur ce poste ne le rend pas conforme aux contraintes actuelles d’Encore/Babel. Ces observations ne décrivent pas les versions de l’Alpha hébergée.

## Prérequis locaux

Le parcours documenté vise Linux ou Debian sous WSL, avec Git, un accès au dépôt et aux registres de dépendances, Docker accessible, le plugin `docker compose`, GNU Make, Bash, Python 3 et les utilitaires GNU utilisés par les scripts, dont `flock`. Utiliser Node **24.11 ou plus récent dans la branche 24**, avec npm. PHP et Composer sont fournis par le conteneur ; ils ne sont pas requis sur l’hôte pour les commandes Make ci-dessous.

Le Compose local attend deux réseaux externes, `traefik_network` et `mail_network`. Il ne crée ni Traefik ni le serveur SMTP : préparer un proxy Traefik avec fournisseur Docker et point d’entrée `web`, ainsi qu’un SMTP de développement joignable. L’exemple mail vise `mailhog:1025` ; adapter `MAILER_DSN` à votre installation. `make doctor` contrôle la présence des réseaux, pas le fonctionnement du proxy ou du SMTP.

## Installation d’un nouveau développeur

Exécuter cette séquence dans un **nouveau clone et une nouvelle base locale** :

```bash
git clone https://github.com/c41m07/genesis-reborn.git
cd genesis-reborn
git switch dev
make configure
```

`make configure` crée `.env` depuis [.env.example](.env.example) s’il manque et génère les secrets privés dans `.env.local`. Il conserve les valeurs existantes et ajoute une clé Mercure si nécessaire. Vérifier ensuite la configuration privée, le SMTP et, si nécessaire, `LOCAL_UID` / `LOCAL_GID` avant de construire l’image.

```bash
make doctor
make validate
make build
make install
make assets
docker compose --env-file .env.local up -d --wait app database rabbitmq mercure
make migrate
make import
make start
```

La première commande de démarrage prépare l’infrastructure et l’application. Les migrations et l’import précèdent le lancement des consommateurs : c’est aussi l’ordre utilisé en CI. `make start` démarre ensuite tous les services ; il n’applique aucune migration et ne charge aucune donnée automatiquement.

Ouvrir [l’adresse locale du jeu](http://genesis-reborn.localhost), puis créer un compte et suivre le lien reçu dans le SMTP de développement. Le proxy doit être configuré pour cette adresse. La base écoute sur `127.0.0.1:3309` par défaut depuis l’hôte ; les conteneurs utilisent `database:3306`.

## Configuration et variables d’environnement

Les fichiers `.env`, `.env.local`, `.env.prod` et les secrets sont exclus par [.gitignore](.gitignore) ; seuls les modèles sont versionnés. Ne pas publier leur contenu. Pour une installation neuve, partir du [modèle serveur](.env.prod.example). Avant une mise à jour, comparer les clés du modèle à celles du fichier privé selon le [guide de déploiement](docs/DEPLOIEMENT.md#mettre-à-jour-la-configuration-de-production).

| Variables | Usage |
| --- | --- |
| `APP_ENV`, `APP_DEBUG`, `APP_SECRET` | Environnement Symfony, débogage et secret applicatif. |
| `DATABASE_URL`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `DB_HOST_PORT` | Connexion MariaDB, secrets du service local et port d’accès depuis l’hôte. |
| `MESSENGER_TRANSPORT_DSN`, `RABBITMQ_PASSWORD` | Transport des traitements asynchrones. |
| `MAILER_DSN`, `MAILER_FROM`, `DEFAULT_URI` | Transport SMTP, expéditeur et URL absolue des liens, notamment ceux des mails. |
| `ADMIN_ACTIVATION_RECOVERY_ENABLED` | Mode de récupération admin éteint par défaut ; exige aussi le garde-fou admin existant et un fournisseur explicitement raccordé, absent du conteneur livré. Voir [la recette et les limites](docs/ADMIN_ACTIVATION_GENERATION.md). |
| `EMAIL_VERIFICATION_MIXED_READER_ENABLED` | Lecteur mixte de confirmation éteint par défaut et indépendant de l’envoi ; schéma versionné requis avant tout usage. Voir [la recette](docs/ADMIN_ACTIVATION_GENERATION.md). |
| `EMAIL_VERIFICATION_VERSIONED_WRITER_ENABLED` | Écrivain versionné d’inscription et de renvoi éteint par défaut. À activer seulement avec le lecteur mixte, un trousseau dédié et un SMTP direct TLS. Voir [le précontrôle et l’arrêt](docs/ADMIN_ACTIVATION_GENERATION.md#branchement-volontaire-de-lémission-publique). |
| `EMAIL_VERIFICATION_ACTIVE_KEY_ID`, `EMAIL_VERIFICATION_KEYS_JSON`, `EMAIL_VERIFICATION_SMTP_DSN` | Paramètres opérateur de l’émission versionnée uniquement, vides par défaut ; aucune valeur à versionner. `php bin/console app:email-verification:check-config` vérifie l’assemblage sans envoyer. |
| `EMPIRE_INACTIVITY_WARNINGS_ENABLED` | Valeur historique en l’absence de choix par univers. Les nouveaux envois exigent un univers autorisé et `--send`. Textes révisés validés et valeur `1` autorisée localement le 8 novembre 2026. Voir [EXPLOITATION.md](docs/EXPLOITATION.md#avertissements-dinactivité-j14j27). |
| `FORGOTTEN_EMPIRES_ENABLED` | Valeur historique du cycle d’inactivité, des vacances, des conversions PNJ et des occupations JcE, en l’absence de choix par univers. Valeur `1` autorisée localement le 8 novembre 2026. |
| `MERCURE_URL`, `MERCURE_PUBLIC_URL` | Adresse interne de publication et adresse accessible au navigateur. |
| `MERCURE_JWT_SECRET`, `MERCURE_JWT_ISSUER` | Signature et émetteur des jetons Mercure. |
| `LOCAL_UID`, `LOCAL_GID` | Identifiants utilisés lors de la construction et par les processus locaux ; défaut 1000. |
| `OPS_ALERT_*` | Activation, destination privée et seuils des alertes. Le [courriel sur les échecs](docs/EXPLOITATION.md#fonctionnement-et-seuils-retenus) détaille les workers et leur dernier échec récent. Envois désactivés par défaut. |

Le déploiement manuel associe le digest à une CI Alpha complète, vérifie la sauvegarde MariaDB avant la maintenance et applique la rotation après le contrôle HTTPS public. Il installe aussi la [sauvegarde quotidienne du VPS à 01 h UTC](docs/SAUVEGARDES.md#sauvegarde-quotidienne-sur-le-vps). [Chaîne de livraison et reprise](docs/DEPLOIEMENT.md#audit-du-7-décembre-2026).

Les variables de l’image et du proxy de production (`APP_IMAGE`, `APP_DOMAIN`, `TRAEFIK_CERTRESOLVER`, `SYMFONY_TRUSTED_PROXIES`) sont documentées dans [DEPLOIEMENT.md](docs/DEPLOIEMENT.md). Les paramètres de sauvegarde sont maintenus dans [SAUVEGARDES.md](docs/SAUVEGARDES.md). Aucun fournisseur SMTP de production ni destinataire privé n’est imposé par ce README.

Les huit fonctionnalités de jeu se choisissent dans **Admin → Univers**, à la création ou dans **Gérer → Règles de jeu**. Un choix enregistré s’applique à cet univers sans modification du fichier d’environnement ni redémarrage. Les cinq anciens paramètres d’ouverture restent des valeurs de repli pour les univers dont le réglage n’a pas encore été enregistré. [Fonctionnalités et valeurs par défaut](docs/REGLES.md#fonctionnalités-par-univers).

## Démarrage et travail quotidien

Après l’initialisation : `make start`. Utiliser `make status`, `make logs`, `make stop` pour suivre ou arrêter les services. `make stop` conserve les conteneurs et les données ; `make down` retire les conteneurs du projet et conserve les volumes de données.

| Commande | Fonction |
| --- | --- |
| `make help` | Liste des cibles réellement disponibles dans le [Makefile](Makefile). |
| `make console CMD=about` | Console Symfony dans l’application ; remplacer `about` par la commande voulue. |
| `make shell` | Terminal dans le conteneur applicatif. |
| `make assets` / `cd app && npm run build` | Compilation de production dans `app/public/build/` ; Make reste lancé à la racine. |
| Bootstrap 5.3.9 | Feuille de style locale compilée par Encore avec Sass. La navigation, le compte, l’aide, les interfaces économiques et sociales, Galaxie, Flottes, les rapports de mission et la console d’administration utilisent ses composants et utilitaires. Les écrans couverts figurent dans le [plan Bootstrap](docs/ui-ux/PLAN_BOOTSTRAP.md). |
| `make watch` / `cd app && npm run watch` | Recompilation de développement ; actualiser ensuite le navigateur. |
| `cd app && npm run dev` | Compilation de développement ponctuelle ; `npm run` liste les scripts déclarés. |

Après modification d’un service consommé par les processus persistants locaux, les redémarrer :

```bash
docker compose --env-file .env.local restart worker simulation-worker relay notifier
```

Chaque consommateur publie son propre témoin de santé. Docker vérifie séparément celui des missions et celui des simulations de combat.

Les pages publiques d’accueil, de compte et d’information juridique utilisent l’entrée CSS `public-pages`. Les pages du jeu conservent leurs feuilles de catalogue, de flotte, de wiki et de Bourse. Les deux parcours partagent le socle, le thème Bootstrap et la mise en page générale.

Relancer `make watch` après un changement de configuration Encore pour prendre en compte les nouvelles entrées. Compiler avant les tests navigateur : la compilation remplace les fichiers de `app/public/build/`. Les dépendances et résultats générés (`app/vendor/`, `app/node_modules/`, `app/var/`, `app/public/build/`, `app/test-results/`, `app/playwright-report/`, `output/` et les rapports de couverture) sont ignorés par Git. Les captures conservées comme documentation restent dans `docs/ui-ux/captures/`.

## Base de données et données de développement

[Les migrations](app/migrations) décrivent l’évolution du schéma. `make migrate` les applique à la base configurée : utiliser cette commande lors de l’initialisation locale ou après une évolution autorisée du schéma. Sauvegarder une base contenant des données avant une migration ; la procédure serveur est distincte.

`make import` importe explicitement les cartes et univers de référence. `make seed-demo` est facultatif et réservé à `APP_ENV=dev` : il crée un compte de démonstration connu, ou conserve le compte existant et son mot de passe. Il ne remplace pas les migrations ni l’import. Les jeux de données de test sont sous [tests/Fixtures](app/tests/Fixtures) et dans les scénarios.

[Le guide des sauvegardes](docs/SAUVEGARDES.md) décrit `make backup`, `make restore`, la conservation de 14 jours par défaut, les contrôles d’échec et la restauration isolée. `make backup-status` consulte l’état sans créer de sauvegarde. `make test-backup` vérifie les comptes et la progression sur deux instances jetables distinctes.

## Tests et qualité

Le [suivi Rework V1](docs/REWORK_V1.md) décrit le chantier local de nettoyage,
ses mesures et ses vérifications. Les pages de colonie préparent uniquement le
catalogue affiché ; le guide technologique prépare son arbre séparément.
Les actualisations des colonies et de Flottes rendent des fragments partagés,
transmis en JSON compact et compressé lorsque le navigateur l’accepte.
Les contrôles de fiabilité comprennent des dépenses et des fins de commande
réellement concurrentes, avec deux connexions attendant le même verrou.
Pour les parcours navigateur, la préparation de la base jetable possède un
budget distinct de 60 secondes ; le délai du parcours reste de 60 secondes
(hors scénarios disposant déjà d’un délai spécifique). Les consommateurs sont
arrêtés avant la reconstruction du schéma, puis leur disponibilité est vérifiée.
Le rapport joint les durées de ces étapes. Le profil navigateur limite aussi
les schedulers RabbitMQ du serveur et de ses outils CLI, sans modifier le profil
habituel ou de production.

Pendant le développement, lancer les contrôles locaux adaptés au changement et `git diff --check` avant commit ou push. Une branche de travail peut être poussée sans exécuter toute la suite ; signaler les échecs et vérifications restant à faire.

Ouvrir les PR vers `dev` et `alpha` en brouillon pendant le développement : une CI légère contrôle le diff, Compose, PHP/Twig/YAML et le conteneur Symfony, compile les assets et lance les tests Python, sans base ni migration. Le passage en « prête à relire » lance la CI complète, obligatoire sur la dernière version avant fusion. Toute correction d’une PR prête relance la suite complète ; repasser en brouillon si le développement reprend. Les cinq contrôles complets requis ne sont pas créés par la CI légère.

Pendant la CI, le travail peut continuer sur un lot indépendant, avec une autre branche issue de `dev` actualisée. Préserver la branche testée ; les lots dépendants attendent son intégration. Les push seuls sur une branche de travail ou sur `dev` ne lancent pas de CI. Les push sur `alpha` lancent la CI complète. Le lancement manuel permet de choisir une catégorie ou la suite complète. Seule cette dernière peut publier sur une branche de livraison. Les [règles GitHub à vérifier pour protéger `dev`](docs/DEPLOIEMENT.md#protection-de-dev) sont distinctes du workflow.

La CI complète affiche un job de qualité et de compilation, cinq jobs PHPUnit
(Unitaires, Services, Contrôleurs, Intégration et schéma MariaDB, Rendu Twig),
un job de sauvegarde et restauration, et quatre catégories navigateur (Audits
d’interface, Administration, Empire et progression, Flottes et interactions).
Chaque catégorie se répartit en un à quatre jobs parallèles selon la durée estimée de ses fichiers. Chaque job navigateur restaure une copie de la même base
synthétique préparée une fois pour le commit. Les cinq contrôles GitHub
obligatoires valident le résultat de tous ces jobs avant fusion.

Pour reproduire les six contrôles localement, préparer Chromium depuis `app/` avec `npx playwright install --with-deps chromium`, puis lancer depuis la racine :

```bash
make validate
make lint
make test
make assets
BROWSER_PERSISTENCE=1 make test-browser
git diff --check
```

- `make assets` compile les assets de production en lançant `npm run build` depuis `app/`. Les layouts Twig chargent les styles de carte et d’administration dans leur rubrique. Stimulus charge les contrôleurs de la carte interactive et de l’arbre technologique à leur apparition.
- `make validate` valide le Compose local et le Compose de production avec son modèle, sans afficher les secrets.
- `make lint` contrôle PHP, Twig, YAML, le conteneur Symfony et le schéma Doctrine de la base configurée.
- `make lint-static` reprend les contrôles de `make lint` sans la validation du schéma SQL ; il peut s’exécuter sans base via un conteneur ponctuel, comme dans la CI légère.
- `make test` utilise `database-test` et `genesis_v2_test` en mémoire, un transport Messenger en mémoire et un transport mail nul ; il lance aussi les tests Python des sauvegardes. Lancer une seule suite PHP à la fois sur cette base. PHPUnit est limité à 512 Mo pour ce seul processus, sans changer PHP pour le jeu.
- `make test-php PHP_TEST_PATH=tests/Twig` lance une famille PHPUnit. `make test-python` lance les tests des scripts de sauvegarde.
- `make test-browser BROWSER_ARGS=--project=audits` sélectionne les audits d’interface.
- `make test-browser` prépare un projet Docker et une base jetables propres à l’exécution. `BROWSER_PERSISTENCE=1` ajoute la persistance temporaire nécessaire aux essais de redémarrage complet ; les volumes sont retirés en fin de test. Les mails et alertes externes y sont neutralisés. Chromium et le client HTTP Node de Playwright résolvent le nom propre au projet sur `127.0.0.1` pendant la recette. Le script npm `test:browser` seul ne prépare pas cet environnement.
- `make verify-install` prépare une installation temporaire, réinstalle les dépendances et vérifie que le compte démo et sa participation active sont conservés après redémarrage, avant de rejouer le seed et l’import. Son existence ne vaut pas preuve d’une exécution récente ; consulter le suivi pour les commandes réellement exécutées.

Preuve de référence sur `dev` après le lot K, le 7 novembre 2026 : [PR #13](https://github.com/c41m07/genesis-reborn/pull/13), six contrôles locaux réussis, **229 tests PHP**, **13 tests Python**, **97 scénarios Playwright** (95 parcours et 2 tests JavaScript déterministes). La suite complète locale a réussi en deux lots ; une reprise ciblée finale de trois cas a aussi réussi. Les **11 contrôles GitHub** ont réussi et la restauration CI a vérifié 38 tables, les comptes et la progression. Les résultats détaillés et les livraisons suivantes sont dans [le suivi Alpha](docs/audits/SUIVI_ALPHA.md).

La réception SMTP réelle, la configuration et les parcours sur l’Alpha, la planification des sauvegardes et le stockage distant restent à vérifier sur serveur. Les essais perturbateurs utilisent les instances locales isolées. Les mesures d’équilibrage, les tests de charge et la revue d’accessibilité exhaustive restent ouverts ; les contrôles ciblés avec axe ne constituent pas une certification RGAA.

## Organisation des fichiers

```text
app/       sources, configuration Symfony, templates, assets, public,
           migrations, tests, manifestes/verrous et outils applicatifs
docker/    Dockerfiles, Apache et définitions Compose
docs/      règles, décisions, exploitation, conception et historique
scripts/   outils du dépôt, sauvegarde, déploiement et vérification
var/       archives opérationnelles privées (ignorées)
.github/   CI et déploiement
```

Les quatre fichiers Compose de base à la racine sont des liens vers `docker/`.
Les commandes existantes continuent de fonctionner depuis la racine ; les chemins
Compose sont relatifs à celle-ci. Pour viser directement `docker/compose.yaml`,
ajouter `--project-directory .`. Projets, réseaux et volumes gardent leurs noms.

Les modèles et secrets d’environnement restent à la racine pour Compose et Symfony.
`make configure` prépare les liens locaux `app/.env` et `app/.env.local` ; Compose
monte ces fichiers en lecture seule. Le runtime est dans `app/var/`, les sauvegardes
dans `var/backups/`. Les ressources de conception sont sous `docs/artwork/`,
les images servies sous `app/public/`. Le wiki lit les sources uniques de `docs/`,
montées en lecture seule en développement et copiées dans `/docs` en production.

## Architecture générale

- `app/src/Controller/`, [templates/](app/templates) et [assets/](app/assets) : requêtes HTTP, rendu Twig et comportements Stimulus ; [public/](app/public) sert les fichiers accessibles au navigateur.
- `app/src/Service/`, `app/src/Entity/`, `app/src/Repository/` et `app/src/Manager/` : logique de jeu, données Doctrine et transactions.
- [config/game/](app/config/game) et [config/universes/](app/config/universes) : catalogues, règles configurées et données d’univers ; les décisions produit restent dans la documentation de référence.
- [compose.yaml](docker/compose.yaml), point d’entrée vers [docker/compose.yaml](docker/compose.yaml) : application PHP/Apache, MariaDB, RabbitMQ, Mercure, consommateurs `worker` et `simulation-worker`, relais `relay` et notificateur `notifier` ; Traefik et SMTP locaux sont fournis séparément.
- Le relais de gameplay actualise aussi les classements chaque jour à 00 h et 12 h, heure de Paris, dans la table `leaderboard_snapshot`. La migration `Version20261110010000` crée cette table sans modifier les données de jeu existantes. Après migration et déploiement, redémarrer le relais pour charger ce traitement ; aucune nouvelle crontab n’est nécessaire. Le premier calcul fournit la référence, sans évolution. Si le relais est arrêté à l’échéance, sa reprise ou la première lecture calcule l’état alors disponible, avec son heure réelle : les jours manqués ne sont pas reconstitués.
- Les événements persistés dans l’outbox sont transmis aux traitements asynchrones et aux notifications ; les files et états serveur permettent la progression sans navigateur ouvert.
- [scripts/](scripts) : configuration, exploitation et validations isolées ; [tests/](app/tests) : tests PHP, scripts et parcours Playwright.

## Accueil public et référencement

Les visiteurs disposent d’un accueil public sur `/` ; les joueurs connectés
conservent l’accès à leur colonie. Titres, descriptions, URL canoniques, Open Graph,
robots.txt et sitemap.xml sont générés côté serveur. Le sitemap référence l’accueil,
l’inscription et les quatre pages juridiques publiques ; la connexion reste en `noindex`.
`DEFAULT_URI` doit correspondre à l’origine HTTPS réelle ; voir [SEO et Search Console](docs/REFERENCEMENT.md).

## Documentation de référence

[docs/README.md](docs/README.md) oriente vers une référence par sujet :
règles et décisions, roadmap, architecture, exploitation, déploiement/sauvegardes,
SEO, interface et données d’équilibrage. Les anciens bilans et leur contexte
restent accessibles depuis [l’index des archives](docs/archives/README.md).

Le [guide technique du worker et du notifier](docs/WORKER_NOTIFIER.md) détaille
la chaîne outbox → RabbitMQ → traitements métier → Mercure, les transactions,
les contrats de messages, les abonnements privés et les scénarios de panne.

Le wiki utilise les sources uniques `docs/wiki.json`, `docs/REGLES.md` et
`docs/DECISIONS.md`. Les administrateurs peuvent aussi ouvrir le [guide des éditeurs](docs/EDITEURS_ADMIN.md) depuis le wiki ou le panneau Contenus du jeu. `/wiki` ouvre l’accueil, `/wiki/chapitres/{chapter}` une page
de lecture et `/wiki/recherche?q=…` la recherche globale. Premiers pas, règles,
formules et exemples restent accessibles au clavier et sans JavaScript. Les
paramètres historiques `?chapter=` et `?q=` gardent une redirection utilisable ;
les anciennes ancres sont orientées côté navigateur ou repèrent les cartes de
chapitres dans l’accueil natif. Les PDF d’origine et leurs extractions textuelles sont
conservés ; les libellés du catalogue restent dans `docs/CATALOGUE_LABELS.csv`.

## Contribution et conventions

Lire [AGENTS.md](AGENTS.md), examiner l’état Git et préserver les changements présents. Partir du dernier `dev`, créer une branche `feature/<chantier>`, puis proposer une PR vers `dev`. Utiliser des commits courts et explicites en français, des noms de variables en anglais et les conventions du code existant.

Mettre à jour le README dans le même lot lorsque changent l’architecture, les dépendances, les commandes ou les fonctionnalités documentées. Ne pas changer les règles ou l’équilibrage sans décision explicite, et conserver les logos et SVG d’identité. Distinguer dans chaque livraison ce qui a été vérifié localement, validé en CI, intégré à `dev` et effectivement déployé.


## Transports entre joueurs — décision validée le 7 novembre 2026

Les transports peuvent viser une colonie connue du même univers et de la même galaxie, appartenant au joueur ou à un destinataire qui les autorise. Le réglage de compte accepte tout le monde, les alliés uniquement (défaut) ou personne ; les propres colonies restent autorisées. Les alliances suivent les relations existantes (guilde ou contrat accepté, hors relation ennemie).

L’expéditeur fournit ressources, vaisseaux et carburant aller-retour. L’autorisation est contrôlée au départ et à l’arrivée. Un changement de propriétaire ou un refus à l’arrivée entraîne le retour de la cargaison. La livraison respecte chaque capacité de stockage ; le surplus revient, y compris entre les propres colonies. Au retour, le dépôt reste soumis au stockage de la colonie de départ : un éventuel dépassement y est perdu et indiqué dans le rapport.

Les dons entre joueurs ne donnent aucun boost et ne font progresser aucun objectif. La protection débutant reste inchangée. Aucun plafond de dons, taxe ou sanction automatique sur une adresse IP n’est ajouté. Les deux participants disposent du rapport économique ; l’administration dispose de l’historique paginé des transports pour une vérification humaine.

Le destinataire enregistré peut ouvrir ce rapport depuis le transport en cours dans « Flottes entrantes ». Le survol ou le bouton « Composition et fret » affiche les quantités au départ d’un transport, d’une défense ou d’une orbite admissibles : destinataire enregistré et encore propriétaire, origine découverte, émetteur non ennemi et départ vérifiable. Les quantités de carburant restent privées. Un transport ancien sans rapport ne propose pas de lien.

Installation ou mise à jour : la migration `Version20261107150000` crée l’historique des transports ; son application sur chaque base active nécessite une validation explicite. Elle a été appliquée à la base locale le 7 novembre 2026 après sauvegarde vérifiée. Les anciens transports déjà en vol restent limités au propriétaire initial (l’expéditeur).

## Récompense quotidienne et nouvelle inscription

La fenêtre des **Quotidiennes** affiche le cycle de sept jours à la première
page de jeu après une connexion volontaire, si le lot est disponible. **Plus tard**
ou Échap ferment sans retrait ; le cadeau en haut permet de rouvrir la fenêtre.
Le cadeau disparaît après le retrait. L’enveloppe ne s’affiche que pour des
messages non lus. Dans le menu, **Messages** affiche un compteur rouge pour les messages privés et de guilde non lus. Il disparaît quand tous ont été lus. Les raccourcis
du haut affichent leur nom au survol ou au clavier ; Admin reste réservé aux
comptes autorisés.

La Vue générale n’affiche pas de bouton séparé. Sans JavaScript, le cadeau
ouvre le formulaire natif et indique la colonie de l’univers actif qui reçoit
le lot. Le bouton **Récupérer** retire au maximum un
lot par compte et par date civile de Paris, sans nouvelle connexion. Un jour
manqué laisse le cycle en pause ; après J7, le retrait suivant reprend à J1.
Si le métal ou le nano ne tient pas dans les stocks, le lot n’est ni retiré ni
perdu. Libérez l’espace indiqué et réessayez.

Uniquement à sa première attribution de planète, un compte issu d’une nouvelle
inscription reçoit un kit de départ de 5 000 métal, nano, hydrogène et antimatière,
et 0 électricité. Les comptes déjà inscrits, même non activés, les stocks
existants et les kits des planètes colonisées ne sont pas modifiés. Le barème
quotidien expérimental est décrit dans [Équilibrage](docs/EQUILIBRAGE.md).

## Pages juridiques

L’inscription indique que le jeu s’adresse aux personnes de 15 ans et plus. L’administrateur peut consulter les CGU alpha-1 validées pour les nouveaux comptes dans **Exploitation → Brouillons juridiques → CGU** (`/admin/juridique/cgu`). La case obligatoire s’active sur chaque instance après préparation de la base. [Version, prérequis et contrôle de l’activation](docs/BROUILLONS_JURIDIQUES.md#acceptation-à-linscription).

Le nom public de l’éditeur et du responsable des données se renseigne avec `LEGAL_PUBLISHER_NAME` dans `.env.local` (local) ou `.env.prod` (serveur), hors Git. En son absence, les pages restent disponibles et signalent l’identité manquante. Adresse et téléphone de publication restent à compléter ; ne pas annoncer une conformité juridique sur la seule présence de ces pages.

## Services Docker locaux

`make start` démarre huit services du jeu. L’application Web utilise `app`, MariaDB utilise `database` et les messages transitent par `rabbitmq`. Le consommateur `worker` traite les missions et les autres actions différées. Le consommateur `simulation-worker` traite les simulations de combat. Le relais `relay` transmet les événements du jeu et `notifier` publie les notifications via `mercure`.

En développement local (`APP_ENV=dev`), ajouter `?_debug_profile=1` à la page à diagnostiquer, par exemple `/carte-v2?_debug_profile=1`. La barre Symfony ouvre le profil de cette requête et le panneau Doctrine détaille les lectures SQL. Une installation existante récupère la dépendance avec `make install-php`. Le bundle est une dépendance Composer de développement. L’image Alpha utilise `--no-dev` et `APP_ENV=prod`. Les [mesures de Galaxie](docs/LATENCE_PARCOURS_JOUEURS.md) ont été prises hors collecte du profiler.

`make test-php` démarre aussi `database-test`, la base PHPUnit en mémoire du profil `test`. Après les essais, `make stop` arrête tous les services du projet, y compris cette base si elle existe. `make down` retire leurs conteneurs et conserve les volumes de données du jeu. Les tests navigateur utilisent un projet Compose temporaire distinct.

Compose génère les noms des conteneurs à partir du projet et du service. Le fichier facultatif `compose.override.yaml`, ignoré par Git, permet de personnaliser ces noms sur le poste de développement.

### Gestion des guildes et projets collectifs

Fonctionnalité intégrée dans `dev` par la [PR #36](https://github.com/c41m07/genesis-reborn/pull/36), sans déploiement ni nouvelle migration de la base habituelle. Consulter le [guide d’utilisation et d’administration](docs/GUIDE_GUILDES_ALLIANCES.md) pour les grades, les trois traités, les alliances personnelles et les projets.

Les traités officiels distinguent alliance complète, non-agression et défense mutuelle, avec permissions séparées, signatures des deux guildes, paix bilatérale et historique. Les effets et l’état de validation sont détaillés dans [le suivi guildes/alliances](docs/GESTION_GUILDES_ALLIANCES.md). Cette extension nécessite la migration `Version20261111020000`, préparée sans application autorisée à une base existante. Les projets collectifs ajoutent des paliers financés par les membres, des conditions de contribution administrables et une récompense de boost unique. Leur migration `Version20261111150933` est préparée ; aucun modèle n’est actif par défaut. Le suivi détaille les validations locales et les migrations restant à appliquer aux bases existantes avec autorisation.

La migration de compatibilité `Version20261111173000` réconcilie les bases ayant enregistré `Version20261111010000` pour les grades ou pour la reconstruction. Elle conserve les données et l’historique ; son application sur une base existante exige une sauvegarde et une autorisation distinctes. Voir [le suivi des guildes](docs/GESTION_GUILDES_ALLIANCES.md).

Évolutions en cours : [lots, décisions et points ouverts](docs/EVOLUTIONS_INTERFACES_FLOTTES.md). Le journal des missions est retiré de Flotte ; suivi des vols, rapports et traces administratives restent disponibles. Les prérequis des cartes ouvrent la bonne page et le bon rang dans la colonie active. Les sections « Accès associés à ce rang » sont retirées des cartes et fiches, sans changer les déblocages. Le signalement des messages privés et de guilde utilise un triangle jaune accessible au clavier et au toucher.


Dans le simulateur, les tableaux des deux camps présentent les vaisseaux dans le même ordre que la préparation de mission. Les défenses et les technologies de combat reprennent les catégories de leurs catalogues. Chaque nom est précédé du même pictogramme que dans Flottes, Défenses ou Recherche. Dans la vue générale, « Détail des points » affiche la répartition entre bâtiments, recherche et flotte dans le cadre « Votre empire ».

Carte V2 : un anneau vert épais entoure les systèmes où vous possédez une planète.
Au survol, le tag de la guilde qui y possède un Hall précède les coordonnées, par exemple `[TT] A:43`. Dans la vue système, une flèche suit le segment local du trajet vers la planète ou la sortie du système lorsque la progression est connue. Les trois stations affichent leur nom au survol ou au focus clavier. Le Hall y ajoute le tag de sa guilde entre crochets, par exemple « Hall de guilde [TT] ». La Bourse a sa propre illustration au centre de la galaxie. Le Hall ouvre la présentation de sa guilde et la station pirate repérée ouvre la campagne. La fiche
planète propose un retour à son système, au clavier et au toucher ; sa croix
garde le retour galaxie. Dans les filtres de Galaxie, « Afficher les flottes de guilde »
montre les missions ordinaires (sondes comprises) et les convois du Hall des membres de votre guilde,
entre systèmes déjà découverts : commandant, mission, trajet et échéance,
sans effectifs ni fret. Ce partage ne s’étend ni aux alliés hors guilde, ni à
Vue générale ou Flottes, ni aux trajets privés de la campagne pirate.
Pour les autres flottes tierces déjà visibles, seuls le nombre total de vaisseaux et les
points remplacent sa composition ; les types et rangs restent accessibles au
propriétaire. Le calcul reprend les coûts de vaisseaux de l’univers, sans défense
fixe, avec division par 100 après totalisation. Ces restrictions sont appliquées
avant l’envoi des données au navigateur.

Détails privés des colonies et flottes : la page Planètes présente les vaisseaux
disponibles par rang et les stocks calculés de chaque colonie ; le suivi des vols
présente la composition et le fret de ses propres flottes. Ces panneaux s’ouvrent
au survol et restent utilisables au clavier et au toucher. Leur lecture ne
matérialise pas les stocks. Dans **Profil → Paramètres → Ordre de mes colonies**, chaque joueur peut classer ses colonies pour l’univers actif, par glisser-déposer, avec Monter et Descendre ou par position sans JavaScript. Une fois enregistré, ce classement se retrouve sur ses appareils, dans Planètes et dans les sélecteurs de colonie. Une nouvelle acquisition rejoint la fin de la liste. Le classement initial suit l’ordre d’acquisition, avec une ancienneté signalée comme approximative pour les anciennes dates inconnues.
Le journal commence à la première ouverture après mise à jour. Les événements
des absences suivantes restent en attente jusqu’à ce que le journal soit visible
dans l’onglet actif, ou que le joueur valide le formulaire sans JavaScript.
Au plus cinq événements sont affichés. La consultation marque tout le lot de cette
visite sans retirer les cinq lignes affichées ni effacer l’historique ; les nouvelles
arrivées restent en attente. Une actualisation silencieuse ne valide rien.
La migration additive Version20261112010000 est appliquée sur la seule base locale
après accord et sauvegarde vérifiée. Les autres installations nécessitent leur
propre sauvegarde vérifiée et autorisation avant migration, puis le redémarrage
des consommateurs. Aucun déploiement Alpha de ce lot n’est annoncé.

Destinations des flottes : les catégories suivent la mission. Exploration propose
les coordonnées des systèmes non explorés, en liste ou par saisie, avec vérification
au départ. Les missions déjà lancées suivent leur trajet normal. Dans Galaxie,
le sélecteur de colonie conserve la vue ouverte. « Ma colonie » centre la carte sur
la planète active et ouvre sa fiche. Pour explorer un système inconnu, choisir un des trois
boutons de sonde, identifiés par modèle et stock. Pour espionner, le nom de la sonde précède
trois colonnes T1, T2 et T3 avec leur stock et leur quantité. Les quantités de plusieurs rangs se saisissent dans
un seul envoi, y compris depuis la liste des systèmes sans JavaScript. Colonisation propose les planètes neutres
découvertes et colonisables ; transport, défense et orbite séparent mes planètes
des planètes alliées. Attaque et espionnage séparent PNJ et ennemis déclarés ;
Conquête JcE propose les PNJ et Stationnement mes planètes. Une destination
personnalisée reste disponible pour chaque mission, sans contourner les droits
serveur, la découverte ou les protections. Les recherches sont limitées à
20 suggestions compatibles de cet univers. [Stationnement et reprise](docs/DESTINATIONS_STATIONNEMENT.md)
déplacent la base à l’arrivée, sans retour automatique, même si les silos sont
pleins. Seul le fret qui tient dans les silos est déposé ; le surplus de ce trajet
est perdu. Le fret déjà à quai est conservé. Pour un nouveau vol, le carburant
inutilisé est versé au silo après le fret, dans la limite de la place disponible.

### Rapports personnels et attribution administrative

Le tiroir **Événements → Voir la flotte pirate** montre la composition de la prochaine vague de Northpol dans votre univers. Sur le tableau de défense, cliquez sur le numéro d’une vague pour voir sa composition pirate. Pour la défendre, suivez **Composition → Destination → Confirmation**. L’escorte de la campagne pirate suit les mêmes étapes depuis le dossier renseigné. Chaque mission établit son propre devis avant l’envoi.

Dans **Administration → Événements → Défense de Northpol**, ouvrez une édition depuis **Brouillons enregistrés**. En développement, **Publier l’édition de test** (ou **Publier dans [univers]** en production si la publication est autorisée dans les règles de cet univers) programme les douze premières flottes pirates T1, toutes les deux heures le même jour. Chaque joueur de l’univers peut défendre cette alliée pour une vague ou pour la durée d’orbite choisie. Chaque joueur dont une flotte participe au combat reçoit un crédit pour la vague, même avec zéro dégât. Les convois sont remis après résolution des douze vagues selon les victoires et contributions. Dans **Inventaire → Boîtes**, la boîte de Northpol peut être retirée par quantité sur plusieurs colonies pendant un an. Une remise confirmée donne un reçu privé dans Rapports → Économie. [Guide Northpol](docs/DEFENSE_NORTHPOL.md).

Le centre de rapports mélange combats, renseignements et transports du plus récent
au plus ancien, avant pagination (50 par page). Les filtres et le choix
Rapports actifs / Rapports classés / Archives personnelles restent conservés en navigation.
L’archivage individuel ou par sélection est personnel et restaurable. Dans chacune
des trois listes, la suppression retire les rapports choisis de vos listes, de la
consultation directe et du simulateur. Dans **Archives personnelles → Tous**,
sans filtre, **Tout supprimer** permet de retirer vos archives de cet univers,
toutes pages confondues, après confirmation. Les rapports actifs, les originaux
en base et l’accès des autres joueurs autorisés sont inchangés.

La présentation A garde les effectifs par flotte, unité et rang, puis la comparaison
des camps à chaque round. Le premier round est ouvert ; les suivants sont dépliables.
Les pertes sont rouges et négatives, les survivants restent comptés avant reconstruction.
Sur téléphone, les lignes montrent tous les chiffres sans défilement horizontal.
Les renseignements obtenus sont ouverts par catégorie ; les catégories non obtenues
restent explicitement inconnues. Le transport distingue livré, retourné, déposé et
perdu au retour. La sélection de tous les rapports de la page est disponible avec
JavaScript ; l’archivage individuel et par cases reste utilisable sans lui.

La fiche administrative d’un joueur permet d’attribuer des vaisseaux au stock
au sol d’une colonie choisie : type, rang, quantité entière, motif et confirmation.
L’attribution est contrôlée côté serveur, journalisée et protégée contre le rejeu.
La migration additive Version20261112020000 mémorise seulement les choix d’archive ;
sur base existante, son application exige accord explicite et sauvegarde vérifiée.

### Tags de guilde et signalements de joueurs

La création d’une guilde exige un tag de 2 à 5 lettres/chiffres, normalisé en
majuscules et unique dans l’univers. Le commandant choisit ou met à jour ce tag ;
les anciennes guildes restent sans tag jusqu’à son choix. Le classement affiche
[TAG] Commandant ; aucun autre écran ne préfixe le pseudonyme.

Dans Actions du classement, le triangle de signalement ouvre les quatre motifs
validés avec un commentaire facultatif (1000 caractères maximum). Le contexte
serveur joint univers, cible/pseudonyme, auteur/date et catégorie/rang consultés.
Le signalement reste privé à la modération ; une double soumission du formulaire
ne crée pas de doublon. La rubrique Modération distingue messages et joueurs,
conserve les preuves et journalise consultation/traitement, sans sanction automatique.

Migration additive Version20261112030000 : tag nullable pour l’historique,
unicité univers/tag et table player_report. L’application à une base existante
nécessite accord explicite et sauvegarde vérifiée.

### Rappel des flottes

Dans le suivi des vols, le nom de mission ouvre composition et fret ; le rappel est à droite de la barre. Les libellés de propriété et de mission complètent les distinctions visuelles.

Depuis ses flottes en vol, le joueur peut préparer puis confirmer le rappel
d’une mission à l’aller, en orbite ou en attente d’accord d’orbite. L’aperçu
présente la colonie de retour, la durée et le carburant. Les retours, combats,
résolutions d’arrivée et occupations sont exclus. Le fret et les vaisseaux
restent à bord ; le dépôt conserve les règles habituelles de stockage.

Le retour tient compte du chemin parcouru et des boosts. Si l’origine est
perdue, une autre colonie du même univers doit être choisie explicitement :
seul le carburant réservé encore disponible sert au repli, sans prendre dans
le fret d’hydrogène ni dans les stocks des planètes. Si le calcul est impossible
ou le carburant insuffisant, le refus laisse la mission inchangée. Les anciennes
flottes ne sont rappelables que lorsque leurs données suffisent à un calcul fiable.

Migration additive Version20261112040000 : suivi nullable du trajet et colonie
de retour distincte de l’origine historique. Toute application sur base existante
nécessite accord explicite et sauvegarde vérifiée ; aucun déploiement Alpha.

### Détection des attaques et confidentialité des déplacements

Analyse tactique additionne les niveaux de ses trois rangs pour le seul préavis
d’attaque : min(30 + 5 × niveaux, 75 % du trajet aller), en minutes. L’espionnage et
la détection des sondes à l’arrivée conservent leurs effets pondérés actuels.
Les plafonds du catalogue de l’univers sont pris en compte pour les informations
de progression ; à 5/5/5, le préavis théorique atteint 105 minutes.

Le cadre [Flottes entrantes](docs/FLOTTES_ENTRANTES.md) regroupe les arrivées d’autres
commandants sur vos colonies : transports, renforts, orbites et attaques détectées.
Vos propres missions restent dans Flottes en vol. Flottes entrantes reprend le même
style de cadre et de cartes. La Vue générale affiche les arrivées avant les vols
personnels ; Flottes et les catalogues conservent les arrivées après les vols.
Le cadre reste visible à zéro
quand aucune arrivée étrangère n’est visible. Les attaques gardent leur préavis
et leur priorité ; une origine non découverte reste masquée.
La surveillance se met à jour sans rechargement, avec horloge serveur, et conserve
le focus et la sélection de carte. Sans JavaScript, actualiser la page.
Les sondes en trajet restent privées hors de la vue Galaxie de leur propriétaire et de sa guilde, sans modifier leur détection à l’arrivée.
Les autres mouvements restent réservés au propriétaire, au destinataire et aux
alliés, dans les limites des découvertes, avec contrôles avant sérialisation.


### Demandes d’orbite
Une mission Mise en orbite envoie sa demande dès le départ. Vos autres
colonies et les alliés sont acceptés automatiquement ; un joueur neutre répond depuis Flottes avant
l’arrivée. La page affiche les demandes envoyées/reçues et leur échéance
(heure de Paris et compte à rebours). Le refus ou le retrait rappelle la flotte
depuis la position atteinte ; sans accord valide à l’arrivée, elle rentre.
Les planètes ennemies, PNJ et sans propriétaire ne peuvent pas être ciblées.
Une orbite acceptée participe à la défense de l’hôte. Les missions déjà parties
avant cette évolution gardent leur ancien processus pour ce voyage.


### Abandon d’une colonie
Depuis Planètes, « Préparer l’abandon » ouvre un bilan avant toute action.
La confirmation exige de retaper son nom. La planète redevient vierge ; bâtiments,
ressources, défenses et vaisseaux présents sont perdus, et les files sont annulées
sans remboursement. Les recherches acquises et historiques restent conservés.
La dernière planète de l’univers ne peut pas être abandonnée, même s’il existe
des colonies dans un autre univers. Les flottes actives liées, orbites, attaques,
combats et occupations bloquent l’abandon. Une commande dépendante d’une autre
colonie le bloque aussi ; les commandes à gérer sont indiquées dans le bilan.
Si les actifs ou commandes changent après le bilan, il faut le relire.
Les stocks peuvent évoluer jusqu’à la confirmation. Aucune migration nécessaire.

Après abandon, une recolonisation par le même joueur sur cette planète dans le
même univers ne donne aucun nouveau kit de ressources. Il doit prévoir le
ravitaillement ; un nouveau propriétaire conserve le kit normal.
Le bandeau tronque visuellement les noms très longs ; le nom complet reste
accessible dans le sélecteur de colonie, le texte accessible et l’infobulle.


### Retouches de présentation après recette

Les noms des colonies de la vue générale et de Planètes ouvrent une bulle
flottante avec vaisseaux et ressources. Les encadrés des flottes ouvrent leur
composition et leur fret. Survol, focus clavier et toucher sont pris en charge ;
La bulle, sans croix, se ferme quand le pointeur quitte le nom ou l’encadré et la bulle,
quand le focus sort, avec Échap ou par toucher extérieur, sans déplacer les cartes.
La navigation vers la colonie reste disponible depuis la bulle de l’aperçu
et les commandes existantes de Planètes.

Les listes de rapports alignent sélection, résumé et action ; les noms des
cases sont conservés pour les lecteurs d’écran. Le paragraphe explicatif des
archives et la phrase technique sur le calcul du préavis en Recherche sont
retirés des pages concernées. Les règles d’archive et de détection ne changent pas.

- [Étude du coût électrique des opérations](docs/ETUDE_COUT_ELECTRIQUE.md) : coût de 100 E par minute entamée validé, hypothèses et effets des lots, rangs et vitesses.


## Navigation joueur

Les huit lots de navigation sont intégrés dans dev : Guildes et Diplomatie,
Flottes, Inventaire, Mon compte et Mode vacances, Projets collectifs, Événements,
Administration et Wiki. Chaque espace ouvre sa page d’entrée et relie ses pages
par une navigation secondaire commune. Les anciennes adresses et les protections
serveur sont conservées. Le [suivi des lots](docs/NAVIGATION_PAGES_DEDIEES.md)
détaille les pages, vérifications et limites. CI, fusion et déploiement sont distingués.

Une [mission de refonte visuelle](docs/REFONTE_VISUELLE_INTERFACES.md) reprend ces
destinations sans recommencer leur séparation. Son [inventaire](docs/INVENTAIRE_INTERFACES.md)
couvre les routes, gabarits et interactions. La proposition B, validée pour
Ma guilde, Membres et Relations entre commandants, est implémentée localement :
échanges prioritaires, liste de membres adaptée au mobile et cartes diplomatiques.
Sur ces pages, le menu mobile « Pages de l’espace » conserve les liens serveur
et fonctionne sans JavaScript. Les lots suivants attendent leur propre conception
et validation ; ce travail n’est pas encore fusionné dans `dev`.

Le lot suivant retient A pour Trouver une guilde, Créer une guilde et Présentation :
résultats en lignes, formulaire accompagné et fiche de guilde immersive. En cas
d’erreur de création, le nom et le tag restent disponibles au rechargement dans
le seul empire concerné ; une création réussie efface ce brouillon. Les recherches,
adhésions et accès conservent leurs règles existantes.

Le lot Gestion retient également A pour Grades, Gestion, Personnalisation et
Relations entre guildes : sélection de grade latérale, formulaires lisibles et
traités en lignes. Le transfert du commandement, le départ et la dissolution
disposent d’une confirmation dépliable utilisable sans JavaScript. Les conditions,
permissions et conséquences de ces actions restent celles des services existants.

Le lot Flottes L2A retient A : missions personnelles en lignes sur grand écran,
préparation en trois étapes avec suivi à droite, résumé et estimation rapprochés,
puis rappel sur sa page dédiée. Le menu mobile reprend les cinq destinations
existantes ; les liens restent ouverts sans JavaScript. Les détails personnels
disposent d’un bouton « Composition et fret ». Le focus rejoint le titre après
un changement d’étape ; les retours conservent les champs. La Vue générale,
les catalogues, les règles d’envoi et de rappel gardent leurs comportements.

Le lot Flottes L2B retient également A : demandes d’orbite directement lisibles,
échéances et réponses à droite sur ordinateur, vaisseaux et réserve côte à côte
au quai, puis stationnements en attente de tout l’empire. La reprise rapproche
le choix de base et le devis, avec confirmation distincte. Le menu mobile est
commun à ces pages ; les formulaires restent utilisables sans JavaScript.
Déchargement partiel, réserve, permissions et confidentialité restent inchangés.

Le lot Projets collectifs conserve `/guildes/projets` comme entrée des projets en
cours et ajoute `/guildes/projets/disponibles` et `/guildes/projets/historique`.
La fiche existante reste dédiée au détail et au don. Listes et contributions sont
paginées par 25, avec lectures regroupées des dons personnels et des récompenses.
Les anciennes ancres sont orientées vers leur page lorsque JavaScript est disponible ;
les liens serveur fonctionnent aussi sans JavaScript. Les droits et règles de dons
et de récompenses restent inchangés.

Le lot Événements garde `/evenements` comme entrée **Événements et bonus** et
place **Défis et rotations** sur `/evenements/defis`. Les fiches de défi gardent
leurs adresses et leurs objectifs. Les événements en cours et à venir disposent
chacun de leur pagination ; les défis sont également présentés par pages de 25.
Annonces et défis sont présentés en lignes ; la participation est placée à côté
de l’objectif sur grand écran, puis en dessous sur mobile. Le menu commun est
repliable sur mobile et reste ouvert sans JavaScript. Les dates des fiches
restent en UTC, le contenu complet des boîtes et les états des objets restent
consultables. Le panneau commun conserve ses informations et son compteur. Aucune règle de
production, de contribution ou de récompense ne change. [Bilan de navigation](docs/NAVIGATION_PAGES_DEDIEES.md).

Le lot Colonies L7A retient A : colonies en lignes sur ordinateur, informations et
raccourcis rapprochés, comparaison des stocks/capacités et soldes horaires en
tableau. Sur tablette/mobile, le sélecteur garde une ressource à la fois.
Renommer reste dépliable ; le bilan complet de l’abandon et sa confirmation sont
rapprochés sur grand écran, puis empilés. Les formulaires restent utilisables
sans JavaScript. La Vue générale déjà validée est conservée, ainsi que les
règles et contrôles serveur de l’abandon.

Le lot Administration sépare la liste des univers, leur création et leur fiche de
configuration/calendrier. Les quatre familles du catalogue disposent de pages
propres, d’une recherche transversale et d’une fiche par entrée. Les événements
conservent l’assistant guidé ; création avancée et édition ont leurs pages.
Les modèles de projets de guilde et de rotations séparent liste, création et
modification. Les occurrences déjà programmées gardent leur configuration.
[Bilan et compatibilité](docs/NAVIGATION_PAGES_DEDIEES.md).
Le Wiki L11 reprend la proposition 70 A : accueil en lignes avec aperçus courts,
sommaire fixe à gauche sur ordinateur et choix de chapitre sur mobile. Chaque
chapitre garde sa page et ses formules dépliables ; recherche et références
restent accessibles sans JavaScript. Les textes et règles du manuel sont conservés.
[Bilan du Wiki et vérifications](docs/REFONTE_VISUELLE_INTERFACES.md).

Sans JavaScript, le menu reste accessible dans la page sur téléphone et tablette.
La revue transversale locale de la refonte couvre aussi les menus communs, les
actualisations, les erreurs et les parcours sans JavaScript. Son périmètre et les
reprises de tests sont consignés dans le [bilan de refonte](docs/REFONTE_VISUELLE_INTERFACES.md).
La CI complète reste requise avant toute fusion.

### Historique du catalogue administratif

Chaque fiche propose un historique paginé en lecture seule, avec comparaison
avant/après/actuel des champs modifiables. Les anciennes traces incomplètes
sont signalées et ne peuvent pas être restaurées. Les nouvelles versions complètes
compatibles peuvent être prévisualisées puis réappliquées après confirmation et
motif, avec contrôle de concurrence et journalisation.
[Périmètre et limites](docs/ADMIN_CATALOGUE_FIABILITE.md).
Le diagnostic support distingue le renvoi inutile, la suspension et le renvoi administratif indisponible ; voir [le périmètre et le contrat de fiabilisation](docs/ADMIN_SUPPORT_COMPTES.md). Aucun envoi administratif direct n’est activé.

Le service de confirmation sépare préparation sous verrou et transport : une confirmation constatée sous verrou n’entraîne plus l’envoi d’un lien non enregistré. Cette correction ne constitue pas encore le renvoi administratif idempotent.

Le [socle des capacités administratives](docs/ADMIN_PERMISSIONS.md) distingue
consultation de fiche, correction des ressources, attribution de vaisseaux
et intervention sur les flottes,
sans activer de nouveaux rôles ni changer les comptes existants.

La matrice descriptive `/admin/permissions` est accessible dans Exploitation.
Elle expose les quatre capacités raccordées et leurs limites, sans formulaire
d'attribution ni activation de profils délégués. Voir [les permissions](docs/ADMIN_PERMISSIONS.md).

La recherche administrative différée préserve désormais un point de reprise
clavier si un résultat focalisé est remplacé. [Recette ciblée et limites](docs/ADMIN_ACCESSIBILITE_RECHERCHE.md).
Une fondation interne de reçus/réservations de confirmation est préparée, sans route ni transport activés ; la migration est distincte de son application. Voir [les limites de cette tranche](docs/ADMIN_SUPPORT_COMPTES.md).

Le cycle interne de reçu prévoit maintenant une revendication propriétaire et une expiration indéterminée sans réenvoi automatique. Il demeure débranché du mailer et des routes administratives/publiques.
Le diagnostic d'exploitation indique pour chaque relais affiché l'attention
requise et propose la fiche des cibles de nature flotte. Il ne déduit jamais
l'exécution métier du seul état de l'outbox et n'expose aucune action de reprise.
Le relais du jeu tente la publication même si le cycle des boosts ou du classement échoue.
Une publication non confirmée reste dans l’outbox sans arrêter les autres lignes du lot.
Voir [le diagnostic et ses limites](docs/ADMIN_EXPLOITATION_DIAGNOSTIC.md#résilience-du-relais-de-jeu).

Les identifiants de relais du diagnostic ouvrent une inspection ciblée en lecture seule ; elle distingue les événements périmés sans autoriser leur reprise. Voir [le périmètre exploitation](docs/ADMIN_EXPLOITATION_DIAGNOSTIC.md).

La [matrice des permissions](docs/ADMIN_PERMISSIONS.md) documente les contrôles existants du seul rôle administrateur, sans attribution ni délégation.

- **Navigation Galaxie** : l’aperçu d’un système occupe une colonne réservée à droite sur ordinateur ou un volet compact au-dessus de la carte sur mobile. Il ne masque aucun repère et le clic ne recadre pas la carte. Le système choisi est conservé entre les vues carte et liste, y compris via les liens natifs ; le retour à la galaxie ou la fermeture de la fiche enlève la sélection.

- **Visuel de l’accueil** : le navigateur choisit un aperçu WebP de la colonie parmi quatre tailles ; le PNG original reste accessible au clic et sert de repli. À 390 px (DPR 1) et 1366 px (DPR 1), Chromium local a reçu respectivement 18 244 et 42 394 octets au lieu de 837 479 octets. Ce sont des tailles de fichiers servis, pas des temps de chargement mesurés.

- **Visuels du jeu et des catalogues** : la vue de colonie, la liste des planètes, l’accès au compte et l’aperçu de galaxie servent du WebP en priorité, avec le PNG de repli. Quatre illustrations basiques de bâtiments et dix-neuf de recherches ont une variante de 768 px ; le navigateur garde la version de 1 448 px pour les écrans denses et le chargement différé reste actif. Les SVG et les autres rangs sont inchangés. Les originaux restent aux mêmes URL ; cliquer sur l’aperçu de galaxie ouvre toujours le PNG original.

  Mesures des corps de réponses HTTP sur Chromium local et données de test : les quatre bâtiments passent de 2 039 868 à 562 058 octets à 1 366 px (DPR 1) et 390 px (DPR 2), et les dix-neuf recherches de 6 579 746 à 1 949 746 octets à 1 366 px (DPR 1). Ces chiffres décrivent les mêmes images, pas la page entière, le temps de chargement ou le LCP.

### Estimation des ressources manquantes

Dans Bâtiments, Recherche, Chantier spatial et Défenses, le délai de paiement
est donné au rythme net observé sur la colonie. La dernière ressource disponible
fixe l'estimation ; un coût au-delà du stockage ou un débit net nul/négatif
est signalé à la place. Le délai ne prédit pas les dépenses ou changements de
production futurs. Le délai et les causes éventuelles sont regroupés dans
« Il manque ». Le compteur se met à jour sans requête périodique ; à échéance
il invite à vérifier les stocks et ne débloque pas lui-même la commande.
Sans JavaScript, l'estimation du dernier chargement reste lisible. L’aide
reste accessible au survol, au clavier et au toucher.

- **Effets acquis au dernier niveau** : les fiches de bâtiments et de recherches gardent dans le tableau de progression les effets chiffrés acquis, dans leurs unités d’origine, quand le rang est au maximum ou que son dernier niveau est en file. Seule la colonne « Actuellement » reste, sans créditer la file. Pour les productions et stockages, la fiche précise qu’il s’agit de totaux de la colonie ; aucun changement de règle ou de plafond.

### Observatoire d’administration

Dans **Univers → Mesures → Ouvrir l’Observatoire**, quatre rubriques de consultation permettent de regarder l’audience, l’économie, les combats et les jalons. Les fenêtres 7/30/90 jours emploient des jours UTC, aujourd’hui inclus et incomplet. Les confirmations sont globales, les entrées et l’activité sont filtrées par univers. Le relevé d’activité existant ne couvre que sept jours au plus. Les stocks et la production nette sont une observation paginée, pas un historique de flux. Les combats exploitent les rapports conservés : les vaisseaux et défenses sont séparés par type et rang, et les reconstructions sont dissociées des pertes au combat. Ces tableaux ne produisent pas de taux de victoire causal ni de verdict d’équilibrage. Les pages vues publiques, les flux économiques historiques et la comparaison de combats à coût équivalent ne sont pas encore mesurés.

- Relevé des dépenses de catalogue (chantier en cours) : le journal conserve les montants réellement débités et crédités après la fin des commandes. [Périmètre et limites](docs/OBSERVATOIRE_DEPENSES.md).
- Comparaison des mises à jour : repère de publication, fenêtres de durée égale et nouvelle période de suivi sans suppression de données.
- Observatoire Performance : mesures échantillonnées de chargement et de traitements, activables uniquement sur décision d’exploitation. [Tests, périmètre et limites](docs/OBSERVATOIRE_PERFORMANCE.md).
- Flottes et production · [mesures de la recherche de destinations, du bouton Max et de la construction](docs/LATENCE_PARCOURS_JOUEURS.md).
