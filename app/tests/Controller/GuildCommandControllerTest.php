<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{Fleet, FleetShip, Guild, GuildCommandPlan, GuildHall, GuildHallBuilding, GuildHallStock, OutboxMessage, Planet, PlanetBuilding, PlayerDiscovery, PlayerUniverse, Universe};
use App\Message\FleetArrived;
use App\MessageHandler\FleetArrivedHandler;
use App\Service\Guild\{GuildCommandSortieDeparture, GuildHallConvoyDeparture, GuildHallScheduleProvider};
use App\Service\Player\{DiplomacyService, RegistrationService};
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Tests\Support\GuildHallFixture;
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class GuildCommandControllerTest extends WebTestCase
{
    private EntityManagerInterface $em;

    public function testLeaderConfirmsASortieFromHallAndOtherGuildCannotReadIt(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $client->disableReboot();
        $container = self::getContainer();
        $clock = new MockClock('now', new \DateTimeZone('UTC'));
        $container->set('clock', $clock);
        $container->set(GuildHallScheduleProvider::class, new GuildHallScheduleProvider(
            '{"levels":{"warehouse":{"1":{"cost":{"metal":15},"duration":60}},"command":{"1":{"cost":{"metal":25},"duration":60}}},"capacities":{"1":{"metal":100,"hydrogen":1000000}}}',
        ));
        $this->em = $container->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de recette isolée obligatoire.');
        }
        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $container->get(UniverseImporter::class)->import();

        [$owner, $home] = $this->participant('CommandOfficer');
        [$opponent, $target] = $this->participant('CommandRival');
        $owner->joinedAt = $opponent->joinedAt = $clock->now()->modify('-30 days');
        $owner->recoveryProtectedUntil = $clock->now()->modify('+1 day');
        foreach ([$home, $target] as $colony) {
            $this->prepareColony($colony);
        }
        $diplomacy = $container->get(DiplomacyService::class);
        $diplomacy->create($owner, 'Command Squadron', 'CMS');
        $diplomacy->create($opponent, 'Rival Squadron', 'RVS');
        $guild = $this->em->getRepository(Guild::class)->findOneBy(['leader' => $owner]);
        $rivals = $this->em->getRepository(Guild::class)->findOneBy(['leader' => $opponent]);
        $diplomacy->relation($owner, $rivals->id, 'enemies');
        $this->knowSystem($owner, $target);
        $halls = GuildHallFixture::enable($container);
        $hall = $halls->contribute($owner, $guild->id, $home->id, 0, ['hydrogen' => 32]);
        $hall = $halls->place($owner, $guild->id, $home->solarSystem->id, $hall->revision);
        $command = new GuildHallBuilding();
        $command->hall = $hall;
        $command->slug = GuildHallBuilding::COMMAND;
        $command->level = 1;
        $materials = new GuildHallStock();
        $materials->hall = $hall;
        $materials->materials = ['hydrogen' => 1000000];
        $this->em->persist($command);
        $this->em->persist($materials);
        $this->em->flush();
        $fleet = $this->stationFleet($owner, $home, $hall, $clock);
        $fleetId = $fleet->id;

        $targetId = (string) $target->id;
        $client->loginUser($owner->player);
        $page = $client->request('GET', '/guildes/hall');
        self::assertResponseIsSuccessful();
        $page = $client->click($page->filter('#hall-directory-overview a[href$="/installations/command"]')->link());
        self::assertResponseIsSuccessful();
        $page = $client->click($page->selectLink('Ouvrir les plans de guerre')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Plans de guerre');
        self::assertSelectorTextContains('#command-open-plans + p', 'Aucun plan');

        $owner = $this->em->find(PlayerUniverse::class, $owner->id);
        $free = $container->get(\App\Repository\GameRepository::class)->planets($owner->universe, null, true);
        $otherColony = array_values(array_filter($free, static fn (Planet $planet): bool => !$planet->npcPlanet))[0];
        $otherColony->acquireBy($owner, $clock->now());
        $this->em->flush();
        $page = $client->request('GET', '/guildes/hall/installations/depot');
        $menu = $page->filter('[data-live-region="colony-selector"] form')->form();
        $client->submit($menu, ['colony' => (string) $otherColony->id]);
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#hall-convoy-origin option[value="'.$otherColony->id.'"][selected]');
        $page = $client->request('GET', '/guildes/hall/centre');
        $form = $page->selectButton('Créer un plan pour cette cible')->form(['target' => $targetId]);
        $client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $opened = $this->em->getRepository(GuildCommandPlan::class)->findOneBy(['hallId' => $hall->id]);
        self::assertInstanceOf(GuildCommandPlan::class, $opened);
        self::assertSame((int) $targetId, $opened->targetColonyId);
        $planning = $container->get(\App\Service\Guild\GuildCommandPlanning::class);
        $owner = $this->em->find(PlayerUniverse::class, $owner->id);
        for ($i = 0; $i < 30; ++$i) {
            $planning->open($owner, $guild->id, $hall->id, (int) $targetId, bin2hex(random_bytes(16)));
        }
        $page = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#command-selected-plan', 'Plan #'.$opened->id);
        self::assertCount(30, $page->filter('#command-open-plans + ul li'));
        $page = $client->click($page->selectLink('Page suivante')->link());
        self::assertCount(1, $page->filter('#command-open-plans + ul li'));
        $client->click($page->filter('#command-open-plans + ul a')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#command-selected-plan', 'Plan #'.$opened->id);
        self::assertSelectorNotExists('button[value="launch"]');

        $page = $client->getCrawler();
        $client->submit($page->filter('button[value="consent"]')->form());
        self::assertResponseStatusCodeSame(303);
        $page = $client->followRedirect();
        self::assertSelectorExists('button[value="withdraw"]');
        $fleet = $this->em->find(Fleet::class, $fleetId);
        self::assertSame('hall_stationed', $fleet->status);

        $client->submit($page->filter('button[value="review"]')->form([
            'fleets' => [(string) $fleet->id], 'speed' => '100',
        ]));
        self::assertResponseStatusCodeSame(303);
        $page = $client->followRedirect();
        self::assertSelectorExists('button[value="launch"]');
        self::assertSelectorTextContains('section[aria-labelledby="command-selected-plan"]', 'Attaques de guilde disponibles contre ce joueur avant cette sortie : 6');
        $fleet = $this->em->find(Fleet::class, $fleetId);
        self::assertSame('hall_stationed', $fleet->status);
        $confirmation = $page->filter('button[value="launch"]')->form();
        $client->submit($confirmation);
        self::assertResponseStatusCodeSame(303);
        $fleet = $this->em->find(Fleet::class, $fleetId);
        $opened = $this->em->find(GuildCommandPlan::class, $opened->id);
        self::assertSame(GuildCommandSortieDeparture::MISSION, $fleet->mission);
        self::assertNull($fleet->playerUniverse->recoveryProtectedUntil);
        self::assertSame('traveling', $fleet->status);
        self::assertSame((int) $targetId, $fleet->destination?->id);
        self::assertNotNull($opened->launchedAt);
        $military = $this->em->getRepository(OutboxMessage::class);
        self::assertSame(1, $military->count(['kind' => OutboxMessage::HALL_FLEET, 'targetId' => $fleet->id, 'token' => $fleet->dispatchToken]));
        $client->submit($confirmation);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $military->count(['kind' => OutboxMessage::HALL_FLEET, 'targetId' => $fleet->id, 'token' => $fleet->dispatchToken]));

        $quota = $container->get(\App\Service\Combat\AttackQuota::class);
        self::assertSame(['personal' => 2, 'guild' => 5], $quota->forPilot($fleet->playerUniverse, $target->owner));

        $outbound = new FleetArrived($fleet->id, $fleet->dispatchToken);
        $clock->modify($fleet->arrivalAt->format(DATE_ATOM));
        $handler = $container->get(FleetArrivedHandler::class);
        $handler($outbound);
        $handler($outbound);
        $entry = $this->em->getRepository(\App\Entity\AttackCommitment::class)->findOneBy(['fleetId' => $fleetId]);
        self::assertSame($clock->now()->getTimestamp(), $entry?->impactAt?->getTimestamp());
        self::assertSame(['personal' => 2, 'guild' => 5], $quota->forPilot($fleet->playerUniverse, $target->owner));

        $client->request('GET', '/guildes/hall/centre?plan='.$opened->id);
        self::assertResponseStatusCodeSame(404);

        $open = $this->em->getRepository(GuildCommandPlan::class)->findOneBy(['hallId' => $hall->id, 'launchedAt' => null]);
        [$member] = $this->participant('CommandCrew');
        $crew = new \App\Entity\GuildMember($clock->now());
        $crew->playerUniverse = $member;
        $crew->guild = $this->em->find(Guild::class, $guild->id);
        $this->em->persist($crew);
        $this->em->flush();
        $client->loginUser($member->player);
        $client->request('GET', '/guildes/hall/centre?plan='.$open->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#command-selected-plan', 'Plan #'.$open->id);
        self::assertSelectorNotExists('button[value="open"]');
        self::assertSelectorNotExists('button[value="review"]');

        // Avec son propre Centre construit, l’officier rival ne peut pas ouvrir le plan de la première guilde.
        $opponent = $this->em->find(PlayerUniverse::class, $opponent->id);
        $rivalHall = $halls->contribute($opponent, $rivals->id, $target->id, 0, ['hydrogen' => 32]);
        // Le tirage des planètes mères peut placer les deux joueurs dans le même système.
        $rivalSystem = $target->solarSystem;
        if ($rivalSystem->id === $home->solarSystem->id) {
            $rivalSystemId = $this->em->getConnection()->fetchOne(
                'SELECT s.id FROM solar_system s WHERE s.galaxy_id = ? AND s.id <> ?'
                . ' AND NOT EXISTS (SELECT 1 FROM planet p WHERE p.solar_system_id = s.id AND p.position = 0)'
                . ' ORDER BY s.id LIMIT 1',
                [$home->solarSystem->galaxy->id, $home->solarSystem->id],
            );
            self::assertNotFalse($rivalSystemId);
            $rivalSystem = $this->em->find(\App\Entity\SolarSystem::class, (int) $rivalSystemId);
            $discovery = $this->em->getRepository(PlayerDiscovery::class)->findOneBy(['playerUniverse' => $opponent, 'solarSystem' => $rivalSystem]);
            if ($discovery === null) {
                $discovery = new PlayerDiscovery();
                $discovery->playerUniverse = $opponent;
                $discovery->solarSystem = $rivalSystem;
                $this->em->persist($discovery);
                $this->em->flush();
            }
        }
        $rivalHall = $halls->place($opponent, $rivals->id, $rivalSystem->id, $rivalHall->revision);
        $command = new GuildHallBuilding();
        $command->hall = $rivalHall;
        $command->slug = GuildHallBuilding::COMMAND;
        $command->level = 1;
        $this->em->persist($command);
        $this->em->flush();
        $client->loginUser($opponent->player);
        $client->request('GET', '/guildes/hall/centre');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/guildes/hall/centre?plan='.$open->id);
        self::assertResponseStatusCodeSame(404);

        $open = $this->em->find(GuildCommandPlan::class, $open->id);
        $open->closedAt = $clock->now();
        $this->em->flush();
        $client->loginUser($member->player);
        $client->request('GET', '/guildes/hall/centre?plan='.$open->id);
        self::assertResponseStatusCodeSame(404);
    }

    private function prepareColony(Planet $colony): void
    {
        $mine = $this->em->getRepository(PlanetBuilding::class)->findOneBy([
            'planet' => $colony, 'slug' => 'mine_metal', 'tier' => 'basic',
        ]) ?? new PlanetBuilding();
        $mine->planet = $colony;
        $mine->slug = 'mine_metal';
        $mine->tier = 'basic';
        $mine->level = 30;
        $this->em->persist($mine);
        $this->em->flush();
    }

    private function stationFleet(PlayerUniverse $owner, Planet $home, GuildHall $hall, MockClock $clock): Fleet
    {
        $idle = $this->em->getRepository(Fleet::class)->findOneBy([
            'playerUniverse' => $owner, 'homePlanet' => $home, 'status' => 'idle',
        ]) ?? new Fleet();
        $idle->playerUniverse = $owner;
        $idle->homePlanet = $home;
        $ship = $this->em->getRepository(FleetShip::class)->findOneBy([
            'fleet' => $idle, 'slug' => 'fighter', 'tier' => 'basic',
        ]) ?? new FleetShip();
        $ship->fleet = $idle;
        $ship->slug = 'fighter';
        $ship->tier = 'basic';
        $ship->quantity = 3;
        $this->em->persist($idle);
        $this->em->persist($ship);
        $this->em->flush();
        $service = self::getContainer()->get(GuildHallConvoyDeparture::class);
        $selection = ['fighter' => ['basic' => 3]];
        $quote = $service->preview($owner, $hall->guild->id, $hall->id, $home->id, $selection, 1.0, [], commandStation: true);
        $convoy = $service->send(
            $owner, $hall->guild->id, $hall->id, $home->id, $selection, 1.0,
            [], str_repeat('c', 32), $quote['fingerprint'], commandStation: true,
        );
        self::assertNotNull($convoy);
        $clock->sleep($convoy->fleet->travelSeconds + 1);
        $receiver = self::getContainer()->get(FleetArrivedHandler::class);
        $receiver(new FleetArrived($convoy->fleet->id, $convoy->outboundToken));
        $this->em->refresh($convoy->fleet);
        self::assertSame('hall_stationed', $convoy->fleet->status);

        return $convoy->fleet;
    }

    /** @return array{PlayerUniverse, Planet} */
    private function participant(string $name): array
    {
        $container = self::getContainer();
        $data = new RegistrationData();
        $data->email = strtolower($name).'@example.test';
        $data->username = $name;
        $data->plainPassword = bin2hex(random_bytes(16)).'Aa!';
        $player = $container->get(RegistrationService::class)->register($data);
        $player->emailVerifiedAt = new \DateTimeImmutable('-1 minute');
        $this->em->flush();
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $container->get(UniverseService::class)->select($player, $universe->id);
        $membership = $player->currentPlayerUniverse;

        return [$membership, $this->em->getRepository(Planet::class)->findOneBy(['owner' => $membership])];
    }

    private function knowSystem(PlayerUniverse $member, Planet $target): void
    {
        $where = ['playerUniverse' => $member, 'solarSystem' => $target->solarSystem];
        if ($this->em->getRepository(PlayerDiscovery::class)->findOneBy($where) !== null) {
            return;
        }
        $known = new PlayerDiscovery();
        $known->playerUniverse = $member;
        $known->solarSystem = $target->solarSystem;
        $this->em->persist($known);
        $this->em->flush();
    }
}
