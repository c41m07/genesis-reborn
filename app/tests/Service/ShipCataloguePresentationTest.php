<?php

namespace App\Tests\Service;

use App\Entity\{Galaxy, Planet, SolarSystem, Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{CatalogueDetails, CatalogueInsights, CatalogueProductionContext, CatalogueShipStats};
use App\Service\Combat\TechnologyEffectCalculator;
use App\Service\Fleet\MovementCalculator;
use App\Service\Queue\OperationCalculator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ShipCataloguePresentationTest extends KernelTestCase
{
    public function testShipCardsAndSheetsFollowEveryRankAndKeepOrbitFuelSeparate(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $details = $container->get(CatalogueDetails::class);
        $insights = $container->get(CatalogueInsights::class);
        $effects = $container->get(TechnologyEffectCalculator::class);
        $movement = new MovementCalculator();
        $universe = new Universe();
        $universe->slug = 'omega-1';
        $universe->name = 'Univers de contrôle du chantier';
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $planet = new Planet();
        $planet->id = 1;
        $planet->solarSystem = $system;
        $planet->position = 5;
        $context = new CatalogueProductionContext($planet, false, 1, []);
        $levels = array_fill_keys(['vector_propulsion', 'cryogenic_reserves', 'modular_cargo_bays', 'weapons_engineering', 'rapid_fire_cycle'], [
            'basic' => 25, 'intermediate' => 25, 'superior' => 25,
        ]);
        $config = $catalog->forUniverse($universe);
        $ships = 0;
        foreach ($config['catalog']['ships'] as $entry) {
            foreach (GameCatalog::availableTiers($entry) as $rank) {
                ++$ships;
                $definition = $catalog->withTier($entry, $rank);
                $stats = $effects->applyToShips([$definition], $levels, $universe)[0];
                $info = $details->describe($definition, 'ships', 1, $planet, [], $levels, $context);
                $card = $insights->benefits($definition, 'ships', 1, $planet, [], $levels, $context);
                $cardRows = array_column($card, null, 'label');
                $sheet = array_column($info['performance'], null, 'label');
                foreach (CatalogueShipStats::MOBILITY as $field => [$label, $unit]) {
                    if (($definition['mobile'] ?? true) === false) {
                        self::assertArrayNotHasKey($label, $cardRows);
                        self::assertArrayNotHasKey($label, $sheet);
                        continue;
                    }
                    self::assertSame($unit, $cardRows[$label]['unit']);
                    self::assertSame($unit, $sheet[$label]['unit']);
                    self::assertEqualsWithDelta($definition[$field], $sheet[$label]['base'], 1e-10);
                    self::assertEqualsWithDelta($stats[$field], $sheet[$label]['effective'], 1e-10);
                    self::assertEqualsWithDelta($sheet[$label]['effective'], $cardRows[$label]['value'], 1e-10);
                }
                if ($definition['mobile'] ?? true) {
                    $quote = $movement->quoteDistances(7, 13, false, [$stats + ['quantity' => 1]], 1, 1, 'proportional', 1);
                    self::assertEqualsWithDelta(
                        7 * $cardRows['Carburant dans le système']['value'] + 13 * $cardRows['Carburant entre systèmes']['value'],
                        $quote['one_way_fuel'],
                        1e-9,
                    );
                    self::assertEqualsWithDelta($definition['fuel_orbit'], $quote['orbit_fuel'], 1e-10);
                }
                self::assertEqualsWithDelta($stats['base_attack'], $cardRows[CatalogueShipStats::PRIMARY_ATTACK]['value'], 1e-10);
                if (isset($definition['secondary_attack'])) {
                    self::assertEqualsWithDelta($stats['secondary_attack'], $cardRows[CatalogueShipStats::SECONDARY_ATTACK]['value'], 1e-10);
                    self::assertSame('Vaisseaux légers', $cardRows['Cibles secondaires']['text']);
                }

                $sections = array_column($info['sections'], 'rows', 'title');
                foreach ($sections['Comportement en combat'] as $row) {
                    self::assertEquals($row['text'] ?? $row['value'], $cardRows[$row['label']]['text'] ?? $cardRows[$row['label']]['value']);
                }

                if ($entry['slug'] === 'destroyer' && $rank === 'intermediate') {
                    $quote = $container->get(OperationCalculator::class)->calculate($definition, 'ships', 1, 1, [], $config, $levels);
                    $twig = $container->get('twig');
                    $contextData = [
                        'group' => 'ships', 'd' => $definition, 'planet' => $planet, 'resources' => [],
                        'card' => ['tier' => $rank, 'maximum' => false, 'quantity' => 0, 'failures' => [],
                            'details' => $info, 'benefits' => $card, 'filter_category' => 'escort'] + $quote,
                    ];
                    $sheetHtml = $twig->render('ui/catalogue_info.html.twig', $contextData);
                    $cardHtml = $twig->render('ui/catalogue_benefits.html.twig', $contextData);
                    foreach ([CatalogueShipStats::PRIMARY_ATTACK, CatalogueShipStats::SECONDARY_ATTACK, CatalogueShipStats::EXTRA_SHOT_CHANCE, 'Cibles secondaires', 'Carburant entre systèmes', 'Vitesse intersystème'] as $text) {
                        self::assertStringContainsString($text, $sheetHtml);
                        self::assertStringContainsString($text, $cardHtml);
                    }
                    $mini = $twig->render('ui/core_construction_benefit.html.twig', $contextData);
                    self::assertStringContainsString('Attaque moyenne', $mini);
                    self::assertStringContainsString('Arme principale, avant précision', $mini);
                }
            }
        }
        self::assertSame(48, $ships);
    }

    public function testIndependentBonusesAreShownAsChanceOfAtLeastOneExtraShot(): void
    {
        $rows = array_column(CatalogueShipStats::armamentDetails([
            'base_attack' => 1, 'shots_min' => 1, 'extra_shot_chances' => [.2, .5],
            'secondary_attack' => 1, 'secondary_shots_min' => 2, 'secondary_target_category' => 'heavy',
        ]), null, 'label');
        self::assertEqualsWithDelta(60.0, $rows[CatalogueShipStats::EXTRA_SHOT_CHANCE]['value'], 1e-10);
        self::assertSame('2–2', $rows['Tirs secondaires par round']['text']);
        self::assertSame('Vaisseaux lourds', $rows['Cibles secondaires']['text']);
    }
}
