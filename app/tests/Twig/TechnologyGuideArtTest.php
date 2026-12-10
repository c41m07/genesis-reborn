<?php

namespace App\Tests\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class TechnologyGuideArtTest extends KernelTestCase
{
    public function testEveryIndexedRankHasBothWebpPreviewsAndItsOriginal(): void
    {
        $app = dirname(__DIR__, 2);
        $catalog = $app.'/public/images/catalog/';
        $previews = require $app.'/config/guide-thumbnails.php';
        $originals = [];
        foreach (glob($catalog.'*/*__{basic,intermediate,superior}.webp', GLOB_BRACE) as $path) {
            $key = basename(dirname($path)).'/'.pathinfo($path, PATHINFO_FILENAME);
            $originals[] = $key;
            [$sourceWidth, $sourceHeight] = getimagesize($path);
            $widths = $key === 'buildings/lab__intermediate' ? [112, 336, 384, 768] : [112, 336];
            foreach ($widths as $width) {
                $filename = $catalog.'guide/'.$key.'-'.$width.'.webp';
                self::assertFileExists($filename);
                $size = getimagesize($filename);
                self::assertSame([$width, (int) round($width * $sourceHeight / $sourceWidth), IMAGETYPE_WEBP], array_slice($size, 0, 3), $filename);
            }
        }
        sort($originals);
        self::assertNotEmpty($originals);
        self::assertSame($originals, array_keys($previews));
    }

    public function testPublishedCustomArtworkAndAnUnindexedItemKeepTheirOriginalUrls(): void
    {
        self::bootKernel();
        $items = [];
        foreach (['lab' => 'images/catalog/buildings/lab__superior.webp', 'future_lab' => null] as $slug => $artwork) {
            $items[] = [
                'group' => 'buildings', 'slug' => $slug, 'tier' => 'basic', 'level' => 0,
                'key' => 'buildings:'.$slug.':basic', 'definition' => ['label' => $slug, 'artwork' => $artwork],
                'parents' => [], 'prerequisites' => [], 'recommendation' => ['state' => 'prerequisites_met'],
                'available' => true, 'acquired' => false,
            ];
        }
        $html = self::getContainer()->get('twig')->render('ui/technology_tree.html.twig', [
            'planet' => ['id' => 1], 'membership' => ['id' => 1], 'technology_tree' => [$items],
            'guide_thumbnails' => ['buildings/lab__basic' => true],
        ]);
        $guide = new Crawler($html);
        foreach (['lab' => 'lab__superior', 'future_lab' => 'future_lab__basic'] as $slug => $original) {
            $node = $guide->filter('#tech-buildings-'.$slug.'-basic');
            $script = $node->filter('template img');
            $native = $node->filter('noscript img');
            self::assertSame('/images/catalog/buildings/'.$original.'.webp', $script->attr('src'));
            self::assertSame($script->attr('src'), $native->attr('src'));
            self::assertNull($script->attr('srcset'));
            self::assertStringEndsWith('#item-'.$slug.'-basic', $node->filter('.tech-node-open')->attr('href'));
        }
    }
}
