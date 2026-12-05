<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\PlayerUniverse;

/** Préférences de présentation : un rapport reste créé et consultable quel que soit son mode. */
final class ReportReception
{
    public const KEY = 'reportReception';
    public const NORMAL = 'normal';
    public const SILENT = 'silent';
    public const FILED = 'filed';

    public const CHOICES = ['Normal' => self::NORMAL, 'Silencieux' => self::SILENT, 'Classé' => self::FILED];

    public const LABELS = [
        'transport_internal' => 'Transports entre mes colonies',
        'transport_outgoing' => 'Transports envoyés à d’autres joueurs',
        'transport_incoming' => 'Transports reçus d’autres joueurs',
        'stationing' => 'Stationnements',
        'spy' => 'Espionnages que je lance',
        'attack' => 'Combats : mes attaques',
        'orbit' => 'Réponses à mes demandes d’orbite',
        'diplomacy' => 'Réponses à mes demandes diplomatiques',
        'pirate_spy' => 'Campagne pirate : reconnaissances',
        'pirate_combat' => 'Campagne pirate : combats',
        'pirate_convoy' => 'Campagne pirate : convois',
        'northpol' => 'Convois de Northpol',
        'voraclys' => 'Voraclys : assauts et combats contre un cocon',
    ];

    public const TABLES = [
        'economy' => 'transport_report',
        'espionage' => 'espionage_report',
        'combat' => 'combat_log',
        'diplomatic' => 'diplomatic_report',
        'campaign' => 'pirate_mission_report',
        'northpol' => 'northpol_reward',
        'voraclys' => 'voraclys_report',
    ];

    /** Ne stocker que les choix différents du comportement historique. */
    public static function normalize(mixed $modes): array
    {
        if (!is_array($modes)) {
            return [];
        }

        return array_filter(array_intersect_key($modes, self::LABELS), static fn (mixed $mode): bool => in_array($mode, [self::SILENT, self::FILED], true));
    }

    public static function notificationToken(string $category, int $id): string
    {
        return 'report-'.$category.'-'.$id;
    }

    public static function notificationIsSilent(PlayerUniverse $member, string $token): bool
    {
        if (!preg_match('/^report-([a-z_]+)-[0-9]+$/D', $token, $parts)) {
            return false;
        }

        return isset(self::modes($member)[$parts[1]]);
    }

    public static function modes(PlayerUniverse $member): array
    {
        return self::normalize($member->player?->preferences[self::KEY] ?? null);
    }

    /**
     * Prédicat partagé par le registre et son compteur. Utiliser r pour la fiche et :member pour le lecteur.
     * Les rapports non reconnus et les cas critiques, non listés ici, restent toujours visibles.
     *
     * @param array<string,string> $modes Préférences validées
     * @param list<string> $wanted Modes à sélectionner
     */
    public static function predicate(string $kind, array $modes, array $wanted): ?string
    {
        $conditions = match ($kind) {
            'economy' => [
                'stationing' => "r.status = 'stationed'",
                'transport_internal' => "r.status NOT IN ('stationed', 'refused') AND r.sender_id = r.recipient_id",
                'transport_outgoing' => "r.status NOT IN ('stationed', 'refused') AND r.sender_id = :member AND r.recipient_id <> :member",
                'transport_incoming' => "r.status NOT IN ('stationed', 'refused') AND r.recipient_id = :member AND r.sender_id <> :member",
            ],
            'espionage' => ['spy' => 'r.sender_id = :member AND (r.detected_by_id IS NULL OR r.detected_by_id <> :member)'],
            'combat' => ['attack' => "EXISTS (SELECT 1 FROM combat_participant scout WHERE scout.combat_event_id = r.combat_event_id
                   AND scout.player_universe_id = :member AND scout.role = 'attacker')
                AND NOT EXISTS (SELECT 1 FROM combat_participant guard WHERE guard.combat_event_id = r.combat_event_id
                   AND guard.player_universe_id = :member AND guard.role = 'defender')
                AND NOT EXISTS (SELECT 1 FROM combat_event site JOIN planet colony ON colony.id = site.planet_id
                   WHERE site.id = r.combat_event_id AND colony.owner_id = :member)"],
            'diplomatic' => [
                'orbit' => "r.subject = 'orbit' AND r.outcome IN ('accepted', 'refused')",
                'diplomacy' => "r.subject IN ('personal_alliance', 'personal_peace', 'guild_alliance', 'guild_non_aggression', 'guild_defense', 'guild_peace')
                    AND r.outcome IN ('accepted', 'refused')",
            ],
            'campaign' => [
                'pirate_spy' => "r.category = 'espionage'",
                'pirate_combat' => "r.category = 'combat'",
                'pirate_convoy' => "r.category = 'economy'",
            ],
            'northpol' => ['northpol' => '1 = 1'],
            'voraclys' => ['voraclys' => "r.phase IN ('assault', 'cocoon')"],
            default => [],
        };
        $selected = [];
        foreach ($conditions as $category => $condition) {
            if (in_array($modes[$category] ?? self::NORMAL, $wanted, true)) {
                $selected[] = '('.$condition.')';
            }
        }

        return $selected === [] ? null : implode(' OR ', $selected);
    }
}
