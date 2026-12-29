<?php

use App\Kernel;
use App\Message\{FleetArrived, OccupationDue};
use App\MessageHandler\{FleetArrivedHandler, OccupationDueHandler};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__).'/bootstrap.php';

[$script, $kind, $id, $now] = $argv;
$kernel = new Kernel('test', true);
$kernel->boot();
$c = $kernel->getContainer()->get('test.service_container');
$db = $c->get(EntityManagerInterface::class)->getConnection();
if ($db->getParams()['host'] !== 'database-test' || $db->getDatabase() !== 'genesis_v2_test') {
    throw new RuntimeException('Base non isolée.');
}
$c->set('clock', new MockClock($now));
echo "ready\n";
flush();
$token = trim(fgets(STDIN));
if ($kind === 'fleet') {
    $c->get(FleetArrivedHandler::class)(new FleetArrived((int) $id, $token));
} else {
    $c->get(OccupationDueHandler::class)(new OccupationDue((int) $id, $token));
}
