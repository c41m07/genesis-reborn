<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Message\FleetArrived;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class WorkerTransactionRecoveryTest extends KernelTestCase
{
    public function testWorkerCanCommitAfterTheServerHasDiscardedItsSavepoint(): void
    {
        $container = self::getContainer();
        $manager = $container->get(EntityManagerInterface::class);
        $db = $manager->getConnection();
        $params = $db->getParams();
        if ($params['host'] !== 'database-test' || $params['dbname'] !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test isolée obligatoire.');
        }

        $session = $db->fetchOne('SELECT CONNECTION_ID()');
        try {
            $manager->wrapInTransaction(function () use ($manager, $db): void {
                $manager->wrapInTransaction(function () use ($db): void {
                    // Reproduire la perte du savepoint côté serveur avant le rollback de Doctrine.
                    $db->executeStatement('ROLLBACK');
                    throw new \RuntimeException('Arrivée interrompue.');
                });
            });
            self::fail('Le rollback Doctrine devait rencontrer un savepoint absent.');
        } catch (DriverException $error) {
            self::assertStringContainsString('SAVEPOINT DOCTRINE_2 does not exist', $error->getMessage());
        }
        self::assertSame(2, $db->getTransactionNestingLevel());
        self::assertSame(0, (int) $db->fetchOne('SELECT @@in_transaction'));
        self::assertFalse($manager->isOpen());

        $event = new WorkerMessageFailedEvent(new Envelope(new FleetArrived(1, 'fixture')), 'async', $error);
        $container->get('event_dispatcher')->dispatch($event);
        self::assertTrue($event->willRetry());
        self::assertSame(0, $db->getTransactionNestingLevel());
        self::assertTrue($manager->isOpen());
        $nextSession = $db->fetchOne('SELECT CONNECTION_ID()');
        self::assertNotSame($session, $nextSession);
        self::assertSame(1, $manager->wrapInTransaction(
            static fn (EntityManagerInterface $em): int => (int) $em->getConnection()->fetchOne('SELECT @@in_transaction'),
        ));
        self::assertFalse($db->isTransactionActive());
    }

    public function testOrdinaryWorkerFailureKeepsTheHealthyConnection(): void
    {
        $container = self::getContainer();
        $db = $container->get(Connection::class);
        $session = $db->fetchOne('SELECT CONNECTION_ID()');
        $event = new WorkerMessageFailedEvent(new Envelope(new FleetArrived(1, 'fixture')), 'async', new \RuntimeException('Échec synthétique.'));
        $container->get('event_dispatcher')->dispatch($event);

        self::assertTrue($event->willRetry());
        self::assertSame($session, $db->fetchOne('SELECT CONNECTION_ID()'));
    }
}
