<?php

namespace Tests\Various;

use App\Service\TerrainTransitionService;
use App\Service\TileAssetService;
use App\Service\TileCatalogService;
use App\Service\TilePaletteVisibilityService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\LegacyBootstrapTrait;

/**
 * Inventaire et gestion des images de tuiles (panneau « Tuiles & images ») :
 * diagnostics (PNG à palette, formats multiples, image posée en base mais
 * absente), ajout normalisé en vraies couleurs, garde-fous de suppression et
 * de renommage. Arborescence img/ temporaire ; les comptes d'usage viennent
 * de la vraie base (aoo4) — skip propre quand elle est inaccessible.
 */
class TileAssetServiceTest extends TestCase
{
    use LegacyBootstrapTrait;

    private TileAssetService $service;
    private string $root;

    protected function setUp(): void
    {
        $this->bootstrapLegacyOrSkip('map_tiles');
        $this->root = sys_get_temp_dir() . '/tile_assets_' . uniqid();
        mkdir($this->root . '/img/tiles', 0777, true);
        $this->service = new TileAssetService(null, $this->root);
    }

    protected function tearDown(): void
    {
        if ($this->link->isTransactionActive()) {
            $this->link->rollBack();
        }
        foreach ($this->placedTileNames as $name) {
            $this->link->executeStatement('DELETE FROM map_tiles WHERE name = ?', [$name]);
        }
        $this->link->executeStatement("DELETE FROM coords WHERE plan = 'plan_test_tuiles'");
        $this->link->executeStatement("DELETE FROM plans WHERE slug = 'plan_test_fond'");
        $this->link->executeStatement("DELETE FROM tile_palette_hidden WHERE name LIKE 'tuile_test_%'");
        $this->placedTileNames = [];

        foreach (glob($this->root . '/img/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->root . '/img/*', GLOB_ONLYDIR) ?: [] as $dir) {
            rmdir($dir);
        }
        rmdir($this->root . '/img');
        rmdir($this->root);
    }

    private function writePalettePng(string $name): void
    {
        $image = imagecreate(50, 50); // imagecreate = image à palette
        imagecolorallocate($image, 174, 174, 174);
        imagepng($image, $this->root . '/img/tiles/' . $name . '.png');
        imagedestroy($image);
    }

    private function writeTruecolorPng(string $name): void
    {
        $image = imagecreatetruecolor(50, 50);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        imagepng($image, $this->root . '/img/tiles/' . $name . '.png');
        imagedestroy($image);
    }

    public function testInventoryFlagsPaletteImagesAndMissingOnes(): void
    {
        $this->writePalettePng('tuile_test_palette');
        $this->writeTruecolorPng('tuile_test_ok');

        ['entries' => $entries] = $this->service->inventory('tiles');
        $byName = array_column($entries, null, 'name');

        $this->assertNotEmpty($byName['tuile_test_palette']['problems']);
        $this->assertStringContainsString('palette', $byName['tuile_test_palette']['problems'][0]);

        $paletteProblems = array_filter(
            $byName['tuile_test_ok']['problems'],
            fn(string $p) => str_contains($p, 'palette')
        );
        $this->assertSame([], $paletteProblems, 'une image vraies couleurs n\'est pas signalée palette');

        /* Une tuile POSÉE dont l'image manque : le vrai danger, et le cas la
         * pose lui-même plutôt que d'espérer en trouver une dans le monde. */
        $this->placeTileOnAMap('tuile_test_posee_sans_image');
        ['entries' => $entries] = $this->service->inventory('tiles');

        $missing = array_filter($entries, fn(array $entry) => $entry['missing']);
        $this->assertNotEmpty($missing, 'les noms posés en base sans image sont remontés');
    }

    public function testAddNormalizesToTruecolorPng(): void
    {
        // Une source à palette doit ressortir en PNG vraies couleurs
        $tmp = $this->root . '/upload_source.png';
        $palette = imagecreate(50, 50);
        imagecolorallocate($palette, 10, 10, 10);
        $grey = imagecolorallocate($palette, 174, 174, 174);
        imagefilledrectangle($palette, 0, 0, 49, 49, $grey);
        imagepng($palette, $tmp);

        $this->service->add('tiles', 'tuile_test_ajout', $tmp);
        unlink($tmp);

        $written = imagecreatefrompng($this->root . '/img/tiles/tuile_test_ajout.png');
        $this->assertTrue(imageistruecolor($written), 'normalisée en vraies couleurs');
        $pixel = imagecolorsforindex($written, imagecolorat($written, 25, 25));
        $this->assertEqualsWithDelta(174, $pixel['red'], 2);
    }

    public function testAddCreatesAMissingLayerFolder(): void
    {
        // img/ is not deployed: a new layer has no folder on the server yet
        $tmp = $this->root . '/upload_source.png';
        imagepng(imagecreatetruecolor(50, 50), $tmp);

        $this->service->add('materials', 'tuile_test_matiere', $tmp);
        unlink($tmp);

        $this->assertFileExists($this->root . '/img/materials/tuile_test_matiere.png');
    }

    public function testAddReplacesAnImageOnlyWhenAsked(): void
    {
        $this->writeTruecolorPng('tuile_test_change');
        $tmp = $this->root . '/upload_source.png';
        $blue = imagecreatetruecolor(50, 50);
        imagefill($blue, 0, 0, imagecolorallocate($blue, 0, 0, 255));
        imagepng($blue, $tmp);

        try {
            $this->service->add('tiles', 'tuile_test_change', $tmp);
            $this->fail('an image of that name exists');
        } catch (RuntimeException) {
        }
        $this->service->add('tiles', 'tuile_test_change', $tmp, true);
        unlink($tmp);

        $written = imagecreatefrompng($this->root . '/img/tiles/tuile_test_change.png');
        $this->assertSame(255, imagecolorsforindex($written, imagecolorat($written, 25, 25))['blue']);
    }

    public function testAddKeepsWebpAsUploaded(): void
    {
        // 1×1 lossless WebP: the game refers to some tiles by their .webp path
        $bytes = (string) base64_decode('UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==');
        $tmp = $this->root . '/upload_source.bin';
        file_put_contents($tmp, $bytes);

        $this->service->add('tiles', 'tuile_test_webp', $tmp);
        unlink($tmp);

        $this->assertSame($bytes, file_get_contents($this->root . '/img/tiles/tuile_test_webp.webp'));
    }

    /** Une tuile POSÉE, mise là par le cas : le garde-fou porte sur elle. */
    private function placeTileOnAMap(string $name): void
    {
        $coordsId = (int) $this->link->fetchOne(
            "SELECT id FROM coords WHERE plan = 'plan_test_tuiles' LIMIT 1"
        );
        if ($coordsId === 0) {
            $this->link->insert('coords', ['x' => 0, 'y' => 0, 'z' => 0, 'plan' => 'plan_test_tuiles']);
            $coordsId = (int) $this->link->lastInsertId();
        }

        $this->link->insert('map_tiles', ['name' => $name, 'coords_id' => $coordsId, 'foreground' => 0]);
        $this->placedTileNames[] = $name;
    }

    /** @var list<string> tuiles posées ici, retirées au démontage */
    private array $placedTileNames = [];

    public function testPutSvgKeepsTheSvgAndRefusesWhatCannotStandAlone(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50" data-composer="{}">'
            . '<defs><filter id="f"><feTurbulence baseFrequency="0.04"/></filter></defs>'
            . '<rect width="50" height="50" filter="url(#f)"/></svg>';

        $this->service->putSvg('tiles', 'compose', $svg);
        $this->assertFileExists($this->root . '/img/tiles/compose.svg');
        $entry = $this->service->inventory('tiles')['entries'][0];
        $this->assertSame([50, 50, 'compose.svg'], [$entry['width'], $entry['height'], $entry['files'][0]]);

        try {
            $this->service->putSvg('tiles', 'compose', $svg);
            $this->fail('un nom déjà pris se refuse sans replace');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('existe déjà', $e->getMessage());
        }

        file_put_contents($this->root . '/img/tiles/compose.gif', 'GIF89a');
        $entry = $this->service->inventory('tiles')['entries'][0];
        $this->assertSame(['compose.svg', 'compose.gif'], $entry['files'], 'le svg passe avant le gif, comme sur la carte');
        $this->assertStringContainsString('seul compose.svg est dessiné', implode(' ', $entry['problems']));

        $this->service->putSvg('tiles', 'compose', $svg, true);
        $this->assertFileDoesNotExist($this->root . '/img/tiles/compose.gif', 'replace efface les autres formats');

        foreach ([
            '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><rect onload="1"/></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><image href="http://x/y.png"/></svg>',
            '<div/>',
        ] as $bad) {
            try {
                $this->service->putSvg('tiles', 'mauvais', $bad);
                $this->fail('SVG refusé attendu : ' . $bad);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SVG', $e->getMessage());
            }
        }
    }

    public function testPutSvgKeepsItsPngSnapshotForTiled(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 50 50"><rect width="50" height="50"/></svg>';
        ob_start();
        imagepng(imagecreatetruecolor(50, 50));
        $png = (string) ob_get_clean();

        $this->service->putSvg('tiles', 'compose', $svg, false, $png);
        $this->service->putSvg('tiles', 'compose', $svg, true, $png);
        $entry = $this->service->inventory('tiles')['entries'][0];
        $this->assertSame(['compose.svg', 'compose.png'], $entry['files'], 'replace garde le couple svg + aperçu');
        $this->assertSame([], array_filter($entry['problems'], fn(string $p) => str_contains($p, 'formats')), 'l\'aperçu n\'est pas un format mort');

        // Tiled gets the png, the board the svg
        $documentRoot = $_SERVER['DOCUMENT_ROOT'];
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        try {
            $this->assertSame('img/tiles/compose.png', (new TileCatalogService())->buildCatalog(['tiles'])['images']['tiles/compose']);
        } finally {
            $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
        }

        $this->expectExceptionMessage('Aperçu PNG illisible');
        $this->service->putSvg('tiles', 'autre', $svg, false, 'GIF89a');
    }

    public function testDeleteRefusesTilesStillPlacedOnMaps(): void
    {
        $this->placeTileOnAMap('caverne');
        $this->writeTruecolorPng('caverne');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/encore posée/');
        $this->service->delete('tiles', 'caverne');
    }

    public function testReplacePutsTheNewImageOnEveryCellOfTheOld(): void
    {
        $this->placeTileOnAMap('tuile_test_ancienne');
        $this->placeTileOnAMap('tuile_test_ancienne');
        $this->writeTruecolorPng('tuile_test_nouvelle');
        $this->placedTileNames[] = 'tuile_test_nouvelle';

        $this->assertSame(2, $this->service->replace('tiles', 'tuile_test_ancienne', 'tuile_test_nouvelle'));

        $count = fn(string $name): int => (int) $this->link->fetchOne('SELECT COUNT(*) FROM map_tiles WHERE name = ?', [$name]);
        $this->assertSame(0, $count('tuile_test_ancienne'));
        $this->assertSame(2, $count('tuile_test_nouvelle'));

        $this->expectExceptionMessageMatches('/Image inconnue/');
        $this->service->replace('tiles', 'tuile_test_nouvelle', 'tuile_test_absente');
    }

    public function testAPlanBackgroundIsCountedAndCannotBeDeleted(): void
    {
        $this->writeTruecolorPng('tuile_test_fond');
        $this->link->insert('plans', ['slug' => 'plan_test_fond', 'name' => 'Fond', 'bg' => 'img/tiles/tuile_test_fond.png']);

        $byName = array_column($this->service->inventory('tiles')['entries'], null, 'name');
        $this->assertSame(['plan_test_fond'], $byName['tuile_test_fond']['plans']);
        $this->assertSame([], $byName['tuile_test_fond']['problems'], 'a plan ground is in use');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/fond de 1 plan/');
        $this->service->delete('tiles', 'tuile_test_fond');
    }

    public function testMoveChangesLayerAndRefusesWhenStillPlaced(): void
    {
        mkdir($this->root . '/img/foregrounds', 0777, true);
        $this->writeTruecolorPng('tuile_test_move');

        $this->service->move('tiles', 'tuile_test_move', 'foregrounds');

        $this->assertFileDoesNotExist($this->root . '/img/tiles/tuile_test_move.png');
        $this->assertFileExists($this->root . '/img/foregrounds/tuile_test_move.png');

        // Une tuile posée refuse de changer de couche.
        $this->placeTileOnAMap('caverne');
        $this->writeTruecolorPng('caverne');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/encore posée/');
        $this->service->move('tiles', 'caverne', 'foregrounds');
    }

    public function testThePaletteMarkShowsInTheInventoryAndFollowsTheImage(): void
    {
        mkdir($this->root . '/img/foregrounds', 0777, true);
        $this->writeTruecolorPng('tuile_test_masquee');
        $palette = new TilePaletteVisibilityService();
        $palette->setHidden('tiles', 'tuile_test_masquee', true);

        $byName = array_column($this->service->inventory('tiles')['entries'], null, 'name');
        $this->assertTrue($byName['tuile_test_masquee']['hidden']);

        $this->service->rename('tiles', 'tuile_test_masquee', 'tuile_test_masquee2');
        $this->assertTrue($palette->isHidden('tiles', 'tuile_test_masquee2'));
        $this->assertFalse($palette->isHidden('tiles', 'tuile_test_masquee'));

        $this->service->move('tiles', 'tuile_test_masquee2', 'foregrounds');
        $this->assertTrue($palette->isHidden('foregrounds', 'tuile_test_masquee2'));

        $this->service->delete('foregrounds', 'tuile_test_masquee2');
        $this->assertFalse($palette->isHidden('foregrounds', 'tuile_test_masquee2'));
    }

    public function testRenameCarriesTheTransitionsThatEmbedTheName(): void
    {
        $this->writeTruecolorPng('tuile_test_avant');

        $result = $this->service->rename('tiles', 'tuile_test_avant', 'tuile_test_apres');

        $this->assertSame(0, $result['rowsUpdated'], 'aucune case en base pour cette tuile de test');
        $this->assertFileDoesNotExist($this->root . '/img/tiles/tuile_test_avant.png');
        $this->assertFileExists($this->root . '/img/tiles/tuile_test_apres.png');

        // Terrain sets written here are rolled back in tearDown
        $this->link->beginTransaction();
        $this->link->executeStatement('DELETE FROM terrain_colors');
        $this->link->executeStatement('DELETE FROM terrain_tiles');
        (new TerrainTransitionService($this->root))->saveTerrains([
            'tiles' => [
                'name' => 'Terrains', 'type' => 'corner',
                'colors' => ['tuile_test_apres', 'autre'],
                'tiles' => [
                    'tuile_test_apres' => 'tuile_test_apres',
                    'autre' => 'autre',
                    'trans_tuile_test_apres_autre_abba' => [0, 2, 0, 2, 0, 1, 0, 1],
                    'trans_tuile_test_apres_inconnu_abab' => [0, 2, 0, 1, 0, 2, 0, 1],
                ],
            ],
        ]);
        $this->writeTruecolorPng('trans_tuile_test_apres_autre_abba');

        $result = $this->service->rename('tiles', 'tuile_test_apres', 'tuile_test_final');

        $this->assertSame(
            ['trans_tuile_test_apres_autre_abba' => 'trans_tuile_test_final_autre_abba'],
            $result['transitions']['renamed']
        );
        $this->assertSame(['trans_tuile_test_apres_inconnu_abab'], $result['transitions']['unparsed']);
        $this->assertFileExists($this->root . '/img/tiles/trans_tuile_test_final_autre_abba.png');
        $tiles = (new TerrainTransitionService($this->root))->loadTerrains()['tiles']['tiles'];
        $this->assertSame([0, 2, 0, 2, 0, 1, 0, 1], $tiles['trans_tuile_test_final_autre_abba']);
        $this->assertArrayNotHasKey('trans_tuile_test_apres_autre_abba', $tiles);
    }
}
