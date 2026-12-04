<?php

namespace App\Service\Combat;

use App\Service\Catalog\GameCatalog;

/** Prépare le bilan d’affichage sans modifier les résultats du moteur de combat. */
final class CombatSimulationView
{
    public function __construct(private readonly GameCatalog $catalog)
    {
    }

    /**
     * @param array{trials: list<array<string, mixed>>} $batch Résultats bruts du moteur, conservés dans le retour.
     * @param array<string, array<string, mixed>> $forces Effectifs par camp, catégorie, unité et rang.
     * @param array<string, array<string, array<string, mixed>>> $choices Définitions autorisées dans l’univers.
     * @return array<string, mixed> Lot enrichi de bilans par camp avec effectifs engagés, perdus et survivants.
     */
    public function prepare(array $batch, array $forces, array $choices): array
    {
        return $this->prepareRows($batch, $this->initialRows($forces, $choices));
    }

    /** Fige les libellés de ce résultat si le catalogue change pendant un calcul en file. */
    public function initialRows(array $forces, array $choices): array
    {
        $initialRows = [];
        foreach (['attacker', 'defender'] as $camp) {
            foreach (['ships', 'defenses'] as $category) {
                if ($camp === 'attacker' && $category === 'defenses') {
                    continue;
                }
                foreach ($forces[$camp][$category] ?? [] as $slug => $tiers) {
                    foreach ($tiers as $tier => $amount) {
                        $quantity = (int) $amount;
                        if ($quantity < 1) {
                            continue;
                        }
                        // Une famille peut avoir quitté le catalogue depuis le relevé pirate.
                        $definition = isset($choices[$category][$slug])
                            ? $this->catalog->withTier($choices[$category][$slug], $tier)
                            : ['label' => $slug];
                        $initialRows[] = [
                            'camp' => $camp,
                            'slug' => $slug,
                            'tier' => $tier,
                            'label' => $definition['label'],
                            'family' => $choices[$category][$slug]['label'] ?? $slug,
                            'initial' => $quantity,
                            'arrival' => $category === 'defenses' ? 1 : (int) ($forces[$camp]['arrival'] ?? 1),
                        ];
                    }
                }
            }
        }

        return $initialRows;
    }

    public function prepareRows(array $batch, array $initialRows): array
    {
        foreach ($batch['trials'] as &$trial) {
            $survivors = [];
            // Le moteur compact regroupe les survivants par type ; le format historique en compte un par entrée.
            foreach ($trial['survivors'] as $unit) {
                $key = $unit['camp'].':'.$unit['slug'].':'.$unit['tier'];
                $survivors[$key] = ($survivors[$key] ?? 0) + ($unit['quantity'] ?? 1);
            }
            $report = [];
            foreach (['attacker', 'defender'] as $camp) {
                $report[$camp] = ['families' => [], 'initial' => 0, 'lost' => 0, 'remaining' => 0];
            }
            foreach ($initialRows as $row) {
                $remaining = $survivors[$row['camp'].':'.$row['slug'].':'.$row['tier']] ?? 0;
                if ($remaining > $row['initial']) {
                    throw new \LogicException('Le bilan des survivants dépasse les forces simulées.');
                }
                $row['remaining'] = $remaining;
                $row['lost'] = $row['initial'] - $remaining;
                $camp = $row['camp'];
                $slug = $row['slug'];
                // Les anciens instantanés asynchrones ne contiennent que le nom de chaque rang.
                $report[$camp]['families'][$slug] ??= ['label' => $row['family'] ?? null, 'tiers' => []];
                $report[$camp]['families'][$slug]['tiers'][$row['tier']] = $row;
                foreach (['initial', 'lost', 'remaining'] as $field) {
                    $report[$camp][$field] += $row[$field];
                }
            }
            $trial['round_reports'] = $this->roundReports($trial['rounds'] ?? [], $report);
            $trial['report'] = $report;
        }
        unset($trial);

        return $batch;
    }

    /** Le seul détail disponible pour les anciennes tâches est le bilan global du round. */
    private function roundReports(array $rounds, array &$report): array
    {
        $allRoundsDetailed = count(array_column($rounds, 'groups')) === count($rounds);
        $lost = [];
        $details = [];
        foreach ($rounds as $round) {
            $camps = null;
            if ($allRoundsDetailed) {
                $camps = [];
                foreach ($report as $camp => &$campReport) {
                    $camps[$camp] = ['families' => []];
                    foreach ($campReport['families'] as $slug => &$family) {
                        $family['statistics'] ??= ['shots' => 0, 'hits' => 0];
                        foreach ($family['tiers'] as $tier => $row) {
                            $key = $camp.':'.$slug.':'.$tier;
                            $start = $row['initial'] - ($lost[$key] ?? 0);
                            if ($row['arrival'] > $round['number'] || $start <= 0) {
                                continue;
                            }
                            $statistics = $round['groups'][$key] ?? ['shots' => 0, 'hits' => 0, 'lost' => 0];
                            $roundRow = array_replace($row, [
                                'initial' => $start,
                                'lost' => $statistics['lost'],
                                'remaining' => $start - $statistics['lost'],
                            ]);
                            $lost[$key] = ($lost[$key] ?? 0) + $statistics['lost'];
                            $camps[$camp]['families'][$slug] ??= ['label' => $family['label'], 'tiers' => [], 'statistics' => ['shots' => 0, 'hits' => 0]];
                            $camps[$camp]['families'][$slug]['tiers'][$tier] = $roundRow;
                            foreach (['shots', 'hits'] as $stat) {
                                $family['statistics'][$stat] += $statistics[$stat];
                                $camps[$camp]['families'][$slug]['statistics'][$stat] += $statistics[$stat];
                            }
                        }
                    }
                    unset($family);
                }
                unset($campReport);
            }
            $details[] = ['number' => $round['number'], 'shots' => $round['shots'], 'hits' => $round['hits'], 'destroyed' => $round['destroyed'], 'camps' => $camps];
        }
        return $details;
    }
}
