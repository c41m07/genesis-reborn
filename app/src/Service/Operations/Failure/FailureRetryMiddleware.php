<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Message\FailureReceiptStamp;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\{MiddlewareInterface, StackInterface};
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final readonly class FailureRetryMiddleware implements MiddlewareInterface
{
    public function __construct(private Connection $db, private FailureLedger $ledger) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $stamp = $envelope->last(FailureReceiptStamp::class);
        $source = $envelope->last(ReceivedStamp::class);
        if ($stamp?->retryOf === null || !$source) {
            return $stack->next()->handle($envelope, $stack);
        }
        // Le relevé Avent possède ses propres transactions. Ce verrou de session
        // sérialise les doublons jusqu'au reçu, sans englober la transaction métier.
        $lock = 'genesis_failed_retry_'.$stamp->retryOf;
        if (!(int) $this->db->fetchOne('SELECT GET_LOCK(?, 15)', [$lock])) {
            throw new RecoverableMessageHandlingException('Relance individuelle en cours.', retryDelay: 5000);
        }
        try {
            $row = $this->db->fetchAssociative('SELECT status, receipt, source FROM failed_task WHERE id = ?', [$stamp->retryOf]);
            if (!$row || $source->getTransportName() !== $row['source'] || !hash_equals(FailureReceiptStamp::child($row['receipt']), $stamp->receipt)) {
                throw new \LogicException('Reçu de relance inconnu.');
            }
            if (!in_array($row['status'], ['publishing', 'queued'], true)) {
                return $envelope;
            }
            $result = $stack->next()->handle($envelope, $stack);
            $this->ledger->finish($stamp, 'handled');
            return $result;
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }
}
