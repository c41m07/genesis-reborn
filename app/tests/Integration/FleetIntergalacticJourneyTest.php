<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{CombatEvent, CombatLog, CombatParticipant, Fleet, FleetShip, Galaxy, Notification, Planet, PlanetBuilding, Player, PlayerDiscovery, PlayerTechnology, PlayerUniverse, QueueItem, SolarSystem, Universe};
use App\Message\{CombatEventDue, FleetArrived};
use App\MessageHandler\{CombatEventDueHandler, FleetArrivedHandler};
use App\Service\Colony\ResourceService;
use App\Service\Fleet\{AttackDetection, FleetService, IntergalacticDeparturePolicy};
use App\Service\Player\RegistrationService;
use App\Service\Queue\QueueService;
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class FleetIntergalacticJourneyTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private MockClock $clock;
    private Universe $universe;
    private PlayerUniverse $member;
    private Planet $origin;
    private Planet $target;
    private ?string $oldFlag;

    protected function setUp(): void
    {
        $key = 'INTERGALACTIC_DEPARTURES_ENABLED';
        $this->oldFlag = $_SERVER[$key] ?? null;
        $_SERVER[$key] = in_array($this->name(), ['testDefaultGateHidesResearchAndRefusesDeparture', 'testRealResearchCardUnlocksTravelOnlyAtCompletionAndStopsAtFive'], true) ? '0' : '1';
        $this->client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        // Conserver l’horloge du scénario aussi lors des requêtes HTTP suivantes.
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base non isolée.');
        }
        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        self::getContainer()->get(UniverseImporter::class)->import();
        $this->clock = new MockClock('2026-12-04T12:00:00Z');
        self::getContainer()->set('clock', $this->clock);
        $this->universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $registration = new RegistrationData();
        $registration->username = 'TransitFixture';
        $registration->email = 'transit-fixture@example.test';
        $registration->plainPassword = bin2hex(random_bytes(16)).'Aa1!';
        $player = self::getContainer()->get(RegistrationService::class)->register($registration);
        self::getContainer()->get(UniverseService::class)->select($player, $this->universe->id);
        $this->member = $player->currentPlayerUniverse;
        $this->origin = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $this->member]);
        $this->target = $this->makeColonyInB($this->universe);
        $this->target->acquireBy($this->member, $this->clock->now());
        self::getContainer()->get(ResourceService::class)->initialize($this->target);
        $discovery = new PlayerDiscovery();
        $discovery->playerUniverse = $this->member;
        $discovery->solarSystem = $this->target->solarSystem;
        $this->em->persist($discovery);
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $this->origin, 'status' => 'idle']);
        if (!$fleet instanceof Fleet) {
            $fleet = new Fleet();
            $fleet->playerUniverse = $this->member;
            $fleet->homePlanet = $this->origin;
            $this->em->persist($fleet);
        }
        $ship = new FleetShip();
        $ship->fleet = $fleet;
        $ship->slug = 'transport';
        $ship->quantity = 3;
        $this->em->persist($ship);
        $this->em->flush();
        $this->em->getConnection()->update('planet_resource', ['current_stock' => 100], [
            'planet_id' => $this->target->id, 'resource_type' => 'metal',
        ]);
        $this->configureCorridor(revision: 1, open: true);
        $this->client->loginUser($player);
    }

    protected function tearDown(): void
    {
        if (isset($this->oldFlag)) {
            $_SERVER['INTERGALACTIC_DEPARTURES_ENABLED'] = $this->oldFlag;
        } else {
            unset($_SERVER['INTERGALACTIC_DEPARTURES_ENABLED']);
        }
        parent::tearDown();
    }

    public function testDefaultGateHidesResearchAndRefusesDeparture(): void
    {
        $research = '/planetes/'.$this->origin->id.'?section=technologies&showLockedItems=1';
        $this->client->request('GET', $research);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-slug="intergalactic_navigation"]');

        $input = $this->input();
        $before = $this->counts();
        $this->client->request('POST', '/flottes/estimer', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('La navigation intergalactique est désactivée dans cet univers.', $this->json()['error']);
        self::assertSame($before, $this->counts());
    }

    public function testMissingResearchAndForeignUniverseCannotProduceAQuoteOrDebit(): void
    {
        $input = $this->input();
        $db = $this->em->getConnection();
        $before = $this->counts();
        $this->client->request('POST', '/flottes/estimer', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Navigation intergalactique', $this->json()['error']);
        $this->client->request('POST', '/flottes/envoyer', $input);
        self::assertResponseRedirects();
        self::assertSame($before, $this->counts());

        $turboId = (int) $db->fetchOne("SELECT id FROM universe WHERE slug = 'turbo-1'");
        $foreignSystem = (int) $db->fetchOne('SELECT s.id FROM solar_system s JOIN galaxy g ON g.id=s.galaxy_id WHERE g.universe_id=? LIMIT 1', [$turboId]);
        self::assertGreaterThan(0, $foreignSystem);
        $this->client->request('POST', '/flottes/estimer', array_replace($input, [
            'mission' => 'explore', 'destination_mode' => 'unexplored', 'unexplored_destination' => $foreignSystem, 'ships' => ['probe' => 1], 'cargo' => [],
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertStringNotContainsString('Navigation intergalactique', $this->json()['error']);
        self::assertSame($before, $this->counts());
    }

    public function testReviewedTransportSurvivesClosureAndRepeatedArrivalMessages(): void
    {
        $this->unlock();
        $input = $this->input();
        $input['ships']['transport']['basic'] = 1;
        $before = $this->stock($this->target->id, 'metal');
        $quote = $this->preview($input);
        self::assertGreaterThan(0, $quote['seconds']);
        self::assertGreaterThan(0, $quote['total_fuel']);
        $flight = $this->launch($input, $quote);
        self::assertSame(2, $flight->navigation['version']);
        self::assertSame($quote['seconds'], $flight->travelSeconds);
        self::assertEqualsWithDelta($quote['total_fuel'], $flight->reservedFuel, 1e-8);
        self::assertSame($this->origin->solarSystem->coordX, $this->target->solarSystem->coordX);
        self::assertSame($this->origin->position, $this->target->position);

        $tech = $this->em->getRepository(PlayerTechnology::class)->findOneBy(['slug' => IntergalacticDeparturePolicy::TECHNOLOGY]);
        $tech->level = 5;
        $this->em->flush();
        $faster = $this->preview($input);
        $flight = $this->flight();
        self::assertLessThan($quote['seconds'], $faster['seconds']);
        self::assertSame($quote['total_fuel'], $faster['total_fuel']);
        $this->configureCorridor(revision: 2, open: false);
        $outbound = $flight->dispatchToken;
        $this->arrive($flight);
        self::assertSame('returning', $flight->status);
        $crossings = array_values(array_filter($flight->navigation['return_legs'], static fn (array $leg): bool => $leg['kind'] === 'crossing'));
        self::assertCount(1, $crossings);
        self::assertEqualsWithDelta($quote['seconds'], array_sum(array_column($flight->navigation['return_legs'], 'seconds')), 1e-6);
        self::assertNotSame($outbound, $flight->dispatchToken);
        $stock = $this->stock($this->target->id, 'metal');
        self::assertGreaterThanOrEqual($before + 30.0, $stock);
        $snapshot = $this->em->getConnection()->fetchOne('SELECT snapshot FROM transport_report WHERE fleet_id = ?', [$flight->id]);
        $report = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals(30, $report['delivered']['metal']);
        self::getContainer()->get(FleetService::class)->arrive($flight->id, $outbound);
        self::assertSame($stock, $this->stock($this->target->id, 'metal'));
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0.0, $flight->reservedFuel);
    }

    public function testEveryPairOfGalaxiesHasDirectCentralGates(): void
    {
        $this->unlock();
        $third = $this->makeColonyInB($this->universe);
        $third->solarSystem->galaxy->name = 'C';
        $third->acquireBy($this->member, $this->clock->now());
        $discovery = new PlayerDiscovery();
        $discovery->playerUniverse = $this->member;
        $discovery->solarSystem = $third->solarSystem;
        $this->em->persist($discovery);
        $this->em->flush();
        $rules = self::getContainer()->get(IntergalacticDeparturePolicy::class);
        foreach ([$this->origin, $this->target] as $port) {
            $route = $rules->corridor($this->member, $port, $third, 'transport', false);
            self::assertSame($route, $rules->corridor($this->member, $third, $port, 'transport', false));
            self::assertSame(2_000, $route['distance']);
            foreach ([$port->solarSystem->galaxy->id, $third->solarSystem->galaxy->id] as $id) {
                self::assertContains([-$id, $id, 0, 0, null], [$route['near'], $route['far']]);
            }
        }
        $input = array_replace($this->input(), ['owned_destination' => $third->id]);
        $flight = $this->launch($input, $this->preview($input));
        $crossings = array_values(array_filter($flight->navigation['legs'], static fn (array $leg): bool => $leg['kind'] === 'crossing'));
        self::assertCount(1, $crossings);
        self::assertSame(-$this->origin->solarSystem->galaxy->id, $crossings[0]['from'][0]);
        self::assertSame(-$third->solarSystem->galaxy->id, $crossings[0]['to'][0]);
    }

    public function testChangedCorridorRequiresFreshReview(): void
    {
        $this->unlock(keepClock: false);
        $input = $this->input();
        $first = $this->preview($input);
        $before = $this->counts();
        $this->configureCorridor(revision: 2, open: true);
        $this->client->request('POST', '/flottes/envoyer', $input + ['departure_quote' => $first['departure_quote']]);
        self::assertResponseStatusCodeSame(303);
        self::assertStringContainsString('/flottes/devis/', $this->client->getResponse()->headers->get('Location'));
        self::assertSame($before, $this->counts());
        $review = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submit($review->selectButton('Confirmer le départ')->form());
        self::assertResponseRedirects('/flottes');
        $flight = $this->flight();
        self::assertSame(2, $flight->navigation['corridor']['revision']);
    }

    public function testRecallUsesFrozenRouteAfterClosure(): void
    {
        $this->unlock();
        $input = $this->input();
        $flight = $this->launch($input, $this->preview($input));
        $this->configureCorridor(revision: 2, open: false);
        $outbound = $flight->dispatchToken;
        $travel = $flight->travelSeconds;
        $this->clock->sleep(intdiv($travel, 2));
        $page = $this->client->request('GET', '/flottes/'.$flight->id.'/rappel');
        self::assertResponseIsSuccessful();
        $this->client->submit($page->selectButton('Confirmer le rappel')->form());
        self::assertResponseRedirects();
        $flight = $this->flight('returning');
        self::assertNotSame($outbound, $flight->dispatchToken);
        self::assertLessThan($travel, $flight->travelSeconds);
        self::assertNotEmpty($flight->navigation['return_legs']);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM transport_report WHERE status = 'delivered'"));
    }

    public function testRecallCanChooseEitherGalaxyAfterLosingOriginDuringCrossing(): void
    {
        $this->unlock();
        $alternateA = $this->alternatePort($this->origin);
        $input = $this->input();
        $flight = $this->launch($input, $this->preview($input));
        $original = $flight->dispatchToken;
        $id = $flight->id;
        $this->advanceIntoCrossing($flight, 0.75);
        $this->configureCorridor(revision: 2, open: false);
        $this->em->getConnection()->update('planet', ['owner_id' => null], ['id' => $this->origin->id]);

        $url = '/flottes/'.$id.'/rappel';
        $page = $this->client->request('GET', $url, ['return_planet' => $alternateA->id]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->selectButton('Confirmer le rappel'));
        // Ce deuxième port peut changer de mains entre le devis et le POST.
        $this->em->getConnection()->update('planet', ['owner_id' => null], ['id' => $alternateA->id]);
        $this->client->submit($page->selectButton('Confirmer le rappel')->form());
        self::assertResponseRedirects();
        self::assertSame($original, $this->em->getConnection()->fetchOne('SELECT dispatch_token FROM fleet WHERE id = ?', [$id]));
        $page = $this->client->request('GET', $url, ['return_planet' => $this->target->id]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->selectButton('Confirmer le rappel'));
        $form = $page->selectButton('Confirmer le rappel')->form();
        $this->client->submit($form);
        self::assertResponseRedirects();
        $flight = $this->flight('returning');
        self::assertSame($this->target->id, $flight->returnPlanet->id);
        self::assertSame($this->target->solarSystem->id, $flight->navigation['return_target'][0]);
        $leg = $flight->navigation['return_legs'][0];
        self::assertSame('crossing', $leg['kind']);
        self::assertSame($this->origin->solarSystem->galaxy->id, $leg['from'][1]);
        self::assertSame($this->target->solarSystem->galaxy->id, $leg['to'][1]);
        self::assertGreaterThan(0.7, $leg['start_fraction']);
        self::assertEqualsWithDelta(5.0, $flight->freight()['hydrogen'], 1e-8);
        $recall = $flight->dispatchToken;
        self::assertNotSame($original, $recall);

        $this->client->submit($form);
        self::assertResponseRedirects();
        $flight = $this->flight('returning');
        self::assertSame($recall, $flight->dispatchToken);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM transport_report WHERE status = 'delivered'"));
        foreach ([$original, $recall] as $token) {
            self::getContainer()->get(FleetService::class)->arrive($id, $token);
        }
        self::assertSame('completed', $flight->status);
    }

    public function testLostOriginAtArrivalChoosesTheNearestOwnedPortAndDoesNotDeliverTwice(): void
    {
        $this->unlock();
        $this->alternatePort($this->origin);
        $input = $this->input();
        $flight = $this->launch($input, $this->preview($input));
        $original = $flight->dispatchToken;
        $this->configureCorridor(revision: 2, open: false);
        $this->em->getConnection()->update('planet', ['owner_id' => null], ['id' => $this->origin->id]);
        $this->arrive($flight);
        self::assertSame('returning', $flight->status);
        self::assertSame($this->target->id, $flight->returnPlanet->id);
        self::assertEqualsWithDelta(5.0, $flight->freight()['hydrogen'], 1e-8);
        $token = $flight->dispatchToken;
        self::getContainer()->get(FleetService::class)->arrive($flight->id, $original);
        self::assertSame($token, $flight->dispatchToken);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM transport_report WHERE status = 'delivered'"));
    }

    public function testASecondLostPortReusesUnusedTravelReserveButNotFreight(): void
    {
        $this->unlock();
        $alternate = $this->alternatePort($this->target);
        $input = $this->input();
        $flight = $this->launch($input, $this->preview($input));
        $this->advanceIntoCrossing($flight, 0.60);
        $this->configureCorridor(revision: 2, open: false);
        $db = $this->em->getConnection();
        $db->update('planet', ['owner_id' => null], ['id' => $this->origin->id]);
        $page = $this->client->request('GET', '/flottes/'.$flight->id.'/rappel', ['return_planet' => $this->target->id]);
        self::assertResponseIsSuccessful();
        $this->client->submit($page->selectButton('Confirmer le rappel')->form());
        self::assertResponseRedirects();
        $flight = $this->flight('returning');
        $token = $flight->dispatchToken;
        self::assertGreaterThan(0, $flight->navigation['unused_fuel_at_dock']);
        $db->update('planet', ['owner_id' => null], ['id' => $this->target->id]);

        $this->arrive($flight);
        self::assertSame('returning', $flight->status);
        self::assertNotSame($token, $flight->dispatchToken);
        self::assertSame($alternate->id, $flight->returnPlanet->id);
        self::assertGreaterThan(0, $flight->navigation['port_recovery']['leg_fuel']);
        self::assertEqualsWithDelta(5.0, $flight->freight()['hydrogen'], 1e-8);
        self::getContainer()->get(FleetService::class)->arrive($flight->id, $token);
        self::assertSame($alternate->id, $flight->returnPlanet->id);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM transport_report WHERE status = 'delivered'"));
    }

    public function testUnreachablePortLeavesTheFleetWaitingWithoutSpendingItsFreight(): void
    {
        $this->unlock();
        $alternate = $this->alternatePort($this->origin);
        $input = $this->input();
        $flight = $this->launch($input, $this->preview($input));
        $id = $flight->id;
        $original = $flight->dispatchToken;
        $this->configureCorridor(revision: 2, open: false);
        // Une réserve réduite, mais du fret H bien présent.
        $flight->reservedFuel = $flight->navigation['one_way_fuel'] + 0.001;
        $flight->cargo['hydrogen'] = $flight->reservedFuel + 5.0;
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $db = $this->em->getConnection();
        $db->update('planet', ['owner_id' => null], ['id' => $this->origin->id]);
        $db->update('planet', ['owner_id' => null], ['id' => $this->target->id]);
        $this->advanceIntoCrossing($flight, 0.75);
        $page = $this->client->request('GET', '/flottes/'.$id.'/rappel', ['return_planet' => $alternate->id]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $page->selectButton('Confirmer le rappel'));
        self::assertStringContainsString('Réserve insuffisante', $page->filter('[role="alert"]')->text());
        $flight = $this->flight();
        self::assertSame($original, $flight->dispatchToken);
        self::assertEqualsWithDelta(5.0, $flight->freight()['hydrogen'], 1e-8);

        $this->arrive($flight);
        self::assertSame('station_waiting', $flight->status);
        self::assertNull($flight->arrivalAt);
        self::assertNull($flight->returnPlanet);
        self::assertEqualsWithDelta(0.001, $flight->reservedFuel, 1e-8);
        self::assertEqualsWithDelta(5.0, $flight->freight()['hydrogen'], 1e-8);
        self::assertEquals(30, $flight->freight()['metal']);
        self::assertSame(2, (int) $db->fetchOne('SELECT SUM(quantity) FROM fleet_ship WHERE fleet_id = ?', [$id]));
        $token = $flight->dispatchToken;
        self::getContainer()->get(FleetService::class)->arrive($id, $original);
        self::getContainer()->get(FleetService::class)->arrive($id, $token);
        self::assertSame('station_waiting', $flight->status);
        self::assertSame($token, $flight->dispatchToken);
        self::assertEqualsWithDelta(5.0, $flight->freight()['hydrogen'], 1e-8);

        // Le port où elle attend redevient propriété du joueur. La reprise
        // réelle se fait sur place, sans relancer le transport interrompu.
        $db->update('planet', ['owner_id' => $this->member->id], ['id' => $this->target->id]);
        $resume = $this->client->request('GET', '/flottes/'.$id.'/reprendre', ['planet' => $this->target->id]);
        self::assertResponseIsSuccessful();
        $this->client->submit($resume->selectButton('Confirmer la reprise')->form());
        self::assertResponseRedirects();
        $flight = $this->flight('returning');
        self::assertSame([], $flight->navigation['return_legs']);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM transport_report WHERE status = 'delivered'"));
    }

    public function testStationUsesFrozenCorridorIfTheTargetColonyIsLost(): void
    {
        $this->unlock();
        $input = $this->input('station');
        $flight = $this->launch($input, $this->preview($input));
        $this->configureCorridor(revision: 2, open: false);
        $db = $this->em->getConnection();
        $db->update('planet', ['owner_id' => null], ['id' => $this->target->id]);

        $this->arrive($flight);
        self::assertSame('returning', $flight->status);
        self::assertSame($this->origin->id, $flight->returnPlanet->id);
        self::assertSame(2, $flight->navigation['version']);
        self::assertSame(1, $flight->navigation['corridor']['revision']);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(0.0, $flight->reservedFuel);
    }

    public function testAnAttackFromTheTargetsGalaxyArrivesSoonerWithTheSameShips(): void
    {
        $this->unlock();
        $this->combatDefender();
        unset($this->universe->gameSettings[IntergalacticDeparturePolicy::SETTING]);
        $outpost = $this->alternatePort($this->target);
        $idle = new Fleet();
        $idle->playerUniverse = $this->member;
        $idle->homePlanet = $outpost;
        $this->em->persist($idle);
        $fighters = new FleetShip();
        $fighters->fleet = $idle;
        $fighters->slug = 'fighter';
        $fighters->quantity = 3;
        $this->em->persist($fighters);
        $this->em->flush();

        $input = array_replace($this->attackInput(), ['ships' => ['fighter' => ['basic' => 3]]]);
        $remote = $this->preview($input);
        $input['origin'] = $outpost->id;
        $local = $this->preview($input);
        self::assertLessThan($remote['seconds'], $local['seconds']);
        $flight = $this->launch($input, $local);
        self::assertSame($outpost->id, $flight->homePlanet->id);
        self::assertArrayNotHasKey('corridor', $flight->navigation);
    }

    public function testOrdinaryAttackUsesTheExactWarningThresholdAndReturnsOnItsFrozenCorridor(): void
    {
        $this->unlock();
        $defender = $this->combatDefender();
        $input = $this->attackInput();
        $flight = $this->launch($input, $this->preview($input));
        self::assertSame(2, $flight->navigation['version']);
        self::assertGreaterThan(0, $flight->orbitFuel);
        $duration = $flight->travelSeconds;
        $firstToken = $flight->dispatchToken;

        $this->configureCorridor(revision: 2, open: false);
        $this->client->loginUser($defender);
        $detected = self::getContainer()->get(AttackDetection::class)->visibleFrom($flight, 0);
        $this->clock->sleep($detected->getTimestamp() - $this->clock->now()->getTimestamp() - 1);
        $this->client->request('GET', '/flottes/surveillance?alerts=1');
        self::assertResponseIsSuccessful();
        $early = $this->json();
        self::assertFalse($early['hasUrgent']);
        self::assertStringNotContainsString('data-incoming-attack="'.$flight->id.'"', $early['html']);

        $this->clock->sleep(1);
        $this->client->request('GET', '/flottes/surveillance?alerts=1');
        self::assertResponseIsSuccessful();
        $warning = $this->json();
        self::assertTrue($warning['hasUrgent']);
        self::assertStringContainsString('data-incoming-attack="'.$flight->id.'"', $warning['html']);
        self::assertStringContainsString('Origine non découverte', $warning['html']);
        self::assertStringNotContainsString($this->origin->coordinates(), $warning['html'].$warning['alertHtml']);
        self::assertStringNotContainsString('data-incoming-progress=', $warning['html']);
        $map = $this->client->request('GET', '/carte-v2', ['galaxy' => $this->target->solarSystem->galaxy->id, 'system' => $this->target->solarSystem->id]);
        self::assertResponseIsSuccessful();
        $visible = array_values(array_filter($this->mapPayload($map)['flights'], static fn (array $row): bool => $row['id'] === $flight->id));
        self::assertCount(1, $visible);
        self::assertTrue($visible[0]['watchApproach']);
        self::assertNull($visible[0]['originSystemId']);
        self::assertNull($visible[0]['departureAt']);
        self::assertSame('Commandant inconnu', $visible[0]['ownerName']);
        self::assertSame([], $visible[0]['mapLegs']);

        // Les requêtes d'observation vident l'identity map même sans redémarrage du kernel.
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $flight = $this->em->find(Fleet::class, $flight->id);
        $this->clock->sleep($flight->arrivalAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $handler = self::getContainer()->get(FleetArrivedHandler::class);
        $outbound = new FleetArrived($flight->id, $firstToken);
        $handler($outbound);
        $handler($outbound);
        self::assertSame('attacking', $flight->status);
        self::assertSame(1, $this->em->getRepository(CombatParticipant::class)->count(['fleet' => $flight]));
        $event = $this->em->getRepository(CombatEvent::class)->findOneBy(['planet' => $this->target]);
        self::assertInstanceOf(CombatEvent::class, $event);
        $contact = $this->em->getRepository(Notification::class)->findOneBy(['recipient' => $defender->currentPlayerUniverse, 'journalKind' => 'combat']);
        self::assertInstanceOf(Notification::class, $contact);
        self::assertStringContainsString('Origine intergalactique non découverte', $contact->message);
        self::assertStringNotContainsString($this->origin->coordinates(), $contact->message);

        $this->clock->sleep($event->resolveAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $combatHandler = self::getContainer()->get(CombatEventDueHandler::class);
        $due = new CombatEventDue($event->id, $event->dispatchToken);
        $combatHandler($due);
        self::assertSame('resolved', $event->status);
        self::assertSame('returning', $flight->status);
        self::assertSame($duration, $flight->travelSeconds);
        self::assertSame('returning', $flight->navigation['active']['status']);
        $crossings = array_values(array_filter($flight->navigation['return_legs'], static fn (array $leg): bool => $leg['kind'] === 'crossing'));
        self::assertCount(1, $crossings);
        self::assertSame($this->target->solarSystem->galaxy->id, $crossings[0]['from'][1]);
        self::assertSame($this->origin->solarSystem->galaxy->id, $crossings[0]['to'][1]);
        self::assertSame(1, $flight->navigation['corridor']['revision']);
        self::assertSame(0.0, $flight->orbitFuel);

        $reports = $this->em->getRepository(CombatLog::class)->count([]);
        $messageCount = $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind = 'fleet' AND target_id = ?", [$flight->id]);
        $combatHandler($due);
        self::assertGreaterThan(0, $reports);
        self::assertSame($reports, $this->em->getRepository(CombatLog::class)->count([]));
        self::assertSame($messageCount, $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM outbox_message WHERE kind = 'fleet' AND target_id = ?", [$flight->id]));

        $this->clock->sleep($flight->arrivalAt->getTimestamp() - $this->clock->now()->getTimestamp());
        $homebound = new FleetArrived($flight->id, $flight->dispatchToken);
        $handler($homebound);
        self::assertSame('completed', $flight->status);
        self::assertSame(0.0, $flight->reservedFuel);
        $stock = $this->stock($this->origin->id, 'hydrogen');
        $handler($homebound);
        self::assertSame($stock, $this->stock($this->origin->id, 'hydrogen'));
    }

    public function testBeginnerProtectionAlsoBlocksTheIntergalacticAttackQuoteAndDeparture(): void
    {
        $this->unlock(keepClock: false);
        $this->combatDefender(beginner: true);
        $input = $this->attackInput();
        $before = $this->counts();
        $this->client->request('POST', '/flottes/estimer', $input);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('error', $this->json());
        $this->client->request('POST', '/flottes/envoyer', $input);
        self::assertResponseRedirects();
        self::assertSame($before, $this->counts());
    }

    public function testProtectionAcquiredDuringTransitCausesReturnWithoutCombatOrLoot(): void
    {
        $this->unlock();
        $defender = $this->combatDefender();
        $input = $this->attackInput();
        $flight = $this->launch($input, $this->preview($input));
        $this->configureCorridor(revision: 2, open: false);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $peer = $this->em->find(PlayerUniverse::class, $defender->currentPlayerUniverse->id);
        $db = $this->em->getConnection();
        $db->update('player_universe', ['recovery_protected_until' => $this->clock->now()->modify('+1 day')->format('Y-m-d H:i:s')], ['id' => $peer->id]);
        $this->em->refresh($peer);
        self::assertTrue(self::getContainer()->get(\App\Service\Player\PlayerProtection::class)->status($peer, 1650)['active']);

        $before = $this->stock($this->target->id, 'metal');
        $this->arrive($flight);
        self::assertSame('returning', $flight->status);
        self::assertSame(0.0, $flight->orbitFuel);
        self::assertSame(0, $this->em->getRepository(CombatEvent::class)->count(['planet' => $this->target]));
        self::assertSame(0, $this->em->getRepository(CombatParticipant::class)->count(['fleet' => $flight]));
        self::assertSame($before, $this->stock($this->target->id, 'metal'));
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
    }

    public function testRealResearchCardUnlocksTravelOnlyAtCompletionAndStopsAtFive(): void
    {
        $this->client->disableReboot();
        $this->em->refresh($this->universe);
        $this->universe->gameSettings['features'][Universe::NAVIGATION] = true;
        $this->em->flush();
        foreach (['basic', 'intermediate', 'superior'] as $tier) {
            $this->building('lab', $tier, 25);
        }
        foreach (['metal', 'nano', 'antimatter', 'hydrogen', 'electricity'] as $resource) {
            $this->building('storage_'.$resource, 'basic', 20);
        }
        $propulsion = new PlayerTechnology();
        $propulsion->playerUniverse = $this->member;
        $propulsion->slug = 'vector_propulsion';
        $propulsion->tier = 'superior';
        $propulsion->level = 4;
        $this->em->persist($propulsion);
        $this->em->flush();
        $db = $this->em->getConnection();
        $db->update('planet_resource', ['current_stock' => 80_000], ['planet_id' => $this->origin->id]);
        $research = '/planetes/'.$this->origin->id.'?section=technologies&showLockedItems=1';
        $card = '#item-intergalactic_navigation-basic';
        $this->client->request('GET', $research);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains($card, 'Réseau de propulsion interstellaire');
        self::assertSelectorTextContains($card, 'niveau 5');
        self::assertSelectorNotExists($card.' form[action$="/construire"]');

        $propulsion->level = 5;
        $this->em->flush();
        $page = $this->client->request('GET', $research);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#item-intergalactic_navigation-intermediate');
        self::assertSelectorNotExists('#item-intergalactic_navigation-superior');
        self::assertSelectorTextContains('#building-tab-intergalactic_navigation-basic .building-rank-full', 'Basique');
        self::assertSelectorTextContains($card.' .catalogue-level-badge', 'Niv. 0');
        self::assertSelectorTextContains($card.' .build-duration', '1 h 15 min');
        $costs = ['metal' => 44_425, 'nano' => 33_319, 'antimatter' => 11_106, 'hydrogen' => 55_535, 'electricity' => 7600];
        $before = [];
        foreach ($costs as $resource => $cost) {
            $before[$resource] = $this->stock($this->origin->id, $resource);
            $costLabel = $page->filter($card.' .building-costs [data-resource="'.$resource.'"]')->attr('title');
            self::assertStringContainsString(number_format($cost, 0, ',', ' '), $costLabel);
        }

        $buy = $page->filter($card)->selectButton('Rechercher le niveau 1')->form();
        $this->client->submit($buy);
        self::assertResponseRedirects();
        $queued = $this->em->getRepository(QueueItem::class)->findOneBy(['itemSlug' => IntergalacticDeparturePolicy::TECHNOLOGY]);
        self::assertInstanceOf(QueueItem::class, $queued);
        self::assertSame('basic', $queued->tier);
        self::assertSame(1, $queued->itemLevel);
        self::assertSame(4536, $queued->durationSeconds);
        self::assertEquals($costs, $queued->paidCosts);
        foreach ($costs as $resource => $cost) {
            self::assertEqualsWithDelta($before[$resource] - $cost, $this->stock($this->origin->id, $resource), 1e-8);
        }
        self::assertSame(0, $this->em->getRepository(PlayerTechnology::class)->count(['slug' => IntergalacticDeparturePolicy::TECHNOLOGY]));
        $policy = self::getContainer()->get(IntergalacticDeparturePolicy::class);
        try {
            $policy->corridor($this->member, $this->origin, $this->target, 'transport', false);
            self::fail('Le niveau simplement placé en file ne doit pas autoriser le trajet.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Terminez la recherche', $error->getMessage());
        }

        $this->clock->sleep($queued->durationSeconds + 1);
        self::getContainer()->get(QueueService::class)->complete($queued->id, $queued->dispatchToken);
        $this->client->request('GET', $research);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains($card.' .catalogue-level-badge', 'Niv. 1');
        self::assertSelectorTextContains($card, 'Rechercher le niveau 2');
        self::assertSame(1, $this->em->getRepository(PlayerTechnology::class)->count(['slug' => IntergalacticDeparturePolicy::TECHNOLOGY, 'level' => 1]));

        $input = $this->input();
        $flight = $this->launch($input, $this->preview($input));
        self::assertSame(2, $flight->navigation['version']);

        $eta = $flight->arrivalAt;
        $firstDuration = $flight->travelSeconds;
        for ($level = 2; $level <= 5; ++$level) {
            $db->update('planet_resource', ['current_stock' => 500_000], ['planet_id' => $this->origin->id]);
            $page = $this->client->request('GET', $research);
            $buy = $page->filter($card)->selectButton('Rechercher le niveau '.$level)->form();
            $this->client->submit($buy);
            self::assertResponseRedirects();
            $queued = $this->em->getRepository(QueueItem::class)->findOneBy(['itemSlug' => IntergalacticDeparturePolicy::TECHNOLOGY]);
            self::assertSame($level, $queued->itemLevel);
            $this->clock->sleep($queued->durationSeconds + 1);
            self::getContainer()->get(QueueService::class)->complete($queued->id, $queued->dispatchToken);
        }
        $flight = $this->em->find(Fleet::class, $flight->id);
        self::assertEquals($eta, $flight->arrivalAt);
        self::assertSame($firstDuration, $flight->travelSeconds);
        $this->client->request('GET', $research);
        self::assertSelectorTextContains($card.' .catalogue-level-badge', 'Max. 5');
        self::assertSelectorNotExists($card.' form[action$="/construire"]');
        $forge = $buy->getPhpValues();
        $forge['request_key'] = bin2hex(random_bytes(16));
        $this->client->request('POST', $buy->getUri(), $forge, [], [
            'HTTP_X_GENESIS_LIVE' => '1', 'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Niveau maximum atteint', $this->json()['message']);
        $forge['tier'] = 'superior';
        $forge['request_key'] = bin2hex(random_bytes(16));
        $this->client->request('POST', $buy->getUri(), $forge, [], [
            'HTTP_X_GENESIS_LIVE' => '1', 'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Rang de progression indisponible', $this->json()['message']);
        self::assertSame(0, $this->em->getRepository(QueueItem::class)->count(['itemSlug' => IntergalacticDeparturePolicy::TECHNOLOGY]));
    }

    public function testMapPreparesExplorationThenColonizationWithoutDisclosingUndiscoveredPlanets(): void
    {
        $originId = $this->origin->id;
        $systemId = $this->target->solarSystem->id;
        $galaxyId = $this->target->solarSystem->galaxy->id;
        $db = $this->em->getConnection();
        $db->delete('player_discovery', ['player_universe_id' => $this->member->id, 'solar_system_id' => $systemId]);
        $free = new Planet();
        $free->solarSystem = $this->target->solarSystem;
        $free->position = $this->target->position === 1 ? 2 : 1;
        $free->name = 'Terre secrète synthétique';
        $this->em->persist($free);
        $fleet = $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $this->origin, 'status' => 'idle']);
        foreach (['probe', 'colony_ship'] as $slug) {
            $ship = $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $fleet, 'slug' => $slug, 'tier' => 'basic']);
            if (!$ship instanceof FleetShip) {
                $ship = new FleetShip();
                $ship->fleet = $fleet;
                $ship->slug = $slug;
                $this->em->persist($ship);
            }
            $ship->quantity = 2;
        }
        $expansion = new PlayerTechnology();
        $expansion->playerUniverse = $this->member;
        $expansion->slug = 'colonial_expansion';
        $expansion->level = 2;
        $this->em->persist($expansion);
        $this->em->flush();
        $freeId = $free->id;
        $this->em->refresh($this->universe);
        $this->client->disableReboot(); // La même horloge contrôle le devis et la livraison par le worker.
        $mapUrl = '/carte-v2?'.http_build_query(['galaxy' => $galaxyId, 'system' => $systemId, 'colony' => $originId]);
        $map = $this->client->request('GET', $mapUrl);
        self::assertResponseIsSuccessful();
        $payload = $this->mapPayload($map);
        self::assertSame([], $payload['systems'][0]['planets']);
        self::assertStringNotContainsString('Terre secrète synthétique', $this->client->getResponse()->getContent());
        // Le navigateur copie le fragment du système dans le panneau avant la soumission.
        $probeForm = static function ($map) use ($systemId) {
            $panel = new \Symfony\Component\DomCrawler\Crawler(
                $map->filter('template[data-gv2-system="'.$systemId.'"]')->html(), $map->getUri()
            );
            return $panel->filter('.map-explore-probes button[value="basic"]')->form();
        };
        $before = $this->counts();
        $this->client->submit($probeForm($map));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Terminez la recherche Navigation intergalactique');
        self::assertSame($before, $this->counts());
        $this->client->request('GET', '/flottes/preparer', ['mission' => 'explore', 'origin' => $originId, 'system' => $systemId]);
        self::assertResponseStatusCodeSame(404);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->member = $this->em->find(PlayerUniverse::class, $this->member->id);
        $this->unlock();

        $map = $this->client->request('GET', $mapUrl);
        self::assertResponseIsSuccessful();
        $form = $probeForm($map);
        $this->client->submit($form);
        self::assertResponseRedirects('/carte-v2?galaxy='.$galaxyId.'&system='.$systemId);
        $flight = $this->flight(mission: 'explore');
        $after = $this->counts();
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame($after, $this->counts());
        $map = $this->client->request('GET', $mapUrl);
        $mapFlights = array_column($this->mapPayload($map)['flights'], null, 'id');
        self::assertTrue($mapFlights[$flight->id]['intergalactic']);
        $local = $mapFlights[$flight->id]['mapLegs'];
        self::assertCount(1, $local);
        self::assertSame(-$this->target->solarSystem->galaxy->id, $local[0]['fromSystemId']);
        self::assertSame($systemId, $local[0]['toSystemId']);
        self::assertCount(1, $mapFlights[$flight->id]['transitRanges']);
        self::assertArrayNotHasKey('corridor', $mapFlights[$flight->id]);

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $flight = $this->em->find(Fleet::class, $flight->id);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame(1, $this->em->getRepository(PlayerDiscovery::class)->count(['playerUniverse' => $this->member->id, 'solarSystem' => $systemId]));

        $map = $this->client->request('GET', $mapUrl);
        $planetPage = $this->client->click($map->selectLink('Préparer la colonisation intergalactique →')->link());
        self::assertResponseIsSuccessful();
        $form = $planetPage->filter('form[action="/flottes/envoyer"]');
        $input = [
            'origin' => $originId, 'destination_mode' => 'custom', 'ratio' => '1.0', 'cargo' => [],
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'mission' => 'colonize', 'coordinates' => $free->coordinates(),
            'ships' => ['colony_ship' => ['basic' => 1]], 'request_key' => bin2hex(random_bytes(16)),
        ];
        $flight = $this->launch($input, $this->preview($input));
        self::assertSame($freeId, $flight->destination->id);
        $this->arrive($flight);
        self::assertSame('completed', $flight->status);
        self::assertSame($this->member->id, (int) $db->fetchOne('SELECT owner_id FROM planet WHERE id = ?', [$freeId]));
    }

    private function mapPayload(\Symfony\Component\DomCrawler\Crawler $page): array
    {
        return json_decode($page->filter('[data-galaxy-v2-map-value]')->attr('data-galaxy-v2-map-value'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function building(string $slug, string $tier, int $level): void
    {
        $building = $this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet' => $this->origin, 'slug' => $slug, 'tier' => $tier]) ?? new PlanetBuilding();
        $building->planet = $this->origin;
        $building->slug = $slug;
        $building->tier = $tier;
        $building->level = $level;
        $this->em->persist($building);
    }

    private function combatDefender(bool $beginner = false): Player
    {
        $data = new RegistrationData();
        $data->username = 'TransitDefender';
        $data->email = 'transit-defender@example.test';
        $data->plainPassword = bin2hex(random_bytes(16)).'Aa1!';
        $defender = self::getContainer()->get(RegistrationService::class)->register($data);
        self::getContainer()->get(UniverseService::class)->select($defender, $this->universe->id);
        $membership = $defender->currentPlayerUniverse;
        $membership->joinedAt = $this->clock->now()->modify($beginner ? '-1 day' : '-8 days');
        $this->target->acquireBy($membership, $this->clock->now());
        // L'inscription éphémère ne doit pas révéler l'origine de l'autre joueur
        // si le tirage aléatoire du domicile a choisi le même secteur de A.
        $formerHome = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $membership]);
        $formerHome->owner = null;
        $formerHome->acquiredAt = null;
        $knownOrigin = $this->em->getRepository(PlayerDiscovery::class)->findOneBy(['playerUniverse' => $membership, 'solarSystem' => $this->origin->solarSystem]);
        if ($knownOrigin !== null) {
            $this->em->remove($knownOrigin);
        }
        // Points du même ordre que le pilote, sans défense ni effets militaires ajoutés.
        $research = new PlayerTechnology();
        $research->playerUniverse = $membership;
        $research->slug = IntergalacticDeparturePolicy::TECHNOLOGY;
        $research->level = 1;
        $this->em->persist($research);
        $idle = $this->em->getRepository(Fleet::class)->findOneBy(['homePlanet' => $this->origin, 'status' => 'idle']);
        $fighter = new FleetShip();
        $fighter->fleet = $idle;
        $fighter->slug = 'fighter';
        $fighter->quantity = 4;
        $this->em->persist($fighter);
        $this->em->flush();

        return $defender;
    }

    private function attackInput(): array
    {
        return array_replace($this->input('attack'), [
            'destination_mode' => 'custom', 'coordinates' => $this->target->coordinates(),
            'ships' => ['fighter' => ['basic' => 3], 'transport' => ['basic' => 1]], 'cargo' => [],
        ]);
    }

    private function advanceIntoCrossing(Fleet $flight, float $fraction): void
    {
        $elapsed = 0.0;
        foreach ($flight->navigation['legs'] as $leg) {
            if ($leg['kind'] === 'crossing') {
                $this->clock->sleep((int) ceil($elapsed + $fraction * $leg['seconds']));
                return;
            }
            $elapsed += $leg['seconds'];
        }
        self::fail('Le trajet doit inclure une traversée.');
    }

    private function unlock(bool $keepClock = true): void
    {
        $tech = new PlayerTechnology();
        $tech->playerUniverse = $this->member;
        $tech->slug = IntergalacticDeparturePolicy::TECHNOLOGY;
        $tech->level = 1;
        $this->em->persist($tech);
        $this->em->flush();
        if ($keepClock) {
            $this->client->disableReboot(); // Garder l’horloge du worker entre requêtes et arrivée.
        }
    }

    private function makeColonyInB(Universe $universe): Planet
    {
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $galaxy->name = 'B';
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $system->name = 'Système miroir synthétique';
        $system->coordX = $this->origin->solarSystem->coordX;
        $system->coordY = $this->origin->solarSystem->coordY;
        $planet = new Planet();
        $planet->solarSystem = $system;
        $planet->position = $this->origin->position;
        $planet->name = 'Colonie miroir synthétique';
        $this->em->persist($galaxy);
        $this->em->persist($system);
        $this->em->persist($planet);
        return $planet;
    }

    private function alternatePort(Planet $near): Planet
    {
        for ($position = 9; $position >= 1; --$position) {
            $planet = $this->em->getRepository(Planet::class)->findOneBy(['solarSystem' => $near->solarSystem, 'position' => $position]);
            if ($planet?->owner !== null || $position === $near->position) {
                continue;
            }
            if ($planet === null) {
                $planet = new Planet();
                $planet->solarSystem = $near->solarSystem;
                $planet->position = $position;
                $planet->name = 'Port de repli synthétique';
                $this->em->persist($planet);
            }
            $planet->acquireBy($this->member, $this->clock->now());
            self::getContainer()->get(ResourceService::class)->initialize($planet);
            $this->em->flush();

            return $planet;
        }
        throw new \LogicException('Aucune position synthétique de repli libre.');
    }

    private function configureCorridor(int $revision, bool $open): void
    {
        $db = $this->em->getConnection();
        $settings = json_decode($db->fetchOne('SELECT game_settings FROM universe WHERE id = ?', [$this->universe->id]), true, 512, JSON_THROW_ON_ERROR);
        // Le réglage de la recette ne participe pas à l'équilibrage publié.
        $settings[IntergalacticDeparturePolicy::SETTING] = [[
            'id' => 93, 'revision' => $revision,
            'first_system_id' => $this->origin->solarSystem->id, 'second_system_id' => $this->target->solarSystem->id,
            'distance' => 87.0, 'open' => $open,
        ]];
        $db->update('universe', ['game_settings' => json_encode($settings, JSON_THROW_ON_ERROR)], ['id' => $this->universe->id]);
    }

    private function input(string $mission = 'transport'): array
    {
        $page = $this->client->request('GET', '/flottes/preparer', ['mission' => $mission, 'origin' => $this->origin->id]);
        self::assertResponseIsSuccessful();
        return [
            '_token' => $page->filter('form[action="/flottes/envoyer"] input[name="_token"]')->attr('value'),
            'origin' => $this->origin->id, 'mission' => $mission, 'destination_mode' => 'owned',
            'owned_destination' => $this->target->id, 'ratio' => '1.0', 'ships' => ['transport' => ['basic' => 2]],
            'cargo' => ['metal' => 30, 'hydrogen' => 5], 'request_key' => bin2hex(random_bytes(16)),
        ];
    }

    private function preview(array $input): array
    {
        $this->client->request('POST', '/flottes/estimer', $input);
        self::assertResponseIsSuccessful();
        $quote = $this->json();
        self::assertArrayHasKey('departure_quote', $quote);
        return $quote;
    }

    private function launch(array $input, array $quote): Fleet
    {
        $this->client->request('POST', '/flottes/envoyer', $input + ['departure_quote' => $quote['departure_quote']]);
        self::assertResponseRedirects('/flottes');
        return $this->flight(mission: $input['mission']);
    }

    private function json(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function counts(): array
    {
        $db = $this->em->getConnection();
        return [
            $this->stock($this->origin->id, 'hydrogen'),
            $db->fetchOne('SELECT COUNT(*) FROM fleet'),
            $db->fetchOne('SELECT COUNT(*) FROM action_receipt'),
            $db->fetchOne('SELECT COUNT(*) FROM outbox_message'),
        ];
    }

    private function stock(int $planet, string $resource): float
    {
        return (float) $this->em->getConnection()->fetchOne('SELECT current_stock FROM planet_resource WHERE planet_id=? AND resource_type=?', [$planet, $resource]);
    }

    private function flight(string $status = 'traveling', string $mission = 'transport'): Fleet
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $flight = $em->getRepository(Fleet::class)->findOneBy(['status' => $status, 'mission' => $mission]);
        self::assertInstanceOf(Fleet::class, $flight);
        return $flight;
    }

    private function arrive(Fleet $flight): void
    {
        $this->clock->sleep(max(0, $flight->arrivalAt->getTimestamp() - $this->clock->now()->getTimestamp()));
        (self::getContainer()->get(FleetArrivedHandler::class))(new FleetArrived($flight->id, $flight->dispatchToken));
    }
}
