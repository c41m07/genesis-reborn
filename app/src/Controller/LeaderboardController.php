<?php

namespace App\Controller;

use App\Service\Player\{DailyLeaderboard, PlayerReportService, ProfileCosmetics, RelationResolver};
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class LeaderboardController extends AbstractController
{
    #[Route('/classement', name: 'app_leaderboard', methods: ['GET'])]
    public function index(
        Request $request,
        UniverseContext $context,
        DailyLeaderboard $leaderboard,
        RelationResolver $relations,
        ProfileCosmetics $cosmetics,
    ): Response
    {
        $membership = $context->membership();
        $tab = $request->query->getString('tab') === 'guilds' ? 'guilds' : 'players';
        $ownGuild = $relations->guild($membership);
        $categories = PlayerReportService::CATEGORIES;
        $category = $request->query->getString('category', 'points');
        if (!isset($categories[$category])) {
            $category = 'points';
        }
        $direction = $request->query->getString('direction') === 'asc' ? 'asc' : 'desc';
        $daily = $leaderboard->page($membership, $tab, $category, $direction, $request->query->getInt('page', 1));
        $rows = $daily['players'];
        $appearance = $cosmetics->forLeaderboard($membership->universe, array_column($rows, 'membership_id'));
        $playerRelations = $relations->rankingPlayerRelations($membership, $ownGuild, array_column($rows, 'membership'));
        foreach ($rows as &$row) {
            $row['cosmetics'] = $appearance[$row['membership_id']] ?? [];
            $row += $playerRelations[$row['membership_id']];
        }
        unset($row);
        $guildRows = $daily['guilds'];
        $guildBadges = $relations->rankingGuildBadges($ownGuild, array_column($guildRows, 'guild'));
        foreach ($guildRows as &$row) {
            $row['relation'] = $guildBadges[$row['guild_id']] ?? 'neutral';
        }
        unset($row);
        return $this->render('player/leaderboard.html.twig', [
            'daily' => $daily,
            'categories' => $categories,
            'category' => $category,
            'direction' => $direction,
            'page' => $daily['page'],
            'pages' => $daily['pages'],
            'membership' => $membership,
            'rows' => $rows,
            'tab' => $tab,
            'guildRows' => $guildRows,
            'ownGuild' => $ownGuild,
        ]);
    }
    #[Route('/api/classement', name: 'api_leaderboard', methods: ['GET'])]
    public function api(UniverseContext $context, DailyLeaderboard $leaderboard): JsonResponse
    {
        $membership = $context->membership();
        $daily = $leaderboard->publishedRanking($membership);
        $rows = array_map(static fn(array $row): array => [
            'rank' => $row['ranks']['points'],
            'ranks' => $row['ranks'],
            'score_changes' => $row['score_changes'],
            'rank_changes' => $row['rank_changes'],
            'credit_cents' => $row['credit_cents'],
            'username' => $row['username'],
            'total_points' => $row['total_points'],
            'research_points' => $row['research_points'],
            'fleet_points' => $row['fleet_points'],
            'building_points' => $row['building_points'],
            'fleet_units' => $row['fleet_units'],
            'ship_units' => $row['ship_units'],
            'defense_units' => $row['defense_units'],
            'planets' => $row['planets'],
        ], $daily['players']);
        return $this->json([
            'universe' => $membership->universe->slug,
            'players' => $rows,
            'updated_at' => $daily['updated_at']->format(DATE_ATOM),
            'comparison_at' => $daily['comparison_at']?->format(DATE_ATOM),
            'next_update' => $daily['next_update']->format(DATE_ATOM),
            'timezone' => DailyLeaderboard::TIMEZONE,
        ]);
    }
}
