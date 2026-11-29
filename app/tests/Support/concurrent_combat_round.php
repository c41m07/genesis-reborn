<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use App\Kernel;
use App\Message\CombatEventDue;
use App\MessageHandler\CombatEventDueHandler;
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
$container->set('clock', new MockClock($argv[1]));
echo 'connection='.$connection->fetchOne('SELECT CONNECTION_ID()')."\n";
flush();
$container->get(CombatEventDueHandler::class)(new CombatEventDue((int) $argv[2], $argv[3]));
