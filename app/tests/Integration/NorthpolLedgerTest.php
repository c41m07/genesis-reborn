<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{NorthpolContribution, NorthpolEdition, NorthpolWave, Player, PlayerUniverse, Universe};
use App\Manager\GameManager;
use App\Service\Northpol\{NorthpolLedger, NorthpolOutcome, NorthpolSchedule};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class NorthpolLedgerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;
    private NorthpolLedger $ledger;
    private PlayerUniverse $member;
    private PlayerUniverse $otherMember;
    private NorthpolSchedule $schedule;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }

        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        $this->schedule = NorthpolSchedule::startingOn('2026-12-18', 600);
        $this->clock = new MockClock('2026-12-18T11:40:00Z');
        $this->ledger = new NorthpolLedger($this->em, new GameManager($this->em), $this->clock, new NorthpolOutcome());
        $this->member = $this->createMembership('alpha');
        $this->otherMember = $this->createMembership('beta');
        $this->em->flush();
    }

    public function testPreparationIsIdempotentByUniverseAndDoesNotResolveAnyWave(): void
    {
        $alpha = $this->ledger->prepare($this->member->universe, $this->schedule);
        $alphaRetry = $this->ledger->prepare($this->member->universe, $this->schedule);
        $beta = $this->ledger->prepare($this->otherMember->universe, $this->schedule);

        self::assertSame($alpha->id, $alphaRetry->id);
        self::assertNotSame($alpha->id, $beta->id);
        self::assertSame(2, $this->em->getRepository(NorthpolEdition::class)->count());
        self::assertSame(12, $this->em->getRepository(NorthpolWave::class)->count(['edition' => $alpha, 'resolvedAt' => null]));
        self::assertSame(12, $this->em->getRepository(NorthpolWave::class)->count(['edition' => $beta, 'resolvedAt' => null]));
    }

    public function testRecordingAtTheDeadlineKeepsOneContributionAndIgnoresARedelivery(): void
    {
        $wave = $this->wave();
        $id = $wave->id;
        self::assertTrue($this->ledger->record($wave, false, [$this->member->id, $this->member->id]));
        $this->em->clear();

        $wave = $this->em->find(NorthpolWave::class, $id);
        self::assertFalse($this->ledger->record($wave, true, []));
        self::assertFalse($wave->victory);
        self::assertSame('2026-12-18 11:40:00', $wave->resolvedAt?->format('Y-m-d H:i:s'));
        self::assertSame(1, $this->em->getRepository(NorthpolContribution::class)->count(['wave' => $wave]));
    }

    public function testForeignContributionRollsBackBothTheResultAndPreviousCredits(): void
    {
        $wave = $this->wave();
        $id = $wave->id;
        $db = $this->em->getConnection();

        try {
            $this->ledger->record($wave, true, [$this->member->id, $this->otherMember->id]);
            self::fail('Un joueur d’un autre univers ne doit pas recevoir un crédit.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('univers', $error->getMessage());
        }

        self::assertNull($db->fetchOne('SELECT resolved_at FROM northpol_wave WHERE id = ?', [$id]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_contribution'));
    }

    public function testAnEarlyResultCannotCloseTheWave(): void
    {
        $wave = $this->wave();
        $this->clock->modify('-1 second');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('avant la fin du combat');

        $this->ledger->record($wave, true, []);
    }

    public function testEligibilityRequiresTwelveResultsAndCanCountADefeatWithoutExposingOtherUniverses(): void
    {
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule);
        $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        $this->clock->modify('+7 days');
        foreach ($waves as $wave) {
            if ($wave->waveNumber === 12) {
                self::assertNull($this->ledger->rewardTierFor($edition, $this->member));
            }
            $contributors = in_array($wave->waveNumber, [1, 10], true) ? [$this->member->id] : [];
            $this->ledger->record($wave, $wave->waveNumber <= 9, $contributors);
        }

        self::assertSame(2, $this->ledger->rewardTierFor($edition, $this->member));
        self::assertNull($this->ledger->rewardTierFor($edition, $this->otherMember));
    }

    private function wave(): NorthpolWave
    {
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule);

        return $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 1]);
    }

    private function createMembership(string $slug): PlayerUniverse
    {
        $world = new Universe();
        $world->slug = $slug;
        $world->name = $slug;
        $player = new Player();
        $player->email = $slug.'@example.test';
        $player->username = $slug;
        $player->password = 'unused';
        $membership = new PlayerUniverse();
        $membership->universe = $world;
        $membership->player = $player;
        $membership->joinedAt = new \DateTimeImmutable('2026-12-01T00:00:00Z');

        $this->em->persist($world);
        $this->em->persist($player);
        $this->em->persist($membership);

        return $membership;
    }
}
