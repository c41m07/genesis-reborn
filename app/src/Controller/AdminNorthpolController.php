<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Player, Universe};
use App\Repository\GameRepository;
use App\Service\Northpol\{NorthpolAdministration, NorthpolOutcome};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminNorthpolController extends AbstractController
{
    private const PREVIEW = 'admin_northpol_preview';

    #[Route('/admin/events/northpol', name: 'app_admin_game_event_northpol', methods: ['GET', 'POST'])]
    public function form(Request $request, GameRepository $game, NorthpolAdministration $northpol): Response
    {
        $actor = $this->actor();
        $session = $request->getSession();
        $values = ['universeId' => $request->query->getInt('universe'), 'systemId' => 0, 'firstDay' => $request->query->getString('firstDay')];
        $status = Response::HTTP_OK;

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

    private function actor(): Player
    {
        $user = $this->getUser();
        if (!$user instanceof Player || $user->id === null || $user->lockedAt !== null) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function privatePage(string $template, array $parameters, int $status): Response
    {
        $response = $this->render($template, $parameters, new Response(status: $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
