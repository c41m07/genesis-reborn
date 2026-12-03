<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{GameEvent, Planet};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Player\PreferencesService;
use App\Service\Universe\UniverseContext;
use App\Service\Voraclys\{VoraclysColonyActions, VoraclysRules};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class VoraclysColonyController extends AbstractController
{
    #[Route('/planetes/{id}/voraclys/{event}', name: 'app_voraclys_colony', requirements: ['id' => '\d+', 'event' => '\d+'], methods: ['GET', 'POST'])]
    public function show(int $id, int $event, Request $request, UniverseContext $context, GameRepository $repo,
        VoraclysColonyActions $actions, PreferencesService $preferences, GameCatalog $catalog): Response
    {
        $member = $context->membership();
        $planet = $repo->find(Planet::class, $id);
        $appearance = $repo->find(GameEvent::class, $event);
        if (!$planet || !$appearance || !$actions->visible($member, $appearance, $planet)) {
            throw $this->createNotFoundException('Chantier inaccessible.');
        }
        $token = 'voraclys-colony-'.$member->id.'-'.$event.'-'.$planet->acquisitionKey();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid($token, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez la situation de la colonie.');
            }
            try {
                $actions->act($member, $appearance, $planet, $request->request->getString('action'),
                    $request->request->getString('request_key'), $request->request->getString('selection', 'metal'),
                    $request->request->getInt('fleet'));
                $this->addFlash('success', 'Ordre pris en compte.');
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }
            if (!isset($planet->voraclysDamage[$event])) {
                return $this->redirectToRoute('app_colony', ['id' => $id], Response::HTTP_SEE_OTHER);
            }
            return $this->redirectToRoute('app_voraclys_colony', ['id' => $id, 'event' => $event], Response::HTTP_SEE_OTHER);
        }
        $state = $planet->voraclysDamage[$event];
        $marked = $state['marked'] ?? null;
        return $this->render('voraclys/colony.html.twig', [
            'planet' => $planet, 'appearance' => $appearance, 'membership' => $member,
            'own' => $member->id === $planet->owner->id, 'state' => $state, 'choices' => VoraclysRules::CHOICES,
            'zone' => $preferences->for($member->player)['timezone'], 'resources' => $catalog->rules()['resources'],
            'marked' => $marked ? ($catalog->forUniverse($member->universe)['catalog']['buildings'][$marked]['label'] ?? $catalog->displayLabel($marked)) : null,
            'shipments' => $actions->shipments($member, $planet, $state),
            'csrf_name' => $token, 'request_key' => bin2hex(random_bytes(16)),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
}
