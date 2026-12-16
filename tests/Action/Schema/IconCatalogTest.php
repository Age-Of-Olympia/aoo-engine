<?php

namespace Tests\Action\Schema;

use App\Service\Action\IconCatalog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('action-schema')]
final class IconCatalogTest extends TestCase
{
    public function testListsAndValidatesBundledCollections(): void
    {
        $catalog = new IconCatalog();
        $icons = $catalog->all();

        $examples = [
            'ra-small-fire',
            'gi-lorc-broadsword',
            'fai-s-fire',
            'fai-r-address-book',
            'fai-b-github',
            'tbi-outline-sword',
            'tbi-filled-heart',
            'shi-longsword',
        ];
        foreach ($examples as $icon) {
            self::assertContains($icon, $icons);
            self::assertTrue($catalog->contains($icon));
        }

        self::assertFalse($catalog->contains('gi-lorc-made-up-icon'));
        self::assertFalse($catalog->contains('fai-s-made-up-icon'));
        self::assertFalse($catalog->contains('tbi-outline-made-up-icon'));
        self::assertFalse($catalog->contains('shi-made-up-icon'));
        self::assertFalse($catalog->contains('ra-spin'));
        self::assertFalse($catalog->contains(''));
        $catalog->assertKnown('');

        $this->expectException(\InvalidArgumentException::class);
        $catalog->assertKnown('gi-lorc-made-up-icon');
    }

    public function testEveryAssetIconHasAStylesheetRuleAndALocalAsset(): void
    {
        $root = dirname(__DIR__, 3);
        $assetIcons = [];
        foreach (IconCatalog::stylesheetPaths() as $path) {
            $css = (string) file_get_contents($root . $path);
            preg_match_all('/^\.([a-z0-9-]+)\{--(?:game-icon|catalog-icon|pixel-icon):url\(([^)]+)\)\}/m', $css, $matches);
            self::assertNotEmpty($matches[1], $path);
            array_push($assetIcons, ...$matches[1]);
            foreach ($matches[2] as $asset) {
                self::assertFileExists(dirname($root . $path) . '/' . $asset);
            }
        }

        $catalogIcons = array_values(array_filter(
            (new IconCatalog())->all(),
            static fn (string $icon): bool => !str_starts_with($icon, 'ra-'),
        ));
        self::assertSame($assetIcons, $catalogIcons);
        self::assertSame($assetIcons, array_values(array_unique($assetIcons)));
        self::assertLessThanOrEqual(50, max(array_map('strlen', $assetIcons)));
    }

    public function testCssForKeepsOnlyTheAskedIcons(): void
    {
        $css = (new IconCatalog())->cssFor(['fai-s-fire', 'shi-longsword', 'ra-sword', '', 'fai-s-fire', 'unknown']);

        self::assertStringContainsString('.fai-s-fire{--catalog-icon:url(/css/vector-icons/font-awesome/solid/fire.svg)}', $css);
        self::assertStringContainsString('.shi-longsword{--pixel-icon:url(/css/shikashi-icons/longsword.png)}', $css);
        self::assertSame(2, preg_match_all('/^\.[a-z0-9-]+\{--/m', $css));
        self::assertSame(2, substr_count($css, '::before {'), 'one base rule per collection used');
        self::assertStringNotContainsString('--game-icon', $css);
    }

    public function testCssForIsEmptyWithRpgAwesomeOnly(): void
    {
        self::assertSame('', (new IconCatalog())->cssFor(['ra-sword', '']));
    }
}
