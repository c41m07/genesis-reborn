<?php
namespace App\Tests\Integration;

use App\Entity\CombatEvent;
use App\Entity\CombatLog;
use App\Entity\CombatParticipant;
use App\Entity\Notification;
use App\Entity\Fleet;
use App\Entity\FleetShip;
use App\Entity\Guild;
use App\Entity\GuildMember;
use App\Entity\Planet;
use App\Entity\PlanetDefense;
use App\Entity\PlanetBuilding;
use App\Entity\PlanetNpcShip;
use App\Entity\PlanetResource;
use App\Entity\PlayerTechnology;
use App\Entity\PlayerBoost;
use App\Service\Boost\{TimedBoostEffects, TimedBoostUseService};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Message\CombatEventDue;
use App\Message\FleetArrived;
use App\MessageHandler\CombatEventDueHandler;
use App\MessageHandler\FleetArrivedHandler;
use App\Service\Combat\CombatReportPresenter;
use App\Entity\Player;
use App\Entity\Universe;
use App\Service\Combat\CombatEventService;
use App\Service\Universe\UniverseImporter;
use App\Service\Universe\UniverseService;
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class CombatEventTest extends KernelTestCase
{
    use \App\Tests\Support\WaitsForDatabaseLock;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée : test refusé.');
        }
        $tool = new SchemaTool($this->em);
        $meta = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($meta);
        $tool->createSchema($meta);
        self::getContainer()->get(UniverseImporter::class)->import();
    }

    private function clock(): MockClock
    {
        $clock = new MockClock('2026-10-21T12:00:00Z');
        self::getContainer()->set('clock', $clock);

        return $clock;
    }

    private function player(string $name): Player
    {
        $data = new RegistrationData();
        $data->email = strtolower($name) . '@example.test';
        $data->username = $name;
        $data->plainPassword = 'A-test-password-2026';

        return self::getContainer()->get(\App\Service\Player\RegistrationService::class)->register($data);
    }

    private function join(Player $player): Planet
    {
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player, $universe->id);
        // Ces scénarios testent le combat entre joueurs établis, hors protection de début de partie.
        $player->currentPlayerUniverse->joinedAt = new \DateTimeImmutable('2026-10-13T12:00:00Z');
        $planet = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $player->currentPlayerUniverse]);
        $mine = $this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet' => $planet, 'slug' => 'mine_metal']) ?? new PlanetBuilding();
        $mine->planet = $planet; $mine->slug = 'mine_metal'; $mine->level = max(5, $mine->level); $this->em->persist($mine);
        $this->em->flush();

        return $planet;
    }

    private function attackFleet(Player $player, Planet $origin, Planet $target, string $slug): Fleet
    {
        $fleet = new Fleet();
        $fleet->playerUniverse = $player->currentPlayerUniverse;
        $fleet->homePlanet = $origin;
        $fleet->destination = $target;
        $fleet->destinationSystem = $target->solarSystem;
        $fleet->status = 'traveling';
        $fleet->mission = 'attack';
        $fleet->travelSeconds = 60;
        $fleet->reservedFuel = 20;
        $fleet->cargo = ['hydrogen' => 20];
        $fleet->departureAt = new \DateTimeImmutable('2026-10-21T11:59:00Z');
        $fleet->arrivalAt = new \DateTimeImmutable('2026-10-21T12:00:00Z');
        $fleet->dispatchToken = 'test-' . $slug;
        $this->em->persist($fleet);

        $ship = new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'fighter';
        $ship->quantity = 1;
        $this->em->persist($ship);
        $this->em->flush();

        return $fleet;
    }

    private function defenseFleet(Player $player, Planet $origin, Planet $target, string $key, \DateTimeImmutable $arrival): Fleet
    {
        $fleet = new Fleet();
        $fleet->playerUniverse = $player->currentPlayerUniverse;
        $fleet->homePlanet = $origin;
        $fleet->destination = $target;
        $fleet->destinationSystem = $target->solarSystem;
        $fleet->status = 'traveling';
        $fleet->mission = 'defend';
        $fleet->travelSeconds = 60;
        $fleet->reservedFuel = 100;
        $fleet->orbitFuel = 10;
        $fleet->cargo = ['hydrogen' => 100];
        $fleet->departureAt = $arrival->modify('-60 seconds');
        $fleet->arrivalAt = $arrival;
        $fleet->dispatchToken = 'defense-' . $key;
        $this->em->persist($fleet);
        $ship = new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'fighter';
        $ship->quantity = 1;
        $this->em->persist($ship);
        $this->em->flush();
        return $fleet;
    }

    public function testEarliestTravelingArrivalUsesDestinationStatusAndUtc(): void
    {
        $pilot = $this->player('TransportPilot');
        $origin = $this->join($pilot);
        $target = $this->join($this->player('TransportRecipient'));
        $fleet = $this->attackFleet($pilot, $origin, $target, 'transport');
        $fleet->mission = 'transport';
        $fleet->arrivalAt = null;
        $this->em->flush();

        $repository = self::getContainer()->get(GameRepository::class);
        self::assertNull($repository->earliestTravelingFleetArrival($target));
        $fleet->arrivalAt = new \DateTimeImmutable('2026-10-21T12:00:01Z');
        $this->em->flush();
        self::assertSame('2026-10-21T12:00:01+00:00', $repository->earliestTravelingFleetArrival($target)?->format(DATE_ATOM));

        $fleet->arrivalAt = new \DateTimeImmutable('2026-10-21T12:00:00Z');
        $fleet->status = 'returning';
        $this->em->flush();
        self::assertNull($repository->earliestTravelingFleetArrival($target));
        $fleet->status = 'traveling';
        $later = $this->attackFleet($pilot, $origin, $target, 'later');
        $later->arrivalAt = new \DateTimeImmutable('2026-10-21T12:01:00Z');
        $this->em->flush();
        $this->em->clear();
        self::assertNull($repository->earliestTravelingFleetArrival($origin));
        self::assertSame('2026-10-21T12:00:00+00:00', $repository->earliestTravelingFleetArrival($target)?->format(DATE_ATOM));
        self::assertArrayNotHasKey(Fleet::class, $this->em->getUnitOfWork()->getIdentityMap());
    }

    public function testAttackArrivalsJoinOneWindowAndResolutionPersistsOnce(): void
    {
        $clock = $this->clock();
        $defender = $this->player('Defender');
        $target = $this->join($defender);
        $attackerA = $this->player('AttackerA');
        $originA = $this->join($attackerA);
        $attackerB = $this->player('AttackerB');
        $originB = $this->join($attackerB);

        $turret = new PlanetDefense();
        $turret->planet = $target;
        $turret->slug = 'ground_turret_anti_light';
        $turret->quantity = 1;
        $this->em->persist($turret);
        $this->em->flush();

        $garrison = new Fleet();
        $garrison->playerUniverse = $defender->currentPlayerUniverse;
        $garrison->homePlanet = $target;
        $garrison->status = 'idle';
        $garrison->mission = 'idle';
        $garrison->storedFuel = 100;
        $garrison->cargo = ['metal' => 50];
        $this->em->persist($garrison);
        $garrisonShip = new FleetShip();
        $garrisonShip->fleet = $garrison;
        $garrisonShip->slug = 'battleship';
        $garrisonShip->quantity = 1;
        $this->em->persist($garrisonShip);
        $this->em->flush();

        $fleetA = $this->attackFleet($attackerA, $originA, $target, 'a');
        $fleetB = $this->attackFleet($attackerB, $originB, $target, 'b');
        $relief = $this->player('Relief');
        $reliefOrigin = $this->join($relief);
        $externalOrbit = new Fleet();
        $externalOrbit->playerUniverse = $relief->currentPlayerUniverse;
        $externalOrbit->homePlanet = $reliefOrigin;
        $externalOrbit->destination = $target;
        $externalOrbit->destinationSystem = $target->solarSystem;
        $externalOrbit->status = 'orbiting';
        $externalOrbit->mission = 'orbit';
        $externalOrbit->travelSeconds = 60;
        $externalOrbit->reservedFuel = 100;
        $externalOrbit->orbitFuel = 10;
        $externalOrbit->orbitDurationSeconds = 3600;
        $externalOrbit->cargo = ['hydrogen' => 100];
        $externalOrbit->departureAt = $clock->now()->modify('-60 seconds');
        $externalOrbit->arrivalAt = $clock->now()->modify('+3600 seconds');
        $externalOrbit->dispatchToken = 'orbiting-test-fleet';
        $this->em->persist($externalOrbit);
        $orbitShip = new FleetShip();
        $orbitShip->fleet = $externalOrbit;
        $orbitShip->slug = 'fighter';
        $orbitShip->quantity = 1;
        $this->em->persist($orbitShip);
        $this->em->flush();
        $service = self::getContainer()->get(CombatEventService::class);
        $fleetService = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $manager = self::getContainer()->get(\App\Manager\GameManager::class);

        self::assertTrue($manager->transaction(fn (): bool => $service->joinAttack($fleetA)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);
        self::assertSame('defending', $garrison->status);
        self::assertEquals(600, $event->resolveAt->getTimestamp() - $event->startedAt->getTimestamp());

        $clock->sleep(300);
        $externalDefense = $this->defenseFleet($relief, $reliefOrigin, $target, 'join', $clock->now());
        $reliefShip = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $externalDefense, 'slug' => 'fighter']);
        $reliefShip->slug = 'battleship'; $reliefShip->quantity = 50; $this->em->flush();
        $fleetService->arrive($externalDefense->id, $externalDefense->dispatchToken);
        self::assertSame('defending', $externalDefense->status);
        self::assertNull($externalDefense->arrivalAt);
        $fleetB->arrivalAt = $clock->now();
        $this->em->flush();
        self::assertTrue($manager->transaction(fn (): bool => $service->joinAttack($fleetB)));
        self::assertSame(5, $this->em->getRepository(CombatParticipant::class)->count(['combatEvent' => $event]));
        $event->seed = 123;
        self::assertSame('defending', $externalOrbit->status);
        $participantB = $this->em->getRepository(CombatParticipant::class)->findOneBy(['combatEvent' => $event, 'fleet' => $fleetB]);
        self::assertSame(5, $participantB->arrivalRound);

        $clock->sleep(300);
        $service->resolve($event->id, $event->dispatchToken);
        $service->resolve($event->id, $event->dispatchToken);

        self::assertSame('resolved', $event->status);
        self::assertSame(1, $this->em->getRepository(CombatLog::class)->count(['combatEvent' => $event]));
        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        $attackerCompletionNotices = array_filter(
            $this->em->getRepository(Notification::class)->findBy(['recipient' => $attackerA->currentPlayerUniverse]),
            static fn (Notification $notice): bool => str_starts_with($notice->message, 'Combat terminé sur '),
        );
        $defenderCompletionNotices = array_filter(
            $this->em->getRepository(Notification::class)->findBy(['recipient' => $defender->currentPlayerUniverse]),
            static fn (Notification $notice): bool => str_starts_with($notice->message, 'Combat terminé sur '),
        );
        self::assertEquals(1, $this->em->getConnection()->fetchOne("SELECT amount FROM achievement_progress WHERE track='defense' AND player_id=?", [$relief->id]));
        self::assertSame('defender_wins', $log->outcome);
        self::assertSame(1, $this->em->getRepository(\App\Entity\PlayerBoost::class)->count(['playerUniverse' => $relief->currentPlayerUniverse, 'sourceType' => 'risk_mission']));
        self::assertCount(1, $attackerCompletionNotices);
        self::assertCount(1, $defenderCompletionNotices);
        $spectator = $this->join($this->player('Spectator'));
        $reports = self::getContainer()->get(\App\Service\Combat\CombatReportReader::class);
        self::assertCount(1, $reports->list($attackerA->currentPlayerUniverse));
        self::assertNotNull($reports->findVisible($defender->currentPlayerUniverse, $log->id));
        self::assertNull($reports->findVisible($spectator->owner, $log->id));
        self::assertContains($fleetA->status, ['returning', 'completed']);
        self::assertContains($fleetB->status, ['returning', 'completed']);
        self::assertContains($externalDefense->status, ['returning', 'completed']);
        self::assertSame(0.0, $externalDefense->orbitFuel);
        self::assertContains($externalOrbit->status, ['returning', 'completed']);
        self::assertSame(0.0, $externalOrbit->orbitFuel);
        $fuelExpenses = $this->em->getRepository(\App\Entity\FleetFuelExpense::class);
        foreach ([$externalDefense, $externalOrbit] as $legacyOrFixed) {
            $entries = $fuelExpenses->findBy(['fleetId' => $legacyOrFixed->id, 'phase' => 'combat_orbit']);
            self::assertCount(1, $entries);
            self::assertSame(10.0, $entries[0]->hydrogen, 'Le forfait Défendre et les anciennes orbites incohérentes ne changent pas.');
        }
        self::assertSame('idle', $garrison->status);
        self::assertGreaterThan(0, $garrisonShip->quantity);
        self::assertSame(0.0, $garrison->storedFuel);
        self::assertSame(['metal' => 50], $garrison->cargo);
    }
    public function testCombatRunsAndPersistsOneDeterministicRoundPerMinute(): void
    {
        $clock = $this->clock();
        $defender = $this->player('RoundDefender');
        $target = $this->join($defender);
        $attacker = $this->player('RoundAttacker');
        $origin = $this->join($attacker);
        $fleet = $this->attackFleet($attacker, $origin, $target, 'round-a');
        $attackingShip = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet]);
        $attackingShip->slug = 'probe';
        $attackingShip->quantity = 2;

        $garrison = new Fleet();
        $garrison->playerUniverse = $defender->currentPlayerUniverse;
        $garrison->homePlanet = $target;
        $garrison->status = 'idle';
        $garrison->mission = 'idle';
        $this->em->persist($garrison);
        $defendingShip = new FleetShip();
        $defendingShip->fleet = $garrison;
        $defendingShip->slug = 'probe';
        $defendingShip->quantity = 2;
        $this->em->persist($defendingShip);
        $this->em->flush();

        $service = self::getContainer()->get(CombatEventService::class);
        $manager = self::getContainer()->get(GameManager::class);
        self::assertTrue($manager->transaction(fn (): bool => $service->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);
        $firstToken = $event->dispatchToken;

        $clock->sleep(59);
        $service->resolve($event->id, $firstToken);
        self::assertSame(0, $event->currentRound);
        self::assertSame('pending', $event->status);

        $clock->sleep(1);
        $reinforcement = $this->attackFleet($attacker, $origin, $target, 'round-b');
        $reinforcement->arrivalAt = $clock->now();
        $reinforcement->departureAt = $clock->now()->modify('-60 seconds');
        $reinforcementShip = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $reinforcement]);
        $reinforcementShip->slug = 'probe';
        $reinforcementShip->quantity = 1;
        $this->em->flush();
        $service->resolve($event->id, $firstToken);
        self::assertSame(0, $event->currentRound, 'Le tick attend le traitement de l’arrivée exactement à +60 s.');
        self::assertNotSame($firstToken, $event->dispatchToken);
        $waitingToken = $event->dispatchToken;
        self::assertTrue($manager->transaction(fn (): bool => $service->joinAttack($reinforcement)));
        $reinforcementParticipant = $this->em->getRepository(CombatParticipant::class)->findOneBy(['combatEvent' => $event, 'fleet' => $reinforcement]);
        self::assertSame(1, $reinforcementParticipant->arrivalRound, 'Une arrivée exactement à +60 s rejoint le round 1.');

        $secondDeadline = $event->startedAt->modify('+120 seconds');
        $defense = $this->defenseFleet($defender, $target, $target, 'second-round', $secondDeadline);
        $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $defense])->slug = 'probe';
        $this->em->flush();
        $clock->sleep(59);
        $clockFile = tempnam(sys_get_temp_dir(), 'combat-clock-');
        $round = new \Symfony\Component\Process\Process([
            PHP_BINARY, dirname(__DIR__).'/Support/concurrent_combat_round.php',
            $clock->now()->format(DATE_ATOM), (string) $event->id, $waitingToken, $clockFile,
        ], timeout: 25);
        $db = $this->em->getConnection();
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM planet WHERE id = ? FOR UPDATE', [$target->id]);
            file_put_contents($clockFile, $clock->now()->format(DATE_ATOM));
            $round->start();
            $this->waitForLock($round, 'planet');
            $clock->sleep(2);
            file_put_contents($clockFile, $clock->now()->format(DATE_ATOM));
            $db->commit();
            self::assertSame(0, $round->wait(), $round->getErrorOutput());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $round->stop(0.5);
            unlink($clockFile);
        }
        $this->em->refresh($event);
        self::assertSame(1, $event->currentRound);
        self::assertSame('pending', $event->status);
        self::assertNotSame($firstToken, $event->dispatchToken);
        self::assertNotEmpty($event->combatSnapshot);
        self::assertSame([1], array_column($event->combatSnapshot['round_history'], 'number'), 'Le round résolu est persisté dans l’instantané du combat.');
        self::assertSame(0, $this->em->getRepository(CombatLog::class)->count(['combatEvent' => $event]));
        $secondToken = $event->dispatchToken;
        $service->resolve($event->id, $firstToken);
        self::assertSame(1, $event->currentRound, 'Un ancien jeton ne rejoue pas le round déjà persisté.');

        // Recharger depuis MariaDB pour exercer la même représentation qu’après un redémarrage du worker.
        $this->em->refresh($event);
        self::assertSame(1, $event->combatSnapshot['round_checkpoint']['completed_round']);
        $firstRound = $event->combatSnapshot['round_history'][0];
        $tick = self::getContainer()->get(CombatEventDueHandler::class);
        $tick(new CombatEventDue($event->id, $secondToken));
        self::assertSame(1, $event->currentRound);
        self::assertNotSame($secondToken, $event->dispatchToken);
        $arrived = new FleetArrived($defense->id, $defense->dispatchToken);
        $arrival = self::getContainer()->get(FleetArrivedHandler::class);
        $arrival($arrived);
        $arrival($arrived);
        $participant = $this->em->getRepository(CombatParticipant::class)->findOneBy(['combatEvent' => $event, 'fleet' => $defense]);
        self::assertNotNull($participant);
        self::assertEquals($secondDeadline, $participant->arrivalAt);
        self::assertSame(2, $participant->arrivalRound);
        $clock->sleep(1);
        $tick(new CombatEventDue($event->id, $event->dispatchToken));
        self::assertSame(2, $event->currentRound);
        self::assertSame('pending', $event->status);
        self::assertSame(2, $event->combatSnapshot['round_checkpoint']['completed_round']);
        self::assertSame([1, 2], array_column($event->combatSnapshot['round_history'], 'number'));
        $profiles = array_column($event->combatSnapshot['participants'], null, 'fleet_id');
        self::assertSame(2, $profiles[$defense->id]['arrival_round']);
        self::assertSame($firstRound, $event->combatSnapshot['round_history'][0]);
        self::assertSame(0, $this->em->getRepository(CombatLog::class)->count(['combatEvent' => $event]));

        $finalToken = $event->dispatchToken;
        $clock->sleep(480);
        $service->resolve($event->id, $finalToken);
        self::assertSame('resolved', $event->status);
        self::assertArrayNotHasKey('round_checkpoint', $event->combatSnapshot);
        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        self::assertSame(range(1, 10), array_column($log->rounds, 'number'));
        self::assertSame($firstRound, $log->rounds[0]);
        $service->resolve($event->id, $finalToken);
        self::assertSame(1, $this->em->getRepository(CombatLog::class)->count(['combatEvent' => $event]));
    }

    public function testDelayedArrivalsUseTheInclusiveLastRoundDeadline(): void
    {
        $clock = $this->clock();
        $host = $this->player('BoundaryHost');
        $target = $this->join($host);
        $attacker = $this->player('BoundaryAttacker');
        $origin = $this->join($attacker);
        $ally = $this->player('BoundaryAlly');
        $allyOrigin = $this->join($ally);
        $arrival = self::getContainer()->get(FleetArrivedHandler::class);
        $first = $this->attackFleet($attacker, $origin, $target, 'opener');
        $arrival(new FleetArrived($first->id, $first->dispatchToken));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);
        $deadline = $event->resolveAt;
        $attack = $this->attackFleet($attacker, $origin, $target, 'last-round');
        $attack->arrivalAt = $deadline;
        $defense = $this->defenseFleet($ally, $allyOrigin, $target, 'on-time', $deadline);
        $orbit = $this->defenseFleet($ally, $allyOrigin, $target, 'orbit', $deadline);
        $orbit->mission = 'orbit';
        $orbit->navigation = [];
        $requests = self::getContainer()->get(\App\Service\Fleet\OrbitRequestState::class);
        $requests->open($orbit, false);
        $requests->decide($orbit, $host->currentPlayerUniverse->id, $requests->read($orbit)['key'], true, $deadline->modify('-1 second'));
        $late = $this->defenseFleet($ally, $allyOrigin, $target, 'too-late', $deadline->modify('+1 second'));
        $this->em->flush();

        $clock->sleep(601);
        $participants = $this->em->getRepository(CombatParticipant::class);
        foreach ([$attack, $defense, $orbit] as $fleet) {
            $message = new FleetArrived($fleet->id, $fleet->dispatchToken);
            $arrival($message);
            $arrival($message);
            $rows = $participants->findBy(['combatEvent' => $event, 'fleet' => $fleet]);
            self::assertCount(1, $rows);
            self::assertEquals($deadline, $rows[0]->arrivalAt);
            self::assertSame(10, $rows[0]->arrivalRound);
        }
        $arrival(new FleetArrived($late->id, $late->dispatchToken));
        self::assertSame('returning', $late->status);
        self::assertSame(0, $participants->count(['combatEvent' => $event, 'fleet' => $late]));
    }

    public function testTenMillionShipBattlePersistsReinforcementsDefenseAndOneFinalReport(): void
    {
        $clock = $this->clock();
        $defender = $this->player('ScaleDefender');
        $target = $this->join($defender);
        $attackPlayers = [];
        $defensePlayers = [$defender];
        for ($index = 0; $index < 5; ++$index) {
            $attackPlayers[$index] = $this->player('ScaleAttack' . $index);
            $this->join($attackPlayers[$index]);
            if ($index > 0) {
                $defensePlayers[$index] = $this->player('ScaleDefense' . $index);
                $this->join($defensePlayers[$index]);
            }
        }
        // Les cinq propriétaires attaquants combattent dans le même camp, comme une guilde en renfort.
        $guild = new Guild();
        $guild->universe = $attackPlayers[0]->currentPlayerUniverse->universe;
        $guild->leader = $attackPlayers[0]->currentPlayerUniverse;
        $guild->name = 'Attaque en escadre';
        $this->em->persist($guild);
        foreach ($attackPlayers as $commander) {
            $membership = new GuildMember();
            $membership->guild = $guild;
            $membership->playerUniverse = $commander->currentPlayerUniverse;
            $this->em->persist($membership);
        }
        $this->em->flush();
        $attacks = [];
        $defenses = [];
        for ($index = 0; $index < 5; ++$index) {
            $attacker = $attackPlayers[$index];
            $attackerPlanet = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $attacker->currentPlayerUniverse]);
            $attacks[$index] = $this->attackFleet($attacker, $attackerPlanet, $target, 'scale-' . $index);
            // Le dernier attaquant arrive après le premier tick ; le dernier défenseur après le deuxième.
            $attacks[$index]->arrivalAt = $clock->now()->modify($index === 4 ? '+70 seconds' : '+0 seconds');
            $this->em->flush();
            $reinforcingDefender = $defensePlayers[$index];
            $defenderPlanet = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $reinforcingDefender->currentPlayerUniverse]);
            $defenses[$index] = $this->defenseFleet($reinforcingDefender, $defenderPlanet, $target, 'scale-' . $index, $clock->now()->modify($index === 4 ? '+130 seconds' : '+0 seconds'));
            foreach ([$attacks[$index], $defenses[$index]] as $fleet) {
                $group = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet]);
                $group->quantity = 1_000_000;
            }
            $this->em->flush();
        }
        $turret = new PlanetDefense();
        $turret->planet = $target;
        $turret->slug = 'ground_turret_anti_light';
        $turret->quantity = 500_000;
        $this->em->persist($turret);
        $this->em->flush();

        $arrival = self::getContainer()->get(FleetArrivedHandler::class);
        $tick = self::getContainer()->get(CombatEventDueHandler::class);
        for ($index = 0; $index < 4; ++$index) {
            $fleet = $defenses[$index];
            $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
            self::assertSame('defending', $fleet->status);
        }
        for ($index = 0; $index < 4; ++$index) {
            $fleet = $attacks[$index];
            $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
            self::assertSame('attacking', $fleet->status);
        }
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);
        $event->seed = 174;
        $this->em->flush();
        $first = new CombatEventDue($event->id, $event->dispatchToken);
        $clock->sleep(60);
        $tick($first);
        $this->em->refresh($event);
        self::assertSame(1, $event->currentRound);
        self::assertGreaterThan(0, $event->combatSnapshot['round_checkpoint']['payload_parts']);
        self::assertArrayNotHasKey('payload', $event->combatSnapshot['round_checkpoint']);
        self::assertArrayHasKey('groups', $event->combatSnapshot['round_history'][0]);
        $roundOne = $event->combatSnapshot['round_history'][0];

        $clock->sleep(10);
        $fleet = $attacks[4];
        $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
        self::assertSame('attacking', $fleet->status);
        $clock->sleep(50);
        $tick(new CombatEventDue($event->id, $event->dispatchToken));
        $this->em->refresh($event);
        self::assertSame(2, $event->currentRound);
        self::assertSame($roundOne, $event->combatSnapshot['round_history'][0]);

        $clock->sleep(10);
        $fleet = $defenses[4];
        $arrival(new FleetArrived($fleet->id, $fleet->dispatchToken));
        self::assertSame('defending', $fleet->status);
        $clock->sleep(470);
        $last = new CombatEventDue($event->id, $event->dispatchToken);
        $tick($last);
        $tick($first);
        $tick($last);
        $this->em->refresh($event);
        self::assertSame('resolved', $event->status);
        self::assertSame(1, $this->em->getRepository(CombatLog::class)->count(['combatEvent' => $event]));
        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertCount(10, $log->snapshot['participants']);
        self::assertCount(10, array_unique(array_column($log->snapshot['participants'], 'player_universe_id')));
        self::assertSame(500_000, $log->snapshot['defenses'][0]['quantity']);
        $roundByFleet = array_column($log->snapshot['participants'], 'arrival_round', 'fleet_id');
        self::assertSame(2, $roundByFleet[$attacks[4]->id]);
        self::assertSame(3, $roundByFleet[$defenses[4]->id]);
        $view = self::getContainer()->get(CombatReportPresenter::class)->present($log->snapshot, $log->rounds, $attackPlayers[0]->currentPlayerUniverse->id);
        self::assertSame(5_000_000, $view['totals']['own']['initial']);
        self::assertSame(5_500_000, $view['totals']['enemy']['initial']);
        self::assertGreaterThan(0, $view['totals']['own']['lost'] + $view['totals']['enemy']['lost']);
        self::assertGreaterThan(0, $view['round_details'][0]['shots_count']);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM combat_round_checkpoint_part WHERE combat_event_id = ?',
            [$event->id],
        ));
    }

    public function testWinningCombatSeesTheRiskRewardCommittedWhileItWaits(): void
    {
        $clock = $this->clock();
        $target = $this->join($this->player('QuotaDefender'));
        $attacker = $this->player('QuotaAttacker');
        $origin = $this->join($attacker);
        $fleet = $this->attackFleet($attacker, $origin, $target, 'quota');
        $combat = self::getContainer()->get(CombatEventService::class);
        self::assertTrue(self::getContainer()->get(GameManager::class)->transaction(fn () => $combat->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        $token = $event->dispatchToken;
        $clock->sleep(60);
        $other = $this->attackFleet($attacker, $origin, $target, 'other');
        $other->status = 'returning';
        $this->em->flush();

        $member = $attacker->currentPlayerUniverse;
        $db = $this->em->getConnection();
        $round = new \Symfony\Component\Process\Process([
            PHP_BINARY, dirname(__DIR__).'/Support/concurrent_combat_round.php',
            $clock->now()->format(DATE_ATOM), (string) $event->id, $token,
        ], timeout: 25);
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM player_universe WHERE id = ? FOR UPDATE', [$member->id]);
            $round->start();
            $this->waitForLock($round, 'player_universe');
            $db->fetchOne('SELECT id FROM planet WHERE id = ? FOR UPDATE NOWAIT', [$target->id]);
            self::assertTrue(self::getContainer()->get(\App\Service\Boost\BoostGrantService::class)->awardRiskMission($member, $other));
            $db->commit();
            self::assertSame(0, $round->wait(), $round->getErrorOutput());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $round->stop(0.5);
        }

        self::getContainer()->get(CombatEventDueHandler::class)(new CombatEventDue($event->id, $token));
        $reports = $this->em->getRepository(CombatLog::class)->findBy(['combatEvent' => $event]);
        self::assertCount(1, $reports);
        self::assertSame('attacker_wins', $reports[0]->outcome);
        $boosts = $this->em->getRepository(PlayerBoost::class)->findBy(['playerUniverse' => $member, 'sourceType' => 'risk_mission']);
        self::assertCount(1, $boosts);
        self::assertSame('risk-fleet-'.$other->id, $boosts[0]->sourceKey);
    }

    public function testCombatClosesAsSoonAsTheDefenderCampIsEmptyAndRejectsLateAttackers(): void
    {
        $clock = $this->clock();
        $defender = $this->player('EarlyDefender');
        $target = $this->join($defender);
        $attacker = $this->player('EarlyAttacker');
        $origin = $this->join($attacker);
        $fleet = $this->attackFleet($attacker, $origin, $target, 'early-a');
        $service = self::getContainer()->get(CombatEventService::class);
        $manager = self::getContainer()->get(GameManager::class);
        self::assertTrue($manager->transaction(fn (): bool => $service->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);

        $clock->sleep(60);
        $service->resolve($event->id, $event->dispatchToken);
        self::assertSame('resolved', $event->status);
        self::assertSame(1, $event->currentRound);
        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        self::assertSame('attacker_wins', $log->outcome);

        $clock->sleep(60);
        $lateFleet = $this->attackFleet($attacker, $origin, $target, 'early-late');
        $lateFleet->arrivalAt = $clock->now();
        $this->em->flush();
        self::assertFalse($manager->transaction(fn (): bool => $service->joinAttack($lateFleet)));
        $clock->sleep(600);
        $veryLateFleet = $this->attackFleet($attacker, $origin, $target, 'early-very-late');
        $veryLateFleet->arrivalAt = $clock->now();
        $this->em->flush();
        self::assertFalse($manager->transaction(fn (): bool => $service->joinAttack($veryLateFleet)), 'Une flotte partie avant la clôture reste exclue même après la fenêtre initiale.');
        self::assertSame(1, $this->em->getRepository(CombatEvent::class)->count(['planet' => $target]));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testCombatSnapshotsApplyEachMembershipTechnologyWithoutChangingPlanetDefenses(bool $timedEffects): void
    {
        $clock = $this->clock();
        $defender = $this->player('TechDefender');
        $target = $this->join($defender);
        $attacker = $this->player('TechAttacker');
        $origin = $this->join($attacker);

        foreach ([[$defender->currentPlayerUniverse, 1], [$attacker->currentPlayerUniverse, 2]] as [$membership, $level]) {
            $technology = new PlayerTechnology();
            $technology->playerUniverse = $membership;
            $technology->slug = 'weapon_calibration';
            $technology->level = $level;
            $this->em->persist($technology);
        }

        $armor = new PlayerTechnology();
        $armor->playerUniverse = $defender->currentPlayerUniverse;
        $armor->slug = 'structural_armor';
        $armor->level = 5;
        $this->em->persist($armor);
        $fortress = new PlanetBuilding();
        $fortress->planet = $target;
        $fortress->slug = 'fortress';
        $fortress->level = 3;
        $this->em->persist($fortress);

        $garrison = new Fleet();
        $garrison->playerUniverse = $defender->currentPlayerUniverse;
        $garrison->homePlanet = $target;
        $garrison->status = 'idle';
        $garrison->mission = 'idle';
        $this->em->persist($garrison);
        $garrisonShip = new FleetShip();
        $garrisonShip->fleet = $garrison;
        $garrisonShip->slug = 'fighter';
        $garrisonShip->quantity = 1;
        $this->em->persist($garrisonShip);

        $turret = new PlanetDefense();
        $turret->planet = $target;
        $turret->slug = 'ground_turret_anti_light';
        $turret->quantity = 1;
        $this->em->persist($turret);
        $heavyTurret = new PlanetDefense();
        $heavyTurret->planet = $target;
        $heavyTurret->slug = 'ground_turret_anti_heavy';
        $heavyTurret->quantity = 1;
        $this->em->persist($heavyTurret);
        $this->em->flush();

        if ($timedEffects) {
            $this->activateTimedCombatFixture($attacker, TimedBoostEffects::PVP_ATTACK, $clock);
            $this->activateTimedCombatFixture($defender, TimedBoostEffects::PVP_DEFENSE, $clock);
            $clock->sleep(TimedBoostEffects::ACTIVE_SECONDS - 1);
        }

        $fleet = $this->attackFleet($attacker, $origin, $target, 'tech-combat');
        if ($timedEffects) {
            $fleet->arrivalAt = $clock->now();
            $this->em->flush();
        }
        $combat = self::getContainer()->get(CombatEventService::class);
        $manager = self::getContainer()->get(GameManager::class);
        self::assertTrue($manager->transaction(fn (): bool => $combat->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);
        $event->seed = 77;
        $clock->sleep(600);
        $combat->resolve($event->id, $event->dispatchToken);

        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        $snapshots = [];
        foreach ($log->snapshot['participants'] as $participant) {
            $snapshots[$participant['fleet_id']] = $participant;
        }
        self::assertEqualsWithDelta(55.132, $snapshots[$fleet->id]['units'][0]['precision'], 0.000001);
        self::assertSame(['weapon_calibration' => ['basic' => 2]], $snapshots[$fleet->id]['technology_levels']);
        $defenderSnapshot = array_values(array_filter($snapshots, static fn (array $participant): bool => $participant['player_universe_id'] === $defender->currentPlayerUniverse->id))[0];
        self::assertEqualsWithDelta(55.066, $defenderSnapshot['units'][0]['precision'], 0.000001);
        self::assertEquals(['weapon_calibration' => ['basic' => 1], 'structural_armor' => ['basic' => 5]], $defenderSnapshot['technology_levels']);
        self::assertSame(78, $log->snapshot['defenses'][0]['precision']);
        $factory = self::getContainer()->get(\App\Service\Combat\CombatUnitFactory::class);
        foreach ([$snapshots[$fleet->id], $defenderSnapshot] as $snapshot) {
            foreach ($snapshot['units'] as $profile) {
                $unmodified = $factory->ships($origin->solarSystem->galaxy->universe,
                    [$profile['slug'] => [$profile['tier'] => $profile['quantity']]], $snapshot['technology_levels'])[0];
                self::assertEqualsWithDelta($unmodified['base_attack'] * ($timedEffects ? 1.1 : 1.0), $profile['base_attack'], 1e-8);
            }
        }
        $profiles = array_column($log->snapshot['defenses'], null, 'id');
        self::assertCount(2, $profiles);
        foreach ([$turret, $heavyTurret] as $defense) {
            $expected = $factory->defense($target->solarSystem->galaxy->universe, $defense->slug, $defense->tier, $defenderSnapshot['technology_levels'], ['basic' => 3]);
            self::assertEqualsWithDelta($expected['hp'], $profiles[$defense->id]['hp'], 1e-8);
            self::assertEqualsWithDelta($expected['base_attack'] * ($timedEffects ? 1.1 : 1.0), $profiles[$defense->id]['base_attack'], 1e-8);
        }
    }

    private function activateTimedCombatFixture(Player $player, string $effect, MockClock $clock): void
    {
        $item = new PlayerBoost();
        $item->playerUniverse = $player->currentPlayerUniverse;
        $item->sourceType = 'daily_reward';
        $item->sourceKey = 'fixture-'.$effect;
        $item->kind = TimedBoostEffects::KIND;
        $item->payload = ['effect' => $effect];
        $item->earnedAt = $clock->now();
        $this->em->persist($item);
        $this->em->flush();
        self::getContainer()->get(TimedBoostUseService::class)->activate($item->playerUniverse, $item->id, str_repeat('d', 32));
    }

    private function prepareRaid(Planet $origin, Planet $target): void
    {
        $pilot = $origin->owner;
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $origin, 'status' => 'idle']) ?? new Fleet();
        $fleet->playerUniverse = $pilot;
        $fleet->homePlanet = $origin;
        $this->em->persist($fleet);
        $ship = $fleet->id ? $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'fighter']) : null;
        $ship ??= new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'fighter';
        $ship->quantity = 8;
        $this->em->persist($ship);
        $known = ['playerUniverse' => $pilot, 'solarSystem' => $target->solarSystem];
        if (!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy($known)) {
            $discovery = new \App\Entity\PlayerDiscovery();
            $discovery->playerUniverse = $pilot;
            $discovery->solarSystem = $target->solarSystem;
            $this->em->persist($discovery);
        }
        $this->em->flush();
    }

    public function testPlayerQuotaFollowsDefenderAcrossColoniesAndReleasesAtRecallOrImpactPlusOneDay(): void
    {
        $clock = $this->clock();
        $origin = $this->join($this->player('RaidPilot'));
        $target = $this->join($this->player('RaidTarget'));
        // Les deux pilotes peuvent occuper les deux seules positions non PNJ du système.
        // Préparer une autre colonie du défenseur sur une position sans propriétaire.
        $second = $this->em->getRepository(Planet::class)->findOneBy(
            ['solarSystem' => $target->solarSystem, 'owner' => null],
            ['npcPlanet' => 'ASC', 'position' => 'ASC']
        );
        self::assertNotNull($second);
        $second->npcPlanet = false;
        $second->owner = $target->owner;
        $this->prepareRaid($origin, $target);
        $this->prepareRaid($target, $origin);
        $flights = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $flights->send($target->owner, $target, 'attack', $origin->id, ['fighter' => 1], 1, [], str_repeat('a', 32));
        $pilot = $origin->owner;
        for ($i = 1; $i <= 3; ++$i) {
            $destination = $i === 3 ? $second : $target;
            $quote = $flights->preview($pilot, $origin, 'attack', $destination->id, ['fighter' => 1], 1);
            self::assertSame(['personal' => 4 - $i, 'guild' => null], $quote['attack_quota']);
            $key = str_repeat((string) $i, 32);
            $flights->send($pilot, $origin, 'attack', $destination->id, ['fighter' => 1], 1, [], $key);
            self::assertFalse($flights->send($pilot, $origin, 'attack', $destination->id, ['fighter' => 1], 1, [], $key));
        }
        try {
            $flights->quote($pilot, $origin, 'attack', $target->id, ['fighter' => 1], 1);
            self::fail('Même une riposte reste soumise au quota personnel.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Quota par commandant', $error->getMessage());
        }

        $clock->sleep(1);
        $recall = self::getContainer()->get(\App\Service\Fleet\FleetRecallService::class);
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['destination' => $second, 'mission' => 'attack']);
        $oldToken = $fleet->dispatchToken;
        $review = $recall->preview($pilot, $fleet);
        self::assertTrue($recall->recall($pilot, $fleet->id, null, $review['version'], str_repeat('e', 32)));
        $flights->arrive($fleet->id, $oldToken);
        $slots = fn () => $flights->quote($pilot, $origin, 'attack', $target->id, ['fighter' => 1], 1)['attack_quota']['personal'];
        self::assertSame(1, $slots());
        $attacks = $this->em->getRepository(Fleet::class)->findBy(['destination' => $target, 'mission' => 'attack']);
        self::assertCount(2, $attacks);
        $clock->modify($attacks[0]->arrivalAt->format(DATE_ATOM));
        foreach ($attacks as $incoming) {
            $token = $incoming->dispatchToken;
            $flights->arrive($incoming->id, $token);
            $flights->arrive($incoming->id, $token);
        }
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM attack_commitment WHERE impact_at IS NOT NULL'));
        $clock->sleep(86399);
        self::assertSame(1, $slots());
        $clock->sleep(1);
        self::assertSame(3, $slots());
    }

    public function testTwoPilotsCompeteForTheSixthGuildSlot(): void
    {
        $clock = $this->clock();
        $target = $this->join($this->player('GuildRaidTarget'));
        $homes = [];
        foreach (['FirstPilot', 'SecondPilot', 'ThirdPilot'] as $name) {
            $home = $this->join($this->player($name));
            $this->prepareRaid($home, $target);
            $homes[] = $home;
        }
        $this->prepareRaid($target, $homes[0]);
        $diplomacy = self::getContainer()->get(\App\Service\Player\DiplomacyService::class);
        $diplomacy->create($homes[0]->owner, 'Raiders', 'RAID');
        $guild = $this->em->getRepository(Guild::class)->findOneBy(['leader' => $homes[0]->owner]);
        foreach (array_slice($homes, 1) as $home) {
            $member = new GuildMember();
            $member->guild = $guild;
            $member->playerUniverse = $home->owner;
            $this->em->persist($member);
        }
        $this->em->flush();
        $flights = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        foreach ([$homes[0], $homes[0], $homes[0], $homes[1], $homes[1]] as $i => $home) {
            $flights->send($home->owner, $home, 'attack', $target->id, ['fighter' => 1], 1, [], str_repeat((string) $i, 32));
        }
        $db = $this->em->getConnection();
        $db->beginTransaction();
        $processes = [];
        try {
            $db->fetchOne('SELECT id FROM universe WHERE id = ? FOR UPDATE', [$target->owner->universe->id]);
            foreach (array_slice($homes, 1) as $index => $home) {
                $process = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__).'/Support/concurrent_pvp_departure.php',
                    $clock->now()->format(DATE_ATOM), (string) $home->id, (string) $target->id, str_repeat((string) (7 + $index), 32)]);
                $process->start();
                $processes[] = $process;
                $this->waitForLock($process, 'universe');
            }
        } finally {
            $db->commit();
        }
        $codes = [];
        foreach ($processes as $process) {
            $codes[] = $process->wait();
            self::assertContains(end($codes), [0, 10], $process->getErrorOutput());
        }
        sort($codes);
        self::assertSame([0, 10], $codes);
        self::assertSame(6, (int) $db->fetchOne('SELECT COUNT(*) FROM attack_commitment WHERE guild_id = ?', [$guild->id]));
        $diplomacy->leave($homes[1]->owner);
        self::assertSame(6, (int) $db->fetchOne('SELECT COUNT(*) FROM attack_commitment WHERE guild_id = ?', [$guild->id]));
    }

    public function testBeginnerProtectionExpiresAndBlocksFiveToOneScoreAdvantage(): void
    {
        $clock = $this->clock();
        $defender = $this->player('ProtectedDefender');
        $target = $this->join($defender);
        $attacker = $this->player('ProtectedAttacker');
        $origin = $this->join($attacker);
        $defender->currentPlayerUniverse->joinedAt = $clock->now()->modify('-1 day');
        $this->em->flush();
        $combat = self::getContainer()->get(CombatEventService::class);

        self::assertFalse($combat->canAttack($attacker->currentPlayerUniverse, $target));
        $defender->currentPlayerUniverse->joinedAt = $clock->now()->modify('-8 days');
        self::assertTrue($combat->canAttack($attacker->currentPlayerUniverse, $target));

        $fleet = new Fleet();
        $fleet->playerUniverse = $attacker->currentPlayerUniverse;
        $fleet->homePlanet = $origin;
        $this->em->persist($fleet);
        $ship = new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'capital';
        $ship->quantity = 1;
        $this->em->persist($ship);
        $this->em->flush();

        self::assertFalse($combat->canAttack($attacker->currentPlayerUniverse, $target));
    }

    public function testLiveAttackUsesWeightedScoreAtTheFiveToOneBoundary(): void
    {
        $clock = $this->clock();
        $attacker = $this->player('WeightedAttacker');
        $origin = $this->join($attacker);
        $defender = $this->player('WeightedDefender');
        $target = $this->join($defender);
        $defender->currentPlayerUniverse->joinedAt = $clock->now()->modify('-7 days');
        foreach ([[$attacker, $origin, 5], [$defender, $target, 1]] as [$player, $planet, $quantity]) {
            // Isoler les valeurs exactes du panier militaire du kit initial de la colonie.
            $membership = $player->currentPlayerUniverse;
            foreach ($this->em->getRepository(\App\Entity\PlanetBuilding::class)->findBy(['planet' => $planet]) as $starterBuilding) {
                $this->em->remove($starterBuilding);
            }
            foreach ($this->em->getRepository(\App\Entity\PlayerTechnology::class)->findBy(['playerUniverse' => $membership]) as $starterTechnology) {
                $this->em->remove($starterTechnology);
            }
            foreach ($this->em->getRepository(Fleet::class)->findBy(['playerUniverse' => $membership]) as $starterFleet) {
                foreach ($this->em->getRepository(FleetShip::class)->findBy(['fleet' => $starterFleet]) as $starterShip) {
                    $this->em->remove($starterShip);
                }
            }
            $fleet = new Fleet();
            $fleet->playerUniverse = $player->currentPlayerUniverse;
            $fleet->homePlanet = $planet;
            $this->em->persist($fleet);
            $ship = new FleetShip();
            $ship->fleet = $fleet;
            $ship->slug = 'fighter';
            $ship->quantity = $quantity;
            $this->em->persist($ship);
            if ($quantity === 5) {
                $attackerShip = $ship;
            }
        }
        $this->em->flush();

        $scores = self::getContainer()->get(\App\Service\Player\LeaderboardService::class);
        $rows = array_column(array_map(static fn (array $row): array => [
            'id' => $row['membership']->id,
            'points' => $row['total_points'],
        ], $scores->forUniverse($attacker->currentPlayerUniverse)), 'points', 'id');
        self::assertSame(150, $rows[$attacker->currentPlayerUniverse->id]);
        self::assertSame(30, $rows[$defender->currentPlayerUniverse->id]);

        $combat = self::getContainer()->get(CombatEventService::class);
        self::assertTrue($combat->canAttack($attacker->currentPlayerUniverse, $target));
        ++$attackerShip->quantity;
        $this->em->flush();
        self::assertFalse($combat->canAttack($attacker->currentPlayerUniverse, $target));
    }

    public function testInactiveProtectionsAreSuspendedAndAVisitRestoresTheOriginalDeadline(): void
    {
        $clock = $this->clock();
        $this->enableForgottenEmpires($clock);
        $defender = $this->player('InactiveDefender');
        $target = $this->join($defender);
        $attacker = $this->player('InactiveAttacker');
        $this->join($attacker);
        $membership = $defender->currentPlayerUniverse;
        $membership->joinedAt = $clock->now()->modify('-40 days');
        $membership->lastActivityAt = $clock->now()->modify('-14 days +1 second');
        $deadline = $clock->now()->modify('+1 day');
        $membership->recoveryProtectedUntil = $deadline;
        $this->em->flush();
        $combat = self::getContainer()->get(CombatEventService::class);
        $protection = self::getContainer()->get(\App\Service\Player\PlayerProtection::class);
        self::assertFalse($combat->canAttack($attacker->currentPlayerUniverse, $target));
        $clock->sleep(1);
        self::assertTrue($combat->canAttack($attacker->currentPlayerUniverse, $target));
        self::assertFalse($protection->status($membership, 0)['active']);
        $rows = self::getContainer()->get(\App\Service\Player\LeaderboardService::class)->forUniverse($membership);
        $row = array_values(array_filter($rows, static fn (array $row): bool => $row['membership']->id === $membership->id))[0];
        self::assertFalse($row['protection']['active']);
        self::getContainer()->get(\App\Service\Player\EmpireActivityService::class)->recordVisit($membership);
        self::assertFalse($combat->canAttack($attacker->currentPlayerUniverse, $target));
        self::assertTrue($protection->status($membership, 0)['active']);
        self::assertEquals($deadline, $membership->recoveryProtectedUntil);
        $clock->sleep(86400);
        self::assertTrue($combat->canAttack($attacker->currentPlayerUniverse, $target));
    }

    public function testInactiveTargetAllowsFleetAboveScoreLimitUntilNextVisit(): void
    {
        $clock = $this->clock();
        $this->enableForgottenEmpires($clock);
        $defender = $this->player('InactiveScoreDefender');
        $target = $this->join($defender);
        $attacker = $this->player('InactiveScoreAttacker');
        $origin = $this->join($attacker);
        $membership = $defender->currentPlayerUniverse;
        $membership->joinedAt = $clock->now()->modify('-40 days');
        $membership->lastActivityAt = $clock->now();
        $this->em->flush();
        $combat = self::getContainer()->get(CombatEventService::class);
        self::assertTrue($combat->canAttack($attacker->currentPlayerUniverse, $target));
        self::assertFalse($combat->canAttack($membership, $target));
        self::assertFalse($combat->canConquer($attacker->currentPlayerUniverse, $target));
        $sender = $attacker->currentPlayerUniverse;
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse' => $sender, 'homePlanet' => $origin, 'status' => 'idle']) ?? new Fleet();
        $fleet->playerUniverse = $sender;
        $fleet->homePlanet = $origin;
        $this->em->persist($fleet);
        $ship = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet->id, 'slug' => 'fighter']) ?? new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'fighter';
        $ship->quantity = 1000;
        $this->em->persist($ship);
        if (!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender, 'solarSystem' => $target->solarSystem])) {
            $discovery = new \App\Entity\PlayerDiscovery();
            $discovery->playerUniverse = $sender;
            $discovery->solarSystem = $target->solarSystem;
            $this->em->persist($discovery);
        }
        $this->em->flush();
        self::assertFalse($combat->canAttack($sender, $target));

        $membership->lastActivityAt = $clock->now()->modify('-14 days');
        $this->em->flush();
        $fleets = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $fleets->send($sender, $origin, 'attack', $target->id, ['fighter' => 1], 1, [], str_repeat('a', 32));
        $attack = $this->em->getRepository(Fleet::class)->findOneBy([
            'playerUniverse' => $sender, 'destination' => $target, 'mission' => 'attack', 'status' => 'traveling',
        ]);
        self::assertNotNull($attack);
        self::assertFalse($combat->canConquer($sender, $target));
        self::getContainer()->get(\App\Service\Player\EmpireActivityService::class)->recordVisit($membership);
        self::assertFalse($combat->canAttack($sender, $target));

        $membership->manualInactiveAt = $clock->now();
        self::assertTrue($combat->canAttack($sender, $target));
        $contract = new \App\Entity\AllianceContract();
        $contract->playerA = $membership;
        $contract->playerB = $attacker->currentPlayerUniverse;
        $contract->proposer = $membership;
        $contract->status = 'accepted';
        $this->em->persist($contract);
        $this->em->flush();
        self::assertFalse($combat->canAttack($attacker->currentPlayerUniverse, $target));
    }

    public function testPlayerAttackEndsRecoveryAndAllowsOnlyTheRecipientToCounterattackForOneDay(): void
    {
        $clock = $this->clock();
        $attacker = $this->player('CounterOrigin');
        $origin = $this->join($attacker);
        $defender = $this->player('CounterTarget');
        $target = $this->join($defender);
        $sender = $attacker->currentPlayerUniverse;
        $recipient = $defender->currentPlayerUniverse;
        $sender->recoveryProtectedUntil = $clock->now()->modify('+24 hours');
        foreach ([[$sender, $origin, 'fighter', 1], [$recipient, $target, 'capital', 25]] as [$member, $planet, $slug, $quantity]) {
            $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['playerUniverse' => $member, 'homePlanet' => $planet, 'status' => 'idle']) ?? new Fleet();
            $fleet->playerUniverse = $member;
            $fleet->homePlanet = $planet;
            $this->em->persist($fleet);
            $ship = $fleet->id ? $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => $slug]) : null;
            $ship ??= new FleetShip();
            $ship->fleet = $fleet;
            $ship->slug = $slug;
            $ship->quantity = $quantity;
            $this->em->persist($ship);
        }
        if (!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender, 'solarSystem' => $target->solarSystem])) {
            $discovery = new \App\Entity\PlayerDiscovery();
            $discovery->playerUniverse = $sender;
            $discovery->solarSystem = $target->solarSystem;
            $this->em->persist($discovery);
        }
        $this->em->flush();
        $combat = self::getContainer()->get(CombatEventService::class);
        $fleets = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $fleets->quote($sender, $origin, 'attack', $target->id, ['fighter' => 1], 1);
        self::assertNotNull($sender->recoveryProtectedUntil);
        $fleets->send($sender, $origin, 'attack', $target->id, ['fighter' => 1], 1, [], str_repeat('9', 32));
        self::assertNull($sender->recoveryProtectedUntil);
        self::assertTrue($combat->canAttack($recipient, $origin));
        $clock->sleep(86399);
        self::assertTrue($combat->canAttack($recipient, $origin));
        $clock->sleep(1);
        self::assertFalse($combat->canAttack($recipient, $origin));
    }

    public function testHeavyLossesDoNotGrantANewProtectionWhileInactive(): void
    {
        [$membership, $log] = $this->resolveHeavyLosses(true);
        self::assertNull($membership->recoveryProtectedUntil);
        self::assertNull($membership->lastRecoveryProtectionAt);
        self::assertNotContains($membership->id, $log->snapshot['recovery_protection']);
    }

    public function testDefeatedColonyOwnerReceivesOneDayOfProtection(): void
    {
        $clock = $this->clock();
        $defender = $this->player('LossOwner');
        $target = $this->join($defender);
        $attacker = $this->player('LossVisitor');
        $origin = $this->join($attacker);
        $fleet = $this->attackFleet($attacker, $origin, $target, 'winning');
        $combat = self::getContainer()->get(CombatEventService::class);
        $manager = self::getContainer()->get(GameManager::class);
        self::assertTrue($manager->transaction(fn () => $combat->joinAttack($fleet)));
        $reinforcement = $this->defenseFleet($defender, $target, $target, 'defeated', $clock->now());
        self::assertTrue($manager->transaction(fn () => $combat->arriveDefender($reinforcement)));
        $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet])->quantity = 100;
        $this->em->flush();
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        $clock->sleep(600);
        $token = $event->dispatchToken;
        $combat->resolve($event->id, $token);
        $combat->resolve($event->id, $token);
        self::assertEquals($clock->now()->modify('+24 hours'), $defender->currentPlayerUniverse->recoveryProtectedUntil);
        self::assertNull($attacker->currentPlayerUniverse->recoveryProtectedUntil);
    }

    public function testDefeatedAttackerNeverReceivesRecoveryProtection(): void
    {
        [$membership, $log] = $this->resolveHeavyLosses(false);
        self::assertNull($membership->recoveryProtectedUntil);
        self::assertNull($membership->lastRecoveryProtectionAt);
        self::assertNotContains($membership->id, $log->snapshot['recovery_protection']);
    }

    private function resolveHeavyLosses(bool $inactive): array
    {
        $clock = $this->clock();
        $this->enableForgottenEmpires($clock);
        $defender = $this->player('HeavyLossDefender');
        $target = $this->join($defender);
        $attacker = $this->player('HeavyLossAttacker');
        $origin = $this->join($attacker);
        $membership = $attacker->currentPlayerUniverse;
        $membership->joinedAt = $clock->now()->modify('-40 days');
        $membership->lastActivityAt = $inactive ? $clock->now()->modify('-20 days') : $clock->now();
        $turret = new PlanetDefense();
        $turret->planet = $target;
        $turret->slug = 'ground_turret_anti_light';
        $turret->quantity = 100;
        $this->em->persist($turret);
        $fleet = $this->attackFleet($attacker, $origin, $target, 'heavy-loss');
        $combat = self::getContainer()->get(CombatEventService::class);
        self::assertTrue(self::getContainer()->get(GameManager::class)->transaction(fn (): bool => $combat->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event);
        $clock->sleep(600);
        $combat->resolve($event->id, $event->dispatchToken);
        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        self::assertSame(1, $log->snapshot['losses'][$fleet->id . ':fighter'] ?? 0);
        return [$membership, $log];
    }

    private function enableForgottenEmpires(MockClock $clock): void
    {
        self::getContainer()->set(\App\Service\Player\PlayerProtection::class, new \App\Service\Player\PlayerProtection(
            self::getContainer()->get(\App\Service\Catalog\GameCatalog::class), $clock,
            self::getContainer()->get(\App\Service\Player\EmpireActivityService::class), self::getContainer()->get(\App\Service\Player\VacationCalendar::class), true,
        ));
    }

    public function testDefenseWithoutCombatReturnsAfterItsStationingWindow(): void
    {
        $clock = $this->clock();
        $owner = $this->player('Owner');
        $target = $this->join($owner);
        $visitor = $this->player('Visitor');
        $origin = $this->join($visitor);
        if (!$this->em->getRepository(\App\Entity\PlayerDiscovery::class)->findOneBy(['playerUniverse' => $visitor->currentPlayerUniverse, 'solarSystem' => $target->solarSystem])) {
            $discovery = new \App\Entity\PlayerDiscovery();
            $discovery->playerUniverse = $visitor->currentPlayerUniverse;
            $discovery->solarSystem = $target->solarSystem;
            $this->em->persist($discovery);
        }
        $idle = new Fleet();
        $idle->playerUniverse = $visitor->currentPlayerUniverse;
        $idle->homePlanet = $origin;
        $this->em->persist($idle);
        $stock = new FleetShip();
        $stock->fleet = $idle;
        $stock->slug = 'fighter';
        $stock->quantity = 1;
        $this->em->persist($stock);
        $fuelShip = new FleetShip();
        $fuelShip->fleet = $idle;
        $fuelShip->slug = 'transport';
        $fuelShip->quantity = 1;
        $this->em->persist($fuelShip);
        $this->em->flush();
        $service = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $quote = $service->quote($visitor->currentPlayerUniverse, $origin, 'defend', $target->id, ['fighter' => 1, 'transport' => 1], 0.5);
        self::assertEqualsWithDelta(0.015, $quote['orbit_fuel'], 0.000001);
        $fleet = $this->defenseFleet($visitor, $origin, $target, 'idle', $clock->now());
        $service->arrive($fleet->id, $fleet->dispatchToken);
        self::assertSame('defending', $fleet->status);
        self::assertSame(600, $fleet->arrivalAt->getTimestamp() - $clock->now()->getTimestamp());
        self::assertEqualsWithDelta(55.0, $fleet->cargo['hydrogen'], 0.001);
        $clock->sleep(600);
        $service->arrive($fleet->id, $fleet->dispatchToken);
        self::assertSame('returning', $fleet->status);
        self::assertSame(0.0, $fleet->orbitFuel);
        self::assertEqualsWithDelta(45.0, $fleet->reservedFuel, 0.001);
    }

    public function testLegacyOrbitNeedsGuildHostApprovalThenConsumesStationingFuel(): void
    {
        $clock = $this->clock();
        $host = $this->player('OrbitHost');
        $this->join($host);
        $sender = $this->player('OrbitSender');
        $origin = $this->join($sender);
        $target = $this->em->getRepository(Planet::class)->findOneBy(['solarSystem' => $origin->solarSystem, 'owner' => null]);
        self::assertNotNull($target);
        $target->owner = $host->currentPlayerUniverse;
        // Cette préparation représente une colonie de joueur, jamais une planète PNJ.
        $target->npcPlanet = false;

        $guild = new \App\Entity\Guild();
        $guild->universe = $host->currentPlayerUniverse->universe;
        $guild->leader = $host->currentPlayerUniverse;
        $guild->name = 'Orbit guild';
        $this->em->persist($guild);
        foreach ([$host->currentPlayerUniverse, $sender->currentPlayerUniverse] as $membership) {
            $member = new \App\Entity\GuildMember();
            $member->guild = $guild;
            $member->playerUniverse = $membership;
            $this->em->persist($member);
        }

        $idle = new Fleet();
        $idle->playerUniverse = $sender->currentPlayerUniverse;
        $idle->homePlanet = $origin;
        $this->em->persist($idle);
        $stock = new FleetShip();
        $stock->fleet = $idle;
        $stock->slug = 'fighter';
        $stock->quantity = 1;
        $this->em->persist($stock);
        $this->em->flush();

        $fleetService = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $quote = $fleetService->quote($sender->currentPlayerUniverse, $origin, 'orbit', $target->id, ['fighter' => 1], 0.5, [], 24);
        self::assertEqualsWithDelta(0.72, $quote['orbit_fuel'], 0.000001);
        $combat = self::getContainer()->get(CombatEventService::class);
        self::assertFalse($combat->orbitAutoAccepted($sender->currentPlayerUniverse, $target));

        $fleet = new Fleet();
        $fleet->playerUniverse = $sender->currentPlayerUniverse;
        $fleet->homePlanet = $origin;
        $fleet->destination = $target;
        $fleet->destinationSystem = $target->solarSystem;
        $fleet->status = 'traveling';
        $fleet->mission = 'orbit';
        $fleet->travelSeconds = 60;
        $fleet->reservedFuel = 100;
        $fleet->orbitFuel = 10;
        $fleet->orbitDurationSeconds = 86400;
        $fleet->cargo = ['hydrogen' => 100];
        $fleet->arrivalAt = $clock->now();
        $fleet->dispatchToken = 'orbit-arrival';
        $this->em->persist($fleet);
        $outbound = new FleetShip();
        $outbound->fleet = $fleet;
        $outbound->slug = 'fighter';
        $outbound->quantity = 1;
        $this->em->persist($outbound);
        $this->em->flush();

        $fleetService->arrive($fleet->id, $fleet->dispatchToken);
        self::assertSame('orbit_pending', $fleet->status);
        self::assertNull($fleet->arrivalAt);
        $fleetService->decideOrbit($host->currentPlayerUniverse, $fleet->id, true);
        self::assertSame('orbiting', $fleet->status);
        self::assertSame(86400, $fleet->arrivalAt->getTimestamp() - $clock->now()->getTimestamp());
        $orbitToken = $fleet->dispatchToken;
        $clock->sleep(86400);
        $fleetService->arrive($fleet->id, $orbitToken);
        self::assertSame('returning', $fleet->status);
        self::assertSame(0.0, $fleet->orbitFuel);
        self::assertEqualsWithDelta(45.0, $fleet->reservedFuel, 0.001);
        self::assertEqualsWithDelta(45.0, $fleet->cargo['hydrogen'], 0.001);

        $contract = new \App\Entity\AllianceContract();
        $contract->playerA = min($host->currentPlayerUniverse->id, $sender->currentPlayerUniverse->id) === $host->currentPlayerUniverse->id ? $host->currentPlayerUniverse : $sender->currentPlayerUniverse;
        $contract->playerB = $contract->playerA->id === $host->currentPlayerUniverse->id ? $sender->currentPlayerUniverse : $host->currentPlayerUniverse;
        $contract->proposer = $contract->playerA;
        $contract->status = 'accepted';
        $this->em->persist($contract);
        $this->em->flush();
        self::assertTrue($combat->orbitAutoAccepted($sender->currentPlayerUniverse, $target));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, 10.0, 30.0])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 0.0, 40.0])]
    public function testOrdinaryOrbitInterruptedByBattleOnlyPaysTimeActuallySpent(
        bool $directCombat, float $expectedSpent, float $expectedUnused,
    ): void {
        $clock = $this->clock();
        $start = $clock->now();
        $host = $this->player('OrbitalHost');
        $target = $this->join($host);
        $guest = $this->player('OrbitalGuest');
        $origin = $this->join($guest);
        $attacker = $this->player('OrbitalRaider');
        $attackOrigin = $this->join($attacker);

        $guild = new Guild();
        $guild->universe = $host->currentPlayerUniverse->universe;
        $guild->leader = $host->currentPlayerUniverse;
        $guild->name = 'Orbite de recette';
        $this->em->persist($guild);
        foreach ([$host->currentPlayerUniverse, $guest->currentPlayerUniverse] as $membership) {
            $member = new GuildMember();
            $member->guild = $guild;
            $member->playerUniverse = $membership;
            $this->em->persist($member);
        }
        // Un combat fixé sur plusieurs rounds vérifie aussi la conservation de la preuve entre deux messages.
        $guild->universe->gameSettings['catalog_overrides']['ships']['fighter'] = ['hp' => 1000, 'base_attack' => 1];

        $orbiter = $this->attackFleet($guest, $origin, $target, 'interrupted-orbit');
        $orbiter->mission = 'orbit';
        $orbiter->orbitDurationSeconds = 3600;
        $orbiter->orbitFuel = 40;
        $orbiter->reservedFuel = 80;
        $orbiter->cargo = ['hydrogen' => 80];
        $orbiter->navigation = [Fleet::PLANETARY_FUEL_REFUND => true];
        $orbiter->departureAt = $directCombat ? $start->modify('+30 seconds') : $start->modify('-60 seconds');
        $orbiter->arrivalAt = $orbiter->departureAt->modify('+60 seconds');

        $raid = $this->attackFleet($attacker, $attackOrigin, $target, 'orbital-cutoff');
        $raid->arrivalAt = $directCombat ? $start : $start->modify('+900 seconds');
        $raid->departureAt = $raid->arrivalAt->modify('-60 seconds');
        $this->em->flush();

        $arrivals = self::getContainer()->get(FleetArrivedHandler::class);
        $fleetService = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        if ($directCombat) {
            $arrivals(new FleetArrived($raid->id, $raid->dispatchToken));
            $clock->sleep(90);
        }
        $arrivals(new FleetArrived($orbiter->id, $orbiter->dispatchToken));
        self::assertSame('orbit_pending', $orbiter->status);
        $fleetService->decideOrbit($host->currentPlayerUniverse, $orbiter->id, true);
        $interruptedToken = $orbiter->dispatchToken;
        if (!$directCombat) {
            self::assertSame('orbiting', $orbiter->status);
            self::assertEquals($start, $orbiter->departureAt);
            // Le relais remet ce mouvement une minute après l’arrivée de la flotte attaquante.
            $clock->sleep(960);
            $arrivals(new FleetArrived($raid->id, $raid->dispatchToken));
        }
        self::assertSame('defending', $orbiter->status);
        self::assertNull($orbiter->arrivalAt);

        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        self::assertNotNull($event);
        $event->seed = 42;
        $this->em->flush();
        $worker = self::getContainer()->get(CombatEventDueHandler::class);
        $firstMessage = new CombatEventDue($event->id, $event->dispatchToken);
        $worker($firstMessage);
        $worker($firstMessage);
        self::assertSame('pending', $event->status);
        self::assertGreaterThan(0, $event->currentRound);
        self::assertSame(40.0, $orbiter->orbitFuel);

        $clock->sleep($event->resolveAt->getTimestamp() - $clock->now()->getTimestamp());
        $lastMessage = new CombatEventDue($event->id, $event->dispatchToken);
        $worker($lastMessage);
        $worker($lastMessage);
        $arrivals(new FleetArrived($orbiter->id, $interruptedToken));

        self::assertSame('resolved', $event->status);
        self::assertSame('returning', $orbiter->status);
        self::assertSame(0.0, $orbiter->orbitFuel);
        self::assertSame(20.0, $orbiter->reservedFuel, 'La réserve de retour n’est pas recalculée.');
        self::assertEqualsWithDelta(60 - $expectedSpent, $orbiter->cargo['hydrogen'], 1e-9);
        self::assertEqualsWithDelta($expectedUnused, $orbiter->navigation['unused_fuel_at_dock'], 1e-9);
        self::assertSame(0.0, $orbiter->freight()['hydrogen'], 'Le reliquat de carburant ne devient pas du fret.');
        $expenses = $this->em->getRepository(\App\Entity\FleetFuelExpense::class)->findBy(['fleetId' => $orbiter->id, 'phase' => 'combat_orbit']);
        self::assertCount($expectedSpent > 0 ? 1 : 0, $expenses);
        if ($expenses !== []) {
            self::assertEqualsWithDelta($expectedSpent, $expenses[0]->hydrogen, 1e-9);
        }

        $clock->sleep(max(0, $orbiter->arrivalAt->getTimestamp() - $clock->now()->getTimestamp()));
        $resources = self::getContainer()->get(\App\Service\Colony\ResourceService::class);
        $resources->materialize($origin);
        $hydrogen = $this->em->getRepository(\App\Entity\PlanetResource::class)->findOneBy([
            'planet' => $origin, 'resourceType' => 'hydrogen',
        ]);
        self::assertNotNull($hydrogen);
        $hydrogen->currentStock = 250.0;
        $this->em->flush();
        $beforeLanding = $hydrogen->currentStock;
        $returnMessage = new FleetArrived($orbiter->id, $orbiter->dispatchToken);
        $arrivals($returnMessage);
        $arrivals($returnMessage);
        self::assertSame('completed', $orbiter->status);
        self::assertEqualsWithDelta($beforeLanding + $expectedUnused, $hydrogen->currentStock, 1e-6);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testWinningAttackLootProtectsStorageFloorAndSplitsBySurvivingCargoSpace(bool $timedShield): void
    {
        $clock = $this->clock();
        $clock->sleep(19 * 86400);
        self::getContainer()->get(\App\Service\Boost\BoostEventService::class)->tick();
        $defender = $this->player('LootDefender');
        $target = $this->join($defender);
        $development = new PlanetBuilding();
        $development->planet = $target;
        $development->slug = 'lab';
        $development->level = 10;
        $this->em->persist($development);
        $attacker = $this->player('LootAttacker');
        $origin = $this->join($attacker);

        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $target]) as $resource) {
            $resource->currentStock = 25000;
            $resource->lastUpdatedAt = $clock->now();
        }
        $this->em->flush();

        $first = $this->attackFleet($attacker, $origin, $target, 'loot-a');
        $first->reservedFuel = 10;
        $first->cargo = ['hydrogen' => 10];
        $firstCargo = new FleetShip();
        $firstCargo->fleet = $first;
        $firstCargo->slug = 'transport';
        $firstCargo->quantity = 1;
        $this->em->persist($firstCargo);

        $second = $this->attackFleet($attacker, $origin, $target, 'loot-b');
        foreach ([$first, $second] as $fleet) { $fleet->departureAt = $clock->now()->modify('-60 seconds'); $fleet->arrivalAt = $clock->now(); }
        $second->reservedFuel = 10;
        $second->cargo = ['hydrogen' => 10];
        $secondCargo = new FleetShip();
        $secondCargo->fleet = $second;
        $secondCargo->slug = 'transport';
        $secondCargo->quantity = 2;
        $this->em->persist($secondCargo);
        $this->em->flush();

        if ($timedShield) {
            $this->activateTimedCombatFixture($defender, TimedBoostEffects::LOOT_SHIELD, $clock);
        }
        $protectedRatio = $timedShield ? 0.2 : 0.1;
        $combat = self::getContainer()->get(CombatEventService::class);
        $manager = self::getContainer()->get(\App\Manager\GameManager::class);
        self::assertTrue($manager->transaction(fn (): bool => $combat->joinAttack($first)));
        self::assertTrue($manager->transaction(fn (): bool => $combat->joinAttack($second)));
        $defendingFleet = $this->defenseFleet($defender, $target, $target, 'damage-event', $clock->now());
        $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $defendingFleet, 'slug' => 'fighter'])->slug = 'probe';
        self::assertTrue($manager->transaction(fn (): bool => $combat->arriveDefender($defendingFleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        self::assertNotNull($event);
        $clock->sleep(600);
        $projected = self::getContainer()->get(\App\Service\Colony\ResourceService::class)->snapshot($target);
        $expectedLoot = 0;
        foreach ($projected as $resource) {
            $expectedLoot += max(0, (int) floor($resource['stock'] - $resource['capacity'] * $protectedRatio));
        }
        $combat->resolve($event->id, $event->dispatchToken);

        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        self::assertSame('attacker_wins', $log->outcome);
        $unread = self::getContainer()->get(\App\Repository\ReportNoticeRepository::class);
        self::assertSame(1, $unread->count($attacker->currentPlayerUniverse), 'Deux flottes, un seul rapport à lire.');
        self::assertSame(1, $unread->count($defender->currentPlayerUniverse));
        self::assertSame(1, $this->em->getRepository(\App\Entity\PlayerBoost::class)->count(['playerUniverse' => $attacker->currentPlayerUniverse, 'sourceType' => 'risk_mission']));
        $combatEvent = $this->em->getRepository(\App\Entity\BoostEvent::class)->findOneBy(['universe' => $attacker->currentPlayerUniverse->universe, 'templateKey' => 'combat', 'status' => 'active']);
        self::assertGreaterThan(0, $this->em->getRepository(\App\Entity\BoostEventContribution::class)->findOneBy(['event' => $combatEvent, 'playerUniverse' => $attacker->currentPlayerUniverse])->value);
        self::assertSame($defender->currentPlayerUniverse->id, $log->snapshot['loot']['source_player_universe_id']);
        self::assertSame($protectedRatio, $log->snapshot['loot']['protected_storage_ratio']);
        self::assertSame(1.0, $log->snapshot['loot']['ratio']);
        $firstLoot = $log->snapshot['loot']['fleets'][$first->id] ?? [];
        $secondLoot = $log->snapshot['loot']['fleets'][$second->id] ?? [];
        self::assertNotEmpty($firstLoot);
        self::assertNotEmpty($secondLoot);
        self::assertGreaterThan(array_sum($firstLoot), array_sum($secondLoot));
        self::assertSame($expectedLoot, array_sum($log->snapshot['loot']['total']));
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $target]) as $resource) {
            self::assertGreaterThanOrEqual(1000, $resource->currentStock);
        }

        $resourceService = self::getContainer()->get(\App\Service\Colony\ResourceService::class);
        $homeStorage = $resourceService->snapshot($origin);
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $origin]) as $resource) {
            $resource->currentStock = $homeStorage[$resource->resourceType]['capacity'];
            $resource->lastUpdatedAt = $clock->now();
        }
        $this->em->flush();
        $clock->sleep(60);
        $fleetService = self::getContainer()->get(\App\Service\Fleet\FleetService::class);
        $fleetService->arrive($first->id, $first->dispatchToken);
        $fleetService->arrive($second->id, $second->dispatchToken);
        self::assertSame('completed', $first->status);
        self::assertSame('completed', $second->status);
        foreach ($resourceService->snapshot($origin) as $resource) {
            self::assertLessThanOrEqual($resource['capacity'], $resource['stock']);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false, 40, 0])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false, 40, 375])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, true, 140, 349])]
    public function testRaidLootUsesOnlySurvivingRankedBaysAndRetainsOnboardFuel(
        bool $hasCargoBay, bool $loseCarrier, int $returnFuel, int $expectedLoot,
    ): void {
        $clock = $this->clock();
        $defender = $this->player('RaidDepot');
        $target = $this->join($defender);
        // Écarter le ratio de classement de cette recette de capacité (les recherches sont volontairement maximales).
        $defender->currentPlayerUniverse->manualInactiveAt = $clock->now()->modify('-1 day');
        $attacker = $this->player('RaidSurvivants');
        $origin = $this->join($attacker);
        $universe = $attacker->currentPlayerUniverse->universe;
        $universe->gameSettings['catalog_overrides'] = [
            'ships' => [
                'fighter' => ['hp' => 1000, 'base_attack' => 120, 'shots_min' => 1, 'shots_max' => 1,
                    'cargo_capacity' => $hasCargoBay ? 200 : 0, 'fuel_capacity' => 60],
                'transport' => ['hp' => 1, 'shield' => 0, 'evasion' => 0, 'signature' => 100000],
            ],
            'defenses' => [
                'ground_turret_anti_light' => ['hp' => 400, 'shield' => 0, 'base_attack' => 40, 'precision' => 300],
            ],
            'technologies' => [
                'cryogenic_reserves' => ['effect' => ['max_bonus' => .25]],
            ],
        ];

        $lab = new PlanetBuilding();
        $lab->planet = $target;
        $lab->slug = 'lab';
        $lab->level = 10;
        $this->em->persist($lab);
        foreach (['modular_cargo_bays', 'cryogenic_reserves'] as $slug) {
            foreach (['basic', 'intermediate', 'superior'] as $tier) {
                $technology = new PlayerTechnology();
                $technology->playerUniverse = $attacker->currentPlayerUniverse;
                $technology->slug = $slug;
                $technology->tier = $tier;
                $technology->level = 25;
                $this->em->persist($technology);
            }
        }
        foreach ($this->em->getRepository(PlanetResource::class)->findBy(['planet' => $target]) as $resource) {
            $resource->currentStock = 25000;
            $resource->lastUpdatedAt = $clock->now();
        }

        $fleet = $this->attackFleet($attacker, $origin, $target, 'loot-reservoirs');
        $fighter = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'fighter']);
        $fighter->tier = 'superior';
        $fleet->reservedFuel = $returnFuel * 2;
        $fleet->cargo = ['hydrogen' => $fleet->reservedFuel];
        if ($hasCargoBay) {
            // Le manifeste d’une flotte peut déjà porter du fret et un reliquat d’orbite distinct.
            $fleet->cargo = ['hydrogen' => $fleet->reservedFuel + 9 + 3, 'metal' => 7];
            $fleet->navigation = ['unused_fuel_at_dock' => 3];
        }
        if ($loseCarrier) {
            $carrier = new FleetShip();
            $carrier->fleet = $fleet;
            $carrier->slug = 'transport';
            $carrier->quantity = 1;
            $this->em->persist($carrier);
            $turret = new PlanetDefense();
            $turret->planet = $target;
            $turret->slug = 'ground_turret_anti_light';
            $turret->quantity = 1;
            $this->em->persist($turret);
        } else {
            // Une présence réelle donne lieu à un combat, y compris face à une sonde désarmée.
            $defending = new Fleet();
            $defending->playerUniverse = $defender->currentPlayerUniverse;
            $defending->homePlanet = $target;
            $this->em->persist($defending);
            $probe = new FleetShip();
            $probe->fleet = $defending;
            $probe->slug = 'probe';
            $probe->quantity = 1;
            $this->em->persist($probe);
        }
        $this->em->flush();

        self::assertTrue(self::getContainer()->get(CombatEventService::class)->canAttack($attacker->currentPlayerUniverse, $target));
        $arrivals = self::getContainer()->get(FleetArrivedHandler::class);
        $arrivals(new FleetArrived($fleet->id, $fleet->dispatchToken));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        self::assertNotNull($event);
        $event->seed = 42;
        $this->em->flush();

        $clock->sleep(600);
        self::getContainer()->get(CombatEventDueHandler::class)(new CombatEventDue($event->id, $event->dispatchToken));

        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        self::assertSame('attacker_wins', $log->outcome);
        self::assertSame(1, $fighter->quantity);
        if ($loseCarrier) {
            self::assertSame(1, $log->snapshot['losses'][$fleet->id.':transport'] ?? 0);
            self::assertSame(0, $carrier->quantity);
        }

        // Soute supérieure 313 × 1,25 = 391,25 ; réservoir 94 × 1,25 = 117,5.
        // Le fret de 16 et l’excès éventuel de 25,5 passent dans la seule soute restante.
        $loot = $log->snapshot['loot']['fleets'][$fleet->id] ?? [];
        self::assertSame($expectedLoot, array_sum($loot));
        self::assertSame($expectedLoot, array_sum($log->snapshot['loot']['total']));
        self::assertSame(0.1, $log->snapshot['loot']['protected_storage_ratio']);
        self::assertSame((float) $returnFuel, $fleet->reservedFuel);
        self::assertSame('returning', $fleet->status);
        self::assertEqualsWithDelta(($hasCargoBay ? 9 : 0) + ($loot['hydrogen'] ?? 0), $fleet->freight()['hydrogen'], 1e-9);
        self::assertEqualsWithDelta(($hasCargoBay ? 7 : 0) + ($loot['metal'] ?? 0), $fleet->freight()['metal'] ?? 0, 1e-9);
    }

    public function testWinningPveConquestKeepsProgressAndConsumesColonyShip(): void
    {
        $clock = $this->clock();
        $attacker = $this->player('ConquestAttacker');
        $origin = $this->join($attacker);
        $colonial_expansion = new PlayerTechnology();
        $colonial_expansion->playerUniverse = $attacker->currentPlayerUniverse;
        $colonial_expansion->slug = 'colonial_expansion';
        $colonial_expansion->level = 1;
        $this->em->persist($colonial_expansion);
        $this->em->flush();
        $universe = $attacker->currentPlayerUniverse->universe;
        $target = null;
        foreach ($this->em->getRepository(Planet::class)->findBy(['owner' => null]) as $candidate) {
            if ($candidate->solarSystem->galaxy->universe->id === $universe->id && $candidate->npcPlanet) { $target = $candidate; break; }
        }
        self::assertNotNull($target);
        $target->conquestLevel = 1;
        self::getContainer()->get(\App\Service\Colony\ResourceService::class)->initialize($target);
        $building = new PlanetBuilding();
        $building->planet = $target; $building->slug = 'shipyard'; $building->level = 2;
        $this->em->persist($building);
        $this->em->flush();
        $resourceRows = $this->em->getRepository(PlanetResource::class)->findBy(['planet' => $target]);
        $resourceIds = array_map(static fn (PlanetResource $resource): int => $resource->id, $resourceRows);
        $resourceStocks = array_map(static fn (PlanetResource $resource): float => $resource->currentStock, $resourceRows);

        $combat = self::getContainer()->get(CombatEventService::class);
        self::assertTrue($combat->canConquer($attacker->currentPlayerUniverse, $target));
        $fleet = $this->attackFleet($attacker, $origin, $target, 'pve-conquest');
        $fleet->mission = 'conquer';
        $fighter = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => 'fighter']);
        $fighter->quantity = 12;
        $capital = new FleetShip(); $capital->fleet = $fleet; $capital->slug = 'battleship'; $capital->quantity = 1; $this->em->persist($capital);
        $colonyShip = new FleetShip(); $colonyShip->fleet = $fleet; $colonyShip->slug = 'colony_ship'; $colonyShip->quantity = 1; $this->em->persist($colonyShip);
        $this->em->flush();

        $manager = self::getContainer()->get(\App\Manager\GameManager::class);
        self::assertTrue($manager->transaction(fn (): bool => $combat->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target]);
        self::assertNotNull($event);
        $event->seed = 123;
        $clock->sleep(600);
        $combat->resolve($event->id, $event->dispatchToken);

        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertNotNull($log);
        self::assertSame('attacker_wins', $log->outcome);
        self::assertSame('captured', $log->snapshot['capture']['status']);
        self::assertSame(1, $this->em->getRepository(\App\Entity\PlayerBoost::class)->count(['playerUniverse' => $attacker->currentPlayerUniverse, 'sourceType' => 'risk_mission']));
        self::assertSame($attacker->currentPlayerUniverse->id, $target->owner->id);
        self::assertSame(1, $log->snapshot['losses'][$fleet->id . ':colony_ship']);
        self::assertSame(0, $colonyShip->quantity);
        self::assertSame(2, $building->level);
        $afterResources = $this->em->getRepository(PlanetResource::class)->findBy(['planet' => $target]);
        self::assertSame($resourceIds, array_map(static fn (PlanetResource $resource): int => $resource->id, $afterResources));
        self::assertSame($resourceStocks, array_map(static fn (PlanetResource $resource): float => $resource->currentStock, $afterResources));
        self::assertSame([], $this->em->getRepository(PlanetNpcShip::class)->findBy(['planet' => $target]));
        self::assertSame([], $this->em->getRepository(PlanetDefense::class)->findBy(['planet' => $target]));
    }

    public function testFailedPveConquestKeepsNpcLossesForTheNextAttack(): void
    {
        $clock = $this->clock();
        $attacker = $this->player('NpcLossAttacker');
        $origin = $this->join($attacker);
        $universe = $attacker->currentPlayerUniverse->universe;
        $target = null;
        foreach ($this->em->getRepository(Planet::class)->findBy(['owner' => null]) as $candidate) {
            if ($candidate->solarSystem->galaxy->universe->id === $universe->id && $candidate->npcPlanet) { $target = $candidate; break; }
        }
        self::assertNotNull($target);
        $target->conquestLevel = 1;
        $combat = self::getContainer()->get(CombatEventService::class);
        $manager = self::getContainer()->get(\App\Manager\GameManager::class);

        foreach (['fighter', 'probe'] as $slug) {
            $unit = new PlanetNpcShip();
            $unit->planet = $target;
            $unit->slug = $slug;
            $unit->quantity = 1;
            $this->em->persist($unit);
        }
        $superior = new PlanetNpcShip();
        $superior->planet = $target;
        $superior->slug = 'fighter';
        $superior->tier = 'superior';
        $superior->quantity = 2;
        $this->em->persist($superior);
        $fleet = $this->attackFleet($attacker, $origin, $target, 'npc-loss-a');
        $fleet->mission = 'conquer';
        $battleship = new FleetShip(); $battleship->fleet = $fleet; $battleship->slug = 'battleship'; $battleship->quantity = 8; $this->em->persist($battleship);
        $this->em->flush();
        self::assertTrue($manager->transaction(fn (): bool => $combat->joinAttack($fleet)));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($event); $event->seed = 321; $clock->sleep(600);
        $combat->resolve($event->id, $event->dispatchToken);
        $log = $this->em->getRepository(CombatLog::class)->findOneBy(['combatEvent' => $event]);
        self::assertSame(2, $log->snapshot['losses']['npc:'.$target->id.':fighter:superior']);
        self::assertSame(0, $superior->quantity);
        $fighterGarrison = $this->em->getRepository(PlanetNpcShip::class)->findOneBy(['planet' => $target, 'slug' => 'fighter', 'tier' => 'basic']);
        $probeGarrison = $this->em->getRepository(PlanetNpcShip::class)->findOneBy(['planet' => $target, 'slug' => 'probe']);
        self::assertNotNull($fighterGarrison);
        self::assertNotNull($probeGarrison);
        self::assertSame(0, $fighterGarrison->quantity);
        self::assertNull($target->owner);

        $secondFleet = $this->attackFleet($attacker, $origin, $target, 'npc-loss-b');
        $secondFleet->departureAt = $clock->now();
        $secondFleet->mission = 'conquer';
        $this->em->flush();
        self::assertTrue($manager->transaction(fn (): bool => $combat->joinAttack($secondFleet)));
        $nextEvent = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $target, 'status' => 'pending']);
        self::assertNotNull($nextEvent);
        $clock->sleep(600);
        $combat->resolve($nextEvent->id, $nextEvent->dispatchToken);
        self::assertSame(0, $fighterGarrison->quantity);
        self::assertTrue($target->npcGarrisonInitialized);
    }

}
