<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
final class ResourceMarket
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Universe $universe;

    /** Zéro conserve la station historique de la première galaxie de l’univers. */
    #[ORM\Id, ORM\Column(options: ['default' => 0])]
    public int $station = 0;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $openedAt = null;

    public function forNewGalaxy(int $galaxyId, \DateTimeImmutable $now): self
    {
        $market = new self();
        $market->station = $galaxyId;
        $market->universe = $this->universe;
        $market->enabled = $this->enabled;
        $market->targets = $this->targets;
        $market->stock = $this->enabled ? $this->targets : array_fill_keys(array_keys($this->targets), 0);
        $market->lastOccurrence = $this->lastOccurrence;
        $market->openedAt = $now;
        return $market;
    }

    #[ORM\Column]
    public bool $enabled = false;

    /** Le stock physique comprend les lots déjà réservés mais pas encore remis. */
    #[ORM\Column(type: 'json')]
    public array $stock = [];

    #[ORM\Column(type: 'json')]
    public array $targets = [];

    /** Dernier prix réellement payé entre joueurs, en centièmes de crédit. */
    #[ORM\Column(type: 'json', nullable: true)]
    public ?array $lastPlayerPrices = null;

    /** Demande nette des transactions réellement exécutées, hors marchands. */
    #[ORM\Column(type: 'json')]
    public array $pressure = [];

    /** Date civile du dernier vendredi résolu (ou antérieur à l’ouverture). */
    #[ORM\Column(length: 10)]
    public string $lastOccurrence = '';
}
