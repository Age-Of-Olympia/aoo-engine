<?php

namespace App\Board;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeCellService;
use App\Service\Map\TiledUndoService;
use Classes\Player;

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

    /**
     * Moves the camera to a changed cell out of its view, so that what an undo did is seen.
     *
     * @param array{plan: string, z: int, x: int, y: int} $place
     */
    public static function bringInto(Player $player, array $place): void
    {
        $here = self::camera($player->getCoords());
        if ($place['plan'] !== (string) $here->plan || $place['z'] !== (int) $here->z
            || max(abs($place['x'] - (int) $here->x), abs($place['y'] - (int) $here->y)) > self::rangeOf($player)) {
            self::moveCamera($place['plan'], $place['x'], $place['y'], $place['z']);
        }
    }

    public static function undo(): TiledUndoService
    {
        $_SESSION['editor_undo'] ??= [];

        return new TiledUndoService($_SESSION['editor_undo']);
    }

    private static function rangeOf(Player $player): int
    {
        return max(self::MIN_RANGE, (int) ($player->get_caracsJson()->p ?? 0));
    }

    /**
     * The board around the camera and what the editor draws over it. As the
     * editor's page: no viewer, so every character shows, and no level below.
     *
     * @return array<string, mixed>
     */
    public static function board(Player $player): array
    {
        $here = self::camera($player->getCoords());
        $range = self::rangeOf($player);
        $sight = Sight::around((string) $here->plan, (int) $here->x, (int) $here->y, (int) $here->z, $range);
        $board = (new BoardReader(EntityManagerFactory::getEntityManager()->getConnection()))->read($sight, null, editor: true);

        return $board->jsonSerialize() + ['editor' => self::overlays($here, $range, self::undo())];
    }

    /**
     * What the editor draws over the board, sent with each view so it
     * follows a refresh: the biomes of the area and their levels, and the
     * change undo would take back.
     *
     * @param object $here the camera: plan, x, y, z
     * @return array{biomes: array{biomes: array<string, array{name: string, color: string}>, cells: array<string, list<string>>}, biomeLevels: array<string, array{id: int, name: string, z_min: ?int, z_max: ?int}>, undoNext: array{label: string, undoable: bool}|null}
     */
    private static function overlays(object $here, int $range, TiledUndoService $undo): array
    {
        [$plan, $x, $y, $z] = [(string) $here->plan, (int) $here->x, (int) $here->y, (int) $here->z];
        $reach = $range + self::BIOME_MARGIN;

        return [
            'biomes' => (new BiomeCellService())->coverage($plan, $z, ['xMin' => $x - $reach, 'xMax' => $x + $reach, 'yMin' => $y - $reach, 'yMax' => $y + $reach]),
            'biomeLevels' => Modules::on(Module::Biomes, null, $plan) ? (new BiomeAdminService())->levelsOnPlan($plan) : [],
            'undoNext' => $undo->next(),
        ];
    }
}
