<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{AllianceContract, Fleet, GameEvent, Guild, GuildMember, OutboxMessage, Planet, PlanetBuilding, PlanetDefense, PlanetResource, Player, PlayerDiscovery, QueueItem, TransportReport, Universe};
use App\Message\VoraclysColonyDue;
use App\MessageHandler\VoraclysColonyDueHandler;
use App\Service\Colony\ResourceService;
use App\Service\Fleet\TransportService;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Service\Voraclys\{VoraclysColonyActions, VoraclysColonyEffects, VoraclysProduction};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class VoraclysColonyEffectsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private MockClock $clock;
    private VoraclysColonyEffects $effects;
    private Player $player;
    private Planet $planet;

    protected function setUp(): void
    {
        $this->client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base isolée requise.');
        }
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        self::getContainer()->get(UniverseImporter::class)->import();
        $this->clock = new MockClock('2026-11-09T12:00:00Z');
        self::getContainer()->set('clock', $this->clock);
        $this->player = $this->player('CommandantVoraclys');
        $this->planet = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $this->player->currentPlayerUniverse]);
        $this->effects = self::getContainer()->get(VoraclysColonyEffects::class);
        $this->client->loginUser($this->player);
    }

    private function player(string $name): Player
    {
        $data = new RegistrationData();
        $data->email = strtolower($name).'@example.test';
        $data->username = $name;
        $data->plainPassword = 'Fixture-Voraclys-2026';
        $player = self::getContainer()->get(RegistrationService::class)->register($data);
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player, $universe->id);
        return $player;
    }

    private function event(string $first, string $second, string $third, string $colony, string $repair, array $settings = []): GameEvent
    {
        $event = new GameEvent();
        $event->name = 'Voraclys de recette';
        $event->type = 'special';
        $event->status = 'active';
        $event->universe = $this->planet->owner->universe;
        $event->startsAt = $this->clock->now();
        $event->endsAt = $event->startsAt->modify('+3 days');
        $event->parameters = ['voraclys' => [
            'phase' => 'siege', 'bite' => 1, 'bite_due' => $this->clock->now()->getTimestamp() + 7200,
            'rules' => compact('first', 'second', 'third', 'colony', 'repair') + $settings + [
                'stock_percent' => 25, 'rebuild_hours' => 4, 'tribute_metal' => 10, 'tribute_hours' => 3,
                'defense_percent' => 50, 'ration_percent' => 20, 'parasite_metal_hour' => 17, 'aid_materials' => 100,
            ],
        ]];
        $this->em->persist($event);
        $this->em->flush();
        self::assertTrue($this->effects->engageLocked($event, $this->planet));
        $this->em->flush();
        return $event;
    }

    private function bite(GameEvent $event, int $number): void
    {
        $this->em->wrapInTransaction(fn() => $this->effects->biteLocked($event, $this->planet, $number, $this->clock->now()));
    }

    private function end(GameEvent $event): void
    {
        $this->em->wrapInTransaction(fn() => $this->effects->endLocked($event, $this->planet, false, $this->clock->now()));
    }

    private function reloadAfterRequest(GameEvent $event): GameEvent
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->planet = $this->em->find(Planet::class, $this->planet->id);
        $this->effects = self::getContainer()->get(VoraclysColonyEffects::class);
        return $this->em->find(GameEvent::class, $event->id);
    }

    private function state(GameEvent $event): array
    {
        $this->planet = $this->em->find(Planet::class, $this->planet->id);
        $this->em->refresh($this->planet);
        return $this->planet->voraclysDamage[$event->id] ?? [];
    }

    private function stock(string $resource): PlanetResource
    {
        return $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $this->planet, 'resourceType' => $resource]);
    }

    private function runWorker(GameEvent $event, int $seconds): void
    {
        $token = $this->state($event)['token'];
        $outbox = $this->em->getRepository(OutboxMessage::class)->findOneBy(['kind' => VoraclysColonyDue::KIND, 'token' => $token]);
        self::assertNotNull($outbox);
        $this->clock->sleep($seconds);
        $handler = self::getContainer()->get(VoraclysColonyDueHandler::class);
        self::getContainer()->get(\App\Service\Notification\OutboxRelay::class)->run();
        $message = null;
        foreach (self::getContainer()->get('messenger.transport.async')->getSent() as $envelope) {
            $candidate = $envelope->getMessage();
            if ($candidate instanceof VoraclysColonyDue && $candidate->token === $token) {
                $message = $candidate;
                break;
            }
        }
        self::assertInstanceOf(VoraclysColonyDue::class, $message);
        $handler($message);
        $first = $this->state($event);
        $handler($message);
        self::assertSame($first, $this->state($event));
    }

    public function testTributeFromColonyAndFreeRepairAfterCoreFracture(): void
    {
        $event = $this->event('tribute', 'mark', 'core', 'ravaged', 'free');
        $building = $this->em->getRepository(PlanetBuilding::class)->findOneBy(['planet' => $this->planet, 'slug' => 'mine_metal']);
        if (!$building) {
            $building = new PlanetBuilding();
            $building->planet = $this->planet;
            $building->slug = 'mine_metal';
            $this->em->persist($building);
        }
        $building->level = 7;
        $this->stock('metal')->currentStock = 100;
        $this->em->flush();
        $this->bite($event, 1);
        $url = '/planetes/'.$this->planet->id.'/voraclys/'.$event->id;
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $page->selectButton('Verser 10 métal pour retarder la morsure de 3 h')->form();
        $this->client->submit($form);
        self::assertResponseRedirects($url, 303);
        $this->client->submit($form);
        $event = $this->reloadAfterRequest($event);
        self::assertSame($this->clock->now()->getTimestamp() + 5 * 3600, $event->parameters['voraclys']['bite_due']);
        self::assertEqualsWithDelta(90, $this->stock('metal')->currentStock, 0.01);
        $this->bite($event, 2);
        self::assertSame('mine_metal', $this->state($event)['marked']);
        $this->bite($event, 3);
        $this->end($event);
        self::assertSame(0.0, VoraclysProduction::factor($this->planet, 'electricity'));
        $page = $this->client->request('GET', $url);
        $this->client->submit($page->selectButton('Lancer la reconstruction gratuite (4 h)')->form());
        self::assertResponseRedirects($url, 303);
        $event = $this->reloadAfterRequest($event);
        $this->runWorker($event, 14400);
        self::assertSame([], $this->state($event));
        self::assertSame(1.0, VoraclysProduction::factor($this->planet, 'metal', 'mine_metal'));
    }

    public function testConcurrentEditionsKeepTheirOwnDefensesAndProduction(): void
    {
        $first = $this->event('walls', 'breach', 'feast', 'evacuated', 'works');
        $other = $this->event('hydrogen', 'mines', 'moult', 'scarred', 'free');
        $defense = new PlanetDefense();
        $defense->planet = $this->planet;
        $defense->slug = 'recette';
        $defense->quantity = 20;
        $this->em->persist($defense);
        $this->stock('hydrogen')->currentStock = 100;
        $this->em->flush();
        $this->bite($first, 1);
        $this->bite($other, 1);
        self::assertSame(10, $defense->quantity);
        self::assertEqualsWithDelta(75, $this->stock('hydrogen')->currentStock, 0.01);
        $this->bite($first, 2);
        $this->bite($other, 2);
        self::assertSame(5, $defense->quantity);
        self::assertSame(0.5, VoraclysProduction::factor($this->planet, 'metal'));
        $this->bite($first, 3);
        self::assertEquals(0, $this->stock('hydrogen')->currentStock);
        $this->end($first);
        self::assertTrue(VoraclysProduction::queueClosed($this->planet, 'building'));
        $this->runWorker($first, 14400);
        self::assertSame(20, $this->em->find(PlanetDefense::class, $defense->id)->quantity);
        self::assertFalse(VoraclysProduction::queueClosed($this->planet, 'building'));
        self::assertSame(0.5, VoraclysProduction::factor($this->planet, 'metal'));
        $this->bite($other, 3);
        $this->end($other);
        self::assertSame('scar', $this->state($other)['stage']);
        self::assertSame(1.0, VoraclysProduction::factor($this->planet, 'metal'));
    }

    public function testParasiteDebrisAndCocoonMustPrecedeRecapture(): void
    {
        $event = $this->event('parasite', 'debris', 'cocoon', 'infested', 'recapture');
        $this->stock('metal')->currentStock = 500;
        $this->em->flush();
        $this->bite($event, 1);
        $this->runWorker($event, 3600);
        self::assertEquals(17, $this->state($event)['consumed']);
        $this->bite($event, 2);
        self::assertGreaterThan(0, $this->state($event)['debris']['metal']);
        $this->bite($event, 3);
        $this->end($event);
        self::assertTrue($this->state($event)['cocoon']);
        self::assertArrayNotHasKey('projects', $this->state($event));
        $this->em->wrapInTransaction(fn() => $this->effects->cocoonDefeatedLocked($event, $this->planet, $this->clock->now()));
        self::assertArrayHasKey('all', $this->state($event)['projects']);
        $this->runWorker($event, 14400);
        self::assertNotSame('repair', $this->state($event)['stage'] ?? null);
    }

    public function testParasiteWorkerDrainsSelectedReservesOnceAndCountsOnlyWholeUnitsTaken(): void
    {
        $event = $this->event('parasite', 'mines', 'moult', 'scarred', 'free', [
            'parasite_metal_hour' => 100, 'parasite_antimatter_hour' => 20, 'parasite_electricity_hour' => 30,
        ]);
        $this->bite($event, 1);
        $stocks = ['metal' => 250, 'nano' => 80, 'hydrogen' => 40, 'antimatter' => 7.5, 'electricity' => 50];
        foreach ($stocks as $resource => $amount) {
            $row = $this->stock($resource);
            $row->currentStock = $amount;
            // Les stocks sont déjà actualisés à l’échéance du repas.
            $row->lastUpdatedAt = $this->clock->now()->modify('+1 hour');
        }
        $this->em->flush();
        $this->runWorker($event, 3600);
        self::assertEquals(137, $this->state($event)['consumed']);
        foreach (['metal' => 150, 'nano' => 80, 'hydrogen' => 40, 'antimatter' => 0.5, 'electricity' => 20] as $resource => $expected) {
            self::assertEquals($expected, $this->stock($resource)->currentStock, $resource);
        }
        $this->client->request('GET', '/planetes/'.$this->planet->id.'/voraclys/'.$event->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '100 métal/h, 20 antimatière/h et 30 électricité/h');
    }

    public function testCocoonAbsorbsOnlyCurrentFuelOnceAndInfestationControlsFutureProduction(): void
    {
        $event = $this->event('walls', 'breach', 'cocoon', 'infested', 'recapture', ['cocoon_drains_stocks' => true]);
        $this->bite($event, 1);
        $this->bite($event, 2);
        foreach (['metal', 'nano', 'hydrogen', 'antimatter', 'electricity'] as $slug) {
            $this->stock($slug)->currentStock = 180.5;
        }
        $this->em->flush();
        $this->bite($event, 3);
        foreach (['metal', 'nano', 'antimatter'] as $slug) {
            self::assertEquals(180.5, $this->stock($slug)->currentStock);
        }
        foreach (['electricity', 'hydrogen'] as $slug) {
            self::assertEquals(0, $this->stock($slug)->currentStock);
        }
        $resources = self::getContainer()->get(ResourceService::class);
        $deposit = $this->em->wrapInTransaction(fn() => $resources->deposit($this->planet, ['electricity' => 22, 'hydrogen' => 22]));
        self::assertEquals(['electricity' => 22, 'hydrogen' => 22], $deposit['delivered']);
        $this->bite($event, 3);
        $this->end($event);
        foreach (['electricity', 'hydrogen'] as $slug) {
            self::assertEquals(22, $this->stock($slug)->currentStock);
            self::assertSame(0.2, VoraclysProduction::factor($this->planet, $slug));
        }
    }

    public function testAnOverdueCombatRoundCanEndTheParasiteBeforeItsNextMeal(): void
    {
        $event = $this->event('parasite', 'mines', 'feast', 'ravaged', 'free');
        $this->bite($event, 1);
        $event->parameters['voraclys']['round_due'] = $this->clock->now()->getTimestamp() + 1800;
        $this->em->flush();
        $this->runWorker($event, 3600);
        self::assertEquals(0, $this->state($event)['consumed']);
        $delayed = $this->state($event)['token'];
        $this->em->wrapInTransaction(fn() => $this->effects->endLocked($event, $this->planet, true, $this->clock->now()->modify('-30 minutes')));
        $this->clock->sleep(60);
        $this->effects->process($this->planet->id, $delayed);
        self::assertSame([], $this->state($event));
    }

    public function testOverflowDebrisCanBeClaimedExactlyOnceAfterReconstruction(): void
    {
        $event = $this->event('tribute', 'debris', 'moult', 'scarred', 'free');
        $stock = $this->stock('metal');
        $stock->currentStock = 400;
        $this->em->flush();
        $this->bite($event, 1);
        $this->bite($event, 2);
        self::assertEquals(100, $this->state($event)['debris']['metal']);
        $stock->currentStock = self::getContainer()->get(ResourceService::class)->capacity($this->planet, 'metal', []);
        $this->em->flush();
        $this->bite($event, 3);
        $this->end($event);
        self::assertSame('reserve', $this->state($event)['stage']);
        $stock->currentStock -= 120;
        $before = $stock->currentStock;
        $this->em->flush();
        $actions = self::getContainer()->get(VoraclysColonyActions::class);
        $key = str_repeat('b', 32);
        $actions->act($this->planet->owner, $event, $this->planet, 'claim', $key, '', 0);
        $actions->act($this->planet->owner, $event, $this->planet, 'claim', $key, '', 0);
        self::assertEqualsWithDelta($before + 100, $this->stock('metal')->currentStock, 0.00001);
    }

    public function testGradualRepairUsesPlayerPriorityAndCanNeverFollowACapture(): void
    {
        $event = $this->event('plunder', 'shipyard', 'breath', 'rationed', 'gradual');
        $this->stock('metal')->currentStock = 200;
        $this->em->flush();
        $this->bite($event, 1);
        $this->bite($event, 1);
        self::assertEqualsWithDelta(150, $this->stock('metal')->currentStock, 0.01);
        $this->bite($event, 2);
        self::assertTrue(VoraclysProduction::queueClosed($this->planet, 'shipyard'));
        $this->bite($event, 3);
        $this->end($event);
        $this->em->wrapInTransaction(fn() => $this->effects->startLocked($event, $this->planet, 'hydrogen', $this->clock->now()));
        $this->runWorker($event, 3600);
        self::assertSame(1.0, VoraclysProduction::factor($this->planet, 'hydrogen'));
        self::assertSame(0.2, VoraclysProduction::factor($this->planet, 'metal'));
        $old = $this->state($event)['token'];
        $other = $this->player('AutreCommandant');
        $this->client->loginUser($other);
        $this->client->request('GET', '/planetes/'.$this->planet->id.'/voraclys/'.$event->id);
        self::assertResponseStatusCodeSame(404);
        $this->planet->acquireBy($other->currentPlayerUniverse, $this->clock->now());
        $this->em->flush();
        $this->clock->sleep(20000);
        $this->effects->process($this->planet->id, $old);
        self::assertSame([], $this->state($event));
        self::assertSame(1.0, VoraclysProduction::factor($this->planet, 'metal'));
    }

    public function testAlliedCommanderCanFindReliefOnBothMapsAfterTheAppearanceHasEnded(): void
    {
        $event = $this->event('walls', 'mines', 'feast', 'ravaged', 'relief');
        $event->endsAt = $this->clock->now()->modify('+1 minute');
        foreach ([1, 2, 3] as $n) {
            $this->bite($event, $n);
        }
        $this->end($event);
        $this->clock->sleep(300);
        $peer = $this->player('SecoursAllie');
        $discovery = $this->em->getRepository(PlayerDiscovery::class)->findOneBy(['playerUniverse' => $peer->currentPlayerUniverse, 'solarSystem' => $this->planet->solarSystem]);
        if (!$discovery) {
            $discovery = new PlayerDiscovery();
            $discovery->playerUniverse = $peer->currentPlayerUniverse;
            $discovery->solarSystem = $this->planet->solarSystem;
            $this->em->persist($discovery);
        }
        $this->em->flush();
        $path = '/planetes/'.$this->planet->id.'/voraclys/'.$event->id;
        $query = '?galaxy='.$this->planet->solarSystem->galaxy->id.'&system='.$this->planet->solarSystem->id;
        $this->client->loginUser($peer);
        $this->client->request('GET', '/carte'.$query);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($path, $this->client->getResponse()->getContent());
        $event = $this->reloadAfterRequest($event);
        $alliance = new AllianceContract();
        $alliance->playerA = $this->planet->owner;
        $alliance->playerB = $this->em->find(Player::class, $peer->id)->currentPlayerUniverse;
        $alliance->proposer = $alliance->playerA;
        $alliance->status = 'accepted';
        $this->em->persist($alliance);
        $this->em->flush();
        foreach (['/carte', '/carte-v2'] as $map) {
            $this->client->request('GET', $map.$query);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($path, $this->client->getResponse()->getContent());
        }
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Reconstruction');
    }

    public function testShipyardWorkerRetriesAtReopeningAndProducesOnlyOnce(): void
    {
        $event = $this->event('tribute', 'shipyard', 'feast', 'ravaged', 'free');
        $queue = new QueueItem();
        $queue->planet = $this->planet;
        $queue->playerUniverse = $this->planet->owner;
        $queue->queueType = 'shipyard';
        $queue->itemSlug = 'probe';
        $queue->durationSeconds = 10;
        $queue->queuedAt = $queue->startedAt = $this->clock->now();
        $queue->dispatchToken = 'recette-file';
        $this->em->persist($queue);
        $this->em->flush();
        $this->bite($event, 1);
        $this->bite($event, 2);
        $this->clock->sleep(15);
        $queueService = self::getContainer()->get(\App\Service\Queue\QueueService::class);
        $queueService->complete($queue->id, $queue->dispatchToken);
        self::assertNotNull($this->em->find(QueueItem::class, $queue->id));
        $this->em->wrapInTransaction(fn() => $this->effects->endLocked($event, $this->planet, true, $this->clock->now()));
        $this->em->refresh($queue);
        $id = $queue->id;
        $token = $queue->dispatchToken;
        self::assertNotSame('recette-file', $token);
        $queueService->complete($id, $token);
        $queueService->complete($id, $token);
        self::assertNull($this->em->find(QueueItem::class, $id));
    }

    public function testLateReconstructionWorkerPreservesProductionAlreadyEarned(): void
    {
        $event = $this->event('plunder', 'mines', 'core', 'ravaged', 'free');
        foreach ([1, 2, 3] as $n) {
            $this->bite($event, $n);
        }
        $this->end($event);
        $this->em->wrapInTransaction(fn() => $this->effects->startLocked($event, $this->planet, 'metal', $this->clock->now()));
        $stock = $this->stock('metal');
        $stock->currentStock = 0;
        $this->em->flush();
        $this->clock->sleep(4 * 3600 + 60);
        $resources = self::getContainer()->get(ResourceService::class);
        $actual = $this->em->wrapInTransaction(fn() => $resources->materialize($this->planet, $this->clock->now(), true)['metal']->currentStock);
        self::assertGreaterThan(0, $actual);
        $this->runWorker($event, 0);
        self::assertEqualsWithDelta($actual, $this->stock('metal')->currentStock, 0.00001);
    }

    public static function transportProjects(): iterable
    {
        yield 'Pont humanitaire' => ['relief', 'all'];
        yield 'Chantier de guilde' => ['works', 'mines'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transportProjects')]
    public function testOptInTransportActuallyFinancesItsProjectAndReturnsOverflowNormally(string $repair, string $project): void
    {
        $event = $this->event('plunder', 'mines', 'feast', 'ravaged', $repair);
        foreach ([1, 2, 3] as $n) {
            $this->bite($event, $n);
        }
        $this->end($event);
        $fleet = new Fleet();
        $sender = $this->planet->owner;
        if ($repair === 'works') {
            $sender = $this->player('ChantierGuilde')->currentPlayerUniverse;
            $guild = new Guild();
            $guild->name = 'Bâtisseurs du rempart';
            $guild->universe = $this->planet->owner->universe;
            $guild->leader = $this->planet->owner;
            $this->em->persist($guild);
            foreach ([$this->planet->owner, $sender] as $actor) {
                $membership = new GuildMember();
                $membership->guild = $guild;
                $membership->playerUniverse = $actor;
                $this->em->persist($membership);
            }
            $discovery = $this->em->getRepository(PlayerDiscovery::class)->findOneBy(['playerUniverse' => $sender, 'solarSystem' => $this->planet->solarSystem]);
            if (!$discovery) {
                $discovery = new PlayerDiscovery();
                $discovery->playerUniverse = $sender;
                $discovery->solarSystem = $this->planet->solarSystem;
                $this->em->persist($discovery);
            }
        }
        $source = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $sender]);
        if ($source->id === $this->planet->id) {
            $source = $this->em->getRepository(Planet::class)->findOneBy(['solarSystem' => $this->planet->solarSystem, 'owner' => null, 'npcPlanet' => false]);
            self::assertNotNull($source);
            $source->acquireBy($sender, $this->clock->now());
        }
        $fleet->playerUniverse = $sender;
        $fleet->homePlanet = $source;
        $fleet->destination = $this->planet;
        $fleet->mission = 'transport';
        $fleet->status = 'traveling';
        $fleet->arrivalAt = $this->clock->now()->modify('+1 hour');
        $fleet->cargo = ['metal' => 120];
        $this->em->persist($fleet);
        $this->em->flush();
        $transport = self::getContainer()->get(TransportService::class);
        $transport->recordDeparture($fleet, $fleet->cargo);
        $this->em->flush();
        self::getContainer()->get(VoraclysColonyActions::class)->act($sender, $event, $this->planet, 'aid', str_repeat('a', 32), $project, $fleet->id);
        $this->clock->sleep(3600);
        $this->em->wrapInTransaction(fn() => $transport->deliver($fleet));
        if ($repair === 'works') {
            self::assertSame(['shipyard'], array_keys($this->state($event)['projects']));
            self::assertSame(1.0, VoraclysProduction::factor($this->planet, 'metal'));
        } else {
            self::assertSame([], $this->state($event));
        }
        $report = $this->em->getRepository(TransportReport::class)->findOneBy(['fleet' => $fleet]);
        self::assertEquals(75, $report->snapshot['voraclys_aid']['metal']);
        self::assertEquals(120, $report->snapshot['delivered']['metal']);
        self::assertEqualsWithDelta(45, $this->stock('metal')->currentStock, 0.01);
        self::assertEquals(0, $report->snapshot['returned']['metal'] ?? 0);
        self::assertEquals(0, $fleet->cargo['metal'] ?? 0);

        $path = '/rapports/transport/'.$report->id;
        $readers = $repair === 'works' ? [$sender->player, $this->player] : [$this->player];
        foreach ($readers as $reader) {
            $this->client->loginUser($reader);
            $page = $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            $balance = $page->filterXPath('//section[h2="Bilan du fret"]')->text();
            self::assertStringContainsString('75,00 au chantier', $balance);
            self::assertStringContainsString('45,00 dans les dépôts', $balance);
            $metal = $page->filterXPath('//table//tr[th="Métal"]/td')->each(static fn ($cell): string => $cell->text());
            self::assertSame(['120,00', '120,00', '0,00'], $metal);
        }
        if ($repair === 'works') {
            $operator = $this->em->find(Player::class, $this->player->id);
            $operator->roles = ['ROLE_ADMIN'];
            $this->em->flush();
            $this->client->loginUser($operator);
            $page = $this->client->request('GET', '/admin/flottes/'.$fleet->id);
            self::assertResponseIsSuccessful();
            $balance = $page->filter('.transport-board-balance')->text();
            self::assertStringContainsString('75,00 au chantier', $balance);
            self::assertStringContainsString('45,00 dans les dépôts', $balance);
        }
    }
}
