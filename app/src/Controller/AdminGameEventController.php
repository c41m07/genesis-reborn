<?php

namespace App\Controller;

use App\Service\Player\PlayerTime;

use App\Entity\{GameEvent, Player, Universe};
use App\Repository\GameRepository;
use App\Service\Event\GameEventService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
#[IsGranted('ROLE_ADMIN')]
final class AdminGameEventController extends AbstractController
{
    #[Route('/admin/events', name: 'app_admin_game_events', methods: ['GET', 'POST'])]
    #[Route('/admin/events/nouveau', name: 'app_admin_game_event_new', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        GameRepository $repo,
        GameEventService $events,
        \App\Repository\AdminReadRepository $reads,
    ): Response
    {
        if ($request->attributes->get('_route') === 'app_admin_game_events' && !$request->isMethod('POST')) {
            $archived = $request->query->getBoolean('archived');
            return $this->render('admin/events.html.twig', $reads->gameEvents($archived, $request->query->getInt('page', 1)) + ['archived' => $archived]);
        }
        $draft = [
            'name' => '',
            'description' => '',
            'type' => 'announcement',
            'status' => 'draft',
            'starts_at' => '',
            'ends_at' => '',
            'universe_id' => 0,
            'percentage' => '',
            'visible' => false,
        ];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('game_event_create', $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            $draft = array_replace($draft, $request->request->all());
            try {
                $events->save($this->admin(), null, PlayerTime::submitted($request, $this->getUser(), $draft, ['starts_at', 'ends_at']) + ['parameters' => ['percentage' => $draft['percentage'] ?? null]]);
                $this->addFlash('success', 'Événement créé.');
                return $this->redirectToRoute('app_admin_game_events');
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }
        }
        return $this->render('admin/event_form.html.twig', [
            'editing' => null,
            'universes' => $repo->all(Universe::class),
            'draft' => $draft,
            'types' => GameEventService::TYPES,
            'statuses' => GameEventService::STATUSES,
        ]);
    }
    #[Route('/admin/events/{id}/edit', name: 'app_admin_game_event_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(int $id, Request $request, GameEventService $events, GameRepository $repo): Response
    {
        $event = $repo->find(GameEvent::class, $id);
        if (!$event) throw $this->createNotFoundException('Événement introuvable.');
        // Les définitions guidées publiées conservent leur parcours et leur protection contre la réécriture.
        if (!$request->isMethod('POST') && !empty($event->parameters['guided_key'])) {
            throw $this->createAccessDeniedException('Cet événement ne peut pas être modifié par le formulaire avancé.');
        }
        $draft = [
            'name' => $event->name, 'description' => $event->description, 'type' => $event->type,
            'status' => $event->status, 'starts_at' => $event->startsAt->setTimezone(new \DateTimeZone(PlayerTime::timezone($this->getUser())))->format('Y-m-d\TH:i'),
            'ends_at' => $event->endsAt->setTimezone(new \DateTimeZone(PlayerTime::timezone($this->getUser())))->format('Y-m-d\TH:i'), 'universe_id' => $event->universe?->id ?? 0,
            'percentage' => $event->parameters['percentage'] ?? '', 'visible' => $event->visibleToPlayers,
        ];
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('game_event_edit_' . $id, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            $draft = array_replace($draft, $request->request->all(), ['visible' => $request->request->getBoolean('visible')]);
            try {
                $events->save($this->admin(), $id, PlayerTime::submitted($request, $this->getUser(), $request->request->all(), ['starts_at', 'ends_at'], original: ['starts_at' => $event->startsAt, 'ends_at' => $event->endsAt]) + ['parameters' => ['percentage' => $request->request->get('percentage')]]);
                $this->addFlash('success', 'Événement modifié.');
                return $this->redirectToRoute('app_admin_game_events');
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }
        }
        return $this->render('admin/event_form.html.twig', [
            'draft' => $draft, 'editing' => $event, 'universes' => $repo->all(Universe::class),
            'types' => GameEventService::TYPES, 'statuses' => GameEventService::STATUSES,
        ]);
    }
    #[Route('/admin/events/{id}/cancel', name: 'app_admin_game_event_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancel(int $id, Request $request, GameEventService $events): Response
    {
        if (!$this->isCsrfTokenValid('game_event_cancel_' . $id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        try {
            $events->cancel($this->admin(), $id, (string) $request->request->get('reason', ''), $request->request->getBoolean('confirmed'));
            $this->addFlash('success', 'Événement annulé.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }
        return $this->redirectToRoute('app_admin_game_events');
    }
    #[Route('/admin/events/{id}/delete', name: 'app_admin_game_event_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('game_event_delete_' . $id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        // Un ancien onglet ne possède ni motif ni confirmation du retrait. Le POST ne modifie aucun événement.
        $this->addFlash('error', 'Aucune suppression effectuée. Ouvrez « Retirer le brouillon », puis confirmez avec un motif.');
        return $this->redirectToRoute('app_admin_game_events', ['_fragment' => 'event-removal-' . $id], Response::HTTP_SEE_OTHER);
    }
    #[Route('/admin/events/{id}/retirer', name: 'app_admin_game_event_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function remove(
        int $id,
        Request $request,
        GameRepository $repo,
        \App\Service\Admin\AdminEventRemovalService $removal,
    ): Response
    {
        if (!$this->isCsrfTokenValid('game_event_remove_' . $id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $event = $repo->find(GameEvent::class, $id);
        if (!$event) {
            throw $this->createNotFoundException();
        }
        try {
            if (!$request->request->getBoolean('confirmed')) {
                throw new \DomainException('Confirmez explicitement la suppression.');
            }
            $deleted = $removal->remove($this->admin(), $event, (string) $request->request->get('reason'));
            $this->addFlash('success', $deleted ? 'Événement supprimé.' : 'Événement retiré des listes courantes. Historique conservé.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }
        return $this->redirectToRoute('app_admin_game_events');
    }

    private function admin(): Player
    {
        $user = $this->getUser();
        if (!$user instanceof Player) {
            throw $this->createAccessDeniedException();
        }
        return $user;
    }
}
