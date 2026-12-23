<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * Undo in the game's map editor (tiled.php), for one admin's session: before
 * each change, the rows of the cells it touches are copied; undoing puts
 * them back as they were, ids included.
 *
 * Only what lives in plain rows per cell comes back: the six layer tables
 * and the shade. Buildings, resources, plants, scenery objects and routes go
 * through services that create linked records; their actions are recorded
 * as not undoable, so undo says so instead of restoring half of them.
 */
final class TiledUndoService
{
    /** The layer tables a change of the editor writes plain rows to */
    public const TABLES = ['map_tiles', 'map_triggers', 'map_dialogs', 'map_elements', 'map_marks', 'map_materials'];

    /** Actions kept per session */
    public const DEPTH = 20;

    /** What each kind of change is called, and whether it comes back */
    private const ACTIONS = [
        'tiles' => ['pose d\'un sol', true],
        'elements' => ['pose d\'un élément', true],
        'marks' => ['pose d\'une marque', true],
        'triggers' => ['pose d\'un déclencheur', true],
        'dialogs' => ['pose d\'un dialogue', true],
        'materials' => ['pose d\'une matière', true],
        'shade' => ['ombre', true],
        'eraser' => ['gomme', true],
        'delete' => ['suppression depuis le panneau de la case', true],
        'delete_entity' => ['suppression depuis le panneau de la case', false],
        'object_complete' => ['figure de décor complétée', false],
        'foregrounds' => ['pose de décor', false],
        'resources' => ['pose d\'une ressource', false],
        'plants' => ['pose d\'une plante', false],
        'routes' => ['pose d\'une route', false],
        'buildings' => ['pose d\'un bâtiment', false],
        'biome_brush' => ['pinceau de biome', false],
        'harvest_mode' => ['épuisement d\'une ressource', false],
    ];

    private Connection $db;

    /** @var list<array{label: string, cells: array<int, array{shade: int, rows: array<string, list<array<string, mixed>>>}>|null}> */
    private array $stack;

    /**
     * @param array<mixed> $stack the session's list, kept by reference
     */
    public function __construct(array &$stack, ?Connection $db = null)
    {
        $this->stack = &$stack;
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Remembers the cells before a change of this kind.
     *
     * @param list<int> $coordsIds
     */
    public function record(string $type, array $coordsIds): void
    {
        [$label, $undoable] = self::ACTIONS[$type] ?? [$type, false];
        if (count($coordsIds) > 1) {
            $label .= ' sur ' . count($coordsIds) . ' cases';
        }
        // The eraser also removes buildings, plants...: only the rows come back
        if ($type === 'eraser') {
            $label .= ' (sans les bâtiments, ressources, plantes ni décor)';
        }
        $this->stack[] = ['label' => $label, 'cells' => $undoable ? $this->snapshot($coordsIds) : null];
        $this->stack = array_slice($this->stack, -self::DEPTH);
    }

    /** Drops the last action recorded: nothing changed after all. */
    public function forget(): void
    {
        array_pop($this->stack);
    }

    /** The action an undo would take back, null when there is none */
    public function next(): ?string
    {
        return $this->stack === [] ? null : $this->stack[count($this->stack) - 1]['label'];
    }

    /** Takes back the last action and says what happened */
    public function undo(): string
    {
        $last = array_pop($this->stack);
        if ($last === null) {
            return 'Rien à annuler.';
        }
        if ($last['cells'] === null) {
            return 'Impossible d\'annuler « ' . $last['label'] . ' » : utilisez la gomme ou le panneau de la case.';
        }
        $this->db->transactional(function () use ($last): void {
            foreach ($last['cells'] as $coordsId => $cell) {
                foreach (self::TABLES as $table) {
                    $this->db->delete($table, ['coords_id' => $coordsId]);
                    foreach ($cell['rows'][$table] ?? [] as $row) {
                        $this->db->insert($table, $row);
                    }
                }
                $this->db->update('coords', ['shade' => $cell['shade']], ['id' => $coordsId]);
            }
        });
        foreach (array_keys($last['cells']) as $coordsId) {
            BoardChanges::cellId($coordsId);
        }

        return 'Annulé : ' . $last['label'] . '.';
    }

    /**
     * @param list<int> $coordsIds
     * @return array<int, array{shade: int, rows: array<string, list<array<string, mixed>>>}>
     */
    private function snapshot(array $coordsIds): array
    {
        $cells = [];
        if ($coordsIds === []) {
            return $cells;
        }
        $in = implode(',', array_fill(0, count($coordsIds), '?'));
        foreach ($this->db->fetchAllKeyValue('SELECT id, shade FROM coords WHERE id IN (' . $in . ')', $coordsIds) as $id => $shade) {
            $cells[(int) $id] = ['shade' => (int) $shade, 'rows' => []];
        }
        foreach (self::TABLES as $table) {
            foreach ($this->db->fetchAllAssociative('SELECT * FROM ' . $table . ' WHERE coords_id IN (' . $in . ')', $coordsIds) as $row) {
                $cells[(int) $row['coords_id']]['rows'][$table][] = $row;
            }
        }

        return $cells;
    }
}
