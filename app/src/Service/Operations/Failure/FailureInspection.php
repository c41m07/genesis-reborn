<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use App\Service\Advent\AdventCohortCapture;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class FailureInspection
{
    public const STATES = [
        'pending' => 'En échec', 'publishing' => 'Publication à vérifier', 'queued' => 'Remis en file',
        'handled' => 'Traité par le worker', 'failed_again' => 'Nouvel échec', 'archived' => 'Archivé',
        'importing' => 'Import en cours', 'returning' => 'Retour en cours', 'returned' => 'Restitué à RabbitMQ',
    ];
    private const SELECT = "SELECT t.id, t.parent_id, t.status, t.message_type, t.reference_id, t.source, t.failed_at,
        t.recorded_at, t.retries, t.error_class, t.error_summary, t.action_at, t.archived_diagnosis,
        f.id AS fleet, f.status AS flight, f.arrival_at, SHA2(NULLIF(f.dispatch_token, ''), 256) = t.token_hash AS matching,
        u.status AS universe_status, u.starts_at AS universe_start, u.ends_at AS universe_end,
        a.id AS edition, a.plan, a.cohort_captured_at, a.starts_at, a.closes_at, t.accept_late
        FROM failed_task t LEFT JOIN fleet f ON t.message_type = 'FleetArrived' AND f.id = t.reference_id
        LEFT JOIN player_universe m ON m.id = f.player_universe_id LEFT JOIN universe u ON u.id = m.universe_id
        LEFT JOIN advent_edition a ON t.message_type = 'AdventCaptureDue' AND a.id = t.reference_id";

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /** @param array{status:string,type:string,source:string,reference:string,from:string,until:string} $filters */
    public function page(array $filters, int $page, \DateTimeZone $zone): array
    {
        $conditions = [];
        $params = [];
        foreach (['status' => 'status', 'type' => 'message_type', 'source' => 'source', 'reference' => 'reference_id'] as $name => $column) {
            if ($filters[$name] !== '') {
                $conditions[] = 't.'.$column.' = ?';
                $params[] = $filters[$name];
            }
        }
        foreach (['from' => '>=', 'until' => '<'] as $name => $operator) {
            if ($filters[$name] !== '') {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $filters[$name], $zone);
                if (!$date || $date->format('Y-m-d') !== $filters[$name]) {
                    throw new \DomainException('Date de filtre invalide.');
                }
                $conditions[] = 't.failed_at '.$operator.' ?';
                $params[] = ($name === 'until' ? $date->modify('+1 day') : $date)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        $where = $conditions ? ' WHERE '.implode(' AND ', $conditions) : '';
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM failed_task t'.$where, $params);
        $pages = max(1, (int) ceil($total / 25));
        $page = max(1, min($pages, $page));
        $rows = $this->db->fetchAllAssociative(self::SELECT.$where.' ORDER BY t.id DESC LIMIT 25 OFFSET '.(($page - 1) * 25), $params);
        return ['rows' => array_map($this->present(...), $rows), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** Lecture courante de la cible et de son univers dans la transaction de décision. */
    public function locked(int $id): ?array
    {
        $row = $this->db->fetchAssociative(self::SELECT.' WHERE t.id = ? FOR UPDATE', [$id]);
        return $row ? $this->present($row) : null;
    }

    private function present(array $row): array
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $at = $now->format('Y-m-d H:i:s');
        [$state, $reason] = match (true) {
            $row['message_type'] === 'FleetArrived' && $row['fleet'] !== null => match (true) {
                $row['flight'] === 'completed' => ['Obsolète', 'Mission terminée'],
                $row['matching'] !== null && !(bool) $row['matching'] => ['Obsolète', 'Jeton remplacé'],
                $row['universe_status'] !== 'active', $row['universe_start'] > $at,
                    $row['universe_end'] !== null && $row['universe_end'] <= $at => ['À vérifier', 'Univers inaccessible'],
                !in_array($row['flight'], ['traveling', 'returning', 'defending', 'orbiting'], true),
                    !$row['matching'], !$row['arrival_at'], $row['arrival_at'] > $at => ['À vérifier', 'Arrivée non exigible'],
                default => ['Encore pertinent', 'Arrivée exigible et jeton courant'],
            },
            $row['message_type'] === 'AdventCaptureDue' && $row['edition'] !== null => match (true) {
                $row['cohort_captured_at'] !== null => ['Obsolète', 'Relevé déjà enregistré'],
                $row['closes_at'] <= $at => ['Obsolète', 'Édition fermée'],
                $row['plan'] !== 'consolidated', $row['starts_at'] > $at => ['À vérifier', 'Relevé non ouvert'],
                !$row['accept_late'] && AdventCohortCapture::isLate(new \DateTimeImmutable($row['starts_at'], new \DateTimeZone('UTC')), $now)
                    => ['À vérifier', 'Relevé tardif non autorisé'],
                default => ['Encore pertinent', 'Édition ouverte, relevé attendu'],
            },
            in_array($row['message_type'], ['FleetArrived', 'AdventCaptureDue'], true) => ['À vérifier', 'Cible introuvable'],
            default => ['Diagnostic indisponible', 'Aucun contrôle métier pour ce type'],
        };
        if ($state === 'Encore pertinent' && $row['source'] !== 'async') {
            [$state, $reason] = ['À vérifier', 'Transport d’origine non confirmé'];
        }
        $age = $row['failed_at'] ? $now->getTimestamp() - strtotime($row['failed_at'].' UTC') : null;
        return array_intersect_key($row, array_flip(['id', 'parent_id', 'status', 'message_type', 'reference_id', 'source', 'failed_at',
            'recorded_at', 'retries', 'error_class', 'action_at', 'archived_diagnosis'])) + [
            'diagnosis' => $state, 'explanation' => $reason, 'age_minutes' => $age !== null && $age >= 0 ? intdiv($age, 60) : null,
            'cause' => $row['error_summary'],
            'link' => match (true) {
                $row['fleet'] !== null => 'app_admin_mission',
                $row['edition'] !== null => 'app_admin_advent_offers',
                $row['message_type'] === 'UniverseClosureDue' => 'app_admin_universe_manage',
                $row['message_type'] === 'NorthpolRewardsDue' => 'app_admin_game_event_northpol_edition',
                default => null,
            },
        ];
    }
}
