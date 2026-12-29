<?php

namespace App\Board;

use App\Entity\BuildingDetails;
use App\Enum\EntityCategory;
use App\ReadModel\MonsterSigns;
use App\Service\BuildingService;
use App\Service\Map\EntitySpriteService;
use App\Service\Map\EntityTypeFootprintService;
use App\Service\Map\Footprint;
use App\Service\Map\TileOccupancyService;
use App\Service\RaceService;
use Doctrine\DBAL\Connection;

/** Who and what stands on a level: characters, buildings, plants, roads, scenery drawn whole. One per board. */
final class EntityReader
{
    /** What shows one cell past the sight (Classes\View::RING_ENTITY_TYPES): never who, nor what can be picked */
    private const RING = "'building', 'resource', 'route'";

    /** @var array<string, Footprint>|null the types' shapes, read once */
    private ?array $footprints = null;

    public function __construct(private readonly Connection $db)
    {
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
     * The cells come first (STRAIGHT_JOIN): the few in sight, never the whole players table.
     *
     * @param bool $ring the viewer's level: its structures and roads one cell past the sight too, for a step to slide in
     * @return list<Entity>
     */
    public function inSight(Sight $sight, ?int $viewerId, bool $ring = false): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT STRAIGHT_JOIN p.id, p.player_type, p.name, p.race, p.avatar, c.x, c.y, b.build_state
               FROM coords c
               JOIN players p ON p.coords_id = c.id
               LEFT JOIN buildings b ON b.player_id = p.id
              WHERE " . Sight::SQL . " AND (p.player_type IN (" . self::RING . ") OR c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?) AND p.slot <> 'dropped' AND p.player_type <> 'scenery'
                AND (p.id = ? OR NOT EXISTS (SELECT 1 FROM players_options o WHERE o.player_id = p.id AND o.name = 'invisibleMode'))",
            [...($ring ? $sight->wider() : $sight)->params(), $sight->minX, $sight->maxX, $sight->minY, $sight->maxY, (int) $viewerId]
        );
        (new RaceService())->preload(array_column($rows, 'race'));
        $charactersVisible = TileOccupancyService::charactersVisibleOn(plans()->read($sight->plan) ?: null);
        $footprints = $this->footprints ??= (new EntityTypeFootprintService())->catalogue();
        $sprites = new EntitySpriteService();
        // On the player's own level, not in the map editor
        $marks = $ring && $viewerId !== null ? MonsterSigns::statesOn($sight->plan) : [];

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
                AnimatedImage::still($image),
                $spans ? $footprint->width() : 1,
                $spans ? $footprint->height() : 1,
                in_array($type, ['plant', 'route', 'scenery'], true) || !$sight->has((int) $row['x'], (int) $row['y']) ? null : RaceService::getRaceColor($race),
                EntityCategory::fromPlayerType($type)->isStructure(),
                MonsterSigns::mark($marks[$id] ?? null),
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
            'plant' => BoardImages::layerImage('plants', $race),
            'route' => BoardImages::layerImage('routes', $race),
            default => $avatar,
        };
        // As Classes\View: plants and roads keep their layer's picture, missing or not
        $layered = in_array($type, ['plant', 'route'], true);
        if (!$layered && EntityCategory::fromPlayerType($type)->isStructure() && ($image === '' || !file_exists($image))) {
            $image = $type === 'item' ? BoardImages::boardExemplarSprite($race, $name) : BoardImages::structureSprite($race, $name);
        }

        return $image;
    }

    /**
     * Scenery drawn whole across its box (SceneryFiguresInSight).
     *
     * @param list<array{id:int, name:string, family:string, image:string, x:int, y:int, w:int, h:int}> $figures
     * @return list<Entity>
     */
    public static function figures(array $figures): array
    {
        return array_map(static fn (array $figure): Entity => new Entity(
            $figure['id'],
            'scenery',
            $figure['x'],
            $figure['y'],
            $figure['name'],
            $figure['family'],
            AnimatedImage::still($figure['image']),
            $figure['w'],
            $figure['h'],
        ), $figures);
    }
}
