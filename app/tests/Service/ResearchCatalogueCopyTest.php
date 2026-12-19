<?php

namespace App\Tests\Service;

use App\Entity\{Galaxy, Planet, SolarSystem, Universe};
use App\Service\Catalog\GameCatalog;
use App\Service\Colony\{CatalogueDetails, CatalogueInsights};
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ResearchCatalogueCopyTest extends KernelTestCase
{
    public function testHelpMatchesTheResearchBalanceAndPreservesExceptions(): void
    {
        self::bootKernel();
        $catalog = self::getContainer()->get(GameCatalog::class);
        $service = self::getContainer()->get(CatalogueDetails::class);
        $universe = new Universe();
        $universe->slug = 'omega-1';
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $planet = new Planet();
        $planet->solarSystem = $system;
        $planet->position = 5;

        $sections = static function (string $slug, string $rank) use ($catalog, $service, $planet, $universe): array {
            $definition = $catalog->getTierForUniverse($universe, 'technologies', $slug, $rank);
            $result = $service->describe($definition, 'technologies', 1, $planet, [], []);
            return array_map(static fn (array $paragraphs): string => implode(' ', $paragraphs), array_column($result['sections'], 'paragraphs', 'title'));
        };

        $support = $sections('engineering_foundations', 'intermediate');
        self::assertStringContainsString('20 / 32 / 48', $support['Progression des rangs']);
        self::assertStringContainsString('100 % du prix du seul niveau requis', $support['Prix en matériaux']);
        self::assertStringContainsString('+12 % par niveau du niveau 6 au 25', $support['Prix en matériaux']);
        self::assertStringContainsString('+8 % par niveau du niveau 6 au 25', $support['Durée de recherche']);

        $cryo = $sections('cryogenic_reserves', 'superior');
        self::assertStringContainsString('+0,6 / +1,4 / +4 points de capacité et 0 / 0,4 / 1,6 points', $cryo['Progression des rangs']);
        self::assertStringContainsString('+150 % de réservoir et −50 % de consommation en trajet, hors orbite', $cryo['Progression des rangs']);
        self::assertStringContainsString('+25 % par niveau du niveau 16 au 25', $cryo['Prix en matériaux']);

        self::assertStringContainsString('1, 1,25 et 1,5625', $sections('signature_masking', 'superior')['Progression des rangs']);
        $colonization = $sections('colonial_expansion', 'basic');
        self::assertStringContainsString('Chaque niveau acquis ajoute une place', $colonization['Progression des rangs']);
        self::assertStringContainsString('+35 % par niveau du niveau 2 au 5', $colonization['Prix en matériaux']);
        self::assertStringNotContainsString('du niveau 6', $colonization['Prix en matériaux']);
        self::assertStringContainsString('niveau 5 uniquement', $sections('intergalactic_navigation', 'basic')['Traversée intergalactique']);
        self::assertStringContainsString('5 min par niveau acquis', $sections('tactical_intelligence', 'superior')['Préavis d’attaque']);
        self::assertStringContainsString('trois quarts du temps de vol', $sections('tactical_intelligence', 'superior')['Préavis d’attaque']);
        self::assertStringContainsString('accélérer le travail restant', $support['Application']);
    }
    public function testEveryResearchRankRendersEveryExpectedEffectOnTheCardAndTheSheet(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(GameCatalog::class);
        $insights = $container->get(CatalogueInsights::class);
        $twig = $container->get('twig');
        $universe = new Universe();
        $universe->slug = 'omega-1';
        $galaxy = new Galaxy();
        $galaxy->universe = $universe;
        $system = new SolarSystem();
        $system->galaxy = $galaxy;
        $planet = new Planet();
        $planet->solarSystem = $system;
        $planet->position = 5;

        $expectedLabels = [
            'engineering_foundations' => ['Durée réduite : bâtiments'],
            'nanomaterial_synthesis' => ['Coût réduit : bâtiments'],
            'naval_engineering' => ['Coût réduit : vaisseaux'],
            'vector_propulsion' => ['Vitesse locale', 'Vitesse intersystème'],
            'cryogenic_reserves' => ['Réservoir d’hydrogène', 'Économie de carburant en trajet'],
            'tactical_intelligence' => ['Score de vos sondes', 'Score des sondes adverses', 'Préavis d’attaque'],
            'modular_cargo_bays' => ['Capacité de fret'],
            'evasive_navigation' => ['Esquive'],
            'shield_harmonics' => ['Bouclier'],
            'structural_armor' => ['Structure'],
            'signature_reduction' => ['Signature'],
            'target_acquisition' => ['Suivi de cible'],
            'weapon_calibration' => ['Précision'],
            'weapons_engineering' => ['Dégâts des armes'],
            'rapid_fire_cycle' => ['Chance de tir bonus'],
            'automated_defense_repair' => ['Défenses reconstruites'],
            'colonial_expansion' => ['Limite de planètes'],
            'signature_masking' => ['Détection de vos sondes'],
            'intelligence_countermeasures' => ['Détection des sondes adverses'],
            'intergalactic_navigation' => ['Corridors ouverts'],
        ];
        $count = 0;
        foreach ($catalog->all('technologies') as $slug => $base) {
            foreach (GameCatalog::availableTiers($base) as $tier) {
                $d = $catalog->withTier($base, $tier);
                $levels = [$slug => [$tier => 0]];
                $benefits = $insights->benefits($d, 'technologies', 1, $planet, [], $levels);
                $expected = $expectedLabels[$slug];
                $basicCryogenics = $slug === 'cryogenic_reserves' && $tier === 'basic';
                if ($basicCryogenics) {
                    $expected = ['Réservoir d’hydrogène'];
                }
                self::assertCount(count($expected), $benefits, $slug.'/'.$tier);
                $ui = ['d' => $d, 'maximumPending' => false,
                    'card' => ['maximum' => false, 'target' => 1, 'benefits' => $benefits]];
                $html = $twig->render('ui/core_catalogue_gain.html.twig', $ui);
                self::assertSame(count($benefits), substr_count($html, 'class="core-catalogue-gain-label"'), $slug.'/'.$tier);
                $projection = $insights->researchProjection($d, $planet, $levels, [], 1);

                $labels = array_map(static fn (array $row): string => $row['short_label'] ?? $row['label'], $benefits);
                self::assertSame($expected, $labels, $slug.'/'.$tier);
                $projectionLabels = $basicCryogenics ? $expectedLabels['cryogenic_reserves'] : $labels;
                self::assertSame($projectionLabels, array_column($projection['rows'], 'short_label'), $slug.'/'.$tier);
                if ($slug === 'cryogenic_reserves') {
                    self::assertEquals([150, 50], array_column($projection['limits'], 'before'));
                    $gains = ['basic' => [0.6], 'intermediate' => [1.4, 0.4], 'superior' => [4.0, 1.6]];
                    foreach ($gains[$tier] as $index => $gain) {
                        self::assertEqualsWithDelta($gain, $benefits[$index]['after'], 1e-10);
                    }
                }
                $sheet = $twig->render('ui/catalogue_level_projection.html.twig', ['projection' => $projection]);
                foreach ($labels as $label) {
                    self::assertStringContainsString('>'.htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>', $html);
                    self::assertStringContainsString('>'.htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</th>', $sheet);
                }

                if ($slug === 'vector_propulsion') {
                    self::assertSame(['Vitesse locale', 'Vitesse intersystème'], array_column($benefits, 'label'));
                    $ship = $catalog->getTierForUniverse($universe, 'ships', 'fighter', $tier);
                    $actual = $container->get(\App\Service\Combat\TechnologyEffectCalculator::class)
                        ->applyToShips([$ship], [$slug => [$tier => 1]], $universe)[0];
                    foreach (['speed_system', 'speed_galaxy'] as $index => $key) {
                        self::assertEqualsWithDelta(100 * ($actual[$key] / $ship[$key] - 1), $benefits[$index]['after'], 1e-8);
                    }
                }
                $count++;
            }
        }
        self::assertSame(58, $count);
    }

    public function testWikiAndRenderedProjectionHaveTheSamePublishedReference(): void
    {
        self::bootKernel();
        $wiki = self::getContainer()->get(\App\Service\Wiki\WikiManual::class);
        $chapter = $wiki->chapter('calcul-progression');
        $reference = array_column($chapter['calculations'], null, 'title')['Barème de référence des recherches'];
        self::assertStringContainsString('100 %', $reference['explanation']);
        self::assertStringContainsString('20 × B + 32 × I + 48 × S', $reference['formula']);
        self::assertStringContainsString('capacité ×2,5 et consommation en trajet −50 %', $reference['example']);
        self::assertStringContainsString('consommation en trajet −50 %', implode(' ', $wiki->chapter('calcul-voyage')['paragraphs']));
        self::assertContains('calcul-progression', array_column($wiki->search('Barème de référence des recherches'), 'id'));
        self::assertContains('calcul-voyage', array_column($wiki->search('consommation en trajet −50 %'), 'id'));

        $twig = self::getContainer()->get('twig');
        $html = $twig->render('ui/catalogue_level_projection.html.twig', ['projection' => [
            'has_queue' => true, 'target' => 7,
            'rows' => [['label' => 'Précision', 'unit' => '%', 'acquired' => 0.48, 'after_queue' => 0.72, 'after_target' => 0.84]],
        ]]);
        self::assertMatchesRegularExpression('/Acquis.*Après la file.*Après le niveau 7/s', $html);
        self::assertMatchesRegularExpression('/0,48 %.*0,72 %.*0,84 %/s', $html);
    }
}
