<?php
namespace App\Service\Event;

use App\Entity\PlayerUniverse;
use App\Repository\{GameRepository, NorthpolBoardRepository};
use App\Service\Voraclys\VoraclysHealth;
use Psr\Clock\ClockInterface;

final class EventPanelService
{
    public function __construct(private GameEventService $events,private ChallengeQueryService $challenges,private GameRepository $repo,private ClockInterface $clock, private NorthpolBoardRepository $northpol) {}

    public function forPlayer(PlayerUniverse $membership): array
    {
        $wave = $this->northpol->nextOpenWave($membership);
        $items = $wave === null ? [] : [['northpol' => $wave]];
        foreach ($this->events->visibleFor($membership) as $event) {
            if (!empty($event->parameters['challenge_id'])) continue;
            $signal = null;
            if ($event->type === 'special' && $event->universe?->id === $membership->universe->id
                && $event->startsAt <= $this->clock->now() && isset($event->parameters['guided_key'], $event->parameters['voraclys'])) {
                $state = $event->parameters['voraclys'];
                $signal = \App\Service\Voraclys\VoraclysSorties::publicCoordinates($state) + [
                    'event' => $event->id, 'phase' => $state['phase'] ?? 'resting', 'hunt' => !empty($state['rules']),
                    'source_system' => $state['system'], 'source_galaxy' => $state['galaxy'],
                    'started_at' => $state['started_at'] ?? null, 'due' => $state['due'] ?? null,
                    'bite' => $state['bite'] ?? 0,
                    'health' => VoraclysHealth::percentageAt(
                        $state['health'], isset($state['resting_since']) ? new \DateTimeImmutable('@'.$state['resting_since']) : null,
                        $this->clock->now()
                    ),
                ];
            }
            $items[]=['voraclys' => $signal, 'name'=>$event->name,'description'=>mb_substr($event->description,0,220),'startsAt'=>$event->startsAt,'endsAt'=>$event->endsAt,
                'pending'=>false,'challenge'=>null,'bonus'=>$event->type==='production_bonus'?($event->parameters['percentage'] ?? null):null];
        }
        // Le panneau garde toutes ses occurrences en cours ou programmées, avec les mêmes critères que la liste.
        $events = $this->repo->playerChallengeEvents($membership, ['scheduled', 'active'], null, false);
        $standings = $this->repo->panelChallengeStandings($membership, $events);
        foreach ($events as $event) {
            $standing = $standings[$event->id] ?? ['score' => 0.0, 'rank' => null];
            $view = $this->challenges->panelView($event, $standing['score'], $standing['rank']);
            $items[]=['name'=>$view['name'],'description'=>$view['objective']['label'],'startsAt'=>$event->startedAt ?? $event->scheduledAt,'endsAt'=>$view['expected_end'],
                'pending'=>$event->status==='scheduled' && $event->scheduledAt<=$this->clock->now(),'challenge'=>$view,'bonus'=>null];
        }
        return $items;
    }
}
