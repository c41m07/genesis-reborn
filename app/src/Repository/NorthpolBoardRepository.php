<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\{Galaxy, NorthpolContribution, NorthpolEdition, NorthpolWave, PlayerUniverse};
use App\Service\Northpol\{NorthpolOutcome, NorthpolPirateWaves};
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Psr\Clock\ClockInterface;

final readonly class NorthpolBoardRepository
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock, private NorthpolOutcome $outcome) {}

    public function published(PlayerUniverse $member, ?int $id = null): ?NorthpolEdition
    {
        if (!$member->isPlayerControlled() || !$member->universe->isAccessible($this->clock->now())) {
            return null;
        }
        $query = $this->em->createQueryBuilder()
            ->select('e')->from(NorthpolEdition::class, 'e')
            ->where('e.universe = :universe AND e.publishedAt IS NOT NULL AND e.publishedAt <= :now')
            ->setParameter('universe', $member->universe->id)
            ->setParameter('now', $this->clock->now()->setTimezone(new \DateTimeZone('UTC')))
            ->orderBy('e.startsAt', 'DESC')->addOrderBy('e.id', 'DESC')->setMaxResults(1);
        if ($id !== null) {
            $query->andWhere('e.id = :id')->setParameter('id', $id);
        }

        return $query->getQuery()->getOneOrNullResult();
    }

    /** Le tiroir affiche la prochaine vague ouverte, sans charger les plans ni les contributions. */
    public function nextOpenWave(PlayerUniverse $member): ?array
    {
        $now = $this->clock->now();
        if (!$member->isPlayerControlled() || !$member->universe->isAccessible($now)) {
            return null;
        }
        $wave = $this->publishedWaveQuery($member, $now)
            ->select('e.id AS edition, w.waveNumber AS number, w.startsAt, s.id AS system, g.id AS galaxy')
            ->andWhere('w.startsAt > :now')
            ->orderBy('w.startsAt', 'ASC')->addOrderBy('e.id', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
        if ($wave !== null) {
            $wave['startsAt'] = self::utc($wave['startsAt']);
        }

        return $wave;
    }

    /** Une édition reste repérable pendant sa dernière vague, même si les départs sont clos. */
    public function mapSignals(PlayerUniverse $member, Galaxy $galaxy): array
    {
        $now = $this->clock->now();
        if (!$member->isPlayerControlled() || !$member->universe->isAccessible($now) || $galaxy->universe->id !== $member->universe->id) {
            return [];
        }

        $editions = $this->publishedWaveQuery($member, $now)
            ->select('DISTINCT s.id AS system, e.id AS edition')
            ->andWhere('g = :galaxy AND w.endsAt > :now')
            ->setParameter('galaxy', $galaxy)
            ->orderBy('s.id', 'ASC')->addOrderBy('e.id', 'ASC')
            ->getQuery()->getArrayResult();
        $signals = [];
        foreach ($editions as $edition) {
            $signals[$edition['system']][] = $edition['edition'];
        }

        return $signals;
    }

    private function publishedWaveQuery(PlayerUniverse $member, \DateTimeImmutable $now): QueryBuilder
    {
        return $this->em->createQueryBuilder()->from(NorthpolWave::class, 'w')
            ->join('w.edition', 'e')->join('e.destinationSystem', 's')->join('s.galaxy', 'g')
            ->where('e.universe = :universe AND g.universe = :universe AND e.publishedAt <= :now')
            ->andWhere('w.workToken IS NOT NULL AND w.resolvedAt IS NULL')
            ->setParameter('universe', $member->universe)->setParameter('now', $now->setTimezone(new \DateTimeZone('UTC')));
    }

    /** Aucun profil de combat ni crédit des autres joueurs n’entre dans cette projection. */
    public function board(PlayerUniverse $member, int $id, ?int $waveId = null): ?array
    {
        $edition = $this->published($member, $id);
        if ($edition === null) {
            return null;
        }
        $w = $this->em->createQueryBuilder()
            ->select('w.id, w.waveNumber, w.startsAt, w.victory, w.resolvedAt, w.workToken')
            ->from(NorthpolWave::class, 'w')->where('w.edition = :edition')
            ->setParameter('edition', $edition)->orderBy('w.waveNumber', 'ASC')->getQuery()->getArrayResult();
        $creditRows = $this->em->createQueryBuilder()
            ->select('w.waveNumber, w.destroyedPirateValue')->from(NorthpolContribution::class, 'c')->join('c.wave', 'w')
            ->where('w.edition = :edition AND c.membership = :member AND w.resolvedAt IS NOT NULL AND w.victory IS NOT NULL')
            ->setParameter('edition', $edition)->setParameter('member', $member)->getQuery()->getArrayResult();
        $credits = array_map('intval', array_column($creditRows, 'waveNumber'));
        $now = $this->clock->now();
        $result = [];
        $next = null;
        $selected = null;
        $pending = 0;
        $deadline = null;
        foreach ($w as &$wave) {
            $wave['startsAt'] = self::utc($wave['startsAt']);
            $deadline = $wave['startsAt'];
            $wave['selectable'] = false;
            if ($wave['resolvedAt'] !== null && $wave['victory'] !== null) {
                $result[$wave['waveNumber']] = $wave['victory'];
                $wave['label'] = $wave['victory'] ? 'Victoire' : 'Défaite';
            } elseif ($wave['startsAt'] <= $now) {
                ++$pending;
                $wave['label'] = 'Résultat en attente';
            } else {
                $wave['label'] = 'À venir';
                $wave['selectable'] = $wave['workToken'] !== null && $edition->destinationSystem !== null;
            }
            $summary = ['id' => $wave['id'], 'number' => $wave['waveNumber'], 'startsAt' => $wave['startsAt'], 'selectable' => $wave['selectable']];
            if ($next === null && $wave['selectable']) {
                $next = $summary;
            }
            if ($wave['id'] === $waveId) {
                $selected = $summary;
            }
            unset($wave['workToken'], $wave['resolvedAt'], $wave['victory']);
        }
        unset($wave);
        $detection = $waveId === null ? $next : $selected;
        if ($detection !== null) {
            // Seule la composition publiée du créneau consulté sort du plan serveur.
            $plan = $this->em->createQueryBuilder()->select('w.workPlan')->from(NorthpolWave::class, 'w')
                ->where('w.id = :id AND w.edition = :edition')->setParameter('id', $detection['id'])
                ->setParameter('edition', $edition)->getQuery()->getOneOrNullResult();
            $detection['formation'] = [];
            foreach ($plan['workPlan']['raiders'] ?? [] as $unit) {
                $detection['formation'][] = ['slug' => $unit['slug'], 'tier' => $unit['tier'], 'quantity' => $unit['quantity']];
            }
        }
        if ($detection !== null && $detection['id'] === ($next['id'] ?? null)) {
            $next = $detection;
        }
        // Un résultat peut être validé entre les deux lectures. Le badge personnel
        // ne doit pas compter une vague que la grille montre encore en attente.
        $credits = array_values(array_intersect($credits, array_keys($result)));

        return [
            'id' => $edition->id, 'start' => self::utc($edition->startsAt), 'last' => $deadline,
            'dispatch' => self::utc($edition->dispatchAt), 'arrival' => self::utc($edition->deliveryAt),
            'now' => $now, 'waves' => $w, 'next' => $next, 'detection' => $detection, 'pending' => $pending,
            'resolved' => count($result), 'wins' => count(array_filter($result)), 'credits' => count($credits),
            'immediateConvoy' => $edition->hasDailySchedule(),
            'preferredColony' => $edition->rewardDestinations[$member->id] ?? null,
            'pirateRewards' => $edition->rewardPackages === NorthpolPirateWaves::REWARD,
            'hasCreditedLosses' => (bool) array_filter(array_column($creditRows, 'destroyedPirateValue')),
            'goal' => NorthpolOutcome::VICTORIES_REQUIRED, 'tier' => $this->outcome->rewardTier($result, $credits),
            'success' => $this->outcome->survived($result),
        ];
    }

    private static function utc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->setMicrosecond(0);
    }
}
