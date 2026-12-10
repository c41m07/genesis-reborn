<?php

namespace App\Tests\Service;

use App\Entity\{Galaxy, Planet, SolarSystem, Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{CatalogueDefenseStats, CatalogueDetails, CatalogueInsights};
use App\Service\Combat\{CombatSimulator, CombatUnitFactory, TechnologyEffectCalculator};
use App\Service\Queue\OperationCalculator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DefenseCataloguePresentationTest extends KernelTestCase
{
    public function testTheTwelveCardsAndSheetsFollowTheEffectiveDefenseProfiles(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $factory = $container->get(CombatUnitFactory::class);
        $simulator = $container->get(CombatSimulator::class);
        $techEffects = $container->get(TechnologyEffectCalculator::class);
        $insights = $container->get(CatalogueInsights::class);
        $details = $container->get(CatalogueDetails::class);
        $quotes = $container->get(OperationCalculator::class);
        $twig = $container->get('twig');

        $expectedCounters = [
            'ground_turret_anti_light' => ['interceptor', 'fighter', 'heavy_fighter', 'stealth_fighter'],
            'ground_turret_anti_escort' => ['corvette', 'frigate', 'destroyer'],
            'ground_turret_anti_heavy' => ['cruiser', 'battleship'],
            'ground_turret_anti_capital' => ['capital'],
        ];
        $levelsWithBonus = ['fortress' => ['basic' => 9, 'intermediate' => 7, 'superior' => 4]];
        $techWithBonus = array_fill_keys(['structural_armor', 'shield_harmonics', 'signature_reduction', 'evasive_navigation',
            'weapons_engineering', 'weapon_calibration', 'target_acquisition', 'automated_defense_repair', 'rapid_fire_cycle'],
            ['basic' => 8, 'intermediate' => 11, 'superior' => 7]);

        $universe = new Universe();
        $universe->slug = 'omega-1';
        $universe->gameSettings = ['catalog_overrides' => ['technologies' => [
            'rapid_fire_cycle' => ['effect' => ['targets' => 'all_combat_units']],
        ]]];
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $planet = new Planet();
        $planet->id = 1;
        $planet->solarSystem = $system;
        $planet->position = 5;

        $counters = $catalog->all('combat_modifiers')['modifiers'];
        $count = 0;
        foreach ($expectedCounters as $slug => $expected) {
            foreach (GameCatalog::TIERS as $rank) {
                $def = $catalog->getTierForUniverse($universe, 'defenses', $slug, $rank);
                $tested = [];
                foreach ($catalog->all('ships') as $ship => $_) {
                    if ($simulator->counterMultiplier($def, ['slug' => $ship], $counters) > 1.0) {
                        $tested[] = $ship;
                    }
                }
                self::assertEqualsCanonicalizing($expected, $tested);
                foreach ([[[], []], [$levelsWithBonus, $techWithBonus]] as [$levels, $tech]) {
                    $profile = $factory->defense($universe, $slug, $rank, $tech, $levels['fortress'] ?? []);
                    $benefits = $insights->benefits($def, 'defenses', 1, $planet, $levels, $tech);
                    $info = $details->describe($def, 'defenses', 1, $planet, $levels, $tech);
                    $card = array_column(array_map(static fn (array $row): array => isset($row['display_label'])
                        ? array_replace($row, ['label' => $row['display_label']]) : $row,
                        $benefits), null, 'label');
                    $sheet = array_column($info['performance'], null, 'label');
                    foreach (CatalogueDefenseStats::PERFORMANCE as $key => [$label, $unit]) {
                        self::assertEqualsWithDelta($profile[$key], $card[$label]['value'], 1e-10);
                        self::assertEqualsWithDelta($profile[$key], $sheet[$label]['effective'], 1e-10);
                        self::assertSame((float) $def[$key], $sheet[$label]['base']);
                        self::assertSame($unit, $card[$label]['unit']);
                        self::assertSame($unit, $sheet[$label]['unit']);
                    }
                    $sections = array_column($info['sections'], null, 'title');
                    $combatRows = array_column($sections['Comportement en combat']['rows'], null, 'label');
                    $rebuild = $techEffects->defenseRebuildPercent($tech['automated_defense_repair'] ?? []);
                    self::assertSame($rebuild, $card[CatalogueDefenseStats::REBUILD]['value']);
                    self::assertSame($rebuild, $sections['Déploiement et reconstruction']['rows'][0]['value']);
                    self::assertSame($card[CatalogueDefenseStats::MAIN_SHOTS]['text'], $combatRows[CatalogueDefenseStats::MAIN_SHOTS]['text']);
                    if ($tech !== []) {
                        self::assertGreaterThan($def['hp'], $profile['hp']);
                        self::assertGreaterThan($def['shield'], $profile['shield']);
                        self::assertSame($card['Chance de tir supplémentaire']['value'], $combatRows['Chance de tir supplémentaire']['value']);
                    } else {
                        self::assertArrayNotHasKey('Chance de tir supplémentaire', $card);
                    }
                    self::assertSame($def['countered_ship_labels'], $info['defense_counter_targets']);
                    self::assertStringContainsString('peut aussi tirer sur d’autres cibles', $info['intro']);

                    $page = ['group' => 'defenses', 'd' => $def, 'planet' => $planet, 'resources' => [], 'show_locked_items' => false,
                        'card' => ['details' => $info, 'benefits' => $benefits, 'tier' => $rank,
                            'maximum' => false, 'quantity' => 0, 'failures' => [], 'target' => 1]
                            + $quotes->calculate($def, 'defenses', 1, 1, $levels, $catalog->forUniverse($universe), $tech)];
                    $renderedCard = $twig->render('ui/catalogue_benefits.html.twig', $page);
                    $renderedSheet = $twig->render('ui/catalogue_info.html.twig', $page);
                    foreach (['Structure maximale', 'Bouclier maximal', 'Suivi de cible', CatalogueDefenseStats::REBUILD] as $label) {
                        self::assertStringContainsString($label, $renderedCard);
                        self::assertStringContainsString($label, $renderedSheet);
                    }
                }
                ++$count;
            }
        }
        self::assertSame(12, $count);
    }
}
