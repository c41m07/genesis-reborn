<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{GameEvent, Player};
use App\Repository\GameRepository;
use App\Service\Admin\{GuidedEventTextEditor, VoraclysMechanicsEditor};
use App\Service\Player\PlayerTime;
use App\Service\Voraclys\VoraclysRules;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminVoraclysMechanicsController extends AbstractController
{
    private const SESSION_KEY = 'voraclys_mechanics_preview';

    #[Route('/admin/events/{id}/voraclys', name: 'app_admin_voraclys_mechanics', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request, GameRepository $game, VoraclysMechanicsEditor $editor, GuidedEventTextEditor $textEditor): Response
    {
        $event = $game->find(GameEvent::class, $id);
        $actor = $this->getUser();
        if (!$event instanceof GameEvent || !$editor->canEdit($event)) {
            throw $this->createNotFoundException('Cette apparition n’est plus modifiable.');
        }
        if (!$actor instanceof Player || $actor->id === null || $actor->lockedAt !== null) {
            throw $this->createAccessDeniedException();
        }

        $session = $request->getSession();
        $draft = [];
        $review = null;
        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if ($request->request->getString('action') === 'confirm') {
                $saved = $session->get(self::SESSION_KEY);
                $key = $request->request->getString('preview');
                if (!is_array($saved) || $saved['id'] !== $id || $saved['actor'] !== $actor->id || !hash_equals($saved['key'], $key)
                    || !$this->isCsrfTokenValid('voraclys_confirm_'.$id.'_'.$key, $request->request->getString('_token'))
                    || !$request->request->getBoolean('confirmed')) {
                    throw $this->createAccessDeniedException('Aperçu expiré ou confirmation manquante.');
                }

                $session->remove(self::SESSION_KEY);
                try {
                    $editor->confirm($actor, $event, $saved['input'], $saved['plan']);
                    $this->addFlash('success', match ($saved['plan']['mode']) {
                        'next' => 'Nouveaux réglages enregistrés pour la prochaine patrouille.',
                        'cancel_next' => 'Modification de la prochaine patrouille annulée.',
                        default => 'Réglages de cette apparition mis à jour.',
                    });

                    return $textEditor->canEdit($event)
                        ? $this->redirectToRoute('app_admin_game_event_edit', ['id' => $id], Response::HTTP_SEE_OTHER)
                        : $this->redirectToRoute('app_admin_game_events', status: Response::HTTP_SEE_OTHER);
                } catch (\DomainException $error) {
                    $this->addFlash('error', $error->getMessage());

                    // En cas de conflit, la relecture recharge aussi l’apparition et ses droits.
                    return $this->redirectToRoute('app_admin_voraclys_mechanics', ['id' => $id], Response::HTTP_SEE_OTHER);
                }
            }

            if (!$this->isCsrfTokenValid('voraclys_preview_'.$id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }

            $session->remove(self::SESSION_KEY);
            $draft = [
                'revision' => $request->request->getString('revision'),
                'mode' => $request->request->getString('mode'),
                'basis' => $request->request->getString('basis'),
                'health' => $request->request->getString('health'),
                'reason' => $request->request->getString('reason'),
                'change_calendar' => $request->request->getBoolean('change_calendar'),
                'starts_at' => $request->request->getString('starts_at'),
                'ends_at' => $request->request->getString('ends_at'),
                'coordinates' => $request->request->getString('coordinates'),
                'rules' => $this->ruleInputs($request->request->all('rules')),
            ];
            try {
                if ($draft['change_calendar'] && $request->request->getString('time_basis') === '') {
                    throw new \DomainException('Rouvrez le formulaire pour afficher les heures dans votre fuseau.');
                }
                $input = $draft['change_calendar'] ? PlayerTime::submitted($request, $actor, $draft, ['starts_at', 'ends_at'],
                    original: ['starts_at' => $event->startsAt, 'ends_at' => $event->endsAt]) : $draft;
                $plan = $editor->preview($actor, $event, $input);
                $key = bin2hex(random_bytes(16));
                $session->set(self::SESSION_KEY, ['id' => $id, 'actor' => $actor->id, 'key' => $key, 'input' => $input, 'plan' => $plan]);
                $review = ['key' => $key, 'plan' => $plan];
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        $view = $editor->view($event);
        $zone = new \DateTimeZone(PlayerTime::timezone($actor));
        $draft += [
            'starts_at' => $event->startsAt->setTimezone($zone)->format('Y-m-d\TH:i'),
            'ends_at' => $event->endsAt->setTimezone($zone)->format('Y-m-d\TH:i'),
            'coordinates' => $view['coordinates'],
            'rules' => $view['rules'],
        ];
        $response = $this->render('admin/voraclys_mechanics.html.twig', [
            'editing' => $event, 'view' => $view, 'draft' => $draft, 'review' => $review,
            'text_editable' => $textEditor->canEdit($event),
            'fields' => VoraclysRules::FIELDS + VoraclysRules::EXTRA_FIELDS,
            'choices' => VoraclysRules::CHOICES, 'ruleDescriptions' => VoraclysRules::DESCRIPTIONS, 'resources' => VoraclysRules::PARASITE_RESOURCES,
        ], new Response(status: $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /** Écarte les champs inconnus et les valeurs non scalaires avant de réafficher le formulaire. */
    private function ruleInputs(array $input): array
    {
        $allowed = VoraclysRules::FIELDS + VoraclysRules::EXTRA_FIELDS + VoraclysRules::CHOICES + ['recovery_percent_per_hour' => true];
        foreach (array_keys(VoraclysRules::PARASITE_RESOURCES) as $resource) {
            $allowed['parasite_'.$resource.'_hour'] = true;
        }

        return array_filter(array_intersect_key($input, $allowed), 'is_string');
    }
}
