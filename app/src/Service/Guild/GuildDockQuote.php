<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\{Planet, PlanetBuilding, PlayerTechnology, PlayerUniverse};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Queue\OperationCalculator;
use App\Service\Requirement\CatalogAccess;

/** Devis de lecture ; le départ devra le recalculer sous verrou avant tout débit. */
final readonly class GuildDockQuote
{
    public function __construct(
        private GameCatalog $catalog,
        private GameRepository $repository,
        private OperationCalculator $operations,
        private CatalogAccess $access,
    ) {
    }

    /** @return array{ship:string,source_tier:string,target_tier:string,quantity:int,costs:array<string,int>,duration:int,source_duration:int,target_duration:int,source_costs:array<string,int>,target_costs:array<string,int>} */
    public function forColony(PlayerUniverse $membership, Planet $colony, string $ship, string $sourceTier, int $quantity, ?string $targetTier = null): array
    {
        return $this->forFleet($membership, $colony, [$ship => [$sourceTier => $quantity]], $targetTier)[0];
    }

    public function forFleet(PlayerUniverse $membership, Planet $colony, array $composition, ?string $target): array
    {
        if ($membership->id === null || $colony->id === null || $colony->owner?->id !== $membership->id) {
            throw new \DomainException('Sélectionnez une colonie de votre empire.');
        }
        $config = $this->catalog->forUniverse($membership->universe);
        $buildings = $this->repository->levelsByTier(PlanetBuilding::class, ['planet' => $colony]);
        $technology = $this->repository->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $membership]);
        $quotes = [];
        foreach ($composition as $ship => $tiers) {
            foreach ($tiers as $source => $quantity) {
                $quotes[] = $this->quoteHull($membership, $colony, $ship, $source, $quantity, $target, $config, $buildings, $technology);
            }
        }
        return $quotes;
    }

    private function quoteHull(PlayerUniverse $membership, Planet $colony, string $ship, string $sourceTier, int $quantity,
        ?string $targetTier, array $config, array $buildings, array $technology): array
    {
        $sourceIndex = array_search($sourceTier, GameCatalog::TIERS, true);
        $targetTier ??= $sourceIndex === false ? null : (GameCatalog::TIERS[$sourceIndex + 1] ?? null);
        $targetIndex = array_search($targetTier, GameCatalog::TIERS, true);
        if ($sourceIndex === false || $targetIndex === false || $targetIndex <= $sourceIndex || $quantity < 1 || $quantity > 100_000_000) {
            throw new \DomainException('Ce rang ou cette quantité ne permet pas une modernisation.');
        }

        $shipDefinition = $config['catalog']['ships'][$ship] ?? null;
        if ($shipDefinition === null || !($shipDefinition['mobile'] ?? true) || isset($shipDefinition['economic_unit'])) {
            // Le Dock traite les coques mobiles ordinaires, sans réallouer une capacité spéciale.
            throw new \DomainException('Ce vaisseau ne peut pas être modernisé au Dock.');
        }

        $source = $this->catalog->withTier($shipDefinition, $sourceTier);
        $initial = $this->operations->calculateQueuePlan($source, 'ships', 1, $quantity, $buildings, $config, $technology);
        $previous = $initial;
        $costs = [];
        $duration = 0;
        // Un passage direct au Supérieur règle chaque rang franchi avec le tarif existant.
        for ($index = $sourceIndex + 1; $index <= $targetIndex; ++$index) {
            $tier = GameCatalog::TIERS[$index];
            $definition = $this->catalog->withTier($shipDefinition, $tier);
            if ($this->access->failures($membership, $colony, 'ships', $definition, $tier, $buildings, $technology) !== []) {
                throw new \DomainException('Débloquez les rangs demandés sur cette colonie avant la modernisation.');
            }
            $next = $this->operations->calculateQueuePlan($definition, 'ships', 1, $quantity, $buildings, $config, $technology);
            $step = GuildDockPricing::fromConstructionQuotes($previous, $next);
            foreach ($step['costs'] as $material => $quantityDue) {
                $costs[$material] = ($costs[$material] ?? 0) + $quantityDue;
            }
            $duration += $step['duration'];
            $previous = $next;
        }
        if ($duration > 2147483647) {
            throw new \DomainException('La durée de modernisation dépasse la capacité de la commande.');
        }
        return ['ship' => $ship, 'source_tier' => $sourceTier, 'target_tier' => $targetTier, 'quantity' => $quantity,
            'costs' => $costs, 'duration' => $duration, 'source_costs' => $initial['costs'], 'source_duration' => $initial['duration'],
            'target_costs' => $previous['costs'], 'target_duration' => $previous['duration']];
    }
}
