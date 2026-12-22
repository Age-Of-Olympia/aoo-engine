<?php

namespace App\Board;

use App\Entity\BuildingDetails;
use App\Enum\EntityCategory;
use App\Service\BuildingService;
use App\Service\CellShadeService;
use App\Service\Map\EntitySpriteService;
use App\Service\Map\EntityTypeFootprintService;
use App\Service\Map\FallService;
use App\Service\Map\MaterialService;
use App\Service\Map\SceneryFiguresInSight;
use App\Service\Map\SolidGroundService;
use App\Service\Map\TileOccupancyService;
use App\Service\Map\WeatherService;
use App\Service\MapElementService;
use App\Service\RaceService;
use App\View\AnimatedLayersView;
use App\View\LowerLevelView;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Reads what a viewer sees, with the rules of the current board
 * (Classes\View): one query per layer and one for the entities, each
 * bounded by the sight box (index plan, z, x, y on coords). Images come
 * still; on the viewer's level, what animates says how (Placed::$motion).
 */
final readonly class BoardReader
{
    private const IN_SIGHT = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';
    /** Seen from above, a level shows its characters and structures, not its plants (LowerLevelView) */
    private const HIDDEN_BELOW = ['plant'];
    /** In the map editor, what a biome lays by itself, beside what was painted */
    private const LAID_BY_BIOME_OPACITY = 0.45;
    /** Layers whose animated images move on the viewer's level */
    private const MOVING = [Layer::Ground, Layer::Element, Layer::Mark];
    /** What the board draws under the entities, and what a level below shows */
    private const UNDER = [Layer::Ground, Layer::Material, Layer::Element];
    /** Levels over the viewer shown in the projection view, at most (LowerLevelView) */
    private const ABOVE = 2;

    public function __construct(private Connection $db)
    {
    }

    /**
     * @param bool $levelsBelow above the surface, the levels under the viewer too, seen through its empty cells
     * @param bool $levelsAbove for the projection view, the levels over the viewer (none underground, where what is above stays unknown)
     * @param bool $editor the map editor's board (tiled.php): the materials a biome lays faded, the triggers and dialogs,
     *                     the weather marks, and what lies under a material, only its ground hidden
     */
    public function read(Sight $sight, ?int $viewerId, bool $levelsBelow = false, bool $levelsAbove = false, bool $editor = false): Board
    {
        $below = [];
        for ($z = 0; $levelsBelow && $z < $sight->z; $z++) {
            $level = self::shrunkSight($sight, $z);
            $entities = array_values(array_filter(
                $this->entities($level, $viewerId),
                static fn (Entity $entity): bool => !in_array($entity->type, self::HIDDEN_BELOW, true)
            ));
            // Only the surface has a ground image: a level above it shows what is under it
            $below[] = new Board($level, $z === 0 ? self::background($level) : null, $this->placed($level, self::UNDER), $entities);
        }

        $cells = $this->cells($sight);
        $scenery = (new SceneryFiguresInSight($this->db))->forWindow(array_keys($cells));

        return new Board(
            $sight,
            self::background($sight),
            $this->placed($sight, $editor ? Layer::cases() : Layer::play(), $scenery['covered'], viewersLevel: true, editor: $editor),
            [...$this->entities($sight, $viewerId), ...self::figures($scenery['figures'])],
            $below,
            $this->blocked($sight, $cells, (int) $viewerId),
            $below === [] ? [] : $this->floorAround($sight),
            $this->weather($sight, (int) $viewerId),
            $levelsAbove && $sight->z >= 0 ? $this->above($sight, $viewerId) : [],
            $below === [] ? [] : $this->landings($sight),
            $this->shade($sight),
        );
    }

    /**
     * As Classes\View: the cells darkened by hand, each one square of its
     * level's opacity on the plan, with the ring beyond the sight a step
     * slides in; null where none is.
     *
     * @return ?array{color: string, cells: list<array{int, int, float}>}
     */
    private function shade(Sight $sight): ?array
    {
        $rows = $this->db->fetchAllNumeric(
            'SELECT c.x, c.y, c.shade FROM coords c WHERE ' . self::IN_SIGHT . ' AND c.shade > 0',
            [$sight->plan, $sight->z, $sight->minX - 1, $sight->maxX + 1, $sight->minY - 1, $sight->maxY + 1]
        );
        if ($rows === []) {
            return null;
        }
        $shades = new CellShadeService();

        return [
            'color' => $shades->forPlan($sight->plan)['color'],
            'cells' => array_map(static fn (array $row): array => [(int) $row[0], (int) $row[1], $shades->opacityOnPlan($sight->plan, (int) $row[2])], $rows),
        ];
    }

    /**
     * The levels over the viewer shown in the projection view, nearest
     * first, each one cell wider than the sight: a cell on the sight's side
     * is on the edge of a level's ground only if the ground stops there.
     * The client draws the edge plainly and the rest under a mist.
     *
     * @return list<Board>
     */
    private function above(Sight $sight, ?int $viewerId): array
    {
        $above = [];
        for ($z = $sight->z + 1; $z <= $sight->z + self::ABOVE; $z++) {
            $ring = new Sight($sight->plan, $sight->x, $sight->y, $z, $sight->minX - 1, $sight->maxX + 1, $sight->minY - 1, $sight->maxY + 1);
            $placed = $this->placed($ring, self::UNDER);
            if ($placed !== []) {
                $above[] = new Board($ring, null, $placed, $this->entities($ring, $viewerId));
            }
        }

        return $above;
    }

    /**
     * As Classes\View: the weather mark under the viewer wins over the
     * biome's weather, which wins over the plan's; none underground.
     *
     * @return ?array{label: string, image: string, direction: string, seconds: float}
     */
    private function weather(Sight $sight, int $viewerId): ?array
    {
        if ($sight->z < 0) {
            return null;
        }
        $weathers = new WeatherService();
        $mark = $this->db->fetchOne(
            "SELECT t.name FROM map_marks t JOIN coords c ON c.id = t.coords_id
             WHERE c.plan = ? AND c.z = ? AND c.x = ? AND c.y = ? AND t.name LIKE '" . WeatherService::MARK_PREFIX . "%' LIMIT 1",
            [$sight->plan, $sight->z, $sight->x, $sight->y]
        );
        $plan = plans()->read($sight->plan);
        $weather = is_string($mark)
            ? $weathers->byMark($mark)
            : $weathers->over((object) ['plan' => $sight->plan, 'x' => $sight->x, 'y' => $sight->y, 'z' => $sight->z], $plan->weather ?? null, $viewerId);

        return $weather === null ? null : [
            'label' => $weather['label'], 'image' => $weather['image'], 'direction' => $weather['direction'], 'seconds' => $weather['seconds'],
        ];
    }

    /**
     * The ring of cells around the view that have ground (a tile or a
     * material): the current board reads one cell further on each side so
     * a hole at the edge gets its shadow from the floor beyond (LowerLevelView).
     *
     * @return list<array{int, int}>
     */
    private function floorAround(Sight $sight): array
    {
        $ring = new Sight($sight->plan, $sight->x, $sight->y, $sight->z, $sight->minX - 1, $sight->maxX + 1, $sight->minY - 1, $sight->maxY + 1);
        $floor = [];
        foreach ($this->db->fetchAllNumeric(
            'SELECT DISTINCT c.x, c.y FROM coords c
             WHERE ' . self::IN_SIGHT . ' AND NOT (c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?)
             AND (EXISTS (SELECT 1 FROM map_tiles t WHERE t.coords_id = c.id) OR EXISTS (SELECT 1 FROM map_materials m WHERE m.coords_id = c.id))',
            [...self::params($ring), $sight->minX, $sight->maxX, $sight->minY, $sight->maxY]
        ) as [$x, $y]) {
            $floor[] = [(int) $x, (int) $y];
        }

        return $floor;
    }

    /** Level z seen from above: drawn smaller about the viewer, so a wider box fills the view (LowerLevelView). */
    private static function shrunkSight(Sight $sight, int $z): Sight
    {
        $scale = LowerLevelView::SCALE ** ($sight->z - $z);
        $grow = (int) ceil(max($sight->maxX - $sight->minX + 1, $sight->maxY - $sight->minY + 1) / 2 * (1 / $scale - 1));

        return new Sight($sight->plan, $sight->x, $sight->y, $z, $sight->minX - $grow, $sight->maxX + $grow, $sight->minY - $grow, $sight->maxY + $grow);
    }

    /**
     * The empty cells around the viewer, where a step is a jump, and how
     * many levels down it lands (FallService, the rule the step applies):
     * the board shows the step there, in the shrunk level below.
     *
     * @return list<array{int, int, int}> x, y, depth
     */
    private function landings(Sight $sight): array
    {
        $fall = new FallService($this->db);
        $landings = [];
        foreach ([[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]] as [$dx, $dy]) {
            $cell = (object) ['x' => $sight->x + $dx, 'y' => $sight->y + $dy, 'z' => $sight->z, 'plan' => $sight->plan];
            $landing = $fall->isEmpty($cell) ? $fall->landing($cell) : null;
            if ($landing !== null) {
                $landings[] = [$cell->x, $cell->y, $sight->z - (int) $landing->z];
            }
        }

        return $landings;
    }

    /** As Classes\View: the plan's ground at the surface, rock below it, sky above. */
    private static function background(Sight $sight): ?string
    {
        return match (true) {
            $sight->z < 0 => 'img/tiles/underground.webp',
            $sight->z > 0 => 'img/tiles/sky.webp',
            default => LowerLevelView::background($sight->plan),
        };
    }

    /** @return array<int, array{int, int}> coords id => x, y of every cell in sight */
    private function cells(Sight $sight): array
    {
        $cells = [];
        foreach ($this->db->fetchAllNumeric('SELECT c.id, c.x, c.y FROM coords c WHERE ' . self::IN_SIGHT, self::params($sight)) as [$id, $x, $y]) {
            $cells[(int) $id] = [(int) $x, (int) $y];
        }

        return $cells;
    }

    /**
     * The layers asked for, in their order, as the current board draws them:
     * foreground pieces skip the cells a scenery figure covers whole; on the
     * viewer's level, what lies under a material (ground, element, item)
     * stays hidden until dug, and half the cells of a fluid shift its
     * texture.
     *
     * @param list<Layer> $layers
     * @param array<int, true> $covered coords ids drawn by a figure: their pieces are not
     * @return list<Placed>
     */
    private function placed(Sight $sight, array $layers, array $covered = [], bool $viewersLevel = false, bool $editor = false): array
    {
        $rowsByLayer = [];
        foreach ($layers as $layer) {
            if ($layer === Layer::Material) {
                $rowsByLayer[$layer->value] = $this->materials($sight, $editor);
                continue;
            }
            [$sql, $params] = $this->layerQuery($layer, $sight, $editor);
            $rowsByLayer[$layer->value] = $this->db->fetchAllAssociative($sql, $params);
        }
        // A full material (rock) hides the ground, elements and items of its cell, on the viewer's level
        $full = [];
        foreach ($viewersLevel ? $rowsByLayer[Layer::Material->value] ?? [] : [] as $row) {
            $full[$row['x'] . ',' . $row['y']] = true;
        }

        $elements = new MapElementService();
        $elbows = $viewersLevel ? $this->elbows($sight, $elements) : [];
        $placed = [];
        foreach ($layers as $layer) {
            foreach ($rowsByLayer[$layer->value] as $row) {
                if (!self::hidden($layer, $row, $covered, $full, $editor)) {
                    array_push($placed, ...self::placedOf($layer, $row, $elements, $elbows, $viewersLevel));
                }
            }
        }

        return $placed;
    }

    /**
     * Whether a row is not drawn: a foreground piece of a figure drawn
     * whole (the ground under it stays), or what a full material covers.
     *
     * @param array<string, mixed> $row
     * @param array<int, true>     $covered coords ids of figures drawn whole
     * @param array<string, true>  $full    "x,y" of full materials
     * @param bool                 $editor  the editor keeps the water and the items in view, to clean them up
     */
    private static function hidden(Layer $layer, array $row, array $covered, array $full, bool $editor = false): bool
    {
        if ($layer === Layer::Foreground) {
            return isset($covered[(int) $row['coords_id']]);
        }

        return in_array($layer, $editor ? [Layer::Ground] : [Layer::Ground, Layer::Element, Layer::Item], true) && isset($full[$row['x'] . ',' . $row['y']]);
    }

    /**
     * The materials in sight, as the current board draws them (Classes\View):
     * the ones painted and the ones the biomes lay; a material shows where it
     * fills its cell. The editor fades what a biome lays, to tell it from the
     * painted ones.
     *
     * @return list<array{name: string, coords_id: int, x: int, y: int, rotation: int, opacity: float}>
     */
    private function materials(Sight $sight, bool $editor): array
    {
        $area = ['xMin' => $sight->minX, 'xMax' => $sight->maxX, 'yMin' => $sight->minY, 'yMax' => $sight->maxY];
        $service = new MaterialService($this->db);
        $codes = $service->codesIn($sight->plan, $sight->z, $area);
        $painted = $editor ? $service->paintedIn($sight->plan, $sight->z, $area) : $codes;
        $cells = array_map(static fn (string $cell): array => array_map('intval', explode(',', $cell)), array_keys($codes));
        $full = (new SolidGroundService($this->db))->fullAmong($sight->plan, $sight->z, $cells);
        $rows = [];
        foreach (array_intersect_key($codes, $full) as $cell => $code) {
            [$x, $y] = array_map('intval', explode(',', $cell));
            $rows[] = ['name' => (string) $code, 'coords_id' => 0, 'x' => $x, 'y' => $y, 'rotation' => 0, 'opacity' => isset($painted[$cell]) ? 1.0 : self::LAID_BY_BIOME_OPACITY];
        }

        return $rows;
    }

    /**
     * What a row draws: one placed thing, or the two halves of a fluid's
     * bend, each turned to the run it joins. On the viewer's level a fluid
     * shifts its texture on half the cells and what animates moves; the
     * levels below draw both still and unshifted (LowerLevelView).
     *
     * @param array<string, mixed>                                                  $row
     * @param array<string, list<array{side: string, rotation: int, clip: string}>> $elbows
     * @return list<Placed>
     */
    private static function placedOf(Layer $layer, array $row, MapElementService $elements, array $elbows, bool $viewersLevel): array
    {
        $name = (string) $row['name'];
        $image = View::layerImage($layer->imageDir(), $name);
        $fluid = $layer === Layer::Element && $elements->isFluid($name);
        [$x, $y] = [(int) $row['x'], (int) $row['y']];
        // As Classes\View: the ground, elements and marks of the viewer's level move
        $motion = $viewersLevel && in_array($layer, self::MOVING, true) && is_file($image) ? AnimatedLayersView::motion($image) : null;
        $halves = ($fluid ? $elbows["$x,$y"] ?? null : null) ?? [['rotation' => (int) $row['rotation'], 'clip' => '']];

        return array_map(static fn (array $half): Placed => new Placed(
            $layer,
            $x,
            $y,
            $name,
            AnimatedLayersView::still($image),
            $half['rotation'],
            $row['opacity'] ?? self::opacity($layer, $image, $name, $elements),
            $layer === Layer::Element && $elements->glows($name),
            $fluid,
            $fluid && $viewersLevel ? self::shift($image, $half['rotation'], $x, $y) : [0.0, 0.0],
            $motion,
            $half['clip'],
        ), $halves);
    }

    /**
     * The bends of the fluid elements in sight, as Classes\View finds them
     * (elementElbow): its two halves by "x,y", read with the ring around
     * the view as the current board reads it.
     *
     * @return array<string, list<array{side: string, rotation: int, clip: string}>>
     */
    private function elbows(Sight $sight, MapElementService $elements): array
    {
        $ring = new Sight($sight->plan, $sight->x, $sight->y, $sight->z, $sight->minX - 1, $sight->maxX + 1, $sight->minY - 1, $sight->maxY + 1);
        [$sql, $params] = $this->layerQuery(Layer::Element, $ring);
        $elementAt = [];
        $rotationAt = [];
        foreach ($this->db->fetchAllAssociative($sql, $params) as $row) {
            $elementAt[$row['x'] . ',' . $row['y']] = (string) $row['name'];
            $rotationAt[$row['x'] . ',' . $row['y']] = (int) $row['rotation'];
        }
        $axes = [];
        $elbows = [];
        foreach ($elementAt as $key => $name) {
            [$x, $y] = array_map('intval', explode(',', $key));
            if ($x < $sight->minX || $x > $sight->maxX || $y < $sight->minY || $y > $sight->maxY || !$elements->isFluid($name)) {
                continue;
            }
            $family = View::elementFamily($name);
            $axes[$family] ??= View::elementAxes($elementAt, $rotationAt, $family);
            $elbow = View::elementElbow($elementAt, $rotationAt, $axes[$family], $x, $y, $name);
            if ($elbow !== null) {
                $elbows[$key] = $elbow;
            }
        }

        return $elbows;
    }

    /**
     * As Classes\View::cellPhase: half the cells of a fluid are shifted half
     * a tile along the texture's flow (that of the animated image).
     *
     * @return array{0: float, 1: float}
     */
    private static function shift(string $image, int $rotation, int $x, int $y): array
    {
        $axis = View::textureFlowAxis($image);
        $phase = View::cellPhase($axis, $rotation, $x, $y) * View::TILE_PX;

        return $axis === 'x' ? [$phase, 0.0] : [0.0, $phase];
    }

    /**
     * As the current board: an element or a mark in WebP (water, footprints)
     * is an opaque frame meant to show the ground through, at half opacity,
     * unless the element's type sets its own.
     */
    private static function opacity(Layer $layer, string $image, string $name, MapElementService $elements): float
    {
        if (!in_array($layer, [Layer::Element, Layer::Mark], true)) {
            return 1.0;
        }
        $typeOpacity = $layer === Layer::Element ? $elements->opacityOf($name) : null;

        return $typeOpacity !== null ? $typeOpacity / 100 : (str_ends_with($image, '.webp') ? 0.5 : 1.0);
    }

    /**
     * One layer's rows in sight: name, coords_id, x, y, rotation.
     *
     * @return array{string, list<int|string>}
     */
    private function layerQuery(Layer $layer, Sight $sight, bool $editor = false): array
    {
        $params = self::params($sight);
        $select = 'SELECT t.name, t.coords_id, c.x, c.y, ' . (in_array($layer, [Layer::Ground, Layer::Element], true) ? 't.rotation' : '0') . ' AS rotation'
            . " FROM {$layer->table()} t JOIN coords c ON c.id = t.coords_id WHERE " . self::IN_SIGHT;

        return match ($layer) {
            // One bag per cell, for the items lying there and the dropped ones
            Layer::Item => ["SELECT 'loot' AS name, c.id AS coords_id, c.x, c.y, 0 AS rotation FROM coords c WHERE " . self::IN_SIGHT
                . " AND (EXISTS (SELECT 1 FROM map_items i WHERE i.coords_id = c.id)"
                . " OR EXISTS (SELECT 1 FROM players d WHERE d.coords_id = c.id AND d.slot = 'dropped'))", $params],
            // Elements stack by their type's level: sheets, then traces, then volumes
            Layer::Element => [$select . ' ORDER BY ' . (new MapElementService())->depthSql('t.name') . ', t.id', $params],
            // A weather mark is never drawn in play: it sets the weather of the cell; the editor shows it
            Layer::Mark => [$select . ($editor ? '' : " AND t.name NOT LIKE '" . WeatherService::MARK_PREFIX . "%'"), $params],
            // The followers by a character (a merchant's stall, an illusion's double) are drawn as pieces
            Layer::Foreground => [$select . ' UNION ALL SELECT t.name, t.coords_id, c.x, c.y, 0 FROM players_followers t JOIN coords c ON c.id = t.coords_id WHERE '
                . self::IN_SIGHT, [...$params, ...$params]],
            default => [$select, $params],
        };
    }

    /**
     * Everything with a row in players, as the current board shows it:
     *  - scenery is drawn as figures or as its foreground pieces, never as an entity;
     *  - an item lying on the ground stays out (the cell's purse mark shows it);
     *  - an invisible character shows to themselves only, and on a plan that
     *    hides characters, real players other than the viewer stay out;
     *  - its picture follows entityImage();
     *  - an entity whose type covers several cells spans them, with the
     *    sprite stitched from its pieces, and a building being raised shows the site.
     *
     * @return list<Entity>
     */
    private function entities(Sight $sight, ?int $viewerId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.id, p.player_type, p.name, p.race, p.avatar, c.x, c.y, b.build_state
               FROM players p
               JOIN coords c ON c.id = p.coords_id
               LEFT JOIN buildings b ON b.player_id = p.id
              WHERE " . self::IN_SIGHT . " AND p.slot <> 'dropped' AND p.player_type <> 'scenery'
                AND (p.id = ? OR p.id NOT IN (SELECT player_id FROM players_options WHERE name = 'invisibleMode'))",
            [...self::params($sight), (int) $viewerId]
        );
        $charactersVisible = TileOccupancyService::charactersVisibleOn(plans()->read($sight->plan) ?: null);
        $footprints = (new EntityTypeFootprintService())->catalogue();
        $sprites = new EntitySpriteService();

        $entities = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $type = (string) $row['player_type'];
            $race = (string) $row['race'];
            $isStructure = EntityCategory::fromPlayerType($type)->isStructure();
            if (!$isStructure && !$charactersVisible && (int) $viewerId > 0 && $id > 0 && $id !== $viewerId) {
                continue;
            }

            $image = self::entityImage($type, $race, (string) $row['name'], (string) $row['avatar']);
            $footprint = $footprints[$race] ?? null;
            $spans = $footprint !== null && !$footprint->isSingleCell();
            if ($spans) {
                $image = $sprites->spriteOf($race) ?? $image;
            }
            if ($row['build_state'] === BuildingDetails::STATE_CONSTRUCTION) {
                $image = BuildingService::siteImage($spans);
            }

            $entities[] = new Entity(
                $id,
                $type,
                (int) $row['x'],
                (int) $row['y'],
                (string) $row['name'],
                $race,
                AnimatedLayersView::still($image),
                $spans ? $footprint->width() : 1,
                $spans ? $footprint->height() : 1,
                in_array($type, ['plant', 'route', 'scenery'], true) ? null : RaceService::getRaceColor($race),
                EntityCategory::fromPlayerType($type)->isStructure(),
            );
        }

        return $entities;
    }

    /**
     * The picture of an entity on its own cell: a plant or a road shows its
     * type's (img/plants, img/routes), a structure without a picture gets
     * its type's, else its initials (Classes\View).
     */
    public static function entityImage(string $type, string $race, string $name, string $avatar): string
    {
        $image = match ($type) {
            'plant' => View::layerImage('plants', $race),
            'route' => View::layerImage('routes', $race),
            default => $avatar,
        };
        // As Classes\View: plants and roads keep their layer's picture, missing or not
        $layered = in_array($type, ['plant', 'route'], true);
        if (!$layered && EntityCategory::fromPlayerType($type)->isStructure() && ($image === '' || !file_exists($image))) {
            $image = $type === 'item' ? View::boardExemplarSprite($race, $name) : View::structureSprite($race, $name);
        }

        return $image;
    }

    /**
     * Scenery drawn whole across its box (SceneryFiguresInSight).
     *
     * @param list<array{id:int, name:string, family:string, image:string, x:int, y:int, w:int, h:int}> $figures
     * @return list<Entity>
     */
    private static function figures(array $figures): array
    {
        return array_map(static fn (array $figure): Entity => new Entity(
            $figure['id'],
            'scenery',
            $figure['x'],
            $figure['y'],
            $figure['name'],
            $figure['family'],
            AnimatedLayersView::still($figure['image']),
            $figure['w'],
            $figure['h'],
        ), $figures);
    }

    /**
     * The cells in sight a step to would be refused, as the server will
     * refuse it (TileOccupancyService), so the board offers no step there.
     *
     * @param array<int, array{int, int}> $cells
     * @return list<array{int, int}>
     */
    private function blocked(Sight $sight, array $cells, int $viewerId): array
    {
        $refusals = (new TileOccupancyService())->blockedForStep(
            array_keys($cells),
            $viewerId,
            TileOccupancyService::charactersVisibleOn(plans()->read($sight->plan) ?: null)
        );

        return array_map(static fn (int $coordsId): array => $cells[$coordsId], array_keys($refusals));
    }

    /** @return list<int|string> */
    private static function params(Sight $sight): array
    {
        return [$sight->plan, $sight->z, $sight->minX, $sight->maxX, $sight->minY, $sight->maxY];
    }
}
