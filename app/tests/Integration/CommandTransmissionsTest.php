<?php
namespace App\Tests\Integration;

use App\Entity\{AdminAuditLog, Notification, OutboxMessage, Player, PlayerUniverse, SocialMessage, Universe};
use App\Service\Admin\CommandTransmissions;
use App\Tests\Support\WaitsForDatabaseLock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

final class CommandTransmissionsTest extends KernelTestCase
{
    use WaitsForDatabaseLock;

    private EntityManagerInterface $em;

    public function testConcurrentConfirmationsReturnTheSameReceiptAfterWaitingForTheCentre(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $this->em->getConnection();
        $params = $db->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $universe = new Universe();
        $universe->slug = 'recette';
        $universe->name = 'Recette';
        $this->em->persist($universe);
        $centre = $this->join('Officiel', $universe);
        $admin = $this->join('Administrateur', $universe);
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $service = self::getContainer()->get(CommandTransmissions::class);
        $service->designate($admin, $centre->id, 0);
        $draft = $service->preview($admin, 'all', 0, 'Transmission de recette');
        $key = bin2hex(random_bytes(16));
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Support/concurrent_command_transmission.php'],
            input: json_encode([$key, $draft], JSON_THROW_ON_ERROR), timeout: 25);
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM command_centre WHERE id = 1 FOR UPDATE');
            $worker->start();
            $this->waitForLock($worker, 'command_centre');
            self::assertSame(1, $service->send($admin, $key, $draft));
            $db->commit();
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertStringContainsString('sent=1', $worker->getOutput());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $worker->stop();
        }
        self::assertSame(1, $this->em->getRepository(SocialMessage::class)->count());
        self::assertSame(1, $this->em->getRepository(Notification::class)->count());
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count());
        self::assertSame(1, $this->em->getRepository(AdminAuditLog::class)->count(['operationKey' => $key]));
    }

    private function join(string $name, Universe $universe): Player
    {
        $player = new Player();
        $player->username = $name;
        $player->email = $name.'@example.test';
        $player->password = 'unused';
        $this->em->persist($player);
        $membership = new PlayerUniverse();
        $membership->player = $player;
        $membership->universe = $universe;
        $membership->joinedAt = new \DateTimeImmutable('2026-12-01T10:00:00Z');
        $this->em->persist($membership);
        return $player;
    }
}
