<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'northpol_flight_one_receipt', columns: ['fleet_id'])]
class NorthpolFlight
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    /** @var list<array{slug: string, tier: string, quantity: int}>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $composition = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $withdrawnAt = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public NorthpolWave $wave,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PlayerUniverse $membership,
        // Identité conservée après le retour et la suppression de la flotte en vol.
        #[ORM\Column]
        public int $fleetId,
        #[ORM\Column]
        public \DateTimeImmutable $dueAt,
        #[ORM\Column(length: 36)]
        public string $dispatchToken,
    ) {}
}
