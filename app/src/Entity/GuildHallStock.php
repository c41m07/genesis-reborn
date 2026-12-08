<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Matériaux communs reçus des convois ou du partage de production. */
#[ORM\Entity]
final class GuildHallStock
{
    #[ORM\Id]
    #[ORM\OneToOne]
    #[ORM\JoinColumn(name: 'hall_id', nullable: false, onDelete: 'CASCADE')]
    public GuildHall $hall;

    /** @var array<string, int> */
    #[ORM\Column(type: 'json')]
    public array $materials = [];

    /** Fractions produites des trois matériaux solides. L’hydrogène utilise son solde de carburant. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $productionFractions = null;

    /** Reliquat inférieur à une unité ; utilisable pour les trajets, pas pour les chantiers. */
    #[ORM\Column(options: ['default' => 0])]
    public float $hydrogenFraction = 0.0;
}
