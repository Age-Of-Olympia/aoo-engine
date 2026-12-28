<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Empties a cell of the map editor, one layer at a time (the info panel's
 * « Supprimer ») or all of them (the eraser) — one list, so the two gestures
 * cannot drift apart again. Characters and ground items are not map content:
 * no layer holds them.
 */
final class TileEraserService
{
    /** Layers with an entity or a figure behind them, in the order the eraser runs */
    private const LINKED_LAYERS = ['map_foregrounds', 'buildings', self::PLACED_OBJECTS, 'ressource', 'plante', 'route'];

    /** Rows per statement */
    private const BATCH = 1000;

    /** Placed objects (chests…): item exemplars standing on the cell, no `buildings` row. */
    public const PLACED_OBJECTS = 'objet_pose';

    /** Lightens the cell by one shade step: undone the way it was painted. */
    public const SHADE_STEP = 'ombre';

    private Connection $conn;

    public function __construct(?Connection $conn = null)
    {
        $this->conn = $conn ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The eraser: everything on these cells, their shade too.
     *
     * @param list<int> $coordsIds
     * @return list<string> notices for what was left on purpose
     */
    public function eraseAll(array $coordsIds): array
    {
        foreach (array_chunk($coordsIds, self::BATCH) as $chunk) {
            foreach (TiledUndoService::TABLES as $table) {
                $this->conn->executeStatement("DELETE FROM {$table} WHERE coords_id IN (?)", [$chunk], [ArrayParameterType::INTEGER]);
            }
            $this->conn->executeStatement('UPDATE coords SET shade = 0 WHERE id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
        }
        $notices = [];
        // A figure or a building may already have gone with a cell before it
        foreach ($this->heldAmong($coordsIds) as $coordsId) {
            foreach (self::LINKED_LAYERS as $layer) {
                $notices = array_merge($notices, $this->eraseLayer($coordsId, $layer));
            }
        }

        return array_values(array_unique($notices));
    }

    /**
     * The cells where more than plain rows stand: most of a zone has none.
     *
     * @param list<int> $coordsIds
     * @return list<int>
     */
    private function heldAmong(array $coordsIds): array
    {
        $held = [];
        foreach (array_chunk($coordsIds, self::BATCH) as $chunk) {
            array_push($held, ...$this->conn->fetchFirstColumn(
                'SELECT coords_id FROM map_foregrounds WHERE coords_id IN (?) UNION SELECT coords_id FROM entity_cells WHERE coords_id IN (?) UNION SELECT coords_id FROM players WHERE coords_id IN (?)',
                [$chunk, $chunk, $chunk],
                [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER, ArrayParameterType::INTEGER]
            ));
        }

        return array_map('intval', $held);
    }

    /**
     * @param bool $force also remove buildings held by a player, a faction or still being built
     * @param ?int $only the one thing of the layer to remove (its row or its entity), null for all of them
     * @return list<string> notices for what was left on purpose
     * @throws \InvalidArgumentException on a layer this cell cannot be emptied of
     */
    public function eraseLayer(int $coordsId, string $layer, bool $force = false, ?int $only = null): array
    {
        $resources = new ResourceObjectService($this->conn);
        $chosen = static fn (array $ids): array => $only === null ? $ids : array_values(array_intersect($ids, [$only]));

        return match (true) {
            in_array($layer, TiledUndoService::TABLES, true) => $this->deleteRows($layer, $coordsId, $only),
            $layer === 'map_foregrounds' => $only === null ? $this->eraseScenery($coordsId) : $this->eraseFigure($coordsId, $only),
            $layer === 'buildings' => $this->eraseBuildings($coordsId, $force, $only),
            $layer === self::PLACED_OBJECTS => $this->erasePlacedObjects($coordsId, $force, $only),
            $layer === 'ressource' => $this->removeEntities($chosen($resources->idsOn($coordsId))),
            $layer === 'plante' => $this->removeEntities($chosen($this->plantsOn($coordsId))),
            $layer === 'route' => $this->removeEntities($chosen((new GroundLayerService())->roadsOn($coordsId))),
            $layer === self::SHADE_STEP => $this->lightenShade($coordsId),
            default => throw new \InvalidArgumentException('Couche inconnue : ' . $layer),
        };
    }

    /** @return list<string> */
    private function deleteRows(string $table, int $coordsId, ?int $only): array
    {
        $this->conn->delete($table, ['coords_id' => $coordsId] + ($only === null ? [] : ['id' => $only]));

        return [];
    }

    /**
     * @param list<int> $ids
     * @return list<string>
     */
    private function removeEntities(array $ids): array
    {
        (new ResourceObjectService($this->conn))->removeEntities($ids);

        return [];
    }

    /** @return list<int> */
    private function plantsOn(int $coordsId): array
    {
        return array_map('intval', $this->conn->fetchFirstColumn(
            "SELECT id FROM players WHERE player_type = 'plant' AND coords_id = ?",
            [$coordsId]
        ));
    }

    /** @return list<string> */
    private function lightenShade(int $coordsId): array
    {
        $this->conn->executeStatement('UPDATE coords SET shade = GREATEST(shade - 1, 0) WHERE id = ?', [$coordsId]);

        return [];
    }

    /** @return list<string> */
    private function eraseBuildings(int $coordsId, bool $force, ?int $only): array
    {
        $buildings = new BuildingService();
        $notices = [];

        foreach ($buildings->holdingCell($coordsId) as $building) {
            if ($only !== null && $building['player_id'] !== $only) {
                continue;
            }
            $held = $building['owner_id'] !== null || $building['faction'] !== '' || $building['build_state'] !== 'built';

            if ($held && !$force) {
                $notices[] = 'bâtiment #' . $building['player_id'] . ' protégé (propriétaire/faction/état)';
                continue;
            }

            // Shelved, not deleted: remove() would clear its players_logs history
            $buildings->vanish($building['player_id']);
        }

        return $notices;
    }

    /** @return list<string> */
    private function erasePlacedObjects(int $coordsId, bool $force, ?int $only): array
    {
        $buildings = new BuildingService();
        $notices = [];

        foreach ($buildings->placedObjectsOn($coordsId) as $object) {
            if ($only !== null && $object['player_id'] !== $only) {
                continue;
            }
            // A placed chest always has an owner or a faction: only what it holds is worth protecting.
            if ($object['holds'] && !$force) {
                $notices[] = 'objet #' . $object['player_id'] . ' protégé (contient des objets)';
                continue;
            }

            $buildings->remove($object['player_id'], $force);
        }

        return $notices;
    }

    /** @return list<string> */
    private function eraseScenery(int $coordsId): array
    {
        foreach ($this->conn->fetchFirstColumn('SELECT id FROM map_foregrounds WHERE coords_id = ?', [$coordsId]) as $pieceId) {
            $this->eraseFigure($coordsId, (int) $pieceId);
        }
        // A figure already missing its piece here
        (new SceneryObjectService())->removeEntitiesOn([$coordsId]);
        $this->conn->executeStatement('UPDATE coords SET shade = 0 WHERE id = ?', [$coordsId]);

        return [];
    }

    /**
     * One piece's figure, the others over the same cells left alone.
     *
     * @return list<string>
     */
    private function eraseFigure(int $coordsId, int $pieceId): array
    {
        $name = $this->conn->fetchOne('SELECT name FROM map_foregrounds WHERE id = ? AND coords_id = ?', [$pieceId, $coordsId]);
        if ($name === false) {
            return [];
        }
        $figure = $this->figureOf($coordsId, (string) $name);
        $this->conn->executeStatement('DELETE FROM map_foregrounds WHERE id IN (?)', [$figure['pieces']], [ArrayParameterType::INTEGER]);
        (new SceneryObjectService())->removeEntitiesOn($figure['cells'], $figure['family']);

        return [];
    }

    /**
     * The scenery pieces the eraser takes from these cells, their figures whole.
     *
     * @param list<int> $coordsIds
     */
    public function countScenery(array $coordsIds): int
    {
        $taken = [];
        foreach ($this->conn->fetchAllAssociative('SELECT id, coords_id, name FROM map_foregrounds WHERE coords_id IN (?)', [$coordsIds], [ArrayParameterType::INTEGER]) as $piece) {
            if (!isset($taken[$piece['id']])) {
                $taken += array_flip($this->figureOf((int) $piece['coords_id'], (string) $piece['name'])['pieces']);
            }
        }

        return count($taken);
    }

    /** @return array{family: string, cells: list<int>, pieces: list<int>} the figure a piece on this cell belongs to */
    private function figureOf(int $coordsId, string $name): array
    {
        $family = SceneryFootprintDeriver::splitPiece($name)[0];
        $cells = (new SceneryObjectService())->objectCellsAt($coordsId, $name);
        $pieces = $this->conn->fetchAllKeyValue('SELECT id, name FROM map_foregrounds WHERE coords_id IN (?)', [$cells], [ArrayParameterType::INTEGER]);

        return [
            'family' => $family,
            'cells' => $cells,
            'pieces' => array_keys(array_filter($pieces, static fn (string $piece): bool => SceneryFootprintDeriver::splitPiece($piece)[0] === $family)),
        ];
    }
}
