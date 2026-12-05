<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'market_sale_period', columns: ['universe_id', 'sold_at'])]
final class MarketPlayerSale
{
    #[ORM\Column(options: ['default' => 0])]
    public int $station = 0;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    public ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Universe $universe,
        #[ORM\Column(length: 12)]
        public string $resource,
        #[ORM\Column]
        public int $quantity,
        #[ORM\Column]
        public int $unitCents,
        #[ORM\Column]
        public \DateTimeImmutable $soldAt,
    ) {}
}
