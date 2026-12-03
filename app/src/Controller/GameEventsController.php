<?php

namespace App\Controller;

use App\Entity\Player;
use App\Repository\{GameRepository, NorthpolBoardRepository};
use App\Service\Event\ChallengeQueryService;
use App\Service\PirateCampaign\PiratePilotGate;
use App\Service\Universe\UniverseContext;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class GameEventsController extends AbstractController
{
    #[Route('/evenements', name: 'app_game_events', methods: ['GET'])]
    public function index(Request $request, UniverseContext $context, GameRepository $repository, ClockInterface $clock, PiratePilotGate $pirateCampaign, ChallengeQueryService $challenges, NorthpolBoardRepository $northpol): Response
    {
        $membership = $context->membership();
        $now = $clock->now();
        $groups = [];
        foreach (['current', 'upcoming'] as $group) {
            $groups[$group] = $repository->playerGameEventsPage($membership, $now, $group === 'upcoming', $request->query->getInt($group.'_page', 1));
        }
        $player = $this->getUser();
        // Même sélection publique que la liste Défis, en aperçu court, sans classement
        // ni données des autres joueurs. La progression personnelle est celle de cet empire.
        $activeChallenges = array_map(
            static fn ($event): array => $challenges->view($event, $membership, false),
            $repository->playerChallengeEvents($membership, ['active'], 2),
        );

        $lastNorthpol = $northpol->published($membership);
        return $this->render('player/events.html.twig', ['membership' => $membership, 'eventGroups' => $groups, 'activeChallenges' => $activeChallenges, 'pastNorthpol' => $lastNorthpol && $lastNorthpol->deliveryAt <= $now ? $lastNorthpol : null,
            'pirateCampaignAvailable' => $pirateCampaign->admits($player instanceof Player ? $player : null, $membership, $now)]);
    }

    #[Route('/evenements/{id}', name: 'app_game_event_detail', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function detail(int $id, UniverseContext $context, GameRepository $repository, ClockInterface $clock, \App\Service\Voraclys\VoraclysRoaming $roaming): Response
    {
        $member = $context->membership();
        $now = $clock->now();
        $event = $repository->playerGameEvent($member, $now, $id);
        if (!$event) {
            throw $this->createNotFoundException();
        }
        $upcoming = $event->startsAt > $now;
        $voraclys = $event->type === 'special' && $event->universe?->id === $member->universe->id
            && isset($event->parameters['guided_key'], $event->parameters['voraclys']);
        return $this->render('player/event_detail.html.twig', [
            'event' => $event, 'upcoming' => $upcoming, 'kind' => $voraclys ? 'voraclys' : $event->type,
            'signal' => $voraclys && !$upcoming ? $roaming->signal($event, $now) : null,
        ])->setPrivate()->setCache(['no_store' => true]);
    }

    #[Route('/evenements/defis', name: 'app_game_challenges', methods: ['GET'])]
    public function challenges(Request $request, UniverseContext $context, ChallengeQueryService $challenges): Response
    {
        $membership = $context->membership();
        return $this->render('player/challenges.html.twig', [
            'membership' => $membership, 'listing' => $challenges->playerPage($membership, $request->query->getInt('page', 1)),
        ]);
    }
}
