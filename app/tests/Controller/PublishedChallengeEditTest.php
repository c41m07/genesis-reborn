<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{AdminAuditLog, BoostEvent, BoostEventContribution, GameEvent, Player, PlayerBoost, Universe};
use App\Service\Boost\BoostEventService;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

final class PublishedChallengeEditTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Player $player;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->client = static::createClient(['environment' => 'test'], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $params = $this->em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base de test non isolée.');
        }
        $schema = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $this->clock = new MockClock('2026-10-12T12:00:00Z');
        static::getContainer()->set('clock', $this->clock);
        static::getContainer()->get(UniverseImporter::class)->import();
        $data = new RegistrationData();
        $data->email = 'events-ui@example.test';
        $data->username = 'EventsUI';
        $data->plainPassword = bin2hex(random_bytes(16)).'aA1!';
        $this->player = static::getContainer()->get(RegistrationService::class)->register($data);
        $universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        static::getContainer()->get(UniverseService::class)->select($this->player, $universe->id);
        $this->player->roles = ['ROLE_ADMIN'];
        $this->player->emailVerifiedAt = $this->clock->now();
        $this->em->flush();
        $this->client->loginUser($this->player);
    }

    public function testGuidedChallengeKeepsAnnouncementContributionAndRewardThroughExtension(): void
    {
        $event = $this->event(true, 'active');
        $announcement = $this->announcement($event);
        $id = $event->id;
        $announcementId = $announcement->id;
        $before = $event->endsAt;
        $scheduledAt = $event->scheduledAt;
        $reward = $event->configuration['reward'];
        $member = $this->player->currentPlayerUniverse;
        $memberId = $member->id;
        $worker = self::getContainer()->get(BoostEventService::class);
        self::assertSame(1, $worker->recordTransportDelivery($member, 10, 5));
        $path = '/admin/defis/'.$id;
        $form = $this->client->request('GET', $path)->selectButton('Enregistrer l’occurrence')->form()->getPhpValues();
        $zone = new \DateTimeZone($form['time_basis']);
        $member = $this->em->find(\App\Entity\PlayerUniverse::class, $memberId);
        self::assertSame(1, $worker->recordTransportDelivery($member, 12, 2));
        $extended = $before->modify('+30 minutes');
        $request = array_replace($form, [
            'name' => 'Défi corrigé',
            'description' => 'Message mis à jour.',
            'ends_at' => $extended->setTimezone($zone)->format('Y-m-d\TH:i'),
            'reason' => 'Délai supplémentaire.',
            'confirmed' => '1',
            'universe' => '0',
            'global_goal' => '999999',
            'reward' => ['kind' => 'cosmetics'],
        ]);
        $tooEarly = $before->modify('-1 minute')->setTimezone($zone)->format('Y-m-d\TH:i');
        $this->client->request('POST', $path.'/modifier', array_replace($request, ['ends_at' => $tooEarly]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'La fin ne peut qu’être repoussée');
        $this->client->request('POST', $path.'/modifier', array_replace($request, ['confirmed' => '0']));
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $path.'/modifier', $request);
        self::assertResponseRedirects($path, 303);
        $this->client->request('POST', $path.'/modifier', array_replace($request, ['description' => 'Édition périmée']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Le défi a changé');
        $this->client->request('POST', $path.'/modifier', $request);
        self::assertResponseRedirects($path, 303);

        $event = $this->em->find(BoostEvent::class, $id);
        $announcement = $this->em->find(GameEvent::class, $announcementId);
        self::assertSame($reward, $event->configuration['reward']);
        self::assertSame(7.0, $event->totalContribution);
        self::assertSame(3, $event->configuration['minimum_contribution']);
        self::assertSame(5.0, $event->globalGoal);
        self::assertSame($scheduledAt->getTimestamp(), $event->scheduledAt->getTimestamp());
        self::assertSame($extended->getTimestamp(), $event->endsAt->getTimestamp());
        self::assertSame($extended->getTimestamp(), $announcement->endsAt->getTimestamp());
        self::assertSame('Défi corrigé', $announcement->name);
        self::assertSame("Message mis à jour.\nDéfi collectif : Fret. Récompense par participant éligible : un boost.", $announcement->description);
        self::assertCount(1, $this->em->getRepository(AdminAuditLog::class)->findBy(['action' => 'boost_event_edited', 'targetId' => $id]));
        self::assertSame($event->universe->id, $announcement->universe->id);

        $this->clock->sleep($before->getTimestamp() - $this->clock->now()->getTimestamp());
        self::assertSame(0, $worker->tick()['closed']);
        $member = $this->em->find(\App\Entity\PlayerUniverse::class, $memberId);
        self::assertSame(1, $worker->recordTransportDelivery($member, 11, 1));
        self::assertSame(0, $worker->recordTransportDelivery($member, 11, 1));
        $this->clock->sleep($extended->getTimestamp() - $before->getTimestamp());
        self::assertSame(1, $worker->tick()['closed']);
        self::assertSame(0, $worker->tick()['closed']);
        self::assertCount(3, $this->em->getRepository(BoostEventContribution::class)->findBy(['event' => $event]));
        self::assertCount(1, $this->em->getRepository(PlayerBoost::class)->findBy(['sourceKey' => 'event-'.$event->eventKey.'-player-'.$memberId]));
        $this->client->request('POST', $path.'/modifier', $request);
        self::assertResponseRedirects('/acces-refuse');
    }

    public function testWeeklyOccurrenceCanOnlyEditCopyWithoutChangingOccurrenceOrModel(): void
    {
        foreach (['scheduled', 'active'] as $status) {
            $event = $this->event(false, $status);
            $id = $event->id;
            $end = $event->endsAt?->getTimestamp();
            $universeId = $event->universe->id;
            $settings = $event->universe->gameSettings;
            $key = $event->eventKey;
            $duration = $event->durationSeconds;
            $path = '/admin/defis/'.$id;
            $page = $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('input[name="ends_at"]');
            $form = $page->selectButton('Enregistrer l’occurrence')->form()->getPhpValues();
            $request = array_replace($form, ['name' => 'Rotation corrigée', 'description' => 'Nouvelle description',
                'reason' => 'Correction de texte', 'confirmed' => '1']);
            $this->client->request('POST', $path.'/modifier', array_replace($request, ['ends_at' => '2026-10-15T12:00']));
            self::assertResponseStatusCodeSame(422);
            $this->client->request('POST', $path.'/modifier', array_replace($request, ['_token' => 'invalid']));
            self::assertResponseRedirects('/acces-refuse');
            $this->client->request('POST', $path.'/modifier', $request);
            self::assertResponseRedirects($path, 303);

            $event = $this->em->find(BoostEvent::class, $id);
            self::assertSame($key, $event->eventKey);
            self::assertSame($end, $event->endsAt?->getTimestamp());
            self::assertSame($duration, $event->durationSeconds);
            self::assertSame('top3', $event->rewardMode);
            self::assertSame($status, $event->status);
            self::assertSame($universeId, $event->universe->id);
            self::assertSame($settings, $event->universe->gameSettings);
            self::assertSame('Rotation corrigée', $event->configuration['name']);
        }
    }

    public function testInconsistentAnnouncementDoesNotAllowPartialEdit(): void
    {
        $event = $this->event(true, 'scheduled');
        // Mal rattachée : l’annonce n’offre pas le même calendrier que le défi.
        $announcement = $this->announcement($event);
        $announcement->endsAt = $announcement->endsAt->modify('+5 minutes');
        $this->em->flush();
        $path = '/admin/defis/'.$event->id;
        $form = $this->client->request('GET', $path)->selectButton('Enregistrer l’occurrence')->form()->getPhpValues();
        $this->client->request('POST', $path.'/modifier', array_replace($form, ['name' => 'Refuser cette modification',
            'reason' => 'Recette cohérence', 'confirmed' => '1']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'L’annonce liée est manquante ou incohérente');
        $event = $this->em->find(BoostEvent::class, $event->id);
        self::assertSame('Occurrence de recette', $event->configuration['name']);
        self::assertCount(0, $this->em->getRepository(AdminAuditLog::class)->findBy(['action' => 'boost_event_edited']));
    }

    private function event(bool $guided, string $status): BoostEvent
    {
        $event = new BoostEvent();
        $event->eventKey = ($guided ? 'guided-' : 'weekly-20261012-u1-').$status;
        $event->templateKey = 'transport';
        $event->universe = $this->em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
        $event->status = $status;
        $event->configuration = ['name' => 'Occurrence de recette', 'description' => 'Avant.',
            'reward' => ['kind' => 'boost']] + ($guided ? ['guided' => true, 'minimum_contribution' => 3] : ['weekly' => true]);
        $event->format = 'collective';
        $event->rewardMode = $guided ? 'all_contributors' : 'top3';
        $event->globalGoal = 5.0;
        $event->contributionMetric = 'freight_delivered';
        $event->durationSeconds = 3600;
        $event->scheduledAt = $this->clock->now()->modify($status === 'active' ? '-30 minutes' : '+30 minutes');
        $event->startedAt = $status === 'active' ? $event->scheduledAt : null;
        $event->endsAt = $guided || $status === 'active' ? $event->scheduledAt->modify('+1 hour') : null;
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function announcement(BoostEvent $event): GameEvent
    {
        $announcement = new GameEvent();
        $announcement->name = $event->configuration['name'];
        $announcement->description = "Avant.\nDéfi collectif : Fret. Récompense par participant éligible : un boost.";
        $announcement->type = 'announcement';
        $announcement->status = 'planned';
        $announcement->startsAt = $event->scheduledAt;
        $announcement->endsAt = $event->endsAt;
        $announcement->universe = $event->universe;
        $announcement->parameters = ['challenge_id' => $event->id, 'guided_key' => 'guide-test'];
        $announcement->visibleToPlayers = true;
        $this->em->persist($announcement);
        $this->em->flush();

        return $announcement;
    }
}
