<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{Fleet, FleetShip, GameEvent, Planet, PlanetBuilding, PlanetDefense, PlayerTechnology};
use App\Repository\GameRepository;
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
        if (!$cocoon && $state['health'] > 0 && ($breathOnly || $state['round'] % self::BREATH_INTERVAL === 0)) {
            $losses = $this->breath($classes, $state['rules']['breath_percent']);
        }
        $survivors = $defenses !== [];
        foreach ($classes as $class) {
            if (array_sum(array_column($class['rows'], 'quantity')) > 0) {
                $survivors = true;
                break;
            }
        }
        return ['present' => $participants !== [], 'survivors' => $survivors, 'damage' => $damage, 'losses' => $losses];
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

    public static function breathLoss(int $count, int $percent): int
    {
        return intdiv($count * $percent + 99, 100);
    }

    /** Le plus fort reste conserve le total des pertes même si une classe est répartie entre plusieurs flottes et tiers. */
    private function breath(array $classes, int $percent): array
    {
        if (!$classes) {
            return [];
        }
        $values = array_map(static fn(array $group) => $group['value'], $classes);
        $rows = $classes[self::dominantClass($values)]['rows'];
        $losses = [];
        $allocation = self::breathAllocation(array_column($rows, 'quantity', 'id'), $percent);
        foreach ($rows as $row) {
            $lost = $allocation[$row->id];
            $row->quantity -= $lost;
            $id = $row->fleet->playerUniverse->id;
            $losses[$id] = ($losses[$id] ?? 0) + $lost;
        }
        return $losses;
    }
    /** Répartit les pertes entre lots au plus fort reste ; la clé départage les égalités. */
    public static function breathAllocation(array $counts, int $percent): array
    {
        ksort($counts, SORT_NUMERIC);
        $losses = $remainders = [];
        foreach ($counts as $id => $count) {
            $losses[$id] = intdiv($count * $percent, 100);
            $remainders[$id] = $count * $percent % 100;
        }
        arsort($remainders, SORT_NUMERIC);
        $extra = self::breathLoss(array_sum($counts), $percent) - array_sum($losses);
        foreach (array_slice(array_keys($remainders), 0, $extra) as $id) {
            ++$losses[$id];
        }
        return $losses;
    }

}
