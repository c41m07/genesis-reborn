<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Message\FailureReceiptStamp;
use App\Service\Operations\WorkerFailureDiagnostic;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp;

/** Transfert hors ligne, borné à un lot dont toutes les livraisons tiennent sur un canal. */
final readonly class LegacyFailureImport
{
    private const MAX_BYTES = 16_777_216;
    private const MAX_MESSAGES = 250;

    public function __construct(private LegacyFailureQueue $legacy, private FailureCipher $cipher, private FailureLedger $ledger,
        private Connection $db, #[Autowire('%env(FAILED_STORE_MODE)%')] private string $mode) {}

    public function run(string $operation, ?string $path): int
    {
        if (!in_array($operation, ['simulate', 'backup', 'verify', 'apply', 'rollback'], true)) {
            throw new \DomainException('Opération inconnue.');
        }
        if ($operation !== 'simulate' && (!$path || !str_starts_with($path, '/'))) {
            throw new \DomainException('Indiquer le chemin absolu de la sauvegarde privée.');
        }
        if (in_array($operation, ['apply', 'rollback'], true) && $this->mode !== 'transition') {
            throw new \DomainException('Le transfert exige le mode transition.');
        }
        if (!(int) $this->db->fetchOne("SELECT GET_LOCK('genesis_failed_import', 0)")) {
            throw new \DomainException('Un transfert ou un comptage est en cours.');
        }
        try {
            $queue = $this->legacy->connect();
            try {
                [$live, $lastTag] = $this->inspectQueue($queue);
                if ($operation === 'simulate') {
                    foreach ($live as $item) {
                        $this->decode($item['body']);
                    }
                    return count($live);
                }
                if ($operation === 'backup') {
                    if (!$live) {
                        throw new \DomainException('La file est vide.');
                    }
                    $this->backup($path, $live);
                }
                $saved = $this->readBackup($path);
                $batch = hash('sha256', serialize($saved));
                // Plusieurs enveloppes strictement identiques représentent autant
                // de tâches distinctes. Le rang dans la copie triée les distingue.
                if ($this->db->fetchOne("SELECT 1 FROM failed_task WHERE status IN ('importing','returning') AND import_batch <> ? LIMIT 1", [$batch])) {
                    throw new \DomainException('Un transfert interrompu exige sa copie d’origine.');
                }
                $states = $this->states($batch);
                if ($live !== $saved && $live !== []) {
                    throw new \DomainException('La file diffère de la sauvegarde. Aucun acquittement.');
                }
                if ($operation === 'rollback') {
                    $this->rollback($queue, $saved, $live, $batch);
                } elseif ($operation === 'apply') {
                    $this->apply($queue, $lastTag, $saved, $batch, $states);
                } elseif ($live === []) {
                    if (array_sum($states) !== count($saved) || array_intersect(['importing', 'returning', 'returned'], array_keys($states))) {
                        throw new \DomainException('La copie ne correspond ni à la file ni à un transfert terminé.');
                    }
                    $witness = $this->witness($queue, $batch);
                    $witness->setFlags(\AMQP_PASSIVE);
                    if ($witness->declareQueue() !== 1) {
                        throw new \DomainException('Témoin de transfert absent.');
                    }
                } elseif ($states && array_diff(array_keys($states), ['returned'])) {
                    throw new \DomainException('Des reçus SQL et des livraisons coexistent. Reprendre le transfert.');
                }
                return count($saved);
            } finally {
                // Sans ACK explicite, RabbitMQ rend toutes les livraisons au canal suivant.
                $queue->getChannel()->close();
            }
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('genesis_failed_import')");
        }
    }

    private function inspectQueue(\AMQPQueue $queue): array
    {
        $count = $queue->declareQueue();
        if ($count > self::MAX_MESSAGES) {
            throw new \DomainException('La file dépasse la limite du transfert.');
        }
        $items = [];
        $lastTag = null;
        $size = 0;
        for ($i = 0; $i < $count; ++$i) {
            $delivery = $queue->get(\AMQP_NOPARAM);
            if (!$delivery) {
                throw new \DomainException('La file a changé pendant la lecture.');
            }
            $attrs = array_filter(AmqpStamp::createFromAmqpEnvelope($delivery)->getAttributes(), static fn ($value) => $value !== null);
            // Les propriétés à expiration peuvent changer le stock pendant la bascule.
            if (isset($attrs['expiration']) && $attrs['expiration'] !== '') {
                throw new \DomainException('Expiration incompatible avec un transfert hors ligne.');
            }
            $body = $delivery->getBody();
            $size += strlen($body) + strlen(serialize($attrs));
            if ($size > self::MAX_BYTES) {
                throw new \DomainException('La copie dépasse la taille maximale.');
            }
            $items[] = ['body' => $body, 'attributes' => $attrs];
            $lastTag = $delivery->getDeliveryTag();
        }
        if ($queue->declareQueue() !== 0) {
            throw new \DomainException('Des publications sont encore actives.');
        }
        usort($items, static fn ($a, $b) => strcmp(serialize($a), serialize($b)));
        return [$items, $lastTag];
    }

    private function backup(string $path, array $live): void
    {
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) {
            throw new \DomainException('Impossible de créer une nouvelle copie privée.');
        }
        try {
            $sealed = $this->cipher->seal(serialize($live));
            if (fwrite($file, $sealed) !== strlen($sealed) || !fflush($file) || !fsync($file)) {
                throw new \RuntimeException('Écriture de la sauvegarde incomplète.');
            }
        } finally {
            fclose($file);
        }
    }

    private function readBackup(string $path): array
    {
        if (!is_file($path) || (fileperms($path) & 0077) !== 0 || filesize($path) > 2 * self::MAX_BYTES) {
            throw new \DomainException('Copie absente, trop grande ou accessible à d’autres utilisateurs.');
        }
        $items = unserialize($this->cipher->open(file_get_contents($path)), ['allowed_classes' => false]);
        if (!is_array($items) || !$items || count($items) > self::MAX_MESSAGES) {
            throw new \DomainException('Copie invalide.');
        }
        return $items;
    }

    private function decode(#[\SensitiveParameter] string $body): Envelope
    {
        $payload = str_ends_with($body, '}') ? $body : base64_decode($body, true);
        $classes = [...WorkerFailureDiagnostic::taskClasses(), Envelope::class, FailureReceiptStamp::class,
            Stamp\ErrorDetailsStamp::class, Stamp\RedeliveryStamp::class, Stamp\SentToFailureTransportStamp::class,
            \DateTimeImmutable::class, \DateTime::class];
        $envelope = $payload === false ? null : @unserialize(stripslashes($payload), ['allowed_classes' => $classes, 'max_depth' => 64]);
        if (!$envelope instanceof Envelope || !WorkerFailureDiagnostic::knownType($envelope->getMessage()::class)) {
            throw new \DomainException('Enveloppe historique non reconnue. Livraison conservée.');
        }
        return $envelope;
    }

    private function states(string $batch): array
    {
        return $this->db->fetchAllKeyValue('SELECT status, COUNT(*) FROM failed_task WHERE import_batch = ? GROUP BY status', [$batch]);
    }

    /** Reçu durable sans contenu métier sur le même canal transactionnel. */
    private function witness(\AMQPQueue $queue, string $batch): \AMQPQueue
    {
        $witness = new \AMQPQueue($queue->getChannel());
        $witness->setName('genesis_failed_receipt_'.$batch);
        $witness->setFlags(\AMQP_DURABLE);
        return $witness;
    }

    private function apply(\AMQPQueue $queue, ?int $lastTag, array $saved, string $batch, array $states): void
    {
        $witness = $this->witness($queue, $batch);
        $proof = $witness->declareQueue();
        if ($proof !== ($lastTag === null ? 1 : 0)) {
            throw new \DomainException('Acquittement non confirmé. Attendre la clôture du canal et reprendre avec la même copie.');
        }
        if ($lastTag === null && array_sum($states) !== count($saved)) {
            throw new \DomainException('Copie absente du registre et de la file.');
        }
        if (isset($states['returning']) || ($lastTag !== null && array_diff(array_keys($states), ['importing', 'returned']))) {
            throw new \DomainException('État incompatible avec un nouvel import.');
        }
        if ($lastTag !== null) {
            $this->db->transactional(function () use ($batch, $saved): void {
                foreach ($saved as $index => $item) {
                    $receipt = hash('sha256', $batch.'-'.$index);
                    $this->ledger->record($this->decode($item['body']), $receipt, $batch);
                }
                $this->db->executeStatement("UPDATE failed_task SET status = 'importing' WHERE import_batch = ? AND status = 'returned'", [$batch]);
                if ((int) ($this->states($batch)['importing'] ?? 0) !== count($saved)) {
                    throw new \DomainException('Nombre de reçus incohérent.');
                }
            });
            // Une file momentanément vide peut avoir six livraisons en vol.
            // Seul le reçu publié avec l'ACK atteste la décision du broker.
            $channel = $queue->getChannel();
            $channel->startTransaction();
            $queue->ack($lastTag, \AMQP_MULTIPLE);
            (new \AMQPExchange($channel))->publish($batch, $witness->getName(), \AMQP_MANDATORY, ['delivery_mode' => 2]);
            $channel->commitTransaction();
        }
        if ($witness->declareQueue() !== 1 || $queue->declareQueue() !== 0 || isset($states['returned']) && $lastTag === null) {
            throw new \DomainException('Rapprochement de fin d’import impossible.');
        }
        $this->db->executeStatement("UPDATE failed_task SET status = 'pending' WHERE import_batch = ? AND status = 'importing'", [$batch]);
    }

    private function rollback(\AMQPQueue $queue, array $saved, array $live, string $batch): void
    {
        // Verrouiller tout le lot avant de le retirer de l’interface. Dès qu’une
        // tâche a été traitée, restaurer le lot entier recréerait cette tâche.
        $this->db->transactional(function () use ($batch, $saved, $live): void {
            $states = $this->db->fetchFirstColumn('SELECT status FROM failed_task WHERE import_batch = ? FOR UPDATE', [$batch]);
            if (count($states) !== count($saved) || array_diff($states, ['pending', 'returning', 'returned'])
                || ($live === [] && in_array('returned', $states, true)) || ($live !== [] && in_array('pending', $states, true))) {
                throw new \DomainException('Restitution refusée. Vérifier les reçus et les interventions.');
            }
            $this->db->executeStatement("UPDATE failed_task SET status = 'returning' WHERE import_batch = ? AND status = 'pending'", [$batch]);
        });
        $witness = $this->witness($queue, $batch);
        if ($witness->declareQueue() !== ($live === [] ? 1 : 0)) {
            throw new \DomainException('Restitution non confirmée. Attendre la clôture du canal avant reprise.');
        }
        if (!$live) {
            $delivery = $witness->get(\AMQP_NOPARAM);
            if (!$delivery || $delivery->getBody() !== $batch) {
                throw new \DomainException('Reçu du broker absent.');
            }
            $channel = $queue->getChannel();
            $channel->startTransaction();
            $exchange = new \AMQPExchange($channel);
            $witness->ack($delivery->getDeliveryTag());
            // L’exchange par défaut adresse exclusivement la file historique.
            foreach ($saved as $item) {
                $exchange->publish($item['body'], LegacyFailureQueue::NAME, \AMQP_MANDATORY, $item['attributes']);
            }
            $channel->commitTransaction();
            [$restored] = $this->inspectQueue($queue);
            if ($restored !== $saved) {
                throw new \DomainException('Restitution à vérifier.');
            }
        }
        $this->db->executeStatement("UPDATE failed_task SET status = 'returned', sealed_message = NULL, token_hash = NULL WHERE import_batch = ? AND status = 'returning'", [$batch]);
    }
}
