<?php

namespace App\View;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Above the surface, an empty cell (no floor, no material) shows what lies
 * under it: the ground, the materials, the elements and the characters of
 * the levels below. Each level down is drawn smaller about the board's
 * centre and darker, which gives depth without 3D. It is drawn under the
 * viewer's own level, whose floors cover all but the empty cells, and takes
 * no click.
 */
final class LowerLevelView
{
    /** Size and light kept per level down */
    private const SCALE = 0.85;
    private const LIGHT = 0.3;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * @param object $center the viewer's cell (x, y, z, plan): the board's origin is (x - p, y + p)
     */
    public function render(object $center, int $p, int $width, int $height, ?int $viewerId): string
    {
        $z = (int) $center->z;
        if ($z <= 0 || !Modules::on(Module::LevelLowerView, $viewerId)) {
            return '';
        }
        $plan = (string) $center->plan;
        $box = [(int) $center->x - $p, (int) $center->x - $p + $width - 1, (int) $center->y + $p - $height + 1, (int) $center->y + $p];
        if (!$this->hasEmptyCell($plan, $z, $box)) {
            return '';
        }

        /* Each level below is drawn whole, deepest first: a level hides the
         * one under it wherever it has ground, as seen from above, and this
         * level's floors, drawn after, leave only the empty cells open.
         * Shrunk about the centre, a level needs a wider box to fill the board. */
        $px = View::TILE_PX;
        $cx = $width * $px / 2;
        $cy = $height * $px / 2;
        $svg = '';
        for ($below = 0; $below < $z; $below++) {
            $depth = $z - $below;
            $scale = self::SCALE ** $depth;
            $grow = (int) ceil(max($width, $height) / 2 * (1 / $scale - 1));
            $wide = [$box[0] - $grow, $box[1] + $grow, $box[2] - $grow, $box[3] + $grow];
            $at = static fn (int $x, int $y): string => 'x="' . (($x - (int) $center->x + $p) * $px) . '" y="' . (((int) $center->y - $y + $p) * $px) . '"';
            $svg .= '<g class="lower-level" pointer-events="none" style="filter: brightness(' . max(0.2, 1 - self::LIGHT * $depth) . ')"'
                . ' transform="translate(' . $cx . ' ' . $cy . ') scale(' . round($scale, 4) . ') translate(' . -$cx . ' ' . -$cy . ')">';
            foreach ($this->drawn($plan, $below, $wide, $viewerId) as [$x, $y, $image]) {
                $svg .= '<image ' . $at($x, $y) . ' width="' . $px . '" height="' . $px . '" href="' . htmlspecialchars($image, ENT_QUOTES) . '"/>';
            }
            $svg .= '</g>';
        }

        return $svg;
    }

    /** @param array{int, int, int, int} $box xMin, xMax, yMin, yMax */
    private function hasEmptyCell(string $plan, int $z, array $box): bool
    {
        $taken = $this->cellsWith('map_tiles', $plan, $z, $box) + $this->cellsWith('map_materials', $plan, $z, $box);

        return count($taken) < ($box[1] - $box[0] + 1) * ($box[3] - $box[2] + 1);
    }

    /**
     * @param array{int, int, int, int} $box
     * @return array<string, true>
     */
    private function cellsWith(string $table, string $plan, int $z, array $box): array
    {
        $cells = [];
        foreach ($this->db->fetchAllNumeric(
            'SELECT c.x, c.y FROM coords c JOIN ' . $table . ' t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?',
            [$plan, $z, $box[0], $box[1], $box[2], $box[3]]
        ) as [$x, $y]) {
            $cells[$x . ',' . $y] = true;
        }

        return $cells;
    }

    /**
     * What to draw on that level in the box, bottom to top: the plan's
     * background at z 0, the floors, the materials, the elements, then the
     * characters and structures that have an image.
     *
     * @param array{int, int, int, int} $box
     * @return list<array{int, int, string}> x, y, image
     */
    private function drawn(string $plan, int $z, array $box, ?int $viewerId): array
    {
        $drawn = [];
        $background = $z === 0 ? $this->background($plan) : null;
        if ($background !== null) {
            for ($x = $box[0]; $x <= $box[1]; $x++) {
                for ($y = $box[2]; $y <= $box[3]; $y++) {
                    $drawn[] = [$x, $y, $background];
                }
            }
        }
        $inBox = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';
        $params = [$plan, $z, $box[0], $box[1], $box[2], $box[3]];
        foreach (['tiles' => 'map_tiles', \App\Service\Map\MaterialService::LAYER => 'map_materials', 'elements' => 'map_elements'] as $layer => $table) {
            foreach ($this->db->fetchAllAssociative('SELECT t.name, c.x, c.y FROM ' . $table . ' t JOIN coords c ON c.id = t.coords_id WHERE ' . $inBox, $params) as $row) {
                $drawn[] = [(int) $row['x'], (int) $row['y'], View::layerImage($layer, (string) $row['name'])];
            }
        }
        // ponytail: one image per character, on its anchor cell; sprites by pieces and footprints stay on the viewer's own level
        foreach ($this->db->fetchAllAssociative(
            "SELECT p.avatar, c.x, c.y FROM players p JOIN coords c ON c.id = p.coords_id
              WHERE $inBox AND p.avatar <> '' AND p.player_type NOT IN ('scenery', 'plant')
                AND (p.id = ? OR p.id NOT IN (SELECT player_id FROM players_options WHERE name = 'invisibleMode'))",
            [...$params, (int) $viewerId]
        ) as $row) {
            if (is_file((string) $row['avatar'])) {
                $drawn[] = [(int) $row['x'], (int) $row['y'], (string) $row['avatar']];
            }
        }

        return $drawn;
    }

    /** The plan's ground image, as the board draws it at z 0 */
    private function background(string $plan): ?string
    {
        $config = plans()->read($plan);
        foreach ([is_object($config) && !empty($config->bg) ? (string) $config->bg : '', 'img/tiles/' . $plan . '.webp', 'img/tiles/' . $plan . '.png'] as $image) {
            if ($image !== '' && is_file($image)) {
                return $image;
            }
        }

        return null;
    }
}
