<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{AdminAuditLog, Fleet, FleetFuelExpense, FleetShip, Galaxy, NorthpolContribution, NorthpolEdition, NorthpolFlight, NorthpolReward, NorthpolWave, OutboxMessage, Planet, PlanetBuilding, PlanetResource, Player, PlayerUniverse, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Repository\{GameRepository, NorthpolBoardRepository, NorthpolReportRepository};
use App\Message\{FleetArrived, NorthpolConvoyDue, NorthpolRewardsDue, NorthpolWaveDue};
use App\MessageHandler\{FleetArrivedHandler, NorthpolConvoyDueHandler, NorthpolRewardsDueHandler, NorthpolWaveDueHandler};
use App\Service\Colony\ResourceService;
use App\Service\Boost\ResourceBoxUseService;
use App\Entity\PlayerBoost;
use App\Service\Fleet\FleetRecallService;
use App\Service\Notification\OutboxRelay;
use App\Service\Northpol\{NorthpolAdministration, NorthpolArrival, NorthpolBattleSnapshot, NorthpolConvoyWork, NorthpolDeparture, NorthpolFlights, NorthpolLedger, NorthpolOutcome, NorthpolPirateWaves, NorthpolPublication, NorthpolPublishedCalendar, NorthpolRecipe, NorthpolRewardLedger, NorthpolRewardsWork, NorthpolSchedule, NorthpolWaveResolution, NorthpolWaveWork};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class NorthpolLedgerTest extends KernelTestCase
{
    use \App\Tests\Support\WaitsForDatabaseLock;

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

        // Les éditions déjà publiées conservent leurs horaires et leurs convois différés.
        $waves = [];
        $start = new \DateTimeImmutable('2026-12-18T11:30:00Z');
        for ($day = 0; $day < 6; ++$day) {
            $waves[count($waves) + 1] = $start->modify("+$day days");
            $waves[count($waves) + 1] = $start->modify("+$day days +8 hours");
        }
        $this->schedule = NorthpolSchedule::fromCalendar($waves, 600, new \DateTimeImmutable('2026-12-24T08:00:00Z'), new \DateTimeImmutable('2026-12-24T23:00:00Z'));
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

    public function testAdminPreviewAndConfirmedDraftNeverPublishNorArmNorthpol(): void
    {
        [$admin, $system, $service] = $this->adminDraftFixture();
        $preview = $service->preview($admin, $this->member->universe->id, $system->id, '2026-12-19');
        self::assertCount(12, $preview['schedule']->waves);
        self::assertSame('2026-12-18T23:30:00+00:00', $preview['schedule']->waves[1]->format(DATE_ATOM));
        self::assertSame('2026-12-19T21:40:00+00:00', $preview['schedule']->dispatchAt->format(DATE_ATOM));
        self::assertSame('2026-12-19T21:40:00+00:00', $preview['schedule']->deliveryAt->format(DATE_ATOM));
        self::assertSame(0, $this->em->getRepository(NorthpolEdition::class)->count());
        self::assertSame(0, $this->em->getRepository(AdminAuditLog::class)->count());

        $draft = $service->saveDraft($admin, $preview);
        self::assertSame($draft->id, $service->saveDraft($admin, $preview)->id);
        self::assertSame($system->id, $draft->destinationSystem->id);
        self::assertNull($draft->publishedAt);
        self::assertNull($draft->rewardPackages);
        self::assertSame(12, $this->em->getRepository(NorthpolWave::class)->count(['edition' => $draft, 'workToken' => null]));
        self::assertSame(0, $this->em->getRepository(OutboxMessage::class)->count());

        $audit = $this->em->getRepository(AdminAuditLog::class)->findBy(['action' => 'northpol_draft_prepared']);
        self::assertCount(1, $audit);
        self::assertSame($draft->id, $audit[0]->targetId);
        self::assertSame($admin->id, $audit[0]->actor->id);
    }

    public function testAdminPreviewRejectsPlayerCrossUniverseAndClosedUniverse(): void
    {
        [$admin, $system, $service] = $this->adminDraftFixture();
        $world = $this->member->universe;
        $world->endsAt = new \DateTimeImmutable('2026-12-19T21:39:59Z');
        $this->em->flush();
        foreach ([
            [$this->otherMember->player, $world->id, 'réservée à l’administration', '2026-12-19'],
            [$admin, $this->otherMember->universe->id, 'système appartenant', '2026-12-19'],
            [$admin, $world->id, 'jusqu’à la livraison', '2026-12-19'],
            [$admin, $world->id, 'doit encore être à venir', '2026-12-18'],
        ] as [$actor, $worldId, $message, $date]) {
            try {
                $service->preview($actor, $worldId, $system->id, $date);
                self::fail('Un aperçu invalide doit être refusé avant toute écriture.');
            } catch (\DomainException $error) {
                self::assertStringContainsString($message, $error->getMessage());
            }
        }
        self::assertSame(0, $this->em->getRepository(NorthpolEdition::class)->count());
    }

    public function testAChangedSystemInvalidatesTheSavedAdminPreview(): void
    {
        [$admin, $system, $service] = $this->adminDraftFixture();
        $preview = $service->preview($admin, $this->member->universe->id, $system->id, '2026-12-19');
        $system->name = 'Nouveau nom';
        $this->em->flush();
        $connection = $this->em->getConnection();

        try {
            $service->saveDraft($admin, $preview);
            self::fail('Une confirmation périmée ne doit rien enregistrer.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('nouvel aperçu', $error->getMessage());
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM northpol_edition'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM admin_audit_log'));
    }

    public function testLosingAdminRightsAfterPreviewRejectsTheConfirmation(): void
    {
        [$admin, $system, $service] = $this->adminDraftFixture();
        $preview = $service->preview($admin, $this->member->universe->id, $system->id, '2026-12-19');
        // Simuler le retrait du rôle depuis une autre requête. L'instance
        // chargée par le formulaire croit encore disposer du rôle.
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE player SET roles = ? WHERE id = ?', ['[]', $admin->id]);
        self::assertContains('ROLE_ADMIN', $admin->getRoles());

        try {
            $service->saveDraft($admin, $preview);
            self::fail('Les droits retirés depuis l’aperçu doivent être relus.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('réservée à l’administration', $error->getMessage());
        }
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_edition'));
    }

    /** @return array{Player, SolarSystem, NorthpolAdministration} */
    private function adminDraftFixture(): array
    {
        $admin = $this->member->player;
        $admin->roles = ['ROLE_ADMIN'];
        [$fleet] = $this->outboundFleet($this->member, '2026-12-19T11:30:00Z');
        $this->em->flush();
        $catalog = self::getContainer()->get(\App\Service\Catalog\GameCatalog::class);
        $service = new NorthpolAdministration($this->em, new GameManager($this->em), $this->ledger, $catalog, $this->clock);

        return [$admin, $fleet->destinationSystem, $service];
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

    public function testAnArrivalAtTheCutoffWaitsForItsWorkerAndFreezesCompositionOnce(): void
    {
        $wave = $this->wave();
        $this->clock->modify('-20 minutes');
        $flights = new NorthpolFlights($this->em, new GameManager($this->em), $this->clock);
        [$fleet, $ship] = $this->outboundFleet($this->member, '2026-12-18T11:30:00Z');
        $this->ledger->prepare($this->member->universe, $this->schedule, $fleet->destinationSystem);
        $receipt = $flights->register($wave, $fleet);
        self::assertSame($receipt->id, $flights->register($wave, $fleet)->id);
        self::assertNull($flights->lineup($wave));
        self::assertFalse($flights->admit($wave, $fleet, $fleet->dispatchToken));

        $this->clock->modify('+11 minutes');
        self::assertNull($flights->lineup($wave));
        self::assertFalse($flights->admit($wave, $fleet, 'old-token'));
        self::assertFalse($flights->withdraw($wave, $fleet, $fleet->dispatchToken));
        self::assertTrue($flights->admit($wave, $fleet, $fleet->dispatchToken));
        $ship->quantity = 2;
        $this->em->flush();
        self::assertFalse($flights->admit($wave, $fleet, $fleet->dispatchToken));

        $waveId = $wave->id;
        $this->em->clear();
        $wave = $this->em->find(NorthpolWave::class, $waveId);
        self::assertSame([[
            'fleetId' => $fleet->id,
            'membershipId' => $this->member->id,
            'composition' => [['slug' => 'fighter', 'tier' => 'basic', 'quantity' => 5]],
        ]], $flights->lineup($wave));
        self::assertSame(1, $this->em->getRepository(NorthpolFlight::class)->count());
    }

    public function testAnArrivalAfterTheCutoffCannotBeRegistered(): void
    {
        $wave = $this->wave();
        $this->clock->modify('-20 minutes');
        $flights = new NorthpolFlights($this->em, new GameManager($this->em), $this->clock);
        [$fleet] = $this->outboundFleet($this->member, '2026-12-18T11:30:01Z');
        $this->ledger->prepare($this->member->universe, $this->schedule, $fleet->destinationSystem);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('avant la vague');

        $flights->register($wave, $fleet);
    }

    public function testAFlightFromAnotherUniverseCannotRegister(): void
    {
        $wave = $this->wave();
        $this->clock->modify('-20 minutes');
        $flights = new NorthpolFlights($this->em, new GameManager($this->em), $this->clock);
        [$fleet] = $this->outboundFleet($this->otherMember, '2026-12-18T11:30:00Z');
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('dans cet univers');

        $flights->register($wave, $fleet);
    }

    public function testAWithdrawnFlightDoesNotBlockTheWaveOrRejoinOnRedelivery(): void
    {
        $wave = $this->wave();
        $this->clock->modify('-20 minutes');
        $flights = new NorthpolFlights($this->em, new GameManager($this->em), $this->clock);
        [$fleet] = $this->outboundFleet($this->member, '2026-12-18T11:30:00Z');
        $this->ledger->prepare($this->member->universe, $this->schedule, $fleet->destinationSystem);
        $flights->register($wave, $fleet);
        $token = $fleet->dispatchToken;

        self::assertFalse($flights->withdraw($wave, $fleet, 'old-token'));
        self::assertTrue($flights->withdraw($wave, $fleet, $token));
        self::assertFalse($flights->withdraw($wave, $fleet, $token));
        $this->clock->modify('+11 minutes');
        self::assertFalse($flights->admit($wave, $fleet, $token));
        self::assertSame([], $flights->lineup($wave));
    }

    public function testRealDepartureAndWorkerReserveAndBurnFuelOnce(): void
    {
        [$origin, $wave, $ship, $hydrogen] = $this->prepareDeparture();
        $container = self::getContainer();
        $departure = $container->get(NorthpolDeparture::class);
        $manifest = ['fighter' => ['basic' => 3]];
        $request = str_repeat('a', 32);
        $receipt = $departure->send($this->member, $origin, $wave, $manifest, 1, $request);

        self::assertInstanceOf(NorthpolFlight::class, $receipt);
        self::assertSame(2, $ship->quantity);
        $fleet = $this->em->find(Fleet::class, $receipt->fleetId);
        $reserved = $fleet->reservedFuel;
        self::assertGreaterThan(0, $reserved);
        self::assertEqualsWithDelta(100 - $reserved, $hydrogen->currentStock, 0.000001);
        self::assertSame($receipt->dispatchToken, $fleet->dispatchToken);
        self::assertNull($departure->send($this->member, $origin, $wave, $manifest, 1, $request));
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count(['kind' => OutboxMessage::NORTHPOL_FLEET]));

        $fleetId = $fleet->id;
        $receiptId = $receipt->id;
        $shipId = $ship->id;
        $relay = $container->get(OutboxRelay::class);
        $async = $container->get('messenger.transport.async');
        $handler = $container->get(FleetArrivedHandler::class);
        $relay->run();
        self::assertSame([], $async->getSent());
        $this->clock->sleep($fleet->travelSeconds + 1);
        $relay->run();
        $messages = array_map(static fn ($envelope) => $envelope->getMessage(), $async->getSent());
        self::assertCount(1, $messages);
        self::assertInstanceOf(FleetArrived::class, $messages[0]);
        $handler(new FleetArrived($fleetId, 'outdated-token'));
        self::assertSame('traveling', $this->em->find(Fleet::class, $fleetId)->status);
        $handler($messages[0]);
        $handler($messages[0]);

        $this->em->clear();
        $fleet = $this->em->find(Fleet::class, $fleetId);
        $receipt = $this->em->find(NorthpolFlight::class, $receiptId);
        self::assertSame(NorthpolArrival::WAITING, $fleet->status);
        self::assertSame([['slug' => 'fighter', 'tier' => 'basic', 'quantity' => 3]], $receipt->composition);
        self::assertEqualsWithDelta($reserved / 2, $fleet->reservedFuel, 0.000001);
        self::assertSame(1, $this->em->getRepository(FleetFuelExpense::class)->count(['fleetId' => $fleet->id]));
        self::assertSame(2, $this->em->find(FleetShip::class, $shipId)->quantity);
    }

    public function testOrbitDefendsWithSurvivorsWhenWavesAndExpiryRunConcurrently(): void
    {
        $this->schedule = NorthpolSchedule::startingOn('2026-12-19', 600);
        $this->clock = new MockClock('2026-12-18T23:40:00Z');
        [$origin, $first, $stock] = $this->prepareDeparture();
        $container = self::getContainer();
        $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $first->edition], ['waveNumber' => 'ASC']);
        $second = $waves[1];
        $third = $waves[2];
        $work = $container->get(NorthpolWaveWork::class);
        foreach ([$first, $second, $third] as $wave) {
            $work->schedule($wave, [$this->raider()], [], 1, 37, 5, 1);
        }
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $second, ['fighter' => ['basic' => 3]], 1, str_repeat('a', 32), orbitHours: 3,
        );
        self::assertSame($first->id, $receipt->wave->id);
        $fleet = $this->em->find(Fleet::class, $receipt->fleetId);
        $outbound = new FleetArrived($fleet->id, $fleet->dispatchToken);
        $arrival = $container->get(FleetArrivedHandler::class);
        $this->clock->sleep($fleet->travelSeconds);
        $arrival($outbound);
        $arrival($outbound);
        self::assertSame('orbiting', $fleet->status);
        self::assertGreaterThan(0, $fleet->orbitFuel);
        self::assertEquals($receipt->dueAt->modify('+3 hours'), $fleet->arrivalAt);
        $expiry = new FleetArrived($fleet->id, $fleet->dispatchToken);
        $this->clock->modify('+3 hours');
        $work->process($second->id, $second->workToken);
        self::assertNull($second->battleInput);
        self::assertTrue($second->awaitingArrivals);
        $arrival($expiry);
        self::assertSame('orbiting', $fleet->status);
        $work->process($first->id, $first->workToken);
        self::assertSame($second->id, $receipt->wave->id);
        self::assertSame(2, $receipt->composition[0]['quantity']);
        self::assertFalse($second->awaitingArrivals);

        // Les deux workers se présentent réellement sur le même verrou MariaDB.
        $db = $this->em->getConnection();
        $workers = [];
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM player_universe WHERE id = ? FOR UPDATE', [$this->member->id]);
            foreach ([['wave', $second->id, $second->workToken], ['expiry', $fleet->id, $expiry->dispatchToken]] as [$kind, $id, $token]) {
                $worker = new \Symfony\Component\Process\Process([
                    PHP_BINARY, dirname(__DIR__).'/Support/concurrent_northpol.php', $this->clock->now()->format(DATE_ATOM), $kind, (string) $id, $token,
                ], timeout: 25);
                $workers[] = $worker;
                $worker->start();
                $this->waitForLock($worker, 'player_universe');
            }
            $db->commit();
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            }
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
        $this->em->refresh($second);
        $this->em->refresh($fleet);
        $this->em->refresh($receipt);
        self::assertSame(2, $second->battleInput['defenders'][0]['units'][0]['quantity']);
        self::assertSame([], $receipt->composition);
        self::assertNotNull($second->resolvedAt);
        $work->process($second->id, $second->workToken);
        $arrival($expiry);
        $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
        self::assertSame('returning', $fleet->status);
        self::assertEquals(0, $fleet->orbitFuel);
        $this->clock->modify('+2 hours');
        $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
        $work->process($third->id, $third->workToken);
        self::assertSame([], $third->battleInput['defenders']);
        self::assertSame('completed', $fleet->status);
        self::assertSame(2, $this->em->getRepository(NorthpolContribution::class)->count(['membership' => $this->member]));
        self::assertSame(3, $this->em->getRepository(FleetFuelExpense::class)->count(['fleetId' => $fleet->id]));
        self::assertSame(4, $stock->quantity);
    }

    public function testAnOrbiterCanRecallEarlyAndBurnsOnlyTheElapsedOrbit(): void
    {
        [$origin, $wave] = $this->prepareDeparture();
        $container = self::getContainer();
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('b', 32), orbitHours: 2,
        );
        $fleet = $this->em->find(Fleet::class, $receipt->fleetId);
        $arrival = $container->get(FleetArrivedHandler::class);
        $this->clock->sleep($fleet->travelSeconds);
        $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
        $this->clock->sleep(120);
        $recall = $container->get(FleetRecallService::class);
        $quote = $recall->preview($this->member, $fleet);
        self::assertEqualsWithDelta($fleet->orbitFuel / 60, $quote['spent_now'], 0.000001);
        self::assertGreaterThan(0, $quote['unused_fuel']);
        self::assertTrue($recall->recall($this->member, $fleet->id, null, $quote['version'], str_repeat('c', 32)));
        self::assertNotNull($receipt->withdrawnAt);
        $this->clock->modify('+1 hour');
        self::assertSame([], $container->get(NorthpolFlights::class)->lineup($wave));
    }

    public function testAnArrivedNorthpolFleetStaysVisibleOnlyInItsOwnersMissions(): void
    {
        [$origin, $wave] = $this->prepareDeparture();
        $container = self::getContainer();
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('e', 32),
        );
        $fleetId = $receipt->fleetId;
        $sameUniverse = $this->createMembership('alpha-neighbour', $this->member->universe);
        $this->em->flush();
        $repo = $container->get(GameRepository::class);
        self::assertSame('traveling', $repo->fleetMissionPage($this->member, null, 1, allColonies: true)['fleets'][0]->status);

        $this->clock->modify('+12 minutes');
        $container->get(FleetArrivedHandler::class)(new FleetArrived($fleetId, $receipt->dispatchToken));
        $missions = $repo->fleetMissionPage($this->member, $origin, 1, focusId: $fleetId);
        self::assertSame(1, $missions['count']);
        self::assertSame($fleetId, $missions['fleets'][0]->id);
        self::assertSame(NorthpolArrival::WAITING, $missions['fleets'][0]->status);
        self::assertNull($missions['fleets'][0]->arrivalAt);
        foreach ([$sameUniverse, $this->otherMember] as $viewer) {
            self::assertSame([], $repo->fleetMissionPage($viewer, null, 1, focusId: $fleetId, allColonies: true)['fleets']);
        }
        self::assertSame([], $repo->activeFleetsInUniverse($this->member->universe));

        $data = [
            'membership' => $this->member,
            'active_fleets' => $missions['fleets'],
            'active_fleet_count' => $missions['count'],
            'fleet_page' => 'missions',
        ];
        $twig = $container->get('twig');
        $full = new \Symfony\Component\DomCrawler\Crawler($twig->render('ui/flights.html.twig', $data));
        $card = $full->filter('#fleet-'.$fleetId);
        self::assertSame('northpol_waiting', $card->attr('data-status'));
        self::assertStringContainsString('Défense de Northpol', $card->text());
        self::assertStringContainsString('En attente de la résolution de la vague.', $card->text());
        self::assertCount(0, $card->filter('[role="progressbar"], .fleet-recall-link'));
        $summary = new \Symfony\Component\DomCrawler\Crawler($twig->render('fleet/_mission_summary.html.twig', $data));
        self::assertStringContainsString('Défense de Northpol', $summary->filter('li a')->text());
        self::assertStringContainsString('#fleet-'.$fleetId, $summary->filter('li a')->attr('href'));
        self::assertStringContainsString('En attente de la résolution de la vague.', $summary->filter('li')->text());
        self::assertCount(0, $summary->filter('time'));

        if ($this->em->getConnection()->getParams()['driver'] === 'pdo_sqlite') {
            $twig->setLoader(new \Twig\Loader\ChainLoader([
                new \Twig\Loader\ArrayLoader(['base.html.twig' => "{% set chrome = {membership:membership, serverNow:''} %}{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>"]),
                $twig->getLoader(),
            ]));
        }
        $client = new \Symfony\Bundle\FrameworkBundle\KernelBrowser(self::$kernel, ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $client->catchExceptions(false);
        $url = '/flottes?fleet='.$fleetId;
        $client->loginUser($this->member->player);
        $page = $client->request('GET', $url);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(1, $page->filter('#fleet-'.$fleetId.'[data-status="northpol_waiting"]'));
        $client->loginUser($sameUniverse->player);
        $page = $client->request('GET', $url);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertCount(0, $page->filter('#fleet-'.$fleetId));
    }

    public function testRealRecallReturnsOnceAndNeverAdmitsTheFleet(): void
    {
        [$origin, $wave, $ship] = $this->prepareDeparture();
        $container = self::getContainer();
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('c', 32),
        );
        $fleetId = $receipt->fleetId;
        $firstId = $receipt->id;
        $shipId = $ship->id;
        $waveId = $wave->id;
        $outboundToken = $receipt->dispatchToken;
        $fleet = $this->em->find(Fleet::class, $fleetId);
        $this->clock->sleep(15);
        $recall = $container->get(FleetRecallService::class);
        $quote = $recall->preview($this->member, $fleet);
        self::assertTrue($recall->recall($this->member, $fleetId, null, $quote['version'], str_repeat('d', 32)));
        self::assertNotNull($receipt->withdrawnAt);
        $returnToken = $fleet->dispatchToken;
        self::assertNotSame($outboundToken, $returnToken);
        $handler = $container->get(FleetArrivedHandler::class);
        $handler(new FleetArrived($fleetId, $returnToken));
        self::assertSame('returning', $fleet->status);

        $this->clock->modify('+20 minutes');
        $relay = $container->get(OutboxRelay::class);
        $relay->run();
        $seen = [];
        foreach ($container->get('messenger.transport.async')->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof FleetArrived && $message->fleetId === $fleetId) {
                $seen[$message->dispatchToken] = $message;
            }
        }
        self::assertCount(2, $seen);
        $handler = $container->get(FleetArrivedHandler::class);
        $handler($seen[$outboundToken]);
        $handler($seen[$returnToken]);
        $handler($seen[$returnToken]);

        $this->em->clear();
        $fleet = $this->em->find(Fleet::class, $fleetId);
        $receipt = $this->em->find(NorthpolFlight::class, $firstId);
        self::assertSame('completed', $fleet->status);
        self::assertNull($receipt->composition);
        self::assertSame(5, $this->em->find(FleetShip::class, $shipId)->quantity);
        self::assertSame([], $container->get(NorthpolFlights::class)->lineup($this->em->find(NorthpolWave::class, $waveId)));
    }

    /** @return array{Planet, NorthpolWave, FleetShip, PlanetResource} */
    private function prepareDeparture(): array
    {
        $this->clock->modify('-20 minutes');
        $container = self::getContainer();
        $container->set('clock', $this->clock);
        [$idle, $ship] = $this->outboundFleet($this->member, '2026-12-18T11:30:00Z');
        $origin = $idle->homePlanet;
        $origin->position = 9;
        $system = $idle->destinationSystem;
        $idle->mission = 'idle';
        $idle->status = 'idle';
        $idle->arrivalAt = null;
        $idle->departureAt = null;
        $idle->destinationSystem = null;
        $idle->dispatchToken = '';
        $container->get(ResourceService::class)->initialize($origin);
        $this->em->flush();
        $hydrogen = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $origin, 'resourceType' => 'hydrogen']);
        $hydrogen->currentStock = 100;
        $hydrogen->productionRate = 0;
        $this->em->flush();

        $edition = $this->ledger->prepare($this->member->universe, $this->schedule, $system);
        $wave = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 1]);

        return [$origin, $wave, $ship, $hydrogen];
    }

    public function testDepartureWithInsufficientShipsDoesNotReserveAnOrder(): void
    {
        $this->clock->modify('-20 minutes');
        $container = self::getContainer();
        $container->set('clock', $this->clock);
        [$idle, $ship] = $this->outboundFleet($this->member, '2026-12-18T11:30:00Z');
        $origin = $idle->homePlanet;
        $system = $idle->destinationSystem;
        $idle->mission = 'idle';
        $idle->status = 'idle';
        $idle->arrivalAt = null;
        $idle->departureAt = null;
        $idle->destinationSystem = null;
        $this->em->flush();
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule, $system);
        $wave = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 1]);
        $db = $this->em->getConnection();

        try {
            $container->get(NorthpolDeparture::class)->send($this->member, $origin, $wave, ['fighter' => ['basic' => 6]], 1, str_repeat('b', 32));
            self::fail('Le départ doit refuser une quantité supérieure au stock.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Vaisseaux indisponibles', $error->getMessage());
        }

        self::assertSame(5, (int) $db->fetchOne('SELECT quantity FROM fleet_ship WHERE id = ?', [$ship->id]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_flight'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM action_receipt'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM outbox_message'));
    }

    public function testFrozenBattleWaitsForLateArrivalAndReusesOriginalProfilesOnReplay(): void
    {
        [$origin, $wave] = $this->prepareDeparture();
        $container = self::getContainer();
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('e', 32),
        );
        $snapshots = $container->get(NorthpolBattleSnapshot::class);
        $raiders = [$this->raider()];
        self::assertNull($snapshots->freeze($wave, $raiders, [], 5, 37, 5, 1));
        $this->clock->modify('+20 minutes');
        self::assertNull($snapshots->freeze($wave, $raiders, [], 5, 37, 5, 1));
        $container->get(FleetArrivedHandler::class)(new FleetArrived($receipt->fleetId, $receipt->dispatchToken));
        $first = $snapshots->freeze($wave, $raiders, [], 5, 37, 5, 1);

        self::assertSame($raiders, $first['raiders']);
        self::assertSame(37, $first['seed']);
        self::assertSame($receipt->fleetId, $first['defenders'][0]['fleetId']);
        self::assertSame($this->member->id, $first['defenders'][0]['membershipId']);
        self::assertSame(3, $first['defenders'][0]['units'][0]['quantity']);
        self::assertArrayHasKey('base_attack', $first['defenders'][0]['units'][0]);
        $waveId = $wave->id;
        $this->em->clear();
        $wave = $this->em->find(NorthpolWave::class, $waveId);
        self::assertSame($first, $snapshots->freeze($wave, [['slug' => 'other', 'quantity' => 1]], [], 1, 44, 1, 600));
        self::assertNull($wave->resolvedAt);
    }

    public function testBattleAppliesItsLossesCreditsAndSurvivorsReturnOnlyOnce(): void
    {
        [$origin, $wave, $stock] = $this->prepareDeparture();
        $container = self::getContainer();
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('f', 32),
        );
        $fleetId = $receipt->fleetId;
        $stockId = $stock->id;
        $handler = $container->get(FleetArrivedHandler::class);
        $this->clock->modify('+20 minutes');
        $handler(new FleetArrived($fleetId, $receipt->dispatchToken));
        $resolution = $container->get(NorthpolWaveResolution::class);
        self::assertFalse($resolution->close($wave));
        $snapshots = $container->get(NorthpolBattleSnapshot::class);
        $snapshots->freeze($wave, [$this->raider()], [], 1, 37, 5, 1);
        self::assertTrue($resolution->close($wave));
        self::assertFalse($resolution->close($wave));
        self::assertTrue($wave->victory);
        self::assertSame(1, $this->em->getRepository(NorthpolContribution::class)->count(['wave' => $wave]));
        $fleet = $this->em->find(Fleet::class, $fleetId);
        $survivors = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'fighter']);
        self::assertSame(2, $survivors->quantity);
        self::assertSame('returning', $fleet->status);

        $this->clock->modify('+30 minutes');
        $token = $fleet->dispatchToken;
        $relay = $container->get(OutboxRelay::class);
        $relay->run();
        $returns = [];
        foreach ($container->get('messenger.transport.async')->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof FleetArrived && $message->fleetId === $fleetId && $message->dispatchToken === $token) {
                $returns[] = $message;
            }
        }
        self::assertCount(1, $returns);
        $handler($returns[0]);
        $handler($returns[0]);
        $this->em->clear();
        self::assertSame('completed', $this->em->find(Fleet::class, $fleetId)->status);
        self::assertSame(4, $this->em->find(FleetShip::class, $stockId)->quantity);
    }

    public function testOnlyAnAdminCanPublishAndTheRecipeCommandRejectsAnOrdinaryDatabase(): void
    {
        [$colony, $first] = $this->prepareDeparture();
        $catalog = self::getContainer()->get(\App\Service\Catalog\GameCatalog::class);
        $administration = new NorthpolAdministration($this->em, new GameManager($this->em), $this->ledger, $catalog, $this->clock);
        $command = new \App\Command\NorthpolRecipeCommand($this->em, $administration, $this->publication());
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(1, $tester->execute(['admin' => '1', 'universe' => '1', 'system' => '1', 'first-day' => '2026-12-19']));
        self::assertStringContainsString('Recette refusée', $tester->getDisplay());
        $db = $this->em->getConnection();
        try {
            $this->publication()->publish($this->member->player, $first->edition, NorthpolRecipe::plans(), NorthpolRecipe::packages());
            self::fail('Un joueur ne peut pas publier une édition.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('réservée à l’administration', $error->getMessage());
        }
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM outbox_message'));
    }

    public function testOverlappingPublishedEditionsInTheSameUniverseAreRejected(): void
    {
        [$colony, $first] = $this->prepareDeparture();
        $actor = $this->member->player;
        $actor->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $firstEdition = $first->edition;
        $secondEdition = $this->ledger->prepare($firstEdition->universe, NorthpolSchedule::startingOn('2026-12-19', 600), $firstEdition->destinationSystem);
        $publication = $this->publication();
        self::assertTrue($publication->publish($actor, $firstEdition, NorthpolRecipe::plans(), NorthpolRecipe::packages()));
        $db = $this->em->getConnection();

        try {
            $publication->publish($actor, $secondEdition, NorthpolRecipe::plans(), NorthpolRecipe::packages());
            self::fail('Deux éditions publiées ne peuvent pas occuper le même créneau.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('occupe déjà ce créneau', $error->getMessage());
        }
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_edition WHERE published_at IS NOT NULL'));
        self::assertSame(12, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_wave WHERE work_token IS NOT NULL'));
    }

    public function testInvalidSixthPlanLeavesTheDraftEntirelyUnarmed(): void
    {
        [$colony, $first] = $this->prepareDeparture();
        $actor = $this->member->player;
        $actor->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $editionId = $first->edition->id;
        $plans = NorthpolRecipe::plans();
        $plans[6]['raiders'] = [];
        $db = $this->em->getConnection();

        try {
            $this->publication()->publish($actor, $first->edition, $plans, NorthpolRecipe::packages());
            self::fail('Un échec pendant l’armement doit annuler la publication entière.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('configuration de la vague', $error->getMessage());
        }

        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_wave WHERE edition_id = ? AND work_token IS NOT NULL', [$editionId]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_edition WHERE id = ? AND (published_at IS NOT NULL OR reward_token IS NOT NULL)', [$editionId]));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM outbox_message'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM admin_audit_log'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testNorthpolRecipePlaysFromPublicationToOneConvoyReceipt(bool $valueDestroyed): void
    {
        if ($valueDestroyed) {
            $this->schedule = NorthpolSchedule::startingOn('2026-12-19', 600);
            $this->clock = new MockClock('2026-12-18T23:40:00Z');
        }
        [$colony, $first, $ship, $hydrogen] = $this->prepareDeparture();
        $edition = $first->edition;
        $editionId = $edition->id;
        $memberId = $this->member->id;
        $colonyId = $colony->id;
        $actor = $this->member->player;
        $actor->roles = ['ROLE_ADMIN'];
        $ship->quantity = $valueDestroyed ? 300 : 20;
        if ($valueDestroyed) {
            $ship->slug = 'battleship';
            $ship->tier = 'superior';
        }
        $hydrogen->currentStock = $valueDestroyed ? 20000 : 1000;
        $this->em->flush();

        $container = self::getContainer();
        $publication = $this->publication();
        $board = $container->get(NorthpolBoardRepository::class);
        self::assertNull($board->published($this->member));
        self::assertNull($board->nextOpenWave($this->member));
        $plans = NorthpolRecipe::plans();
        if ($valueDestroyed) {
            $plans = $container->get(NorthpolPirateWaves::class)->plans($edition->universe);
            foreach (array_keys($plans) as $number) {
                $plans[$number]['seed'] = $number;
            }
        }
        self::assertTrue($publication->publish($actor, $edition, $plans, $valueDestroyed ? NorthpolPirateWaves::REWARD : NorthpolRecipe::packages()));
        self::assertFalse($publication->publish($actor, $edition, [], []));
        self::assertSame($editionId, $board->published($this->member)->id);
        self::assertNull($board->published($this->otherMember, $editionId));
        self::assertSame(12, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolWaveDue::KIND]));
        self::assertSame(1, $this->em->getRepository(AdminAuditLog::class)->count(['action' => 'northpol_edition_published']));

        $relay = $container->get(OutboxRelay::class);
        $transport = $container->get('messenger.transport.async');
        $cursor = 0;
        // Utiliser les messages réellement publiés par le relais, comme le
        // worker. Les rejouer pour vérifier les crédits, retours et remises.
        $drain = function () use ($relay, $transport, $container, &$cursor): void {
            do {
                $relay->run();
                $sent = $transport->getSent();
                $pending = array_slice($sent, $cursor);
                $cursor = count($sent);
                foreach ($pending as $entry) {
                    $message = $entry->getMessage();
                    $handler = match (true) {
                        $message instanceof FleetArrived => $container->get(FleetArrivedHandler::class),
                        $message instanceof NorthpolWaveDue => $container->get(NorthpolWaveDueHandler::class),
                        $message instanceof NorthpolRewardsDue => $container->get(NorthpolRewardsDueHandler::class),
                        $message instanceof NorthpolConvoyDue => $container->get(NorthpolConvoyDueHandler::class),
                        default => throw new \LogicException('Message inattendu pendant la recette de Northpol.'),
                    };
                    $handler($message);
                    $handler($message);
                }
            } while ($pending !== []);
        };
        $advance = function (\DateTimeImmutable $time): void {
            $delta = $time->getTimestamp() - $this->clock->now()->getTimestamp();
            self::assertGreaterThanOrEqual(0, $delta);
            $this->clock->sleep($delta);
        };
        $drain();
        if ($valueDestroyed) {
            $edition = $this->em->find(NorthpolEdition::class, $editionId);
            $colony = $this->em->find(Planet::class, $colonyId);
            $member = $this->em->find(PlayerUniverse::class, $memberId);
            $other = $this->em->find(PlayerUniverse::class, $this->otherMember->id);
            self::assertFalse($container->get(NorthpolConvoyWork::class)->preselectDestination($other, $edition, $colony));
            self::assertTrue($container->get(NorthpolConvoyWork::class)->preselectDestination($member, $edition, $colony));
            $this->em->refresh($edition);
            self::assertSame($colonyId, $edition->rewardDestinations[$memberId]);
        }

        foreach ($this->schedule->waves as $number => $start) {
            $edition = $this->em->find(NorthpolEdition::class, $editionId);
            $wave = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => $number]);
            if ($valueDestroyed ? $number === 1 : $number <= 9) {
                $advance($start->modify('-10 minutes'));
                $member = $this->em->find(PlayerUniverse::class, $memberId);
                $origin = $this->em->find(Planet::class, $colonyId);
                $departure = $container->get(NorthpolDeparture::class);
                $composition = $valueDestroyed ? ['battleship' => ['superior' => 300]] : ['fighter' => ['basic' => 3]];
                $hours = $valueDestroyed ? 24 : 0;
                $departure->preview($member, $origin, $wave, $composition, 1, $hours);
                $flight = $departure->send($member, $origin, $wave, $composition, 1, substr(hash('sha256', 'northpol-recipe-'.$number), 0, 32), orbitHours: $hours);
                self::assertNotNull($flight);
                $advance($start);
                $drain();
            }
            $advance($start->modify('+10 minutes'));
            if ($valueDestroyed && $number === 12) {
                $this->metalAtClock($colonyId);
                $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $colonyId, 'resourceType' => 'metal']);
                $metal->currentStock = $container->get(ResourceService::class)->capacity($colony, 'metal', []);
                $this->em->flush();
                $beforeDelivery = $this->metalAtClock($colonyId);
                $drain();
                self::assertSame($beforeDelivery, $this->metalAtClock($colonyId));
            } else {
                $drain();
            }
            $advance($start->modify('+30 minutes'));
            $drain();
        }
        $member = $this->em->find(PlayerUniverse::class, $memberId);
        $view = $board->board($member, $editionId);
        self::assertSame($valueDestroyed ? 12 : 9, $view['wins']);
        self::assertSame($valueDestroyed ? 12 : 9, $view['credits']);
        self::assertSame(0, $view['pending']);
        $reward = $this->em->getRepository(NorthpolReward::class)->findOneBy(['edition' => $editionId, 'membership' => $memberId]);
        self::assertNotNull($reward);
        self::assertSame(4, $reward->tier);

        if ($valueDestroyed) {
            self::assertEquals($this->schedule->dispatchAt, $reward->dispatchedAt);
            self::assertEquals($this->schedule->deliveryAt, $reward->deliveredAt);
            self::assertSame(1, $this->em->getRepository(NorthpolReward::class)->count());
            $boxes = $this->em->getRepository(PlayerBoost::class)->findBy(['playerUniverse' => $member, 'sourceType' => 'northpol_convoy']);
            self::assertCount(1, $boxes);
            $box = $boxes[0];
            self::assertTrue($reward->deliverySnapshot['boxed']);
            self::assertEquals($reward->deliveredAt->modify('+1 year')->getTimestamp(), $box->payload['expires_at']);
            $expected = [];
            foreach ($plans as $plan) {
                foreach ($plan['raiders'] as $unit) {
                    foreach ($unit['replacement_cost'] as $slug => $cost) {
                        if ($cost > 0) {
                            $expected[$slug] = ($expected[$slug] ?? 0) + $unit['quantity'] * $cost;
                        }
                    }
                }
            }
            self::assertEquals($expected, $box->payload['resources']);
            self::assertEquals($reward->cargo['resources'], $box->payload['resources']);
            $second = $this->anotherColony($this->em->find(Planet::class, $colonyId));
            $usage = $container->get(ResourceBoxUseService::class);
            $before = $this->metalAtClock($second->id);
            $key = str_repeat('9', 32);
            self::assertSame(['metal' => 291], $usage->withdraw($member, $box->id, $second->id, $key, ['metal' => '291']));
            self::assertFalse($usage->withdraw($member, $box->id, $second->id, $key, ['metal' => '291']));
            self::assertSame($before + 291, $this->metalAtClock($second->id));
            self::assertSame($expected['metal'] - 291, $box->payload['resources']['metal']);
            return;
        }
        self::assertSame(180, $reward->cargo['resources']['metal']);
        self::assertNull($reward->deliveredAt);
        $rewardId = $reward->id;
        $this->metalAtClock($colonyId);
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $colonyId, 'resourceType' => 'metal']);
        $metal->currentStock = 100.0;
        $metal->productionRate = 0;
        $this->em->flush();
        self::assertSame($colonyId, $reward->targetPlanetId);
        $advance($this->schedule->dispatchAt);
        $drain();
        self::assertNull($this->em->find(NorthpolReward::class, $rewardId)->deliveredAt);
        $advance($this->schedule->deliveryAt);
        $before = $this->metalAtClock($colonyId);
        $drain();
        $delivered = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertNotNull($delivered->deliveredAt, (string) $delivered->deliveryBlock);
        self::assertSame($before + $delivered->cargo['resources']['metal'], $this->metalAtClock($colonyId));
        self::assertSame(1, $this->em->getRepository(NorthpolReward::class)->count());
        self::assertNotNull($delivered->deliverySnapshot);
    }

    public function testPiratePlansUseTheTwelveCanonicalT1EncountersAndFrozenPrices(): void
    {
        $container = self::getContainer();
        $catalog = $container->get(\App\Service\Catalog\GameCatalog::class);
        $pirates = $container->get(\App\Service\PirateCampaign\PirateCampaignCatalogue::class);
        $world = $this->member->universe;
        $plans = (new NorthpolPirateWaves($pirates, $catalog))->plans($world);
        self::assertSame(range(1, 12), array_keys($plans));
        foreach (array_slice($pirates->campaignKeys(1), 0, 12) as $i => $key) {
            $scenario = $pirates->prepareForServer($key, $world)->battleForServer()->snapshot();
            $units = $plans[$i + 1]['raiders'];
            foreach ($units as $index => $unit) {
                self::assertSame('basic', $unit['tier']);
                $definition = $catalog->getTierForUniverse($world, 'ships', $unit['slug'], 'basic');
                self::assertSame($catalog->costs($definition, 1, 1, 'ships'), $unit['replacement_cost']);
                unset($units[$index]['replacement_cost']);
            }
            self::assertSame($scenario['units'], $units);
            foreach (['modifiers', 'rounds', 'recharge'] as $setting) {
                self::assertSame($scenario[$setting], $plans[$i + 1][$setting]);
            }
        }
    }

    public function testEachMemberEarnsTheEntirePirateValueOfOnlyTheirCreditedWaves(): void
    {
        $second = $this->createMembership('wing', $this->member->universe);
        $third = $this->createMembership('single', $this->member->universe);
        $this->em->flush();
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule);
        $edition->rewardPackages = NorthpolPirateWaves::REWARD;
        $this->em->flush();
        $this->clock->modify('+7 days');
        $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        foreach ($waves as $wave) {
            $contributors = match ($wave->waveNumber) {
                1 => [$this->member->id, $second->id, $third->id],
                2 => [$this->member->id],
                3 => [$second->id],
                default => [],
            };
            self::assertTrue($this->ledger->record($wave, $wave->waveNumber > 3, $contributors, ['nano' => 10 * $wave->waveNumber]));
        }
        $rewards = self::getContainer()->get(NorthpolRewardLedger::class);
        self::assertSame(['nano' => 30], $rewards->reserve($edition, $this->member, $edition->rewardPackages)->cargo['resources']);
        self::assertSame(['nano' => 40], $rewards->reserve($edition, $second, $edition->rewardPackages)->cargo['resources']);
        self::assertNull($rewards->reserve($edition, $third, $edition->rewardPackages));
        self::assertNull($rewards->reserve($edition, $this->otherMember, $edition->rewardPackages));
    }

    private function publication(): NorthpolPublication
    {
        $container = self::getContainer();
        return new NorthpolPublication($this->em, new GameManager($this->em), $container->get(NorthpolWaveWork::class), $container->get(NorthpolRewardsWork::class), $this->clock, $container->get(\App\Service\Northpol\NorthpolPublicationAvailability::class));
    }

    public function testPublishedNorthpolMovesAllWavesWithoutRecreatingTheEditionOrHonoringOldTokens(): void
    {
        [, $first, $calendar] = $this->publishedCalendarFixture();
        $edition = $first->edition;
        $before = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        $waveIds = array_column($before, 'id');
        $plans = array_column($before, 'workPlan');
        $tokens = array_column($before, 'workToken');
        $publication = $edition->publishedAt;
        $rewardToken = $edition->rewardToken;
        $newDay = NorthpolSchedule::startingOn('2026-12-22', 600);
        $foreign = $this->ledger->prepare($this->otherMember->universe, $newDay);
        $foreignVersion = $foreign->calendarVersion();

        self::assertTrue($calendar->move($this->member->player, $edition, '2026-12-22', $edition->calendarVersion()));
        self::assertFalse($calendar->move($this->member->player, $edition, '2026-12-22', $edition->calendarVersion()));
        $after = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        self::assertSame($waveIds, array_column($after, 'id'));
        self::assertSame($foreignVersion, $foreign->calendarVersion());
        self::assertSame($plans, array_column($after, 'workPlan'));
        self::assertEquals($publication, $edition->publishedAt);
        self::assertSame($rewardToken, $edition->rewardToken);
        self::assertEquals($newDay->dispatchAt, $edition->dispatchAt);
        self::assertEquals($newDay->deliveryAt, $edition->deliveryAt);
        foreach ($after as $index => $wave) {
            self::assertEquals($newDay->waves[$index + 1], $wave->startsAt);
            self::assertNotSame($tokens[$index], $wave->workToken);
            self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count([
                'kind' => NorthpolWaveDue::KIND, 'targetId' => $wave->id, 'token' => $wave->workToken, 'dueAt' => $wave->endsAt,
            ]));
        }
        self::assertSame(24, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolWaveDue::KIND]));
        self::assertSame(1, $this->em->getRepository(AdminAuditLog::class)->count(['action' => 'northpol_published_rescheduled']));

        $this->clock->modify($first->endsAt->format(DATE_ATOM));
        $worker = self::getContainer()->get(NorthpolWaveDueHandler::class);
        $worker(new NorthpolWaveDue($first->id, $tokens[0]));
        self::assertNull($first->battleInput);
        self::assertNull($first->resolvedAt);
        $worker(new NorthpolWaveDue($first->id, $first->workToken));
        self::assertEquals($first->endsAt, $first->resolvedAt);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['receipt', 'Une flotte a été engagée'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['withdrawn', 'Une flotte a été engagée'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['started', 'La première vague a commencé'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['stale', 'Le calendrier a changé'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['player', 'réservée à l’administration'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['conflict', 'occupe déjà ce créneau'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['closed', 'L’univers doit être accessible'])]
    public function testPublishedNorthpolCalendarRejectsUnsafeEdits(string $scenario, string $reason): void
    {
        [$origin, $first, $calendar] = $this->publishedCalendarFixture();
        $edition = $first->edition;
        $version = $edition->calendarVersion();
        $token = $first->workToken;
        $actor = $this->member->player;
        if ($scenario === 'receipt' || $scenario === 'withdrawn') {
            $second = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 2]);
            $receipt = self::getContainer()->get(NorthpolDeparture::class)->send(
                $this->member, $origin, $second, ['fighter' => ['basic' => 3]], 1, str_repeat('b', 32), orbitHours: 4,
            );
            self::assertInstanceOf(NorthpolFlight::class, $receipt);
            if ($scenario === 'withdrawn') {
                $receipt->withdrawnAt = $this->clock->now();
                $this->em->flush();
            }
        } elseif ($scenario === 'started') {
            $this->clock->modify($edition->startsAt->format(DATE_ATOM));
        } elseif ($scenario === 'stale') {
            $version = 'old';
        } elseif ($scenario === 'player') {
            $actor = $this->otherMember->player;
        } elseif ($scenario === 'conflict') {
            $this->ledger->prepare($edition->universe, NorthpolSchedule::startingOn('2026-12-22', 600));
        } elseif ($scenario === 'closed') {
            $edition->universe->endsAt = new \DateTimeImmutable('2026-12-21T00:00:00Z');
            $this->em->flush();
        }
        $db = $this->em->getConnection();
        $start = $edition->startsAt->format('Y-m-d H:i:s');
        try {
            $calendar->move($actor, $edition, '2026-12-22', $version);
            self::fail('L’édition doit rester inchangée.');
        } catch (\DomainException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
        self::assertSame($start, $db->fetchOne('SELECT starts_at FROM northpol_edition WHERE id = ?', [$edition->id]));
        self::assertSame($token, $db->fetchOne('SELECT work_token FROM northpol_wave WHERE id = ?', [$first->id]));
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM admin_audit_log WHERE action = 'northpol_published_rescheduled'"));
        self::assertSame(12, (int) $db->fetchOne('SELECT COUNT(*) FROM outbox_message WHERE kind = ?', [NorthpolWaveDue::KIND]));
    }

    public function testAdminPublishedCalendarFormChecksAccessAndCsrfAndKeepsTheSameEdition(): void
    {
        [, $wave] = $this->publishedCalendarFixture();
        $id = $wave->edition->id;
        $url = '/admin/events/northpol/editions/'.$id;
        // La recette PHP n’exige pas le build des assets ; conserver les vrais
        // formulaires et la navigation saisonnière pour tester leur câblage.
        $twig = self::getContainer()->get('twig');
        $twig->setLoader(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['admin/layout.html.twig' => '{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>']),
            $twig->getLoader(),
        ]));
        $client = new \Symfony\Bundle\FrameworkBundle\KernelBrowser(self::$kernel, ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $client->loginUser($this->otherMember->player);
        $client->request('GET', $url);
        self::assertSame('/acces-refuse', $client->getResponse()->headers->get('Location'));

        $client->loginUser($this->member->player);
        $list = $client->request('GET', '/admin/events/northpol?published=1&universe='.$wave->edition->universe->id);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $original = $client->click($list->selectLink('Ouvrir l’édition publiée n° '.$id)->link());
        $form = $original->selectButton('Reprogrammer l’édition publiée')->form(['firstDay' => '2026-12-22']);
        $client->request('POST', $url, array_replace($form->getPhpValues(), ['_token' => 'forged']));
        self::assertSame('/acces-refuse', $client->getResponse()->headers->get('Location'));

        $client->submit($form);
        self::assertSame(303, $client->getResponse()->getStatusCode());
        self::assertSame($url, $client->getResponse()->headers->get('Location'));
        $edited = $client->followRedirect();
        self::assertSame('2026-12-22', $edited->filter('#northpol-public-day')->attr('value'));
        self::assertCount(12, $edited->filter('ol li'));
    }

    public function testAConcurrentDeparturePreventsAnyChangeToThePublishedCalendar(): void
    {
        $db = $this->em->getConnection();
        if ($db->getParams()['driver'] === 'pdo_sqlite') {
            self::markTestSkipped('Ce scénario exige les verrous concurrents de MariaDB.');
        }
        [$origin, $first] = $this->publishedCalendarFixture();
        $edition = $first->edition;
        $version = $edition->calendarVersion();
        $token = $first->workToken;
        $actor = $this->otherMember->player;
        $actor->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $worker = new \Symfony\Component\Process\Process([
            PHP_BINARY, dirname(__DIR__).'/Support/concurrent_northpol.php', $this->clock->now()->format(DATE_ATOM),
            'move-calendar', (string) $edition->id, (string) $actor->id, '2026-12-22', $version,
        ], timeout: 25);

        $db->beginTransaction();
        try {
            // Le départ et l’administration se présentent sur le même verrou, puis
            // le départ valide son reçu avant que le calendrier puisse être relu.
            $db->fetchOne('SELECT id FROM universe WHERE id = ? FOR UPDATE', [$edition->universe->id]);
            $worker->start();
            $this->waitForLock($worker, 'universe');
            $receipt = self::getContainer()->get(NorthpolDeparture::class)->send(
                $this->member, $origin, $first, ['fighter' => ['basic' => 3]], 1, str_repeat('d', 32),
            );
            self::assertInstanceOf(NorthpolFlight::class, $receipt);
            $db->commit();
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertStringContainsString('engagement détecté', $worker->getOutput());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $worker->stop();
        }

        $this->em->refresh($edition);
        $this->em->refresh($first);
        self::assertSame($version, $edition->calendarVersion());
        self::assertSame($token, $first->workToken);
        self::assertSame(12, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolWaveDue::KIND]));
    }

    public function testAPlayerMustReviewTheRouteAgainAfterNorthpolCalendarMoves(): void
    {
        [$origin, $first, $calendar] = $this->publishedCalendarFixture();
        $departure = self::getContainer()->get(NorthpolDeparture::class);
        $composition = ['fighter' => ['basic' => 3]];
        $review = $departure->preview($this->member, $origin, $first, $composition, 1);
        $oldToken = $first->workToken;
        self::assertTrue($calendar->move($this->member->player, $first->edition, '2026-12-22', $first->edition->calendarVersion()));

        $db = $this->em->getConnection();
        try {
            $departure->send($this->member, $origin, $first, $composition, 1, str_repeat('a', 32), [
                'seconds' => $review['movement']['seconds'], 'fuel' => $review['movement']['total_fuel'], 'waveToken' => $oldToken,
            ]);
            self::fail('Un ancien devis ne doit pas faire partir de flotte, même si le carburant et le temps de trajet sont identiques.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Le calendrier de cette vague a changé', $error->getMessage());
        }
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM northpol_flight'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM fleet WHERE mission = ?', [NorthpolFlights::MISSION]));
    }

    /** @return array{Planet, NorthpolWave, NorthpolPublishedCalendar} */
    private function publishedCalendarFixture(): array
    {
        $this->schedule = NorthpolSchedule::startingOn('2026-12-19', 600);
        [$origin, $first] = $this->prepareDeparture();
        $admin = $this->member->player;
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $container = self::getContainer();
        self::assertTrue($this->publication()->publish($admin, $first->edition, $container->get(NorthpolPirateWaves::class)->plans(...), NorthpolPirateWaves::REWARD));

        return [$origin, $first, $container->get(NorthpolPublishedCalendar::class)];
    }

    public function testWaveCreditsEveryAdmittedMemberIncludingAnUnarmedTransportOnce(): void
    {
        $this->clock->modify('-1 hour');
        [$origin, $wave] = $this->prepareDeparture();
        $support = $this->createMembership('support', $this->member->universe);
        $colony = $this->anotherColony($origin);
        $colony->acquireBy($support, $this->clock->now());
        $idle = new Fleet();
        $idle->playerUniverse = $support;
        $idle->homePlanet = $colony;
        $cargo = new FleetShip();
        $cargo->fleet = $idle;
        $cargo->slug = 'transport';
        $cargo->quantity = 2;
        $this->em->persist($idle);
        $this->em->persist($cargo);
        $wave->edition->rewardPackages = NorthpolPirateWaves::REWARD;
        $this->em->flush();

        $container = self::getContainer();
        $departure = $container->get(NorthpolDeparture::class);
        $receipts = [
            $departure->send($this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('a', 32)),
            $departure->send($support, $colony, $wave, ['transport' => ['basic' => 1]], 1, str_repeat('b', 32)),
            $departure->send($support, $colony, $wave, ['transport' => ['basic' => 1]], 1, str_repeat('c', 32)),
        ];
        $plan = NorthpolRecipe::plans()[1];
        $plan['raiders'][0]['replacement_cost'] = ['metal' => 40];
        // Un plan publié avant le changement conserve son ancien seuil.
        $plan['minimumDamage'] = 1.0;
        $container->get(NorthpolWaveWork::class)->schedule($wave, ...$plan);
        $this->clock->modify($wave->endsAt->format(DATE_ATOM));
        foreach ($receipts as $receipt) {
            $container->get(FleetArrivedHandler::class)(new FleetArrived($receipt->fleetId, $receipt->dispatchToken));
        }
        $handler = $container->get(NorthpolWaveDueHandler::class);
        $message = new NorthpolWaveDue($wave->id, $wave->workToken);
        $handler($message);
        $handler($message);

        self::assertTrue($wave->victory);
        self::assertSame(['metal' => 40], $this->ledger->creditedPirateValue($wave->edition, $this->member));
        self::assertSame(['metal' => 40], $this->ledger->creditedPirateValue($wave->edition, $support));
        self::assertSame(2, $this->em->getRepository(NorthpolContribution::class)->count(['wave' => $wave]));
    }

    public function testTheScheduledWorkerWaitsForALateArrivalThenWakesOnlyOnce(): void
    {
        [$origin, $wave] = $this->prepareDeparture();
        $container = self::getContainer();
        $work = $container->get(NorthpolWaveWork::class);
        $receipt = $container->get(NorthpolDeparture::class)->send(
            $this->member, $origin, $wave, ['fighter' => ['basic' => 3]], 1, str_repeat('1', 32),
        );
        $waveId = $wave->id;
        $fleetId = $receipt->fleetId;
        self::assertTrue($work->schedule($wave, [$this->raider()], [], 1, 37, 5, 1));
        self::assertFalse($work->schedule($wave, [$this->raider()], [], 2, 44, 5, 2));
        $waveToken = $wave->workToken;
        $relay = $container->get(OutboxRelay::class);
        $async = $container->get('messenger.transport.async');
        $relay->run();
        self::assertSame([], $async->getSent());

        $this->clock->modify('+20 minutes');
        $relay->run();
        $sent = array_map(static fn ($envelope) => $envelope->getMessage(), $async->getSent());
        $waves = array_values(array_filter($sent, static fn ($message) => $message instanceof NorthpolWaveDue));
        $flights = array_values(array_filter($sent, static fn ($message) => $message instanceof FleetArrived));
        self::assertCount(1, $waves);
        self::assertCount(1, $flights);
        self::assertSame($waveToken, $waves[0]->token);

        $handler = $container->get(NorthpolWaveDueHandler::class);
        $handler(new NorthpolWaveDue($waveId, 'old-token'));
        self::assertFalse($this->em->find(NorthpolWave::class, $waveId)->awaitingArrivals);
        $handler($waves[0]);
        $handler($waves[0]);
        $waiting = $this->em->find(NorthpolWave::class, $waveId);
        self::assertTrue($waiting->awaitingArrivals);
        self::assertNull($waiting->resolvedAt);
        self::assertSame(0, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolWaveDue::KIND]));

        $arrival = $container->get(FleetArrivedHandler::class);
        $arrival($flights[0]);
        $arrival($flights[0]);
        self::assertFalse($waiting->awaitingArrivals);
        self::assertNotSame($waveToken, $waiting->workToken);
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolWaveDue::KIND]));
        $handler($waves[0]);
        self::assertNull($waiting->resolvedAt);

        $relay->run();
        $sent = array_map(static fn ($envelope) => $envelope->getMessage(), $async->getSent());
        $waves = array_values(array_filter($sent, static fn ($message) => $message instanceof NorthpolWaveDue));
        self::assertCount(2, $waves);
        $handler($waves[1]);
        $handler($waves[1]);
        $resolved = $this->em->find(NorthpolWave::class, $waveId);
        self::assertNotNull($resolved->resolvedAt);
        self::assertTrue($resolved->victory);
        self::assertSame(37, $resolved->battleInput['seed']);
        self::assertSame(1, $this->em->getRepository(NorthpolContribution::class)->count(['wave' => $resolved]));
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count(['kind' => OutboxMessage::NORTHPOL_FLEET, 'targetId' => $fleetId]));
    }

    public function testTheLedgerReservesOnlyOneCargoForAnEligibleEmpireWithoutDeliveringIt(): void
    {
        $container = self::getContainer();
        $container->set('clock', $this->clock);
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule);
        $rewards = $container->get(NorthpolRewardLedger::class);
        $packages = [2 => ['resources' => ['metal' => 80], 'ships' => ['fighter' => ['basic' => 3]]]];
        $this->clock->modify('+7 days');
        self::assertNull($rewards->reserve($edition, $this->member, $packages));
        $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        foreach ($waves as $wave) {
            $contributors = in_array($wave->waveNumber, [1, 10], true) ? [$this->member->id] : [];
            $this->ledger->record($wave, $wave->waveNumber <= 9, $contributors);
        }
        self::assertNull($rewards->reserve($edition, $this->otherMember, $packages));
        $first = $rewards->reserve($edition, $this->member, $packages);
        self::assertInstanceOf(NorthpolReward::class, $first);
        self::assertSame(2, $first->tier);
        self::assertSame($packages[2], $first->cargo);
        $editionId = $edition->id;
        $memberId = $this->member->id;
        $firstId = $first->id;
        $this->em->clear();
        $edition = $this->em->find(NorthpolEdition::class, $editionId);
        $member = $this->em->find(PlayerUniverse::class, $memberId);
        $retried = $rewards->reserve($edition, $member, [2 => ['resources' => ['metal' => 999]]]);
        self::assertSame($firstId, $retried->id);
        self::assertSame($first->cargo, $retried->cargo);
        self::assertSame(1, $this->em->getRepository(NorthpolReward::class)->count());
        self::assertSame(0, $this->em->getRepository(OutboxMessage::class)->count());
        self::assertSame(0, $this->em->getRepository(PlanetResource::class)->count());
    }

    public function testTheBoardOnlyShowsPublishedEditionsAndPersonalCommittedProgress(): void
    {
        [$colony, $first] = $this->prepareDeparture();
        $container = self::getContainer();
        $edition = $first->edition;
        $board = new NorthpolBoardRepository($this->em, $this->clock, new NorthpolOutcome());
        $galaxy = $edition->destinationSystem->galaxy;
        self::assertSame([], $board->mapSignals($this->member, $galaxy));
        self::assertNull($board->published($this->member));
        self::assertNull($board->board($this->member, $edition->id));
        $edition->publishedAt = $this->clock->now()->modify('+1 second');
        $this->em->flush();
        self::assertNull($board->board($this->member, $edition->id));
        $this->clock->modify('+1 second');
        self::assertNull($board->board($this->otherMember, $edition->id));
        self::assertSame($edition->id, $board->published($this->member)->id);
        $container->get(NorthpolWaveWork::class)->schedule($first, [$this->raider()], [], 1, 37, 5, 1);
        $view = $board->board($this->member, $edition->id);
        self::assertCount(12, $view['waves']);
        self::assertSame(1, $view['next']['number']);
        self::assertSame([['slug' => 'raider', 'tier' => 'basic', 'quantity' => 1]], $view['next']['formation']);
        self::assertSame($edition->id, $board->nextOpenWave($this->member)['edition']);
        self::assertSame([$edition->destinationSystem->id => [$edition->id]], $board->mapSignals($this->member, $galaxy));
        self::assertSame([], $board->mapSignals($this->otherMember, $galaxy));
        self::assertNull($board->nextOpenWave($this->otherMember));
        self::assertArrayNotHasKey('formation', $view['waves'][1]);
        $last = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 12]);
        $raider = $this->raider();
        $raider['quantity'] = 12;
        $container->get(NorthpolWaveWork::class)->schedule($last, [$raider], [], 1, 37, 5, 0);
        $selected = $board->board($this->member, $edition->id, $last->id);
        self::assertSame(1, $selected['next']['number']);
        self::assertSame(12, $selected['detection']['number']);
        self::assertSame([['slug' => 'raider', 'tier' => 'basic', 'quantity' => 12]], $selected['detection']['formation']);
        self::assertNull($board->board($this->otherMember, $edition->id, $last->id));
        self::assertNull($board->board($this->member, $edition->id, -1)['detection']);
        self::assertSame(0, $view['wins']);
        self::assertArrayNotHasKey('workToken', $view['waves'][0]);

        $this->clock->modify('+30 minutes');
        $view = $board->board($this->member, $edition->id);
        self::assertSame('Résultat en attente', $view['waves'][0]['label']);
        self::assertSame(1, $view['pending']);
        self::assertNull($view['tier']);
        $this->ledger->record($first, true, [$this->member->id]);
        $view = $board->board($this->member, $edition->id);
        self::assertSame(1, $view['wins']);
        self::assertSame(1, $view['credits']);
        self::assertSame(0, $view['pending']);

        $twig = $container->get('twig');
        foreach (['northpol/board.html.twig', 'northpol/report.html.twig', 'player/events.html.twig'] as $template) {
            $source = $twig->getLoader()->getSourceContext($template);
            self::assertInstanceOf(\Twig\Node\ModuleNode::class, $twig->parse($twig->tokenize($source)));
        }

        // Rend la vue A avec des données synthétiques sans dépendre du SQL
        // MariaDB du shell global pour les assertions de contenu et d'actions.
        $fixtureTwig = new \Twig\Environment(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['base.html.twig' => '{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>']),
            $twig->getLoader(),
        ]), ['strict_variables' => true]);
        $fixtureTwig->addFunction(new \Twig\TwigFunction('path', static fn (string $route, array $params = []): string => '/'.$route.($params ? '?'.http_build_query($params) : '')));
        $fixtureTwig->addFunction(new \Twig\TwigFunction('asset', static fn (string $name): string => '/'.$name));
        $fixtureTwig->addFunction(new \Twig\TwigFunction('csrf_token', static fn (string $id): string => $id));
        $fixtureTwig->addExtension($twig->getExtension(\App\Twig\PlayerTimeExtension::class));
        $fixtureTwig->addFilter(new \Twig\TwigFilter('catalog_label', $container->get(\App\Service\Catalog\GameCatalog::class)->displayLabel(...)));
        $fixtureTwig->addExtension($twig->getExtension(\App\Twig\QuantityExtension::class));
        $render = fn (?array $convoy): string => $fixtureTwig->render('northpol/board.html.twig', [
            'board' => $view, 'ships' => [], 'colonies' => [$colony], 'destination' => $colony, 'member' => $this->member, 'convoy' => $convoy,
        ]);
        $pending = $render(['id' => 17, 'stage' => 'processing']);
        self::assertStringContainsString('Traitement en cours', $pending);
        self::assertStringNotContainsString('Ouvrir le rapport privé', $pending);
        $recovery = $render(['id' => 17, 'stage' => 'recoverable', 'reason' => 'destination', 'canRecover' => true]);
        self::assertStringContainsString('Récupérer le lot entier', $recovery);
        self::assertStringContainsString('La destination n’est plus disponible', $recovery);
        self::assertStringNotContainsString('Ouvrir le rapport privé', $recovery);
        self::assertStringContainsString('Ouvrir le rapport privé', $render(['id' => 17, 'stage' => 'delivered', 'reportAvailable' => true]));
        $receipt = $fixtureTwig->render('northpol/report.html.twig', [
            'receipt' => ['deliveredAt' => $this->clock->now(), 'destination' => ['name' => $colony->name, 'coordinates' => $colony->coordinates()],
                'tier' => 3, 'cargo' => ['resources' => ['metal' => 80000], 'ships' => ['fighter' => ['basic' => 3]]]],
            'preferences' => ['timezone' => 'Europe/Paris'], 'resources' => ['metal' => 'Métal'], 'ships' => ['fighter' => ['label' => 'Chasseur']],
        ]);
        self::assertStringContainsString('Livraison confirmée', $receipt);
        self::assertStringContainsString('Chasseur · Basique', $receipt);
        self::assertStringContainsString('title="80 000"', $receipt);

        $client = new \Symfony\Bundle\FrameworkBundle\KernelBrowser(self::$kernel, ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $client->catchExceptions(false);
        $url = '/evenements/northpol/'.$edition->id;
        // Le shell de jeu emploie les fonctions et la syntaxe JSON de MariaDB.
        // L'essai SQLite local peut encore tester l'accès refusé sans rendre ce shell.
        if ($this->em->getConnection()->getParams()['driver'] !== 'pdo_sqlite') {
            $client->loginUser($this->member->player);
            $crawler = $client->request('GET', $url);
            self::assertSame(200, $client->getResponse()->getStatusCode());
            self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
            self::assertSame('Défense de Northpol', $crawler->filter('main h1')->text());
            self::assertCount(12, $crawler->filter('[aria-label="Vagues pirates"] a.northpol-wave'));
            self::assertCount(0, $crawler->filter('#northpol-convoi form'));
        }
        $client->loginUser($this->otherMember->player);
        $client->catchExceptions(true);
        $client->request('GET', $url);
        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testPublishedNorthpolFleetUsesAServerReviewThenSendsOnlyOnce(): void
    {
        [$origin, $wave, $stock, $hydrogen] = $this->prepareDeparture();
        $container = self::getContainer();
        $actor = $this->member->player;
        $actor->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        self::assertTrue($this->publication()->publish($actor, $wave->edition, NorthpolRecipe::plans(), NorthpolRecipe::packages()));
        $later = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $wave->edition, 'waveNumber' => 2]);
        $stockId = $stock->id;
        $originId = $origin->id;
        $hydrogenId = $hydrogen->id;
        $url = '/evenements/northpol/'.$wave->edition->id.'/flotte';

        if ($this->em->getConnection()->getParams()['driver'] === 'pdo_sqlite') {
            // Le shell partagé utilise du SQL MariaDB. Conserver le vrai
            // gabarit du formulaire, le routeur, la session et les services.
            $loader = $container->get('twig')->getLoader();
            $container->get('twig')->setLoader(new \Twig\Loader\ChainLoader([
                new \Twig\Loader\ArrayLoader(['base.html.twig' => '{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>']),
                $loader,
            ]));
        }
        $client = new \Symfony\Bundle\FrameworkBundle\KernelBrowser(self::$kernel, ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $client->catchExceptions(false);
        $client->loginUser($this->member->player);
        $page = $client->request('GET', $url.'?wave='.$wave->id);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('Préparer une flotte', $page->filter('main h1')->text());
        $form = $page->selectButton('Vérifier le trajet')->form();
        $form['ships[fighter][basic]'] = '3';
        $form['speed'] = '100';
        $review = $client->submit($form);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('Dernier départ possible pour cette composition', $review->text());
        $confirm = $review->selectButton('Envoyer la flotte')->form();
        self::assertCount(1, $review->filter('input[name=quote]'));
        self::assertCount(0, $review->filterXPath('//form[./input[@name="quote"]]/input[starts-with(@name,"ships")]'));
        self::assertSame(5, $this->em->find(FleetShip::class, $stockId)->quantity);
        self::assertSame(100.0, $this->em->find(PlanetResource::class, $hydrogenId)->currentStock);
        self::assertSame(0, $this->em->getRepository(NorthpolFlight::class)->count());

        $params = $confirm->getPhpValues();
        $client->request('POST', $url, $params);
        self::assertSame(303, $client->getResponse()->getStatusCode());
        $client->request('POST', $url, $params);
        self::assertSame(303, $client->getResponse()->getStatusCode());
        $this->em->clear();
        self::assertSame(2, $this->em->find(FleetShip::class, $stockId)->quantity);
        self::assertLessThan(100.0, $this->em->find(PlanetResource::class, $hydrogenId)->currentStock);
        self::assertSame(1, $this->em->getRepository(NorthpolFlight::class)->count());
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count(['kind' => OutboxMessage::NORTHPOL_FLEET]));

        // Le même devis de départ n'est jamais proposé s'il manque le créneau ;
        // le tableau permet plutôt de choisir la prochaine vague atteignable.
        $this->clock->modify('+9 minutes');
        $page = $client->request('GET', $url.'?origin='.$originId.'&wave='.$wave->id);
        $form = $page->selectButton('Vérifier le trajet')->form();
        $form['ships[fighter][basic]'] = '2';
        $late = $client->submit($form);
        self::assertStringContainsString('arriverait après le début', $late->text());
        self::assertStringContainsString('vous pouvez encore viser', $late->text());
        self::assertSame((string) $later->id, $late->filter('#northpol-fleet-wave option[selected]')->attr('value'));
        self::assertCount(0, $late->selectButton('Envoyer la flotte'));
        self::assertSame(1, $this->em->getRepository(NorthpolFlight::class)->count());

        $other = $this->em->find(PlayerUniverse::class, $this->otherMember->id);
        $client->loginUser($other->player);
        $client->catchExceptions(true);
        $client->request('GET', $url);
        self::assertSame(404, $client->getResponse()->getStatusCode());
    }

    public function testAConfirmationAfterTheLatestDepartureDoesNotReserveAnOrder(): void
    {
        [$origin, $wave, $stock, $hydrogen] = $this->prepareDeparture();
        $container = self::getContainer();
        $wave->edition->publishedAt = $this->clock->now();
        $container->get(NorthpolWaveWork::class)->schedule($wave, [$this->raider()], [], 1, 37, 5, 1);
        $departure = $container->get(NorthpolDeparture::class);
        $composition = ['fighter' => ['basic' => 3]];
        $review = $departure->preview($this->member, $origin, $wave, $composition, 1);
        $this->clock->modify('+'.($review['latestDeparture']->getTimestamp() - $this->clock->now()->getTimestamp() + 1).' seconds');

        $connection = $this->em->getConnection();
        $key = str_repeat('c', 32);
        try {
            $departure->send($this->member, $origin, $wave, $composition, 1, $key, [
                'seconds' => $review['movement']['seconds'], 'fuel' => $review['movement']['total_fuel'], 'waveToken' => $wave->workToken,
            ]);
            self::fail('Un devis valide au chargement ne doit pas survivre à sa date limite.');
        } catch (\DomainException $failure) {
            self::assertStringContainsString('après le début de la vague', $failure->getMessage());
        }

        self::assertSame(5, (int) $connection->fetchOne('SELECT quantity FROM fleet_ship WHERE id = ?', [$stock->id]));
        self::assertSame(100.0, (float) $connection->fetchOne('SELECT current_stock FROM planet_resource WHERE id = ?', [$hydrogen->id]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM northpol_flight'));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM action_receipt WHERE request_key = ?', [$key]));
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM outbox_message WHERE kind = ?', [OutboxMessage::NORTHPOL_FLEET]));
    }

    public function testTheLastCommittedWaveWakesOnlyEligiblePlayersAndReusesReservedRights(): void
    {
        [$colony, $first] = $this->prepareDeparture();
        $container = self::getContainer();
        $edition = $first->edition;
        $editionId = $edition->id;
        $memberId = $this->member->id;
        $colonyId = $colony->id;
        $candidate = new PlayerUniverse();
        $candidate->universe = $this->member->universe;
        $candidate->player = $this->otherMember->player;
        $candidate->joinedAt = $this->clock->now();
        $this->em->persist($candidate);
        $oneWave = $this->createMembership('gamma', $candidate->universe);
        $this->em->flush();
        $candidateId = $candidate->id;
        $oneWaveId = $oneWave->id;

        $worker = $container->get(NorthpolRewardsWork::class);
        $handle = $container->get(NorthpolRewardsDueHandler::class);
        $relay = $container->get(OutboxRelay::class);
        $packages = $this->rewardPackages();
        // La deuxième destination serait celle d'un autre joueur, dans le même univers.
        self::assertTrue($worker->configure($edition, $packages, [$memberId => $colonyId, $candidateId => $colonyId]));
        self::assertFalse($worker->configure($edition, $packages, []));
        $relay->run();
        self::assertCount(1, $this->rewardMessages());
        $handle($this->rewardMessages()[0]);
        self::assertSame(0, $this->em->getRepository(NorthpolReward::class)->count());

        $this->clock->modify('+7 days');
        $edition = $this->em->find(NorthpolEdition::class, $editionId);
        $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        foreach ($waves as $wave) {
            if ($wave->waveNumber === 10) {
                continue; // Une vague plus ancienne se termine après la 12e.
            }
            $contributors = match ($wave->waveNumber) {
                1 => [$memberId, $candidateId, $oneWaveId],
                2, 3 => [$candidateId],
                11 => [$memberId],
                default => [],
            };
            $this->ledger->record($wave, $wave->waveNumber <= 9, $contributors);
        }
        $relay->run();
        foreach ($this->rewardMessages() as $message) {
            $handle($message);
        }
        self::assertSame(0, $this->em->getRepository(NorthpolReward::class)->count());
        $edition = $this->em->find(NorthpolEdition::class, $editionId);
        $last = $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 10]);
        self::assertTrue($this->ledger->record($last, false, []));
        self::assertFalse($this->ledger->record($last, true, []));
        $member = $this->em->find(PlayerUniverse::class, $memberId);
        $reserved = $container->get(NorthpolRewardLedger::class)->reserve($edition, $member, $packages);
        $reservedId = $reserved->id;
        $relay->run();
        $message = $this->rewardMessages()[array_key_last($this->rewardMessages())];
        $handle(new NorthpolRewardsDue($editionId, 'ancien-jeton'));
        self::assertSame(1, $this->em->getRepository(NorthpolReward::class)->count());
        $handle($message);
        $handle($message);
        self::assertSame(2, $this->em->getRepository(NorthpolReward::class)->count());
        self::assertNotNull($this->em->find(NorthpolEdition::class, $editionId)->rewardsPreparedAt);
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolConvoyDue::DEPARTURE]));
        $paidLater = $this->em->find(NorthpolReward::class, $reservedId);
        self::assertSame(2, $paidLater->tier);
        self::assertSame($colonyId, $paidLater->targetPlanetId);
        $held = $this->em->getRepository(NorthpolReward::class)->findOneBy(['membership' => $candidateId]);
        self::assertSame(3, $held->tier);
        self::assertSame(120, $held->cargo['resources']['metal']);
        self::assertNull($held->targetPlanetId);
        self::assertNull($this->em->getRepository(NorthpolReward::class)->findOneBy(['membership' => $oneWaveId]));

        $this->metalAtClock($colonyId);
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $colonyId, 'resourceType' => 'metal']);
        $metal->currentStock = 100.0;
        $this->em->flush();
        $convoyHandler = $container->get(NorthpolConvoyDueHandler::class);
        $relay->run();
        self::assertCount(1, $this->convoyMessages());
        $convoyHandler($this->convoyMessages()[0]);
        $relay->run();
        self::assertCount(2, $this->convoyMessages());
        $convoyHandler($this->convoyMessages()[1]);
        $convoyHandler($this->convoyMessages()[1]);
        self::assertNotNull($this->em->find(NorthpolReward::class, $reservedId)->deliveredAt);
        self::assertSame(180.0, $this->metalAtClock($colonyId));
    }

    public function testLateConfigurationWakesACompletedEditionButDoesNotRewardALostEdition(): void
    {
        [$colony, $wave] = $this->prepareDeparture();
        $colonyId = $colony->id;
        $edition = $wave->edition;
        $editionId = $edition->id;
        $memberId = $this->member->id;
        $otherEdition = $this->ledger->prepare($this->otherMember->universe, $this->schedule);
        $otherEditionId = $otherEdition->id;
        $otherId = $this->otherMember->id;
        $this->clock->modify('+7 days');
        foreach ([$edition, $otherEdition] as $entry) {
            $winner = $entry->id === $editionId;
            $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $entry]);
            foreach ($waves as $item) {
                $contributors = $item->waveNumber <= 4 ? [$winner ? $memberId : $otherId] : [];
                $this->ledger->record($item, $item->waveNumber <= ($winner ? 9 : 8), $contributors);
            }
        }
        $container = self::getContainer();
        $worker = $container->get(NorthpolRewardsWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handle = $container->get(NorthpolRewardsDueHandler::class);
        self::assertSame(0, $relay->run());
        $edition = $this->em->find(NorthpolEdition::class, $editionId);
        $otherEdition = $this->em->find(NorthpolEdition::class, $otherEditionId);
        // Aucune préférence explicite : la plus ancienne colonie contrôlée
        // reste le choix du jeu, même s'il existe une seconde colonie.
        $this->anotherColony($this->em->find(Planet::class, $colonyId));
        self::assertTrue($worker->configure($edition, $this->rewardPackages(), []));
        self::assertTrue($worker->configure($otherEdition, $this->rewardPackages(), []));
        $relay->run();
        self::assertCount(2, $this->rewardMessages());
        foreach ($this->rewardMessages() as $message) {
            $handle($message);
        }
        self::assertSame(1, $this->em->getRepository(NorthpolReward::class)->count());
        $right = $this->em->getRepository(NorthpolReward::class)->findOneBy(['membership' => $memberId]);
        self::assertSame(4, $right->tier);
        self::assertSame($colonyId, $right->targetPlanetId);
        self::assertSame(180, $right->cargo['resources']['metal']);
    }

    private function rewardPackages(): array
    {
        return [
            2 => ['resources' => ['metal' => 80], 'ships' => ['fighter' => ['basic' => 3]]],
            3 => ['resources' => ['metal' => 120]],
            4 => ['resources' => ['metal' => 180]],
        ];
    }

    /** @return list<NorthpolRewardsDue> */
    private function rewardMessages(): array
    {
        $sent = self::getContainer()->get('messenger.transport.async')->getSent();
        $messages = array_map(static fn ($envelope) => $envelope->getMessage(), $sent);

        return array_values(array_filter($messages, static fn ($message) => $message instanceof NorthpolRewardsDue));
    }

    public function testTheConvoyLeavesAtNineAndDeliversAtMidnightWithoutASessionOrDuplicateCredit(): void
    {
        [$colony, $ship, $reward] = $this->prepareConvoy();
        $container = self::getContainer();
        $archive = $container->get(\App\Service\Combat\ReportArchiveService::class);
        $notices = $container->get(\App\Repository\ReportNoticeRepository::class);
        $work = $container->get(NorthpolConvoyWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        $rewardId = $reward->id;
        $colonyId = $colony->id;
        $shipId = $ship->id;

        [$foreignFleet] = $this->outboundFleet($this->otherMember, '2026-12-18T11:30:00Z');
        self::assertFalse($work->schedule($reward, $foreignFleet->homePlanet));
        self::assertTrue($work->schedule($reward, $colony));
        self::assertFalse($work->schedule($reward, $colony));
        $departure = new NorthpolConvoyDue($rewardId, $reward->convoyToken, NorthpolConvoyDue::DEPARTURE);
        $handler($departure);
        self::assertNull($reward->dispatchedAt);
        $relay->run();
        self::assertSame([], $this->convoyMessages());

        $this->clock->modify('+12 hours +20 minutes');
        $relay->run();
        [$departMessage] = $this->convoyMessages();
        self::assertEquals($departure, $departMessage);
        $handler($departMessage);
        $handler($departMessage);
        $dispatched = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertSame('2026-12-24 08:00:00', $dispatched->dispatchedAt?->format('Y-m-d H:i:s'));
        $delivery = new NorthpolConvoyDue($rewardId, $dispatched->convoyToken, NorthpolConvoyDue::DELIVERY);
        $report = new NorthpolReportRepository($this->em, $this->clock);
        $handler($delivery);
        self::assertNull($dispatched->deliveredAt);
        $member = $dispatched->membership;
        self::assertSame('traveling', $report->progress($member, $rewardId)['stage']);
        self::assertNull($report->delivery($member, $rewardId));

        $this->clock->modify('+14 hours +59 minutes +59 seconds');
        $relay->run();
        self::assertCount(1, $this->convoyMessages());
        $this->clock->modify('+1 second');
        $relay->run();
        self::assertCount(2, $this->convoyMessages());
        self::assertEquals($delivery, $this->convoyMessages()[1]);
        // Un stock alimenté pendant plusieurs jours peut être plein à minuit.
        // On laisse ici explicitement de la place pour la cargaison de recette.
        $this->metalAtClock($colonyId);
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy([
            'planet' => $this->em->find(Planet::class, $colonyId), 'resourceType' => 'metal',
        ]);
        $metal->currentStock = 100.0;
        $this->em->flush();
        $before = $this->metalAtClock($colonyId);
        // Il est minuit mais le worker n'a pas encore traité ce message.
        self::assertSame('processing', $report->progress($member, $rewardId)['stage']);
        self::assertFalse($report->progress($member, $rewardId)['canRecover']);
        // Le relais détache les entités ; la lecture suivante simule une nouvelle requête authentifiée.
        $member = $this->em->find(\App\Entity\PlayerUniverse::class, $member->id);
        self::assertNotNull($member);
        self::assertNull($report->delivery($member, $rewardId));
        self::assertSame([], $archive->page($member, 'economy', false, 1)['entries']);
        self::assertSame(0, $notices->count($member));
        $handler(new NorthpolConvoyDue($rewardId, 'previous-token', NorthpolConvoyDue::DELIVERY));
        self::assertNull($this->em->find(NorthpolReward::class, $rewardId)->deliveredAt);
        self::assertSame($before, $this->metalAtClock($colonyId));
        $handler($delivery);
        $handler($delivery);
        $this->em->clear();
        $settled = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertSame('2026-12-24 23:00:00', $settled->deliveredAt?->format('Y-m-d H:i:s'));
        self::assertNull($settled->deliveryBlock);
        self::assertSame($before + 80.0, $this->metalAtClock($colonyId));
        self::assertSame(8, $this->em->find(FleetShip::class, $shipId)->quantity);
        self::assertSame(0, $this->em->getRepository(OutboxMessage::class)->count());

        $member = $settled->membership;
        $receipt = $report->delivery($member, $rewardId);
        self::assertSame($rewardId, $receipt['id']);
        self::assertSame('2026-12-24T23:00:00+00:00', $receipt['deliveredAt']->format(DATE_ATOM));
        self::assertSame(['metal' => 80], $receipt['cargo']['resources']);
        self::assertSame(['fighter' => ['basic' => 3]], $receipt['cargo']['ships']);
        self::assertSame($colonyId, $receipt['destination']['id']);
        self::assertSame('Colonie de recette', $receipt['destination']['name']);
        self::assertSame('delivered', $report->progress($member, $rewardId)['stage']);

        $intruder = $this->createMembership('another-reader', $member->universe);
        $this->em->flush();
        self::assertNull($report->delivery($intruder, $rewardId));
        self::assertNull($report->progress($intruder, $rewardId));
        self::assertNull($report->delivery($this->otherMember, $rewardId));
        self::assertNull($report->progress($this->otherMember, $rewardId));
        $key = 'northpol:'.$rewardId;
        $expectedDate = ['from' => '2026-12-25', 'until' => '2026-12-25'];
        $criteria = fn (array $values) => new \App\Service\Search\SearchCriteria($values, 'Europe/Paris');
        foreach (['all', 'economy'] as $filter) {
            $entries = $archive->page($member, $filter, false, 1, $criteria($expectedDate + ['planet' => 'Colonie de recette']))['entries'];
            self::assertCount(1, $entries);
            self::assertSame($key, $entries[0]['key']);
            self::assertSame('app_northpol_report', $entries[0]['route']);
            self::assertSame($rewardId, $entries[0]['report']['id']);
            self::assertArrayNotHasKey('cargo', $entries[0]['report']);
        }
        foreach (['combat', 'espionage', 'diplomatic'] as $filter) {
            self::assertSame([], $archive->page($member, $filter, false, 1)['entries']);
        }
        self::assertSame([], $archive->page($this->otherMember, 'all', false, 1)['entries']);
        self::assertSame([], $archive->page($intruder, 'all', false, 1)['entries']);
        self::assertSame([], $archive->page($member, 'economy', false, 1, $criteria(['planet' => 'autre']))['entries']);
        self::assertSame([], $archive->page($member, 'economy', false, 1, $criteria(['until' => '2026-12-24']))['entries']);
        self::assertSame([], $archive->page($member, 'economy', false, 1, $criteria(['participant' => 'another-reader']))['entries']);
        self::assertCount(1, $archive->page($member, 'economy', false, 1, $criteria(['participant' => $member->player->username]))['entries']);
        self::assertSame(1, $notices->count($member));
        self::assertSame([$key => true], $notices->unreadKeys($member, [$key]));
        self::assertSame([], $notices->unreadKeys($intruder, [$key]));
        self::assertFalse($notices->consult($intruder, 'northpol', $rewardId, $this->clock->now()));
        $settled->edition->publishedAt = $this->clock->now()->modify('+1 day');
        $this->em->flush();
        self::assertNull($report->delivery($member, $rewardId));
        self::assertFalse($report->progress($member, $rewardId)['reportAvailable']);
        self::assertSame([], $archive->page($member, 'all', false, 1)['entries']);
        self::assertSame(0, $notices->count($member));
        self::assertFalse($notices->consult($member, 'northpol', $rewardId, $this->clock->now()));
        $settled->edition->publishedAt = $this->clock->now();
        $this->em->flush();

        $arrivedAt = $this->em->find(Planet::class, $colonyId);
        $arrivedAt->name = 'Colonie renommée';
        $this->em->flush();
        self::assertEquals($receipt, $report->delivery($member, $rewardId));

        $archive->change($member, [$key], true);
        self::assertSame([], $archive->page($member, 'economy', false, 1)['entries']);
        self::assertCount(1, $archive->page($member, 'economy', true, 1)['entries']);
        self::assertEquals($receipt, $report->delivery($member, $rewardId));
        self::assertSame(0, $notices->count($member));
        self::assertSame([$key => true], $notices->unreadKeys($member, [$key]));
        $archive->change($member, [$key], false);
        self::assertSame(1, $notices->count($member));
        $notices->consultSelection($member, [$key], $this->clock->now());
        self::assertSame([], $notices->unreadKeys($member, [$key]));
        self::assertSame(0, $notices->count($member));
        self::assertTrue($notices->consult($member, 'northpol', $rewardId, $this->clock->now()));

        $member->player->currentPlayerUniverse = null;
        $this->em->flush();
        self::assertNull($report->delivery($member, $rewardId));
        self::assertSame([], $archive->page($member, 'all', false, 1)['entries']);
        $member->player->currentPlayerUniverse = $member;
        $this->em->flush();
        $archive->change($member, [$key], true);
        $archive->removeFromArchives($member, [$key]);
        self::assertSame([], $archive->page($member, 'economy', true, 1)['entries']);
        self::assertNull($report->delivery($member, $rewardId));
        self::assertFalse($report->progress($member, $rewardId)['reportAvailable']);
        self::assertNotNull($this->em->find(NorthpolReward::class, $rewardId)->deliveredAt);
    }

    public function testReportsPageOpensThePrivateReceiptAndKeepsTheEconomyFilters(): void
    {
        [$colony, , $reward] = $this->prepareConvoy();
        $container = self::getContainer();
        $work = $container->get(NorthpolConvoyWork::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        self::assertTrue($work->schedule($reward, $colony));
        $this->clock->modify('+27 hours +20 minutes');
        $this->metalAtClock($colony->id);
        $metal = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $colony, 'resourceType' => 'metal']);
        $metal->currentStock = 100.0;
        $this->em->flush();
        $id = $reward->id;
        $token = $reward->convoyToken;
        $handler(new NorthpolConvoyDue($id, $token, NorthpolConvoyDue::DEPARTURE));
        $deliveryToken = $this->em->find(NorthpolReward::class, $id)->convoyToken;
        $handler(new NorthpolConvoyDue($id, $deliveryToken, NorthpolConvoyDue::DELIVERY));
        $delivered = $this->em->find(NorthpolReward::class, $id);
        self::assertNotNull($delivered->deliveredAt, $delivered->deliveryBlock ?? 'Aucune remise enregistrée.');
        $owner = $delivered->membership;
        if ($this->em->getConnection()->getParams()['driver'] === 'pdo_sqlite') {
            $twig = $container->get('twig');
            $twig->addGlobal('fixture_membership', $owner);
            $twig->setLoader(new \Twig\Loader\ChainLoader([
                new \Twig\Loader\ArrayLoader(['base.html.twig' => '{% set chrome = {membership: fixture_membership} %}{% set preferences = {timezone: "Europe/Paris"} %}{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>']),
                $twig->getLoader(),
            ]));
        }
        $client = new \Symfony\Bundle\FrameworkBundle\KernelBrowser(self::$kernel, ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $client->catchExceptions(false);
        $client->loginUser($owner->player);

        $list = $client->request('GET', '/rapports?type=economy&planet=Colonie');
        self::assertSame(200, $client->getResponse()->getStatusCode());
        $receiptLink = $list->filter('a.report-row')->reduce(static fn ($row) => str_contains($row->text(), 'Convoi de Northpol'));
        self::assertCount(1, $receiptLink, $list->text());
        self::assertStringContainsString('Nouveau', $receiptLink->text());
        $page = $client->click($receiptLink->link());
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('Convoi de Northpol', $page->filter('main h1')->text());
        self::assertStringContainsString('Cargaison remise', $page->text());
        self::assertStringContainsString('planet=Colonie', $page->selectLink('Retour aux rapports')->link()->getUri());
        $notice = $page->selectButton('Marquer ce rapport comme lu')->form();
        $client->submit($notice);
        self::assertSame(303, $client->getResponse()->getStatusCode());
        $page = $client->followRedirect();
        self::assertCount(0, $page->selectButton('Marquer ce rapport comme lu'));
        $client->request('GET', '/rapports/non-lus');
        self::assertSame(0, json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['count']);

        $client->loginUser($this->otherMember->player);
        $client->catchExceptions(true);
        $client->request('GET', '/rapports/northpol/'.$id);
        self::assertSame(404, $client->getResponse()->getStatusCode());
        $list = $client->request('GET', '/rapports?type=economy');
        self::assertStringNotContainsString('Convoi de Northpol', $list->text());
    }

    public function testEconomyPaginationCountsOnlyVisibleReceipts(): void
    {
        self::getContainer()->set('clock', $this->clock);
        $archive = self::getContainer()->get(\App\Service\Combat\ReportArchiveService::class);
        $now = $this->clock->now();
        $ids = [];
        for ($i = 1; $i <= 52; ++$i) {
            $date = $now->modify('-'.$i.' days');
            $edition = new NorthpolEdition($this->member->universe, $date->modify('-6 days'), $date->modify('-1 day'), $date);
            $edition->publishedAt = $i === 52 ? $now->modify('+1 day') : $date->modify('-6 days');
            $cargo = ['resources' => ['metal' => 80], 'ships' => []];
            $reward = new NorthpolReward($edition, $this->member, 2, $cargo, $date);
            $reward->deliveredAt = $date;
            $reward->deliverySnapshot = ['destination' => ['id' => 7, 'name' => 'Cible', 'coordinates' => 'A:11:8'], 'cargo' => $cargo];
            $this->em->persist($edition);
            $this->em->persist($reward);
            $ids[] = $reward;
        }
        $this->em->flush();
        $first = $archive->page($this->member, 'economy', false, 1);
        $second = $archive->page($this->member, 'economy', false, 2);
        self::assertSame(51, $first['report_count']);
        self::assertSame(2, $first['pages']);
        self::assertCount(50, $first['entries']);
        self::assertSame('northpol:'.$ids[0]->id, $first['entries'][0]['key']);
        self::assertSame(['northpol:'.$ids[50]->id], array_column($second['entries'], 'key'));
    }

    public function testLateQualificationCatchesUpAndKeepsTheWholeCargoWhenTheDestinationIsFull(): void
    {
        [$colony, $ship, $reward] = $this->prepareConvoy(2_000_000_000, qualifyLate: true);
        $container = self::getContainer();
        $work = $container->get(NorthpolConvoyWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        self::assertTrue($work->schedule($reward, $colony));
        $colonyId = $colony->id;
        $rewardId = $reward->id;
        $shipId = $ship->id;
        $relay->run();
        $handler($this->convoyMessages()[0]);
        $relay->run();
        self::assertCount(2, $this->convoyMessages());
        $before = $this->metalAtClock($colonyId);
        $handler($this->convoyMessages()[1]);
        $handler($this->convoyMessages()[1]);
        $this->em->clear();

        $held = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertNotNull($held->dispatchedAt);
        self::assertNull($held->deliveredAt);
        self::assertSame('cargo', $held->deliveryBlock);
        $report = new NorthpolReportRepository($this->em, $this->clock);
        $progress = $report->progress($held->membership, $held->id);
        self::assertSame('recoverable', $progress['stage']);
        self::assertSame('cargo', $progress['reason']);
        self::assertTrue($progress['canRecover']);
        self::assertNull($report->delivery($held->membership, $held->id));
        self::assertSame(2_000_000_000, $held->cargo['resources']['metal']);
        self::assertSame(['fighter' => ['basic' => 3]], $held->cargo['ships']);
        self::assertSame(5, $this->em->find(FleetShip::class, $shipId)->quantity);
        self::assertSame($before, $this->metalAtClock($colonyId));
    }

    public function testAnOversizedConvoyIsRecoveredOnceAfterTheSameColonyIncreasesCapacity(): void
    {
        [$colony, $ship, $reward] = $this->prepareConvoy(12_000, qualifyLate: true);
        $container = self::getContainer();
        $work = $container->get(NorthpolConvoyWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        $resources = $container->get(ResourceService::class);
        $report = new NorthpolReportRepository($this->em, $this->clock);
        $colonyId = $colony->id;
        $rewardId = $reward->id;
        $shipId = $ship->id;

        self::assertSame(10_000.0, $resources->capacity($colony, 'metal', []));
        self::assertTrue($work->schedule($reward, $colony));
        $relay->run();
        $handler($this->convoyMessages()[0]);
        $relay->run();
        $arrival = $this->convoyMessages()[1];
        $before = $this->metalAtClock($colonyId);
        $handler($arrival);
        $handler($arrival);
        $this->em->clear();

        $pending = $this->em->find(NorthpolReward::class, $rewardId);
        $colony = $this->em->find(Planet::class, $colonyId);
        $beneficiary = $pending->membership;
        self::assertSame('cargo', $pending->deliveryBlock);
        self::assertNull($report->delivery($beneficiary, $rewardId));
        self::assertFalse($work->recover($beneficiary, $rewardId, $colony));
        self::assertSame($before, $this->metalAtClock($colonyId));
        self::assertSame(5, $this->em->find(FleetShip::class, $shipId)->quantity);

        // Simule un dépôt achevé sans changer la destination ni la date du convoi.
        $depot = new PlanetBuilding();
        $depot->planet = $colony;
        $depot->slug = 'storage_metal';
        $depot->level = 1;
        $this->em->persist($depot);
        $this->em->flush();

        self::assertTrue($work->recover($beneficiary, $rewardId, $colony));
        self::assertFalse($work->recover($beneficiary, $rewardId, $colony));
        $handler($arrival);
        $this->em->clear();

        $delivered = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertNull($delivered->deliveryBlock);
        self::assertSame($before + 12_000.0, $this->metalAtClock($colonyId));
        self::assertSame(8, $this->em->find(FleetShip::class, $shipId)->quantity);
        $receipt = $report->delivery($delivered->membership, $rewardId);
        self::assertSame($colonyId, $receipt['destination']['id']);
        self::assertSame(12_000, $receipt['cargo']['resources']['metal']);
    }

    public function testAConvoyNeverCreditsTheNewOwnerOfItsDestination(): void
    {
        [$colony, $ship, $reward] = $this->prepareConvoy();
        $container = self::getContainer();
        $work = $container->get(NorthpolConvoyWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        self::assertTrue($work->schedule($reward, $colony));
        $colonyId = $colony->id;
        $rewardId = $reward->id;
        $shipId = $ship->id;
        $replacement = new PlayerUniverse();
        $replacement->universe = $this->member->universe;
        $replacement->player = $this->otherMember->player;
        $replacement->joinedAt = $this->clock->now();
        $this->em->persist($replacement);
        $this->clock->modify('+2 days');
        $colony->owner = $replacement;
        $this->em->flush();
        $before = $this->metalAtClock($colonyId);
        $relay->run();
        $handler($this->convoyMessages()[0]);
        $relay->run();
        $handler($this->convoyMessages()[1]);
        $this->em->clear();

        $held = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertNull($held->deliveredAt);
        self::assertSame('destination', $held->deliveryBlock);
        self::assertSame(5, $this->em->find(FleetShip::class, $shipId)->quantity);
        self::assertSame($before, $this->metalAtClock($colonyId));
    }

    public function testABeneficiaryCanChooseAColonyUntilTheNominalDepartureEvenWithAnInactiveWorker(): void
    {
        [$colony, , $reward] = $this->prepareConvoy();
        $target = $this->anotherColony($colony);
        [$otherFleet] = $this->outboundFleet($this->otherMember, '2026-12-18T11:30:00Z');
        $work = self::getContainer()->get(NorthpolConvoyWork::class);

        self::assertTrue($work->schedule($reward, $colony));
        self::assertFalse($work->chooseDestination($this->otherMember, $reward->id, $otherFleet->homePlanet));
        self::assertFalse($work->chooseDestination($this->member, $reward->id, $otherFleet->homePlanet));
        self::assertFalse($work->recover($this->member, $reward->id, $target));
        self::assertTrue($work->chooseDestination($this->member, $reward->id, $target));
        self::assertSame($target->id, $reward->targetPlanetId);
        self::assertSame(1, $this->em->getRepository(OutboxMessage::class)->count(['kind' => NorthpolConvoyDue::DEPARTURE]));
        $this->clock->modify('+12 hours +20 minutes');
        self::assertNull($reward->dispatchedAt);
        self::assertFalse($work->chooseDestination($this->member, $reward->id, $colony));
        self::assertSame($target->id, $reward->targetPlanetId);
    }

    public function testTheOwnerCanRecoverAnIntactBlockedLotOnAnotherColonyOnlyOnce(): void
    {
        [$colony, $ship, $reward] = $this->prepareConvoy(80, qualifyLate: true);
        $container = self::getContainer();
        $target = $this->anotherColony($colony);
        $colonyId = $colony->id;
        $rewardId = $reward->id;
        $targetId = $target->id;
        $memberId = $this->member->id;
        $otherId = $this->otherMember->id;
        $shipId = $ship->id;
        $work = $container->get(NorthpolConvoyWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        self::assertTrue($work->schedule($reward, $colony));
        self::assertFalse($work->recover($this->member, $rewardId, $target));
        $colony->owner = null;
        $this->em->flush();
        $relay->run();
        $handler($this->convoyMessages()[0]);
        $relay->run();
        $arrival = $this->convoyMessages()[1];
        $handler($arrival);
        $pending = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertSame('destination', $pending->deliveryBlock);
        self::assertSame($colonyId, $pending->targetPlanetId);

        $target = $this->em->find(Planet::class, $targetId);
        $before = $this->metalAtClock($targetId);
        self::assertFalse($work->recover($this->em->find(PlayerUniverse::class, $otherId), $rewardId, $target));
        $owner = $this->em->find(PlayerUniverse::class, $memberId);
        self::assertTrue($work->recover($owner, $rewardId, $target));
        self::assertFalse($work->recover($owner, $rewardId, $target));
        $handler($arrival);
        $this->em->clear();

        $delivered = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertNotNull($delivered->deliveredAt);
        self::assertNull($delivered->deliveryBlock);
        self::assertSame($targetId, $delivered->targetPlanetId);
        $report = new NorthpolReportRepository($this->em, $this->clock);
        self::assertSame($targetId, $report->delivery($delivered->membership, $rewardId)['destination']['id']);
        self::assertSame($before + 80.0, $this->metalAtClock($targetId));
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $targetId, 'status' => 'idle']);
        $newShip = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'fighter']);
        self::assertSame(3, $newShip->quantity);
        self::assertSame(5, $this->em->find(FleetShip::class, $shipId)->quantity);
    }

    private function anotherColony(Planet $first): Planet
    {
        $other = new Planet();
        $other->solarSystem = $first->solarSystem;
        $other->name = 'Seconde colonie de recette';
        $other->position = 8;
        $other->acquireBy($first->owner, $this->clock->now());
        $this->em->persist($other);
        self::getContainer()->get(ResourceService::class)->initialize($other, colony: true);
        $this->em->flush();

        return $other;
    }

    public function testTheConvoyDoesNotCreditResourcesWhenShipsCannotBeInstalled(): void
    {
        [$colony, $ship, $reward] = $this->prepareConvoy(80, qualifyLate: true);
        $container = self::getContainer();
        $ship->quantity = 2_147_483_647;
        $this->em->flush();
        $colonyId = $colony->id;
        $rewardId = $reward->id;
        $shipId = $ship->id;
        $work = $container->get(NorthpolConvoyWork::class);
        $relay = $container->get(OutboxRelay::class);
        $handler = $container->get(NorthpolConvoyDueHandler::class);
        self::assertTrue($work->schedule($reward, $colony));
        $relay->run();
        $handler($this->convoyMessages()[0]);
        $relay->run();
        $before = $this->metalAtClock($colonyId);
        $handler($this->convoyMessages()[1]);
        $this->em->clear();

        $held = $this->em->find(NorthpolReward::class, $rewardId);
        self::assertNull($held->deliveredAt);
        self::assertSame('cargo', $held->deliveryBlock);
        self::assertSame($before, $this->metalAtClock($colonyId));
        self::assertSame(2_147_483_647, $this->em->find(FleetShip::class, $shipId)->quantity);
    }

    /** @return array{Planet, FleetShip, NorthpolReward} */
    private function prepareConvoy(int $metal = 80, bool $qualifyLate = false): array
    {
        [$colony, $wave, $ship] = $this->prepareDeparture();
        $this->clock->modify($qualifyLate ? '+7 days' : '+5 days +8 hours +20 minutes');
        $edition = $wave->edition;
        $edition->publishedAt = $this->clock->now();
        $this->em->flush();
        $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
        foreach ($waves as $item) {
            $contributors = in_array($item->waveNumber, [1, 10], true) ? [$this->member->id] : [];
            $this->ledger->record($item, $item->waveNumber <= 9, $contributors);
        }
        $reward = self::getContainer()->get(NorthpolRewardLedger::class)->reserve($edition, $this->member, [
            2 => ['resources' => ['metal' => $metal], 'ships' => ['fighter' => ['basic' => 3]]],
        ]);
        self::assertInstanceOf(NorthpolReward::class, $reward);

        return [$colony, $ship, $reward];
    }

    private function metalAtClock(int $colonyId): float
    {
        $manager = new GameManager($this->em);
        $resources = self::getContainer()->get(ResourceService::class);

        return $manager->transaction(fn (): float => $resources->materialize($this->em->find(Planet::class, $colonyId))['metal']->currentStock);
    }

    /** @return list<NorthpolConvoyDue> */
    private function convoyMessages(): array
    {
        $sent = self::getContainer()->get('messenger.transport.async')->getSent();
        $messages = array_map(static fn ($envelope) => $envelope->getMessage(), $sent);

        return array_values(array_filter($messages, static fn ($message) => $message instanceof NorthpolConvoyDue));
    }

    private function raider(): array
    {
        return [
            'slug' => 'raider', 'tier' => 'basic', 'quantity' => 1,
            'hp' => 5000, 'shield' => 0, 'base_attack' => 500,
            'precision' => 100, 'tracking' => 500, 'evasion' => 0, 'signature' => 100,
            'shots_min' => 1, 'shots_max' => 1,
        ];
    }

    public function testTheEditionCannotSwapItsDestinationAfterPreparation(): void
    {
        $this->clock->modify('-20 minutes');
        [$fleet] = $this->outboundFleet($this->member, '2026-12-18T11:30:00Z');
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule, $fleet->destinationSystem);
        $same = $this->ledger->prepare($this->member->universe, $this->schedule, $fleet->destinationSystem);
        self::assertSame($edition->id, $same->id);
        self::assertSame($fleet->destinationSystem->id, $same->destinationSystem->id);
        $alternative = $this->alternativeSystem($fleet->destinationSystem);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('ne peut plus être modifiée');
        $this->ledger->prepare($this->member->universe, $this->schedule, $alternative);
    }

    public function testAFlightToAnotherSystemInTheSameUniverseIsRejected(): void
    {
        $wave = $this->wave();
        $this->clock->modify('-20 minutes');
        [$fleet] = $this->outboundFleet($this->member, '2026-12-18T11:30:00Z');
        $this->ledger->prepare($this->member->universe, $this->schedule, $this->alternativeSystem($fleet->destinationSystem));
        $flights = new NorthpolFlights($this->em, new GameManager($this->em), $this->clock);
        $this->expectException(\DomainException::class);
        $flights->register($wave, $fleet);
    }

    private function alternativeSystem(SolarSystem $origin): SolarSystem
    {
        $system = new SolarSystem();
        $system->galaxy = $origin->galaxy;
        $system->name = 'Autre système de recette';
        $system->coordX = 3;
        $system->coordY = 0;
        $this->em->persist($system);
        $this->em->flush();

        return $system;
    }

    /** @return array{Fleet, FleetShip} */
    private function outboundFleet(PlayerUniverse $member, string $arrival): array
    {
        $galaxy = new Galaxy();
        $galaxy->name = 'A';
        $galaxy->universe = $member->universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $system->name = 'Système de recette';
        $system->coordX = 0;
        $system->coordY = 0;
        $origin = new Planet();
        $origin->solarSystem = $system;
        $origin->owner = $member;
        $origin->name = 'Colonie de recette';
        $origin->position = 3;
        $fleet = new Fleet();
        $fleet->playerUniverse = $member;
        $fleet->homePlanet = $origin;
        $fleet->destinationSystem = $system;
        $fleet->mission = NorthpolFlights::MISSION;
        $fleet->status = 'traveling';
        $fleet->departureAt = new \DateTimeImmutable('2026-12-18T11:19:00Z');
        $fleet->arrivalAt = new \DateTimeImmutable($arrival);
        $fleet->dispatchToken = 'outbound-1';
        $ship = new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'fighter';
        $ship->quantity = 5;
        foreach ([$galaxy, $system, $origin, $fleet, $ship] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [$fleet, $ship];
    }

    private function wave(): NorthpolWave
    {
        $edition = $this->ledger->prepare($this->member->universe, $this->schedule);

        return $this->em->getRepository(NorthpolWave::class)->findOneBy(['edition' => $edition, 'waveNumber' => 1]);
    }

    private function createMembership(string $slug, ?Universe $world = null): PlayerUniverse
    {
        if ($world === null) {
            $world = new Universe();
            $world->slug = $slug;
            $world->name = $slug;
            $this->em->persist($world);
        }
        $player = new Player();
        $player->email = $slug.'@example.test';
        $player->username = $slug;
        $player->password = 'unused';
        $membership = new PlayerUniverse();
        $membership->universe = $world;
        $membership->player = $player;
        $membership->joinedAt = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $player->currentPlayerUniverse = $membership;

        $this->em->persist($player);
        $this->em->persist($membership);

        return $membership;
    }
}
