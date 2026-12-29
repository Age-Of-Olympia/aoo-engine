<?php

namespace App\Board;

use App\Service\Map\MaterialService;
use App\Service\Map\SolidGroundService;
use App\Service\Map\WeatherService;
use App\Service\MapElementService;
use Doctrine\DBAL\Connection;

/**
 * What lies on a level's cells, layer by layer (map_tiles, map_materials,
 * map_elements…), as the current board draws it (Classes\View). One per
 * board: what several levels share is read once.
 */
final class PlacedReader
{
    /** In the map editor, what a biome lays by itself, beside what was painted */
    private const LAID_BY_BIOME_OPACITY = 0.45;
    /** Layers whose animated images move on the viewer's level */
    private const MOVING = [Layer::Ground, Layer::Element, Layer::Mark];

    private readonly MapElementService $elements;
    private readonly MaterialService $materials;
    private readonly SolidGroundService $solid;

    public function __construct(private readonly Connection $db)
    {
        $this->elements = new MapElementService();
        $this->materials = new MaterialService($db);
        $this->solid = new SolidGroundService($db);
    }

    /**
     * A level seen from another one: still, nothing hidden.
     *
     * @param list<Layer> $layers bottom to top
     * @return list<Placed>
     */
    public function ofOtherLevel(Sight $sight, array $layers): array
    {
        $placed = [];
        foreach ($layers as $layer) {
            foreach ($layer === Layer::Material ? $this->materialRows($sight, false) : $this->rows($layer, $sight) as $row) {
                $placed[] = $this->still($layer, $row);
            }
        }

        return $placed;
    }

    /**
     * The viewer's level: a full material (rock) hides the ground, elements
     * and items of its cell; a foreground piece of a figure drawn whole is
     * not drawn; fluids bend, shift and move. The ground comes one cell
     * further than the sight, as Classes\View sends it, so a step slides
     * real ground in before the server answers; what lies there
     * (items, marks) stays unsent until it is in sight.
     *
     * @param list<Layer>      $layers  bottom to top
     * @param array<int, true> $covered coords ids drawn by a figure
     * @param bool             $editor  the editor keeps the water and the items under a material in view, to clean them up
     * @return list<Placed>
     */
    public function ofViewersLevel(Sight $sight, array $layers, array $covered, bool $editor): array
    {
        $ring = $sight->wider();
        $materials = $this->materialRows($ring, $editor);
        $full = [];
        foreach ($materials as $row) {
            $full[$row['x'] . ',' . $row['y']] = true;
        }
        $hiddenUnder = $editor ? [Layer::Ground] : [Layer::Ground, Layer::Element, Layer::Item];
        $elements = $this->rows(Layer::Element, $ring);
        $bends = $this->bends($elements);

        $placed = [];
        foreach ($layers as $layer) {
            $rows = match ($layer) {
                Layer::Material => $materials,
                Layer::Element => $elements,
                Layer::Ground, Layer::Foreground => $this->rows($layer, $ring, followersIn: $sight),
                default => $this->rows($layer, $sight, $editor),
            };
            foreach ($rows as $row) {
                $hidden = $layer === Layer::Foreground
                    ? isset($covered[(int) $row['coords_id']])
                    : in_array($layer, $hiddenUnder, true) && isset($full[$row['x'] . ',' . $row['y']]);
                if (!$hidden) {
                    array_push($placed, ...$this->moving($layer, $row, $bends[$row['x'] . ',' . $row['y']] ?? null));
                }
            }
        }

        return $placed;
    }

    /**
     * One layer's rows in sight; `followersIn`: where the characters' followers show, when narrower.
     *
     * @return list<array<string, mixed>> name, coords_id, x, y, rotation
     */
    private function rows(Layer $layer, Sight $sight, bool $editor = false, ?Sight $followersIn = null): array
    {
        $params = $sight->params();
        $select = 'SELECT t.name, t.coords_id, c.x, c.y, ' . (in_array($layer, [Layer::Ground, Layer::Element], true) ? 't.rotation' : '0') . ' AS rotation'
            . " FROM {$layer->table()} t JOIN coords c ON c.id = t.coords_id WHERE " . Sight::SQL;

        return $this->db->fetchAllAssociative(...match ($layer) {
            // One bag per cell, for the items lying there and the dropped ones
            Layer::Item => ["SELECT 'loot' AS name, c.id AS coords_id, c.x, c.y, 0 AS rotation FROM coords c WHERE " . Sight::SQL
                . " AND (EXISTS (SELECT 1 FROM map_items i WHERE i.coords_id = c.id)"
                . " OR EXISTS (SELECT 1 FROM players d WHERE d.coords_id = c.id AND d.slot = 'dropped'))", $params],
            // Elements stack by their type's level: sheets, then traces, then volumes
            Layer::Element => [$select . ' ORDER BY ' . $this->elements->depthSql('t.name') . ', t.id', $params],
            // A weather mark is never drawn in play: it sets the weather of the cell; the editor shows it
            Layer::Mark => [$select . ($editor ? '' : " AND t.name NOT LIKE '" . WeatherService::MARK_PREFIX . "%'"), $params],
            // The followers by a character (a merchant's stall, an illusion's double) are drawn as pieces,
            // but never past the sight: they would tell who is there
            Layer::Foreground => [$select . ' UNION ALL SELECT t.name, t.coords_id, c.x, c.y, 0 FROM players_followers t JOIN coords c ON c.id = t.coords_id WHERE '
                . Sight::SQL, [...$params, ...($followersIn ?? $sight)->params()]],
            default => [$select, $params],
        });
    }

    /**
     * The materials that fill their cell: from the surface up, the painted
     * ones only; underground, those the biomes lay too, faded in the editor
     * to tell them from the painted ones.
     *
     * @return list<array{name: string, coords_id: int, x: int, y: int, rotation: int, opacity: float}>
     */
    private function materialRows(Sight $sight, bool $editor): array
    {
        $area = ['xMin' => $sight->minX, 'xMax' => $sight->maxX, 'yMin' => $sight->minY, 'yMax' => $sight->maxY];
        $painted = $full = $this->materials->paintedIn($sight->plan, $sight->z, $area);
        if ($sight->z < 0) {
            $codes = $this->materials->codesIn($sight->plan, $sight->z, $area);
            $cells = array_map(static fn (string $cell): array => array_map('intval', explode(',', $cell)), array_keys($codes));
            $full = array_intersect_key($codes, $this->solid->fullAmong($sight->plan, $sight->z, $cells));
        }
        $rows = [];
        foreach ($full as $cell => $code) {
            [$x, $y] = array_map('intval', explode(',', (string) $cell));
            $opacity = !$editor || isset($painted[$cell]) ? 1.0 : self::LAID_BY_BIOME_OPACITY;
            $rows[] = ['name' => (string) $code, 'coords_id' => 0, 'x' => $x, 'y' => $y, 'rotation' => 0, 'opacity' => $opacity];
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function still(Layer $layer, array $row): Placed
    {
        $name = (string) $row['name'];
        $image = BoardImages::layerImage($layer->imageDir(), $name);

        return new Placed(
            $layer,
            (int) $row['x'],
            (int) $row['y'],
            $name,
            AnimatedImage::still($image),
            (int) $row['rotation'],
            $row['opacity'] ?? $this->opacity($layer, $image, $name),
            $layer === Layer::Element && $this->elements->glows($name),
            $layer === Layer::Element && $this->elements->isFluid($name),
            sinks: $layer === Layer::Element ? $this->elements->sinksOf($name) : MapElementService::SINKS_FULLY,
        );
    }

    /**
     * What a row draws on the viewer's level: one placed thing, or the two
     * halves of a fluid's bend, each turned to the run it joins; half the
     * cells of a fluid shift its texture, and what animates says how.
     *
     * @param array<string, mixed>                                        $row
     * @param ?list<array{side: string, rotation: int, clip: string}>     $bend
     * @return list<Placed>
     */
    private function moving(Layer $layer, array $row, ?array $bend): array
    {
        $still = $this->still($layer, $row);
        $image = BoardImages::layerImage($layer->imageDir(), $still->name);
        $motion = in_array($layer, self::MOVING, true) && is_file($image) ? AnimatedImage::motion($image) : null;
        $halves = ($still->fluid ? $bend : null) ?? [['rotation' => $still->rotation, 'clip' => '']];

        return array_map(static fn (array $half): Placed => new Placed(
            $layer,
            $still->x,
            $still->y,
            $still->name,
            $still->image,
            $half['rotation'],
            $still->opacity,
            $still->glows,
            $still->fluid,
            $still->fluid ? self::shift($image, $half['rotation'], $still->x, $still->y) : [0.0, 0.0],
            $motion,
            $half['clip'],
            $still->sinks,
        ), $halves);
    }

    /**
     * The bends of the fluid elements: their two halves by "x,y".
     *
     * @param list<array<string, mixed>> $elements
     * @return array<string, list<array{side: string, rotation: int, clip: string}>>
     */
    private function bends(array $elements): array
    {
        $elementAt = [];
        $rotationAt = [];
        foreach ($elements as $row) {
            $elementAt[$row['x'] . ',' . $row['y']] = (string) $row['name'];
            $rotationAt[$row['x'] . ',' . $row['y']] = (int) $row['rotation'];
        }
        $axes = [];
        $bends = [];
        foreach ($elementAt as $key => $name) {
            [$x, $y] = array_map('intval', explode(',', $key));
            if (!$this->elements->isFluid($name)) {
                continue;
            }
            $family = FluidShape::elementFamily($name);
            $axes[$family] ??= FluidShape::elementAxes($elementAt, $rotationAt, $family);
            $bend = FluidShape::elementElbow($elementAt, $rotationAt, $axes[$family], $x, $y, $name);
            if ($bend !== null) {
                $bends[$key] = $bend;
            }
        }

        return $bends;
    }

    /**
     * Half the cells of a fluid are shifted half a tile along the texture's
     * flow (that of the animated image).
     *
     * @return array{0: float, 1: float}
     */
    private static function shift(string $image, int $rotation, int $x, int $y): array
    {
        $axis = FluidShape::textureFlowAxis($image);
        $phase = FluidShape::cellPhase($axis, $rotation, $x, $y) * Board::TILE;

        return $axis === 'x' ? [$phase, 0.0] : [0.0, $phase];
    }

    /**
     * An element or a mark in WebP (water, footprints) is an opaque frame
     * meant to show the ground through, at half opacity, unless the
     * element's type sets its own.
     */
    private function opacity(Layer $layer, string $image, string $name): float
    {
        if (!in_array($layer, [Layer::Element, Layer::Mark], true)) {
            return 1.0;
        }
        $typeOpacity = $layer === Layer::Element ? $this->elements->opacityOf($name) : null;

        return $typeOpacity !== null ? $typeOpacity / 100 : (str_ends_with($image, '.webp') ? 0.5 : 1.0);
    }
}
