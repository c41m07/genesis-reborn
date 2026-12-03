<?php

namespace App\Tests\Integration;

use App\Entity\Player;
use App\Repository\AdminReadRepository;
use App\Service\Admin\AdminDatabaseBackup;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class AdminDashboardTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if ($params['host'] !== 'database-test' || $params['dbname'] !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }
        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
    }

    public function testAuditWeekUsesLocalMidnightsAtTheClockChange(): void
    {
        foreach (['2026-10-24 22:00:00', '2026-10-25 01:00:00', '2026-10-25 22:59:59', '2026-10-25 23:00:00'] as $instant) {
            $this->em->getConnection()->insert('admin_audit_log', [
                'action'=>'test', 'target_type'=>'universe', 'target_id'=>0, 'details'=>'{}', 'created_at'=>$instant,
            ]);
        }
        $reader = new AdminReadRepository($this->em);
        $instant = new \DateTimeImmutable('2026-10-25 17:00:00 UTC');
        $paris = $reader->auditWeek($instant->setTimezone(new \DateTimeZone('Europe/Paris')));
        $tokyo = $reader->auditWeek($instant->setTimezone(new \DateTimeZone('Asia/Tokyo')));
        self::assertCount(7, $paris);
        self::assertSame(3, $paris['2026-10-25']);
        self::assertSame(0, $paris['2026-10-24']);
        self::assertSame(2, $tokyo['2026-10-25']);
        self::assertSame(2, $tokyo['2026-10-26']);
    }

    public function testExpiredAndInterruptedBackupRequestsAreNotReplayed(): void
    {
        $actor = new Player();
        $actor->username = 'BackupTester';
        $actor->email = 'backup@example.test';
        $actor->password = 'unused';
        $this->em->persist($actor);
        $this->em->flush();
        $clock = new MockClock('2026-12-03T10:00:00Z');
        $file = sys_get_temp_dir().'/backup-panel-'.bin2hex(random_bytes(12)).'.json';
        $backup = new AdminDatabaseBackup($this->em, $clock, $file);
        try {
            self::assertFalse($backup->overview()['available']);
            self::assertNull($backup->poll());
            $expired = $backup->overview()['token'];
            self::assertTrue($backup->request($actor, $expired));
            $clock->sleep(181);
            self::assertNull($backup->poll());
            self::assertSame('expired', $backup->overview()['result']);
            self::assertFalse($backup->request($actor, $expired));

            $interrupted = $backup->overview()['token'];
            self::assertTrue($backup->request($actor, $interrupted));
            self::assertSame($interrupted, $backup->poll());
            self::assertNull($backup->poll());
            self::assertSame('unknown', $backup->overview()['result']);
            self::assertFalse($backup->request($actor, $interrupted));

            $failed = $backup->overview()['token'];
            self::assertTrue($backup->request($actor, $failed));
            self::assertSame($failed, $backup->poll());
            $backup->finish($failed, false);
            self::assertSame('failed', $backup->overview()['result']);
            self::assertNull($backup->overview()['lastSuccess']);
            $this->expectException(\LogicException::class);
            $backup->finish($interrupted, true);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove([$file, $file.'.lock']);
        }
    }
}
