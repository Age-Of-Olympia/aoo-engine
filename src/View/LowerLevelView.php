<?php

namespace App\View;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Above the surface, an empty cell (no floor, no material) shows the levels
 * below: their ground, materials, elements and characters. Distance reads as
 * mist: each level down is a little smaller, keeps less contrast and is more
 * blurred. The levels
 * show only through the empty cells, cut along a lightly torn edge that a
 * cast shadow follows, so the viewer's own floor stays clear even when its
 * texture is transparent. Nothing below takes a click.
 *
 * The board draws this layer over its floors and under everything else
 * (Classes\View), and keeps its grid on the floors only (gridMask()).
 */
final class LowerLevelView
{
    /** Per level down: the contrast kept and the blur, in px; deeper levels take the last */
    private const FOG = [1 => [0.65, 0.6], 2 => [0.35, 1.6], 3 => [0.18, 2.6]];
    /** Each level down is drawn this much smaller, about the board's centre */
    private const SCALE = 0.9;
    /** The solid colour under the ground of a level below, so nothing further down shows through it */
    private const GROUND_BASE = '#6f7f90';
    /** How much the grid of a level below shows */
    private const GRID_OPACITY = 0.8;
    /** The colour the levels fade into, sRGB 0..1 */
    private const MIST = [0.66, 0.70, 0.76];
    /** The torn edge: noise frequency, and how far it bites, in px */
    private const TEAR = [0.14, 2];
    /** The shadow the edge casts: blur, offset toward the bottom right, opacity */
    private const SHADOW = [3, 7, 0.6];

    private Connection $db;

    /** @var array<string, true> the empty cells of the last board rendered, "x,y" */
    private array $empty = [];

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The layer, '' when there is nothing to show (below the surface, no
     * empty cell in view, module off).
     *
     * @param object $center the viewer's cell (x, y, z, plan): the board's origin is (x - p, y + p)
     */
    public function render(object $center, int $p, int $width, int $height, ?int $viewerId): string
    {
        $this->empty = [];
        $z = (int) $center->z;
        if ($z <= 0 || !Modules::on(Module::LevelLowerView, $viewerId)) {
            return '';
        }
        $plan = (string) $center->plan;
        // One cell more on each side: the board's border is no edge of the void
        $box = [(int) $center->x - $p - 1, (int) $center->x - $p + $width, (int) $center->y + $p - $height, (int) $center->y + $p + 1];
        $taken = $this->cellsWith('map_tiles', $plan, $z, $box) + $this->cellsWith('map_materials', $plan, $z, $box);
        for ($x = $box[0]; $x <= $box[1]; $x++) {
            for ($y = $box[2]; $y <= $box[3]; $y++) {
                if (!isset($taken[$x . ',' . $y])) {
                    $this->empty[$x . ',' . $y] = true;
                }
            }
        }
        if ($this->empty === []) {
            return '';
        }

        $px = View::TILE_PX;
        $at = static fn (int $x, int $y): string => 'x="' . (($x - (int) $center->x + $p) * $px) . '" y="' . (((int) $center->y - $y + $p) * $px) . '"';
        /* A shape of cells is one path: squares drawn one by one leave a
         * hairline seam between neighbours, which reads as a grid */
        $square = static fn (int $x, int $y): string => 'M' . (($x - (int) $center->x + $p) * $px) . ' ' . (((int) $center->y - $y + $p) * $px) . 'h' . $px . 'v' . $px . 'h-' . $px . 'z';
        $shapeOf = static fn (string $d): string => $d === '' ? '' : '<path d="' . $d . '" fill="#fff"/>';

        $tear = '<feTurbulence type="fractalNoise" baseFrequency="' . self::TEAR[0] . '" numOctaves="2" seed="7" result="noise"/>'
            . '<feDisplacementMap in="SourceGraphic" in2="noise" scale="' . self::TEAR[1] . '" xChannelSelector="R" yChannelSelector="G" result="torn"/>';
        $voidCells = '';
        $floorCells = '';
        for ($x = $box[0]; $x <= $box[1]; $x++) {
            for ($y = $box[2]; $y <= $box[3]; $y++) {
                if (isset($this->empty[$x . ',' . $y])) {
                    $voidCells .= $square($x, $y);
                } else {
                    $floorCells .= $square($x, $y);
                }
            }
        }
        $region = 'x="-10%" y="-10%" width="120%" height="120%"';
        $defs = '<filter id="lower-tear" ' . $region . '>' . $tear . '</filter>'
            . '<filter id="lower-shadow" ' . $region . '>' . $tear
            . '<feGaussianBlur in="torn" stdDeviation="' . self::SHADOW[0] . '"/><feOffset dx="' . self::SHADOW[1] . '" dy="' . self::SHADOW[1] . '"/></filter>'
            . '<mask id="lower-void" maskUnits="userSpaceOnUse" x="-1000" y="-1000" width="9000" height="9000"><g filter="url(#lower-tear)">' . $shapeOf($voidCells) . '</g></mask>'
            . '<mask id="lower-floor" maskUnits="userSpaceOnUse" x="-1000" y="-1000" width="9000" height="9000">' . $shapeOf($floorCells) . '</mask>';

        [, $gridBlur] = self::FOG[1];
        $defs .= '<filter id="lower-grid-fog" ' . $region . '><feGaussianBlur stdDeviation="' . $gridBlur . '"/></filter>';
        $levels = '';
        $groundAt = [];
        $fullAt = [];
        $scaleAt = [];
        $cx = ($p + 0.5) * $px;
        $cy = ($p + 0.5) * $px;
        for ($below = 0; $below < $z; $below++) {
            $depth = min($z - $below, max(array_keys(self::FOG)));
            [$contrast, $blur] = self::FOG[$depth];
            // Shrunk about the viewer, a level needs a wider box to fill the board
            $scale = round(self::SCALE ** ($z - $below), 4);
            $grow = (int) ceil(max($width, $height) / 2 * (1 / $scale - 1));
            $wide = [$box[0] - $grow, $box[1] + $grow, $box[2] - $grow, $box[3] + $grow];
            $shrink = ' transform="translate(' . $cx . ' ' . $cy . ') scale(' . $scale . ') translate(' . -$cx . ' ' . -$cy . ')"';
            $fade = static fn (float $mist): string => 'type="linear" slope="' . $contrast . '" intercept="' . round((1 - $contrast) * $mist, 3) . '"';
            $defs .= '<filter id="lower-fog-' . $below . '" ' . $region . ' color-interpolation-filters="sRGB"><feComponentTransfer>'
                . '<feFuncR ' . $fade(self::MIST[0]) . '/><feFuncG ' . $fade(self::MIST[1]) . '/><feFuncB ' . $fade(self::MIST[2]) . '/>'
                . '</feComponentTransfer><feGaussianBlur stdDeviation="' . $blur . '"/></filter>';

            /* A level above the surface has ground only where a floor or a
             * material is: it hides what lies under it there (an opaque sky
             * under its tiles, as on the viewer's level), shows the levels
             * further down elsewhere, along a torn edge that casts its shadow */
            $full = $this->cellsWith('map_materials', $plan, $below, $wide);
            $ground = $below === 0 ? null : $this->cellsWith('map_tiles', $plan, $below, $wide) + $full;
            [$groundAt[$below], $fullAt[$below], $scaleAt[$below]] = [$ground, $full, $scale];
            $cells = [];
            for ($x = $wide[0]; $x <= $wide[1]; $x++) {
                for ($y = $wide[2]; $y <= $wide[3]; $y++) {
                    if ($ground === null || isset($ground[$x . ',' . $y])) {
                        $cells[] = [$x, $y];
                    }
                }
            }
            $mask = '';
            $base = '';
            if ($ground !== null) {
                $shape = $shapeOf(implode('', array_map(static fn (array $c): string => $square($c[0], $c[1]), $cells)));
                $defs .= '<mask id="lower-ground-' . $below . '" maskUnits="userSpaceOnUse" x="-9000" y="-9000" width="20000" height="20000"><g filter="url(#lower-tear)">' . $shape . '</g></mask>';
                $levels .= '<g' . $shrink . '><g style="filter: url(#lower-shadow)" opacity="' . self::SHADOW[2] . '">' . str_replace('#fff', '#000', $shape) . '</g></g>';
                $mask = ' mask="url(#lower-ground-' . $below . ')"';
                // Opaque under its ground: one solid shape, then the sky its transparent tiles show, as on the viewer's level
                $base = str_replace('#fff', self::GROUND_BASE, $shape)
                    . implode('', array_map(static fn (array $c): string => '<image ' . $at($c[0], $c[1]) . ' width="' . ($px + 1) . '" height="' . ($px + 1) . '" href="img/tiles/sky.webp"/>', $cells));
            }

            $levels .= '<g' . $shrink . $mask . '><g style="filter: url(#lower-fog-' . $below . ')">' . $base;
            // A pixel wider: shrunk, the images land between pixels and would leave seams between them
            foreach ($this->drawn($plan, $below, $wide, $viewerId) as [$x, $y, $image]) {
                $levels .= '<image ' . $at($x, $y) . ' width="' . ($px + 1) . '" height="' . ($px + 1) . '" href="' . htmlspecialchars($image, ENT_QUOTES) . '"/>';
            }
            // Its own grid on its ground, under a lighter mist: every level shows its cells
            $levels .= '</g><g style="filter: url(#lower-grid-fog)" opacity="' . self::GRID_OPACITY . '">';
            foreach ($cells as [$x, $y]) {
                $levels .= '<image ' . $at($x, $y) . ' width="' . $px . '" height="' . $px . '" href="img/ui/view/grid.webp"/>';
            }
            $levels .= '</g></g>';
        }
        $shadow = '<g style="filter: url(#lower-shadow)" opacity="' . self::SHADOW[2] . '">' . str_replace('#fff', '#000', $shapeOf($floorCells)) . '</g>';

        /* Where a jump from each empty cell lands, for the board to show it at
         * its place in the shrunk level: "x,y" => [level, scale]. None when
         * rock with no floor stops the fall (FallService::landing refuses it) */
        $landings = [];
        foreach (array_keys($this->empty) as $key) {
            for ($below = $z - 1; $below >= 0; $below--) {
                if (isset($fullAt[$below][$key])) {
                    break;
                }
                if ($groundAt[$below] === null || isset($groundAt[$below][$key])) {
                    $landings[$key] = [$below, $scaleAt[$below]];
                    break;
                }
            }
        }

        return '<defs>' . $defs . '</defs>'
            . '<g class="lower-level" pointer-events="none" mask="url(#lower-void)" data-center="' . $cx . ',' . $cy . '"'
            . ' data-landings="' . htmlspecialchars((string) json_encode($landings), ENT_QUOTES) . '">' . $levels . $shadow . '</g>';
    }

    /** The attribute that keeps the board's grid off the empty cells of the last board rendered */
    public function gridMask(): string
    {
        return $this->empty === [] ? '' : ' mask="url(#lower-floor)"';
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
