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
$clock = new MockClock($argv[1]);
if (isset($argv[4])) {
    // Le test déplace l’horloge pendant l’attente réelle du verrou de planète.
    $clock = new \Symfony\Component\Clock\Clock(new class($argv[4]) implements \Psr\Clock\ClockInterface {
        public function __construct(private string $path) {}
        public function now(): \DateTimeImmutable
        {
            return new \DateTimeImmutable(file_get_contents($this->path));
        }
    });
}
$container->set('clock', $clock);
echo 'connection='.$connection->fetchOne('SELECT CONNECTION_ID()')."\n";
flush();
$container->get(CombatEventDueHandler::class)(new CombatEventDue((int) $argv[2], $argv[3]));
