<?php
namespace App\Tests\Integration;

use App\Entity\{CombatEvent, CombatLog, Fleet, FleetShip, Galaxy, OutboxMessage, Planet, PlanetBuilding, PlanetNpcShip, PlanetResource, Player, PlayerUniverse, ReportNotice, SolarSystem, Universe};
use App\Manager\GameManager;
use App\Message\NativeNpcDue;
use App\MessageHandler\NativeNpcDueHandler;
use App\Repository\{AttackCommitmentRepository, GameRepository};
use App\Service\Combat\CombatEventService;
use App\Service\Colony\ResourceService;
use App\Service\Fleet\FleetService;
use App\Service\Player\LeaderboardService;
use App\Service\Queue\OperationCalculator;
use App\Service\Catalog\GameCatalog;
use App\Service\Universe\{NpcDevelopmentScheduler, NpcRaids, PlanetNpcSeeder};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class NativeNpcDevelopmentTest extends KernelTestCase
{
    use \App\Tests\Support\WaitsForDatabaseLock;

    private EntityManagerInterface $em;
    private MockClock $clock;
    private Universe $universe;
    private Galaxy $galaxy;
    private SolarSystem $system;
    private PlayerUniverse $player;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $this->em->getConnection()->getParams();
        if ($db['host'] !== 'database-test' || $db['dbname'] !== 'genesis_v2_test') throw new \RuntimeException('Base non isolée.');
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $this->clock = new MockClock('2026-12-07T12:00:00Z');
        self::getContainer()->set('clock', $this->clock);
        $this->universe = new Universe();
        $this->universe->slug = 'native-test';
        $this->universe->name = 'Univers synthétique';
        $this->galaxy = new Galaxy();
        $this->galaxy->universe = $this->universe;
        $this->galaxy->name = 'Galaxie A';
        $this->em->persist($this->universe);
        $this->em->persist($this->galaxy);
        $this->system = $this->system($this->galaxy, 0);
        $account = new Player();
        $account->username = 'NativeFixture';
        $account->email = 'native@example.test';
        $account->password = 'fixture';
        $this->player = new PlayerUniverse();
        $this->player->player = $account;
        $this->player->joinedAt = $this->clock->now()->modify('-30 days');
        $this->player->universe = $this->universe;
        $this->em->persist($account);
        $this->em->persist($this->player);
        $this->em->flush();
    }

    private function system(Galaxy $galaxy, int $x): SolarSystem
    {
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $system->name = 'Système '.$x;
        $system->coordX = $x;
        $system->coordY = 0;
        $this->em->persist($system);
        return $system;
    }

    private function planet(SolarSystem $system, int $position, bool $npc): Planet
    {
        $planet = new Planet();
        $planet->solarSystem = $system;
        $planet->position = $position;
        $planet->name = 'Planète '.$position;
        $planet->npcPlanet = $npc;
        $planet->owner = $npc ? null : $this->player;
        $this->em->persist($planet);
        return $planet;
    }

    private function building(Planet $planet, int $level): void
    {
        $row = new PlanetBuilding();
        $row->planet = $planet;
        $row->slug = 'mine_metal';
        $row->level = $level;
        $this->em->persist($row);
    }

    private function process(Planet $planet): void
    {
        $message = new NativeNpcDue($planet->id, $planet->npcDevelopment['token']);
        $handler = self::getContainer()->get(NativeNpcDueHandler::class);
        $handler($message);
        $state = $planet->npcDevelopment;
        $handler($message);
        self::assertSame($state, $planet->npcDevelopment);
    }

    public function testBirthUsesOnlyTheLargestLocalBuildingScoreAndPaysForShipsAndResearch(): void
    {
        $largest = $this->planet($this->system, 1, false);
        $this->building($largest, 70);
        $this->building($this->planet($this->system, 2, false), 3);
        $other = $this->system($this->galaxy, 3);
        $this->building($this->planet($other, 1, false), 80);
        $npc = $this->planet($this->system, 3, true);
        $empty = $this->planet($this->system($this->galaxy, 6), 7, true);
        $empty->conquestLevel = 4;
        $this->em->flush();
        $scores = self::getContainer()->get(LeaderboardService::class);
        $reference = $scores->colonyBuildingPoints($this->player, [$largest->id => ['mine_metal' => ['basic' => 70]]])[$largest->id];
        $this->assertGreaterThan(5999, $reference);
        self::getContainer()->get(NpcDevelopmentScheduler::class)->bootstrap();
        $this->assertNotNull($this->em->getRepository(OutboxMessage::class)->findOneBy(['kind' => NativeNpcDue::KIND, 'targetId' => $npc->id]));
        $relay = self::getContainer()->get(\App\Service\Notification\OutboxRelay::class);
        self::assertSame(2, $relay->run());
        $handler = self::getContainer()->get(NativeNpcDueHandler::class);
        foreach (self::getContainer()->get('messenger.transport.async')->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(NativeNpcDue::class, $message);
            $handler($message);
            $handler($message);
        }
        self::assertSame(0, $relay->run());
        $npc = $this->em->find(Planet::class, $npc->id);
        $empty = $this->em->find(Planet::class, $empty->id);
        $this->player = $this->em->find(PlayerUniverse::class, $this->player->id);
        $this->universe = $this->player->universe;
        self::assertSame(4, $empty->conquestLevel);
        self::assertSame(intdiv($reference, 1000), $npc->conquestLevel);
        $repo = self::getContainer()->get(GameRepository::class);
        $buildings = $repo->levelsByTier(PlanetBuilding::class, ['planet' => $npc]);
        $actual = $scores->colonyBuildingPoints($this->player, [$npc->id => $buildings])[$npc->id];
        self::assertGreaterThan($reference * .96, $actual);
        self::assertLessThanOrEqual($reference, $actual);
        self::assertSame(0, $this->em->getRepository(PlanetNpcShip::class)->count(['planet' => $npc]));
        $catalog = self::getContainer()->get(GameCatalog::class);
        $calc = self::getContainer()->get(OperationCalculator::class);
        // Alimenter uniquement cette fixture permet de comparer les coûts et le temps exacts des trois activités.
        $stock = $this->em->getRepository(PlanetResource::class)->findBy(['planet' => $npc]);
        $groups = [];
        for ($i = 0; $i < 9; ++$i) {
            $order = $npc->npcDevelopment['order'] ?? null;
            if ($order !== null) {
                $groups[] = $order['group'];
                $model = $catalog->getTierForUniverse($this->universe, $order['group'], $order['slug'], $order['tier'] ?? 'basic');
                $buildings = $repo->levelsByTier(PlanetBuilding::class, ['planet' => $npc]);
                $quote = $calc->calculate($model, $order['group'], $order['level'], 1, $buildings,
                    $catalog->forUniverse($this->universe), $npc->npcDevelopment['research']);
                self::assertSame($quote['duration'], $npc->npcDevelopment['development_at'] - $this->clock->now()->getTimestamp());
            }
            foreach ($stock as $resource) $resource->currentStock = 10000000;
            $this->em->flush();
            $this->clock->sleep($npc->npcNextActionAt->getTimestamp() - $this->clock->now()->getTimestamp());
            $this->process($npc);
        }
        foreach (['ships', 'buildings', 'technologies', 'defenses'] as $group) self::assertContains($group, $groups);
        self::assertNotEmpty($npc->npcDevelopment['research']);
        $resources = self::getContainer()->get(ResourceService::class);
        $human = clone $npc;
        $human->owner = $this->player;
        $this->assertEqualsWithDelta(5 * $resources->rate($human, 'metal', 1, $buildings),
            $resources->rate($npc, 'metal', 1, $buildings), .001);
        $token = $npc->npcDevelopment['token'];
        $npc->acquireBy($this->player, $this->clock->now());
        $this->em->flush();
        self::getContainer()->get(NativeNpcDueHandler::class)(new NativeNpcDue($npc->id, $token));
        self::assertNull($npc->npcDevelopment);
    }

    public static function autonomousColonies(): iterable
    {
        yield 'PNJ natif isolé' => [false];
        yield 'ancien empire oublié sans référence' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('autonomousColonies')]
    public function testIsolatedColonyFinancesAllThreeRanks(bool $forgotten): void
    {
        $this->universe->gameSettings['features'][Universe::FORGOTTEN_EMPIRES] = true;
        $galaxy = new Galaxy();
        $galaxy->universe = $this->universe;
        $galaxy->name = 'B';
        $this->em->persist($galaxy);
        $planet = $this->planet($this->system($galaxy, 0), 4, !$forgotten);
        $this->em->flush();
        $container = self::getContainer();
        if ($forgotten) {
            $container->get(ResourceService::class)->initialize($planet);
            $this->player->detachPlayer($this->clock->now());
            $this->em->flush();
            $scheduler = $container->get(\App\Service\Player\EmpireReconstructionScheduler::class);
            $scheduler->bootstrap();
            $state = $scheduler->forPlanet($planet);
            self::assertSame([], $state->reference);
        } else {
            $container->get(NpcDevelopmentScheduler::class)->bootstrap();
        }

        // Seule l’horloge avance. Les prix, les prérequis, les durées, la capacité et
        // les débits sont ceux du catalogue livré. Aucun crédit de fixture après le départ.
        $id = $planet->id;
        $ranks = [];
        for ($i = 0; $i < 1600; ++$i) {
            if ($forgotten) {
                if ($state->queueItem !== null) {
                    $item = $state->queueItem;
                    $this->clock->sleep(max(0, $item->finishAt()->getTimestamp() - $this->clock->now()->getTimestamp()));
                    $container->get(\App\Service\Queue\QueueService::class)->complete($item->id, $item->dispatchToken);
                    if ($item->queueType === 'shipyard') {
                        $family = $item->itemSlug === 'ground_turret_anti_light' ? 'defenses' : 'ships';
                        $ranks[$family][$item->tier] = true;
                    }
                }
                $this->clock->sleep(max(0, $state->nextAt->getTimestamp() - $this->clock->now()->getTimestamp()));
                $container->get(\App\MessageHandler\EmpireReconstructionDueHandler::class)(
                    new \App\Message\EmpireReconstructionDue($state->id, $state->dispatchToken)
                );
                if ($state->queueItem === null) $this->clock->sleep(86400);
            } else {
                $order = $planet->npcDevelopment['order'] ?? null;
                $at = $planet->npcDevelopment['development_at'] ?? $planet->npcNextActionAt->getTimestamp();
                $this->clock->sleep(max(0, $at - $this->clock->now()->getTimestamp()));
                $container->get(NativeNpcDueHandler::class)(new NativeNpcDue($id, $planet->npcDevelopment['token']));
                if ($order !== null) $ranks[$order['group']][$order['tier']] = true;
                if (!isset($planet->npcDevelopment['order'])) $this->clock->sleep(86400);
            }
            if (isset($ranks['ships']['superior'], $ranks['defenses']['superior'])) break;
            if ($i % 25 === 24) {
                $this->em->clear();
                // Chaque lot imite un worker neuf, sans accumuler la trace SQL du scénario entier.
                if ($container->has('doctrine.debug_data_holder')) $container->get('doctrine.debug_data_holder')->reset();
                $planet = $this->em->find(Planet::class, $id);
                if ($forgotten) $state = $scheduler->forPlanet($planet);
            }
        }
        foreach (GameCatalog::TIERS as $tier) {
            self::assertArrayHasKey($tier, $ranks['ships']);
            self::assertArrayHasKey($tier, $ranks['defenses']);
            $shipClass = $forgotten ? FleetShip::class : PlanetNpcShip::class;
            $criteria = $forgotten ? ['fleet' => $this->em->getRepository(Fleet::class)->findBy(['homePlanet' => $planet])] : ['planet' => $planet];
            self::assertNotNull($this->em->getRepository($shipClass)->findOneBy($criteria + ['tier' => $tier]));
            self::assertNotNull($this->em->getRepository(\App\Entity\PlanetDefense::class)->findOneBy(['planet' => $planet, 'tier' => $tier]));
        }
        self::assertGreaterThan(0, $this->em->getRepository(PlanetBuilding::class)->count(['planet' => $planet, 'slug' => 'storage_metal']));
        self::assertSame(0, $this->em->getRepository(Fleet::class)->count(['mission' => 'attack']));
    }

    public function testDailyAttemptUsesOnlyEmbarkedPointsAndKeepsThePaidOrderDeadline(): void
    {
        $start = $this->clock->now()->getTimestamp();
        $basic = ['metal' => 10000, 'nano' => 0, 'antimatter' => 0, 'hydrogen' => 0];
        $this->universe->gameSettings['limits']['max_fleet_size'] = 1;
        $this->universe->gameSettings['catalog_overrides']['ships']['fighter']['cost_profiles']['basic'] = $basic;
        $basic['metal'] = 100;
        $this->universe->gameSettings['catalog_overrides']['defenses']['ground_turret_anti_light']['cost_profiles']['basic'] = $basic;
        // Cinq colonies d’un débutant doivent lui donner un seul ticket, et aucune attaque.
        $beginner = new PlayerUniverse();
        $account = new Player();
        $account->username = 'SecondNativeFixture';
        $account->email = 'second-native@example.test';
        $account->password = 'fixture';
        $beginner->player = $account;
        $beginner->universe = $this->universe;
        $beginner->joinedAt = $this->clock->now();
        $this->em->persist($account);
        $this->em->persist($beginner);
        $neighbor = $this->system($this->galaxy, 4);
        for ($position = 1; $position <= 5; ++$position) {
            $this->planet($neighbor, $position, false)->owner = $beginner;
        }
        $target = $this->planet($this->system, 1, false);
        $this->building($target, 70);
        $secondColony = $this->planet($this->system, 2, false);
        $defense = new \App\Entity\PlanetDefense();
        $defense->planet = $secondColony;
        $defense->slug = 'ground_turret_anti_light';
        $defense->quantity = 201;
        $this->em->persist($defense);
        $npc = $this->planet($this->system, 3, true);
        $npc->conquestLevel = 5;
        $npc->npcGarrisonInitialized = true;
        $order = ['group' => 'technologies', 'slug' => 'weapon_calibration', 'level' => 1];
        $npc->npcDevelopment = ['starting_level' => 5, 'research' => [], 'order' => $order, 'development_at' => $start + 172800];
        $unit = new PlanetNpcShip();
        $unit->planet = $npc;
        $unit->slug = 'fighter';
        $unit->quantity = 5;
        $this->em->persist($unit);
        $this->em->flush();
        self::getContainer()->get(ResourceService::class)->initialize($npc);
        $this->em->flush();
        $hydrogen = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $npc, 'resourceType' => 'hydrogen']);
        $hydrogen->currentStock = 50000;
        $scheduler = self::getContainer()->get(NpcDevelopmentScheduler::class);
        $scheduler->schedule($npc, $this->clock->now());
        $this->em->flush();

        $repository = self::getContainer()->get(GameRepository::class);
        self::assertEqualsCanonicalizing([$this->player->id, $beginner->id], $repository->nativeRaidPlayerIds($npc));
        self::assertCount(2, $repository->nativeRaidColonies($npc, $this->player));
        $flights = $this->em->getRepository(Fleet::class);
        $this->process($npc);
        self::assertSame(0, $flights->count(['homePlanet' => $npc]), '201 points dépassent le double des 100 points embarquables.');
        self::assertSame($start + 86400, $npc->npcNextActionAt->getTimestamp());
        self::assertSame($order, $npc->npcDevelopment['order']);

        $defense->quantity = 200;
        $this->em->flush();
        $this->clock->sleep(86399);
        $this->process($npc);
        self::assertSame(0, $flights->count(['homePlanet' => $npc]));
        $this->clock->sleep(1);
        $this->process($npc);
        $fleet = $flights->findOneBy(['homePlanet' => $npc]);
        self::assertNotNull($fleet);
        self::assertSame($target, $fleet->destination, 'La colonie sans défenses fixes est prioritaire.');
        self::assertSame(100, $fleet->navigation['npc_raid_points']);
        self::assertSame(4, $unit->quantity);
        self::assertSame($order, $npc->npcDevelopment['order']);
        $raids = self::getContainer()->get(NpcRaids::class);
        self::assertTrue($raids->canArrive($fleet, $fleet->destination));
        $defense->quantity = 201;
        $this->em->flush();
        self::assertTrue($raids->canArrive($fleet, $fleet->destination));
        $legacy = clone $fleet;
        unset($legacy->navigation['npc_raid_points']);
        self::assertTrue($raids->canArrive($legacy, $fleet->destination));

        // Un ancien état ne contient pas encore d’échéance de raid. Son dernier départ fait foi.
        unset($npc->npcDevelopment['next_raid_at']);
        $this->clock->sleep(3600);
        $scheduler->schedule($npc, $this->clock->now());
        $this->em->flush();
        $this->process($npc);
        self::assertSame($start + 172800, $npc->npcNextActionAt->getTimestamp());
        self::assertSame($order, $npc->npcDevelopment['order']);
        $this->clock->sleep(82800);
        $this->process($npc);
        self::assertSame(1, $npc->npcDevelopment['research']['weapon_calibration']['basic']);
        self::assertSame($start + 259200, $npc->npcDevelopment['next_raid_at']);
        self::assertSame(1, $flights->count(['homePlanet' => $npc]));

        $defense->quantity = 200;
        $beginner->joinedAt = $this->clock->now()->modify('-30 days');
        $this->building($repository->nativeRaidColonies($npc, $beginner)[0], 70);
        $this->em->flush();
        $this->clock->sleep(3 * 86400);
        $this->process($npc);
        self::assertSame(1, $flights->count(['homePlanet' => $npc]), 'La première flotte est encore en vol.');
        self::assertSame($this->clock->now()->getTimestamp() + 86400, $npc->npcDevelopment['next_raid_at']);
    }

    private function armedOrigin(): Planet
    {
        $origin = $this->planet($this->system, 9, true);
        $origin->conquestLevel = 5;
        $origin->npcGarrisonInitialized = true;
        $origin->npcDevelopment = ['research' => []];
        $unit = new PlanetNpcShip();
        $unit->planet = $origin;
        $unit->slug = 'fighter';
        $unit->quantity = 10;
        $this->em->persist($unit);
        $this->em->flush();
        self::getContainer()->get(ResourceService::class)->initialize($origin);
        self::getContainer()->get(NpcDevelopmentScheduler::class)->schedule($origin, $this->clock->now());
        $this->em->flush();
        return $origin;
    }

    public function testCarryableLootBreaksDefenseTieAndThePlayerCanMoveShipsAfterDeparture(): void
    {
        $target = $this->planet($this->system, 1, false);
        $relief = $this->planet($this->system, 2, false);
        $fortified = $this->planet($this->system, 8, false);
        $this->building($fortified, 70);
        $turret = new \App\Entity\PlanetDefense();
        $turret->planet = $fortified;
        $turret->slug = 'ground_turret_anti_light';
        $turret->tier = 'superior';
        $turret->quantity = 1;
        $this->em->persist($turret);
        $this->em->flush();
        // Deux petites tourelles valent moins que le modèle supérieur de cette colonie.
        $this->universe->gameSettings['catalog_overrides']['defenses']['ground_turret_anti_light']['cost_profiles']['basic'] =
            ['metal' => 80, 'nano' => 0, 'antimatter' => 0, 'hydrogen' => 0];
        foreach ([$target, $relief] as $planet) {
            $light = new \App\Entity\PlanetDefense();
            $light->planet = $planet;
            $light->slug = $turret->slug;
            $light->quantity = 2;
            $this->em->persist($light);
        }
        $origin = $this->armedOrigin();
        $resources = self::getContainer()->get(ResourceService::class);
        foreach ([$target, $relief, $fortified] as $planet) $resources->initialize($planet);
        $this->em->flush();
        foreach ($this->em->getRepository(PlanetResource::class)->findAll() as $row) {
            if ($row->planet === $origin) continue;
            $row->currentStock = 1000;
            if ($row->planet === $target && $row->resourceType === 'antimatter') $row->currentStock += 1000;
            if ($row->planet === $relief && $row->resourceType === 'hydrogen') $row->currentStock += 30000;
            if ($row->planet === $fortified && $row->resourceType === 'antimatter') $row->currentStock += 9000;
        }
        $this->em->flush();
        $this->process($origin);
        $repo = $this->em->getRepository(Fleet::class);
        $raid = $repo->findOneBy(['homePlanet' => $origin, 'mission' => 'attack']);
        // 1 000 antimatières valent 8 000 H. Les 30 000 H de l’autre colonie
        // valent davantage en stock, mais seuls 2 000 H tiennent dans les dix chasseurs.
        self::assertSame($target, $raid?->destination);
        $known = new \App\Entity\PlayerDiscovery();
        $known->solarSystem = $target->solarSystem;
        $known->playerUniverse = $this->player;
        $this->em->persist($known);
        $idle = new Fleet();
        $idle->playerUniverse = $this->player;
        $idle->homePlanet = $relief;
        $wing = new FleetShip();
        $wing->fleet = $idle;
        $wing->slug = 'fighter';
        $wing->quantity = 35;
        $this->em->persist($idle);
        $this->em->persist($wing);
        $this->em->flush();
        $fleets = self::getContainer()->get(FleetService::class);
        self::assertFalse($fleets->send($this->player, $relief, 'station', $target->id, ['fighter' => 35], 1, [], str_repeat('a', 32)));
        $reinforcement = $repo->findOneBy(['mission' => 'station', 'status' => 'traveling']);
        self::assertLessThan($raid->arrivalAt, $reinforcement->arrivalAt);
        $this->clock->sleep($reinforcement->travelSeconds);
        $fleets->arrive($reinforcement->id, $reinforcement->dispatchToken);
        $this->clock->sleep($raid->arrivalAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $fleets->arrive($raid->id, $raid->dispatchToken);
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        self::assertNotNull($event);
        $this->clock->sleep(601);
        self::getContainer()->get(CombatEventService::class)->resolve($event->id, $event->dispatchToken);
        $report = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        $defenders = array_filter($report->snapshot['participants'], static fn (array $participant): bool => $participant['role'] === 'defender');
        self::assertSame(35, array_sum(array_map(static fn (array $entry): int => array_sum(array_column($entry['units'], 'quantity')), $defenders)));
    }

    public function testEqualLootUsesShortestTripThenStablePlanetIdAndOwnershipIsRechecked(): void
    {
        $origin = $this->armedOrigin();
        $origin->position = 5;
        $far = $this->planet($this->system, 1, false);
        $firstNear = $this->planet($this->system, 6, false);
        $secondNear = $this->planet($this->system, 4, false);
        $this->building($far, 70);
        $this->em->flush();
        $this->process($origin);
        $raid = $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $origin, 'mission' => 'attack']);
        self::assertSame($firstNear, $raid?->destination);
        self::assertFalse(self::getContainer()->get(NpcRaids::class)->canArrive($raid, $secondNear));
        $firstNear->owner = null;
        $this->em->flush();
        $this->clock->sleep($raid->travelSeconds);
        self::getContainer()->get(FleetService::class)->arrive($raid->id, $raid->dispatchToken);
        self::assertSame('returning', $raid->status);
        self::assertSame(0, $this->em->getRepository(CombatEvent::class)->count([]));
        self::assertSame(0, self::getContainer()->get(AttackCommitmentRepository::class)->nativeRaidCount($this->player, $this->clock->now()));
    }

    public function testRecallReleasesDefenderButSecondDepartureWaitsTwentyFourHours(): void
    {
        $first = $this->planet($this->system, 1, false);
        $this->building($first, 70);
        $origin = $this->armedOrigin();
        $this->process($origin);
        $repo = $this->em->getRepository(Fleet::class);
        $raid = $repo->findOneBy(['homePlanet' => $origin, 'mission' => 'attack']);
        self::assertSame($first, $raid?->destination);
        $start = $raid->departureAt->getTimestamp();
        $commitments = self::getContainer()->get(AttackCommitmentRepository::class);
        $fleets = self::getContainer()->get(FleetService::class);
        self::getContainer()->get(GameManager::class)->transaction(fn () => $fleets->recallForAdministrationLocked($raid));
        self::assertSame(0, $commitments->nativeRaidCount($this->player, $this->clock->now()));
        $this->clock->sleep($raid->arrivalAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $fleets->arrive($raid->id, $raid->dispatchToken);
        self::assertSame('completed', $raid->status);

        $this->player->recoveryProtectedUntil = $this->clock->now()->modify('+2 days');
        $account = new Player();
        $account->username = 'SecondTarget';
        $account->email = 'alternate@example.test';
        $account->password = 'fixture';
        $other = new PlayerUniverse();
        $other->player = $account;
        $other->joinedAt = $this->clock->now()->modify('-30 days');
        $other->universe = $this->universe;
        $this->em->persist($account);
        $this->em->persist($other);
        $second = $this->planet($this->system, 2, false);
        $second->owner = $other;
        $this->building($second, 70);
        $this->em->flush();
        $this->clock->sleep($start + 86399 - $this->clock->now()->getTimestamp());
        $this->process($origin);
        self::assertSame(1, $repo->count(['homePlanet' => $origin]));
        $this->clock->sleep(1);
        $this->process($origin);
        self::assertSame(1, $repo->count(['homePlanet' => $origin, 'destination' => $second, 'status' => 'traveling']));
    }

    public function testConcurrentOriginsInTwoGalaxiesShareOneSlotUntilOneDayAfterImpact(): void
    {
        $target = $this->planet($this->system($this->galaxy, 3), 1, false);
        $this->building($target, 70);
        $otherGalaxy = new Galaxy();
        $otherGalaxy->name = 'Galaxie B';
        $otherGalaxy->universe = $this->universe;
        $this->em->persist($otherGalaxy);
        $elsewhere = $this->planet($this->system($otherGalaxy, 0), 2, false);
        $origins = [];
        for ($i = 1; $i <= 5; ++$i) {
            $p = $this->planet($i === 5 ? $elsewhere->solarSystem : $this->system, $i, true);
            $p->conquestLevel = $i === 1 ? 4 : 5;
            $p->npcGarrisonInitialized = true;
            $p->npcDevelopment = ['research' => []];
            $unit = new PlanetNpcShip();
            $unit->planet = $p;
            $unit->slug = 'fighter';
            $unit->quantity = 1;
            $this->em->persist($unit);
            $origins[] = $p;
        }
        $this->em->flush();
        $resources = self::getContainer()->get(ResourceService::class);
        foreach ([$target, $elsewhere, ...$origins] as $planet) $resources->initialize($planet);
        $this->em->flush();
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['resourceType' => 'hydrogen']) as $row) $row->currentStock = 50000;
        $this->em->flush();
        $raids = self::getContainer()->get(NpcRaids::class);
        $manager = self::getContainer()->get(GameManager::class);
        foreach (array_slice($origins, 0, 1) as $origin) {
            $manager->transaction(function () use ($raids, $manager, $origin) {
                $manager->lockCurrent($this->universe);
                $manager->lockCurrent($origin);
                $raids->depart($origin, ['total' => 5000, 'military' => 100], $this->clock->now());
            });
        }
        $schedule = self::getContainer()->get(NpcDevelopmentScheduler::class);
        $db = $this->em->getConnection();
        $contenders = array_slice($origins, 3);
        foreach ($contenders as $origin) $schedule->schedule($origin, $this->clock->now());
        $this->em->flush();
        $db->beginTransaction();
        $processes = [];
        try {
            $db->fetchOne('SELECT id FROM universe WHERE id = ? FOR UPDATE', [$this->universe->id]);
            foreach ($contenders as $origin) {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__).'/Support/concurrent_native_npc.php',
                    $this->clock->now()->format(DATE_ATOM), (string) $origin->id, $origin->npcDevelopment['token']]);
                $process->start();
                $processes[] = $process;
                $this->waitForLock($process, 'universe');
            }
        } finally {
            $db->commit();
        }
        foreach ($processes as $process) self::assertSame(0, $process->wait(), $process->getErrorOutput());
        $flights = $this->em->getRepository(Fleet::class)->findBy(['mission' => 'attack']);
        self::assertCount(1, $flights);
        $target = $flights[0]->destination;
        self::assertSame($target->solarSystem->galaxy, $flights[0]->homePlanet->solarSystem->galaxy);
        self::assertSame(0, $this->em->getRepository(Fleet::class)->count(['homePlanet' => $origins[0]]));
        $commitments = self::getContainer()->get(AttackCommitmentRepository::class);
        self::assertSame(1, $commitments->nativeRaidCount($this->player, $this->clock->now()));
        $this->player->recoveryProtectedUntil = $this->clock->now()->modify('+1 day');
        $this->em->flush();
        self::assertFalse($raids->canArrive($flights[0], $target));
        $this->player->recoveryProtectedUntil = null;
        $this->em->flush();
        $firstImpact = min(array_map(static fn (Fleet $fleet) => $fleet->arrivalAt, $flights));
        $this->clock->sleep(max(array_map(static fn (Fleet $fleet) => $fleet->travelSeconds, $flights)));
        $fleetService = self::getContainer()->get(FleetService::class);
        foreach ($flights as $fleet) {
            self::assertSame($target->id, $fleet->destination->id);
            $token = $fleet->dispatchToken;
            $fleetService->arrive($fleet->id, $token);
            $fleetService->arrive($fleet->id, $token);
        }
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        self::assertNotNull($event);
        $this->clock->sleep(601);
        $combat = self::getContainer()->get(CombatEventService::class);
        $combat->resolve($event->id, $event->dispatchToken);
        self::assertSame('resolved', $event->status);
        self::assertSame(1, $this->em->getRepository(CombatLog::class)->count(['combatEvent' => $event]));
        self::assertSame(1, $this->em->getRepository(ReportNotice::class)->count(['playerUniverse' => $this->player]));
        $this->clock->sleep(86399 + $firstImpact->getTimestamp() - $this->clock->now()->getTimestamp());
        self::assertSame(1, $commitments->nativeRaidCount($this->player, $this->clock->now()));
        $this->clock->sleep(1);
        self::assertSame(0, $commitments->nativeRaidCount($this->player, $this->clock->now()));
        foreach ($flights as $fleet) {
            if ($fleet->status === 'returning') $fleetService->arrive($fleet->id, $fleet->dispatchToken);
            self::assertSame('completed', $fleet->status);
        }
    }
}
