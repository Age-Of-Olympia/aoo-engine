<?php

namespace App\Board;

use App\Service\CellShadeService;
use App\Service\Map\FallService;
use App\Service\Map\SceneryFiguresInSight;
use App\Service\Map\TileOccupancyService;
use App\Service\Map\WeatherService;
use Doctrine\DBAL\Connection;

/**
 * Reads what a viewer sees, with the rules of the current board
 * (Classes\View): the cells' layers (PlacedReader), who stands on them
 * (EntityReader), the levels around, and what lies over it all. Each query
 * is bounded by the sight's box (index plan, z, x, y on coords).
 */
final readonly class BoardReader
{
    /** Seen from above, a level shows its characters and structures, not its plants (LowerLevelView) */
    private const HIDDEN_BELOW = ['plant'];
    /** What the board draws under the entities, and what another level shows */
    private const UNDER = [Layer::Ground, Layer::Material, Layer::Element];
    /** Levels over the viewer shown in the projection view, at most (LowerLevelView) */
    private const ABOVE = 2;

    private PlacedReader $placed;
    private EntityReader $entities;

    public function __construct(private Connection $db)
    {
        $this->placed = new PlacedReader($db);
        $this->entities = new EntityReader($db);
    }

    /**
     * @param bool $levelsBelow above the surface, the levels under the viewer too, seen through its empty cells
     * @param bool $levelsAbove for the projection view, the levels over the viewer (none underground, where what is above stays unknown)
     * @param bool $editor the map editor's board (tiled.php): the materials a biome lays faded, the triggers and dialogs,
     *                     the weather marks, and what lies under a material, only its ground hidden
     */
    public function read(Sight $sight, ?int $viewerId, bool $levelsBelow = false, bool $levelsAbove = false, bool $editor = false): Board
    {
        $below = $levelsBelow ? $this->below($sight, $viewerId) : [];
        $cells = $this->cells($sight);
        $scenery = (new SceneryFiguresInSight($this->db))->forWindow(array_keys($cells));

        return new Board(
            $sight,
            self::background($sight),
            $this->placed->ofViewersLevel($sight, $editor ? Layer::cases() : Layer::play(), $scenery['covered'], $editor),
            [...$this->entities->inSight($sight, $viewerId), ...EntityReader::figures($scenery['figures'])],
            $below,
            $this->blocked($sight, $cells, (int) $viewerId),
            $below === [] ? [] : $this->floorAround($sight),
            $this->weather($sight, (int) $viewerId),
            $levelsAbove && $sight->z >= 0 ? $this->above($sight, $viewerId) : [],
            $below === [] ? [] : (new FallService($this->db))->landingsAround((object) ['plan' => $sight->plan, 'x' => $sight->x, 'y' => $sight->y, 'z' => $sight->z]),
            $this->shade($sight),
        );
    }

    /**
     * The levels under the viewer, deepest first, seen through its empty cells.
     *
     * @return list<Board>
     */
    private function below(Sight $sight, ?int $viewerId): array
    {
        $below = [];
        for ($z = 0; $z < $sight->z; $z++) {
            $level = $sight->ofLevelBelow($z);
            $entities = array_filter(
                $this->entities->inSight($level, $viewerId),
                static fn (Entity $entity): bool => !in_array($entity->type, self::HIDDEN_BELOW, true)
            );
            // Only the surface has a ground image: a level above it shows what is under it
            $below[] = new Board($level, $z === 0 ? self::background($level) : null, $this->placed->ofOtherLevel($level, self::UNDER), self::afar($entities));
        }

        return $below;
    }

    /**
     * The levels over the viewer shown in the projection view, nearest
     * first. One sees where such a level is, not what is on it: only the
     * edge of its ground is told, what lies and stands there with it; the
     * rest is a mist. A cell is on the edge when one of the eight around it
     * has no ground, so the level is read one cell past the sight.
     *
     * @return list<Board>
     */
    private function above(Sight $sight, ?int $viewerId): array
    {
        $above = [];
        for ($z = $sight->z + 1; $z <= $sight->z + self::ABOVE; $z++) {
            $level = $sight->onLevel($z);
            $placed = $this->placed->ofOtherLevel($level->wider(), self::UNDER);
            $ground = [];
            foreach ($placed as $thing) {
                if ($thing->layer !== Layer::Element) {
                    $ground[$thing->x . ',' . $thing->y] = [$thing->x, $thing->y];
                }
            }
            $inSight = array_filter($ground, static fn (array $cell): bool => $sight->has(...$cell));
            if ($inSight === []) {
                continue;
            }
            $edge = array_filter($inSight, static function (array $cell) use ($ground): bool {
                foreach ([[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]] as [$dx, $dy]) {
                    if (!isset($ground[($cell[0] + $dx) . ',' . ($cell[1] + $dy)])) {
                        return true;
                    }
                }

                return false;
            });
            $onEdge = static fn (Placed|Entity $thing): bool => isset($edge[$thing->x . ',' . $thing->y]);
            $above[] = new Board(
                $level,
                null,
                array_values(array_filter($placed, $onEdge)),
                self::afar(array_filter($this->entities->inSight($level, $viewerId), $onEdge)),
                mist: array_values(array_diff_key($inSight, $edge)),
            );
        }

        return $above;
    }

    /**
     * @param array<Entity> $entities
     * @return list<Entity> bottom to top
     */
    private static function afar(array $entities): array
    {
        usort($entities, static fn (Entity $a, Entity $b): int => $a->depth() <=> $b->depth());

        return array_map(static fn (Entity $entity): Entity => $entity->seenFromAfar(), $entities);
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
            'SELECT c.x, c.y, c.shade FROM coords c WHERE ' . Sight::SQL . ' AND c.shade > 0',
            $sight->wider()->params()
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
        $floor = [];
        foreach ($this->db->fetchAllNumeric(
            'SELECT DISTINCT c.x, c.y FROM coords c
             WHERE ' . Sight::SQL . ' AND NOT (c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?)
             AND (EXISTS (SELECT 1 FROM map_tiles t WHERE t.coords_id = c.id) OR EXISTS (SELECT 1 FROM map_materials m WHERE m.coords_id = c.id))',
            [...$sight->wider()->params(), $sight->minX, $sight->maxX, $sight->minY, $sight->maxY]
        ) as [$x, $y]) {
            $floor[] = [(int) $x, (int) $y];
        }

        return $floor;
    }

    /** The plan's ground at the surface, rock below it, sky above. */
    private static function background(Sight $sight): ?string
    {
        return match (true) {
            $sight->z < 0 => 'img/tiles/underground.webp',
            $sight->z > 0 => 'img/tiles/sky.webp',
            default => BoardImages::background($sight->plan),
        };
    }

    /** @return array<int, array{int, int}> coords id => x, y of every cell in sight */
    private function cells(Sight $sight): array
    {
        $cells = [];
        foreach ($this->db->fetchAllNumeric('SELECT c.id, c.x, c.y FROM coords c WHERE ' . Sight::SQL, $sight->params()) as [$id, $x, $y]) {
            $cells[(int) $id] = [(int) $x, (int) $y];
        }

        return $cells;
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
}
