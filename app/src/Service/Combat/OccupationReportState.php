<?php
namespace App\Service\Combat;

use App\Entity\{CombatLog,OccupationEvent,PlayerUniverse};
use App\Repository\GameRepository;

/** Complète l'affichage depuis le journal, sans modifier l'instantané du combat. */
final class OccupationReportState
{
    public function __construct(private GameRepository $repo, private OccupationService $occupations) {}

    public function forReport(CombatLog $report, ?PlayerUniverse $viewer = null): ?array
    {
        $capture=$report->snapshot['capture']??null;
        if(!is_array($capture)) return null;
        if(($capture['status']??null)!=='occupying' || !isset($capture['occupation_id'],$capture['captor_player_universe_id'],$capture['capture_at'])) return $capture;
        foreach($this->repo->all(OccupationEvent::class,['occupation'=>$capture['occupation_id']],['id'=>'DESC']) as $event) {
            $claim = $event->occupation;
            if ($viewer !== null && $claim->isActive() && $claim->occupant === $viewer
                && $claim->planet === $report->combatEvent->planet && $claim->occupant->id === $capture['captor_player_universe_id']
                && $claim->captureAt->format(DATE_ATOM) === $capture['capture_at']) {
                $capture['next_step'] = $this->occupations->nextStep($claim);
                return $capture;
            }
            $before=$event->snapshot['before']??null;
            if(!is_array($before) || $event->occupation->planet->id!==$report->combatEvent->planet->id
                || (int)($before['occupant_id']??0)!==(int)$capture['captor_player_universe_id']
                || ($before['capture_at']??null)!==$capture['capture_at']) continue;
            if(!in_array($event->action,['captured','destroyed','failed','replaced'],true)) continue;
            $capture['status']=$event->action==='replaced'?'failed':$event->action;
            $capture['reason']=$event->action==='replaced'?'occupation_lost':($event->snapshot['after']['end_reason']??null);
            $capture[$event->action==='captured'?'captured_at':'ended_at']=$event->occurredAt->format(DATE_ATOM);
            return $capture;
        }
        return $capture;
    }
}
