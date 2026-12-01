<?php
declare(strict_types=1);

use App\Entity\Player;
use App\Kernel;
use App\Service\Admin\CommandTransmissions;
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
[$key, $draft] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$actor = $em->find(Player::class, $draft['actor']);
echo 'connection='.$db->fetchOne('SELECT CONNECTION_ID()')."\n";
flush();
echo 'sent='.$container->get(CommandTransmissions::class)->send($actor, $key, $draft)."\n";
