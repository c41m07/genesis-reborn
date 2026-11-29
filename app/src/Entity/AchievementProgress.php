<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'IDX_ACHIEVEMENT_UNIVERSE', columns: ['universe_id'])]
class AchievementProgress
{
    #[ORM\Id, ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Player $player;

    #[ORM\Id, ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Universe $universe;

    #[ORM\Id, ORM\Column(length: 16)]
    public string $track;

    #[ORM\Column]
    public float $amount = 0;

    #[ORM\Column(type: 'json')]
    public array $milestones = [];
}
