<?php
namespace App\Service\Combat;

use App\Entity\{CombatEvent,FleetShip,PlanetOccupation};
use App\Repository\GameRepository;
use App\Service\Player\RelationResolver;

/** Lecture de l'état courant ; le transfert doit la refaire sous verrou, après traitement des files échues. */
final class OccupationReadiness
{
    public function __construct(private GameRepository $repo,private OccupationPolicy $policy,private OccupationService $occupations,private RelationResolver $relations) {}

    public function inspect(PlanetOccupation $occupation): array
    {
        $planet=$occupation->planet;$member=$occupation->occupant;
        $combatOpen=$this->repo->one(CombatEvent::class,['planet'=>$planet,'status'=>'pending'])!==null;
        $present=[];$colonyShipIds=[];$hostile=$this->repo->hasPlanetHostileUnits($planet);
        foreach($this->repo->fleetsPresentForOccupation($planet) as $fleet) {
            if($fleet->playerUniverse->id===$member->id && $fleet->status==='occupying') {
                if (!$occupation->destructive) $present[$fleet->id] = $fleet->id;
                foreach($this->repo->all(FleetShip::class,['fleet'=>$fleet],['id'=>'ASC']) as $ship) {
                    if ($ship->quantity < 1) continue;
                    $present[$fleet->id] = $fleet->id;
                    if ($ship->slug === 'colony_ship') $colonyShipIds[] = $ship->id;
                }
            } elseif($fleet->playerUniverse->id!==$member->id && !$this->relations->allied($member,$fleet->playerUniverse)) $hostile=true;
        }
        $lastReturn = null;
        $pendingReturns=[];
        foreach($this->repo->fleetsAwayFromOccupation($planet) as $fleet) {
            if($fleet->playerUniverse->id!==$member->id && !$this->relations->allied($member,$fleet->playerUniverse)) {
                $pendingReturns[] = $fleet->id;
                if ($fleet->arrivalAt !== null && ($lastReturn === null || $lastReturn < $fleet->arrivalAt)) {
                    $lastReturn = $fleet->arrivalAt;
                }
            }
        }
        $hasCapacity=count($this->repo->planets($member->universe,$member))+$this->occupations->reservedSlots($member)<=$this->occupations->colonyLimit($member);
        $decision=$this->policy->decision($occupation,$combatOpen,$present!==[],$colonyShipIds!==[],$hasCapacity,$hostile,$pendingReturns!==[]);
        if($occupation->isActive() && !$this->occupations->canOccupy($member)) $decision='occupant_unavailable';
        sort($colonyShipIds,SORT_NUMERIC);
        return ['decision'=>$decision,'combat_open'=>$combatOpen,'fleet_ids'=>array_values($present),'colony_ship_ids'=>$colonyShipIds,
            'hostile_forces'=>$hostile,'last_return'=>$lastReturn,'pending_return_ids'=>$pendingReturns,'has_capacity'=>$hasCapacity];
    }
}
