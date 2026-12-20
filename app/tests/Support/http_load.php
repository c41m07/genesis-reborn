<?php

declare(strict_types=1);

use App\Entity\{Planet, Player, Universe};
use App\Kernel;
use App\Service\Player\RegistrationService;
use App\Service\Universe\{UniverseImporter, UniverseService};
use App\Tests\Support\PopulatedUniverse;
use App\Validator\DTO\RegistrationData;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;

if (PHP_SAPI !== 'cli' || getenv('GENESIS_LOAD_FIXTURE') !== '1') {
    throw new RuntimeException('Préparation réservée au banc HTTP isolé.');
}

require dirname(__DIR__).'/bootstrap.php';
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$em = $container->get(EntityManagerInterface::class);
$db = $em->getConnection();
if ($db->getParams()['host'] !== 'database-test' || $db->getParams()['dbname'] !== 'genesis_v2_test'
    || $db->createSchemaManager()->listTableNames() !== []) {
    throw new RuntimeException('Le banc exige une base PHPUnit dédiée et vide.');
}
(new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
$container->get(UniverseImporter::class)->import();
$data = new RegistrationData();
$data->username = 'Volume0';
$data->email = 'volume0@example.test';
$data->plainPassword = bin2hex(random_bytes(20));
$player = $container->get(RegistrationService::class)->register($data);
$universe = $em->getRepository(Universe::class)->findOneBy(['slug' => 'omega-1']);
mt_srand(20261220);
$container->get(UniverseService::class)->select($player, $universe->id);
$member = $player->currentPlayerUniverse;
$player->emailVerifiedAt = $member->joinedAt;
$em->flush();
$home = $em->getRepository(Planet::class)->findOneBy(['owner' => $member]);
$players = (int) ($argv[1] ?? 100);
PopulatedUniverse::populate($em, $home, $players);

// Une seule empreinte pour les comptes jetables. Le mot de passe ne quitte pas les deux processus du banc.
$hash = password_hash($data->plainPassword, PASSWORD_BCRYPT, ['cost' => 12]);
$em->createQuery('UPDATE '.Player::class.' p SET p.password = :hash WHERE p.username IN (:names)')
    ->setParameter('hash', $hash)
    ->setParameter('names', array_map(static fn (int $i): string => 'Volume'.$i, range(0, $players - 1)))
    ->execute();
$rows = $db->fetchAllAssociative('SELECT a.username, COUNT(p.id) AS colonies, MIN(p.id) AS planet
    FROM player a JOIN player_universe m ON m.player_id = a.id JOIN planet p ON p.owner_id = m.id
    WHERE m.universe_id = ? AND a.current_player_universe_id = m.id GROUP BY a.id, a.username', [$universe->id]);
if (count($rows) !== $players || array_unique(array_map('intval', array_column($rows, 'colonies'))) !== [20]) {
    throw new RuntimeException('Volume incorrect.');
}
if (($argv[2] ?? '') === 'active') {
    \App\Tests\Support\LoadActivity::prepare(
        $em, $container->get(\App\Service\Queue\QueueService::class), $container->get(\App\Service\Fleet\FleetService::class), $players,
    );
}
echo json_encode(['password' => $data->plainPassword, 'planets' => array_column($rows, 'planet', 'username')], JSON_THROW_ON_ERROR);
