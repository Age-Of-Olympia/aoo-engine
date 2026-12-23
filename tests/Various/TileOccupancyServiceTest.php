<?php

namespace Tests\Various;

use App\Service\Map\EntityCellService;
use App\Service\Map\TileOccupancyService;
use App\Service\RaceService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\PlantsResourcesTrait;

/**
 * The STEP rule, extracted from `go.php` where it lived in three pieces that
 * each refused with an `alert()` and an `exit()`, so none was testable.
 *
 * Includes the point where extraction CORRECTED the original: an entity used
 * to block only on plans that had a JSON file.
 */
#[Group('items-baseline')]
class TileOccupancyServiceTest extends LegacyPlayerFixtureTestCase
{
    use PlantsResourcesTrait;

    private const PLAN = 'plan_test_pas';

    private TileOccupancyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new TileOccupancyService();
    }

    protected function tearDown(): void
    {
        $link = $this->link;

        $this->uprootResources($link, self::PLAN);

        $link->executeStatement(
            'DELETE l FROM map_triggers l JOIN coords c ON c.id = l.coords_id WHERE c.plan = ?',
            [self::PLAN]
        );
        $link->executeStatement(
            'DELETE e FROM map_elements e JOIN coords c ON c.id = e.coords_id WHERE c.plan = ?',
            [self::PLAN]
        );

        /* Cells written by hand here; the `coords` constraint is RESTRICT, so
         * a still-referenced cell would block the cleanup. */
        $link->executeStatement(
            'DELETE ec FROM entity_cells ec JOIN coords c ON c.id = ec.coords_id WHERE c.plan = ?',
            [self::PLAN]
        );

        parent::tearDown();

        $link->executeStatement('DELETE FROM coords WHERE plan = ?', [self::PLAN]);
    }

    public function testAnEmptyTileIsWalkable(): void
    {
        $this->assertNull($this->service->stepRefusal($this->coordsIdOn(self::PLAN, 0, 0), 1, true));
    }

    /**
     * What LIES on a tile holds nothing: it neither bars the step nor forbids
     * building. Ground loot never did, and it only became askable once it
     * gained a `coords_id` of its own — before that it lived in a table of
     * its own and no occupancy query could see it.
     */
    public function testDroppedLootHoldsNothing(): void
    {
        $entity = $this->createRealPlayer('OccupeJete');
        $coordsId = $this->coordsIdOn(self::PLAN, 7, 7);

        (new \App\Service\Map\EntityLocationService($this->link))
            ->dropOnCell((int) $entity->id, $coordsId);

        $this->assertNull(
            $this->service->stepRefusal($coordsId, 1, true),
            'on marche sur ce qui traîne'
        );
        $this->assertNull(
            $this->service->buildRefusal($coordsId),
            'et on construit par-dessus'
        );
    }

    /** Installed on a tile, the same entity holds it. */
    public function testAnInstalledEntityHoldsItsTile(): void
    {
        $entity = $this->createRealPlayer('OccupePose');
        $coordsId = $this->coordsIdOn(self::PLAN, 8, 8);

        (new \App\Service\Map\EntityLocationService($this->link))
            ->installOnCell((int) $entity->id, $coordsId);

        $this->assertNotNull(
            $this->service->buildRefusal($coordsId),
            'une entité posée occupe sa case'
        );
    }

    public function testAResourceBlocksTheStep(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 1, 0);
        $this->plantResource($this->link, 'arbre1', $id, self::PLAN, 1, 0);

        $this->assertSame('Arbre1 obstrue ton chemin.', $this->service->stepRefusal($id, 1, true));
    }

    /** A road is walked on even when its row says it blocks: the family decides. */
    public function testARoadNeverBlocksTheStep(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 5, 1);
        $type = 'gm_route_' . bin2hex(random_bytes(4));
        $roadId = 89995000;

        $this->link->executeStatement(
            "INSERT INTO races (code, name, label, description, playable, hidden, kind, structure_nature,
                                bleeds, wound_color, blocks_passage, blocks_projectiles, bgColor, color, faction, plan, pv)
             VALUES ('GM_ROUTE', ?, 'Gm route', '', 0, 1, 'structure', 'route',
                     '', '#8b4513', 1, 1, '#8b4513', 'black', '', '', 10)",
            [$type]
        );
        $this->link->executeStatement(
            "INSERT INTO players (id, name, race, coords_id, player_type) VALUES (?, 'Sentier', ?, ?, 'route')",
            [$roadId, $type, $id]
        );
        RaceService::clearCache();

        try {
            $this->assertNull($this->service->stepRefusal($id, 1, true));
            $this->assertSame([], $this->service->permanentlyBlocked([$id]));
        } finally {
            $this->link->executeStatement('DELETE FROM players WHERE id = ?', [$roadId]);
            $this->link->executeStatement('DELETE FROM races WHERE name = ?', [$type]);
            RaceService::clearCache();
        }
    }

    /** An EXHAUSTED resource blocks like any other. Legacy behaviour. */
    public function testAnExhaustedResourceStillBlocks(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 2, 0);
        $this->plantResource($this->link, 'arbre1', $id, self::PLAN, 2, 0, damages: -2);

        $this->assertNotNull($this->service->stepRefusal($id, 1, true));
    }

    public function testAForbiddenTriggerBlocksTheStep(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 3, 0);
        $this->link->executeStatement(
            "INSERT INTO map_triggers (name, coords_id, params) VALUES ('forbidden', ?, '')",
            [$id]
        );

        $this->assertSame('Impossible de se rendre à cet endroit.', $this->service->stepRefusal($id, 1, true));
    }

    /** Another trigger — a teleporter — blocks nothing. */
    public function testANonForbiddenTriggerDoesNotBlock(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 4, 0);
        $this->link->executeStatement(
            "INSERT INTO map_triggers (name, coords_id, params) VALUES ('tp', ?, '')",
            [$id]
        );

        $this->assertNull($this->service->stepRefusal($id, 1, true));
    }

    /** A structure is scenery: it blocks on plans with no JSON too. */
    public function testAStructureBlocksEvenWhenCharactersAreHidden(): void
    {
        $this->requireBuildingsOrSkip();
        $this->placeStructure('mur_pierre', 5, 0, self::PLAN);
        $id = $this->coordsIdOn(self::PLAN, 5, 0);

        $this->assertNotNull(
            $this->service->stepRefusal($id, 1, true),
            'un mur bloque, plan visible'
        );
        $this->assertNotNull(
            $this->service->stepRefusal($id, 1, false),
            'et il bloque AUSSI quand les personnages sont cachés — c\'est le décor'
        );
    }

    /** The other half of "blocking is being seen". */
    public function testACharacterOnlyBlocksWhenVisible(): void
    {
        $other = $this->createRealPlayer('GmObstacle');
        $id = $this->coordsIdOn(self::PLAN, 6, 0);
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$id, $other->id]);

        /* Un marcheur qui n'est PAS l'obstacle : on ne se barre pas soi-même.
         * Le `1` codé en dur ne marchait que par hasard, tant que l'id 1 était
         * un personnage du monde — sur une base neuve, la fixture le reçoit. */
        $mover = $this->createRealPlayer('GmMarcheur');

        $this->assertNotNull(
            $this->service->stepRefusal($id, (int) $mover->id, true),
            'personnage visible : il barre'
        );
        $this->assertNull(
            $this->service->stepRefusal($id, (int) $mover->id, false),
            'personnages cachés sur ce plan : il ne barre plus'
        );
    }

    /** Hidden mode also removes someone from the way, its option recorded twice too (nothing makes it unique). */
    public function testAnInvisibleCharacterDoesNotBlock(): void
    {
        $other = $this->createRealPlayer('GmDiscret');
        $id = $this->coordsIdOn(self::PLAN, 7, 0);
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$id, $other->id]);
        $this->link->executeStatement(
            "INSERT INTO players_options (player_id, name) VALUES (?, 'invisibleMode'), (?, 'invisibleMode')",
            [$other->id, $other->id]
        );

        $this->assertNull($this->service->stepRefusal($id, 1, true));
    }

    /** One does not block oneself. */
    public function testTheMoverDoesNotBlockHimself(): void
    {
        $me = $this->createRealPlayer('GmMoi');
        $id = $this->coordsIdOn(self::PLAN, 8, 0);
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$id, $me->id]);

        $this->assertNull($this->service->stepRefusal($id, (int) $me->id, true));
    }

    /** A teleporter cannot be landed on, can be stepped over, and can be built on — a frozen legacy divergence. */
    public function testTheThreeVerbsAnswerDifferentQuestions(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 9, 0);
        $this->link->executeStatement(
            "INSERT INTO map_triggers (name, coords_id, params) VALUES ('tp', ?, '')",
            [$id]
        );

        $this->assertNull($this->service->stepRefusal($id, 1, true), 'on marche sur un téléporteur');
        $this->assertFalse($this->service->isVacant($id), 'on n\'y atterrit pas');
        $this->assertNull($this->service->buildRefusal($id), 'et on peut y bâtir — divergence gelée');
    }

    public function testTheBatchFormAgreesWithTheSingleOne(): void
    {
        $free = $this->coordsIdOn(self::PLAN, 11, 0);
        $withResource = $this->coordsIdOn(self::PLAN, 12, 0);
        $forbidden = $this->coordsIdOn(self::PLAN, 13, 0);

        $this->plantResource($this->link, 'arbre1', $withResource, self::PLAN, 12, 0);
        $this->link->executeStatement(
            "INSERT INTO map_triggers (name, coords_id, params) VALUES ('forbidden', ?, '')",
            [$forbidden]
        );
        $ids = [$free, $withResource, $forbidden];
        $batch = $this->service->blockedForStep($ids, 1, true);

        $this->assertSame(
            [$withResource, $forbidden],
            array_values(array_filter($ids, static fn (int $id): bool => isset($batch[$id]))),
            'seules les deux cases occupées ressortent du lot'
        );

        foreach ($ids as $id) {
            $this->assertSame(
                $this->service->stepRefusal($id, 1, true),
                $batch[$id] ?? null,
                'même verdict, même motif, pour la case '. $id
            );
        }
    }

    /** Un lot vide ne pose aucune question à la base. */
    public function testTheBatchFormAcceptsAnEmptyList(): void
    {
        $this->assertSame([], $this->service->blockedForStep([], 1, true));
    }

    /** A genuinely empty tile is empty for all three verbs. */
    public function testAnEmptyTileSatisfiesTheThreeVerbs(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 10, 0);

        $this->assertNull($this->service->stepRefusal($id, 1, true));
        $this->assertTrue($this->service->isVacant($id));
        $this->assertNull($this->service->buildRefusal($id));
    }

    /** A 2×2 building used to block a quarter of itself. */
    public function testAnEntityBlocksEveryTileItHolds(): void
    {
        $this->requireBuildingsOrSkip();
        $wall = $this->placeStructure('mur_pierre', 20, 0, self::PLAN);

        $spread = $this->giveCell($wall, 21, 0, EntityCellService::ROLE_PART, self::PLAN);

        $this->assertNotNull(
            $this->service->stepRefusal($spread, 1, true),
            'la seconde case du mur barre le chemin comme la première'
        );
    }

    /**
     * A cell of a blocking type blocks, whatever its role — nothing can punch
     * a hole through one today, and nothing needs to.
     */
    public function testNoRoleOpensAHoleThroughABlockingType(): void
    {
        $this->requireBuildingsOrSkip();
        $wall = $this->placeStructure('mur_pierre', 22, 0, self::PLAN);

        $body = $this->giveCell($wall, 23, 0, EntityCellService::ROLE_PART, self::PLAN);

        $this->assertNotNull(
            $this->service->stepRefusal($body, 1, true),
            'the type decides, and this one blocks'
        );
    }

    /** What the Formes editor paints red is exactly what refuses the step, cell role by cell role. */
    public function testTheShapeEditorShowsWhatTheStepDoes(): void
    {
        $this->requireBuildingsOrSkip();
        $wall = $this->placeStructure('mur_pierre', 30, 0, self::PLAN);
        $blocksPassage = (new RaceService())->getRaceByName('mur_pierre')->blocksPassage();

        $roles = [EntityCellService::ROLE_PART, EntityCellService::ROLE_BLOCK, EntityCellService::ROLE_COVER,
                  EntityCellService::ROLE_FENCE, EntityCellService::ROLE_WALL, EntityCellService::ROLE_SCREEN];
        foreach ($roles as $i => $role) {
            $cell = $this->giveCell($wall, 31 + $i, 0, $role, self::PLAN);

            $this->assertSame(
                EntityCellService::blocksStep($role, true, $blocksPassage),
                $this->service->stepRefusal($cell, 1, true) !== null,
                "rôle {$role}"
            );
        }

        $this->assertFalse(
            EntityCellService::blocksStep(EntityCellService::ROLE_COVER, true, $blocksPassage),
            'une case verte se traverse, même sur un type qui bloque'
        );
    }

    /** A ghost: a character is solid by default, walked through once its cell is painted green. */
    public function testACharacterCellMarkedWalkableLetsThrough(): void
    {
        $ghost = $this->createRealPlayer('Fantome');
        $cell = $this->coordsIdOn(self::PLAN, 40, 0);
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$cell, (int) $ghost->id]);
        $mover = (int) $this->createRealPlayer('GmMarcheurFantome')->id;

        $this->assertNotNull($this->service->stepRefusal($cell, $mover, true), 'par défaut, un personnage bloque');
        $this->assertTrue(EntityCellService::blocksStep(EntityCellService::defaultRole('real'), false, true));

        $this->giveCell((int) $ghost->id, 40, 0, EntityCellService::ROLE_COVER, self::PLAN);

        $this->assertNull($this->service->stepRefusal($cell, $mover, true), 'case verte : on le traverse');
    }

    public function testABlockingCellStopsAPassableType(): void
    {
        $this->requireBuildingsOrSkip();
        $decor = $this->placeStructure('mur_pierre', 24, 0, self::PLAN);

        /* No passable structure is seeded, and this case must not depend on
         * catalogue content or it would be skipped everywhere. Through the
         * domain rather than SQL: Doctrine holds the race in memory, so a raw
         * write would escape it. */
        $entityManager = \App\Factory\EntityManagerFactory::getEntityManager();
        $race = $entityManager->getRepository(\App\Entity\Race::class)->findOneBy(['name' => 'mur_pierre']);

        if ($race === null) {
            $this->markTestSkipped('type mur_pierre absent du catalogue.');
        }

        $race->setBlocksPassage(false);
        $entityManager->flush();

        try {
            $this->assertNull(
                $this->service->stepRefusal($this->coordsIdOn(self::PLAN, 24, 0), 1, true),
                'le type se traverse, sans quoi le cas ne prouverait rien'
            );

            $solid = $this->giveCell($decor, 25, 0, 'block', self::PLAN);

            $this->assertNotNull(
                $this->service->stepRefusal($solid, 1, true),
                'la case dite bloquante barre le chemin malgré son type'
            );
        } finally {
            $race->setBlocksPassage(true);
            $entityManager->flush();
        }
    }

    /** One could build inside a building whose front could not be crossed. */
    public function testTheThreeVerbsAgreeOnTheWholeFootprint(): void
    {
        $this->requireBuildingsOrSkip();
        $wall = $this->placeStructure('mur_pierre', 30, 0, self::PLAN);

        $body = $this->giveCell($wall, 31, 0, EntityCellService::ROLE_PART, self::PLAN);

        $this->assertNotNull($this->service->stepRefusal($body, 1, true), 'on n\'y entre pas');
        $this->assertFalse($this->service->isVacant($body), 'on n\'y atterrit pas');
        $this->assertSame(
            'Case occupée par ' . $this->nameOf($wall) . '.',
            $this->service->buildRefusal($body),
            'et on n\'y bâtit pas'
        );
    }

    /** A role overrides the TYPE, never the visibility: blocking is being seen. */
    public function testABlockingCellDoesNotBetrayAHiddenCharacter(): void
    {
        $ghost = $this->createRealPlayer('GmOmbre');
        $cell = $this->giveCell((int) $ghost->id, 28, 0, 'block', self::PLAN);

        $this->link->executeStatement(
            "INSERT INTO players_options (player_id, name) VALUES (?, 'invisibleMode')",
            [$ghost->id]
        );

        $this->assertNull(
            $this->service->stepRefusal($cell, 1, true),
            'discret : sa case bloquante ne le dénonce pas'
        );
    }

    /** Both sources add up, so drift can never make a wall walk-through. */
    public function testADriftedEntityStillBlocksWhereItStands(): void
    {
        $this->requireBuildingsOrSkip();
        $wall = $this->placeStructure('mur_pierre', 26, 0, self::PLAN);

        $moved = $this->coordsIdOn(self::PLAN, 27, 0);
        $this->link->executeStatement('UPDATE players SET coords_id = ? WHERE id = ?', [$moved, $wall]);

        $this->assertNotNull(
            $this->service->stepRefusal($moved, 1, true),
            'là où le mur se trouve vraiment'
        );
        $this->assertNotNull(
            $this->service->stepRefusal($this->coordsIdOn(self::PLAN, 26, 0), 1, true),
            'et là où ses cases le croient encore : jamais moins que la vérité'
        );
    }

    /**
     * A player does not raise a wall through a statue; decor fills the tile
     * for building. Landing is another matter — one walks on decor, so one
     * lands on it.
     */
    public function testAPlayerCannotBuildOnSceneryButCanLandOnIt(): void
    {
        $this->requireBuildingsOrSkip();
        $decor = $this->placeStructure('mur_pierre', 60, 0, self::PLAN);

        $this->link->executeStatement(
            "UPDATE players SET player_type = 'scenery' WHERE id = ?",
            [$decor]
        );

        $id = $this->coordsIdOn(self::PLAN, 60, 0);

        $this->assertTrue($this->service->isVacant($id), 'decor does not fill a tile for landing');
        $this->assertSame(
            'Case occupée par ' . $this->nameOf($decor) . '.',
            $this->service->buildRefusal($id),
            'but a player does not build through it'
        );
    }

    /**
     * What one walks through (a road, a plant) one lands on; a wall one
     * does not. An element (water, lava…) takes a push, but a teleport
     * looking for a free tile avoids it.
     */
    public function testOneLandsOnARoadAndIsPushedIntoAnElementButNotTeleported(): void
    {
        $this->requireBuildingsOrSkip();
        $this->sowStructureType('route_test_pas', ['type_kind' => 'route', 'blocks_passage' => 0, 'blocks_projectiles' => 0]);
        $this->trackEntityId((new \App\Service\Map\EntityPlacementService())->create(
            'route',
            'route_test_pas',
            $this->coordsIdOn(self::PLAN, 70, 0),
            'Route',
            'img/routes/route_test_pas.png'
        ));
        $this->placeStructure('mur_pierre', 73, 0, self::PLAN);

        $this->assertFalse($this->service->isVacant($this->coordsIdOn(self::PLAN, 73, 0)), 'wall');
        $this->assertNotContains('70,0', \Classes\View::get_coords_taken($this->tile(0, 0, self::PLAN)), 'road');
        $this->assertContains('73,0', \Classes\View::get_coords_taken($this->tile(0, 0, self::PLAN)), 'wall');

        $element = $this->coordsIdOn(self::PLAN, 72, 0);
        $this->link->executeStatement('INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 0)', [$element, 'eau']);

        $this->assertTrue($this->service->isVacant($this->coordsIdOn(self::PLAN, 70, 0)), 'road');
        $this->assertTrue($this->service->isVacant($element), 'element: one is pushed into it');

        /* Around (71,0), radius 1: everything but the road holds an element. */
        foreach ([[70, -1], [71, -1], [72, -1], [70, 1], [71, 1], [72, 1]] as [$x, $y]) {
            $this->link->executeStatement(
                'INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 0)',
                [$this->coordsIdOn(self::PLAN, $x, $y), 'eau']
            );
        }
        $goCoords = (object) ['x' => 71, 'y' => 0, 'z' => 0, 'plan' => self::PLAN];

        $this->assertSame(
            $this->coordsIdOn(self::PLAN, 70, 0),
            (int) \Classes\View::get_free_coords_id_arround($goCoords, 1, avoidElements: true),
            'the only free neighbour is the road'
        );
    }

    /**
     * An animator placing from the editor may build over decor — tucking
     * something behind a statue is a legitimate gesture there.
     */
    public function testTheEditorMayBuildOverScenery(): void
    {
        $this->requireBuildingsOrSkip();
        $decor = $this->placeStructure('mur_pierre', 62, 0, self::PLAN);

        $this->link->executeStatement(
            "UPDATE players SET player_type = 'scenery' WHERE id = ?",
            [$decor]
        );

        $this->assertNull(
            $this->service->buildRefusal($this->coordsIdOn(self::PLAN, 62, 0), overScenery: true),
            'the editor is allowed through'
        );
    }

    public function testAnElementStopsThePlayerButNotTheEditor(): void
    {
        $id = $this->coordsIdOn(self::PLAN, 63, 0);
        $this->link->executeStatement(
            'INSERT INTO map_elements (coords_id, name, endTime) VALUES (?, ?, 0)',
            [$id, 'element_test_inconnu']
        );

        $this->assertSame(
            'Case occupée par un élément (element_test_inconnu).',
            $this->service->buildRefusal($id),
            'a player does not build on an element'
        );
        $this->assertNull(
            $this->service->buildRefusal($id, overScenery: true),
            'the editor is allowed through'
        );
    }

    /** La visibilité de plan se lit comme au rendu : pas de JSON = cachés. */
    public function testCharacterVisibilityMatchesTheRenderRule(): void
    {
        $this->assertFalse(TileOccupancyService::charactersVisibleOn(null), 'pas de JSON : cachés');
        $this->assertTrue(TileOccupancyService::charactersVisibleOn((object) []), 'JSON sans la clé : visibles');
        $this->assertTrue(
            TileOccupancyService::charactersVisibleOn((object) ['player_visibility' => true])
        );
        $this->assertFalse(
            TileOccupancyService::charactersVisibleOn((object) ['player_visibility' => false])
        );
    }

    private function nameOf(int $entityId): string
    {
        return (string) $this->link->fetchOne('SELECT name FROM players WHERE id = ?', [$entityId]);
    }
}
