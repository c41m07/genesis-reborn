<?php

declare(strict_types=1);

namespace App\Service\Guild;

use App\Entity\GuildCommandPlan;

/** Devis commun : on cale l’arrivée sur le trajet aller le plus long. */
final class GuildCommandSortieManifest
{
    /**
     * @param array<int,array> $routes Trajets complets issus du calculateur du Centre.
     * @param array<int,array{int,int,string}> $berths Identité des flottes et jetons d’accord.
     * @return array{routes:array<int,array>,duration:int,reserved_hall_fuel:float,confirmation:string}
     */
    public static function fromLockedRoutes(GuildCommandPlan $plan, array $routes, array $berths, float $ratio): array
    {
        ksort($routes, SORT_NUMERIC);
        ksort($berths, SORT_NUMERIC);
        if ($plan->id === null || $routes === [] || array_keys($routes) !== array_keys($berths)) {
            throw new \DomainException('Sélection de sortie incomplète.');
        }
        $duration = 0;
        $fuel = 0.0;
        $signature = [];
        foreach ($routes as $id => $route) {
            $duration = max($duration, $route['outbound']['navigation']['seconds']);
            $fuel += $route['reserved_hall_fuel'];
            // La date de calcul change entre l’aperçu et le clic. Les segments,
            // la composition, le carburant et l’accord, eux, doivent rester identiques.
            foreach (['outbound', 'hall_return', 'colony_return'] as $leg) {
                unset($route[$leg]['navigation']['active']);
            }
            $signature[] = [$id, $berths[$id], $route];
        }

        return [
            'routes' => $routes,
            'duration' => $duration,
            'reserved_hall_fuel' => $fuel,
            'confirmation' => hash('sha256', json_encode([
                $plan->id, $plan->hallId, $plan->targetColonyId, $plan->targetOwnerId, $ratio, $signature,
            ], JSON_THROW_ON_ERROR)),
        ];
    }
}
