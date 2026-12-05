<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\Universe;
use App\Service\Catalog\GameCatalog;
use App\Service\PirateCampaign\PirateCampaignCatalogue;

final readonly class NorthpolPirateWaves
{
    /** Identifie le barème dans les éditions publiées ; les anciens lots restent lisibles. */
    public const REWARD = ['mode' => 'destroyed_pirates_v1'];

    public function __construct(private PirateCampaignCatalogue $pirates, private GameCatalog $catalog) {}

    public function plans(Universe $universe): array
    {
        $plans = [];
        $missions = array_slice($this->pirates->campaignKeys(1), 0, NorthpolSchedule::WAVE_COUNT);
        foreach ($missions as $index => $mission) {
            $scenario = $this->pirates->prepareForServer($mission, $universe)->battleForServer()->snapshot();
            $raiders = [];
            foreach ($scenario['units'] as $unit) {
                // Le coût de remplacement reste celui de l'univers au moment de publier.
                $definition = $this->catalog->getTierForUniverse($universe, 'ships', $unit['slug'], $unit['tier']);
                $unit['replacement_cost'] = $this->catalog->costs($definition, 1, 1, 'ships');
                $raiders[] = $unit;
            }
            $plans[$index + 1] = [
                'raiders' => $raiders, 'modifiers' => $scenario['modifiers'], 'rounds' => $scenario['rounds'],
                'seed' => random_int(0, 0x7fffffff), 'recharge' => $scenario['recharge'], 'minimumDamage' => 0.0,
            ];
        }

        return $plans;
    }
}
