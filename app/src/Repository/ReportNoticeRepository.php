<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PlayerUniverse;
use App\Service\Report\ReportReception;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class ReportNoticeRepository
{
    private const ACTIVE = <<<'SQL'
        n.player_universe_id = :member AND EXISTS (
            SELECT 1 FROM player_universe m JOIN player account_owner ON account_owner.id = m.player_id
            WHERE m.id = n.player_universe_id AND m.universe_id = :universe AND m.forgotten_at IS NULL
              AND account_owner.current_player_universe_id = m.id AND account_owner.locked_at IS NULL
        )
        SQL;

    /** Les prédicats de visibilité repris des fiches s’appliquent aussi à tout marqueur privé. */
    private const VISIBLE = [
        'voraclys' => 'EXISTS (SELECT 1'.VoraclysReportRepository::SOURCE.' WHERE '.VoraclysReportRepository::ACCESS
            .' AND r.id=n.voraclys_report_id AND seat.id=n.player_universe_id)',
        'northpol' => 'EXISTS (SELECT 1'.NorthpolReportRepository::SOURCE.' WHERE '.NorthpolReportRepository::ACCESS
            .' AND r.id=n.northpol_reward_id AND seat.id=n.player_universe_id)',
        'campaign' => 'EXISTS (SELECT 1'.PirateReportRepository::SOURCE.' WHERE '.PirateReportRepository::OWNER.'
            AND seat.id=n.player_universe_id AND seat.universe_id=:universe AND r.id=n.pirate_mission_report_id)',
        'combat' => <<<'SQL'
            EXISTS (
                SELECT 1 FROM combat_log report JOIN combat_event ce ON ce.id = report.combat_event_id
                JOIN planet p ON p.id = ce.planet_id JOIN solar_system s ON s.id = p.solar_system_id
                JOIN galaxy g ON g.id = s.galaxy_id
                WHERE report.id = n.combat_log_id AND g.universe_id = :universe
                  AND (p.owner_id = n.player_universe_id OR EXISTS (
                    SELECT 1 FROM combat_participant participant WHERE participant.combat_event_id = ce.id
                      AND participant.player_universe_id = n.player_universe_id
                  ))
            )
            SQL,
        'espionage' => <<<'SQL'
            EXISTS (SELECT 1 FROM espionage_report report JOIN player_universe sender ON sender.id = report.sender_id
                WHERE report.id = n.espionage_report_id AND sender.universe_id = :universe
                AND (report.sender_id = n.player_universe_id OR (report.detected_by_id = n.player_universe_id AND report.result = 'detected')))
            SQL,
        'diplomatic' => <<<'SQL'
            EXISTS (SELECT 1 FROM diplomatic_report report WHERE report.id = n.diplomatic_report_id
                AND report.recipient_id = n.player_universe_id)
            SQL,
        'transport' => <<<'SQL'
            EXISTS (
                SELECT 1 FROM transport_report report
                JOIN player_universe sender ON sender.id = report.sender_id
                JOIN player_universe recipient ON recipient.id = report.recipient_id
                WHERE report.id = n.transport_report_id
                  AND (report.sender_id = n.player_universe_id OR report.recipient_id = n.player_universe_id)
                  AND sender.universe_id = :universe AND recipient.universe_id = :universe
            )
            SQL,
    ];

    private const COLUMNS = ['voraclys' => 'voraclys_report_id', 'northpol' => 'northpol_reward_id', 'campaign' => 'pirate_mission_report_id', 'combat' => 'combat_log_id', 'espionage' => 'espionage_report_id', 'transport' => 'transport_report_id', 'diplomatic' => 'diplomatic_report_id'];
    private const LIST_KINDS = ['voraclys' => 'voraclys', 'northpol' => 'northpol', 'campaign' => 'campaign', 'combat' => 'combat', 'espionage' => 'espionage', 'economy' => 'transport', 'diplomatic' => 'diplomatic'];

    public function __construct(private EntityManagerInterface $em, private PirateReportRepository $campaigns, private ClockInterface $clock)
    {
    }

    public function count(PlayerUniverse $membership): int
    {
        return $this->summary($membership)['count'];
    }

    /** @return array{count:int,urgent:bool} */
    public function summary(PlayerUniverse $membership): array
    {
        $eligible = [];
        $reception = ReportReception::modes($membership);
        $parameters = $this->parameters($membership, northpol: true);
        foreach (self::LIST_KINDS as $listKind => $kind) {
            if ($kind === 'campaign' && !$this->campaigns->admitted($membership)) {
                continue;
            }
            $column = self::COLUMNS[$kind];
            $parameter = 'archive_'.$kind;
            $predicate = $reception === [] ? null : ReportReception::predicate($listKind, $reception, [ReportReception::FILED, ReportReception::SILENT]);
            $quiet = $predicate === null ? '' : ' AND NOT EXISTS (SELECT 1 FROM '.ReportReception::TABLES[$listKind]
                .' r WHERE r.id=n.'.$column.' AND ('.$predicate.'))';
            // Archivé ne veut pas dire lu : masquer du témoin sans modifier l’état de lecture.
            $eligible[] = '(' . self::VISIBLE[$kind] . ' AND NOT EXISTS (
                SELECT 1 FROM report_archive archive
                WHERE archive.player_universe_id = n.player_universe_id AND archive.kind = :' . $parameter . '
                  AND archive.report_id = n.' . $column . ' AND (archive.archived_at IS NOT NULL OR archive.removed_at IS NOT NULL)
            )' . $quiet . ')';
            $parameters[$parameter] = $listKind;
        }
        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT COUNT(*) AS total, MAX(CASE WHEN n.voraclys_report_id IS NOT NULL OR n.combat_log_id IS NOT NULL OR n.espionage_report_id IS NOT NULL
                OR EXISTS (SELECT 1 FROM diplomatic_report d WHERE d.id=n.diplomatic_report_id AND d.subject='spy_presence')
                OR EXISTS (SELECT 1 FROM pirate_mission_report p WHERE p.id=n.pirate_mission_report_id AND p.category IN ('combat','espionage'))
                THEN 1 ELSE 0 END) AS urgent FROM report_notice n WHERE n.consulted_at IS NULL AND ".self::ACTIVE
                .' AND ('.implode(' OR ', $eligible).')',
            $parameters,
        );
        return ['count' => (int) $row['total'], 'urgent' => (bool) $row['urgent']];
    }

    /**
     * @param list<string> $keys Identités de la page déjà chargée selon les droits des rapports.
     * @return array<string, true>
     */
    public function unreadKeys(PlayerUniverse $membership, array $keys): array
    {
        [$where, $columnAliases, $parameters, $types] = $this->selection($membership, $keys);
        if ($where === []) {
            return [];
        }

        // Une seule lecture des marqueurs de la page, y compris en archive, sans chercher une fiche par ligne.
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT n.'.implode(', n.', array_keys($columnAliases)).' FROM report_notice n
             WHERE n.consulted_at IS NULL AND '.self::ACTIVE.' AND ('.implode(' OR ', $where).')',
            $parameters,
            $types,
        );
        $result = [];
        foreach ($rows as $row) {
            foreach ($columnAliases as $column => $kind) {
                if ($row[$column] !== null) {
                    $result[$kind.':'.$row[$column]] = true;
                }
            }
        }
        return $result;
    }

    /** Marque uniquement les rapports encore accessibles au moment de l’écriture. */
    public function consultSelection(PlayerUniverse $membership, array $keys, \DateTimeImmutable $now): void
    {
        if (!$keys || count($keys) > 50) throw new \DomainException('Sélectionnez entre 1 et 50 rapports.');
        foreach ($keys as $key) {
            if (!is_string($key) || !preg_match('/^(campaign|combat|espionage|economy|diplomatic|northpol|voraclys):[1-9][0-9]{0,9}$/D', $key)) {
                throw new \DomainException('Sélection de rapports invalide.');
            }
        }
        [$where, , $parameters, $types] = $this->selection($membership, $keys);
        if ($where === []) return;
        $this->em->getConnection()->executeStatement(
            'UPDATE report_notice AS n SET consulted_at = :now WHERE n.consulted_at IS NULL AND '
                .self::ACTIVE.' AND ('.implode(' OR ', $where).')',
            $parameters + ['now' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
            $types,
        );
    }

    private function selection(PlayerUniverse $membership, array $keys): array
    {
        $requests = [];
        foreach ($keys as $key) {
            [$listKind, $id] = explode(':', $key, 2);
            $requests[$listKind][] = (int) $id;
        }
        $where = [];
        $columnAliases = [];
        $parameters = $this->parameters($membership, northpol: isset($requests['northpol']));
        $types = [];
        foreach (self::LIST_KINDS as $listKind => $kind) {
            if ($kind === 'campaign' && !$this->campaigns->admitted($membership)) {
                continue;
            }
            $column = self::COLUMNS[$kind];
            if (!isset($requests[$listKind])) {
                continue;
            }
            $parameter = 'ids_'.$kind;
            $where[] = '(n.'.$column.' IN (:'.$parameter.') AND '.self::VISIBLE[$kind]
                .' AND '.ReportArchiveRepository::notRemovedSql('n.'.$column, $listKind, 'n.player_universe_id').')';
            $parameters[$parameter] = $requests[$listKind];
            $types[$parameter] = ArrayParameterType::INTEGER;
            $columnAliases[$column] = $listKind;
        }
        return [$where, $columnAliases, $parameters, $types];
    }

    public function unread(PlayerUniverse $membership, string $kind, int $id): bool
    {
        return $this->available($membership, $kind, $id, unreadOnly: true);
    }

    public function consult(PlayerUniverse $membership, string $kind, int $id, \DateTimeImmutable $now): bool
    {
        if ($kind === 'campaign' && !$this->campaigns->admitted($membership)) {
            return false;
        }
        $criteria = $this->identityAndAccess($kind);
        $parameters = $this->parameters($membership, northpol: $kind === 'northpol') + ['report' => $id];
        // Rien n’est créé ici : même en cas de double consultation, la date originale reste.
        $changed = $this->em->getConnection()->executeStatement(
            'UPDATE report_notice AS n SET consulted_at = :consulted WHERE n.consulted_at IS NULL AND '.$criteria,
            $parameters + ['consulted' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
        return $changed > 0 || $this->available($membership, $kind, $id, unreadOnly: false);
    }

    private function available(PlayerUniverse $membership, string $kind, int $id, bool $unreadOnly): bool
    {
        if ($kind === 'campaign' && !$this->campaigns->admitted($membership)) {
            return false;
        }
        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM report_notice n WHERE '.$this->identityAndAccess($kind)
                .($unreadOnly ? ' AND n.consulted_at IS NULL' : '').' LIMIT 1',
            $this->parameters($membership, northpol: $kind === 'northpol') + ['report' => $id],
        );
    }

    private function identityAndAccess(string $kind): string
    {
        $column = self::COLUMNS[$kind] ?? throw new \InvalidArgumentException('Catégorie de rapport inconnue.');
        $listKind = array_search($kind, self::LIST_KINDS, true);
        return self::ACTIVE.' AND n.'.$column.' = :report AND '.self::VISIBLE[$kind]
            .' AND '.ReportArchiveRepository::notRemovedSql('n.'.$column, $listKind, 'n.player_universe_id');
    }

    /** @return array{member: int, universe: int, northpolNow?: string} */
    private function parameters(PlayerUniverse $membership, bool $northpol = false): array
    {
        $parameters = ['member' => $membership->id, 'universe' => $membership->universe->id];
        if ($northpol) {
            $parameters['northpolNow'] = NorthpolReportRepository::utcParameter($this->clock->now());
        }

        return $parameters;
    }
}
