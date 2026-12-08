<?php
namespace App\Entity;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity]

class GuildMember
{
    #[ORM\Column(options: ['default' => true])]
    public bool $shareProduction = true;

    #[ORM\Column(options: ['default' => 'CURRENT_TIMESTAMP'])]
    public \DateTimeImmutable $shareSince;

    public function __construct(?\DateTimeImmutable $joinedAt = null)
    {
        $this->shareSince = $joinedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false)]
    public Guild $guild;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?GuildRank $rank = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, unique: true)]
    public PlayerUniverse $playerUniverse;
}
