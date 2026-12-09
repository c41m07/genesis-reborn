<?php

declare(strict_types=1);

namespace App\Repository;

/** Périmètre commun à la fiche, aux listes, aux archives et aux badges. */
final class CombatReportAccess
{
    public const SOURCE = <<<'SQL'
        FROM combat_log r
        JOIN combat_event e ON e.id = r.combat_event_id
        JOIN planet p ON p.id = e.planet_id
        JOIN solar_system s ON s.id = p.solar_system_id
        JOIN galaxy g ON g.id = s.galaxy_id
        SQL;

    // Le propriétaire d’une colonie fondée après la destruction ne devient
    // pas un lecteur du combat historique. Les autres rapports gardent la règle existante.
    public const VISIBLE = <<<'SQL'
        g.universe_id = :universe AND (
            EXISTS (SELECT 1 FROM combat_participant cp
                    WHERE cp.combat_event_id = e.id AND cp.player_universe_id = :member)
            OR (p.owner_id = :member
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot, '$.capture.status')), '') <> 'destroyed'
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(r.snapshot, '$.capture.order')), '') <> 'destroy')
        )
        SQL;
}
