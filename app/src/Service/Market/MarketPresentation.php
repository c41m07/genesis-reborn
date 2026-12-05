<?php

declare(strict_types=1);

namespace App\Service\Market;

use App\Entity\{ResourceMarket, Universe};
use App\Repository\{EditorialRepository, ResourceMarketRepository};
use Doctrine\DBAL\Connection;

final readonly class MarketPresentation
{
    public const LABELS = ['metal' => 'Métal', 'nano' => 'Nano', 'hydrogen' => 'Hydrogène', 'antimatter' => 'Antimatière'];

    public function __construct(
        private ResourceMarketRepository $repo,
        private MarketPriceHistory $history,
        private Connection $db,
        private EditorialRepository $editorial,
    ) {}

    public function banner(Universe $universe, string $destination): ?array
    {
        return $this->editorial->published('page', $universe, $destination)[$destination] ?? null;
    }

    public function overview(Universe $universe, bool $includeHistory = false, int $station = 0): array
    {
        // Lire le stock et ses mouvements dans le même instantané, même si un convoi arrive entre deux lectures.
        return $this->db->transactional(function () use ($universe, $includeHistory, $station): array {
            $market = $this->repo->find($universe, $station);
            $rows = $market?->enabled ? $this->rows($market) : [];
            $history = $rows && $includeHistory ? $this->history->forMarket($market) : [];
            $trends = $history ? array_map(static fn (array $item): ?float => $item['trend'], $history)
                : ($rows ? $this->history->trends($market, $rows) : []);
            return ['market' => $market, 'rows' => $rows, 'trends' => $trends, 'history' => $history];
        });
    }

    public function history(Universe $universe, int $station = 0): ?array
    {
        return $this->db->transactional(function () use ($universe, $station): ?array {
            $market = $this->repo->find($universe, $station);
            return $market?->enabled ? $this->history->forMarket($market) : null;
        });
    }

    public function rows(ResourceMarket $market): array
    {
        $reserved = $this->repo->reserved($market->universe, $market->station)['outgoing'];
        $scarcity = MarketPricing::scarcity($market->targets, $market->stock);
        $rows = [];
        foreach (self::LABELS as $resource => $label) {
            $demand = $scarcity[$resource];
            $target = $market->targets[$resource] ?? 0;
            $index = MarketPricing::index($resource, $demand, $target);
            $rows[$resource] = [
                'label' => $label, 'index' => $index / MarketPricing::SCALE,
                'bid' => MarketPricing::creditPrice($resource, 1, $demand, $target, false),
                'ask' => MarketPricing::creditPrice($resource, 1, $demand, $target, true),
                'stock' => $market->stock[$resource] ?? 0, 'target' => $target,
                'available' => ($market->stock[$resource] ?? 0) - ($reserved[$resource] ?? 0),
            ];
        }
        return $rows;
    }
}
