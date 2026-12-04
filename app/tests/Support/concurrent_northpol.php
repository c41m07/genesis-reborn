<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use App\Kernel;
use App\Message\{FleetArrived, NorthpolWaveDue};
use App\MessageHandler\{FleetArrivedHandler, NorthpolWaveDueHandler};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(EntityManagerInterface::class)->getConnection();
$params = $connection->getParams();
if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
    throw new RuntimeException('Base de recette non isolée.');
}
$clock = new MockClock($argv[1]);
$container->set('clock', $clock);
echo 'connection='.$connection->fetchOne('SELECT CONNECTION_ID()')."\n";
flush();
if ($argv[2] === 'withdraw') {
    $member = $container->get(EntityManagerInterface::class)->find(\App\Entity\PlayerUniverse::class, (int) $argv[3]);
    $container->get(\App\Service\Boost\ResourceBoxUseService::class)->withdraw(
        $member, (int) $argv[4], (int) $argv[5], $argv[6], ['metal' => '291'],
    );
    return;
}
if ($argv[2] === 'move-calendar') {
    $em = $container->get(EntityManagerInterface::class);
    $edition = $em->find(\App\Entity\NorthpolEdition::class, (int) $argv[3]);
    $actor = $em->find(\App\Entity\Player::class, (int) $argv[4]);
    try {
        $container->get(\App\Service\Northpol\NorthpolPublishedCalendar::class)->move($actor, $edition, $argv[5], $argv[6]);
        throw new RuntimeException('Le calendrier ne devait pas changer après le départ.');
    } catch (DomainException $error) {
        if (!str_contains($error->getMessage(), 'Une flotte a été engagée')) {
            throw $error;
        }
        echo "engagement détecté\n";
    }

    return;
}
match ($argv[2]) {
    'wave' => $container->get(NorthpolWaveDueHandler::class)(new NorthpolWaveDue((int) $argv[3], $argv[4])),
    'expiry' => $container->get(FleetArrivedHandler::class)(new FleetArrived((int) $argv[3], $argv[4])),
};
