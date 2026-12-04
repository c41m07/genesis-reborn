<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{AdventEdition, Player};
use App\Service\Advent\{AdventFutureOffers, AdventGifts};
use App\Service\Catalog\GameCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminAdventOffersController extends AbstractController
{
    private const PREVIEW = 'admin_advent_future_offer';

    #[Route('/admin/events/avent/saison/{id}/cadeaux', name: 'app_admin_advent_offers', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(AdventEdition $edition, AdventFutureOffers $offers): Response
    {
        return $this->privateResponse('admin/advent_offers.html.twig', [
            'edition' => $edition,
            'doors' => $offers->editableDoors($edition),
        ]);
    }

    #[Route('/admin/events/avent/saison/{id}/cadeaux/{day}', name: 'app_admin_advent_offer', requirements: ['id' => '\d+', 'day' => '[1-9]|1\d|2[0-4]'], methods: ['GET', 'POST'])]
    public function form(Request $request, AdventEdition $edition, int $day, AdventFutureOffers $offers): Response
    {
        $doors = $offers->editableDoors($edition);
        if (!isset($doors[$day])) {
            throw $this->createNotFoundException('Cette porte n’est plus modifiable.');
        }

        $values = [];
        $reason = '';
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::PREVIEW.'_'.$edition->id.'_'.$day, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            $values = $request->request->all('values');
            $reason = $request->request->getString('reason');
            try {
                $draft = $offers->prepare($edition, $day, $values, $reason);
                $key = bin2hex(random_bytes(16));
                $request->getSession()->set(self::PREVIEW, ['key' => $key, 'draft' => $draft]);

                return $this->redirectToRoute('app_admin_advent_offer_preview', ['id' => $edition->id, 'day' => $day, 'key' => $key], Response::HTTP_SEE_OTHER);
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }
        }

        return $this->privateResponse('admin/advent_offer_form.html.twig', [
            'edition' => $edition,
            'day' => $day,
            'opensAt' => $doors[$day],
            'fields' => $offers->fields($edition, $day),
            'values' => array_filter($values, 'is_scalar'),
            'reason' => $reason,
        ], $request->isMethod('POST') ? 422 : 200);
    }

    #[Route('/admin/events/avent/saison/{id}/cadeaux/{day}/apercu/{key}', name: 'app_admin_advent_offer_preview', requirements: ['id' => '\d+', 'day' => '[1-9]|1\d|2[0-4]', 'key' => '[a-f0-9]{32}'], methods: ['GET', 'POST'])]
    public function preview(Request $request, AdventEdition $edition, int $day, string $key, AdventFutureOffers $offers, GameCatalog $catalog): Response
    {
        $saved = $request->getSession()->get(self::PREVIEW);
        if (!isset($saved['draft']) || $saved['draft']['edition'] !== $edition->id || $saved['draft']['day'] !== $day || !hash_equals($saved['key'], $key)) {
            throw $this->createNotFoundException('Cet aperçu a expiré.');
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::PREVIEW.'_confirm_'.$key, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            $actor = $this->getUser();
            if (!$actor instanceof Player) {
                throw $this->createAccessDeniedException();
            }
            $request->getSession()->remove(self::PREVIEW);
            try {
                $offers->edit($actor, $edition, $saved['draft']);
                $this->addFlash('success', 'Cadeaux de la porte '.$day.' modifiés pour la saison '.$edition->season.'.');
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }

            return $this->redirectToRoute('app_admin_advent_offers', ['id' => $edition->id], Response::HTTP_SEE_OTHER);
        }

        return $this->privateResponse('admin/advent_offer_preview.html.twig', [
            'edition' => $edition,
            'day' => $day,
            'draft' => $saved['draft'],
            'key' => $key,
            'brackets' => AdventFutureOffers::BRACKETS,
            'resources' => AdventGifts::RESOURCES,
            'ships' => $catalog->all('ships'),
        ]);
    }

    private function privateResponse(string $template, array $context, int $status = 200): Response
    {
        $response = $this->render($template, $context, new Response(status: $status));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
