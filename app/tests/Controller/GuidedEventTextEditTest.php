<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{AdminAuditLog, GameEvent, Planet, PlanetResource, Player, Universe};
use App\Service\Colony\ResourceService;
use App\Service\Event\GameEventService;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class GuidedEventTextEditTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private MockClock $clock;
    private Player $admin;

    protected function setUp(): void
    {
        $this->client = self::createClient(['environment' => 'test'], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }

        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        // Le modèle de liste emploie aussi date() de Twig (horloge système).
        $tomorrow = new \DateTimeImmutable('tomorrow 12:00', new \DateTimeZone('UTC'));
        $this->clock = new MockClock($tomorrow);
        self::getContainer()->set('clock', $this->clock);
        self::getContainer()->get(UniverseImporter::class)->import();
        $this->admin = $this->register('GuideAdmin', ['ROLE_ADMIN']);
    }

    public function testListsAndEditsOngoingVoraclysWithoutOverwritingWorkerState(): void
    {
        $event = $this->event('special', [
            'voraclys' => ['phase' => 'resting', 'phase_token' => 'test-phase-1', 'health_pct' => 80.25],
            'voraclys_rules' => ['max_health' => 123456789, 'breath' => 20],
        ]);
        $path = '/admin/events/'.$event->id.'/edit';

        $this->client->loginUser($this->admin);
        $list = $this->client->request('GET', '/admin/events');
        self::assertResponseIsSuccessful();
        $link = $list->selectLink('Modifier le texte de Événement de recette')->link();
        $page = $this->client->click($link);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="starts_at"], select[name="status"], input[name="percentage"]');

        $form = $page->selectButton('Enregistrer le texte')->form()->getPhpValues();
        $event = $this->em->find(GameEvent::class, $event->id);
        $event->parameters['voraclys']['phase_token'] = 'test-phase-2';
        $event->parameters['voraclys']['health_pct'] = 66.5;
        $this->em->flush();
        $expectedParameters = $event->parameters;
        $expectedUniverse = $event->universe->id;
        $expectedStart = $event->startsAt->getTimestamp();
        $expectedEnd = $event->endsAt->getTimestamp();
        $id = $event->id;

        $submitted = array_replace($form, [
            'name' => 'Correction de Voraclys',
            'description' => 'Nouvelle description',
            'type' => 'announcement',
            'status' => 'cancelled',
            'visible' => '0',
            'universe_id' => '0',
            'starts_at' => '2030-01-01',
            'ends_at' => '2030-01-02',
            'parameters' => ['voraclys' => ['phase' => 'defeated']],
        ]);
        $this->client->request('POST', $path, $submitted);
        self::assertResponseRedirects('/admin/events', 303);
        $this->assertText($id, 'Correction de Voraclys', 'Nouvelle description');
        $saved = $this->em->find(GameEvent::class, $id);
        self::assertSame($expectedParameters, $saved->parameters);
        self::assertSame($expectedStart, $saved->startsAt->getTimestamp());
        self::assertSame($expectedEnd, $saved->endsAt->getTimestamp());
        self::assertSame($expectedUniverse, $saved->universe->id);
        self::assertSame('special', $saved->type);
        self::assertSame('active', $saved->status);
        self::assertTrue($saved->visibleToPlayers);

        $this->client->request('POST', $path, $submitted);
        self::assertResponseRedirects('/admin/events', 303);
        $this->client->request('POST', $path, array_replace($submitted, ['name' => 'Texte concurrent']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le texte a changé');
        $this->assertText($id, 'Correction de Voraclys', 'Nouvelle description');
        $logs = $this->em->getRepository(AdminAuditLog::class)->findBy(['action' => 'game_event_updated', 'targetId' => $id]);
        self::assertCount(1, $logs);
        self::assertSame($this->admin->id, $logs[0]->actor->id);
        self::assertSame([
            'editorial' => true,
            'previous_name' => 'Événement de recette',
            'name' => 'Correction de Voraclys',
            'description_changed' => true,
        ], $logs[0]->details);

        $this->client->request('POST', $path, array_replace($submitted, ['_token' => 'invalid']));
        self::assertResponseRedirects('/acces-refuse');
    }

    public function testRejectsOrdinaryUserAndIneligibleEventsButAllowsCurrentPlannedBonus(): void
    {
        $this->client->loginUser($this->admin);
        $bonus = $this->event('production_bonus', ['percentage' => 50], 'planned');
        $this->client->request('GET', '/admin/events/'.$bonus->id.'/edit');
        self::assertResponseIsSuccessful();

        $hidden = $this->event('announcement');
        $hidden->visibleToPlayers = false;
        $this->em->flush();
        $fixtures = [
            $hidden,
            $this->event('announcement', ['challenge_id' => 1]),
            $this->event('announcement', ['archived_at' => '2026-11-17T11:45:00Z']),
            $this->event('announcement', [], 'draft'),
            $this->event('announcement', [], 'cancelled'),
            $this->event('announcement', [], 'finished'),
            $this->event('announcement', [], 'planned', '+1 hour', '+2 hours'),
            $this->event('announcement', [], 'active', '-2 hours', '-1 hour'),
            $this->event('special', ['voraclys' => ['phase' => 'devoured']]),
        ];
        foreach ($fixtures as $event) {
            $this->client->request('GET', '/admin/events/'.$event->id.'/edit');
            self::assertResponseRedirects('/acces-refuse');
        }

        $this->client->loginUser($this->register('GuidePlayer', []));
        $this->client->request('GET', '/admin/events/'.$bonus->id.'/edit');
        self::assertResponseRedirects('/acces-refuse');
    }

    #[TestWith(['cancel'])]
    #[TestWith(['retirer'])]
    public function testProductionEditKeepsEachEarnedRateForAnUnsynchronizedColony(string $action): void
    {
        $membership = $this->admin->currentPlayerUniverse;
        $planet = $this->em->getRepository(Planet::class)->findOneBy(['owner' => $membership]);
        $stock = $this->em->getRepository(PlanetResource::class)->findOneBy(['planet' => $planet, 'resourceType' => 'metal']);
        $planetId = $planet->id;
        $stockId = $stock->id;
        $universeId = $membership->universe->id;
        $start = $this->clock->now();
        $stock->currentStock = 100.0;
        $stock->lastUpdatedAt = $start;
        $this->em->flush();
        $ordinaryRate = self::getContainer()->get(ResourceService::class)->snapshot($planet)['metal']['rate'];
        self::assertGreaterThan(0, $ordinaryRate);

        $event = $this->event('production_bonus', ['percentage' => 50.0], 'planned', '+1 minute', '+1 hour');
        $id = $event->id;
        $path = '/admin/events/'.$id;
        $this->clock->sleep(360);
        $this->client->loginUser($this->admin);
        $form = $this->client->request('GET', $path.'/edit')->selectButton('Enregistrer le bonus')->form()->getPhpValues();
        $local = new \DateTimeZone($form['time_basis']);
        $end = $this->clock->now()->modify('+15 minutes');
        $submitted = array_replace($form, [
            'percentage' => '125',
            'ends_at' => $end->setTimezone($local)->format('Y-m-d\TH:i'),
            'reason' => 'Modification de recette.',
            'confirmed' => '1',
            'universe_id' => '0',
            'starts_at' => '2025-01-01T10:00',
            'status' => 'active',
        ]);
        $past = $this->clock->now()->modify('-1 minute')->setTimezone($local)->format('Y-m-d\TH:i');
        $this->client->request('POST', $path.'/bonus', array_replace($submitted, ['ends_at' => $past]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'La date de fin doit rester à venir.');
        $this->client->request('POST', $path.'/bonus', array_replace($submitted, ['confirmed' => '0']));
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $path.'/bonus', $submitted);
        self::assertResponseRedirects('/admin/events', 303);
        $this->client->request('POST', $path.'/bonus', array_replace($submitted, ['percentage' => '200']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Les réglages du bonus ont changé');
        $this->client->request('POST', $path.'/bonus', $submitted);
        self::assertResponseRedirects('/admin/events', 303);

        $event = $this->em->find(GameEvent::class, $id);
        self::assertSame($start->modify('+1 minute')->getTimestamp(), $event->startsAt->getTimestamp());
        self::assertSame($end->getTimestamp(), $event->endsAt->getTimestamp());
        self::assertSame($universeId, $event->universe->id);
        self::assertSame('planned', $event->status);
        self::assertTrue($event->visibleToPlayers);
        self::assertCount(1, $event->parameters['production_history']);
        self::assertCount(1, $this->em->getRepository(AdminAuditLog::class)->findBy(['action' => 'game_event_updated', 'targetId' => $id]));
        $events = self::getContainer()->get(GameEventService::class);
        $world = $this->em->find(Universe::class, $universeId);
        $other = new Universe();
        $other->id = $universeId + 1;
        self::assertSame(1.0, $events->productionMultiplier($world, $start));
        self::assertSame(1.5, $events->productionMultiplier($world, $start->modify('+359 seconds')));
        self::assertSame(2.25, $events->productionMultiplier($world, $start->modify('+360 seconds')));
        self::assertSame(1.0, $events->productionMultiplier($world, $end));
        self::assertSame(1.0, $events->productionMultiplier($other, $start->modify('+360 seconds')));

        $this->clock->sleep(300);
        $stop = $this->client->request('GET', '/admin/events')->filter('form[action="'.$path.'/'.$action.'"]')->form();
        $stop['reason'] = 'Contrôle des crédits acquis.';
        $stop['confirmed']->tick();
        $this->client->submit($stop);
        self::assertResponseRedirects('/admin/events');
        $this->client->submit($stop);
        self::assertResponseRedirects('/admin/events');

        $this->clock->sleep(120);
        $event = $this->em->find(GameEvent::class, $id);
        $world = $this->em->find(Universe::class, $universeId);
        self::assertSame('cancelled', $event->status);
        self::assertSame($action === 'retirer', isset($event->parameters['archived_at']));
        self::assertCount(2, $event->parameters['production_history']);
        self::assertSame(1.5, $events->productionMultiplier($world, $start->modify('+359 seconds')));
        self::assertSame(2.25, $events->productionMultiplier($world, $start->modify('+659 seconds')));
        self::assertSame(1.0, $events->productionMultiplier($world, $start->modify('+660 seconds')));
        $stock = $this->em->find(PlanetResource::class, $stockId);
        $planet = $this->em->find(Planet::class, $planetId);
        self::assertSame($start->getTimestamp(), $stock->lastUpdatedAt->getTimestamp());
        $earned = 100 + (60 + 300 * 1.5 + 300 * 2.25 + 120) * $ordinaryRate;
        $resources = self::getContainer()->get(ResourceService::class);
        self::assertEqualsWithDelta($earned, $resources->materialize($planet)['metal']->currentStock, 0.001);
        $this->em->flush();
        $this->em->clear();
        $planet = $this->em->find(Planet::class, $planetId);
        self::assertEqualsWithDelta($earned, $resources->materialize($planet)['metal']->currentStock, 0.001);
    }

    private function event(
        string $type,
        array $parameters = [],
        string $status = 'active',
        string $starts = '-1 hour',
        string $ends = '+1 hour',
    ): GameEvent {
        $event = new GameEvent();
        $event->name = 'Événement de recette';
        $event->description = 'Description publiée';
        $event->type = $type;
        $event->status = $status;
        $event->startsAt = $this->clock->now()->modify($starts);
        $event->endsAt = $this->clock->now()->modify($ends);
        $event->parameters = $parameters + ['guided_key' => 'guide-test'];
        $event->universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $event->visibleToPlayers = true;
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function register(string $username, array $roles): Player
    {
        $data = new RegistrationData();
        $data->email = strtolower($username).'@example.test';
        $data->username = $username;
        $data->plainPassword = bin2hex(random_bytes(16)).'aA1!';
        $player = self::getContainer()->get(RegistrationService::class)->register($data);
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        self::getContainer()->get(UniverseService::class)->select($player, $universe->id);
        $player->roles = $roles;
        $player->emailVerifiedAt = $this->clock->now();
        $this->em->flush();

        return $player;
    }

    private function assertText(int $id, string $name, string $description): void
    {
        $event = $this->em->find(GameEvent::class, $id);
        $this->em->refresh($event);
        self::assertSame($name, $event->name);
        self::assertSame($description, $event->description);
    }
}
