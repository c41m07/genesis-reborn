<?php
namespace App\Service\Player;

use App\Entity\Universe;
use App\Entity\PlayerUniverse;
use App\Service\Catalog\GameCatalog;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PlayerProtection
{
    public function __construct(
        private GameCatalog $catalog,
        private ClockInterface $clock,
        private EmpireActivityService $activity,
        private VacationCalendar $vacations,
        #[Autowire('%env(bool:FORGOTTEN_EMPIRES_ENABLED)%')] private bool $forgottenEmpiresEnabled,
    ) {}

    public function suspendedForInactivity(PlayerUniverse $membership, ?array $periods = null, ?\DateTimeImmutable $at = null): bool
    {
        return ($membership->manualInactiveAt !== null || $membership->universe->featureEnabled(Universe::FORGOTTEN_EMPIRES, $this->forgottenEmpiresEnabled))
            && $this->activity->snapshot($membership, $at, $periods)['status'] === 'inactive';
    }

    public function status(PlayerUniverse $membership, int $points): array
    {
        return $this->at($membership, $points, $this->clock->now());
    }

    public function forLeaderboardRows(array $rows): array
    {
        $now = $this->clock->now();
        $periods = $this->vacations->periodsForActivity(array_column($rows, 'membership'), $now);
        foreach ($rows as &$row) {
            $membership = $row['membership'];
            $row['protection'] = $this->at($membership, $row['total_points'], $now, $periods[$membership->id] ?? []);
        }
        unset($row);
        return $rows;
    }

    private function at(PlayerUniverse $membership, int $points, \DateTimeImmutable $now, ?array $periods = null): array
    {
        if(!$membership->isPlayerControlled()) return ['active'=>false,'until'=>null,'remaining'=>0,'reason'=>null];
        $vacation = $periods === null
            ? $this->vacations->currentPeriod($membership, $now)
            : $this->vacations->periodAt($periods, $now);
        if($vacation!==null) {
            $until=$vacation->effectiveEndAt();
            return ['active'=>true,'until'=>$until->format(DATE_ATOM),'remaining'=>$until->getTimestamp()-$now->getTimestamp(),'reason'=>'Mode vacances','status'=>'vacation'];
        }
        if ($this->suspendedForInactivity($membership, $periods, $now)) {
            return ['active'=>false,'until'=>null,'remaining'=>0,'reason'=>null,'status'=>'inactive'];
        }
        $rules=$this->catalog->rules()['new_player_protection']??[];
        $duration=max(0,(int)($rules['duration_seconds']??0));
        $end=null;$reason=null;
        $beginnerEnd=$membership->joinedAt->modify('+'.$duration.' seconds');
        if($duration>0 && $beginnerEnd>$now && $points<max(0,(int)($rules['score_limit']??0))) {
            $end=$beginnerEnd;$reason='Protection débutant';
        }
        if($membership->recoveryProtectedUntil!==null && $membership->recoveryProtectedUntil>$now && ($end===null || $membership->recoveryProtectedUntil>$end)) {
            $end=$membership->recoveryProtectedUntil;$reason='Protection après pertes';
        }
        return ['active'=>$end!==null,'until'=>$end?->format(DATE_ATOM),'remaining'=>$end===null?0:$end->getTimestamp()-$now->getTimestamp(),'reason'=>$reason];
    }
}
