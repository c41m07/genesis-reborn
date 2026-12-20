<?php
namespace App\Service\Player;

use App\Entity\{Fleet,FleetShip,MarketTrade,Planet,PlanetDefense,PlayerTechnology,PlayerUniverse,Universe};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;

final class LeaderboardService
{
    public const SCORE_VERSION = 1;
    // Deux unités équivalent hydrogène par métal : 100 métal donnent toujours un point.
    public const MATERIALS_PER_POINT = 200;

    public function __construct(private GameRepository $repo, private GameCatalog $catalog, private PlayerProtection $protection) {}

    public function forUniverse(PlayerUniverse $context): array
    {
        return $this->rankPlayers($this->playerScores($context));
    }

    /** Les protections et les totaux de guilde portent sur tous les empires contrôlés. */
    public function playerScores(PlayerUniverse $context): array
    {
        return $this->scoreRows($context->universe);
    }

    /** Score courant utilisé par les protections, y compris les cargos du couloir commercial. */
    public function scoreFor(PlayerUniverse $membership): ?array
    {
        if (!$membership->isPlayerControlled()) {
            return null;
        }
        return $this->scoreRows($membership->universe, [$membership])[0] ?? null;
    }

    /** @param list<int> $ids Participations sélectionnées dans l’univers du demandeur. */
    public function scoresForMembers(PlayerUniverse|Universe $viewer, array $ids): array
    {
        $universe = $viewer instanceof Universe ? $viewer : $viewer->universe;
        $members = $this->repo->membershipIdentities($universe, $ids);
        return $members === [] ? [] : $this->scoreRows($universe, $members);
    }

    /** Le relevé persistant départage les ex æquo par pseudo. Les protections sont calculées à la consultation. */
    public function snapshotTotals(Universe $universe): array
    {
        $players = array_values(array_filter($this->repo->membershipIdentities($universe),
            static fn (PlayerUniverse $member): bool => $member->isPlayerControlled() && $member->nativeNpcOrigin === null));

        return $players ? $this->scoreTotals($universe, $players) : [];
    }

    /** @param list<PlayerUniverse>|null $selected */
    private function scoreRows(Universe $universe, ?array $selected = null): array
    {
        $result = $this->scoreTotals($universe, $selected);
        if ($selected !== null && count($result) > 1) {
            return $this->protection->forLeaderboardRows($result);
        }
        foreach ($result as &$entry) {
            $entry['protection'] = $this->protection->status($entry['membership'], $entry['total_points']);
        }
        unset($entry);

        return $result;
    }

    /** @param list<PlayerUniverse>|null $selected */
    private function scoreTotals(Universe $universe, ?array $selected): array
    {
        $definitions = $this->catalog->forUniverse($universe)['catalog'];
        $memberships = $selected ?? $this->repo->all(PlayerUniverse::class, ['universe' => $universe, 'nativeNpcOrigin' => null]);
        $planets = $this->repo->planets($universe, owners: $selected);
        $fleets = $this->repo->all(Fleet::class, ['playerUniverse' => $memberships]);
        $rows = [];
        foreach ($memberships as $membership) {
            $rows[$membership->id] = [
                'membership' => $membership,
                'building_resources' => 0,
                'research_resources' => 0,
                'fleet_resources' => 0,
                'fleet_units' => 0,
                'ship_units' => 0,
                'defense_units' => 0,
                'planets' => 0,
            ];
        }

        $levels = $this->repo->buildingLevelsByPlanet($planets);
        $values = $this->buildingValues($definitions, $levels);
        foreach ($planets as $planet) {
            if ($planet->owner) {
                ++$rows[$planet->owner->id]['planets'];
                // L'arrondi du classement intervient après la somme de toutes les colonies.
                $rows[$planet->owner->id]['building_resources'] += $values[$planet->id] ?? 0;
            }
        }
        foreach ($this->repo->all(PlayerTechnology::class, ['playerUniverse' => $memberships]) as $technology) {
            if ($technology->level > 0) {
                $rows[$technology->playerUniverse->id]['research_resources'] += $this->cumulativeCost($definitions, 'technologies', $technology->slug, $technology->level, $technology->tier);
            }
        }
        foreach ($this->repo->all(FleetShip::class, ['fleet' => $fleets]) as $ship) {
            if ($ship->quantity < 1) {
                continue;
            }
            $row = &$rows[$ship->fleet->playerUniverse->id];
            $row['fleet_resources'] += $this->unitCost($universe, 'ships', $ship->slug, $ship->quantity, $ship->tier);
            $row['ship_units'] += $ship->quantity;
            unset($row);
        }
        // Le couloir protège ces cargos en les séparant des flottes de combat,
        // sans retirer leur valeur du classement ni de la protection du joueur.
        $tradeCriteria = [
            'universe' => $universe, 'status' => ['outbound', 'returning', 'awaiting_colony'],
        ];
        if ($selected !== null) {
            $tradeCriteria['membershipId'] = array_column($selected, 'id');
        }
        foreach ($this->repo->all(MarketTrade::class, $tradeCriteria) as $trade) {
            if (!isset($rows[$trade->membershipId])) {
                continue;
            }
            $row = &$rows[$trade->membershipId];
            foreach ($trade->ships as $rank => $quantity) {
                $row['fleet_resources'] += $this->unitCost($universe, 'ships', 'transport', $quantity, $rank);
                $row['ship_units'] += $quantity;
            }
            unset($row);
        }
        foreach ($this->repo->all(PlanetDefense::class, ['planet' => $planets]) as $defense) {
            if ($defense->quantity < 1 || !$defense->planet->owner) {
                continue;
            }
            $row = &$rows[$defense->planet->owner->id];
            $row['fleet_resources'] += $this->unitCost($universe, 'defenses', $defense->slug, $defense->quantity, $defense->tier);
            $row['defense_units'] += $defense->quantity;
            unset($row);
        }

        $result = [];
        foreach ($rows as $row) {
            $membership = $row['membership'];
            if (!$membership->isPlayerControlled()) {
                continue;
            }
            $row['fleet_units'] = $row['ship_units'] + $row['defense_units'];
            $row['building_points'] = intdiv($row['building_resources'], self::MATERIALS_PER_POINT);
            $row['research_points'] = intdiv($row['research_resources'], self::MATERIALS_PER_POINT);
            $row['fleet_points'] = intdiv($row['fleet_resources'], self::MATERIALS_PER_POINT);
            $row['total_points'] = $row['building_points'] + $row['research_points'] + $row['fleet_points'];
            $result[] = $row;
        }

        return $result;
    }

    public function rankPlayers(array $result): array
    {
        foreach ([
            'points' => 'total_points',
            'buildings' => 'building_points',
            'research' => 'research_points',
            'fleet' => 'fleet_points',
            'planets' => 'planets',
        ] as $sort => $field) {
            $sorted = $result;
            uasort($sorted, static fn (array $a, array $b): int =>
                ($b[$field] <=> $a[$field])
                ?: strcasecmp($a['membership']->player->username, $b['membership']->player->username)
            );
            $rank = 1;
            foreach ($sorted as $resultIndex => $row) {
                $result[$resultIndex]['ranks'][$sort] = $rank++;
            }
        }

        usort($result, static fn (array $a, array $b): int => $a['ranks']['points'] <=> $b['ranks']['points']);

        return $result;
    }

    /** Additionne les points des membres actuels, sans modifier le calcul individuel. */
    public function guildsForUniverse(PlayerUniverse $viewer, ?array $playerRows = null): array
    {
        $scores = [];
        foreach ($playerRows ?? $this->forUniverse($viewer) as $row) $scores[$row['membership']->id] = $row;
        $guilds = $this->repo->all(\App\Entity\Guild::class, ['universe' => $viewer->universe,'archivedAt'=>null]);
        $rows = [];
        foreach ($guilds as $guild) {
            $row = ['guild' => $guild, 'members' => 0, 'building_points' => 0, 'research_points' => 0, 'fleet_points' => 0, 'total_points' => 0, 'median_points' => 0];
            $totals = [];
            foreach ($this->repo->all(\App\Entity\GuildMember::class, ['guild' => $guild]) as $member) {
                $score = $scores[$member->playerUniverse->id] ?? null;
                if ($score === null) continue;
                ++$row['members'];
                foreach (['building_points', 'research_points', 'fleet_points', 'total_points'] as $key) $row[$key] += $score[$key];
                $totals[] = $score['total_points'];
            }
            sort($totals, SORT_NUMERIC);
            $count = count($totals);
            if ($count > 0) $row['median_points'] = $count % 2 ? $totals[intdiv($count, 2)] : ($totals[$count / 2 - 1] + $totals[$count / 2]) / 2;
            $rows[] = $row;
        }
        usort($rows, static fn (array $a, array $b): int => ($b['total_points'] <=> $a['total_points']) ?: strcasecmp($a['guild']->name, $b['guild']->name) ?: ($a['guild']->id <=> $b['guild']->id));
        foreach ($rows as $index => &$row) $row['rank'] = $index + 1;
        unset($row);
        return $rows;
    }

    public function fleetPoints(Fleet $fleet, array $ships): int
    {
        return $this->fleetStrength($fleet->playerUniverse->universe, $ships)['fleetPoints'];
    }

    /**
     * @param list<FleetShip> $ships
     * @return array{shipCount:int, fleetPoints:int}
     */
    public function fleetStrength(Universe $universe, array $ships): array
    {
        $count = 0;
        $resources = 0;
        foreach ($ships as $ship) {
            if ($ship->quantity <= 0) {
                continue;
            }
            $count += $ship->quantity;
            $resources += $this->unitCost($universe, 'ships', $ship->slug, $ship->quantity, $ship->tier);
        }
        return ['shipCount' => $count, 'fleetPoints' => intdiv($resources, self::MATERIALS_PER_POINT)];
    }

    /** Valeur des défenses fixes, avec le même arrondi que les points militaires. */
    public function fixedDefensePoints(array $colonies): array
    {
        $values = [];
        foreach ($this->repo->all(PlanetDefense::class, ['planet' => $colonies]) as $unit) {
            if ($unit->quantity <= 0) continue;
            $planet = $unit->planet;
            $values[$planet->id] = ($values[$planet->id] ?? 0)
                + $this->unitCost($planet->solarSystem->galaxy->universe, 'defenses', $unit->slug, $unit->quantity, $unit->tier);
        }
        return array_map(static fn (int $value): int => intdiv($value, self::MATERIALS_PER_POINT), $values);
    }

    /** Points courants des bâtiments à partir des niveaux déjà lus pour les colonies du propriétaire. */
    public function colonyBuildingPoints(PlayerUniverse $owner, array $levelsByPlanet): array
    {
        $definitions = $this->catalog->forUniverse($owner->universe)['catalog'];
        return array_map(
            static fn (int $value): int => intdiv($value, self::MATERIALS_PER_POINT),
            $this->buildingValues($definitions, $levelsByPlanet),
        );
    }

    private function buildingValues(array $definitions, array $levelsByPlanet): array
    {
        $costs = [];
        $values = [];
        foreach ($levelsByPlanet as $planetId => $families) {
            $total = 0;
            foreach ($families as $slug => $tiers) {
                foreach ($tiers as $tier => $level) {
                    if ($level < 1) {
                        continue;
                    }
                    $costs[$slug][$tier][$level] ??= $this->cumulativeCost($definitions, 'buildings', $slug, $level, $tier);
                    $total += $costs[$slug][$tier][$level];
                }
            }
            $values[$planetId] = $total;
        }
        return $values;
    }

    /** Budget initial des PNJ, exprimé avec le barème de la fiche Mes colonies. */
    public function strongestColonyBuildingPoints(\App\Entity\SolarSystem $system): ?int
    {
        $colonies = $this->repo->playerColoniesInSystem($system);
        if ($colonies === []) {
            return null;
        }
        $levels = $this->repo->buildingLevelsByPlanet($colonies);
        $scores = $this->colonyBuildingPoints($colonies[0]->owner, $levels);
        return $scores === [] ? 0 : max($scores);
    }

    /** Valeur actuelle des biens PNJ au même barème, y compris ses vaisseaux en vol. */
    public function nativeNpcPoints(Planet $planet, array $buildings, array $research): array
    {
        $universe = $planet->solarSystem->galaxy->universe;
        $definitions = $this->catalog->forUniverse($universe)['catalog'];
        $building = $tech = $military = 0;
        $inventory = [];
        foreach ($buildings as $slug => $tiers) {
            foreach ($tiers as $tier => $level) {
                $building += $this->cumulativeCost($definitions, 'buildings', $slug, $level, $tier);
            }
        }
        foreach ($research as $slug => $ranks) {
            foreach (is_int($ranks) ? ['basic' => $ranks] : $ranks as $tier => $level) {
                $tech += $this->cumulativeCost($definitions, 'technologies', $slug, $level, $tier);
            }
        }
        foreach (['ships' => \App\Entity\PlanetNpcShip::class, 'defenses' => PlanetDefense::class] as $group => $class) {
            foreach ($this->repo->all($class, ['planet' => $planet]) as $unit) {
                $inventory[$group][$unit->slug][$unit->tier] = $unit->quantity;
                if ($unit->quantity > 0) $military += $this->unitCost($universe, $group, $unit->slug, $unit->quantity, $unit->tier);
            }
        }
        foreach ($this->repo->nativeShipsInFlight($planet) as $ship) {
            $inventory['ships'][$ship['slug']][$ship['tier']] = ($inventory['ships'][$ship['slug']][$ship['tier']] ?? 0) + (int) $ship['quantity'];
            $military += $this->unitCost($universe, 'ships', $ship['slug'], (int) $ship['quantity'], $ship['tier']);
        }
        $military = intdiv($military, self::MATERIALS_PER_POINT);
        return ['inventory' => $inventory, 'military' => $military, 'total' => $military + intdiv($building, self::MATERIALS_PER_POINT) + intdiv($tech, self::MATERIALS_PER_POINT)];
    }

    private function cumulativeCost(array $definitions, string $group, string $slug, int $level, string $tier): int
    {
        $definition = $this->catalog->withTier($definitions[$group][$slug], $tier);
        $total = 0;
        for ($currentLevel = 1; $currentLevel <= $level; ++$currentLevel) {
            $total += self::materialValue($this->catalog->costs($definition, $currentLevel, 1, $group, $definitions));
        }

        return $total;
    }

    private function unitCost(\App\Entity\Universe $universe,string $group,string $slug,int $quantity,string $tier='basic'):int
    {
        return self::materialValue($this->catalog->costs($this->catalog->getTierForUniverse($universe,$group,$slug,$tier),1,$quantity));
    }

    /** Le même panier sert au classement et à l’évaluation du droit d’attaque. */
    public static function materialValue(array $costs): int
    {
        $total = 0;
        foreach (GameCatalog::MATERIAL_WEIGHTS as $resource => $weight) {
            $total += ($costs[$resource] ?? 0) * $weight;
        }

        return $total;
    }
}
