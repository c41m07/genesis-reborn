<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Message\FailureReceiptStamp;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\{AsDecorator, Autowire, AutowireDecorated};
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

#[AsDecorator(decorates: 'messenger.transport.failed')]
final readonly class FailedTransport implements TransportInterface, MessageCountAwareInterface, SetupableTransportInterface
{
    public function __construct(
        #[AutowireDecorated] private TransportInterface $original,
        private FailureLedger $ledger,
        private LegacyFailureQueue $legacy,
        private Connection $db,
        #[Autowire('%env(FAILED_STORE_MODE)%')] public string $mode,
    ) {
        if (!in_array($mode, ['amqp', 'transition', 'registry'], true)) {
            throw new \LogicException('Mode du transport d’échecs inconnu.');
        }
    }

    public function send(Envelope $envelope): Envelope
    {
        if ($this->mode === 'amqp' && $envelope->last(FailureReceiptStamp::class)?->retryOf === null) {
            return $this->original->send($envelope);
        }
        $this->ledger->record($envelope);
        return $envelope;
    }

    /** @return array{registered:int,legacy:int} */
    public function counts(): array
    {
        // Pendant un transfert, ready et les livraisons non acquittées ne sont pas
        // interchangeables. Suspendre le relevé pour ne pas annoncer un faux zéro.
        $checkLegacy = $this->mode !== 'registry';
        if ($checkLegacy && !(int) $this->db->fetchOne("SELECT GET_LOCK('genesis_failed_import', 0)")) {
            throw new \RuntimeException('Transfert historique en cours.');
        }
        try {
            $registered = $this->db->fetchAllKeyValue("SELECT status, COUNT(*) FROM failed_task
                WHERE status IN ('pending', 'publishing', 'importing', 'returning') GROUP BY status");
            if (isset($registered['importing']) || isset($registered['returning'])) {
                throw new \RuntimeException('Transfert historique à reprendre.');
            }
            $legacy = $checkLegacy ? $this->legacy->connect()->declareQueue() : 0;
            return ['registered' => array_sum($registered), 'legacy' => $legacy];
        } finally {
            if ($checkLegacy) {
                $this->db->fetchOne("SELECT RELEASE_LOCK('genesis_failed_import')");
            }
        }
    }

    public function getMessageCount(): int
    {
        return array_sum($this->counts());
    }

    public function setup(): void
    {
        if ($this->mode !== 'registry' && $this->original instanceof SetupableTransportInterface) {
            $this->original->setup();
        }
    }

    public function get(): iterable
    {
        throw new \LogicException('Consulter et traiter les échecs depuis l’administration.');
    }

    public function ack(Envelope $envelope): void
    {
        throw new \LogicException('Acquittement collectif indisponible.');
    }

    public function reject(Envelope $envelope): void
    {
        throw new \LogicException('Retrait ciblé et audité obligatoire.');
    }
}
