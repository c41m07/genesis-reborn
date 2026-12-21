<?php

namespace App\Controller;

use App\Entity\{Planet, PlanetBuilding, PlayerTechnology, Fleet, FleetShip};
use App\Repository\{EmpireFleetRepository, GameRepository, GuildHallRepository, NorthpolBoardRepository, ResourceMarketRepository};
use App\Service\Universe\UniverseContext;
use App\Service\Notification\JournalService;
use App\Service\Colony\{CatalogueInsights, CatalogueItemLink, ColonyComparisonActivities, ColonyView, EmpireView, GameShell, ResourceService, LiveRegionResponse};
use App\Service\Queue\QueueService;
use App\Service\Player\{FirstStepsView, LeaderboardService, PreferencesService, RelationResolver};
use App\Service\Catalog\GameCatalog;
use App\Service\Guild\{GuildHallFunding, GuildRelayTraffic};
use App\Service\Market\{MarketTerms, MarketTraffic};
use App\Service\Fleet\{FleetService, GalaxyGeometry, IntergalacticDeparturePolicy, MovementCalculator};
use App\Manager\GameManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response, JsonResponse};
use Symfony\Component\Routing\Attribute\Route;
use Psr\Clock\ClockInterface;

final class ColonyController extends AbstractController
{
    public function __construct(
        private UniverseContext $context,
        private GameRepository $repo,
        private QueueService $queueService,
        private \App\Service\Combat\CombatEventService $combats,
        private \App\Service\Combat\OccupationService $occupations,
        private LeaderboardService $leaderboard,
        private \App\Service\Fleet\FleetVisibility $visibility,
        private \App\Service\PirateCampaign\PirateCampaignTraffic $campaignTraffic,
        private GameShell $shell,
        private MarketTraffic $marketTraffic,
        private LiveRegionResponse $liveResponses,
        private GalaxyGeometry $galaxyGeometry,
        private MovementCalculator $movementCalculator,
        private IntergalacticDeparturePolicy $intergalacticDepartures,
        private GuildHallRepository $guildHalls,
        private GuildHallFunding $hallFunding,
        private GuildRelayTraffic $guildRelay,
        private ResourceMarketRepository $markets,
        private NorthpolBoardRepository $northpol,
        private \App\Service\Voraclys\VoraclysColonyActions $voraclysColonies,
    )
    {
    }

    private function owned(int $id): Planet
    {
        $m = $this->context->membership();
        $p = $this->repo->find(Planet::class, $id);
        if (!$p || $p->owner?->id !== $m->id || $p->solarSystem->galaxy->universe->id !== $m->universe->id) {
            throw $this->createNotFoundException('Planète inaccessible.');
        }
        return $p;
    }
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        if (!$this->getUser()) {
            return $this->render('public/home.html.twig');
        }
        $m = $this->context->membership();
        $planets = $this->repo->planets($m->universe, $m);
        $chosen = $request->query->getInt('colony', $request->getSession()->get('selected_planet_' . $m->id, 0));
        $planet = null;
        foreach ($planets as $candidate) {
            if ($candidate->id === $chosen) {
                $planet = $candidate;
            }
        }
        if ($request->query->has('colony') && !$planet) {
            throw $this->createNotFoundException('Planète inaccessible.');
        }
        $planet ??= $planets[0] ?? null;
        $section = $this->section((string) $request->query->get('section', 'overview'));
        if ($planet === null) {
            return $this->redirectToRoute('app_universes');
        }
        $params = ['id' => $planet->id];
        if ($section !== 'overview') {
            $params['section'] = $section;
            if ($request->query->has('showLockedItems')) {
                $params['showLockedItems'] = (int) $request->query->getBoolean('showLockedItems');
            }
        }
        return $this->redirectToRoute('app_colony', $params);
    }
    #[Route('/planetes/selection', name: 'app_colony_switch', methods: ['GET'])]
    public function switchColony(Request $request): Response
    {
        $planet = $this->owned($request->query->getInt('colony'));
        $route = $request->query->getString('destination');
        $keys = \App\Service\Colony\ColonyNavigation::VIEWS[$route] ?? null;
        if ($keys === null) {
            throw $this->createNotFoundException('Rubrique inaccessible.');
        }
        $params = [];
        foreach ($keys as $key) {
            $value = $request->query->getString($key);
            if ($value !== '') {
                $params[$key] = $value;
            }
        }
        // Un devis, une sélection de vaisseaux ou un jeton de l’ancien départ ne traverse jamais ce changement.
        if ($route === 'app_combat_simulation' && isset($params['job'])) {
            $params['_fragment'] = 'simulation-result';
        }
        if ($route === 'app_northpol_fleet') {
            $params['origin'] = $planet->id;
        }
        try {
            $response = $this->redirectToRoute($route, $params, Response::HTTP_SEE_OTHER);
        } catch (\Symfony\Component\Routing\Exception\ExceptionInterface) {
            throw $this->createNotFoundException('Rubrique inaccessible.');
        }
        $request->getSession()->set('selected_planet_'.$planet->owner->id, $planet->id);
        return $response;
    }

    #[Route('/planetes', name: 'app_planets', methods: ['GET'])]
    public function planets(
        Request $request,
        ResourceService $resources,
        \App\Service\Colony\EmpireDetails $details,
        ColonyComparisonActivities $comparison,
    ): Response {
        $membership = $this->context->membership();
        $view = new EmpireView($this->repo, $membership);
        $planets = $view->planets();
        $tableView = $request->query->get('view') === 'table';
        $positionModifiers = [];
        if (!$tableView) {
            foreach ($planets as $planet) {
                $positionModifiers[$planet->id] = $resources->positionProductionModifiers($planet);
            }
        }
        $selected = $request->query->has('colony') ? $this->owned($request->query->getInt('colony')) : null;

        return $this->render('colony/planets.html.twig', [
            'planet' => $selected,
            'chrome' => $this->shell->get($membership->player, $selected, view: $view),
            'membership' => $membership,
            'planets' => $membership->orderedColonies($planets),
            'position_modifiers' => $positionModifiers,
            'comparison_activities' => $tableView ? $comparison->forPlanets($membership, $planets) : null,
            'table_view' => $tableView,
            'planet_details' => $details->planets($membership, $planets, withBuildingPoints: !$tableView),
        ]);
    }
    #[Route('/planetes/flotte', name: 'app_planets_fleet', methods: ['GET'])]
    public function empireFleet(Request $request, EmpireFleetRepository $fleets, GameCatalog $catalog): Response
    {
        $member = $this->context->membership();
        $planet = $request->query->has('colony') ? $this->owned($request->query->getInt('colony')) : null;
        $ships = $fleets->ships($member);

        return $this->render('colony/empire_fleet.html.twig', [
            'membership' => $member,
            'planet' => $planet,
            'ships' => $ships,
            'total' => array_sum(array_column($ships, 'quantity')),
            'catalog' => $catalog->forUniverse($member->universe)['catalog']['ships'],
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/planetes/{id}', name: 'app_colony', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(
        int $id,
        Request $request,
        ColonyView $view,
        \App\Service\Player\DailyLeaderboard $leaderboard,
        RelationResolver $relations,
        GameCatalog $catalog,
        JournalService $journal,
        \App\Service\Colony\EmpireDetails $details,
        FirstStepsView $firstSteps,
        ColonyComparisonActivities $comparison,
        \App\Service\Voraclys\VoraclysRoaming $roaming,
        ClockInterface $clock,
    ): Response
    {
        $p = $this->owned($id);
        $m = $this->context->membership();
        $section = $this->section((string) $request->query->get('section', 'overview'));
        $data = $view->data($m, $p, $request->query->getBoolean('showLockedItems'), $section);
        // L’ouverture du journal et le classement peuvent reprendre des verrous et synchroniser les files.
        $empire = $section === 'overview' ? null : $data['empire_view'];
        unset($data['empire_view']);
        if ($section !== 'overview' && $request->query->has('showLockedItems')) {
            $data['show_locked_items'] = $request->query->getBoolean('showLockedItems');
        }
        $isLiveJson = $request->headers->get('X-Genesis-Live') === '1' && $request->getPreferredFormat() === 'json';
        if ($section === 'overview') {
            if ($request->headers->get('X-Genesis-Live') !== '1') {
                $journal->open($m);
            }
            $data['journal_page'] = $journal->data($m, $id);
            $data['overview_time'] = $clock->now();
            $data['overview_deadlines'] = $comparison->upcomingForEmpire($m, $this->repo->planets($m->universe, $m));
            $points = [
                'building_points' => 0,
                'research_points' => 0,
                'fleet_points' => 0,
                'total_points' => 0,
            ];
            $row = $leaderboard->forPlayer($m, $m)['player'];
            $rank = $row['ranks']['points'] ?? null;
            if ($row !== null) {
                $points = array_intersect_key($row, $points);
                $data['ranking_changes'] = $row;
            }
            $features = $catalog->forUniverse($m->universe)['features'] ?? [];
            $data['empire_points'] = $points;
            $data['empire_rank'] = $rank;
            $data['empire_guild'] = $relations->guild($m);
            $data['guilds_enabled'] = (bool) ($features['guilds_enabled'] ?? false);
        } elseif ($request->query->has('tutorial')) {
            $data['training_hint'] = $firstSteps->catalogHint($request->query->getString('tutorial'), $section, $p, $data['building_levels'], $data['resources']);
        }
        // Le catalogue et le bandeau affichent le même relevé de la colonie autorisée.
        $data['chrome'] = $this->shell->get(
            $this->getUser(),
            $p,
            rememberSelection: !$isLiveJson,
            resourceSnapshot: $section === 'overview' ? null : $data['resources'],
            colonyOverview: $section === 'overview',
            view: $empire,
        );
        if ($section === 'overview' && !$isLiveJson) {
            $data['voraclys_visits'] = $roaming->visitsFor($m, $data['overview_time'], $data['chrome']['events'], $data['chrome']['planets']);
        }
        if ($isLiveJson) {
            return $this->liveRegions($request, $data + ['section' => $section]);
        }
        return $this->render('colony/show.html.twig', $data + ['section' => $section],
            $section === 'overview' ? new Response(headers: ['Cache-Control' => 'private, no-store']) : null);
    }

    private function liveRegions(Request $request, array $data): JsonResponse
    {
        $data['preferences'] = array_replace(PreferencesService::DEFAULTS, $this->getUser()->preferences);
        $templates = [
            'colony-selector' => 'ui/colony_selector.html.twig',
            // Garder le rendu et le cycle existants du bandeau, sans modifier ses calculs.
            'resources' => 'ui/resource_strip.html.twig',
            'queues' => 'ui/colony_queues.html.twig',
            'active-flights' => 'ui/flights.html.twig',
        ];
        $templates[$data['section'] === 'overview' ? 'journal' : 'catalog'] = $data['section'] === 'overview' ? 'colony/_journal.html.twig' : 'colony/_catalog.html.twig';
        if ($data['section'] === 'overview') {
            // Réutiliser les ressources déjà préparées ; le bandeau conserve son propre rendu.
            $templates['overview-attention'] = 'colony/_overview_attention.html.twig';
            $templates['overview-deadlines'] = 'colony/_overview_deadlines.html.twig';
            $templates['overview-flight-metric'] = 'colony/_overview_flight_metric.html.twig';
        }
        $regions = [];
        foreach ($templates as $name => $template) {
            $regions[$name] = $this->renderView($template, $data);
        }
        return $this->liveResponses->create($request, $regions);
    }
    #[Route('/planetes/{id}/journal/consulter', name: 'app_journal_consult', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function consultJournal(int $id, Request $request, JournalService $journal): Response
    {
        $planet = $this->owned($id);
        $membership = $this->context->membership();
        if ((string) $request->request->get('membership') !== (string) $membership->id || !$this->isCsrfTokenValid('journal-' . $membership->id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le journal.');
        }
        try {
            $unread = $journal->consult($this->getUser(), $membership, $planet, $request->request->getString('journal_ticket'));
        } catch (\DomainException $error) {
            throw $this->createNotFoundException($error->getMessage());
        }
        if ($request->getPreferredFormat() === 'json') {
            return $this->json(['unread' => $unread > 0], 200, ['Cache-Control' => 'private, no-store']);
        }

        $this->addFlash('success', 'Les événements de cette visite ont été marqués comme consultés.');
        // Un formulaire resté ouvert sur A ne doit pas sélectionner A à nouveau si B a été choisie depuis.
        $selectedId = (int) $request->getSession()->get('selected_planet_' . $membership->id, $id);
        if ($selectedId !== $id) {
            return $this->redirectToRoute('app_home', status: Response::HTTP_SEE_OTHER);
        }
        return $this->redirectToRoute('app_colony', ['id' => $id, '_fragment' => 'dashboard-journal-title'], Response::HTTP_SEE_OTHER);
    }
    #[Route('/technologies', name: 'app_technology_tree', methods: ['GET'])]
    public function technologyTree(Request $request, ColonyView $view): Response
    {
        $membership = $this->context->membership();
        $planets = $this->repo->planets($membership->universe, $membership);
        if ($planets === []) {
            return $this->redirectToRoute('app_universes');
        }
        $selectedId = (int) $request->getSession()->get('selected_planet_' . $membership->id, 0);
        $planet = null;
        foreach ($planets as $candidate) {
            if ($candidate->id === $selectedId) {
                $planet = $candidate;
                break;
            }
        }
        $planet ??= $planets[0];
        return $this->render('player/technology_tree.html.twig', $view->data($membership, $planet, section: 'tree') + [
            'tree_standalone' => true,
            'guide_thumbnails' => require $this->getParameter('kernel.project_dir').'/config/guide-thumbnails.php',
        ]);
    }
    #[Route('/planetes/{id}/objectif-technologique', name: 'app_technology_goal_summary', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function technologyGoalSummary(int $id, Request $request, GameCatalog $catalog, CatalogueInsights $insights, CatalogueItemLink $links): JsonResponse
    {
        // Le navigateur choisit la clé, mais le catalogue et la colonie restent vérifiés côté serveur.
        $planet = $this->owned($id);
        $key = $request->query->all()['goal'] ?? null;
        $headers = ['Cache-Control' => 'private, no-store'];
        if (!is_string($key) || strlen($key) > 160 || !preg_match('/^(buildings|technologies|ships|defenses):([a-z0-9_]+)-(basic|intermediate|superior)$/D', $key, $parts)) {
            return $this->json(['goal' => null], 200, $headers);
        }
        [, $group, $slug, $tier] = $parts;
        if (!isset($catalog->all($group)[$slug])) {
            return $this->json(['goal' => null], 200, $headers);
        }

        // Lecture seule de deux jeux de niveaux acquis. Les files ne valident pas un niveau à l’avance.
        $membership = $this->context->membership();
        $goal = $insights->goalSummary(
            $membership,
            $planet,
            $group,
            $slug,
            $tier,
            $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $planet]),
            $this->repo->levelsByTier(PlayerTechnology::class, ['playerUniverse' => $membership]),
        );

        if (($goal['recommendation']['state'] ?? null) === 'step') {
            $step = $goal['recommendation']['requirement'];
            $goal['itemUrl'] = $links->focus($planet->id, $step['group'], $step['slug'], $step['tier']);
        }

        return $this->json(['goal' => $goal], 200, $headers);
    }

    #[Route('/planetes/{id}/renommer', name: 'app_planet_rename', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function rename(int $id, Request $request, GameManager $manager): Response
    {
        $planet = $this->owned($id);
        if (!$this->isCsrfTokenValid('rename-planet-' . $id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $name = trim((string) $request->request->get('name', ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $this->addFlash('error', 'Le nom de la planète doit contenir entre 1 et 80 caractères.');
        } else {
            $planet->name = $name;
            $manager->save($planet);
            $manager->flush();
            $this->addFlash('success', 'Planète renommée.');
        }
        return $this->redirectToRoute('app_planets', ['_fragment' => 'planet-' . $id]);
    }
    #[Route('/planetes/{id}/ressources', name: 'app_resources', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function resources(
        int $id,
        ResourceService $resources,
        LeaderboardService $leaderboard,
        \App\Service\Player\VacationCalendar $vacations,
    ): JsonResponse
    {
        $planet=$this->owned($id);$this->queueService->synchronizeForView($this->context->membership(), $planet);
        $snapshot=$resources->snapshot($planet,true);
        $snapshot['_vacation']=$vacations->isActive($this->context->membership());
        $score = $leaderboard->scoreFor($this->context->membership());
        if ($score !== null) {
            $snapshot['_protection'] = $score['protection'];
        }
        return $this->json($snapshot,200,['Cache-Control'=>'private, no-store']);
    }
    #[Route('/planetes/{id}/construction-maximum', name: 'app_construction_maximum', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function constructionMaximum(int $id, Request $request, QueueService $service): JsonResponse
    {
        $planet = $this->owned($id);
        try {
            $preview = $service->constructionPreview(
                $this->context->membership(),
                $planet,
                (string) $request->query->get('group'),
                (string) $request->query->get('slug'),
                (string) $request->query->get('tier', 'basic'),
                max(1, $request->query->getInt('quantity', 1))
            );
            return $this->json($preview, 200, ['Cache-Control' => 'private, no-store']);
        } catch (\DomainException $error) {
            return $this->json(['error' => $error->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
        }
    }
    #[Route('/planetes/{id}/construire', name: 'app_queue_add', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function add(int $id, Request $request, QueueService $service, ColonyView $view): Response
    {
        $p = $this->owned($id);
        if (!$this->isCsrfTokenValid('build' . $id, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $section = $this->section($request->request->getString('section', 'overview'));
        $fragment = $section !== 'overview' && !$request->request->getBoolean('guided_first_step')
            && $request->headers->get('X-Genesis-Live') === '1' && $request->getPreferredFormat() === 'json';
        $membership = $this->context->membership();
        $quantity = filter_var($request->request->get('quantity', 1), FILTER_VALIDATE_INT);
        try {
            if ($quantity === false) {
                throw new \DomainException('Quantité invalide.');
            }
            $actualQuantity = $service->add(
                $membership,
                $p,
                (string) $request->request->get('group'),
                (string) $request->request->get('slug'),
                $quantity,
                (string) $request->request->get('request_key'),
                (string) $request->request->get('tier', 'basic'),
                guided: $request->request->getBoolean('guided_first_step'),
            );
            $type = 'success';
            $message = 'Commande enregistrée dans la file.' . ($actualQuantity > 0 && $actualQuantity < $quantity ? ' Quantité ajustée au maximum constructible : ' . $actualQuantity . '.' : '');
        } catch (\DomainException $e) {
            if ($fragment) {
                return $this->json(['message' => $e->getMessage()], 422, ['Cache-Control' => 'private, no-store']);
            }
            $type = 'error';
            $message = $e->getMessage();
        }
        if ($fragment) {
            $showLocked = $request->request->getBoolean('showLockedItems');
            $data = $view->data($membership, $p, $showLocked, $section, productionOnly: true);
            if ($request->request->has('showLockedItems')) {
                $data['show_locked_items'] = $showLocked;
            }
            $data['section'] = $section;
            $data['preferences'] = array_replace(PreferencesService::DEFAULTS, $this->getUser()->preferences);
            $data['chrome'] = $this->shell->resourceStrip($membership, $p, $data['resources']);
            return $this->liveResponses->create($request, [
                'resources' => $this->renderView('ui/resource_strip.html.twig', $data),
                'queues' => $this->renderView('ui/colony_queues.html.twig', $data),
                'catalog' => $this->renderView('colony/_catalog.html.twig', $data),
            ], ['membership' => $membership->id, 'planet' => $p->id, 'section' => $section, 'message' => $message]);
        }
        $this->addFlash($type, $message);
        $slug = $request->request->getString('slug');
        $tier = $request->request->getString('tier', 'basic');
        $return = ['id' => $id, 'section' => $section, '_fragment' => 'item-'.$slug.'-'.$tier];
        if ($request->request->getBoolean('guided_first_step') && $tier === 'basic'
            && (($section === 'buildings' && $slug === 'mine_metal') || ($section === 'technologies' && $slug === 'engineering_foundations'))) {
            // Garder la fiche guidée après un refus (stocks changés, etc.) pour une nouvelle tentative.
            $return += ['tutorial' => $slug, 'showLockedItems' => 1, 'focusItem' => 1];
        }

        return $this->redirectToRoute('app_colony', $return);
    }
    #[Route('/planetes/{id}/file/{itemId}/annulation', name: 'app_queue_cancel_preview', methods: ['GET'], requirements: ['id' => '\d+', 'itemId' => '\d+'])]
    public function cancellationPreview(
        int $id,
        int $itemId,
        QueueService $service,
        Request $request,
    ): Response
    {
        $planet = $this->owned($id);
        try {
            $preview = $service->cancellationPreview($this->context->membership(), $itemId);
        } catch (\DomainException $error) {
            throw $this->createNotFoundException($error->getMessage());
        }
        return $this->render('colony/cancel.html.twig', $preview + ['planet' => $planet, 'section' => $this->section($request->query->getString('section', 'overview'))]);
    }
    #[Route('/planetes/{id}/file/{itemId}/annuler', name: 'app_queue_cancel', methods: ['POST'], requirements: ['id' => '\d+', 'itemId' => '\d+'])]
    public function cancel(
        int $id,
        int $itemId,
        Request $request,
        QueueService $service,
    ): Response
    {
        $this->owned($id);
        if (!$this->isCsrfTokenValid('cancel' . $itemId, $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        try {
            $service->cancel($this->context->membership(), $itemId, (string) $request->request->get('request_key'));
            $this->addFlash('success', 'Commande et dépendances annulées. 25 % du coût payé remboursé, dans la limite du stockage.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }
        return $this->redirectToRoute('app_colony', ['id' => $id, 'section' => $this->section((string) $request->request->get('section', 'overview')), '_fragment' => 'panel-' . $this->section((string) $request->request->get('section', 'overview'))]);
    }

    private function section(string $section): string
    {
        return in_array($section, [
            'buildings',
            'technologies',
            'ships',
            'defenses',
        ], true) ? $section : 'overview';
    }
    #[Route('/carte', name: 'app_map', methods: ['GET'])]
    public function map(Request $request, GameCatalog $catalog, ClockInterface $clock): Response
    {
        return $this->render('universe/map.html.twig', $this->mapData($request, $catalog, $clock),
            new Response(headers: ['Cache-Control' => 'private, no-store']));
    }
    #[Route('/carte-v2', name: 'app_map_v2', methods: ['GET'])]
    public function mapV2(
        Request $request,
        GameCatalog $catalog,
        ClockInterface $clock,
        RelationResolver $relations,
    ): Response
    {
        return $this->render('universe/map_v2.html.twig', $this->mapData($request, $catalog, $clock, true, $relations),
            new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    private function mapData(
        Request $request,
        GameCatalog $catalog,
        ClockInterface $clock,
        bool $interactive = false,
        ?RelationResolver $relations = null,
    ): array
    {
        $m = $this->context->membership();
        $view = new EmpireView($this->repo, $m);
        $known = $view->discoveries();
        $systems = [];
        foreach ($this->repo->systems($m->universe) as $s) {
            $systems[] = ['system' => $s, 'known' => isset($known[$s->id]), 'planets' => []];
        }
        $galaxiesById = [];
        foreach ($systems as $row) {
            $galaxiesById[$row['system']->galaxy->id] = $row['system']->galaxy;
        }
        $galaxies = array_values($galaxiesById);
        $ownedPlanets = $view->planets();
        $originId = $request->query->getInt('colony', (int) $request->getSession()->get('selected_planet_' . $m->id, 0));
        $mapOrigin = null;
        foreach ($ownedPlanets as $ownedPlanet) {
            if ($ownedPlanet->id === $originId) {
                $mapOrigin = $ownedPlanet;
                break;
            }
        }
        if ($request->query->has('colony') && !$mapOrigin) {
            throw $this->createNotFoundException('Planète de départ inaccessible.');
        }
        $mapOrigin ??= $ownedPlanets[0] ?? null;
        $chrome = $this->shell->get($m->player, $request->query->has('colony') ? $mapOrigin : null, view: $view);
        $galaxyId = $request->query->getInt('galaxy');
        $selectedId = $request->query->getInt('system');
        $globalMap = $interactive && $galaxyId === 0 && $selectedId === 0;
        $selectedGalaxy = $galaxiesById[$galaxyId] ?? null;
        if ($galaxyId !== 0 && $selectedGalaxy === null) {
            throw $this->createNotFoundException('Galaxie inaccessible dans cet univers.');
        }
        if ($interactive && $galaxyId === 0 && $selectedId > 0) {
            foreach ($systems as $row) {
                if ($row['system']->id === $selectedId) {
                    $selectedGalaxy = $row['system']->galaxy;
                    break;
                }
            }
        }
        $selectedGalaxy ??= ($interactive ? $mapOrigin?->solarSystem->galaxy : null) ?? ($galaxies[0] ?? null);

        // Les fiches distantes sont chargées à l’ouverture de leur galaxie. Le panorama
        // utilise seulement les marqueurs auxquels cette participation a accès.
        $overviewSystems = [];
        if ($globalMap && count($galaxies) > 1) {
            $ownedSystems = [];
            foreach ($ownedPlanets as $planet) {
                $ownedSystems[$planet->solarSystem->id] = true;
            }
            foreach ($systems as $row) {
                $system = $row['system'];
                if ($system->galaxy->id === $selectedGalaxy->id) {
                    continue;
                }
                $overviewSystems[$system->id] = [
                    'id' => $system->id, 'name' => $system->name, 'number' => $system->number(),
                    'galaxyId' => $system->galaxy->id, 'galaxy' => $system->galaxy->coordinateCode(),
                    'x' => $system->coordX, 'y' => $system->coordY, 'known' => $row['known'],
                    'ownsColony' => isset($ownedSystems[$system->id]),
                    'physical' => $this->galaxyGeometry->position($system->coordX, $system->coordY),
                ];
            }
        }
        $systems = array_values(array_filter($systems, fn(array $row): bool => $selectedGalaxy !== null && $row['system']->galaxy->id === $selectedGalaxy->id));
        $northpolSignals = $selectedGalaxy ? $this->northpol->mapSignals($m, $selectedGalaxy) : [];
        $signals = [];
        foreach ($chrome['events'] as $event) {
            $signal = $event['voraclys'] ?? null;
            if ($signal && $signal['galaxy'] === $selectedGalaxy?->id && !in_array($signal['phase'], ['defeated', 'devoured', 'withdrawn'], true)) {
                $signals[$signal['system']][] = $signal;
            }
        }
        $planetsBySystem = [];
        $systemIds = array_map(static fn(array $row): int => $row['system']->id, $systems);
        $discoveredPlanets = $this->repo->discoveredPlanets($m, $systemIds);
        foreach ($discoveredPlanets as $planet) {
            $planetsBySystem[$planet->solarSystem->id][] = $planet;
        }
        $remoteKnownIds = array_keys(array_filter($overviewSystems, static fn(array $system): bool => $system['known']));
        $remoteMarkers = $this->repo->discoveredPlanets($m, $remoteKnownIds, occupiedOnly: true);
        $claims = $this->hallFunding->availableIn($m->universe)
            ? $this->guildHalls->claimsForKnownSystems($m, [...$systemIds, ...$remoteKnownIds]) : [];
        foreach ($systems as &$row) {
            $row['northpol'] = $northpolSignals[$row['system']->id] ?? [];
            $row['voraclysSignals'] = $signals[$row['system']->id] ?? [];
            $row['voraclys'] = $row['voraclysSignals'] !== [];
            $row['cocoon'] = in_array('cocoon', array_column($row['voraclysSignals'], 'phase'), true);
            $row['hall'] = $claims[$row['system']->id] ?? null;
            $row['planets'] = $planetsBySystem[$row['system']->id] ?? [];
        }
        unset($row);
        $selectedSystem = null;
        foreach ($systems as $row) {
            if ($selectedId > 0 && $row['system']->id === $selectedId || $selectedId === 0 && $selectedSystem === null) {
                $selectedSystem = $row;
            }
        }
        if ($selectedId > 0 && $selectedSystem === null) {
            throw $this->createNotFoundException('Système inaccessible dans cet univers.');
        }
        $mapIntergalactic = $mapOrigin !== null && $selectedGalaxy !== null
            && $mapOrigin->solarSystem->galaxy->id !== $selectedGalaxy->id;
        $mapCorridorError = null;
        if ($mapIntergalactic && $selectedSystem !== null) {
            try {
                $this->intergalacticDepartures->corridor($m, $mapOrigin, $selectedSystem['system'], 'explore', false);
            } catch (\DomainException $error) {
                $mapCorridorError = $error->getMessage();
            }
        }
        $mapStock = [];
        $mapRules = $catalog->forUniverse($m->universe);
        $mapFleetLimit = max(1, (int) ($mapRules['limits']['max_fleet_size'] ?? 1000000));
        if ($mapOrigin) {
            $idleFleet = $this->repo->one(Fleet::class, ['homePlanet' => $mapOrigin, 'playerUniverse' => $m, 'status' => 'idle']);
            if ($idleFleet) {
                foreach ($this->repo->all(FleetShip::class, ['fleet' => $idleFleet]) as $ship) {
                    $mapStock[$ship->slug][$ship->tier] = $ship->quantity;
                }
            }
        }
        $hasConquestEscort = false;
        foreach ($mapStock as $slug => $tiers) {
            if (array_sum($tiers) < 1) continue;
            $ship = $mapRules['catalog']['ships'][$slug] ?? [];
            if (($ship['mobile'] ?? true) && ($ship['base_attack'] ?? 0) > 0 && in_array('conquer', $ship['allowed_missions'] ?? ['conquer'], true)) {
                $hasConquestEscort = true;
                break;
            }
        }
        $mapMissionShips = [];
        $preferredProbes = (int) ($m->player->preferences['galaxySpyQuantity'] ?? PreferencesService::DEFAULTS['galaxySpyQuantity']);
        $remainingProbes = min($mapFleetLimit, FleetService::QUICK_SPY_LIMIT, max(1, $preferredProbes));
        foreach (['probe', 'colony_ship'] as $slug) {
            foreach (GameCatalog::TIERS as $tier) {
                $quantity = $mapStock[$slug][$tier] ?? 0;
                if ($quantity > 0) {
                    $mapMissionShips[$slug][$tier] = [
                        'tier' => $tier,
                        'label' => $catalog->getTierForUniverse($m->universe, 'ships', $slug, $tier)['label'],
                        'quantity' => $quantity,
                    ];
                    if ($slug === 'probe') {
                        $selected = min($remainingProbes, $quantity);
                        $mapMissionShips[$slug][$tier]['selected'] = $selected;
                        $remainingProbes -= $selected;
                    }
                }
            }
        }
        $mapStations = [];
        if ($interactive) {
            $stations = $this->markets->stations($m->universe);
            foreach ($this->markets->openStationKeys($m->universe) as $key) {
                $stationGalaxy = $stations[$key] ?? null;
                if (!$stationGalaxy || (!$globalMap && $stationGalaxy->id !== $selectedGalaxy?->id)) continue;
                $mapStations[] = [
                    'galaxyId' => $stationGalaxy->id,
                    'coordinate' => $key === 0 ? MarketTerms::COORDINATE : $stationGalaxy->coordinateCode().':0:0',
                    'url' => $this->generateUrl('app_market', count($stations) > 1 ? ['station' => $key, 'planet' => $mapOrigin?->id] : []),
                ];
            }
        }
        $galaxyV2Json = '';
        $gateLabels = [];
        if ($interactive && $this->intergalacticDepartures->enabledIn($m->universe)) {
            foreach ($galaxies as $galaxy) {
                if ($globalMap || $galaxy->id === $selectedGalaxy?->id) {
                    $gateLabels[$galaxy->id] = $galaxy->coordinateCode().':0';
                }
            }
        }
        $flights = [];
        $guildFlightFilterAvailable = false;
        $campaignTraffic = [];
        $marketTraffic = [];
        $mapOccupations = $this->occupations->catalogueOccupations($discoveredPlanets);
        $mapConquerable = [];
        $mapReinforceable = [];
        if (!$mapIntergalactic) {
            foreach ($discoveredPlanets as $planet) {
                $occupation = $mapOccupations[$planet->id];
                if ($planet->npcPlanet || $planet->owner?->isForgotten()) {
                    $mapConquerable[$planet->id] = $this->combats->canConquerWithOccupation($m, $planet, $occupation);
                }
                if ($occupation !== null) {
                    $mapReinforceable[$planet->id] = $this->occupations->canReinforceOccupation($m, $occupation);
                }
            }
        }
        $mapPlanetRelations = [];
        if ($interactive) {
            $mapPlanetRelations = $relations->mapPlanetRelations($m, [...$discoveredPlanets, ...$remoteMarkers]);
            foreach ($remoteMarkers as $planet) {
                $type = $mapPlanetRelations[$planet->id];
                $sector = ['position' => $planet->position, 'relation' => $type];
                if ($type === 'npc') {
                    $sector['conquestLevel'] = $planet->conquestLevel;
                }
                $overviewSystems[$planet->solarSystem->id]['sectors'][] = $sector;
            }
            foreach ($remoteKnownIds as $id) {
                if (isset($claims[$id])) {
                    $overviewSystems[$id]['hasHall'] = true;
                }
            }
            $mapSystems = [];
            foreach ($systems as $row) {
                $system = $row['system'];
                $originSystem = $mapOrigin?->solarSystem;
                $distanceFromOrigin = null;
                if ($originSystem !== null && $originSystem->galaxy->id === $system->galaxy->id) {
                    $distances = $this->movementCalculator->distances(
                        [$originSystem->id, $originSystem->galaxy->id, $originSystem->coordX, $originSystem->coordY, $mapOrigin->position],
                        [$system->id, $system->galaxy->id, $system->coordX, $system->coordY, null],
                    );
                    $distanceFromOrigin = $distances['normal'] + $distances['hyper'];
                }
                $mapSystems[] = [
                    'id' => $system->id,
                    'name' => $system->name,
                    'galaxy' => $system->galaxy->coordinateCode(),
                    'galaxyId' => $system->galaxy->id,
                    'number' => $system->number(),
                    'x' => $system->coordX,
                    'y' => $system->coordY,
                    'physical' => $this->galaxyGeometry->position($system->coordX, $system->coordY),
                    'distanceFromOrigin' => $distanceFromOrigin,
                    'known' => $row['known'],
                    'voraclys' => $row['voraclys'], 'cocoon' => $row['cocoon'],
                    'northpol' => $row['northpol'] !== [],
                    'planets' => array_map(fn(Planet $planet): array => [
                        'id' => $planet->id,
                        'name' => $planet->name,
                        'position' => $planet->position,
                        'coordinates' => $planet->coordinates(),
                        'ownedByCurrentPlayer' => $planet->owner?->id === $m->id,
                        'ownerName' => $planet->owner?->getDisplayName(),
                        'relation' => $mapPlanetRelations[$planet->id],
                        'npc' => $planet->npcPlanet || $planet->owner?->isForgotten(),
                        'conquestLevel' => $planet->conquestLevel,
                    ], $row['planets']),
                ] + ($row['hall'] ? ['hall' => [
                    'position' => $row['hall']['position'],
                    'tag' => $row['hall']['tag'],
                    'profileUrl' => $this->generateUrl('app_guild_public_profile', ['id' => $row['hall']['guildId']]),
                ]] : []);
            }
            $overview = $overviewSystems !== [];
            $traffic = $this->visibility->forMap($m, $selectedGalaxy, $chrome['fleetAlerts'], $overview, $view);
            $flights = $traffic['flights'];
            $guildFlightFilterAvailable = $traffic['guildFilterAvailable'];
            $campaignTraffic = $this->campaignTraffic->forGalaxy($m, $selectedGalaxy, $overview);
            $marketTraffic = $selectedGalaxy ? $this->marketTraffic->forViewer($m, $overview ? null : $selectedGalaxy) : [];
            $galaxyV2Json = json_encode([
                'geometry' => ['name' => GalaxyGeometry::SPIRAL, 'extent' => GalaxyGeometry::EXTENT, 'unitsToAu' => GalaxyGeometry::UNITS_TO_AU],
                'systems' => $mapSystems,
                'overviewSystems' => array_values($overviewSystems),
                'gateLabels' => $gateLabels,
                'localGalaxyId' => $selectedGalaxy?->id,
                'selectedSystemId' => $selectedId > 0 ? $selectedSystem['system']->id : null,
                'origin' => $mapOrigin ? [
                    'planetId' => $mapOrigin->id,
                    'planetName' => $mapOrigin->name,
                    'planetCoordinates' => $mapOrigin->coordinates(),
                    'galaxyId' => $mapOrigin->solarSystem->galaxy->id,
                    'systemId' => $mapOrigin->solarSystem->id,
                    'systemNumber' => $mapOrigin->solarSystem->number(),
                    'x' => $mapOrigin->solarSystem->coordX,
                    'y' => $mapOrigin->solarSystem->coordY,
                    'position' => $mapOrigin->position,
                ] : null,
                'flights' => $flights,
                'guildFilterAvailable' => $guildFlightFilterAvailable,
                'campaignTraffic' => $campaignTraffic,
                'marketTraffic' => $marketTraffic,
                'relayTraffic' => $selectedGalaxy ? $this->guildRelay->forMap($m, $overview ? null : $selectedGalaxy, $flights) : null,
                'serverNow' => $clock->now()->format(\DateTimeInterface::ATOM),
                'galaxy' => $selectedGalaxy?->coordinateCode(),
                'universe' => $m->universe->name,
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        }
        $hasColonySlot = count($ownedPlanets) + $this->occupations->reservedSlots($m) < $this->occupations->colonyLimit($m);
        return [
            'membership' => $m,
            'planet' => $request->query->has('colony') ? $mapOrigin : null,
            'chrome' => $chrome,
            'map_origin' => $mapOrigin,
            'map_intergalactic' => $mapIntergalactic,
            'map_corridor_error' => $mapCorridorError,
            'map_tiers' => $catalog->tiers(),
            'map_probe' => $catalog->getForUniverse($m->universe, 'ships', 'probe'),
            'map_mission_ships' => $mapMissionShips,
            'map_fleet_limit' => $mapFleetLimit,
            'systems' => $systems,
            'selected_system' => $selectedSystem,
            'selected_system_id' => $selectedId > 0 ? $selectedSystem['system']->id : null,
            'galaxies' => $galaxies,
            'selected_galaxy' => $selectedGalaxy,
            'global_map' => $globalMap,
            'gate_labels' => $gateLabels,
            'galaxy_v2_json' => $galaxyV2Json,
            'voraclys_signals' => $signals,
            'northpol_signals' => $northpolSignals,
            'market_stations' => $mapStations,
            'map_planet_relations' => $mapPlanetRelations,
            'map_voraclys_recoveries' => $this->voraclysColonies->mapRecoveries($m, $discoveredPlanets),
            'galaxy_v2_flights' => $flights,
            'galaxy_campaign_traffic' => $campaignTraffic,
            'galaxy_market_traffic' => $marketTraffic,
            'map_occupations' => $mapOccupations,
            'map_conquerable' => $mapConquerable,
            'map_reinforceable' => $mapReinforceable,
            'map_can_colonize' => $hasColonySlot && !empty($mapMissionShips['colony_ship']),
            'map_can_spy' => !empty($mapMissionShips['probe']),
            'map_can_explore' => !empty($mapMissionShips['probe']),
            'map_can_conquer' => (bool) ($mapRules['features']['planet_conquest'] ?? false) && ($hasConquestEscort || ($hasColonySlot && !empty($mapMissionShips['colony_ship']))),
        ];
    }
}
