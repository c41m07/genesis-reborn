<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{GameEvent, Planet};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Fleet\FleetService;
use App\Service\Universe\UniverseContext;
use App\Service\Voraclys\{VoraclysColonyActions, VoraclysRoaming, VoraclysSorties};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class VoraclysFleetController extends AbstractController
{
    private const QUOTES = 'voraclys_quotes';

    #[Route('/rapports/voraclys/{id}', name: 'app_voraclys_report', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function report(int $id, UniverseContext $context, \App\Repository\VoraclysReportRepository $reports): Response
    {
        $report = $reports->forReader($context->membership(), $id);
        if (!$report) {
            throw $this->createNotFoundException();
        }
        return $this->render('voraclys/report.html.twig', ['report' => $report])->setPrivate()->setCache(['no_store' => true]);
    }

    #[Route('/evenements/voraclys/{id}/position', name: 'app_voraclys_position', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function locate(int $id, UniverseContext $context, GameRepository $game, VoraclysSorties $sorties, VoraclysRoaming $roaming, ClockInterface $clock): Response
    {
        $event = $game->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent || !$sorties->visible($event, $context->membership())) {
            throw $this->createNotFoundException();
        }
        $position = $roaming->at($event, $clock->now());
        return $this->redirectToRoute('app_map_v2', ['galaxy' => $position['galaxy'], 'system' => $position['system']])
            ->setPrivate()->setCache(['no_store' => true]);
    }

    #[Route('/evenements/voraclys/{id}/flotte', name: 'app_voraclys_hunt', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'POST'])]
    public function prepare(int $id, Request $request, UniverseContext $context, GameRepository $game, VoraclysSorties $sorties, FleetService $fleets, VoraclysColonyActions $repairs, GameCatalog $gameCatalog, VoraclysRoaming $roaming, ClockInterface $clock): Response
    {
        $member = $context->membership();
        $event = $game->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent || !$sorties->visible($event, $member) || empty($event->parameters['voraclys']['rules'])) {
            throw $this->createNotFoundException();
        }
        $session = $request->getSession();
        $scope = $member->id.'-'.$id;
        $csrf = 'voraclys-'.$scope;
        $post = $request->isMethod('POST');
        if ($post && !$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }

        $colonies = [];
        foreach ($member->orderedColonies($game->planets($member->universe, $member)) as $planet) {
            $colonies[$planet->id] = $planet;
        }
        $quotes = $session->get(self::QUOTES, []);
        $quoteKey = $request->request->getString('quote');
        $saved = $post && $quoteKey !== '' ? ($quotes[$quoteKey] ?? null) : null;
        if ($quoteKey !== '' && (!is_array($saved) || $saved['scope'] !== $scope)) {
            $this->addFlash('error', 'Ce devis a expiré ou a déjà été utilisé.');
            return $this->redirectToRoute('app_voraclys_hunt', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        $input = $post ? $request->request : $request->query;
        $originId = $saved['origin'] ?? $input->getInt('colony', (int) $session->get('selected_planet_'.$member->id, 0));
        if (!$post && !$input->has('colony') && !isset($colonies[$originId])) {
            $originId = array_key_first($colonies);
        }
        $origin = $colonies[$originId] ?? null;
        if (!$origin && ($post || $input->has('colony'))) {
            throw $this->createNotFoundException();
        }

        $intercepting = $saved ? $saved['mission'] === VoraclysSorties::INTERCEPT : $input->getString('operation') === 'intercept';
        $mission = $intercepting ? VoraclysSorties::INTERCEPT : VoraclysSorties::missionForPhase($roaming->at($event, $clock->now())['phase']);
        $speed = $saved['speed'] ?? $input->getInt('speed', 100);
        $composition = $saved['composition'] ?? [];
        $review = $error = null;
        if ($post && $origin instanceof Planet) {
            $estimate = $input->has('estimate');
            try {
                if ($estimate && ($saved || $input->has('confirm') || $input->getString('estimate') !== $mission)) {
                    throw new \DomainException('La mission a changé. Rechargez la page.');
                }
                if ($saved && $request->request->getBoolean('confirm')) {
                    $fleets->send($member, $origin, $saved['mission'], $id, $composition, $speed / 100, [], $quoteKey,
                        requireExactComposition: true, hunt: $event, huntReview: $saved['review']);
                    unset($quotes[$quoteKey]);
                    $session->set(self::QUOTES, $quotes);
                    $this->addFlash('success', 'La flotte a quitté '.$origin->name.'. Vous pouvez la rappeler avant le contact.');
                    return $this->redirectToRoute('app_fleets', [], Response::HTTP_SEE_OTHER);
                }
                if (!$saved) {
                    if ($mission === null || $speed < 10 || $speed > 100 || $speed % 10 !== 0) {
                        throw new \DomainException('Vérifiez la destination et la vitesse de la flotte.');
                    }
                    $composition = $input->all('ships');
                    if ($estimate) {
                        $travel = $fleets->huntTravel($member, $origin, $event, $mission, $composition, $speed / 100);
                        return $this->json(['estimate' => $this->renderView('voraclys/_travel.html.twig', $travel)])->setPrivate()->setCache(['no_store' => true]);
                    }
                    $review = $fleets->preview($member, $origin, $mission, $id, $composition, $speed / 100, hunt: $event);
                    $composition = $review['composition'];
                    $quoteKey = bin2hex(random_bytes(16));
                    $quotes[$quoteKey] = ['scope' => $scope, 'origin' => $originId, 'mission' => $mission,
                        'speed' => $speed, 'composition' => $composition, 'review' => $review['hunt_review']];
                    $session->set(self::QUOTES, array_slice($quotes, -12, null, true));
                }
            } catch (\DomainException $exception) {
                if ($estimate) {
                    return $this->json(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $error = $exception->getMessage();
            }
        }
        // Le devis a pu observer une nouvelle échéance en obtenant le verrou.
        $state = $event->parameters['voraclys'];
        $coordinates = $roaming->signal($event, $clock->now());
        $canIntercept = $sorties->interceptionSystem($member, $event) !== null;
        $mission = $intercepting
            ? ($canIntercept ? VoraclysSorties::INTERCEPT : null)
            : VoraclysSorties::missionForPhase($coordinates['phase']);
        $target = $sorties->targetFor($member, $event);
        $showRecovery = $target && $repairs->visible($member, $event, $target);
        if ($mission === VoraclysSorties::DEFEND && !$target) {
            $mission = null;
        }
        $settings = $gameCatalog->forUniverse($member->universe);
        $catalog = $settings['catalog']['ships'];
        $fleetLimit = (int) $settings['limits']['max_fleet_size'];
        $available = $origin && $mission ? $sorties->available($member, $origin, $mission) : [];
        return $this->render('voraclys/fleet.html.twig', compact(
            'event', 'state', 'target', 'showRecovery', 'canIntercept', 'intercepting', 'coordinates', 'mission', 'fleetLimit', 'catalog', 'colonies', 'origin', 'csrf', 'available', 'speed', 'composition', 'review', 'quoteKey', 'error'
        ))->setPrivate()->setCache(['no_store' => true]);
    }
}
