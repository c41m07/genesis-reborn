# Messages en échec

Dans **Administration → Exploitation → Messages en échec**, le compteur totalise les tâches enregistrées à examiner et, pendant la transition, les livraisons prêtes de l’ancienne file. La page affiche séparément le nombre de résultats filtrés. Une publication incertaine reste à examiner. Un transfert interrompu ou un relevé impossible affiche « Compteur indisponible ».

### Lire et décider

La liste pagine par groupes de 25 en SQL. Statut, type Messenger, transport d’origine, référence numérique et période de l’échec dans le fuseau de l’administrateur peuvent se combiner. Les dates suivent le fuseau des préférences. La période inclut le dernier jour choisi, y compris au changement d’heure. Les dates d’échec et d’inscription au registre ont des origines distinctes. Un échec ancien peut arriver au registre aujourd’hui. La classe et le texte de l’erreur proviennent d’une liste de valeurs admises. Une information absente reste inconnue.

- **Encore pertinent.** Une flotte doit encore arriver avec le même jeton dans un univers accessible, ou une édition Avent consolidée peut encore recevoir le relevé demandé. Le message doit venir de `async`.
- **Obsolète.** La flotte a terminé sa mission ou changé de jeton. L’édition a déjà son relevé ou sa date de fermeture est passée.
- **À vérifier.** La cible manque, l’échéance est future, l’univers est fermé ou le message n’autorise pas une capture tardive.
- **Diagnostic indisponible.** Les autres familles restent consultables et archivables. Leur relance exige un contrôle métier spécifique avant de devenir disponible.

« Retenter » réserve le message choisi, revérifie l’administrateur et la cible sous verrou, puis attend la confirmation AMQP. « Remis en file » confirme cette étape. « Traité par le worker » signifie que le gestionnaire a rendu la main, y compris si un autre événement avait déjà produit l’effet. Un nouvel échec définitif ouvre une autre ligne avec le numéro du message parent. Si la publication reste incertaine, actualiser la page, examiner la cible puis utiliser « Reprendre la publication » si elle est encore pertinente. Les publications de reprise portent le même reçu. Le worker les sérialise et relit le reçu avant le handler. Les transactions et contrôles métier assurent le rejeu lorsqu’une interruption survient entre l’effet métier et son reçu.

« Retirer » exige un motif prédéfini et une confirmation portant le numéro du message. L’archivage conserve le diagnostic observé et supprime la copie de travail. Une livraison ultérieure portant un reçu archivé est ignorée. L’accès exige un administrateur actif avec la capacité d’exploitation globale `FAILED_TASKS`. Les POST utilisent un CSRF propre à l’action et au message. Le journal admin conserve l’acteur, la date UTC, la cible, la décision, le résultat et le motif éventuel. Les refus du firewall suivent le journal de sécurité existant.

### Stockage et conservation

Les workers consomment `async` (cinq relances ordinaires) et `combat_simulation` (deux). Messenger transmet ensuite l’enveloppe à `failed`. Son tampon de transfert identifie le receiver d’origine. Le dernier tampon de relivraison est remis à zéro à ce stade. Le registre utilise le tampon antérieur lorsqu’il existe. La sérialisation livrée est `PhpSerializer` (sérialisation PHP échappée, éventuellement encodée en base64). Le receiver AMQP fournit un compteur et des livraisons à acquitter. Il n’implémente pas l’interface de consultation par ID. Le registre SQL permet de filtrer et d’examiner l’état métier sans consommer sur GET. Le transport des missions reste RabbitMQ. [Messenger 7.4](https://symfony.com/doc/7.4/messenger.html#saving-retrying-failed-messages)

`FAILED_STORE_MODE` s’applique à l’application, aux deux workers et à la commande de surveillance.

| Mode | Nouveaux échecs | Compteur |
|---|---|---|
| `amqp` (défaut compatible) | File historique `genesis_v2_failed` | Registre à examiner et file historique |
| `transition` | MariaDB, import ou restitution autorisés en CLI | Registre à examiner et file historique |
| `registry` | MariaDB | Registre à examiner, après rapprochement de la file historique vide |

Une relance déjà issue du registre y conserve son suivi même pendant un retour au mode historique. Le compteur RabbitMQ utilise une déclaration passive. Une file absente donne un état inconnu. Lors d’une installation vierge en mode AMQP, `php bin/console messenger:setup-transports failed` prépare sa topologie. Les migrations sont explicites.

Le registre conserve le message chiffré et authentifié avec Sodium jusqu’à sa remise en file confirmée ou son archivage. Les handlers et la publication utilisent une copie du message, sans l’exception ni la trace d’origine. Les références numériques, les reçus de déduplication et le diagnostic assaini sont conservés pendant la vie du registre pour permettre le rapprochement et l’audit. Les tâches en attente n’expirent pas automatiquement. Le journal d’audit reste soumis aux règles d’accès du panneau. Les archives MariaDB peuvent conserver les anciennes copies jusqu’à expiration de leur propre rétention.

La clé est dérivée de `APP_SECRET` avec un domaine dédié. Conserver la clé de restauration séparément de la sauvegarde, avec des droits restreints. Avant rotation, traiter les tâches ouvertes ou prévoir un rechiffrement contrôlé sur copie. Le fichier de sauvegarde historique conserve le corps et les propriétés AMQP chiffrés, y compris d’éventuels détails privés. Il doit rester en répertoire privé, mode 0600, en dehors du dépôt et du répertoire web. Conserver cette copie pendant la fenêtre de retour arrière convenue, puis la retirer selon la politique des sauvegardes. Aucun secret ni contenu d’enveloppe n’est nécessaire au diagnostic de la page.

### Activation sur une instance autorisée

1. Obtenir l’autorisation propre à l’instance, réaliser la sauvegarde MariaDB, vérifier son empreinte et sa restauration isolée. Vérifier également l’accès à la clé nécessaire. [Guide des sauvegardes](SAUVEGARDES.md)
2. Appliquer la migration `Version20261210160000` lors de la livraison autorisée. En mode `amqp`, vérifier les compteurs. Préparer un dossier privé persistant pour la copie du broker, accessible depuis le conteneur CLI. Un fichier placé dans le système de fichiers éphémère d’un conteneur peut disparaître à sa recréation.
3. Mettre les deux workers et tout ancien producteur de `failed` à l’arrêt et interdire l’accès concurrent à cette file pendant la bascule. Dans le vhost prévu, relever `messages_ready`, `messages_unacknowledged` et les consommateurs. Attendre **zéro livraison non acquittée et zéro consommateur** avant la simulation. Vérifier l’absence de TTL ou de politique de suppression. Les échecs synthétiques de la recette ne renseignent pas l’état du VPS.
4. Mettre l’environnement de la commande et de l’application en `transition`. Exécuter les commandes suivantes dans le conteneur de l’instance visée. Adapter le chemin au montage privé. La simulation rend les livraisons à RabbitMQ à la fermeture du canal. Sa lecture peut changer leur ordre ou leur indicateur de relivraison.

```sh
php bin/console app:operations:failed-import simulate
php bin/console app:operations:failed-import backup --backup=/sauvegardes-privees/failed-v1.copie
php bin/console app:operations:failed-import verify --backup=/sauvegardes-privees/failed-v1.copie
php bin/console app:operations:failed-import apply --backup=/sauvegardes-privees/failed-v1.copie
php bin/console app:operations:failed-import verify --backup=/sauvegardes-privees/failed-v1.copie
php bin/console messenger:stats failed
```

5. Comparer les totaux et les références dans l’administration. Contrôler dans RabbitMQ que la file historique est vide et qu’aucune livraison n’est en vol. Pour le cas décrit, si le stock est encore identique, attendre quatre lignes pour la première flotte, une pour la deuxième et une pour l’édition Avent. Chaque archivage reste une décision distincte. Un écart laisse la bascule ouverte.
6. Après rapprochement, choisir `registry` pour tous les processus et redémarrer les services concernés lors de l’intervention autorisée. Vérifier les signaux des workers et le prochain relevé d’exploitation. À chaque hausse observée, la surveillance envoie une alerte, puis au plus un rappel par 24 h à compteur stable et un avis au premier zéro connu. La cadence effective dépend du lancement de `app:operations:check`.

### Interruption et retour arrière

Le transfert porte sur un lot gelé de 250 messages et 16 Mio maximum. Une sauvegarde existante ne peut pas être écrasée. Le rapprochement compare les corps et propriétés avec leur multiplicité, indépendamment de l’ordre. Le rang dans la copie distingue deux occurrences identiques, même sans `message_id`. Un message illisible ou une différence de stock arrête l’application du lot avant acquittement.

Tous les reçus SQL sont enregistrés dans une transaction. Les lignes en import restent inaccessibles aux actions. Après ce commit, une transaction AMQP acquitte les livraisons et publie le témoin durable du lot dans `genesis_failed_receipt_<empreinte>`. Une file temporairement vide peut avoir des livraisons en vol. Sans le témoin attendu, la commande refuse d’activer les lignes. Après un incident, laisser le broker fermer l’ancien canal, vérifier ses compteurs et **reprendre avec le même fichier**. En cas de perte du broker, de témoin manquant ou de restauration indépendante de MariaDB, garder les workers arrêtés et rapprocher les deux sauvegardes hors ligne.

Pour restituer un lot **avant toute intervention sur ses lignes**, figer à nouveau la file et les workers en mode `transition`, avec la même copie et la même clé.

```sh
php bin/console app:operations:failed-import rollback --backup=/sauvegardes-privees/failed-v1.copie
php bin/console app:operations:failed-import verify --backup=/sauvegardes-privees/failed-v1.copie
php bin/console messenger:stats failed
```

La commande verrouille les reçus SQL, republie vers la seule file historique dans une transaction AMQP, consomme son témoin et relit la copie restituée. En cas d’interruption, relancer `rollback` avec le même fichier. Les lignes restituées quittent le compteur SQL. Une tâche déjà archivée ou relancée interdit la restitution globale du lot. Pour revenir au routage AMQP après des interventions, conserver le schéma et le code du registre, choisir `amqp` et examiner les lignes SQL restantes depuis la page. Contrôler les deux compteurs avant la reprise des workers. La migration descendante refuse de supprimer un registre non vide.

### Recette isolée

Après préparation des dépendances et de l’image de développement du projet, `make test-failed-transport` crée un réseau interne, une base et un vhost dédiés. La cible exerce le vrai worker, les relances, les confirmations perdues, les publications concurrentes, la panne SQL, l’import interrompu et la restitution. Elle retire son projet Compose à la fin. Les contrôles HTTP et navigateur passent par les entrées suivantes.

```sh
make test-php PHP_TEST_PATH=tests/Controller/AdminFailedTaskTest.php
make test-browser BROWSER_ARGS=admin-failed-tasks.spec.mjs
```
