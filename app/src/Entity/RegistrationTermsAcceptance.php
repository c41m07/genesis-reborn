<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class RegistrationTermsAcceptance
{
    public function __construct(
        #[ORM\Id, ORM\OneToOne(targetEntity: Player::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly Player $player,
        #[ORM\Column(length: 32)]
        public readonly string $version,
        #[ORM\Column]
        public readonly \DateTimeImmutable $acceptedAt,
    ) {
    }
}
