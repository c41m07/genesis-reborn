<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{AllianceContract, Fleet, FleetFuelExpense, FleetShip, GameEvent, Notification, Planet, PlanetDefense, PlayerDiscovery, PlayerUniverse, ProfileCosmetic, Universe};
use App\Message\{FleetArrived, VoraclysDue};
use App\MessageHandler\{FleetArrivedHandler, VoraclysDueHandler};
use App\Service\Admin\{AdminEventRemovalService, VoraclysMechanicsEditor};
use App\Service\Event\GameEventService;
use App\Service\Notification\OutboxRelay;
use App\Service\Player\{ProfileCosmetics, RegistrationService};
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Service\Voraclys\{VoraclysHealth, VoraclysSorties};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

final class VoraclysHuntTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private MockClock $clock;
    private KernelBrowser $client;
    private GameEvent $event;
    private Planet $colony;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->catchExceptions(false);
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }
        $this->clock = new MockClock('2026-11-09T12:00:00Z');
        $container->set('clock', $this->clock);
        $tool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);
        $container->get(UniverseImporter::class)->import();
        $this->colony = $this->colony('Chasseur');
        $this->event = new GameEvent();
        $event = $this->event;
        $event->name = 'Voraclys';
        $event->type = 'special';
        $event->status = 'planned';
        $event->startsAt = $this->clock->now()->modify('-30 minutes');
        $event->endsAt = $this->clock->now()->modify('+1 minute');
        $event->visibleToPlayers = true;
        $event->universe = $this->colony->owner->universe;
        $event->parameters = ['guided_key' => 'edition', 'voraclys' => [
            'system' => $this->colony->solarSystem->id, 'galaxy' => $this->colony->solarSystem->galaxy->id, 'phase' => 'resting',
            'health' => 80, 'resting_since' => $this->clock->now()->modify('-1 hour')->getTimestamp(),
            'rules' => ['max_health' => 1000000000, 'breath_percent' => 10, 'pursuit_hours' => 1, 'bite_hours' => 1,
                'stock_percent' => 25, 'rebuild_hours' => 1, 'first' => 'plunder', 'second' => 'mines',
                'third' => 'core', 'colony' => 'ravaged', 'repair' => 'free'],
        ]];
        $this->em->persist($event);
        $this->em->flush();
    }

    private function colony(string $name): Planet
    {
        $data = new RegistrationData();
        $data->email = strtolower($name).'@example.test';
        $data->username = $name;
        $data->plainPassword = 'A-test-password-2026';
        $player = self::getContainer()->get(RegistrationService::class)->register($data);
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player, $universe->id);
        return $this->em->getRepository(Planet::class)->findOneBy(['owner' => $player->currentPlayerUniverse]);
    }

    private function flight(Planet $home, int $count, ?Planet $defending = null, ?int $arrival = null): Fleet
    {
        $home = $this->em->find(Planet::class, $home->id);
        $defending = $defending ? $this->em->find(Planet::class, $defending->id) : null;
        $fleet = new Fleet();
        $fleet->playerUniverse = $home->owner;
        $fleet->homePlanet = $home;
        $fleet->destination = $defending;
        $fleet->destinationSystem = $this->colony->solarSystem;
        $fleet->mission = $defending ? VoraclysSorties::DEFEND : VoraclysSorties::ASSAULT;
        $fleet->status = 'traveling';
        $fleet->arrivalAt = $arrival ? new \DateTimeImmutable('@'.$arrival) : $this->clock->now();
        $fleet->departureAt = $fleet->arrivalAt->modify('-1 minute');
        $fleet->travelSeconds = 60;
        $fleet->orbitFuel = 7;
        $fleet->reservedFuel = 27;
        $fleet->cargo = ['hydrogen' => 27];
        $fleet->navigation = ['voraclys_event' => $this->event->id, 'voraclys_origin_acquisition' => $home->acquisitionKey()];
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
        $this->em->persist($fleet);
        $row = new FleetShip();
        $row->fleet = $fleet;
        $row->slug = 'fighter';
        $row->quantity = $count;
        $this->em->persist($row);
        $this->em->flush();
        return $fleet;
    }

    private function arrive(Fleet $fleet): void
    {
        self::getContainer()->get(FleetArrivedHandler::class)(new FleetArrived($fleet->id, $fleet->dispatchToken));
        $this->event = $this->em->find(GameEvent::class, $this->event->id);
        $this->colony = $this->em->find(Planet::class, $this->colony->id);
        $this->em->refresh($this->event);
    }

    private function advance(): array
    {
        $state = $this->event->parameters['voraclys'];
        self::assertIsInt($state['due']);
        $this->clock->sleep(max(0, $state['due'] - $this->clock->now()->getTimestamp()));
        $async = self::getContainer()->get('messenger.transport.async');
        $async->reset();
        self::getContainer()->get(OutboxRelay::class)->run();
        $messages = array_filter(array_map(static fn ($in) => $in->getMessage(), $async->getSent()),
            fn ($m) => $m instanceof VoraclysDue && $m->eventId === $this->event->id && $m->token === $state['token']);
        self::assertCount(1, $messages);
        $message = reset($messages);
        $worker = self::getContainer()->get(VoraclysDueHandler::class);
        $worker($message);
        $this->event = $this->em->find(GameEvent::class, $this->event->id);
        $this->colony = $this->em->find(Planet::class, $this->colony->id);
        $this->em->refresh($this->event);
        $after = $this->event->parameters;
        $worker($message);
        $this->event = $this->em->find(GameEvent::class, $this->event->id);
        $this->colony = $this->em->find(Planet::class, $this->colony->id);
        $this->em->refresh($this->event);
        self::assertSame($after, $this->event->parameters, 'Un message rejoué doit être sans effet.');
        return $after['voraclys'];
    }

    public function testPublishedVoraclysMechanicsAdminFormPreviewsAndExplicitlyKeepsAbsoluteHealth(): void
    {
        $service = self::getContainer()->get(VoraclysMechanicsEditor::class);
        $url = '/admin/events/'.$this->event->id.'/voraclys';
        $this->client->catchExceptions(true);
        $this->client->loginUser($this->colony->owner->player);
        $this->client->request('GET', $url);
        self::assertSame('/acces-refuse', $this->client->getResponse()->headers->get('Location'));

        $this->event->endsAt = $this->clock->now()->modify('+4 hours');
        $admin = $this->mechanicsAdmin();
        $twig = self::getContainer()->get('twig');
        // Conserver les formulaires réels, sans exiger la compilation des assets de la coque admin.
        $twig->setLoader(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['admin/layout.html.twig' => '{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>']),
            $twig->getLoader(),
        ]));
        $this->client->loginUser($admin);
        $edit = $this->client->request('GET', '/admin/events/'.$this->event->id.'/edit');
        $page = $this->client->click($edit->selectLink('Modifier les réglages de Voraclys')->link());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $form = $page->selectButton('Vérifier les réglages')->form([
            'mode' => 'current', 'basis' => 'absolute', 'reason' => 'Calibrage synthétique.',
            'rules[max_health]' => '2000000000', 'rules[breath_percent]' => '20', 'rules[recovery_percent_per_hour]' => '7',
        ]);
        $review = $this->client->submit($form);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Même nombre de PV', $review->filter('main')->text());
        self::assertSame(10, $service->view($this->event)['rules']['breath_percent']);
        $confirm = $review->selectButton('Confirmer la modification')->form(['confirmed' => '1']);
        $this->client->request('POST', $url, array_replace($confirm->getPhpValues(), ['_token' => 'forged']));
        self::assertSame('/acces-refuse', $this->client->getResponse()->headers->get('Location'));

        $this->client->submit($confirm);
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        $this->event = $this->em->find(GameEvent::class, $this->event->id);
        $state = $this->event->parameters['voraclys'];
        self::assertSame(20, $state['rules']['breath_percent']);
        self::assertSame(2_000_000_000, $state['rules']['max_health']);
        self::assertEqualsWithDelta(40.5, $state['health'], 0.000001);
        self::assertEqualsWithDelta(47.5, VoraclysHealth::at($state, $this->clock->now()->modify('+1 hour')), 0.000001);
        $signal = self::getContainer()->get(\App\Service\Voraclys\VoraclysRoaming::class)->signal($this->event, $this->clock->now());
        self::assertSame(7, $signal['recovery_percent_per_hour']);
        $this->client->submit($confirm);
        self::assertSame('/acces-refuse', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->em->getRepository(\App\Entity\AdminAuditLog::class)->count(['action' => 'voraclys_mechanics_edited']));
    }

    public function testUpcomingVoraclysHasADirectMechanicsLinkWithoutOpeningTheTextEditor(): void
    {
        $this->event->startsAt = $this->clock->now()->modify('+4 hours');
        $this->event->endsAt = $this->clock->now()->modify('+6 hours');
        $admin = $this->mechanicsAdmin();
        $id = $this->event->id;
        $twig = self::getContainer()->get('twig');
        $twig->setLoader(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['admin/layout.html.twig' => '{% block title %}{% endblock %}<main>{% block body %}{% endblock %}</main>']),
            $twig->getLoader(),
        ]));
        $this->client->catchExceptions(true);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/admin/events/'.$id.'/edit');
        self::assertSame('/acces-refuse', $this->client->getResponse()->headers->get('Location'));
        $list = $this->client->request('GET', '/admin/events');
        self::assertCount(0, $list->selectLink('Modifier le texte de Voraclys'));
        self::assertCount(1, $list->selectLink('Modifier les réglages de Voraclys'));
        $editor = $this->client->click($list->selectLink('Modifier les réglages de Voraclys')->link());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $editor->selectLink('Retour aux événements'));
        $setup = $editor->selectButton('Vérifier les réglages')->form([
            'mode' => 'current', 'basis' => 'percent', 'reason' => 'Apparition encore à venir.',
        ]);
        $review = $this->client->submit($setup);
        $this->client->submit($review->selectButton('Confirmer la modification')->form(['confirmed' => '1']));
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertSame('/admin/events', $this->client->getResponse()->headers->get('Location'));

        $this->clock->sleep(4 * 3600);
        $list = $this->client->request('GET', '/admin/events');
        self::assertCount(1, $list->selectLink('Modifier le texte de Voraclys'));
        self::assertCount(0, $list->selectLink('Modifier les réglages de Voraclys'));
    }

    public function testVoraclysPendingRulesApplyOnlyToFreshPatrolAfterAnUnchangedCocoon(): void
    {
        $this->event->endsAt = $this->clock->now()->modify('+2 days');
        $old = &$this->event->parameters['voraclys']['rules'];
        $old['third'] = 'cocoon';
        $old['cocoon_health'] = 1;
        $old['breath_percent'] = 100;
        $admin = $this->mechanicsAdmin();
        $this->arrive($this->flight($this->colony, 2));
        $service = self::getContainer()->get(VoraclysMechanicsEditor::class);
        $payload = $this->mechanicsInput($service, 'next', [
            'third' => 'feast', 'max_health' => 2_000_000_000, 'breath_percent' => 20, 'recovery_percent_per_hour' => 0,
        ]);
        $before = $this->event->parameters['voraclys'];
        $service->confirm($admin, $this->event, $payload, $service->preview($admin, $this->event, $payload));
        self::assertSame($before, array_diff_key($this->event->parameters['voraclys'], ['pending_mechanics' => true, 'mechanics_revision' => true]));
        self::assertEmpty($this->colony->voraclysDamage);

        for ($i = 0; $i < 25; ++$i) {
            $state = $this->advance();
            if ($state['phase'] === 'cocoon') {
                break;
            }
        }
        self::assertSame('cocoon', $state['phase']);
        self::assertSame(1, $state['rules']['cocoon_health']);
        self::assertSame(100, $state['rules']['breath_percent']);
        self::assertSame('cocoon', $state['rules']['third']);
        self::assertArrayNotHasKey('pending_mechanics', $state);
        self::assertArrayHasKey('cocoon', $this->colony->voraclysDamage[$this->event->id]);
        $patrol = $this->em->find(GameEvent::class, $state['next_patrol']);
        $next = $patrol->parameters['voraclys'];
        self::assertSame('feast', $next['rules']['third']);
        self::assertSame(20, $next['rules']['breath_percent']);
        self::assertSame(0, $next['rules']['recovery_percent_per_hour']);
        self::assertEqualsWithDelta(37.5, $next['health'], 0.000001);
        self::assertArrayNotHasKey('target', $next);
        self::assertArrayNotHasKey('token', $next);
    }

    public function testVoraclysEditingRejectsAnImmediateConfirmationWhenAFleetLeavesAfterPreview(): void
    {
        $admin = $this->mechanicsAdmin();
        $service = self::getContainer()->get(VoraclysMechanicsEditor::class);
        $payload = $this->mechanicsInput($service, 'current', ['breath_percent' => 20]);
        $preview = $service->preview($admin, $this->event, $payload);
        $this->flight($this->colony, 2, arrival: $this->clock->now()->getTimestamp() + 30);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('un effet ou une flotte existe');
        $service->confirm($admin, $this->event, $payload, $preview);
    }

    public function testAnUpcomingVoraclysCanMoveToAnotherKnownSiteButCannotOverlapAnAppearance(): void
    {
        $this->event->startsAt = $this->clock->now()->modify('+1 day');
        $this->event->endsAt = $this->clock->now()->modify('+25 hours');
        $admin = $this->mechanicsAdmin();
        $service = self::getContainer()->get(VoraclysMechanicsEditor::class);
        $systems = self::getContainer()->get(\App\Repository\GameRepository::class)->systems($this->event->universe);
        $site = current(array_filter($systems, fn ($system) => $system->id !== $this->colony->solarSystem->id));
        $payload = $this->mechanicsInput($service, 'current', []);
        $payload += [
            'change_calendar' => true, 'coordinates' => $site->galaxy->coordinateCode().':'.$site->number(),
            'starts_at' => '2026-11-10T18:00', 'ends_at' => '2026-11-10T20:00',
        ];
        $plan = $service->preview($admin, $this->event, $payload);
        $service->confirm($admin, $this->event, $payload, $plan);
        self::assertSame($site->id, $this->event->parameters['voraclys']['system']);
        self::assertSame('2026-11-10T18:00:00+00:00', $this->event->startsAt->format(DATE_ATOM));

        $second = new GameEvent();
        $second->name = 'Fenêtre occupée';
        $second->type = 'special';
        $second->status = 'planned';
        $second->visibleToPlayers = true;
        $second->universe = $this->event->universe;
        $second->startsAt = new \DateTimeImmutable('2026-11-11T12:00:00Z');
        $second->endsAt = new \DateTimeImmutable('2026-11-11T14:00:00Z');
        $second->parameters = $this->event->parameters;
        $this->em->persist($second);
        $this->em->flush();
        $payload['revision'] = $service->view($this->event)['revision'];
        $payload['starts_at'] = '2026-11-11T13:00';
        $payload['ends_at'] = '2026-11-11T15:00';
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('chevauche');
        $service->preview($admin, $this->event, $payload);
    }

    public function testVoraclysPendingRulesCanBeCancelledWithoutEditingTheCurrentPatrol(): void
    {
        $service = self::getContainer()->get(VoraclysMechanicsEditor::class);
        $admin = $this->mechanicsAdmin();
        $old = $this->event->parameters['voraclys']['rules'];
        $pending = $this->mechanicsInput($service, 'next', ['breath_percent' => 20]);
        $service->confirm($admin, $this->event, $pending, $service->preview($admin, $this->event, $pending));
        self::assertTrue($service->view($this->event)['pending']);

        $cancel = $this->mechanicsInput($service, 'cancel_next', []);
        $service->confirm($admin, $this->event, $cancel, $service->preview($admin, $this->event, $cancel));
        self::assertFalse($service->view($this->event)['pending']);
        self::assertSame($old, $this->event->parameters['voraclys']['rules']);
    }

    public function testHealthOnlyChangeInvalidatesThePlayerReviewWithoutInvalidatingItForAPendingChange(): void
    {
        $this->event->parameters['voraclys']['rules']['recovery_percent_per_hour'] = 1;
        $admin = $this->mechanicsAdmin();
        $service = self::getContainer()->get(VoraclysMechanicsEditor::class);
        $sorties = self::getContainer()->get(VoraclysSorties::class);
        $quote = [
            'movement_ships' => [], 'target' => $this->colony->solarSystem, 'composition' => [],
            'seconds' => 60, 'total_fuel' => 100, 'planet_fuel' => 100,
        ];
        $old = $sorties->review($this->event, $this->colony, $quote);
        $pending = $this->mechanicsInput($service, 'next', ['breath_percent' => 20]);
        $service->confirm($admin, $this->event, $pending, $service->preview($admin, $this->event, $pending));
        self::assertSame($old, $sorties->review($this->event, $this->colony, $quote));

        $current = $this->mechanicsInput($service, 'current', ['breath_percent' => 10]);
        $service->confirm($admin, $this->event, $current, $service->preview($admin, $this->event, $current));
        $fresh = $sorties->review($this->event, $this->colony, $quote);
        self::assertSame($old['rules'], $fresh['rules']);
        self::assertNotSame($old, $fresh);
        self::assertArrayHasKey('rules_revision', $fresh);
        self::assertFalse($service->view($this->event)['pending']);
    }

    private function mechanicsAdmin(): \App\Entity\Player
    {
        $admin = $this->colony->owner->player;
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();

        return $admin;
    }

    private function mechanicsInput(VoraclysMechanicsEditor $editor, string $mode, array $rules): array
    {
        $view = $editor->view($this->event);

        return ['revision' => $view['revision'], 'mode' => $mode, 'basis' => 'set_percent', 'health' => 37.5,
            'reason' => 'Nouveau barème synthétique.', 'rules' => array_replace($view['rules'], $rules)];
    }

    public function testLocalVisitEndsWithTheEventBeforeAnUnfinishedMigration(): void
    {
        $now = $this->clock->now();
        $colony = $this->colony;
        $event = $this->event;
        $roaming = self::getContainer()->get(\App\Service\Voraclys\VoraclysRoaming::class);
        $visits = $roaming->visitsFor($colony->owner, $now);
        self::assertCount(1, $visits);
        self::assertTrue($visits[0]['stationary']);
        self::assertSame($event->endsAt->getTimestamp(), $visits[0]['deadline']);
        $systems = self::getContainer()->get(\App\Repository\GameRepository::class)->systemIdsForRoaming($event->universe, $colony->solarSystem->galaxy->id);
        $index = array_search($colony->solarSystem->id, $systems, true);
        $event->parameters['voraclys']['system'] = $systems[($index + count($systems) - 1) % count($systems)];
        $event->startsAt = $now->modify('-65 minutes');
        $this->em->flush();
        self::assertSame([], $roaming->visitsFor($colony->owner, $now));
        $event->endsAt = $now->modify('+2 hours');
        $this->em->flush();
        $visits = $roaming->visitsFor($colony->owner, $now);
        self::assertCount(1, $visits);
        self::assertFalse($visits[0]['stationary']);
        self::assertSame($now->getTimestamp() + 300, $visits[0]['deadline']);
    }

    public function testMigrationIsSharedAndInvulnerableUntilTheNextSystem(): void
    {
        $event = $this->event;
        $event->startsAt = $this->clock->now()->modify('-3599 seconds');
        $event->endsAt = $this->clock->now()->modify('+4 hours');
        $this->em->flush();
        $roaming = self::getContainer()->get(\App\Service\Voraclys\VoraclysRoaming::class);
        $origin = $this->colony->solarSystem->id;
        $start = $roaming->at($event, $this->clock->now());
        self::assertSame($origin, $start['system']);
        self::assertSame($this->clock->now()->getTimestamp() + 1, $start['next_move']);
        $this->clock->sleep(1);
        $transit = $roaming->at($event, $this->clock->now());
        self::assertSame('migrating', $transit['phase']);
        self::assertNotSame($origin, $transit['system']);
        self::assertSame($origin, $transit['source_system']);
        self::assertSame(600, $transit['due'] - $transit['started_at']);
        $this->client->loginUser($this->colony->owner->player);
        $this->client->request('GET', '/evenements/voraclys/'.$event->id.'/flotte');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'invulnérable');
        self::assertSelectorNotExists('main form');
        try {
            self::getContainer()->get(VoraclysSorties::class)->destination($this->colony->owner, $this->colony, VoraclysSorties::ASSAULT, $event);
            self::fail('Un assaut a pu partir pendant le trajet.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('migration', $exception->getMessage());
        }
        $this->clock->sleep(599);
        self::assertSame('migrating', $roaming->at($event, $this->clock->now())['phase']);
        $miss = $this->flight($this->colony, 5);
        $next = $this->em->find(\App\Entity\SolarSystem::class, $transit['system']);
        $miss->destinationSystem = $next;
        $this->em->flush();
        $this->clock->sleep(1);
        $arrived = $roaming->at($event, $this->clock->now());
        self::assertSame('resting', $arrived['phase']);
        self::assertSame($next->id, $arrived['system']);
        self::assertSame($this->clock->now()->getTimestamp() + 3600, $arrived['next_move']);
        $hit = $this->flight($this->colony, 8);
        $hit->destinationSystem = $next;
        $this->em->flush();
        $oldToken = $hit->dispatchToken;
        $this->arrive($hit);
        $hit = $this->em->find(Fleet::class, $hit->id);
        self::assertSame('traveling', $hit->status);
        self::assertNotSame($oldToken, $hit->dispatchToken);
        $this->arrive($miss);
        self::assertSame('returning', $this->em->find(Fleet::class, $miss->id)->status);
        self::assertSame('resting', $this->event->parameters['voraclys']['phase']);
        $this->arrive($hit);
        self::assertSame($next->id, $this->event->parameters['voraclys']['contact_system']);
        self::assertSame('assault', $this->event->parameters['voraclys']['phase']);
        self::getContainer()->get(FleetArrivedHandler::class)(new FleetArrived($hit->id, $oldToken));
        $this->clock->sleep(4200);
        self::assertSame($next->id, $roaming->at($this->event, $this->clock->now())['system']);
    }

    public function testTwoRealArrivalsFreezeOneTargetAndTheThreeBitesSurviveTheAppearanceWindow(): void
    {
        $second = $this->colony('Escorte');
        $firstFlight = $this->flight($this->colony, 20);
        $secondFlight = $this->flight($second, 20);
        $this->race([$firstFlight, $secondFlight]);
        $this->event = $this->em->find(GameEvent::class, $this->event->id);
        $this->colony = $this->em->find(Planet::class, $this->colony->id);
        $this->em->refresh($this->event);
        $state = $this->event->parameters['voraclys'];
        self::assertCount(2, $state['fleets']);
        self::assertEquals(81, $state['health']);
        self::assertNull($state['resting_since']);
        for ($round = 1; $round <= 10; ++$round) {
            $state = $this->advance();
            self::assertSame($firstFlight->playerUniverse->id, $state['initiator']);
            self::assertSame($this->colony->id, $state['target']);
            self::assertSame($round, $state['round']);
        }
        self::assertSame('pursuit', $state['phase']);
        $reports = $this->em->getRepository(\App\Entity\VoraclysReport::class)->findBy(['appearanceId' => $this->event->id]);
        self::assertCount(2, $reports, 'Un rapport par commandant malgré le rejeu de chaque round.');
        foreach ($reports as $report) {
            self::assertSame('pursuit', $report->outcome);
            self::assertCount(10, $report->rounds);
            self::assertSame($state['losses'][$report->membership->id], array_sum(array_column($report->rounds, 'losses')));
            self::assertEqualsWithDelta($state['damage_attack'][$report->membership->id], array_sum(array_column($report->rounds, 'damage')), 0.00001);
            $reader = self::getContainer()->get(\App\Repository\VoraclysReportRepository::class);
            self::assertNotNull($reader->forReader($report->membership, $report->id));
            $peer = $report->membership->id === $second->owner->id ? $this->colony->owner : $second->owner;
            self::assertNull($reader->forReader($peer, $report->id));
        }
        $traffic = self::getContainer()->get(\App\Service\Fleet\FleetVisibility::class);
        $pursuits = static fn ($viewer) => array_values(array_filter($traffic->incoming($viewer),
            static fn (array $row) => $row['mission'] === 'voraclys_pursuit'));
        self::assertSame($this->colony->id, $pursuits($this->colony->owner)[0]['destinationPlanetId']);
        self::assertSame([], $pursuits($second->owner));
        self::assertGreaterThan(0, $state['losses'][$firstFlight->playerUniverse->id]);
        self::assertLessThan(81, $state['health']);
        $secondFlight = $this->em->find(Fleet::class, $secondFlight->id);
        self::assertSame('returning', $secondFlight->status);
        self::assertSame(0.0, $secondFlight->orbitFuel);
        self::assertSame(10.0, $secondFlight->reservedFuel);
        self::assertSame(1, $this->em->getRepository(FleetFuelExpense::class)->count(['fleetId' => $secondFlight->id, 'phase' => 'combat_orbit']));
        self::assertSame('siege', $this->advance()['phase']);
        self::assertSame([], $pursuits($this->colony->owner));
        for ($i = 0; $i < 38; ++$i) {
            $state = $this->advance();
            if ($state['phase'] === 'devoured') {
                break;
            }
        }
        self::assertSame('devoured', $state['phase']);
        self::assertSame(3, $state['bite']);
        self::assertArrayNotHasKey('next_patrol', $state, 'Pas de nouvelle patrouille après la fin du créneau.');
        $this->em->refresh($this->colony);
        self::assertSame('repair', $this->colony->voraclysDamage[$this->event->id]['stage']);
        self::assertSame(0, $this->em->getRepository(ProfileCosmetic::class)->count([]));
    }

    public function testEachRetaliationMatchesTheStoredCombatReport(): void
    {
        $this->event->parameters['voraclys']['rules']['fleet_attacks'] = \App\Service\Voraclys\VoraclysRules::FLEET_ATTACKS;
        $this->em->flush();
        $this->arrive($this->flight($this->colony, 200));
        for ($round = 1; $round <= 10; ++$round) {
            $this->advance();
        }
        $report = $this->em->getRepository(\App\Entity\VoraclysReport::class)->findOneBy(['appearanceId' => $this->event->id]);
        self::assertNotNull($report);
        self::assertSame(['tail', 'fangs', 'breath', 'tail', 'fangs', 'breath', 'tail', 'fangs', 'breath', 'tail'],
            array_column(array_column($report->rounds, 'retaliation'), 'kind'));
        self::assertSame([25, 12, 1, 25, 12, 1, 25, 12, 1, 25], array_column(array_column($report->rounds, 'retaliation'), 'hits'));
        self::assertSame([20, 18, 17, 15, 13, 12, 11, 10, 9, 8], array_column($report->rounds, 'losses'));
        $this->client->loginUser($this->colony->owner->player);
        $this->client->request('GET', '/rapports/voraclys/'.$report->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Fouet de queue · 25 coups');
        self::assertSelectorTextContains('main', 'Morsure des crocs violets · 12 coups');
        self::assertSelectorTextContains('main', 'Souffle du Léviathan · 1 coup');
    }

    private function openInterceptablePursuit(): int
    {
        $state = &$this->event->parameters['voraclys'];
        $state['rules']['interception'] = true;
        $state['rules']['fleet_attacks'] = \App\Service\Voraclys\VoraclysRules::FLEET_ATTACKS;
        $this->colony->name = 'Port confidentiel';
        $this->em->flush();
        $this->arrive($this->flight($this->colony, 1));
        $state = $this->advance();
        self::assertSame('pursuit', $state['phase']);
        return $state['impact_at'];
    }

    private function intercept(Planet $home, int $count): Fleet
    {
        $fleet = $this->flight($home, $count);
        $fleet->mission = VoraclysSorties::INTERCEPT;
        $this->em->flush();
        $this->arrive($fleet);
        return $fleet;
    }

    public function testPublicInterceptionKeepsImpactTimeDefendersAndColonyPrivate(): void
    {
        $impact = $this->openInterceptablePursuit();
        $outside = $this->colony('Intercepteur');
        $sorties = self::getContainer()->get(VoraclysSorties::class);
        self::assertNull($sorties->targetFor($outside->owner, $this->event));
        self::assertSame($this->colony->solarSystem->id, $sorties->destination($outside->owner, $outside, VoraclysSorties::INTERCEPT, $this->event)->id);
        $defender = $this->flight($this->colony, 50, $this->colony);
        $this->arrive($defender);
        $interceptor = $this->intercept($outside, 200);
        for ($round = 1; $round <= 10; ++$round) {
            $state = $this->advance();
            self::assertSame('pursuit', $state['phase']);
            self::assertSame($impact, $state['impact_at']);
            $signal = self::getContainer()->get(\App\Service\Voraclys\VoraclysRoaming::class)->signal($this->event, $this->clock->now());
            self::assertSame($impact, $signal['due']);
        }
        self::assertSame('returning', $this->em->find(Fleet::class, $interceptor->id)->status);
        self::assertSame('voraclys_engaged', $this->em->find(Fleet::class, $defender->id)->status);
        self::assertSame(50, $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $defender])->quantity);
        $reports = $this->em->getRepository(\App\Entity\VoraclysReport::class)->findBy(['phase' => 'pursuit']);
        self::assertCount(1, $reports);
        $report = $reports[0];
        self::assertSame($outside->owner->id, $report->membership->id);
        self::assertSame([0,0,20,0,0,18,0,0,17,0], array_column($report->rounds, 'losses'));
        self::assertGreaterThan(0, $state['damage_defense'][$outside->owner->id]);
        $this->client->loginUser($outside->owner->player);
        $this->client->request('GET', '/rapports/voraclys/'.$report->id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Interception de Voraclys');
        self::assertStringNotContainsString('Port confidentiel', $this->client->getResponse()->getContent());

        $this->clock->sleep($impact - $this->clock->now()->getTimestamp() - 180);
        $late = $this->intercept($outside, 200);
        $this->advance();
        $this->advance();
        $state = $this->advance();
        self::assertSame('siege', $state['phase']);
        self::assertSame(0, $state['round']);
        self::assertSame('returning', $this->em->find(Fleet::class, $late->id)->status);
        self::assertSame('voraclys_engaged', $this->em->find(Fleet::class, $defender->id)->status);
        $cut = $this->em->getRepository(\App\Entity\VoraclysReport::class)->findOneBy(['outcome' => 'impact']);
        self::assertCount(2, $cut->rounds);
        self::assertSame(0, array_sum(array_column($cut->rounds, 'losses')));
        self::assertSame('returning', $this->em->find(Fleet::class, $this->intercept($outside, 10)->id)->status);
        self::assertSame(1, $this->advance()['round']);
    }

    public function testVictoryWhileInterceptingSavesColonyAndRewardsTheOutsider(): void
    {
        $this->openInterceptablePursuit();
        $outside = $this->colony('Veilleur');
        $this->event->parameters['voraclys']['health'] = 0.000000001;
        $this->event->parameters['voraclys']['resting_since'] = $this->clock->now()->getTimestamp();
        $this->em->flush();
        $interceptor = $this->intercept($outside, 6000);
        $state = $this->advance();
        self::assertSame('defeated', $state['phase']);
        self::assertArrayNotHasKey('impact_at', $state);
        self::assertSame('returning', $this->em->find(Fleet::class, $interceptor->id)->status);
        self::assertSame(1, $this->em->getRepository(ProfileCosmetic::class)->count(['player' => $outside->owner->player, 'code' => 'voraclys_last_guard']));
    }

    /** Le verrou univers est retenu jusqu’à ce que deux connexions indépendantes attendent effectivement le FOR UPDATE. */
    private function race(array $flights): void
    {
        $db = $this->em->getConnection();
        $dir = sys_get_temp_dir().'/voraclys-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $workers = [];
        $db->beginTransaction();
        try {
            $db->fetchOne('SELECT id FROM universe WHERE id = ? FOR UPDATE', [$this->event->universe->id]);
            foreach ($flights as $i => $f) {
                $data = ['action' => 'fleet-arrival', 'fleet' => $f->id, 'token' => $f->dispatchToken, 'now' => $this->clock->now()->format(DATE_ATOM),
                    'ready' => $dir.'/'.$i, 'barrier' => $dir.'/go'];
                $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Support/concurrent_queue.php', json_encode($data, JSON_THROW_ON_ERROR)]);
                $worker->start();
                $workers[] = $worker;
            }
            $limit = microtime(true) + 15;
            do {
                $ready = glob($dir.'/[0-9]') ?: [];
                if (count($ready) === 2) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $limit);
            self::assertCount(2, $ready, implode(' ', array_map(static fn(Process $p) => $p->getErrorOutput(), $workers)));
            $ids = array_map('file_get_contents', $ready);
            touch($dir.'/go');
            do {
                $blocked = array_filter($db->fetchAllAssociative('SHOW FULL PROCESSLIST'),
                    static fn(array $r): bool => in_array($r['Id'], $ids) && str_contains(strtoupper($r['Info'] ?? ''), 'FOR UPDATE'));
                if (count($blocked) === 2) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $limit);
            self::assertCount(2, $blocked);
            $db->commit();
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            foreach ($workers as $worker) {
                $worker->stop();
            }
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }
    }

    public function testReliefAtTheBiteWinsAndOnlyRealContributorsReceiveTitles(): void
    {
        $this->colony->owner->player->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        $ally = $this->colony('Allie');
        $pact = new AllianceContract();
        $pact->playerA = $pact->proposer = $this->colony->owner;
        $pact->playerB = $ally->owner;
        $pact->status = 'accepted';
        $this->em->persist($pact);
        $discovery = $this->em->getRepository(PlayerDiscovery::class)->findOneBy(['playerUniverse' => $ally->owner, 'solarSystem' => $this->colony->solarSystem]);
        if (!$discovery) {
            $discovery = new PlayerDiscovery();
            $discovery->playerUniverse = $ally->owner;
            $discovery->solarSystem = $this->colony->solarSystem;
            $this->em->persist($discovery);
        }
        $this->em->flush();
        $this->arrive($this->flight($this->colony, 12));
        do {
            $state = $this->advance();
        } while ($state['phase'] === 'assault');
        self::assertGreaterThan(0, $state['damage_attack'][$this->colony->owner->id]);
        $state = $this->advance();
        while ($state['due'] < $state['bite_due']) {
            $state = $this->advance();
        }
        $defender = $this->flight($ally, 6000, $this->colony, $state['bite_due']);
        // Blessure de scénario : le dernier tir du secours suffira, même après la récupération hors combat.
        $this->event->parameters['voraclys']['health'] = 0.0000001;
        $this->event->parameters['voraclys']['resting_since'] = null;
        $this->em->flush();
        $deferred = $this->advance();
        self::assertSame(0, $deferred['bite']);
        self::assertSame($state['due'], $deferred['due']);
        $this->arrive($defender);
        $state = $this->advance();
        self::assertSame(0, $state['bite']);
        self::assertSame('defeated', $state['phase']);
        self::assertEqualsWithDelta(1.0, $state['damage_defense'][$ally->owner->id], 0.001);
        self::assertSame(10.0, $this->em->find(Fleet::class, $defender->id)->reservedFuel);
        self::assertSame(1, $this->em->getRepository(FleetFuelExpense::class)->count(['fleetId' => $defender->id, 'phase' => 'combat_orbit']));
        $cosmetics = self::getContainer()->get(ProfileCosmetics::class);
        self::assertArrayHasKey('voraclys_fangbreaker', $cosmetics->owned($this->colony->owner->player));
        self::assertArrayHasKey('voraclys_last_guard', $cosmetics->owned($ally->owner->player));
        self::assertArrayNotHasKey('voraclys_last_guard', $cosmetics->definitions());
        $report = $this->em->getRepository(Notification::class)->findOneBy(['recipient' => $ally->owner, 'journalKind' => 'combat'], ['id' => 'DESC']);
        self::assertStringContainsString('Garde du dernier rempart', $report->message);
        foreach (['voraclys_fangbreaker' => $this->colony->owner, 'voraclys_last_guard' => $ally->owner] as $code => $member) {
            $this->client->getCookieJar()->clear();
            $this->client->loginUser($member->player);
            $this->client->request('GET', '/hauts-faits');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('[aria-labelledby="achievement-news"]', ProfileCosmetics::VORACLYS_TITLES[$code]['label']);
            self::assertSame(0, self::getContainer()->get(\App\Service\Player\Achievements::class)->unread($member->player));
            $page = $this->client->request('GET', '/profil');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('input[value="'.$code.'"]');
            $this->client->request('POST', '/profil/cosmetiques', [
                '_token' => $page->filter('.profile-cosmetics input[name="_token"]')->attr('value'), 'equipped' => [$code],
            ]);
            self::assertResponseRedirects('/profil#profile-cosmetics', 303);
            $this->client->followRedirect();
            self::assertSelectorExists('input[value="'.$code.'"][checked]');
        }
    }

    /** @return array{array,array} État de la poursuite et état juste après la dernière morsure. */
    private function toThirdBite(string $third): array
    {
        $rules = &$this->event->parameters['voraclys']['rules'];
        $rules['third'] = $third;
        $rules['breath_percent'] = 100;
        $rules['moult_health_per_unit'] = $rules['cocoon_health'] = 1;
        $this->em->flush();
        $this->arrive($this->flight($this->colony, 2));
        $pursuit = null;
        for ($i = 0; $i < 25; ++$i) {
            $state = $this->advance();
            if ($state['phase'] === 'pursuit') {
                $pursuit = $state;
            }
            if ($state['bite'] === 3) {
                break;
            }
        }
        self::assertIsArray($pursuit);
        self::assertSame(in_array($third, ['moult', 'cocoon'], true) ? $third : 'devoured', $state['phase']);
        return [$pursuit, $state];
    }

    public static function thirdBites(): iterable
    {
        foreach (['feast', 'core', 'breath', 'moult', 'cocoon'] as $bite) {
            yield $bite => [$bite];
        }
    }

    #[DataProvider('thirdBites')]
    public function testSurvivingVoraclysResumesPatrolFromTheColonyOnce(string $bite): void
    {
        $this->event->endsAt = $this->clock->now()->modify('+2 days');
        [, $state] = $this->toThirdBite($bite);
        if ($bite === 'moult') {
            self::assertArrayNotHasKey('next_patrol', $state);
            self::assertSame($this->clock->now()->getTimestamp() + 600, $state['due']);
            $state = $this->advance();
        }
        self::assertIsInt($state['next_patrol']);
        $patrol = $this->em->find(GameEvent::class, $state['next_patrol']);
        $now = $this->clock->now();
        $newState = $patrol->parameters['voraclys'];
        self::assertEquals($this->event->endsAt, $patrol->endsAt);
        self::assertEquals($now, $patrol->startsAt);
        self::assertSame($this->event->id, $newState['previous_siege']);
        self::assertSame($this->colony->solarSystem->id, $newState['system']);
        self::assertSame($state['rules'], $newState['rules']);
        self::assertArrayNotHasKey('target', $newState);
        self::assertArrayNotHasKey('fleets', $newState);
        $successors = array_filter(
            $this->em->getRepository(GameEvent::class)->findBy(['universe' => $this->event->universe, 'type' => 'special']),
            fn (GameEvent $appearance): bool => ($appearance->parameters['voraclys']['previous_siege'] ?? null) === $this->event->id,
        );
        self::assertCount(1, $successors);
        $game = self::getContainer()->get(\App\Repository\GameRepository::class);
        $visible = array_column($game->activeVoraclys($this->colony->owner, $now), null, 'id');
        self::assertArrayHasKey($patrol->id, $visible);
        self::assertSame($bite === 'cocoon', isset($visible[$this->event->id]));

        $roaming = self::getContainer()->get(\App\Service\Voraclys\VoraclysRoaming::class);
        $departure = $roaming->signal($patrol, $now);
        self::assertSame('migrating', $departure['phase']);
        self::assertSame($this->colony->solarSystem->id, $departure['source_system']);
        self::assertSame($now->getTimestamp() + 600, $departure['due']);
        $arrived = $roaming->signal($patrol, $now->modify('+10 minutes'));
        self::assertSame('resting', $arrived['phase']);
        self::assertSame($departure['system'], $arrived['system']);
        self::assertEqualsWithDelta(min(100, $departure['health'] + 1 / 6), $arrived['health'], 0.000001);
        self::assertLessThan(100.0, $departure['health']);
        $this->em->refresh($this->colony);
        self::assertSame(3, $this->colony->voraclysDamage[$this->event->id]['bite']);

        if ($bite === 'cocoon') {
            self::assertSame('cocoon', $state['phase']);
            self::assertSame($this->colony->position, $roaming->signal($this->event, $now)['cocoon_orbit']);
            self::assertTrue($this->colony->voraclysDamage[$this->event->id]['cocoon']);
            return;
        }

        if ($bite === 'feast') {
            // Le vrai handler accepte le nouvel assaut après le transit et désigne son port,
            // sans reprendre les participants ni la colonie du siège précédent.
            $next = $this->colony('NouvelAssaillant');
            $oldId = $this->event->id;
            $this->event = $patrol;
            $this->clock->sleep(600);
            $flight = $this->flight($next, 2);
            $flight->destinationSystem = $this->em->find(\App\Entity\SolarSystem::class, $arrived['system']);
            $this->em->flush();
            $this->arrive($flight);
            self::assertSame('assault', $this->event->parameters['voraclys']['phase']);
            for ($round = 0; $round < 10; ++$round) {
                $pursuit = $this->advance();
                if ($pursuit['phase'] === 'pursuit') {
                    break;
                }
            }
            self::assertSame('pursuit', $pursuit['phase']);
            self::assertSame($next->id, $pursuit['target']);
            self::assertSame($this->colony->id, $this->em->find(GameEvent::class, $oldId)->parameters['voraclys']['target']);

            $old = $this->em->find(GameEvent::class, $oldId);
            $admin = $this->colony->owner->player;
            $admin->roles = ['ROLE_ADMIN'];
            $this->em->flush();
            self::getContainer()->get(GameEventService::class)->cancel($admin, $old->id, 'Arrêt de la chasse et de sa patrouille.', true);
            self::assertSame('cancelled', $this->event->status);
            self::assertSame('withdrawn', $this->advance()['phase']);
        }
    }

    public function testMoultHealsForTheEntireIdleSiegeBeforeAddingConsumedMaterials(): void
    {
        [$pursuit, $moult] = $this->toThirdBite('moult');
        $this->em->refresh($this->colony);
        $consumed = $this->colony->voraclysDamage[$this->event->id]['consumed'];
        self::assertGreaterThan(0, $consumed);
        $rest = ($this->clock->now()->getTimestamp() - $pursuit['resting_since']) / 3600;
        self::assertEqualsWithDelta(min(100, $pursuit['health'] + $rest + 100 * $consumed / $moult['rules']['max_health']), $moult['health'], 0.000001);
        self::assertSame('devoured', $this->advance()['phase']);
    }

    public function testCocoonStaysUntilReconquestAndGivesNoCombatTitle(): void
    {
        [, $cocoon] = $this->toThirdBite('cocoon');
        self::assertNull($cocoon['due']);
        $roaming = self::getContainer()->get(\App\Service\Voraclys\VoraclysRoaming::class);
        $signal = $roaming->signal($this->event, $this->clock->now());
        self::assertSame($this->colony->position, $signal['cocoon_orbit']);
        self::assertArrayNotHasKey('target', $signal);
        self::assertArrayNotHasKey('initiator', $signal);
        $this->arrive($this->flight($this->colony, 100, $this->colony));
        self::assertSame('devoured', $this->advance()['phase']);
        $this->em->refresh($this->colony);
        self::assertEmpty($this->colony->voraclysDamage[$this->event->id]['cocoon']);
        self::assertArrayNotHasKey('cocoon_orbit', $roaming->signal($this->event, $this->clock->now()));
        self::assertSame(0, $this->em->getRepository(ProfileCosmetic::class)->count([]));
    }

    public function testArchivingAnIdleCocoonAfterTheWindowUnblocksTheColony(): void
    {
        [, $cocoon] = $this->toThirdBite('cocoon');
        self::assertNull($cocoon['token']);
        $admin = $this->colony->owner->player;
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        self::assertFalse(self::getContainer()->get(AdminEventRemovalService::class)->remove($admin, $this->event, 'Retrait de cette apparition.'));
        self::assertSame('cancelled', $this->event->status);
        self::assertNotEmpty($this->event->parameters['archived_at']);
        self::assertSame('withdrawn', $this->advance()['phase']);
        $this->em->refresh($this->colony);
        self::assertEmpty($this->colony->voraclysDamage);
    }

    public function testAChangeOfOwnerWithdrawsVoraclysWithoutBitingTheNewColony(): void
    {
        $next = $this->colony('Successeur');
        $flight = $this->flight($this->colony, 15);
        $this->arrive($flight);
        $this->advance();
        $this->colony->acquireBy($this->em->find(PlayerUniverse::class, $next->owner->id), $this->clock->now());
        $this->em->flush();
        $state = $this->advance();
        self::assertSame('withdrawn', $state['phase']);
        self::assertSame(0, $state['bite']);
        $this->em->refresh($this->colony);
        self::assertEmpty($this->colony->voraclysDamage);
        $flight = $this->em->find(Fleet::class, $flight->id);
        self::assertSame('returning', $flight->status);
        self::assertGreaterThan(0, $this->em->getRepository(FleetShip::class)->findOneBy(['fleet' => $flight])->quantity);
    }

    public function testPlanetaryDefenseUsesBothTiersAndManualAwardsCannotGrantHuntTitles(): void
    {
        foreach (['basic', 'intermediate'] as $tier) {
            $turret = new PlanetDefense();
            $turret->planet = $this->colony;
            $turret->slug = 'ground_turret_anti_heavy';
            $turret->tier = $tier;
            $turret->quantity = 10;
            $this->em->persist($turret);
        }
        $this->event->parameters['voraclys']['rules']['breath_percent'] = 100;
        $this->em->flush();
        $this->arrive($this->flight($this->colony, 25));
        do {
            $state = $this->advance();
        } while ($state['phase'] === 'assault');
        self::assertSame(3, $state['round']);
        $this->advance();
        $this->event->parameters['voraclys']['health'] = 0.0000001;
        $this->em->flush();
        $state = $this->advance();
        self::assertSame('defeated', $state['phase']);
        self::assertEqualsWithDelta(1, $state['damage_defense'][$this->colony->owner->id], 0.0001);
        $cosmetics = self::getContainer()->get(ProfileCosmetics::class);
        $player = $this->colony->owner->player;
        $cosmetics->equip($player, ['voraclys_fangbreaker']);
        self::assertSame(['Brise-croc de Voraclys'], $cosmetics->display($player)['titles']);
        $this->expectException(\DomainException::class);
        $cosmetics->grantLocked($player, ['voraclys_last_guard'], $this->clock->now());
    }

    public function testCancellationBeyondEndOfAppearanceReleasesTheFleetAndColony(): void
    {
        $flight = $this->flight($this->colony, 15);
        $this->arrive($flight);
        $state = $this->advance();
        self::assertSame('assault', $state['phase']);
        $admin = $this->colony->owner->player;
        $admin->roles = ['ROLE_ADMIN'];
        $this->em->flush();
        self::getContainer()->get(GameEventService::class)->cancel($admin, $this->event->id, 'Annulation de la chasse synthétique.', true);
        $this->event = $this->em->find(GameEvent::class, $this->event->id);
        $this->colony = $this->em->find(Planet::class, $this->colony->id);
        $this->em->refresh($this->event);
        self::assertSame('withdrawn', $this->advance()['phase']);
        $flight = $this->em->find(Fleet::class, $flight->id);
        $this->em->refresh($this->colony);
        self::assertSame('returning', $flight->status);
        self::assertEmpty($this->colony->voraclysDamage);
    }
}
