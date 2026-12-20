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
 * Animated images are drawn still: one per cell, they would make the
 * browser repaint every such cell of every level below on each frame.
 */
final class LowerLevelView
{
    /** Per level down: the contrast kept and the blur, in px; deeper levels take the last */
    private const FOG = [1 => [0.65, 0.6], 2 => [0.35, 1.6], 3 => [0.18, 2.6]];
    /** Each level down is drawn this much smaller, about the board's centre */
    private const SCALE = 0.9;
    /** The solid colour under the ground of a level below, so nothing further down shows through it */
    private const GROUND_BASE = '#6f7f90';
    /** The halo of what glows on a level below (lava, fire), in px */
    private const GLOW_BLUR = 4;
    /** How much the grid of a level below shows */
    private const GRID_OPACITY = 0.8;
    /** What a level below shows through its transparent tiles, and the grid of its cells */
    private const SKY_IMAGE = 'img/tiles/sky.webp';
    private const GRID_IMAGE = 'img/ui/view/grid.webp';
    /** The colour the levels fade into, sRGB 0..1 */
    private const MIST = [0.66, 0.70, 0.76];
    /** The torn edge: noise frequency, and how far it bites, in px */
    private const TEAR = [0.14, 2];
    /** The shadow the edge casts: blur, offset toward the bottom right, opacity */
    private const SHADOW = [3, 7, 0.6];
    /** Levels above the viewer shown in the projection, at most */
    private const ABOVE = 2;
    /** The inside of a level above: an opaque mist, nothing of it shows nor anything under it */
    private const ABOVE_MIST = '#a8b3c2';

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
        if ($z <= 0 || !Modules::on(Module::LevelLowerView, $viewerId, (string) $center->plan)) {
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
        $defs = self::tearFilters('lower', $region)
            . '<mask id="lower-void" maskUnits="userSpaceOnUse" x="-1000" y="-1000" width="9000" height="9000"><g filter="url(#lower-tear)">' . $shapeOf($voidCells) . '</g></mask>'
            . '<mask id="lower-floor" maskUnits="userSpaceOnUse" x="-1000" y="-1000" width="9000" height="9000">' . $shapeOf($floorCells) . '</mask>';

        $defs .= self::gridFogFilter('lower', $region);
        $levels = '';
        $groundAt = [];
        $fullAt = [];
        $scaleAt = [];
        $cx = ($p + 0.5) * $px;
        $cy = ($p + 0.5) * $px;
        for ($below = 0; $below < $z; $below++) {
            // Shrunk about the viewer, a level needs a wider box to fill the board
            $scale = round(self::SCALE ** ($z - $below), 4);
            $grow = (int) ceil(max($width, $height) / 2 * (1 / $scale - 1));
            $wide = [$box[0] - $grow, $box[1] + $grow, $box[2] - $grow, $box[3] + $grow];
            $shrink = ' transform="translate(' . $cx . ' ' . $cy . ') scale(' . $scale . ') translate(' . -$cx . ' ' . -$cy . ')"';
            $level = $this->level('lower', $plan, $below, $z - $below, $wide, $shrink, $at, $square, $shapeOf, $viewerId);
            $defs .= $level['defs'];
            $levels .= $level['svg'];
            [$groundAt[$below], $fullAt[$below], $scaleAt[$below]] = [$level['ground'], $level['full'], $scale];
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

    /**
     * One level below, in the box: its ground (an opaque base under its
     * tiles), materials, elements and characters under the mist of its
     * depth, its own grid, and above the surface the torn edge of its
     * ground with the shadow it casts. The ids carry the prefix, so the flat
     * layer and the projection planes live on one page.
     *
     * @param array{int, int, int, int} $box
     * @return array{defs: string, svg: string, ground: ?array<string, true>, full: array<string, true>}
     */
    private function level(string $prefix, string $plan, int $below, int $depth, array $box, string $transform, callable $at, callable $square, callable $shapeOf, ?int $viewerId): array
    {
        $px = View::TILE_PX;
        $region = 'x="-10%" y="-10%" width="120%" height="120%"';
        [$contrast, $blur] = self::FOG[min($depth, max(array_keys(self::FOG)))];
        $fade = static fn (float $mist): string => 'type="linear" slope="' . $contrast . '" intercept="' . round((1 - $contrast) * $mist, 3) . '"';
        $defs = '<filter id="' . $prefix . '-fog-' . $below . '" ' . $region . ' color-interpolation-filters="sRGB"><feComponentTransfer>'
            . '<feFuncR ' . $fade(self::MIST[0]) . '/><feFuncG ' . $fade(self::MIST[1]) . '/><feFuncB ' . $fade(self::MIST[2]) . '/>'
            . '</feComponentTransfer><feGaussianBlur stdDeviation="' . $blur . '"/></filter>';

        /* A level above the surface has ground only where a floor or a
         * material is: it hides what lies under it there (an opaque base
         * under its tiles, as on the viewer's level), shows the levels further
         * down elsewhere, along a torn edge that casts its shadow */
        $full = $this->cellsWith('map_materials', $plan, $below, $box);
        $ground = $below === 0 ? null : $this->cellsWith('map_tiles', $plan, $below, $box) + $full;
        // Its cells as one white shape: the whole box at z 0, its ground above
        $shape = '<rect ' . $at($box[0], $box[3]) . ' width="' . (($box[1] - $box[0] + 1) * $px) . '" height="' . (($box[3] - $box[2] + 1) * $px) . '" fill="#fff"/>';
        if ($ground !== null) {
            $squares = '';
            foreach (array_keys($ground) as $key) {
                [$x, $y] = array_map('intval', explode(',', (string) $key));
                $squares .= $square($x, $y);
            }
            $shape = $shapeOf($squares);
        }
        $defs .= self::pattern($prefix . '-grid-' . $below, self::GRID_IMAGE);
        $svg = '';
        $mask = '';
        $base = '';
        if ($ground !== null) {
            $defs .= '<mask id="' . $prefix . '-ground-' . $below . '" maskUnits="userSpaceOnUse" x="-9000" y="-9000" width="20000" height="20000">'
                . '<g filter="url(#' . $prefix . '-tear)">' . $shape . '</g></mask>'
                . self::pattern($prefix . '-sky-' . $below, self::SKY_IMAGE);
            $svg .= '<g' . $transform . '><g style="filter: url(#' . $prefix . '-shadow)" opacity="' . self::SHADOW[2] . '">' . str_replace('#fff', '#000', $shape) . '</g></g>';
            $mask = ' mask="url(#' . $prefix . '-ground-' . $below . ')"';
            // Opaque under its ground: one solid shape, then the sky its transparent tiles show, as on the viewer's level
            $base = str_replace('#fff', self::GROUND_BASE, $shape) . str_replace('#fff', 'url(#' . $prefix . '-sky-' . $below . ')', $shape);
        }

        // At z 0, the plan's background under everything
        $background = $below === 0 ? self::background($plan) : null;
        if ($background !== null) {
            $defs .= self::pattern($prefix . '-bg', $background);
            $base = str_replace('#fff', 'url(#' . $prefix . '-bg)', $shape);
        }
        $svg .= '<g' . $transform . $mask . '><g style="filter: url(#' . $prefix . '-fog-' . $below . ')">' . $base;
        $plain = [];
        $glows = [];
        foreach ($this->drawn($plan, $below, $box, $viewerId) as [$x, $y, $image, $glowing]) {
            $glowing ? $glows[] = [$x, $y, $image] : $plain[] = [$x, $y, $image];
        }
        $svg .= self::patterned($prefix . '-' . $below, $plain, $square, $defs);
        $glowing = self::patterned($prefix . '-' . $below . '-glow', $glows, $square, $defs);
        // What glows (lava, fire) passes the mist by, with a halo
        if ($glowing !== '') {
            $defs .= '<filter id="' . $prefix . '-glow-' . $below . '" ' . $region . '><feGaussianBlur stdDeviation="' . self::GLOW_BLUR . '" result="halo"/>'
                . '<feMerge><feMergeNode in="halo"/><feMergeNode in="SourceGraphic"/></feMerge></filter>';
            $svg .= '</g><g style="filter: url(#' . $prefix . '-glow-' . $below . ')">' . $glowing;
        }
        // Its own grid on its ground, under a lighter mist: every level shows its cells
        $svg .= '</g><g style="filter: url(#' . $prefix . '-grid-fog)" opacity="' . self::GRID_OPACITY . '">'
            . str_replace('#fff', 'url(#' . $prefix . '-grid-' . $below . ')', $shape) . '</g></g>';

        return ['defs' => $defs, 'svg' => $svg, 'ground' => $ground, 'full' => $full];
    }

    private static function gridFogFilter(string $prefix, string $region): string
    {
        return '<filter id="' . $prefix . '-grid-fog" ' . $region . '><feGaussianBlur stdDeviation="' . self::FOG[1][1] . '"/></filter>';
    }

    /** The torn edge of a ground, and the shadow it casts */
    private static function tearFilters(string $prefix, string $region): string
    {
        $tear = '<feTurbulence type="fractalNoise" baseFrequency="' . self::TEAR[0] . '" numOctaves="2" seed="7" result="noise"/>'
            . '<feDisplacementMap in="SourceGraphic" in2="noise" scale="' . self::TEAR[1] . '" xChannelSelector="R" yChannelSelector="G" result="torn"/>';

        return '<filter id="' . $prefix . '-tear" ' . $region . '>' . $tear . '</filter>'
            . '<filter id="' . $prefix . '-shadow" ' . $region . '>' . $tear
            . '<feGaussianBlur in="torn" stdDeviation="' . self::SHADOW[0] . '"/><feOffset dx="' . self::SHADOW[1] . '" dy="' . self::SHADOW[1] . '"/></filter>';
    }

    /**
     * The levels below as planes for the projection view (js/hud.js stacks
     * them under the viewer's board): each level cut to the viewer's sight,
     * unshrunk, framed by a dotted line with its number; above the surface,
     * the levels above too (above()). The template comes even with no other
     * level: the projection then tilts the viewer's level alone. '' with the
     * module off.
     *
     * @param object $center the viewer's cell (x, y, z, plan)
     */
    public function planes(object $center, int $p, int $width, int $height, ?int $viewerId): string
    {
        $z = (int) $center->z;
        if (!Modules::on(Module::LevelProjection, $viewerId, (string) $center->plan)) {
            return '';
        }
        $plan = (string) $center->plan;
        $px = View::TILE_PX;
        $box = [(int) $center->x - $p, (int) $center->x - $p + $width - 1, (int) $center->y + $p - $height + 1, (int) $center->y + $p];
        $at = static fn (int $x, int $y): string => 'x="' . (($x - (int) $center->x + $p) * $px) . '" y="' . (((int) $center->y - $y + $p) * $px) . '"';
        $square = static fn (int $x, int $y): string => 'M' . (($x - (int) $center->x + $p) * $px) . ' ' . (((int) $center->y - $y + $p) * $px) . 'h' . $px . 'v' . $px . 'h-' . $px . 'z';
        $shapeOf = static fn (string $d): string => $d === '' ? '' : '<path d="' . $d . '" fill="#fff"/>';
        $region = 'x="-10%" y="-10%" width="120%" height="120%"';
        [$w, $h] = [$width * $px, $height * $px];

        $planes = '';
        for ($below = $z - 1; $below >= 0; $below--) {
            $level = $this->level('proj', $plan, $below, $z - $below, $box, '', $at, $square, $shapeOf, $viewerId);
            $shared = $below === $z - 1 ? self::tearFilters('proj', $region) . self::gridFogFilter('proj', $region) : '';
            $planes .= '<svg class="level-plane" data-level="' . $below . '" data-depth="' . ($z - $below) . '" viewBox="0 0 ' . $w . ' ' . $h . '"'
                . ' xmlns="http://www.w3.org/2000/svg" pointer-events="none"><defs>' . $shared . $level['defs'] . '</defs>' . $level['svg']
                . self::frame($w, $h, $below) . '</svg>';
        }
        // Underground, what is above stays unknown
        for ($above = $z + 1; $z >= 0 && $above <= $z + self::ABOVE; $above++) {
            $planes .= $this->above($plan, $above, $z, $box, $w, $h, $square, $viewerId);
        }
        // With no other level in sight, the template still comes: the projection tilts the viewer's level alone

        return '<template id="level-planes" data-level="' . $z . '" data-width="' . $w . '" data-height="' . $h . '">' . $planes . '</template>';
    }

    /**
     * A level above as a plane for the projection: the tiles on the edge of
     * its ground (outside or around a hole) drawn plainly, the rest under an
     * opaque mist: one sees where it is, not what is on it. '' where nothing
     * is built up there in sight.
     *
     * @param array{int, int, int, int} $box
     */
    private function above(string $plan, int $level, int $z, array $box, int $w, int $h, callable $square, ?int $viewerId): string
    {
        // One cell more around the sight: a cell on the sight's side is on the edge only if its ground stops there
        $wider = [$box[0] - 1, $box[1] + 1, $box[2] - 1, $box[3] + 1];
        $around = $this->cellsWith('map_tiles', $plan, $level, $wider) + $this->cellsWith('map_materials', $plan, $level, $wider);
        $ground = array_filter($around, static function (string $key) use ($box): bool {
            [$x, $y] = array_map('intval', explode(',', $key));

            return $x >= $box[0] && $x <= $box[1] && $y >= $box[2] && $y <= $box[3];
        }, ARRAY_FILTER_USE_KEY);
        if ($ground === []) {
            return '';
        }
        // A cell with a neighbour (diagonals included) that has no ground is on the edge
        $edge = [];
        foreach (array_keys($ground) as $key) {
            [$x, $y] = array_map('intval', explode(',', (string) $key));
            foreach ([[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]] as [$dx, $dy]) {
                if (!isset($around[($x + $dx) . ',' . ($y + $dy)])) {
                    $edge[$key] = true;
                    break;
                }
            }
        }
        $shape = static fn (array $cells): string => implode('', array_map(static function (string $key) use ($square): string {
            [$x, $y] = array_map('intval', explode(',', $key));

            return $square($x, $y);
        }, array_keys($cells)));
        $onEdge = [];
        foreach ($this->drawn($plan, $level, $box, $viewerId) as [$x, $y, $image]) {
            if (isset($edge[$x . ',' . $y])) {
                $onEdge[] = [$x, $y, $image];
            }
        }
        $defs = '';
        $images = self::patterned('proj-above-' . $level, $onEdge, $square, $defs);

        return '<svg class="level-plane level-plane--above" data-level="' . $level . '" data-depth="' . ($z - $level) . '" viewBox="0 0 ' . $w . ' ' . $h . '"'
            . ' xmlns="http://www.w3.org/2000/svg" pointer-events="none"><defs>' . $defs . '</defs>'
            . '<path d="' . $shape(array_diff_key($ground, $edge)) . '" fill="' . self::ABOVE_MIST . '"/>'
            . '<path d="' . $shape($edge) . '" fill="' . self::GROUND_BASE . '"/>' . $images
            . self::frame($w, $h, $level) . '</svg>';
    }

    /** A pattern repeating $image once per cell, aligned on the board's grid */
    private static function pattern(string $id, string $image): string
    {
        return '<pattern id="' . $id . '" patternUnits="userSpaceOnUse" width="' . View::TILE_PX . '" height="' . View::TILE_PX . '">'
            . '<image width="' . View::TILE_PX . '" height="' . View::TILE_PX . '" href="' . htmlspecialchars($image, ENT_QUOTES) . '"/></pattern>';
    }

    /**
     * What drawn() gives, as one shape per image filled with that image's
     * pattern instead of one image per cell: the browser lays out and paints
     * a handful of shapes, not thousands of images. Shapes stack in the
     * order their images first come, bottom to top as drawn() lists them.
     * Adds the patterns to $defs.
     *
     * @param list<array{int, int, string}> $drawn x, y, image
     */
    private static function patterned(string $idPrefix, array $drawn, callable $square, string &$defs): string
    {
        $paths = [];
        foreach ($drawn as [$x, $y, $image]) {
            $paths[$image] = ($paths[$image] ?? '') . $square($x, $y);
        }
        $svg = '';
        foreach (array_keys($paths) as $n => $image) {
            $id = $idPrefix . '-img-' . $n;
            $defs .= self::pattern($id, $image);
            $svg .= '<path d="' . $paths[$image] . '" fill="url(#' . $id . ')"/>';
        }

        return $svg;
    }

    /** The dotted frame of a plane and its number, as the projection draws them for every level, the viewer's included */
    public static function frame(int $w, int $h, int $level): string
    {
        $k = $w / 1050;

        $box = '<rect x="' . 3 * $k . '" y="' . 3 * $k . '" width="' . ($w - 6 * $k) . '" height="' . ($h - 6 * $k) . '" fill="none"';

        // A dark outline under the light dashes: readable on light floors too
        return $box . ' stroke="#2b3440" stroke-opacity=".5" stroke-width="' . 9 * $k . '"/>'
            . $box . ' stroke="#c9d6e2" stroke-opacity=".9" stroke-width="' . 5 * $k . '" stroke-dasharray="' . 22 * $k . ' ' . 14 * $k . '"/>'
            // The number keeps a readable size on a small board: a share of the side, not the artifact's 30 on 1050
            . '<text x="' . round($w * 0.025, 1) . '" y="' . round($w * 0.08, 1) . '" class="level-plane-tag" style="font-size:' . round($w * 0.06, 1) . 'px;stroke-width:' . round($w * 0.012, 1) . 'px">z ' . $level . '</text>';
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
     * What to draw on that level in the box, bottom to top: the floors,
     * the materials, the elements, then the
     * characters and structures that have an image.
     *
     * @param array{int, int, int, int} $box
     * @return list<array{int, int, string, bool}> x, y, image, whether it glows
     */
    private function drawn(string $plan, int $z, array $box, ?int $viewerId): array
    {
        $drawn = [];
        $inBox = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';
        $params = [$plan, $z, $box[0], $box[1], $box[2], $box[3]];
        $elements = new \App\Service\MapElementService();
        foreach (['tiles' => 'map_tiles', \App\Service\Map\MaterialService::LAYER => 'map_materials', 'elements' => 'map_elements'] as $layer => $table) {
            foreach ($this->db->fetchAllAssociative('SELECT t.name, c.x, c.y FROM ' . $table . ' t JOIN coords c ON c.id = t.coords_id WHERE ' . $inBox, $params) as $row) {
                $drawn[] = [(int) $row['x'], (int) $row['y'], AnimatedLayersView::still(View::layerImage($layer, (string) $row['name'])), $layer === 'elements' && $elements->glows((string) $row['name'])];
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
                $drawn[] = [(int) $row['x'], (int) $row['y'], AnimatedLayersView::still((string) $row['avatar']), false];
            }
        }

        return $drawn;
    }

    /** The plan's ground image, as the board draws it at z 0, still */
    public static function background(string $plan): ?string
    {
        $config = plans()->read($plan);
        foreach ([is_object($config) && !empty($config->bg) ? (string) $config->bg : '', 'img/tiles/' . $plan . '.webp', 'img/tiles/' . $plan . '.png'] as $image) {
            if ($image !== '' && is_file($image)) {
                return AnimatedLayersView::still($image);
            }
        }

        return null;
    }
}
