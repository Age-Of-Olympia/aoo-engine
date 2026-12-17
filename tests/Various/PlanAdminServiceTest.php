<?php

namespace Tests\Various;

use App\Service\PlanAdminService;
use App\Service\PlanConfigService;
use App\Service\PlanService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PlantsResourcesTrait;
use Tests\Support\LegacyBootstrapTrait;

/**
 * Cycle de vie admin des plans (PlanAdminService) : création vierge (coord
 * d'amorce + config minimale), clonage ensembliste (lignes joueur exclues,
 * endTime non copié, config surchargée) et suppression avec bilan préalable
 * (joueur = blocage absolu, PNJ = forçable avec cascade).
 *
 * DB-backed ; skip propre quand la base est inaccessible — même convention
 * que FactionImportExportTest. Tous les plans de test sont préfixés
 * plan_test_ et nettoyés par clé naturelle.
 */
class PlanAdminServiceTest extends TestCase
{
    use LegacyBootstrapTrait;
    use PlantsResourcesTrait;

    private const SRC = 'plan_test_adm_src';
    private const CLONE = 'plan_test_adm_clone';
    private const BLANK = 'plan_test_adm_blank';

    /** Ids de personnages de fixture, hors de portée des ids réels. */
    private const PLAYER_ID = 990001;
    private const NPC_ID = -990001;
    /** Un bâtiment porte un id POSITIF : c'est tout l'objet du test dédié. */
    private const BUILDING_ID = 990002;

    protected function setUp(): void
    {
        $this->bootstrapLegacyOrSkip('coords');
        $this->cleanupFixtures();
    }

    protected function tearDown(): void
    {
        $this->cleanupFixtures();
    }

    public function testCreateBlankPlanWritesConfigAndSeedCoord(): void
    {
        // View::get_coords_id() trace la coord d'amorce via error_log ;
        (new PlanAdminService())->createBlankPlan(self::BLANK, ['name' => 'Plan de test', 'player_visibility' => 'false']);

        $config = $this->readConfig(self::BLANK);
        $this->assertNotNull($config);
        $this->assertSame('Plan de test', $config['name']);
        $this->assertFalse($config['player_visibility']);
        $this->assertSame(
            1,
            (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::BLANK]),
            'une seule coord d\'amorce'
        );
        $this->assertEquals(
            ['x' => 0, 'y' => 0, 'z' => 0],
            array_map('intval', $this->link->fetchAssociative('SELECT x, y, z FROM coords WHERE plan = ?', [self::BLANK]))
        );
    }

    public function testCreateBlankPlanRejectsInvalidNameAndWritesNothing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(400);
        (new PlanAdminService())->createBlankPlan('Pas Un Plan');
    }

    public function testCreateBlankPlanRefusesExistingCoordsOrOrphanJson(): void
    {
        $service = new PlanAdminService();

        // Coords existants (plan seedé)
        $this->seedSourcePlan();
        try {
            $service->createBlankPlan(self::SRC);
            $this->fail('Plan à coords existants accepté');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }

        // Config orpheline, sans coords — le trou que createPlan() seul ne voit pas
        (new PlanConfigService())->replace(self::BLANK, ['name' => 'Orphelin']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(409);
        $service->createBlankPlan(self::BLANK);
    }

    public function testClonePlanCopiesAuthoredContentOnly(): void
    {
        $this->seedSourcePlan();
        $this->seedSourceResources();

        $report = (new PlanAdminService())->clonePlan(self::SRC, self::CLONE, ['name' => 'Clone de test']);

        $this->assertSame(3, $report['coords']);
        $this->assertSame(1, $report['layers']['tiles']);
        $this->assertSame(2, $report['layers']['resources'], 'les ressources voyagent, entités comprises');
        $this->assertSame(1, $report['layers']['elements'], 'le permanent voyage, le daté reste au jeu');

        /* Les ressources du clone sont des ENTITÉS, debout au même endroit,
           et celle qui était à sec l'est restée. */
        $resources = $this->link->fetchAllAssociative(
            "SELECT p.race, c.x, c.y, r.exhausted_at
               FROM players p
               JOIN coords c ON c.id = p.coords_id
          LEFT JOIN resources r ON r.player_id = p.id
              WHERE p.player_type = 'resource' AND c.plan = ?
           ORDER BY p.race",
            [self::CLONE]
        );
        $this->assertCount(2, $resources);
        $this->assertSame('arbre1', $resources[0]['race']);
        $this->assertNull($resources[0]['exhausted_at'], 'la ressource debout le reste');
        $this->assertSame('arbre2', $resources[1]['race']);
        $this->assertNotNull($resources[1]['exhausted_at'], 'la ressource à sec aussi');

        // endTime est de l'état runtime : jamais copié (défaut schéma)
        $endTime = $this->link->fetchOne(
            'SELECT m.endTime FROM map_elements m JOIN coords c ON c.id = m.coords_id WHERE c.plan = ?',
            [self::CLONE]
        );
        $this->assertSame(0, (int) $endTime);

        // Config copiée avec surcharge du nom
        $config = $this->readConfig(self::CLONE);
        $this->assertSame('Clone de test', $config['name']);
        $this->assertFalse($config['player_visibility'], 'le reste de la config source voyage');
    }

    public function testCloneCarriesBiomesAndTheirCells(): void
    {
        $this->seedSourcePlan();
        $srcId = (int) $this->link->fetchOne('SELECT id FROM plans WHERE slug = ?', [self::SRC]);
        $this->link->insert('biome_types', ['name' => 'plan_test_adm_type', 'label' => 'Test']);
        $this->link->insert('biomes', [
            'plan_id' => $srcId,
            'biome_type_id' => (int) $this->link->lastInsertId(),
            'name' => 'Forêt du test',
            'zone' => json_encode([[0, 0], [2, 0], [2, 2], [0, 2]]),
            'seed' => 421,
            'enter_message' => 'Vous entrez dans la forêt du test.',
        ]);
        $this->link->executeStatement(
            "INSERT INTO biome_populations (biome_id, race_id, chance, density) SELECT ?, id, 20, 5.5 FROM races WHERE type_kind = 'plant' ORDER BY id LIMIT 1",
            [(int) $this->link->lastInsertId()]
        );

        $report = (new PlanAdminService())->clonePlan(self::SRC, self::CLONE);

        $this->assertSame(1, $report['biomes']);
        $this->assertSame(['Forêt du test' => 'Vous entrez dans la forêt du test.'], $this->link->fetchAllKeyValue(
            'SELECT b.name, b.enter_message FROM biomes b JOIN plans p ON p.id = b.plan_id WHERE p.slug = ?',
            [self::CLONE]
        ));
        $this->assertEquals([['seed' => 421, 'chance' => 20, 'density' => 5.5]], $this->link->fetchAllAssociative(
            'SELECT b.seed, bp.chance, bp.density FROM biomes b JOIN plans p ON p.id = b.plan_id
             JOIN biome_populations bp ON bp.biome_id = b.id WHERE p.slug = ?',
            [self::CLONE]
        ), 'the brush draws the same ground, and the same plants grow');
        $this->assertSame(4, (int) $this->link->fetchOne(
            'SELECT COUNT(*) FROM biome_cells bc JOIN plans p ON p.id = bc.plan_id WHERE p.slug = ?',
            [self::CLONE]
        ));
    }

    public function testClonePlanRefusesExistingTargetAndUnknownSource(): void
    {
        $service = new PlanAdminService();
        $this->seedSourcePlan();

        try {
            $service->clonePlan(self::SRC, self::SRC);
            $this->fail('Cible existante acceptée');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(404);
        $service->clonePlan('plan_test_adm_absent', self::CLONE);
    }

    /** A paused import of the deleted plan would resume past its coords. */
    public function testDeletePlanForgetsAPausedImport(): void
    {
        $this->seedSourcePlan();
        $this->link->executeStatement(
            'INSERT INTO plan_import_progress (fingerprint, plan, step, total, updated_at) VALUES (?, ?, 3, 9, NOW())',
            [str_repeat('a', 64), self::SRC]
        );

        (new PlanAdminService())->deletePlan(self::SRC);

        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM plan_import_progress WHERE plan = ?', [self::SRC]));
    }

    public function testDeletePlanIsBlockedByARealPlayerEvenForced(): void
    {
        $this->seedSourcePlan();
        $coordsId = (int) $this->link->fetchOne('SELECT id FROM coords WHERE plan = ? LIMIT 1', [self::SRC]);
        /* The shared seed already minted this character; put it on the plan,
           which is what this case is about. */
        $this->seedBuilder();
        $this->link->executeStatement(
            'UPDATE players SET coords_id = ? WHERE id = ?',
            [$coordsId, self::PLAYER_ID]
        );

        $service = new PlanAdminService();
        $preflight = $service->deletePreflight(self::SRC);
        $this->assertSame('players', $preflight['blockers'][0]['check']);
        $this->assertFalse($preflight['blockers'][0]['forceable']);

        try {
            $service->deletePlan(self::SRC, true);
            $this->fail('Suppression acceptée malgré un joueur présent');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }
        $this->assertGreaterThan(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::SRC]));
    }

    /**
     * Un bâtiment n'est pas un joueur, et il ne survit pas à la purge.
     *
     * Le service reconnaissait ses habitants au SIGNE de leur identifiant :
     * un bâtiment, positif depuis la conversion des murs, était compté comme
     * un joueur — l'écran de zone dangereuse annonçait des centaines de
     * joueurs sur des plans qui n'en avaient aucun — puis survivait à la
     * cascade et faisait échouer la suppression des coords sur la clé
     * étrangère, annulant la purge entière.
     */
    public function testBuildingIsNotCountedAsPlayerAndIsCascaded(): void
    {
        $this->seedSourcePlan();
        $coordsId = (int) $this->link->fetchOne('SELECT id FROM coords WHERE plan = ? LIMIT 1', [self::SRC]);

        $this->link->executeStatement(
            'INSERT INTO players (id, player_type, name, coords_id, race) VALUES (?, ?, ?, ?, ?)',
            [self::BUILDING_ID, 'building', 'Mur de test plans', $coordsId, 'mur_pierre']
        );
        // Les satellites qui bloquaient la suppression avant correction.
        $this->link->executeStatement(
            "INSERT INTO buildings (player_id, build_state) VALUES (?, 'built')",
            [self::BUILDING_ID]
        );
        $this->link->executeStatement(
            "INSERT INTO players_options (player_id, name) VALUES (?, 'raceHint')",
            [self::BUILDING_ID]
        );
        $this->link->executeStatement(
            "INSERT INTO players_bonus (player_id, name, n) VALUES (?, 'pv', -12)",
            [self::BUILDING_ID]
        );

        $service = new PlanAdminService();

        $counts = $service->countCharactersOnPlan(self::SRC);
        $this->assertSame(0, (int) $counts['players'], 'un bâtiment n\'est pas un joueur');

        $report = $service->deletePlan(self::SRC, true);

        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::SRC]));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM players WHERE id = ?', [self::BUILDING_ID]));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM buildings WHERE player_id = ?', [self::BUILDING_ID]));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM players_options WHERE player_id = ?', [self::BUILDING_ID]));
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM players_bonus WHERE player_id = ?', [self::BUILDING_ID]));
    }

    public function testDeletePlanForcedCascadesNpcsAndRemovesEverything(): void
    {
        $this->seedSourcePlan();
        $coordsId = (int) $this->link->fetchOne('SELECT id FROM coords WHERE plan = ? LIMIT 1', [self::SRC]);
        $this->link->executeStatement(
            /* player_type explicite : le service ne reconnaît plus un PNJ au
             * signe de son identifiant. Player::put_player($name,$race,pnj:true)
             * écrit 'npc' depuis toujours ; la fixture s'appuyait sur la seule
             * convention d'id, qui ne distingue plus un PNJ d'un bâtiment. */
            'INSERT INTO players (id, player_type, name, coords_id, race) VALUES (?, ?, ?, ?, ?)',
            [self::NPC_ID, 'npc', 'PNJ de test plans', $coordsId, 'nain']
        );

        $service = new PlanAdminService();

        // Sans force : le PNJ bloque
        try {
            $service->deletePlan(self::SRC);
            $this->fail('Suppression acceptée malgré un PNJ');
        } catch (RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
        }

        $report = $service->deletePlan(self::SRC, true);

        $this->assertSame(1, $report['npcs']);
        $this->assertSame(3, $report['coords']);
        $this->assertNull($this->link->fetchOne('SELECT 1 FROM players WHERE id = ?', [self::NPC_ID]) ?: null);
        $this->assertSame(0, (int) $this->link->fetchOne('SELECT COUNT(*) FROM coords WHERE plan = ?', [self::SRC]));
        foreach (['tiles', 'elements'] as $layer) {
            $this->assertSame(
                0,
                (int) $this->link->fetchOne(
                    'SELECT COUNT(*) FROM map_' . $layer . ' m JOIN coords c ON c.id = m.coords_id WHERE c.plan = ?',
                    [self::SRC]
                )
            );
        }
        $this->assertNull($this->readConfig(self::SRC));
        $this->assertContains('config du plan (base)', $report['files']);
    }

    /**
     * Un bâtiment n'est pas une ligne de carte mais une ENTITÉ : la boucle
     * des couches ne le voyait pas, donc un clone le perdait. Sans effet tant
     * que c'étaient des murs ; le jour où l'autel devient une entité, cloner
     * un plan lui retire ses autels.
     */
    public function testCloneCarriesDecorBuildingsButNotWhatAPlayerBuilt(): void
    {
        $this->seedSourcePlan();

        $coords = (object) ['x' => 0, 'y' => 0, 'z' => 0, 'plan' => self::SRC];
        $buildings = new \App\Service\BuildingService();
        $buildings->place('barricade', $coords, null, '', null, overScenery: true);

        /* Une case libre à soi : (0,1) porte déjà un élément du seed, et une
           case occupée fait refuser la pose. */
        $this->link->executeStatement(
            'INSERT INTO coords (x, y, z, plan) VALUES (5, 5, 0, ?)',
            [self::SRC]
        );

        $owned = (object) ['x' => 5, 'y' => 5, 'z' => 0, 'plan' => self::SRC];

        $buildings->place('barricade', $owned, $this->seedBuilder(), '', null, overScenery: true);

        (new PlanAdminService())->clonePlan(self::SRC, self::CLONE);

        $onClone = $this->link->fetchAllAssociative(
            "SELECT p.race, p.owner_id FROM buildings b
               JOIN players p ON p.id = b.player_id
               JOIN coords c ON c.id = p.coords_id
              WHERE c.plan = ?",
            [self::CLONE]
        );

        $this->assertCount(1, $onClone, 'le décor suit, ce qu\'un joueur a bâti reste chez lui');
        $this->assertSame('barricade', $onClone[0]['race']);
        $this->assertNull($onClone[0]['owner_id']);
    }

    /**
     * Une structure tient une case par son `coords_id` : elle retient la clé
     * étrangère au moment de supprimer les coordonnées. Absente du bilan, la
     * suppression le passait puis échouait sur une erreur de base.
     */
    public function testDeletePreflightRefusesAPlanHoldingStructures(): void
    {
        $this->seedSourcePlan();

        (new \App\Service\BuildingService())->place(
            'barricade',
            (object) ['x' => 0, 'y' => 0, 'z' => 0, 'plan' => self::SRC],
            null,
            '',
            null,
            overScenery: true
        );

        $preflight = (new PlanAdminService())->deletePreflight(self::SRC);

        $structures = array_values(array_filter(
            $preflight['blockers'],
            static fn(array $b): bool => $b['check'] === 'structures'
        ));

        $this->assertCount(1, $structures, 'le bilan doit nommer les structures');
        $this->assertSame(1, $structures[0]['count']);
        $this->assertTrue($structures[0]['forceable'], 'la suppression forcée les emporte déjà');
    }

    /**
     * Plan source de fixture : 3 coords en z=0, une tuile, deux murs (dont
     * un construit par un joueur réel existant), un élément avec endTime,
     * et une config de plan.
     */
    private function seedSourcePlan(): void
    {
        $ids = [];
        foreach ([[0, 0], [1, 0], [0, 1]] as [$x, $y]) {
            $this->link->executeStatement(
                'INSERT INTO coords (x, y, z, plan) VALUES (?, ?, 0, ?)',
                [$x, $y, self::SRC]
            );
            $ids[$x . ',' . $y] = (int) $this->link->lastInsertId();
        }

        $this->link->executeStatement(
            'INSERT INTO map_tiles (coords_id, name, foreground) VALUES (?, ?, 0)',
            [$ids['0,0'], 'grass']
        );
        $this->link->executeStatement(
            'INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 0)',
            [$ids['0,1'], 'feu_test']
        );
        // Dated = the game's: never cloned
        $this->link->executeStatement(
            'INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 12345)',
            [$ids['0,0'], 'sang_test']
        );

        (new PlanConfigService())->replace(self::SRC, ['name' => 'Source de test', 'player_visibility' => false]);
    }

    /**
     * Deux ressources sur le plan source : une debout, une à sec.
     *
     * À part du seed commun : une ressource est une ENTITÉ, et les cas de
     * suppression comptent les habitants d'un plan — leur faire porter des
     * arbres leur ferait dire autre chose que ce qu'ils vérifient.
     */
    private function seedSourceResources(): void
    {
        foreach ([['arbre1', 1, 0, -1], ['arbre2', 0, 1, -2]] as [$name, $x, $y, $damages]) {
            $coordsId = (int) $this->link->fetchOne(
                'SELECT id FROM coords WHERE plan = ? AND z = 0 AND x = ? AND y = ?',
                [self::SRC, $x, $y]
            );

            $this->plantResource($this->link, $name, $coordsId, self::SRC, $x, $y, 0, $damages);
        }
    }

    /** The fixture character every player-built row hangs from. */
    private function seedBuilder(): int
    {
        $this->link->executeStatement(
            "INSERT IGNORE INTO players (id, player_type, name, race) VALUES (?, 'real', ?, ?)",
            [self::PLAYER_ID, 'Bâtisseur de test plans', 'nain']
        );

        return self::PLAYER_ID;
    }

    private function cleanupFixtures(): void
    {
        if ($this->link === null) {
            return;
        }

        /* Map layers first: a player-built wall holds its builder by foreign
           key, so the character cannot leave before what it built. */
        foreach (['tiles', 'elements', 'foregrounds', 'triggers', 'dialogs', 'items'] as $layer) {
            $this->link->executeStatement(
                "DELETE m FROM map_{$layer} m JOIN coords c ON c.id = m.coords_id WHERE c.plan LIKE 'plan_test_adm_%'"
            );
        }

        foreach (['buildings', 'players_options', 'players_bonus'] as $satellite) {
            $this->link->executeStatement(
                "DELETE FROM {$satellite} WHERE player_id IN (?, ?, ?)",
                [self::PLAYER_ID, self::NPC_ID, self::BUILDING_ID]
            );
        }

        $this->link->executeStatement(
            'DELETE FROM players WHERE id IN (?, ?, ?)',
            [self::PLAYER_ID, self::NPC_ID, self::BUILDING_ID]
        );
        /* Le clone POSE des entités : elles retiennent les coordonnées par
           leur clé étrangère, et sans elles le nettoyage échouait. */
        foreach ($this->link->fetchFirstColumn(
            "SELECT p.id FROM players p JOIN coords c ON c.id = p.coords_id WHERE c.plan LIKE 'plan_test_adm_%'"
        ) as $entityId) {
            $this->link->executeStatement('DELETE FROM entity_cells WHERE player_id = ?', [(int) $entityId]);
            /* Le satellite d'abord : `fk_buildings_player` n'a pas de cascade,
               c'est le service qui le défait à la main partout ailleurs. */
            foreach (['buildings', 'resources'] as $satellite) {
                $this->link->executeStatement("DELETE FROM {$satellite} WHERE player_id = ?", [(int) $entityId]);
            }
            \App\Service\BuildingService::deleteEntityRows($this->link, (int) $entityId);
        }

        $this->link->executeStatement(
            "DELETE ec FROM entity_cells ec JOIN coords c ON c.id = ec.coords_id WHERE c.plan LIKE 'plan_test_adm_%'"
        );
        $this->link->executeStatement("DELETE FROM coords WHERE plan LIKE 'plan_test_adm_%'");

        $this->link->executeStatement("DELETE FROM plans WHERE slug LIKE 'plan_test_adm_%'");
        // After the plans: their biomes hold the type by a RESTRICT key
        $this->link->executeStatement("DELETE FROM biome_types WHERE name = 'plan_test_adm_type'");
        $this->link->executeStatement("DELETE FROM plan_import_progress WHERE plan LIKE 'plan_test_adm_%'");
        PlanService::forget();
        // L'identity map gagnerait sur la base : une entité Plan d'un test
        // précédent masquerait la ligne recréée.
        \App\Factory\EntityManagerFactory::getEntityManager()->clear();
    }

    /** Config courante du plan (forme JSON legacy), ou null. */
    private function readConfig(string $plan): ?array
    {
        PlanService::forget($plan);

        return (new PlanConfigService())->readFull($plan);
    }
}
