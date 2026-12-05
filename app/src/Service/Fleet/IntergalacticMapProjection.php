<?php

declare(strict_types=1);

namespace App\Service\Fleet;

use App\Entity\Fleet;

/** Découpe le trajet figé sans sérialiser le carburant, les coordonnées du corridor ni les systèmes non découverts. */
final class IntergalacticMapProjection
{
    /** @param array<int, true> $known */
    public function project(Fleet $fleet, int $galaxyId, array $known, bool $own): array
    {
        [$duration, $legs] = self::activeRoute($fleet);
        $projection = ['mapLegs' => [], 'localLegs' => [], 'transitRanges' => []];
        if ($duration <= 0 || !in_array($fleet->status, ['traveling', 'returning'], true)) {
            return $projection;
        }

        $elapsed = 0.0;
        foreach ($legs as $leg) {
            $start = min(1.0, $elapsed / $duration);
            $elapsed += $leg['seconds'];
            $end = min(1.0, $elapsed / $duration);
            [$fromSystem, $fromGalaxy, , , $fromPosition] = $leg['from'];
            [$toSystem, $toGalaxy, , , $toPosition] = $leg['to'];
            if ($end <= $start) {
                continue;
            }

            // Pas de projection du corridor sur un plan galactique ; le joueur voit seulement l'état « En transit ».
            if ($leg['kind'] === 'crossing') {
                if ($own) {
                    $projection['transitRanges'][] = ['start' => $start, 'end' => $end];
                }
                continue;
            }
            if ($fromGalaxy !== $galaxyId || $toGalaxy !== $galaxyId
                || (!$own && (!isset($known[$fromSystem]) || !isset($known[$toSystem])))) {
                continue;
            }

            $range = ['start' => $start, 'end' => $end];
            $fractions = ['fromFraction' => $leg['start_fraction'] ?? 0.0, 'toFraction' => $leg['end_fraction'] ?? 1.0];
            $projection['mapLegs'][] = [
                'fromSystemId' => $fromSystem,
                'toSystemId' => $toSystem,
            ] + $range + $fractions;
            if ($leg['kind'] === 'normal' && $fromSystem === $toSystem) {
                $projection['localLegs'][] = [
                    'systemId' => $fromSystem,
                    'from' => $fromPosition ?? 10,
                    'to' => $toPosition ?? 10,
                ] + $range + $fractions;
            }
        }

        return $projection;
    }
    /** Les segments du retour sont déjà orientés dans le sens réel du mouvement. */
    public static function activeRoute(Fleet $fleet): array
    {
        $route = $fleet->navigation;
        return $fleet->status === 'returning'
            ? [$fleet->travelSeconds, $route['return_legs'] ?? []]
            : [$route['seconds'] ?? 0, $route['legs'] ?? []];
    }

}
