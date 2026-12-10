<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\{AdventEdition, Fleet, Galaxy, Planet, Player, PlayerUniverse, SolarSystem, Universe};
use App\Message\{AdventCaptureDue, FleetArrived, QueueItemFinished};
use App\Service\Operations\Failure\FailureLedger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\{ErrorDetailsStamp, RedeliveryStamp, SentToFailureTransportStamp};

final class AdminFailedTaskTest extends WebTestCase
{
    public function testReadOnlyDiagnosisPermissionsAndIndividualDecisions(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'genesis-reborn.localhost']);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        if ($db->getDatabase() !== 'genesis_v2_test' || $db->getParams()['host'] !== 'database-test') {
            throw new \LogicException('Une base de test dédiée est requise.');
        }
        $schema = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);
        $admin = new Player();
        $admin->username = 'RegistreAdmin';
        $admin->email = 'registre-admin@example.test';
        $admin->password = 'unused';
        $admin->roles = ['ROLE_ADMIN'];
        $player = new Player();
        $player->username = 'RegistreJoueur';
        $player->email = 'registre-joueur@example.test';
        $player->password = 'unused';
        $u = new Universe();
        $u->name = $u->slug = 'registre';
        $member = new PlayerUniverse();
        $member->player = $player;
        $member->universe = $u;
        $member->joinedAt = new \DateTimeImmutable('-1 day');
        $galaxy = new Galaxy();
        $galaxy->universe = $u;
        $galaxy->name = 'Test';
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $system->name = 'Test';
        $system->coordX = $system->coordY = 1;
        $planet = new Planet();
        $planet->solarSystem = $system;
        $planet->name = 'Test';
        $planet->position = 1;
        $fleet = new Fleet();
        $fleet->playerUniverse = $member;
        $fleet->homePlanet = $planet;
        $fleet->status = 'completed';
        $fleet->dispatchToken = 'PRIVATE-SYNTHETIC';
        $edition = new AdventEdition();
        $edition->season = 2035;
        $edition->name = 'Test';
        $edition->plan = 'consolidated';
        $edition->doors = [];
        $edition->startsAt = $edition->publishedAt = new \DateTimeImmutable('-1 hour');
        $edition->closesAt = new \DateTimeImmutable('+1 hour');
        $edition->cohortCapturedAt = new \DateTimeImmutable();
        foreach ([$admin, $player, $u, $member, $galaxy, $system, $planet, $fleet, $edition] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $ledger = self::getContainer()->get(FailureLedger::class);
        foreach ([new FleetArrived($fleet->id, $fleet->dispatchToken), new AdventCaptureDue($edition->id, true),
            new QueueItemFinished(91, 'PRIVATE-SYNTHETIC')] as $message) {
            $ledger->record(new Envelope($message, [new SentToFailureTransportStamp('async'), new RedeliveryStamp(5),
                new ErrorDetailsStamp(\TypeError::class, 0, 'PRIVATE-SYNTHETIC'), new RedeliveryStamp(0)]));
        }
        $url = '/admin/exploitation/messages-en-echec';
        $client->request('GET', $url);
        self::assertResponseRedirects('http://genesis-reborn.localhost/connexion');
        $client->loginUser($player);
        $client->request('GET', $url);
        self::assertResponseRedirects('/acces-refuse');
        $fleetTask = $db->fetchOne("SELECT id FROM failed_task WHERE message_type = 'FleetArrived'");
        $paris = new Player();
        $paris->username = 'RegistreParis';
        $paris->email = 'registre-paris@example.test';
        $paris->password = 'unused';
        $paris->roles = ['ROLE_ADMIN'];
        $paris->preferences = ['timezone' => 'Europe/Paris'];
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($paris);
        $em->flush();
        $db->update('player', ['preferences' => '{"timezone":"America/New_York"}'], ['id' => $admin->id]);
        $db->update('failed_task', ['failed_at' => '2026-03-29 21:59:59'], ['id' => $fleetTask]);
        $client->loginUser($paris);
        $period = '?from=2026-03-29&until=2026-03-29&type=FleetArrived';
        $local = $client->request('GET', $url.$period);
        self::assertStringContainsString('29/03/2026 23:59:59', $local->text());
        $db->update('failed_task', ['failed_at' => '2026-03-29 22:00:00'], ['id' => $fleetTask]);
        self::assertCount(0, $client->request('GET', $url.$period)->filter('article'));
        $client->loginUser($admin);
        $local = $client->request('GET', $url.$period);
        self::assertStringContainsString('29/03/2026 18:00:00', $local->text());
        self::assertSame('2026-03-29 22:00:00', $db->fetchOne('SELECT failed_at FROM failed_task WHERE id = ?', [$fleetTask]));
        $client->loginUser($player);
        $retryUrl = $url.'/'.$fleetTask.'/retry';
        $client->request('POST', $retryUrl);
        self::assertResponseRedirects('/acces-refuse');
        $client->loginUser($admin);
        $before = $db->fetchAllAssociative('SELECT * FROM failed_task ORDER BY id');
        $first = $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $first->filter('article'));
        self::assertStringContainsString('Mission terminée', $first->text());
        self::assertStringContainsString('Relevé déjà enregistré', $first->text());
        self::assertStringContainsString('Diagnostic indisponible', $first->text());
        self::assertStringNotContainsString('PRIVATE-SYNTHETIC', $client->getResponse()->getContent());
        self::assertSame($before, $db->fetchAllAssociative('SELECT * FROM failed_task ORDER BY id'));
        $client->request('GET', $retryUrl);
        self::assertResponseStatusCodeSame(405);
        $client->request('POST', $retryUrl, ['_token' => 'bad']);
        self::assertResponseRedirects('/acces-refuse');
        $db->update('fleet', ['status' => 'traveling', 'arrival_at' => '2000-01-01', 'dispatch_token' => 'changed'], ['id' => $fleet->id]);
        $db->update('advent_edition', ['cohort_captured_at' => null, 'closes_at' => '2000-01-01'], ['id' => $edition->id]);
        $page = $client->request('GET', $url);
        self::assertStringContainsString('Édition fermée', $page->text());
        self::assertStringContainsString('Jeton remplacé', $page->text());
        $db->update('fleet', ['dispatch_token' => ''], ['id' => $fleet->id]);
        $db->update('failed_task', ['token_hash' => hash('sha256', '')], ['id' => $fleetTask]);
        $page = $client->request('GET', $url.'?type=FleetArrived');
        self::assertStringContainsString('À vérifier', $page->text());
        self::assertCount(0, $page->selectButton('Retenter le message #'.$fleetTask));
        $db->update('failed_task', ['token_hash' => hash('sha256', $fleet->dispatchToken)], ['id' => $fleetTask]);
        $db->update('fleet', ['dispatch_token' => $fleet->dispatchToken], ['id' => $fleet->id]);
        $page = $client->request('GET', $url.'?type=FleetArrived&status=pending&source=async&reference='.$fleet->id);
        self::assertCount(1, $page->filter('article'));
        $retryForm = $page->selectButton('Retenter le message #'.$fleetTask)->form();
        // La mission se termine entre le GET et le POST.
        $db->update('fleet', ['status' => 'completed'], ['id' => $fleet->id]);
        $client->submit($retryForm);
        self::assertResponseRedirects($url, 303);
        self::assertSame('pending', $db->fetchOne('SELECT status FROM failed_task WHERE id = ?', [$fleetTask]));
        $page = $client->request('GET', $url.'?type=FleetArrived');
        $archive = $page->selectButton('Archiver')->form();
        $client->submit($archive);
        self::assertSame('pending', $db->fetchOne('SELECT status FROM failed_task WHERE id = ?', [$fleetTask]));
        $archive['confirmed']->tick();
        $archive['reason']->select('obsolete');
        $client->submit($archive);
        $client->submit($archive);
        self::assertSame('archived', $db->fetchOne('SELECT status FROM failed_task WHERE id = ?', [$fleetTask]));
        self::assertNull($db->fetchOne('SELECT sealed_message FROM failed_task WHERE id = ?', [$fleetTask]));
        self::assertSame(1, (int) $db->fetchOne("SELECT COUNT(*) FROM admin_audit_log WHERE actor_id = ? AND target_type = 'failed_task'
            AND target_id = ? AND JSON_VALUE(details, '$.reason') = 'Tâche obsolète'", [$admin->id, $fleetTask]));
        self::assertSame('completed', $db->fetchOne('SELECT status FROM fleet WHERE id = ?', [$fleet->id]));
        $page = $client->request('GET', $url.'?status=archived');
        self::assertCount(1, $page->filter('article'));
        self::assertStringContainsString('Au retrait · Obsolète · Mission terminée', $page->text());
    }
}
