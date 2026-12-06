<?php
declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Une sortie du Hall peut réutiliser la même flotte pour plusieurs attaques. */
#[ORM\Entity]
#[ORM\Index(name: 'attack_personal_window', columns: ['universe_id', 'defender_id', 'attacker_id', 'impact_at'])]
#[ORM\Index(name: 'attack_guild_window', columns: ['universe_id', 'defender_id', 'guild_id', 'impact_at'])]
class AttackCommitment
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Universe $universe;
    #[ORM\Column]
    public int $defenderId;
    #[ORM\Column]
    public int $attackerId;
    #[ORM\Column(nullable: true)]
    public ?int $guildId;
    #[ORM\Column]
    public int $fleetId;
    #[ORM\Column]
    public bool $counted;
    #[ORM\Column]
    public \DateTimeImmutable $departedAt;
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $impactAt = null;
}
