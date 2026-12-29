<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Service\Catalog\GameCatalog;
use App\Service\Fleet\FleetVisibility;

final class AdminDisplayLabels
{
    public const ACTIONS = [
        'admin_access_denied' => 'Accès à l’administration refusé',
        'admin_access_reviewed' => 'Incident d’accès examiné',
        'admin_activation_requested' => 'Envoi d’un lien d’activation demandé',
        'admin_activation_result' => 'Résultat de l’envoi du lien d’activation',
        'admin_role_grant' => 'Droits d’administration accordés',
        'player_promote_admin' => 'Droits d’administration accordés',
        'player_remove_admin' => 'Droits d’administration retirés',
        'admin_player_view' => 'Fiche du joueur consultée',
        'admin_challenge_view' => 'Défi consulté',
        'admin_fleet_view' => 'Mission de flotte consultée',
        'admin_mission_view' => 'Mission de flotte consultée',
        'admin_planet_view' => 'Colonie consultée',
        'admin_case_view' => 'Dossier consulté',
        'admin_case_create' => 'Dossier ouvert',
        'admin_case_update' => 'Dossier mis à jour',
        'admin_surveillance_settings' => 'Seuils de surveillance modifiés',
        'admin_resources_adjust' => 'Stocks ajustés',
        'admin_ships_grant' => 'Vaisseaux attribués',
        'admin_fleet_recall' => 'Flotte rappelée',
        'admin_fleet_recover' => 'Arrivée de transport republiée',
        'admin_fleet_force_return' => 'Retour de flotte imposé',
        'admin_fleet_reschedule' => 'Trajet de flotte reprogrammé',
        'game_event_activated' => 'Événement activé',
        'guild_project_definition_created' => 'Modèle de projet de guilde créé',
        'guild_project_definition_updated' => 'Modèle de projet de guilde modifié',
        'admin_combat_report_view' => 'Rapport de combat consulté',
        'admin_espionage_report_view' => 'Rapport d’espionnage consulté',
        'game_event_created' => 'Événement créé',
        'game_event_updated' => 'Événement modifié',
        'game_event_cancelled' => 'Événement annulé',
        'game_event_deleted' => 'Événement retiré',
        'boost_event_edited' => 'Défi ou rotation modifié',
        'guided_challenge_created' => 'Défi collectif créé',
        'guided_challenge_cancelled' => 'Défi collectif annulé',
        'weekly_rotation_created' => 'Rotation hebdomadaire créée',
        'weekly_rotation_updated' => 'Rotation hebdomadaire modifiée',
        'weekly_rotation_enabled' => 'Rotation hebdomadaire activée',
        'weekly_rotation_disabled' => 'Rotation hebdomadaire désactivée',
        'weekly_rotation_cancelled' => 'Occurrence hebdomadaire annulée',
        'universe_created' => 'Univers créé',
        'universe_galaxy_opened' => 'Galaxie ouverte',
        'universe_permanently_deleted' => 'Univers supprimé',
        'universe_schedule_change' => 'Calendrier de l’univers modifié',
        'universe_settings_change' => 'Règles de l’univers modifiées',
        'universe_catalog_balance' => 'Catalogue de l’univers ajusté',
        'advent_edition_published' => 'Calendrier de l’Avent publié',
        'northpol_draft_prepared' => 'Édition de Northpol préparée',
        'northpol_draft_rescheduled' => 'Édition de Northpol reprogrammée',
        'northpol_edition_published' => 'Édition de Northpol publiée',
        'resource_box_settings' => 'Boîtes de ressources configurées',
        'observatory_period_started' => 'Période d’observation ouverte',
        'market_settings' => 'Bourse configurée',
        'database_backup_requested' => 'Sauvegarde demandée',
        'feedback_updated' => 'Retour joueur mis à jour',
        'feedback_viewed' => 'Retour joueur consulté',
        'player_suspend' => 'Compte suspendu',
        'player_reactivate' => 'Compte réactivé',
        'player_account_deleted' => 'Compte supprimé',
        'player_colony_abandoned' => 'Colonie abandonnée',
        'player_report_view' => 'Signalement consulté',
        'message_report_view' => 'Signalement consulté',
        'player_report_dismiss' => 'Signalement classé',
        'message_report_dismiss' => 'Signalement classé',
        'message_report_redact' => 'Message signalé masqué',
        'patchnote_created' => 'Note de version créée',
        'patchnote_updated' => 'Note de version modifiée',
        'patchnote_published' => 'Note de version publiée',
        'patchnote_unpublished' => 'Note de version dépubliée',
        'patchnote_deleted' => 'Note de version supprimée',
        'editorial_draft' => 'Version éditoriale préparée',
        'editorial_published' => 'Version éditoriale publiée',
        'pirate_draft' => 'Mission pirate préparée',
        'pirate_published' => 'Mission pirate publiée',
        'cosmetics_grant' => 'Éléments de personnalisation attribués',
        'cosmetics_remove' => 'Éléments de personnalisation retirés',
        'empire_convert' => 'Empire converti',
        'empire_inactive' => 'Empire déclaré inactif',
        'empire_clear' => 'Inactivité de l’empire levée',
    ];

    public const TARGETS = [
        'player' => 'Compte',
        'player_universe' => 'Empire',
        'fleet' => 'Flotte',
        'universe' => 'Univers',
        'planet' => 'Colonie',
        'game_event' => 'Événement',
        'boost_event' => 'Défi',
        'user_feedback' => 'Retour joueur',
        'feedback' => 'Retour joueur',
        'admin_case' => 'Dossier',
        'admin_route' => 'Page d’administration',
        'admin_access_incident' => 'Incident d’accès',
        'player_report' => 'Signalement',
        'message_report' => 'Signalement',
        'patch_note' => 'Note de version',
        'editorial_revision' => 'Version éditoriale',
        'advent_edition' => 'Calendrier de l’Avent',
        'northpol_edition' => 'Édition de Northpol',
        'database' => 'Base de données',
        'observatory' => 'Période d’observation',
        'performance_period' => 'Période d’observation',
        'combat_report' => 'Rapport de combat',
        'espionage_report' => 'Rapport d’espionnage',
        'guild_project_definition' => 'Modèle de projet de guilde',
    ];

    public static function action(string $action): string
    {
        return self::ACTIONS[$action] ?? 'Autre action consignée';
    }

    public static function target(string $type): string
    {
        return self::TARGETS[$type] ?? (preg_match('/^[a-z][a-z0-9_-]*$/D', $type) ? 'Élément du journal' : $type);
    }

    /** Présente aussi les anciennes traces, dont les instantanés ont des champs variables. */
    public static function details(array $details, GameCatalog $catalog, string $timezone): string
    {
        $parts = [];
        foreach ($details as $key => $value) {
            if ($key === 'codes' && is_array($value)) {
                $parts[] = 'Éléments de personnalisation · '.count($value);
                continue;
            }
            if (in_array($key, ['slug', 'code', 'key', 'event_key', 'token', 'request_key', 'revision'], true)) {
                if ($key === 'slug' && is_string($value) && ($name = $catalog->knownLabel($value)) !== null) {
                    $parts[] = $name;
                }
                continue;
            }

            $label = is_int($key) ? '' : (self::FIELDS[$key] ?? \App\Service\Universe\UniverseFeatures::OPTIONS[$key][0] ?? $catalog->knownLabel($key) ?? 'Détail');
            if (is_array($value)) {
                $text = self::details($value, $catalog, $timezone);
            } elseif ($value === null) {
                $text = 'Aucun';
            } elseif (is_bool($value)) {
                $text = $value ? 'Oui' : 'Non';
            } elseif (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d/', $value)
                && (str_ends_with((string) $key, '_at') || $key === 'at')) {
                try {
                    $text = (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))
                        ->setTimezone(new \DateTimeZone($timezone))->format('d/m/Y à H:i:s T');
                } catch (\DateMalformedStringException) {
                    $text = 'Date archivée illisible';
                }
            } elseif (is_string($value) && in_array($key, ['group', 'tier', 'status', 'objective', 'operation', 'format', 'reward', 'type', 'mission', 'profile'], true)) {
                $text = self::VALUES[$value] ?? $catalog->knownLabel($value)
                    ?? FleetVisibility::MISSIONS[$value] ?? AdminEventPlanner::OBJECTIVES[$value]['label'] ?? 'Valeur archivée';
            } else {
                $text = (string) $value;
            }

            $parts[] = $label === '' ? $text : $label.' · '.$text;
        }

        return $parts === [] ? 'Aucun détail complémentaire' : implode(' / ', $parts);
    }

    private const FIELDS = [
        'name' => 'Nom', 'label' => 'Nom', 'title' => 'Titre', 'reason' => 'Motif', 'username' => 'Commandant',
        'description' => 'Description', 'before' => 'Avant', 'after' => 'Après', 'definition' => 'Définition',
        'starts_at' => 'Début', 'ends_at' => 'Fin', 'at' => 'Date', 'operation' => 'Opération', 'type' => 'Type',
        'group' => 'Famille', 'tier' => 'Rang', 'status' => 'État', 'profile' => 'Profil', 'format' => 'Format',
        'fleet_id' => 'Flotte', 'player_id' => 'Compte', 'membership_id' => 'Empire', 'universe_id' => 'Univers',
        'planet_id' => 'Colonie', 'message_id' => 'Message', 'universe' => 'Univers', 'target_id' => 'Cible',
        'galaxies' => 'Galaxies', 'systems_per_galaxy' => 'Systèmes par galaxie', 'quantity' => 'Quantité',
        'goal' => 'Objectif', 'objective' => 'Objectif', 'reward' => 'Récompense', 'enabled' => 'Activé',
        'mission' => 'Mission', 'amounts' => 'Quantités', 'stage' => 'Étape', 'version' => 'Version',
        'features' => 'Fonctionnalités', 'multipliers' => 'Multiplicateurs', 'limits' => 'Limites',
        'guilds_enabled' => 'Guildes', 'planet_conquest' => 'Conquête de planètes', 'pirate_campaign' => 'Campagne pirate',
        'building_time' => 'Temps de construction', 'research_time' => 'Temps de recherche', 'ship_build_time' => 'Temps au chantier',
        'resource_production' => 'Production de ressources', 'travel_time' => 'Temps de trajet',
        'max_planets' => 'Colonies maximum', 'max_fleet_size' => 'Taille maximale des flottes', 'late_minutes' => 'Retard en minutes',
        'attack_count' => 'Nombre d’attaques', 'transport_count' => 'Nombre de transports', 'path' => 'Chemin demandé',
        'method' => 'Méthode', 'authenticated' => 'Compte connecté', 'note_added' => 'Note ajoutée',
    ];

    private const VALUES = [
        'add' => 'Ajout', 'remove' => 'Retrait', 'normal' => 'Normal', 'fast' => 'Rapide',
        'ships' => 'Vaisseaux', 'buildings' => 'Bâtiments', 'technologies' => 'Recherches', 'defenses' => 'Défenses',
        'active' => 'Actif', 'closed' => 'Fermé', 'draft' => 'Brouillon', 'planned' => 'Planifié', 'finished' => 'Terminé',
        'returning' => 'Au retour', 'traveling' => 'En vol', 'pending' => 'En attente', 'completed' => 'Terminé',
        'open' => 'Ouvert', 'investigating' => 'En cours d’examen', 'cancelled' => 'Annulé',
        'resource_box' => 'Boîte de ressources', 'announcement' => 'Annonce', 'production_bonus' => 'Bonus de production',
    ];

    public static function outbox(string $kind): string
    {
        return match ($kind) {
            'queue' => 'Files de construction/recherche',
            'fleet' => 'Flottes', 'combat' => 'Combats', 'universe' => 'Univers',
            'notification' => 'Notifications', 'occupation' => 'Occupations', 'reconstruction' => 'Reconstructions',
            'guild_project' => 'Récompenses de guilde', 'guild_hall_fleet' => 'Flottes du Hall',
            'guild_atelier_manufacturing' => 'Fabrications à l’atelier', 'guild_atelier_shipment' => 'Livraisons de l’atelier',
            'guild_hall_construction' => 'Constructions du Hall', 'guild_dock_order' => 'Travaux au chantier de guilde',
            'market_convoy' => 'Convois du marché', 'advent_capture' => 'Inscription des participants à l’Avent',
            'combat_sim_expiration' => 'Expiration des simulations de combat', 'combat_sim_trial' => 'Essais de simulation de combat',
            'northpol_fleet' => 'Flottes de Northpol', 'northpol_wave_due' => 'Vagues de Northpol',
            'northpol_convoy_departure' => 'Départ du convoi de Northpol', 'northpol_convoy_delivery' => 'Livraison du convoi de Northpol',
            'northpol_rewards_due' => 'Récompenses de Northpol', 'voraclys_due' => 'Déplacements et combats de Voraclys',
            'voraclys_colony_due' => 'Effets de Voraclys sur les colonies', 'pirate_reconnaissance' => 'Reconnaissances pirates',
            'pirate_attack' => 'Attaques pirates', 'pirate_convoy' => 'Convois pirates', 'pirate_survivors' => 'Survivants pirates',
            default => 'Autres traitements',
        };
    }
}
