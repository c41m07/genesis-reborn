# Campagne pirate : historique du pilote Omega

Ce dossier réunit les étapes du prototype, du premier écran en lecture seule à l’ouverture par univers.
Les options, restrictions et prévisions se lisent à la date de chaque essai.
Pour exploiter le jeu, suivre [l’admission par univers](../CAMPAGNE_PIRATE_PILOTE_LOCAL.md) et les [règles actuelles](../REGLES.md#campagnes-pirates).

## Historique du raccord en lecture : prototype local

Cette note décrit le premier prototype, désormais remplacé par [l’admission par univers](../CAMPAGNE_PIRATE_PILOTE_LOCAL.md). Ses anciennes variables ne constituent plus des instructions d’exploitation.

Ce lot ajoute uniquement le GET de dossier et le lien interne vers chaque dossier consultable. Aucun bouton de départ, versement, claim, droit modifié, menu global ni lien depuis Premiers pas. Les dossiers historiques possédés restent navigables. Le vieux texte de devis « n’a pas été versé » reste absent. Le seul état durable et le lien vers le plus ancien droit en attente sont rendus en lecture, selon le contrat du [dossier convoi](#dossier-pilote--lire-un-droit-de-convoi-sans-le-consommer).

Seul le kernel Symfony dev importe cette route et son contrôleur. En dev, les valeurs absentes, fausses ou mal formées laissent le contrôleur fermé, avec un 404 neutre et privé sans cache. L’opt-in, s’il est un jour explicitement autorisé sur une base locale isolée, choisit côté serveur PIRATE_PILOT_LOCAL_ENABLED (valeur exacte 1) et PIRATE_PILOT_LOCAL_OMEGA_ID (décimal canonique strictement positif, ID d’Omega dans cette seule base). Le contrôleur ne lit pas ces paramètres dans la requête et ne choisit pas d’instance ou de contexte à partir d’un hôte ou d’un numéro de mission. On retire l’opt-in pour fermer immédiatement la lecture ; aucun état de jeu n’est effacé. Les deux paramètres sont ignorés en dehors du kernel dev.

La route est soumise au firewall authentifié existant : une session manquante suit la redirection d’authentification habituelle ; une route inexistante hors dev reçoit le 404 du framework sans traitement spécifique. Après ce firewall, l’adaptateur refuse les réglages désactivés avant toute lecture, puis revalide compte/participation actuelle et Omega d’après la base. Les lectures de détail appliquent encore le scope propriétaire. Aucune utilisation d’UniverseContext, aucun marquage de présence ou script global ; seuls la feuille de style locale et les liens de lecture sont utilisés. Réponses de cette page et refus du contrôleur : Cache-Control private, no-store.

Vérification hors base : debug:router Symfony natif avec variables absentes et forcées dans dev, prod, alpha et test, Twig/YAML/conteneur, loader et refus synthétiques. La recette authentifiée avec l’historique convoi a été effectuée sur une base dev synthétique et détruite ; aucun pilote n’a été activé sur une instance existante.

## Dossier pilote : lire un droit de convoi sans le consommer

Cette projection est raccordée au seul GET du pilote local, désactivé par défaut. Elle n’est liée à aucune action. Elle ne planifie, ne relance ni ne crédite rien. Elle ne modifie jamais les preuves qui déterminent la progression. Sans reçu durable d’un droit réellement attribué, le dossier ne montre aucun paiement : aucun état ne se déduit d’une victoire ancienne ou d’un simple devis.

Le futur lecteur part du dossier auteur déjà résolu (participation sélectionnée, compte vérifié, univers ouvert). Il passe les clés serveur déjà consultables et gagnées à la requête bornée. Celle-ci vérifie ensemble compte, participation et univers dans la mission, le système et le droit durable, sans charger de planète. La projection de la mission sélectionnée reste distincte du repère « plus ancien convoi en attente », trié sur l’instant de victoire enregistré, puis sur le numéro en cas d’égalité. Un nouveau signal peut donc coexister avec le rappel d’un ancien droit, sans lui emprunter son montant ou sa preuve.

| Preuve lue | État à présenter |
| --- | --- |
| Droit durable sans destination | Destination non attribuée |
| Trajet protégé en cours | Arrivée prévue, non confirmée même quand l’heure est passée |
| Arrivée réellement confirmée sans reçu de crédit | Arrivé, versement non confirmé |
| Dernier dépôt attesté, sans place pour le lot entier | Lot entier en attente, espace constaté insuffisant lors de ce contrôle |
| Perte de destination attestée | Destination perdue ; aucun nouveau trajet supposé |
| Reçu de dépôt entier et chronologie concordants | Lot entier crédité, date réelle du reçu |

Les quantités sont les montants exacts attribués dans le droit, pas une réestimation du catalogue. La partie entière est rendue sans passer par un double et les demi-unités restent explicites. N’exposer ni identifiant, ni coordonnée, ni nom de colonie (même si le propriétaire a changé), ni jeton, numéro de génération ou calcul interne. Aucun CTA. Dans le futur assemblage conserver la validation du dossier puis appeler la projection par les mêmes identité et instant ; si un reçu change pendant la lecture, rendre seulement l’état durable effectivement validé ou aucune preuve. Ce raccordement local ne change ni la portée du pilote, ni les autres écrans.

Vérifications de cette tranche : compilation de la requête Doctrine sur la plateforme MariaDB, sans établir de connexion, puis fixtures de projection en PHP natif (portée, sélection et historique, demi-unités, échéance passée sans crédit, reçu incomplet et états terminaux). Ni SQL exécuté ni navigateur.

### Recette HTTP locale

Avec un seul projet MariaDB/RabbitMQ jetable, le compte synthétique a obtenu une vraie session via le formulaire Symfony, son jeton CSRF de connexion et une requête de même origine. Les échanges HTTP ont eu lieu par la boucle du conteneur Apache, sans publication de port, worker, notification ou SMTP. Hors opt-in le GET propriétaire répond 404 private, no-store. Sous opt-in de la seule recette : la mission 2 ouverte garde un lien vers l’ancien droit de la mission 1 ; montants 41,5 et 0,5 exacts ; échéance dépassée sans crédit ; espace insuffisant puis reçu entier synthétique durable lisibles dans le même dossier. L’état « crédité » est lu, pas payé dans cette recette. Deux GET ne modifient ni le droit, ni le nombre de lignes outbox, ni le dernier accès en base. Un autre compte n’accède pas aux états privés via identifiants forgés ; un numéro futur et la sélection devenue hors Omega sous le même cookie répondent 404 privé. La page n’affiche aucun nom de destination ni formulaire. Les fixtures et leurs réseaux/volumes ont été supprimés.

## Pilote Omega : contrat pur des formulaires

Aucune route, action, mutation ou configuration d’activation n’est ajoutée par ce lot. Le futur contrôleur choisit l’action d’après sa route, jamais d’un champ de requête. Il extrait seulement le jeton CSRF Symfony du formulaire effectivement soumis, sans passer ce jeton au parseur des choix. Un formulaire intact est représenté par null ; un vrai POST sans choix par un tableau vide. Ne pas instancier ou valider les autres formulaires simplement affichés dans le dossier.

- Reconnaissance Balise 17 : aucun choix POST. L’origine est la colonie active que le serveur a déjà validée. Le poste est dans son système déjà découvert, attesté par les données existantes ; aucune autre découverte exigée, aucun système arbitraire ou nouveau quand la preuve manque. Ne pas remplacer par une cible en cas d’erreur. La règle du budget AR perdu à la perte définitive de la sonde ne change pas.
- Attaque : origine active côté serveur ; l’utilisateur peut changer de colonie par la navigation existante avant d’ouvrir un devis. Le seul champ de choix est escort, avec ordinaux de coques/rangs actuellement autorisés dans ce hangar et quantités entières canoniques. Zéro ignore un choix connu, pas un inconnu. Vérifier chaque disponibilité puis la taille totale issue du devis natif ; valeurs négatives, ambiguës, imbriquées, inconnues ou dépassées refusées.
- Réessai de dépôt : aucun choix, toujours le droit privé et le même dépôt résolus du dossier historique. Choix de destination du convoi et repli des survivants : seul un ordinal de destination est soumis, jamais un ID de planète ou un système. Aucune donnée de coût, phase, tentative, ETA, version, propriétaire, univers, clé catalogue/mission ou jeton de worker n’est acceptée dans le payload. Les plafonds techniques bornent le parseur, sans remplacer les limites natives.

Le serveur garde l’instantané des options : escortes triées par coque/rang avec disponibilités et limite, colonies triées par leurs ID internes uniques. L’interface énumère exactement cet ordre sans afficher ces identifiants dans les valeurs de formulaire. L’ID *interne* du jeton Symfony lie compte, participation, origine active, numéro canonique, action, version/tentative visible et empreinte canonique des options. La version du devis est une empreinte de faits serveur actualisés (coût, état, règle et disponibilité selon l’action), ni un secret ni une valeur renvoyée par le client. Toute nouvelle option qui déplacerait un ordinal, perte de propriété, changement d’origine ou devis révisé invalide l’intention : demander de rouvrir le dossier, ne jamais appliquer l’ancien ordinal au nouveau modèle.

À raccorder seulement après les contrôles de provenance, côté serveur. Le même contexte et la même version doivent être relus sous les verrous natifs de la commande, à côté des permissions, du rapport/droit et du stock ; un jeton valide avant le verrou ne suffit pas. N’émettre ces jetons que pour un formulaire prêt et réellement affiché. Le CSRF Symfony normal n’est pas un reçu de mutation : réutiliser l’unicité du scout, la tentative attendue de l’escorte et la transition persistée/reçu durable du dépôt ; si une nouvelle commande a besoin d’un reçu, reprendre la primitive ActionGuard existante dans la même transaction, sans jeton aléatoire d’idempotence concurrent. Lever un refus neutre, sans loguer les jetons ni l’identité interne. Les tests purs ne prétendent pas couvrir la concurrence ou l’intégration HTTP future.

#### Intention finale d’attaque

L’aperçu d’attaque résout les ordinaux dans la liste serveur d’escortes,
trie les familles et rangs, puis prépare la sélection exacte. Le futur
adaptateur ne transmet pas de slug ou de réserve choisie côté client.
La confirmation finale doit sceller cette composition dans le même
identifiant CSRF que le devis natif (durée, H₂ total, orbite, réserve
embarquée et complément du stock), l’origine et la tentative précédente.
Une seconde composition de coût et de durée identiques ne réutilise pas
le même jeton. Deux ordres de champs représentant la même sélection ne
doivent en revanche pas faire expirer un aperçu valide.

Le serveur devra resceller la preuve propriétaire, la position, le
rapport, l’état de progression et les profils natifs depuis les données
sous verrou avant paiement ; une empreinte envoyée par le client n’est
jamais cette preuve. L’empreinte ne dépend pas de l’heure d’affichage.
Aucune action, route, formulaire ou écriture n’est activé par le modèle
de sélection.

#### Préparation native privée

Le service d’attaque dev est seulement une entrée interne. Pour la mission
canonique en cours, le même verrou et la même relecture sans attente du compte que le
scout empêchent un changement de participation entre l’aperçu et le débit.
Le système historique doit rester connu et joignable ; un vrai rapport payé
est nécessaire. Le retour d’une tentative précédente doit être résolu sans
survivants retenus avant de proposer une nouvelle escorte.

Les quantités présentées sont celles du hangar, limitées aux coques
mobiles admises par les attaques et à la limite de l’univers. L’aperçu
n’engage ni stock ni ordre. Le devis est calculé par le même constructeur
natif que le départ financé, y compris l’orbite et les deux sources exactes
d’H₂. Le CSRF final lie aussi l’instantané du rapport, l’origine, le site,
la tentative et les profils moteur relus sous verrou. Seule cette
composition approuvée peut être transmise au moteur. Aucun nouveau
bouton, déclencheur, transport ou route n’est ouvert par ce raccordement.

## Campagne pirate : départ interne d’attaque financé

Incrément local, sans formulaire, route d’action ni ouverture du pilote. La commande
interne de départ ne s’appuie que sur le rapport reçu de la même participation et
sur la preuve de prélèvement de sa sonde pilote. La commande historique non
financée ne peut pas poursuivre une tentative pilote, et inversement.

- L’univers et la colonie de départ sont relus sous les verrous du moteur ;
  le hangar et les quantités sont courants, la composition est exacte, et la
  limite du nombre de vaisseaux est celle du catalogue de l’univers.
- Les profils natifs (dont les recherches), la distance réelle jusqu’à
  l’entrée du système privé, le multiplicateur de trajet et la politique H₂
  native servent au trajet. À vitesse de référence 100 %, la réserve est
  aller + retour + le budget de la fenêtre d’orbite maximale native
  (règle serveur de combat, pas le temps d’attente du traitement).
- Le carburant doit tenir dans les vaisseaux au départ. La réserve H₂ du hangar
  est utilisée en priorité, puis l’H₂ de la colonie. Le fret n’est ni une
  source de carburant ni un fret embarqué pour l’attaque. Les coques restantes
  doivent pouvoir porter leur réserve et leur fret.
- Le début est horodaté après les verrous de débit et la fenêtre d’univers est
  revalidée. Les deux prélèvements, les quantités, la preuve privée par tentative
  et l’ordre différé sont indivisibles. Le numéro précédent attendu protège un
  clic rejoué. Une vraie prochaine tentative est une nouvelle réservation.
- La preuve versionnée sans migration garde coordonnées initiales, durée,
  composantes H₂ et capacité des coques du départ, mais ne prouve ni une
  arrivée, ni que des survivants ont conservé cette réserve. Ne pas reconstruire
  une preuve pour une attaque historique.

Aucun changement au traitement du retour, au repli ou au convoi dans cette
tranche. Il faut encore raccorder et tester les preuves de position et de
réserve au retour avant d’autoriser de vrais départs pour un joueur.

## Campagne pirate : retour financé de l’escorte

Seulement la tentative V2 privée du pilote Omega avec preuve de paiement du départ
utilise ces états. Une tentative historique ne produit jamais une preuve de
localisation ou de carburant à partir de son seul indicateur de retour bloqué.

À l’application effective du dernier round, les pertes sont définitives. Le coût
aller et le budget d’orbite ont été réservés pour l’expédition ; seul le tronçon
retour reste disponible, borné par la capacité des coques encore vivantes et leurs
profils figés, sans appoint de fret, de convoi ou de stock.

- Origine valide et réserve suffisante : vrai retour de la durée figée, depuis
  l’heure de traitement effective après verrou. La remise des survivants se fait
  une seule fois, après le terme. Le carburant du tronçon est épuisé à l’arrivée.
- Origine indisponible avant le départ : aucun ordre de retour, preuve du site
  privé effectivement atteint et du solde encore porté.
- Origine perdue après le départ : attente de la vraie échéance ; preuve de
  l’arrivée au point initial figé, réserve à zéro, et aucune remise à autrui.
- Réserve insuffisante à l’issue du combat avec origine valide : arrêt distinct,
  aucun ordre, ni arrivée, ni solde ajouté. Le lot de survivants n’est pas
  écrasable par un nouveau départ. Cette tranche n’ouvre aucune action pour ce cas.

La preuve est privée, versionnée, scopiée par compte, participation, univers,
tentative et révision de porteurs. L’écriture et l’ordre suivent le contrôle
du jeton et les verrous. La clôture du retour et la remise au hangar sont
atomiques ; l’affichage ne projette ni les preuves, ni leurs coordonnées et
montants. Un retour bloqué n’est jamais affiché comme remis. Le résultat du
combat et le convoi conservent leurs propres états, indépendants de ce retour.

Aucun formulaire, autorisation d’accès, trajet de repli manuel, migration ou
exposition du pilote n’est ouvert par cette tranche. La future commande de repli
devra relire une preuve courante du worker et des profils de mouvement
authentifiés sous verrou, sans reconstituer des données historiques.

### Données natives préparées pour une future commande de repli

Les nouvelles réservations enregistrent le reçu d’attaque version 2. Les mêmes
profils côté serveur que ceux du devis fournissent la vitesse en système et
hors système, la consommation dans chacun de ces trajets et le coût d’orbite.
Les capacités fret/réservoir déjà figées sont réutilisées, sans stocker les
données de combat dans ce profil. Seules les quantités réellement survivantes
peuvent être projetées par le lecteur interne.

Un reçu 1 reste valide pour terminer un retour d’origine. Il n’est jamais
éligible au mouvement de repli et ne gagne aucune nouvelle information en
relisant le catalogue courant. Le snapshot 2 ne crée ni devis web, ni départ,
ni consommateur de la preuve de retour bloqué.

## Campagne pirate : contrat privé de repli des survivants

Ce lot local ne rend aucun trajet disponible. Les essais de campagne actuels réservent des vaisseaux, pas du carburant, et le drapeau « retour bloqué » ne persiste ni position ni réserve. Les tentatives anciennes doivent rester en attente, sans repli automatique, sans crédit au propriétaire actuel de l’ancienne colonie et sans reconstitution supposée du trajet.

Le futur lancement devra conserver les coordonnées complètes de sa vraie colonie d’origine avant qu’elle puisse disparaître. Une fois le vrai retour traité, le worker pourra attester sa position à ces coordonnées uniquement si son trajet et ses données de navigation le prouvent. Une arrivée seulement prévue, ou le site du combat, ne suffit pas. Il faudra également persister la réserve effective de H₂ qui reste sur les porteurs survivants et sa révision ; ne jamais prendre le fret, le stock de la destination ni la récompense du convoi pour du carburant.

Le calculateur privé exige cette attestation, liée à l’identifiant de campagne, à la tentative close, à l’univers, à l’origine et à la révision actuelle du lot. Il exige une vraie destination différente, possédée au moment du devis par le même empire actif du même univers et dans la même galaxie. Il compare un coût natif aller simple à la réserve effective, sans arrondi favorable. Le point de départ est une vraie case ; on ne fait pas passer un emplacement inconnu ou une ancre de système pour une planète. Durée et arrivée sont des secondes réellement écoulées ; le devis n’écrit rien.

Pour une intégration ultérieure : conserver le barème et les réglages natifs du trajet à partir de données serveur autorisées, relire et revalider la preuve, les porteurs et les droits sous les verrous du domaine lors du clic, puis réserver une seule fois et programmer l’arrivée réelle. Recontrôler le propriétaire avant toute livraison. Si une donnée manque ou change, laisser les survivants privés en attente. Ce document ne définit ni schéma, ni action, ni nouvelle politique de trajet.

### Préparer la réserve et distinguer les deux arrêts possibles

- **Au départ**, utiliser `PirateFlightQuote` et le même profil natif de vol que la commande, avec la fenêtre `combat_window_seconds` explicite pour l'expédition, pas l'attente du worker. La sonde sans retour réserve quand même l'aller-retour, sans orbite ; son rapport entérine la perte de la sonde et de tout ce budget. L'expédition réserve deux tronçons et l'orbite entière. Le moteur natif consomme la fenêtre orbitale allouée au combat terminé, même s'il se termine avant le dernier round possible. Figés sous le verrou de lancement, les montants transitent seulement comme besoin de `FleetHold::departure` : prendre la réserve du hangar utilisable, puis le complément du stock d'origine avec `ResourceService`. Vérifier ensemble les vaisseaux restants, leur fret et leur réserve, et enregistrer débit, instantané et outbox dans la même transaction. Le code de ce lot n'effectue aucun de ces débits.
- **Après combat**, le budget réservait déjà l'aller et l'orbite. Il ne reste que la composante du retour. La borner par la capacité réellement disponible des vaisseaux survivants, calculée depuis leurs effectifs exacts et profils figés ; la campagne n’embarque pas de fret. Le jeu ne dispose pas d'un historique de carburant par coque : la borne est une preuve de capacité du lot survivant, pas une distribution de l'ancien chargement. Si même le retour ne peut plus être financé, ne pas enregistrer de retour effectivement parti ; ce lot n'invente pas la suite dans le cas où l’origine reste valide.
- **Origine perdue avant le départ retour**, au moment où le combat est effectivement terminé : ne pas lancer un trajet déjà impossible. Le worker peut attester le maintien à l'ancre du vrai système du combat, avec la réserve du retour encore portée. Le devis d'un trajet volontaire réutilise les distances natives symétriques d'une colonie vers cette ancre, sans inventer de case, de point intermédiaire ni de mouvement déjà accompli.
- **Origine perdue après le départ retour** : une fois le tronçon intégral effectivement traité, attester l'ancienne case figée même si l'entité planète a disparu. Le trajet a consommé le budget retour, le solde attesté est zéro. La disparition de la colonie ne remet pas ce carburant dans les réservoirs. Une simple échéance échue, un changement d'hôte constaté hors traitement, ou un ancien `returnBlocked` ne suffisent pour aucun des deux certificats.
- **À dire avant départ** : l'estimation montre l'aller-retour, l'orbite, la réserve et le complément au sol séparément. « Le repli ne sera proposé que si vos survivants sont encore localisables et portent assez de H₂. Si le retour est déjà parcouru, son carburant est dépensé. » Le moteur natif ne propose pas de réserve volontaire supplémentaire : la part de H₂ demandée au-delà de la réserve de navigation est du fret, pas un moyen de financer le repli. Ne pas afficher dans la future UI une possibilité garantie de récupérer toute flotte dont la colonie disparaît.
- **À raccorder plus tard** : sceller campagne et tentative avec les deux extrémités et le budget de lancement ; après pertes, reconstituer depuis ce lot les seuls profils survivants, enregistrer la révision et la phase effectivement consommée au même commit que le traitement réel ; seul cet écrivain peut hydrater l'attestation. Les futures commandes relisent la même preuve, la propriété et la réserve sous verrou avant le départ et à l'arrivée. Aucun autre service, stock, message, route, schéma ou règle d'escale n'est modifié par le présent lot.

### Modèle d’une première étape de repli volontaire

Le modèle pur de trajet ne crée ni commande joueur ni outbox. Un futur service
doit consommer la preuve initiale et sa révision sous verrou, puis ajouter
atomiquement un ordre avec un nouveau jeton et une génération supérieure,
une destination possédée figée et la durée du devis natif. Les événements
précoces, étrangers à la tentative, déjà joués ou dont le jeton est périmé
n’installent aucun vaisseau.

À l’arrivée observée, trois résultats sont distincts : installation si la
colonie est toujours au même empire et si l’ensemble du lot est installable ;
destination perdue ; capacité de portage insuffisante. Le carburant non consommé
par un trajet plus court est le vrai reliquat du lot. À l’installation il doit
rejoindre uniquement la réserve du hangar avec les vaisseaux, jamais le stock
ou le fret, dans la même transaction. Après un échec d’installation, conserver
vaisseaux et reliquat au dernier point atteint. Ne jamais réutiliser l’ancienne
preuve pour imaginer une seconde commande : elle est consommée et tout futur
nouveau départ exige une attestation distincte du worker. Le présent incrément
ne crée ni cette commande, ni cette attestation renouvelable.

### Raccordement interne au worker

Le service du pilote Omega calcule un devis privé sous verrou, puis le recalcule
au départ et n’accepte que le digest approuvé. La source reste l’attestation du
vrai retour V2 : mêmes compte, participation, monde, tentative et révision,
profils mouvement V2 et vaisseaux survivants exacts. Aucun prix, date, profil,
solde ou coordonnée client ne peut autoriser l’action. L’heure de départ utilise
le premier instant UTC entier qui n’est pas antérieur à l’heure réelle sous
verrou. L’intégralité de la durée reste à parcourir.

Un checkpoint prive l’ancienne preuve de toute nouvelle commande et écrit
simultanément l’outbox du type privé. La prise en charge anticipée reprend le
même jeton, et tous les doublons après résolution sont sans effet. À l’issue,
la même participation doit posséder la colonie et celle-ci doit correspondre
au point réellement parcouru. La capacité actualisée du hangar est vérifiée
avant toute écriture de vaisseaux ou de reliquat. Aucun stock planétaire, fret,
convoi, joueur tiers ni flotte publique n’est modifié. Si le hangar ne peut
pas recevoir le lot entier, ou si la colonie est devenue indisponible pendant
le vol, le lot et le solde demeurent au point attesté par le trajet ; il n’y a
ni redirection automatique ni deuxième commande attachée à l’ancienne preuve.

Ce raccordement ne crée aucune route, commande joueur, activation d’univers,
navigation ou migration. Le traitement production du pilote n’est pas ouvert.

## Balise 17 : résolution interne du premier signal

Le résolveur ne reçoit que la colonie active issue du contexte serveur. Pour
le premier départ, le signal appartient à son système existant et déjà
découvert par cette participation (ligne PlayerDiscovery persistée). Il n’y
a ni exploration imposée, ni système, planète ou position colonisable créée.

Dès qu’une reconnaissance canonique existe pour le dossier, elle seule fixe
l’ancre. Une colonie active différente ne peut ni réarmer le scout ni déplacer
le signal. L’ancre historique est consultable dans ce résolveur seulement si
une colonie du même empire est encore présente dans ce système et que le
système connu reste joignable dans la même galaxie. À défaut, le résultat est
neutre. Une ancienne preuve sans profil ne donne pas de nouveau premier
départ. Les appels ne renvoient pas de coordonnées au navigateur et ne
modifient aucune donnée.

La première ancre concerne « Le silence de Balise 17 ». Les signaux suivants
reprennent le dernier site de victoire seulement s'il est toujours connu,
possédé et joignable, sinon le système découvert de la colonie active. Une
reconnaissance existante garde toujours son système historique : si ce système
ne peut plus être utilisé, aucun déplacement ni nouveau départ n’est simulé.

### Première intention de scout, sans route

Le service n’existe qu’en environnement Symfony dev et ne lit le compte
qu’après l’opt-in local explicite. Il ne traite que l’ordinal canonique
réellement en cours parmi les vingt et reçoit la colonie active résolue par
un futur adaptateur serveur, jamais un choix du formulaire. Les champs de destination, de profil, de coût et de durée sont
rejetés : il n’y a aucun choix POST pour le scout.

Les verrous jeu sont ceux du lanceur natif. Le compte et sa sélection sont
relus via le verrou SQL NOWAIT déjà employé par les récompenses quotidiennes :
une sélection ou suppression en cours ne doit pas ajouter de cycle de verrous.
Un changement de participant ou d’univers, une colonie non possédée, un
système non découvert ou une preuve existante ne préparent aucun ordre.

L’intention CSRF Symfony couvre l’origine, le système choisi par les preuves
de jeu et le devis H₂ natif (coût total sur le stock de la colonie et durée), sans date de clic. Recalcul sous les mêmes verrous avant
vérification du jeton. Tant que l’intention reste invalide ou le contexte
occupé, il n’y a ni paiement, sonde retirée, ligne de mission ni événement.
Après confirmation seulement le lanceur natif atomique s’exécute, sans faire
explorer une zone inconnue, fabriquer de coordonnées ni modifier la carte.

Aucune route POST, aucun bouton, pas de trajet sur compte réel ni activation
du pilote dans ce périmètre. Les champs du devis ne constituent pas une
preuve que la sonde est partie. Le futur adaptateur ne projettera ni l’objet
d’intention, ni sa coordonnée privée, ni les paramètres par défaut du pilote.

### Progression canonique et état final

Le lecteur de commandes réutilise la même séquence que le dossier. La victoire
réelle et remise de la mission précédente ouvrent la suivante, sans attendre
un convoi ou un retour d’escorte. Un ancien dossier reste consultable, mais ne
réarme ni scout ni attaque. Un renseignement concerne uniquement sa propre
mission. Le CSRF contient l’ordinal, la clé canonique et la preuve de progression,
en plus du contexte, du devis et, pour l’attaque, de la composition précise.
Après la vingtième victoire, aucune nouvelle commande de rencontre n’est proposée.
Aucune lecture ne crédite un convoi ni ne modifie un retour.

### Premier circuit HTTP local : reconnaissance et attaque

Le dossier et ses trois POST n’existent que dans le routeur Symfony dev ;
l’opt-in local reste fermé par défaut. Aucun menu du jeu ne les publie.
La colonie et le compte viennent de la session serveur, de la participation
active relue et de la propriété courante. Sans sélection explicite, le
premier choix initial du jeu est visible avant le clic ; si une sélection
explicite est devenue invalide, aucun changement d’origine n’est inventé.

Le GET et l’aperçu ne règlent jamais de convoi ni ne déclenchent d’ordre
ou de suivi de présence. Le POST de scout confirme son devis. Le POST
d’aperçu d’attaque ne prépare qu’une confirmation distincte, que le POST
final relit à nouveau sous verrou. Les formulaires ne transportent ni
coordonnées, ni colonie, ni coûts et aucun résultat brut du moteur. Seuls
le jeton Symfony et, pour l’attaque, les ordinaux et quantités choisis
sont acceptés. Après réussite : retour 303 au dossier. Un refus reste
neutre (404 hors accès, 409 pour une intention désormais indisponible).
Toutes les réponses du contrôleur sont privées et non mises en cache.

Le compte à rebours est seulement une aide d’affichage, calculée à partir
d’une échéance persistée et de l’horloge monotone du navigateur. Il ne
modifie pas l’heure absolue, n’appelle pas de serveur et n’affiche ni
arrivée ni victoire au moment zéro. Les heures absolues restent utilisables
sans JavaScript ; seul le vrai rapport ou le vrai retour confirmé déclenche
l’étape suivante lors d’une lecture explicite. Les dossiers passés et le
dossier terminé demeurent lisibles sans formulaire.

Les actions de récupération de convoi et de repli des survivants ne sont
pas encore routées par ce raccordement. Le circuit n’est pas annoncé
jouable avant une recette privée comprenant session Symfony authentique,
transport Messenger réellement relayé et workers, sans compte ni donnée réelle.

#### Reprise de la remise d'un convoi

Chaque victoire ouvre la mission suivante. Le convoi remet à son bénéficiaire une boîte contenant
toute la cargaison. Le joueur choisit ensuite la colonie où l’ouvrir dans son inventaire.
Un ancien convoi bloqué par le stockage reste accessible dans le dossier de la mission gagnée.
« Recevoir la boîte de ressources » vérifie le droit, le jeton et la destination sous verrou.
L’attribution de la boîte et le reçu du transport sont enregistrés ensemble. Si la destination a changé
de propriétaire, le dossier permet de choisir un autre trajet. Une consultation ne déclenche aucun gain.

Une destination de convoi peut être choisie après une victoire sans départ ou après perte constatée
de l'ancienne colonie, et seulement à partir d'un point civil réellement attesté. Le choix porte sur
une colonie actuelle du même empire et de la même galaxie. L’aperçu ne réexpédie rien ; la confirmation
est liée au droit, à la nouvelle destination exacte et à la durée du trajet prévue. Sous verrou, le
service refait le devis natif avant de poser une nouvelle échéance et un nouvel ordre. Les stocks ne
sont ni crédités ni transférés par le choix. Un convoi en vol ou juste à court de place ne peut pas
changer de colonie.

#### Repli des survivants

Si le retour d'une escorte est réellement bloqué et que son point d'arrêt et sa réserve sont
attestés, le dossier de cette mission peut proposer une autre colonie du même empire. L'aperçu
affiche durée, coût et reliquat d'hydrogène sans déplacer ni débiter quoi que ce soit. Au second
clic, le jeton ne couvre que cette solution et le vrai devis est recalculé sous verrou. La remise
au hangar installe les vaisseaux et détruit le reliquat de carburant dans la même transaction. L'échéance affichée n'est pas un reçu. Si le hangar refuse le lot ou si la destination
est perdue en vol, les survivants restent en attente sans restitution affichée et l'ancien ordre
ne permet pas de relancer le trajet.


#### Activation par univers

Voir [la procédure d’admission et d’exploitation](../CAMPAGNE_PIRATE_PILOTE_LOCAL.md). Le compte,
l’empire et l’univers sont relus avant toute action. Les ordres natifs relisent l’option sous le
verrou d’univers partagé avec l’Administration. Un ancien reçu n’est pas une nouvelle admission.
