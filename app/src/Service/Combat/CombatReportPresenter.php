<?php
namespace App\Service\Combat;

use App\Entity\CombatLog;

/** Présente les données enregistrées, sans rejouer ni modifier le combat. */
final class CombatReportPresenter
{
    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     rows_by_side: array{own: list<array<string, mixed>>, enemy: list<array<string, mixed>>},
     *     replacement_values: array<string, array<string, int|float>|null>,
     *     totals: array<string, array{initial: int, lost: int, remaining: int}>,
     *     round_details: list<array<string, mixed>>,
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
        $prices = [];
        foreach ($snapshot['participants'] ?? [] as $participant) {
            $npc = (bool) ($participant['pve_npc'] ?? false);
            $owner = $participant['report_owner'] ?? ($npc ? 'npc:'.$participant['planet_id'] : (string) $participant['fleet_id']);
            $role = $participant['role'];
            $camp = $participant['camp'] ?? ($role === 'attacker' ? 'attackers' : 'defenders');
            $label = $npc ? 'Flotte PNJ' : ((int) ($participant['player_universe_id'] ?? 0) === $membershipId ? 'Votre flotte' : ($camp === $viewerCamp ? 'Flotte alliée' : 'Flotte adverse'));
            foreach ($participant['units'] ?? [] as $unit) {
                $this->addGroup($groups, $units, $prices, $unit, $owner, $role, $camp === $viewerCamp ? 'own' : 'enemy', $label, (int) ($participant['arrival_round'] ?? 1), $snapshot);
            }
        }
        foreach ($snapshot['defenses'] ?? [] as $defense) {
            $this->addGroup($groups, $units, $prices, $defense, 'planet:'.$defense['id'], 'static_defense', $viewerCamp === 'defenders' ? 'own' : 'enemy', 'Défense planétaire', 1, $snapshot);
        }

        $details = [];
        $destroyed = [];
        $deadUnits = [];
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
            foreach ($rows as $row) {
                $row['end'] = max(0, $row['start'] - $row['round_lost']);
                $row['misses'] = $row['shots'] - $row['hits'];
                $row['accuracy'] = $row['shots'] > 0 ? round(100 * $row['hits'] / $row['shots']) : null;
                $sides[$row['side']][] = $row;
            }
            $details[] = [
                'number' => $number,
                'shots_count' => array_sum(array_column($rows, 'shots')),
                'lost_count' => array_sum(array_column($rows, 'round_lost')),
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
        $replacementValues = ['own' => [], 'enemy' => []];
        $remainingRebuilds = $snapshot['defense_rebuilt'] ?? [];
        foreach ($groups as $key => $group) {
            $side = $group['side'];
            $lost = $group['lost'];
            if ($group['role'] === 'static_defense') {
                $family = $group['slug'].':'.$group['tier'];
                $rebuilt = min($lost, $remainingRebuilds[$family] ?? 0);
                $remainingRebuilds[$family] = ($remainingRebuilds[$family] ?? 0) - $rebuilt;
                $lost -= $rebuilt;
            }
            if ($lost > 0 && $replacementValues[$side] !== null) {
                if ($prices[$key] === null) {
                    // Un ancien relevé sans prix ne permet pas de reconstituer le panier de ce camp.
                    $replacementValues[$side] = null;
                } else {
                    foreach ($prices[$key] as $resource => $price) {
                        $replacementValues[$side][$resource] = ($replacementValues[$side][$resource] ?? 0) + $lost * $price;
                    }
                }
            }
            $group['remaining'] = max(0, $group['initial'] - $group['lost']);
            $rowsBySide[$group['side']][] = $group;
            foreach (['initial', 'lost', 'remaining'] as $field) {
                $totals[$group['side']][$field] += $group[$field];
            }
        }

        return [
            'rows' => array_values($groups),
            'rows_by_side' => $rowsBySide,
            'replacement_values' => $replacementValues,
            'totals' => $totals,
            'round_details' => $details,
            'reconstruction' => array_values($reconstruction),
            'viewer_defends' => $viewerDefends,
            'viewer_verdict' => $viewerVerdict,
        ];
    }

    /** Le pillage est une perte de la colonie, pas du camp de défense ni du propriétaire actuel. */
    public function pillagedResources(CombatLog $report, int $membershipId): ?array
    {
        $loot = $report->snapshot['loot'] ?? [];
        if (!is_array($loot['total'] ?? null)) {
            return null;
        }
        if (array_key_exists('source_player_universe_id', $loot)) {
            return $loot['source_player_universe_id'] === $membershipId ? $loot['total'] : null;
        }

        // Les rapports historiques n’ont pas de propriétaire figé. Réutiliser la preuve de possession
        // continue depuis le début du combat ; ne pas déduire le propriétaire d’un renfort allié.
        $planet = $report->combatEvent->planet;
        if ($planet->owner?->id !== $membershipId || $planet->confirmedOwnerNameAt($report->combatEvent->startedAt) === null) {
            return null;
        }

        return $loot['total'];
    }

    /** @return list<array{label: string, amount: int}> */
    public function resourceRows(array $amounts, array $labels): array
    {
        $rows = [];
        foreach ($amounts as $slug => $amount) {
            if ($amount > 0) {
                $rows[] = ['label' => $labels[$slug] ?? 'Ressource archivée', 'amount' => (int) $amount];
            }
        }

        return $rows;
    }

    private function addGroup(array &$groups, array &$units, array &$prices, array $unit, string $owner, string $role, string $side, string $label, int $round, array $snapshot): void
    {
        $tier = (string) ($unit['tier'] ?? 'basic');
        $suffix = $tier === 'basic' ? '' : ':'.$tier;
        $slug = (string) $unit['slug'];
        $key = $owner.':'.$slug.$suffix;
        $prices[$key] = $unit['replacement_cost'] ?? null;
        $groups[$key] = ['unit' => (string) ($unit['label'] ?? 'Unité archivée'), 'slug' => $slug, 'tier' => $tier, 'label' => $label, 'role' => $role, 'side' => $side, 'round' => $round, 'initial' => (int) $unit['quantity'], 'lost' => (int) ($snapshot['losses'][$key] ?? 0)];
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
