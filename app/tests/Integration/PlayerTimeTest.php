<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{PatchNote, Player};
use App\Service\Player\PlayerTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlayerTimeTest extends WebTestCase
{
    public function testSamePublicationStoredInUtcAndEditedInTwoTimezones(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        self::assertSame('database-test', $db->getParams()['host']);
        self::assertSame('genesis_v2_test', $db->getDatabase());
        $schema = new SchemaTool($em);
        $classes = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($classes);
        $schema->createSchema($classes);
        self::assertSame('+00:00', $db->fetchOne('SELECT @@session.time_zone'));
        $note = new PatchNote();
        $note->title = 'Relève de nuit';
        $note->status = 'published';
        $note->publishedAt = new \DateTimeImmutable('2026-03-29T04:30:00+02:00');
        $em->persist($note);
        $viewers = [];
        foreach (['Europe/Paris' => '2026-03-29T04:30', 'America/Toronto' => '2026-03-28T22:30'] as $zone => $expected) {
            $viewer = new Player();
            $viewer->username = str_replace('/', '-', $zone);
            $viewer->email = $viewer->username.'@example.test';
            $viewer->password = 'test';
            $viewer->roles = ['ROLE_ADMIN'];
            $viewer->preferences = ['timezone' => $zone];
            $viewers[$expected] = $viewer;
            $em->persist($viewer);
        }
        $em->flush();
        self::assertSame('2026-03-29 02:30:00', $db->fetchOne('SELECT published_at FROM patch_note WHERE id = ?', [$note->id]));
        $initialZone = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Honolulu');
            $em->clear();
            self::assertSame('2026-03-29T02:30:00+00:00', $em->find(PatchNote::class, $note->id)->publishedAt->format(DATE_ATOM));
            foreach ($viewers as $expected => $viewer) {
                $client->loginUser($viewer);
                $page = $client->request('GET', '/admin/patchnotes/'.$note->id);
                self::assertResponseIsSuccessful();
                self::assertSame($expected, $page->filter('input[name="publishedAt"]')->attr('value'));
                $page = $client->request('GET', '/patchnotes');
                self::assertResponseIsSuccessful();
                $day = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($expected, 0, 10));
                self::assertSame($day->format('d/m/Y'), $page->filter('.patchnote-card time')->text());
            }
        } finally {
            date_default_timezone_set($initialZone);
        }
    }

    public function testEditKeepsFirstOccurrenceOfRepeatedLocalMinute(): void
    {
        $viewer = new Player();
        $viewer->preferences = ['timezone' => 'Europe/Paris'];
        $request = new \Symfony\Component\HttpFoundation\Request(request: ['time_basis' => 'Europe/Paris']);
        $original = new \DateTimeImmutable('2026-10-25T00:30:42Z');
        $draft = PlayerTime::submitted($request, $viewer, ['start' => '2026-10-25T02:30'], ['start'], original: ['start' => $original]);
        self::assertSame('2026-10-25T00:30:42', $draft['start']);
    }

    public function testSkippedLocalTimeAtSpringTransitionIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        PlayerTime::convertFields(['start' => '2026-03-29T02:30'], ['start'], 'Europe/Paris', 'UTC');
    }
}
