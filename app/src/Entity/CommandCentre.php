<?php
namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class CommandCentre
{
    public const ID = 1;

    #[ORM\Id, ORM\Column]
    public int $id = self::ID;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Player $player = null;
}
