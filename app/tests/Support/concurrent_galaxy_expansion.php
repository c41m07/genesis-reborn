<?php

declare(strict_types=1);

use App\Entity\Player;
use App\Kernel;
use App\Service\Universe\{GalaxyExpansionPlan, UniverseExpansionService};
use Doctrine\ORM\EntityManagerInterface;

require dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$em = $container->get(EntityManagerInterface::class);
$db = $em->getConnection();
$params = $db->getParams();
if (($params['host'] ?? '') !== 'database-test' || ($params['dbname'] ?? '') !== 'genesis_v2_test') {
    throw new RuntimeException('Base de recette non isolée.');
}

$actor = $em->find(Player::class, (int) $argv[1]);
if (!$actor instanceof Player) {
    throw new RuntimeException('Administrateur de recette introuvable.');
}
$plan = new GalaxyExpansionPlan(...json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR));
$service = $container->get(UniverseExpansionService::class);
echo 'connection='.$db->fetchOne('SELECT CONNECTION_ID()')."\n";
try {
    $service->appendGalaxy($plan, $actor);
    echo "galaxie créée\n";
} catch (DomainException $error) {
    if (!str_contains($error->getMessage(), 'La carte a changé depuis cet aperçu.')) {
        throw $error;
    }
    echo "aperçu périmé\n";
}
