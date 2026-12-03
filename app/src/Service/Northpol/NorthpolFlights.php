<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{Fleet, FleetShip, NorthpolFlight, NorthpolWave};
use App\Manager\GameManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\{EntityManagerInterface, Query};
use Psr\Clock\ClockInterface;

final readonly class NorthpolFlights
{
    public const string MISSION = 'northpol_defense';
    public const string MISSION_LABEL = 'Défense de Northpol';
    public const string WAITING_LABEL = 'Arrivée à Northpol. En attente de la résolution de la vague.';

    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private ClockInterface $clock,
    ) {}

    /** Le futur départ appellera ce service dans sa transaction, avant de rendre son message visible. */
    public function register(NorthpolWave $wave, Fleet $fleet): NorthpolFlight
    {
        if ($wave->id === null || $fleet->id === null) {
            throw new \LogicException('Persistez le créneau et la flotte avant d’enregistrer le départ.');
        }

        return $this->manager->transaction(function () use ($wave, $fleet): NorthpolFlight {
            $this->manager->lockCurrent($fleet);
            // En orbite, toutes les vagues couvertes comptent, même si le joueur
            // a ouvert le formulaire depuis une vague ultérieure.
            if ($fleet->orbitDurationSeconds > 0 && $fleet->arrivalAt !== null) {
                $wave = $this->em->createQuery('SELECT w FROM '.NorthpolWave::class.' w
                    WHERE w.edition = :edition AND w.startsAt >= :arrival AND w.waveNumber <= :number
                    ORDER BY w.waveNumber')
                    ->setParameter('edition', $wave->edition)
                    ->setParameter('arrival', self::storedUtc($fleet->arrivalAt))
                    ->setParameter('number', $wave->waveNumber)
                    ->setMaxResults(1)->getOneOrNullResult() ?? $wave;
            }
            $this->manager->lockCurrent($wave);
            $existing = $this->receiptFor($fleet->id);
            if ($existing instanceof NorthpolFlight) {
                if ($existing->wave->id !== $wave->id || !hash_equals($existing->dispatchToken, $fleet->dispatchToken)) {
                    throw new \DomainException('Ce départ est déjà lié à un autre engagement.');
                }

                return $existing;
            }

            $member = $fleet->playerUniverse;
            $edition = $wave->edition;
            $this->em->refresh($edition);
            $universeId = $edition->universe->id;
            $cutoff = self::storedUtc($wave->startsAt);
            if ($member->universe->id !== $universeId || $member->player === null || $member->forgottenAt !== null
                || $fleet->homePlanet->owner?->id !== $member->id
                || $fleet->homePlanet->solarSystem->galaxy->universe->id !== $universeId
                || $edition->destinationSystem === null
                || $fleet->destinationSystem?->id !== $edition->destinationSystem->id
                || $fleet->destinationSystem->galaxy->universe->id !== $universeId
                || $fleet->destination !== null || $fleet->mission !== self::MISSION || $fleet->status !== 'traveling'
                || $fleet->dispatchToken === '' || $fleet->arrivalAt === null || $fleet->departureAt === null) {
                throw new \DomainException('Ce départ ne permet pas de défendre Northpol dans cet univers.');
            }

            $dueAt = self::storedUtc($fleet->arrivalAt);
            $departure = self::storedUtc($fleet->departureAt);
            $now = $this->clock->now();
            if ($wave->resolvedAt !== null || $now >= $cutoff || $dueAt > $cutoff
                || $departure > $now || $dueAt <= $departure) {
                throw new \DomainException('Cette flotte ne peut pas rejoindre Northpol avant la vague.');
            }

            $receipt = new NorthpolFlight($wave, $member, $fleet->id, $dueAt, $fleet->dispatchToken);
            $this->manager->save($receipt);

            return $receipt;
        });
    }

    /** Lit les vaisseaux de la flotte réelle, jamais une composition fournie par le message. */
    public function admit(NorthpolWave $wave, Fleet $fleet, string $token): bool
    {
        return $this->manager->transaction(function () use ($wave, $fleet, $token): bool {
            // Le rappel verrouille déjà sa flotte. Toutes les mutations d’un
            // reçu suivent flotte → vague → reçu ; la lecture de vague ne verrouille aucune flotte.
            $this->manager->lockCurrent($fleet);
            $this->manager->lockCurrent($wave);
            $receipt = $this->receiptFor($fleet->id);
            if (!$receipt instanceof NorthpolFlight || $receipt->wave->id !== $wave->id
                || !hash_equals($receipt->dispatchToken, $token) || !hash_equals($fleet->dispatchToken, $token)
                || $receipt->membership->id !== $fleet->playerUniverse->id
                || $fleet->mission !== self::MISSION || $fleet->status !== 'traveling'
                || $wave->resolvedAt !== null || $fleet->arrivalAt === null) {
                return false;
            }

            $dueAt = self::storedUtc($receipt->dueAt);
            if ($receipt->withdrawnAt !== null || $receipt->composition !== null || $dueAt > self::storedUtc($wave->startsAt)
                || $this->clock->now() < $dueAt || self::storedUtc($fleet->arrivalAt) != $dueAt) {
                return false;
            }

            $ships = $this->em->createQuery('SELECT s FROM '.FleetShip::class.' s WHERE s.fleet = :fleet ORDER BY s.slug, s.tier')
                ->setParameter('fleet', $fleet)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(Query::HINT_REFRESH, true)
                ->getResult();
            $composition = [];
            foreach ($ships as $ship) {
                if ($ship->quantity > 0) {
                    $composition[] = ['slug' => $ship->slug, 'tier' => $ship->tier, 'quantity' => $ship->quantity];
                }
            }

            // Une flotte vide signale un incident de parcours, pas un résultat de combat.
            if ($composition === []) {
                return false;
            }
            $receipt->composition = $composition;

            return true;
        });
    }

    /**
     * Le futur rappel appellera cette transition dans la transaction du retour,
     * avant de remplacer le jeton du départ. Le reçu garde la trace du retrait.
     */
    public function withdraw(NorthpolWave $wave, Fleet $fleet, string $token): bool
    {
        return $this->manager->transaction(function () use ($wave, $fleet, $token): bool {
            $this->manager->lockCurrent($fleet);
            $this->manager->lockCurrent($wave);
            $receipt = $this->receiptFor($fleet->id);
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            if ($receipt === null || $receipt->wave->id !== $wave->id
                || $receipt->membership->id !== $fleet->playerUniverse->id
                || !hash_equals($receipt->dispatchToken, $token) || !hash_equals($fleet->dispatchToken, $token)
                || $fleet->mission !== self::MISSION || $receipt->withdrawnAt !== null
                || !$receipt->canRecallAt($fleet, $now)) {
                return false;
            }
            $receipt->withdrawnAt = $now;

            return true;
        });
    }

    /**
     * Renvoie null tant que le début n’est pas atteint ou qu’une arrivée n’est pas traitée.
     * Une liste vide signifie au contraire qu’aucun vaisseau ne doit prendre part à la vague.
     *
     * @return list<array{fleetId: int, membershipId: int, composition: list<array{slug: string, tier: string, quantity: int}>}>|null
     */
    public function lineup(NorthpolWave $wave): ?array
    {
        return $this->manager->transaction(function () use ($wave): ?array {
            $this->manager->lockCurrent($wave);
            if ($this->clock->now() < self::storedUtc($wave->startsAt)) {
                return null;
            }

            // Une vague programmée doit rendre ses survivants avant le gel de la suivante.
            if ($wave->waveNumber > 1 && (int) $this->em->createQuery('SELECT COUNT(p.id) FROM '.NorthpolWave::class.' p
                WHERE p.edition = :edition AND p.waveNumber = :previous AND p.workToken IS NOT NULL AND p.resolvedAt IS NULL')
                ->setParameter('edition', $wave->edition)
                ->setParameter('previous', $wave->waveNumber - 1)->getSingleScalarResult() > 0) {
                return null;
            }

            $receipts = $this->em->createQuery('SELECT f FROM '.NorthpolFlight::class.' f WHERE f.wave = :wave ORDER BY f.fleetId')
                ->setParameter('wave', $wave)
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(Query::HINT_REFRESH, true)
                ->getResult();
            $lineup = [];
            foreach ($receipts as $receipt) {
                if ($receipt->withdrawnAt !== null || $receipt->composition === []) {
                    continue;
                }
                if ($receipt->composition === null) {
                    // La date canonique fait foi, même si le worker d’arrivée a pris du retard.
                    return null;
                }
                $lineup[] = [
                    'fleetId' => $receipt->fleetId,
                    'membershipId' => $receipt->membership->id,
                    'composition' => $receipt->composition,
                ];
            }

            return $lineup;
        });
    }

    /** Le rappel a déjà verrouillé la participation, la colonie et la flotte. */
    public function withdrawForRecall(Fleet $fleet): bool
    {
        $receipt = $this->em->getRepository(NorthpolFlight::class)->findOneBy(['fleetId' => $fleet->id]);

        return $receipt instanceof NorthpolFlight && $this->withdraw($receipt->wave, $fleet, $fleet->dispatchToken);
    }

    /** La flotte est verrouillée. Une composition vide libère l’orbite après la dernière vague couverte. */
    public function awaitsOrbitalBattleLocked(Fleet $fleet): bool
    {
        $receipt = $this->receiptFor($fleet->id);
        if ($receipt === null) {
            throw new \RuntimeException('Engagement orbital Northpol introuvable.');
        }

        return $receipt->withdrawnAt === null && $receipt->composition !== [];
    }

    private function receiptFor(int $fleetId): ?NorthpolFlight
    {
        return $this->em->createQuery('SELECT f FROM '.NorthpolFlight::class.' f WHERE f.fleetId = :fleet')
            ->setParameter('fleet', $fleetId)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** Les valeurs civiles sans fuseau persistent en UTC et à la seconde. */
    private static function storedUtc(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }
}
