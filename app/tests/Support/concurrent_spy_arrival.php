<?php

require dirname(__DIR__).'/bootstrap.php';

use App\Kernel;
use App\Service\Fleet\EspionageMissionRandom;
use App\Tests\Support\FixedEspionageRandom;
use App\Message\FleetArrived;
use App\MessageHandler\FleetArrivedHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

[, $fleet, $token, $now, $seed, $barrier] = $argv;
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(EntityManagerInterface::class)->getConnection();
$params = $connection->getParams();
if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
    throw new RuntimeException('Base de recette non isolée.');
}
$container->set('clock', new MockClock($now));
$random = new FixedEspionageRandom((int) $seed);
$container->set(EspionageMissionRandom::class, $random);
$handler = $container->get(FleetArrivedHandler::class);
echo "ready\n";
flush();
$deadline = microtime(true) + 20;
while (!is_file($barrier)) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Délai de synchronisation dépassé.');
    }
    usleep(10000);
}
$handler(new FleetArrived((int) $fleet, $token));
echo $random->calls."\n";
