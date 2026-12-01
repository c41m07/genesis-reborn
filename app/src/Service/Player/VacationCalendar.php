<?php
namespace App\Service\Player;

use App\Entity\{PlayerUniverse, VacationPeriod};
use App\Repository\GameRepository;
use Psr\Clock\ClockInterface;

final class VacationCalendar
{
    public function __construct(private GameRepository $repo, private ClockInterface $clock) {}

    /** @return list<VacationPeriod> */
    public function periods(PlayerUniverse $membership): array
    {
        return $membership->id === null ? [] : $this->repo->all(VacationPeriod::class, ['membership' => $membership], ['startedAt' => 'ASC', 'id' => 'ASC']);
    }

    /** @param list<PlayerUniverse> $members
     * @return array<int,list<VacationPeriod>> Périodes utiles depuis la dernière activité ou pour la protection actuelle.
     */
    public function periodsForActivity(array $members, \DateTimeImmutable $now): array
    {
        $byMember = [];
        foreach ($this->repo->vacationsForActivity($members, $now) as $period) {
            $byMember[$period->membership->id][] = $period;
        }
        return $byMember;
    }

    /** @param iterable<VacationPeriod> $periods */
    public function periodAt(iterable $periods, \DateTimeImmutable $at): ?VacationPeriod
    {
        foreach ($periods as $period) {
            if ($period->isActiveAt($at)) return $period;
        }
        return null;
    }

    /** @param iterable<VacationPeriod> $periods */
    public function activeAt(iterable $periods, \DateTimeImmutable $at): bool
    {
        return $this->periodAt($periods, $at) !== null;
    }

    public function isActive(PlayerUniverse $membership, ?\DateTimeImmutable $at = null): bool
    {
        return $this->currentPeriod($membership, $at) !== null;
    }

    public function currentPeriod(PlayerUniverse $membership, ?\DateTimeImmutable $at = null): ?VacationPeriod
    {
        $at ??= $this->clock->now();
        return $membership->id === null ? null : ($this->repo->vacationPeriodsAt($membership, $at)[0] ?? null);
    }

    public function assertCanSendFleet(PlayerUniverse $membership): void
    {
        if(!$membership->isPlayerControlled()) throw new \DomainException('Cet empire oublié ne peut plus lancer de mission de joueur.');
        if ($this->isActive($membership)) throw new \DomainException('Les missions et leurs accélérations sont indisponibles pendant les vacances.');
    }

    public function assertCanManageQueues(PlayerUniverse $membership): void
    {
        if(!$membership->isPlayerControlled()) throw new \DomainException('Cet empire oublié ne peut plus recevoir de commande de joueur.');
        if ($this->isActive($membership)) throw new \DomainException('Les files sont suspendues pendant le mode vacances.');
    }
}
