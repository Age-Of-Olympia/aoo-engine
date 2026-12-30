<?php

namespace App\Service\Map;

use App\Action\Schema\OptionCatalog;
use App\Service\Action\ActionTypeRegistry;
use App\Factory\EntityManagerFactory;
use App\Service\EffectService;
use App\Service\TerrainTransitionService;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Biome types and biomes, as the admin edits them. Every write to a
 * biome recomputes its plan's cells.
 */
final class BiomeAdminService
{
    /** A type's technical name; the admin form checks it with the same pattern */
    public const TYPE_NAME_PATTERN = '[a-z0-9_]{1,64}';

    /** Patch size of the biome brush, in cells: 4 gives patches of a few cells, 32 large regions */
    public const DEFAULT_PATCH_SCALE = 6;
    public const MAX_PATCH_SCALE = 64;

    /** Ragged edge of the biome brush, in cells: how far the ground across the edge reaches in; 0, the default, keeps a hand-drawn zone's straight edge */
    public const DEFAULT_EDGE_WIDTH = 0;
    public const MAX_EDGE_WIDTH = 16;

    public const MAX_RIM_CELLS = 50;

    /** Ground lines the palette form offers before "Ajouter un sol" */
    public const DEFAULT_GROUNDS = 3;

    /** What standing in a biome, entering and leaving it does, on biome_types and on biomes (where NULL keeps the type's value) */
    public const CROSSING_COLUMNS = ['weather', 'enter_message', 'exit_message', 'enter_effect', 'enter_effect_turns', 'enter_effect_value', 'enter_effect_ends_on_exit'];

    /** The form's choice for an effect or a weather left to the type, or to the biome below */
    public const NOT_SET = '__unset__';

    /** A palette's shares, in percent, add up to this */
    public const FULL_PALETTE = 100;

    private Connection $db;

    /** @var list<array<mixed>>|null while many biomes are saved at once: the outlines whose cells are worked out at the end */
    private ?array $outlinesToRebuild = null;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return list<array{id: int, name: string, label: string, color: string, patch_scale: int, edge_width: int, smallest_patch: ?int, rim_type_id: ?int, rim_cells: int, biomes: int, grounds: array<string, int>}> */
    public function types(): array
    {
        $grounds = [];
        foreach ($this->db->fetchAllAssociative('SELECT biome_type_id, terrain, weight FROM biome_type_grounds ORDER BY terrain') as $row) {
            $grounds[(int) $row['biome_type_id']][(string) $row['terrain']] = (int) $row['weight'];
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'label' => (string) $row['label'],
            'color' => (string) $row['color'],
            'patch_scale' => (int) $row['patch_scale'],
            'edge_width' => (int) $row['edge_width'],
            'smallest_patch' => $row['smallest_patch'] === null ? null : (int) $row['smallest_patch'],
            'rim_type_id' => $row['rim_type_id'] === null ? null : (int) $row['rim_type_id'],
            'rim_cells' => (int) $row['rim_cells'],
            'biomes' => (int) $row['biomes'],
            'grounds' => $grounds[(int) $row['id']] ?? [],
        ], $this->db->fetchAllAssociative(
            'SELECT t.id, t.name, t.label, t.color, t.patch_scale, t.edge_width, t.smallest_patch, t.rim_type_id, t.rim_cells, COUNT(b.id) AS biomes
             FROM biome_types t LEFT JOIN biomes b ON b.biome_type_id = t.id
             GROUP BY t.id ORDER BY t.label'
        ));
    }

    /** @return list<string> the ground terrains a palette can hold */
    public function groundTerrains(): array
    {
        return array_map('strval', $this->db->fetchFirstColumn(
            'SELECT name FROM terrain_colors WHERE layer = ? ORDER BY name',
            [TerrainTransitionService::GROUND_LAYER]
        ));
    }

    /**
     * The type's ground palette, replaced: what grows in its biomes grows on
     * these terrains only, and the biome brush paints them in proportion to
     * their shares ("60 % herbe, 25 % mousse, 15 % terre").
     *
     * @param array<string, int> $weights terrain => share in percent, adding up to 100; none: any ground
     */
    public function saveGrounds(int $typeId, array $weights): void
    {
        $unknown = array_diff(array_keys($weights), $this->groundTerrains());
        if ($unknown !== []) {
            throw new InvalidArgumentException('Sol inconnu : ' . implode(', ', $unknown) . '.');
        }
        foreach ($weights as $terrain => $weight) {
            if ($weight < 1 || $weight > self::FULL_PALETTE) {
                throw new InvalidArgumentException('La part de ' . $terrain . ' va de 1 à ' . self::FULL_PALETTE . ' %.');
            }
        }
        if ($weights !== [] && array_sum($weights) !== self::FULL_PALETTE) {
            throw new InvalidArgumentException(
                'Les parts de la palette font ' . array_sum($weights) . ' % : il faut ' . self::FULL_PALETTE . ' % tout juste.'
            );
        }

        $this->db->transactional(static function (Connection $db) use ($typeId, $weights): void {
            $db->delete('biome_type_grounds', ['biome_type_id' => $typeId]);
            foreach ($weights as $terrain => $weight) {
                $db->insert('biome_type_grounds', ['biome_type_id' => $typeId, 'terrain' => $terrain, 'weight' => $weight]);
            }
        });
    }

    /** Create the type when $id is 0, update it otherwise; returns its id. */
    public function saveType(
        int $id,
        string $name,
        string $label,
        string $color,
        int $patchScale = self::DEFAULT_PATCH_SCALE,
        int $edgeWidth = self::DEFAULT_EDGE_WIDTH
    ): int
    {
        $name = trim($name);
        $label = trim($label);
        if (!preg_match('/^' . self::TYPE_NAME_PATTERN . '$/', $name)) {
            throw new InvalidArgumentException('Nom technique : minuscules, chiffres et _ seulement (ex. foret_dense).');
        }
        if ($label === '') {
            throw new InvalidArgumentException('Le libellé est obligatoire.');
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw new InvalidArgumentException('Couleur attendue au format #rrggbb.');
        }
        if ($patchScale < 1 || $patchScale > self::MAX_PATCH_SCALE) {
            throw new InvalidArgumentException('La taille des plaques va de 1 à ' . self::MAX_PATCH_SCALE . ' cases.');
        }
        if ($edgeWidth < 0 || $edgeWidth > self::MAX_EDGE_WIDTH) {
            throw new InvalidArgumentException('La lisière va de 0 à ' . self::MAX_EDGE_WIDTH . ' cases.');
        }

        $taken = $this->db->fetchOne('SELECT id FROM biome_types WHERE name = ? AND id <> ?', [$name, $id]);
        if ($taken !== false) {
            throw new InvalidArgumentException('Un type porte déjà le nom ' . $name . '.');
        }

        $row = ['name' => $name, 'label' => $label, 'color' => strtolower($color), 'patch_scale' => $patchScale, 'edge_width' => $edgeWidth];
        if ($id === 0) {
            $this->db->insert('biome_types', $row);
            return (int) $this->db->lastInsertId();
        }
        $this->db->update('biome_types', $row, ['id' => $id]);

        return $id;
    }

    /**
     * How Biome auto draws each type: its smallest zone, and the type of
     * its sides (mountain before high mountain) over that many cells.
     *
     * @param array<int|string, mixed> $settings type id => {smallest, rim_type, rim_cells}; an empty smallest is the size asked for in the editor
     */
    public function saveAutoSettings(array $settings): void
    {
        foreach ($settings as $typeId => $setting) {
            $setting = (array) $setting;
            $rimType = (int) ($setting['rim_type'] ?? 0);
            $rimCells = max(0, min(self::MAX_RIM_CELLS, (int) ($setting['rim_cells'] ?? 0)));
            if ($rimType === (int) $typeId) {
                throw new InvalidArgumentException('La bordure d\'un biome est d\'un autre type que lui.');
            }
            $this->db->update('biome_types', [
                'smallest_patch' => (int) ($setting['smallest'] ?? 0) > 0 ? (int) $setting['smallest'] : null,
                'rim_type_id' => $rimType > 0 && $rimCells > 0 ? $rimType : null,
                'rim_cells' => $rimType > 0 ? $rimCells : 0,
            ], ['id' => (int) $typeId]);
        }
    }

    public function deleteType(int $id): void
    {
        if ((int) $this->db->fetchOne('SELECT COUNT(*) FROM biomes WHERE biome_type_id = ?', [$id]) > 0) {
            throw new InvalidArgumentException('Des biomes utilisent encore ce type : supprimez-les ou changez leur type d\'abord.');
        }
        $above = $this->db->fetchOne(
            'SELECT t.label FROM biome_levels l JOIN biome_types t ON t.id = l.biome_type_id WHERE l.level_type_id = ? LIMIT 1',
            [$id]
        );
        if ($above !== false) {
            throw new InvalidArgumentException('Le type ' . $above . ' a ce type dans ses niveaux : retirez-le d\'abord.');
        }
        $this->db->delete('biome_types', ['id' => $id]);
    }

    /** @return list<array{z_min: ?int, z_max: ?int, type_id: int, type: string}> the types found on the type's levels, from the top down */
    public function levels(int $typeId): array
    {
        return array_map(static fn (array $row): array => [
            'z_min' => self::level($row['z_min']),
            'z_max' => self::level($row['z_max']),
            'type_id' => (int) $row['level_type_id'],
            'type' => (string) $row['label'],
        ], $this->db->fetchAllAssociative(
            'SELECT l.z_min, l.z_max, l.level_type_id, t.label FROM biome_levels l JOIN biome_types t ON t.id = l.level_type_id
             WHERE l.biome_type_id = ? ORDER BY l.z_max IS NULL DESC, l.z_max DESC',
            [$typeId]
        ));
    }

    /**
     * The types found on the levels of a type's biomes, replaced. A level has one at most.
     *
     * @param list<array{z_min: ?int, z_max: ?int, type_id: int}> $levels null: no limit on that side
     */
    public function saveLevels(int $typeId, array $levels): void
    {
        foreach ($levels as $i => $level) {
            self::checkLevels($level['z_min'], $level['z_max']);
            if ($level['type_id'] === $typeId) {
                throw new InvalidArgumentException('Un type ne peut pas figurer dans ses propres niveaux.');
            }
            if ($this->db->fetchOne('SELECT id FROM biome_types WHERE id = ?', [$level['type_id']]) === false) {
                throw new InvalidArgumentException('Type de biome inconnu.');
            }
            foreach (array_slice($levels, $i + 1) as $other) {
                if (($level['z_min'] ?? PHP_INT_MIN) <= ($other['z_max'] ?? PHP_INT_MAX)
                    && ($other['z_min'] ?? PHP_INT_MIN) <= ($level['z_max'] ?? PHP_INT_MAX)) {
                    throw new InvalidArgumentException('Deux lignes couvrent le même niveau.');
                }
            }
        }

        $this->db->transactional(static function (Connection $db) use ($typeId, $levels): void {
            $db->delete('biome_levels', ['biome_type_id' => $typeId]);
            foreach ($levels as $level) {
                $db->insert('biome_levels', [
                    'biome_type_id' => $typeId,
                    'z_min' => $level['z_min'],
                    'z_max' => $level['z_max'],
                    'level_type_id' => $level['type_id'],
                ]);
            }
        });
    }

    /** A level as typed or stored: empty or NULL means no limit. */
    public static function level(mixed $value): ?int
    {
        return $value === null || trim((string) $value) === '' ? null : (int) $value;
    }

    private static function checkLevels(?int $zMin, ?int $zMax): void
    {
        if ($zMin !== null && $zMax !== null && $zMin > $zMax) {
            throw new InvalidArgumentException('Le niveau z minimum dépasse le maximum.');
        }
    }

    /**
     * @return list<array{id: int, plan: string, type: string, color: string, name: string,
     *     zone: string, stack_order: int, z_min: ?int, z_max: ?int, seed: int, nothing_grows: bool, is_default: bool, is_transition: bool, cells: int}>
     */
    public function biomes(string $plan = ''): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT b.id, p.slug AS plan, t.label AS type, t.color, b.name, b.zone, b.stack_order, b.z_min, b.z_max, b.seed, b.nothing_grows, b.is_default, b.is_transition,
                    (SELECT COUNT(*) FROM biome_cells c WHERE c.biome_id = b.id) AS cells
             FROM biomes b
             JOIN plans p ON p.id = b.plan_id
             JOIN biome_types t ON t.id = b.biome_type_id
             WHERE ? = \'\' OR p.slug = ?
             ORDER BY p.slug, b.stack_order DESC, b.name',
            [$plan, $plan]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'plan' => (string) $row['plan'],
            'type' => (string) $row['type'],
            'color' => (string) $row['color'],
            'name' => (string) $row['name'],
            'zone' => self::zoneText((array) json_decode((string) $row['zone'], true)),
            'stack_order' => (int) $row['stack_order'],
            'z_min' => self::level($row['z_min']),
            'z_max' => self::level($row['z_max']),
            'seed' => (int) $row['seed'],
            'nothing_grows' => (bool) $row['nothing_grows'],
            'is_transition' => (bool) $row['is_transition'],
            'is_default' => (bool) $row['is_default'],
            'cells' => (int) $row['cells'],
        ], $rows);
    }

    /**
     * Create the biome when $id is 0, update it otherwise, then recompute
     * the cells of its plan (and of its old plan if it moved).
     *
     * @param int|null $zMin the levels the biome holds on; null: no limit on that side
     * @param int|null $seed the brush draw; null keeps it, or draws one for a new biome
     * @param bool $isDefault the plan's default biome, one at most: its outline is ignored
     * @return array{id: int, cells: int} the biome and how many cells it covers
     */
    public function saveBiome(
        int $id,
        string $plan,
        int $typeId,
        string $name,
        string $zoneText,
        int $stackOrder,
        ?int $seed = null,
        ?int $zMin = null,
        ?int $zMax = null,
        bool $isDefault = false
    ): array {
        self::checkLevels($zMin, $zMax);
        $planId = $this->db->fetchOne('SELECT id FROM plans WHERE slug = ?', [$plan]);
        if ($planId === false) {
            throw new InvalidArgumentException('Plan inconnu ou sans configuration : ' . $plan . '.');
        }
        if ($this->db->fetchOne('SELECT id FROM biome_types WHERE id = ?', [$typeId]) === false) {
            throw new InvalidArgumentException('Type de biome inconnu.');
        }
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Le nom du biome est obligatoire.');
        }
        if ($isDefault) {
            $other = $this->db->fetchOne('SELECT name FROM biomes WHERE plan_id = ? AND is_default = 1 AND id <> ?', [$planId, $id]);
            if ($other !== false) {
                throw new InvalidArgumentException('Ce plan a déjà un biome par défaut : ' . $other . '.');
            }
        }
        $zone = $isDefault ? [] : self::parseZone($zoneText);
        $crossing = self::crossingSides($zone);
        if ($crossing !== null) {
            [$first, $second] = array_map(self::sideText(...), $crossing);
            throw new InvalidArgumentException(
                'Le contour se croise : le côté ' . $first . ' coupe le côté ' . $second . '. Vérifiez l\'ordre des coins.'
            );
        }
        if (!$isDefault && !BiomeCellService::coversACell($zone)) {
            throw new InvalidArgumentException('Cette zone ne couvre aucune case.');
        }

        $row = [
            'plan_id' => (int) $planId,
            'biome_type_id' => $typeId,
            'name' => $name,
            'zone' => json_encode($zone),
            'stack_order' => $stackOrder,
            'z_min' => $zMin,
            'z_max' => $zMax,
            'is_default' => (int) $isDefault,
        ];
        if ($seed !== null || $id === 0) {
            $row['seed'] = $seed ?? random_int(1, PHP_INT_MAX >> 32);
        }
        $old = false;
        if ($id === 0) {
            $this->db->insert('biomes', $row);
            $id = (int) $this->db->lastInsertId();
        } else {
            $old = $this->db->fetchAssociative('SELECT plan_id, zone, is_default, name, biome_type_id FROM biomes WHERE id = ?', [$id]);
            $this->db->update('biomes', $row, ['id' => $id]);
            if ($old !== false && $old['name'] !== $name) {
                // Its transitions bear its name
                $this->db->update('biomes', ['name' => $name], ['plan_id' => $old['plan_id'], 'biome_type_id' => $old['biome_type_id'], 'name' => $old['name'], 'is_transition' => 1]);
            }
        }

        // Only the cells under the new and the old outline can change, on their own plans
        $outlines = [(int) $planId => [$zone]];
        if ($old !== false) {
            $outlines[(int) $old['plan_id']][] = (array) json_decode((string) $old['zone'], true);
        }
        if ($this->outlinesToRebuild !== null) {
            array_push($this->outlinesToRebuild, ...$outlines[(int) $planId]);

            return ['id' => $id, 'cells' => 0];
        }
        $cells = new BiomeCellService($this->db);
        foreach ($outlines as $outlinePlan => $zones) {
            // A default biome has no outline: any cell of its plan can change
            $cells->rebuild($outlinePlan, $isDefault || !empty($old['is_default']) ? null : BiomeCellService::areaOf(...$zones));
            $this->redrawBoards($outlinePlan);
        }

        return [
            'id' => $id,
            'cells' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$id]),
        ];
    }

    /**
     * A new outline drawn in the game's map editor. An existing biome keeps
     * its type, name, levels and stack order; a new one goes on top of the
     * plan's biomes, on every level.
     *
     * @return array{id: int, cells: int}
     */
    public function saveOutline(string $plan, int $id, string $zoneText, int $typeId = 0, string $name = ''): array
    {
        if ($id === 0) {
            $top = $this->db->fetchOne(
                'SELECT MAX(b.stack_order) FROM biomes b JOIN plans p ON p.id = b.plan_id WHERE p.slug = ?',
                [$plan]
            );

            return $this->saveBiome(0, $plan, $typeId, $name, $zoneText, $top === null ? 0 : (int) $top + 1);
        }
        $biome = $this->db->fetchAssociative(
            'SELECT b.biome_type_id, b.name, b.stack_order, b.z_min, b.z_max FROM biomes b
             JOIN plans p ON p.id = b.plan_id WHERE b.id = ? AND p.slug = ? AND b.is_default = 0',
            [$id, $plan]
        );
        if ($biome === false) {
            throw new InvalidArgumentException('Ce biome n\'existe pas sur ce plan, ou n\'a pas de contour (biome par défaut).');
        }

        return $this->saveBiome(
            $id,
            $plan,
            (int) $biome['biome_type_id'],
            (string) $biome['name'],
            $zoneText,
            (int) $biome['stack_order'],
            null,
            self::level($biome['z_min']),
            self::level($biome['z_max'])
        );
    }

    /** The levels a biome holds on; null: no limit on that side. Its cells do not depend on them. */
    public function saveBiomeLevels(int $id, ?int $zMin, ?int $zMax): void
    {
        self::checkLevels($zMin, $zMax);
        $this->db->update('biomes', ['z_min' => $zMin, 'z_max' => $zMax], ['id' => $id]);
        $this->redrawBoards($this->planOf($id));
    }

    private function planOf(int $biomeId): int
    {
        return (int) $this->db->fetchOne('SELECT plan_id FROM biomes WHERE id = ?', [$biomeId]);
    }

    /** A biome gives the boards of its plan their weather and their material. */
    private function redrawBoards(int $planId): void
    {
        BoardChanges::plan((string) $this->db->fetchOne('SELECT slug FROM plans WHERE id = ?', [$planId]));
    }

    /**
     * The levels of every biome of a plan, for the admin Tiled.
     *
     * @return array<string, array{id: int, name: string, z_min: ?int, z_max: ?int}> by BiomeCellService::biomeKey()
     */
    public function levelsOnPlan(string $plan): array
    {
        $levels = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT b.id, b.name, b.z_min, b.z_max FROM biomes b JOIN plans p ON p.id = b.plan_id WHERE p.slug = ? ORDER BY b.name',
            [$plan]
        ) as $row) {
            $levels[BiomeCellService::biomeKey((int) $row['id'])] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'z_min' => self::level($row['z_min']),
                'z_max' => self::level($row['z_max']),
            ];
        }

        return $levels;
    }

    /**
     * What entering and leaving does, as stored, for a type ('biome_types') or one biome ('biomes').
     *
     * @return array<string, mixed>
     */
    public function crossing(string $table, int $id): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT ' . implode(', ', self::CROSSING_COLUMNS) . ' FROM ' . self::crossingTable($table) . ' WHERE id = ?',
            [$id]
        );

        return $row === false ? [] : $row;
    }

    /**
     * Save the weather and what entering and leaving does. An empty message is none on a
     * type, the type's on a biome. A weather or an effect null is not
     * set: the type's on a biome, the one of the biome below on a type.
     *
     * @param array{weather: ?string, enter_message: string, exit_message: string, enter_effect: ?string, enter_effect_turns: ?int, enter_effect_value: int, enter_effect_ends_on_exit: bool} $settings
     *     weather and enter_effect '' = none, whatever the biomes below set; enter_effect_turns null = no end
     */
    public function saveCrossing(string $table, int $id, array $settings): void
    {
        $table = self::crossingTable($table);
        $effect = $settings['enter_effect'];
        if ($effect !== null && $effect !== '' && !(new EffectService())->exists($effect)) {
            throw new InvalidArgumentException('Effet inconnu : ' . $effect . '.');
        }
        $weather = $settings['weather'];
        if ($weather !== null && $weather !== '' && (new WeatherService())->byCode($weather) === null) {
            throw new InvalidArgumentException('Météo inconnue : ' . $weather . '.');
        }
        if ($settings['enter_effect_turns'] !== null && $settings['enter_effect_turns'] < 0) {
            throw new InvalidArgumentException('La durée de l\'effet se compte en tours, à partir de 0.');
        }
        $message = static fn (string $text): ?string => trim($text) === '' ? null : trim($text);
        // Only a biome has an effect to inherit; a type's columns take no NULL
        $ownEffect = $effect !== null || $table === 'biome_types';

        $this->db->update($table, [
            'weather' => $weather,
            'enter_message' => $message($settings['enter_message']),
            'exit_message' => $message($settings['exit_message']),
            'enter_effect' => $effect,
            'enter_effect_turns' => $ownEffect ? $settings['enter_effect_turns'] : null,
            'enter_effect_value' => $ownEffect ? max(1, $settings['enter_effect_value']) : null,
            'enter_effect_ends_on_exit' => $ownEffect ? (int) $settings['enter_effect_ends_on_exit'] : null,
        ], ['id' => $id]);
        // The cached boards show the weather of where they were drawn
        BoardChanges::world();
    }

    /**
     * What fills the type's underground and what it forbids, as stored.
     *
     * @return array<string, mixed> by BiomeRulesService::COLUMNS
     */
    public function rules(int $typeId): array
    {
        return $this->db->fetchAssociative(
            'SELECT ' . implode(', ', BiomeRulesService::COLUMNS) . ' FROM biome_types WHERE id = ?',
            [$typeId]
        ) ?: [];
    }

    /**
     * @param array<string, string|int|null> $rules by BiomeRulesService::COLUMNS; null: not set
     */
    public function saveRules(int $typeId, array $rules): void
    {
        $material = $rules['material'] ?? null;
        if ($material !== null && !isset((new MaterialService($this->db))->all()[$material])) {
            throw new InvalidArgumentException('Matière inconnue : ' . $material . '.');
        }

        $this->db->update('biome_types', array_intersect_key($rules, array_flip(BiomeRulesService::COLUMNS)), ['id' => $typeId]);
        // The cached boards show the material
        BoardChanges::world();
    }

    /** @return array{actions: list<string>, types: list<string>}|null null: every action */
    public function allowedActions(int $typeId): ?array
    {
        $json = $this->db->fetchOne('SELECT allowed_actions FROM biome_types WHERE id = ?', [$typeId]);

        return is_string($json) ? BiomeRulesService::allowedList($json) : null;
    }

    /**
     * @param array{actions: list<string>, types: list<string>}|null $allowed null: every action
     */
    public function saveAllowedActions(int $typeId, ?array $allowed): void
    {
        if ($allowed !== null) {
            $unknown = array_merge(
                array_diff($allowed['actions'], array_keys((new OptionCatalog())->actions())),
                array_diff($allowed['types'], array_keys((new ActionTypeRegistry())->assignableTypes()))
            );
            if ($unknown !== []) {
                throw new InvalidArgumentException('Action ou type d\'action inconnu : ' . implode(', ', $unknown) . '.');
            }
        }
        $this->db->update('biome_types', [
            'allowed_actions' => $allowed === null ? null : json_encode([
                'actions' => array_values(array_unique($allowed['actions'])),
                'types' => array_values(array_unique($allowed['types'])),
            ]),
        ], ['id' => $typeId]);
    }

    private static function crossingTable(string $table): string
    {
        if (!in_array($table, ['biome_types', 'biomes'], true)) {
            throw new InvalidArgumentException('Table inconnue : ' . $table . '.');
        }

        return $table;
    }

    public function deleteBiome(int $id): void
    {
        $planId = $this->planOf($id);
        // Its cells and what grows in it go by cascade
        $zone = (array) json_decode((string) $this->db->fetchOne('SELECT zone FROM biomes WHERE id = ?', [$id]), true);
        $this->db->delete('biomes', ['id' => $id]);
        if ($this->outlinesToRebuild !== null) {
            $this->outlinesToRebuild[] = $zone;

            return;
        }
        if ($this->db->fetchOne('SELECT 1 FROM biomes WHERE plan_id = ? AND is_default = 1', [$planId]) !== false) {
            // The default biome takes over the cells left
            (new BiomeCellService($this->db))->rebuild($planId, BiomeCellService::areaOf($zone));
        }
        $this->redrawBoards($planId);
    }

    /**
     * The plan's zones as the Tiled extension draws them, without its default
     * biome, which has none: bottom first (Tiled draws the later objects on top), with the types it can pick
     * and the fingerprint pushZones() checks.
     *
     * @return array{types: list<array{name: string, label: string, color: string}>,
     *     zones: list<array{id: int, type: string, name: string, zone: list<array{int, int}>, z_min: ?int, z_max: ?int, transition: bool}>, version: string}
     */
    public function zonesOf(string $plan): array
    {
        $zones = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'name' => (string) $row['name'],
            'zone' => (array) json_decode((string) $row['zone'], true),
            'z_min' => self::level($row['z_min']),
            'z_max' => self::level($row['z_max']),
            'transition' => (bool) $row['is_transition'],
        ], $this->db->fetchAllAssociative(
            'SELECT b.id, t.name AS type, b.name, b.zone, b.z_min, b.z_max, b.is_transition FROM biomes b
             JOIN plans p ON p.id = b.plan_id JOIN biome_types t ON t.id = b.biome_type_id
             WHERE p.slug = ? AND b.is_default = 0 ORDER BY b.stack_order, b.id',
            [$plan]
        ));

        return [
            'types' => $this->db->fetchAllAssociative('SELECT name, label, color FROM biome_types ORDER BY label'),
            'zones' => $zones,
            'version' => md5((string) json_encode($zones)),
        ];
    }

    /**
     * Apply the zones drawn in the Tiled extension: a zone with an id
     * updates that biome, one without creates it, and the plan's biomes
     * missing from the list are deleted. The list order is the stack
     * order. Unchanged zones are not rewritten, so their cells are not
     * recomputed. All or nothing.
     *
     * @param array<mixed> $zones as received: {id?, type, name, zone: [[x, y], ...], z_min?, z_max?, transition?} each;
     *     an extension that knows no levels or transitions sends none, and the biome keeps its own
     * @return array{created: int, updated: int, deleted: list<string>, version: string, ids: list<int>}
     *     ids: the biomes in the order pushed, new ones included
     */
    public function pushZones(string $plan, array $zones, string $expectedVersion): array
    {
        $state = $this->zonesOf($plan);
        if (!hash_equals($state['version'], $expectedVersion)) {
            throw new \RuntimeException('Les biomes ont changé depuis le pull : refaire un pull avant de pousser.', 409);
        }
        $current = [];
        foreach ($state['zones'] as $stackOrder => $zone) {
            $current[$zone['id']] = array_merge($zone, ['stack_order' => $stackOrder]);
        }
        $typeIds = array_map('intval', $this->db->fetchAllKeyValue('SELECT name, id FROM biome_types'));

        $report = ['created' => 0, 'updated' => 0, 'deleted' => []];
        // The cells once, not once per zone: a map has over a hundred
        $this->outlinesToRebuild = [];
        try {
            $this->db->transactional(function () use ($plan, $zones, $current, $typeIds, &$report): void {
                $kept = [];
                foreach (array_values($zones) as $stackOrder => $zone) {
                    $zone = (array) $zone;
                    $id = (int) ($zone['id'] ?? 0);
                    $name = (string) ($zone['name'] ?? '');
                    $type = (string) ($zone['type'] ?? '');
                    if ($id !== 0 && !isset($current[$id])) {
                        throw new InvalidArgumentException('Biome ' . $id . ' (' . $name . ') inconnu sur ce plan.');
                    }
                    if (!isset($typeIds[$type])) {
                        throw new InvalidArgumentException('Biome "' . $name . '" : type inconnu "' . $type . '".');
                    }
                    $kept[$id] = true;
                    $corners = array_map(
                        static fn ($corner): array => [(int) ($corner[0] ?? 0), (int) ($corner[1] ?? 0)],
                        array_filter((array) ($zone['zone'] ?? []), 'is_array')
                    );
                    $wanted = ['id' => $id, 'type' => $type, 'name' => $name, 'zone' => array_values($corners)];
                    foreach (['z_min', 'z_max'] as $bound) {
                        $wanted[$bound] = array_key_exists($bound, $zone) ? self::level($zone[$bound]) : ($current[$id][$bound] ?? null);
                    }
                    $wanted['transition'] = (bool) ($zone['transition'] ?? $current[$id]['transition'] ?? false);
                    $wanted['stack_order'] = $stackOrder;
                    if ($id !== 0 && $current[$id] === $wanted) {
                        continue;
                    }
                    try {
                        $saved = $this->saveBiome($id, $plan, $typeIds[$type], $name, self::zoneText($wanted['zone']), $stackOrder, null, $wanted['z_min'], $wanted['z_max']);
                        if ($wanted['transition'] !== ($current[$id]['transition'] ?? false)) {
                            // Before the cells: the default biome stays under a transition. Nothing grows in one
                            $this->db->update('biomes', ['is_transition' => (int) $wanted['transition'], 'nothing_grows' => (int) $wanted['transition']], ['id' => $saved['id']]);
                        }
                    } catch (InvalidArgumentException $e) {
                        throw new InvalidArgumentException('Biome "' . $name . '" : ' . $e->getMessage(), 0, $e);
                    }
                    $report[$id === 0 ? 'created' : 'updated']++;
                }
                foreach (array_diff_key($current, $kept) as $id => $zone) {
                    $this->deleteBiome($id);
                    $report['deleted'][] = $zone['name'];
                }
                if ($this->outlinesToRebuild !== []) {
                    $planId = (int) $this->db->fetchOne('SELECT id FROM plans WHERE slug = ?', [$plan]);
                    (new BiomeCellService($this->db))->rebuild($planId, BiomeCellService::areaOf(...$this->outlinesToRebuild));
                    $this->redrawBoards($planId);
                }
            });
        } finally {
            $this->outlinesToRebuild = null;
        }

        $after = $this->zonesOf($plan);

        return $report + ['version' => $after['version'], 'ids' => array_column($after['zones'], 'id')];
    }

    /** @return array<int, string> race id => label, for what can live in a biome: plants, resources and monsters */
    public function growableTypes(): array
    {
        $choices = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT r.id, r.name, r.label, IF(t.race_id IS NULL, r.type_kind, 'monster') AS family FROM races r
             LEFT JOIN monster_types t ON t.race_id = r.id
             WHERE r.type_kind IN ('plant', 'resource') OR t.race_id IS NOT NULL ORDER BY family = 'monster', family, r.label, r.name"
        ) as $row) {
            $choices[(int) $row['id']] = self::typeLabel($row) . (['resource' => ' (ressource)', 'monster' => ' (monstre)'][$row['family']] ?? '');
        }

        return $choices;
    }

    /** @return list<array{id: int, race_id: int, label: string, chance: int, density: float, z_min: int, z_max: int, monsters: bool}> */
    public function populations(int $biomeId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'race_id' => (int) $row['race_id'],
            'label' => self::typeLabel($row),
            'chance' => (int) $row['chance'],
            'density' => (float) $row['density'],
            'z_min' => (int) $row['z_min'],
            'z_max' => (int) $row['z_max'],
            'monsters' => (bool) $row['monsters'],
        ], $this->db->fetchAllAssociative(
            'SELECT bp.*, r.name, r.label, EXISTS (SELECT 1 FROM monster_types t WHERE t.race_id = r.id) AS monsters FROM biome_populations bp JOIN races r ON r.id = bp.race_id
             WHERE bp.biome_id = ? ORDER BY r.label, r.name',
            [$biomeId]
        ));
    }

    /**
     * Several types share a label (Pierre: pierre1, pierre2…): the code name tells them apart.
     *
     * @param array<string, mixed> $row races.name and races.label
     */
    private static function typeLabel(array $row): string
    {
        $label = (string) ($row['label'] ?: $row['name']);

        return strcasecmp($label, (string) $row['name']) === 0 ? $label : $label . ' · ' . $row['name'];
    }

    /** @return array<int, array{chance: int, density: float}> race id => what grows where the type is the default one of a level */
    public function typePopulations(int $typeId): array
    {
        return array_map(static fn (array $row): array => [
            'chance' => (int) $row['chance'],
            'density' => (float) $row['density'],
        ], $this->db->fetchAllAssociativeIndexed(
            'SELECT tp.race_id, tp.chance, tp.density FROM biome_type_populations tp JOIN races r ON r.id = tp.race_id
             WHERE tp.biome_type_id = ? ORDER BY r.label, r.name',
            [$typeId]
        ));
    }

    /**
     * Replace what grows where the type is the default one of a level.
     *
     * @param array<int, array{chance: int, density: float}> $populations by race id
     */
    public function saveTypePopulations(int $typeId, array $populations): void
    {
        foreach ($populations as $raceId => $population) {
            $this->checkPopulation($raceId, $population['chance'], $population['density']);
        }

        $this->db->transactional(static function (Connection $db) use ($typeId, $populations): void {
            $db->delete('biome_type_populations', ['biome_type_id' => $typeId]);
            foreach ($populations as $raceId => $population) {
                $db->insert('biome_type_populations', ['biome_type_id' => $typeId, 'race_id' => $raceId] + $population);
            }
        });
    }

    private function checkPopulation(int $raceId, int $chance, float $density): void
    {
        if (!array_key_exists($raceId, $this->growableTypes())) {
            throw new InvalidArgumentException('Choisissez une plante, une ressource ou un monstre.');
        }
        if ($chance < 1) {
            throw new InvalidArgumentException('La chance (1 sur N) vaut au moins 1.');
        }
        if ($density <= 0 || $density > 100) {
            throw new InvalidArgumentException('La densité va de 0,01 à 100 pour 100 cases.');
        }
    }

    /** One type in one biome: added, or its numbers replaced. */
    public function savePopulation(int $biomeId, int $raceId, int $chance, float $density, int $zMin, int $zMax): void
    {
        $this->checkPopulation($raceId, $chance, $density);
        self::checkLevels($zMin, $zMax);

        $this->db->executeStatement(
            'INSERT INTO biome_populations (biome_id, race_id, chance, density, z_min, z_max) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE chance = VALUES(chance), density = VALUES(density),
                 z_min = VALUES(z_min), z_max = VALUES(z_max)',
            [$biomeId, $raceId, $chance, $density, $zMin, $zMax]
        );
    }

    /** Whether nothing grows in the biome, whatever it or the biomes below set. */
    public function saveNothingGrows(int $biomeId, bool $nothingGrows): void
    {
        $this->db->update('biomes', ['nothing_grows' => (int) $nothingGrows], ['id' => $biomeId]);
    }

    public function deletePopulation(int $id): void
    {
        $this->db->delete('biome_populations', ['id' => $id]);
    }

    /**
     * "0,0  10,0  10,8  0,8" (spaces, line breaks or ; between corners) → [[0, 0], [10, 0], ...].
     *
     * @return list<array{int, int}>
     */
    public static function parseZone(string $text): array
    {
        $zone = [];
        foreach (preg_split('/[\s;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $corner) {
            if (!preg_match('/^(-?\d+),(-?\d+)$/', $corner, $m)) {
                throw new InvalidArgumentException('Coin illisible : "' . $corner . '". Format attendu : x,y (ex. 0,0 10,0 10,8 0,8).');
            }
            $zone[] = [(int) $m[1], (int) $m[2]];
        }
        if (count($zone) < 3) {
            throw new InvalidArgumentException('Une zone a besoin d\'au moins trois coins.');
        }

        return $zone;
    }

    /**
     * The first two sides of the outline that cross each other, null when
     * none do. Sides that only touch, or run along each other (the way in
     * and out of a clearing), do not count.
     *
     * @param list<array{int, int}> $zone
     * @return array{array{array{int, int}, array{int, int}}, array{array{int, int}, array{int, int}}}|null
     */
    private static function crossingSides(array $zone): ?array
    {
        $sides = [];
        foreach ($zone as $i => $corner) {
            $sides[] = [$corner, $zone[($i + 1) % count($zone)]];
        }

        // From left to right, each side is compared until one starts past its right end:
        // the patches of a transition make thousands of sides
        usort($sides, static fn (array $a, array $b): int => min($a[0][0], $a[1][0]) <=> min($b[0][0], $b[1][0]));
        $count = count($sides);
        for ($i = 0; $i < $count; $i++) {
            [$a, $b] = $sides[$i];
            $right = max($a[0], $b[0]);
            for ($j = $i + 1; $j < $count; $j++) {
                [$c, $d] = $sides[$j];
                if (min($c[0], $d[0]) >= $right) {
                    break;
                }
                // Each side has the other's two ends strictly on opposite sides of it
                if (self::turn($a, $b, $c) * self::turn($a, $b, $d) < 0
                    && self::turn($c, $d, $a) * self::turn($c, $d, $b) < 0) {
                    return [[$a, $b], [$c, $d]];
                }
            }
        }

        return null;
    }

    /**
     * Which way the path $from → $to → $point turns: positive left,
     * negative right, 0 when the three are aligned.
     *
     * @param array{int, int} $from
     * @param array{int, int} $to
     * @param array{int, int} $point
     */
    private static function turn(array $from, array $to, array $point): int
    {
        return ($to[0] - $from[0]) * ($point[1] - $from[1]) - ($to[1] - $from[1]) * ($point[0] - $from[0]);
    }

    /** @param array{array{int, int}, array{int, int}} $side "x,y → x,y" */
    private static function sideText(array $side): string
    {
        return implode(' → ', array_map(static fn (array $corner): string => $corner[0] . ',' . $corner[1], $side));
    }

    /** @param array<mixed> $zone */
    private static function zoneText(array $zone): string
    {
        return implode('  ', array_map(
            static fn ($p): string => is_array($p) ? (int) ($p[0] ?? 0) . ',' . (int) ($p[1] ?? 0) : '',
            $zone
        ));
    }
}
