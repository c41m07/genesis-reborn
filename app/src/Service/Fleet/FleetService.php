<?php
namespace App\Service\Fleet;
use App\Entity\GameEvent;
use App\Service\Voraclys\{VoraclysDamageForecast, VoraclysHunt, VoraclysRoaming, VoraclysSorties};
use App\Service\Report\DiplomaticReportWriter;
use App\Service\Guild\{GuildCommandSortieArrival, GuildCommandSortieDeparture, GuildCommandSortieReturn, GuildHallConvoyWorker, GuildJumpLink};
use App\Entity\{Fleet,FleetShip,GuildHallConvoy,Planet,PlayerUniverse,SolarSystem,PlayerDiscovery,PlayerTechnology};
use App\Repository\GameRepository;
use App\Manager\GameManager;
use App\Service\Colony\{ActionGuard,ResourceService};
use App\Service\Catalog\GameCatalog;
use App\Service\Boost\BoostGrantService;
use App\Service\Boost\BoostEventService;
use App\Service\Notification\NotificationService;
use Symfony\Component\Uid\Uuid;
use Psr\Clock\ClockInterface;
use App\Service\Player\FirstStepRewardPolicy;
use App\Service\Player\FirstSteps;
use App\Service\Player\VacationCalendar;
use App\Service\Boost\TimedBoostEffects;
use App\Service\Northpol\{NorthpolArrival, NorthpolFlights};
final class FleetService
{
    public const QUICK_SPY_LIMIT = 100;

    public function __construct(private GameRepository $repo,private GameManager $manager,private ActionGuard $guard,private ResourceService $resources,private GameCatalog $catalog,private MovementCalculator $calculator,private NotificationService $notifications,private ClockInterface $clock,private \App\Service\Queue\QueueService $queues,private \App\Service\Combat\CombatEventService $combats,private EspionageService $espionage,private BoostGrantService $boostGrants,private BoostEventService $boostEvents,private \App\Service\Universe\PlanetNameGenerator $planetNames,private \App\Service\Combat\TechnologyEffectCalculator $technologyEffects,private TransportService $transports,private VacationCalendar $vacations,private \App\Service\Combat\OccupationService $occupations, private \App\Service\Admin\FleetMissionTraceService $traces,private FleetNavigation $navigation,private OrbitPolicy $orbitPolicy,private OrbitRequestState $orbitRequests,private FleetRecallPlanner $recallPlanner,private \App\Service\Colony\ColonizationKitPolicy $colonizationKits,private FleetHold $hold,private FleetDispatch $dispatch,private FleetStationing $stationing,private \App\Service\Colony\EconomicUnitCapacity $economicUnits,private \App\Service\Colony\EconomicUnitDeployment $economicDeployment, private FirstSteps $firstSteps, private DiplomaticReportWriter $diplomaticReports, private FleetFuelExpenseRecorder $fuelExpenses, private TimedBoostEffects $timedBoosts, private GuildHallConvoyWorker $hallConvoys, private GuildJumpLink $jumps, private GuildCommandSortieArrival $sortieArrival, private GuildCommandSortieReturn $sortieReturn, private \App\Service\Player\Achievements $achievements, private NorthpolArrival $northpolArrival, private NorthpolFlights $northpolFlights, private VoraclysSorties $hunts, private VoraclysHunt $huntArrival, private VoraclysDamageForecast $huntForecast, private IntergalacticDeparturePolicy $intergalacticDepartures, private IntergalacticNavigation $intergalacticNavigation, private \App\Service\Combat\AttackQuota $attackQuota, private \App\Service\Universe\NpcRaids $npcRaids) {}
    private function coords(SolarSystem $s,?int $position): array { return [$s->id,$s->galaxy->id,$s->coordX,$s->coordY,$position]; }
    public function quote(PlayerUniverse $m,Planet $origin,string $mission,int $targetId,array $composition,float $ratio,array $cargo=[],float $orbitHours=0, bool $requireUnexplored = false, bool $jumpPoint = false, ?GameEvent $hunt = null, string $conquestOrder = 'colonize'): array
    {
        return $this->calculateQuote($m, $origin, $mission, $targetId, $composition, $ratio, $cargo, $orbitHours,
            $requireUnexplored, $jumpPoint, $hunt, $conquestOrder);
    }

    /** Estimation sans lancer les simulations de dégâts ni réserver les vaisseaux ou le carburant. */
    public function huntTravel(PlayerUniverse $member, Planet $origin, GameEvent $event, string $mission, array $composition, float $ratio): array
    {
        return $this->calculateQuote($member, $origin, $mission, $event->id, $composition, $ratio,
            requireUnexplored: true, hunt: $event, travelOnly: true);
    }

    private function calculateQuote(
        PlayerUniverse $m, Planet $origin, string $mission, int $targetId, array $composition, float $ratio,
        array $cargo = [], float $orbitHours = 0, bool $requireUnexplored = false, bool $jumpPoint = false,
        ?GameEvent $hunt = null, string $conquestOrder = 'colonize', bool $travelOnly = false,
    ): array
    {
        if($origin->owner?->id!==$m->id || $origin->solarSystem->galaxy->universe->id!==$m->universe->id) throw new \DomainException('Planète inaccessible.');
        $this->vacations->assertCanSendFleet($m);
        if (!in_array($conquestOrder, ['colonize', 'destroy'], true) || ($conquestOrder === 'destroy' && $mission !== 'conquer')) {
            throw new \DomainException('Ordre de conquête invalide.');
        }
        if ($hunt !== null) {
            if ($hunt->id !== $targetId || !in_array($mission, VoraclysSorties::MISSIONS, true) || $jumpPoint || $cargo !== []) {
                throw new \DomainException('Mission indisponible.');
            }
            $target = $this->hunts->destination($m, $origin, $mission, $hunt);
        } else {
            if(!in_array($mission,DestinationCatalogue::MISSIONS,true)) throw new \DomainException('Mission indisponible.');
            $target=$this->repo->find($mission==='explore'?SolarSystem::class:Planet::class,$targetId);
        }
        if(!$target) throw new \DomainException('Destination inconnue.');
        $system=$target instanceof Planet?$target->solarSystem:$target;
        if($system->galaxy->universe->id!==$m->universe->id) throw new \DomainException('Destination hors de cet univers.');
        $corridor = $this->intergalacticDepartures->corridor($m, $origin, $target, $mission, $jumpPoint);
        $known=$this->repo->one(PlayerDiscovery::class,['playerUniverse'=>$m,'solarSystem'=>$system]);
        // La reconnaissance pirate réutilise le calcul de trajet, pas la règle de départ d’une exploration.
        if ($requireUnexplored && $mission === 'explore' && $known) {
            throw new \DomainException(DestinationCatalogue::UNEXPLORED_SYSTEM_UNAVAILABLE);
        }
        if($hunt === null && $mission!=='explore' && !$known) throw new \DomainException('Explorez ce système avant de cibler une planète.');
        if($mission !== VoraclysSorties::DEFEND && $target instanceof Planet && $target->id===$origin->id) throw new \DomainException('Choisissez une autre planète.');
        if($target instanceof Planet && $target->owner!==null && $this->vacations->isActive($target->owner)) throw new \DomainException('Cet empire est protégé par le mode vacances.');
        if($mission==='spy' && (!$target instanceof Planet || $target->owner?->id===$m->id)) throw new \DomainException('L’espionnage cible une planète occupée par un autre joueur ou un monde PNJ connu.');
        if($mission==='station' && $target->owner?->id!==$m->id) throw new \DomainException('Le stationnement exige une colonie de votre empire.');
        if($mission==='transport' && !$this->transports->canReceive($m,$target)) throw new \DomainException('Cette planète n’accepte pas vos transports.');
        if($mission==='attack' && !$this->combats->canAttack($m,$target instanceof Planet?$target:null)) throw new \DomainException('Cette planète ne peut pas être attaquée.');
        if($mission==='conquer' && !$this->combats->canConquer($m,$target instanceof Planet?$target:null)) throw new \DomainException('La conquête n’est pas activée ou cette planète ne peut pas être prise.');
        if($mission==='defend' && !$this->combats->canDefend($m,$target instanceof Planet?$target:null)) throw new \DomainException('Cette planète ne peut pas être défendue depuis cet univers.');
        if($mission==='orbit' && !$this->orbitPolicy->canRequest($m,$target instanceof Planet?$target:null)) throw new \DomainException('L’orbite nécessite une planète alliée ou neutre appartenant à un joueur actif de cet univers.');
        if(!is_finite($orbitHours) || $orbitHours<0 || $orbitHours>Fleet::MAX_ORBIT_HOURS || ($mission==='orbit' && ($orbitHours<1 || floor($orbitHours)!==$orbitHours)) || ($mission!=='orbit' && $orbitHours!=0)) throw new \DomainException('Durée d’orbite invalide. Choisissez entre 1 et 168 heures.');
        if($mission==='colonize' && ($target->owner!==null || $target->npcPlanet)) throw new \DomainException('Cette planète doit être conquise ou n’est pas vierge.');
        $config=$this->catalog->forUniverse($m->universe);$planetLimit=$this->planetLimit($m,$config);
        if($mission==='conquer' && $conquestOrder !== 'destroy' && count($this->repo->planets($m->universe,$m)) >= $planetLimit) throw new \DomainException('Limite de colonies atteinte; une planète conquise occupe un emplacement.');
        if($mission==='colonize' && count($this->repo->planets($m->universe,$m)) >= $planetLimit) throw new \DomainException('Limite de colonies atteinte.');
        $idle=$this->repo->one(Fleet::class,['homePlanet'=>$origin,'playerUniverse'=>$m,'status'=>'idle']);$stock=[];
        if($idle) foreach($this->repo->all(FleetShip::class,['fleet'=>$idle]) as $s) $stock[$s->slug][$s->tier]=$s->quantity;
        $ships=[];$valid=[];$adjusted=false;$remaining=max(0,(int)$config['limits']['max_fleet_size']);
        foreach($composition as $slug=>$ranks){if(!isset($config['catalog']['ships'][$slug]))throw new \DomainException('Vaisseau inconnu.');if(!is_array($ranks))$ranks=['basic'=>$ranks];foreach($ranks as $tier=>$amount){
            if(!in_array($tier,GameCatalog::TIERS,true))throw new \DomainException('Rang de vaisseau invalide.');
            $requested=filter_var($amount,FILTER_VALIDATE_INT);if($requested===false||$requested<0)throw new \DomainException('Quantité de vaisseaux invalide.');
            $n=min($requested,$stock[$slug][$tier]??0,$remaining);$remaining-=$n;$adjusted=$adjusted||$n!==$requested;if(!$n)continue;
            $ship=$this->catalog->getTierForUniverse($m->universe,'ships',(string)$slug,(string)$tier);$ship['quantity']=$n;$ship['tier']=$tier;
            $role = $hunt === null ? $mission : ($mission === VoraclysSorties::DEFEND ? 'defend' : 'attack');
            if (($ship['mobile']??true)===false || (isset($ship['allowed_missions']) && !in_array($role,$ship['allowed_missions'],true))) throw new \DomainException($ship['label'].' ne peut pas participer à cette mission.');
            $ships[]=$ship;$valid[$slug][$tier]=$n;
        }}
        if (($hunt !== null || $conquestOrder === 'destroy') && !array_filter($ships, static fn (array $ship): bool => ($ship['base_attack'] ?? 0) > 0)) {
            throw new \DomainException('Ajoutez au moins un vaisseau armé.');
        }
        if($mission==='station') $this->economicUnits->allocate($target,$valid);
        $fleetSize=0;foreach($valid as $ranks)foreach($ranks as $amount)$fleetSize+=$amount;if($fleetSize>$config['limits']['max_fleet_size'])throw new \DomainException('Flotte trop grande.');
        $hasSlug=static fn(string $slug):bool=>array_sum($valid[$slug]??[])>0;
        if($mission==='attack' && $target instanceof Planet && $target->owner?->id===$m->id) throw new \DomainException('Vous ne pouvez pas attaquer votre propre colonie.');
        if($mission==='explore' && !$hasSlug('probe')) throw new \DomainException('Une sonde exploratrice est nécessaire.');
        if($mission==='spy' && (empty($valid['probe']) || count(array_filter($valid,static fn($ranks)=>array_sum($ranks)>0))!==1)) throw new \DomainException('Une mission d’espionnage exige une ou plusieurs sondes, sans escorte.');
        if(in_array($mission,['colonize','conquer'],true) && $conquestOrder !== 'destroy' && !$hasSlug('colony_ship')) throw new \DomainException('Un vaisseau colonie survivant est nécessaire à cette mission.');
        $reinforcement=$mission==='defend' && $target instanceof Planet && $this->occupations->activeFor($target)!==null;
        $occupationSeconds = $mission === 'conquer' && $this->occupations->isEnabled($m->universe)
            ? \App\Service\Combat\OccupationPolicy::DURATION_SECONDS : 0;
        $windowHours=$reinforcement?$this->occupations->reinforcementHours($target):($occupationSeconds > 0 ? $occupationSeconds / 3600 :(($hunt !== null || in_array($mission,['attack','conquer','defend'],true))?((int)($this->catalog->rules()['combat_window_seconds']??600)/3600):($mission==='orbit'?$orbitHours:0)));
        $techLevels=$this->repo->levelsByTier(PlayerTechnology::class,['playerUniverse'=>$m]);
        $ships=$this->technologyEffects->applyToShips($ships,$techLevels,$m->universe);
        // Les missions ordinaires figent le tarif de l’aller dans la navigation.
        // Les trajets de campagne, de marché et de guilde n’emploient pas ce bonus.
        $freightFactor = 1.0;
        if (in_array($mission, ['transport', 'station', 'explore', 'colonize'], true)) {
            $now = $this->clock->now();
            $effect = $this->timedBoosts->windows($m, $now, $now)[0]->operationType ?? null;
            if ($effect === TimedBoostEffects::CIVIL_FUEL) {
                $factor = TimedBoostEffects::definition($effect)['factor'];
                foreach ($ships as &$ship) {
                    $ship['fuel_travel_system'] *= $factor;
                    $ship['fuel_travel_galaxy'] *= $factor;
                }
                unset($ship);
            } elseif ($effect === TimedBoostEffects::CIVIL_FREIGHT && in_array($mission, ['transport', 'station'], true)) {
                $freightFactor = TimedBoostEffects::definition($effect)['factor'];
            }
        }
        if ($jumpPoint && (!$target instanceof Planet || !$this->jumps->available($m, $origin, $target))) {
            throw new \DomainException('Le lien Jump Point n’est plus disponible. Préparez le trajet normal ou vérifiez les colonies équipées.');
        }
        $start = $this->coords($origin->solarSystem, $origin->position);
        $end = $this->coords($system, $target instanceof Planet ? $target->position : null);
        $timeMultiplier = $config['multipliers']['travel_time'];
        $fuelPolicy = $this->catalog->rules()['fuel_ratio_policy'];
        $quote = $corridor === null
            ? $this->calculator->quote($start, $end, $ships, $ratio, $timeMultiplier * ($jumpPoint ? 0.5 : 1.0), $fuelPolicy, $windowHours, $jumpPoint ? 2.0 : 1.0)
            : $this->intergalacticNavigation->quote($start, $end, $corridor, $ships, $ratio, $timeMultiplier, $fuelPolicy, $windowHours);
        if ($jumpPoint) {
            $quote['jump_point'] = true;
        }
        if ($freightFactor > 1.0) {
            // L’ajout concerne seulement le fret ; sans bonus, le devis conserve
            // exactement son contrat d’origine (dont le zéro entier des sondes).
            $extraFreight = $quote['cargo_capacity'] * ($freightFactor - 1.0);
            $quote['cargo_capacity'] += $extraFreight;
            $quote['freight_capacity'] += $extraFreight;
        }
        $shipsAdjusted=$adjusted;
        $requestedCargo=[];
        foreach($cargo as $resource=>$amount) {
            if(!array_key_exists($resource,$this->catalog->rules()['resources'])) throw new \DomainException('Ressource inconnue.');
            $n=filter_var($amount,FILTER_VALIDATE_INT);
            if($n===false || $n<0) throw new \DomainException('Fret invalide.');
            $requestedCargo[$resource]=$n;
        }
        if(!in_array($mission,['transport','station'],true) && array_sum($requestedCargo)>0) throw new \DomainException('Le fret est réservé au transport et au stationnement.');
        if ($travelOnly && $hunt !== null) {
            if ($adjusted) {
                throw new \DomainException('Vérifiez les vaisseaux disponibles et la limite de flotte.');
            }
            $fuel = $this->hold->departure($idle, $valid, $quote['total_fuel']);
            $stock = $this->resources->snapshot($origin)['hydrogen']['stock'] ?? 0;

            return [
                'seconds' => $quote['seconds'],
                'total_fuel' => $quote['total_fuel'],
                'fuel_missing' => max(0, $fuel['planet_fuel'] - $stock),
                'over_capacity' => $quote['total_fuel'] > $quote['capacity'] + 1e-6,
            ];
        }
        if($quote['total_fuel']>$quote['capacity']+1e-6) throw new \DomainException('Capacité insuffisante pour le carburant aller-retour. Réduisez la vitesse ou ajoutez un transporteur.');
        $fuelSource=$this->hold->departure($idle,$valid,$quote['total_fuel']);
        $snapshot=$this->resources->snapshot($origin);$available=[];$freight=[];$space=$quote['freight_capacity'];
        $hydrogenStock = (float) ($snapshot['hydrogen']['stock'] ?? 0);
        $fuelMissing = max(0.0, $fuelSource['planet_fuel'] - $hydrogenStock);
        foreach($this->catalog->rules()['resources'] as $resource=>$label) {
            $available[$resource]=(int)floor(min(100000000,max(0,($snapshot[$resource]['stock']??0)-($resource==='hydrogen'?$fuelSource['planet_fuel']:0))));
        }
        if ($hunt !== null) {
            if ($adjusted || $fuelSource['planet_fuel'] > ($snapshot['hydrogen']['stock'] ?? 0)) {
                throw new \DomainException('Les vaisseaux ou l’hydrogène disponibles ne suffisent pas pour ce départ.');
            }
            if ($mission === VoraclysSorties::INTERCEPT
                && $this->clock->now()->getTimestamp() + $quote['seconds'] >= $hunt->parameters['voraclys']['impact_at']) {
                throw new \DomainException('Votre flotte atteindrait le système après la fermeture de l’interception.');
            }
            if ($hunt->parameters['voraclys']['phase'] === 'resting'
                && $this->clock->now()->getTimestamp() + $quote['seconds'] >= $hunt->endsAt->getTimestamp()) {
                throw new \DomainException('Cette flotte arriverait après la fin de l’apparition.');
            }
        }
        foreach($requestedCargo as $resource=>$requested) {
            $n=(int)min($requested,$available[$resource],max(0,floor($space)));
            $adjusted=$adjusted||$n!==$requested;
            if($n) $freight[$resource]=$n;
            $space-=$n;
        }
        $maximum=[];$loaded=array_sum($freight);
        foreach($available as $resource=>$amount) $maximum[$resource]=(int)min($amount,max(0,floor($quote['freight_capacity']-$loaded+($freight[$resource]??0))));
        $quota = $mission === 'attack' ? $this->attackQuota->forPilot($m, $target->owner) : null;
        if ($mission === 'conquer') $quote['conquest_occupation_seconds'] = $occupationSeconds;
        return ['attack_quota' => $quota]+$quote+$fuelSource+['movement_ships'=>$ships,'target'=>$target,'system'=>$system,'composition'=>$valid,'freight'=>$freight,'idle'=>$idle,'cargo_available'=>$available,'cargo_maximum'=>$maximum,'ship_available'=>$stock,'ship_adjusted'=>$shipsAdjusted,'adjusted'=>$adjusted,
            'hydrogen_stock'=>$hydrogenStock,'fuel_missing'=>$fuelMissing];
    }

    /** L’univers est déjà verrouillé. Relire la cible avant les contrôles d’acquisition et de diplomatie. */
    private function lockHuntForQuote(GameEvent $hunt, PlayerUniverse $member): void
    {
        if ($hunt->universe?->id !== $member->universe->id) {
            throw new \DomainException('Apparition inaccessible.');
        }
        $this->manager->lockCurrent($hunt);
        $targetId = $hunt->parameters['voraclys']['target'] ?? null;
        if ($targetId !== null) {
            $planet = $this->repo->find(Planet::class, $targetId);
            if ($planet && $planet->solarSystem->galaxy->universe->id === $member->universe->id) {
                $this->manager->lockCurrent($planet);
            }
        }
    }

    private function planetLimit(PlayerUniverse $membership,array $config): int
    {
        $definition=$config['catalog']['technologies']['colonial_expansion']??null;$effect=$definition['effect']??null;
        if(!is_array($effect)||($effect['type']??null)!=='planet_limit')return max(0,(int)$config['limits']['max_planets']-$this->occupations->reservedSlots($membership));
        $ranks=$this->repo->levelsByTier(PlayerTechnology::class,['playerUniverse'=>$membership])['colonial_expansion']??[];
        return max(0,GameCatalog::colonyLimit($ranks,$effect,(int)$config['limits']['max_planets'])-$this->occupations->reservedSlots($membership));
    }

    public function preview(PlayerUniverse $m,Planet $origin,string $mission,int $targetId,array $composition,float $ratio,array $cargo=[],float $orbitHours=0, bool $jumpPoint = false, ?GameEvent $hunt = null, string $conquestOrder = 'colonize'): array
    {
        return $this->manager->transaction(function()use($m,$origin,$mission,$targetId,$composition,$ratio,$cargo,$orbitHours,$jumpPoint,$hunt,$conquestOrder){
            // Prendre les verrous avant de charger les règles d’univers ou d’ouvrir un instantané de lecture.
            $this->guard->lock($m,$origin,currentReads: true);
            if ($hunt !== null) {
                $this->lockHuntForQuote($hunt, $m);
            }
            $this->queues->synchronize($m);
            $q=$this->quote($m,$origin,$mission,$targetId,$composition,$ratio,$cargo,$orbitHours, requireUnexplored: true, jumpPoint: $jumpPoint, hunt: $hunt, conquestOrder: $conquestOrder);
            // La projection décrit cette lecture. Seules les conditions du devis engagent le départ.
            $review = $hunt === null ? [] : [
                'hunt_review' => $this->hunts->review($hunt, $origin, $q),
                'damage_forecast' => $this->huntForecast->series($hunt->parameters['voraclys'], $q['movement_ships'], $this->clock->now(), $mission === VoraclysSorties::INTERCEPT, $q['seconds']),
            ];
            return $review + ['arrival_at'=>$this->clock->now()->modify('+'.$q['seconds'].' seconds')->format(DATE_ATOM)]+array_intersect_key($q,array_flip(['distance','normal_distance','hyper_distance','seconds','one_way_fuel','orbit_fuel','total_fuel','stored_fuel_used','planet_fuel','fuel_capacity','cargo_capacity','freight_capacity','composition','freight','cargo_available','cargo_maximum','ship_available','ship_adjusted','adjusted','jump_point','hydrogen_stock','fuel_missing','route_signature','attack_quota','conquest_occupation_seconds']));
        });
    }
    /** @param array{seconds:int, planet_fuel:float, composition:array, freight:array}|null $departureReview Devis mémorisé par le serveur pour une préparation ordinaire. */
    public function send(PlayerUniverse $m,Planet $origin,string $mission,int $targetId,array $composition,float $ratio,array $cargo,string $key,float $orbitHours=0,bool $requireExactComposition=false, bool $tutorialSpy=false, bool $jumpPoint = false, ?GameEvent $hunt = null, ?array $huntReview = null, ?array $departureReview = null, string $conquestOrder = 'colonize'): bool
    {
        return $this->manager->transaction(function()use($m,$origin,$mission,$targetId,$composition,$ratio,$cargo,$key,$orbitHours,$requireExactComposition,$tutorialSpy,$jumpPoint,$hunt,$huntReview,$departureReview,$conquestOrder){
            $this->guard->lock($m,$origin,currentReads: true);
            if ($hunt !== null) {
                $this->lockHuntForQuote($hunt, $m);
            }
            $this->queues->synchronize($m);if(!$this->guard->receipt($m,$key)) return false;
            $q=$this->quote($m,$origin,$mission,$targetId,$composition,$ratio,$cargo,$orbitHours, requireUnexplored: true, jumpPoint: $jumpPoint, hunt: $hunt, conquestOrder: $conquestOrder);
            if ($hunt !== null && $huntReview !== $this->hunts->review($hunt, $origin, $q)) {
                throw new \DomainException('La situation ou le coût de la flotte a changé. Vérifiez le nouveau devis.');
            }
            if (($q['route_signature'] ?? null) !== ($departureReview['route_signature'] ?? null)) {
                throw new FleetReviewChanged('Le corridor ou le devis a changé. Vérifiez le nouveau trajet avant de confirmer.');
            }
            if ($mission === 'conquer' && $departureReview !== null && ($departureReview['conquest_occupation_seconds'] ?? null) !== $q['conquest_occupation_seconds']) {
                throw new FleetReviewChanged('La durée d’occupation a changé. Vérifiez le nouveau devis de conquête.');
            }
            if ($departureReview !== null && ($q['planet_fuel'] > $departureReview['planet_fuel'] + 0.000001
                || $q['seconds'] !== $departureReview['seconds'] || $q['composition'] != $departureReview['composition']
                || $q['freight'] != $departureReview['freight'])) {
                throw new FleetReviewChanged('Le prix, le trajet ou le chargement a changé. Vérifiez le nouveau devis avant de confirmer.');
            }
            if ($departureReview !== null && $q['fuel_missing'] > 0.000001) {
                throw new FleetReviewChanged('Cette colonie n’a plus assez d’hydrogène pour réserver le carburant.');
            }
            if($requireExactComposition && $q['ship_adjusted']) throw new \DomainException('La composition n’est plus disponible exactement. Vérifiez à nouveau les quantités avant envoi.');
            if ($q['target'] instanceof Planet) {
                if (isset($q['route'])) {
                    $this->manager->lockCurrent($q['target']);
                    if (in_array($mission, ['transport', 'station'], true) && $q['target']->owner?->id !== $m->id) {
                        throw new \DomainException('Cette colonie de destination ne vous appartient plus.');
                    }
                    if ($mission === 'colonize' && ($q['target']->owner !== null || $q['target']->npcPlanet)) {
                        throw new \DomainException('Cette planète n’est plus disponible à la colonisation.');
                    }
                    if ($mission === 'attack' && !$this->combats->canAttack($m, $q['target'])) {
                        throw new \DomainException('Cette planète ne peut plus être attaquée.');
                    }
                } elseif ($mission === 'conquer') {
                    $this->manager->lockCurrent($q['target']);
                } else {
                    $this->manager->lock($q['target']);
                }
                if ($mission === 'conquer' && !$this->combats->canConquer($m, $q['target'])) {
                    throw new \DomainException('Cette planète ne peut plus être conquise.');
                }
            }
            if ($tutorialSpy) {
                FirstStepRewardPolicy::assertSpyQuote($mission, $q['target'], $q['composition'], $q['ship_adjusted']);
            }
            if($mission==='transport') { if(!$q['target']->owner) throw new \DomainException('Cette planète n’accepte plus vos transports.');$this->manager->lock($q['target']->owner->player);if(!$this->transports->canReceive($m,$q['target'])) throw new \DomainException('Cette planète n’accepte plus vos transports.'); }
            if($mission==='station' && $q['target']->owner?->id!==$m->id) throw new \DomainException('Cette colonie ne vous appartient plus.');
            if($q['idle']) $this->manager->lock($q['idle']);
            $costs=$q['freight'];$costs['hydrogen']=($costs['hydrogen']??0)+$q['planet_fuel'];$this->resources->consume($origin,$costs);
            if($q['idle']) $q['idle']->storedFuel = 0;
            $cargo=$q['freight'];$cargo['hydrogen']=($cargo['hydrogen']??0)+$q['total_fuel'];
            $f=new Fleet();$f->playerUniverse=$m;$f->homePlanet=$origin;$f->destination=$q['target'] instanceof Planet?$q['target']:null;$f->destinationSystem=$q['system'];$f->status='traveling';$f->mission=$mission;$f->speedRatio=$ratio;$f->cargo=$cargo;$f->reservedFuel=$q['total_fuel'];$f->orbitFuel=$q['orbit_fuel'];$f->orbitDurationSeconds=$mission==='defend' && $q['target'] instanceof Planet && $this->occupations->activeFor($q['target'])!==null?(int)round($this->occupations->reinforcementHours($q['target'])*3600):($q['conquest_occupation_seconds'] ?? (int)round($orbitHours*3600));$f->travelSeconds=$q['seconds'];$f->departureAt=$this->clock->now();$f->arrivalAt=$this->clock->now()->modify('+'.$f->travelSeconds.' seconds');$f->navigation = isset($q['route'])
                ? $this->intergalacticNavigation->freeze($q, $f->departureAt)
                : $this->navigation->freeze($this->coords($origin->solarSystem,$origin->position),$this->coords($q['system'],$q['target'] instanceof Planet?$q['target']->position:null),$q['movement_ships'],$ratio,$this->catalog->rules()['fuel_ratio_policy'],$q,$f->departureAt);$this->manager->save($f);$this->manager->flush();
            if ($mission === 'attack' && $f->destination?->owner?->isPlayerControlled()) {
                if (!$this->combats->canAttack($m, $f->destination)) {
                    throw new \DomainException('Cette planète ne peut plus être attaquée.');
                }
                $this->attackQuota->reserveLocked($f, $f->destination->owner);
                $m->recoveryProtectedUntil = null;
            }
            $f->firstStepsSpy = $tutorialSpy;
            if ($hunt !== null) {
                $f->navigation['voraclys_event'] = $hunt->id;
                $f->navigation['voraclys_origin_acquisition'] = $origin->acquisitionKey();
            }
            if ($jumpPoint) {
                $f->navigation['jump_point'] = true;
            }
            if (in_array($mission, DestinationCatalogue::MISSIONS, true)) {
                $f->navigation[Fleet::PLANETARY_FUEL_REFUND] = true;
            }
            if ($mission === 'conquer') {
                $f->navigation['conquest_order'] = $conquestOrder;
                $f->navigation['conquest_owner'] = $f->destination->owner?->id ?? 0;
            }
            if($mission==='station') $f->navigation['station']=['leg_fuel'=>$q['one_way_fuel']];
            foreach($q['composition'] as $slug=>$tiers)foreach($tiers as $tier=>$quantity) {
                $stock=$this->repo->one(FleetShip::class,['fleet'=>$q['idle'],'slug'=>$slug,'tier'=>$tier]);$stock->quantity-=$quantity;
                $ship=new FleetShip();$ship->fleet=$f;$ship->slug=$slug;$ship->tier=$tier;$ship->quantity=$quantity;$this->manager->save($ship);
            }
            if($mission==='station') {
                $this->manager->flush();
                $this->economicDeployment->reserve($f,$q['target'],true);
                $this->resources->refreshProduction($origin);
            }
            if($mission==='orbit') {
                if(!$this->orbitPolicy->canRequest($m,$f->destination)) throw new \DomainException('Cette planète n’accepte plus les demandes d’orbite.');
                $automatic=$this->orbitPolicy->automatic($m,$f->destination);
                $this->orbitRequests->open($f,$automatic);
                if (!$automatic) {
                    $this->diplomaticReports->record($f->destination->owner, $m, 'orbit', 'requested', $f->destination->name);
                }
                if($f->destination->owner->id!==$m->id) $this->notifications->enqueue($f->destination->owner,
                    $automatic?'Une flotte alliée de '.$m->getDisplayName().' se dirige vers '.$f->destination->name.'. Son orbite est acceptée automatiquement.'
                        :'Demande d’orbite de '.$m->getDisplayName().' vers '.$f->destination->name.'. Répondez depuis Flottes avant son arrivée.',
                    journalKind:'combat');
            }
            if($mission==='transport') $this->transports->recordDeparture($f,$q['freight']);
            $this->traces->recordDeparture($f, $q['composition'], $q['freight']);
            $this->occupations->recordReinforcementDeparture($f);
            $this->schedule($f);
            return $q['adjusted'];
        });
    }
    private function schedule(Fleet $f): void
    {
        $this->dispatch->schedule($f);
    }

    /** Appelé sous les verrous de participation, univers, planète et flotte. */
    public function rescheduleForAdministrationLocked(Fleet $fleet, \DateTimeImmutable $arrival): void
    {
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            throw new \DomainException('Le Centre gère le calendrier et le retour de cette sortie collective.');
        }
        if ($fleet->mission === NorthpolFlights::MISSION) {
            throw new \DomainException('L’échéance d’une flotte Northpol est liée à sa vague.');
        }
        if (!in_array($fleet->status, ['traveling', 'returning', 'orbiting'], true) || !$fleet->arrivalAt) throw new \DomainException('Cette mission ne permet pas un changement d’échéance.');
        $this->navigation->reschedule($fleet,$this->clock->now());
        $fleet->arrivalAt = $arrival;
        $this->schedule($fleet);
    }

    /** La participation, l’univers, les planètes et la flotte sont déjà verrouillés. */
    public function startPlayerRecallLocked(Fleet $fleet,Planet $returnPlanet,array $quote): void
    {
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            throw new \DomainException('Le Centre gère le calendrier et le retour de cette sortie collective.');
        }
        if($fleet->mission==='station') {
            $this->economicDeployment->clear($fleet);
            unset($quote['navigation']['economic_slots']);
        }
        $this->fuelExpenses->burnLocked($fleet, $quote['spent_now'], 'player_recall');
        $fleet->reservedFuel=$quote['return_fuel'];$fleet->orbitFuel=0;
        $fleet->returnPlanet=$returnPlanet;$fleet->navigation=$quote['navigation'];
        if($fleet->mission==='station') {
            $fleet->reservedFuel += $quote['unused_fuel'];
            $fleet->navigation['station']['leg_fuel']=$quote['return_fuel'];
        } else {
            $fleet->navigation['unused_fuel_at_dock'] = $quote['unused_fuel'];
        }
        $this->orbitRequests->close($fleet,'withdrawn',$quote['at']);
        $fleet->navigation['recall']=['at'=>$quote['at']->format(DATE_ATOM),'progress'=>$quote['progress'],
            'position'=>$quote['position'],'return_planet_id'=>$returnPlanet->id,'origin_planet_id'=>$fleet->homePlanet->id,
            'spent_now'=>$quote['spent_now'],'return_fuel'=>$quote['return_fuel'],'seconds'=>$quote['seconds']];
        $fleet->travelSeconds=$quote['seconds'];$fleet->status='returning';
        $fleet->departureAt=$quote['at'];$fleet->arrivalAt=$fleet->departureAt->modify('+'.$fleet->travelSeconds.' seconds');
        $this->navigation->beginLeg($fleet,$fleet->departureAt);
        if($fleet->mission==='station') $this->economicDeployment->reserve($fleet,$returnPlanet);
        $this->transports->recordConversionRecall($fleet,'player_recall');
        $this->schedule($fleet);
    }

    /** Rappel sans livraison ; le carburant aller est consommé comme au traitement normal. */
    public function recallForAdministrationLocked(Fleet $fleet): void
    {
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            throw new \DomainException('Le Centre gère le calendrier et le retour de cette sortie collective.');
        }
        if (IntergalacticNavigation::usesV2($fleet->navigation)) {
            $quote = $this->recallPlanner->plan($fleet->playerUniverse, $fleet, null, $this->clock->now());
            $this->startPlayerRecallLocked($fleet, $quote['return_planet'], $quote);
            return;
        }
        $this->withdrawNorthpolLocked($fleet);
        if (!in_array($fleet->status, ['traveling', 'orbiting', 'orbit_pending'], true)) throw new \DomainException('Cette mission ne peut plus être rappelée dans son état courant.');
        if ($fleet->status === 'traveling') {
            $oneWay = max(0, ($fleet->reservedFuel - $fleet->orbitFuel) / 2);
            $this->fuelExpenses->burnLocked($fleet, $oneWay, 'admin_recall_outbound');
            $fleet->reservedFuel -= $oneWay;
        } elseif ($fleet->status === 'orbiting' && $fleet->orbitFuel > 0 && $fleet->departureAt && $fleet->arrivalAt) {
            $duration = max(1, $fleet->arrivalAt->getTimestamp() - $fleet->departureAt->getTimestamp());
            $fraction = min(1, max(0, ($this->clock->now()->getTimestamp() - $fleet->departureAt->getTimestamp()) / $duration));
            $spent = $fleet->orbitFuel * $fraction;
            $this->fuelExpenses->burnLocked($fleet, $spent, 'admin_recall_orbit');
            $fleet->reservedFuel = max(0, $fleet->reservedFuel - $spent);
            $fleet->orbitFuel -= $spent;
        }
        $fleet->releaseOrbitFuel();
        $this->transports->recordConversionRecall($fleet, 'admin_recall');
        $this->startReturn($fleet);
    }
    /** Retour d’une mission échue, sous les mêmes verrous et contrôles que le rappel administratif. */
    public function forceReturnForAdministrationLocked(Fleet $fleet): void
    {
        if ($fleet->mission === GuildCommandSortieDeparture::MISSION) {
            throw new \DomainException('Le Centre gère le calendrier et le retour de cette sortie collective.');
        }
        if (!$fleet->arrivalAt || $fleet->arrivalAt > $this->clock->now() || !in_array($fleet->status, ['traveling', 'returning', 'orbiting'], true)) {
            throw new \DomainException('Cette mission ne permet pas un retour forcé.');
        }
        if ($fleet->status === 'returning') {
            // Le carburant aller a déjà été consommé : reprogrammer sans le prélever à nouveau.
            $this->startReturn($fleet);
            return;
        }
        $this->recallForAdministrationLocked($fleet);
    }

    private function processHallSortieLocked(Fleet $fleet, string $token, \DateTimeImmutable $now): void
    {
        if ($fleet->status === 'returning') {
            $this->sortieReturn->finishLocked($fleet, $token, $now);

            return;
        }
        if ($fleet->status === GuildCommandSortieReturn::RESOLVED) {
            $this->sortieReturn->departLocked($fleet, $token, $now);

            return;
        }

        $arrival = $this->sortieArrival->prepareLocked($fleet, $token, $now);
        if ($arrival === null) {
            return;
        }
        $originalTarget = $this->attackQuota->recordImpactLocked($fleet);
        if ($arrival['may_join'] && $originalTarget && $this->combats->joinAttack($fleet)) {
            return;
        }

        $this->sortieReturn->departLocked($fleet, $token, $now);
        $this->notifications->enqueue($fleet->playerUniverse, 'Combat du Centre indisponible : votre flotte prend le chemin du retour.', journalKind: 'arrival');
    }

    public function arrive(int $id,string $token): void
    {
        $candidate = $this->repo->find(Fleet::class, $id);
        if ($candidate instanceof Fleet && $candidate->mission === NorthpolFlights::MISSION && $candidate->status === 'traveling') {
            $this->northpolArrival->process($candidate, $token);

            return;
        }
        if ($candidate instanceof Fleet && $candidate->mission === GuildCommandSortieDeparture::MISSION) {
            // Aucun instantané de lecture avant le verrou d’univers. Après une
            // attente, une redélivrance doit voir le jeton et le reçu courants.
            $this->manager->transaction(function () use ($candidate, $token): void {
                $this->guard->lockMembershipForProcessing($candidate->playerUniverse, currentReads: true);
                $this->manager->lockCurrent($candidate);
                $now = $this->clock->now();
                if ($candidate->mission !== GuildCommandSortieDeparture::MISSION
                    || !in_array($candidate->status, ['traveling', 'returning', GuildCommandSortieReturn::RESOLVED], true)
                    || !hash_equals($candidate->dispatchToken, $token) || $candidate->arrivalAt === null || $candidate->arrivalAt > $now) {
                    return;
                }
                $this->processHallSortieLocked($candidate, $token, $now);
            });

            return;
        }

        $this->manager->transaction(function()use($id,$token){
            $f=$this->repo->find(Fleet::class,$id);if(!$f) return;
            $m=$f->playerUniverse;
            $normalizeArrival = $f->mission === 'transport' || $f->mission === NorthpolFlights::MISSION || in_array($f->mission, VoraclysSorties::MISSIONS, true);
            $currentReads = $normalizeArrival || $f->mission === 'attack' || FleetStationing::supportsPortRecovery($f) || IntergalacticNavigation::usesV2($f->navigation);
            $this->guard->lockMembershipForProcessing($m, currentReads: $currentReads);
            if ($currentReads) {
                $this->manager->lockCurrent($f);
            } else {
                $this->manager->lock($f);
            }
            $arrival = $f->arrivalAt;
            if ($normalizeArrival && $arrival !== null) {
                $arrival = $arrival->setTimezone(new \DateTimeZone('UTC'))->setMicrosecond(0);
            }
            if ($f->mission === 'transport' && in_array($f->status, ['traveling', 'returning'], true)
                && $arrival !== null && $arrival > $this->clock->now() && trim($token) !== ''
                && hash_equals($f->dispatchToken, $token)) {
                $this->dispatch->republishTransportLocked($f);
                return;
            }
            if(!in_array($f->status,['traveling','returning','defending','orbiting'],true) || !hash_equals($f->dispatchToken,$token) || !$arrival || $arrival>$this->clock->now()) return;
            if ($m->nativeNpcOrigin !== null && $f->mission === 'attack') {
                $this->manager->lockCurrent($f->homePlanet);
                if ($f->status === 'returning') {
                    $this->fuelExpenses->burnLocked($f, $f->reservedFuel, 'return');
                    $this->npcRaids->dock($f);
                    return;
                }
                $oneWay = max(0, ($f->reservedFuel - $f->orbitFuel) / 2);
                $this->fuelExpenses->burnLocked($f, $oneWay, 'outbound');
                $f->reservedFuel -= $oneWay;
                if ($this->combats->joinAttack($f)) {
                    // L’arrivée validée et son impact de quota partagent la transaction.
                    if (!$this->attackQuota->recordImpactLocked($f)) throw new \LogicException('Réservation de raid PNJ incohérente.');
                    return;
                }
                $f->releaseOrbitFuel();
                $this->startReturn($f, $arrival);
                return;
            }
            if ($f->mission === GuildCommandSortieDeparture::MISSION) {
                return;
            }
            if ($f->mission === GuildHallConvoy::MISSION) {
                $this->hallConvoys->processLocked($f, $token, $this->clock->now());

                return;
            }
            if($f->mission==='station') { $this->queues->synchronize($m);$this->stationing->arriveLocked($f);return; }
            $processingPlanet=$f->status==='returning'?($f->returnPlanet??$f->homePlanet):$f->homePlanet;
            if (FleetStationing::supportsPortRecovery($f)) {
                $this->manager->lockCurrent($processingPlanet);
                if ($processingPlanet->owner?->id !== $m->id) {
                    $this->orbitRequests->close($f, 'invalid', $arrival);
                    $this->transports->recordConversionRecall($f, 'origin_unavailable');
                    $this->stationing->recoverLostPortLocked($f, $processingPlanet);
                    return;
                }
                if ($f->status === 'returning' && FleetStationing::isPortRecovery($f)) {
                    $this->stationing->preparePortRecoveryDockLocked($f);
                }
            }
            if (in_array($f->mission, VoraclysSorties::MISSIONS, true)) {
                $this->manager->lockCurrent($processingPlanet);
                if ($processingPlanet->owner?->id !== $m->id) {
                    // L’origine peut changer de mains en vol. Le retour rejoint le mécanisme de
                    // repli du stationnement, qui conserve les vaisseaux même sans port accessible.
                    if ($f->status === 'traveling') {
                        $outbound = max(0, ($f->reservedFuel - $f->orbitFuel) / 2);
                        $this->fuelExpenses->burnLocked($f, $outbound, 'outbound');
                        $f->reservedFuel -= $outbound;
                        $f->releaseOrbitFuel();
                        $this->startReturn($f, $arrival);
                    } else {
                        $f->mission = 'station';
                        $f->navigation['station']['leg_fuel'] = $f->reservedFuel;
                        $this->stationing->arriveLocked($f);
                    }
                    return;
                }
            }
            if ($f->mission === VoraclysSorties::ASSAULT && $f->status === 'traveling') {
                $hunt = $this->repo->find(GameEvent::class, (int) ($f->navigation['voraclys_event'] ?? 0));
                if ($hunt instanceof GameEvent && $hunt->universe?->id === $m->universe->id) {
                    $this->manager->lockCurrent($hunt);
                    $age = $arrival->getTimestamp() - $hunt->startsAt->getTimestamp();
                    if (($hunt->parameters['voraclys']['phase'] ?? '') === 'resting' && $age >= VoraclysRoaming::STAY_SECONDS) {
                        // Une arrivée nominale antérieure peut encore fixer le premier contact dans le système précédent.
                        // La différer avant tout débit conserve le trajet et son heure nominale.
                        $beforeArrival = $arrival->modify('-1 second');
                        if ($this->repo->hasPendingVoraclysArrival($hunt, $beforeArrival)) {
                            $this->dispatch->schedule($f, publishAt: $this->clock->now()->modify('+5 seconds'));
                            return;
                        }
                    }
                }
            }
            $this->guard->lockForCompletion($m,$processingPlanet);$this->queues->synchronize($m);
            if ($f->mission === NorthpolFlights::MISSION && $f->status === 'orbiting') {
                if ($this->northpolFlights->awaitsOrbitalBattleLocked($f)) {
                    return;
                }
                $this->fuelExpenses->burnLocked($f, $f->orbitFuel, 'orbit');
                $f->reservedFuel = max(0, $f->reservedFuel - $f->orbitFuel);
                $f->orbitFuel = 0;
                $this->startReturn($f, $arrival);
                return;
            }
            if(in_array($f->status,['defending','orbiting'],true)) {
                $this->fuelExpenses->burnLocked($f, $f->orbitFuel, 'orbit');$f->reservedFuel=max(0,$f->reservedFuel-$f->orbitFuel);$f->orbitFuel=0;
                $f->status='returning';$f->departureAt=$f->arrivalAt;$f->arrivalAt=$this->clock->now()->modify('+'.$f->travelSeconds.' seconds');$this->navigation->beginLeg($f,$f->departureAt);$this->schedule($f);return;
            }
            if($f->status==='returning') {
                $this->fuelExpenses->burnLocked($f, $f->reservedFuel, 'return');
                $f->reservedFuel = 0;
                $deposit=$this->resources->deposit($processingPlanet, $f->freight());
                if($f->mission==='transport') $this->transports->recordReturn($f,$deposit);
                $ships = $this->repo->all(FleetShip::class, ['fleet' => $f]);
                $this->hold->settleDockedFuelLocked($f, $processingPlanet, $ships);
                $idle=$this->repo->one(Fleet::class,['homePlanet'=>$processingPlanet,'playerUniverse'=>$m,'status'=>'idle']);
                if(!$idle) { $idle=new Fleet();$idle->homePlanet=$processingPlanet;$idle->playerUniverse=$m;$this->manager->save($idle);$this->manager->flush(); }
                $idle->storedFuel = 0;
                foreach($ships as $s) {
                    $stock=$this->repo->one(FleetShip::class,['fleet'=>$idle,'slug'=>$s->slug,'tier'=>$s->tier])??new FleetShip();$stock->fleet=$idle;$stock->slug=$s->slug;$stock->tier=$s->tier;$stock->quantity+=$s->quantity;$this->manager->save($stock);$this->manager->remove($s);
                }
                $f->cargo=[];$f->reservedFuel=0;$f->status='completed';$f->arrivalAt=null;$f->dispatchToken=Uuid::v4()->toRfc4122();
                $this->notifications->enqueue($m,'Votre flotte est rentrée sur '.$processingPlanet->name.'.',journalKind:'arrival');return;
            }
            $oneWay=max(0,($f->reservedFuel-$f->orbitFuel)/2);$this->fuelExpenses->burnLocked($f, $oneWay, 'outbound');$f->reservedFuel-=$oneWay;
            // Le contact consomme la place même si une protection empêche le combat.
            $originalTarget = $f->mission !== 'attack' || $this->attackQuota->recordImpactLocked($f);
            if($m->isForgotten() || !$originalTarget) {
                $f->releaseOrbitFuel();$this->transports->recordConversionRecall($f);$this->startReturn($f,$f->arrivalAt);return;
            }
            if($f->mission!=='transport' && ($this->vacations->isActive($m) || ($f->destination?->owner!==null && $this->vacations->isActive($f->destination->owner)))) {
                $f->releaseOrbitFuel();$this->startReturn($f,$f->arrivalAt);
                $this->notifications->enqueue($m,'Mission annulée : un empire concerné est en vacances. Votre flotte rentre.',journalKind:'arrival');
                return;
            }
            if (in_array($f->mission, VoraclysSorties::MISSIONS, true)) {
                $event = $this->repo->find(GameEvent::class, (int) ($f->navigation['voraclys_event'] ?? 0));
                if ($event instanceof GameEvent && $event->universe?->id === $m->universe->id) {
                    $this->manager->lockCurrent($event);
                    if (($f->navigation['voraclys_origin_acquisition'] ?? null) === $f->homePlanet->acquisitionKey()
                        && $this->huntArrival->arriveLocked($event, $f, $arrival)) {
                        return;
                    }
                }
                $f->releaseOrbitFuel();
                $this->startReturn($f, $arrival);
                return;
            }
            if(in_array($f->mission,['attack','conquer'],true)) {
                if($this->combats->joinAttack($f)) return;
                $f->releaseOrbitFuel();$this->notifications->enqueue($m,'La fenêtre de combat était déjà close. Votre flotte repart.',journalKind:'arrival');
            } elseif($f->mission==='defend') {
                if($this->combats->arriveDefender($f)) return;
                $f->releaseOrbitFuel();$this->notifications->enqueue($m,'La fenêtre de combat était close. Votre flotte repart.',journalKind:'arrival');
            } elseif($f->mission==='orbit') {
                if(($request=$this->orbitRequests->read($f))!==null) {
                    $this->manager->lock($f->destination);
                    if(!$this->orbitPolicy->consentValid($m,$f->destination,$request)) {
                        $reason=$this->orbitPolicy->canRequest($m,$f->destination)
                            && ($request['recipient_id']??null)===$f->destination->owner->id
                            && ($request['status']??null)==='pending'?'expired':'invalid';
                        $this->orbitRequests->close($f,$reason,$this->clock->now());
                        $f->releaseOrbitFuel();$this->startReturn($f,$f->arrivalAt);
                        $this->notifications->enqueue($m,'Orbite impossible sur '.$f->destination->name.' : aucun accord valide à l’arrivée. Votre flotte rentre.',journalKind:'arrival');
                        return;
                    }
                    $this->orbitRequests->close($f,'arrived',$this->clock->now());
                    if(!$this->combats->joinOpenDefense($f, $f->arrivalAt)) $this->startOrbit($f);
                    $this->notifications->enqueue($m,'Votre flotte rejoint l’orbite autorisée de '.$f->destination->name.'.',journalKind:'arrival');
                    if($f->destination->owner->id!==$m->id) $this->notifications->enqueue($f->destination->owner,'Une flotte autorisée de '.$m->getDisplayName().' est arrivée sur '.$f->destination->name.'.',journalKind:'arrival');
                    return;
                }
                if(!$this->combats->canOrbit($m,$f->destination)) { $f->releaseOrbitFuel();$this->startReturn($f,$f->arrivalAt);return; }
                if($this->combats->orbitAutoAccepted($m,$f->destination)) {
                    if($this->combats->joinOpenDefense($f, $f->arrivalAt)) return;
                    $this->startOrbit($f);
                    $this->notifications->enqueue($m,'Votre flotte est acceptée automatiquement en orbite sur '.$f->destination->name.'.',journalKind:'arrival');
                    $this->notifications->enqueue($f->destination->owner,'Flotte alliée en orbite sur '.$f->destination->name.'.',journalKind:'arrival');
                    return;
                }
                $f->status='orbit_pending';$f->arrivalAt=null;$f->dispatchToken=Uuid::v4()->toRfc4122();$this->combats->notifyOrbitRequest($f);
                if ($f->destination->owner !== null) {
                    $this->diplomaticReports->record($f->destination->owner, $m, 'orbit', 'requested', $f->destination->name);
                }
                return;
            } elseif($f->mission==='spy') {
                if ($f->firstStepsSpy && $f->destination !== null) {
                    // Une cible devenue une colonie pendant le vol ne doit jamais être espionnée par le tutoriel.
                    $this->manager->lock($f->destination);
                    if (!FirstStepRewardPolicy::isNativeNpc($f->destination)) {
                        $this->startReturn($f, $f->arrivalAt);
                        $this->notifications->enqueue($m, 'La cible n’est plus un monde PNJ. Votre sonde rentre sans rapport d’exercice.', journalKind: 'spy');
                        return;
                    }
                }
                $probes=$this->repo->all(FleetShip::class,['fleet'=>$f,'slug'=>'probe']);
                $probeCount=array_sum(array_map(static fn($probe)=>$probe->quantity,$probes));
                if($probeCount<1) throw new \LogicException('Sondes d’espionnage absentes à l’arrivée.');
                $report = $this->espionage->resolve($f,$probeCount);
                if ($report->result === 'success') {
                    $this->achievements->record($m, 'spy', distinct: $report->target->id);
                }
                $guidedProbeConsumed = $f->firstStepsSpy && count($probes) === 1
                    && $probes[0]->tier === 'basic' && $probes[0]->quantity === 1;
                foreach($probes as $probe)$probe->quantity=0;
                // Un échec de l'arrivée annule aussi la perte, la preuve et la restitution éventuelle.
                $this->firstSteps->recordNpcEspionageReport($f, $report, $guidedProbeConsumed);
                if ($report->result === 'success' && $report->intelCategories > 0) $this->boostGrants->awardRiskMission($m,$f);
            } elseif($f->mission==='explore') {
                $d=$this->repo->one(PlayerDiscovery::class,['playerUniverse'=>$m,'solarSystem'=>$f->destinationSystem]);
                $newDiscovery = !$d;
                if(!$d) { $d=new PlayerDiscovery();$d->playerUniverse=$m;$d->solarSystem=$f->destinationSystem;$this->manager->save($d); }
                $this->consumeShip($f,'probe');
                if ($newDiscovery) {
                    // Observer la découverte avant le premier flush, sous le même verrou que l’arrivée.
                    $this->achievements->record($m, 'exploration', distinct: $d->solarSystem->id);
                    $this->firstSteps->recordExplorationDiscovery($f, $d);
                }
                $this->notifications->enqueue($m,'Système découvert : '.$f->destinationSystem->name.'.',journalKind:'arrival');
                if ($newDiscovery) { $this->boostGrants->awardRiskMission($m,$f); $this->boostEvents->recordExplorationDiscovery($m,$f->destinationSystem); }
            } elseif($f->mission==='colonize') {
                $target=$f->destination;$this->manager->lock($target);
                $limit=$this->planetLimit($m,$this->catalog->forUniverse($m->universe));
                if (!$target->owner && !$target->npcPlanet && count($this->repo->planets($m->universe, $m)) < $limit) {
                    $target->name = $this->planetNames->generate($m);
                    $acquiredAt = $this->clock->now();
                    $target->acquireBy($m, $acquiredAt);
                    $colonyTier = $this->consumeShip($f, 'colony_ship');
                    $this->resources->initialize($target, true, stockMultiplier: GameCatalog::tierFactor($colonyTier) * $this->colonizationKits->multiplier($m, $target));
                    // Enregistrer ici, sous le verrou de la planète : ni la planète de départ ni une conquête n'empruntent ce chemin.
                    $this->achievements->record($m, 'colonies', distinct: $target->id);
                    $this->firstSteps->recordColonization($f, $target, $acquiredAt);
                    $this->notifications->enqueue($m, 'Nouvelle colonie : '.$target->name.'.', journalKind: 'arrival');
                } else {
                    $this->notifications->enqueue($m, 'Colonisation impossible à l’arrivée. Votre flotte revient.', journalKind: 'arrival');
                }
            } elseif($f->mission==='transport') {
                $this->transports->deliver($f);
            }
            $survivors=array_sum(array_map(fn($s)=>$s->quantity,$this->repo->all(FleetShip::class,['fleet'=>$f])));
            if($survivors===0) {
                // Consumed probes/colony ships and their unused fuel do not create an empty return fleet.
                $f->status='completed';$f->cargo=[];$f->reservedFuel=0;$f->arrivalAt=null;$f->dispatchToken=Uuid::v4()->toRfc4122();return;
            }
            if (IntergalacticNavigation::usesV2($f->navigation)) {
                $this->startReturn($f, $f->arrivalAt);
                return;
            }
            $f->status='returning';$f->departureAt=$f->arrivalAt;$f->arrivalAt=$f->departureAt->modify('+'.$f->travelSeconds.' seconds');$this->navigation->beginLeg($f,$f->departureAt);$this->schedule($f);
        });
    }
    public function decideOrbit(PlayerUniverse $host, int $fleetId, bool $accept, string $requestKey=''): void
    {
        $this->manager->transaction(function () use ($host, $fleetId, $accept, $requestKey): void {
            $this->guard->lockMembership($host);
            $this->vacations->assertCanSendFleet($host);
            $fleet = $this->repo->find(Fleet::class, $fleetId);
            if(!$fleet || !$fleet->destination || $fleet->destination->owner?->id!==$host->id
                || $fleet->playerUniverse->universe->id!==$host->universe->id
                || $fleet->destination->solarSystem->galaxy->universe->id!==$host->universe->id) {
                throw new \DomainException('Cette demande d’orbite n’est plus disponible.');
            }
            if($this->orbitRequests->read($fleet)!==null) {
                $this->manager->lock($fleet->destination);$this->manager->lock($fleet->homePlanet);$this->manager->lock($fleet);
                $this->orbitRequests->assertDecision($fleet,$host->id,$requestKey,$this->clock->now());
                if($accept && !$this->orbitPolicy->canRequest($fleet->playerUniverse,$fleet->destination)) throw new \DomainException('Cette flotte ne peut plus être acceptée en orbite.');
                $quote=$accept?null:$this->recallPlanner->plan($fleet->playerUniverse,$fleet,null,$this->clock->now());
                $this->orbitRequests->decide($fleet,$host->id,$requestKey,$accept,$this->clock->now());
                $this->diplomaticReports->record($fleet->playerUniverse, $host, 'orbit', $accept ? 'accepted' : 'refused', $fleet->destination->name);
                if(!$accept) {
                    // Le plan a été calculé avant la réponse ; préserver la décision dans son état privé.
                    $quote['navigation']=$fleet->navigation;
                    $this->startPlayerRecallLocked($fleet,$quote['return_planet'],$quote);
                }
                $this->notifications->enqueue($fleet->playerUniverse,$accept
                    ?'Votre demande d’orbite sur '.$fleet->destination->name.' est acceptée. La flotte poursuit son trajet.'
                    :'Votre demande d’orbite sur '.$fleet->destination->name.' est refusée. La flotte rentre.', journalKind: 'combat', reportCategory: 'orbit');
                return;
            }
            if (!$fleet || $fleet->status !== 'orbit_pending' || !$fleet->destination || $fleet->destination->owner?->id !== $host->id) {
                throw new \DomainException('Cette demande d’orbite n’est plus disponible.');
            }
            $this->manager->lock($fleet->destination);
            $this->manager->lock($fleet);
            // Une seconde décision peut avoir attendu le verrou de cette ancienne orbite.
            if ($fleet->status !== 'orbit_pending' || $fleet->destination?->owner?->id !== $host->id) {
                throw new \DomainException('Cette demande d’orbite n’est plus disponible.');
            }
            if (!$this->combats->canOrbit($fleet->playerUniverse, $fleet->destination)) {
                throw new \DomainException('Cette flotte n’est plus autorisée à demander une orbite chez vous.');
            }
            $this->diplomaticReports->record($fleet->playerUniverse, $host, 'orbit', $accept ? 'accepted' : 'refused', $fleet->destination->name);
            if (!$accept) {
                $fleet->releaseOrbitFuel();
                $this->startReturn($fleet);
                $this->notifications->enqueue($fleet->playerUniverse, 'Votre demande d’orbite sur ' . $fleet->destination->name . ' a été refusée; la flotte rentre.', reportCategory: 'orbit');
                return;
            }
            if ($this->combats->joinOpenDefense($fleet)) {
                $this->notifications->enqueue($fleet->playerUniverse, 'Votre flotte a été acceptée et rejoint la défense sur ' . $fleet->destination->name . '.');
                return;
            }
            $this->startOrbit($fleet);
            $this->notifications->enqueue($fleet->playerUniverse, 'Votre flotte a été acceptée en orbite sur ' . $fleet->destination->name . '.', reportCategory: 'orbit');
        });
    }

    /** Appelé avant l'enregistrement des vacances, avec la participation et l'univers verrouillés. */
    public function returnPendingOrbitsForVacationLocked(PlayerUniverse $host): void
    {
        foreach($this->repo->pendingOrbitsFor($host) as $fleet) {
            $this->manager->lock($fleet->destination);$this->manager->lock($fleet);
            if($fleet->status!=='orbit_pending' || $fleet->destination->owner?->id!==$host->id) continue;
            $fleet->releaseOrbitFuel();$this->startReturn($fleet);
            $this->notifications->enqueue($fleet->playerUniverse,'Demande d’orbite refusée : l’empire d’accueil passe en vacances. Votre flotte rentre.');
        }
    }

    private function startOrbit(Fleet $fleet): void
    {
        $fleet->status = 'orbiting';
        $fleet->departureAt = $this->clock->now();
        $fleet->arrivalAt = $this->clock->now()->modify('+' . max(1, $fleet->orbitDurationSeconds) . ' seconds');
        $this->navigation->beginLeg($fleet,$fleet->departureAt);
        $this->schedule($fleet);
    }

    /** L'empire et l'univers sont verrouillés ; aucun combat concerné ne doit être ouvert. */
    public function returnFleetsForEmpireConversionLocked(PlayerUniverse $membership): array
    {
        $returned=[];
        foreach($this->repo->fleetsForEmpireConversion($membership) as $fleet) {
            $this->manager->lock($fleet);
            $own=$fleet->playerUniverse->id===$membership->id;
            if(!$own && $fleet->destination?->owner?->id!==$membership->id) continue;
            $this->withdrawNorthpolLocked($fleet);
            if($fleet->status==='traveling') {
                $oneWay=max(0,($fleet->reservedFuel-$fleet->orbitFuel)/2);
                $this->fuelExpenses->burnLocked($fleet, $oneWay, 'conversion_recall_outbound');$fleet->reservedFuel-=$oneWay;
            } elseif(in_array($fleet->status,['orbiting','occupying'],true) && $fleet->orbitFuel>0 && $fleet->departureAt!==null && $fleet->arrivalAt!==null) {
                $duration=max(1,$fleet->status==='occupying' && $fleet->orbitDurationSeconds>0?$fleet->orbitDurationSeconds:$fleet->arrivalAt->getTimestamp()-$fleet->departureAt->getTimestamp());
                $fraction=min(1,max(0,($this->clock->now()->getTimestamp()-$fleet->departureAt->getTimestamp())/$duration));
                $spent=$fleet->orbitFuel*$fraction;
                $this->fuelExpenses->burnLocked($fleet, $spent, 'conversion_recall_orbit');$fleet->reservedFuel=max(0,$fleet->reservedFuel-$spent);
                $fleet->orbitFuel-=$spent;
            }
            $fleet->releaseOrbitFuel();
            $this->transports->recordConversionRecall($fleet);
            $this->startReturn($fleet);
            $returned[]=$fleet->id;
        }
        return $returned;
    }

    private function withdrawNorthpolLocked(Fleet $fleet): void
    {
        if ($fleet->mission === NorthpolFlights::MISSION && !$this->northpolFlights->withdrawForRecall($fleet)) {
            throw new \DomainException('Attendez la résolution de l’engagement Northpol avant de rappeler cette flotte.');
        }
    }

    private function startReturn(Fleet $fleet, ?\DateTimeImmutable $at = null): void
    {
        if($fleet->mission==='station') $this->economicDeployment->clear($fleet);
        $this->orbitRequests->close($fleet,'invalid',$this->clock->now());
        $this->navigation->prepareNormalReturn($fleet);
        $fleet->status = 'returning';
        $fleet->departureAt = $at ?? $this->clock->now();
        $fleet->arrivalAt = $fleet->departureAt->modify('+' . $fleet->travelSeconds . ' seconds');
        $this->navigation->beginLeg($fleet,$fleet->departureAt);
        if($fleet->mission==='station') $this->economicDeployment->reserve($fleet,$fleet->returnPlanet??$fleet->homePlanet);
        $this->schedule($fleet);
    }

    /** Fin d'occupation sous verrou : retour normal des survivants, sans réutiliser les anciens messages. */
    public function returnOccupationFleetsLocked(Planet $planet,PlayerUniverse $membership,?string $claimToken=null): array
    {
        $returned=[];
        foreach($this->repo->all(Fleet::class,['destination'=>$planet,'status'=>'occupying']) as $fleet) {
            $deployment=$claimToken===null?null:$this->repo->one(\App\Entity\OccupationDeployment::class,['fleet'=>$fleet,'token'=>$claimToken]);
            if($fleet->playerUniverse->id!==$membership->id && $deployment===null) continue;
            $this->manager->lock($fleet);
            if($fleet->status!=='occupying') continue;
            if($fleet->orbitFuel>0 && $fleet->departureAt!==null && $fleet->arrivalAt!==null) {
                $duration=max(1,$fleet->status==='occupying' && $fleet->orbitDurationSeconds>0?$fleet->orbitDurationSeconds:$fleet->arrivalAt->getTimestamp()-$fleet->departureAt->getTimestamp());
                $spent=$fleet->orbitFuel*min(1,max(0,($this->clock->now()->getTimestamp()-$fleet->departureAt->getTimestamp())/$duration));
                $this->fuelExpenses->burnLocked($fleet, $spent, 'occupation_return');$fleet->reservedFuel=max(0,$fleet->reservedFuel-$spent);$fleet->orbitFuel-=$spent;
            }
            $fleet->releaseOrbitFuel();
            $quantity=array_sum(array_map(static fn(FleetShip $ship): int=>$ship->quantity,$this->repo->all(FleetShip::class,['fleet'=>$fleet])));
            if($quantity>0) $this->startReturn($fleet);
            else { $fleet->status='completed';$fleet->arrivalAt=null;$fleet->cargo=[];$fleet->reservedFuel=0;$fleet->dispatchToken=Uuid::v4()->toRfc4122(); }
            $returned[]=$fleet->id;
        }
        return $returned;
    }

    private function consumeShip(Fleet $f,string $slug): string
    {
        $ships=$this->repo->all(FleetShip::class,['fleet'=>$f,'slug'=>$slug]);usort($ships,static fn($a,$b)=>array_search($a->tier,GameCatalog::TIERS,true)<=>array_search($b->tier,GameCatalog::TIERS,true));foreach($ships as $ship)if($ship->quantity>0){--$ship->quantity;return $ship->tier;}throw new \LogicException('Vaisseau de mission absent.');
    }
}

