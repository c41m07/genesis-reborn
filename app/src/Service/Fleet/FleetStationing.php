<?php
namespace App\Service\Fleet;

use App\Entity\{Fleet,Planet,PlayerDiscovery,PlayerUniverse,TransportReport};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\ActionGuard;
use App\Service\Notification\NotificationService;
use App\Service\Player\VacationCalendar;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final class FleetStationing
{
    public function __construct(private GameRepository $repo,private GameManager $manager,
        private ActionGuard $guard,private FleetHold $hold,private MovementCalculator $calculator,
        private FleetNavigation $navigation,private FleetDispatch $dispatch,private GameCatalog $catalog,
        private NotificationService $notifications,private VacationCalendar $vacations,private ClockInterface $clock,
        private FleetFuel $fuel,private IntergalacticNavigation $intergalacticNavigation,
        private \App\Service\Colony\EconomicUnitDeployment $economicDeployment,private FleetFuelExpenseRecorder $fuelExpenses,
        private StationingReportWriter $reports) {}

    /** Le contrôle du jeton, de l'échéance et les verrous de participation et flotte précèdent cet appel. */
    public function arriveLocked(Fleet $fleet): void
    {
        $legFuel = (float) ($fleet->navigation['station']['leg_fuel'] ?? NAN);
        $hydrogen = (float) ($fleet->cargo['hydrogen'] ?? 0);
        $reserve = $fleet->reservedFuel;
        $tolerance = max(1e-9, abs($reserve) * PHP_FLOAT_EPSILON * 64);

        // La colonne DOUBLE peut contenir la valeur liée par PDO à 14 chiffres
        // significatifs, tandis que le JSON conserve la précision du départ.
        $legExceedsReserve = $legFuel > $reserve + $tolerance && $reserve !== (float) sprintf('%.14H', $legFuel);
        $reserveExceedsCargo = $reserve > $hydrogen + $tolerance && $reserve !== (float) sprintf('%.14H', $hydrogen);
        if (!is_finite($legFuel) || $legFuel < 0 || !is_finite($reserve) || $reserve < 0
            || !is_finite($hydrogen) || $hydrogen < 0 || $legExceedsReserve || $reserveExceedsCargo) {
            throw new \DomainException('Réserve de stationnement incohérente. Aucun transfert effectué.');
        }
        $fleet->reservedFuel=min($fleet->reservedFuel,$hydrogen);
        $legFuel=min($legFuel,$fleet->reservedFuel);
        $fleet->reservedFuel-=$legFuel;
        $this->fuelExpenses->burnLocked($fleet, $legFuel, 'stationing');
        $target=$fleet->status==='returning'?($fleet->returnPlanet??$fleet->homePlanet):$fleet->destination;
        if(!$target || $target->solarSystem->galaxy->universe->id!==$fleet->playerUniverse->universe->id) {
            throw new \DomainException('Destination de stationnement incohérente.');
        }
        if (IntergalacticNavigation::usesV2($fleet->navigation)) {
            $this->manager->lockCurrent($target);
        } else {
            $this->manager->lock($target);
        }
        $fleet->navigation['station']['position_planet_id']=$target->id;
        $cancel=$fleet->status==='traveling' && ($fleet->playerUniverse->isForgotten() || $this->vacations->isActive($fleet->playerUniverse));
        if($target->owner?->id===$fleet->playerUniverse->id && !$cancel) {
            $this->install($fleet,$target);return;
        }
        $choices=[];
        foreach($this->repo->planets($fleet->playerUniverse->universe,$fleet->playerUniverse) as $planet) {
            try { $quote=$this->route($fleet,$target,$planet); }
            catch(\DomainException) {continue;}
            $choices[]=$quote;
        }
        usort($choices,static fn($a,$b)=>[$a['target']->id===$fleet->homePlanet->id?0:1,$a['seconds'],$a['target']->id]
            <=>[$b['target']->id===$fleet->homePlanet->id?0:1,$b['seconds'],$b['target']->id]);
        if($choices) {$this->start($fleet,$target,$choices[0]);return;}
        $fleet->status='station_waiting';$fleet->arrivalAt=null;$fleet->returnPlanet=null;
        $fleet->destination=$target;$fleet->destinationSystem=$target->solarSystem;
        $fleet->dispatchToken=Uuid::v4()->toRfc4122();
        $fleet->navigation['station']['leg_fuel']=0.0;
        if(empty($fleet->navigation['station']['waiting_notified'])) {
            $fleet->navigation['station']['waiting_notified']=true;
            $this->notifications->enqueue($fleet->playerUniverse,'Stationnement en attente : aucune colonie de repli atteignable avec la réserve. Vos vaisseaux et leur cargaison sont conservés. Reprise possible depuis Flottes.',journalKind:'arrival');
        }
    }

    public static function isPortRecovery(Fleet $fleet): bool
    {
        return self::supportsPortRecovery($fleet) && isset($fleet->navigation['port_recovery']);
    }

    public static function supportsPortRecovery(Fleet $fleet): bool
    {
        return $fleet->mission !== 'station' && in_array($fleet->mission, DestinationCatalogue::MISSIONS, true);
    }

    /** Le tronçon est arrivé ; aucune action de la mission initiale ne doit être rejouée. */
    public function recoverLostPortLocked(Fleet $fleet, Planet $lostPort): void
    {
        $atPort = $fleet->status === 'returning';
        $system = $atPort ? $lostPort->solarSystem : ($fleet->destination?->solarSystem ?? $fleet->destinationSystem);
        $position = $atPort ? $lostPort->position : $fleet->destination?->position;
        $legFuel = match ($fleet->status) {
            'returning' => self::isPortRecovery($fleet) ? ($fleet->navigation['port_recovery']['leg_fuel'] ?? NAN) : $fleet->reservedFuel,
            'traveling' => IntergalacticNavigation::usesV2($fleet->navigation)
                ? ($fleet->navigation['one_way_fuel'] ?? NAN)
                : max(0.0, ($fleet->reservedFuel - $fleet->orbitFuel) / 2),
            // La défense ou l’orbite arrive à son échéance sans port de retour.
            default => $fleet->orbitFuel,
        };
        $legFuel = $this->checkedRecoveryFuel($fleet, (float) $legFuel);
        $this->fuelExpenses->burnLocked($fleet, $legFuel, $atPort ? 'return' : ($fleet->status === 'traveling' ? 'outbound' : 'orbit'));
        $fleet->reservedFuel -= $legFuel;
        if ($atPort && IntergalacticNavigation::usesV2($fleet->navigation) && isset($fleet->navigation['recall'])) {
            // Le retour manuel n'avait affecté qu'une part de la réserve au
            // tronçon courant. Si ce port est aussi perdu, réutiliser sa marge
            // avant de se mettre en attente, sans convertir le fret en réserve.
            $fleet->reservedFuel += (float) ($fleet->navigation['unused_fuel_at_dock'] ?? 0);
            unset($fleet->navigation['unused_fuel_at_dock']);
            $this->checkedRecoveryFuel($fleet, 0.0);
        }
        if ($fleet->status === 'traveling') {
            $fleet->releaseOrbitFuel();
        }
        $fleet->orbitFuel = 0.0;

        $fleet->navigation['port_recovery'] = [
            'from' => $system !== null && $system->galaxy->universe->id === $fleet->playerUniverse->universe->id
                ? [$system->id, $system->galaxy->id, $system->coordX, $system->coordY, $position ?? 10]
                : null,
            'label' => $system !== null && $system->galaxy->universe->id === $fleet->playerUniverse->universe->id
                ? ($position !== null ? ($atPort ? $lostPort->coordinates() : $fleet->destination->coordinates()) : $system->galaxy->coordinateCode().':'.$system->number())
                : null,
        ];

        try {
            $ships = $this->fuel->forFleet($fleet, $this->hold->ships($fleet));
        } catch (\DomainException) {
            $ships = [];
        }
        $choices = [];
        foreach ($this->repo->planets($fleet->playerUniverse->universe, $fleet->playerUniverse) as $planet) {
            try {
                $choices[] = $this->portRecoveryQuote($fleet, $planet, $ships);
            } catch (\DomainException) {
                continue;
            }
        }
        usort($choices, static fn (array $a, array $b): int => [$a['seconds'], $a['target']->id] <=> [$b['seconds'], $b['target']->id]);
        if ($choices !== []) {
            $this->startPortRecovery($fleet, $choices[0], $this->clock->now());
            return;
        }

        $fleet->status = 'station_waiting';
        $fleet->arrivalAt = null;
        $fleet->returnPlanet = null;
        $fleet->dispatchToken = Uuid::v4()->toRfc4122();
        $this->notifications->enqueue(
            $fleet->playerUniverse,
            'Repli en attente : aucune colonie n’est atteignable avec la réserve. Vos vaisseaux et leur fret sont conservés sans coût de séjour. Reprise depuis Flottes.',
            journalKind: 'arrival',
        );
    }

    /** Le règlement normal brûle ensuite ce seul trajet. Le reste n’est jamais du fret. */
    public function preparePortRecoveryDockLocked(Fleet $fleet): void
    {
        $leg = $this->checkedRecoveryFuel($fleet, (float) ($fleet->navigation['port_recovery']['leg_fuel'] ?? NAN));
        $unused = $fleet->reservedFuel - $leg;
        if ($unused > 0) {
            $fleet->navigation['unused_fuel_at_dock'] = ($fleet->navigation['unused_fuel_at_dock'] ?? 0) + $unused;
        }
        $fleet->reservedFuel = $leg;
    }

    private function checkedRecoveryFuel(Fleet $fleet, float $leg): float
    {
        $reserve = $fleet->reservedFuel;
        $available = (float) ($fleet->cargo['hydrogen'] ?? 0) - (float) ($fleet->navigation['unused_fuel_at_dock'] ?? 0);
        $tolerance = max(1e-9, abs($reserve) * PHP_FLOAT_EPSILON * 64);
        if (!is_finite($reserve) || $reserve < 0 || !is_finite($available) || !is_finite($leg) || $leg < 0
            || $leg > $reserve + $tolerance || $reserve > $available + $tolerance) {
            throw new \DomainException('Réserve de repli incohérente. Aucun carburant ni fret n’a été prélevé.');
        }
        return max(0.0, min($leg, $reserve, $available));
    }

    private function portRecoveryQuote(Fleet $fleet, Planet $target, ?array $ships = null): array
    {
        $source = $fleet->navigation['port_recovery']['from'] ?? null;
        if (!is_array($source)) {
            throw new \DomainException('La position de cette flotte ne permet pas de calculer un trajet fiable.');
        }
        if ($target->owner?->id !== $fleet->playerUniverse->id || $target->solarSystem->galaxy->universe->id !== $fleet->playerUniverse->universe->id) {
            throw new \DomainException('La colonie de repli ne vous appartient pas dans cet univers.');
        }
        $coords = $this->coords($target);
        if ($source === $coords) {
            // Le port où la flotte attend lui appartient de nouveau ; aucun vol.
            $ships = [];
            $quote = ['distance' => 0.0, 'seconds' => 1, 'one_way_fuel' => 0.0];
        } else {
            $ships ??= $this->fuel->forFleet($fleet, $this->hold->ships($fleet));
            $config = $this->catalog->forUniverse($fleet->playerUniverse->universe);
            if (IntergalacticNavigation::usesV2($fleet->navigation)) {
                // Dans v1 l’entrée est codée 10 ; v2 ne la confond pas avec une planète.
                if ($source[4] === 10) {
                    $source[4] = null;
                }
                $quote = $this->intergalacticNavigation->recoveryQuote($fleet->navigation, $source, $coords, $ships, $fleet->speedRatio,
                    $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy'], $fleet->reservedFuel,
                    (float) ($fleet->cargo['hydrogen'] ?? 0) - (float) ($fleet->navigation['unused_fuel_at_dock'] ?? 0));
            } else {
                $distance = $this->navigation->distances($this->navigation->point($source), $coords);
                $quote = $this->calculator->quoteDistances($distance['normal'], $distance['hyper'], $distance['same'], $ships, $fleet->speedRatio,
                    $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy']);
            }
        }
        try {
            $quote['one_way_fuel'] = $this->checkedRecoveryFuel($fleet, $quote['one_way_fuel']);
        } catch (\DomainException) {
            throw new \DomainException('Réserve insuffisante pour ce repli. Le fret d’hydrogène ne sert pas de carburant.');
        }
        return $quote + [
            'ships' => $ships, 'target' => $target, 'distance_geometry' => GalaxyGeometry::SPIRAL,
            'version' => hash('sha256', json_encode([$fleet->dispatchToken, $target->id, $source, $quote['one_way_fuel'], $quote['seconds'], $fleet->reservedFuel], JSON_THROW_ON_ERROR)),
        ];
    }

    private function startPortRecovery(Fleet $fleet, array $quote, \DateTimeImmutable $at): void
    {
        $target = $quote['target'];
        $this->manager->lockCurrent($target);
        if ($target->owner?->id !== $fleet->playerUniverse->id) {
            throw new \DomainException('La colonie de repli ne vous appartient plus.');
        }
        if ($quote['distance'] > 0) {
            $route = isset($quote['route']) ? $this->intergalacticNavigation->freeze($quote, $at)
                : $this->navigation->freeze($fleet->navigation['port_recovery']['from'], $this->coords($target), $quote['ships'],
                    $fleet->speedRatio, $this->catalog->rules()['fuel_ratio_policy'], $quote, $at);
            unset($fleet->navigation['return_legs'], $fleet->navigation['return_target']);
            $fleet->navigation = array_replace($fleet->navigation, $route);
        } elseif (IntergalacticNavigation::usesV2($fleet->navigation)) {
            $fleet->navigation['return_legs'] = [];
            $fleet->navigation['return_target'] = $this->coords($target);
        }
        $fleet->navigation['port_recovery']['leg_fuel'] = $quote['one_way_fuel'];
        unset($fleet->navigation['recall']);
        $fleet->returnPlanet = $target;
        $fleet->status = 'returning';
        $fleet->departureAt = $at;
        $fleet->travelSeconds = $quote['seconds'];
        $fleet->arrivalAt = $at->modify('+'.$quote['seconds'].' seconds');
        $this->navigation->beginLeg($fleet, $at);
        $this->dispatch->schedule($fleet);
        $this->notifications->enqueue($fleet->playerUniverse, 'Colonie de retour indisponible : votre flotte se replie vers '.$target->name.'.', journalKind: 'arrival');
    }

    public function owned(PlayerUniverse $member,int $id): Fleet
    {
        $fleet=$this->repo->find(Fleet::class,$id);
        if(!$member->isPlayerControlled() || $member->player->lockedAt!==null || !$fleet || $fleet->playerUniverse->id!==$member->id || $fleet->playerUniverse->universe->id!==$member->universe->id
            || $fleet->homePlanet->solarSystem->galaxy->universe->id!==$member->universe->id
            || ($fleet->mission!=='station' && !self::isPortRecovery($fleet)) || $fleet->status!=='station_waiting') throw new \DomainException('Stationnement en attente inaccessible.');
        return $fleet;
    }

    public function preview(PlayerUniverse $member,int $id,int $targetId): array
    {
        return $this->manager->transaction(function()use($member,$id,$targetId){
            $this->guard->lockMembership($member);$this->vacations->assertCanSendFleet($member);
            $fleet=$this->owned($member,$id);$this->manager->lock($fleet);
            return $this->resumeQuote($fleet,$targetId);
        });
    }

    public function resume(PlayerUniverse $member,int $id,int $targetId,string $version,string $key): void
    {
        $this->manager->transaction(function()use($member,$id,$targetId,$version,$key){
            $this->guard->lockMembership($member);$this->vacations->assertCanSendFleet($member);
            if(!$this->guard->receipt($member,$key)) return;
            $fleet=$this->owned($member,$id);$this->manager->lock($fleet);
            $quote=$this->resumeQuote($fleet,$targetId);
            if(!hash_equals($quote['version'],$version)) throw new \DomainException('Le devis a changé. Recalculez le trajet.');
            if (self::isPortRecovery($fleet)) {
                $this->startPortRecovery($fleet, $quote, $this->clock->now());
                return;
            }
            $source=$this->position($fleet);
            if($source->id===$quote['target']->id) $this->install($fleet,$source);
            else $this->start($fleet,$source,$quote,true);
        });
    }

    private function resumeQuote(Fleet $fleet,int $id): array
    {
        $planet=$this->repo->find(Planet::class,$id);
        if(!$planet || $planet->owner?->id!==$fleet->playerUniverse->id
            || $planet->solarSystem->galaxy->universe->id!==$fleet->playerUniverse->universe->id
            || !$this->repo->one(PlayerDiscovery::class,['playerUniverse'=>$fleet->playerUniverse,'solarSystem'=>$planet->solarSystem])) {
            throw new \DomainException('Choisissez une colonie possédée et découverte dans cet univers.');
        }
        $this->manager->lock($planet);
        return self::isPortRecovery($fleet)
            ? $this->portRecoveryQuote($fleet, $planet)
            : $this->route($fleet,$this->position($fleet),$planet);
    }

    private function position(Fleet $fleet): Planet
    {
        $planet=$this->repo->find(Planet::class,$fleet->navigation['station']['position_planet_id']??0);
        if(!$planet || $planet->solarSystem->galaxy->universe->id!==$fleet->playerUniverse->universe->id) throw new \DomainException('Position de la flotte indisponible.');
        return $planet;
    }

    private function route(Fleet $fleet,Planet $source,Planet $target): array
    {
        $ships=$this->fuel->forFleet($fleet,$this->hold->ships($fleet));
        if(!$ships) throw new \DomainException('Vaisseaux indisponibles.');
        $config=$this->catalog->forUniverse($fleet->playerUniverse->universe);
        $quote = IntergalacticNavigation::usesV2($fleet->navigation)
            ? $this->intergalacticNavigation->recoveryQuote($fleet->navigation, $this->coords($source), $this->coords($target), $ships,
                $fleet->speedRatio, $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy'],
                $fleet->reservedFuel, (float) ($fleet->cargo['hydrogen'] ?? 0))
            : $this->calculator->quote($this->coords($source), $this->coords($target), $ships, $fleet->speedRatio,
                $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy']);
        if($source->id===$target->id) {$quote['seconds']=0;$quote['one_way_fuel']=0.0;}
        $tolerance=max(1e-9,abs($fleet->reservedFuel)*PHP_FLOAT_EPSILON*64);
        if(!is_finite((float)($fleet->cargo['hydrogen']??0)) || !is_finite($fleet->reservedFuel) || $fleet->reservedFuel<0 || $quote['one_way_fuel']>$fleet->reservedFuel+$tolerance
            || ($fleet->cargo['hydrogen']??0)+$tolerance<$fleet->reservedFuel) throw new \DomainException('Réserve insuffisante pour ce repli. Le fret d’hydrogène ne sert pas de carburant.');
        $quote['one_way_fuel']=min($quote['one_way_fuel'],$fleet->reservedFuel);
        return $quote+['ships'=>$ships,'target'=>$target,'arrival_at'=>$this->clock->now()->modify('+'.$quote['seconds'].' seconds'),
            'version'=>hash('sha256',json_encode([$fleet->dispatchToken,$target->id,$quote['one_way_fuel'],$quote['seconds'],$fleet->reservedFuel],JSON_THROW_ON_ERROR))];
    }

    private function start(Fleet $fleet,Planet $source,array $quote,bool $requireSlots=false): void
    {
        $target=$quote['target'];
        if (IntergalacticNavigation::usesV2($fleet->navigation)) {
            $this->manager->lockCurrent($target);
        } else {
            $this->manager->lock($target);
        }
        if($target->owner?->id!==$fleet->playerUniverse->id) throw new \DomainException('La colonie de repli ne vous appartient plus.');
        if($source->id===$target->id) {$this->install($fleet,$target);return;}
        $this->economicDeployment->clear($fleet);
        $state=$fleet->navigation['station'];$state['leg_fuel']=$quote['one_way_fuel'];
        $refundable = ($fleet->navigation[Fleet::PLANETARY_FUEL_REFUND] ?? false) === true;
        $fleet->navigation = isset($quote['route']) ? $this->intergalacticNavigation->freeze($quote, $this->clock->now())
            : $this->navigation->freeze($this->coords($source), $this->coords($target), $quote['ships'],
                $fleet->speedRatio, $this->catalog->rules()['fuel_ratio_policy'], $quote, $this->clock->now());
        if ($refundable) {
            $fleet->navigation[Fleet::PLANETARY_FUEL_REFUND] = true;
        }
        $fleet->navigation['station']=$state;
        $fleet->navigation['station']['route_origin_id']=$source->id;
        $fleet->destination=$target;$fleet->destinationSystem=$target->solarSystem;$fleet->returnPlanet=$target;
        $fleet->status='returning';$fleet->departureAt=$this->clock->now();$fleet->travelSeconds=$quote['seconds'];$fleet->arrivalAt=$quote['arrival_at'];
        $this->navigation->beginLeg($fleet,$fleet->departureAt);
        $this->economicDeployment->reserve($fleet,$target,$requireSlots);
        $this->dispatch->schedule($fleet);
        $this->notifications->enqueue($fleet->playerUniverse,'Votre flotte de stationnement se replie vers '.$target->name.'.',journalKind:'arrival');
    }

    private function install(Fleet $fleet,Planet $planet): void
    {
        $wasRerouted = $fleet->status !== 'traveling';
        $settlement = $this->hold->install($fleet, $planet, discardOverflow: true);
        $reportCreated = $this->reports->record($fleet, $planet, $settlement, $wasRerouted);
        $message = 'Votre flotte est désormais basée sur '.$planet->name.'.';
        $lostFreight = array_sum($settlement['overflow']) > 0;
        if ($lostFreight) {
            $message .= ' Le fret excédant la capacité de stockage a été perdu.';
        }
        // Une perte de fret reste signalée indépendamment du mode de lecture du rapport.
        $this->notifications->enqueue(
            $fleet->playerUniverse,
            $message,
            journalKind: 'arrival',
            reportCategory: $reportCreated && !$lostFreight ? TransportReport::KIND_STATIONING : null,
        );
    }

    private function coords(Planet $planet): array
    {
        $system=$planet->solarSystem;
        return [$system->id,$system->galaxy->id,$system->coordX,$system->coordY,$planet->position];
    }
}
