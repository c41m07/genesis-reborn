<?php

require dirname(__DIR__).'/bootstrap.php';

use App\Kernel;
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
$random = new Random\Randomizer(new Random\Engine\Mt19937((int) $seed));
$container->set(Random\Randomizer::class, $random);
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
// Le premier nombre encore disponible prouve aussi qu’un doublon n’a rien tiré.
echo $random->getInt(1, 100)."\n";
