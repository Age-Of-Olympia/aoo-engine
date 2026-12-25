<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/** What a cell of the map carries, thing by thing, for the editor's panel. */
final class CellContentsService
{
    /**
     * One row per thing: `id` and `type` are what the panel's delete button
     * gives back (TileEraserService). Each branch converts its texts: the tables
     * mix collations, which a UNION refuses.
     */
    private const SQL = "
        select id, coords_id as coords_id, 'map_tiles' as type, CONVERT(name USING utf8mb4) as name, CONVERT(IF(rotation = 0, NULL, CONCAT('rotation ', rotation, '°')) USING utf8mb4) as params from map_tiles where coords_id = ?
        union
        select p.id, p.coords_id as coords_id, 'ressource' as type, CONVERT(CONCAT(p.race, ' #', p.id) USING utf8mb4) as name,
               CONVERT(r.exhausted_at USING utf8mb4) as params
        from players p left join resources r on r.player_id = p.id
        where p.player_type = 'resource' and p.coords_id = ?
        union
        select id, coords_id as coords_id, 'map_triggers' as type, CONVERT(name USING utf8mb4) as name, CONVERT(params USING utf8mb4) as params from map_triggers where coords_id = ?
        union
        select id, coords_id as coords_id, 'map_dialogs' as type, CONVERT(name USING utf8mb4) as name, CONVERT(params USING utf8mb4) as params  from map_dialogs where coords_id = ?
        union
        select id, coords_id as coords_id, 'map_elements' as type, CONVERT(name USING utf8mb4) as name, CONVERT(IF(rotation = 0, NULL, CONCAT('rotation ', rotation, '°')) USING utf8mb4) as params from map_elements where coords_id = ?
        union
        select id, coords_id as coords_id, 'map_marks' as type, CONVERT(name USING utf8mb4) as name, NULL as params from map_marks where coords_id = ?
        union
        select id, coords_id as coords_id, 'map_materials' as type, CONVERT(name USING utf8mb4) as name, NULL as params from map_materials where coords_id = ?
        union
        select p.id, ec.coords_id as coords_id, 'route' as type,
               CONVERT(CONCAT(p.race, ' #', p.id) USING utf8mb4) as name, NULL as params
          from players p join entity_cells ec on ec.player_id = p.id
         where p.player_type = 'route' and ec.coords_id = ?
        union
        select id, coords_id as coords_id, 'map_foregrounds' as type, CONVERT(name USING utf8mb4) as name, NULL as params from map_foregrounds where coords_id = ?
        union
        select p.id, p.coords_id as coords_id, 'plante' as type, CONVERT(CONCAT(p.race, ' #', p.id) USING utf8mb4) as name,
               CONVERT(CONCAT('rend ', COALESCE(NULLIF(TRIM(r.harvest_item), ''), p.race)) USING utf8mb4) as params
        from players p left join races r
          on CONVERT(r.name USING utf8mb4) = CONVERT(p.race USING utf8mb4) and r.type_kind = 'plant'
        where p.player_type = 'plant' and p.coords_id = ?
        union
        select p.id, p.coords_id as coords_id, 'buildings' as type, CONVERT(CONCAT(p.race, ' #', p.id) USING utf8mb4) as name,
                CONVERT(CONCAT(CASE b.build_state WHEN 'built' THEN 'construit' WHEN 'ruin' THEN 'en ruine' WHEN 'construction' THEN 'en chantier' ELSE b.build_state END,
                       IF(p.owner_id IS NULL, '', CONCAT(', propriétaire #', p.owner_id)),
                       IF(CONVERT(p.faction USING utf8mb4) = '', '',
                          CONCAT(', faction ', CONVERT(p.faction USING utf8mb4)))) USING utf8mb4) as params
        from buildings b join players p on p.id = b.player_id where p.coords_id = ?
        union
        select p.id, ec.coords_id as coords_id, 'objet_pose' as type, CONVERT(CONCAT(p.race, ' #', p.id) USING utf8mb4) as name,
               CONVERT(CONCAT(IF(w.n < 0, CONCAT('abîmé (', w.n, ' pv)'), 'intact'),
                      IF(p.owner_id IS NULL, '', CONCAT(', propriétaire #', p.owner_id)),
                      IF(CONVERT(p.faction USING utf8mb4) = '', '',
                         CONCAT(', faction ', CONVERT(p.faction USING utf8mb4)))) USING utf8mb4) as params
        from players p join entity_cells ec on ec.player_id = p.id
        left join players_bonus w on w.player_id = p.id and w.name = 'pv'
        where p.player_type = 'item' and ec.coords_id = ?
        union
        select id, id as coords_id, 'ombre' as type, CONVERT(CONCAT('niveau ', shade) USING utf8mb4) as name,
               '« Éclaircir » retire un cran d\'ombre' as params
        from coords where id = ? and shade > 0";

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return list<array<string, mixed>> id, coords_id, type, name, params; the scenery object the cell belongs to comes last */
    public function of(int $coordsId): array
    {
        $things = $this->db->fetchAllAssociative(self::SQL, array_fill(0, substr_count(self::SQL, '?'), $coordsId));
        $plan = (string) $this->db->fetchOne('SELECT plan FROM coords WHERE id = ?', [$coordsId]);
        $things = $this->withYields($things, $plan);
        foreach ($things as $thing) {
            $object = $thing['type'] === 'map_foregrounds' ? $this->object($coordsId, (string) $thing['name']) : null;
            if ($object !== null) {
                // A cell belongs to one object only
                return [...$things, $object];
            }
        }

        return $things;
    }

    /**
     * A resource is searchable when not exhausted and its type yields
     * something on this plan (HarvestCatalogService, the list « fouiller » reads).
     *
     * @param list<array<string, mixed>> $things
     * @return list<array<string, mixed>>
     */
    private function withYields(array $things, string $plan): array
    {
        $yields = (new HarvestCatalogService())->yieldsFor($plan);

        return array_map(static function (array $thing) use ($yields): array {
            if ($thing['type'] !== 'ressource') {
                return $thing;
            }
            $item = $yields[strtok((string) $thing['name'], ' ')]['item'] ?? null;

            return ['params' => match (true) {
                $thing['params'] !== null => 'épuisée depuis ' . $thing['params'],
                $item !== null => 'fouillable (donne ' . $item . ')',
                default => 'non fouillable : ne donne rien sur ce plan',
            }] + $thing;
        }, $things);
    }

    /**
     * The whole figure a piece belongs to: its cells and those where a
     * piece is missing, outlined on the board.
     *
     * @return ?array<string, mixed>
     */
    private function object(int $coordsId, string $piece): ?array
    {
        $object = (new SceneryObjectService())->inspect($coordsId, $piece);
        if ($object === null) {
            return null;
        }
        $footprint = $object['footprint'];
        $missing = count($object['missing']);

        return [
            'coords_id' => $coordsId,
            'type' => 'objet',
            'name' => $object['family'] . ' — ' . $footprint->width() . '×' . $footprint->height() . ', '
                . count($object['coords_ids']) . '/' . $footprint->cells() . ' cases posées',
            'params' => $missing === 0 ? 'figure complète' : 'incomplet, morceaux manquants : ' . $missing,
            // What « Compléter » sends back to find the object again
            'piece' => $piece,
            'cells' => $this->cells($object['coords_ids']),
            'missing' => array_values(array_map(static fn (array $cell): array => [(int) $cell[0], (int) $cell[1]], $object['missing'])),
        ];
    }

    /**
     * @param list<int> $coordsIds
     * @return list<array{int, int}>
     */
    private function cells(array $coordsIds): array
    {
        if ($coordsIds === []) {
            return [];
        }
        $rows = $this->db->fetchAllNumeric('SELECT x, y FROM coords WHERE id IN (' . implode(',', array_map('intval', $coordsIds)) . ')');

        return array_map(static fn (array $row): array => [(int) $row[0], (int) $row[1]], $rows);
    }
}
