<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{Fleet, GameEvent, Planet, PlayerUniverse, ReportNotice, SolarSystem, VoraclysReport};
use App\Manager\GameManager;
use App\Repository\GameRepository;

final readonly class VoraclysBattleReports
{
    public function __construct(private GameRepository $game, private GameManager $manager) {}

    /** @param list<Fleet> $fleets Flottes effectivement arrivées à ce round, sous le verrou de l’apparition. */
    public function record(GameEvent $event, Planet $planet, array $fleets, array $result, float $before, \DateTimeImmutable $at, bool $breathOnly = false): void
    {
        if (!$result['present'] && !$result['losses']) {
            return;
        }
        $state = &$event->parameters['voraclys'];
        if (!isset($state['battle_report'])) {
            $location = $planet->name.' ['.$planet->coordinates().']';
            if (in_array($state['phase'], ['assault', 'pursuit'], true)) {
                $systemId = $state['phase'] === 'pursuit' ? $state['target_system'] : ($state['contact_system'] ?? $state['system']);
                $system = $this->game->find(SolarSystem::class, $systemId);
                $location = $system && $system->galaxy->universe->id === $event->universe->id
                    ? $system->galaxy->coordinateCode().':'.$system->number() : 'Système de combat';
            }
            $state['battle_report'] = ['key' => $state['token'].($breathOnly ? '-souffle' : ''), 'phase' => $state['phase'],
                'location' => $location, 'readers' => [], 'rounds' => []];
        }
        $report = &$state['battle_report'];
        foreach ($fleets as $fleet) {
            $report['readers'][$fleet->playerUniverse->id] = true;
        }
        if (!in_array($state['phase'], ['assault', 'pursuit'], true)) {
            $report['readers'][$planet->owner->id] = true;
        }
        $report['rounds'][] = ['round' => $state['round'], 'breath' => $breathOnly, 'retaliation' => $result['retaliation'], 'time' => $at->getTimestamp(),
            'before' => $before, 'after' => $state['health'], 'damage' => $result['damage'], 'losses' => $result['losses']];
    }

    /** Le rapport, son avis et la clôture du combat sont validés dans la même transaction que le jeton du worker. */
    public function close(GameEvent $event, \DateTimeImmutable $at, string $outcome): void
    {
        $state = &$event->parameters['voraclys'];
        $report = $state['battle_report'] ?? null;
        if ($report === null) {
            return;
        }
        foreach (array_keys($report['readers']) as $id) {
            $reader = $this->game->find(PlayerUniverse::class, $id);
            if (!$reader?->isPlayerControlled() || $reader->universe->id !== $event->universe->id) {
                continue;
            }
            $rounds = [];
            foreach ($report['rounds'] as $round) {
                $round['damage'] = $round['damage'][$id] ?? 0;
                $round['losses'] = $round['losses'][$id] ?? 0;
                $rounds[] = $round;
            }
            $entry = new VoraclysReport($reader, $event->id, $report['key'], $report['phase'], $outcome,
                $report['location'], $at->setTimezone(new \DateTimeZone('UTC')), $rounds);
            $this->manager->save($entry);
            $this->manager->save(new ReportNotice($reader, $entry));
        }
        unset($state['battle_report']);
    }
}
