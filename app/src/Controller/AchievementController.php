<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Player\Achievements;
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AchievementController extends AbstractController
{
    #[Route('/hauts-faits', name: 'app_achievements', methods: ['GET'])]
    public function index(UniverseContext $context, Achievements $achievements): Response
    {
        $member = $context->membership();
        $page = $achievements->page($member);
        $response = $this->render('player/achievements.html.twig', ['universe' => $member->universe] + $page,
            new Response(headers: ['Cache-Control' => 'private, no-store']));
        $achievements->markDisplayed($member->player, $page['newAwards']);

        return $response;
    }
}
