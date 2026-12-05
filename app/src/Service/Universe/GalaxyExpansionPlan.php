<?php

declare(strict_types=1);

namespace App\Service\Universe;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class GalaxyExpansionPlan
{
    public function __construct(
        public int $universeId,
        public string $galaxyName,
        public int $systems,
        public int $existingGalaxies,
        public string $mapRevision,
        public int $originGalaxyId,
        public int $originSystemId,
        public string $originCoordinates,
        public int $destinationSystemNumber,
        public string $destinationCoordinates,
        public int $distance,
    ) {
    }

    public function planetCount(): int
    {
        return $this->systems * UniverseMapGenerator::POSITIONS_PER_SYSTEM;
    }
}
