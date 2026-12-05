<?php

declare(strict_types=1);

use App\Entity\Player;
use App\Kernel;
use App\Service\Universe\UniverseService;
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

$player = $em->find(Player::class, (int) $argv[1]);
if (!$player instanceof Player) {
    throw new RuntimeException('Le joueur de recette est introuvable.');
}
echo 'connection='.$db->fetchOne('SELECT CONNECTION_ID()')."\n";
$container->get(UniverseService::class)->select($player, (int) $argv[2]);
