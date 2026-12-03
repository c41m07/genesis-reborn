<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'northpol_reward_edition_membership', columns: ['edition_id', 'membership_id'])]
class NorthpolReward
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    // La suppression de la colonie n'efface pas un droit déjà acquis.
    #[ORM\Column(nullable: true)]
    public ?int $targetPlanetId = null;

    #[ORM\Column(length: 36, nullable: true)]
    public ?string $convoyToken = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $dispatchedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $deliveredAt = null;

    #[ORM\Column(length: 24, nullable: true)]
    public ?string $deliveryBlock = null;

    /** @var array{destination:array{id:int,name:string,coordinates:string},cargo:array{resources:array<string,int>,ships:array<string,array<string,int>>}}|null */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $deliverySnapshot = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public NorthpolEdition $edition,
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public PlayerUniverse $membership,
        #[ORM\Column]
        public int $tier,
        /** @var array{resources:array<string,int>, ships:array<string,array<string,int>>} */
        #[ORM\Column(type: 'json')]
        public array $cargo,
        #[ORM\Column]
        public \DateTimeImmutable $reservedAt,
    ) {}
}
