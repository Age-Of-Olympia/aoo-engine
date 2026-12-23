<?php

namespace App\Board;

use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeCellService;
use App\Service\Map\DigLimitService;
use App\Service\Map\TiledUndoService;

/**
 * What the map editor (tiled.php) shows: the board centred on its camera,
 * which starts on the admin's character and moves with « Aller » without
 * moving the character, and what the editor draws over it.
 */
final class EditorView
{
    /** Fewest cells shown around the editor on each side; a character who sees farther keeps their Perception */
    public const MIN_RANGE = 10;
    /** Extra cells of biome data past the view: a viewer wider than one cell sees farther, and a border leaving the view is followed to its edge */
    private const BIOME_MARGIN = 5;

    /**
     * The cell the board is centred on: the camera kept in the session, or the character's cell.
     *
     * @param object $coords the character's cell: plan, x, y, z
     */
    public static function camera(object $coords): object
    {
        $here = clone $coords;
        $camera = $_SESSION['tiled_view'] ?? null;
        if (is_array($camera) && plans()->exists((string) $camera['plan'])) {
            $here->plan = (string) $camera['plan'];
            $here->x = (int) $camera['x'];
            $here->y = (int) $camera['y'];
            $here->z = (int) $camera['z'];
        }

        return $here;
    }

    /** Moves the camera to a cell; null brings it back to the character. */
    public static function moveCamera(?string $plan, int $x = 0, int $y = 0, int $z = 0): void
    {
        if ($plan === null) {
            unset($_SESSION['tiled_view']);
            return;
        }
        $_SESSION['tiled_view'] = ['plan' => $plan, 'x' => $x, 'y' => $y, 'z' => $z];
    }

    public static function undo(): TiledUndoService
    {
        $_SESSION['tiled_undo'] ??= [];

        return new TiledUndoService($_SESSION['tiled_undo']);
    }

    public static function range(int $perception): int
    {
        return max(self::MIN_RANGE, $perception);
    }

    /**
     * What the editor draws over the board, sent with each view so it
     * follows a refresh: the biomes of the area and their levels, where a
     * level already passes a digging limit (warned, never refused), and the change
     * undo would take back.
     *
     * @param object $here the camera: plan, x, y, z
     * @return array{biomes: array{biomes: array<string, array{name: string, color: string}>, cells: array<string, list<string>>}, biomeLevels: array<string, array{id: int, name: string, z_min: ?int, z_max: ?int}>, digWarnings: list<string>, undoNext: ?string}
     */
    public static function overlays(object $here, int $range, TiledUndoService $undo): array
    {
        [$plan, $x, $y, $z] = [(string) $here->plan, (int) $here->x, (int) $here->y, (int) $here->z];
        $reach = $range + self::BIOME_MARGIN;

        return [
            'biomes' => (new BiomeCellService())->coverage($plan, $z, ['xMin' => $x - $reach, 'xMax' => $x + $reach, 'yMin' => $y - $reach, 'yMax' => $y + $reach]),
            'biomeLevels' => Modules::on(Module::Biomes, null, $plan) ? (new BiomeAdminService())->levelsOnPlan($plan) : [],
            'digWarnings' => (new DigLimitService())->breaches($plan, $z),
            'undoNext' => $undo->next(),
        ];
    }
}
