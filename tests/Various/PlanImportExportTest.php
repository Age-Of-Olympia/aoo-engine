<?php

namespace Tests\Various;

use App\Service\ImportExport\BiomeExporter;
use App\Service\ImportExport\BiomeImporter;
use App\Service\ImportExport\BundleEnvelope;
use App\Service\ImportExport\ExporterRegistry;
use App\Service\ImportExport\ImporterRegistry;
use App\Service\ImportExport\PlanExporter;
use App\Service\ImportExport\PlanImporter;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\MaterialService;
use App\Service\Map\EntityPlacementService;
use App\Service\PlanConfigService;
use App\Service\PlanService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyBootstrapTrait;

/**
 * Import/export de plans par bundles JSON : le payload porte l'identité par
 * nom de plan et chaque case par (x, y, z) — aucun id de base. L'export
 * exclut les lignes construites par des joueurs ; l'import est un
 * create-or-replace du contenu authoré qui les préserve. Un aller-retour
 * export → import → export est idempotent.
 *
 * DB-backed ; skip propre quand la base est inaccessible — même convention
 * que FactionImportExportTest.
 */
class PlanImportExportTest extends TestCase
{
    use LegacyBootstrapTrait;

    private const SRC = 'plan_test_ie_src';
    private const IMPORTED = 'plan_test_ie_imp';
    private const IMPORTED_TOO = 'plan_test_ie_imp2';

    /** Biomes move alone, and an existing type is updated: a plan bundle does neither. */
    public function testBiomesTravelWithoutTheirPlan(): void
    {
        $this->seedSourcePlan();
        $admin = new BiomeAdminService($this->link);
        $type = $admin->saveType(0, 'test_ie_bois', 'Bois', '#112233');
        $cave = $admin->saveType(0, 'test_ie_caverne', 'Caverne', '#332211');
        $admin->saveLevels($type, [['z_min' => null, 'z_max' => -1, 'type_id' => $cave]]);
        $wood = $admin->saveBiome(0, self::SRC, $type, 'Bois', '0,0 2,0 2,2 0,2', 0)['id'];
        $plant = (string) $this->link->fetchOne("SELECT name FROM races WHERE type_kind = 'plant' ORDER BY id LIMIT 1");
        $monster = (int) $this->link->fetchOne('SELECT MIN(id) FROM players');
        $this->link->insert('monsters', ['player_id' => $monster, 'biome_id' => $wood, 'home_x' => 0, 'home_y' => 0]);
        $exporter = new BiomeExporter();
        $importer = new BiomeImporter();

        try {
            $before = $exporter->exportAll();
            $travel = static fn (array $objects): array => BundleEnvelope::parse(BundleEnvelope::encode(BundleEnvelope::build('biome', $objects)))->objects;
            $same = $importer->import($travel($before));
            $this->assertSame([[], [], [], []], [$same->created(), $same->updated(), $same->rejected(), $same->warnings()]);
            $this->assertSame($wood, (int) $this->link->fetchOne("SELECT biome_id FROM monsters WHERE player_id = ?", [$monster]), 'nothing changed: nothing written');

            $changed = $before;
            foreach ($changed[1]['lines'] as &$line) {
                if ($line['name'] === 'test_ie_caverne') {
                    $line['crossing']['weather'] = '';
                    $line['populations'] = [['race' => $plant, 'chance' => 7, 'density' => 2.5]];
                }
            }
            unset($line);
            foreach ($changed[2]['lines'] as &$line) {
                if ($line['name'] === self::SRC) {
                    $line['biomes'][0]['zone'] = [[0, 0], [5, 0], [5, 5], [0, 5]];
                    $line['biomes'][0]['populations'] = [['race' => $plant, 'chance' => 3, 'density' => 1.5, 'z_min' => 0, 'z_max' => 0]];
                }
            }
            unset($line);
            $changed[2]['lines'][] = ['name' => 'plan_absent_ici', 'biomes' => []];

            $preview = $importer->preview($travel($changed));
            $this->assertSame(['Types de biome : test_ie_caverne', 'Biomes du plan : ' . self::SRC], $preview->updated());
            $this->assertStringContainsString('n\'existe pas ici', $preview->warnings()[0]['message']);
            $this->assertEquals($before, $exporter->exportAll(), 'the preview writes nothing');

            $this->assertSame([], $importer->import($travel($changed))->rejected());
            array_pop($changed[2]['lines']);
            $this->assertEquals($changed, $exporter->exportAll());
            $new = (int) $this->link->fetchOne('SELECT b.id FROM biomes b JOIN plans p ON p.id = b.plan_id WHERE p.slug = ?', [self::SRC]);
            $this->assertNotSame($wood, $new);
            $this->assertSame($new, (int) $this->link->fetchOne('SELECT biome_id FROM monsters WHERE player_id = ?', [$monster]), 'a living monster keeps its biome');
            $this->assertGreaterThan(9, (int) $this->link->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$new]), 'the cells follow the new outline');

            $changed[1]['lines'][] = ['name' => 'test_ie_neuf', 'populations' => [['race' => 'licorne_test', 'chance' => 1, 'density' => 1]]];
            $this->assertStringContainsString('licorne_test', $importer->preview($travel($changed))->rejected()[0]['reason']);
            $this->assertStringContainsString('au moins 3 points', $importer->preview([['name' => 'biome_plans', 'lines' => [
                ['name' => self::SRC, 'biomes' => [['name' => 'Bois', 'type' => 'test_ie_bois', 'zone' => [[0, 0]]]]],
            ]]])->rejected()[0]['reason']);
        } finally {
            $this->link->delete('monsters', ['player_id' => $monster]);
        }
    }

    /** Fixture id, out of reach of real ones. */
    private const BUILDER_ID = 990301;

    protected function setUp(): void
    {
        $this->bootstrapLegacyOrSkip('coords');
        $this->cleanupFixtures();
    }

    protected function tearDown(): void
    {
        $this->cleanupFixtures();
    }

    public function testPlanTypeIsRegisteredInBothRegistries(): void
    {
        $this->assertNotNull((new ExporterRegistry())->exporterFor('plan'));
        $this->assertNotNull((new ImporterRegistry())->importerFor('plan'));
    }

    public function testExportCarriesNaturalKeysOnlyAndSkipsPlayerRows(): void
    {
        $this->seedSourcePlan();

        $payload = (new PlanExporter())->exportOne(self::SRC);

        $this->assertSame(self::SRC, $payload['plan']);
        $this->assertSame('Source de test', $payload['config']['name']);
        $this->assertCount(4, $payload['coords'], 'toutes les coords, y compris sans contenu');
        $this->assertContains([0, 1, 0], $payload['coords']);

        $this->assertCount(1, $payload['layers']['resources'], 'le mur player_id est exclu de l\'export');
        $wall = $payload['layers']['resources'][0];
        $this->assertSame('arbre1', $wall['name']);
        $this->assertSame(-1, (int) $wall['damages']);
        $this->assertArrayNotHasKey('id', $wall, 'jamais d\'id DB dans un bundle');
        $this->assertArrayNotHasKey('player_id', $wall);
        $this->assertCount(1, $payload['layers']['routes'], 'the road entity travels as a routes row');
        $this->assertSame('route', $payload['layers']['routes'][0]['name']);
        $this->assertCount(1, $payload['layers']['elements'], 'un élément daté est de l\'état runtime, hors bundle');
        $this->assertSame('feu_test', $payload['layers']['elements'][0]['name']);
        $this->assertArrayNotHasKey('endTime', $payload['layers']['elements'][0], 'endTime = état runtime, hors bundle');
    }

    public function testImportRoundTripCreatesThenUpdatesAPlan(): void
    {
        $this->seedSourcePlan();
        $exporter = new PlanExporter();
        $importer = new PlanImporter();

        $payload = $exporter->exportOne(self::SRC);
        $payload['plan'] = self::IMPORTED;
        $payload['config']['name'] = 'Plan importé';

        $preview = $importer->preview([$payload]);
        $this->assertSame([self::IMPORTED], $preview->created());
        $this->assertFalse($preview->hasRejections());
        $this->assertSame(
            0,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::IMPORTED]),
            'preview : rien d\'écrit'
        );

        $report = $importer->import([$payload]);
        $this->assertSame([self::IMPORTED], $report->created());

        // Aller-retour : le ré-export du plan importé == le payload (l'export
        // est trié (z, y, x) donc directement comparable)
        $reExported = $exporter->exportOne(self::IMPORTED);
        $this->assertSame($payload['coords'], $reExported['coords']);
        $this->assertEquals($payload['layers'], $reExported['layers']);
        $this->assertSame('Plan importé', $reExported['config']['name']);

        // Ré-import du même bundle : mise à jour, pas de doublon
        $again = $importer->import([$payload]);
        $this->assertSame([self::IMPORTED], $again->updated());
        $this->assertEquals($payload['layers'], $exporter->exportOne(self::IMPORTED)['layers'], 'ré-import idempotent');
    }

    public function testBiomesTravelWithTheirTypeAndWhatGrowsInThem(): void
    {
        $this->seedSourcePlan();
        if ($this->link->fetchOne('SELECT id FROM plans WHERE slug = ?', [self::SRC]) === false) {
            $this->link->insert('plans', ['slug' => self::SRC, 'name' => self::SRC]);
        }
        $plant = (int) $this->link->fetchOne("SELECT id FROM races WHERE type_kind = 'plant' ORDER BY name LIMIT 1");
        $admin = new BiomeAdminService($this->link);
        $type = $admin->saveType(0, 'test_ie_bois', 'Bois', '#336633');
        $wood = $admin->saveBiome(0, self::SRC, $type, 'Bois', '0,0 2,0 2,2 0,2', 0);
        $admin->savePopulation($wood['id'], $plant, 20, 5.5, 0, 0);
        $admin->saveCrossing('biomes', $wood['id'], [
            'weather' => '', 'enter_message' => 'Bienvenue au bois.', 'exit_message' => '', 'enter_effect' => null,
            'enter_effect_turns' => null, 'enter_effect_value' => 1, 'enter_effect_ends_on_exit' => true,
        ]);

        $admin->saveAllowedActions($type, ['actions' => ['fouiller'], 'types' => ['pray']]);
        $admin->saveNothingGrows($wood['id'], true);
        $admin->saveBiome($wood['id'], self::SRC, $type, 'Bois', '0,0 2,0 2,2 0,2', 0, null, -3, 0);
        $cavern = $admin->saveType(0, 'test_ie_caverne', 'Caverne', '#555555');
        (new MaterialService($this->link))->save('test_ie_granit', 'Le granit', false, 'Trop dur.', '', null);
        $admin->saveRules($cavern, ['material' => 'test_ie_granit', 'can_build' => 0, 'build_refusal' => null]);
        $admin->saveTypePopulations($cavern, [$plant => ['chance' => 12, 'density' => 2.5]]);
        $admin->saveLevels($type, [['z_min' => null, 'z_max' => -1, 'type_id' => $cavern]]);

        $payload = (new PlanExporter())->exportOne(self::SRC);
        $payload['plan'] = self::IMPORTED;
        // As on a server that lacks it
        $this->link->delete('materials', ['code' => 'test_ie_granit']);
        (new PlanImporter())->import([$payload]);

        $this->assertSame('Trop dur.', $this->link->fetchOne("SELECT dig_refusal FROM materials WHERE code = 'test_ie_granit'"));
        $this->assertTrue($payload['biomes'][0]['nothing_grows']);
        $this->assertSame([-3, 0], [$payload['biomes'][0]['z_min'], $payload['biomes'][0]['z_max']]);
        $this->assertSame(2.5, $payload['biomes'][0]['type']['levels'][0]['type']['populations'][0]['density']);
        $this->assertSame(['test_ie_granit'], array_column($payload['materials'], 'code'));
        $this->assertSame('test_ie_caverne', $payload['biomes'][0]['type']['levels'][0]['type']['name']);
        $this->assertEquals($payload['biomes'], (new PlanExporter())->exportOne(self::IMPORTED)['biomes']);
        $this->assertSame('test_ie_bois', $payload['biomes'][0]['type']['name']);
        $this->assertSame('Bienvenue au bois.', $payload['biomes'][0]['crossing']['enter_message'], 'what entering does travels too');
        $this->assertSame('', $payload['biomes'][0]['crossing']['weather'], 'no weather is not the type\'s');
        $this->assertSame(1, (int) $this->link->fetchOne("SELECT COUNT(*) FROM biome_types WHERE name = 'test_ie_bois'"), 'the existing type is reused');
        $this->assertSame(4, (int) $this->link->fetchOne(
            'SELECT COUNT(*) FROM biome_cells bc JOIN plans p ON p.id = bc.plan_id WHERE p.slug = ?',
            [self::IMPORTED]
        ), 'the cells are computed on import');

        // What one may do in the biome travels, and lands on a type the import creates
        $this->assertSame(['actions' => ['fouiller'], 'types' => ['pray']], $payload['biomes'][0]['type']['allowed_actions']);
        $fresh = $payload;
        $fresh['biomes'][0]['type']['name'] = 'test_ie_bois_neuf';
        (new PlanImporter())->import([$fresh]);
        $this->assertSame(
            ['actions' => ['fouiller'], 'types' => ['pray']],
            json_decode((string) $this->link->fetchOne("SELECT allowed_actions FROM biome_types WHERE name = 'test_ie_bois_neuf'"), true),
            'a type created by the import keeps what one may do'
        );

        // A bundle from before biomes travelled leaves the plan's biomes alone
        unset($payload['biomes']);
        (new PlanImporter())->import([$payload]);
        $this->assertCount(1, (new PlanExporter())->exportOne(self::IMPORTED)['biomes']);
    }

    /**
     * Old maps carry a road and a wall on the same cell. The structure wins
     * and the road is not placed — the other way round refused the wall.
     */
    public function testAStructureTakesTheCellFromARoad(): void
    {
        $importer = new PlanImporter();

        $payload = [
            'plan' => self::IMPORTED,
            'config' => ['name' => 'Plan encombré'],
            'coords' => [[0, 0, 0], [1, 0, 0]],
            'layers' => [
                'routes' => [
                    ['name' => 'route', 'x' => 0, 'y' => 0, 'z' => 0],
                    ['name' => 'route', 'x' => 1, 'y' => 0, 'z' => 0],
                ],
                'buildings' => [
                    ['name' => 'mur_pierre', 'x' => 0, 'y' => 0, 'z' => 0],
                ],
            ],
        ];

        $report = $importer->import([$payload]);

        $this->assertSame([self::IMPORTED], $report->created());
        $this->assertSame(
            [],
            array_filter($report->warnings(), static fn (array $w): bool => str_contains($w['message'], 'Bâtiment non posé')),
            'le mur est posé, pas refusé'
        );
        $this->assertNotSame(
            [],
            array_filter($report->warnings(), static fn (array $w): bool => str_contains($w['message'], 'sous une structure')),
            "l'import dit ce qu'il a laissé de côté"
        );

        $onCells = $this->link->fetchAllKeyValue(
            "SELECT c.x, p.player_type FROM players p JOIN coords c ON c.id = p.coords_id
              WHERE c.plan = ? AND p.player_type IN ('building', 'route') ORDER BY c.x",
            [self::IMPORTED]
        );
        $this->assertSame(['0' => 'building', '1' => 'route'], $onCells);
    }

    /**
     * A plan is loaded step by step: interrupted, it resumes where it stopped
     * instead of starting over.
     */
    public function testAnInterruptedImportResumesWhereItStopped(): void
    {
        $this->seedSourcePlan();
        $importer = new PlanImporter();
        $report = new \App\Service\ImportExport\ImportReport();

        $payload = (new PlanExporter())->exportOne(self::SRC);
        $payload['plan'] = self::IMPORTED;

        $run = $importer->runFor($importer->payloadFor($payload), $report);
        $this->assertGreaterThan(1, $run->total(), 'un plan se découpe en étapes');

        // Two steps, then we walk away: the cursor stays in the database.
        $run->next();
        $run->next();
        $this->assertSame(2, $run->step());
        $this->assertFalse($run->isDone());

        $fingerprint = \App\Service\ImportExport\PlanImportProgress::fingerprint($importer->payloadFor($payload));
        $this->assertSame(
            2,
            (new \App\Service\ImportExport\PlanImportProgress())->stepOf($fingerprint, self::IMPORTED)
        );

        // The same bundle picked up later: it restarts at step 2.
        $resumed = $importer->runFor($importer->payloadFor($payload), $report);
        $this->assertSame(2, $resumed->step(), 'le nouveau run repart de l\'étape enregistrée');

        $this->assertNull($importer->advance([$payload], $report, INF), 'le bundle est chargé');

        $this->assertEqualsCanonicalizing(
            $payload['layers'],
            (new PlanExporter())->exportOne(self::IMPORTED)['layers'],
            'le plan repris vaut le plan chargé d\'un trait'
        );
        $this->assertSame(
            0,
            (new \App\Service\ImportExport\PlanImportProgress())->stepOf($fingerprint, self::IMPORTED),
            'fini : plus rien à reprendre'
        );
    }

    /**
     * A bundle of several plans, the budget spent in the middle of the
     * second: the next call finishes the second without replaying the first,
     * and writes each plan's JSON once the whole bundle has landed.
     */
    public function testAFinishedPlanIsNotReplayedWhileTheNextOneLoads(): void
    {
        $this->seedSourcePlan();
        $importer = new PlanImporter();
        $report = new \App\Service\ImportExport\ImportReport();

        $first = (new PlanExporter())->exportOne(self::SRC);
        $first['plan'] = self::IMPORTED;
        $first['config']['name'] = 'Premier';
        $second = $first;
        $second['plan'] = self::IMPORTED_TOO;
        $second['config']['name'] = 'Second';

        // The previous call: the first plan went through, the second stopped after one step.
        $done = $importer->runFor($importer->payloadFor($first), $report);
        while (!$done->isDone()) {
            $done->next();
        }
        $importer->runFor($importer->payloadFor($second), $report)->next();

        $replayed = [];
        $left = $importer->advance(
            [$first, $second],
            $report,
            INF,
            static function (\App\Service\ImportExport\PlanImportRun $run) use (&$replayed): void {
                $replayed[$run->plan()] = true;
            }
        );

        $this->assertNull($left, 'le bundle est chargé');
        $this->assertSame([self::IMPORTED_TOO], array_keys($replayed), 'le premier plan n\'est pas rejoué');
        $this->assertSame('Premier', (new PlanExporter())->exportOne(self::IMPORTED)['config']['name']);
        $this->assertSame('Second', (new PlanExporter())->exportOne(self::IMPORTED_TOO)['config']['name']);
        $this->assertSame(
            0,
            (int) $this->link->fetchOne("SELECT COUNT(*) FROM plan_import_progress WHERE plan LIKE 'plan_test_ie_%'"),
            'fini : plus rien à reprendre'
        );
    }

    /** The admin page's path: steps stored once, then loaded without the bundle. */
    public function testAStagedImportRunsFromItsStoredSteps(): void
    {
        $this->seedSourcePlan();
        $payload = (new PlanExporter())->exportOne(self::SRC);
        $payload['plan'] = self::IMPORTED;

        $jobs = (new PlanImporter())->stage([$payload], new \App\Service\ImportExport\ImportReport());
        $this->assertNull((new PlanImporter())->advanceStaged($jobs, new \App\Service\ImportExport\ImportReport(), INF));

        $this->assertEqualsCanonicalizing($payload['layers'], (new PlanExporter())->exportOne(self::IMPORTED)['layers']);
        $this->assertSame(0, (int) $this->link->fetchOne("SELECT COUNT(*) FROM plan_import_steps WHERE plan = ?", [self::IMPORTED]));
    }

    /** Bands of about 100 rows per level, cut between two map rows, covering every y. */
    public function testEntityBandsCoverEveryRowOfEachLevel(): void
    {
        $rows = [];
        for ($y = 0; $y < 12; $y++) {
            for ($x = 0; $x < 30; $x++) {
                $rows[] = ['name' => 'arbre1', 'x' => $x, 'y' => $y, 'z' => 0];
            }
        }

        $bands = (new \ReflectionMethod(\App\Service\ImportExport\PlanImportRun::class, 'bands'))->invoke(null, $rows, [0, 1]);

        $this->assertSame(
            [[0, null, 3, 120], [0, 4, 7, 120], [0, 8, null, 120], [1, null, null, 0]],
            array_map(static fn(array $b): array => [$b['z'], $b['from'], $b['to'], count($b['rows'])], $bands)
        );
    }

    public function testImportRejectsInvalidPayloadsWithoutWriting(): void
    {
        $importer = new PlanImporter();

        $cases = [
            'couche inconnue'   => ['plan' => self::IMPORTED, 'layers' => ['loot' => []]],
            'ligne sans nom'    => ['plan' => self::IMPORTED, 'layers' => ['resources' => [['x' => 0, 'y' => 0, 'z' => 0]]]],
            'nom de plan'       => ['plan' => 'Pas Un Plan'],
            'coords non triple' => ['plan' => self::IMPORTED, 'coords' => [[1, 2]]],
        ];

        foreach ($cases as $label => $payload) {
            $report = $importer->import([$payload]);
            $this->assertTrue($report->hasRejections(), $label);
        }

        $this->assertSame(
            0,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::IMPORTED]),
            'tout-ou-rien : rien d\'écrit sur rejet'
        );
    }

    public function testReplacePreservesPlayerBuiltRowsAndWarns(): void
    {
        $this->seedSourcePlan();
        $importer = new PlanImporter();

        // Remplacement : une seule tuile, plus aucune ressource ni mur authoré
        $payload = [
            'plan'   => self::SRC,
            'config' => ['name' => 'Source remplacée'],
            'coords' => [[0, 0, 0]],
            'layers' => ['tiles' => [['x' => 0, 'y' => 0, 'z' => 0, 'name' => 'sable']], 'buildings' => []],
        ];

        $preview = $importer->preview([$payload]);
        $this->assertSame([self::SRC], $preview->updated());
        $this->assertNotEmpty($preview->warnings(), 'constructions de joueurs signalées');

        $importer->import([$payload]);

        $resources = $this->link->fetchAllAssociative(
            'SELECT p.race FROM players p JOIN coords c ON c.id = p.coords_id
              WHERE p.player_type = "resource" AND c.plan = ?',
            [self::SRC]
        );
        $this->assertSame([], $resources, 'la ressource authorée n\'est plus dessinée : elle est retirée');

        $built = $this->link->fetchAllAssociative(
            'SELECT p.race, p.owner_id FROM players p
               JOIN buildings b ON b.player_id = p.id
               JOIN coords c ON c.id = p.coords_id
              WHERE c.plan = ?',
            [self::SRC]
        );
        $this->assertCount(1, $built, 'la construction du joueur survit au remplacement');
        $this->assertSame('palissade', $built[0]['race']);
        $this->assertNotNull($built[0]['owner_id']);

        // Les coords existantes survivent (FK joueurs/logs) même hors payload
        $this->assertSame(
            4,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::SRC])
        );

        PlanService::forget(self::SRC);
        $config = (new PlanConfigService())->readFull(self::SRC);
        $this->assertSame('Source remplacée', $config['name'], 'config remplacée en entier');
    }

    /**
     * A tile, an authored resource, a road, a decor wall, a player-built
     * palissade, two elements, and one coordinate without content.
     *
     * Resource, road and buildings are placed the way the game places them:
     * as entities, not layer rows. That is what the import has to find back
     * — replaceable for the authored ones, untouchable for the player's.
     */
    private function seedSourcePlan(): void
    {
        $ids = [];
        foreach ([[0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $y]) {
            $this->link->executeStatement('INSERT INTO coords (x, y, z, plan) VALUES (?, ?, 0, ?)', [$x, $y, self::SRC]);
            $ids[$x . ',' . $y] = (int) $this->link->lastInsertId();
        }

        $this->link->executeStatement('INSERT INTO map_tiles (coords_id, name, foreground) VALUES (?, ?, 0)', [$ids['0,0'], 'grass']);

        (new EntityPlacementService($this->link))->create(
            'resource',
            'arbre1',
            $ids['1,0'],
            'Arbre',
            'img/walls/arbre1.png'
        );

        (new EntityPlacementService($this->link))->create(
            'route',
            'route',
            $ids['1,1'],
            'Route',
            'img/routes/route.png'
        );

        /* Seed the builder: a fresh database holds no player to borrow, and the
         * case exists to prove a player-built row does NOT travel. */
        $builderId = self::BUILDER_ID;
        $this->link->executeStatement('DELETE FROM players WHERE id = ?', [$builderId]);
        $this->link->executeStatement(
            "INSERT INTO players (id, player_type, name, race) VALUES (?, 'real', ?, ?)",
            [$builderId, 'Bâtisseur de test plans', 'nain']
        );

        $palissadeId = (new EntityPlacementService($this->link))->create(
            'building',
            'palissade',
            $ids['0,1'],
            'Palissade',
            'img/walls/palissade.png'
        );
        $this->link->executeStatement(
            'INSERT INTO buildings (player_id, build_state) VALUES (?, ?)',
            [$palissadeId, 'built']
        );
        // Le propriétaire vit sur l'entité depuis qu'être possédé a cessé
        // d'être un privilège de bâtiment.
        $this->link->executeStatement(
            'UPDATE players SET owner_id = ? WHERE id = ?',
            [(int) $builderId, $palissadeId]
        );

        // Decor: no owner, no faction, built — the wall a bundle must carry.
        $wallId = (new EntityPlacementService($this->link))->create(
            'building',
            'mur_pierre',
            $ids['0,0'],
            'Mur',
            'img/walls/mur_pierre.png'
        );
        $this->link->executeStatement('INSERT INTO buildings (player_id, build_state) VALUES (?, ?)', [$wallId, 'built']);

        $this->link->executeStatement('INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 0)', [$ids['0,1'], 'feu_test']);
        // Dated = the game's: never exported
        $this->link->executeStatement('INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 12345)', [$ids['0,0'], 'sang_test']);

        (new PlanConfigService())->replace(self::SRC, ['name' => 'Source de test', 'player_visibility' => false]);
    }

    private function cleanupFixtures(): void
    {
        if ($this->link === null) {
            return;
        }

        foreach (['tiles', 'elements', 'foregrounds', 'triggers', 'dialogs', 'items'] as $layer) {
            $this->link->executeStatement(
                "DELETE m FROM map_{$layer} m JOIN coords c ON c.id = m.coords_id WHERE c.plan LIKE 'plan_test_ie_%'"
            );
        }
        /* Ce qui est posé sur le plan est une entité : ses cases tiennent la FK
         * vers coords (RESTRICT), et les satellites n'ont pas de FK du tout —
         * ils ne partent donc avec rien. */
        foreach (['resources', 'buildings'] as $satellite) {
            $this->link->executeStatement(
                "DELETE s FROM {$satellite} s
                   JOIN players p ON p.id = s.player_id
                   JOIN coords c ON c.id = p.coords_id
                  WHERE c.plan LIKE 'plan_test_ie_%'"
            );
        }
        $this->link->executeStatement(
            "DELETE p FROM players p
               JOIN coords c ON c.id = p.coords_id
              WHERE p.player_type IN ('resource', 'building', 'route') AND c.plan LIKE 'plan_test_ie_%'"
        );

        /* The builder stands on no cell, so the join above never reaches it. */
        $this->link->executeStatement('DELETE FROM players WHERE id = ?', [self::BUILDER_ID]);
        $this->link->executeStatement("DELETE FROM plan_import_progress WHERE plan LIKE 'plan_test_ie_%'");
        $this->link->executeStatement("DELETE FROM plan_import_steps WHERE plan LIKE 'plan_test_ie_%'");

        $this->link->executeStatement("DELETE FROM coords WHERE plan LIKE 'plan_test_ie_%'");

        $this->link->executeStatement("DELETE FROM plans WHERE slug LIKE 'plan_test_ie_%'");
        // After the plans: their biomes go with them, and a type is only deleted once no biome uses it
        $this->link->executeStatement("DELETE FROM biome_types WHERE name = 'test_ie_bois'");
        $this->link->executeStatement("DELETE FROM biome_types WHERE name = 'test_ie_bois_neuf'");
        $this->link->executeStatement("DELETE FROM biome_types WHERE name = 'test_ie_caverne'");
        $this->link->executeStatement("DELETE FROM materials WHERE code = 'test_ie_granit'");
        PlanService::forget();
        // L'identity map gagnerait sur la base : une entité Plan d'un test
        // précédent masquerait la ligne recréée.
        \App\Factory\EntityManagerFactory::getEntityManager()->clear();
    }
}
