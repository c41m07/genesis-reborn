<?php

declare(strict_types=1);

namespace App\Service\Colony;

use App\Entity\{Planet, PlayerTechnology, PlayerUniverse};
use App\Repository\GameRepository;

/** Lectures d'un seul rendu après synchronisation, jamais conservées dans un service. */
final class EmpireView
{
    private ?array $planets = null;
    private ?array $discoveries = null;
    private ?array $technologies = null;

    public function __construct(private readonly GameRepository $repo, private readonly PlayerUniverse $viewer)
    {
    }

    public function assertViewer(PlayerUniverse $viewer): void
    {
        if ($viewer !== $this->viewer) {
            throw new \LogicException('Participation différente de celle du rendu.');
        }
    }

    /** @return list<Planet> Ordre d’acquisition, avant les préférences du sélecteur. */
    public function planets(): array
    {
        return $this->planets ??= $this->repo->planets($this->viewer->universe, $this->viewer);
    }

    public function technologies(): array
    {
        return $this->technologies ??= $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $this->viewer]);
    }

    /** @return array<int, true> Systèmes découverts, sans ajouter les colonies au fond de carte. */
    public function discoveries(): array
    {
        return $this->discoveries ??= array_fill_keys($this->repo->discoveredSystemIds($this->viewer), true);
    }
}
