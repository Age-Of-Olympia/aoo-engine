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
    /** Layers that are plain rows of a `map_*` table. */
    private const TABLE_LAYERS = ['map_tiles', 'map_triggers', 'map_dialogs', 'map_elements', 'map_marks', 'map_materials'];

    /** Every layer a cell can be emptied of, in the order the eraser runs. */
    public const LAYERS = [...self::TABLE_LAYERS, 'map_foregrounds', 'buildings', self::PLACED_OBJECTS, 'ressource', 'plante', 'route'];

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
     * @return list<string> notices for what was left on purpose
     */
    public function eraseAll(int $coordsId): array
    {
        $notices = [];

        foreach (self::LAYERS as $layer) {
            $notices = array_merge($notices, $this->eraseLayer($coordsId, $layer));
        }

        return $notices;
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
            in_array($layer, self::TABLE_LAYERS, true) => $this->deleteRows($layer, $coordsId, $only),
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

    /**
     * A scenery piece takes its whole figure with it, and the cell's shade.
     *
     * @return list<string>
     */
    private function eraseScenery(int $coordsId): array
    {
        $objects = new SceneryObjectService();
        $cells = [$coordsId];

        foreach ($this->conn->fetchFirstColumn('SELECT name FROM map_foregrounds WHERE coords_id = ?', [$coordsId]) as $name) {
            $cells = array_merge($cells, $objects->objectCellsAt($coordsId, (string) $name));
        }

        $cells = array_values(array_unique(array_map('intval', $cells)));

        $this->conn->executeStatement('DELETE FROM map_foregrounds WHERE coords_id IN (' . implode(',', $cells) . ')');
        $objects->removeEntitiesOn($cells);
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
        $family = SceneryFootprintDeriver::splitPiece((string) $name)[0];
        $objects = new SceneryObjectService();
        $cells = $objects->objectCellsAt($coordsId, (string) $name);
        $pieces = $this->conn->fetchAllKeyValue('SELECT id, name FROM map_foregrounds WHERE coords_id IN (?)', [$cells], [ArrayParameterType::INTEGER]);
        $figure = array_keys(array_filter($pieces, static fn (string $piece): bool => SceneryFootprintDeriver::splitPiece($piece)[0] === $family));
        $this->conn->executeStatement('DELETE FROM map_foregrounds WHERE id IN (?)', [$figure], [ArrayParameterType::INTEGER]);
        $objects->removeEntitiesOn($cells, $family);

        return [];
    }
}
