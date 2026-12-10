<?php

declare(strict_types=1);

use App\Message\{AdventCaptureDue, FailureReceiptStamp, FleetArrived};
use App\Service\Operations\Failure\{FailedTransport, FailureCipher, FailureInspection, FailureIntervention, FailureLedger, LegacyFailureImport, LegacyFailureQueue};
use Doctrine\DBAL\{Connection, DriverManager};
use Doctrine\DBAL\Tools\DsnParser;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\{AmqpTransport, Connection as Broker};
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\{ErrorDetailsStamp, RedeliveryStamp, SentToFailureTransportStamp};
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

function check(bool $ok, string $criterion): void
{
    if (!$ok) {
        throw new RuntimeException($criterion);
    }
    echo "OK · $criterion\n";
}

function command(string ...$arguments): string
{
    $process = new Process([PHP_BINARY, 'bin/console', ...$arguments], dirname(__DIR__, 2));
    $process->setTimeout(120);
    $process->mustRun();
    return $process->getOutput().$process->getErrorOutput();
}

// Cette recette accepte exclusivement les deux services jetables du Makefile
// ou leur équivalent dans un espace réseau local privé.
$params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse(getenv('DATABASE_URL'));
$dsn = getenv('MESSENGER_TRANSPORT_DSN');
if ($params['dbname'] !== 'genesis_failed_lab' || !in_array($params['host'], ['127.0.0.1', 'database'], true)
    || parse_url($dsn, PHP_URL_PATH) !== '/failed-lab/genesis_failed_lab'
    || !in_array(parse_url($dsn, PHP_URL_HOST), ['127.0.0.1', 'rabbitmq'], true)
    || getenv('APP_ENV') !== 'prod' || getenv('FAILED_STORE_MODE') !== 'transition' || getenv('MAILER_DSN') !== 'null://null') {
    throw new LogicException('La recette exige le projet éphémère des échecs.');
}
$mode = $argv[1] ?? 'suite';
if ($mode === 'crash') {
    $params['wrapperClass'] = CommitCrash::class;
}
class CommitCrash extends Connection
{
    public function commit(): void
    {
        parent::commit();
        if (!$this->isTransactionActive()) {
            posix_kill(getmypid(), SIGKILL);
        }
    }
}

$db = DriverManager::getConnection($params);
$cipher = new FailureCipher(getenv('APP_SECRET'));
$clock = new NativeClock('UTC');
$ledger = new FailureLedger($db, $cipher, $clock);
$legacy = new LegacyFailureQueue($dsn);
$import = new LegacyFailureImport($legacy, $cipher, $ledger, $db, 'transition');
$async = new AmqpTransport(Broker::fromDsn($dsn, ['confirm_timeout' => 5]));
$inspection = new FailureInspection($db, $clock);
$action = new FailureIntervention($db, $inspection, $cipher, $ledger, $async);
if ($mode === 'crash') {
    $import->run('apply', $argv[2]);
    exit(2);
}
if ($mode === 'race') {
    file_put_contents($argv[4], 'ready');
    $gate = fopen($argv[5], 'rb');
    flock($gate, LOCK_SH);
    echo $action->retry((int) $argv[2], (int) $argv[3]);
    exit;
}
check($mode === 'suite' && (int) $db->fetchOne('SELECT COUNT(*) FROM failed_task') === 0, 'registre de recette neuf');
command('messenger:setup-transports', 'async');
command('messenger:setup-transports', 'failed');
$old = new AmqpTransport(Broker::fromDsn($dsn, ['exchange' => ['name' => LegacyFailureQueue::NAME],
    'queues' => [LegacyFailureQueue::NAME => []], 'confirm_timeout' => 5]));
check($old->getMessageCount() === 0 && $async->getMessageCount() === 0, 'files de recette vides');
$counter = new FailedTransport($old, $ledger, $legacy, $db, 'transition');
$private = 'CANARY-PRIVATE-FAILED';
$stamps = [new ErrorDetailsStamp(RuntimeException::class, 0, $private), new RedeliveryStamp(5),
    new SentToFailureTransportStamp('async'), new RedeliveryStamp(0)];
$compatibility = new FailedTransport($old, $ledger, $legacy, $db, 'amqp');
$copy = new Envelope(new FleetArrived(899, $private), $stamps);
foreach ([$copy, $copy, $copy, $copy, new Envelope(new FleetArrived(2206, $private), $stamps),
    new Envelope(new AdventCaptureDue(1, false), $stamps)] as $item) {
    $compatibility->send($item);
}
check($import->run('simulate', null) === 6 && $counter->getMessageCount() === 6, 'simulation et comptage sans acquittement');
$directory = sys_get_temp_dir().'/failed-recipe-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
$backup = $directory.'/historique';
try {
    command('app:operations:failed-import', 'backup', '--backup='.$backup);
    check((fileperms($backup) & 0777) === 0600 && !str_contains(file_get_contents($backup), $private), 'copie privée chiffrée');
    command('app:operations:failed-import', 'verify', '--backup='.$backup);
    $crash = new Process([PHP_BINARY, __FILE__, 'crash', $backup]);
    try {
        $crash->run();
    } catch (\Symfony\Component\Process\Exception\ProcessSignaledException) {
        // Le signal exact est vérifié ci-dessous.
    }
    check($crash->hasBeenSignaled() && $crash->getTermSignal() === SIGKILL, 'arrêt réel après COMMIT et avant ACK');
    $deadline = microtime(true) + 5;
    while ($old->getMessageCount() !== 6 && microtime(true) < $deadline) {
        usleep(10000);
    }
    check($old->getMessageCount() === 6 && (int) $db->fetchOne("SELECT COUNT(*) FROM failed_task WHERE status='importing'") === 6,
        'six livraisons conservées et six reçus inaccessibles aux actions');
    try {
        $counter->getMessageCount();
        throw new LogicException('Le relevé interrompu devrait être inconnu.');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'Transfert historique à reprendre.', 'compteur inconnu pendant la reprise');
    }
    $held = $legacy->connect();
    for ($i = 0; $i < 6; ++$i) {
        $held->get(\AMQP_NOPARAM);
    }
    try {
        $import->run('apply', $backup);
        throw new LogicException('La file vide avec six livraisons en vol ne prouve aucun ACK.');
    } catch (DomainException $error) {
        check(str_contains($error->getMessage(), 'Acquittement non confirmé'), 'aucune activation sur un faux zéro RabbitMQ');
    } finally {
        $held->getChannel()->close();
    }
    $import->run('apply', $backup);
    $import->run('apply', $backup);
    check($old->getMessageCount() === 0 && $counter->getMessageCount() === 6
        && (int) $db->fetchOne('SELECT COUNT(*) FROM failed_task WHERE reference_id=899') === 4, 'reprise idempotente et quatre occurrences distinctes');
    $import->run('rollback', $backup);
    $import->run('rollback', $backup);
    check($old->getMessageCount() === 6 && $counter->getMessageCount() === 6, 'restitution vérifiée et répétable');
    $import->run('apply', $backup);
    check($old->getMessageCount() === 0 && $counter->getMessageCount() === 6, 'nouvel import après restitution');
    $listing = $inspection->page(array_fill_keys(['status', 'type', 'source', 'reference', 'from', 'until'], ''), 1, new DateTimeZone('UTC'));
    check(count($listing['rows']) === 6 && !str_contains(json_encode($listing), $private) && $counter->getMessageCount() === 6,
        'consultation sans donnée privée ni consommation');

    $db->insert('player', ['username' => 'ExploitationTest', 'email' => 'exploitation@example.test', 'roles' => '["ROLE_ADMIN"]',
        'preferences' => '{}', 'password' => password_hash('Synthetic-lab-only-123', PASSWORD_DEFAULT), 'email_verified_at' => $ledger->now()]);
    $actor = (int) $db->lastInsertId();
    $db->executeStatement("INSERT INTO advent_edition (name, season, plan, doors, starts_at, closes_at, published_at)
        VALUES ('Recette', 2199, 'consolidated', '[]', UTC_TIMESTAMP() - INTERVAL 1 HOUR, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP())");
    $edition = (int) $db->lastInsertId();
    $message = new AdventCaptureDue($edition, true);
    // Un refus réel du serveur SQL après le calcul du relevé. Le message brut
    // de l'exception contient un marqueur qui ne doit pas parvenir aux logs.
    $db->executeStatement("CREATE TRIGGER failed_lab_refusal BEFORE UPDATE ON advent_edition FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CANARY-PRIVATE-FAILED'");
    $kernel = new \App\Kernel('prod', false);
    $kernel->boot();
    $sent = $kernel->getContainer()->get('messenger.default_bus')->dispatch($message, [new RedeliveryStamp(5)]);
    check($sent->last(FailureReceiptStamp::class) !== null, 'identifiant durable sur la route Messenger de production');
    $kernel->shutdown();
    $logs = command('messenger:consume', 'async', '--limit=1', '--time-limit=15', '-vv');
    $row = $db->fetchAssociative('SELECT * FROM failed_task WHERE import_batch IS NULL');
    check($row && $row['message_type'] === 'AdventCaptureDue' && $row['source'] === 'async' && (int) $row['retries'] === 5 && $row['failed_at'],
        'échec du vrai handler capturé par le transport de production');
    check(!str_contains($logs, $private) && !str_contains(json_encode($row), $private), 'exception privée absente des logs et des champs SQL');
    $id = (int) $row['id'];
    $gate = fopen($directory.'/gate', 'x+b');
    flock($gate, LOCK_EX);
    $processes = [];
    foreach ([1, 2] as $n) {
        $processes[$n] = new Process([PHP_BINARY, __FILE__, 'race', $id, $actor, $directory.'/ready'.$n, $directory.'/gate']);
        $processes[$n]->start();
    }
    $deadline = microtime(true) + 10;
    while ((!is_file($directory.'/ready1') || !is_file($directory.'/ready2')) && microtime(true) < $deadline) {
        usleep(10000);
    }
    check(is_file($directory.'/ready1') && is_file($directory.'/ready2'), 'deux processus concurrents à la barrière');
    flock($gate, LOCK_UN);
    fclose($gate);
    $results = [];
    foreach ($processes as $process) {
        $process->wait();
        $results[] = $process->getOutput();
    }
    sort($results);
    check($results === ['Relance refusée', 'Remis en file'] && $async->getMessageCount() === 1, 'une seule remise en file concurrente');
    $logs = command('messenger:consume', 'async', '--limit=6', '--time-limit=90', '-vv');
    $child = $db->fetchAssociative('SELECT * FROM failed_task WHERE parent_id = ?', [$id]);
    check($child && (int) $child['retries'] === 5 && $db->fetchOne('SELECT status FROM failed_task WHERE id=?', [$id]) === 'failed_again'
        && !str_contains($logs, $private), 'nouvel échec après cinq relances RabbitMQ et rattachement au reçu parent');
    $db->executeStatement('DROP TRIGGER failed_lab_refusal');
    // Simuler le cas défavorable : le broker a accepté puis la réponse est perdue.
    $uncertainSender = new class($async) implements SenderInterface {
        public function __construct(private SenderInterface $sender) {}
        public function send(Envelope $envelope): Envelope
        {
            $this->sender->send($envelope);
            throw new RuntimeException('Confirmation perdue');
        }
    };
    $childId = (int) $child['id'];
    $uncertain = new FailureIntervention($db, $inspection, $cipher, $ledger, $uncertainSender);
    check($uncertain->retry($childId, $actor) === 'Publication à vérifier' && $action->retry($childId, $actor) === 'Relance refusée',
        'incident de confirmation et double clic bloqué');
    check($action->retry($childId, $actor, true) === 'Remis en file' && $async->getMessageCount() === 2, 'reprise explicite avec le même reçu');
    command('messenger:consume', 'async', '--limit=1', '--time-limit=20');
    check($db->fetchOne('SELECT cohort_captured_at FROM advent_edition WHERE id=?', [$edition]) !== null
        && $db->fetchOne('SELECT status FROM failed_task WHERE id=?', [$childId]) === 'handled', 'capture effective confirmée par le worker');
    $captured = $db->fetchOne('SELECT cohort_captured_at FROM advent_edition WHERE id=?', [$edition]);
    // Réarmer uniquement la cible synthétique. Un second appel du handler
    // laisserait alors un effet mesurable, même avec son contrôle métier.
    $db->update('advent_edition', ['cohort_captured_at' => null], ['id' => $edition]);
    command('messenger:consume', 'async', '--limit=1', '--time-limit=15');
    check($db->fetchOne('SELECT cohort_captured_at FROM advent_edition WHERE id=?', [$edition]) === null, 'seconde livraison écartée avant la capture');
    $db->update('advent_edition', ['cohort_captured_at' => $captured], ['id' => $edition]);
    check($async->getMessageCount() === 0 && $counter->getMessageCount() === 6, 'compteurs finaux rapprochés');

    // Rendre une livraison réellement non acquittée, puis rendre le registre
    // indisponible sur ce seul schéma de test. Le worker ne doit pas la perdre.
    $async->send(new Envelope(new AdventCaptureDue(2147483647, false), [new RedeliveryStamp(5), new FailureReceiptStamp(bin2hex(random_bytes(24)))]));
    $reader = new AmqpTransport(Broker::fromDsn($dsn));
    $unacked = iterator_to_array($reader->get());
    check(count($unacked) === 1, 'livraison en vol avant interruption du canal');
    unset($unacked);
    $reader->close();
    unset($reader);
    $db->executeStatement('RENAME TABLE failed_task TO failed_lab_offline');
    try {
        $worker = new Process([PHP_BINARY, 'bin/console', 'messenger:consume', 'async', '--limit=1', '--time-limit=10']);
        $worker->run();
        check(!$worker->isSuccessful() && $async->getMessageCount() === 1, 'registre indisponible sans perte de la relivraison');
    } finally {
        $db->executeStatement('RENAME TABLE failed_lab_offline TO failed_task');
    }
    command('messenger:consume', 'async', '--limit=1', '--time-limit=10');
    check($async->getMessageCount() === 0 && $counter->getMessageCount() === 7, 'transfert confirmé après rétablissement SQL');

    $filters = array_fill_keys(['status', 'type', 'source', 'reference', 'from', 'until'], '');
    foreach ([25, 2500] as $volume) {
        $db->executeStatement("INSERT INTO failed_task(receipt,status,message_type,source,recorded_at)
            SELECT CONCAT('volume-',$volume,'-',seq),'pending','QueueItemFinished','async',UTC_TIMESTAMP() FROM seq_1_to_".$volume);
        $before = $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Com_select'")[1];
        $start = hrtime(true);
        $page = $inspection->page($filters, 1, new DateTimeZone('UTC'));
        $elapsed = (hrtime(true) - $start) / 1e6;
        $after = $db->fetchNumeric("SHOW SESSION STATUS LIKE 'Com_select'")[1];
        check(count($page['rows']) === 25 && $after - $before <= 2, sprintf('%d lignes, %d SELECT, %.2f ms pour la liste', $page['total'], $after - $before, $elapsed));
    }
} finally {
    foreach (glob($directory.'/*') as $file) {
        unlink($file);
    }
    rmdir($directory);
}
