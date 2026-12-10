<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Player;
use App\Entity\RegistrationTermsAcceptance;
use App\Service\Player\RegistrationTerms;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RegistrationTermsTest extends WebTestCase
{
    public function testAgeInformationIsVisibleBeforeActivation(): void
    {
        $client = self::createClient();
        $client->request('GET', '/inscription');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', '15 ans');
        self::assertSelectorNotExists('form input[type="checkbox"]');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyThePublishedVersionCanBeAcceptedAndRecorded(): void
    {
        $_SERVER['REGISTRATION_TERMS_VERSION'] = $_ENV['REGISTRATION_TERMS_VERSION'] = RegistrationTerms::VERSION;
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $params = $em->getConnection()->getParams();
        if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
            throw new \RuntimeException('Base isolée requise.');
        }
        $schema = new SchemaTool($em);
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $schema->dropSchema($metadata);
        $schema->createSchema($metadata);

        $client->request('GET', '/cgu');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Version '.RegistrationTerms::VERSION);
        self::assertSelectorTextContains('#compte + p', '15 ans');

        $crawler = $client->request('GET', '/inscription');
        $field = 'registration[acceptedTerms][]';
        self::assertCount(1, $crawler->filter('form a[href="/cgu"]'));
        self::assertCount(1, $crawler->filter('input[type="checkbox"][required]:not([checked])'));
        $form = $crawler->selectButton('Créer mon compte')->form([
            'registration[email]' => 'terms@example.test',
            'registration[username]' => 'TermsCommander',
            'registration[plainPassword][first]' => 'New-Password-2026',
            'registration[plainPassword][second]' => 'New-Password-2026',
        ]);
        $values = $form->getPhpValues();
        $client->request('POST', '/inscription', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Acceptez les CGU');
        $values['registration']['acceptedTerms'] = ['version-perimee'];
        $client->request('POST', '/inscription', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $em->getRepository(Player::class)->count([]));
        self::assertSame(0, $em->getRepository(RegistrationTermsAcceptance::class)->count([]));

        $values['registration']['acceptedTerms'] = [$crawler->filter('input[name="'.$field.'"]')->attr('value')];
        $before = time();
        $client->request('POST', '/inscription', $values);
        self::assertTrue($client->getResponse()->isRedirect());
        $receipt = self::getContainer()->get(EntityManagerInterface::class)->getRepository(RegistrationTermsAcceptance::class)->findOneBy([]);
        self::assertNotNull($receipt);
        self::assertSame('terms@example.test', $receipt->player->email);
        self::assertSame(RegistrationTerms::VERSION, $receipt->version);
        self::assertGreaterThanOrEqual($before, $receipt->acceptedAt->getTimestamp());
        self::assertLessThanOrEqual(time(), $receipt->acceptedAt->getTimestamp());
    }
}
