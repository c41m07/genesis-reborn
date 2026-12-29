<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\OutboxMessage;
use App\Service\ProcessHeartbeat;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AdminOperationsService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        #[Autowire('%kernel.project_dir%/var/run')] private readonly string $heartbeatDirectory,
    ) {
    }

    public function snapshot(): array
    {
        $databaseHealthy = false;
        try {
            $databaseHealthy = (int) $this->connection->fetchOne('SELECT 1') === 1;
        } catch (\Throwable) {
            $databaseHealthy = false;
        }

        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $outbox = array_fill_keys([...OutboxMessage::EVENT_KINDS, 'notification', 'other'], 0);
        $overdue = 0;
        $outboxAvailable = false;
        $pending = [];
        $byKind = [];
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT kind, COUNT(*) AS total, SUM(due_at <= :now) AS overdue, MIN(due_at) AS oldest_due_at FROM outbox_message GROUP BY kind',
                ['now' => $now->format('Y-m-d H:i:s')],
            );
            foreach ($rows as $row) {
                $kind = array_key_exists((string) $row['kind'], $outbox) ? (string) $row['kind'] : 'other';
                $outbox[$kind] += (int) $row['total'];
                $overdue += (int) $row['overdue'];
                $oldest = isset($row['oldest_due_at'])
                    ? new \DateTimeImmutable((string) $row['oldest_due_at'], new \DateTimeZone('UTC'))
                    : null;
                $byKind[] = [
                    'kind' => (string) $row['kind'],
                    'known' => $kind !== 'other',
                    'total' => (int) $row['total'],
                    'due' => (int) $row['overdue'],
                    'future' => max(0, (int) $row['total'] - (int) $row['overdue']),
                    'oldest_due_at' => $oldest,
                    // Une échéance passée mesure un retard de publication, pas un échec.
                    'delay_seconds' => $oldest === null ? null : max(0, $now->getTimestamp() - $oldest->getTimestamp()),
                ];
            }
            $details = $this->connection->fetchAllAssociative(
                'SELECT id, kind, target_id, due_at FROM outbox_message ORDER BY due_at ASC, id ASC LIMIT 20',
            );
            foreach ($details as $row) {
                $dueAt = new \DateTimeImmutable((string) $row['due_at'], new \DateTimeZone('UTC'));
                $pending[] = [
                    'id' => (int) $row['id'],
                    'kind' => (string) $row['kind'],
                    'target_id' => (int) $row['target_id'],
                    'due_at' => $dueAt,
                    'overdue_seconds' => max(0, $now->getTimestamp() - $dueAt->getTimestamp()),
                    'due' => $dueAt <= $now,
                    'diagnostic' => OutboxDiagnostic::describe((string) $row['kind'], $dueAt <= $now),
                ];
            }
            usort($byKind, static fn(array $a, array $b): int => ($b['delay_seconds'] ?? -1) <=> ($a['delay_seconds'] ?? -1) ?: strcmp($a['kind'], $b['kind']));
            $outboxAvailable = true;
        } catch (\Throwable) {
            // Une collecte échouée ne prouve pas que la file est vide.
            $pending = [];
            $byKind = [];
        }

        $processes = [];
        foreach (ProcessHeartbeat::MONITORED_SERVICES as $name => $label) {
            $file = $this->heartbeatDirectory.'/'.$name.'.heartbeat';
            clearstatcache(true, $file);
            $mtime = is_file($file) ? filemtime($file) : false;
            $ageSeconds = $mtime === false ? null : max(0, $now->getTimestamp() - $mtime);
            $unknown = is_file($file) && (!is_readable($file) || $mtime === false || $mtime > $now->getTimestamp());
            $processes[] = [
                'service' => $name,
                'name' => $label,
                'status' => $unknown ? 'unknown' : ($ageSeconds === null ? 'missing' : ($ageSeconds < 45 ? 'healthy' : 'stale')),
                'age_seconds' => $ageSeconds,
                'last_seen' => $mtime === false ? null : (new \DateTimeImmutable('@'.$mtime))->setTimezone(new \DateTimeZone('UTC')),
            ];
        }

        return [
            'database_healthy' => $databaseHealthy,
            'processes' => $processes,
            'outbox' => $outbox,
            'outbox_available' => $outboxAvailable,
            'outbox_total' => $outboxAvailable ? array_sum($outbox) : null,
            'outbox_overdue' => $outboxAvailable ? $overdue : null,
            'outbox_pending' => $pending,
            'outbox_by_kind' => $byKind,
            'outbox_future' => $outboxAvailable ? max(0, array_sum($outbox) - $overdue) : null,
            'occupation_health' => $this->occupationHealth($now),
            'fleet_health' => $this->fleetHealth($now),
            'captured_at' => $now,
        ];
    }

    private function occupationHealth(\DateTimeImmutable $now): array
    {
        try {
            // Le combat peut être ouvert sans réveil de l'occupation. Son échéance prime alors sur les 24 h.
            $from = " FROM planet_occupation o JOIN player_universe m ON m.id=o.occupant_id
                LEFT JOIN combat_event c ON c.planet_id=o.planet_id AND c.status='pending'
                WHERE o.status='active'";
            $stalled = "(o.final_enabled=0 OR TRIM(o.dispatch_token)='' OR o.wait_reason='late_return'
                OR COALESCE(c.resolve_at,o.next_check_at,o.capture_at) < :cutoff)";
            $params = ['cutoff' => $now->modify('-1 minute')->format('Y-m-d H:i:s')];
            $total = $this->connection->fetchOne("SELECT COUNT(*) $from AND $stalled", $params);
            if (!is_numeric($total)) {
                return ['total' => null];
            }
            $rows = $this->connection->fetchAllAssociative("SELECT o.id, o.fleet_id, m.universe_id, o.capture_at,
                o.checked_at, o.checks, o.final_enabled, COALESCE(c.resolve_at,o.next_check_at,o.capture_at) AS next_at,
                CASE WHEN o.final_enabled=0 THEN 'legacy' WHEN TRIM(o.dispatch_token)='' THEN 'missing'
                     WHEN c.id=o.final_combat_id THEN 'final' WHEN c.id IS NOT NULL THEN 'combat'
                     ELSE COALESCE(o.wait_reason, 'waiting') END AS reason, $stalled AS stalled
                $from ORDER BY stalled DESC, next_at, o.id LIMIT 20", $params);
            $groups = ['stalled' => [], 'waiting' => []];
            foreach ($rows as $row) {
                foreach (['capture_at', 'checked_at', 'next_at'] as $field) {
                    if ($row[$field]) {
                        $row[$field] = new \DateTimeImmutable($row[$field], new \DateTimeZone('UTC'));
                    }
                }
                $groups[$row['stalled'] ? 'stalled' : 'waiting'][] = $row;
            }
            return ['total' => (int) $total] + $groups;
        } catch (\Throwable) {
            return ['total' => null];
        }
    }

    private function fleetHealth(\DateTimeImmutable $now): array
    {
        $unknown = ['available'=>false, 'total'=>null, 'unscheduled'=>null, 'overdue'=>null, 'pending'=>[]];
        try {
            $threshold = "GREATEST(1, COALESCE(NULLIF(CAST(JSON_UNQUOTE(JSON_EXTRACT(u.game_settings, '$.admin_surveillance.late_minutes')) AS SIGNED), 0), :late_minutes))";
            $missing = "(f.dispatch_token IS NULL OR TRIM(f.dispatch_token) = '')";
            $exhausted = "(f.mission='transport' AND f.recovery_attempts >= ".\App\Service\Fleet\TransportRecovery::MAX_ATTEMPTS.")";
            $late = "(f.arrival_at < TIMESTAMPADD(MINUTE, -($threshold), :now))";
            $from = " FROM fleet f INNER JOIN player_universe m ON m.id=f.player_universe_id INNER JOIN universe u ON u.id=m.universe_id WHERE f.status IN ('traveling','returning') AND f.arrival_at IS NOT NULL";
            $parameters = ['now'=>$now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'late_minutes'=>AdminSurveillanceService::DEFAULTS['late_minutes']];
            $totals = $this->connection->fetchAssociative("SELECT COALESCE(SUM($exhausted AND $late),0) AS exhausted, COALESCE(SUM($missing OR $late),0) AS total, COALESCE(SUM($missing),0) AS unscheduled, COALESCE(SUM($late),0) AS overdue".$from, $parameters);
            if ($totals === false || !isset($totals['total'], $totals['unscheduled'], $totals['overdue'], $totals['exhausted'])) return $unknown;
            $pending = [];
            if ((int) $totals['total'] > 0) {
                $rows = $this->connection->fetchAllAssociative("SELECT f.id, f.mission, f.status, f.arrival_at, f.recovery_attempts, f.recovery_after, f.recovery_checked_at,
                    EXISTS(SELECT 1 FROM outbox_message o WHERE o.kind='fleet' AND o.target_id=f.id AND o.token=f.dispatch_token) AS queued, $missing AS unscheduled, $late AS overdue, $threshold AS late_minutes".$from." AND ($missing OR $late) ORDER BY f.arrival_at, f.id LIMIT 20", $parameters);
                foreach ($rows as $row) {
                    $pending[] = ['id'=>(int) $row['id'], 'mission'=>$row['mission'], 'status'=>$row['status'],
                        'due_at'=>new \DateTimeImmutable($row['arrival_at'], new \DateTimeZone('UTC')),
                        'retries'=>(int) $row['recovery_attempts'], 'queued'=>(bool) $row['queued'],
                        'checked'=>$row['recovery_checked_at'] ? new \DateTimeImmutable($row['recovery_checked_at'], new \DateTimeZone('UTC')) : null,
                        'next'=>$row['recovery_after'] ? new \DateTimeImmutable($row['recovery_after'], new \DateTimeZone('UTC')) : null,
                        'unscheduled'=>(bool) $row['unscheduled'], 'overdue'=>(bool) $row['overdue'], 'late_minutes'=>(int) $row['late_minutes']];
                }
            }
            return ['available'=>true, 'exhausted'=>(int) $totals['exhausted'], 'total'=>(int) $totals['total'], 'unscheduled'=>(int) $totals['unscheduled'], 'overdue'=>(int) $totals['overdue'], 'pending'=>$pending];
        } catch (\Throwable) {
            // Ne pas présenter une collecte indisponible comme une absence de missions bloquées.
            return $unknown;
        }
    }

}
