<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Draws a plan's biomes from what its surface (z 0) shows.
 *
 * Each cell takes the type its element, else its ground stands for; without
 * a tile, that of the plan's background image. Where the rule says so,
 * enough trees around change it for the trees' own type. Borders are then
 * smoothed, small patches join a neighbour, borders next to a cliff move
 * onto it, a type may get another on its sides, and each patch left becomes
 * a zone, except those of the background's type: the default biome is there.
 *
 * Where a ground is painted in patches into the next biome, those patches
 * and the cells around them make transitions: zones over the others, one a
 * type, where the biome is that of the tile and nothing grows.
 *
 * @phpstan-import-type Rule from BiomeAutoRulesService
 * @phpstan-type Settings array{smallest: int, smoothing: int, trees: int}
 * @phpstan-type AutoZone array{type: string, name: string, zone: list<array{int, int}>, cells: int, transition: bool}
 * @phpstan-type Proposal array{
 *     types: array<string, array{label: string, color: string}>,
 *     default: ?array{type: string, name: string},
 *     zones: list<AutoZone>,
 *     unknown: array<string, array<string, int>>
 * }
 */
final class BiomeAutoService
{
    /** What the editor offers, and how far each may go: cells, passes, trees per 100 cells */
    public const SETTINGS = [
        'smallest' => ['default' => 30, 'min' => 1, 'max' => 5000],
        'smoothing' => ['default' => 1, 'min' => 0, 'max' => 5],
        'trees' => ['default' => 8, 'min' => 1, 'max' => 100],
    ];

    /** Trees are counted this many cells around */
    private const TREE_RADIUS = 3;

    /** On a small map a smaller zone counts: this share of its cells is enough, from this many cells */
    private const SMALL_MAP_SHARE = 0.003;
    private const SMALL_MAP_PATCH = 8;

    /** A patch this many cells away from its own biome is part of the transition to it */
    private const TRANSITION_REACH = 6;

    /** The relief drawn as buildings. Temporary: goes once the game has real relief */
    private const CLIFFS = 'falaise\\_%';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * @param array<string, int> $settings those of SETTINGS that differ from their default
     * @return Proposal nothing is saved
     */
    public function propose(string $plan, array $settings = []): array
    {
        $settings = self::checked($settings);
        $types = $this->db->fetchAllAssociativeIndexed('SELECT id, name, label, color, smallest_patch, rim_type_id, rim_cells FROM biome_types');
        $rules = (new BiomeAutoRulesService($this->db))->of($plan);
        $names = $this->surface($plan);
        if ($names['ground'] === [] && $names['element'] === [] && $names['box'] === null) {
            throw new InvalidArgumentException('Ce plan est vide à la surface (z 0).');
        }

        [$xMin, $xMax, $yMin, $yMax] = self::box($names);
        // One empty cell all around
        $width = $xMax - $xMin + 3;
        $at = static fn (int $x, int $y): int => ($y - $yMin + 1) * $width + $x - $xMin + 1;

        $background = $rules['background'][$names['background']] ?? null;
        $cells = array_fill(0, $width * ($yMax - $yMin + 3), 0);
        $wooded = [];
        for ($y = $yMin; $y <= $yMax; $y++) {
            for ($x = $xMin; $x <= $xMax; $x++) {
                $cells[$at($x, $y)] = $background['type'] ?? 0;
                if ($background['trees'] ?? false) {
                    $wooded[$at($x, $y)] = true;
                }
            }
        }
        $unknown = array_fill_keys(array_keys(BiomeAutoRulesService::KINDS), []);
        if ($background === null && $names['background'] !== '') {
            $unknown['background'][$names['background']] = 1;
        }
        // Elements after grounds: they lie over them
        foreach (['ground', 'element'] as $kind) {
            foreach ($names[$kind] as [$x, $y, $name]) {
                $rule = $rules[$kind][$name] ?? null;
                if ($rule === null) {
                    $unknown[$kind][$name] = ($unknown[$kind][$name] ?? 0) + 1;
                }
                if ($kind === 'element' && ($rule['type'] ?? null) === null) {
                    continue;
                }
                $cells[$at($x, $y)] = $rule['type'] ?? 0;
                unset($wooded[$at($x, $y)]);
                if ($rule['trees'] ?? false) {
                    $wooded[$at($x, $y)] = true;
                }
            }
        }
        $trees = [];
        foreach ($names['resource'] as [$x, $y, $name]) {
            $type = $rules['tree'][$name]['type'] ?? null;
            if ($type !== null) {
                $trees[$at($x, $y)] = $type;
            }
        }

        $typed = self::underTrees($cells, $wooded, $trees, $settings['trees'], $width);
        $patches = new CellPatches($typed, $width);
        $fixed = array_fill_keys(array_filter(array_column($rules['element'], 'type')), true);
        for ($pass = 0; $pass < $settings['smoothing']; $pass++) {
            $patches->smooth($fixed);
        }
        $share = (int) (self::SMALL_MAP_SHARE * count(array_filter($cells)));
        $smallest = array_map(static fn (array $type): int => max(
            min(self::SMALL_MAP_PATCH, $settings['smallest']),
            min($share, (int) ($type['smallest_patch'] ?? $settings['smallest']))
        ), $types);
        $patches->absorb($smallest);
        $cliffs = [];
        foreach ($names['cliff'] as [$x, $y]) {
            $cliffs[$at($x, $y)] = true;
        }
        $patches->snapTo($cliffs, $fixed);
        foreach ($types as $id => $type) {
            if ($type['rim_type_id'] !== null) {
                foreach ($patches->rim((int) $id, (int) $type['rim_type_id'], (int) $type['rim_cells'], $fixed) as $cell => $_) {
                    // Painted as the inside, it is no patch of it in its own rim
                    $typed[$cell] = $typed[$cell] === (int) $id ? (int) $type['rim_type_id'] : $typed[$cell];
                }
            }
        }
        $patches->absorb($smallest);

        $default = $background['type'] ?? null;
        $place = self::placeNames($xMin, $xMax, $yMin, $yMax);
        $kinds = $patches->cells();
        $drawn = array_filter($patches->patches(), static fn (array $patch): bool => $kinds[$patch[0]] !== $default && count($patch) >= $smallest[$kinds[$patch[0]]]);
        usort($drawn, static fn (array $a, array $b): int => count($b) <=> count($a));
        $corners = static fn (array $of): array => array_map(
            static fn (int $corner): array => [$corner % $width + $xMin - 1, intdiv($corner, $width) + $yMin - 1],
            $patches->outline($of)
        );
        $zones = $named = [];
        foreach ($drawn as $patch) {
            $type = $types[$kinds[$patch[0]]];
            $centre = $place(array_sum(array_map(static fn (int $c): int => $c % $width, $patch)) / count($patch) + $xMin - 1, array_sum(array_map(static fn (int $c): int => intdiv($c, $width), $patch)) / count($patch) + $yMin - 1);
            $name = $type['label'] . ' (' . $centre . ')';
            $named[$name] = ($named[$name] ?? 0) + 1;
            $zones[] = [
                'type' => (string) $type['name'],
                'name' => $name . ($named[$name] > 1 ? ' ' . $named[$name] : ''),
                'zone' => $corners($patch),
                'cells' => count($patch),
                'transition' => false,
            ];
        }
        // Under the same trees, meadow and forest are one ground: their limit is no painted transition
        $treeTypes = array_fill_keys($trees, true);
        $sameGround = static fn (int $cell): bool => isset($wooded[$cell]) && ($kinds[$cell] === $cells[$cell] || isset($treeTypes[$kinds[$cell]]));
        foreach (self::transitions($patches, $typed, $fixed, $sameGround, array_map(static fn (array $type): int => (int) $type['rim_type_id'], $types)) as $kind => $strip) {
            $zones[] = [
                'type' => (string) $types[$kind]['name'],
                'name' => $types[$kind]['label'] . ' (transition)',
                'zone' => $corners($strip),
                'cells' => count($strip),
                'transition' => true,
            ];
        }

        return [
            'types' => array_column(array_map(static fn (array $type): array => ['name' => $type['name'], 'shown' => ['label' => (string) $type['label'], 'color' => (string) $type['color']]], $types), 'shown', 'name'),
            'default' => $default === null ? null : ['type' => (string) $types[$default]['name'], 'name' => (string) $types[$default]['label']],
            'zones' => $zones,
            'unknown' => array_filter($unknown),
        ];
    }

    /**
     * Saves the proposal over the plan's biomes. Those of the underground
     * alone stay; a zone with the same outline keeps its biome and settings.
     *
     * @param array<string, int> $settings as given to propose()
     * @return array{zones: int, deleted: int}
     */
    public function apply(string $plan, array $settings = []): array
    {
        $proposal = $this->propose($plan, $settings);
        $admin = new BiomeAdminService($this->db);

        return $this->db->transactional(function () use ($plan, $proposal, $admin): array {
            $now = $admin->zonesOf($plan);
            $isUnderground = static fn (array $zone): bool => $zone['z_max'] !== null && $zone['z_max'] < 0;
            $underground = array_values(array_filter($now['zones'], $isUnderground));
            $known = [];
            foreach (array_filter($now['zones'], static fn (array $zone): bool => !$isUnderground($zone)) as $zone) {
                $known[(string) json_encode($zone['zone'])] ??= $zone['id'];
            }
            $zones = array_map(static fn (array $zone): array => [
                'id' => $known[(string) json_encode($zone['zone'])] ?? 0,
                'type' => $zone['type'], 'name' => $zone['name'], 'zone' => $zone['zone'], 'z_min' => 0, 'z_max' => null, 'transition' => $zone['transition'],
            ], $proposal['zones']);
            // First, so that the cells are worked out once with it there
            if ($proposal['default'] !== null) {
                $this->saveDefault($admin, $plan, $proposal['default']);
            }
            $report = $admin->pushZones($plan, [...$underground, ...$zones], $now['version']);

            return ['zones' => count($zones), 'deleted' => count($report['deleted'])];
        });
    }

    /** @param array{type: string, name: string} $default */
    private function saveDefault(BiomeAdminService $admin, string $plan, array $default): void
    {
        $typeId = (int) $this->db->fetchOne('SELECT id FROM biome_types WHERE name = ?', [$default['type']]);
        $row = $this->db->fetchAssociative(
            'SELECT b.id, b.biome_type_id FROM biomes b JOIN plans p ON p.id = b.plan_id WHERE p.slug = ? AND b.is_default = 1',
            [$plan]
        );
        // Of the right type already: its name and settings are the map maker's
        if ($row === false || (int) $row['biome_type_id'] !== $typeId) {
            $admin->saveBiome((int) ($row['id'] ?? 0), $plan, $typeId, $default['name'], '', 0, null, 0, null, true);
        }
    }

    /**
     * @param array<string, int> $settings
     * @return Settings
     */
    private static function checked(array $settings): array
    {
        return [
            'smallest' => self::setting('smallest', $settings),
            'smoothing' => self::setting('smoothing', $settings),
            'trees' => self::setting('trees', $settings),
        ];
    }

    /** @param array<string, int> $settings */
    private static function setting(string $name, array $settings): int
    {
        ['default' => $default, 'min' => $min, 'max' => $max] = self::SETTINGS[$name];

        return max($min, min($max, $settings[$name] ?? $default));
    }

    /**
     * The patches painted into the next biome and the cells around them, by
     * the type each cell shows.
     *
     * @param list<int> $typed the types before any clean-up, as painted
     * @param array<int, true> $fixed
     * @param callable(int): bool $sameGround the cell's biome comes from its trees, not from its tile
     * @param array<int, int> $rims type => that of its sides, 0 for none: patches between the two are shading, not a transition
     * @return array<int, non-empty-list<int>> type => cells
     */
    private static function transitions(CellPatches $patches, array $typed, array $fixed, callable $sameGround, array $rims): array
    {
        $kinds = $patches->cells();
        $shown = [];
        foreach ($typed as $at => $painted) {
            $kind = $kinds[$at];
            if ($painted !== 0 && $kind !== 0 && $painted !== $kind && !isset($fixed[$painted]) && !isset($fixed[$kind])
                && !$sameGround($at) && $rims[$painted] !== $kind && $rims[$kind] !== $painted
                && $patches->isNear($at, $painted, self::TRANSITION_REACH)) {
                $shown[$at] = $painted;
            }
        }
        foreach (array_keys($shown) as $at) {
            foreach ($patches->square($at) as $near) {
                if ($kinds[$near] !== 0 && !isset($fixed[$kinds[$near]])) {
                    $shown[$near] ??= $kinds[$near];
                }
            }
        }
        $strips = [];
        foreach ($shown as $at => $kind) {
            $strips[$kind][] = $at;
        }
        ksort($strips);

        return $strips;
    }

    /**
     * What the surface shows, by name.
     *
     * @return array{ground: list<array{int, int, string}>, element: list<array{int, int, string}>, resource: list<array{int, int, string}>,
     *     cliff: list<array{int, int, string}>, background: string, box: ?array{int, int, int, int}} box: around the objects
     */
    private function surface(string $plan): array
    {
        $read = fn (string $sql): array => array_map(
            static fn (array $row): array => [(int) $row[0], (int) $row[1], (string) $row[2]],
            $this->db->fetchAllNumeric($sql, [$plan])
        );
        $box = $this->db->fetchNumeric('SELECT MIN(x), MAX(x), MIN(y), MAX(y) FROM entity_cells WHERE plan = ? AND z = 0', [$plan]);

        return [
            'ground' => $read('SELECT c.x, c.y, t.name FROM map_tiles t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = 0 AND t.foreground = 0'),
            'element' => $read('SELECT c.x, c.y, e.name FROM map_elements e JOIN coords c ON c.id = e.coords_id WHERE c.plan = ? AND c.z = 0'),
            'resource' => $read("SELECT ec.x, ec.y, p.race FROM entity_cells ec JOIN players p ON p.id = ec.player_id WHERE ec.plan = ? AND ec.z = 0 AND p.player_type = 'resource'"),
            'cliff' => $read("SELECT ec.x, ec.y, p.race FROM entity_cells ec JOIN players p ON p.id = ec.player_id WHERE ec.plan = ? AND ec.z = 0 AND p.player_type = 'building' AND p.race LIKE '" . self::CLIFFS . "'"),
            'background' => pathinfo((string) $this->db->fetchOne('SELECT bg FROM plans WHERE slug = ?', [$plan]), PATHINFO_FILENAME),
            'box' => $box === false || $box[0] === null ? null : array_map('intval', $box),
        ];
    }

    /**
     * @param array{ground: list<array{int, int, string}>, element: list<array{int, int, string}>, box: ?array{int, int, int, int}, ...} $names
     * @return array{int, int, int, int} x min and max, y min and max
     */
    private static function box(array $names): array
    {
        $box = $names['box'] ?? [PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX, PHP_INT_MIN];
        foreach (['ground', 'element'] as $kind) {
            foreach ($names[$kind] as [$x, $y]) {
                $box = [min($box[0], $x), max($box[1], $x), min($box[2], $y), max($box[3], $y)];
            }
        }

        return $box;
    }

    /**
     * @param list<int> $cells
     * @param array<int, true> $wooded cells that follow the trees around
     * @param array<int, int> $trees cell => type
     * @return list<int>
     */
    private static function underTrees(array $cells, array $wooded, array $trees, int $per100, int $width): array
    {
        $result = $cells;
        $count = count($cells);
        foreach (array_keys($wooded) as $at) {
            $land = $total = 0;
            $around = [];
            for ($row = -self::TREE_RADIUS; $row <= self::TREE_RADIUS; $row++) {
                for ($column = -self::TREE_RADIUS; $column <= self::TREE_RADIUS; $column++) {
                    $near = $at + $row * $width + $column;
                    if ($near < 0 || $near >= $count || !isset($wooded[$near]) || $cells[$near] !== $cells[$at]) {
                        continue;
                    }
                    $land++;
                    if (isset($trees[$near])) {
                        $total++;
                        $around[$trees[$near]] = ($around[$trees[$near]] ?? 0) + 1;
                    }
                }
            }
            if ($total > 0 && 100 * $total >= $per100 * $land) {
                $result[$at] = (int) array_search(max($around), $around, true);
            }
        }

        return $result;
    }

    /** @return callable(float, float): string where a point is on the map: "nord-ouest", "centre" */
    private static function placeNames(int $xMin, int $xMax, int $yMin, int $yMax): callable
    {
        $third = static fn (float $v, int $from, int $to): int => min(2, max(0, (int) (3 * ($v + 0.5 - $from) / ($to - $from + 1))));

        return static fn (float $x, float $y): string => implode('-', array_filter([
            ['sud', '', 'nord'][$third($y, $yMin, $yMax)],
            ['ouest', '', 'est'][$third($x, $xMin, $xMax)],
        ])) ?: 'centre';
    }
}
