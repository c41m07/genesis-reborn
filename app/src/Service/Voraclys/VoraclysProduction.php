<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\Planet;

/** Chaque effet s'applique à la même production nominale de la colonie. Une réparation ne lève que sa propre contrainte. */
final class VoraclysProduction
{
    public const MATERIALS = ['metal', 'nano', 'hydrogen', 'antimatter'];

    public static function factor(Planet $planet, string $resource, ?string $building = null, ?int $at = null): float
    {
        $factor = 1.0;
        foreach ($planet->voraclysDamage ?? [] as $state) {
            if (($state['owner'] ?? null) !== $planet->owner?->id) {
                continue;
            }
            $projects = $state['projects'] ?? null;
            if ($at !== null && is_array($projects) && empty($state['cocoon'])
                && (!$projects || max($projects) <= $at)) {
                continue;
            }
            if (!empty($state['cocoon']) && $state['rules']['colony'] === 'infested') {
                $factor = min($factor, $state['rules']['ration_percent'] / 100);
            }
            if ($building !== null && ($state['damaged_installation'] ?? null) === $building) {
                $factor = 0.0;
            }
            $deadline = $projects[$resource] ?? ($resource !== 'electricity' ? ($projects['mines'] ?? null) : null);
            if (!empty($state['restored'][$resource]) || ($at !== null && $deadline !== null && $deadline <= $at)) {
                continue;
            }
            if ($resource !== 'electricity' && !empty($state['mines'])) {
                $factor = min($factor, 0.5);
            }
            $factor = min($factor, ($state['output_percent'] ?? 100) / 100);
        }
        return $factor;
    }

    public static function queueClosed(Planet $planet, string $queue): bool
    {
        foreach ($planet->voraclysDamage ?? [] as $state) {
            if (($state['owner'] ?? null) === $planet->owner?->id
                && (!empty($state['evacuated']) || ($queue === 'shipyard' && !empty($state['shipyard'])))) {
                return true;
            }
        }
        return false;
    }
}
