<?php

declare(strict_types=1);

namespace App\Service\Universe;

use App\Entity\{SolarSystem, Universe};
use App\Repository\GameRepository;
use App\Service\Fleet\IntergalacticDeparturePolicy;

final readonly class UniverseStartingGalaxies
{
    public function __construct(private GameRepository $repo, private IntergalacticDeparturePolicy $departures)
    {
    }

    /** @param list<int> $order @return list<int> */
    public function reachableInOrder(Universe $universe, array $order): array
    {
        $origin = $order[0];
        if (!$this->departures->enabledIn($universe) || count($order) === 1) {
            return [$origin];
        }

        $pairs = [];
        $settings = $universe->gameSettings[IntergalacticDeparturePolicy::SETTING] ?? [];
        foreach (is_array($settings) ? $settings : [] as $route) {
            if (!is_array($route) || ($route['open'] ?? false) !== true
                || !is_int($route['first_system_id'] ?? null) || !is_int($route['second_system_id'] ?? null)) {
                continue;
            }
            $first = $this->repo->find(SolarSystem::class, $route['first_system_id']);
            $second = $this->repo->find(SolarSystem::class, $route['second_system_id']);
            if (!$first instanceof SolarSystem || !$second instanceof SolarSystem
                || $first->galaxy->universe->id !== $universe->id || $second->galaxy->universe->id !== $universe->id
                || $first->galaxy->id === $second->galaxy->id) {
                continue;
            }
            $near = min($first->galaxy->id, $second->galaxy->id);
            $far = max($first->galaxy->id, $second->galaxy->id);
            $pairs[$near.':'.$far][] = [$near, $far, $route];
        }

        $links = [];
        foreach ($pairs as $pair) {
            // Le moteur refuse lui aussi deux corridors ouverts entre les mêmes galaxies.
            if (count($pair) !== 1) {
                continue;
            }
            [[$near, $far, $route]] = $pair;
            $distance = $route['distance'] ?? null;
            if (!is_int($route['id'] ?? null) || $route['id'] < 1
                || !is_int($route['revision'] ?? null) || $route['revision'] < 1
                || (!is_int($distance) && !is_float($distance)) || !is_finite($distance) || $distance <= 0) {
                continue;
            }
            $links[$near][] = $far;
            $links[$far][] = $near;
        }

        // Ni un corridor fermé ni une chaîne coupée ne désigne une galaxie de départ.
        $reachable = [$origin => true];
        $queue = [$origin];
        for ($index = 0; $index < count($queue); ++$index) {
            foreach ($links[$queue[$index]] ?? [] as $neighbor) {
                if (!isset($reachable[$neighbor])) {
                    $reachable[$neighbor] = true;
                    $queue[] = $neighbor;
                }
            }
        }

        return array_values(array_filter($order, static fn (int $galaxy): bool => isset($reachable[$galaxy])));
    }
}
