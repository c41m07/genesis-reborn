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
            $context?->assertPlanet($planet);
            return array_replace($details, $this->building($itemDefinition, $context));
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

    private function building(array $itemDefinition, ?CatalogueProductionContext $context): array
    {
        $slug = $itemDefinition['slug'];
        $tier = $itemDefinition['_tier'];
        $sections = [];
        $rules = $this->catalog->rules();
        $rankGrowth = $this->number(100 * (($rules['building_level_growth'][$tier] ?? 1.0) - 1));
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
            $sections[] = $this->section('Production et entretien', [
                'La projection compare le débit nominal de toute la colonie sans tenir compte des stocks pleins ou des pénuries. Elle tient compte des bonus actifs et des unités civiles déjà présentes. Pour ce rang, la croissance du débit est de ' . $rankGrowth . ' % par niveau.',
                'Les facteurs de production et de consommation par rang sont ' . $this->number($this->catalog->productionTierFactor('basic')) . ' / ' . $this->number($this->catalog->productionTierFactor('intermediate')) . ' / ' . $this->number($this->catalog->productionTierFactor('superior')) . ' (Basique / Intermédiaire / Supérieur). Les courbes de consommation, de prix et de durée sont distinctes.',
                $resource === 'electricity' ? 'La centrale alimente les usines et recharge le stock électrique. Sa production ne baisse pas lorsque le stock d’électricité est vide.' : 'Quand le stock électrique est épuisé et que la production ne couvre plus les besoins, les usines ralentissent. Leur rendement de secours minimal est de ' . $this->number((float) ($rules['minimum_factory_efficiency'] ?? 0.1) * 100) . ' %.',
                'Un stockage plein arrête l’extraction qui ne peut plus être stockée. Les productions d’hydrogène et d’électricité peuvent continuer à alimenter les usines. En mode vacances, les débits sont à zéro.',
            ]);
            if (isset($context->resourceSnapshot[$resource])) {
                $snapshot = $context->resourceSnapshot[$resource];
                $actualRows = [
                    ['label' => 'Solde net de la colonie', 'value' => $snapshot['rate'] * 3600, 'unit' => '/ h'],
                    ['label' => 'Production de cette famille', 'value' => ($snapshot['sources'][$slug] ?? 0.0) * 3600, 'unit' => '/ h'],
                ];
                foreach (CatalogueEffectLabels::CONSUMPTION as $input => $inputLabel) {
                    $actual = $snapshot['productionInputs'][$input] ?? null;
                    if ($actual !== null) {
                        $actualRows[] = ['label' => $inputLabel, 'value' => $actual['actual'] * 3600, 'unit' => '/ h'];
                    }
                }
                $sections[] = $this->section('Débits actuels', ['Le solde net correspond à la barre de ressources. La production de cette famille et ses consommations regroupent les trois rangs installés.'], $actualRows);
            }
            if ($resource === 'antimatter') {
                $sections[] = $this->section('Approvisionnement en hydrogène', ['Chaque unité d’antimatière produite consomme ' . $this->number((float) ($itemDefinition['hydrogen_per_output'] ?? $rules['antimatter_hydrogen_per_unit'] ?? 8)) . ' unités d’hydrogène.', 'Sans stock d’hydrogène, la production d’antimatière est limitée par l’hydrogène disponible par heure. Sans aucun apport, elle s’arrête ; le rendement de secours électrique ne compense pas ce manque.']);
            }
        } elseif (isset($itemDefinition['storage_resource'])) {
            $resource = $itemDefinition['storage_resource'];
            $ratio = max(0.0, min(1.0, (float) ($rules['combat_loot_protected_storage_ratio'] ?? 0.1)));
            $label = mb_strtolower($rules['resources'][$resource]);
            $complement = in_array($resource, ['electricity', 'hydrogen', 'antimatter'], true) ? 'd’' . $label : 'de ' . $label;
            $intro = 'Augmente le stockage ' . $complement . ' sur cette colonie.';
            $snapshot = $context->resourceSnapshot[$resource] ?? null;
            $actualRows = $snapshot === null ? [] : [
                ['label' => 'Stock protégé maintenant', 'value' => min($snapshot['stock'], $snapshot['protectedCapacity']), 'unit' => 'unités'],
                ['label' => 'Taux de protection actif', 'value' => $context->protectedRatio($resource, $ratio) * 100, 'unit' => '%'],
            ];
            $sections[] = $this->section('Stockage et protection du pillage', [
                'Les capacités des trois rangs s’ajoutent au stockage initial. Pour ce rang, la croissance est de ' . $rankGrowth . ' % par niveau.',
                'La protection de base correspond à ' . $this->number($ratio * 100) . ' % de la capacité totale. Le seuil affiché tient compte de vos bonus actifs ; seules les ressources déjà en stock peuvent être protégées.',
                'En mission Transport, l’excédent repart avec la flotte. En mission Stationnement, ce que le dépôt ne peut pas recevoir est perdu. Les autres livraisons suivent les règles de leur mission.',
            ], $actualRows);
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
            'tactical_intelligence' => 'Améliore vos rapports d’espionnage, limite les renseignements adverses et prolonge le préavis d’attaque.',
            default => $itemDefinition['description'] ?? '',
        };
        if ($type === 'intergalactic_navigation') {
            $price = $this->catalog->researchMaterialPrerequisite($itemDefinition);
            $priceExplanation = $price === null ? [] : ['Au niveau 1, les matériaux ont la même valeur totale que « '
                . $this->catalog->getTierForUniverse($planet->solarSystem->galaxy->universe, 'technologies', $price['slug'], $price['tier'] ?? 'basic')['label']
                . ' » au niveau ' . $price['level'] . ' uniquement. La recette reste propre à la Navigation : métal pour les balises, nano pour le guidage, antimatière pour la calibration et hydrogène pour les essais. L’électricité dépend de la durée de cette recherche et du laboratoire.'];
            return ['intro' => $intro, 'scope' => $scope, 'sections' => [
                $this->section('Traversée intergalactique', [
                    'Le niveau 1 donne un accès permanent aux corridors ouverts dans cet univers. Un niveau simplement placé en file ne suffit pas.',
                    'Du niveau 2 au niveau 5, chaque niveau réduit de 25 % le temps entre les portes pour les nouvelles missions et les convois de Bourse. Les trajets locaux et le carburant restent identiques.',
                    ...$priceExplanation,
                ]),
            ]];
        }
        if (in_array($slug, ['signature_masking', 'intelligence_countermeasures', 'tactical_intelligence'], true)) {
            $sections = $this->espionageSections();
            if ($slug === 'tactical_intelligence') {
                $baseMinutes = \App\Service\Fleet\AttackDetection::warningSeconds(0, PHP_INT_MAX) / 60;
                $gainMinutes = \App\Service\Fleet\AttackDetection::warningSeconds(1, PHP_INT_MAX) / 60 - $baseMinutes;
                $sections[] = $this->section('Préavis d’attaque', [
                    'Le préavis théorique part de ' . $baseMinutes . ' min et augmente de ' . $gainMinutes . ' min par niveau acquis, quel que soit le rang. Contrairement à l’espionnage, les niveaux des trois rangs sont additionnés sans pondération.',
                    'Le préavis réel ne dépasse pas les trois quarts du temps de vol. Mettre la recherche en file ne suffit pas pour obtenir le bonus.',
                ]);
            }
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
            $sections[] = $this->section('Application', [$type === 'time_discount' ? 'La réduction de durée s’applique aux nouvelles constructions de bâtiments. Lorsqu’un niveau de recherche se termine, il peut aussi accélérer le travail restant des chantiers en cours qui prennent en charge le suivi dynamique.' : 'La réduction est calculée au lancement de chaque nouvelle construction concernée, sur les ressources facturées. Les montants sont arrondis vers le haut.', 'Le coût déjà payé n’est pas recalculé.', ($effect['targets'] ?? '') === 'ships' ? 'Les défenses et les bâtiments ne bénéficient pas de cette réduction.' : 'Les recherches, vaisseaux et défenses ne bénéficient pas de cette réduction.']);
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
        $caps = [];
        foreach (['basic' => 'Basique', 'intermediate' => 'Intermédiaire', 'superior' => 'Supérieur'] as $rank => $label) {
            $caps[] = $label . ' ' . (int) ($tierCaps[$rank] ?? 0);
        }
        $universe = $this->catalog->forUniverse($planet->solarSystem->galaxy->universe);
        $cap = min((int) $universe['limits']['max_planets'], (int) ($effect['max_planets'] ?? $universe['limits']['max_planets']));
        $limit = fn(array $ranks): int => GameCatalog::colonyLimit($ranks, $effect, $cap);
        $after = $ranks;
        $after[$itemDefinition['_tier']] = min($target, $tierCap);
        $current = $limit($ranks);
        $next = $limit($after);
        $capped = $target > $tierCap;
        return $this->section('Emplacements de colonies', [
            'Chaque niveau ajoute directement +1 emplacement de colonie.',
            'Limites : ' . implode(', ', $caps) . '. Maximum : ' . $cap . ' planètes au total, planète de départ incluse.',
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
        $effective = $defense
            ? $this->technologyEffects->groundDefenseProfile($itemDefinition, $technologies, $universe, $buildings['fortress'] ?? [])
            : $this->technologyEffects->applyToShips([$itemDefinition], $technologies, $universe)[0];
        $performance = [];
        $stats = CatalogueEffectLabels::UNIT_COMBAT;
        foreach ($stats as $key => [$label, $unit]) {
            $performance[] = [
                'label' => $label,
                'base' => (float) ($itemDefinition[$key] ?? 0),
                'effective' => (float) ($effective[$key] ?? 0),
                'unit' => $unit,
            ];
        }
        if (($itemDefinition['base_attack'] ?? 0) > 0) {
            $performance[] = [
                'label' => CatalogueEffectLabels::AVERAGE_ATTACK,
                'base' => CatalogueShipStats::averagePrimaryAttack($itemDefinition),
                'effective' => CatalogueShipStats::averagePrimaryAttack($effective),
                'unit' => 'par round',
            ];
        }
        if (isset($itemDefinition['secondary_attack'])) {
            $performance[] = [
                'label' => CatalogueShipStats::SECONDARY_ATTACK,
                'base' => (float) $itemDefinition['secondary_attack'],
                'effective' => (float) $effective['secondary_attack'],
                'unit' => 'par tir',
            ];
        }
        if (!$defense && ($itemDefinition['mobile'] ?? true)) {
            foreach (CatalogueShipStats::MOBILITY as $key => [$label, $unit, $precision]) {
                $performance[] = ['label' => $label, 'base' => (float) ($itemDefinition[$key] ?? 0),
                    'effective' => (float) ($effective[$key] ?? 0), 'unit' => $unit, 'precision' => $precision];
            }
        }
        $armed = (float) ($itemDefinition['base_attack'] ?? 0) > 0;
        $sections = [];
        $combatRows = $defense
            ? [['label' => CatalogueDefenseStats::MAIN_SHOTS, 'text' => $armed ? $effective['shots_min'] . '–' . $effective['shots_max'] . ' par round' : 'Aucun']]
            : CatalogueShipStats::armamentDetails($effective);
        if ($defense && ($extraShot = CatalogueDefenseStats::extraShotBenefit($effective)) !== null) {
            $combatRows[] = $extraShot;
        }
        $paragraphs = ['Les valeurs « Avec vos bonus » incluent vos recherches' . ($defense ? ' et le bunker de cette planète' : '') . '. Elles décrivent les capacités maximales, avant les pertes du combat.', 'Une faible signature réduit la probabilité d’être choisi comme cible. Précision et suivi sont opposés à l’esquive adverse. Le coefficient de contre multiplie ensuite la chance de toucher, qui reste comprise entre 15 % et 95 %.'];
        if (!$defense && $armed) {
            $paragraphs[] = 'L’attaque moyenne de la carte ne compte que les tirs principaux de base, avant précision et contres. La chance de tir bonus indique la probabilité d’au moins un tir bonus par tir de base.';
        }
        if (isset($itemDefinition['secondary_attack'])) {
            $paragraphs[] = 'La recherche d’armement augmente les dégâts de l’arme secondaire. Le Séquenceur de salves peut accorder des tirs bonus aux deux armes, à partir de leurs tirs de base.';
        }
        if (!$armed) {
            $paragraphs[] = 'Cette unité ne tire pas. Ses statistiques de précision et de suivi ne lui donnent pas d’arme.';
        }
        if ($defense) {
            $paragraphs[] = 'Précision, suivi et esquive sont des points de statistique, pas une chance de toucher ou d’éviter un tir.';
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
            $rebuild = $this->technologyEffects->defenseRebuildPercent($technologies['automated_defense_repair'] ?? []);
            $sections[] = $this->section('Déploiement et reconstruction', ['Installation fixe sur cette planète : elle ne peut ni voyager ni rejoindre une flotte. Chaque rang possède sa propre réserve d’unités.', 'Après le combat, la recherche Drones réparateurs reconstruit une partie des défenses détruites. Le taux ci-dessous s’applique aux unités détruites ; le nombre reconstruit est arrondi à l’entier inférieur pour chaque type et rang.'], [['label' => CatalogueDefenseStats::REBUILD, 'value' => $rebuild, 'unit' => '%']]);
        } else {
            if (($itemDefinition['mobile'] ?? true) === false) {
                $sections[] = $this->section('Installation fixe', ['Le satellite reste sur sa colonie de construction. Il ne peut être ni envoyé en mission ni transféré ; il ne dispose ni de fret ni de réservoir.']);
            } else {
                $sections[] = $this->section('Déplacement et chargement', [
                    'Le tableau distingue la base de ce rang et vos bonus actuels. La cryogénie réduit le carburant des trajets, pas celui du maintien en orbite.',
                    'Les réservoirs sont réservés au carburant. Ce que les réservoirs ne peuvent contenir prend de la place en soute et réduit le fret disponible.',
                    'Le devis tient aussi compte de la route, du vaisseau le plus lent, de la vitesse choisie et des bonus temporaires applicables à la mission.',
                ]);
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
                'La production tient compte de la position de la planète, de l’univers et des événements en cours. Elle est en pause pendant les vacances ; le stockage limite les gains crédités. Aucun entretien supplémentaire.',
                $economic['slots_per_level'].' place(s) par niveau de '.$building['label'].' du même rang. Les unités sans place sont conservées sans produire ; les places réservées ne peuvent pas être prises par une nouvelle construction.',
                ($itemDefinition['mobile'] ?? true) ? 'Le Stationnement réserve les places sur une autre de vos colonies. Les récolteurs ne produisent pas en vol et n’ont pas de soute de fret.' : 'La construction réserve une place jusqu’au déploiement local du satellite.',
                'Ces unités ne tirent pas et défendent leur colonie sans évacuation automatique. La production cesse à l’application des pertes à la clôture du combat.',
            ], [
                ['label'=>CatalogueEffectLabels::UNIT_PRODUCTION,'value'=>$this->resources->economicUnitRate($planet, $itemDefinition, $context) * 3600, 'unit'=>$economic['resource']==='hydrogen'?'H / h':'E / h'],
                ['label'=>'Places de ce rang','value'=>$state['capacity'],'unit'=>'places'],
                ['label'=>CatalogueEffectLabels::DEPLOYMENT['active'],'value'=>$state['active'],'unit'=>'unités'],
                ['label'=>CatalogueEffectLabels::DEPLOYMENT['reserved'],'value'=>$state['reserved'],'unit'=>'places'],
                ['label'=>CatalogueEffectLabels::DEPLOYMENT['inactive'],'value'=>$state['inactive'],'unit'=>'unités'],
                ...($state['waiting_reservations'] > 0 ? [[
                    'label' => CatalogueEffectLabels::DEPLOYMENT['waiting_reservations'],
                    'value' => $state['waiting_reservations'],
                    'unit' => 'places',
                ]] : []),
            ]);
        }
        $countered = $defense ? CatalogueDefenseStats::counteredShipLabels($this->catalog, $itemDefinition) : [];
        $intro = $defense
            ? ($countered ? 'Défense fixe spécialisée contre ' . implode(', ', $countered) . '. Elle peut aussi tirer sur d’autres cibles.' : 'Défense fixe.')
            : match ($itemDefinition['slug']) {
            'probe' => 'Sonde non armée pour découvrir des systèmes et espionner des planètes connues.',
            'colony_ship' => 'Vaisseau de soutien permettant de fonder une colonie ou d’accompagner une conquête.',
            'transport' => 'Vaisseau de logistique doté d’une soute pour le fret, le carburant supplémentaire et le butin.',
            'stealth_fighter' => 'Vaisseau de combat à faible signature, moins susceptible d’être choisi comme cible.',
            default => explode(' Une ', $itemDefinition['description'] ?? 'Vaisseau de combat.')[0],
        };
        return [
            'intro' => $intro,
            'scope' => $defense ? 'Défense fixe · stock par rang' : 'Vaisseau · stock par rang',
            ...($defense ? ['defense_counter_targets' => $countered] : []),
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
                $maximum = ($kind === 'technologies' ? ($definition['effect']['tier_max_levels'][$tier] ?? null) : null) ?? $definition['max_level'] ?? null;
                $result[$key] = [
                    'group' => $kind,
                    'slug' => $requirement['slug'],
                    'rank' => $tier,
                    'label' => $definition['label'],
                    'tier' => $definition['_tier_label'],
                    'required' => (int) $requirement['level'],
                    'current' => $current,
                    'met' => $current >= (int) $requirement['level'],
                    'maximum' => $maximum,
                    'unreachable' => $maximum !== null && (int) $requirement['level'] > (int) $maximum,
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
