<?php

declare(strict_types=1);

namespace App\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

#[AsEventListener(event: WorkerMessageFailedEvent::class, priority: 256)]
final readonly class WorkerTransactionRecoveryListener
{
    public function __construct(
        private Connection $connection,
        private ManagerRegistry $doctrine,
    ) {
    }

    public function __invoke(): void
    {
        if (!$this->connection->isTransactionActive()) {
            return;
        }

        // Un rollback serveur peut laisser un savepoint périmé dans DBAL.
        // Repartir sur une session saine avant les métriques et la relivraison.
        $this->connection->close();
        $this->doctrine->resetManager();
    }
}
