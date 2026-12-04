<?php
declare(strict_types=1);

namespace App\Service\Combat;

use App\Entity\{CombatLog, CombatParticipant, PlayerUniverse};
use App\Repository\{FleetWatchRepository, GameRepository};

final readonly class CombatReportIdentities
{
    public function __construct(private GameRepository $repo, private FleetWatchRepository $discoveries) {}

    /** @return array{names: list<string>, hidden: bool} */
    public function visible(CombatLog $report, PlayerUniverse $viewer, bool $defends): array
    {
        $target = $report->combatEvent->planet;
        if ($target->solarSystem->galaxy->universe->id !== $viewer->universe->id) {
            return ['names' => [], 'hidden' => true];
        }

        if (!$defends) {
            if (!$this->discoveries->discovered($viewer, [$target->solarSystem->id])) {
                return ['names' => [], 'hidden' => true];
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

            return ['names' => $known ? [$owner->getDisplayName()] : [], 'hidden' => !$known];
        }

        $loot = $report->snapshot['loot'] ?? [];
        $ownsDefendedColony = array_key_exists('source_player_universe_id', $loot)
            ? $loot['source_player_universe_id'] === $viewer->id
            : $target->owner?->id === $viewer->id && $target->confirmedOwnerNameAt($report->combatEvent->startedAt) !== null;
        if (!$ownsDefendedColony && !$this->repo->one(CombatParticipant::class, [
            'combatEvent' => $report->combatEvent, 'playerUniverse' => $viewer, 'role' => 'defender',
        ])) {
            return ['names' => [], 'hidden' => true];
        }

        $recordedOrigins = [];
        foreach ($report->snapshot['participants'] ?? [] as $entry) {
            if (($entry['role'] ?? null) === 'attacker' && isset($entry['report_origin_system_id'], $entry['fleet_id'])) {
                $recordedOrigins[(int) $entry['fleet_id']] = (int) $entry['report_origin_system_id'];
            }
        }
        $attackers = $this->repo->all(CombatParticipant::class, ['combatEvent' => $report->combatEvent, 'role' => 'attacker']);
        $systems = [];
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
            $system = $recordedOrigins[$fleet->id] ?? (
                in_array($fleet->mission, ['attack', 'conquer'], true) ? $fleet->homePlanet->solarSystem->id : null
            );
            if ($system > 0) {
                $systems[$pilot->id][$system] = $pilot;
            } else {
                $systems[$pilot->id] ??= [];
            }
        }
        if ($systems === []) {
            return ['names' => [], 'hidden' => true];
        }

        $systemIds = [];
        foreach ($systems as $origins) {
            $systemIds += $origins;
        }
        $discovered = $systemIds !== [] ? $this->discoveries->discovered($viewer, array_keys($systemIds)) : [];
        $names = [];
        foreach ($systems as $origins) {
            $visible = array_intersect_key($origins, $discovered);
            if ($visible !== []) {
                $names[] = reset($visible)->getDisplayName();
            }
        }

        return ['names' => $names, 'hidden' => count($names) < count($systems)];
    }
}
