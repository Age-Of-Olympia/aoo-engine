<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\TerrainTransitionService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use RuntimeException;

/**
 * A plan's biomes in a plan bundle: each biome carries its type and what
 * grows in it, by natural keys (type name, race name), so the bundle moves
 * between servers. Types belong to no plan: an import creates a missing
 * type and leaves an existing one as the target server set it.
 */
final class BiomeBundleService
{
    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return list<array<string, mixed>> */
    public function export(string $plan): array
    {
        $biomes = $this->db->fetchAllAssociative(
            'SELECT b.* FROM biomes b JOIN plans p ON p.id = b.plan_id WHERE p.slug = ? ORDER BY b.stack_order, b.id',
            [$plan]
        );
        if ($biomes === []) {
            return [];
        }
        $types = $this->exportTypes(array_map('intval', array_unique(array_column($biomes, 'biome_type_id'))));

        $populations = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT bp.biome_id, r.name AS race, bp.chance, bp.density, bp.z_min, bp.z_max
             FROM biome_populations bp JOIN races r ON r.id = bp.race_id
             WHERE bp.biome_id IN (?) ORDER BY r.name',
            [array_column($biomes, 'id')],
            [ArrayParameterType::INTEGER]
        ) as $row) {
            $populations[(int) $row['biome_id']][] = [
                'race' => (string) $row['race'],
                'chance' => (int) $row['chance'],
                'density' => (float) $row['density'],
                'z_min' => (int) $row['z_min'],
                'z_max' => (int) $row['z_max'],
            ];
        }

        return array_map(static fn (array $biome): array => [
            'name' => (string) $biome['name'],
            'type' => $types[(int) $biome['biome_type_id']],
            'zone' => json_decode((string) $biome['zone'], true),
            'stack_order' => (int) $biome['stack_order'],
            'z_min' => BiomeAdminService::level($biome['z_min']),
            'z_max' => BiomeAdminService::level($biome['z_max']),
            'seed' => (int) $biome['seed'],
            'nothing_grows' => (bool) $biome['nothing_grows'],
            'is_default' => (bool) $biome['is_default'],
            'is_transition' => (bool) $biome['is_transition'],
            'populations' => $populations[(int) $biome['id']] ?? [],
            'crossing' => self::crossingOf($biome),
        ], $biomes);
    }

    /** @return list<array<string, mixed>> every type, its levels giving theirs by name */
    public function allTypes(): array
    {
        $types = array_values($this->exportTypes(array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM biome_types'))));
        usort($types, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return array_map(static fn (array $type): array => ['levels' => array_map(
            static fn (array $level): array => ['type' => $level['type']['name']] + $level,
            $type['levels']
        )] + $type, $types);
    }

    /**
     * The types with their grounds, what grows in them and the types of their levels. Those come
     * without levels of their own: only the levels of a drawn biome's type count.
     *
     * @param array<int> $typeIds
     * @return array<int, array<string, mixed>> type id => type
     */
    private function exportTypes(array $typeIds, bool $withLevels = true): array
    {
        $grounds = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT biome_type_id, terrain, weight FROM biome_type_grounds WHERE biome_type_id IN (?) ORDER BY terrain',
            [$typeIds],
            [ArrayParameterType::INTEGER]
        ) as $row) {
            $grounds[(int) $row['biome_type_id']][(string) $row['terrain']] = (int) $row['weight'];
        }

        $populations = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT tp.biome_type_id, r.name AS race, tp.chance, tp.density FROM biome_type_populations tp
             JOIN races r ON r.id = tp.race_id WHERE tp.biome_type_id IN (?) ORDER BY r.name',
            [$typeIds],
            [ArrayParameterType::INTEGER]
        ) as $row) {
            $populations[(int) $row['biome_type_id']][] = [
                'race' => (string) $row['race'],
                'chance' => (int) $row['chance'],
                'density' => (float) $row['density'],
            ];
        }

        $levels = [];
        $levelRows = !$withLevels ? [] : $this->db->fetchAllAssociative(
            'SELECT biome_type_id, z_min, z_max, level_type_id FROM biome_levels WHERE biome_type_id IN (?) ORDER BY z_min, id',
            [$typeIds],
            [ArrayParameterType::INTEGER]
        );
        if ($levelRows !== []) {
            $levelTypes = $this->exportTypes(array_map('intval', array_unique(array_column($levelRows, 'level_type_id'))), false);
            foreach ($levelRows as $row) {
                $levels[(int) $row['biome_type_id']][] = [
                    'z_min' => BiomeAdminService::level($row['z_min']),
                    'z_max' => BiomeAdminService::level($row['z_max']),
                    'type' => $levelTypes[(int) $row['level_type_id']],
                ];
            }
        }

        $types = [];
        foreach ($this->db->fetchAllAssociative('SELECT * FROM biome_types WHERE id IN (?)', [$typeIds], [ArrayParameterType::INTEGER]) as $type) {
            $id = (int) $type['id'];
            $types[$id] = [
                'name' => (string) $type['name'],
                'label' => (string) $type['label'],
                'color' => (string) $type['color'],
                'patch_scale' => (int) $type['patch_scale'],
                'edge_width' => (int) $type['edge_width'],
                'grounds' => $grounds[$id] ?? [],
                'populations' => $populations[$id] ?? [],
                'levels' => $levels[$id] ?? [],
                'crossing' => self::crossingOf($type),
                'rules' => array_intersect_key($type, array_flip(BiomeRulesService::COLUMNS)),
                // What one may do in the biome: null, every action
                'allowed_actions' => $type['allowed_actions'] === null ? null : BiomeRulesService::allowedList((string) $type['allowed_actions']),
            ];
        }

        return $types;
    }

    /**
     * The materials the exported biomes' types fill their underground with, levels included.
     *
     * @param list<array<string, mixed>> $biomes as export() gives them
     * @return list<string>
     */
    public static function materialsOf(array $biomes): array
    {
        $codes = [];
        foreach ($biomes as $biome) {
            foreach ([$biome['type'], ...array_column($biome['type']['levels'], 'type')] as $type) {
                $codes[] = (string) $type['rules']['material'];
            }
        }

        return array_values(array_unique(array_filter($codes, static fn (string $code): bool => $code !== '')));
    }

    /** @param array<mixed> $owner a type or a biome of the bundle: those settings, if any, hold plain values */
    private static function isScalar(array $owner, string $settings): bool
    {
        $values = $owner[$settings] ?? [];

        return is_array($values) && array_filter($values, static fn (mixed $value): bool => $value !== null && !is_scalar($value)) === [];
    }

    /**
     * What entering and leaving does, read from a type's or a biome's row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function crossingOf(array $row): array
    {
        return array_intersect_key($row, array_flip(BiomeAdminService::CROSSING_COLUMNS));
    }

    /**
     * The bundle's entry and exit settings, its known columns only; an older bundle has none.
     *
     * @param array<string, mixed> $owner a type or a biome of the bundle
     * @return array<string, mixed>
     */
    private static function crossingFrom(array $owner): array
    {
        return array_intersect_key((array) ($owner['crossing'] ?? []), array_flip(BiomeAdminService::CROSSING_COLUMNS));
    }

    /**
     * The bundle's "biomes" key, checked before anything is written.
     *
     * @return list<array<string, mixed>>
     */
    public static function validate(mixed $biomes): array
    {
        if (!is_array($biomes) || !array_is_list($biomes)) {
            throw new RuntimeException('« biomes » doit être une liste.');
        }
        foreach ($biomes as $biome) {
            $type = $biome['type'] ?? null;
            if (!is_string($biome['name'] ?? null) || !is_array($biome['zone'] ?? null)
                || !is_array($biome['populations'] ?? []) || !self::isScalar($biome, 'crossing')
            ) {
                throw new RuntimeException('Biome incomplet dans le bundle : nom, type et zone sont attendus.');
            }
            self::validateType($type);
            foreach ((array) ($type['levels'] ?? []) as $level) {
                self::validateType($level['type'] ?? null);
            }
        }

        return $biomes;
    }

    /**
     * The type's allowed actions as the bundle carries them, as the column
     * stores them; absent from a bundle exported before they travelled: none.
     *
     * @param array<string, mixed> $type
     * @return array{allowed_actions?: string}
     */
    private static function allowedActionsFrom(array $type): array
    {
        if (!is_array($type['allowed_actions'] ?? null)) {
            return [];
        }
        $list = BiomeRulesService::allowedList((string) json_encode($type['allowed_actions']));

        return ['allowed_actions' => (string) json_encode($list)];
    }

    /** @throws RuntimeException */
    public static function validateType(mixed $type): void
    {
        if (!is_array($type) || !is_string($type['name'] ?? null) || !self::isScalar($type, 'crossing') || !self::isScalar($type, 'rules')) {
            throw new RuntimeException('Biome incomplet dans le bundle : nom, type et zone sont attendus.');
        }
        if (!preg_match('/^' . BiomeAdminService::TYPE_NAME_PATTERN . '$/', $type['name'])) {
            throw new RuntimeException('Nom de type de biome invalide : ' . $type['name']);
        }
    }

    /**
     * Replace the plan's biomes with the bundle's; the monsters alive there
     * stay in the biome of the same name. Cells are not computed
     * here: the import recomputes them afterwards.
     *
     * @param list<array<string, mixed>> $biomes
     * @return list<string> what could not be imported, for the report
     */
    public function replace(string $plan, array $biomes): array
    {
        $planId = $this->db->fetchOne('SELECT id FROM plans WHERE slug = ?', [$plan]);
        if ($planId === false) {
            return ['Biomes non importés : le plan ' . $plan . ' n\'existe pas.'];
        }
        $races = array_map('intval', $this->db->fetchAllKeyValue('SELECT name, id FROM races'));

        $skipped = [];
        $this->db->transactional(function (Connection $db) use ($planId, $biomes, $races, &$skipped): void {
            $monsters = $db->fetchAllKeyValue('SELECT m.player_id, b.name FROM monsters m JOIN biomes b ON b.id = m.biome_id WHERE b.plan_id = ?', [$planId]);
            $db->delete('biomes', ['plan_id' => $planId]);
            foreach ($biomes as $biome) {
                $db->insert('biomes', [
                    'plan_id' => $planId,
                    'biome_type_id' => $this->typeId($db, $biome['type']),
                    'name' => (string) $biome['name'],
                    'zone' => json_encode($biome['zone']),
                    'stack_order' => (int) ($biome['stack_order'] ?? 0),
                    'z_min' => BiomeAdminService::level($biome['z_min'] ?? null),
                    'z_max' => BiomeAdminService::level($biome['z_max'] ?? null),
                    // A bundle without a seed: the biome draws its own, as a new one does
                    'seed' => (int) ($biome['seed'] ?? 0) ?: random_int(1, PHP_INT_MAX >> 32),
                    'nothing_grows' => (int) !empty($biome['nothing_grows']),
                    'is_default' => (int) !empty($biome['is_default']),
                    'is_transition' => (int) !empty($biome['is_transition']),
                ] + self::crossingFrom($biome));
                $biomeId = (int) $db->lastInsertId();
                // Without its biome a monster would no longer count in it, and another would be born
                $db->executeStatement('UPDATE monsters SET biome_id = ? WHERE player_id IN (?)', [$biomeId, array_keys($monsters, (string) $biome['name'], true)], [1 => ArrayParameterType::INTEGER]);
                foreach ($biome['populations'] ?? [] as $population) {
                    $raceId = $races[(string) ($population['race'] ?? '')] ?? null;
                    if ($raceId === null) {
                        $skipped[] = $biome['name'] . ' : type inconnu ici, ' . ($population['race'] ?? '?') . ', non repris.';
                        continue;
                    }
                    $db->insert('biome_populations', [
                        'biome_id' => $biomeId,
                        'race_id' => $raceId,
                        'chance' => max(1, (int) ($population['chance'] ?? 1)),
                        'density' => (float) ($population['density'] ?? 0),
                        'z_min' => (int) ($population['z_min'] ?? 0),
                        'z_max' => (int) ($population['z_max'] ?? 0),
                    ]);
                }
            }
        });

        return $skipped;
    }

    /**
     * The target's type of that name; created with the bundle's label, colour, grounds and levels when missing.
     *
     * @param array<string, mixed> $type
     */
    private function typeId(Connection $db, array $type): int
    {
        $id = $db->fetchOne('SELECT id FROM biome_types WHERE name = ?', [$type['name']]);
        if ($id !== false) {
            return (int) $id;
        }
        $db->insert('biome_types', [
            'name' => $type['name'],
            'label' => (string) ($type['label'] ?? $type['name']),
            'color' => (string) ($type['color'] ?? '#888888'),
            'patch_scale' => (int) ($type['patch_scale'] ?? BiomeAdminService::DEFAULT_PATCH_SCALE),
            'edge_width' => (int) ($type['edge_width'] ?? BiomeAdminService::DEFAULT_EDGE_WIDTH),
        ] + self::crossingFrom($type) + array_intersect_key((array) ($type['rules'] ?? []), array_flip(BiomeRulesService::COLUMNS))
          + self::allowedActionsFrom($type));
        $id = (int) $db->lastInsertId();
        // A terrain this server does not know would match no tile, and nothing would grow
        $known = $db->fetchFirstColumn('SELECT name FROM terrain_colors WHERE layer = ?', [TerrainTransitionService::GROUND_LAYER]);
        foreach (array_intersect_key((array) ($type['grounds'] ?? []), array_flip($known)) as $terrain => $weight) {
            $db->insert('biome_type_grounds', ['biome_type_id' => $id, 'terrain' => (string) $terrain, 'weight' => max(1, (int) $weight)]);
        }
        foreach ((array) ($type['populations'] ?? []) as $population) {
            // A plant this server does not know is left out
            $db->executeStatement(
                'INSERT INTO biome_type_populations (biome_type_id, race_id, chance, density) SELECT ?, id, ?, ? FROM races WHERE name = ?',
                [$id, max(1, (int) ($population['chance'] ?? 1)), (float) ($population['density'] ?? 0), (string) ($population['race'] ?? '')]
            );
        }
        foreach ((array) ($type['levels'] ?? []) as $level) {
            $db->insert('biome_levels', [
                'biome_type_id' => $id,
                'z_min' => BiomeAdminService::level($level['z_min'] ?? null),
                'z_max' => BiomeAdminService::level($level['z_max'] ?? null),
                'level_type_id' => $this->typeId($db, $level['type']),
            ]);
        }

        return $id;
    }
}
