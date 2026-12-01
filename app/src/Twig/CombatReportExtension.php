<?php
declare(strict_types=1);

namespace App\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class CombatReportExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [new TwigFunction('combat_family_board', $this->board(...))];
    }

    public function board(array $sides, array $rounds): array
    {
        $board = [];
        foreach ($sides as $side => $units) {
            $families = [];
            $ships = ['count' => 0, 'lost' => 0];
            foreach ($units as $unit) {
                $rank = &$families[$unit['slug']]['ranks'][$unit['tier']];
                $this->add($rank, $unit['initial'], $unit['lost'], 0, 0);
                unset($rank);
                $families[$unit['slug']]['label'] ??= $unit['unit'];
                if ($unit['role'] !== 'static_defense') {
                    $ships['count'] += $unit['initial'];
                    $ships['lost'] += $unit['lost'];
                }
            }
            $roundBoards = [];
            foreach ($rounds as $round) {
                $roundUnits = [];
                foreach ($round[$side] as $unit) {
                    $slug = $unit['slug'];
                    $tier = $unit['tier'];
                    $roundUnits[$slug]['label'] = $families[$slug]['label'];
                    $this->add($roundUnits[$slug]['ranks'][$tier], $unit['start'], $unit['round_lost'], $unit['shots'], $unit['hits']);
                    $this->add($families[$slug]['ranks'][$tier], 0, 0, $unit['shots'], $unit['hits']);
                }
                $roundBoards[$round['number']] = $this->summarise($roundUnits);
            }
            $board[$side] = ['ships' => $ships, 'units' => $this->summarise($families), 'rounds' => $roundBoards];
        }
        return $board;
    }

    private function add(?array &$stats, int $count, int $lost, int $shots, int $hits): void
    {
        $stats ??= ['count' => 0, 'lost' => 0, 'shots' => 0, 'hits' => 0];
        $stats['count'] += $count;
        $stats['lost'] += $lost;
        $stats['shots'] += $shots;
        $stats['hits'] += $hits;
    }

    private function summarise(array $families): array
    {
        foreach ($families as &$family) {
            foreach ($family['ranks'] as $stats) {
                $this->add($family['all'], ...array_values($stats));
            }
        }
        return array_values($families);
    }
}
