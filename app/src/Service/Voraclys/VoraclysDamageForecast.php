<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Service\Catalog\GameCatalog;
use App\Service\Combat\CombatSimulator;

final readonly class VoraclysDamageForecast
{
    public function __construct(private GameCatalog $catalog, private CombatSimulator $simulator) {}

    public const TRIALS = 10;
    private const EXACT_SHOT_LIMIT = 128;

    /** Projection historique à tirs moyens, avec le tirage fixe des ripostes. */
    public function estimate(array $state, array $ships, \DateTimeImmutable $now, bool $interception = false, int $travelSeconds = 0): array
    {
        $scenario = $this->scenario($state, $ships, $now, $interception, $travelSeconds);

        return $this->trial($scenario, $state, $ships, $interception, 1, false);
    }

    /** Même flotte et même fenêtre pour les dix tirages, jamais dix envois réels. */
    public function series(array $state, array $ships, \DateTimeImmutable $now, bool $interception = false, int $travelSeconds = 0): array
    {
        $scenario = $this->scenario($state, $ships, $now, $interception, $travelSeconds);
        $trials = [];
        $outcomes = ['victory' => 0, 'survived' => 0, 'fleet_lost' => 0, 'no_contact' => 0];
        $damages = [];
        $losses = [];
        for ($seed = 1; $seed <= self::TRIALS; ++$seed) {
            $result = $this->trial($scenario, $state, $ships, $interception, $seed, true);
            ++$outcomes[$result['outcome']];
            $damages[] = $result['damage'];
            $losses[] = $result['lost'];
            $trials[] = ['number' => $seed] + $result;
        }
        sort($damages, SORT_NUMERIC);
        sort($losses, SORT_NUMERIC);
        $mid = intdiv(self::TRIALS, 2);
        $medianDamage = ($damages[$mid - 1] + $damages[$mid]) / 2;

        return [
            'count' => self::TRIALS,
            'outcomes' => $outcomes,
            'win_percent' => 100 * $outcomes['victory'] / self::TRIALS,
            'health' => $scenario['hp'],
            'median_damage' => $medianDamage,
            'median_percent' => $scenario['hp'] > 0 ? 100 * $medianDamage / $scenario['hp'] : 0.0,
            'min_lost' => $losses[0],
            'max_lost' => $losses[self::TRIALS - 1],
            'trials' => $trials,
        ];
    }

    private function scenario(array $state, array $ships, \DateTimeImmutable $now, bool $interception, int $travelSeconds): array
    {
        $rules = $state['rules'];
        $cocoon = $state['phase'] === 'cocoon';
        $maximum = $rules[$cocoon ? 'cocoon_health' : 'max_health'];
        $rest = !$cocoon && isset($state['resting_since']) ? new \DateTimeImmutable('@'.$state['resting_since']) : null;
        $hp = $maximum * VoraclysHealth::percentageAt($state['health'], $rest, $now, VoraclysHealth::recovery($state)) / 100;
        $modifiers = $this->catalog->all('combat_modifiers')['modifiers'];
        $fire = $profiles = $cost = $counts = [];
        foreach ($ships as $index => $ship) {
            $slug = $ship['slug'];
            $counts[$slug][$index] = $ship['quantity'];
            $cost[$index] = array_sum($this->catalog->costs($ship));
            $fire[$index] = $this->expectedFire($ship, $modifiers);
            $profiles[$index] = $this->fireProfiles($ship, $modifiers);
        }

        // Les tirs précèdent la riposte. Une défense commencera un engagement neuf après la poursuite.
        $ongoing = isset($state['round_due']) && ($state['phase'] !== 'pursuit' || $interception);
        $completed = $ongoing ? (int) ($state['round'] ?? 0) : 0;
        $lastRound = VoraclysHunt::MAX_ROUNDS;
        if ($interception) {
            $arrival = $now->getTimestamp() + $travelSeconds;
            $firstDue = $ongoing ? $state['round_due'] : $arrival + VoraclysHunt::ROUND_SECONDS;
            if ($firstDue < $arrival) {
                $skipped = (int) ceil(($arrival - $firstDue) / VoraclysHunt::ROUND_SECONDS);
                $completed += $skipped;
                $firstDue += $skipped * VoraclysHunt::ROUND_SECONDS;
                // Une flotte arrivant après le dixième tour ouvrira un nouvel engagement.
                if ($completed >= VoraclysHunt::MAX_ROUNDS) {
                    $completed = 0;
                    $firstDue = $arrival + VoraclysHunt::ROUND_SECONDS;
                }
            }
            $seconds = $state['impact_at'] - $firstDue;
            $roundsAvailable = $seconds > 0 ? 1 + intdiv($seconds - 1, VoraclysHunt::ROUND_SECONDS) : 0;
            $lastRound = min($lastRound, $completed + $roundsAvailable);
        }

        return compact('hp', 'cocoon', 'counts', 'cost', 'fire', 'profiles', 'completed', 'lastRound');
    }

    private function trial(array $scenario, array $state, array $ships, bool $interception, int $seed, bool $sample): array
    {
        $hp = $scenario['hp'];
        $counts = $scenario['counts'];
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $damage = 0.0;
        $roundHistory = [];
        for ($round = $scenario['completed'] + 1; $round <= $scenario['lastRound'] && $counts && $damage < $hp; ++$round) {
            $before = $damage;
            $values = [];
            $rankRows = [];
            foreach ($counts as $slug => $lots) {
                $values[$slug] = 0;
                foreach ($lots as $index => $count) {
                    if ($count <= 0) {
                        continue;
                    }
                    if ($sample) {
                        $fire = $this->sampleFire($count, $scenario['profiles'][$index], $random);
                        $damage += $fire['damage'];
                        $rankRows[$index] = [
                            'slug' => $slug, 'tier' => $ships[$index]['tier'] ?? 'basic',
                            'start' => $count, 'shots' => $fire['shots'], 'hits' => $fire['hits'],
                        ];
                    } else {
                        $damage += $count * $scenario['fire'][$index];
                    }
                    $values[$slug] += $count * $scenario['cost'][$index];
                }
            }
            $damage = min($hp, $damage);
            $attack = $scenario['cocoon'] ? null : VoraclysCombat::retaliation($state['rules'], $round, interception: $interception);
            $losses = [];
            if ($attack !== null && $damage < $hp) {
                $losses = VoraclysCombat::volleyLosses($counts, $values, $state['rules']['breath_percent'], $attack['hits'], $random);
                foreach ($counts as $model => $lots) {
                    foreach ($lots as $index => $count) {
                        $counts[$model][$index] -= $losses[$index] ?? 0;
                    }
                    if (!array_sum($counts[$model])) {
                        unset($counts[$model]);
                    }
                }
            }
            foreach ($rankRows as $index => &$row) {
                $row['round_lost'] = $losses[$index] ?? 0;
            }
            unset($row);
            $roundHistory[] = [
                'number' => $round,
                'damage' => $damage - $before,
                'health_remaining' => $hp - $damage,
                'lost' => array_sum($losses),
                'retaliation' => $losses !== [] ? $attack['kind'] : null,
                'own' => array_values($rankRows),
                'enemy' => [],
            ];
        }
        $lost = 0;
        $survivors = 0;
        $units = $lossDetails = [];
        foreach ($ships as $index => $ship) {
            $remaining = $counts[$ship['slug']][$index] ?? 0;
            $missing = $ship['quantity'] - $remaining;
            $survivors += $remaining;
            $row = [
                'label' => $ship['label'] ?? $ship['slug'],
                'tier' => $ship['tier'] ?? 'basic',
                'engaged' => $ship['quantity'],
                'lost' => $missing,
                'survivors' => $remaining,
            ];
            $units[] = $row + [
                'slug' => $ship['slug'],
                'unit' => $row['label'],
                'role' => 'attacker',
                'initial' => $row['engaged'],
            ];
            if ($missing > 0) {
                $lost += $missing;
                $lossDetails[] = $row;
            }
        }
        $outcome = match (true) {
            $roundHistory === [] => 'no_contact',
            $damage >= $hp => 'victory',
            $survivors === 0 => 'fleet_lost',
            default => 'survived',
        };

        return [
            'damage' => $damage,
            'health' => $hp,
            'percent' => $hp > 0 ? 100 * $damage / $hp : 0.0,
            'rounds' => count($roundHistory),
            'lost' => $lost,
            'survivors' => $survivors,
            'loss_details' => $lossDetails,
            'units' => $units,
            'round_history' => $roundHistory,
            'outcome' => $outcome,
        ];
    }

    private function fireProfiles(array $ship, array $modifiers): array
    {
        if ($ship['base_attack'] <= 0) {
            return [];
        }

        $target = VoraclysCombat::TARGET;
        $counter = $this->simulator->counterMultiplier($ship, $target, $modifiers);
        $extras = array_map(static fn ($chance): float => max(0, min(1, (float) $chance)), $ship['extra_shot_chances'] ?? []);
        $profiles = [[
            'min' => (int) $ship['shots_min'], 'max' => (int) $ship['shots_max'],
            'hit' => $this->simulator->hitChance($ship, $target, 0, $counter) / 100,
            'damage' => $ship['base_attack'] * $counter, 'extras' => $extras,
        ]];
        if (($ship['secondary_target_category'] ?? null) === $target['category']) {
            $profiles[] = [
                'min' => (int) $ship['secondary_shots_min'], 'max' => (int) $ship['secondary_shots_max'],
                'hit' => $this->simulator->hitChance($ship, $target, $ship['secondary_precision_modifier'] ?? 0, $counter) / 100,
                'damage' => $ship['secondary_attack'] * $counter, 'extras' => $extras,
            ];
        }

        return $profiles;
    }

    /** Pour un grand lot, échantillonne les compteurs sans matérialiser tous les tirs. */
    private function sampleFire(int $count, array $profiles, \Random\Randomizer $random): array
    {
        $damage = 0.0;
        $totalShots = $totalHits = 0;
        foreach ($profiles as $profile) {
            $maxBase = $profile['max'] * $count;
            if ($maxBase === 0) {
                continue;
            }

            $baseShots = 0;
            if ($count <= self::EXACT_SHOT_LIMIT) {
                for ($ship = 0; $ship < $count; ++$ship) {
                    $baseShots += $random->getInt($profile['min'], $profile['max']);
                }
            } else {
                // Somme de salves uniformes discrètes ; borner aux minima et maxima physiques.
                $range = $profile['max'] - $profile['min'];
                $baseShots = $this->sampleNormal(
                    $count * ($profile['min'] + $profile['max']) / 2,
                    $count * $range * ($range + 2) / 12,
                    $profile['min'] * $count, $maxBase, $random,
                );
            }
            $shots = $baseShots;
            foreach ($profile['extras'] as $probability) {
                $shots += $this->sampleBinomial($baseShots, $probability, $random);
            }
            $hits = $this->sampleBinomial($shots, $profile['hit'], $random);
            $totalShots += $shots;
            $totalHits += $hits;
            $damage += $hits * $profile['damage'];
        }

        return ['damage' => $damage, 'shots' => $totalShots, 'hits' => $totalHits];
    }

    private function sampleBinomial(int $count, float $probability, \Random\Randomizer $random): int
    {
        if ($probability <= 0 || $count === 0) {
            return 0;
        }
        if ($probability >= 1) {
            return $count;
        }
        if ($count > self::EXACT_SHOT_LIMIT) {
            return $this->sampleNormal($count * $probability, $count * $probability * (1 - $probability), 0, $count, $random);
        }
        $hits = 0;
        for ($i = 0; $i < $count; ++$i) {
            $hits += (int) ($random->nextFloat() < $probability);
        }

        return $hits;
    }

    private function sampleNormal(float $mean, float $variance, int $min, int $max, \Random\Randomizer $random): int
    {
        $variation = $variance > 0
            ? sqrt(-2 * $variance * log(1 - $random->nextFloat())) * cos(2 * M_PI * $random->nextFloat())
            : 0;
        return max($min, min($max, (int) round($mean + $variation)));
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
