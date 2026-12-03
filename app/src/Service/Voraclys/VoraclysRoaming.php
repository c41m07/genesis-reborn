<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{GameEvent, SolarSystem};
use App\Repository\GameRepository;

/** Carte et contacts utilisent le même cycle UTC, y compris si un worker traite une arrivée en retard. */
final readonly class VoraclysRoaming
{
    public const STAY_SECONDS = 3600;
    public const TRAVEL_SECONDS = 600;

    public function __construct(private GameRepository $game) {}

    public function at(GameEvent $event, \DateTimeImmutable $at): array
    {
        $state = $event->parameters['voraclys'];
        $position = VoraclysSorties::publicCoordinates($state) + [
            'phase' => $state['phase'] ?? 'resting', 'next_move' => null,
            'source_system' => $state['contact_system'] ?? $state['system'],
            'started_at' => $state['started_at'] ?? null, 'due' => ($state['phase'] ?? '') === 'pursuit' ? ($state['impact_at'] ?? $state['due'] ?? null) : ($state['due'] ?? null),
        ];
        if ($position['phase'] !== 'resting' || !$event->universe || $at < $event->startsAt) {
            return $position;
        }

        $ids = $this->game->systemIdsForRoaming($event->universe, $state['galaxy']);
        $start = array_search($state['system'], $ids, true);
        if ($start === false || count($ids) < 2) {
            return $position;
        }

        $cycle = self::STAY_SECONDS + self::TRAVEL_SECONDS;
        $age = $at->getTimestamp() - $event->startsAt->getTimestamp();
        $step = intdiv($age, $cycle);
        $departure = $event->startsAt->getTimestamp() + $step * $cycle + self::STAY_SECONDS;
        $position['system'] = $position['source_system'] = $ids[($start + $step) % count($ids)];
        if ($at->getTimestamp() < $departure) {
            $position['next_move'] = $departure < $event->endsAt->getTimestamp() ? $departure : null;
        } else {
            $position['phase'] = 'migrating';
            $position['system'] = $ids[($start + $step + 1) % count($ids)];
            $position['started_at'] = $departure;
            $position['due'] = $departure + self::TRAVEL_SECONDS;
        }
        return $position;
    }

    /** Projection publique commune à la carte, à sa surveillance et aux événements. */
    public function signal(GameEvent $event, \DateTimeImmutable $at): array
    {
        $state = $event->parameters['voraclys'];
        $position = $this->at($event, $at);
        $coordinate = function (int $id) use ($event): ?string {
            $system = $this->game->find(SolarSystem::class, $id);
            if (!$system instanceof SolarSystem || $system->galaxy->universe->id !== $event->universe?->id) {
                return null;
            }
            return $system->galaxy->coordinateCode().':'.$system->number();
        };
        return $position + [
            'event' => $event->id, 'hunt' => !empty($state['rules']), 'source_galaxy' => $state['galaxy'],
            'from' => $coordinate($position['source_system']), 'to' => $coordinate($position['system']),
            'bite' => $state['bite'] ?? 0,
            'interception' => $position['phase'] === 'pursuit' && !empty($state['rules']['interception'])
                && ($state['impact_at'] ?? 0) > $at->getTimestamp(),
            'health' => VoraclysHealth::percentageAt($state['health'], isset($state['resting_since']) ? new \DateTimeImmutable('@'.$state['resting_since']) : null, $at),
        ];
    }
}
