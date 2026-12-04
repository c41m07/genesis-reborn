<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

use App\Entity\{AdventEdition, Planet, Player, PlayerUniverse};
use App\Kernel;
use App\Service\Advent\{AdventCohortCapture, AdventParticipation, AdventRewards};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

$input = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->set('clock', new MockClock($input['when'].'Z'));
$em = $container->get(EntityManagerInterface::class);
$connection = $em->getConnection();
$params = $connection->getParams();
if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
    throw new RuntimeException('Base de recette non isolée.');
}
if (($input['action'] ?? 'open') === 'capture') {
    try {
        $container->get(AdventCohortCapture::class)->capture($input['edition']);
        echo "captured\n";
    } catch (DomainException $error) {
        if (!str_contains($error->getMessage(), 'Un compte est en cours de modification')) {
            throw $error;
        }
        echo "deferred\n";
    }
    return;
}

$player = $em->find(Player::class, $input['player']);
$membership = $em->find(PlayerUniverse::class, $input['membership']);
$planet = isset($input['planet']) ? $em->find(Planet::class, $input['planet']) : null;
$edition = $em->find(AdventEdition::class, $input['edition']);
file_put_contents($input['ready'], (string) $connection->fetchOne('SELECT CONNECTION_ID()'));
$deadline = microtime(true) + 10;
while (!is_file($input['go'])) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('Barrière de recette non libérée.');
    }
    usleep(10000);
}

if (($input['action'] ?? 'open') === 'bind') {
    try {
        $container->get(AdventParticipation::class)->bind($player, $membership, $edition);
        echo "bound\n";
    } catch (DomainException $error) {
        if ($error->getMessage() !== 'Votre univers actif ne peut pas être retenu pour cette édition.') {
            throw $error;
        }
        echo "stale\n";
    }
    return;
}

$service = $container->get(AdventRewards::class);
echo $service->open($player, $membership, $planet, $edition, $input['door'] ?? 1, $input['choice'],
    reservationOnly: $input['reservation'] ?? false, offerRevision: $input['offerRevision'] ?? 0)['state']."\n";
