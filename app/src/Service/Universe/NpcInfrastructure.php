<?php

namespace App\Service\Universe;

use App\Entity\Universe;
use App\Service\Catalog\GameCatalog;
use App\Service\Player\LeaderboardService;

/** Construit une économie PNJ au budget local, sans reproduire les installations privées d’un voisin. */
final class NpcInfrastructure
{
    public const BUILDINGS = ['power_plant', 'mine_metal', 'mine_hydrogen', 'mine_nano', 'shipyard', 'lab', 'mine_antimatter', 'storage_metal', 'storage_hydrogen', 'storage_nano', 'storage_antimatter', 'storage_electricity', 'fortress'];

    public function __construct(private GameCatalog $catalog) {}

    /** @return array<string,int> */
    public function forBudget(Universe $universe, int $points): array
    {
        $definitions = $this->catalog->forUniverse($universe)['catalog'];
        $remaining = $points * LeaderboardService::MATERIALS_PER_POINT;
        $levels = [];
        do {
            $spent = false;
            foreach (self::BUILDINGS as $slug) {
                $definition = $this->catalog->withTier($definitions['buildings'][$slug], 'basic');
                $level = ($levels[$slug] ?? 0) + 1;
                if (!$this->catalog->isAvailable($definition) || $level > ($definition['max_level'] ?? PHP_INT_MAX)) {
                    continue;
                }
                $price = LeaderboardService::materialValue($this->catalog->costs($definition, $level, 1, 'buildings', $definitions));
                if ($price > 0 && $price <= $remaining) {
                    $levels[$slug] = $level;
                    $remaining -= $price;
                    $spent = true;
                }
            }
        } while ($spent);
        return $levels;
    }
}
