<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'northpol_edition_universe_start', columns: ['universe_id', 'starts_at'])]
class NorthpolEdition
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Universe $universe,
        #[ORM\Column]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column]
        public \DateTimeImmutable $dispatchAt,
        #[ORM\Column]
        public \DateTimeImmutable $deliveryAt,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public ?SolarSystem $destinationSystem = null,
    ) {}
}
