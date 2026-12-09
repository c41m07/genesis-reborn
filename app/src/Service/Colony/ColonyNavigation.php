<?php

declare(strict_types=1);

namespace App\Service\Colony;

/** Pages de consultation et paramètres de présentation conservés par le sélecteur. */
final class ColonyNavigation
{
    public const VIEWS = [
        'app_planets' => ['view'], 'app_fleet_compositions' => [], 'app_fleet_prepare' => ['mission'],
        'app_fleet_holds' => [], 'app_fleets' => [], 'app_dock_orders' => [],
        'app_technology_tree' => [], 'app_achievements' => [], 'app_first_steps' => [],
        'app_combat_simulation' => ['job'], 'app_boosts' => ['page'], 'app_inventory_boxes' => ['page'],
        'app_inventory_pending' => ['page'], 'app_advent' => [], 'app_advent_edition' => ['id'],
        'app_game_events' => ['upcoming_page', 'current_page'], 'app_game_challenges' => ['page'],
        'app_game_event_detail' => ['id'], 'app_challenge' => ['id', 'ranking_page'], 'app_northpol' => ['id', 'wave'],
        'app_northpol_fleet' => ['id', 'wave'], 'app_voraclys_hunt' => ['id'],
        'app_pirate_campaign' => ['missionNumber'], 'app_patchnotes' => ['page'],
        'app_market' => ['station', 'operation', 'resource', 'historique', 'participation'], 'app_player_market' => ['station', 'resource', 'sale', 'page'],
        'app_messages' => ['channel', 'with', 'q'], 'app_message_search' => ['channel', 'with', 'q', 'participant', 'from', 'until', 'page'],
        'app_combat_reports' => ['view', 'type', 'q', 'planet', 'participant', 'from', 'until', 'page'],
        'app_leaderboard' => ['tab', 'category', 'direction', 'page'],
        'app_guilds' => ['q', 'after'], 'app_guild_create' => [], 'app_guild_members' => ['q', 'rank', 'after'], 'app_guild_ranks' => ['rank'],
        'app_guild_applications' => [], 'app_guild_management' => [], 'app_guild_hall' => ['q', 'after'],
        'app_guild_hall_command' => ['q', 'page', 'plan'], 'app_guild_hall_service' => ['service', 'q', 'after'],
        'app_guild_projects' => ['before'], 'app_guild_projects_available' => ['before'],
        'app_guild_projects_history' => ['before'], 'app_guild_project' => ['id', 'before_contribution'],
        'app_guild_public_profile' => ['id'], 'app_guild_profile_edit' => ['id'],
        'app_player_public_profile' => ['id'], 'app_personal_relations' => ['q', 'after'], 'app_diplomacy' => [],
        'app_preferences' => [], 'app_profile' => [], 'app_vacation' => [], 'app_account_delete_page' => [],
        'app_feedback' => [], 'app_wiki' => [], 'app_wiki_chapter' => ['chapter', 'q'],
        'app_wiki_search' => ['q'], 'app_wiki_reference' => ['source', 'q'], 'app_universes' => [],
        'app_legal_mentions' => [], 'app_legal_terms' => [], 'app_legal_privacy' => [], 'app_legal_cookies' => [],
    ];

    public const LISTS = [
        'app_planet_abandon' => 'app_planets',
        'app_fleet_composition_new' => 'app_fleet_compositions', 'app_fleet_composition_edit' => 'app_fleet_compositions',
        'app_fleet_composition_load' => 'app_fleet_compositions', 'app_fleet_quote_review' => 'app_fleet_prepare',
        'app_fleet_send' => 'app_fleet_prepare', 'app_fleet_recall' => 'app_fleets', 'app_fleet_station_resume' => 'app_fleet_holds',
        'app_guild_hall_dock_queue' => 'app_guild_hall', 'app_advent_credit' => 'app_advent_edition',
        'app_timed_boost_replace' => 'app_boosts', 'app_player_report' => 'app_leaderboard',
        'app_diplomatic_report' => 'app_combat_reports', 'app_combat_report' => 'app_combat_reports',
        'app_espionage_report' => 'app_combat_reports', 'app_transport_report' => 'app_combat_reports',
        'app_northpol_report' => 'app_combat_reports', 'app_voraclys_report' => 'app_combat_reports',
        'app_pirate_mission_report' => 'app_combat_reports', 'app_pirate_recon_report' => 'app_combat_reports',
        'app_voraclys_colony' => 'app_game_events', 'app_first_steps_exercise' => 'app_first_steps',
        'app_voraclys_position' => 'app_game_events', 'app_universe_closing' => 'app_universes',
    ];
}
