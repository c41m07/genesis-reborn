<?php

namespace App\Controller;

use App\Entity\{Fleet, Planet, PlayerUniverse, SolarSystem};
use App\Repository\GameRepository;
use App\Service\Universe\UniverseContext;
use App\Service\Fleet\{DestinationCatalogue, FleetReviewChanged, FleetService};
use App\Service\Player\{FirstStepRewardPolicy, PreferencesService};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\EmpireView;
use App\Service\Guild\{GuildJumpLink, GuildJumpView};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class FleetController extends AbstractController
{
    private const DEPARTURE_QUOTES = 'fleet_departure_quotes';

    #[Route('/flottes', name: 'app_fleets', defaults: ['fleet_page' => 'missions'], methods: ['GET'])]
    #[Route('/flottes/preparer', name: 'app_fleet_prepare', defaults: ['fleet_page' => 'prepare'], methods: ['GET'])]
    #[Route('/flottes/orbites', name: 'app_fleet_orbits', defaults: ['fleet_page' => 'orbits'], methods: ['GET'])]
    #[Route('/flottes/quai', name: 'app_fleet_holds', defaults: ['fleet_page' => 'holds'], methods: ['GET'])]
    public function index(
        Request $request,
        UniverseContext $context,
        \App\Service\Queue\QueueService $queues,
        \App\Service\Fleet\FleetPageView $view,
        \App\Service\Colony\GameShell $shell,
        \App\Service\Colony\LiveRegionResponse $liveResponses,
        GuildJumpLink $jumps,
        GuildJumpView $jumpView,
        GameRepository $repo,
    ): Response
    {
        $member = $context->membership();
        $page = $request->attributes->getString('fleet_page');
        // Les liens de carte et de composition déjà diffusés gardent leurs paramètres de préparation.
        if ($page === 'missions' && array_intersect(['mission', 'system', 'planet', 'composition'], array_keys($request->query->all()))) {
            return $this->redirectToRoute('app_fleet_prepare', $request->query->all());
        }
        if ($page === 'missions' && $request->query->has('colony')) {
            return $this->redirectToRoute('app_fleet_orbits', $request->query->all());
        }
        $queues->synchronizeForView($member);
        $empire = new EmpireView($repo, $member);
        $parameters = [
            'mission' => $request->query->getString('mission', 'explore'), 'system' => $request->query->getInt('system'),
            'planet' => $request->query->getInt('planet'), 'composition' => $request->query->getInt('composition'),
            'origin' => $request->query->getInt('origin'), 'confirmation' => $request->query->getString('confirmation'),
            'adjust' => $request->query->getBoolean('adjust'), 'page' => $request->query->getInt('page', 1),
            'colony' => $request->query->getInt('colony'), 'focus' => $request->query->getInt('fleet'),
            'tutorial_spy' => $request->query->getBoolean('tutorial'),
        ];
        try {
            $data = $view->prepare($member, (int) $request->getSession()->get('selected_planet_'.$member->id, 0), $page, $parameters, $empire);
        } catch (\DomainException $error) {
            $returnTo = $request->query->getString('return_to');
            if ($page === 'prepare' && $parameters['mission'] === 'attack' && in_array($returnTo, ['app_map', 'app_map_v2'], true)) {
                $this->addFlash('error', $error->getMessage());
                return $this->redirectToRoute($returnTo, ['galaxy' => $request->query->getInt('galaxy'), 'system' => $parameters['system'], 'colony' => $parameters['origin']]);
            }
            throw $this->createNotFoundException($error->getMessage());
        }
        if (isset($data['composition_review'])) {
            $this->addFlash('error', 'Les disponibilités ou la composition ont changé. Vérifiez les quantités avant de charger.');
            return $this->redirectToRoute('app_fleet_composition_load', $data['composition_review']);
        }
        $data['jump_origins'] = [];
        if ($page === 'prepare' && !$parameters['tutorial_spy']) {
            foreach ($data['idle'] as $entry) {
                $origin = $entry['fleet']->homePlanet;
                $data['jump_origins'][$origin->id] = $jumps->originEquipped($member, $origin);
            }
        }
        if ($page === 'holds') {
            $data['jump_instability'] = $data['fleet_planet'] instanceof Planet
                ? $jumpView->personalInstability($member, $data['fleet_planet']) : null;
        }
        $data['chrome'] = $shell->get($this->getUser(), $data['fleet_planet'], rememberSelection: false, view: $empire);
        if ($request->headers->get('X-Genesis-Live') === '1' && $request->getPreferredFormat() === 'json') {
            $data['section'] = 'overview';
            $data['preferences'] = array_replace(PreferencesService::DEFAULTS, $this->getUser()->preferences);
            $templates = [
                'colony-selector' => 'ui/colony_selector.html.twig', 'resources' => 'ui/resource_strip.html.twig',
                'fleet-counts' => 'fleet/_counts.html.twig',
            ];
            // Chaque actualisation ne produit que les fragments présents sur cette destination.
            $templates += match ($page) {
                'prepare' => ['available-fleets' => 'fleet/_available.html.twig', 'mission-summary' => 'fleet/_mission_summary.html.twig'],
                'missions' => ['active-flights' => 'ui/flights.html.twig', 'mission-pagination' => 'fleet/_pagination.html.twig'],
                'orbits' => ['orbit-requests' => 'ui/orbit_requests.html.twig'],
                'holds' => ['fleet-holds' => 'fleet/_dock.html.twig', 'fleet-jump-instability' => 'fleet/_jump_instability.html.twig'],
                default => [],
            };
            $regions = [];
            foreach ($templates as $name => $template) {
                $regions[$name] = $this->renderView($template, $data);
            }
            return $liveResponses->create($request, $regions);
        }
        if ($data['fleet_planet']) {
            $request->getSession()->set('selected_planet_'.$member->id, $data['fleet_planet']->id);
        }
        return $this->render('fleet/index.html.twig', $data, new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
    #[Route('/flottes/empire', name: 'app_fleet_empire', methods: ['GET'])]
    public function empire(): Response
    {
        return $this->redirectToRoute('app_planets_fleet', [], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route('/flottes/destinations', name: 'app_fleet_destinations', methods: ['GET'])]
    public function destinations(Request $request, UniverseContext $context, DestinationCatalogue $destinations): Response
    {
        $membership = $context->membership();
        try {
            $data = $destinations->choices(
                $membership,
                $request->query->getString('mission', 'explore'),
                $request->query->has('q') ? $request->query->getString('q') : null,
                tutorialSpy: $request->query->getBoolean('tutorial_spy'),
            );
            return $this->json($data, 200, ['Cache-Control' => 'private, no-store']);
        } catch (\DomainException $error) {
            return $this->json(['error' => $error->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        }
    }
    #[Route('/flottes/mission-rapide', name: 'app_fleet_quick_send', methods: ['POST'])]
    public function quickSend(
        Request $request,
        UniverseContext $context,
        GameRepository $repo,
        FleetService $service,
        PreferencesService $preferences,
        GameCatalog $catalog,
    ): Response
    {
        $membership = $context->membership();
        $mission = (string) $request->request->get('mission', '');
        $targetId = filter_var($request->request->get('target'), FILTER_VALIDATE_INT);
        if (!in_array($mission, ['explore', 'spy', 'colonize'], true) || $targetId === false || $targetId < 1) {
            throw $this->createNotFoundException('Mission directe invalide.');
        }
        if (!$this->isCsrfTokenValid('map-mission-' . $mission . '-' . $targetId, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $system = $mission === 'explore' ? $repo->find(SolarSystem::class, $targetId) : null;
        $planet = $mission === 'explore' ? null : $repo->find(Planet::class, $targetId);
        $destinationSystem = $system ?? $planet?->solarSystem;
        try {
            $origin = $repo->find(Planet::class, (int) $request->request->get('origin'));
            if (!$origin instanceof Planet || $origin->owner?->id !== $membership->id) {
                throw new \DomainException('Planète de départ inaccessible.');
            }
            if (!$destinationSystem || $destinationSystem->galaxy->universe->id !== $membership->universe->id) {
                throw new \DomainException('Destination inaccessible.');
            }
            $remote = $destinationSystem->galaxy->id !== $origin->solarSystem->galaxy->id;
            if ($remote && $mission !== 'explore') {
                if ($mission === 'spy') {
                    throw new \DomainException('Cette mission ne peut pas emprunter de corridor intergalactique.');
                }
                // La colonisation distante conserve sa confirmation dans le préparateur.
                return $this->redirectToRoute('app_fleet_prepare', [
                    'mission' => $mission,
                    'origin' => $origin->id,
                    'planet' => $targetId,
                ], Response::HTTP_SEE_OTHER);
            }
            // Un ancien formulaire ouvert avant la mise à jour demandait le rang basique.
            $tier = $request->request->getString('ship_tier', 'basic');
            if (!in_array($tier, GameCatalog::TIERS, true)) {
                throw new \DomainException('Rang de vaisseau invalide.');
            }
            $shipSlug = $mission === 'colonize' ? 'colony_ship' : 'probe';
            $ranks = $mission === 'spy' ? $this->quickProbeRanks($request, $tier) : [$tier => 1];
            $composition = [$shipSlug => $ranks];
            $savedPreferences = $preferences->for($membership->player);
            $defaultSpeed = match ($mission) {
                'spy' => (float) $savedPreferences['galaxySpySpeed'],
                'colonize' => (float) $savedPreferences['galaxyColonizeSpeed'],
                default => 1.0,
            };
            // Le clic confirme une seule sonde. Le départ contrôle à nouveau le devis et sa signature sous verrou.
            $review = $remote ? $service->preview($membership, $origin, $mission, $targetId, $composition, $defaultSpeed) : null;
            $service->send(
                $membership,
                $origin,
                $mission,
                $targetId,
                $composition,
                $defaultSpeed,
                [],
                (string) $request->request->get('request_key'),
                requireExactComposition: true,
                departureReview: $review,
            );
            $shipLabel = $catalog->getTierForUniverse($membership->universe, 'ships', $shipSlug, array_key_first($ranks))['label'];
            $this->addFlash('success', match ($mission) {
                'explore' => $shipLabel . ' envoyée en exploration.',
                'spy' => array_sum($ranks) === 1 ? $shipLabel . ' envoyée en espionnage.' : array_sum($ranks) . ' sondes envoyées en espionnage.',
                'colonize' => $shipLabel . ' envoyé.',
            });
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        $redirectSystem = $destinationSystem && $destinationSystem->galaxy->universe->id === $membership->universe->id ? $destinationSystem : null;
        $parameters = $redirectSystem ? ['galaxy' => $redirectSystem->galaxy->id, 'system' => $redirectSystem->id] : [];
        $returnRoute = (string) $request->request->get('return_to', 'app_map');
        if (!in_array($returnRoute, ['app_map', 'app_map_v2'], true)) {
            $returnRoute = 'app_map';
        }
        return $this->redirectToRoute($returnRoute, $parameters);
    }

    /** @return array<string, int> */
    private function quickProbeRanks(Request $request, string $legacyTier): array
    {
        // Un formulaire ouvert avant le tableau des rangs contient une seule quantité.
        $submitted = $request->request->all()['probes'] ?? [$legacyTier => $request->request->get('probe_quantity')];
        if (!is_array($submitted) || array_diff(array_keys($submitted), GameCatalog::TIERS)) {
            throw new \DomainException('Rang de sonde invalide.');
        }
        $ranks = [];
        foreach ($submitted as $tier => $raw) {
            $quantity = $raw === '' ? 0 : filter_var($raw, FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity < 0 || $quantity > FleetService::QUICK_SPY_LIMIT) {
                throw new \DomainException('Quantité de sondes invalide.');
            }
            if ($quantity > 0) {
                $ranks[$tier] = $quantity;
            }
        }
        if (!$ranks || array_sum($ranks) > FleetService::QUICK_SPY_LIMIT) {
            throw new \DomainException(sprintf('Choisissez entre 1 et %d sondes au total.', FleetService::QUICK_SPY_LIMIT));
        }
        return $ranks;
    }

    #[Route('/flottes/estimer', name: 'app_fleet_preview', methods: ['POST'])]
    public function preview(
        Request $request,
        UniverseContext $context,
        GameRepository $repo,
        FleetService $service,
        DestinationCatalogue $destinations,
        \App\Service\Fleet\FleetWatch $watch,
    ): Response
    {
        if (!$this->isCsrfTokenValid('fleet', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        try {
            $m = $context->membership();
            $origin = $repo->find(Planet::class, (int) $request->request->get('origin'));
            if (!$origin || $origin->owner?->id !== $m->id) {
                throw new \DomainException('Origine inaccessible.');
            }
            $mission = (string) $request->request->get('mission');
            $ratio = filter_var($request->request->get('ratio'), FILTER_VALIDATE_FLOAT);
            if ($ratio === false) {
                throw new \DomainException('Vitesse invalide.');
            }
            $orbitHours = 0.0;
            if ($mission === 'orbit') {
                $orbitHours = filter_var($request->request->get('orbit_hours', 0), FILTER_VALIDATE_FLOAT);
                if ($orbitHours === false) {
                    throw new \DomainException('Durée d’orbite invalide.');
                }
            }
            $mode = (string) $request->request->get('destination_mode', 'custom');
            $destination = $destinations->resolve(
                $m,
                $mission,
                $mode,
                (string) $request->request->get('coordinates', ''),
                $request->request->get($mode . '_destination')
            );
            $jump = !$request->request->getBoolean('tutorial_spy') && $request->request->getBoolean('jump_point');
            $ships = $request->request->all('ships');
            $cargo = $request->request->all('cargo');
            $result = $service->preview(
                $m,
                $origin,
                $mission,
                (int) $destination->id,
                $ships,
                $ratio,
                $cargo,
                $orbitHours,
                jumpPoint: $jump,
                conquestOrder: self::conquestOrder($request, $mission),
            );
            if ($request->request->getBoolean('tutorial_spy')) {
                FirstStepRewardPolicy::assertSpyQuote($mission, $destination, $result['composition'], $result['ship_adjusted']);
            }
            if ($request->request->getBoolean('require_exact_composition') && $result['ship_adjusted']) {
                throw new \DomainException('La composition n’est plus disponible exactement. Modifiez vos quantités ou vérifiez à nouveau la composition enregistrée.');
            }
            if ($mission === 'defend' && $request->request->getInt('menace') > 0) {
                foreach ($watch->active($m) as $alert) {
                    if ($alert['flight'] === $request->request->getInt('menace') && $alert['planet'] === $destination->id) {
                        $result['threat_impact'] = $alert['arrival'];
                        break;
                    }
                }
            }
            if ($jump) {
                // Le trajet normal reste une estimation ; seul le mode choisi est envoyé.
                try {
                    $ordinary = $service->preview($m, $origin, $mission, (int) $destination->id, $ships, $ratio, $cargo, $orbitHours, conquestOrder: self::conquestOrder($request, $mission));
                    $result['ordinary_route'] = array_intersect_key($ordinary, array_flip(['seconds', 'total_fuel', 'freight_capacity']));
                } catch (\DomainException) {
                    $result['ordinary_route'] = null;
                }
            }
            $key = $request->request->getString('request_key');
            if (preg_match('/^[a-f0-9]{32}$/D', $key)) {
                $scope = self::departureScope($m->id, $origin->id, (int) $destination->id, $mission, $ratio, $orbitHours, $jump, $request, $key);
                $quoteKey = $this->rememberDepartureQuote($request, $scope, $result);
                if ($result['fuel_missing'] <= 0.000001) {
                    $result['departure_quote'] = $quoteKey;
                }
            }

            return $this->json($result, 200, ['Cache-Control' => 'private, no-store']);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        }
    }
    #[Route('/flottes/orbite/{id}/repondre', name: 'app_orbit_decision', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function orbitDecision(
        int $id,
        Request $request,
        UniverseContext $context,
        FleetService $service,
    ): Response
    {
        if (!$this->isCsrfTokenValid('orbit-' . $id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $decision = (string) $request->request->get('decision');
        if (!in_array($decision, ['accept', 'reject'], true)) {
            throw $this->createNotFoundException();
        }
        try {
            $service->decideOrbit($context->membership(), $id, $decision === 'accept', (string) $request->request->get('request_key', ''));
            $this->addFlash('success', $decision === 'accept' ? 'Demande d’orbite acceptée.' : 'Demande d’orbite refusée.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        return $this->redirectToRoute('app_fleet_orbits');
    }
    #[Route('/flottes/envoyer', name: 'app_fleet_send', methods: ['POST'])]
    public function send(
        Request $request,
        UniverseContext $context,
        GameRepository $repo,
        FleetService $service,
        DestinationCatalogue $destinations,
        GameCatalog $catalog,
    ): Response
    {
        if (!$this->isCsrfTokenValid('fleet', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $m = $context->membership();
        $quoteKey = $request->request->getString('departure_quote');
        $offer = $this->departureQuote($request, $quoteKey, $m->id);
        try {
            // Le formulaire sans JavaScript ne soumet que la référence du devis.
            if ($request->request->getBoolean('review_only')) {
                if ($offer === null) {
                    throw new \DomainException('Ce devis a expiré. Préparez à nouveau la flotte.');
                }

                return $this->launchReviewedDeparture($request, $service, $repo, $m, $quoteKey, $offer);
            }

            $origin = $repo->find(Planet::class, (int) $request->request->get('origin'));
            if (!$origin || $origin->owner?->id !== $m->id) {
                throw new \DomainException('Origine inaccessible.');
            }
            $mission = (string) $request->request->get('mission');
            $mode = (string) $request->request->get('destination_mode', 'custom');
            $destination = $destinations->resolve(
                $m,
                $mission,
                $mode,
                (string) $request->request->get('coordinates', ''),
                $request->request->get($mode . '_destination')
            );
            $target = (int) $destination->id;
            $ratio = filter_var($request->request->get('ratio'), FILTER_VALIDATE_FLOAT);
            if ($ratio === false) {
                throw new \DomainException('Vitesse invalide.');
            }
            $orbitHours = 0.0;
            if ($mission === 'orbit') {
                $orbitHours = filter_var($request->request->get('orbit_hours', 0), FILTER_VALIDATE_FLOAT);
                if ($orbitHours === false) {
                    throw new \DomainException('Durée d’orbite invalide.');
                }
            }
            $key = $request->request->getString('request_key');
            if (!preg_match('/^[a-f0-9]{32}$/D', $key)) {
                throw new \DomainException('Identifiant de requête invalide.');
            }
            $ships = $request->request->all('ships');
            $cargo = $request->request->all('cargo');
            $jump = !$request->request->getBoolean('tutorial_spy') && $request->request->getBoolean('jump_point');
            $scope = self::departureScope($m->id, $origin->id, $target, $mission, $ratio, $orbitHours, $jump, $request, $key);
            if ($offer === null || $offer['scope'] !== $scope) {
                // Sans JavaScript (ou devis périmé), aucun ordre sans afficher un premier devis réel.
                return $this->renderDepartureReview($request, $service, $repo, $catalog, $m, $origin, $scope, $ships, $cargo);
            }

            return $this->launchReviewedDeparture($request, $service, $repo, $m, $quoteKey, $offer, $ships, $cargo);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        return $this->redirectToRoute('app_fleet_prepare', array_filter([
            'mission' => $request->request->getString('mission', 'explore'),
            'tutorial' => $request->request->getBoolean('tutorial_spy') ? 1 : null,
        ]));
    }

    #[Route('/flottes/devis/{key}', name: 'app_fleet_quote_review', requirements: ['key' => '[a-f0-9]{32}'], methods: ['GET'])]
    public function refreshDepartureQuote(Request $request, string $key, UniverseContext $context, GameRepository $repo, FleetService $service, GameCatalog $catalog): Response
    {
        $member = $context->membership();
        $offer = $this->departureQuote($request, $key, $member->id);
        if ($offer === null) {
            throw $this->createNotFoundException('Ce devis n’est plus disponible.');
        }
        try {
            $scope = $offer['scope'];
            $origin = $repo->find(Planet::class, $scope['origin']);
            if (!$origin instanceof Planet || $origin->owner?->id !== $member->id) {
                throw new \DomainException('Origine inaccessible.');
            }

            return $this->renderDepartureReview($request, $service, $repo, $catalog, $member, $origin, $scope, $offer['review']['composition'], $offer['review']['freight']);
        } catch (\DomainException $failure) {
            $this->addFlash('error', $failure->getMessage());

            return $this->redirectToRoute('app_fleet_prepare', ['mission' => $offer['scope']['mission']]);
        }
    }

    private function renderDepartureReview(
        Request $request, FleetService $service, GameRepository $repo, GameCatalog $catalog, PlayerUniverse $member,
        Planet $origin, array $scope, array $ships, array $cargo,
    ): Response {
        $quote = $service->preview(
            $member, $origin, $scope['mission'], $scope['target'], $ships, $scope['ratio'], $cargo, $scope['orbit'], jumpPoint: $scope['jump'], conquestOrder: $scope['conquestOrder'] ?? 'colonize',
        );
        if ($scope['exact'] && $quote['ship_adjusted']) {
            throw new \DomainException('La composition n’est plus disponible exactement. Vérifiez à nouveau les quantités avant envoi.');
        }
        $destination = $repo->find($scope['mission'] === 'explore' ? SolarSystem::class : Planet::class, $scope['target']);
        if (!$destination instanceof Planet && !$destination instanceof SolarSystem) {
            throw new \DomainException('Destination inaccessible.');
        }
        if ($scope['tutorial']) {
            FirstStepRewardPolicy::assertSpyQuote($scope['mission'], $destination, $quote['composition'], $quote['ship_adjusted']);
        }
        $shipLabels = [];
        foreach ($quote['composition'] as $slug => $ranks) {
            foreach ($ranks as $rank => $quantity) {
                $shipLabels[$slug][$rank] = $catalog->getTierForUniverse($member->universe, 'ships', $slug, $rank)['label'];
            }
        }
        $resources = $catalog->rules()['resources'];
        $key = $this->rememberDepartureQuote($request, $scope, $quote);

        $response = $this->render('fleet/departure_review.html.twig', compact(
            'quote', 'key', 'origin', 'scope', 'destination', 'shipLabels', 'resources',
        ));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function launchReviewedDeparture(
        Request $request, FleetService $service, GameRepository $repo, PlayerUniverse $member,
        string $quoteKey, array $offer, ?array $ships = null, ?array $cargo = null,
    ): Response {
        $scope = $offer['scope'];
        $origin = $repo->find(Planet::class, $scope['origin']);
        if (!$origin instanceof Planet || $origin->owner?->id !== $member->id) {
            throw new \DomainException('Origine inaccessible.');
        }
        if ($offer['fuel_missing'] > 0.000001) {
            return $this->redirectToRoute('app_fleet_quote_review', ['key' => $quoteKey], Response::HTTP_SEE_OTHER);
        }

        try {
            $adjusted = $service->send(
                $member, $origin, $scope['mission'], $scope['target'], $ships ?? $offer['review']['composition'],
                $scope['ratio'], $cargo ?? $offer['review']['freight'], $scope['requestKey'],
                $scope['orbit'], $scope['exact'], tutorialSpy: $scope['tutorial'], jumpPoint: $scope['jump'], departureReview: $offer['review'], conquestOrder: $scope['conquestOrder'] ?? 'colonize',
            );
        } catch (FleetReviewChanged $failure) {
            // Une exception métier ferme le contexte Doctrine de la transaction.
            // Le GET suivant calcule un nouveau devis, sans effectuer de départ.
            $this->addFlash('error', $failure->getMessage());

            return $this->redirectToRoute('app_fleet_quote_review', ['key' => $quoteKey], Response::HTTP_SEE_OTHER);
        }
        $this->addFlash('success', 'Flotte envoyée. Carburant aller-retour réservé.' . ($adjusted || $offer['adjusted'] ? ' Quantités ajustées aux stocks et capacités disponibles.' : ''));

        return $this->redirectToRoute('app_fleets');
    }

    private static function conquestOrder(Request $request, string $mission): string
    {
        return $mission === 'conquer' ? $request->request->getString('conquest_order', 'colonize') : 'colonize';
    }

    private static function departureScope(int $member, int $origin, int $target, string $mission, float $ratio, float $orbit, bool $jump, Request $request, string $requestKey): array
    {
        return compact('member', 'origin', 'target', 'mission', 'ratio', 'orbit', 'jump', 'requestKey') + [
            'conquestOrder' => self::conquestOrder($request, $mission),
            'exact' => $request->request->getBoolean('require_exact_composition'),
            'tutorial' => $request->request->getBoolean('tutorial_spy'),
        ];
    }

    private function rememberDepartureQuote(Request $request, array $scope, array $quote): string
    {
        $session = $request->getSession();
        // Un formulaire n’a qu’une confirmation courante ; les autres onglets
        // ont leurs propres clés d’ordre et gardent leurs propres devis.
        $quotes = array_filter(
            $session->get(self::DEPARTURE_QUOTES, []),
            static fn (array $offer): bool => ($offer['scope']['member'] ?? null) !== $scope['member']
                || ($offer['scope']['requestKey'] ?? null) !== $scope['requestKey'],
        );
        $key = bin2hex(random_bytes(16));
        $quotes[$key] = [
            'scope' => $scope,
            'review' => array_intersect_key($quote, array_flip(['seconds', 'planet_fuel', 'composition', 'freight', 'route_signature', 'conquest_occupation_seconds'])),
            'fuel_missing' => $quote['fuel_missing'],
            'adjusted' => $quote['adjusted'],
        ];
        $session->set(self::DEPARTURE_QUOTES, array_slice($quotes, -12, null, true));

        return $key;
    }

    private function departureQuote(Request $request, string $key, int $member): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return null;
        }
        $offer = $request->getSession()->get(self::DEPARTURE_QUOTES, [])[$key] ?? null;

        return ($offer['scope']['member'] ?? null) === $member ? $offer : null;
    }
}
