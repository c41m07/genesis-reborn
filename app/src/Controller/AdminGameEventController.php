<?php

namespace App\Controller;

use App\Service\Player\PlayerTime;

use App\Entity\{GameEvent, Player, Universe};
use App\Repository\GameRepository;
use App\Service\Admin\{GuidedEventTextEditor, GuidedProductionBonusEditor, VoraclysMechanicsEditor};
use App\Service\Event\GameEventService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
#[IsGranted('ROLE_ADMIN')]
final class AdminGameEventController extends AbstractController
{
    public function __construct(private readonly VoraclysMechanicsEditor $voraclysMechanics) {}

    #[Route('/admin/events', name: 'app_admin_game_events', methods: ['GET', 'POST'])]
    #[Route('/admin/events/nouveau', name: 'app_admin_game_event_new', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        GameRepository $repo,
        GameEventService $events,
        \App\Repository\AdminReadRepository $reads,
        GuidedEventTextEditor $guidedEditor,
    ): Response
    {
        if ($request->attributes->get('_route') === 'app_admin_game_events' && !$request->isMethod('POST')) {
            $archived = $request->query->getBoolean('archived');
            $view = $reads->gameEvents($archived, $request->query->getInt('page', 1));
            $editable = [];
            $editableMechanics = [];
            if (!$archived) {
                foreach ($view['events'] as $event) {
                    if ($guidedEditor->canEdit($event)) {
                        $editable[$event->id] = true;
                    } elseif ($this->voraclysMechanics->canEdit($event)) {
                        $editableMechanics[$event->id] = true;
                    }
                }
            }
            return $this->render('admin/events.html.twig', $view + [
                'archived' => $archived,
                'guided_text_editable' => $editable,
                'guided_voraclys_editable' => $editableMechanics,
            ]);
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
    public function edit(int $id, Request $request, GameEventService $events, GameRepository $repo, GuidedEventTextEditor $guidedEditor, GuidedProductionBonusEditor $productionEditor): Response
    {
        $event = $repo->find(GameEvent::class, $id);
        if (!$event) throw $this->createNotFoundException('Événement introuvable.');
        if (!empty($event->parameters['guided_key'])) {
            return $this->editGuidedText($event, $request, $guidedEditor, $productionEditor);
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

    private function editGuidedText(GameEvent $event, Request $request, GuidedEventTextEditor $editor, GuidedProductionBonusEditor $productionEditor): Response
    {
        if (!$editor->canEdit($event)) {
            throw $this->createAccessDeniedException('Le texte de cet événement guidé n’est pas modifiable.');
        }

        $draft = ['name' => $event->name, 'description' => $event->description];
        $revision = $editor->revision($event);
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('game_event_text_edit_'.$event->id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            $draft = [
                'name' => $request->request->getString('name'),
                'description' => $request->request->getString('description'),
            ];
            $revision = $request->request->getString('text_revision');
            try {
                $changed = $editor->edit($this->admin(), $event, $revision, $draft['name'], $draft['description']);
                $this->addFlash('success', $changed ? 'Texte de l’événement modifié.' : 'Le texte de l’événement est inchangé.');
                return $this->redirectToRoute('app_admin_game_events', status: Response::HTTP_SEE_OTHER);
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        return $this->renderGuidedEdit($event, $draft, $revision, $productionEditor, [], $status);
    }

    #[Route('/admin/events/{id}/bonus', name: 'app_admin_game_event_bonus_edit', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function editGuidedBonus(int $id, Request $request, GameRepository $repo, GuidedEventTextEditor $textEditor, GuidedProductionBonusEditor $editor): Response
    {
        $event = $repo->find(GameEvent::class, $id);
        if (!$event instanceof GameEvent) {
            throw $this->createNotFoundException('Événement introuvable.');
        }
        if (!$editor->canEdit($event) || !$this->isCsrfTokenValid('game_event_bonus_edit_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Action indisponible ou formulaire expiré.');
        }

        $actor = $this->admin();
        $draft = [
            'percentage' => $request->request->getString('percentage'),
            'ends_at' => $request->request->getString('ends_at'),
            'reason' => $request->request->getString('reason'),
            'revision' => $request->request->getString('bonus_revision'),
        ];
        try {
            if ($request->request->getString('time_basis') === '') {
                throw new \DomainException('Rouvrez le formulaire pour afficher les heures dans votre fuseau.');
            }
            $canonical = PlayerTime::submitted($request, $actor, $draft, ['ends_at'], original: ['ends_at' => $event->endsAt]);
            $changed = $editor->edit($actor, $event, $draft['revision'], $draft['percentage'], $canonical['ends_at'],
                $draft['reason'], $request->request->getBoolean('confirmed'));
            $this->addFlash('success', $changed ? 'Bonus de production modifié.' : 'Le bonus est inchangé.');
            return $this->redirectToRoute('app_admin_game_events', status: Response::HTTP_SEE_OTHER);
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->renderGuidedEdit($event, ['name' => $event->name, 'description' => $event->description],
            $textEditor->revision($event), $editor, $draft, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function renderGuidedEdit(
        GameEvent $event, array $text, string $textRevision, GuidedProductionBonusEditor $editor, array $bonus, int $status,
    ): Response {
        $editable = $editor->canEdit($event);
        if ($editable) {
            $zone = new \DateTimeZone(PlayerTime::timezone($this->getUser()));
            $bonus += [
                'revision' => $editor->revision($event),
                'percentage' => $event->parameters['percentage'],
                'ends_at' => $event->endsAt->setTimezone($zone)->format('Y-m-d\TH:i'),
                'reason' => '',
            ];
        }

        return $this->render('admin/event_form.html.twig', [
            'editing' => $event, 'draft' => $text,
            'guided_text_revision' => $textRevision,
            'guided_max_name' => GuidedEventTextEditor::MAX_NAME,
            'guided_max_description' => GuidedEventTextEditor::MAX_DESCRIPTION,
            'guided_bonus' => $editable ? $bonus : null,
            'guided_voraclys' => $this->voraclysMechanics->canEdit($event),
        ], new Response(status: $status));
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
