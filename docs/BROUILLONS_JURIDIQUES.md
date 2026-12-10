# Brouillons des pages juridiques de Genesis Reborn

## Indexation des pages publiques — 15 novembre 2026

À la demande explicite du propriétaire, l’indexation des quatre pages juridiques
publiques est autorisée et elles sont ajoutées au sitemap. Ce changement retire
les directives `noindex` du HTML et des en-têtes HTTP, sans modifier les textes
juridiques ni les brouillons privés. Le dépôt contient encore des mentions de
contenu provisoire ; leur révision est distincte de cette correction SEO.
Vérifications locales réussies : `make validate`, `make lint`, tests HTTP
`PublicSeoTest` et `AdminLegalPreviewControllerTest` (8 tests, 173 assertions),
et `git diff --check`. La CI complète, le déploiement et la prise en compte par
Google restent à vérifier.

## État de l’intégration au 7 novembre 2026 (historique)

Décisions complémentaires du propriétaire : publier uniquement son nom pour le moment, sans adresse ni téléphone ; conserver sa valeur dans `LEGAL_PUBLISHER_NAME`, hors Git. Le propriétaire confirme être aussi le directeur de publication et traiter manuellement les demandes de droits, de fermeture et les contestations reçues à contact@genesis-reborn.fr. Le propriétaire confirme le stockage du serveur et des sauvegardes en France et l’utilisation d’une boîte OVHcloud/Zimbra indépendante pour le contact principal. Ces informations déclaratives remplacent les inconnues correspondantes dans les textes publics ; les paragraphes de préparation ci-dessous conservent l’historique et ne décrivent pas tous l’état actuel.

Quatre pages publiques provisoires sont préparées sur `dev`, à la demande du propriétaire malgré les informations manquantes. Elles utilisent des textes distincts, signalent leurs limites, restent en `noindex` et hors sitemap ; les brouillons complets ci-dessous restent privés, consultables par les administrateurs dans `/admin/juridique`. Aucun déploiement, changement du formulaire, purge ni mise en application des règles préparées n’est réalisé par ce lot.

Correction technique vérifiée : `app/assets/styles/app.css` charge Google Fonts. L’absence de contenus externes précédemment déclarée ne décrit donc pas tous les fichiers de l’application ; les textes publics le précisent, sans prétendre avoir relevé les requêtes de production.

Document de travail du 7 novembre 2026. Ces textes préparent quatre pages publiques, sans les intégrer au site. Ils ne sont pas prêts à être publiés tant que les champs entre crochets et les décisions de la section finale ne sont pas résolus. Leur préparation ne constitue pas une validation juridique de l'ensemble du service.

Décisions du propriétaire : exploitation à titre particulier, accès gratuit actuellement, inscription à partir de 15 ans. Contact principal : contact@genesis-reborn.fr. Contact secondaire communiqué : xdarkcaim@gmail.com. Hébergeur déclaré : HostMyServers. Le propriétaire souhaite examiner la possibilité de ne pas publier son identité personnelle.

Décisions complémentaires validées le 7 novembre 2026 : après 24 mois sans connexion, une fermeture de compte peut être envisagée avec avertissement préalable de 30 jours ; un seul compte par joueur dans un même univers ; interdiction des bots et scripts qui jouent automatiquement à la place du joueur, sans viser les outils d'accessibilité. Les sanctions suivent une progression avertissement, suspension, puis exclusion, sauf cas grave, et restent décidées par une personne. Ces décisions sont consignées pour les futurs textes et ne sont pas encore intégrées au service.

Objectifs de conservation validés pour les brouillons le 7 novembre 2026 : messages 12 mois après envoi ; feedbacks 12 mois après clôture ; captures 3 mois après clôture ; journaux de sécurité 6 mois sous réserve des obligations applicables ; dossiers de sanctions 12 mois après fin de la mesure et des contestations ; sauvegardes cible de 14 jours à vérifier ; suppression des données ordinaires devenues inutiles à la fermeture effective d'un compte. Cette validation ne déclenche aucune purge et ne confirme pas leur application technique.

Objectifs complémentaires validés pour les brouillons le 7 novembre 2026 : rapports de jeu consultables 12 mois après la fin de l'opération ; preuve minimale d'acceptation des CGU pendant la vie du compte puis 5 ans après fermeture, avec examen complémentaire pour les mineurs ; demandes relatives aux données personnelles pendant leur traitement, puis trace minimale 3 ans après clôture et suppression des pièces devenues inutiles sous 3 mois. Ces objectifs ne valent pas autorisation d'intégration ni de purge.

Précisions du propriétaire du 7 novembre 2026 : HostMyServers ne dispose pas de son identité réelle et de ses coordonnées complètes ; la localisation du serveur et des sauvegardes est inconnue. Les emails automatiques sont envoyés via OVHcloud avec Zimbra. Le propriétaire indique ne pas utiliser de statistiques de visites, de publicité, de Cloudflare ni de contenus externes intégrés. Ces informations ne constituent pas une vérification de la configuration de production.

Périmètre de préparation confirmé : poursuivre les textes sans démarche de contact auprès de HostMyServers. Les informations inconnues restent à compléter ; cette consigne ne vaut ni confirmation des conditions de l'anonymat ni autorisation de publier des mentions incomplètes.

Les titres « Note de préparation » désignent des indications internes à retirer avant publication. Aucune acceptation des CGU, vérification d'âge, procédure de suppression ou durée de conservation supplémentaire n'est mise en œuvre par ce document.

## 1 Conditions générales d'utilisation

Version proposée : [VERSION_CGU]. Date d'entrée en vigueur : [DATE_PUBLICATION].

### Le service

Genesis Reborn est un jeu de stratégie spatiale accessible depuis https://genesis-reborn.fr. Le joueur développe ses colonies, recherche des technologies et interagit avec les autres joueurs dans les univers proposés.

Le service est édité à titre non professionnel. Ses coordonnées et celles de son hébergeur figurent dans les mentions légales. Vous pouvez contacter l'éditeur à contact@genesis-reborn.fr ; en cas de difficulté, à xdarkcaim@gmail.com.

L'accès au jeu est actuellement gratuit. Les frais de connexion et d'équipement restent à votre charge. Toute éventuelle offre payante future fera l'objet d'une information préalable et de conditions spécifiques ; la création d'un compte gratuit ne vaut pas engagement à payer ultérieurement.

### Âge minimum et création du compte

La création d'un compte est réservée aux personnes âgées de 15 ans ou plus. Lors de l'inscription, vous déclarez remplir cette condition et accepter les présentes CGU.

Les joueurs de 15 à 17 ans bénéficient des protections applicables aux mineurs. Un parent ou représentant légal peut nous contacter s'il estime qu'un compte doit être examiné ou supprimé pour protéger l'enfant. La demande est examinée en tenant compte de son intérêt, de la confidentialité de ses données et des règles applicables.

Une adresse email accessible, un pseudonyme et un mot de passe sont nécessaires à la création du compte. L'adresse doit être confirmée pour accéder au jeu. Vous devez préserver la confidentialité de vos identifiants et nous signaler une utilisation non autorisée de votre compte. Ne choisissez pas un pseudonyme qui divulgue vos coordonnées personnelles ou usurpe l'identité d'une autre personne.

Note de préparation : la déclaration d'âge et l'acceptation des CGU ne sont pas encore présentes dans le formulaire. La procédure applicable à un compte de moins de 15 ans et aux demandes parentales reste à définir. Aucun contrôle d'identité systématique ni collecte de date de naissance complète n'est décidé ici.

### Règles du jeu et échanges entre joueurs

Les mécanismes et conditions de jeu sont décrits dans les interfaces, le wiki et les informations publiées par l'équipe. Ces CGU ne modifient pas les règles d'équilibrage du jeu.

Vous devez respecter les autres personnes. Les menaces, le harcèlement, les propos discriminatoires, la divulgation non autorisée de données personnelles et les contenus illicites sont interdits. Ne transmettez pas de mot de passe, de coordonnées privées ou de document d'identité dans les messages, les feedbacks ou leurs captures.

Les fonctions de signalement permettent de porter un contenu à l'attention de l'équipe. Vous pouvez aussi écrire à contact@genesis-reborn.fr en précisant le contenu et sa localisation. Les signalements sont examinés dans le respect des droits des personnes concernées.

Un même joueur ne peut utiliser qu'un seul compte dans un même univers.

Les bots et scripts qui exécutent automatiquement des actions de jeu à la place du joueur sont interdits. Cette interdiction ne vise pas les outils d'accessibilité utilisés pour faciliter la lecture, la navigation ou la saisie sans jouer de manière autonome.

Note de préparation : ces deux règles ont été validées par le propriétaire pour les futurs textes. Leur entrée en vigueur, l'information des joueurs existants et les modalités de contrôle doivent être définies avant application. Les règles de partage de compte et d'exploitation volontaire de failles restent à préciser ; aucune nouvelle règle ni sanction automatique sur les adresses IP n'est décidée ici.

### Modération et contestation

Pour protéger les personnes et le fonctionnement du service, l'équipe examine les signalements et peut modérer les contenus concernés. Les sanctions sont décidées par une personne, en fonction des faits et de leur gravité ; un signalement ne déclenche pas une sanction automatique.

La progression prévue est un avertissement, puis une suspension temporaire en cas de nouveau manquement, puis une exclusion si les manquements se poursuivent. En cas de faits graves, une suspension ou une exclusion peut être décidée directement, sans avertissement préalable. La mesure doit rester proportionnée aux faits.

La personne concernée est informée de la mesure et de son motif, ainsi que de sa durée lorsqu'il s'agit d'une suspension temporaire, sous réserve des limites légales et des informations nécessaires à la protection d'autres personnes.

Une personne concernée peut demander un réexamen à contact@genesis-reborn.fr. Les modalités d'information, les motifs communiqués et les éventuelles mesures urgentes doivent respecter les obligations applicables au service.

Note de préparation : la progression des sanctions et l'exception en cas de faits graves sont validées. Vérifier les mesures réellement disponibles et organiser leur notification et leur contestation avant publication. La durée d'une suspension doit être motivée et communiquée lors de la décision ; aucune durée uniforme ni échelle automatique n'est décidée ici. Aucun délai de réponse supplémentaire n'est promis pour les contestations de sanctions.

### Version Alpha et disponibilité

Le jeu évolue et peut rencontrer des anomalies ou des interruptions, notamment lors d'une maintenance. Aucun classement, niveau de progression ou disponibilité permanente n'est garanti. L'équipe cherche à préserver les données et à informer les joueurs des changements importants.

Note de préparation : toute politique de remise à zéro des univers ou de suppression de progression doit être décidée explicitement et annoncée avant publication de la clause correspondante. Le terme Alpha ne vaut pas autorisation générale de supprimer les données.

Ces informations ne suppriment ni les obligations légales de l'éditeur ni les droits des joueurs.

### Contenus et propriété intellectuelle

Les droits sur le jeu, ses textes, visuels, marques et logiciels appartiennent à leurs titulaires respectifs. Les licences et autorisations applicables restent valables. Ces CGU n'attribuent pas à l'éditeur des droits qu'il ne possède pas.

Vous conservez vos droits sur les contenus que vous transmettez. Vous autorisez leur traitement technique dans la mesure nécessaire à leur transmission, à leur affichage aux destinataires prévus et au traitement des signalements. Cette autorisation n'emporte aucune cession générale de propriété.

### Fermeture du compte et données personnelles

Vous pouvez demander la fermeture de votre compte à contact@genesis-reborn.fr. Cette demande est distincte de la déconnexion. Son traitement et le devenir des données suivent la politique de confidentialité et les obligations applicables.

Après 24 mois sans connexion au compte, sa fermeture peut être envisagée. Un avertissement est envoyé à l'adresse email associée au compte au moins 30 jours avant toute fermeture pour ce motif. Il indique comment conserver le compte : une reconnexion pendant ce préavis annule la procédure de fermeture pour inactivité. Le seuil de 24 mois ne déclenche pas, à lui seul, une suppression automatique.

Note de préparation : la fermeture sur demande, le suivi de la dernière connexion, l'avertissement pour inactivité, l'effacement ou la dissociation des messages, rapports et historiques et le traitement des sauvegardes doivent être organisés avant publication. Le préavis de 30 jours est validé ; le processus doit respecter ce délai et annuler la fermeture pour inactivité si le joueur se reconnecte. Aucun bouton de suppression ni mécanisme automatique n'est annoncé comme disponible.

### Modification des CGU et litiges

La version et la date d'effet des CGU sont indiquées sur cette page. Les changements substantiels sont portés à la connaissance des joueurs avant leur application. Une nouvelle acceptation est recueillie lorsque cela est nécessaire ; les modifications ne retirent pas rétroactivement des droits acquis.

En cas de difficulté, contactez d'abord contact@genesis-reborn.fr pour rechercher une solution. Le droit français s'applique sous réserve des règles impératives applicables, notamment à la protection des mineurs. Les juridictions compétentes sont déterminées par la loi, sans attribution exclusive imposée par ces CGU.

## 2 Mentions légales

### Site et contact

Genesis Reborn : https://genesis-reborn.fr.

Jeu de stratégie spatiale édité à titre particulier et actuellement accessible gratuitement.

Contact principal : contact@genesis-reborn.fr.

Contact secondaire : xdarkcaim@gmail.com.

### Éditeur et direction de publication

[MENTION_EDITEUR_ET_DIRECTION_PUBLICATION_A_VALIDER].

Note de préparation : le propriétaire souhaite utiliser la possibilité d'anonymat de l'éditeur non professionnel prévue à l'article 1-1 II de la LCEN. Il indique que l'hébergeur n'a pas reçu son identité réelle et ses coordonnées complètes : cette condition n'est donc pas remplie à ce stade. Aucune démarche auprès de l'hébergeur n'est incluse dans ce chantier. La présentation définitive de l'éditeur reste à résoudre avant publication ; la préparation des autres clauses se poursuit indépendamment. Ne pas collecter de coordonnées privées dans le dépôt, publier de faux nom ou présenter « Genesis Reborn » comme une société.

Cette possibilité d'anonymat pour les mentions légales ne règle pas à elle seule l'obligation d'identifier le responsable du traitement dans l'information RGPD. Ce point doit être résolu avant publication de la politique de confidentialité ; un pseudonyme n'est pas supposé suffisant.

### Hébergement

HOSTMYSERVERS SARL.

Adresse : 71 rue Francis de Pressensé, 69100 Villeurbanne, France.

Téléphone : 09 77 26 00 69.

Site : https://www.hostmyservers.fr.

Coordonnées relevées sur les mentions légales du prestataire le 7 novembre 2026. La localisation du serveur du jeu, de ses sauvegardes et des autres prestataires doit être confirmée séparément : la présentation commerciale du fournisseur ne prouve pas la localisation de chaque donnée de Genesis Reborn.

### Droits et contenus

Les textes, logiciels et visuels sont soumis aux droits de leurs titulaires et, le cas échéant, aux licences applicables. Pour signaler une atteinte à vos droits ou un contenu illicite, écrivez à contact@genesis-reborn.fr avec les informations permettant d'identifier le contenu concerné.

Les CGU, la politique de confidentialité et l'information relative aux cookies complètent cette page : [LIENS_DES_PAGES_PUBLIQUES].

## 3 Politique de confidentialité

Version proposée : [VERSION_CONFIDENTIALITE]. Date d'effet : [DATE_PUBLICATION].

### Qui s'occupe de vos données

Le responsable du traitement est [IDENTITE_DU_RESPONSABLE_ET_COORDONNEES_A_VALIDER], éditeur particulier de Genesis Reborn. Pour toute question ou demande sur vos données, contactez contact@genesis-reborn.fr ; en cas de difficulté, xdarkcaim@gmail.com.

### Données utilisées et raisons de leur utilisation

| Usage | Données concernées | Base juridique proposée à valider |
| --- | --- | --- |
| Création et gestion du compte | Adresse email, pseudonyme, empreinte sécurisée du mot de passe, confirmation d'adresse, préférences | Exécution du contrat d'utilisation, sous réserve de sa validité pour le joueur concerné |
| Fonctionnement du jeu | Colonies, progression, actions, ressources, flottes, rapports, classements et relations de jeu | Exécution du contrat d'utilisation |
| Messagerie | Contenu, expéditeur, destinataires ou guilde, dates d'envoi et de lecture | Exécution du service de messagerie demandé |
| Assistance et feedbacks | Titre, description, type, priorité, contexte de page, capture facultative, suivi et notes internes | Intérêt légitime à traiter les difficultés et améliorer le service, après évaluation des intérêts des joueurs mineurs |
| Sécurité et modération | État du compte, signalements, décisions et journaux d'administration ; données techniques à inventorier | Intérêt légitime à sécuriser le service et protéger les personnes ; obligations légales lorsqu'elles s'appliquent |
| Exercice des droits | Demande, éléments strictement nécessaires pour vérifier son auteur et réponse | Respect des obligations légales |

Le mot de passe est enregistré sous forme d'empreinte sécurisée et non en clair. Des jetons temporaires servent à confirmer l'adresse email ou à réinitialiser le mot de passe.

L'email, le pseudonyme et le mot de passe sont nécessaires pour créer un compte. Les captures jointes aux feedbacks sont facultatives. Évitez d'y inclure les données personnelles de tiers ; masquez les informations sans rapport avec le problème signalé.

Note de préparation : inventorier les journaux du serveur, les adresses IP, les éventuels outils externes et la future preuve de déclaration d'âge ou d'acceptation des CGU avant de finaliser cette liste. La confirmation d'email ne prouve pas l'âge. Une déclaration de lecture de la politique ne constitue pas un consentement général à tous les traitements.

### Qui peut recevoir les données

Les informations de jeu destinées aux autres joueurs, telles que le pseudonyme, les colonies et les classements, leur sont affichées selon les fonctionnalités du jeu. Les messages sont accessibles aux destinataires prévus ou aux membres de la guilde concernée.

Les personnes habilitées à l'administration et à la modération accèdent aux informations nécessaires à leurs missions. Les feedbacks et leurs captures sont accessibles à l'équipe autorisée ; la capture est également accessible à son auteur.

L'hébergeur HostMyServers intervient pour l'infrastructure. OVHcloud, avec l'offre Zimbra déclarée par l'éditeur, assure l'envoi des courriels automatiques du service. Les demandes adressées au contact secondaire Gmail sont traitées via cette messagerie, dont les conditions de traitement et les éventuels transferts doivent être documentés. Les autorités peuvent recevoir les données dans les cas prévus par la loi.

Note de préparation : les prestataires déclarés sont HostMyServers, OVHcloud/Zimbra et Gmail pour le contact secondaire. L'identité contractuelle précise des prestataires, la réception ou redirection de `contact@genesis-reborn.fr` et les garanties de traitement restent à vérifier sur les offres réellement utilisées. Le propriétaire déclare ne pas utiliser de statistiques, publicité, Cloudflare ou contenus externes intégrés.

### Localisation et transferts

[LOCALISATION_SERVEUR_SAUVEGARDES_EMAIL_ET_CONTACT]. Tout transfert hors de l'Espace économique européen doit être identifié et ses garanties précisées lorsqu'il existe. Aucune absence de transfert n'est affirmée sur la seule base de l'hébergement du serveur en France.

Note de préparation : le propriétaire ne connaît pas encore la localisation du serveur ni des sauvegardes. Le pays de traitement de son offre OVHcloud/Zimbra et les conditions applicables au contact Gmail restent également à vérifier. Aucun pays ne doit être déduit du seul nom du fournisseur.

### Conservation

Les durées suivantes sont retenues comme objectifs pour les futurs textes. Leur mise en œuvre et les éventuelles obligations particulières doivent être vérifiées avant publication. Les catégories encore non résolues sont signalées séparément.

| Catégorie | Durée ou critère retenu pour le brouillon |
| --- | --- |
| Compte et progression | Pendant l'utilisation du compte ; après 24 mois sans connexion, fermeture envisageable avec avertissement préalable d'au moins 30 jours ; une reconnexion pendant le préavis annule cette procédure |
| Données ordinaires après fermeture | Suppression des données devenues inutiles lors de la fermeture effective, sans délai supplémentaire par défaut ; examiner séparément les données nécessaires à d'autres finalités et les exceptions légales justifiées |
| Messages privés et de guilde | 12 mois après l'envoi ; un extrait nécessaire à un signalement suit la durée justifiée du dossier concerné |
| Rapports de jeu consultables | 12 mois après la fin de l'opération ; à compter de la création du rapport lorsqu'il est immédiatement final. Préserver les données encore nécessaires au fonctionnement du jeu et examiner séparément les éléments nécessaires à un dossier ouvert |
| Feedbacks et notes de suivi | Pendant le traitement, puis 12 mois après clôture |
| Captures jointes aux feedbacks | Pendant le traitement, puis 3 mois après clôture, sous réserve d'une nécessité distincte documentée dans un dossier encore ouvert |
| Journaux de sécurité et d'administration | 6 mois après l'événement, sous réserve des obligations applicables ; inventorier séparément les autres journaux techniques et de connexion |
| Dossiers de sanctions | Pendant la mesure et les contestations en cours, puis 12 mois après leur clôture, sous réserve d'une nécessité distincte documentée |
| Sauvegardes ordinaires | Objectif de 14 jours de conservation glissante à vérifier ; réappliquer les suppressions après restauration avant remise en service. La politique ne peut être publiée comme une limite effective tant que l'exception de la dernière archive et les copies externes ne sont pas résolues |
| Preuves d'acceptation des CGU | Pendant la vie du compte puis 5 ans après fermeture effective, en archive restreinte et limitée au nécessaire ; examen complémentaire requis pour les mineurs avant de finaliser cette règle |
| Demandes relatives aux données personnelles | Pendant le traitement puis trace minimale pendant 3 ans après clôture ; supprimer les pièces devenues inutiles au plus tard 3 mois après clôture, sous réserve d'une nécessité distincte justifiée. Supprimer un éventuel justificatif d'identité dès qu'il n'est plus nécessaire à sa vérification |

Les liens de confirmation d'email expirent après 24 heures et les liens de réinitialisation après une heure. L'expiration d'un lien ne prouve pas l'effacement de son enregistrement : la purge de ces enregistrements doit être définie et vérifiée.

#### Justifications et mise en œuvre des objectifs validés

Note de préparation : les valeurs du tableau suivant ont été validées par le propriétaire le 7 novembre 2026, uniquement comme objectifs dans les brouillons. Ce sont des choix de fonctionnement pour l'Alpha, pas des délais légaux universels. Elles sont reprises dans le tableau de la future politique et n'activent aucune purge. Leurs justifications, les obligations sectorielles éventuellement applicables et les possibilités techniques doivent être examinées avant publication.

| Catégorie | Objectif validé pour le brouillon | Justification et limites |
| --- | --- | --- |
| Messages privés et de guilde | 12 mois après l'envoi | Limiter l'historique courant. Un extrait faisant l'objet d'un signalement peut suivre la durée distincte et justifiée du dossier de modération ; ne pas conserver toutes les conversations pour ce seul motif |
| Feedbacks et notes de suivi | Pendant leur traitement, puis 12 mois après clôture | Permettre le suivi d'un problème récurrent. Conserver ensuite une synthèse technique sans données personnelles seulement si l'anonymisation est réelle |
| Captures jointes aux feedbacks | Pendant leur traitement, puis 3 mois après clôture | Réduire la conservation de données incidentes présentes dans les images. Examiner séparément les captures nécessaires à un dossier encore ouvert |
| Journaux de sécurité et d'administration | 6 mois après l'événement | Rechercher des incidents et tracer les interventions, avec accès restreint. Inventorier les journaux et vérifier les obligations particulières de conservation avant de retenir cette valeur ; ne pas appliquer ce délai sans distinction à tous les journaux de connexion |
| Dossiers de sanctions | Pendant la mesure et les contestations en cours, puis 12 mois après leur clôture | Permettre un réexamen et le suivi des récidives ; limiter les pièces au nécessaire. Les éventuelles exceptions pour contentieux doivent être motivées et limitées |
| Sauvegardes ordinaires du jeu | Cible de 14 jours de conservation glissante | Cohérence avec le paramètre par défaut du projet, à confirmer pour chaque copie et prestataire. La dernière archive est conservée par le script même si elle dépasse le seuil ; cette exception doit être résolue avant d'annoncer une limite stricte de 14 jours |
| Données ordinaires d'un compte fermé | Supprimer les données devenues inutiles lors de la fermeture effective, sans période supplémentaire de conservation par défaut | Prévoir un traitement séparé des messages, rapports, dossiers de modération, preuves et données légalement nécessaires. Une demande d'effacement reste examinée individuellement, selon les délais et exceptions applicables |

Les objectifs pour les rapports de jeu consultables, les preuves d'acceptation des CGU et les demandes d'exercice des droits sont également validés pour les brouillons et détaillés ci-dessous. Les dépendances avec les autres historiques de jeu partagés et la dissociation des comptes doivent être examinées avant mise en œuvre. Ne pas promettre de supprimer des rapports utiles à d'autres joueurs sans avoir examiné ces dépendances et les règles de jeu.

Remplacer un pseudonyme par « compte supprimé » ne garantit pas l'anonymisation : les messages, captures, coordonnées de jeu ou croisements d'historiques peuvent encore identifier une personne. Les données qui restent identifiantes gardent une durée et une justification propres.

En cas de restauration d'une sauvegarde, prévoir la réapplication des suppressions déjà effectuées avant remise en service. Une sauvegarde doit rester réservée à la reprise après incident et ne pas devenir une archive librement consultable des données supprimées.

Constat limité au dépôt : `scripts/db-backup.sh` utilise `BACKUP_RETENTION_DAYS` avec la valeur par défaut `14`, documentée dans `docs/SAUVEGARDES.md`. `scripts/backup-tools.py` exclut la dernière archive vérifiée de la rotation. Les paramètres du planificateur, les copies externes et la rotation en production n'ont pas été consultés. Ces scripts ont été lus, pas exécutés.

#### Objectifs complémentaires validés pour les rapports et les preuves

Note de préparation : objectifs validés par le propriétaire le 7 novembre 2026, uniquement pour les brouillons. Les valeurs sont reprises dans le tableau de la future politique avec leurs réserves, notamment pour les mineurs ; aucune intégration au site ni purge n'est autorisée par cette validation.

| Catégorie | Objectif validé et point de départ | Périmètre et justification |
| --- | --- | --- |
| Rapports de combat, d'espionnage et de transport consultables | 12 mois après la fin de l'opération ; pour une opération produisant immédiatement son rapport final, à compter de la création du rapport | Permettre la consultation et le traitement des contestations courantes sans historique nominatif illimité. Ne pas purger une opération encore en cours ni les données nécessaires à la progression, aux flottes ou aux calculs du jeu. Extraire seulement les éléments nécessaires lorsqu'un dossier de modération ou un litige justifie une conservation distincte |
| Preuves d'acceptation des CGU | Pendant la vie du compte, puis 5 ans après sa fermeture effective, en archive à accès restreint | Conserver uniquement une référence permettant de rattacher la preuve au joueur, la version du texte accepté, la date et l'heure et la trace de l'action d'acceptation. Ne pas conserver l'intégralité du profil, l'historique de jeu ni systématiquement l'adresse IP pour cette preuve. Les versions des textes peuvent être archivées séparément sans données de joueur |
| Demandes relatives aux données personnelles | Dossier pendant le traitement, puis trace minimale pendant 3 ans après clôture ; supprimer les pièces de travail devenues inutiles au plus tard 3 mois après clôture, hors nécessité distincte justifiée | Conserver dans la trace la référence de la demande, les dates, son objet, les mesures prises et les éléments nécessaires pour établir la réponse. Éviter de conserver un export complet de données pour prouver qu'il a été remis. Un justificatif d'identité exceptionnellement nécessaire est supprimé dès que sa vérification n'en nécessite plus la conservation, sans attendre 3 mois ou 3 ans |

Le seuil de 12 mois des rapports vise les comptes rendus consultables et ne fixe pas la durée de toutes les données de jeu sous-jacentes. La fermeture d'un compte nécessite un examen distinct de ses données personnelles même si les autres joueurs ont encore accès à un rapport partagé. Remplacer simplement le pseudonyme ne garantit pas l'anonymisation.

La conservation des preuves vise une finalité probatoire limitée ; le délai de 5 ans est proposé en référence au contexte de la prescription civile de droit commun et n'est ni une obligation générale de conservation ni une garantie de couvrir tous les recours. L'article 2224 du Code civil ne fait pas systématiquement courir la prescription à la fermeture du compte. L'article 2235 prévoit notamment une suspension à l'égard des mineurs non émancipés : leur accueil impose donc un examen complémentaire avant de présenter cette durée comme définitive. Une éventuelle prolongation doit être précisément motivée et ne pas conduire à garder tout le compte.

Les 3 ans des traces de demandes sont un choix proposé pour démontrer leur traitement, pas un délai de réponse ni un délai légal universel. Le délai de réponse reste celui décrit dans la section suivante. Un contentieux ou une obligation applicable peut justifier un gel ciblé, documenté et réexaminé ; il ne doit pas repousser indistinctement toutes les purges.

Ces trois règles nécessitent une vérification des dépendances et un dispositif d'archivage, de contrôle d'accès et d'effacement avant publication. Aucune table de preuve d'acceptation ni fonctionnalité nouvelle de gestion des demandes n'est annoncée comme déjà disponible.

### Vos droits

Selon les conditions prévues par le RGPD, vous pouvez demander l'accès à vos données, leur rectification, leur effacement, la limitation du traitement, vous opposer à certains traitements et demander la portabilité lorsqu'elle s'applique. Lorsqu'un traitement repose sur votre consentement, vous pouvez le retirer pour l'avenir.

Écrivez à contact@genesis-reborn.fr en indiquant votre demande et les éléments permettant de retrouver votre compte. Une vérification adaptée peut être nécessaire pour éviter de communiquer vos données à un tiers ; aucun justificatif d'identité ne doit être demandé systématiquement.

Une réponse est apportée en principe dans un mois. Ce délai peut être prolongé dans les cas prévus par le RGPD, avec information sur les raisons. Certains droits ne conduisent pas à effacer toutes les données, notamment lorsqu'une obligation légale ou les droits d'autres personnes justifient une conservation limitée.

Vous pouvez adresser une réclamation à la CNIL : https://www.cnil.fr/fr/plaintes.

### Joueurs mineurs

L'inscription est réservée aux personnes de 15 ans ou plus. L'information sur les données doit rester compréhensible par les joueurs mineurs. Les parents peuvent contacter l'éditeur pour une demande concernant le compte de leur enfant ; leur qualité et la demande sont examinées de manière proportionnée, dans le respect de l'intérêt et des droits de l'enfant.

Note de préparation : organiser le traitement des demandes des parents et des signalements de comptes de moins de 15 ans. Ne pas déduire de la seule limite à 15 ans que tout mineur peut conclure sans condition le contrat d'utilisation.

## 4 Cookies et connexion

Cette page décrit les traceurs utilisés pour faire fonctionner Genesis Reborn. Les durées côté navigateur et côté serveur ont des fonctions différentes.

| Traceur ou mécanisme | Utilité | Durée et commande utilisateur |
| --- | --- | --- |
| Cookie de session, nom à relever sur la production | Retrouver la session de connexion et protéger les formulaires | Cookie de session du navigateur, sous réserve de sa restauration par celui-ci ; session invalidée côté serveur après 24 heures sans requête au service |
| `REMEMBERME` | Retrouver la connexion lorsque la session a expiré ou que le navigateur est rouvert | 30 jours lors de son émission, uniquement si la case « Se souvenir de moi » est cochée ; supprimé à la déconnexion |
| Protection CSRF, si son mécanisme utilise un cookie pour le formulaire concerné | Empêcher les soumissions non autorisées | Cookie technique temporaire ; mécanisme et durée réellement appliqués à relever sur la production |

La session et la protection des formulaires répondent à des besoins techniques. La mémorisation de connexion est facultative et demandée en cochant la case correspondante. Une mémorisation valide peut reconnecter le joueur après les 24 heures d'inactivité de sa session. Sur un appareil partagé, utilisez la déconnexion à la fin de votre utilisation.

Vous pouvez également supprimer les cookies depuis les réglages du navigateur. Bloquer les cookies nécessaires peut empêcher la connexion ou certaines fonctions du service.

Note de préparation : le propriétaire confirme ne pas utiliser de statistiques de visites, publicité, Cloudflare ou contenus externes intégrés. Aucun outil publicitaire ou de mesure d'audience n'a été identifié dans les fichiers examinés ; cela ne constitue pas un inventaire du site déployé, de son proxy ou de ses services tiers. Relever les traceurs effectifs avant publication. Les cookies strictement nécessaires peuvent être exemptés de consentement ; un éventuel traceur non nécessaire doit être examiné séparément et, si requis, bloqué avant le consentement. Ne pas afficher un bandeau « tout accepter » par défaut sans finalités correspondantes.

## 5 Points à résoudre avant intégration

| Sujet | État ou information attendue |
| --- | --- |
| Contacts | Les deux adresses sont fournies pour affichage ; `contact@genesis-reborn.fr` est le contact principal et Gmail le contact secondaire |
| Éditeur non professionnel | Présentation définitive non résolue ; aucune démarche auprès de l'hébergeur dans ce chantier. L'option d'anonymat n'est pas tenue pour validée ; ne pas enregistrer de coordonnées privées dans le dépôt |
| Responsable du traitement | Résoudre l'identification exigée par le RGPD avant de finaliser une présentation publique préservant l'identité personnelle |
| Hébergement | Localisation du serveur et des sauvegardes inconnue du propriétaire et laissée à compléter ; aucun contact de HostMyServers n'est prévu dans ce chantier et aucun pays n'est présumé |
| Courriels | Envoi déclaré via OVHcloud/Zimbra. Vérifier l'offre, sa localisation et le service qui reçoit ou relaie `contact@genesis-reborn.fr`, notamment un éventuel transfert vers Gmail ; aucune clé ou mot de passe n'est nécessaire |
| Outils externes | Absence de statistiques, publicité, Cloudflare et contenus externes intégrés déclarée par le propriétaire ; reste le relevé ciblé des requêtes et cookies réellement déployés |
| Conservation | Objectifs du tableau validés pour les brouillons, y compris rapports consultables, preuves de CGU et demandes de droits. Préparer leur mise en œuvre, vérifier les obligations applicables et distinguer expiration, archivage, suppression et anonymisation. Restent l'examen des mineurs pour les preuves de CGU, les dépendances avec les historiques partagés et la réalité technique des durées, dont les sauvegardes |
| Règles des comptes | Un compte par joueur et par univers et interdiction du jeu automatisé validés, avec préservation des outils d'accessibilité ; déterminer l'information des comptes existants et la date d'effet avant application |
| Modération | Progression avertissement, suspension, exclusion validée, avec mesure directe possible en cas de faits graves et décision humaine. Préparer la notification, les durées motivées et le réexamen ; le partage de compte et l'exploitation de failles restent à préciser, sans ajouter de règle par défaut |
| Minorité et CGU | Définir le parcours 15 ans minimum, la preuve minimale d'acceptation/version, la gestion des moins de 15 ans et les demandes parentales |
| Droits et fermeture | Préparer une procédure réalisable d'accès et d'effacement, incluant messages, rapports, captures et sauvegardes ; ne pas annoncer un automatisme inexistant |
| Droits sur les contenus | Confirmer les droits et licences des textes, images, logos et logiciels, sans changer les fichiers d'identité |
| Intégration future | Relire et valider les textes complétés avant toute création de route publique, lien en pied de page ou changement du formulaire d'inscription |

Le site ne doit pas être présenté comme conforme sur la seule base de ces textes. Les décisions consignées dans ce brouillon ne modifient pas encore le fonctionnement du jeu ni les conditions effectivement proposées aux comptes existants. Lors de leur intégration, synchroniser les documents de règles et de décisions sans écraser les travaux d'autres chantiers.

## 6 Sources et vérifications de préparation

Références consultées le 7 novembre 2026 :

- [LCEN, article 1-1, dont l'option des éditeurs non professionnels](https://www.legifrance.gouv.fr/codes/section_lc/JORFTEXT000000801164/LEGISCTA000006117684/).
- [CNIL, exemples de mentions d'information](https://www.cnil.fr/fr/passer-laction/rgpd-exemples-de-mentions-dinformation).
- [CNIL, droits des personnes](https://www.cnil.fr/fr/passer-laction/les-droits-des-personnes-sur-leurs-donnees).
- [CNIL, détermination des durées de conservation](https://www.cnil.fr/fr/passer-laction/les-durees-de-conservation-des-donnees).
- [CNIL, distinction entre anonymisation et pseudonymisation](https://www.cnil.fr/fr/lanonymisation-des-donnees-un-traitement-cle-pour-lopen-data).
- [Code civil, article 2224, prescription de droit commun](https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000019017112).
- [Code civil, article 2235, notamment la suspension à l'égard des mineurs non émancipés](https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000019017347).
- [CNIL, capacité d'agir des mineurs en ligne](https://www.cnil.fr/fr/recommandation-1-encadrer-la-capacite-dagir-des-mineurs-en-ligne).
- [CNIL, cookies et traceurs](https://www.cnil.fr/fr/cookies-et-autres-traceurs/que-dit-la-loi).
- [HostMyServers, coordonnées publiées](https://www.hostmyservers.fr/mentions).

Lecture ciblée du dépôt : formulaire et service d'inscription, contrôleur de profil, données et accès des feedbacks, messages, services de confirmation et réinitialisation, configuration de session et de mémorisation, suivi d'inactivité, protection CSRF, règles et décisions existantes. Aucun secret de configuration ni serveur de production n'a été consulté. Les déclarations sur les prestataires reposent sur les réponses du propriétaire et les coordonnées publiques de HostMyServers, sans vérifier son compte client.

Complexité de préparation : 3/5. Principal risque : publier un engagement ou une garantie non appliqué par le service. La revue a donc conservé les informations inconnues sous forme de champs à résoudre. Les tests applicatifs ne sont pas pertinents pour ce seul document ; ils seront nécessaires lors de l'intégration des pages et du parcours d'inscription.

## Relecture des quatre pages le 9 décembre 2026

| Page | Écart entre la page publique et l’aperçu administrateur | Qui doit le trancher avant publication |
| --- | --- | --- |
| Mentions légales | La page publique situe le serveur et les sauvegardes en France. Le brouillon indique que leur localisation reste inconnue. Les coordonnées de publication de l’éditeur restent à compléter. | L’éditeur confirme les coordonnées publiables et la localisation à partir de ses justificatifs d’hébergement. |
| CGU | Le brouillon prévoit un âge minimum, une acceptation à l’inscription et une version datée. La page publique présente les conditions provisoires. | L’éditeur décide de la version et de la date, puis le responsable technique vérifie le parcours d’inscription et la preuve d’acceptation. |
| Confidentialité | La page publique présente les durées comme en cours d’inventaire. Le brouillon chiffre les objectifs pour les comptes, les rapports et les demandes. Il reste à vérifier les durées effectivement appliquées et les lieux de traitement. | L’exploitant relève la configuration et les traitements de production. L’éditeur valide les finalités, les durées et les coordonnées après ce relevé. |
| Cookies | Les deux pages décrivent la mémorisation de connexion pendant 30 jours. La page publique mentionne Google Fonts. Le brouillon attend le relevé des traceurs et la vérification des services tiers en production. | L’exploitant relève les cookies, leurs durées et les requêtes vers des tiers. L’éditeur valide le texte à publier. |

## Acceptation à l’inscription

Le 10 décembre 2026, le propriétaire a retenu une information sur le seuil de 15 ans et une case distincte pour accepter les CGU. L’inscription ne demande ni date de naissance ni attestation d’âge. Le texte [alpha-1](../app/templates/legal/terms/alpha-1.html.twig) a été validé par le propriétaire le 10 décembre 2026. Il est consultable dans `/admin/juridique/cgu`, au-dessus du brouillon historique.

L’accord sur le texte est acquis. Laisser `REGISTRATION_TERMS_VERSION` vide jusqu’à la préparation de chaque instance. Sur une base existante, vérifier une sauvegarde et obtenir l’autorisation d’appliquer la migration `Version20261210110000` sur l’instance concernée. Configurer ensuite `REGISTRATION_TERMS_VERSION=alpha-1` et recharger l’application. Vérifier la version sur `/cgu` et la case décochée avec son lien sur `/inscription`. Le serveur refuse une case absente ou une version périmée. Une valeur de configuration inconnue signale une erreur.

La preuve contient l’identifiant du compte, la version exacte du texte et l’instant UTC. Elle est enregistrée avec le compte dans la même transaction, sans adresse IP. La suppression physique du compte supprime la ligne associée. Aucun accord rétroactif n’est attribué. Conserver le gabarit d’une version déjà acceptée et créer un nouvel identifiant pour toute modification de ses clauses. Pour suspendre les nouvelles collectes, vider la configuration et recharger l’application. Les preuves existantes restent en base.

La vérification des coordonnées auprès de l’hébergeur et le relevé des tâches et de la copie hors site du VPS attendent le retour de l’exploitant. Ces contrôles sont indépendants de la préparation du formulaire.
