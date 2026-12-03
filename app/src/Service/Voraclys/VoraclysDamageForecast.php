<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Service\Catalog\GameCatalog;
use App\Service\Combat\CombatSimulator;

final readonly class VoraclysDamageForecast
{
    public function __construct(private GameCatalog $catalog, private CombatSimulator $simulator) {}

    /** Projection de la flotte du devis seule, avec ses technologies, sur les PV observés. */
    public function estimate(array $state, array $ships, \DateTimeImmutable $now): array
    {
        $rules = $state['rules'];
        $cocoon = $state['phase'] === 'cocoon';
        $maximum = $rules[$cocoon ? 'cocoon_health' : 'max_health'];
        $rest = !$cocoon && isset($state['resting_since']) ? new \DateTimeImmutable('@'.$state['resting_since']) : null;
        $hp = $maximum * VoraclysHealth::percentageAt($state['health'], $rest, $now) / 100;
        $modifiers = $this->catalog->all('combat_modifiers')['modifiers'];
        $fire = $cost = $counts = [];
        foreach ($ships as $index => $ship) {
            $slug = $ship['slug'];
            $counts[$slug][$index] = $ship['quantity'];
            $cost[$index] = array_sum($this->catalog->costs($ship));
            $fire[$index] = $this->expectedFire($ship, $modifiers);
        }

        // Les tirs précèdent le Souffle. Une défense commencera un engagement neuf après la poursuite.
        $completed = isset($state['round_due']) ? (int) ($state['round'] ?? 0) : 0;
        $damage = 0.0;
        $rounds = 0;
        for ($round = $completed + 1; $round <= VoraclysHunt::MAX_ROUNDS && $counts && $damage < $hp; ++$round) {
            ++$rounds;
            $values = [];
            foreach ($counts as $slug => $lots) {
                $values[$slug] = 0;
                foreach ($lots as $index => $count) {
                    $damage += $count * $fire[$index];
                    $values[$slug] += $count * $cost[$index];
                }
            }
            if (!$cocoon && $round % VoraclysCombat::BREATH_INTERVAL === 0 && $damage < $hp) {
                $class = VoraclysCombat::dominantClass($values);
                foreach (VoraclysCombat::breathAllocation($counts[$class], $rules['breath_percent']) as $index => $lost) {
                    $counts[$class][$index] -= $lost;
                }
                if (!array_sum($counts[$class])) {
                    unset($counts[$class]);
                }
            }
        }
        $damage = min($hp, $damage);
        return ['damage' => $damage, 'health' => $hp, 'percent' => $hp > 0 ? 100 * $damage / $hp : 0.0, 'rounds' => $rounds];
    }

    /** Tirs moyens hors explosion critique. Le Léviathan et le cocon ont le même profil de cible. */
    private function expectedFire(array $ship, array $modifiers): float
    {
        if ($ship['base_attack'] <= 0) {
            return 0.0;
        }
        $target = VoraclysCombat::TARGET;
        $counter = $this->simulator->counterMultiplier($ship, $target, $modifiers);
        $hits = ($ship['shots_min'] + $ship['shots_max']) / 2 * $this->simulator->hitChance($ship, $target, 0, $counter) / 100;
        $power = $hits * $ship['base_attack'];
        if (($ship['secondary_target_category'] ?? null) === $target['category']) {
            $shots = ($ship['secondary_shots_min'] + $ship['secondary_shots_max']) / 2;
            $chance = $this->simulator->hitChance($ship, $target, $ship['secondary_precision_modifier'] ?? 0, $counter);
            $power += $shots * $ship['secondary_attack'] * $chance / 100;
        }
        return $power * $counter * (1 + array_sum($ship['extra_shot_chances'] ?? []));
    }
}
