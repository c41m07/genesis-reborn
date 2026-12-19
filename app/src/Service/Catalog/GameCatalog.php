<?php
namespace App\Service\Catalog;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;
use App\Entity\Universe;
use App\Service\Requirement\RequirementChecker;
final class GameCatalog
{
    private array $data=[];
    public const TIERS=['basic','intermediate','superior'];
    // Les anciens catalogues et instantanés de file partageaient ces poids.
    public const LEGACY_RESEARCH_WEIGHTS = ['basic' => 1, 'intermediate' => 1.25, 'superior' => 1.5625];

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/game')] string $dir,
        #[Autowire('%env(bool:INTERGALACTIC_DEPARTURES_ENABLED)%')] private readonly bool $intergalacticNavigationEnabled = false,
    )
    {
        foreach (['buildings','technologies','ships','defenses','universes'] as $group) {
            foreach (glob($dir.'/'.$group.'/*.yaml') as $file) {
                $d=Yaml::parseFile($file);
                if (!isset($d['slug']) || isset($this->data[$group][$d['slug']])) throw new \LogicException('Slug absent ou dupliqué : '.$file);
                $this->data[$group][$d['slug']]=$d;
            }
            if ($group === 'defenses') {
                uasort($this->data[$group], static fn (array $a, array $b): int => ($a['display_order'] ?? PHP_INT_MAX) <=> ($b['display_order'] ?? PHP_INT_MAX));
            }
        }
        $this->data['progression_tiers']=Yaml::parseFile($dir.'/progression_tiers.yaml');
        $this->data['planet_conquest']=Yaml::parseFile($dir.'/planet_conquest.yaml');
        $this->data['espionage']=Yaml::parseFile($dir.'/espionage.yaml');
        $this->data['boosts']=Yaml::parseFile($dir.'/boosts.yaml');
        $this->data['rules']=Yaml::parseFile($dir.'/rules.yaml');
        $this->data['combat_modifiers']=Yaml::parseFile($dir.'/combat_modifiers.yaml');
        $this->data['combat_modifiers']['relations']=$this->data['combat_modifiers']['modifiers'];
        $this->data['combat_modifiers']['modifiers']=$this->expandCounterGroups($this->data['combat_modifiers']['relations'],$this->data['combat_modifiers']['target_groups']??[]);
    }
    public function all(string $group): array { return $this->data[$group] ?? []; }
    /** Les niveaux de conquête peuvent dépasser le dernier modèle de départ du catalogue. */
    public function npcPreset(int $level): array
    {
        $presets = $this->all('planet_conquest')['levels'];
        return $presets[min($level, max(array_keys($presets)))] ?? throw new \DomainException('Préréglage de planète PNJ absent du catalogue.');
    }

    /** Libellé de repli des anciens rapports dont l’instantané ne portait pas de nom. */
    public function displayLabel(string $key, ?string $recorded = null): string
    {
        if ($recorded !== null && $recorded !== '' && $recorded !== $key && $recorded !== explode(':', $key, 2)[0]) {
            return $recorded;
        }

        return $this->knownLabel($key) ?? 'Élément du catalogue archivé';
    }

    public function knownLabel(string $key): ?string
    {
        [$slug, $tier] = array_pad(explode(':', $key, 2), 2, null);
        foreach (['ships', 'defenses', 'buildings', 'technologies'] as $group) {
            $definition = $this->data[$group][$slug] ?? null;
            if ($definition !== null) {
                return $definition['tier_labels'][$tier] ?? $definition['label'];
            }
        }

        return $this->rules()['resources'][$slug] ?? $this->tiers()[$slug]['label'] ?? null;
    }

    /** Nom de famille stable, commun aux trois rangs et aux relations de contre. */
    public function combatLabel(string $slug):string
    {
        return $this->data['combat_modifiers']['target_groups'][$slug]['label']??$this->data['combat_modifiers']['labels'][$slug]??$this->displayLabel($slug);
    }
    /** Développe les classes de cible pour le moteur et ses instantanés de combat. */
    private function expandCounterGroups(array $relations,array $groups):array
    {
        $expanded=$relations;
        foreach($groups as $group=>$definition){
            foreach($definition['members'] as $member){
                if(!isset($this->data['ships'][$member]))throw new \LogicException('Membre de classe de contre inconnu : '.$member);
            }
            foreach($relations as $attacker=>$targets){
                if(!array_key_exists($group,$targets))continue;
                unset($expanded[$attacker][$group]);
                foreach($definition['members'] as $member)$expanded[$attacker][$member]=$targets[$member]??$targets[$group];
            }
        }
        return $expanded;
    }
    public function tiers(): array { return $this->data['progression_tiers']['tiers']; }
    public static function tierFactor(string $tier): float
    {
        return match($tier){'basic'=>1.0,'intermediate'=>1.25,'superior'=>1.5625,default=>throw new \DomainException('Rang de progression invalide.')};
    }
    /** Production et consommations industrielles, distinctes des coûts et des effets utilitaires. */
    public function productionTierFactor(string $tier):float
    {
        $fallback=self::tierFactor($tier);
        $factor=(float)($this->data['rules']['building_production_tier_factors'][$tier]??$fallback);
        if(!is_finite($factor)||$factor<=0)throw new \DomainException('Facteur de production invalide.');
        return $factor;
    }
    /** Le bonus composé porte uniquement sur les niveaux du rang considéré. */
    public static function compoundedLevels(int $level, string $tier, array $growth): float
    {
        return $level * ($growth[$tier] ?? 1.0) ** $level;
    }

    public function operationTimeReductionCap(string $group): float
    {
        $buildingCap = (float) ($this->data['rules']['time_reduction_max_percent'] ?? 70);

        return match ($group) {
            'buildings' => $buildingCap,
            // Les références historiques sans clé dédiée utilisaient le plafond commun.
            'technologies', 'ships' => (float) ($this->data['rules']['infrastructure_time_reduction_max_percent'] ?? $buildingCap),
            default => 0.0,
        };
    }

    public static function infrastructureBonus(array|int $levels, float $cap, int $maxLevel, array $growth): float
    {
        if (is_int($levels)) {
            $levels = ['basic' => $levels];
        }
        $maximum = 0.0;
        $contribution = 0.0;
        foreach (self::TIERS as $tier) {
            $weight = self::tierFactor($tier);
            $level = min($maxLevel, max(0, (int) ($levels[$tier] ?? 0)));
            $contribution += $weight * self::compoundedLevels($level, $tier, $growth);
            $maximum += $weight * self::compoundedLevels($maxLevel, $tier, $growth);
        }

        return $cap * (log1p(2 * $contribution / $maximum) / log1p(2));
    }

    public static function isEconomicBuilding(array $definition): bool
    {
        return isset($definition['production_resource']) || isset($definition['storage_resource'])
            || in_array($definition['slug'] ?? '', ['lab', 'shipyard', 'fortress'], true);
    }

    public static function colonyLimit(array|int $levels,array $effect,int $universeLimit):int
    {
        if(is_int($levels)||is_numeric($levels))$levels=['basic'=>(int)$levels];
        $base=(int)($effect['base_planets']??1);$perLevel=(float)($effect['value_per_level']??1);$total=$base;
        foreach(self::TIERS as $tier){$cap=(int)($effect['tier_max_levels'][$tier]??0);$total+=min(max(0,(int)($levels[$tier]??0)),$cap)*$perLevel;}
        return max(1,min((int)($effect['max_planets']??$universeLimit),$universeLimit,(int)$total));
    }
    /** @return array<string, int|float> Poids du catalogue courant ou de l’étude rejouée. */
    public function researchBonusWeights(): array
    {
        return $this->data['rules']['research_bonus_weights'] ?? self::LEGACY_RESEARCH_WEIGHTS;
    }

    public function researchBonus(array|int $levels, float $cap, int $maxLevel): float
    {
        return self::diminishingBonus($levels, $cap, $maxLevel, $this->researchBonusWeights());
    }

    public function researchBalanceProfile(array $definition): ?array
    {
        $rules = $this->rules();
        // Les études historiques retirent la règle d’entrée pour relire les anciens barèmes.
        if (!isset($rules['rank_entry_material_percent'], $rules['research_rank_entry_material_percent'])) {
            return null;
        }
        foreach ($rules['research_balance_profiles'] ?? [] as $profile) {
            if (in_array($definition['slug'] ?? null, $profile['families'], true)) {
                return $profile;
            }
        }

        return null;
    }

    public function researchLinearWeights(array $definition): ?array
    {
        return $this->researchBalanceProfile($definition) === null ? null : ($this->rules()['research_linear_bonus_weights'] ?? null);
    }

    public function technologyBonus(array $definition, array|int $levels, float $cap): float
    {
        $max = max(1, (int) ($definition['max_level'] ?? 25));
        $weights = $this->researchLinearWeights($definition);
        if ($weights === null) {
            return $this->researchBonus($levels, (float) ($definition['effect']['legacy_max_bonus'] ?? $cap), $max);
        }
        $weights = $definition['effect']['rank_bonus_weights'] ?? $weights;

        return self::linearResearchBonus($levels, $cap, $max, $weights);
    }

    public static function linearResearchBonus(array|int $levels, float $cap, int $maxLevel, array $weights): float
    {
        if (is_int($levels)) {
            $levels = ['basic' => $levels];
        }
        $total = array_sum($weights);
        if ($total <= 0 || $maxLevel < 1) {
            return 0.0;
        }
        $sum = 0.0;
        foreach (self::TIERS as $rank) {
            $sum += min($maxLevel, max(0, (int) ($levels[$rank] ?? 0))) * ($weights[$rank] ?? 0);
        }

        return max(0.0, $cap) * min(1.0, $sum / ($total * $maxLevel));
    }

    public function travelFuelResearchReduction(array $definition, array|int $levels): float
    {
        if ($this->researchBalanceProfile($definition) === null) {
            return 0.0;
        }
        $effect = $definition['effect'] ?? [];
        $cap = (float) ($effect['travel_fuel_reduction_max'] ?? 0);
        $weights = $effect['travel_fuel_reduction_weights'] ?? [];

        return self::linearResearchBonus($levels, min(0.5, $cap), max(1, (int) ($definition['max_level'] ?? 25)), $weights);
    }

    /** Les commandes en cours peuvent fournir les poids enregistrés lors de leur achat. */
    public static function diminishingProgress(array|int $levels, int $maxLevel = 25, array $weights = self::LEGACY_RESEARCH_WEIGHTS): float
    {
        if (is_int($levels)) {
            $levels = ['basic' => $levels];
        }

        $maxLevel = max(1, $maxLevel);
        $investment = 0.0;
        foreach ($weights as $tier => $weight) {
            $level = min($maxLevel, max(0, (int) ($levels[$tier] ?? 0)));
            $investment += $weight * $level / $maxLevel;
        }

        $share = $investment / array_sum($weights);

        return log(1 + 2 * $share) / log(3);
    }

    public static function diminishingBonus(array|int $levels, float $cap, int $maxLevel = 25, array $weights = self::LEGACY_RESEARCH_WEIGHTS): float
    {
        return max(0.0, $cap) * self::diminishingProgress($levels, $maxLevel, $weights);
    }

    /** Multiplicateur de progression par niveau selon les paliers du catalogue. */
    public static function growthMultiplier(int $level,array $segments):float
    {
        if($level<1)throw new \InvalidArgumentException('Niveau de progression invalide.');
        $factor=1.0;
        for($targetLevel=2;$targetLevel<=$level;$targetLevel++){
            foreach($segments as $segment){
                if(!isset($segment['max_level'])||$targetLevel<=(int)$segment['max_level']){$factor*=(float)$segment['multiplier'];break;}
            }
        }
        return $factor;
    }
    public function forUniverse(Universe $universe): array
    {
        $config = $this->data['universes'][$universe->slug] ?? [
            'slug' => $universe->slug,'name' => $universe->name,
            'features' => ['guilds_enabled' => true, 'planet_conquest' => false],
            'multipliers' => ['building_time' => 1, 'research_time' => 1, 'ship_build_time' => 1, 'resource_production' => 1, 'travel_time' => 1],
            'limits' => ['max_planets' => 31, 'max_fleet_size' => 1000000],
        ];
        foreach (['features', 'multipliers', 'limits'] as $section) $config[$section] = array_replace($config[$section] ?? [], $universe->gameSettings[$section] ?? []);
        $config['features'][Universe::PIRATE_CAMPAIGN_FEATURE] = $universe->pirateCampaignEnabled();
        $config['features'][Universe::NAVIGATION] = $universe->featureEnabled(Universe::NAVIGATION, $this->intergalacticNavigationEnabled);
        $config['catalog']=[];
        foreach(['buildings','technologies','ships','defenses'] as $group){
            $config['catalog'][$group]=$this->data[$group];
            foreach($universe->gameSettings['catalog_overrides'][$group]??[] as $slug=>$override){
                if(isset($config['catalog'][$group][$slug])&&is_array($override))$config['catalog'][$group][$slug]=array_replace_recursive($config['catalog'][$group][$slug],$override);
            }
        }
        // Un catalogue historique peut ne pas contenir cette recherche.
        if (isset($config['catalog']['technologies'][Universe::NAVIGATION])) {
            // Une ancienne surcharge du niveau unique ne doit ni bloquer le N2 ni ouvrir un N6.
            $config['catalog']['technologies'][Universe::NAVIGATION]['max_level'] = $this->get('technologies', Universe::NAVIGATION)['max_level'];
            $config['catalog']['technologies'][Universe::NAVIGATION]['available_in_universe'] = $config['features'][Universe::NAVIGATION];
        }
        return $config;
    }
    public function getForUniverse(Universe $universe,string $group,string $slug):array
    {
        if(!in_array($group,['buildings','technologies','ships','defenses'],true))return $this->get($group,$slug);
        return $this->forUniverse($universe)['catalog'][$group][$slug]??throw new \DomainException('Élément de catalogue inconnu.');
    }
    public function getTierForUniverse(Universe $universe,string $group,string $slug,string $tier):array
    {
        return $this->withTier($this->getForUniverse($universe,$group,$slug),$tier);
    }
    /** @return list<string> Les anciens éléments gardent leurs trois rangs. */
    public static function availableTiers(array $definition): array
    {
        return array_values(array_intersect(self::TIERS, $definition['available_tiers'] ?? self::TIERS));
    }

    /** Le paramètre d'ouverture ne supprime pas les définitions historiques ni leurs coûts. */
    public function isAvailable(array $definition): bool
    {
        return match ($definition['activation'] ?? null) {
            null => true,
            Universe::NAVIGATION => $definition['available_in_universe'] ?? $this->intergalacticNavigationEnabled,
            default => false,
        };
    }

    public function withTier(array $definition,string $tier):array
    {
        if (!in_array($tier, self::TIERS, true)) {
            throw new \DomainException('Rang de progression invalide.');
        }
        if (!in_array($tier, self::availableTiers($definition), true)) {
            throw new \DomainException('Rang de progression indisponible pour cet élément.');
        }
        $factor=self::tierFactor($tier);
        $definition['_tier']=$tier;
        $definition['_tier_factor']=$factor;
        $definition['_tier_label'] = $this->tiers()[$tier]['label'];
        $tierMaxLevels = $definition['tier_max_levels'] ?? [];
        if (array_key_exists($tier, $tierMaxLevels)) {
            // Le guide distingue les rangs sans plafond par l’absence de la clé.
            if ($tierMaxLevels[$tier] === null) {
                unset($definition['max_level']);
            } else {
                $definition['max_level'] = $tierMaxLevels[$tier];
            }
        }
        $definition['label']=$definition['tier_labels'][$tier]??$definition['label'];
        $definition['description']=$definition['tier_descriptions'][$tier]??$definition['description']??'';
        if(array_key_exists('base_attack',$definition)){
            $definition['tier']=$tier;
            $combatFactor=isset($definition['combat_tier_growth'])?(float)$definition['combat_tier_growth']**array_search($tier,self::TIERS,true):$factor;
            foreach(['hp','shield','base_attack','secondary_attack','speed_system','speed_galaxy','fuel_capacity','cargo_capacity'] as $stat){
                $statFactor=in_array($stat,['hp','shield','base_attack','secondary_attack'],true)?$combatFactor:$factor;
                if(isset($definition[$stat])&&is_numeric($definition[$stat])&&(float)$definition[$stat]>0)$definition[$stat]=(int)ceil((float)$definition[$stat]*$statFactor);
            }
        }
        return $definition;
    }
    public function get(string $group,string $slug): array { return $this->data[$group][$slug] ?? throw new \DomainException('Élément de catalogue inconnu.'); }
    public function rules(): array { return $this->data['rules']; }
    public const MATERIAL_WEIGHTS = ['metal' => 2, 'nano' => 4, 'antimatter' => 8, 'hydrogen' => 1];

    private static function materialValue(array $materials): float
    {
        $value = 0.0;
        foreach (self::MATERIAL_WEIGHTS as $resource => $weight) {
            $value += ($materials[$resource] ?? 0) * $weight;
        }
        return $value;
    }

    private function entryFactor(array $definition, string $tier, string $operationGroup, ?array $definitions, array $ancestors, array $base, float $factor, bool $rebalanceResearch): float
    {
        // Une référence utilise son devis entier, sans taxe électrique ni remise personnelle.
        $key = $operationGroup.'/'.$definition['slug'].'/'.$tier;
        if (isset($ancestors[$key])) {
            throw new \DomainException('Cycle de calcul du prix de rang : '.$this->displayLabel($definition['slug'].':'.$tier, $definition['tier_labels'][$tier] ?? $definition['label'] ?? null));
        }
        $ancestors[$key] = true;
        $reference = null;
        $requirements = RequirementChecker::unlockRequirements($definition, $tier);
        $newResearchEntry = $operationGroup === 'technologies' && $rebalanceResearch;
        $previousTier = match ($tier) {
            'intermediate' => 'basic',
            'superior' => 'intermediate',
            default => null,
        };
        foreach (['buildings', 'technologies'] as $group) {
            foreach ($requirements[$group] ?? [] as $required) {
                $slug = $required['slug'];
                if ($operationGroup === 'technologies' && ($group !== 'technologies' || $slug !== $definition['slug'])) {
                    continue;
                }
                if ($newResearchEntry && ($required['tier'] ?? 'basic') !== $previousTier) {
                    continue;
                }
                $source = $definitions[$group][$slug] ?? $this->get($group, $slug);
                $rank = $this->withTier($source, $required['tier'] ?? 'basic');
                $quote = $this->materialQuote($rank, $required['level'], 1, $group, $definitions, $ancestors, allowResearchBalance: $newResearchEntry);
                $reference = max($reference ?? 0, self::materialValue($quote));
            }
        }
        if ($reference !== null) {
            $profileValue = self::materialValue($base);
            if ($profileValue <= 0) {
                throw new \DomainException('Profil de matériaux vide pour '.$this->displayLabel($definition['slug'].':'.$tier, $definition['tier_labels'][$tier] ?? $definition['label'] ?? null));
            }
            $percent = $this->rules()[$newResearchEntry ? 'research_rank_entry_material_percent' : 'rank_entry_material_percent'];

            return ($reference * $percent) / ($profileValue * 100);
        }
        return $factor;
    }

    /** @return array{slug:string,tier?:string,level:int}|null */
    public function researchMaterialPrerequisite(array $definition): ?array
    {
        $slug = $definition['material_cost_from_prerequisite'] ?? null;
        if ($slug === null) {
            return null;
        }
        $requirements = RequirementChecker::unlockRequirements($definition, $definition['_tier'] ?? 'basic');
        $sources = array_values(array_filter($requirements['technologies'] ?? [], static fn (array $requirement): bool => $requirement['slug'] === $slug));
        if (count($sources) !== 1) {
            throw new \DomainException('Le prix de cette recherche doit référencer un seul niveau de prérequis.');
        }

        return $sources[0];
    }

    public function costs(array $definition, int $level = 1, int $quantity = 1, ?string $operationGroup = null, ?array $definitions = null): array
    {
        return $this->materialQuote($definition, $level, $quantity, $operationGroup, $definitions, []);
    }

    /** Prix unitaires avant arrondi, pour reproduire le devis catalogue de toute quantité sélectionnée. */
    public function fleetScoreMaterials(array $definition, string $tier): array
    {
        if (!in_array($tier, self::availableTiers($definition), true)) {
            return [];
        }
        return $this->materialQuote($this->withTier($definition, $tier), 1, 1, 'ships', null, [], roundMaterials: false);
    }

    private function materialQuote(array $definition, int $level, int $quantity, ?string $operationGroup, ?array $definitions, array $ancestors, bool $roundMaterials = true, bool $allowResearchBalance = true): array
    {
        if($level<1||$quantity<1)throw new \InvalidArgumentException('Niveau ou quantité de coût invalide.');
        $tier=(string)($definition['_tier']??'basic');
        if (($operationGroup === 'technologies' || $operationGroup === null)
            && ($prerequisite = $this->researchMaterialPrerequisite($definition)) !== null) {
            $key = 'technologies/'.$definition['slug'].'/'.$tier;
            if (isset($ancestors[$key])) {
                throw new \DomainException('Cycle de calcul du prix du prérequis de recherche.');
            }
            $ancestors[$key] = true;
            $slug = $prerequisite['slug'];
            $source = $definitions['technologies'][$slug] ?? $this->get('technologies', $slug);
            $rank = $this->withTier($source, $prerequisite['tier'] ?? 'basic');

            $reference = $this->materialQuote($rank, $prerequisite['level'], $quantity, 'technologies', $definitions, $ancestors, $roundMaterials, $allowResearchBalance);
            $recipe = $definition['costs_base'] ?? [];
            $recipeValue = self::materialValue($recipe);
            $budget = self::materialValue($reference);
            // Seul le premier niveau reprend exactement le prix du prérequis.
            $profile = $allowResearchBalance ? $this->researchBalanceProfile($definition) : null;
            if ($level > 1 && $profile !== null) {
                $budget = ceil($budget * self::growthMultiplier($level, $profile['cost']));
            }
            if ($recipeValue <= 0 || !is_finite($recipeValue) || ($recipe['hydrogen'] ?? 0) <= 0 || !is_finite($budget) || $budget >= PHP_INT_MAX) {
                throw new \DomainException('Une recette de recherche liée doit définir un budget et une part d’hydrogène valides.');
            }
            $result = [];
            foreach (self::MATERIAL_WEIGHTS as $resource => $weight) {
                $scaled = $budget * (($recipe[$resource] ?? 0) / $recipeValue);
                if (!is_finite($scaled) || $scaled < 0) {
                    throw new \DomainException('Recette de matériaux invalide.');
                }
                $result[$resource] = $roundMaterials ? (int) floor($scaled) : $scaled;
            }
            if ($roundMaterials) {
                // L’hydrogène (poids 1) absorbe les arrondis en conservant exactement le budget.
                $result['hydrogen'] += (int) ($budget - self::materialValue($result));
            }

            return $result;
        }
        $researchProfile = $operationGroup === 'technologies' && $allowResearchBalance ? $this->researchBalanceProfile($definition) : null;
        $profiles=$definition['cost_profiles']??null;
        if (!$allowResearchBalance && isset($definition['legacy_cost_profiles'][$tier])) {
            $profiles[$tier] = $definition['legacy_cost_profiles'][$tier];
        }
        $base=is_array($profiles)?($profiles[$tier]??[]):($definition['costs_base']??$definition['costs']??[]);
        $factor=is_array($profiles)?1.0:self::tierFactor($tier);
        $curveKey=match($operationGroup){'buildings'=>'building_cost','technologies'=>'research_cost',default=>null};
        $curves = $this->rules()['progression_curves'];
        $economic = $operationGroup === 'buildings' && self::isEconomicBuilding($definition);
        if ($economic && isset($curves['economic_building_cost'])) {
            $curveKey = 'economic_building_cost';
        } elseif ($economic && isset($definition['production_resource'], $curves['production_building_cost'])) {
            $curveKey = 'production_building_cost';
        }
        $segments = $researchProfile !== null
            ? ($tier === 'superior' ? ($researchProfile['superior_cost'] ?? $researchProfile['cost']) : $researchProfile['cost'])
            : ($curves[$curveKey] ?? []);
        $rankPricing = ($economic || $operationGroup === 'technologies') && isset($this->rules()['rank_entry_material_percent']);
        if ($tier !== 'basic' && $rankPricing) {
            $factor = $this->entryFactor($definition, $tier, $operationGroup, $definitions, $ancestors, $base, $factor, $researchProfile !== null);
        }
        $levelFactor=$segments!==[]?self::growthMultiplier($level,$segments):max(0.01,(float)($definition['costs_scaling']??1))**($level-1);
        $result=['metal'=>0,'nano'=>0,'antimatter'=>0,'hydrogen'=>0];
        foreach($base as $resource=>$amount){
            $resource=match($resource){'carbon'=>'nano','energy'=>'electricity',default=>$resource};
            if($resource==='electricity')continue;
            if(!array_key_exists($resource,$result)||!is_numeric($amount)||$amount<=0)continue;
            $scaled=(float)$amount*$factor*$levelFactor*$quantity;
            if (!is_finite($scaled) || $scaled >= PHP_INT_MAX) {
                throw new \DomainException('Le prix dépasse la capacité numérique du devis.');
            }
            // Neutraliser le bruit binaire à proximité immédiate d’un entier du nouveau tarif.
            if ($rankPricing && abs(round($scaled) - $scaled) <= min(1e-9, 4 * PHP_FLOAT_EPSILON * $scaled)) {
                $scaled = round($scaled);
            }
            $result[$resource]=$roundMaterials ? (int)ceil($scaled) : $scaled;
        }
        return $result;
    }
}
