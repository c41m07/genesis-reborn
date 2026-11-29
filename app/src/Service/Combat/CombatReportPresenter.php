<?php
namespace App\Service\Combat;

/** Présente les données enregistrées, sans rejouer ni modifier le combat. */
final class CombatReportPresenter
{
    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     rows_by_side: array{own: list<array<string, mixed>>, enemy: list<array<string, mixed>>},
     *     totals: array<string, array{initial: int, lost: int, remaining: int}>,
     *     round_details: list<array<string, mixed>>,
     *     player_losses: array<string, array<string, mixed>>,
     *     formations: array<string, array<string, mixed>>,
     *     reconstruction: list<array<string, mixed>>,
     *     viewer_defends: bool,
     *     viewer_verdict: ?string
     * }
     */
    public function present(array $snapshot, array $rounds, int $membershipId): array
    {
        $viewerCamp = 'defenders';
        $viewerDefends=true;$participates=false;
        foreach ($snapshot['participants'] ?? [] as $participant) {
            if ((int) ($participant['player_universe_id'] ?? 0) === $membershipId) {
                $viewerCamp = $participant['camp'] ?? (($participant['role'] ?? '') === 'attacker' ? 'attackers' : 'defenders');
                $viewerDefends=($participant['role']??null)==='defender';$participates=true;
                break;
            }
        }
        $viewerVerdict=null;$occupationResult=$snapshot['occupation_result']??null;
        if($participates && is_array($occupationResult)) {
            $winner=$occupationResult['winner_camp']??null;
            $viewerVerdict=$winner!==null?($viewerCamp===$winner?'win':'loss'):
                (($occupationResult['holding_camp']??null)===$viewerCamp?'hold':(($occupationResult['outcome']??null)==='draw'?'draw':'loss'));
        }
        $groups = [];
        $units = [];
        $attribution = [];
        foreach ($snapshot['participants'] ?? [] as $participant) {
            $npc = (bool) ($participant['pve_npc'] ?? false);
            $owner = $participant['report_owner'] ?? ($npc ? 'npc:'.$participant['planet_id'] : (string) $participant['fleet_id']);
            $role = $participant['role'];
            $camp = $participant['camp'] ?? ($role === 'attacker' ? 'attackers' : 'defenders');
            $label = $npc ? 'Flotte PNJ' : ((int) ($participant['player_universe_id'] ?? 0) === $membershipId ? 'Votre flotte' : ($camp === $viewerCamp ? 'Flotte alliée' : 'Flotte adverse'));
            foreach ($participant['units'] ?? [] as $unit) {
                $this->addGroup($groups, $units, $unit, $owner, $role, $camp === $viewerCamp ? 'own' : 'enemy', $label, (int) ($participant['arrival_round'] ?? 1), $snapshot);
                $attribution[] = [$unit, $owner, $camp === $viewerCamp ? ($label === 'Votre flotte' ? 'personal' : null) : 'opponent', false];
            }
        }
        foreach ($snapshot['defenses'] ?? [] as $defense) {
            $this->addGroup($groups, $units, $defense, 'planet:'.$defense['id'], 'static_defense', $viewerCamp === 'defenders' ? 'own' : 'enemy', 'Défense planétaire', 1, $snapshot);
            $defenseCamp = $defense['camp'] ?? 'defenders';
            $summarySide = $defenseCamp !== $viewerCamp ? 'opponent' : ((int) ($snapshot['defense_owner'] ?? 0) === $membershipId ? 'personal' : null);
            $attribution[] = [$defense, 'planet:'.$defense['id'], $summarySide, true];
        }

        $details = [];
        $destroyed = [];
        $deadUnits = [];
        $tallies = [];
        foreach ($rounds as $round) {
            $number = (int) $round['number'];
            $rows = [];
            foreach ($groups as $key => $group) {
                if ($group['round'] > $number) continue;
                $alive = $group['initial'] - ($destroyed[$key] ?? 0);
                if ($alive <= 0) continue;
                $rows[$key] = $group + ['start' => $alive, 'round_lost' => 0, 'shots' => 0, 'hits' => 0];
            }
            // Le grand combat conserve les mêmes compteurs de rapport sans enregistrer un objet par tir.
            foreach ($round['groups'] ?? [] as $key => $stats) {
                if (!isset($rows[$key])) {
                    continue;
                }
                $rows[$key]['shots'] = (int) $stats['shots'];
                $rows[$key]['hits'] = (int) $stats['hits'];
                $rows[$key]['round_lost'] = (int) $stats['lost'];
                $destroyed[$key] = ($destroyed[$key] ?? 0) + $rows[$key]['round_lost'];
            }
            foreach ($round['shots'] ?? [] as $shot) {
                $source = $this->groupForShotUnit($units, (string) ($shot['attacker'] ?? ''));
                if ($source !== null && isset($rows[$source])) {
                    ++$rows[$source]['shots'];
                    $rows[$source]['hits'] += !empty($shot['hit']) ? 1 : 0;
                }
                $target = (string) ($shot['target'] ?? '');
                $targetGroup = $this->groupForShotUnit($units, $target);
                if (!empty($shot['destroyed']) && $targetGroup !== null && !isset($deadUnits[$target])) {
                    $deadUnits[$target] = true;
                    $destroyed[$targetGroup] = ($destroyed[$targetGroup] ?? 0) + 1;
                    if (isset($rows[$targetGroup])) ++$rows[$targetGroup]['round_lost'];
                }
            }
            $sides = ['own' => [], 'enemy' => []];
            foreach ($rows as $groupKey => $row) {
                $tallies[$groupKey]['shots'] = ($tallies[$groupKey]['shots'] ?? 0) + $row['shots'];
                $tallies[$groupKey]['hits'] = ($tallies[$groupKey]['hits'] ?? 0) + $row['hits'];
                $row['end'] = max(0, $row['start'] - $row['round_lost']);
                $row['misses'] = $row['shots'] - $row['hits'];
                $row['accuracy'] = $row['shots'] > 0 ? round(100 * $row['hits'] / $row['shots']) : null;
                $sides[$row['side']][] = $row;
            }
            $details[] = [
                'number' => $number,
                'shots_count' => array_sum(array_column($rows, 'shots')),
                'lost_count' => array_sum(array_column($rows, 'round_lost')),
                'formations' => $this->formations($sides['own'], $sides['enemy'], true),
            ] + $sides;
        }

        $reconstruction = [];
        foreach ($groups as $group) {
            if ($group['role'] !== 'static_defense') continue;
            $key = $group['slug'].':'.$group['tier'];
            if (!isset($reconstruction[$key])) {
                $reconstruction[$key] = ['unit' => $group['unit'], 'tier' => $group['tier'], 'side' => $group['side'], 'lost' => 0, 'rebuilt' => (int) ($snapshot['defense_rebuilt'][$key] ?? 0)];
            }
            $reconstruction[$key]['lost'] += $group['lost'];
        }
        foreach ($reconstruction as &$row) {
            $row['permanent'] = max(0, $row['lost'] - $row['rebuilt']);
        }
        unset($row);

        $rowsBySide = ['own' => [], 'enemy' => []];
        $totals = [
            'own' => ['initial' => 0, 'lost' => 0, 'remaining' => 0],
            'enemy' => ['initial' => 0, 'lost' => 0, 'remaining' => 0],
        ];
        // Le bilan compte les unités avant reconstruction, selon les camps déjà déterminés.
        // Il inclut les renforts enregistrés, même s’ils arrivent après le premier round.
        foreach ($groups as $groupKey => $group) {
            $group += $tallies[$groupKey] ?? [];
            $group['remaining'] = max(0, $group['initial'] - $group['lost']);
            $rowsBySide[$group['side']][] = $group;
            foreach (['initial', 'lost', 'remaining'] as $field) {
                $totals[$group['side']][$field] += $group[$field];
            }
        }

        return [
            'rows' => array_values($groups),
            'rows_by_side' => $rowsBySide,
            'totals' => $totals,
            'round_details' => $details,
            'reconstruction' => array_values($reconstruction),
            'player_losses' => $this->playerLosses($attribution, $snapshot),
            'formations' => $this->formations($rowsBySide['own'], $rowsBySide['enemy'], false),
            'combat_stats_recorded' => $rounds !== [],
            'viewer_defends' => $viewerDefends,
            'viewer_verdict' => $viewerVerdict,
        ];
    }

    /** Les pertes personnelles excluent les renforts alliés et les défenses reconstruites. */
    private function playerLosses(array $attribution, array $snapshot): array
    {
        $baseline = ['ships' => 0, 'permanent_defenses' => 0, 'replacement' => []];
        $summary = ['personal' => $baseline, 'opponent' => $baseline];
        $rebuilt = $snapshot['defense_rebuilt'] ?? [];
        foreach ($attribution as [$unit, $owner, $side, $static]) {
            if ($side === null) {
                continue;
            }
            $tier = $unit['tier'] ?? 'basic';
            $slug = $unit['slug'];
            $lost = max(0, (int) ($snapshot['losses'][$owner.':'.$slug.($tier === 'basic' ? '' : ':'.$tier)] ?? 0));
            if ($static) {
                // Un total reconstruit appartient au couple défense/rang et ne doit être soustrait qu’une fois.
                $key = $slug.':'.$tier;
                $restored = min($lost, (int) ($rebuilt[$key] ?? 0));
                $rebuilt[$key] = ($rebuilt[$key] ?? 0) - $restored;
                $lost -= $restored;
            }
            $summary[$side][$static ? 'permanent_defenses' : 'ships'] += $lost;
            if ($lost === 0 || $summary[$side]['replacement'] === null) {
                continue;
            }
            if (!is_array($unit['report_replacement_cost'] ?? null)) {
                $summary[$side]['replacement'] = null;
                continue;
            }
            foreach ($unit['report_replacement_cost'] as $resource => $cost) {
                if ($cost > 0) {
                    $summary[$side]['replacement'][$resource] = ($summary[$side]['replacement'][$resource] ?? 0) + $cost * $lost;
                }
            }
        }
        return $summary;
    }

    /** Garde les rangs côte à côte et calcule les totaux sans matérialiser chaque vaisseau. */
    private function formations(array $own, array $enemy, bool $round): array
    {
        $out = ['attackers' => [], 'defenders' => []];
        foreach (array_merge($own, $enemy) as $row) {
            $side = $row['role'] === 'attacker' ? 'attackers' : 'defenders';
            $key = ($row['role'] === 'static_defense' ? 'defense:' : 'ship:').$row['slug'];
            $tier = $row['tier'];
            $empty = ['initial' => 0, 'lost' => 0, 'remaining' => 0, 'shots' => 0, 'hits' => 0];
            $out[$side][$key] ??= ['name' => $row['unit'], 'tiers' => [], 'total' => $empty];
            $formation = &$out[$side][$key];
            $formation['tiers'][$tier] ??= $empty;
            $counts = $round
                ? ['initial' => $row['start'], 'lost' => $row['round_lost'], 'remaining' => $row['end'], 'shots' => $row['shots'], 'hits' => $row['hits']]
                : array_intersect_key($row, $empty);
            foreach ($counts as $field => $amount) {
                $formation['tiers'][$tier][$field] += $amount;
                $formation['total'][$field] += $amount;
            }
            unset($formation);
        }
        return $out;
    }

    private function addGroup(array &$groups, array &$units, array $unit, string $owner, string $role, string $side, string $label, int $round, array $snapshot): void
    {
        $tier = (string) ($unit['tier'] ?? 'basic');
        $suffix = $tier === 'basic' ? '' : ':'.$tier;
        $slug = (string) $unit['slug'];
        $key = $owner.':'.$slug.$suffix;
        $groups[$key] = ['unit' => (string) ($unit['label'] ?? $slug), 'slug' => $slug, 'tier' => $tier, 'label' => $label, 'role' => $role, 'side' => $side, 'round' => $round, 'initial' => (int) $unit['quantity'], 'lost' => (int) ($snapshot['losses'][$key] ?? 0)];
        // L'identifiant historique se termine par le rang de l'unité dans son groupe.
        // On indexe le préfixe une seule fois, y compris pour un rapport qui compte des millions d'unités.
        $units[$owner.':'.$role.':'.$slug.$suffix] = ['key' => $key, 'quantity' => (int) $unit['quantity']];
    }

    private function groupForShotUnit(array $units, string $id): ?string
    {
        $separator = strrpos($id, ':');
        if ($separator === false) {
            return null;
        }
        $group = $units[substr($id, 0, $separator)] ?? null;
        $index = substr($id, $separator + 1);
        if ($group === null || !ctype_digit($index) || $index !== (string) (int) $index
            || (int) $index < 1 || (int) $index > $group['quantity']) {
            return null;
        }

        return $group['key'];
    }
}
