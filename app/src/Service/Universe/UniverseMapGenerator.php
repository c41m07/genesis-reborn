<?php

declare(strict_types=1);

namespace App\Service\Universe;

use App\Entity\{Galaxy, Planet, SolarSystem, Universe};
use App\Manager\GameManager;

final class UniverseMapGenerator
{
    public const MAX_GALAXIES = 5;
    public const MAX_SYSTEMS_PER_GALAXY = 100;
    public const POSITIONS_PER_SYSTEM = 9;

    public function __construct(private readonly GameManager $manager)
    {
    }

    /** Prépare les insertions dans la transaction de l’appelant, sans relire ni réécrire la carte existante. */
    public function createGalaxy(Universe $universe, string $name, int $systemsPerGalaxy): Galaxy
    {
        if ($systemsPerGalaxy < 1 || $systemsPerGalaxy > self::MAX_SYSTEMS_PER_GALAXY) {
            throw new \DomainException('Choisis entre 1 et 100 systèmes.');
        }

        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $galaxy->name = $name;
        $this->manager->save($galaxy);

        for ($systemIndex = 0; $systemIndex < $systemsPerGalaxy; ++$systemIndex) {
            $systemNumber = $systemIndex + 1;
            $system = new SolarSystem();
            $system->galaxy = $galaxy;
            $system->name = sprintf('Système %03d', $systemNumber);
            [$system->coordX, $system->coordY] = self::systemCoordinates($systemIndex);
            $this->manager->save($system);

            $npcPositions = range(1, self::POSITIONS_PER_SYSTEM);
            shuffle($npcPositions);
            $npcPositions = array_flip(array_slice($npcPositions, 0, random_int(2, 3)));

            for ($position = 1; $position <= self::POSITIONS_PER_SYSTEM; ++$position) {
                $planet = new Planet();
                $planet->solarSystem = $system;
                $planet->name = $system->name.' · '.$position;
                $planet->position = $position;
                $planet->npcPlanet = isset($npcPositions[$position]);
                if ($planet->npcPlanet) {
                    $planet->conquestLevel = (int) ceil($position / 2);
                }
                $this->manager->save($planet);
            }
        }

        return $galaxy;
    }

    public static function galaxyName(int $index): string
    {
        return 'Galaxie '.chr(ord('A') + $index);
    }

    /** @return array{int, int} */
    public static function systemCoordinates(int $index): array
    {
        return [($index % 10) * 3, intdiv($index, 10) * 3];
    }
}
