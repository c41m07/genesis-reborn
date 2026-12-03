<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use App\Entity\{Planet, PlayerUniverse};
use App\Kernel;
use App\Service\Market\MarketConvoys;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

$input = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->set('clock', new MockClock($input['now']));
$em = $container->get(EntityManagerInterface::class);
$connection = $em->getConnection();
$params = $connection->getParams();
if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
    throw new RuntimeException('Base de recette non isolée.');
}
$actor = $em->find(PlayerUniverse::class, $input['member']);
$planet = isset($input['planet']) ? $em->find(Planet::class, $input['planet']) : null;
$convoys = $container->get(MarketConvoys::class);
file_put_contents($input['ready'], (string) $connection->fetchOne('SELECT CONNECTION_ID()'));
$deadline = microtime(true) + 15;
while (!is_file($input['barrier'])) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Barrière non libérée.');
    }
    usleep(10000);
}
try {
    if (isset($input['offer'])) {
        $container->get(\App\Service\Market\PlayerMarket::class)->order($actor, $input['key'], 'purchase', 'metal', 5, '', $input['offer']);
    } else {
        $convoys->depart($actor, $planet, $input['quote'], $input['key']);
    }
    echo "accepted\n";
} catch (DomainException $error) {
    echo $error->getMessage()."\n";
}
