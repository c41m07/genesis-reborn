<?php

declare(strict_types=1);

namespace App\Service\Market;

use App\Entity\ResourceMarket;
use App\Repository\MarketHistoryRepository;
use Psr\Clock\ClockInterface;

final readonly class MarketPriceHistory
{
    private const DAYS = 30;

    public function __construct(private MarketHistoryRepository $repo, private ClockInterface $clock) {}

    /** La tendance visible utilise les mouvements physiques des dernières 24 heures. */
    public function trends(ResourceMarket $market, array $currentRows): array
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $from = $now->modify('-1 day')->format('Y-m-d H:i:s');
        $settings = $this->repo->settingsAt($market->universe, $from);
        if (!($settings['enabled'] ?? false) || ($market->openedAt && $market->openedAt > $now->modify('-1 day'))) {
            return array_fill_keys(array_keys($currentRows), null);
        }
        $stock = $market->stock;
        $changes = $this->repo->stockChanges($market->universe, $from, $now->format('Y-m-d H:i:s'), $market->station);
        foreach ($changes[0] ?? [] as $resource => $quantity) {
            $stock[$resource] = ($stock[$resource] ?? 0) - $quantity;
        }
        $trends = [];
        $targets = $settings['targets'] ?? [];
        foreach (MarketPricing::scarcity($targets, $stock) as $resource => $demand) {
            $previous = MarketPricing::index($resource, $demand, $targets[$resource] ?? 0) / MarketPricing::SCALE;
            $trends[$resource] = $this->trend($currentRows[$resource]['index'], $previous);
        }
        return $trends;
    }

    private function trend(float $current, ?float $previous): ?float
    {
        return $previous === null ? null : 100 * ($current - $previous) / $previous;
    }

    public function forMarket(ResourceMarket $market): array
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $until = $now->format('Y-m-d H:i:s');
        $from = $now->modify('-'.self::DAYS.' days')->format('Y-m-d H:i:s');
        $world = $market->universe;
        $changes = $this->repo->stockChanges($world, $from, $until, $market->station);
        $events = $this->repo->settings($world, $from, $until, self::DAYS);
        $prices = $this->repo->playerPrices($world, $from, $until, $market->station);

        // Une cible ou une fermeture reste effective jusqu’au prochain réglage de cet univers.
        $states = [];
        $state = null;
        for ($age = self::DAYS; $age >= 0; --$age) {
            $state = $events[$age] ?? $state;
            $states[$age] = $state;
        }
        $states[0] = ['enabled' => $market->enabled, 'targets' => $market->targets];
        $stock = $market->stock;
        $points = [];
        for ($age = 0; $age < self::DAYS; ++$age) {
            $at = $now->modify("-$age days");
            $targets = $states[$age]['targets'] ?? [];
            $scarcity = MarketPricing::scarcity($targets, $stock);
            foreach ($scarcity as $resource => $demand) {
                $station = (($states[$age]['enabled'] ?? false) && (!$market->openedAt || $at >= $market->openedAt))
                    ? MarketPricing::index($resource, $demand, $targets[$resource] ?? 0) / MarketPricing::SCALE
                    : null;
                $points[$resource][] = ['at' => $at, 'station' => $station, 'players' => $prices[$age][$resource] ?? null];
                // Remonter uniquement les mouvements physiques intervenus après le point précédent.
                $stock[$resource] = ($stock[$resource] ?? 0) - ($changes[$age][$resource] ?? 0);
            }
        }

        $history = [];
        foreach ($points as $resource => $series) {
            $previous = $series[1]['station'];
            $rows = array_reverse($series);
            $history[$resource] = [
                'trend' => $this->trend($series[0]['station'], $previous),
                'rows' => $rows,
                'charts' => [7 => $this->chart(array_slice($rows, -7)), 30 => $this->chart($rows)],
            ];
        }
        return $history;
    }

    /** Les deux séries utilisent la même échelle. Une tranche sans prix interrompt le tracé. */
    private function chart(array $rows): array
    {
        $values = array_filter(
            array_merge(array_column($rows, 'station'), array_column($rows, 'players')),
            static fn (?float $value): bool => $value !== null,
        );
        // Le cours actuel existe toujours pour une station ouverte.
        $minimum = min($values);
        $maximum = max($values);
        $padding = $minimum == $maximum ? max(0.01, $maximum * 0.05) : ($maximum - $minimum) * 0.08;
        $low = max(0, $minimum - $padding);
        $high = $maximum + $padding;
        $lines = [];
        foreach (['station', 'players'] as $name) {
            $segments = [];
            $dots = [];
            $connected = false;
            foreach ($rows as $i => $row) {
                if ($row[$name] === null) {
                    $connected = false;
                    continue;
                }
                $x = round(4 + 592 * $i / (count($rows) - 1), 2);
                $y = round(150 * ($high - $row[$name]) / ($high - $low), 2);
                $segments[] = ($connected ? 'L' : 'M').$x.' '.$y;
                $dots[] = [$x, $y];
                $connected = true;
            }
            $lines[$name] = ['path' => implode(' ', $segments), 'dots' => $dots];
        }
        return ['lines' => $lines, 'min' => $low, 'max' => $high, 'first' => $rows[0]['at'], 'last' => end($rows)['at']];
    }
}
