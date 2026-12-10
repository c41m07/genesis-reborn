<?php
namespace App\Service\Combat;

use App\Entity\Universe;
use App\Service\Catalog\GameCatalog;

final class CombatUnitFactory
{
    public function __construct(private GameCatalog $catalog,private TechnologyEffectCalculator $technologies) {}

    public function ships(Universe $universe,array $composition,array $levels): array
    {
        $units=[];
        foreach ($composition as $slug => $tiers) {
            foreach ($tiers as $tier => $quantity) {
                if ($quantity <= 0) continue;
                $definition = $this->catalog->getTierForUniverse($universe, 'ships', $slug, $tier);
                $units[] = $definition + ['quantity' => $quantity, 'tier' => $tier, 'replacement_cost' => $this->catalog->costs($definition)];
            }
        }
        return $this->technologies->applyToShips($units,$levels,$universe);
    }

    public function defense(Universe $universe,string $slug,string $tier,array $levels,array $fortressLevels): array
    {
        $definition=$this->catalog->getTierForUniverse($universe,'defenses',$slug,$tier);
        $definition['replacement_cost'] = $this->catalog->costs($definition);
        return $this->technologies->groundDefenseProfile($definition, $levels, $universe, $fortressLevels);
    }
}
