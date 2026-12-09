# Messagerie : raccourci et Markdown

## Recherche

Le filtre « Auteur ou interlocuteur » accepte le nom affiché dans le fil, y compris celui d’un empire oublié. Après l’effacement du lien avec le compte, le filtre peut retrouver « Empire oublié ». La recherche respecte l’accès aux conversations. Si la période saisie est invalide, les formulaires Messages et Rapports conservent les autres champs pour permettre de corriger la date.

## Images et mise en forme dans les conversations

Dans un MP, le canal de guilde ou le canal Global, sélectionnez du texte puis choisissez une icône au-dessus du champ de rédaction. Survolez une icône pour lire son nom (Gras, Italique, Liste, Citation, Code ou Lien). Pour un lien, remplacez l’adresse sélectionnée. Collez une capture dans le champ ou utilisez l’icône de paysage **Joindre une image**. L’aperçu peut être retiré avant l’envoi. Cliquer sur la miniature reçue ouvre l’image en grand.

Le serveur accepte une image PNG, JPEG ou WebP de 2 Mio et 9 millions de pixels maximum par message, seule ou accompagnée de texte. Il décode l’image puis conserve ses pixels en WebP dans la sauvegarde SQL. La migration `Version20261201213000` ajoute la table des pièces jointes et leur empreinte. Les fils chargent les images à la demande. Chaque lecture vérifie les droits du canal et le statut de modération. Une image reprise avec le même formulaire participe au contrôle des doubles envois.

## Transmissions du Centre de commandement

### Associer le compte de production après livraison

1. Faire vérifier la sauvegarde et obtenir l’autorisation d’appliquer la migration `Version20261201160000` sur la base de production. Elle prépare une association vide et une clé unique pour les reçus du journal administratif.
2. Avec un compte administrateur actif, ouvrir **Administration → Animation → Transmissions du Centre de commandement** (`/admin/transmissions`).
3. Choisir **Désigner le compte officiel**, rechercher le pseudo du compte qui a déjà envoyé les MP et vérifier son numéro de compte dans les résultats. Le numéro correspond à celui de la fiche **Administration → Joueurs et modération → Joueurs**. Sélectionner la ligne voulue puis **Désigner ce compte**. Le pseudo peut changer ensuite, l’association utilise le numéro du compte.
4. Vérifier le compte affiché en haut de la page, puis le classement dans un univers où le Centre participe. La désignation suffit pour retirer ses rangs. Les fils privés restent accessibles depuis la messagerie et le profil. Une nouvelle désignation remplace la précédente. Un ancien Centre absent du dernier relevé retrouve ses rangs au prochain relevé.

### Préparer et confirmer un envoi

La page dédiée regroupe le choix des destinataires, le texte libre (2 000 caractères) et la désignation du compte. Pour un envoi ciblé, ouvrir **Un joueur précis**, rechercher son pseudo et sélectionner explicitement le compte. Pour une diffusion collective, choisir **Tous les joueurs**. Rédiger le MP, ouvrir **Voir l’aperçu** et vérifier l’expéditeur, la portée, le texte et les effectifs. **Modifier le message** conserve la saisie. Dans une même session, le dernier aperçu préparé remplace le brouillon précédent.

Un compte actif reçoit un seul MP. Sa participation courante a priorité dans un univers accessible où le Centre et le joueur contrôlent chacun un empire. Le repli utilise la participation éligible de plus petit identifiant. Le Centre est exclu des destinataires. Un compte suspendu ou sans boîte éligible compte parmi les injoignables. L’aperçu d’un joueur injoignable explique le résultat et seul un aperçu comportant un destinataire joignable propose **Confirmer l’envoi**.

La confirmation revérifie les droits, le Centre et les boîtes. Si leur sélection a changé, revenir à l’aperçu avec le texte conservé. L’envoi est synchrone. Les MP, les notifications, l’outbox et le reçu sont validés ensemble. Recharger le résultat ou rejouer sa confirmation retrouve le même reçu. En cas d’interruption, rouvrir l’URL de l’aperçu avec le même administrateur pour retrouver le résultat d’un envoi validé. Préparer un nouveau message constitue un nouvel envoi.

Dans **Administration → Exploitation → Journal des actions**, `command_centre_designated` trace la désignation. `command_transmission_sent` indique l’auteur, la date, le compte expéditeur, la portée, le numéro du destinataire ciblé et les effectifs envoyés et injoignables. Le texte privé se lit dans la conversation des participants.

## État du lot — 14 novembre 2026

Lot 4 sur feature/messagerie-markdown, depuis dev 2170607 après fusion autorisée
de la [PR #61](https://github.com/c41m07/genesis-reborn/pull/61).
Ses cinq jobs quality réussissent sur 6389774 : 952 tests PHP, 13 Python,
194 parcours navigateur ; GitGuardian est classé par le propriétaire comme
identifiant de test (skipped), sans réécriture d’historique. La protection de
dev impose PR et cinq jobs quality, y compris aux administrateurs.

Complexités : raccourci et doublons 3/5, Markdown sécurisé 4/5, historique et
migration 3/5. PR #62 fusionnée avec autorisation vers dev le 14 novembre 2026,
commit bc4930ac94eec19101f37b0a3691f375ce1fd9ce. Les cinq jobs quality et
GitGuardian réussissaient sur son dernier commit b3686bb : 988 tests PHP /
212 335 assertions, 13 Python et 198 parcours navigateur (exécution 43612536974).
Aucune application des migrations à la base habituelle ni livraison Alpha.
Les modifications préexistantes de docs/PARCOURS_UI_UX.md et l’état de
app/assets/controllers.json restent hors du lot.

## Comportement validé

Messages privés, guilde et Global : Ctrl + Entrée envoie, Entrée ajoute une
nouvelle ligne et le bouton Envoyer fonctionne aussi sans JavaScript.
Composition IME et répétition de touche ne déclenchent pas d’envoi. La validation
native reste exécutée ; le bouton est bloqué pendant l’envoi et réactivé au
retour d’une page conservée par le navigateur.

Seuls les nouveaux messages du service utilisent Markdown : gras, italique,
listes, citations, code et liens HTTP/HTTPS absolus. Titres, tableaux et autres
extensions ne sont pas activés. Le HTML reste du texte échappé et les images
Markdown se réduisent à leur libellé, sans chargement distant. Les autres
protocoles et destinations relatives ne créent aucun lien. Les liens sont
signalés au navigateur comme contenu utilisateur et sans référent.

Les anciens messages conservent caractères Markdown, espaces et sauts de ligne
en texte simple. Le format est décidé par le serveur. Les aperçus de guilde
et de recherche restent du texte échappé, avec leurs limites existantes ; la
lecture complète repliable d’un résultat long utilise le même rendu sécurisé
que la conversation. La modération montre le texte source échappé et la
recherche porte sur cette source.

## Présentation L7E A — 18 novembre 2026

La page 36 A validée conserve les deux panneaux et les couleurs des bulles
existantes. Les contacts sont à gauche sur grand écran et au-dessus de l’échange
jusqu’à 1 050 px, dans une zone défilante de 220 px maximum. La zone de rédaction
reste dans le panneau de conversation ; le contrôleur de fil utilise ce même seuil
pour amener la saisie dans la fenêtre à l’ouverture sur tablette et téléphone.

Les liens de recherche sont regroupés sous le titre. La recherche dédiée conserve
ses filtres, sa pagination et sa lecture sans marquage ; son lien Messagerie retourne
vers le privé sélectionné ou le canal de guilde/Global recherché. L’actualisation des
contacts conserve le contrôleur existant : elle ne remplace ni le fil ni le formulaire.
Elle ne fournit pas de brouillon persistant après navigation ou échec serveur.

## Sécurité et données

Ajout de league/commonmark autorisé explicitement : version verrouillée 2.10.7,
plancher ^2.10.7 ; cinq nouveaux paquets, aucun paquet préexistant mis à niveau.
Parseurs et renderers explicitement limités au sous-ensemble autorisé, HTML
échappé, liens dangereux refusés, imbrication limitée à 20 niveaux et délimiteurs
à 100 par ligne. La limite existante de 2 000 caractères est conservée et un
texte UTF-8 invalide est refusé avant rendu. Voir les
[consignes de CommonMark](https://commonmark.thephpleague.com/2.x/security/).

Chaque formulaire porte un UUID non secret. Sous les verrous et transactions
existants, le serveur revérifie les droits puis reconnaît une répétition
identique du même expéditeur : aucun nouveau message, notification ou
consommation de limite d’envoi. Réutiliser le formulaire pour une autre
destination, un autre canal ou contenu est refusé. Deux formulaires distincts
peuvent envoyer volontairement le même texte. CSRF, isolation des univers,
droits des guildes, compteurs et notifications existants sont conservés. Le jeton
CSRF de chaque envoi est lié à l’empire d’ouverture : changer d’univers dans un
autre onglet rend ce formulaire périmé, au lieu d’envoyer vers le nouveau contexte.

Version20261114151245 ajoute à social_message le format (plain par défaut),
l’identifiant nullable et un index unique par expéditeur/soumission, sans
réécrire le contenu historique. Migration créée seulement : sur base existante,
application après autorisation explicite et sauvegarde vérifiée. Code et
schéma doivent être livrés ensemble : les requêtes ORM des messages exigent les
nouvelles colonnes. La migration du lot 3 reste aussi non appliquée à la base
habituelle.

## Vérifications et reprise

Vérifications locales ciblées réussies :

- 134 tests PHP élargis / 1 586 assertions, puis compléments du contrôleur : 140 tests distincts. Dernière reprise contrôleur/Global après liaison CSRF à l’empire : 24 tests / 127 assertions. Rendu et protocoles, UTF-8 invalide, CSRF, univers, soumissions répétées et changées, notifications, limites, recherche, identités oubliées et persistance.
- 16 parcours navigateur distincts réussis après reprises : privé/guilde/Global, bouton sans JavaScript, modération, recherche/non-lus, simulateur, compositions, classement et conversations. Le sélecteur du contrôle de typographie suit le conteneur Markdown et conserve l’exigence de 13 px.
- Clavier, composition IME, répétition de touche, nouvelle ligne, blocage pendant envoi et nombre exact de messages vérifiés. Contrôles axe ciblés en clair/sombre et à 320/390/1440 px. Deux contrastes de messagerie corrigés en clair (dates et conversation active) ; les assertions sont conservées.
- Compilation des assets, validation Compose, lint Twig (159 templates), lint du conteneur, syntaxe PHP/JavaScript, JSON du wiki et Composer validate réussis.
- Mapping Doctrine validé avec --skip-sync : la base habituelle n’est pas synchronisée. Le test de migration vérifie sur base isolée qu’un contenu antérieur reste intact et plain, puis que le schéma obtenu correspond aux entités. Ce bilan ne constitue pas un make lint complet sur la base habituelle.

Le premier scénario de double envoi retenait une réponse réseau tout en attendant
sa navigation. Cette simulation a été remplacée par un vrai Ctrl + Entrée puis
des tentatives simultanées dans le navigateur ; tous les contrôles de contenu,
d’état du bouton et de quantité restent présents. Ce bilan décrit les contrôles
locaux ciblés ; la suite locale complète n’a pas été relancée. Consulter la PR
associée pour le résultat courant de la CI GitHub sur sa dernière version.

PHP utilise uniquement database-test/genesis_v2_test ; le navigateur utilise son
projet jetable. Le test de migration part d’une table antérieure avec un message
existant et contrôle l’intégrité du contenu et son format texte.

Les captures réelles en clair/sombre, à 320 et 1440 px, ont été examinées.
Le parcours privé complémentaire repasse, avec l’aide Markdown ouverte/fermée au
clavier et contrôlée par axe, sans débordement. Ces vérifications ciblées ne
constituent pas un audit de conformité RGAA.

Publication et PR en brouillon autorisées par le propriétaire. Avant fusion :
CI complète réussie sur la dernière version, puis accord explicite.

## Fichiers principaux

- Contrôleur SocialMessageController, service SocialMessageService et entité SocialMessage.
- MessageMarkdownExtension, MessageLinkRenderer et filtre Twig SocialMessageExtension.
- Contrôleur navigateur message_compose, templates messages/message_search et styles messaging.
- Migration Version20261114151245, Composer et son verrou.
- Tests SocialMessageSubmissionTest, SocialMessageExtensionTest et message-markdown.spec.mjs.
- README, règles, décisions, index, feuille de route, guide de déploiement et wiki ; suivi du lot 3 actualisé après sa fusion.
