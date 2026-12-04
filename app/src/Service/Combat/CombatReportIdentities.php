<?php
declare(strict_types=1);

namespace App\Service\Combat;

use App\Entity\{CombatLog, CombatParticipant, PlayerUniverse, SolarSystem};
use App\Repository\{FleetWatchRepository, GameRepository};

final readonly class CombatReportIdentities
{
    public function __construct(private GameRepository $repo, private FleetWatchRepository $discoveries) {}

    /** @return array{opponents: list<array{name: string, coordinates: list<string>}>, hidden: bool} */
    public function visible(CombatLog $report, PlayerUniverse $viewer, bool $defends): array
    {
        $target = $report->combatEvent->planet;
        if ($target->solarSystem->galaxy->universe->id !== $viewer->universe->id) {
            return ['opponents' => [], 'hidden' => true];
        }

        if (!$defends) {
            if (!$this->discoveries->discovered($viewer, [$target->solarSystem->id])) {
                return ['opponents' => [], 'hidden' => true];
            }
            $loot = $report->snapshot['loot'] ?? [];
            if (array_key_exists('source_player_universe_id', $loot)) {
                $id = $loot['source_player_universe_id'];
                $owner = $id !== null ? $this->repo->find(PlayerUniverse::class, (int) $id) : null;
            } else {
                // Sans propriétaire figé, une acquisition postérieure ne dit rien du combat.
                $owner = $target->confirmedOwnerNameAt($report->combatEvent->startedAt) !== null ? $target->owner : null;
            }
            $known = $owner !== null && $owner->id !== $viewer->id && $owner->universe->id === $viewer->universe->id;

            return [
                'opponents' => $known ? [['name' => $owner->getDisplayName(), 'coordinates' => [$target->coordinates()]]] : [],
                'hidden' => !$known,
            ];
        }

        $loot = $report->snapshot['loot'] ?? [];
        $ownsDefendedColony = array_key_exists('source_player_universe_id', $loot)
            ? $loot['source_player_universe_id'] === $viewer->id
            : $target->owner?->id === $viewer->id && $target->confirmedOwnerNameAt($report->combatEvent->startedAt) !== null;
        if (!$ownsDefendedColony && !$this->repo->one(CombatParticipant::class, [
            'combatEvent' => $report->combatEvent, 'playerUniverse' => $viewer, 'role' => 'defender',
        ])) {
            return ['opponents' => [], 'hidden' => true];
        }

        $recordedOrigins = [];
        foreach ($report->snapshot['participants'] ?? [] as $entry) {
            if (($entry['role'] ?? null) === 'attacker' && isset($entry['report_origin_system_id'], $entry['fleet_id'])) {
                $recordedOrigins[(int) $entry['fleet_id']] = [
                    (int) $entry['report_origin_system_id'], (int) ($entry['report_origin_position'] ?? 0),
                ];
            }
        }
        $attackers = $this->repo->all(CombatParticipant::class, ['combatEvent' => $report->combatEvent, 'role' => 'attacker']);
        $commanders = [];
        $systemIds = [];
        foreach ($attackers as $attacker) {
            $fleet = $attacker->fleet;
            $pilot = $attacker->playerUniverse;
            if ($pilot->id === $viewer->id || $pilot->universe->id !== $viewer->universe->id
                || $fleet->playerUniverse->id !== $pilot->id
                || $fleet->homePlanet->solarSystem->galaxy->universe->id !== $viewer->universe->id) {
                continue;
            }
            // Une flotte du Hall peut changer de trajet et resservir ; ne pas
            // réutiliser sa navigation actuelle pour identifier un ancien départ.
            $ordinaryMission = in_array($fleet->mission, ['attack', 'conquer'], true);
            [$system, $position] = $recordedOrigins[$fleet->id] ?? (
                $ordinaryMission ? [$fleet->homePlanet->solarSystem->id, $fleet->homePlanet->position] : [0, 0]
            );
            $commanders[$pilot->id] ??= ['pilot' => $pilot, 'origins' => []];
            if ($system > 0) {
                $commanders[$pilot->id]['origins'][$system][$position] = true;
                $systemIds[$system] = true;
            }
        }

        $discovered = $systemIds !== [] ? $this->discoveries->discovered($viewer, array_keys($systemIds)) : [];
        $visibleSystems = [];
        if ($discovered !== []) {
            foreach ($this->repo->all(SolarSystem::class, ['id' => array_keys($discovered)]) as $system) {
                if ($system->galaxy->universe->id === $viewer->universe->id) {
                    $visibleSystems[$system->id] = $system;
                }
            }
        }
        $opponents = [];
        foreach ($commanders as $commander) {
            $origins = array_intersect_key($commander['origins'], $visibleSystems);
            if ($origins === []) {
                continue;
            }
            $coordinates = [];
            foreach ($origins as $id => $positions) {
                $system = $visibleSystems[$id];
                foreach (array_keys($positions) as $position) {
                    // Zéro désigne le Hall et non une planète ; une position absente reste inconnue.
                    if ($position > 0) {
                        $coordinates[] = $system->galaxy->coordinateCode().':'.$system->number().':'.$position;
                    }
                }
            }
            $opponents[] = ['name' => $commander['pilot']->getDisplayName(), 'coordinates' => $coordinates];
        }

        return ['opponents' => $opponents, 'hidden' => $opponents === [] || count($opponents) < count($commanders)];
    }
}
