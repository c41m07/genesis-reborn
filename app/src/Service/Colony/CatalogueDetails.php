<?php

namespace App\Service\Colony;

use App\Entity\Planet;
use App\Service\Catalog\GameCatalog;
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Requirement\RequirementChecker;
/** Informations de présentation, calculées à partir des règles exécutées par le jeu. */
final class CatalogueDetails
{
    public function __construct(
        private GameCatalog $catalog,
        private ResourceService $resources,
        private TechnologyEffectCalculator $technologyEffects,
        private RequirementChecker $requirements,
        private \App\Service\Requirement\CatalogAccess $access,
        private EconomicUnitCapacity $economicUnits,
    )
    {
    }

    public function describe(
        array $itemDefinition,
        string $group,
        int $target,
        Planet $planet,
        array $buildings,
        array $technologies,
        ?CatalogueProductionContext $context = null,
    ): array
    {
        $details = [
            'intro' => '',
            'scope' => '',
            'sections' => [],
            'performance' => [],
            'acquired' => $planet->owner !== null && $this->access->acquired($planet->owner, $planet, $group, $itemDefinition['slug'], $itemDefinition['_tier']),
            'requirements' => $this->accessRequirements($itemDefinition, $group, $target, $planet, $buildings, $technologies),
            'unlocks' => $this->relatedUnlocks($itemDefinition, $group, $planet),
        ];
        if ($group === 'buildings') {
            return array_replace($details, $this->building($itemDefinition, $target, $planet, $buildings, $context));
        }
        if ($group === 'technologies') {
            return array_replace($details, $this->technology($itemDefinition, $target, $planet, $technologies));
        }
        return array_replace($details, $this->unit($itemDefinition, $group, $planet, $buildings, $technologies, $context));
    }

    private function section(string $title, array $paragraphs = [], array $rows = []): array
    {
        return ['title' => $title, 'paragraphs' => $paragraphs, 'rows' => $rows];
    }

    private function building(
        array $itemDefinition,
        int $target,
        Planet $planet,
        array $levels,
        ?CatalogueProductionContext $context,
    ): array
    {
        $slug = $itemDefinition['slug'];
        $tier = $itemDefinition['_tier'];
        $next = $levels;
        $next[$slug][$tier] = $target;
        $sections = [];
        $rules = $this->catalog->rules();
        if (isset($itemDefinition['production_resource'])) {
            $resource = $itemDefinition['production_resource'];
            $label = mb_strtolower($rules['resources'][$resource]);
            $intro = match ($resource) {
                'electricity' => 'Produit de l’électricité sur cette colonie.',
                'antimatter' => 'Produit de l’antimatière sur cette colonie.',
                'hydrogen' => 'Produit de l’hydrogène sur cette colonie.',
                'nano' => 'Produit des nanomatériaux sur cette colonie.',
                default => 'Produit du ' . $label . ' sur cette colonie.',
            };
            $rows = [['label' => 'Production nominale actuelle', 'value' => $this->resources->rate($planet, $resource, 0, $levels, $context) * 3600, 'unit' => '/ h'], ['label' => 'Production nominale après amélioration', 'value' => $this->resources->rate($planet, $resource, 0, $next, $context) * 3600, 'unit' => '/ h']];
            $before = $this->resources->factoryConsumption($planet, $slug, $levels, $context);
            $after = $this->resources->factoryConsumption($planet, $slug, $next, $context);
            foreach (['electricity' => 'Électricité', 'hydrogen' => 'Hydrogène'] as $consumedResource => $name) {
                if (max($before[$consumedResource], $after[$consumedResource]) > 0) {
                    $rows[] = ['label' => $name . ($consumedResource === 'electricity' ? ' consommée' : ' consommé') . ' avant amélioration', 'value' => $before[$consumedResource] * 3600, 'unit' => '/ h'];
                    $rows[] = ['label' => $name . ($consumedResource === 'electricity' ? ' consommée' : ' consommé') . ' après amélioration', 'value' => $after[$consumedResource] * 3600, 'unit' => '/ h'];
                }
            }
            $sections[] = $this->section('Production et entretien', [
                'Ces débits sont nominaux, pour la position de cette planète et la vitesse de cet univers. Chaque rang augmente sa propre production de 0,25 %, 0,5 % ou 1 % composés par niveau dès le premier niveau. Les trois productions s’additionnent.',
                'Les gains de production et les consommations suivent les facteurs ' . $this->number($this->catalog->productionTierFactor('basic')) . ' / ' . $this->number($this->catalog->productionTierFactor('intermediate')) . ' / ' . $this->number($this->catalog->productionTierFactor('superior')) . ' selon le rang. Les prix et les durées suivent leur propre progression.',
                $resource === 'electricity' ? 'La centrale alimente les usines et recharge le stock électrique. Sa production ne baisse pas lorsque le stock d’électricité est vide.' : 'Quand le stock électrique est épuisé et que la production ne couvre plus les besoins, les usines ralentissent. Leur rendement de secours minimal est de ' . $this->number((float) ($rules['minimum_factory_efficiency'] ?? 0.1) * 100) . ' %.',
                'La barre de ressources affiche le débit net réel, après consommation, et la productivité des usines actives. Une usine dont le stockage de sortie est plein suspend ses consommations inutiles ; les productions d’hydrogène et d’électricité continuent à alimenter les autres usines si nécessaire.',
            ], $rows);
            if ($resource === 'antimatter') {
                $sections[] = $this->section('Approvisionnement en hydrogène', ['Chaque unité d’antimatière produite consomme ' . $this->number((float) ($itemDefinition['hydrogen_per_output'] ?? $rules['antimatter_hydrogen_per_unit'] ?? 8)) . ' unités d’hydrogène.', 'Sans stock d’hydrogène, la production d’antimatière est limitée par l’hydrogène disponible par heure. Sans aucun apport, elle s’arrête ; le rendement de secours électrique ne compense pas ce manque.']);
            }
        } elseif (isset($itemDefinition['storage_resource'])) {
            $resource = $itemDefinition['storage_resource'];
            $ratio = max(0.0, min(1.0, (float) ($rules['combat_loot_protected_storage_ratio'] ?? 0.1)));
            $before = $this->resources->capacity($planet, $resource, $levels);
            $after = $this->resources->capacity($planet, $resource, $next);
            $intro = 'Augmente la capacité de stockage de ' . mb_strtolower($rules['resources'][$resource]) . ' sur cette colonie.';
            $sections[] = $this->section('Stockage et protection du pillage', ['Les capacités apportées par les trois rangs s’additionnent au stockage initial de la colonie. Chaque rang augmente sa capacité de 0,25 %, 0,5 % ou 1 % composés par niveau.', $this->number($ratio * 100) . ' % de la capacité totale définit le seuil protégé du pillage. Seules les ressources effectivement présentes peuvent être protégées.', 'La zone verte de la barre de stock représente ce seuil. Les livraisons qui dépassent la capacité de stockage sont perdues.'], [
                ['label' => 'Capacité actuelle', 'value' => $before, 'unit' => 'unités'],
                ['label' => 'Capacité après amélioration', 'value' => $after, 'unit' => 'unités'],
                ['label' => 'Seuil protégé actuel', 'value' => $before * $ratio, 'unit' => 'unités'],
                ['label' => 'Seuil protégé après amélioration', 'value' => $after * $ratio, 'unit' => 'unités'],
                ['label' => 'Protection supplémentaire', 'value' => ($after - $before) * $ratio, 'unit' => 'unités'],
            ]);
        } else {
            $intro = match ($slug) {
                'lab' => 'Accélère les nouvelles recherches lancées depuis cette colonie.',
                'shipyard' => 'Accélère la construction de nouveaux vaisseaux sur cette colonie.',
                'fortress' => 'Augmente la structure des défenses au sol de cette colonie.',
                default => $itemDefinition['description'] ?? '',
            };
            $sections[] = $this->section('Fonctionnement', match ($slug) {
                'lab' => ['Les trois rangs contribuent ensemble à la réduction du temps de recherche, avec des rendements décroissants.', 'La recherche est partagée entre vos colonies de cet univers, mais le laboratoire utilisé est celui de la colonie où elle est lancée.', 'Une amélioration locale accélère aussi le travail restant des commandes qui suivent ce bonus.'],
                'shipyard' => ['Les trois rangs contribuent ensemble à la réduction du temps de construction des vaisseaux, avec des rendements décroissants.', 'Les défenses partagent la file du chantier, mais ne bénéficient pas de cette réduction de durée.', 'Une amélioration locale accélère aussi le travail restant des commandes qui suivent ce bonus.'],
                'fortress' => ['Les trois rangs contribuent ensemble au bonus de structure des défenses au sol. Ce bonus se combine avec vos recherches de blindage.', 'Le bunker ne tire pas lui-même. Il ne renforce ni la structure des vaisseaux ni les boucliers des défenses.'],
                default => [],
            });
        }
        return ['intro' => $intro, 'scope' => 'Cette colonie · rangs développés séparément', 'sections' => $sections];
    }

    private function technology(
        array $itemDefinition,
        int $target,
        Planet $planet,
        array $levels,
    ): array
    {
        $effect = $itemDefinition['effect'] ?? [];
        $type = $effect['type'] ?? '';
        $slug = $itemDefinition['slug'];
        $rules = $this->catalog->rules();
        $sections = [];
        $scope = match ($effect['targets'] ?? '') {
            'all_combat_units' => 'Vaisseaux et défenses au sol',
            'all_ships' => 'Tous vos vaisseaux',
            'combat_ships' => 'Vaisseaux armés',
            'buildings' => 'Constructions de bâtiments',
            'ships' => 'Constructions de vaisseaux',
            default => 'Votre empire dans cet univers',
        };
        $intro = match ($slug) {
            'engineering_foundations' => 'Réduit la durée des nouvelles constructions de bâtiments.',
            'nanomaterial_synthesis' => 'Réduit les ressources nécessaires aux nouvelles constructions de bâtiments.',
            'naval_engineering' => 'Réduit les ressources nécessaires à la construction de nouveaux vaisseaux.',
            'structural_armor' => 'Augmente la structure de vos vaisseaux et de vos défenses au sol.',
            'shield_harmonics' => 'Augmente le bouclier maximal de vos vaisseaux et de vos défenses au sol.',
            'evasive_navigation' => 'Augmente l’esquive de vos vaisseaux et de vos défenses au sol.',
            'weapon_calibration' => 'Augmente la précision des armes de vos vaisseaux.',
            'target_acquisition' => 'Augmente le suivi de cible de vos vaisseaux.',
            'weapons_engineering' => 'Augmente les dégâts des armes principales et secondaires de vos vaisseaux.',
            'signature_reduction' => 'Réduit la signature de vos vaisseaux et de vos défenses, qui sont ainsi moins susceptibles d’être choisis comme cible en combat.',
            'rapid_fire_cycle' => 'Chaque tir de base de vos vaisseaux armés peut déclencher un second tir de la même arme.',
            'cryogenic_reserves' => 'Augmente les réservoirs d’hydrogène et réduit le carburant des trajets, hors orbite.',
            'modular_cargo_bays' => 'Augmente la capacité des soutes de tous vos vaisseaux qui en possèdent une.',
            'vector_propulsion' => 'Augmente la vitesse de vos vaisseaux dans un système et entre les systèmes.',
            'automated_defense_repair' => 'Reconstruit une partie de vos défenses détruites après un combat.',
            'colonial_expansion' => 'Augmente le nombre total de colonies que vous pouvez posséder dans cet univers.',
            'signature_masking' => 'Réduit le risque de détection de vos sondes pendant une mission d’espionnage.',
            'intelligence_countermeasures' => 'Augmente le risque de détection des sondes qui espionnent vos colonies.',
            'tactical_intelligence' => 'Améliore vos rapports d’espionnage et réduit les renseignements obtenus par les sondes adverses.',
            default => $itemDefinition['description'] ?? '',
        };
        if ($type === 'intergalactic_navigation') {
            return ['intro' => $intro, 'scope' => $scope, 'sections' => [
                $this->section('Niveau unique', [
                    'Le niveau 1 donne un accès permanent aux corridors ouverts dans cet univers. Un niveau simplement placé en file ne suffit pas.',
                    'Les missions, le carburant et la durée propres au trajet restent vérifiés avant chaque départ.',
                ]),
            ]];
        }
        if (in_array($slug, ['signature_masking', 'intelligence_countermeasures', 'tactical_intelligence'], true)) {
            $sections = $this->espionageSections();
        } elseif ($type === 'stat_bonus') {
            $paragraphs = match ($effect['stat'] ?? '') {
                'precision', 'tracking', 'evasion' => ['La précision et le suivi de l’attaquant sont opposés à l’esquive de la cible. Le rang des unités intervient également. Le coefficient de contre multiplie ensuite la chance calculée ; les chances finales restent comprises entre 15 % et 95 %.', 'Le bonus augmente la statistique concernée. Une hausse de précision ou de suivi n’ajoute pas directement autant de points aux chances finales de toucher.', 'Un bonus proportionnel ne modifie pas une statistique de départ égale à zéro.'],
                'base_attack' => ['Le bonus s’applique à chaque tir principal et, si le vaisseau en possède une, à son attaque secondaire anti-léger. Le nombre de tirs reste inchangé.', 'Les coefficients de contre modifient à la fois les dégâts et les chances de toucher. Les boucliers absorbent les dégâts avant la structure.'],
                'hp' => ['La structure est la résistance de l’unité une fois ses boucliers traversés. Une unité dont la structure tombe à zéro est détruite.', 'Sur les défenses au sol, ce bonus se combine avec celui du bunker de la planète.'],
                'shield' => ['Le bonus augmente la réserve maximale de bouclier. Les dégâts sont d’abord retirés au bouclier, puis à la structure.', 'La recharge entre deux rounds représente ' . $this->number((float) ($rules['shield_recharge_percent_per_round'] ?? 5)) . ' % du bouclier maximal ; une capacité plus élevée augmente donc aussi la quantité rechargée.'],
                'signature' => ['La signature intervient dans le choix de la cible par les armes ennemies. Une faible signature réduit le poids de l’unité dans ce choix, sans garantir qu’elle sera épargnée.', 'Elle ne modifie pas les chances de toucher une fois la cible choisie. Le risque de détection des sondes en espionnage dépend de leur rang et de l’Écran de brouillage ; la signature de combat ne le modifie pas.'],
                'fuel_capacity' => ['Les réservoirs dédiés transportent uniquement du carburant. Ils ne peuvent pas servir de soute à marchandises.', 'Le carburant aller-retour et le stationnement prévu sont réservés au départ. Si les réservoirs ne suffisent pas, le carburant supplémentaire utilise la soute disponible.', 'Les rangs Intermédiaire et Supérieur réduisent aussi le carburant aller-retour, mais pas le maintien en orbite.'],
                'cargo_capacity' => ['La soute transporte les ressources d’une mission de transport ou le butin d’un combat. Le fret volontaire est réservé aux missions de transport vers vos colonies ou un joueur qui accepte vos livraisons.', 'Le carburant qui dépasse la capacité des réservoirs dédiés occupe une partie de la soute. La place restante dépend donc de la mission.', 'Les vaisseaux dont la capacité de soute est nulle ne gagnent pas de soute avec ce bonus.'],
                default => ['Les deux indices de vitesse progressent : trajet dans le système et trajet entre systèmes.', 'Une flotte est limitée par son vaisseau le plus lent pour chaque type de trajet. Le gain de temps dépend donc de toute sa composition, de la route et de la vitesse choisie au départ.', 'Cette recherche ne réduit pas directement la consommation de carburant.'],
            };
            $sections[] = $this->section('Utilisation du bonus', $paragraphs);
        } elseif ($type === 'extra_shot_chance') {
            $sections[] = $this->section('Tirs supplémentaires', ['À chaque round, chaque tir de base des armes principales et secondaires a une chance de déclencher un tir supplémentaire du même type.', 'Seuls les tirs de base peuvent déclencher ce bonus.', 'Le résultat varie d’un round à l’autre : la recherche augmente une probabilité, pas un nombre garanti de tirs.']);
        } elseif ($type === 'defense_rebuild') {
            $sections[] = $this->section('Après le combat', ['Le taux s’applique aux défenses détruites, séparément pour chaque type et rang. Le nombre reconstruit est arrondi à l’entier inférieur.', 'Exemple : un taux de 10 % appliqué à 9 défenses détruites ne reconstruit aucune unité ; sur 10 défenses détruites, il en reconstruit une.', 'Cette recherche ne répare pas les vaisseaux et ne soigne pas les unités entre deux rounds.']);
        } elseif ($type === 'planet_limit') {
            $sections[] = $this->colonizationSection($itemDefinition, $target, $planet, $levels);
        } elseif (in_array($type, ['time_discount', 'cost_discount'], true)) {
            $sections[] = $this->section('Application', [$type === 'time_discount' ? 'La réduction est calculée au lancement de chaque nouvelle construction de bâtiment.' : 'La réduction est calculée au lancement de chaque nouvelle construction concernée, sur les ressources facturées. Les montants sont arrondis vers le haut.', 'Les opérations déjà en file conservent leur coût payé et leur durée enregistrée.', ($effect['targets'] ?? '') === 'ships' ? 'Les défenses et les bâtiments ne bénéficient pas de cette réduction.' : 'Les recherches, vaisseaux et défenses ne bénéficient pas de cette réduction.']);
        }
        $profile = $this->catalog->researchBalanceProfile($itemDefinition);
        $weights = $this->catalog->researchLinearWeights($itemDefinition);
        $rankProgression = match (true) {
            $type === 'planet_limit' => 'Chaque niveau acquis ajoute une place de colonie dans la limite de votre univers.',
            $type === 'unlock' => 'Les niveaux Basique, Intermédiaire et Supérieur sont pondérés par 1, 1,25 et 1,5625. Leur somme est arrondie pour obtenir le niveau effectif d’espionnage.',
            isset($effect['travel_fuel_reduction_max']) => $this->cryogenicProgression($itemDefinition),
            $weights !== null => 'Les gains sont fixes par niveau dans chaque rang, dans la limite du plafond de la famille. Contributions Basique / Intermédiaire / Supérieur : ' . implode(' / ', array_map(fn (float $share): string => $this->number($share), $weights)) . ' parts.',
            default => 'Les rangs contribuent ensemble au bonus, avec des rendements décroissants.',
        };
        $sections[] = $this->section('Progression des rangs', [
            $rankProgression,
            'La recherche est partagée entre toutes vos colonies de cet univers. Un changement de colonie ne remet pas ses niveaux à zéro.',
        ]);
        if ($profile !== null) {
            $tier = $itemDefinition['_tier'];
            $cost = $tier === 'superior' ? ($profile['superior_cost'] ?? $profile['cost']) : $profile['cost'];
            $cap = (int) ($effect['tier_max_levels'][$tier] ?? $itemDefinition['max_level']);
            $sections[] = $this->section('Prix en matériaux', [
                'Le niveau 1 Basique suit sa recette de base. Pour les rangs Intermédiaire et Supérieur, le prix d’entrée vaut ' . $this->number((float) $rules['research_rank_entry_material_percent']) . ' % du prix du seul niveau requis du rang précédent de cette famille, hors électricité. Les niveaux précédents ne sont pas cumulés.',
                $this->researchGrowthText($cost, $cap),
            ]);
            $sections[] = $this->section('Durée de recherche', [
                $this->researchGrowthText($profile['duration'], $cap),
                'Le laboratoire de la colonie de lancement réduit la durée effective, sans réduire le coût en matériaux.',
            ]);
        }
        return ['intro' => $intro, 'scope' => $scope, 'sections' => $sections];
    }

    private function cryogenicProgression(array $definition): string
    {
        $effect = $definition['effect'];
        $capacities = $savings = [];
        foreach (GameCatalog::TIERS as $rank) {
            $oneLevel = [$rank => 1];
            $capacities[] = '+' . $this->number(100 * $this->catalog->technologyBonus($definition, $oneLevel, (float) $effect['max_bonus']));
            $savings[] = $this->number(100 * $this->catalog->travelFuelResearchReduction($definition, $oneLevel));
        }
        $max = (int) $definition['max_level'];
        $allMax = array_fill_keys(GameCatalog::TIERS, $max);
        $capacityMax = $this->number(100 * $this->catalog->technologyBonus($definition, $allMax, (float) $effect['max_bonus']));
        $savingsMax = $this->number(100 * $this->catalog->travelFuelResearchReduction($definition, $allMax));

        return 'Par niveau (Basique / Intermédiaire / Supérieur) : ' . implode(' / ', $capacities)
            . ' points de capacité et ' . implode(' / ', $savings)
            . ' points d’économie de carburant en trajet. À ' . implode('/', $allMax)
            . ' : +' . $capacityMax . ' % de réservoir et −' . $savingsMax . ' % de consommation en trajet, hors orbite.';
    }

    private function researchGrowthText(array $segments, int $maxLevel): string
    {
        $firstLevel = 2;
        $steps = [];
        foreach ($segments as $segment) {
            $lastLevel = min($maxLevel, (int) ($segment['max_level'] ?? $maxLevel));
            if ($lastLevel < $firstLevel) {
                continue;
            }
            $steps[] = '+' . $this->number(100 * ((float) $segment['multiplier'] - 1)) . ' % par niveau '
                . ($firstLevel === $lastLevel ? 'au niveau ' . $firstLevel : 'du niveau ' . $firstLevel . ' au ' . $lastLevel);
            $firstLevel = $lastLevel + 1;
        }
        return implode(' ; ', $steps) . ' (avant arrondi).';
    }

    private function espionageSections(): array
    {
        $settings = $this->catalog->all('espionage');
        $bases = [];
        foreach (['basic' => 'Basique', 'intermediate' => 'Intermédiaire', 'superior' => 'Supérieur'] as $tier => $label) {
            $bases[] = $label . ' : ' . $this->number((float) $settings['base_detection_by_tier'][$tier]) . ' %';
        }
        return [$this->section('Détection des sondes', [
            'Risque de détection de base selon le rang des sondes : ' . implode(' ; ', $bases) . '. Pour un mélange, la moyenne est pondérée par le nombre de sondes de chaque rang, sans arrondi intermédiaire.',
            'Chaque niveau effectif de Discipline du secret de la cible ajoute ' . $this->number((float) $settings['intelligence_countermeasures_weight']) . ' points ; chaque niveau effectif d’Écran de brouillage de l’émetteur retire ' . $this->number((float) $settings['stealth_weight']) . ' points.',
            'Chaque sonde envoyée au-delà de la première ajoute ' . $this->number((float) $settings['extra_probe_weight']) . ' point(s) de risque. Les sondes présentes chez la cible ajoutent ' . $this->number((float) $settings['local_probe_weight']) . ' point(s) par tranche complète de ' . $settings['local_probe_batch_size'] . ' sondes, dans la limite de ' . $settings['local_probe_bonus_cap'] . ' points. Chaque sonde compte pour une unité, quel que soit son rang, y compris en défense ou en orbite.',
            'Le calcul est limité aux bornes puis arrondi une seule fois à l’entier le plus proche. La chance de réussite vaut 100 % moins le risque de détection. Ces valeurs servent de base aux essais Alpha, sans équilibrage confirmé par les joueurs.',
            'Le risque final reste compris entre ' . $this->number((float) ($settings['min_detection_chance'] ?? 5)) . ' % et ' . $this->number((float) ($settings['max_detection_chance'] ?? 95)) . ' %. Si les sondes sont détectées, le propriétaire est averti. Les stocks et la présence de flotte et de défenses sont relevés.',
        ]), $this->section('Contenu du rapport', [
            'Après une arrivée discrète, à Analyse tactique égale, les chances de rapport complet sont de ' . implode(' / ', $settings['complete_by_tier']) . ' % du rang Basique au Supérieur. Chaque point effectif d’avance ou de retard les modifie de ' . $settings['analysis_step'] . ' points. Les rangs mélangés comptent au prorata des quantités.',
            'Un rapport de composition détaille les vaisseaux et les défenses par rang. Un rapport complet révèle aussi production, capacités, bâtiments et recherches.',
            'Au-delà de ' . $settings['mask_after_deficit'] . ' points de retard en Analyse, la composition peut rester masquée. Plusieurs sondes ont alors une seule chance de ' . $settings['extra_probe_recovery'] . ' % de la préciser.',
        ]), $this->section('Préparer la mission', ['L’espionnage exige une ou plusieurs sondes, sans escorte, vers une planète connue qui ne vous appartient pas.', 'Toutes les sondes envoyées en espionnage sont consommées à l’arrivée, que la mission soit détectée ou réussie. Une mission d’exploration consomme une seule sonde pour découvrir un système.'])];
    }

    private function colonizationSection(
        array $itemDefinition,
        int $target,
        Planet $planet,
        array $levels,
    ): array
    {
        $ranks = $levels[$itemDefinition['slug']] ?? [];
        if (is_numeric($ranks)) {
            $ranks = ['basic' => (int) $ranks];
        }
        $effect = $itemDefinition['effect'] ?? [];
        $tierCaps = $effect['tier_max_levels'] ?? [];
        $tierCap = (int) ($tierCaps[$itemDefinition['_tier']] ?? $itemDefinition['max_level'] ?? 25);
        $caps = 'Basique 5, Intermédiaire 10, Supérieur 15';
        $universe = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe);
        $cap = (int) $universe['limits']['max_planets'];
        $limit = fn(array $ranks): int => GameCatalog::colonyLimit($ranks, $effect, $cap);
        $after = $ranks;
        $after[$itemDefinition['_tier']] = min($target, $tierCap);
        $current = $limit($ranks);
        $next = $limit($after);
        $capped = $target > $tierCap;
        return $this->section('Emplacements de colonies', [
            'Chaque niveau ajoute directement +1 emplacement de colonie.',
            'Limites : ' . $caps . '. Maximum : 31 planètes au total, planète de départ incluse.',
            $current >= $cap ? 'Le plafond de cet univers est atteint.' : ($capped ? 'Ce rang ne propose plus de niveau suivant.' : ($next > $current ? 'Le prochain niveau apporte +1 emplacement.' : 'Le plafond global est atteint.')),
            'La planète de départ, les colonies fondées et les planètes conquises occupent toutes un emplacement.',
            'Fonder une colonie exige une planète vierge connue et consomme un vaisseau colonie. Une conquête exige un vaisseau colonie survivant et une cible PNJ conquérable.',
        ], [['label' => 'Limite totale actuelle', 'value' => $current, 'unit' => 'colonies'], ...($capped ? [] : [['label' => 'Limite après ce niveau', 'value' => $next, 'unit' => 'colonies']]), ['label' => 'Plafond de cet univers', 'value' => $cap, 'unit' => 'colonies']]);
    }

    private function unit(
        array $itemDefinition,
        string $group,
        Planet $planet,
        array $buildings,
        array $technologies,
        ?CatalogueProductionContext $context,
    ): array
    {
        $universe = $planet->solarSystem->galaxy->universe;
        $defense = $group === 'defenses';
        $rules = $this->catalog->rules();
        $effective = $defense ? $this->technologyEffects->applyToDefenses([$itemDefinition], $technologies, $universe)[0] : $this->technologyEffects->applyToShips([$itemDefinition], $technologies, $universe)[0];
        if ($defense) {
            $fortress = $this->catalog->getForUniverse($universe, 'buildings', 'fortress');
            $effect = $fortress['effect'] ?? [];
            if (($effect['targets'] ?? '') === 'ground_defenses' && ($effect['stat'] ?? '') === 'hp') {
                $effective['hp'] *= 1 + GameCatalog::infrastructureBonus($buildings['fortress'] ?? [], (float) ($effect['max_bonus'] ?? 25), (int) ($fortress['max_level'] ?? 25), $this->catalog->rules()['building_level_growth'] ?? []) / 100;
            }
        }
        $performance = [];
        foreach ([
            'base_attack' => 'Attaque principale par tir',
            'hp' => 'Structure maximale',
            'shield' => 'Bouclier maximal',
            'precision' => 'Précision',
            'tracking' => 'Suivi de cible',
            'evasion' => 'Esquive',
            'signature' => 'Signature',
        ] as $key => $label) {
            $performance[] = [
                'label' => $label,
                'base' => (float) ($itemDefinition[$key] ?? 0),
                'effective' => (float) ($effective[$key] ?? 0),
                'unit' => in_array($key, ['precision', 'tracking', 'evasion'], true) ? '%' : '',
            ];
        }
        if (isset($itemDefinition['secondary_attack'])) {
            $performance[] = [
                'label' => 'Attaque secondaire par tir',
                'base' => (float) $itemDefinition['secondary_attack'],
                'effective' => (float) $effective['secondary_attack'],
                'unit' => '',
            ];
        }
        $armed = (float) ($itemDefinition['base_attack'] ?? 0) > 0;
        $sections = [];
        $combatRows = [['label' => 'Tirs principaux de base par round', 'text' => $armed ? $itemDefinition['shots_min'] . ' à ' . $itemDefinition['shots_max'] : 'Aucun']];
        $chance = (float) ($effective['extra_shot_chances'][0] ?? 0);
        if ($armed) {
            $combatRows[] = ['label' => 'Chance de tir supplémentaire', 'value' => $chance * 100, 'unit' => '% par tir de base'];
        }
        if (isset($itemDefinition['secondary_attack'])) {
            $combatRows[] = ['label' => 'Tirs secondaires par round', 'text' => ($itemDefinition['secondary_shots_min'] ?? 0) . ' à ' . ($itemDefinition['secondary_shots_max'] ?? 0)];
            $combatRows[] = ['label' => 'Correction de précision des tirs secondaires', 'value' => (float) ($itemDefinition['secondary_precision_modifier'] ?? 0), 'unit' => 'points'];
        }
        $paragraphs = ['Les valeurs « Avec vos bonus » incluent vos recherches' . ($defense ? ' et le bunker de cette planète' : '') . '. Elles décrivent les capacités maximales, avant les pertes du combat.', 'Une faible signature réduit la probabilité d’être choisi comme cible. Précision et suivi sont opposés à l’esquive adverse. Le coefficient de contre multiplie ensuite la chance de toucher, qui reste comprise entre 15 % et 95 %.'];
        if (isset($itemDefinition['secondary_attack'])) {
            $paragraphs[] = 'L’arme secondaire vise uniquement les vaisseaux légers. La recherche d’armement augmente ses dégâts. Le Séquenceur de salves peut lui accorder un tir secondaire supplémentaire par tir de base.';
        }
        if (!$armed) {
            $paragraphs[] = 'Cette unité ne tire pas. Ses statistiques de précision et de suivi ne lui donnent pas d’arme.';
        }
        $sections[] = $this->section('Comportement en combat', $paragraphs, $combatRows);
        $matchups = [];
        $groupDescriptions = [];
        $counters = $this->catalog->all('combat_modifiers');
        foreach ($counters['relations'][$itemDefinition['slug']] ?? [] as $slug => $factor) {
            if ((float) $factor === 1.0 || !isset($this->catalog->all('ships')[$slug]) && !isset($counters['target_groups'][$slug]) && $slug !== 'ground_defense') {
                continue;
            }
            $matchups[] = ['label' => $this->catalog->combatLabel($slug), 'text' => '×' . $this->number((float) $factor) . ' dégâts et chance de toucher'];
            if (isset($counters['target_groups'][$slug]['description'])) {
                $groupDescriptions[] = $counters['target_groups'][$slug]['description'];
            }
        }
        if ($matchups) {
            $sections[] = $this->section('Contres et faiblesses', [
                'Ces coefficients multiplient les dégâts d’un tir réussi et la chance de toucher déjà calculée, pour les armes principales comme secondaires. Les chances finales restent comprises entre 15 % et 95 %.',
                'Ces noms désignent les familles de vaisseaux : la relation s’applique aux trois rangs, quel que soit le nom de leur variante.',
                'Exemple : un contre ×1,30 fait passer une chance de 50 % à 65 %, avec aussi 30 % de dégâts supplémentaires par impact. Il ne garantit pas que l’arme choisira cette cible.',
                ...$groupDescriptions,
            ], $matchups);
        }
        $shieldText = 'Entre deux rounds, les unités survivantes rechargent ' . $this->number((float) ($rules['shield_recharge_percent_per_round'] ?? 5)) . ' % de leur bouclier maximal, sans le dépasser.';
        $shieldText .= $rules['restore_survivor_shields_after_combat'] ?? true ? ' Les boucliers des survivants sont restaurés après le combat.' : '';
        $sections[] = $this->section('Boucliers', [$shieldText]);
        if ($defense) {
            $repair = $this->catalog->get('technologies', 'automated_defense_repair');
            $rebuild = $this->catalog->researchBonus($technologies['automated_defense_repair'] ?? [], (float) ($rules['defense_rebuild_max_percent'] ?? 40), (int) ($repair['max_level'] ?? 25));
            $sections[] = $this->section('Déploiement et reconstruction', ['Installation fixe sur cette planète : elle ne peut ni voyager ni rejoindre une flotte. Chaque rang possède sa propre réserve d’unités.', 'Après le combat, la recherche Drones réparateurs reconstruit une partie des défenses détruites. Le nombre est arrondi à l’entier inférieur pour chaque type et rang.'], [['label' => 'Taux actuel de reconstruction', 'value' => $rebuild, 'unit' => '% des pertes']]);
        } else {
            if (($itemDefinition['mobile'] ?? true) === false) {
                $sections[] = $this->section('Installation fixe', ['Le satellite reste sur sa colonie de construction. Il ne peut être ni envoyé en mission ni transféré ; il ne dispose ni de fret ni de réservoir.']);
            } else {
                $mobility = [];
                foreach ([
                    'speed_system' => 'Vitesse dans le système',
                    'speed_galaxy' => 'Vitesse entre systèmes',
                    'cargo_capacity' => 'Soute disponible avant chargement',
                    'fuel_capacity' => 'Réservoir dédié à l’hydrogène',
                ] as $key => $label) {
                    $mobility[] = ['label' => $label, 'value' => (float) ($effective[$key] ?? 0), 'unit' => in_array($key, ['cargo_capacity', 'fuel_capacity'], true) ? 'unités' : 'indice'];
                }
                $mobility[] = ['label' => 'Consommation en trajet normal', 'value' => (float) ($itemDefinition['fuel_travel_system'] ?? 0), 'unit' => 'H / unité de distance'];
                $mobility[] = ['label' => 'Consommation en trajet entre systèmes', 'value' => (float) ($itemDefinition['fuel_travel_galaxy'] ?? 0), 'unit' => 'H / unité de distance'];
                $mobility[] = ['label' => 'Consommation en stationnement', 'value' => (float) ($itemDefinition['fuel_orbit'] ?? 0), 'unit' => 'H / h', 'precision' => 3];
                $sections[] = $this->section('Déplacement et chargement', ['Les vitesses et capacités ci-dessous incluent vos recherches. La flotte utilise la vitesse de son vaisseau le plus lent pour chaque segment du trajet.', 'Les réservoirs sont réservés au carburant. Le carburant aller-retour et le stationnement prévu sont réservés dès le départ ; le surplus utilise la soute et réduit la place disponible pour le fret.', 'Le coût réel dépend de la route, de la vitesse choisie et de la composition de la flotte. Consultez l’estimation de mission avant le départ.'], $mobility);
                if ($itemDefinition['slug'] === 'probe') {
                    $sections = [...$sections, ...$this->espionageSections()];
                } elseif ($itemDefinition['slug'] === 'colony_ship') {
                    $sections[] = $this->section('Fondation et conquête', ['Fonde une colonie sur une planète vierge connue, si votre limite de colonies le permet. Un vaisseau colonie est consommé à la fondation.', 'Les ressources de départ de la nouvelle colonie sont multipliées par le rang du vaisseau consommé : ×1 en Basique, ×1,25 en Intermédiaire et ×1,5625 en Supérieur. Si plusieurs rangs sont présents, le rang le plus bas disponible est consommé.', 'Pour conquérir une planète PNJ, au moins un vaisseau colonie doit survivre au combat. Les planètes détenues par d’autres joueurs ne peuvent pas être conquises.']);
                } elseif ((float) ($itemDefinition['cargo_capacity'] ?? 0) > 0) {
                    $sections[] = $this->section('Transport', ['Dans votre galaxie, vous pouvez livrer vos colonies ou celles des joueurs qui acceptent vos livraisons, dans un système connu. Pour transporter des ressources vers l’une de vos colonies dans une autre galaxie, terminez la recherche Navigation intergalactique et empruntez un corridor ouvert entre les deux galaxies. Le surplus de stockage revient avec la flotte. Les dons ne donnent aucun boost et ne font progresser aucun objectif.', 'Une soute plus grande augmente aussi la capacité disponible pour le butin si le vaisseau survit au combat. La capacité de fret réelle est calculée après réservation du carburant.']);
                }
            }
        }
        if (isset($itemDefinition['economic_unit'])) {
            $economic = $itemDefinition['economic_unit'];$tier = $itemDefinition['_tier'];
            $state = $this->economicUnits->state($planet, $buildings, $context?->economicInventory)[$itemDefinition['slug']][$tier];
            $building = $this->catalog->getForUniverse($universe, 'buildings', $economic['capacity_building']);
            $sections[] = $this->section('Production et places locales', [
                'La production par unité active inclut la position de cette colonie, l’univers et les événements en cours. Elle est en pause pendant les vacances ; le stockage limite les gains crédités. Aucun entretien supplémentaire.',
                $economic['slots_per_level'].' place(s) par niveau de '.$building['label'].' du même rang. Les unités sans place sont conservées sans produire ; les places réservées ne peuvent pas être prises par une nouvelle construction.',
                ($itemDefinition['mobile'] ?? true) ? 'Le Stationnement réserve les places sur une autre de vos colonies. Les récolteurs ne produisent pas en vol et n’ont pas de soute de fret.' : 'La construction réserve une place jusqu’au déploiement local du satellite.',
                'Ces unités ne tirent pas et défendent leur colonie sans évacuation automatique. La production cesse à l’application des pertes à la clôture du combat.',
            ], [
                ['label'=>'Production par unité active sur cette colonie','value'=>$this->resources->economicUnitRate($planet, $itemDefinition, $context) * 3600, 'unit'=>$economic['resource']==='hydrogen'?'H / h':'E / h'],
                ['label'=>'Places de ce rang','value'=>$state['capacity'],'unit'=>'places'],
                ['label'=>'Unités actives','value'=>$state['active'],'unit'=>'unités'],
                ['label'=>'Places réservées','value'=>$state['reserved'],'unit'=>'places'],
                ['label'=>'Unités conservées inactives','value'=>$state['inactive'],'unit'=>'unités'],
            ]);
        }
        $intro = $defense ? 'Défense fixe spécialisée contre ' . implode(', ', $itemDefinition['countered_ship_labels'] ?? []) . '.' : match ($itemDefinition['slug']) {
            'probe' => 'Sonde non armée pour découvrir des systèmes et espionner des planètes connues.',
            'colony_ship' => 'Vaisseau de soutien permettant de fonder une colonie ou d’accompagner une conquête.',
            'transport' => 'Vaisseau de logistique doté d’une soute pour le fret, le carburant supplémentaire et le butin.',
            'stealth_fighter' => 'Vaisseau de combat à faible signature, moins susceptible d’être choisi comme cible.',
            default => explode(' Une ', $itemDefinition['description'] ?? 'Vaisseau de combat.')[0],
        };
        return [
            'intro' => $intro,
            'scope' => $defense ? 'Défense de cette colonie · réserve propre à ce rang' : 'Vaisseau de votre empire · réserve propre à ce rang',
            'sections' => $sections,
            'performance' => $performance,
        ];
    }

    private function accessRequirements(
        array $itemDefinition,
        string $group,
        int $target,
        Planet $planet,
        array $buildings,
        array $technologies,
    ): array
    {
        $requirements = $this->requirements->forTier($itemDefinition, $itemDefinition['_tier'], $target);
        $result = [];
        foreach (['buildings' => $buildings, 'technologies' => $technologies] as $kind => $owned) {
            foreach ($requirements[$kind] ?? [] as $requirement) {
                $tier = $requirement['tier'] ?? 'basic';
                $definition = $this->catalog->getTierForUniverse($planet->solarSystem->galaxy->universe, $kind, $requirement['slug'], $tier);
                $current = $owned[$requirement['slug']] ?? [];
                $current = is_numeric($current) ? $tier === 'basic' ? (int) $current : 0 : (int) ($current[$tier] ?? 0);
                $key = $kind . ':' . $requirement['slug'] . ':' . $tier;
                // Un même prérequis peut revenir plusieurs fois : conserver son seuil le plus exigeant.
                if (isset($result[$key]) && $result[$key]['required'] >= (int) $requirement['level']) {
                    continue;
                }
                $result[$key] = [
                    'group' => $kind,
                    'slug' => $requirement['slug'],
                    'rank' => $tier,
                    'label' => $definition['label'],
                    'tier' => $definition['_tier_label'],
                    'required' => (int) $requirement['level'],
                    'current' => $current,
                    'met' => $current >= (int) $requirement['level'],
                    'maximum' => $definition['max_level'] ?? null,
                    'unreachable' => isset($definition['max_level']) && (int) $requirement['level'] > (int) $definition['max_level'],
                ];
            }
        }
        foreach ($requirements['ships'] ?? [] as $requirement) {
            $slug = is_array($requirement) ? $requirement['slug'] : $requirement;
            $tier = is_array($requirement) ? $requirement['tier'] ?? 'basic' : 'basic';
            $definition = $this->catalog->getTierForUniverse($planet->solarSystem->galaxy->universe, 'ships', $slug, $tier);
            $result[] = [
                'group' => 'ships',
                'slug' => $slug,
                'rank' => $tier,
                'label' => 'Accès à ' . $definition['label'],
                'tier' => $definition['_tier_label'],
                'required' => null,
                'current' => null,
                'met' => $this->requirements->check(
                    ['ships' => [$requirement]],
                    $buildings,
                    $technologies,
                    [],
                    $this->catalog->forUniverse($planet->solarSystem->galaxy->universe)['catalog']
                ) === [],
                'maximum' => null,
                'unreachable' => false,
            ];
        }
        return array_values($result);
    }

    private function relatedUnlocks(array $itemDefinition, string $group, Planet $planet): array
    {
        if (!in_array($group, ['buildings', 'technologies'], true)) {
            return [];
        }
        $result = [];
        $universe = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe);
        // Déduire les déblocages des prérequis réels évite une seconde liste manuelle qui pourrait diverger.
        foreach ($universe['catalog'] as $kind => $definitions) {
            foreach ($definitions as $base) {
                if (!$this->catalog->isAvailable($base)) {
                    continue;
                }
                foreach (GameCatalog::availableTiers($base) as $tier) {
                    $definition = $this->catalog->withTier($base, $tier);
                    foreach ($this->requirements->forTier($definition, $tier)[$group] ?? [] as $requirement) {
                        if ($requirement['slug'] !== $itemDefinition['slug'] || ($requirement['tier'] ?? 'basic') !== $itemDefinition['_tier']) {
                            continue;
                        }
                        $key = $kind . ':' . $base['slug'] . ':' . $tier . ':' . $requirement['level'];
                        $result[$key] = [
                            'label' => $definition['label'],
                            'group' => $kind,
                            'slug' => $base['slug'],
                            'tier' => $tier,
                            'tierLabel' => $definition['_tier_label'],
                            'requiredLevel' => (int) $requirement['level'],
                            'unreachable' => isset($itemDefinition['max_level']) && (int) $requirement['level'] > (int) $itemDefinition['max_level'],
                        ];
                    }
                }
            }
        }
        usort($result, static fn(array $a, array $b): int => $a['requiredLevel'] <=> $b['requiredLevel']);
        return array_values($result);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
    }
}
