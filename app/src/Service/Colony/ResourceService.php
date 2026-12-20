<?php
namespace App\Service\Colony;
use App\Service\Voraclys\VoraclysProduction;
use App\Entity\{Planet,PlanetResource,PlanetBuilding,PlayerUniverse,Universe};
use App\Service\Event\ProductionTimeline;
use App\Repository\GameRepository;
use App\Manager\GameManager;
use App\Service\Catalog\GameCatalog;
use Psr\Clock\ClockInterface;
use App\Service\Player\VacationCalendar;
use App\Service\Boost\TimedBoostEffects;

final class ResourceService
{
    /** Ordre du bandeau et des champs de ressources, sans incidence sur les calculs. */
    public const DISPLAY_ORDER = ['metal', 'nano', 'hydrogen', 'antimatter', 'electricity'];


    public function __construct(private GameRepository $repo,private GameManager $manager,private GameCatalog $catalog,private ClockInterface $clock,private \App\Service\Event\GameEventService $events,private VacationCalendar $vacations,private EconomicUnitCapacity $economicUnits, private TimedBoostEffects $timedBoosts, private ?\App\Service\Guild\GuildProductionSharing $sharing = null) {}
    public static function stock(float $stock,float $rate,\DateTimeImmutable $last,\DateTimeImmutable $now,float $cap): float
    {
        return min(max($cap,$stock),max(0,$stock)+max(0,$now->getTimestamp()-$last->getTimestamp())*$rate);
    }
    public function initialize(Planet $planet,bool $colony=false,?array $initialLevels=null,float $stockMultiplier=1,bool $firstAccountPlanet=false): void
    {
        $levels=$initialLevels??$this->repo->levelsByTier(PlanetBuilding::class,['planet'=>$planet]);
        $context=$this->catalogueContext($planet);
        $stockProfile = $colony ? 'colony_initial_stock' : ($firstAccountPlanet ? 'new_account_first_planet_stock' : 'initial_stock');
        foreach ($this->catalog->rules()['resources'] as $slug=>$label) {
            if($this->repo->one(PlanetResource::class,['planet'=>$planet,'resourceType'=>$slug])) continue;
            $capacity=$this->capacity($planet,$slug,$levels);
            $stock=$this->catalog->rules()[$stockProfile][$slug];
            $r=new PlanetResource();$r->planet=$planet;$r->resourceType=$slug;
            $r->currentStock=min($capacity,$stock*$stockMultiplier);
            $r->lastUpdatedAt=$this->clock->now();
            $r->productionRate=$this->rate($planet,$slug,0,$levels,$context);
            $this->manager->save($r);
        }
    }
    public function capacity(Planet $planet,string $slug,array $buildings,?\DateTimeImmutable $at=null): float
    {
        $rules = $this->catalog->rules();
        $storedLevels = $buildings['storage_'.$slug] ?? 0;
        $added = 0.0;
        foreach (GameCatalog::TIERS as $tier) {
            $level = $this->tierLevel($storedLevels, $tier);
            $added += GameCatalog::compoundedLevels($level, $tier, $rules['building_level_growth'] ?? []) * GameCatalog::tierFactor($tier) * $rules['storage_capacity_per_level'];
        }
        if (!is_finite($added)) {
            throw new \DomainException('La capacité du dépôt dépasse la précision numérique disponible.');
        }
        return $rules['base_storage_capacity'] + $added;
    }
    public function catalogueContext(Planet $planet, ?array $resourceSnapshot = null, ?\DateTimeImmutable $observedAt = null): CatalogueProductionContext
    {
        $now = $observedAt ?? $this->clock->now();
        return new CatalogueProductionContext(
            $planet,
            $planet->owner !== null && $this->vacations->isActive($planet->owner, $now),
            $this->productionMultiplier($planet, $now),
            $this->economicUnits->inventory($planet),
            $resourceSnapshot,
        );
    }

    public function rate(Planet $planet,string $slug,int $mineLevel,?array $levels=null,?CatalogueProductionContext $context=null):float
    {
        $context?->assertPlanet($planet);
        if ($context?->onVacation ?? ($planet->owner !== null && $this->vacations->isActive($planet->owner))) return 0.0;
        $levels??=['mine_'.$slug=>['basic'=>$mineLevel]];$input=$this->operatingInput($planet,$levels,productionMultiplier:$context?->eventMultiplier,economicInventory:$context?->economicInventory);$rate=(float)($input['base'][$slug]??0.0);
        foreach($input['factories'] as $factory)if($factory['resource']===$slug)$rate+=$factory['rate'];
        return $rate;
    }

    /** Taux nominal d’une unité civile active sur cette colonie, en ressources par seconde. */
    public function economicUnitRate(Planet $planet, array $definition, ?CatalogueProductionContext $context = null): float
    {
        $context?->assertPlanet($planet);
        if ($context?->onVacation ?? ($planet->owner !== null && $this->vacations->isActive($planet->owner))) {
            return 0.0;
        }
        $economic = $definition['economic_unit'];
        $tier = $definition['_tier'];
        $universe = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe);
        $now = $this->clock->now();
        $eventMultiplier = $context?->eventMultiplier ?? $this->productionMultiplier($planet, $now);
        // Même rendement local que la source civile d’operatingInput, sans multiplier
        // par les effectifs ni déduire les pertes de stockage d’un aperçu par unité active.
        return (float) $economic['production_per_hour'][$tier] / 3600
            * $this->positionFactor($planet, $economic['resource'])
            * (float) $universe['multipliers']['resource_production'] * $eventMultiplier * $planet->productionFactorAt($now)
            * VoraclysProduction::factor($planet, $economic['resource'], at: $now->getTimestamp());
    }

    private function tierLevel(int|array $levels,string $tier):int
    {
        if(is_int($levels))return $tier==='basic'?$levels:0;
        return (int)($levels[$tier]??0);
    }

    public function positionProductionModifiers(Planet $planet): array
    {
        $modifiers=[];
        foreach($this->catalog->rules()['resources'] as $slug=>$label) {
            $modifiers[]=['label'=>$label,'percent'=>round(($this->positionFactor($planet,$slug)-1)*100,2)];
        }
        return $modifiers;
    }

    private function positionFactor(Planet $planet,string $slug): float
    {
        $factors=$this->catalog->rules()['position_production_factors']??[];
        $group=match($slug){'metal','electricity','nano'=>$slug,default=>$slug};
        $definition=$factors[$group]??[];
        if(isset($definition['all_positions'])) return (float)$definition['all_positions'];
        $first=(float)($definition['position_1']??1);
        $last=(float)($definition['position_9']??1);
        $ratio=($planet->position-1)/8;
        return $first+($last-$first)*$ratio;
    }

    private function operatingInput(Planet $planet,array $levels,?\DateTimeImmutable $at=null,?float $productionMultiplier=null,?array $economicInventory=null):array
    {
        $rules=$this->catalog->rules();$universe=$this->catalog->forUniverse($planet->solarSystem->galaxy->universe);$mult=(float)$universe['multipliers']['resource_production'];$base=[];
        foreach($rules['resources'] as $slug=>$label)$base[$slug]=(float)($rules['base_production'][$slug]??0)*$this->positionFactor($planet,$slug)*$mult;
        // Les unités civiles n'ont aucun entretien : leur apport est une source autonome,
        // hors du rendement électrique des usines, mais dans la même simulation de stocks.
        $civilSources=[];
        foreach($this->economicUnits->state($planet,$levels,$economicInventory) as $slug=>$tiers) {
            foreach($tiers as $state) {
                $resource=$state['resource'];
                $rate=$state['production_per_hour']/3600*$this->positionFactor($planet,$resource)*$mult;
                $civilSources[$resource][$slug]=($civilSources[$resource][$slug]??0.0)+$rate;
                $base[$resource]=($base[$resource]??0.0)+$rate;
            }
        }
        $factories=[];
        $at ??= $this->clock->now();
        $eventMultiplier = ($productionMultiplier ?? $this->productionMultiplier($planet, $at)) * $planet->productionFactorAt($at);
        $damageAt = $at->getTimestamp();
        foreach($base as $slug=>$rate)$base[$slug]*=$eventMultiplier * VoraclysProduction::factor($planet, $slug, at: $damageAt);
        foreach($civilSources as $slug => &$sources)foreach($sources as &$rate)$rate*=$eventMultiplier * VoraclysProduction::factor($planet, $slug, at: $damageAt);
        unset($sources,$rate);
        foreach ($universe['catalog']['buildings'] as $building) {
            $resource = $building['production_resource'] ?? null;
            if (!is_string($resource)) {
                continue;
            }
            $outputLevels = 0.0;
            $powerLevels = 0.0;
            foreach (GameCatalog::TIERS as $tier) {
                $level = $this->tierLevel($levels[$building['slug']] ?? 0, $tier);
                $factor = $this->catalog->productionTierFactor($tier);
                $outputLevels += GameCatalog::compoundedLevels($level, $tier, $rules['building_level_growth'] ?? []) * $factor;
                $powerLevels += GameCatalog::compoundedLevels($level, $tier, $rules['extractor_electricity_level_growth'] ?? []) * $factor;
            }
            if ($outputLevels <= 0) {
                continue;
            }
            // L’électricité dépend des niveaux de chaque rang. Le réacteur prélève son hydrogène selon le débit produit.
            $location = $this->positionFactor($planet, $resource) * $mult * VoraclysProduction::factor($planet, $resource, $building['slug'], $damageAt);
            $rate = $outputLevels * ($building['production_per_level'] ?? $rules['mine_production_per_level']) * $location * $eventMultiplier;
            $electricity = $resource === 'electricity' ? 0.0 : $powerLevels * ($building['electricity_use_per_level'] ?? $rules['factory_electricity_use_per_level']) * $location;
            $hydrogen = $resource === 'antimatter' ? $rate * ($building['hydrogen_per_output'] ?? $rules['antimatter_hydrogen_per_unit']) : 0.0;
            $factories[] = ['slug' => $building['slug'], 'resource' => $resource, 'rate' => $rate, 'electricity' => $electricity, 'hydrogen' => $hydrogen];
        }
        return ['base'=>$base,'factories'=>$factories,'civil_sources'=>$civilSources];
    }

    public function factoryConsumption(Planet $planet,string $buildingSlug,array $levels,?CatalogueProductionContext $context=null):array
    {
        $context?->assertPlanet($planet);
        if ($context?->onVacation ?? ($planet->owner !== null && $this->vacations->isActive($planet->owner))) return ['electricity'=>0.0,'hydrogen'=>0.0];
        $input=$this->operatingInput($planet,$levels,productionMultiplier:$context?->eventMultiplier,economicInventory:$context?->economicInventory);$result=['electricity'=>0.0,'hydrogen'=>0.0];
        foreach($input['factories'] as $factory)if($factory['slug']===$buildingSlug){$result['electricity']+=(float)$factory['electricity'];$result['hydrogen']+=(float)$factory['hydrogen'];}
        return $result;
    }

    private function simulate(Planet $planet,array $levels,array $stocks,int $elapsed,?\DateTimeImmutable $at=null,?array $economicInventory=null,?float $productionMultiplier=null,bool $includeTotals=false,array $hallRoom=[]):array
    {
        $input=$this->operatingInput($planet,$levels,$at,productionMultiplier:$productionMultiplier,economicInventory:$economicInventory);$capacities=[];foreach($this->catalog->rules()['resources'] as $slug=>$label)$capacities[$slug]=$this->capacity($planet,$slug,$levels,$at);
        $result=FactoryEconomy::simulate($input['base'],$input['factories'],$stocks,$capacities,$elapsed,(float)($this->catalog->rules()['minimum_factory_efficiency']??.1),$includeTotals,$hallRoom);
        // Distinguer les sources civiles du socle passif sans ajouter de consommation fictive.
        foreach($input['civil_sources'] as $resource=>$sources) {
            $result['sources'][$resource]['base']-=array_sum($sources);
            foreach($sources as $slug=>$rate)$result['sources'][$resource][$slug]=$rate;
        }
        return $result;
    }

    /**
     * Projection à état fourni pour les études hors base. Le contexte complet évite toute lecture
     * d'effectifs, d'événements ou de vacances persistés ; aucune écriture ni progression de compte.
     * @param array<string,array<string,int>> $levels
     * @param array<string,float|int> $stocks
     */
    public function project(Planet $planet, array $levels, array $stocks, int $elapsed, CatalogueProductionContext $context): array
    {
        $context->assertPlanet($planet);
        if ($elapsed < 0) throw new \InvalidArgumentException('Durée de projection invalide.');
        if ($context->economicInventory === null || !is_finite($context->eventMultiplier) || $context->eventMultiplier < 0) {
            throw new \InvalidArgumentException('La projection exige un inventaire et un multiplicateur explicites.');
        }
        $result = $this->simulate($planet,$levels,$stocks,$context->onVacation?0:$elapsed,
            economicInventory:$context->economicInventory,productionMultiplier:$context->eventMultiplier,includeTotals:true);
        return $context->onVacation ? $this->pause($result) : $result;
    }

    private function pause(array $result): array
    {
        $result['rates'] = array_fill_keys(array_keys($result['rates']),0.0);
        foreach (['production','consumption','uncredited'] as $key) {
            $result[$key] = array_fill_keys(array_keys($result['rates']),0.0);
        }
        foreach (['sources','consumption_sources'] as $key) {
            foreach ($result[$key] as &$sources) {
                $sources = array_fill_keys(array_keys($sources),0.0);
            }
        }
        unset($sources);
        foreach (['efficiency','antimatter_efficiency','electricity_consumption','hydrogen_consumption'] as $key) {
            $result[$key] = 0.0;
        }
        return $result;
    }

    private function productionMultiplier(Planet $planet, \DateTimeImmutable $at): float
    {
        return $this->events->productionMultiplier($planet->solarSystem->galaxy->universe, $at)
            * $this->timedBoosts->factor($planet->owner, TimedBoostEffects::PRODUCTION, $at);
    }

    private function simulateRange(Planet $planet, array $levels, array $stocks, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $economicInventory = null, ?array $windows = null, ?ProductionTimeline $timeline = null, ?array $periods = null, ?array $sharing = null): array
    {
        $universe = $planet->solarSystem->galaxy->universe;
        $cursor = $from;
        $economicInventory ??= $this->economicUnits->inventory($planet);
        $timeline ??= $this->events->productionTimeline($universe);
        $points = $timeline->changePoints($from, $to);
        $converted = $planet->owner?->forgottenAt;
        if ($converted !== null && $converted > $from && $converted < $to) {
            $points[] = $converted;
        }
        // Une lecture des stocks peut précéder le traitement d'un message déjà échu.
        // Découper aux réouvertures évite de perdre la production acquise entre les deux.
        foreach ($planet->voraclysDamage ?? [] as $damage) {
            foreach ($damage['projects'] ?? [] as $deadline) {
                if ($deadline > $from->getTimestamp() && $deadline < $to->getTimestamp()) {
                    $points[] = new \DateTimeImmutable('@'.$deadline);
                }
            }
        }
        if ($sharing !== null && $planet->acquiredAt !== null) {
            $sharing['since'] = max($sharing['since'], $planet->acquiredAt);
        }
        $room = $sharing['room'] ?? [];
        $shared = array_fill_keys(array_keys($room), 0.0);
        if ($sharing !== null && $sharing['since'] > $from && $sharing['since'] < $to) {
            $points[] = $sharing['since'];
        }
        $points[] = $to;
        $periods ??= $planet->owner !== null ? $this->vacations->periods($planet->owner) : [];
        $windows ??= $this->timedBoosts->windows($planet->owner, $from, $to, TimedBoostEffects::PRODUCTION);
        foreach ($periods as $period) {
            foreach ([$period->startedAt, $period->effectiveEndAt()] as $boundary) {
                if ($boundary > $from && $boundary < $to) {
                    $points[] = $boundary;
                }
            }
        }
        // Le stock peut ne pas avoir été lu pendant les cinq heures. Rejouer
        // les coupures dans l’ordre sans appliquer le multiplicateur à tout l’intervalle.
        foreach ($windows as $window) {
            if ($window->operationType !== TimedBoostEffects::PRODUCTION) {
                continue;
            }
            foreach ([$window->usedAt, TimedBoostEffects::endsAt($window)] as $boundary) {
                if ($boundary > $from && $boundary < $to) {
                    $points[] = $boundary;
                }
            }
        }
        usort($points, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);
        $multiplier = fn (\DateTimeImmutable $at): float => $timeline->multiplier($at)
            * TimedBoostEffects::factorInWindows($windows, TimedBoostEffects::PRODUCTION, $at);
        foreach ($points as $point) {
            $seconds = max(0, $point->getTimestamp() - $cursor->getTimestamp());
            if ($seconds > 0 && !$this->vacations->activeAt($periods, $cursor)) {
                $eligible = $sharing !== null && $cursor >= $sharing['since'];
                $segment = $this->simulate($planet, $levels, $stocks, $seconds, $cursor, $economicInventory, $multiplier($cursor), hallRoom: $eligible ? $room : []);
                $stocks = $segment['stocks'];
                foreach ($segment['shared'] as $slug => $amount) {
                    $room[$slug] = max(0.0, $room[$slug] - $amount);
                    $shared[$slug] += $amount;
                }
            }
            $cursor = $point;
        }
        $result = $this->simulate($planet, $levels, $stocks, 0, $to, $economicInventory, $multiplier($to), hallRoom: $sharing !== null && $to >= $sharing['since'] ? $room : []);
        $result['shared'] = $shared;

        return $this->vacations->activeAt($periods, $to) ? $this->pause($result) : $result;
    }

    public function snapshot(Planet $planet,bool $includeEconomy=false,?\DateTimeImmutable $observedAt=null): array
    {
        $now = $observedAt ?? $this->clock->now();
        $levels = $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $planet]);

        return $this->snapshotForView($planet, $levels, $now, $includeEconomy)['resources'];
    }

    /**
     * Niveaux lus après synchronisation de la colonie. Les devis et le bandeau partagent le même instant.
     * @return array{resources: array, context: ?CatalogueProductionContext}
     */
    public function snapshotForView(Planet $planet, array $levels, \DateTimeImmutable $now, bool $includeEconomy, ?string $section = null): array
    {
        $rows = [];
        foreach ($this->repo->all(PlanetResource::class, ['planet' => $planet]) as $resource) {
            $rows[$resource->resourceType] = $resource;
        }
        $from = $this->stockAnchor($rows, $now);
        $sharing = $this->sharing?->forPlanet($planet);
        $inventory = $this->economicUnits->inventory($planet);
        $windows = $this->timedBoosts->windows($planet->owner, $from, $now);
        $timeline = $this->events->productionTimeline($planet->solarSystem->galaxy->universe);
        $resources = $this->snapshotFromRows($planet, $rows, $levels, $inventory, $windows, $timeline, $now, $includeEconomy, $sharing);
        $context = null;
        if (in_array($section, ['buildings', 'ships'], true)) {
            $context = new CatalogueProductionContext(
                $planet,
                $planet->owner !== null && $this->vacations->isActive($planet->owner, $now),
                $timeline->multiplier($now) * TimedBoostEffects::factorInWindows($windows, TimedBoostEffects::PRODUCTION, $now),
                $inventory,
                $section === 'buildings' ? $resources : null,
            );
        }

        return ['resources' => $resources, 'context' => $context];
    }

    /** @param list<Planet> $planets Colonies du registre autorisé. */
    public function empireSnapshots(PlayerUniverse $owner, array $planets): array
    {
        return $this->empireSnapshotData($owner, $planets)['resources'];
    }

    /** @param list<Planet> $planets
     *  @return array{resources:array, building_levels:array} Niveaux déjà lus pour préparer les stocks.
     */
    public function empireSnapshotData(PlayerUniverse $owner, array $planets): array
    {
        return $this->projectEmpire($owner, $planets, false);
    }

    /**
     * La fiche administrative affiche chaque stock comme si la colonie était consultée seule.
     * @param list<Planet> $planets
     * @return array<int, array>
     */
    public function individualSnapshots(PlayerUniverse $owner, array $planets): array
    {
        return $this->projectEmpire($owner, $planets, true)['resources'];
    }

    private function projectEmpire(PlayerUniverse $owner, array $planets, bool $independent): array
    {
        if ($planets === []) return ['resources' => [], 'building_levels' => []];
        foreach ($planets as $planet) {
            if ($owner->id === null || $planet->owner?->id !== $owner->id || $planet->solarSystem->galaxy->universe->id !== $owner->universe->id) {
                throw new \DomainException('Colonie inaccessible dans cet univers.');
            }
        }
        $now = $this->clock->now();
        [$levels, $rows] = $this->colonyRows($planets);
        $snapshots = $this->projectColonies($owner, $planets, $levels, $rows, $now,
            $this->events->productionTimeline($owner->universe), $independent);

        return ['resources' => $snapshots, 'building_levels' => $levels];
    }

    /**
     * L’Observatoire ignore les stocks incomplets ou futurs et ne matérialise aucune production.
     * @param list<Planet> $planets Page bornée de l’univers consulté.
     * @return array<int, array> Projections par planète observable.
     */
    public function observedSnapshots(Universe $universe, array $planets, \DateTimeImmutable $now): array
    {
        $eligible = array_filter($planets, static fn (Planet $planet): bool =>
            $planet->owner?->universe->id === $universe->id && $planet->solarSystem->galaxy->universe->id === $universe->id);
        if (!$eligible) {
            return [];
        }

        [$levels, $rows] = $this->colonyRows(array_values($eligible));
        $resources = $this->catalog->rules()['resources'];
        $groups = [];
        $snapshots = [];
        foreach ($eligible as $planet) {
            $stocks = $rows[$planet->id] ?? [];
            foreach ($resources as $slug => $label) {
                if (!isset($stocks[$slug]) || $stocks[$slug]->lastUpdatedAt > $now) {
                    continue 2;
                }
            }
            if ($universe->status === 'closed') {
                foreach ($resources as $slug => $label) {
                    $snapshots[$planet->id][$slug] = [
                        'stock' => $stocks[$slug]->currentStock,
                        'capacity' => $this->capacity($planet, $slug, $levels[$planet->id] ?? []),
                        'rate' => null,
                        'productivity' => null,
                    ];
                }
            } else {
                $groups[$planet->owner->id][] = $planet;
            }
        }
        if ($groups) {
            $timeline = $this->events->productionTimeline($universe);
            foreach ($groups as $colonies) {
                $snapshots += $this->projectColonies($colonies[0]->owner, $colonies, $levels, $rows, $now, $timeline, true);
            }
        }

        return $snapshots;
    }

    private function colonyRows(array $planets): array
    {
        $levels = [];
        $rows = [];
        foreach ($this->repo->all(PlanetBuilding::class, ['planet' => $planets]) as $building) {
            $levels[$building->planet->id][$building->slug][$building->tier] = $building->level;
        }
        foreach ($this->repo->all(PlanetResource::class, ['planet' => $planets]) as $resource) {
            $rows[$resource->planet->id][$resource->resourceType] = $resource;
        }

        return [$levels, $rows];
    }

    /** @param list<Planet> $planets Colonies validées d’un même propriétaire. */
    private function projectColonies(PlayerUniverse $owner, array $planets, array $levels, array $rows,
        \DateTimeImmutable $now, ProductionTimeline $timeline, bool $independent): array
    {
        // Le bonus le plus ancien peut encore intervenir sur une colonie dont le stock a été relevé plus tôt.
        $from = $now;
        foreach ($planets as $planet) {
            $from = min($from, $this->stockAnchor($rows[$planet->id] ?? [], $now));
        }
        $windows = $this->timedBoosts->windows($owner, $from, $now);
        $periods = $this->vacations->periods($owner);
        $inventories = $this->economicUnits->inventories($owner, $planets);
        $initialSharing = $this->sharing?->context($owner);
        $sharing = $initialSharing;
        $snapshots = [];
        foreach ($planets as $planet) {
            // Le registre répartit la place du Hall. Les vues administratives comparent les stocks individuels.
            if ($independent) {
                $sharing = $initialSharing;
            }
            $snapshots[$planet->id] = $this->snapshotFromRows($planet, $rows[$planet->id] ?? [], $levels[$planet->id] ?? [],
                $inventories[$planet->id], $windows, $timeline, $now, false, $sharing, $periods);
        }
        return $snapshots;
    }

    private function stockAnchor(array $rows, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return min($rows['electricity']->lastUpdatedAt ?? (array_values($rows)[0]->lastUpdatedAt ?? $now), $now);
    }

    private function snapshotFromRows(Planet $planet, array $rows, array $levels, array $economicInventory,
        array $windows, ProductionTimeline $timeline, \DateTimeImmutable $now, bool $includeEconomy, ?array &$sharing, ?array $periods = null): array
    {
        $from = $this->stockAnchor($rows, $now);
        $baseProtection = (float) ($this->catalog->rules()['combat_loot_protected_storage_ratio'] ?? 0.1);
        $protectedRatio = max(0.0, min(1.0, $baseProtection * TimedBoostEffects::factorInWindows($windows, TimedBoostEffects::LOOT_SHIELD, $now)));
        $multiplier = $timeline->multiplier($now)
            * TimedBoostEffects::factorInWindows($windows, TimedBoostEffects::PRODUCTION, $now);
        $input = $this->operatingInput($planet, $levels, $now, $multiplier, $economicInventory);
        $producedResources=array_column($input['factories'],'resource');
        $result=[];
        foreach($this->catalog->rules()['resources'] as $slug=>$label){
            $capacity=$this->capacity($planet,$slug,$levels);
            $result[$slug]=['label'=>$label,'stock'=>0.0,'rate'=>0.0,'capacity'=>$capacity,'protectedCapacity'=>$capacity*$protectedRatio,'productivity'=>null,'estimateSeconds'=>null];
            if($includeEconomy) $result[$slug]+= ['gross'=>0.0,'consumption'=>0.0,'uncredited'=>0.0,'sources'=>[],'consumptionSources'=>[],'potentialGross'=>0.0,'potentialSources'=>[],'productionInputs'=>[],'consumptionPotential'=>0.0,'consumerSources'=>[]];
        }
        if($rows===[])return $result;
        $stocks = [];
        foreach ($rows as $slug => $resource) {
            $stocks[$slug] = $resource->currentStock;
        }
        $simulation = $this->simulateRange($planet, $levels, $stocks, $from, $now, $economicInventory, $windows, $timeline, $periods, $sharing);
        foreach ($simulation['shared'] as $slug => $amount) {
            $sharing['room'][$slug] = max(0.0, $sharing['room'][$slug] - $amount);
        }
        foreach($this->catalog->rules()['resources'] as $slug=>$label){
            $result[$slug]['stock']=max(0.0,(float)($simulation['stocks'][$slug]??0));
            $rate = (float) ($simulation['rates'][$slug] ?? 0.0);
            // Le solde affiché et son estimation partagent le même seuil de stabilité.
            if (abs($rate) > 1e-9) {
                $result[$slug]['rate'] = $rate;
                $stock = $result[$slug]['stock'];
                $remaining = $rate > 0 ? max(0.0, $result[$slug]['capacity'] - $stock) : $stock;
                $result[$slug]['estimateSeconds'] = (int) ceil($remaining / abs($rate));
            }
            if($includeEconomy) {
                foreach(['gross'=>'production','consumption'=>'consumption','uncredited'=>'uncredited'] as $field=>$key) $result[$slug][$field]=(float)($simulation[$key][$slug]??0.0);
                $result[$slug]['sources']=$simulation['sources'][$slug]??[];
                $result[$slug]['consumptionSources']=$simulation['consumption_sources'][$slug]??[];
                $civil=$input['civil_sources'][$slug]??[];
                $potentialSources=['base'=>(float)($input['base'][$slug]??0.0)-array_sum($civil)]+$civil;$productionInputs=[];
                foreach($input['factories'] as $factory) if($factory['resource']===$slug) {
                    $potentialSources[$factory['slug']]=($potentialSources[$factory['slug']]??0.0)+(float)$factory['rate'];
                    foreach(['electricity','hydrogen'] as $fuel) if($factory[$fuel]>0) {
                        $productionInputs[$fuel]??=['label'=>$this->catalog->rules()['resources'][$fuel],'gross'=>0.0,'actual'=>0.0];
                        $productionInputs[$fuel]['gross']+=(float)$factory[$fuel];
                        $productionInputs[$fuel]['actual']+=(float)($simulation['consumption_sources'][$fuel][$factory['slug']]??0.0);
                    }
                }
                $result[$slug]['potentialGross']=array_sum($potentialSources);
                $result[$slug]['potentialSources']=$potentialSources;
                $result[$slug]['productionInputs']=$productionInputs;
                $consumerSources=[];
                if(in_array($slug,['electricity','hydrogen'],true)) foreach($input['factories'] as $factory) if($factory[$slug]>0) {
                    $consumerSources[$factory['slug']]=['gross'=>(float)$factory[$slug],'actual'=>(float)($simulation['consumption_sources'][$slug][$factory['slug']]??0.0)];
                }
                $share = $simulation['consumption_sources'][$slug]['guild_hall'] ?? 0;
                if ($share > 0) $consumerSources['guild_hall'] = ['gross' => $share, 'actual' => $share];
                $result[$slug]['consumerSources']=$consumerSources;
                $result[$slug]['consumptionPotential']=array_sum(array_column($consumerSources,'gross'));
            }
            if($slug!=='electricity'&&in_array($slug,$producedResources,true)){
                $efficiency=(float)$simulation[$slug==='antimatter'?'antimatter_efficiency':'efficiency'];
                $result[$slug]['productivity']=max(0.0,min(100.0,$efficiency*100));
            }
        }
        return $result;
    }

    public function materialize(Planet $planet,?\DateTimeImmutable $at=null,bool $lockStocks=false):array
    {
        $locked = $this->manager->isInTransaction();
        $sharing = $this->sharing?->forPlanet($planet, lock: $locked);
        if ($sharing !== null && !$locked) {
            return $this->manager->transaction(fn () => $this->materialize($planet, $at, true));
        }
        $at ??= $this->clock->now();
        $levels = $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $planet]);
        $resources = match (true) {
            $lockStocks => $this->repo->lockedPlanetResources($planet),
            $sharing !== null => $this->repo->workingProductionStocks($planet),
            default => $this->repo->all(PlanetResource::class, ['planet' => $planet]),
        };
        $rows = [];
        $stocks = [];
        foreach ($resources as $resource) {
            $rows[$resource->resourceType] = $resource;
            $stocks[$resource->resourceType] = $resource->currentStock;
        }
        if ($rows === []) return [];
        $anchor = $rows['electricity']->lastUpdatedAt ?? reset($rows)->lastUpdatedAt;
        $effective = max($at, $anchor);
        $simulation = $this->simulateRange($planet, $levels, $stocks, $anchor, $effective, sharing: $sharing);
        foreach ($rows as $slug => $resource) {
            $resource->currentStock = max(0.0, $simulation['stocks'][$slug] ?? $resource->currentStock);
            $resource->lastUpdatedAt = $effective;
        }
        if ($sharing !== null && array_sum($simulation['shared']) > 0) {
            $this->sharing->creditLocked($sharing['id'], $simulation['shared']);
            // Le crédit du Hall a aussi écrit les stocks. Relire leur valeur et leur date
            // à la précision de la base avant toute nouvelle modification locale.
            $this->repo->workingProductionStocks($planet);
        }
        return $rows;
    }

    public function consume(Planet $planet,array $costs,bool $lockStocks=false): void
    {
        $rows=$this->materialize($planet,lockStocks:$lockStocks);
        foreach ($costs as $slug=>$amount) {
            if (!isset($rows[$slug]) || !is_finite((float)$amount) || $amount<0) throw new \DomainException('Coût invalide.');
            if ($rows[$slug]->currentStock+0.000001<$amount) throw new \DomainException('Ressources insuffisantes : '.$this->catalog->rules()['resources'][$slug].'.');
        }
        foreach ($costs as $slug=>$amount) $rows[$slug]->currentStock-=$amount;
    }
    /** @return array<string, float> Montants effectivement crédités, plafonnés à la capacité. */
    public function refund(Planet $planet,array $paid,float $ratio): array
    {
        $rows=$this->materialize($planet);$levels=$this->repo->levelsByTier(PlanetBuilding::class,['planet'=>$planet]);
        $credited = [];
        foreach($paid as $slug=>$amount) {
            if(!isset($rows[$slug]) || $amount<0 || !is_finite((float)$amount)) throw new \DomainException('Coût payé invalide.');
            $credited[$slug]=min(max(0.0,$this->capacity($planet,$slug,$levels)-$rows[$slug]->currentStock),$amount*$ratio);
            $rows[$slug]->currentStock+=$credited[$slug];
        }
        return $credited;
    }
    /**
     * Dépose les ressources dans la capacité existante. Pour un dépôt indivisible, overflow
     * indique la place manquante et aucune ressource du lot n’est créditée si elle est insuffisante.
     */
    public function deposit(Planet $planet, array $cargo, bool $allOrNothing = false, ?array $acceptedOverflow = null): array
    {
        return $this->depositWith($planet, $cargo, $allOrNothing, $acceptedOverflow);
    }

    /**
     * Remet un lot indivisible avec un autre effet dans la transaction ouverte
     * par l'appelant. Le complément n'est appelé qu'après contrôle des stocks ;
     * s'il refuse le lot, il ne doit lui-même avoir modifié aucun inventaire.
     */
    public function depositTogether(Planet $planet, array $cargo, \Closure $complete): bool
    {
        return $this->depositWith($planet, $cargo, true, null, $complete) !== null;
    }

    /** Retire uniquement des unités entières de la boîte, même lorsque la production laisse une place fractionnaire. */
    public function depositBoxQuantities(Planet $planet, array $requested): array
    {
        return $this->depositWith($planet, $requested, false, null, wholeUnits: true)['delivered'];
    }

    private function depositWith(Planet $planet, array $cargo, bool $allOrNothing, ?array $acceptedOverflow, ?\Closure $complete = null, bool $wholeUnits = false): ?array
    {
        // Le retrait indivisible est transactionnel et doit s’appuyer sur les stocks courants.
        $rows = $this->materialize($planet, lockStocks: $wholeUnits || $allOrNothing || $acceptedOverflow !== null);
        $levels = $this->repo->levelsByTier(PlanetBuilding::class, ['planet' => $planet]);
        $delivered = [];
        $overflow = [];
        foreach ($cargo as $slug => $amount) {
            if (!isset($rows[$slug]) || !is_finite((float) $amount) || $amount < 0) {
                throw new \DomainException('Fret de retour invalide.');
            }
            $room = max(0.0, $this->capacity($planet, $slug, $levels) - $rows[$slug]->currentStock);
            $delivered[$slug] = min((float) $amount, $wholeUnits ? floor($room) : $room);
            $overflow[$slug] = max(0.0, (float) $amount - $delivered[$slug]);
        }
        if ($allOrNothing || $acceptedOverflow !== null) {
            foreach ($overflow as $slug => $amount) {
                $limit = $allOrNothing ? 0.0 : ($acceptedOverflow[$slug] ?? 0.0);
                if ($amount > $limit) {
                    return $complete === null ? ['delivered' => array_fill_keys(array_keys($delivered), 0.0), 'overflow' => $overflow] : null;
                }
            }
        }
        if ($complete !== null && !$complete()) {
            return null;
        }
        foreach ($delivered as $slug => $amount) {
            $rows[$slug]->currentStock += $amount;
        }

        return ['delivered' => $delivered, 'overflow' => $overflow];
    }

    /**
     * Le cadeau de l’Avent déroge à la capacité, pas à la production ni aux
     * dépôts habituels. Le reçu de la boîte et ce versement partagent la transaction.
     *
     * @param array<string,int> $contents
     */
    public function creditAdventBox(Planet $planet, array $contents, \DateTimeImmutable $at): void
    {
        $rows = $this->materialize($planet, $at, lockStocks: true);
        foreach ($contents as $resource => $amount) {
            if (!isset($rows[$resource]) || !is_int($amount) || $amount < 0 || !is_finite($rows[$resource]->currentStock + $amount)) {
                throw new \DomainException('Contenu de la boîte de l’Avent invalide.');
            }
            $rows[$resource]->currentStock += $amount;
        }
    }

    public function refreshProduction(Planet $planet): void
    {
        $levels=$this->repo->levelsByTier(PlanetBuilding::class,['planet'=>$planet]);
        $context=$this->catalogueContext($planet);
        foreach ($this->repo->all(PlanetResource::class,['planet'=>$planet]) as $r) $r->productionRate=$this->rate($planet,$r->resourceType,0,$levels,$context);
    }
}
