<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\{Galaxy, Planet, Player, PlayerDiscovery, PlayerUniverse, SolarSystem};
use App\Service\Universe\UniverseMapGenerator;
use Doctrine\ORM\EntityManagerInterface;

final class PopulatedUniverse
{
    /** La planète initiale du joueur connecté compte dans ses vingt colonies. */
    public static function populate(EntityManagerInterface $em, Planet $home, int $players = 100): void
    {
        if (!in_array($players, [100, 200], true)) {
            throw new \InvalidArgumentException('Le banc attend 100 ou 200 joueurs.');
        }
        $owner = $home->owner;
        $members = [$owner];
        for ($index = 1; $index < $players; ++$index) {
            $player = new Player();
            $player->username = 'Volume'.$index;
            $player->email = 'volume'.$index.'@example.test';
            $player->password = 'unused';
            $player->emailVerifiedAt = $owner->joinedAt;
            $member = new PlayerUniverse();
            $member->universe = $owner->universe;
            $member->player = $player;
            $member->joinedAt = $owner->joinedAt;
            $member->lastActivityAt = $member->joinedAt;
            $player->currentPlayerUniverse = $member;
            $em->persist($player);
            $em->persist($member);
            $members[] = $member;
        }

        // Quatre galaxies déterministes, avec cinq colonies par empire dans chacune.
        for ($g = 1; $g <= 4; ++$g) {
            $galaxy = new Galaxy();
            $galaxy->universe = $owner->universe;
            $galaxy->name = UniverseMapGenerator::galaxyName($g);
            $em->persist($galaxy);
            foreach (array_slice($members, 0, 100) as $index => $member) {
                $system = new SolarSystem();
                $system->galaxy = $galaxy;
                $system->name = 'Système '.($index + 1);
                [$system->coordX, $system->coordY] = UniverseMapGenerator::systemCoordinates($index);
                $em->persist($system);
                foreach ($index >= 1 && $index <= 5 ? [$member, $owner] : [$member] as $viewer) {
                    $discovery = new PlayerDiscovery();
                    $discovery->playerUniverse = $viewer;
                    $discovery->solarSystem = $system;
                    $em->persist($discovery);
                }
                if ($players === 200) {
                    self::addFourColonies($em, $system, $members[100 + $index], 6);
                }
                for ($position = 1; $position <= 5; ++$position) {
                    if ($g === 1 && $index === 0 && $position === 1) {
                        continue;
                    }
                    $planet = new Planet();
                    $planet->name = sprintf('Colonie %d-%d-%d', $g, $index, $position);
                    $planet->solarSystem = $system;
                    $planet->position = $position;
                    $planet->acquireBy($member, $owner->joinedAt);
                    $em->persist($planet);
                }
            }
        }
        // Les 100 empires supplémentaires occupent les positions 6 à 9, puis quatre places dans la galaxie initiale.
        if ($players === 200) {
            $initial = $home->solarSystem->galaxy;
            $existing = $em->getRepository(SolarSystem::class)->findBy(['galaxy' => $initial]);
            $used = array_map(static fn (SolarSystem $system): array => [$system->coordX, $system->coordY], $existing);
            $index = 100;
            for ($n = 0; $n < UniverseMapGenerator::MAX_SYSTEMS_PER_GALAXY && $index < 200; ++$n) {
                $coords = UniverseMapGenerator::systemCoordinates($n);
                if (in_array($coords, $used, true)) {
                    continue;
                }
                $system = new SolarSystem();
                $system->galaxy = $initial;
                $system->name = 'Banc '.($n + 1);
                [$system->coordX, $system->coordY] = $coords;
                $em->persist($system);
                self::addFourColonies($em, $system, $members[$index++], 1);
                self::addFourColonies($em, $system, $members[$index++], 5);
            }
        }
        $em->flush();
        $db = $em->getConnection();
        $db->executeStatement('INSERT INTO planet_resource (planet_id, resource_type, current_stock, production_rate, last_updated_at)
            SELECT p.id, r.resource_type, r.current_stock, r.production_rate, r.last_updated_at
            FROM planet p JOIN player_universe m ON m.id=p.owner_id CROSS JOIN planet_resource r
            WHERE m.universe_id=? AND p.id<>? AND r.planet_id=?', [$owner->universe->id, $home->id, $home->id]);
        foreach (['mine_metal', 'mine_nano', 'power_plant'] as $slug) {
            $db->executeStatement("INSERT INTO planet_building (planet_id, slug, tier, level)
                SELECT p.id, ?, 'basic', 10 FROM planet p JOIN player_universe m ON m.id=p.owner_id WHERE m.universe_id=?",
                [$slug, $owner->universe->id]);
        }
    }

    private static function addFourColonies(EntityManagerInterface $em, SolarSystem $system, PlayerUniverse $member, int $first): void
    {
        $discovery = new PlayerDiscovery();
        $discovery->playerUniverse = $member;
        $discovery->solarSystem = $system;
        $em->persist($discovery);
        for ($position = $first; $position < $first + 4; ++$position) {
            $planet = new Planet();
            $planet->name = 'Colonie '.$system->name.'-'.$position;
            $planet->solarSystem = $system;
            $planet->position = $position;
            $planet->acquireBy($member, $member->joinedAt);
            $em->persist($planet);
        }
    }
}
