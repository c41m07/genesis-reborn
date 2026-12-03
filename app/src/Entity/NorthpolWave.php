<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'northpol_wave_edition_number', columns: ['edition_id', 'wave_number'])]
class NorthpolWave
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\Column(nullable: true)]
    public ?bool $victory = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $resolvedAt = null;

    /** @var array<string,int>|null Valeur des pertes pirates par matériau, figée au règlement. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $destroyedPirateValue = null;

    /** Entrée du moteur figée avant le calcul, jamais fournie par un joueur. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $battleInput = null;

    /** Barème et graine réservés au worker de cette vague. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $workPlan = null;

    #[ORM\Column(length: 36, nullable: true)]
    public ?string $workToken = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $awaitingArrivals = false;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public NorthpolEdition $edition,
        #[ORM\Column]
        public int $waveNumber,
        #[ORM\Column]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column]
        public \DateTimeImmutable $endsAt,
    ) {}
}
