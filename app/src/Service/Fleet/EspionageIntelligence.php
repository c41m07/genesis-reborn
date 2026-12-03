<?php

namespace App\Service\Fleet;

use Random\Randomizer;

final class EspionageIntelligence
{
    /** La détection a déjà été écartée. Le rattrapage porte uniquement sur la composition. */
    public static function detail(array $probesByTier, int $analysisLead, array $settings, Randomizer $random): string
    {
        $base = 0;
        foreach ($probesByTier as $tier => $quantity) {
            $base += $settings['complete_by_tier'][$tier] * $quantity;
        }
        $count = array_sum($probesByTier);
        $complete = (int) round($base / $count + $analysisLead * $settings['analysis_step']);
        if ($random->getInt(1, 100) <= max(0, min(100, $complete))) {
            return 'complete';
        }

        $mask = min(100, max(0, -$analysisLead - $settings['mask_after_deficit']) * $settings['analysis_step']);
        if ($mask === 0 || $random->getInt(1, 100) > $mask) {
            return 'exact';
        }
        if ($count > 1 && $random->getInt(1, 100) <= $settings['extra_probe_recovery']) {
            return 'exact';
        }

        return 'masked';
    }
}
