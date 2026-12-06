<?php
declare(strict_types=1);

use App\Entity\Planet;
use App\Kernel;
use App\Service\Fleet\FleetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

require dirname(__DIR__).'/bootstrap.php';
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->set('clock', new MockClock($argv[1]));
$em = $container->get(EntityManagerInterface::class);
$db = $em->getConnection();
$params = $db->getParams();
if ($params['host'] !== 'database-test' || $params['dbname'] !== 'genesis_v2_test') {
    throw new RuntimeException('Base de recette isolée obligatoire.');
}
$origin = $em->find(Planet::class, (int) $argv[2]);
echo 'connection='.$db->fetchOne('SELECT CONNECTION_ID()')."\n";
flush();
try {
    $container->get(FleetService::class)->send($origin->owner, $origin, 'attack', (int) $argv[3], ['fighter' => 1], 1, [], $argv[4]);
} catch (DomainException $error) {
    if (!str_contains($error->getMessage(), 'Quota par guilde')) throw $error;
    exit(10);
}
