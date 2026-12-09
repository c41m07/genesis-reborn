<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{Guild, GuildAtelierManufacturingOrder, GuildMember, GuildHallBuilding, PlayerUniverse};
use App\Repository\{GameRepository, GuildHallConvoyRepository, GuildHallRepository};
use App\Service\Catalog\GameCatalog;
use App\Service\Guild\{GuildAtelierDeliveryDeparture, GuildAtelierDeliveryPlanning, GuildAtelierDeliveryView, GuildAtelierManufacturing, GuildDockService, GuildDockView, GuildHallBuildingOrders, GuildHallConvoyDeparture, GuildHallConvoyView, GuildHallFunding, GuildHallService, GuildHallWarehouseView, GuildJumpConstruction, GuildJumpView, GuildRelayTraffic};
use App\Service\Player\{DiplomacyAccessPolicy, RelationResolver, VacationCalendar};
use App\Service\Universe\UniverseContext;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class GuildHallController extends AbstractController
{
    public function __construct(
        private readonly UniverseContext $context,
        private readonly RelationResolver $relations,
        private readonly GuildHallFunding $funding,
        private readonly GuildHallRepository $halls,
    ) {
    }

    private const CONVOY_REVIEW = 'guild_hall_convoy_review';
    private const DOCK_REVIEW = 'guild_dock_review';
    private const MANUFACTURING_REVIEW = 'guild_atelier_manufacturing_review';
    private const DELIVERY_REVIEW = 'guild_atelier_delivery_review';

    #[Route('/guildes/hall/installations/{service}', name: 'app_guild_hall_service', requirements: ['service' => 'warehouse|atelier|dock|relay|command|depot|jump-points'], methods: ['GET'])]
    #[Route('/guildes/hall', name: 'app_guild_hall', methods: ['GET'])]
    public function show(
        Request $request,
        GameRepository $game,
        DiplomacyAccessPolicy $policy,
        VacationCalendar $vacations,
        GuildHallWarehouseView $warehouse,
        GuildHallConvoyView $convoy,
        ClockInterface $clock,
        GuildAtelierDeliveryView $delivery,
        GuildDockView $dock,
        GuildJumpView $jumps,
        GuildRelayTraffic $relay,
        GameCatalog $catalog,
        GuildHallConvoyRepository $convoyRepository,
    ): Response
    {
        [$actor, $guild, $target, $guildMember] = $this->contextForHall();
        $hall = $this->halls->forGuild($guild);
        $target = $hall?->requiredStrength ?? $target;
        $remaining = $target - ($hall?->strength ?? 0);
        $mayAct = !$vacations->isActive($actor);
        $requiredDonors = $hall?->requiredDonors ?? $this->funding->requiredDonors;
        $minimum = $hall?->minimumDonorStrength ?? $this->funding->minimumDonorStrength;
        $qualified = $hall ? $this->halls->qualifiedDonors($hall) : 0;
        $roster = $this->halls->currentRosterSize($guild, $requiredDonors);
        $personal = $hall ? ($this->halls->donor($hall, $actor)?->strength ?? 0) : 0;
        $limits = $this->funding->donationLimits($mayAct ? $remaining : 0, $personal, $qualified, $requiredDonors, $minimum);
        $maximum = $limits['maximum'];
        $mayPlace = $mayAct && $remaining === 0 && $qualified >= $requiredDonors && $roster >= $requiredDonors
            && $hall->solarSystem === null && $policy->canCommand($actor, $guild);
        $query = mb_substr(trim($request->query->getString('q')), 0, 80);
        $after = max(0, $request->query->getInt('after'));
        $sites = $mayPlace ? $this->halls->availableSites($actor, $query, $after) : [];

        $warehouseData = $hall?->placedAt !== null ? $warehouse->describe($hall) : null;

        $service = $request->attributes->getString('service');
        if ($service === '') {
            $params = $request->query;
            $oldService = match (true) {
                $params->has('dock_review'), $params->has('dock_origin') => 'dock',
                $params->has('manufacturing_review'), $params->has('delivery_review') => 'atelier',
                $params->getString('convoy_purpose') === 'donation' => 'atelier',
                $params->getString('convoy_purpose') === 'station' => 'command',
                $params->has('convoy_origin'), $params->has('convoy_purpose'), $params->has('review') => 'depot',
                default => null,
            };
            if ($oldService !== null) {
                return $this->redirectToRoute('app_guild_hall_service', ['service' => $oldService] + $params->all());
            }
        }
        if ($service !== '' && (!$warehouseData || !$warehouseData['enabled']
            || !in_array($service, ['warehouse', 'depot', 'jump-points', ...array_column($warehouseData['structures'], 'slug')], true))) {
            throw $this->createNotFoundException();
        }
        if (in_array($service, ['warehouse', 'atelier', 'command'], true) && $request->query->getString('view') === 'chantier') {
            return $this->render('player/guild_hall_construction.html.twig', [
                'service' => $service,
                'guild' => $guild,
                'hall' => $hall,
                'warehouse' => $warehouseData,
                'may_build' => $mayAct && $policy->canCommand($actor, $guild),
            ]);
        }
        $selectedColony = (int) $request->getSession()->get('selected_planet_'.$actor->id, 0);
        $purpose = match ($service) { 'atelier' => 'donation', 'command' => 'station', default => '' };
        $donation = ($warehouseData['atelier_built'] ?? false) && $purpose === 'donation';
        $station = ($warehouseData['command_built'] ?? false) && $purpose === 'station';
        $convoyData = ($service === 'depot' || $donation || $station) && $mayAct && ($warehouseData['enabled'] ?? false)
            ? $convoy->describe($actor, $request->query->getInt('convoy_origin', $selectedColony), $donation || $station) : null;
        if ($convoyData !== null) {
            $convoyData['donation_available'] = $warehouseData['atelier_built'];
            $convoyData['station_available'] = $warehouseData['command_built'];
            $convoyData['ship_donation'] = $donation;
            $convoyData['command_station'] = $station;
        }
        $review = $convoyData !== null ? $request->getSession()->get(self::CONVOY_REVIEW) : null;
        if ($convoyData !== null && is_array($review) && $review['actor'] === $actor->id && $review['hall'] === $hall->id
            && $review['guild'] === $guild->id && $review['origin'] === $convoyData['origin']?->id && $review['expires'] >= $clock->now()->getTimestamp()
            && ($review['ship_donation'] ?? false) === $convoyData['ship_donation']
            && ($review['command_station'] ?? false) === $convoyData['command_station']
            && $review['key'] === $request->query->getString('review')) {
            $convoyData['review'] = $review;
        }

        $deliveryData = null;
        $manufacturing = null;
        if (($service === 'atelier') && $mayAct && ($warehouseData['enabled'] ?? false) && ($warehouseData['atelier_built'] ?? false)
            && $policy->allows($guildMember, DiplomacyAccessPolicy::ATELIER_DELIVERY)) {
            $deliveryData = $delivery->describe($actor, $hall);
            $manufacturing = [
                'colonies' => $game->planets($actor->universe, $actor),
                'active' => $game->one(GuildAtelierManufacturingOrder::class, ['hall' => $hall, 'completedAt' => null]),
                'choices' => [],
            ];
            $config = $catalog->forUniverse($actor->universe);
            $manufacturing['maximum'] = min(100_000_000, (int) $config['limits']['max_fleet_size']);
            foreach ($config['catalog']['ships'] as $slug => $definition) {
                foreach (GameCatalog::TIERS as $tier) {
                    $ship = $catalog->withTier($definition, $tier);
                    if (($ship['mobile'] ?? true) !== false && !isset($ship['economic_unit'])) {
                        $manufacturing['choices'][$slug.':'.$tier] = $ship['label'] ?? 'Unité archivée';
                        $manufacturing['families'][$slug][$tier] = $ship['label'] ?? 'Unité archivée';
                    }
                }
            }
            $proposal = $request->getSession()->get(self::MANUFACTURING_REVIEW);
            if (is_array($proposal) && $proposal['actor'] === $actor->id && $proposal['guild'] === $guild->id
                && $proposal['hall'] === $hall->id && $proposal['expires'] >= $clock->now()->getTimestamp()
                && hash_equals($proposal['key'], $request->query->getString('manufacturing_review'))) {
                $manufacturing['review'] = $proposal;
            }
            $saved = $request->getSession()->get(self::DELIVERY_REVIEW);
            if (is_array($saved) && $saved['actor'] === $actor->id && $saved['guild'] === $guild->id
                && $saved['hall'] === $hall->id && $saved['expires'] >= $clock->now()->getTimestamp()
                && $saved['key'] === $request->query->getString('delivery_review')) {
                $deliveryData['review'] = $saved;
            }
        }

        $dockData = null;
        if (($service === 'dock') && $mayAct && ($warehouseData['enabled'] ?? false) && ($warehouseData['dock_built'] ?? false)) {
            $dockData = $dock->describe($actor, $request->query->getInt('dock_origin', $selectedColony));
            $saved = $request->getSession()->get(self::DOCK_REVIEW);
            if (is_array($saved) && $saved['actor'] === $actor->id && $saved['guild'] === $guild->id
                && $saved['hall'] === $hall->id && $saved['origin'] === $dockData['origin']?->id
                && $saved['expires'] >= $clock->now()->getTimestamp()
                && hash_equals($saved['key'], $request->query->getString('dock_review'))) {
                $dockData['review'] = $saved;
            }
        }

        $dockQueue = in_array($service, ['', 'dock'], true) && ($warehouseData['dock_built'] ?? false)
            ? $dock->queue($actor, $hall, $clock->now(), $dockData['catalog'] ?? null) : null;

        $mayBuild = $mayAct && $policy->canCommand($actor, $guild);

        $jumpData = $hall?->placedAt !== null && ($service === '' || $service === 'jump-points') ? $jumps->describe($hall, $mayBuild) : null;
        if ($service === 'jump-points' && empty($jumpData['quote']) && empty($jumpData['points'])) {
            throw $this->createNotFoundException();
        }
        return $this->render($service === '' ? 'player/guild_hall.html.twig' : 'player/guild_hall_service.html.twig', [
            'service' => $service,

            'guild' => $guild,
            'warehouse' => $warehouseData,
            'convoy' => $convoyData,
            'next_material_delivery' => $warehouseData && $service === '' ? $convoyRepository->nextMaterialDelivery($actor, $hall) : null,
            'atelier_delivery' => $deliveryData,
            'atelier_manufacturing' => $manufacturing,
            'dock' => $dockData,
            'dock_queue' => $dockQueue,
            'received_donations' => ($service === 'atelier') && $hall?->placedAt !== null ? $convoy->receivedDonations($actor, $hall) : [],
            'may_build_at_hall' => $mayBuild,
            'jumps' => $jumpData,
            'relay' => ($service === 'relay') && $hall?->placedAt !== null ? $relay->forHall($actor) : null,
            'hall' => $hall,
            'required' => $target,
            'remaining' => $remaining,
            'required_donors' => $requiredDonors,
            'minimum_donor_strength' => $minimum,
            'qualified_donors' => $qualified,
            'current_roster' => $roster,
            'personal' => $personal,
            'personal_remaining' => max(0, $minimum - $personal),
            'maximum' => $maximum,
            'ordinary_limit' => $limits['ordinary'],
            'qualifies_from' => $limits['qualifiesFrom'],
            'resource_fields' => $this->funding->fields($maximum),
            'sharing_member' => ($warehouseData['enabled'] ?? false) ? $guildMember : null,
            'may_act' => $mayAct,
            'may_place' => $mayPlace,
            'colonies' => $maximum > 0 ? $game->colonyChoices($actor) : [],
            'search' => $query,
            'after' => $after,
            'sites' => array_slice($sites, 0, GuildHallRepository::SITE_PAGE_SIZE),
            'next_site' => count($sites) > GuildHallRepository::SITE_PAGE_SIZE ? $sites[GuildHallRepository::SITE_PAGE_SIZE - 1]->id : null,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/guildes/hall/{hallId}/modernisations', name: 'app_guild_hall_dock_queue', requirements: ['hallId' => '\d+'], methods: ['GET'])]
    public function dockQueue(int $hallId, Request $request, GuildDockView $dock, ClockInterface $clock): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $hall = $this->halls->forGuild($guild);
        if ($hall?->id !== $hallId || $actor->id !== $request->query->getInt('empire') || $hall->placedAt === null) {
            throw $this->createNotFoundException();
        }
        return $this->render('player/_guild_dock_lots.html.twig', [
            'queue' => $dock->queue($actor, $hall, $clock->now()),
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/guildes/hall/partage', name: 'app_guild_hall_share', methods: ['POST'])]
    public function share(Request $request, \App\Service\Guild\GuildProductionCollection $collection): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $hallId = $request->request->getInt('hall');
        $memberId = $request->request->getInt('member');
        if (!$this->isCsrfTokenValid('hall_share_'.$hallId.'_'.$memberId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        try {
            $enabled = $request->request->getString('enabled');
            if (!in_array($enabled, ['0', '1'], true)) throw new \DomainException('Choix de partage invalide.');
            $collection->setPreference($actor, $guild->id, $hallId, $memberId, $enabled === '1');
            $this->addFlash('success', $enabled === '1' ? 'Votre partage de production est activé.' : 'Votre partage de production est désactivé.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }
        return $this->redirectToRoute('app_guild_hall', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/guildes/hall/donner', name: 'app_guild_hall_contribute', methods: ['POST'])]
    #[Route('/guildes/hall/placer', name: 'app_guild_hall_place', methods: ['POST'])]
    public function submit(Request $request, GuildHallService $service): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $place = $request->attributes->get('_route') === 'app_guild_hall_place';
        $action = $place ? 'place' : 'donate';
        if (!$this->isCsrfTokenValid('guild_hall_'.$action.'_'.$guild->id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        try {
            $revision = $request->request->getInt('revision', -1);
            if ($place) {
                if ($request->request->getString('confirm') !== '1') {
                    throw new \DomainException('Confirmez l’emplacement avant de placer le Hall.');
                }
                $service->place($actor, $guild->id, $request->request->getInt('system_id'), $revision);
                $this->addFlash('success', 'Votre Hall est installé dans le système choisi.');
            } else {
                $service->contribute($actor, $guild->id, $request->request->getInt('planet_id'), $revision, $request->request->all('resources'));
                $this->addFlash('success', 'Votre don a été ajouté à la construction du Hall.');
            }
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->redirectToRoute('app_guild_hall', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/guildes/hall/entrepot/construire', name: 'app_guild_hall_build_warehouse', methods: ['POST'])]
    public function buildWarehouse(Request $request, GuildHallBuildingOrders $orders): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $hallId = $request->request->getInt('hall_id');
        if (!$this->isCsrfTokenValid('guild_hall_build_warehouse_'.$guild->id.'_'.$hallId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        try {
            if ($request->request->getString('confirm') !== '1') {
                throw new \DomainException('Confirmez la dépense des matériaux de guilde.');
            }
            $orders->start($actor, $guild->id, $hallId, GuildHallBuilding::WAREHOUSE, $request->request->getInt('level', -1));
            $this->addFlash('success', 'La construction de l’entrepôt est lancée.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->returnToService('warehouse', ['view' => 'chantier']);
    }

    #[Route('/guildes/hall/installations/{slug}/construire', name: 'app_guild_hall_build_structure', requirements: ['slug' => 'atelier|dock|relay|command'], methods: ['POST'])]
    public function buildStructure(Request $request, string $slug, GuildHallBuildingOrders $orders): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $hallId = $request->request->getInt('hall_id');
        if (!$this->isCsrfTokenValid('guild_hall_build_'.$slug.'_'.$guild->id.'_'.$hallId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        try {
            if ($request->request->getString('confirm') !== '1') {
                throw new \DomainException('Confirmez la dépense des matériaux de guilde.');
            }
            $orders->start($actor, $guild->id, $hallId, $slug, $request->request->getInt('level', -1));
            $this->addFlash('success', 'Chantier lancé : '.GuildHallWarehouseView::STRUCTURES[$slug].'.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        $params = ['_fragment' => 'hall-structure-'.$slug];
        if (in_array($slug, ['atelier', 'command'], true)) {
            $params['view'] = 'chantier';
        }
        return $this->returnToService($slug, $params);
    }

    #[Route('/guildes/hall/convoi', name: 'app_guild_hall_send_convoy', methods: ['POST'])]
    #[Route('/guildes/hall/atelier/don', name: 'app_guild_hall_donate_ships', defaults: ['shipDonation' => true], methods: ['POST'])]
    #[Route('/guildes/hall/centre/stationner', name: 'app_guild_hall_station_fleet', defaults: ['commandStation' => true], methods: ['POST'])]
    public function sendConvoy(Request $request, GuildHallConvoyDeparture $departure, ClockInterface $clock, bool $shipDonation = false, bool $commandStation = false): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $hallId = $request->request->getInt('hall_id');
        $tokenScope = $commandStation ? 'guild_hall_station_' : ($shipDonation ? 'guild_hall_atelier_donation_' : 'guild_hall_convoy_');
        if (!$this->isCsrfTokenValid($tokenScope.$guild->id.'_'.$hallId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        $origin = $request->request->getInt('origin');
        $session = $request->getSession();
        $redirect = ['convoy_origin' => $origin, '_fragment' => 'hall-convoy-title'];
        if ($commandStation) {
            $redirect['convoy_purpose'] = 'station';
        } elseif ($shipDonation) {
            $redirect['convoy_purpose'] = 'donation';
        }
        try {
            if ($request->request->getString('confirm') === '1') {
                $review = $session->get(self::CONVOY_REVIEW);
                if (!is_array($review) || $review['actor'] !== $actor->id || $review['guild'] !== $guild->id
                    || $review['hall'] !== $hallId || $review['origin'] !== $origin
                    || ($review['ship_donation'] ?? false) !== $shipDonation
                    || ($review['command_station'] ?? false) !== $commandStation
                    || $review['key'] !== $request->request->getString('request_key') || $review['expires'] < $clock->now()->getTimestamp()) {
                    throw new \DomainException('Devis expiré ou déjà utilisé. Vérifiez à nouveau le trajet.');
                }
                $session->remove(self::CONVOY_REVIEW);
                $receipt = $departure->send(
                    $actor, $guild->id, $hallId, $origin, $review['ships'], $review['speed'] / 100,
                    $review['cargo'], $review['key'], $review['quote']['fingerprint'], $shipDonation, $commandStation,
                );
                $this->addFlash('success', $receipt !== null
                    ? ($commandStation
                        ? 'Flotte envoyée vers le Centre. Elle reste votre propriété et pourra être rappelée depuis Flottes → À quai.'
                        : ($shipDonation
                        ? 'Don envoyé. Les vaisseaux rejoindront le stock de l’Atelier à l’arrivée si le Hall les accepte.'
                        : 'Convoi envoyé. Le carburant aller-retour est réservé.'))
                    : 'Ce convoi a déjà été envoyé.');
            } else {
                $ships = [];
                foreach ($request->request->all('ships') as $slug => $ranks) {
                    if (!is_array($ranks)) {
                        throw new \DomainException('Composition du convoi invalide.');
                    }
                    $ships[$slug] = array_filter(array_map(self::convoyQuantity(...), $ranks));
                }
                $ships = array_filter($ships);
                $freight = array_filter(array_map(self::convoyQuantity(...), $request->request->all('cargo')));
                $speed = $request->request->getInt('speed', 100);
                if ($speed < 10 || $speed > 100 || $speed % 10 !== 0) {
                    throw new \DomainException('Choisissez une vitesse entre 10 et 100 %.');
                }

                $quote = $departure->preview($actor, $guild->id, $hallId, $origin, $ships, $speed / 100, $freight, $shipDonation, $commandStation);
                $key = bin2hex(random_bytes(16));
                $session->set(self::CONVOY_REVIEW, [
                    'key' => $key, 'expires' => $clock->now()->getTimestamp() + 300,
                    'actor' => $actor->id, 'guild' => $guild->id, 'hall' => $hallId, 'origin' => $origin,
                    'ships' => $ships, 'cargo' => $freight, 'speed' => $speed, 'quote' => $quote, 'ship_donation' => $shipDonation,
                    'command_station' => $commandStation,
                ]);
                $redirect['review'] = $key;
            }
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->returnToService($commandStation ? 'command' : ($shipDonation ? 'atelier' : 'depot'), $redirect);
    }

    #[Route('/guildes/hall/atelier/livraison', name: 'app_guild_hall_atelier_delivery', methods: ['POST'])]
    public function sendAtelierDelivery(
        Request $request,
        GuildAtelierDeliveryPlanning $planning,
        GuildAtelierDeliveryDeparture $departure,
        ClockInterface $clock,
    ): Response {
        [$actor, $guild] = $this->contextForHall();
        $input = $request->request;
        $hallId = $input->getInt('hall_id');
        if (!$this->isCsrfTokenValid('guild_hall_atelier_delivery_'.$guild->id.'_'.$hallId, $input->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        $session = $request->getSession();
        $redirect = ['_fragment' => 'hall-atelier-delivery'];
        try {
            if ($input->getString('confirm') === '1') {
                $review = $session->get(self::DELIVERY_REVIEW);
                if (!is_array($review) || $review['actor'] !== $actor->id || $review['guild'] !== $guild->id
                    || $review['hall'] !== $hallId || !hash_equals($review['key'], $input->getString('request_key'))
                    || $review['expires'] < $clock->now()->getTimestamp()) {
                    throw new \DomainException('Devis expiré ou déjà utilisé. Vérifiez à nouveau le trajet.');
                }
                $session->remove(self::DELIVERY_REVIEW);
                $shipment = $departure->start(
                    $actor, $guild->id, $hallId, $review['destination'], $review['ships'],
                    $review['speed'] / 100, $review['key'], $review['fingerprint'],
                );
                $this->addFlash('success', $shipment !== null
                    ? 'Livraison envoyée depuis l’Atelier. Les vaisseaux arrivent chez le membre, ou reviennent au Hall si la livraison échoue.'
                    : 'Cette livraison a déjà été envoyée.');
            } else {
                $ships = [];
                foreach ($input->all('ships') as $slug => $ranks) {
                    if (!is_array($ranks)) {
                        throw new \DomainException('Composition de livraison invalide.');
                    }
                    $ships[$slug] = array_filter(array_map(self::convoyQuantity(...), $ranks));
                }
                $speed = $input->getInt('speed', 100);
                if ($speed < 10 || $speed > 100 || $speed % 10 !== 0) {
                    throw new \DomainException('Choisissez une vitesse entre 10 et 100 %.');
                }
                $plan = $planning->preview($actor, $guild->id, $hallId, $input->getInt('destination'), array_filter($ships), $speed / 100);
                $key = bin2hex(random_bytes(16));
                $session->set(self::DELIVERY_REVIEW, [
                    'key' => $key, 'expires' => $clock->now()->getTimestamp() + 300,
                    'actor' => $actor->id, 'guild' => $guild->id, 'hall' => $hallId,
                    'destination' => $plan->destination->id, 'destination_name' => $plan->destination->name,
                    'recipient' => $plan->destination->owner?->player?->username,
                    'speed' => $speed, 'ships' => $plan->composition, 'seconds' => $plan->seconds,
                    'fuel' => $plan->fuel, 'fingerprint' => $plan->fingerprint(),
                ]);
                $redirect['delivery_review'] = $key;
            }
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->returnToService('atelier', $redirect);
    }

    #[Route('/guildes/hall/atelier/fabriquer', name: 'app_guild_hall_atelier_manufacturing', methods: ['POST'])]
    public function manufacture(Request $request, GuildAtelierManufacturing $atelier, ClockInterface $clock): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $input = $request->request;
        $hallId = $input->getInt('hall_id');
        if (!$this->isCsrfTokenValid('guild_hall_atelier_manufacturing_'.$guild->id.'_'.$hallId, $input->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }

        $session = $request->getSession();
        $redirect = ['_fragment' => 'hall-atelier-manufacturing'];
        try {
            if ($input->getString('confirm') === '1') {
                $review = $session->get(self::MANUFACTURING_REVIEW);
                if (!is_array($review) || $review['actor'] !== $actor->id || $review['guild'] !== $guild->id
                    || $review['hall'] !== $hallId || $review['expires'] < $clock->now()->getTimestamp()
                    || !hash_equals($review['key'], $input->getString('request_key'))) {
                    throw new \DomainException('Le devis a expiré. Recalculez-le avant de confirmer.');
                }
                $atelier->start(
                    $actor, $guild->id, $hallId, $review['colony'], $review['slug'], $review['tier'],
                    $review['quantity'], $review['key'], $review['quote']['confirmation'],
                );
                $session->remove(self::MANUFACTURING_REVIEW);
                $this->addFlash('success', 'Fabrication lancée. Les vaisseaux seront ajoutés au stock commun.');
            } else {
                $colony = $input->getInt('colony');
                [$slug, $tier] = array_pad(explode(':', $input->getString('hull'), 2), 2, '');
                $quantity = self::convoyQuantity($input->getString('quantity'));
                $quote = $atelier->preview($actor, $guild->id, $hallId, $colony, $slug, $tier, $quantity);
                $key = bin2hex(random_bytes(16));
                $session->set(self::MANUFACTURING_REVIEW, [
                    'key' => $key, 'expires' => $clock->now()->getTimestamp() + 300,
                    'actor' => $actor->id, 'guild' => $guild->id, 'hall' => $hallId,
                    'colony' => $colony, 'slug' => $slug, 'tier' => $tier, 'quantity' => $quantity, 'quote' => $quote,
                ]);
                $redirect['manufacturing_review'] = $key;
            }
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->returnToService('atelier', $redirect);
    }

    #[Route('/guildes/hall/dock/moderniser', name: 'app_guild_hall_dock', methods: ['POST'])]
    public function modernize(Request $request, GuildDockService $dock, ClockInterface $clock): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $input = $request->request;
        $hallId = $input->getInt('hall_id');
        if (!$this->isCsrfTokenValid('guild_hall_dock_'.$guild->id.'_'.$hallId, $input->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }
        $session = $request->getSession();
        $redirect = ['_fragment' => 'hall-dock'];
        try {
            if ($input->getString('confirm') === '1') {
                $review = $session->get(self::DOCK_REVIEW);
                if (!is_array($review) || $review['actor'] !== $actor->id || $review['guild'] !== $guild->id
                    || $review['hall'] !== $hallId || $review['expires'] < $clock->now()->getTimestamp()
                    || !hash_equals($review['key'], $input->getString('request_key'))) {
                    throw new \DomainException('Devis expiré ou déjà utilisé. Recalculez la modernisation.');
                }
                $session->remove(self::DOCK_REVIEW);
                $redirect['dock_origin'] = $review['origin'];
                if (isset($review['quotes'])) {
                    $dock->reserveFleet($actor, $guild->id, $hallId, $review['origin'], $review['key'], $review['quotes']);
                } else {
                    $quote = $review['quote'];
                    $dock->reserve($actor, $guild->id, $hallId, $review['origin'], $review['key'],
                        $quote['ship'], $quote['source_tier'], $quote['quantity'], $quote);
                }
                $this->addFlash('success', 'Modernisation lancée. Le lot reste votre propriété pendant les travaux.');
            } else {
                $origin = $input->getInt('origin');
                $redirect['dock_origin'] = $origin;
                if ($input->has('hull')) {
                    // Les formulaires déjà ouverts peuvent encore présenter un seul lot.
                    [$ship, $tier] = array_pad(explode(':', $input->getString('hull'), 2), 2, '');
                    $quotes = [$dock->preview($actor, $guild->id, $hallId, $origin, $ship, $tier, self::convoyQuantity($input->getString('quantity')))];
                } else {
                    $composition = [];
                    foreach ($input->all('ships') as $ship => $tiers) {
                        if (!is_string($ship) || !is_array($tiers)) {
                            throw new \DomainException('Composition de flotte invalide.');
                        }
                        foreach ($tiers as $tier => $amount) {
                            $count = self::convoyQuantity($amount);
                            if ($count > 0) {
                                $composition[$ship][$tier] = $count;
                            }
                        }
                    }
                    $quotes = $dock->previewFleet($actor, $guild->id, $hallId, $origin, $composition, $input->getString('target_tier'));
                }
                $key = bin2hex(random_bytes(16));
                $session->set(self::DOCK_REVIEW, [
                    'key' => $key, 'expires' => $clock->now()->getTimestamp() + 300,
                    'actor' => $actor->id, 'guild' => $guild->id, 'hall' => $hallId,
                    'origin' => $origin, 'quotes' => $quotes, 'total_costs' => $dock->totalCosts($quotes),
                ]);
                $redirect['dock_review'] = $key;
            }
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->returnToService('dock', $redirect);
    }

    #[Route('/guildes/hall/jump-points/installer', name: 'app_guild_hall_install_jump', methods: ['POST'])]
    public function installJump(Request $request, GuildJumpConstruction $projects): Response
    {
        [$actor, $guild] = $this->contextForHall();
        $input = $request->request;
        $hallId = $input->getInt('hall_id');
        if (!$this->isCsrfTokenValid('guild_hall_jump_'.$guild->id.'_'.$hallId, $input->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Hall.');
        }

        try {
            if ($input->getString('confirm') !== '1') {
                throw new \DomainException('Confirmez la dépense des matériaux de guilde.');
            }
            $projects->start($actor, $guild->id, $hallId, $input->getInt('colony'), $input->getString('review'));
            $this->addFlash('success', 'Installation lancée. Le Jump Point sera actif à son échéance.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->returnToService('jump-points', ['_fragment' => 'hall-jump-points']);
    }

    /** Une saisie non entière ou hors bornes n’est jamais arrondie ni tronquée. */
    private static function convoyQuantity(mixed $amount): int
    {
        if ($amount === '' || $amount === '0') {
            return 0;
        }
        if (!is_string($amount) || !preg_match('/^[1-9][0-9]{0,8}$/D', $amount) || (int) $amount > 100_000_000) {
            throw new \DomainException('Saisissez une quantité entière entre 0 et 100 000 000.');
        }

        return (int) $amount;
    }

    /** @return array{PlayerUniverse, Guild, int, GuildMember} */
    private function contextForHall(): array
    {
        $actor = $this->context->membership();
        $member = $this->relations->guildMembership($actor);
        $guild = $member?->guild;
        $target = $this->funding->target($actor->universe);
        if (!$guild || $target === null || !$this->funding->availableIn($actor->universe)) {
            throw $this->createNotFoundException('Hall de guilde indisponible.');
        }

        return [$actor, $guild, $target, $member];
    }
    private function returnToService(string $service, array $parameters = []): Response
    {
        return $this->redirectToRoute('app_guild_hall_service', ['service' => $service] + $parameters, Response::HTTP_SEE_OTHER);
    }

}
