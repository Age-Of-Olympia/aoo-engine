<?php

namespace App\Board;

use App\Entity\BuildingDetails;
use App\Enum\EntityCategory;
use App\Service\BuildingService;
use App\Service\Map\EntitySpriteService;
use App\Service\Map\EntityTypeFootprintService;
use App\Service\Map\SceneryFiguresInSight;
use App\Service\Map\TileOccupancyService;
use App\View\AnimatedLayersView;
use App\View\LowerLevelView;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Reads what a viewer sees, with the rules of the current board
 * (Classes\View): one query per layer and one for the entities, each
 * bounded by the sight box (index plan, z, x, y on coords). Images come
 * still: animations are not drawn by the new board yet.
 */
final readonly class BoardReader
{
    private const IN_SIGHT = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';
    /** Seen from above, a level shows its characters and structures, not its plants (LowerLevelView) */
    private const HIDDEN_BELOW = ['plant'];
    /** What the board draws under the entities, and what a level below shows */
    private const UNDER = [Layer::Ground, Layer::Material, Layer::Element];

    public function __construct(private Connection $db)
    {
    }

    /** @param bool $levelsBelow above the surface, the levels under the viewer too, seen through its empty cells */
    public function read(Sight $sight, ?int $viewerId, bool $levelsBelow = false): Board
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
            $this->placed($sight, Layer::cases(), $scenery['covered']),
            [...$this->entities($sight, $viewerId), ...self::figures($scenery['figures'])],
            $below,
            $this->blocked($sight, $cells, (int) $viewerId),
        );
    }

    /** Level z seen from above: drawn smaller about the viewer, so a wider box fills the view (LowerLevelView). */
    private static function shrunkSight(Sight $sight, int $z): Sight
    {
        $scale = LowerLevelView::SCALE ** ($sight->z - $z);
        $grow = (int) ceil(max($sight->maxX - $sight->minX + 1, $sight->maxY - $sight->minY + 1) / 2 * (1 / $scale - 1));

        return new Sight($sight->plan, $sight->x, $sight->y, $z, $sight->minX - $grow, $sight->maxX + $grow, $sight->minY - $grow, $sight->maxY + $grow);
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
     * The layers asked for, in their order. Foreground pieces skip the cells
     * a scenery figure covers whole, and the followers that stand by a
     * character (a merchant's stall, an illusion's double) count among them.
     *
     * @param list<Layer> $layers
     * @param array<int, true> $covered coords ids drawn by a figure
     * @return list<Placed>
     */
    private function placed(Sight $sight, array $layers, array $covered = []): array
    {
        $placed = [];
        foreach ($layers as $layer) {
            // Materials and foregrounds fill their cell as they are: they have no angle
            $rotation = in_array($layer, [Layer::Material, Layer::Foreground], true) ? '0' : 't.rotation';
            $sql = "SELECT t.name, t.coords_id, c.x, c.y, $rotation AS rotation FROM {$layer->table()} t JOIN coords c ON c.id = t.coords_id WHERE " . self::IN_SIGHT;
            $params = self::params($sight);
            if ($layer === Layer::Foreground) {
                $sql .= " UNION ALL SELECT t.name, t.coords_id, c.x, c.y, 0 FROM players_followers t JOIN coords c ON c.id = t.coords_id WHERE " . self::IN_SIGHT;
                $params = [...$params, ...$params];
            }
            foreach ($this->db->fetchAllAssociative($sql, $params) as $row) {
                if (isset($covered[(int) $row['coords_id']])) {
                    continue;
                }
                $placed[] = new Placed(
                    $layer,
                    (int) $row['x'],
                    (int) $row['y'],
                    (string) $row['name'],
                    AnimatedLayersView::still(View::layerImage($layer->imageDir(), (string) $row['name'])),
                    (int) $row['rotation'],
                );
            }
        }

        return $placed;
    }

    /**
     * Everything with a row in players, as the current board shows it:
     *  - scenery is drawn as figures or as its foreground pieces, never as an entity;
     *  - an item lying on the ground stays out (the cell's purse mark shows it);
     *  - an invisible character shows to themselves only, and on a plan that
     *    hides characters, real players other than the viewer stay out;
     *  - a structure without a picture gets its type's, else its initials;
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

            $image = (string) $row['avatar'];
            if ($isStructure && ($image === '' || !file_exists($image))) {
                $image = $type === 'item'
                    ? View::boardExemplarSprite($race, (string) $row['name'])
                    : View::structureSprite($race, (string) $row['name']);
            }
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
            );
        }

        return $entities;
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
