<?php

namespace App\Board;

use App\View\AnimatedLayersView;
use App\View\LowerLevelView;
use Classes\View;
use Doctrine\DBAL\Connection;

/**
 * Reads what a viewer sees: one query per layer and one for the
 * entities, each bounded by the sight box (index plan, z, x, y on coords).
 * Images come still: animations are not drawn by the new board yet.
 */
final readonly class BoardReader
{
    private const IN_SIGHT = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';

    public function __construct(private Connection $db)
    {
    }

    public function read(Sight $sight, ?int $viewerId): Board
    {
        return new Board($sight, self::background($sight), $this->placed($sight), $this->entities($sight, $viewerId));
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

    /** @return list<Placed> */
    private function placed(Sight $sight): array
    {
        $placed = [];
        foreach (Layer::cases() as $layer) {
            // Materials fill their cell whole: they have no angle
            $rotation = $layer === Layer::Material ? '0' : 't.rotation';
            $rows = $this->db->fetchAllAssociative(
                "SELECT t.name, c.x, c.y, $rotation AS rotation FROM {$layer->table()} t JOIN coords c ON c.id = t.coords_id WHERE " . self::IN_SIGHT,
                self::params($sight)
            );
            foreach ($rows as $row) {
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
     * Everything with a row in players, as the board shows it: an item
     * lying on the ground stays out (the cell's purse mark shows it), and
     * an invisible character shows to themselves only.
     *
     * @return list<Entity>
     */
    private function entities(Sight $sight, ?int $viewerId): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT p.id, p.player_type, p.name, p.race, p.avatar, c.x, c.y
               FROM players p JOIN coords c ON c.id = p.coords_id
              WHERE " . self::IN_SIGHT . " AND p.slot <> 'dropped'
                AND (p.id = ? OR p.id NOT IN (SELECT player_id FROM players_options WHERE name = 'invisibleMode'))",
            [...self::params($sight), (int) $viewerId]
        );

        return array_map(static fn (array $row): Entity => new Entity(
            (int) $row['id'],
            (string) $row['player_type'],
            (int) $row['x'],
            (int) $row['y'],
            (string) $row['name'],
            (string) $row['race'],
            AnimatedLayersView::still((string) $row['avatar']),
        ), $rows);
    }

    /** @return list<int|string> */
    private static function params(Sight $sight): array
    {
        return [$sight->plan, $sight->z, $sight->minX, $sight->maxX, $sight->minY, $sight->maxY];
    }
}
