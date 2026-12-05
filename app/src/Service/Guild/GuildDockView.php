<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Fleet, FleetShip, GuildHall, PlayerUniverse};
use App\Repository\{GameRepository, GuildHallRepository};
use App\Service\Catalog\GameCatalog;
use Doctrine\ORM\EntityManagerInterface;

/** Présente les coques à quai et les lots personnels confiés au Dock. */
final readonly class GuildDockView
{
    public function __construct(
        private GameRepository $repository,
        private EntityManagerInterface $em,
        private GameCatalog $catalog,
        private GuildHallRepository $halls,
    ) {
    }

    public function queue(PlayerUniverse $actor, GuildHall $hall, \DateTimeImmutable $now, ?array $ships = null): array
    {
        $lots = $this->halls->pendingDockLots($actor, $hall);
        return [
            'lots' => array_slice($lots, 0, GuildHallRepository::DOCK_PREVIEW_SIZE),
            'more' => count($lots) > GuildHallRepository::DOCK_PREVIEW_SIZE,
            'ships' => $lots === [] ? [] : ($ships ?? $this->catalog->forUniverse($actor->universe)['catalog']['ships']),
            'now' => $now,
            'membership' => $actor->id,
            'hall' => $hall->id,
        ];
    }

    public function describe(PlayerUniverse $actor, int $originId): array
    {
        $colonies = $this->repository->planets($actor->universe, $actor);
        $origin = $colonies[0] ?? null;
        foreach ($colonies as $colony) {
            if ($colony->id === $originId) {
                $origin = $colony;
                break;
            }
        }
        $definitions = $this->catalog->forUniverse($actor->universe)['catalog']['ships'];
        $fleet = $origin === null ? null : $this->repository->one(Fleet::class, [
            'playerUniverse' => $actor, 'homePlanet' => $origin, 'status' => 'idle',
        ]);
        $choices = [];
        if ($fleet instanceof Fleet) {
            $stocks = $this->em->getRepository(FleetShip::class)->findBy(['fleet' => $fleet], ['slug' => 'ASC', 'tier' => 'ASC']);
            foreach ($stocks as $stock) {
                $definition = $definitions[$stock->slug] ?? null;
                if ($stock->quantity < 1 || !in_array($stock->tier, ['basic', 'intermediate'], true)
                    || $definition === null || !($definition['mobile'] ?? true) || isset($definition['economic_unit'])) {
                    continue;
                }
                $choices[] = ['slug' => $stock->slug, 'name' => $definition['label'], 'tier' => $stock->tier, 'quantity' => $stock->quantity];
            }
        }

        return ['colonies' => $colonies, 'origin' => $origin, 'choices' => $choices, 'catalog' => $definitions, 'limit' => max(1, array_sum(array_column($choices, 'quantity')))];
    }
}
