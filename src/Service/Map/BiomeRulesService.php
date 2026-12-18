<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Doctrine\DBAL\Connection;

/**
 * What the biome types set on a cell: the material that fills their
 * underground by default, whether one builds there. Each setting comes from
 * the topmost biome of the cell that defines it; null when none does.
 */
final class BiomeRulesService
{
    /** The settings, columns of biome_types; NULL is not set */
    public const COLUMNS = ['material', 'can_build', 'build_refusal', 'dig_share_max'];

    private Connection $db;

    /** @var array<int, array<string, mixed>>|null type id => its settings, read once per instance */
    private ?array $types = null;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The default material of each cell of the area, where a biome sets one.
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area cells included
     * @return array<string, string> "x,y" => material code
     */
    public function materialsIn(string $plan, int $z, array $area): array
    {
        if (!Modules::on(Module::Biomes, null, $plan)) {
            return [];
        }
        $materials = [];
        foreach ($this->typesOver($plan, $z, $area) as $cell => $typeIds) {
            foreach ($typeIds as [$typeId]) {
                $material = $this->types()[$typeId]['material'];
                if ($material !== null) {
                    $materials[$cell] = (string) $material;
                    break;
                }
            }
        }

        return $materials;
    }

    /** @param object $coords x, y, z, plan */
    public function buildRefusal(object $coords): ?string
    {
        if (!Modules::on(Module::BiomesBuilding, null, (string) $coords->plan)) {
            return null;
        }
        foreach ($this->typesAt($coords) as [$typeId]) {
            $type = $this->types()[$typeId];
            if ($type['can_build'] !== null) {
                return (bool) $type['can_build'] ? null : ((string) $type['build_refusal'] ?: 'On ne peut pas construire ici.');
            }
        }

        return null;
    }

    /**
     * The most dug share of the biome on this level, from the topmost type
     * of the cell that sets one, with the drawn biome it applies to.
     *
     * @param object $coords x, y, z, plan
     * @return array{biome: int, percent: int}|null
     */
    public function digShareAt(object $coords): ?array
    {
        if (!Modules::on(Module::Biomes, null, (string) $coords->plan)) {
            return null;
        }
        foreach ($this->typesAt($coords) as [$typeId, $biomeId]) {
            $percent = $this->types()[$typeId]['dig_share_max'];
            if ($percent !== null) {
                return ['biome' => $biomeId, 'percent' => (int) $percent];
            }
        }

        return null;
    }

    /** @return list<array{int, int}> type id and drawn biome id, the top one first */
    private function typesAt(object $coords): array
    {
        [$x, $y] = [(int) $coords->x, (int) $coords->y];

        return $this->typesOver((string) $coords->plan, (int) $coords->z, ['xMin' => $x, 'xMax' => $x, 'yMin' => $y, 'yMax' => $y])[$x . ',' . $y] ?? [];
    }

    /**
     * The types of each cell on that level, the top one first, each with
     * its drawn biome; the type a biome's type names on the level comes just
     * above it.
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area
     * @return array<string, list<array{int, int}>> keyed "x,y"
     */
    private function typesOver(string $plan, int $z, array $area): array
    {
        $types = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT bc.x, bc.y, b.id, b.biome_type_id, l.level_type_id
             FROM biome_cells bc
             JOIN plans p ON p.id = bc.plan_id
             JOIN biomes b ON b.id = bc.biome_id AND ' . BiomeCellService::onLevelSql('b', (string) $z) . '
             LEFT JOIN biome_levels l ON l.biome_type_id = b.biome_type_id AND ' . BiomeCellService::onLevelSql('l', (string) $z) . '
             WHERE p.slug = ? AND bc.x BETWEEN ? AND ? AND bc.y BETWEEN ? AND ?
             ORDER BY b.stack_order DESC, b.id DESC',
            [$plan, $area['xMin'], $area['xMax'], $area['yMin'], $area['yMax']]
        ) as $row) {
            $cell = $row['x'] . ',' . $row['y'];
            if ($row['level_type_id'] !== null) {
                $types[$cell][] = [(int) $row['level_type_id'], (int) $row['id']];
            }
            $types[$cell][] = [(int) $row['biome_type_id'], (int) $row['id']];
        }

        return $types;
    }

    /** @return array<int, array<string, mixed>> */
    private function types(): array
    {
        return $this->types ??= $this->db->fetchAllAssociativeIndexed('SELECT id, ' . implode(', ', self::COLUMNS) . ' FROM biome_types');
    }
}
