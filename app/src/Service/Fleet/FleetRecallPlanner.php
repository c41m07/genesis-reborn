<?php
namespace App\Service\Fleet;

use App\Entity\{AdminAuditLog,CombatParticipant,Fleet,FleetShip,GuildHallConvoy,NorthpolFlight,Planet,PlayerBoost,PlayerTechnology,PlayerUniverse};
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Guild\GuildHallFlight;
use App\Service\Northpol\NorthpolFlights;

final class FleetRecallPlanner
{
    public function __construct(private GameRepository $repo,private FleetNavigation $navigation,
        private MovementCalculator $calculator,private GameCatalog $catalog,private TechnologyEffectCalculator $technologyEffects,
        private FleetFuel $fuel, private IntergalacticNavigation $intergalacticNavigation) {}

    public function destination(PlayerUniverse $member,Fleet $fleet,?int $id): Planet
    {
        if($fleet->homePlanet->owner?->id===$member->id) {
            if($id!==null && $id!==0 && $id!==$fleet->homePlanet->id) throw new \DomainException('La flotte doit revenir à sa colonie d’origine tant qu’elle vous appartient.');
            return $fleet->homePlanet;
        }
        $planet=$id?$this->repo->find(Planet::class,$id):null;
        if(!$planet instanceof Planet || $planet->owner?->id!==$member->id
            || $planet->solarSystem->galaxy->universe->id!==$member->universe->id) throw new \DomainException('L’origine est perdue. Choisissez une colonie de repli de cet univers.');
        return $planet;
    }

    public function plan(PlayerUniverse $member,Fleet $fleet,?int $returnPlanetId,\DateTimeImmutable $now): array
    {
        if(!in_array($fleet->status,['traveling','orbiting','orbit_pending'],true)) throw new \DomainException('Rappel indisponible pour un retour, un combat ou une occupation.');
        $hallConvoy = $fleet->mission === GuildHallConvoy::MISSION;
        if ($hallConvoy) {
            $receipt = $this->repo->one(GuildHallConvoy::class, ['fleet' => $fleet]);
            $target = $fleet->navigation['target'] ?? null;
            // N’ouvrir le rappel qu’au départ attesté. Une opération interne n’entre
            // pas dans le catalogue des missions publiques ; ne pas reconstruire sa route à 10.
            if ($fleet->status !== 'traveling' || !$receipt instanceof GuildHallConvoy
                || !$receipt->canSettle($fleet->dispatchToken) || $fleet->destinationSystem === null || !is_array($target)
                || ($target[0] ?? null) !== $fleet->destinationSystem->id
                || ($target[4] ?? null) !== GuildHallFlight::DOCK_POSITION) {
                throw new \DomainException('Le trajet documenté ne permet pas de rappeler ce convoi.');
            }
        } elseif ($fleet->mission === NorthpolFlights::MISSION) {
            $receipt = $this->repo->one(NorthpolFlight::class, ['fleetId' => $fleet->id]);
            $target = $fleet->navigation['target'] ?? null;
            if (!$receipt instanceof NorthpolFlight || $receipt->membership->id !== $member->id
                || $receipt->withdrawnAt !== null || !$receipt->canRecallAt($fleet, $now) || !hash_equals($receipt->dispatchToken, $fleet->dispatchToken)
                || $fleet->destinationSystem === null || !is_array($target) || ($target[0] ?? null) !== $fleet->destinationSystem->id
                || !array_key_exists(4, $target) || $target[4] !== null) {
                throw new \DomainException('Le trajet documenté ne permet pas de rappeler cette flotte Northpol.');
            }
            $utc = new \DateTimeZone('UTC');
            $now = $now->setTimezone($utc);
            $dueAt = $receipt->dueAt->setTimezone($utc)->setMicrosecond(0);
            if ($fleet->status === 'orbiting') {
                $dueAt = $dueAt->modify('+'.$fleet->orbitDurationSeconds.' seconds');
            }
            $arrival = $fleet->arrivalAt === null ? null : $fleet->arrivalAt->setTimezone($utc)->setMicrosecond(0);
            if ($arrival != $dueAt || $now >= $dueAt) {
                throw new \DomainException('L’échéance est atteinte ou a changé : la flotte doit rejoindre Northpol.');
            }
            // Le plan utilise la précision à la seconde du trajet enregistré sur une copie.
            $fleet = clone $fleet;
            $fleet->arrivalAt = $dueAt;
            if ($fleet->departureAt !== null) {
                $fleet->departureAt = $fleet->departureAt->setTimezone($utc)->setMicrosecond(0);
            }
        } elseif (in_array($fleet->mission, \App\Service\Voraclys\VoraclysSorties::MISSIONS, true)) {
            if ($fleet->status !== 'traveling' || empty($fleet->navigation['voraclys_event'])) {
                throw new \DomainException('Cette flotte a déjà rejoint le combat contre Voraclys.');
            }
        } elseif (!in_array($fleet->mission, DestinationCatalogue::MISSIONS, true)) {
            throw new \DomainException('Mission non rappelable.');
        }
        if($fleet->arrivalAt && $fleet->arrivalAt<=$now) throw new \DomainException('L’échéance est atteinte : l’arrivée doit être résolue avant toute autre action.');
        if($fleet->status!=='orbit_pending' && (!$fleet->arrivalAt || !$fleet->departureAt)) throw new \DomainException('Chronologie insuffisante pour un rappel fiable.');
        foreach($this->repo->all(CombatParticipant::class,['fleet'=>$fleet]) as $participant)
            if($participant->combatEvent->status==='pending') throw new \DomainException('Cette flotte participe à un combat en cours.');
        if(array_sum(array_map(static fn(FleetShip $ship)=>$ship->quantity,$this->repo->all(FleetShip::class,['fleet'=>$fleet])))<1) throw new \DomainException('Cette flotte ne possède plus de vaisseau.');
        $returnPlanet=$this->destination($member,$fleet,$returnPlanetId);
        $state=$fleet->navigation??$this->legacyNavigation($fleet);
        if (IntergalacticNavigation::usesV2($state)) {
            if ($fleet->status !== 'traveling') {
                throw new \DomainException('Rappel intergalactique indisponible pendant le séjour.');
            }
            $progress = $this->navigation->progress($fleet, $now);
            $originLost = $returnPlanet->id !== $fleet->homePlanet->id;
            $hydrogen = (float) ($fleet->cargo['hydrogen'] ?? 0) - (float) ($state['unused_fuel_at_dock'] ?? 0);
            if ($originLost) {
                $config = $this->catalog->forUniverse($member->universe);
                $plan = $this->intergalacticNavigation->recallToPort($state, $progress, $this->coords($returnPlanet),
                    $this->ships($fleet), $fleet->speedRatio, $config['multipliers']['travel_time'], $this->catalog->rules()['fuel_ratio_policy'],
                    $fleet->reservedFuel, $hydrogen);
            } else {
                $plan = $this->intergalacticNavigation->recall($state, $progress, $fleet->reservedFuel, $hydrogen);
            }
            $state['return_legs'] = $plan['return_legs'];
            $state['return_target'] = $plan['return_target'];
            return [
                'at' => $now, 'navigation' => $state, 'progress' => $progress, 'position' => null,
                'spent_now' => $plan['spent_now'], 'return_fuel' => $plan['return_fuel'], 'unused_fuel' => $plan['unused_fuel'],
                'seconds' => $plan['seconds'], 'arrival_at' => $now->modify('+'.$plan['seconds'].' seconds'),
                'return_planet' => $returnPlanet, 'origin_lost' => $originLost, 'freight' => $fleet->freight(),
                'version' => hash('sha256', $fleet->dispatchToken),
            ];
        }
        if(($state['version']??null)!==1 || empty($state['legs'])) throw new \DomainException('Les données de cette ancienne flotte ne permettent pas un rappel fiable. La mission continue normalement.');
        $copy=clone $fleet;$copy->navigation=$state;
        if($fleet->status==='traveling') {
            $progress=$this->navigation->progress($copy,$now);$traveled=$this->navigation->traveled($state,$progress);
            $spent=$traveled['fuel'];$fuel=$spent;$seconds=$traveled['seconds'];$position=$traveled['point'];
        } else {
            $progress=1.0;$position=$this->navigation->point($state['target']);
            $spent=$fleet->status==='orbiting'?$fleet->orbitFuel*$this->navigation->progress($copy,$now):0.0;
            $fuel=max(0.0,$fleet->reservedFuel-$fleet->orbitFuel);$seconds=max(1,$fleet->travelSeconds);
        }
        $originLost=$fleet->homePlanet->owner?->id!==$member->id;
        if($originLost) {
            $target=$this->coords($returnPlanet);$distances=$this->navigation->distances($position,$target);
            $config=$this->catalog->forUniverse($member->universe);
            $quote=$this->calculator->quoteDistances($distances['normal'],$distances['hyper'],$distances['same'],
                $this->ships($fleet),$fleet->speedRatio,$config['multipliers']['travel_time'],$this->catalog->rules()['fuel_ratio_policy']);
            $fuel=$quote['one_way_fuel'];$seconds=$quote['seconds'];
        }
        $hydrogen=(float)($fleet->cargo['hydrogen']??0);
        $available=$fleet->reservedFuel-$spent;
        // JSON et DOUBLE peuvent différer à la relecture ; tolérer seulement l’arrondi, puis plafonner au stock réel.
        $tolerance=max(1e-9,abs($fleet->reservedFuel)*PHP_FLOAT_EPSILON*64);
        if(!is_finite($hydrogen) || !is_finite($available) || !is_finite($fuel) || !is_finite($spent)
            || $available<-$tolerance || $fuel<0 || $fuel>$available+$tolerance
            || $hydrogen+$tolerance<$fleet->reservedFuel) throw new \DomainException('Carburant réservé insuffisant pour ce retour. Le fret et les stocks restent inchangés.');
        $spent=min($spent,$hydrogen,$fleet->reservedFuel);
        $available=max(0.0,min($hydrogen,$fleet->reservedFuel)-$spent);
        $fuel=min($fuel,$available);
        return ['at'=>$now,'navigation'=>$state,'progress'=>$progress,'position'=>$position,'spent_now'=>$spent,
            'return_fuel'=>$fuel,'unused_fuel'=>$available-$fuel,'seconds'=>$seconds,'arrival_at'=>$now->modify('+'.$seconds.' seconds'),
            'return_planet'=>$returnPlanet,'origin_lost'=>$originLost,'freight'=>$fleet->freight(),
            'version'=>hash('sha256',$fleet->dispatchToken)];
    }

    private function ships(Fleet $fleet): array
    {
        $ships=[];
        foreach($this->repo->all(FleetShip::class,['fleet'=>$fleet]) as $ship) if($ship->quantity>0) {
            $definition=$this->catalog->getTierForUniverse($fleet->playerUniverse->universe,'ships',$ship->slug,$ship->tier);
            $definition['quantity']=$ship->quantity;$ships[]=$definition;
        }
        if(!$ships) throw new \DomainException('Cette flotte ne possède plus de vaisseau.');
        $levels=$this->repo->levelsByTier(PlayerTechnology::class,['playerUniverse'=>$fleet->playerUniverse]);
        return $this->fuel->forFleet($fleet,$this->technologyEffects->applyToShips($ships,$levels,$fleet->playerUniverse->universe));
    }

    private function legacyNavigation(Fleet $fleet): array
    {
        $target=$fleet->destination?->solarSystem??$fleet->destinationSystem;
        if(!$target || !$fleet->departureAt || $fleet->travelSeconds<1) throw new \DomainException('Les données de cette ancienne flotte ne permettent pas un rappel fiable. La mission continue normalement.');
        foreach($this->repo->all(PlayerBoost::class,['operationType'=>'fleet','operationId'=>$fleet->id,'status'=>'used']) as $boost)
            if($fleet->status!=='orbit_pending' && (!$boost->usedAt || $boost->usedAt>=$fleet->departureAt)) throw new \DomainException('L’avancement de cette ancienne flotte boostée ne peut pas être reconstitué avec certitude. La mission continue normalement.');
        foreach($this->repo->all(AdminAuditLog::class,['targetType'=>'fleet','targetId'=>$fleet->id,'action'=>'admin_fleet_reschedule']) as $audit)
            if($fleet->status!=='orbit_pending' && $audit->createdAt>=$fleet->departureAt) throw new \DomainException('L’échéance de cette ancienne flotte a été modifiée sans suivi de progression. La mission continue normalement.');
        $origin=$this->coords($fleet->homePlanet);
        $end=[$target->id,$target->galaxy->id,$target->coordX,$target->coordY,$fleet->destination?->position];
        $traveling=$fleet->status==='traveling';
        if($traveling && ($origin[0]!==$end[0] || !$fleet->arrivalAt
            || $fleet->arrivalAt->getTimestamp()!==$fleet->departureAt->getTimestamp()+$fleet->travelSeconds))
            throw new \DomainException('Le trajet de cette ancienne flotte ne permet pas un rappel fiable. La mission continue normalement.');
        $fuel=$traveling?max(0.0,($fleet->reservedFuel-$fleet->orbitFuel)/2):max(0.0,$fleet->reservedFuel-$fleet->orbitFuel);
        return ['version'=>1,'origin'=>$origin,'target'=>$end,'seconds'=>$fleet->travelSeconds,'one_way_fuel'=>$fuel,
            'legs'=>[['from'=>$origin,'to'=>$end,'seconds'=>$fleet->travelSeconds,'fuel'=>$fuel,'hyper'=>false]],
            'active'=>['status'=>$fleet->status,'progress'=>0.0,'at'=>$fleet->departureAt->getTimestamp()]];
    }

    private function coords(Planet $planet): array
    {
        $system=$planet->solarSystem;
        return [$system->id,$system->galaxy->id,$system->coordX,$system->coordY,$planet->position];
    }
}
