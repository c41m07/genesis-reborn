<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Message\{AdventCaptureDue, FailureReceiptStamp, FleetArrived};
use App\Service\Operations\WorkerFailureDiagnostic;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Stamp\{ErrorDetailsStamp, RedeliveryStamp, SentToFailureTransportStamp};

final readonly class FailureLedger
{
    public function __construct(private Connection $db, private FailureCipher $cipher, private ClockInterface $clock) {}

    /** Identifiants numériques des contrats Messenger du jeu ; aucun texte libre. */
    private const REFERENCES = [
        'FleetArrived' => 'fleetId', 'AdventCaptureDue' => 'editionId', 'CombatEventDue' => 'combatEventId',
        'EmpireReconstructionDue' => 'reconstructionId', 'OccupationDue' => 'occupationId',
        'GuildAtelierManufacturingDue' => 'orderId', 'GuildAtelierShipmentDue' => 'shipmentId',
        'GuildDockOrderDue' => 'orderId', 'GuildHallConstructionDue' => 'buildingId', 'GuildProjectRewardsDue' => 'projectId',
        'MarketConvoyDue' => 'tradeId', 'NativeNpcDue' => 'planetId', 'NorthpolConvoyDue' => 'rewardId',
        'NorthpolRewardsDue' => 'editionId', 'NorthpolWaveDue' => 'waveId', 'PirateAttackDue' => 'campaignId',
        'PirateConvoyDue' => 'deliveryId', 'PirateReconnaissanceDue' => 'missionId', 'PirateSurvivorsDue' => 'campaignId',
        'PlayerCombatSimulationDue' => 'id', 'QueueItemFinished' => 'queueItemId', 'UniverseClosureDue' => 'universeId',
        'VoraclysColonyDue' => 'planetId', 'VoraclysDue' => 'eventId',
    ];

    #[AsEventListener]
    public function identify(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();
        if (!$envelope->last(FailureReceiptStamp::class)) {
            $event->setEnvelope($envelope->with(new FailureReceiptStamp(bin2hex(random_bytes(24)))));
        }
    }

    public function record(Envelope $envelope, ?string $importReceipt = null, ?string $batch = null): void
    {
        $identity = $envelope->last(FailureReceiptStamp::class);
        $receipt = $importReceipt ?? $identity?->receipt ?? bin2hex(random_bytes(24));
        $message = $envelope->getMessage();
        $type = WorkerFailureDiagnostic::knownType($message::class);
        $source = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();
        $error = $envelope->last(ErrorDetailsStamp::class);
        $class = WorkerFailureDiagnostic::knownCause($error?->getExceptionClass());
        // Seuls des libellés complets et constants peuvent conserver le texte
        // d’origine. Un fragment SQL, une URL ou un identifiant ne passent pas.
        $summary = match ($error?->getExceptionMessage()) {
            'Univers inaccessible.' => 'Univers inaccessible.',
            'Édition consolidée introuvable.' => 'Édition consolidée introuvable.',
            'Le relevé doit commencer pendant l’édition.' => 'Le relevé doit commencer pendant l’édition.',
            'Relivraison AMQP à rapprocher.' => 'Relivraison AMQP à rapprocher.',
            default => WorkerFailureDiagnostic::causeLabel($class),
        };
        $history = $envelope->all(RedeliveryStamp::class);
        // Le transfert définitif ajoute un RedeliveryStamp(0). Il date l'échec,
        // sans annuler le nombre de relances porté par le tampon précédent.
        $terminal = array_pop($history);
        $terminal = $terminal?->getRetryCount() === 0 && $source !== null ? $terminal : null;
        $previous = end($history);
        $row = [
            'receipt' => $receipt,
            'status' => $batch === null ? 'pending' : 'importing',
            'import_batch' => $batch,
            'parent_id' => $identity?->retryOf,
            'message_type' => $type,
            'source' => in_array($source, ['async', 'combat_simulation'], true) ? $source : null,
            'reference_id' => isset(self::REFERENCES[$type]) ? $message->{self::REFERENCES[$type]} : null,
            'error_class' => $class,
            'error_summary' => $summary,
            'failed_at' => $terminal ? \DateTimeImmutable::createFromInterface($terminal->getRedeliveredAt())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null,
            'recorded_at' => $this->now(),
            'retries' => $previous ? $previous->getRetryCount() : null,
            'token_hash' => $message instanceof FleetArrived ? hash('sha256', $message->dispatchToken) : null,
            'accept_late' => $message instanceof AdventCaptureDue ? (int) $message->acceptLate : null,
            // Seul le message est conservé. Aucune exception ni trace sérialisée.
            'sealed_message' => $this->cipher->seal(serialize($message)),
        ];
        $this->db->transactional(function () use ($row, $identity, $batch): void {
            if ($batch === null && $identity?->retryOf !== null) {
                $parent = $this->db->fetchAssociative('SELECT receipt, status FROM failed_task WHERE id = ? FOR UPDATE', [$identity->retryOf]);
                // Une seconde livraison peut parvenir au circuit d’échec après
                // la clôture du reçu par son premier worker.
                if ($parent && hash_equals(FailureReceiptStamp::child($parent['receipt']), $identity->receipt)
                    && !in_array($parent['status'], ['publishing', 'queued'], true)) {
                    return;
                }
            }
            $this->db->executeStatement('INSERT INTO failed_task ('.implode(', ', array_keys($row)).') VALUES ('
                .implode(', ', array_fill(0, count($row), '?')).') ON DUPLICATE KEY UPDATE
                sealed_message = IF(status = \'returned\' AND import_batch = VALUES(import_batch), VALUES(sealed_message), sealed_message),
                token_hash = IF(status = \'returned\' AND import_batch = VALUES(import_batch), VALUES(token_hash), token_hash)', array_values($row));
            if ($batch === null && $identity?->retryOf !== null) {
                $this->finish($identity, 'failed_again');
            }
        });
    }

    public function finish(FailureReceiptStamp $stamp, string $status): void
    {
        $this->db->executeStatement("UPDATE failed_task SET status = ?, action_at = ?, sealed_message = NULL
            WHERE id = ? AND SHA2(CONCAT('retry:', receipt), 256) = ? AND status IN ('publishing', 'queued')", [$status, $this->now(), $stamp->retryOf, $stamp->receipt]);
    }

    public function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
