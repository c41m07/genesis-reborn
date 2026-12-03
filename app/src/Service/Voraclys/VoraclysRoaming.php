<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

use App\Entity\{GameEvent, Planet, PlayerUniverse, SolarSystem};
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
        // Après un siège le Léviathan part tout de suite, au lieu de stationner une heure de plus.
        $anchor = $event->startsAt->getTimestamp() - (!empty($state['depart_immediately']) ? self::STAY_SECONDS : 0);
        $age = $at->getTimestamp() - $anchor;
        $step = intdiv($age, $cycle);
        $departure = $anchor + $step * $cycle + self::STAY_SECONDS;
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

    /** Un seul signal par apparition, même si plusieurs colonies occupent le même système. */
    public function visitsFor(PlayerUniverse $member, \DateTimeImmutable $now, ?array $events = null, ?array $colonies = null): array
    {
        if (!$member->isPlayerControlled() || !$member->universe->isAccessible($now) || $member->player->lockedAt !== null) {
            return [];
        }
        if ($events === null) {
            $events = [];
            foreach ($this->game->activeVoraclys($member, $now) as $event) {
                $events[] = ['id' => $event->id, 'endsAt' => $event->endsAt, 'voraclys' => $this->at($event, $now)];
            }
        }
        $visits = [];
        foreach ($events as $event) {
            $signal = $event['voraclys'] ?? null;
            if (!$signal || !in_array($signal['phase'], ['resting', 'migrating', 'pursuit'], true)) {
                continue;
            }
            // Le dernier trajet d’une observation peut être interrompu par la fin du créneau.
            if ($signal['phase'] === 'migrating' && $signal['due'] >= $event['endsAt']->getTimestamp()) {
                continue;
            }
            $colonies ??= $this->game->planets($member->universe, $member);
            foreach ($colonies as $colony) {
                $system = $colony->solarSystem;
                if ($colony->owner?->id !== $member->id || $system->galaxy->universe->id !== $member->universe->id
                    || $system->id !== $signal['system']) {
                    continue;
                }
                $stationary = $signal['phase'] === 'resting';
                $deadline = $stationary ? ($signal['next_move'] ?? $event['endsAt']->getTimestamp()) : $signal['due'];
                if ($deadline <= $now->getTimestamp()) {
                    break;
                }
                $visits[] = ['event' => $event['id'], 'system' => $system->id, 'galaxy' => $system->galaxy->id,
                    'coordinate' => $system->galaxy->coordinateCode().':'.$system->number(), 'stationary' => $stationary,
                    'deadline' => $deadline];
                break;
            }
        }
        return $visits;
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
        // Une ponte révèle uniquement le numéro d’orbite de la colonie encore concernée.
        if ($position['phase'] === 'cocoon' && isset($state['target'])) {
            $planet = $this->game->find(Planet::class, $state['target']);
            if ($planet && VoraclysSorties::isTarget($event, $planet)) {
                $position['cocoon_orbit'] = $planet->position;
            }
        }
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
