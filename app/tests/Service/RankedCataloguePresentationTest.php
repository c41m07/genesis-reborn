<?php

namespace App\Tests\Service;

use App\Entity\{Galaxy, Planet, SolarSystem, Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{CatalogueDetails, CatalogueInsights, CatalogueProductionContext};
use App\Service\Combat\CombatUnitFactory;
use App\Service\Queue\OperationCalculator;
use App\Service\Wiki\WikiManual;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RankedCataloguePresentationTest extends KernelTestCase
{
    public function testTheWholeRankedCatalogueUsesTheSameProfilesAndQuotes(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $details = $container->get(CatalogueDetails::class);
        $insights = $container->get(CatalogueInsights::class);
        $factory = $container->get(CombatUnitFactory::class);
        $calculator = $container->get(OperationCalculator::class);
        $universe = new Universe();
        $universe->slug = 'omega-1';
        $universe->gameSettings = [
            'features' => [Universe::NAVIGATION => true],
            'catalog_overrides' => ['ships' => ['fighter' => ['precision' => 88]]],
        ];
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $planet = new Planet();
        $planet->id = 1;
        $planet->solarSystem = $system;
        $planet->position = 5;
        $context = new CatalogueProductionContext($planet, false, 1, []);
        $levels = ['fortress' => ['basic' => 8, 'intermediate' => 8, 'superior' => 1], 'lab' => ['basic' => 10]];
        $tech = [
            'cryogenic_reserves' => ['basic' => 25, 'intermediate' => 25, 'superior' => 25],
            'automated_defense_repair' => ['basic' => 25, 'intermediate' => 25],
            'structural_armor' => ['basic' => 25, 'intermediate' => 25],
            'shield_harmonics' => ['basic' => 25, 'intermediate' => 25],
        ];
        $config = $catalog->forUniverse($universe);
        $count = 0;
        foreach ($config['catalog'] as $group => $entries) {
            foreach ($entries as $slug => $base) {
                foreach (GameCatalog::availableTiers($base) as $tier) {
                    self::assertTrue($catalog->isAvailable($base));
                    $definition = $catalog->withTier($base, $tier);
                    $info = $details->describe($definition, $group, 1, $planet, $levels, $tech, $context);
                    self::assertNotEmpty($info['intro'], "$group/$slug/$tier");
                    self::assertNotEmpty($info['sections'], "$group/$slug/$tier");
                    $quote = $calculator->calculate($definition, $group, 1, 1, $levels, $config, $tech);
                    $order = $calculator->calculateQueuePlan($definition, $group, 1, 1, $levels, $config, $tech);
                    self::assertSame($order['costs'], $quote['costs']);
                    self::assertSame($order['duration'], $quote['duration']);
                    $count++;
                    if (in_array($group, ['ships', 'defenses'], true)) {
                        $benefits = $insights->benefits($definition, $group, 1, $planet, $levels, $tech, $context);
                        $rows = [...$info['performance'], ...array_merge(...array_column($info['sections'], 'rows'))];
                        $sheet = array_column($rows, null, 'label');
                        foreach ($benefits as $benefit) {
                            if (isset($benefit['label'])) {
                                self::assertArrayHasKey($benefit['label'], $sheet, "$group/$slug/$tier");
                            }
                            if (isset($benefit['summary']) && $benefit['value'] > 0) {
                                $summary = $benefit['summary'];
                                self::assertSame($summary['value'], $sheet[$summary['label']]['effective']);
                                self::assertSame($summary['unit'], $sheet[$summary['label']]['unit']);
                            }
                        }
                    }

                    if ($group === 'ships' && ($definition['mobile'] ?? true)) {
                        $stats = array_column($info['performance'], null, 'label');
                        foreach (['Carburant local' => 'fuel_travel_system', 'Carburant intersystème' => 'fuel_travel_galaxy'] as $label => $field) {
                            self::assertEqualsWithDelta($definition[$field] * .5, $stats[$label]['effective'], 1e-10);
                        }
                        self::assertSame($stats['Carburant en orbite']['base'], $stats['Carburant en orbite']['effective']);
                    } elseif ($group === 'defenses') {
                        $effective = $factory->defense($universe, $slug, $tier, $tech, $levels['fortress']);
                        $stats = array_column($info['performance'], null, 'label');
                        $card = array_column($insights->benefits($definition, $group, 1, $planet, $levels, $tech), null, 'label');
                        self::assertEqualsWithDelta($effective['hp'], $stats['Structure']['effective'], 1e-10);
                        self::assertEqualsWithDelta($effective['hp'], $card['Structure']['value'], 1e-10);
                        self::assertEqualsWithDelta($effective['shield'], $card['Bouclier']['value'], 1e-10);
                        self::assertEqualsWithDelta(20.8, $card['Défenses reconstruites']['value'], 1e-10);
                        $deployment = array_column($info['sections'], null, 'title')['Déploiement et reconstruction'];
                        self::assertEqualsWithDelta(20.8, $deployment['rows'][0]['value'], 1e-10);
                    }
                }
            }
        }
        self::assertSame(157, $count);

        $fighter = $catalog->getTierForUniverse($universe, 'ships', 'fighter', 'intermediate');
        $info = $details->describe($fighter, 'ships', 1, $planet, $levels, $tech, $context);
        $quote = $calculator->calculate($fighter, 'ships', 1, 1, $levels, $config, $tech);
        $twig = $container->get('twig');
        $html = $twig->render('ui/catalogue_info.html.twig', [
            'group' => 'ships', 'd' => $fighter, 'planet' => $planet, 'resources' => [],
            'card' => ['details' => $info, 'tier' => 'intermediate', 'maximum' => false, 'quantity' => 0, 'failures' => []] + $quote,
        ]);
        self::assertStringContainsString('Coût pour une unité de ce rang', $html);
        self::assertStringContainsString('Carburant local', $html);
        self::assertStringContainsString('Base du rang', $html);

        $wiki = $container->get(WikiManual::class);
        self::assertContains('calcul-production', array_column($wiki->search('Barème de référence des bâtiments'), 'id'));
        self::assertContains('calcul-combat', array_column($wiki->search('20,8 %'), 'id'));
    }
}
