<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{NorthpolReward, Planet};
use App\Repository\{GameRepository, NorthpolBoardRepository, NorthpolReportRepository};
use App\Service\Catalog\GameCatalog;
use App\Service\Northpol\NorthpolConvoyWork;
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class NorthpolController extends AbstractController
{
    #[Route('/evenements/northpol/{id}', name: 'app_northpol', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function show(int $id, Request $request, UniverseContext $context, NorthpolBoardRepository $boards, NorthpolReportRepository $reports, GameRepository $game, GameCatalog $catalog): Response
    {
        $member = $context->membership();
        $waveId = $request->query->has('wave') ? $request->query->getInt('wave') : null;
        $board = $boards->board($member, $id, $waveId);
        if ($board === null || ($waveId !== null && $board['detection'] === null)) {
            throw $this->createNotFoundException();
        }
        $right = $game->one(NorthpolReward::class, ['edition' => $id, 'membership' => $member]);
        $colonies = $game->planets($member->universe, $member);
        $selected = $colonies[0] ?? null;
        $targetId = $right?->targetPlanetId ?? $board['preferredColony'];
        if ($targetId !== null) {
            $selected = null;
            foreach ($colonies as $colony) {
                if ($colony->id === $targetId) {
                    $selected = $colony;
                    break;
                }
            }
        }

        return $this->privateView('northpol/board.html.twig', [
            'board' => $board, 'colonies' => $member->orderedColonies($colonies), 'destination' => $selected,
            'member' => $member, 'resources' => $catalog->rules()['resources'],
            'ships' => $catalog->forUniverse($member->universe)['catalog']['ships'],
            'convoy' => $right instanceof NorthpolReward ? $reports->progress($member, $right->id) : null,
        ]);
    }

    #[Route('/evenements/northpol/{id}/destination', name: 'app_northpol_destination', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function destination(int $id, Request $request, UniverseContext $context, NorthpolBoardRepository $boards, NorthpolConvoyWork $convoys, GameRepository $game): Response
    {
        $member = $context->membership();
        $edition = $boards->published($member, $id);
        if ($edition === null) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('northpol-'.$id.'-'.$member->id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $right = $game->one(NorthpolReward::class, ['edition' => $id, 'membership' => $member]);
        $colony = $game->find(Planet::class, $request->request->getInt('colony'));
        if (!$colony instanceof Planet || $colony->owner?->id !== $member->id
            || $colony->solarSystem->galaxy->universe->id !== $member->universe->id
            || (!$right instanceof NorthpolReward && $request->request->getString('action') !== 'preselect')) {
            throw $this->createNotFoundException();
        }

        $action = $request->request->getString('action');
        $ok = match ($action) {
            'preselect' => $convoys->preselectDestination($member, $edition, $colony),
            'choose' => $convoys->chooseDestination($member, $right->id, $colony),
            'recover' => $convoys->recover($member, $right->id, $colony),
            default => false,
        };
        $this->addFlash($ok ? 'success' : 'error', $ok
            ? ($action === 'recover' ? 'Le lot entier a été remis.' : 'Destination enregistrée.')
            : 'Action impossible sur cette colonie ou après cette échéance. Aucun lot supplémentaire n’a été versé.');

        return $this->redirectToRoute('app_northpol', ['id' => $id, '_fragment' => 'northpol-convoi'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/rapports/northpol/{id}', name: 'app_northpol_report', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function report(int $id, UniverseContext $context, NorthpolReportRepository $reports, GameCatalog $catalog): Response
    {
        $member = $context->membership();
        $report = $reports->delivery($member, $id);
        if ($report === null) {
            throw $this->createNotFoundException();
        }

        return $this->privateView('northpol/report.html.twig', [
            'receipt' => $report, 'resources' => $catalog->rules()['resources'],
            'ships' => $catalog->forUniverse($member->universe)['catalog']['ships'],
        ]);
    }

    private function privateView(string $template, array $data): Response
    {
        $response = $this->render($template, $data);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
