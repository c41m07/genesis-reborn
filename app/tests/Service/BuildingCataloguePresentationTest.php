<?php

namespace App\Tests\Service;

use App\Entity\{Galaxy, Planet, SolarSystem, Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{CatalogueDetails, CatalogueInsights, CatalogueProductionContext, EconomicUnitCapacity, ResourceService};
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BuildingCataloguePresentationTest extends KernelTestCase
{
    private function planet(): Planet
    {
        $universe = new Universe();
        $universe->slug = 'omega-1';
        $universe->name = 'Bâtiments';
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $planet = new Planet();
        $planet->id = 847;
        $planet->position = 5;
        $planet->solarSystem = $system;

        return $planet;
    }

    public function testOnlyProductionRanksUseTheNewFiftyLevelCap(): void
    {
        $catalog = self::getContainer()->get(GameCatalog::class);
        $producers = [];
        foreach ($catalog->all('buildings') as $slug => $base) {
            if (!isset($base['production_resource'])) {
                continue;
            }
            $producers[] = $slug;
            foreach (['basic', 'intermediate'] as $tier) {
                self::assertSame(50, $catalog->withTier($base, $tier)['max_level'], $slug.'/'.$tier);
            }
            self::assertArrayNotHasKey('max_level', $catalog->withTier($base, 'superior'));
        }
        self::assertEqualsCanonicalizing(['power_plant', 'mine_metal', 'mine_nano', 'mine_antimatter', 'mine_hydrogen'], $producers);
    }

    public function testThe39BuildingRanksExposeTheirEffectsAndThreeStates(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $insights = $container->get(CatalogueInsights::class);
        $twig = $container->get('twig');
        $planet = $this->planet();
        $context = new CatalogueProductionContext($planet, false, 1, []);
        $expected = [
            'power_plant' => 2, 'mine_hydrogen' => 3, 'mine_antimatter' => 3, 'mine_metal' => 2, 'mine_nano' => 2,
            'storage_metal' => 2, 'storage_nano' => 2, 'storage_hydrogen' => 2, 'storage_electricity' => 2, 'storage_antimatter' => 2,
            'lab' => 1, 'shipyard' => 1, 'fortress' => 1,
        ];
        $count = 0;
        foreach ($catalog->forUniverse($planet->solarSystem->galaxy->universe)['catalog']['buildings'] as $slug => $base) {
            foreach (GameCatalog::availableTiers($base) as $tier) {
                ++$count;
                $definition = $catalog->withTier($base, $tier);
                $acquired = [$slug => [$tier => 1]];
                $queued = [$slug => [$tier => 2]];
                $projection = $insights->buildingProjection($definition, $planet, $acquired, $queued, 3, $context);
                $benefits = $insights->benefits($definition, 'buildings', 3, $planet, $queued, [], $context);
                $case = $slug.'/'.$tier;
                self::assertTrue($projection['has_queue'], $case);
                self::assertCount($expected[$slug], $projection['rows'], $case);
                self::assertSame(array_column($benefits, 'label'), array_column($projection['rows'], 'label'), $case);
                self::assertSame(array_column($benefits, 'before'), array_column($projection['rows'], 'after_queue'), $case);
                self::assertSame(array_column($benefits, 'after'), array_column($projection['rows'], 'after_target'), $case);
                $html = $twig->render('ui/core_catalogue_gain.html.twig', [
                    'maximumPending' => false, 'd' => $definition,
                    'card' => ['maximum' => false, 'target' => 3, 'benefits' => $benefits],
                ]);
                $labels = array_map(static fn (array $row): string => $row['short_label'] ?? $row['label'], $benefits);
                self::assertSame($labels, array_column($projection['rows'], 'short_label'), $case);
                if ($slug === 'lab' || $slug === 'shipyard') {
                    self::assertSame([$slug === 'lab' ? 'Durée réduite : recherches' : 'Durée réduite : vaisseaux'], $labels);
                    self::assertEquals(89.5, $projection['limits'][0]['before']);
                }
                self::assertSame($expected[$slug], substr_count($html, 'core-catalogue-gain-label'), $case);
            }
        }
        self::assertSame(39, $count);
    }

    public function testCivilCapacityIsFromTheSelectedRankAndUsesTheOperationalCalculator(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $insights = $container->get(CatalogueInsights::class);
        $capacity = $container->get(EconomicUnitCapacity::class);
        $planet = $this->planet();
        $context = new CatalogueProductionContext($planet, false, 1, []);
        foreach ([
            ['power_plant', 'solar_satellite', 'Places de satellites'],
            ['mine_hydrogen', 'hydrogen_collector', 'Places de récolteurs'],
        ] as [$slug, $ship, $label]) {
            foreach (GameCatalog::TIERS as $tier) {
                $definition = $catalog->withTier($catalog->get('buildings', $slug), $tier);
                $installed = [$slug => array_replace(array_fill_keys(GameCatalog::TIERS, 8), [$tier => 2])];
                $withOrder = [$slug => array_replace($installed[$slug], [$tier => 3])];
                $before = $capacity->state($planet, $installed, [])[$ship][$tier]['capacity'];
                $after = $capacity->state($planet, $withOrder, [])[$ship][$tier]['capacity'];
                $rows = array_column($insights->benefits($definition, 'buildings', 3, $planet, $installed, [], $context), null, 'label');
                self::assertSame($before, $rows[$label]['before']);
                self::assertSame($after, $rows[$label]['after']);
            }
        }
    }

    public function testRatesAndProtectionReuseTheCurrentSnapshotWithoutPretendingAQueuedLevelIsInstalled(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $insights = $container->get(CatalogueInsights::class);
        $details = $container->get(CatalogueDetails::class);
        $resources = $container->get(ResourceService::class);
        $planet = $this->planet();
        $levels = ['storage_metal' => ['basic' => 1], 'mine_metal' => ['basic' => 5]];
        $capacity = $resources->capacity($planet, 'metal', $levels);
        // Relevé synthétique d’une mine à plein dépôt et d’une protection temporairement doublée.
        $context = new CatalogueProductionContext($planet, false, 1, [], ['metal' => [
            'rate' => 0.0, 'capacity' => $capacity, 'protectedCapacity' => $capacity * .2, 'stock' => $capacity,
            'sources' => ['mine_metal' => 0.0], 'productionInputs' => ['electricity' => ['actual' => 0.0]],
        ]]);
        $storage = $catalog->withTier($catalog->get('buildings', 'storage_metal'), 'basic');
        $projection = $insights->buildingProjection($storage, $planet, $levels, ['storage_metal' => ['basic' => 2]], 3, $context);
        [$stored, $protected] = $projection['rows'];
        self::assertSame($capacity, $stored['acquired']);
        foreach (['acquired', 'after_queue', 'after_target'] as $stage) {
            self::assertEqualsWithDelta($stored[$stage] * .2, $protected[$stage], 1e-8);
        }
        $sections = array_column($details->describe($storage, 'buildings', 3, $planet, $levels, [], $context)['sections'], null, 'title');
        self::assertEqualsWithDelta($capacity * .2, $sections['Stockage et protection du pillage']['rows'][0]['value'], 1e-8);

        $mine = $catalog->withTier($catalog->get('buildings', 'mine_metal'), 'basic');
        $sections = array_column($details->describe($mine, 'buildings', 6, $planet, $levels, [], $context)['sections'], null, 'title');
        self::assertSame([0.0, 0.0, 0.0], array_column($sections['Débits actuels']['rows'], 'value'));
        $nominal = $insights->buildingProjection($mine, $planet, $levels, [], 6, $context)['rows'][0];
        self::assertGreaterThan(0, $nominal['acquired']);
        self::assertGreaterThan($nominal['acquired'], $nominal['after_target']);
    }
}
