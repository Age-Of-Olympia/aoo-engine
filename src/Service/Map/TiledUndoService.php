<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Undo in the game's map editor (tiled.php), for one admin's session: before
 * each change, the rows of the cells it touches are copied; undoing puts
 * them back as they were, ids included.
 *
 * Buildings, resources, plants and roads are linked records: one just placed
 * goes away again, one removed does not come back. Those actions, and the
 * scenery, stay in the list as not undoable, so undo says so.
 */
final class TiledUndoService
{
    /** The layer tables a change of the editor writes plain rows to */
    public const TABLES = ['map_tiles', 'map_triggers', 'map_dialogs', 'map_elements', 'map_marks', 'map_materials'];
    /** Actions kept per session */
    public const DEPTH = 20;
    /** The eraser asks from there, whatever the cells hold */
    private const MANY_CELLS = 50;
    /** Rows per statement */
    private const BATCH = 1000;
    private const ENTITIES = ['building', 'resource', 'plant', 'route', 'item'];
    /** What does not come back once removed: the entities and the scenery */
    private const LASTING = [
        'building' => ['bâtiment', 'bâtiments'],
        'item' => ['objet posé', 'objets posés'],
        'resource' => ['ressource', 'ressources'],
        'plant' => ['plante', 'plantes'],
        'route' => ['route', 'routes'],
        'scenery' => ['morceau de décor', 'morceaux de décor'],
    ];

    /** What each kind of change is called, and how it is undone: its rows put back, what it placed removed, or not at all */
    private const ACTIONS = [
        'tiles' => ['pose d\'un sol', 'rows'],
        'elements' => ['pose d\'un élément', 'rows'],
        'marks' => ['pose d\'une marque', 'rows'],
        'triggers' => ['pose d\'un déclencheur', 'rows'],
        'dialogs' => ['pose d\'un dialogue', 'rows'],
        'materials' => ['pose d\'une matière', 'rows'],
        'shade' => ['ombre', 'rows'],
        'eraser' => ['gomme', 'rows'],
        'delete' => ['suppression', 'rows'],
        'biome_brush' => ['pinceau de biome', 'rows'],
        'resources' => ['pose d\'une ressource', 'placed'],
        'plants' => ['pose d\'une plante', 'placed'],
        'routes' => ['pose d\'une route', 'placed'],
        'buildings' => ['pose d\'un bâtiment', 'placed'],
        'delete_entity' => ['suppression', null],
        'object_complete' => ['figure de décor complétée', null],
        'foregrounds' => ['pose de décor', null],
        'harvest_mode' => ['épuisement d\'une ressource', null],
    ];

    private Connection $db;

    /**
     * @var list<array{label: string, place: ?array{plan: string, z: int, x: int, y: int}, rows: ?string, placed: list<int>, lost: bool}>
     *      `rows`: the cells' snapshot, packed; `placed`: the entities to remove; `lost`: the eraser took more than rows
     */
    private array $stack;

    /** @var array{cells: list<int>, entities: list<int>}|null what stood on the cells before entities are placed */
    private ?array $before = null;

    /**
     * @param array<int, mixed> $stack the session's list, by reference
     */
    public function __construct(array &$stack, ?Connection $db = null)
    {
        $this->stack = &$stack;
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Before the change: keeps what undoing it needs.
     *
     * @param list<int> $coordsIds
     */
    public function record(string $type, array $coordsIds): void
    {
        [$label, $undoneBy] = self::ACTIONS[$type] ?? [$type, null];
        $this->before = $undoneBy === 'placed' ? ['cells' => $coordsIds, 'entities' => $this->entitiesOn($coordsIds)] : null;
        $place = $this->place($coordsIds);
        $this->stack[] = [
            'label' => $label . self::where($place, count($coordsIds)),
            'place' => $place,
            // The brush writes grounds only, on thousands of cells
            'rows' => $undoneBy === 'rows' ? $this->snapshot($coordsIds, $type === 'biome_brush' ? ['map_tiles'] : self::TABLES) : null,
            'placed' => [],
            'lost' => $type === 'eraser' && $this->lasting($coordsIds) !== [],
        ];
        $this->stack = array_slice($this->stack, -self::DEPTH);
    }

    /**
     * What to ask before the eraser empties these cells; null when nothing is lost and they are few.
     *
     * @param list<int> $coordsIds
     */
    public function eraserQuestion(array $coordsIds): ?string
    {
        $lasting = $this->lasting($coordsIds);
        $cells = count($coordsIds) > 1 ? 'les ' . count($coordsIds) . ' cases' : 'la case';

        return match (true) {
            $lasting !== [] => 'Vider ' . $cells . ' retirera aussi, sans annulation possible : ' . implode(', ', $lasting) . '. Continuer ?',
            count($coordsIds) > self::MANY_CELLS => 'Vider ' . $cells . ' ?',
            default => null,
        };
    }

    /**
     * What the eraser would take from these cells for good, in words.
     *
     * @param list<int> $coordsIds
     * @return list<string> « 2 plantes »…, empty when an undo gives everything back
     */
    private function lasting(array $coordsIds): array
    {
        $counts = array_count_values($this->db->fetchFirstColumn(
            'SELECT player_type FROM players WHERE id IN (?)',
            [$this->entitiesOn($coordsIds)],
            [ArrayParameterType::INTEGER]
        ));
        $counts['scenery'] = (int) $this->db->fetchOne('SELECT COUNT(*) FROM map_foregrounds WHERE coords_id IN (?)', [$coordsIds], [ArrayParameterType::INTEGER]);
        $said = [];
        foreach (self::LASTING as $kind => [$one, $many]) {
            $n = $counts[$kind] ?? 0;
            if ($n > 0) {
                $said[] = $n . ' ' . ($n > 1 ? $many : $one);
            }
        }

        return $said;
    }

    /** After the change: what it placed, unless something had to go for it. */
    public function settle(): void
    {
        if ($this->before === null) {
            return;
        }
        $now = $this->entitiesOn($this->before['cells']);
        if (array_diff($this->before['entities'], $now) === []) {
            $this->stack[array_key_last($this->stack)]['placed'] = array_values(array_diff($now, $this->before['entities']));
        }
        $this->before = null;
    }

    /** Drops the last action recorded: nothing changed after all. */
    public function forget(): void
    {
        array_pop($this->stack);
        $this->before = null;
    }

    /** @return array{label: string, undoable: bool}|null the action an undo would take back, null when there is none */
    public function next(): ?array
    {
        $last = $this->stack[count($this->stack) - 1] ?? null;

        return $last === null ? null : ['label' => $last['label'], 'undoable' => self::undoable($last)];
    }

    /**
     * Takes back the last action. One that cannot be leaves the list, and
     * what the next undo will take back is named first.
     *
     * @return array{notes: list<string>, refusals: list<string>, place: ?array{plan: string, z: int, x: int, y: int}} `place`: where something changed
     */
    public function undo(): array
    {
        $last = array_pop($this->stack);
        if ($last === null) {
            return ['notes' => ['Rien à annuler.'], 'refusals' => [], 'place' => null];
        }
        if (!self::undoable($last)) {
            $next = $this->next();

            return [
                'notes' => $next === null ? [] : ['Annuler de nouveau s\'appliquera à : ' . $next['label'] . '.'],
                'refusals' => ['Impossible d\'annuler : ' . $last['label'] . '.'],
                'place' => null,
            ];
        }
        if ($last['rows'] !== null) {
            $this->restore($last['rows']);
        } elseif (!$this->removePlaced($last['placed'])) {
            return ['notes' => [], 'refusals' => ['Rien à retirer : ' . $last['label'] . '.'], 'place' => null];
        }

        return [
            'notes' => ['Annulé : ' . $last['label'] . '.'],
            'refusals' => $last['lost'] ? ['Les bâtiments, ressources, plantes, routes et décors effacés ne reviennent pas.'] : [],
            'place' => $last['place'],
        ];
    }

    /** @param array{rows: ?string, placed: list<int>} $action */
    private static function undoable(array $action): bool
    {
        return $action['rows'] !== null || $action['placed'] !== [];
    }

    /** @param array{plan: string, z: int, x: int, y: int}|null $place */
    private static function where(?array $place, int $cells): string
    {
        if ($place === null) {
            return '';
        }
        $plan = plans()->read($place['plan']);

        return ($cells > 1 ? ', ' . $cells . ' cases vers ' : ', case ') . $place['x'] . ',' . $place['y'] . ' (' . ($plan->name ?? $place['plan']) . ', z ' . $place['z'] . ')';
    }

    /**
     * The cell in the middle of those changed.
     *
     * @param list<int> $coordsIds
     * @return array{plan: string, z: int, x: int, y: int}|null
     */
    private function place(array $coordsIds): ?array
    {
        $cell = $this->db->fetchAssociative('SELECT plan, z, x, y FROM coords WHERE id = ?', [$coordsIds[intdiv(count($coordsIds), 2)] ?? 0]);

        return $cell === false ? null : ['plan' => (string) $cell['plan'], 'z' => (int) $cell['z'], 'x' => (int) $cell['x'], 'y' => (int) $cell['y']];
    }

    /**
     * @param list<int> $coordsIds
     * @return list<int>
     */
    private function entitiesOn(array $coordsIds): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT id FROM players WHERE coords_id IN (?) AND player_type IN (?)
             UNION SELECT p.id FROM entity_cells ec JOIN players p ON p.id = ec.player_id WHERE ec.coords_id IN (?) AND p.player_type IN (?)',
            [$coordsIds, self::ENTITIES, $coordsIds, self::ENTITIES],
            [ArrayParameterType::INTEGER, ArrayParameterType::STRING, ArrayParameterType::INTEGER, ArrayParameterType::STRING]
        ));
    }


    /**
     * @param list<int> $ids those of them still on the map go, as the eraser removes them
     * @return bool whether one went
     */
    private function removePlaced(array $ids): bool
    {
        $types = $this->db->fetchAllKeyValue('SELECT id, player_type FROM players WHERE id IN (?) AND coords_id IS NOT NULL', [$ids], [ArrayParameterType::INTEGER]);
        $buildings = new BuildingService();
        $ground = [];
        $removed = false;
        foreach ($types as $id => $type) {
            if (!in_array($type, ['building', 'item'], true)) {
                $ground[] = $id;
                continue;
            }
            // A chest stays once it holds something
            $removed = ($type === 'building' ? $buildings->vanish($id) : $buildings->remove($id)) || $removed;
        }
        (new ResourceObjectService($this->db))->removeEntities($ground);

        return $removed || $ground !== [];
    }

    /**
     * The cells as they are, packed: a biome has thousands of them, and the
     * session is read at every request.
     *
     * @param list<int> $coordsIds
     * @param list<string> $tables
     */
    private function snapshot(array $coordsIds, array $tables): string
    {
        $shades = [];
        $rows = array_fill_keys($tables, []);
        foreach (array_chunk($coordsIds, self::BATCH) as $chunk) {
            $shades += $this->db->fetchAllKeyValue('SELECT id, shade FROM coords WHERE id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
            foreach ($tables as $table) {
                array_push($rows[$table], ...$this->db->fetchAllAssociative('SELECT * FROM ' . $table . ' WHERE coords_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]));
            }
        }

        return (string) gzcompress(serialize(['shades' => $shades, 'rows' => $rows]));
    }

    private function restore(string $packed): void
    {
        ['shades' => $shades, 'rows' => $rows] = unserialize((string) gzuncompress($packed), ['allowed_classes' => false]);
        $this->db->transactional(function () use ($shades, $rows): void {
            foreach ($rows as $table => $before) {
                foreach (array_chunk(array_keys($shades), self::BATCH) as $chunk) {
                    $this->db->executeStatement('DELETE FROM ' . $table . ' WHERE coords_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
                }
                foreach (array_chunk($before, self::BATCH) as $chunk) {
                    $this->insert($table, $chunk);
                }
            }
            foreach (array_unique($shades) as $shade) {
                foreach (array_chunk(array_keys($shades, $shade, true), self::BATCH) as $chunk) {
                    $this->db->executeStatement('UPDATE coords SET shade = ? WHERE id IN (?)', [$shade, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
                }
            }
        });
        foreach (array_chunk(array_keys($shades), self::BATCH) as $chunk) {
            BoardChanges::cellId(...$chunk);
        }
    }

    /** @param non-empty-list<array<string, mixed>> $rows all with the table's columns */
    private function insert(string $table, array $rows): void
    {
        $columns = array_keys($rows[0]);
        $row = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        $this->db->executeStatement(
            'INSERT INTO ' . $table . ' (`' . implode('`,`', $columns) . '`) VALUES ' . implode(',', array_fill(0, count($rows), $row)),
            array_merge(...array_map('array_values', $rows))
        );
    }
}
