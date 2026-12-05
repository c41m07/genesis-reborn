<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Universe;
use Doctrine\DBAL\Connection;

final readonly class MarketHistoryRepository
{
    public function __construct(private Connection $db) {}

    /** Variations du stock physique par tranche de 24 h, de la plus récente (0) à la plus ancienne. */
    public function stockChanges(Universe $world, string $from, string $now, int $station = 0): array
    {
        $changes = [];
        $trades = $this->db->fetchAllAssociative(
            "SELECT TIMESTAMPDIFF(SECOND, exchanged_at, ?) DIV 86400 AS bucket, pay_resource, receive_resource,
                    SUM(pay_quantity) AS paid, SUM(receive_quantity) AS received
             FROM market_trade WHERE universe_id = ? AND station = ? AND exchanged_at > ? AND exchanged_at <= ?
             AND operation IN ('buy', 'sell', 'barter') GROUP BY bucket, pay_resource, receive_resource",
            [$now, $world->id, $station, $from, $now],
        );
        foreach ($trades as $trade) {
            $day = $trade['bucket'];
            $pay = $trade['pay_resource'];
            $receive = $trade['receive_resource'];
            $changes[$day][$pay] = ($changes[$day][$pay] ?? 0) + (int) $trade['paid'];
            $changes[$day][$receive] = ($changes[$day][$receive] ?? 0) - (int) $trade['received'];
        }
        // Un rattrapage du vendredi influe sur le cours au moment où les marchandises arrivent réellement.
        $deliveries = $this->db->iterateAssociative(
            'SELECT TIMESTAMPDIFF(SECOND, applied_at, ?) DIV 86400 AS bucket, quantities
             FROM market_merchant_delivery WHERE universe_id = ? AND station = ? AND applied_at > ? AND applied_at <= ?',
            [$now, $world->id, $station, $from, $now],
        );
        foreach ($deliveries as $delivery) {
            $day = $delivery['bucket'];
            foreach (json_decode($delivery['quantities'], true, flags: JSON_THROW_ON_ERROR) as $resource => $quantity) {
                $changes[$day][$resource] = ($changes[$day][$resource] ?? 0) + $quantity;
            }
        }
        return $changes;
    }

    public function settingsAt(Universe $world, string $at): ?array
    {
        $json = $this->db->fetchOne(
            "SELECT details FROM admin_audit_log WHERE action = 'market_settings' AND target_type = 'universe'
             AND target_id = ? AND created_at <= ? ORDER BY created_at DESC, id DESC LIMIT 1",
            [$world->id, $at],
        );
        return $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Seuls les réglages effectifs en fin de tranche sont nécessaires, y compris le dernier antérieur à la fenêtre. */
    public function settings(Universe $world, string $from, string $now, int $days): array
    {
        $scope = "action = 'market_settings' AND target_type = 'universe' AND target_id = ?";
        $rows = $this->db->fetchAllKeyValue(
            "SELECT bucket, details FROM (
                SELECT TIMESTAMPDIFF(SECOND, created_at, ?) DIV 86400 AS bucket, details,
                       ROW_NUMBER() OVER (PARTITION BY TIMESTAMPDIFF(SECOND, created_at, ?) DIV 86400
                                          ORDER BY created_at DESC, id DESC) AS position_in_bucket
                FROM admin_audit_log WHERE $scope AND created_at > ? AND created_at <= ?
             ) AS settings WHERE position_in_bucket = 1",
            [$now, $now, $world->id, $from, $now],
        );
        $settings = array_map(static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $rows);
        $previous = $this->settingsAt($world, $from);
        if ($previous !== null) {
            $settings[$days] = $previous;
        }
        return $settings;
    }

    /** Prix payé par unité en crédits, pondéré par les quantités effectivement achetées. */
    public function playerPrices(Universe $world, string $from, string $now, int $station = 0): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT TIMESTAMPDIFF(SECOND, sold_at, ?) DIV 86400 AS bucket, resource,
                    SUM(quantity * unit_cents) / SUM(quantity) / 100 AS price
             FROM market_player_sale WHERE universe_id = ? AND station = ? AND sold_at > ? AND sold_at <= ? GROUP BY bucket, resource',
            [$now, $world->id, $station, $from, $now],
        );
        $prices = [];
        foreach ($rows as $row) {
            $prices[$row['bucket']][$row['resource']] = (float) $row['price'];
        }
        return $prices;
    }
}
