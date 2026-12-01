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
