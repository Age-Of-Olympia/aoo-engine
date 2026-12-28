<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * The materials that fill cells (catalog `materials`, images in
 * img/materials). Painted on a cell (map_materials), one fills it at any
 * level: a mountain standing at z 0. Underground, a cell without ground is
 * filled too, by the default of its biome, else by plain rock: diggable,
 * one stone.
 *
 * @phpstan-type Material array{code: string, label: string, can_dig: bool, dig_refusal: ?string, dig_item: ?string, dug_tile: ?string, dig_local_max: ?int, dig_square: int, dig_wall_bonus: int, dig_limit_refusal: ?string}
 */
final class MaterialService
{
    /** The board layer, its image folder, and map_<layer> its table */
    public const LAYER = 'materials';

    /** What fills a cell nothing describes */
    private const PLAIN_ROCK = ['code' => '', 'label' => 'La roche', 'can_dig' => true, 'dig_refusal' => null, 'dig_item' => null, 'dug_tile' => null, 'dig_local_max' => null, 'dig_square' => 5, 'dig_wall_bonus' => 2, 'dig_limit_refusal' => null];

    private Connection $db;

    /** @var array<string, Material>|null by code, read once per instance */
    private ?array $catalog = null;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return array<string, Material> by code, sorted by label */
    public function all(): array
    {
        if ($this->catalog === null) {
            $this->catalog = [];
            foreach ($this->db->fetchAllAssociative('SELECT code, label, can_dig, dig_refusal, dig_item, dug_tile, dig_local_max, dig_square, dig_wall_bonus, dig_limit_refusal FROM materials ORDER BY label') as $row) {
                $local = $row['dig_local_max'] === null ? null : (int) $row['dig_local_max'];
                $this->catalog[(string) $row['code']] = ['can_dig' => (bool) $row['can_dig'], 'dig_local_max' => $local,
                    'dig_square' => (int) $row['dig_square'], 'dig_wall_bonus' => (int) $row['dig_wall_bonus']] + $row;
            }
        }

        return $this->catalog;
    }

    /**
     * What fills the cell, were it full.
     *
     * @param object $coords x, y, z, plan
     * @return Material
     */
    public function at(object $coords): array
    {
        [$x, $y] = [(int) $coords->x, (int) $coords->y];
        $code = $this->codesIn((string) $coords->plan, (int) $coords->z, ['xMin' => $x, 'xMax' => $x, 'yMin' => $y, 'yMax' => $y])[$x . ',' . $y] ?? '';

        return $this->all()[$code] ?? self::PLAIN_ROCK;
    }

    /** @param object $coords x, y, z, plan */
    public function digRefusal(object $coords): ?string
    {
        $material = $this->at($coords);

        return $material['can_dig'] ? null : ($material['dig_refusal'] ?: 'On ne peut pas creuser ici.');
    }

    /**
     * The material each cell of the area has, painted or from its biome,
     * whether the cell is full or not.
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area cells included
     * @return array<string, string> "x,y" => code
     */
    public function codesIn(string $plan, int $z, array $area): array
    {
        return Modules::on(Module::Materials, null, $plan)
            ? $this->paintedIn($plan, $z, $area) + (new BiomeRulesService($this->db))->materialsIn($plan, $z, $area)
            : [];
    }

    /**
     * The materials painted on cells; none while the module is off.
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area cells included
     * @return array<string, string> "x,y" => code
     */
    public function paintedIn(string $plan, int $z, array $area): array
    {
        if (!Modules::on(Module::Materials, null, $plan)) {
            return [];
        }

        return array_map('strval', $this->db->fetchAllKeyValue(
            "SELECT CONCAT(c.x, ',', c.y), m.name FROM map_materials m JOIN coords c ON c.id = m.coords_id
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?",
            [$plan, $z, $area['xMin'], $area['xMax'], $area['yMin'], $area['yMax']]
        ));
    }

    /** Lay one on cells, in place of the one there. */
    public function paint(string $code, int ...$coordsIds): void
    {
        $this->db->transactional(static function (Connection $db) use ($code, $coordsIds): void {
            foreach (array_chunk($coordsIds, 1000) as $chunk) {
                $db->executeStatement('DELETE FROM map_materials WHERE coords_id IN (?)', [$chunk], [ArrayParameterType::INTEGER]);
                $db->executeStatement(
                    'INSERT INTO map_materials (name, coords_id) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?)')),
                    array_merge(...array_map(static fn (int $coordsId): array => [$code, $coordsId], $chunk))
                );
            }
        });
    }

    /** Create a material, or replace its settings. */
    public function save(
        string $code,
        string $label,
        bool $canDig,
        ?string $digRefusal,
        ?string $digItem,
        ?string $dugTile,
        ?int $digLocalMax = null,
        ?string $digLimitRefusal = null,
        int $digSquare = 5,
        int $digWallBonus = 2
    ): void
    {
        // The code is a file name and a Tiled tile name
        if (preg_match('/^[a-z0-9_]{1,50}$/', $code) !== 1) {
            throw new InvalidArgumentException('Code invalide : minuscules, chiffres et _ seulement.');
        }
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 100) {
            throw new InvalidArgumentException('Le nom est obligatoire (100 caractères au plus).');
        }
        // Odd, so the square has a centre
        if ($digSquare < 1 || $digSquare > 15 || $digSquare % 2 === 0) {
            throw new InvalidArgumentException('Côté du carré : un nombre impair de 1 à 15.');
        }
        if ($digLocalMax !== null && ($digLocalMax < 0 || $digLocalMax > $digSquare ** 2)) {
            throw new InvalidArgumentException('Limite locale : de 0 à ' . $digSquare ** 2 . ' cases.');
        }
        if ($digWallBonus < 0 || $digWallBonus > 255) {
            throw new InvalidArgumentException('Cases gagnées par mur : de 0 à 255.');
        }
        if ((string) $digItem !== '' && $this->db->fetchOne('SELECT 1 FROM items WHERE name = ?', [$digItem]) === false) {
            throw new InvalidArgumentException('Objet inconnu : ' . $digItem . '.');
        }

        $this->db->executeStatement(
            'INSERT INTO materials (code, label, can_dig, dig_refusal, dig_item, dug_tile, dig_local_max, dig_square, dig_wall_bonus, dig_limit_refusal)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE label = VALUES(label), can_dig = VALUES(can_dig), dig_refusal = VALUES(dig_refusal),
                 dig_item = VALUES(dig_item), dug_tile = VALUES(dug_tile), dig_local_max = VALUES(dig_local_max),
                 dig_square = VALUES(dig_square), dig_wall_bonus = VALUES(dig_wall_bonus), dig_limit_refusal = VALUES(dig_limit_refusal)',
            [$code, $label, (int) $canDig, $digRefusal, $digItem, $dugTile, $digLocalMax, $digSquare, $digWallBonus, $digLimitRefusal]
        );
        $this->catalog = null;
    }

    public function delete(string $code): void
    {
        $usage = $this->usage()[$code] ?? null;
        if ($usage !== null) {
            throw new RuntimeException('Impossible de supprimer cette matière, elle est encore utilisée. Cases : '
                . $usage['cells'] . '. Types de biome : ' . (implode(', ', $usage['types']) ?: 'aucun') . '.');
        }
        $this->db->delete('materials', ['code' => $code]);
        $this->catalog = null;
    }

    /**
     * The catalog rows a plan bundle needs, so another server fills the
     * cells the same way. The images do not travel.
     *
     * @param list<string> $codes
     * @return list<Material>
     */
    public function export(array $codes): array
    {
        return array_values(array_intersect_key($this->all(), array_flip($codes)));
    }

    /**
     * Create the bundle's materials this server lacks; one it has keeps its own settings.
     *
     * @param array<mixed> $materials as exported; a malformed one is left out
     */
    public function importMissing(array $materials): void
    {
        foreach ($materials as $material) {
            $material = (array) $material;
            $text = static fn (string $key): ?string => is_scalar($material[$key] ?? null) ? (string) $material[$key] : null;
            $code = (string) $text('code');
            if (isset($this->all()[$code])) {
                continue;
            }
            try {
                $local = $text('dig_local_max');
                $this->save($code, (string) $text('label'), (bool) ($material['can_dig'] ?? true), $text('dig_refusal'), $text('dig_item'), $text('dug_tile'),
                    $local === null ? null : (int) $local, $text('dig_limit_refusal'),
                    (int) ($text('dig_square') ?? 5), (int) ($text('dig_wall_bonus') ?? 2));
            } catch (InvalidArgumentException) {
                // Not worth stopping a plan: its cells stay plain rock
            }
        }
    }

    /** @return array<string, array{cells: int, types: list<string>}> by code, the used ones only */
    public function usage(): array
    {
        $usage = [];
        foreach ($this->db->fetchAllKeyValue('SELECT name, COUNT(*) FROM map_materials GROUP BY name') as $code => $cells) {
            $usage[(string) $code] = ['cells' => (int) $cells, 'types' => []];
        }
        foreach ($this->db->fetchAllAssociative('SELECT label, material FROM biome_types WHERE material IS NOT NULL ORDER BY label') as $type) {
            $usage[(string) $type['material']] ??= ['cells' => 0, 'types' => []];
            $usage[(string) $type['material']]['types'][] = (string) $type['label'];
        }

        return $usage;
    }
}
