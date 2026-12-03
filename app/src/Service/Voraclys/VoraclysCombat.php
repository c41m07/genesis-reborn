<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{Fleet, FleetShip, GameEvent, Planet, PlanetBuilding, PlanetDefense, PlayerTechnology};
use App\Repository\GameRepository;
use Random\{Engine\Mt19937, Randomizer};
use App\Service\Catalog\GameCatalog;
use App\Service\Combat\{CombatSimulator, CombatUnitFactory};

final readonly class VoraclysCombat
{
    public const BREATH_INTERVAL = 3;
    public const TARGET = [
        'slug' => 'voraclys', 'quantity' => 1, 'precision' => 0, 'tracking' => 0, 'signature' => 100,
        'evasion' => 0, 'base_attack' => 0, 'shots_min' => 0, 'shots_max' => 0, 'category' => 'heavy',
    ];

    public function __construct(
        private GameRepository $game,
        private GameCatalog $catalog,
        private CombatUnitFactory $units,
        private CombatSimulator $simulator,
    ) {}

    /** @param list<Fleet> $fleets Toutes les flottes participantes sont déjà verrouillées. */
    public function strike(GameEvent $event, array $fleets, ?Planet $defending, int $timestamp, bool $breathOnly = false): array
    {
        $state = &$event->parameters['voraclys'];
        $cocoon = $state['phase'] === 'cocoon';
        $maximum = $state['rules'][$cocoon ? 'cocoon_health' : 'max_health'];
        $hp = $state['health'] * $maximum / 100;
        $participants = $classes = $levels = [];
        foreach ($fleets as $fleet) {
            $member = $fleet->playerUniverse;
            $levels[$member->id] ??= $this->game->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $member]);
            $composition = $rows = [];
            foreach ($this->game->all(FleetShip::class, ['fleet' => $fleet], ['id' => 'ASC']) as $row) {
                if ($row->quantity > 0) {
                    $rows[$row->slug][$row->tier] = $row;
                    $composition[$row->slug][$row->tier] = $row->quantity;
                }
            }
            $ships = $this->units->ships($event->universe, $composition, $levels[$member->id]);
            if ($ships) {
                $participants[] = $this->participant('fleet'.$fleet->id, $member->id, $ships);
            }
            foreach ($ships as $ship) {
                $row = $rows[$ship['slug']][$ship['tier']];
                $classes[$row->slug]['rows'][] = $row;
                $classes[$row->slug]['value'] = ($classes[$row->slug]['value'] ?? 0) + $row->quantity * array_sum($ship['replacement_cost']);
            }
        }
        $defenses = [];
        if ($defending && !$breathOnly) {
            $member = $defending->owner;
            $fortress = $this->game->levelsByTier(PlanetBuilding::class, ['planet' => $defending])['fortress'] ?? [];
            $tech = $levels[$member->id] ?? $this->game->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $member]);
            foreach ($this->game->all(PlanetDefense::class, ['planet' => $defending], ['id' => 'ASC']) as $row) {
                if ($row->quantity > 0) {
                    $defenses[] = ['quantity' => $row->quantity, 'tier' => $row->tier] + $this->units->defense($event->universe, $row->slug, $row->tier, $tech, $fortress);
                }
            }
            if ($defenses) {
                $participants[] = $this->participant('colony'.$defending->id, $member->id, $defenses);
            }
        }
        $damage = $losses = [];
        if ($participants && !$breathOnly) {
            $owners = array_column($participants, 'score_owner', 'id');
            $participants[] = ['id' => 'voraclys', 'role' => 'attacker', 'camp' => 'creature', 'arrival_round' => 1, 'units' => [self::TARGET + ['hp' => $hp]]];
            $result = $this->simulator->simulate($participants, [], $this->catalog->all('combat_modifiers')['modifiers'], 1, crc32($event->id.':'.$timestamp));
            $remaining = 0.0;
            foreach ($result['survivors'] as $survivor) {
                if ($survivor['owner'] === 'voraclys') {
                    $remaining = $survivor['hp'] ?? $survivor['hp_max'];
                    break;
                }
            }
            $round = $result['rounds'][0];
            $damage = $round['damage_by_score_owner'] ?? [];
            if (isset($round['shots'])) {
                $damage = [];
                foreach ($round['shots'] as $shot) {
                    $member = $owners[explode(':', $shot['attacker'], 2)[0]] ?? null;
                    if ($member !== null) {
                        // Comme le mode agrégé, retenir le tir appliqué aux PV ; une explosion critique
                        // peut détruire la cible sans infliger de dégâts de tir supplémentaires.
                        $damage[$member] = ($damage[$member] ?? 0) + $shot['damage'];
                    }
                }
            }
            $state['health'] = min(100, max(0, 100 * $remaining / $maximum));
        }
        $attack = null;
        if (!$cocoon && $state['health'] > 0 && $classes) {
            $attack = self::retaliation($state['rules'], $state['round'], $breathOnly, $state['phase'] === 'pursuit');
            if ($attack !== null) {
                $seed = crc32($event->id.':'.$timestamp.':'.$state['round'].':'.$attack['kind']);
                $losses = $this->applyVolley($classes, $state['rules']['breath_percent'], $attack['hits'], new Randomizer(new Mt19937($seed)));
            }
        }
        $survivors = $defenses !== [];
        foreach ($classes as $class) {
            if (array_sum(array_column($class['rows'], 'quantity')) > 0) {
                $survivors = true;
                break;
            }
        }
        return ['present' => $participants !== [], 'survivors' => $survivors, 'damage' => $damage, 'losses' => $losses, 'retaliation' => $attack];
    }

    private function participant(string $id, int $owner, array $units): array
    {
        return ['id' => $id, 'score_owner' => (string) $owner, 'role' => 'defender', 'camp' => 'hunters', 'arrival_round' => 1, 'units' => $units];
    }

    public static function dominantClass(array $valuesBySlug): ?string
    {
        if (!$valuesBySlug) {
            return null;
        }
        ksort($valuesBySlug);
        arsort($valuesBySlug, SORT_NUMERIC);
        return (string) array_key_first($valuesBySlug);
    }

    /** @return ?array{kind: string, hits: int} */
    public static function retaliation(array $rules, int $round, bool $breathOnly = false, bool $interception = false): ?array
    {
        if (!$breathOnly && !$interception && isset($rules['fleet_attacks'])) {
            foreach ($rules['fleet_attacks'] as $kind => $attack) {
                if (in_array($round, $attack['rounds'], true)) {
                    return ['kind' => $kind, 'hits' => $attack['hits']];
                }
            }
            return null;
        }
        // Une ancienne chasse garde son Souffle tous les trois tours. La morsure de siège le force.
        if ($breathOnly || $round % self::BREATH_INTERVAL === 0) {
            return ['kind' => 'breath', 'hits' => 1];
        }
        return null;
    }

    public static function breathLoss(int $count, int $percent): int
    {
        return intdiv($count * $percent + 99, 100);
    }

    private function applyVolley(array $classes, int $percent, int $hits, Randomizer $random): array
    {
        $counts = $values = [];
        foreach ($classes as $slug => $group) {
            $counts[$slug] = array_column($group['rows'], 'quantity', 'id');
            $values[$slug] = $group['value'];
        }
        $allocation = self::volleyLosses($counts, $values, $percent, $hits, $random);
        $losses = [];
        foreach ($classes as $group) {
            foreach ($group['rows'] as $row) {
                $lost = $allocation[$row->id] ?? 0;
                if ($lost > 0) {
                    $row->quantity -= $lost;
                    $owner = $row->fleet->playerUniverse->id;
                    $losses[$owner] = ($losses[$owner] ?? 0) + $lost;
                }
            }
        }
        return $losses;
    }

    /**
     * Un lot représente un modèle et un rang dans une flotte. Les clés des lots sont uniques.
     * Chaque petit coup tire un modèle avec remise parmi ceux présents au début de la salve.
     * @param array<string, array<int, int>> $counts
     * @return array<int, int> pertes par lot touché
     */
    public static function volleyLosses(array $counts, array $values, int $percent, int $hits, ?Randomizer $random = null): array
    {
        if (!$counts) {
            return [];
        }
        if ($hits === 1) {
            $targetHits = [self::dominantClass($values) => 1];
        } else {
            $random ??= new Randomizer();
            $models = array_keys($counts);
            sort($models, SORT_STRING);
            $last = count($models) - 1;
            $targetHits = [];
            for ($hit = 0; $hit < $hits; ++$hit) {
                $model = $models[$random->getInt(0, $last)];
                $targetHits[$model] = ($targetHits[$model] ?? 0) + 1;
            }
        }

        // Les fractions de tous les coups sont additionnées avant l’arrondi unique.
        // On distribue les unités restantes au plus fort reste, puis par clé de lot en cas d’égalité.
        $denominator = 100 * $hits;
        $remainders = $losses = [];
        foreach ($targetHits as $model => $received) {
            foreach ($counts[$model] as $id => $count) {
                $numerator = $count * $percent * $received;
                $losses[$id] = intdiv($numerator, $denominator);
                $remainders[$id] = $numerator % $denominator;
            }
        }
        $extra = intdiv(array_sum($remainders) + $denominator - 1, $denominator);
        ksort($remainders, SORT_NUMERIC);
        arsort($remainders, SORT_NUMERIC);
        foreach (array_slice(array_keys($remainders), 0, $extra) as $id) {
            ++$losses[$id];
        }
        ksort($losses, SORT_NUMERIC);
        return $losses;
    }

    /** Répartition historique d’un Souffle sur les lots de son unique classe cible. */
    public static function breathAllocation(array $counts, int $percent): array
    {
        return self::volleyLosses(['target' => $counts], ['target' => 0], $percent, 1);
    }
}
