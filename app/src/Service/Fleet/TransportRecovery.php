<?php

namespace App\Service\Fleet;

use App\Entity\Fleet;
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Admin\AdminSurveillanceService;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class TransportRecovery
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private Connection $db,
        private GameManager $manager,
        private GameRepository $repo,
        private FleetDispatch $dispatch,
        private ClockInterface $clock,
    ) {}

    /** La sélection hors transaction ne donne aucun droit à publier. */
    public function candidates(int $after = 0, ?int $id = null): array
    {
        $filter = $id === null ? '' : ' AND f.id = :id';
        $params = ['after' => $after, 'now' => $this->now()->format('Y-m-d H:i:s'),
            'minutes' => AdminSurveillanceService::DEFAULTS['late_minutes']];
        if ($id !== null) {
            $params['id'] = $id;
        }

        return $this->db->fetchAllAssociative(<<<SQL
            SELECT f.id, m.universe_id, f.player_universe_id, f.home_planet_id, f.destination_id, f.return_planet_id,
                f.status, f.arrival_at, f.dispatch_token, f.recovery_attempts, f.recovery_after,
                EXISTS(SELECT 1 FROM outbox_message o WHERE o.kind='fleet' AND o.target_id=f.id AND o.token=f.dispatch_token) AS pending
            FROM fleet f JOIN player_universe m ON m.id=f.player_universe_id JOIN universe u ON u.id=m.universe_id
            WHERE f.mission='transport' AND f.status IN ('traveling','returning') AND f.id > :after $filter
              AND f.arrival_at < TIMESTAMPADD(MINUTE, -GREATEST(1, COALESCE(NULLIF(CAST(
                JSON_UNQUOTE(JSON_EXTRACT(u.game_settings, '$.admin_surveillance.late_minutes')) AS SIGNED), 0), :minutes)), :now)
            ORDER BY f.id LIMIT 25
            SQL, $params);
    }

    public function recover(array $row, bool $manual = false): string
    {
        $fleet = $this->repo->find(Fleet::class, (int) $row['id']);
        if (!$fleet instanceof Fleet) {
            return 'stale';
        }
        // Lire le contexte avant la transaction, puis uniquement des lectures courantes jusqu'au verrou du trajet.
        $member = $fleet->playerUniverse;
        return $this->manager->transaction(function () use ($row, $manual, $member, $fleet): string {
            $this->manager->lockCurrent($member);
            $universe = $member->universe;
            $this->manager->lockCurrent($universe);
            $this->manager->lockCurrent($fleet);
            $now = $this->now();
            $minutes = max(1, (int) ($universe->gameSettings['admin_surveillance']['late_minutes'] ?? AdminSurveillanceService::DEFAULTS['late_minutes']));
            if (!$universe->isAccessible($now) || $universe->id !== (int) $row['universe_id']
                || $member->id !== (int) $row['player_universe_id'] || $fleet->playerUniverse !== $member
                || $fleet->mission !== 'transport' || $fleet->status !== $row['status']
                || !in_array($fleet->status, ['traveling', 'returning'], true)
                || $fleet->homePlanet->id !== (int) $row['home_planet_id']
                || $fleet->destination?->id !== $row['destination_id'] || $fleet->returnPlanet?->id !== $row['return_planet_id']
                || $fleet->arrivalAt?->format('Y-m-d H:i:s') !== $row['arrival_at']
                || $fleet->arrivalAt >= $now->modify("-$minutes minutes")
                || !hash_equals($fleet->dispatchToken, $row['dispatch_token'])) {
                return 'stale';
            }
            $destination = $fleet->status === 'traveling' ? $fleet->destination : ($fleet->returnPlanet ?? $fleet->homePlanet);
            if ($destination?->solarSystem->galaxy->universe->id !== $universe->id) {
                return 'invalid_destination';
            }
            $fleet->recoveryCheckedAt = $now;
            if (trim($fleet->dispatchToken) === '') {
                return 'missing_token';
            }
            if (!$manual && ($fleet->recoveryAttempts >= self::MAX_ATTEMPTS || $fleet->recoveryAfter > $now)
                && $this->dispatch->transportPending($fleet)) {
                return 'pending';
            }
            if (!$manual && $fleet->recoveryAttempts >= self::MAX_ATTEMPTS) {
                return 'exhausted';
            }
            if (!$manual && $fleet->recoveryAfter > $now) {
                return 'backoff';
            }
            if (!$this->dispatch->republishTransportLocked($fleet)) {
                return 'pending';
            }
            $delay = 60 << min($fleet->recoveryAttempts, 2);
            $fleet->recoveryAfter = $now->modify("+$delay seconds");
            ++$fleet->recoveryAttempts;

            return 'queued';
        });
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }
}
