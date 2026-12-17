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
    public const COLUMNS = ['material', 'can_build', 'build_refusal'];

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
        if (!Modules::on(Module::Biomes)) {
            return [];
        }
        $materials = [];
        foreach ($this->typesOver($plan, $z, $area) as $cell => $typeIds) {
            foreach ($typeIds as $typeId) {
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
        if (!Modules::on(Module::BiomesBuilding)) {
            return null;
        }
        foreach ($this->typesAt($coords) as $typeId) {
            $type = $this->types()[$typeId];
            if ($type['can_build'] !== null) {
                return (bool) $type['can_build'] ? null : ((string) $type['build_refusal'] ?: 'On ne peut pas construire ici.');
            }
        }

        return null;
    }

    /** @return list<int> */
    private function typesAt(object $coords): array
    {
        [$x, $y] = [(int) $coords->x, (int) $coords->y];

        return $this->typesOver((string) $coords->plan, (int) $coords->z, ['xMin' => $x, 'xMax' => $x, 'yMin' => $y, 'yMax' => $y])[$x . ',' . $y] ?? [];
    }

    /**
     * The types of each cell on that level, the top one first; the type a
     * biome's type names on the level comes just above it.
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area
     * @return array<string, list<int>> keyed "x,y"
     */
    private function typesOver(string $plan, int $z, array $area): array
    {
        $types = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT bc.x, bc.y, b.biome_type_id, l.level_type_id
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
                $types[$cell][] = (int) $row['level_type_id'];
            }
            $types[$cell][] = (int) $row['biome_type_id'];
        }

        return $types;
    }

    /** @return array<int, array<string, mixed>> */
    private function types(): array
    {
        return $this->types ??= $this->db->fetchAllAssociativeIndexed('SELECT id, ' . implode(', ', self::COLUMNS) . ' FROM biome_types');
    }
}
