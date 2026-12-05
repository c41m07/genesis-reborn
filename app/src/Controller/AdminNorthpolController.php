<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{NorthpolEdition, Player, Universe};
use App\Repository\{AdminReadRepository, GameRepository};
use App\Service\Northpol\{NorthpolAdministration, NorthpolOutcome, NorthpolPirateWaves, NorthpolPublication, NorthpolPublicationAvailability, NorthpolPublishedCalendar};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminNorthpolController extends AbstractController
{
    private const PREVIEW = 'admin_northpol_preview';

    #[Route('/admin/events/northpol', name: 'app_admin_game_event_northpol', methods: ['GET', 'POST'])]
    public function form(Request $request, GameRepository $game, NorthpolAdministration $northpol, AdminReadRepository $reads): Response
    {
        $actor = $this->actor();
        $session = $request->getSession();
        $values = ['universeId' => $request->query->getInt('universe'), 'systemId' => 0, 'firstDay' => $request->query->getString('firstDay')];
        $status = Response::HTTP_OK;
        $published = $request->query->getBoolean('published');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::PREVIEW, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            $values = [
                'universeId' => $request->request->getInt('universe'),
                'systemId' => $request->request->getInt('system'),
                'firstDay' => $request->request->getString('firstDay'),
            ];
            try {
                $draft = $northpol->preview($actor, ...$values);
                $key = bin2hex(random_bytes(16));
                // Seul le serveur conserve le calendrier à confirmer.
                $session->set(self::PREVIEW, ['key' => $key, 'actorId' => $actor->id, 'draft' => $draft]);

                return $this->redirectToRoute('app_admin_game_event_northpol_preview', ['key' => $key], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        } elseif ($request->query->getBoolean('edit')) {
            $saved = $session->get(self::PREVIEW);
            if ($saved !== null && $saved['actorId'] === $actor->id) {
                $values = array_intersect_key($saved['draft'], $values);
            }
        }

        $universes = $game->all(Universe::class, [], ['name' => 'ASC']);
        $systems = [];
        foreach ($universes as $universe) {
            if ($universe->id === $values['universeId']) {
                $systems = $game->systems($universe);
                break;
            }
        }

        return $this->privatePage('admin/northpol_form.html.twig', $values + [
            'universes' => $universes,
            'systems' => $systems,
            'listing' => $reads->northpolEditions($values['universeId'], $request->query->getInt('page', 1), $published),
            'published' => $published,
        ], $status);
    }

    #[Route('/admin/events/northpol/apercu/{key}', name: 'app_admin_game_event_northpol_preview', requirements: ['key' => '[a-f0-9]{32}'], methods: ['GET', 'POST'])]
    public function preview(Request $request, string $key, NorthpolAdministration $northpol): Response
    {
        $actor = $this->actor();
        $session = $request->getSession();
        $saved = $session->get(self::PREVIEW);
        if ($saved === null || $saved['actorId'] !== $actor->id || !hash_equals($saved['key'], $key)) {
            throw $this->createNotFoundException('Cet aperçu a expiré.');
        }

        $status = Response::HTTP_OK;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::PREVIEW.'_'.$key, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            try {
                $northpol->saveDraft($actor, $saved['draft']);
                $session->remove(self::PREVIEW);
                $this->addFlash('success', 'Brouillon privé enregistré pour '.$saved['draft']['universeName'].'. Aucune vague n’a été programmée.');

                return $this->redirectToRoute('app_admin_game_event_northpol', ['universe' => $saved['draft']['universeId']], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
                $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            }
        }

        return $this->privatePage('admin/northpol_preview.html.twig', [
            'draft' => $saved['draft'],
            'key' => $key,
            'victoriesRequired' => NorthpolOutcome::VICTORIES_REQUIRED,
        ], $status);
    }

    #[Route('/admin/events/northpol/editions/{id}', name: 'app_admin_game_event_northpol_edition', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'POST'])]
    public function edition(
        int $id,
        Request $request,
        AdminReadRepository $reads,
        GameRepository $game,
        NorthpolPublication $publication,
        NorthpolPirateWaves $pirates,
        NorthpolAdministration $administration,
        NorthpolPublicationAvailability $availability,
        NorthpolPublishedCalendar $publishedCalendar,
    ): Response {
        $actor = $this->actor();
        $edition = $game->find(NorthpolEdition::class, $id);
        if (!$edition instanceof NorthpolEdition) {
            throw $this->createNotFoundException();
        }

        $testPublication = $availability->isTest();
        $canPublish = $availability->isEnabled($edition->universe);
        if ($request->isMethod('POST')) {
            $calendar = $request->request->getString('calendar');
            $action = $request->request->getString('action', 'publish');
            if (!in_array($action, ['publish', 'reschedule', 'move_published'], true) || ($action === 'publish' && !$canPublish)
                || !$this->isCsrfTokenValid('northpol_'.$action.'_'.$id.'_'.$calendar, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            try {
                if ($action === 'reschedule') {
                    $administration->reschedule($actor, $edition, $request->request->getString('firstDay'), $calendar);
                    $this->addFlash('success', 'Journée enregistrée. Vérifiez les douze horaires avant de publier.');
                } elseif ($action === 'move_published') {
                    $changed = $publishedCalendar->move($actor, $edition, $request->request->getString('firstDay'), $calendar);
                    $this->addFlash('success', $changed ? 'Calendrier public mis à jour. Les douze vagues sont reprogrammées.' : 'La journée reste inchangée.');
                } else {
                    $published = $publication->publish($actor, $edition, $pirates->plans(...), NorthpolPirateWaves::REWARD, $calendar);
                    $message = $testPublication
                        ? 'Édition de test publiée. Les douze vagues sont programmées.'
                        : 'Édition publiée. Les douze vagues sont programmées.';
                    $this->addFlash('success', $published ? $message : 'Cette édition est déjà publiée.');
                }
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }

            return $this->redirectToRoute('app_admin_game_event_northpol_edition', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        return $this->privatePage('admin/northpol_edition.html.twig', [
            'edition' => $edition,
            'waves' => $reads->northpolCalendar($edition),
            'testPublication' => $testPublication,
            'canPublish' => $canPublish,
            'publishedRestriction' => $edition->publishedAt !== null ? $publishedCalendar->restriction($edition) : null,
        ]);
    }

    private function actor(): Player
    {
        $user = $this->getUser();
        if (!$user instanceof Player || $user->id === null || $user->lockedAt !== null) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function privatePage(string $template, array $parameters, int $status = Response::HTTP_OK): Response
    {
        $response = $this->render($template, $parameters, new Response(status: $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
