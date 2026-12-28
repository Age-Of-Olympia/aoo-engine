<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Undo in the game's map editor (tiled.php), for one admin's session: before
 * each change, the rows its tool writes on the cells it touches are copied;
 * undoing puts them back as they were, ids included, except on the cells
 * someone changed since.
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
    private const SHADE = 'shade';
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

    /** What each kind of change is called, and how it is undone: its rows put back (those of the tables given), what it placed removed, or not at all */
    private const ACTIONS = [
        'tiles' => ['pose d\'un sol', 'rows', ['map_tiles']],
        'elements' => ['pose d\'un élément', 'rows', ['map_elements']],
        'marks' => ['pose d\'une marque', 'rows', ['map_marks']],
        'triggers' => ['pose d\'un déclencheur', 'rows', ['map_triggers']],
        'materials' => ['pose d\'une matière', 'rows', ['map_materials']],
        'shade' => ['ombre', 'rows', []],
        'eraser' => ['gomme', 'rows', self::TABLES],
        // Of the one table asked
        'delete' => ['suppression', 'rows', []],
        'biome_brush' => ['pinceau de biome', 'rows', ['map_tiles']],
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
     * @var list<array{label: string, place: ?array{plan: string, z: int, x: int, y: int}, rows: ?string, after: ?string, placed: list<int>, lost: bool}>
     *      `rows`: the cells' snapshot, packed; `after`: what the change left there, packed; `placed`: the entities to remove; `lost`: the eraser took more than rows
     */
    private array $stack;

    /** @var array{cells: list<int>, tables: list<string>, shade: bool}|null the rows the change under way may write */
    private ?array $writing = null;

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
     * @param ?string $table the only table a deletion writes to
     */
    public function record(string $type, array $coordsIds, ?string $table = null): void
    {
        [$label, $undoneBy, $tables] = array_pad(self::ACTIONS[$type] ?? [$type, null], 3, []);
        $this->before = $undoneBy === 'placed' ? ['cells' => $coordsIds, 'entities' => $this->entitiesOn($coordsIds)] : null;
        $this->writing = $undoneBy === 'rows' ? [
            'cells' => $coordsIds,
            'tables' => $table === null ? $tables : [$table],
            'shade' => in_array($type, ['shade', 'eraser'], true),
        ] : null;
        $place = $this->place($coordsIds);
        $this->stack[] = [
            'label' => $label . self::where($place, count($coordsIds)),
            'place' => $place,
            'rows' => $this->writing === null ? null : self::pack($this->writing + ['rows' => $this->rowsOf(...$this->writing)]),
            'after' => null,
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
        $counts['scenery'] = (new TileEraserService($this->db))->countScenery($coordsIds);
        $said = [];
        foreach (self::LASTING as $kind => [$one, $many]) {
            $n = $counts[$kind] ?? 0;
            if ($n > 0) {
                $said[] = $n . ' ' . ($n > 1 ? $many : $one);
            }
        }

        return $said;
    }

    /** After the change: what it left, and what it placed unless something had to go for it. */
    public function settle(): void
    {
        if ($this->writing !== null) {
            $this->stack[array_key_last($this->stack)]['after'] = self::pack(self::marks($this->rowsOf(...$this->writing)));
            $this->writing = null;
        }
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
        $this->before = $this->writing = null;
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
     * @param ?string $expected the label the page shows: another tab may have added an action since
     * @return array{notes: list<string>, refusals: list<string>, place: ?array{plan: string, z: int, x: int, y: int}} `place`: where something changed
     */
    public function undo(?string $expected = null): array
    {
        $last = $this->stack[count($this->stack) - 1] ?? null;
        if ($last === null) {
            return ['notes' => ['Rien à annuler.'], 'refusals' => [], 'place' => null];
        }
        if ($expected !== null && $expected !== $last['label']) {
            return ['notes' => [], 'refusals' => ['La dernière action est maintenant : ' . $last['label'] . '. Annulez de nouveau pour la reprendre.'], 'place' => null];
        }
        array_pop($this->stack);
        if (!self::undoable($last)) {
            $next = $this->next();

            return [
                'notes' => $next === null ? [] : ['Annuler de nouveau s\'appliquera à : ' . $next['label'] . '.'],
                'refusals' => ['Impossible d\'annuler : ' . $last['label'] . '.'],
                'place' => null,
            ];
        }
        $left = 0;
        if ($last['rows'] !== null) {
            [$restored, $left] = $this->restore($last['rows'], $last['after']);
            if (!$restored) {
                return ['notes' => [], 'refusals' => ['Rien annulé : quelqu\'un a modifié la zone depuis (' . $last['label'] . ').'], 'place' => $last['place']];
            }
        } elseif (!$this->removePlaced($last['placed'])) {
            return ['notes' => [], 'refusals' => ['Rien à retirer : ' . $last['label'] . '.'], 'place' => null];
        }

        return [
            'notes' => ['Annulé : ' . $last['label'] . '.'],
            'refusals' => [
                ...($last['lost'] ? ['Les bâtiments, ressources, plantes, routes et décors effacés ne reviennent pas.'] : []),
                ...($left > 0 ? [($left > 1 ? $left . ' cases modifiées depuis restent telles quelles.' : 'Une case modifiée depuis reste telle quelle.')] : []),
            ],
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
     * The rows of these cells as they are, by table then cell; their shade
     * as a table of its own.
     *
     * @param list<int> $cells
     * @param list<string> $tables
     * @return array<string, array<int, list<array<string, mixed>>>>
     */
    private function rowsOf(array $cells, array $tables, bool $shade): array
    {
        $rows = array_fill_keys($tables, []) + ($shade ? [self::SHADE => []] : []);
        foreach (array_chunk($cells, self::BATCH) as $chunk) {
            foreach (array_keys($rows) as $table) {
                $sql = $table === self::SHADE ? 'SELECT id AS coords_id, shade FROM coords WHERE id IN (?)' : 'SELECT * FROM ' . $table . ' WHERE coords_id IN (?) ORDER BY id';
                foreach ($this->db->fetchAllAssociative($sql, [$chunk], [ArrayParameterType::INTEGER]) as $row) {
                    $rows[$table][(int) $row['coords_id']][] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * What tells whether a cell changed, lighter than its rows.
     *
     * @param array<string, array<int, list<array<string, mixed>>>> $rows
     * @return array<string, array<int, int>>
     */
    private static function marks(array $rows): array
    {
        return array_map(static fn (array $cells): array => array_map(static fn (array $row): int => crc32(serialize($row)), $cells), $rows);
    }

    /**
     * Packed: a biome has thousands of cells, and the session is read at every request.
     *
     * @param array<string, mixed> $kept
     */
    private static function pack(array $kept): string
    {
        return (string) gzcompress(serialize($kept));
    }

    /** @return array<string, mixed> */
    private static function unpack(string $packed): array
    {
        return unserialize((string) gzuncompress($packed), ['allowed_classes' => false]);
    }

    /**
     * Puts the rows back, but for the cells that no longer are as the change left them.
     *
     * @return array{bool, int} whether something was put back, and how many cells were left
     */
    private function restore(string $before, ?string $after): array
    {
        ['cells' => $cells, 'tables' => $tables, 'shade' => $shade, 'rows' => $rows] = self::unpack($before);
        $left = [];
        $restored = false;
        $this->db->transactional(function () use ($cells, $tables, $shade, $rows, $after, &$left, &$restored): void {
            $now = self::marks($this->rowsOf($cells, $tables, $shade));
            $then = $after === null ? $now : self::unpack($after);
            foreach ($rows as $table => $kept) {
                $same = array_values(array_filter($cells, static fn (int $cell): bool => ($now[$table][$cell] ?? null) === ($then[$table][$cell] ?? null)));
                $left += array_flip(array_diff($cells, $same));
                $restored = $restored || $same !== [];
                $back = array_merge(...array_values(array_intersect_key($kept, array_flip($same))));
                $table === self::SHADE ? $this->putShades($back) : $this->putRows($table, $same, $back);
            }
        });
        foreach (array_chunk($cells, self::BATCH) as $chunk) {
            BoardChanges::cellId(...$chunk);
        }

        return [$restored, count($left)];
    }

    /**
     * @param list<int> $cells
     * @param list<array<string, mixed>> $rows
     */
    private function putRows(string $table, array $cells, array $rows): void
    {
        foreach (array_chunk($cells, self::BATCH) as $chunk) {
            $this->db->executeStatement('DELETE FROM ' . $table . ' WHERE coords_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
        }
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $this->insert($table, $chunk);
        }
    }

    /** @param list<array<string, mixed>> $rows coords_id, shade */
    private function putShades(array $rows): void
    {
        $shades = array_column($rows, 'shade', 'coords_id');
        foreach (array_unique($shades) as $shade) {
            foreach (array_chunk(array_keys($shades, $shade, true), self::BATCH) as $chunk) {
                $this->db->executeStatement('UPDATE coords SET shade = ? WHERE id IN (?)', [$shade, $chunk], [ParameterType::INTEGER, ArrayParameterType::INTEGER]);
            }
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
