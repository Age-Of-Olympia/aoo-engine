<?php

namespace App\Service\ImportExport;

use App\Interface\ObjectExporterInterface;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeBundleService;
use App\Service\Map\BiomeCellService;
use App\Service\Map\BiomeRulesService;
use App\Service\Map\BoardChanges;
use App\Service\Map\MaterialService;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Imports a {@see BiomeExporter} bundle: types are created or updated, never
 * removed; the biomes of each plan in it replace those of that plan here. Only
 * what differs is written.
 */
final class BiomeImporter extends AbstractSectionImporter
{
    public const MATERIALS = 'biome_materials';
    public const TYPES = 'biome_types';
    public const PLANS = 'biome_plans';

    /** @var list<string> plans whose biomes were written: their cells are to compute again */
    private array $writtenPlans = [];

    public function objectType(): string
    {
        return 'biome';
    }

    protected function exporter(): ObjectExporterInterface
    {
        return new BiomeExporter();
    }

    protected function titles(): array
    {
        return [self::MATERIALS => 'Matières', self::TYPES => 'Types de biome', self::PLANS => 'Biomes du plan'];
    }

    protected function replaces(string $section): bool
    {
        return false;
    }

    protected function accept(ImportReport $report, string $section, array $lines, array $before): array
    {
        if ($section === self::MATERIALS) {
            // As in a plan bundle: a material this server has keeps its own settings
            $known = (new MaterialService($this->connection()))->all();

            return array_values(array_filter($lines, static fn (array $line): bool => !isset($known[self::text($line, 'code')])));
        }
        if ($section !== self::PLANS) {
            return $lines;
        }

        $here = array_column($before, 'biomes', 'name');
        $plans = $this->connection()->fetchFirstColumn('SELECT slug FROM plans');
        $kept = [];
        foreach ($lines as $line) {
            $plan = self::text($line, 'name');
            if (!in_array($plan, $plans, true)) {
                $report->warn($this->titles()[$section] . ' : ' . $plan, 'ce plan n\'existe pas ici, ses biomes sont ignorés.');
                continue;
            }
            $kept[] = $line;
            foreach (array_diff(array_column($here[$plan] ?? [], 'name'), array_column((array) ($line['biomes'] ?? []), 'name')) as $gone) {
                $report->warn($this->titles()[$section] . ' : ' . $plan, "« {$gone} » est absent du bundle, sera retiré.");
            }
        }

        return $kept;
    }

    protected function writeLists(Connection $conn, array $sections): void
    {
        $current = array_column($this->exporter()->exportAll(), null, 'name');
        $changed = static function (string $section) use ($current, $sections): array {
            $here = array_column($current[$section]['lines'], null, 'name');

            return array_filter($sections[$section]['lines'] ?? [], static fn (array $line): bool => !self::same($line, $here[self::text($line, 'name')] ?? null));
        };

        (new MaterialService($conn))->importMissing($sections[self::MATERIALS]['lines'] ?? []);
        $this->writeTypes($conn, $changed(self::TYPES), array_column($current[self::TYPES]['lines'], null, 'name'));

        $this->writtenPlans = [];
        foreach ($changed(self::PLANS) as $line) {
            $this->writePlan($conn, self::text($line, 'name'), $line['biomes'] ?? null);
            $this->writtenPlans[] = self::text($line, 'name');
        }
    }

    protected function writeSettings(array $values): void
    {
    }

    protected function apply(Connection $conn, array $payload, ImportReport $report): void
    {
        parent::apply($conn, $payload, $report);
        foreach ($this->writtenPlans as $plan) {
            (new BiomeCellService($conn))->rebuildPlan($plan);
        }
    }

    protected function afterImport(array $payloads): void
    {
        BoardChanges::world();
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, array<string, mixed>> $known the types here, by name
     */
    private function writeTypes(Connection $conn, array $lines, array $known): void
    {
        $admin = new BiomeAdminService($conn);
        $levels = [];
        foreach ($lines as $line) {
            $name = self::text($line, 'name');
            // What the bundle does not say stays as it is here
            $line += $known[$name] ?? [];
            self::explain("Type de biome « {$name} »", function () use ($conn, $admin, $line, $name, &$levels): void {
                BiomeBundleService::validateType($line);
                $id = $admin->saveType(
                    (int) $conn->fetchOne('SELECT id FROM biome_types WHERE name = ?', [$name]),
                    $name,
                    self::text($line, 'label') ?: $name,
                    self::text($line, 'color') ?: '#888888',
                    (int) ($line['patch_scale'] ?? BiomeAdminService::DEFAULT_PATCH_SCALE),
                    (int) ($line['edge_width'] ?? BiomeAdminService::DEFAULT_EDGE_WIDTH)
                );
                $admin->saveGrounds($id, array_map(intval(...), (array) ($line['grounds'] ?? [])));
                $admin->saveTypePopulations($id, $this->populations($conn, (array) ($line['populations'] ?? [])));
                $crossing = (array) ($line['crossing'] ?? []);
                $admin->saveCrossing('biome_types', $id, [
                    'weather' => isset($crossing['weather']) ? (string) $crossing['weather'] : null,
                    'enter_message' => (string) ($crossing['enter_message'] ?? ''),
                    'exit_message' => (string) ($crossing['exit_message'] ?? ''),
                    'enter_effect' => isset($crossing['enter_effect']) ? (string) $crossing['enter_effect'] : null,
                    'enter_effect_turns' => isset($crossing['enter_effect_turns']) ? (int) $crossing['enter_effect_turns'] : null,
                    'enter_effect_value' => (int) ($crossing['enter_effect_value'] ?? 1),
                    'enter_effect_ends_on_exit' => (bool) ($crossing['enter_effect_ends_on_exit'] ?? true),
                ]);
                $admin->saveRules($id, (array) ($line['rules'] ?? []) + array_fill_keys(BiomeRulesService::COLUMNS, null));
                $allowed = $line['allowed_actions'] ?? null;
                $admin->saveAllowedActions($id, is_array($allowed) ? BiomeRulesService::allowedList((string) json_encode($allowed)) : null);
                $levels[$name] = [$id, (array) ($line['levels'] ?? [])];
            });
        }

        // Once every type exists: levels name other types
        $ids = $conn->fetchAllKeyValue('SELECT name, id FROM biome_types');
        foreach ($levels as $name => [$id, $typeLevels]) {
            self::explain("Type de biome « {$name} »", static fn () => $admin->saveLevels($id, array_values(array_map(static fn (mixed $level): array => [
                'z_min' => BiomeAdminService::level(((array) $level)['z_min'] ?? null),
                'z_max' => BiomeAdminService::level(((array) $level)['z_max'] ?? null),
                'type_id' => (int) ($ids[self::text((array) $level, 'type')] ?? 0),
            ], $typeLevels))));
        }
    }

    private function writePlan(Connection $conn, string $plan, mixed $biomes): void
    {
        self::explain("Biomes du plan « {$plan} »", static function () use ($conn, $plan, $biomes): void {
            $types = $conn->fetchFirstColumn('SELECT name FROM biome_types');
            $full = [];
            foreach (is_array($biomes) ? $biomes : throw new InvalidArgumentException('« biomes » manquant.') as $biome) {
                $biome = (array) $biome;
                $type = self::text($biome, 'type');
                if (!in_array($type, $types, true)) {
                    throw new InvalidArgumentException("type de biome inconnu, « {$type} ».");
                }
                foreach ((array) ($biome['zone'] ?? []) as $point) {
                    if (!is_array($point) || !is_int($point[0] ?? null) || !is_int($point[1] ?? null)) {
                        throw new InvalidArgumentException('contour mal formé.');
                    }
                }
                if (count((array) ($biome['zone'] ?? [])) < 3) {
                    throw new InvalidArgumentException('un contour doit avoir au moins 3 points.');
                }
                $full[] = ['type' => ['name' => $type]] + $biome;
            }
            $skipped = (new BiomeBundleService($conn))->replace($plan, BiomeBundleService::validate($full));
            if ($skipped !== []) {
                throw new InvalidArgumentException(implode(' ', $skipped) . ' Importez d\'abord les races et les monstres.');
            }
        });
    }

    /**
     * @param array<int|string, mixed> $lines
     * @return array<int, array{chance: int, density: float}> by race id
     */
    private function populations(Connection $conn, array $lines): array
    {
        $populations = [];
        foreach ($lines as $line) {
            $race = self::text((array) $line, 'race');
            $id = $conn->fetchOne('SELECT id FROM races WHERE name = ?', [$race]);
            if ($id === false) {
                throw new InvalidArgumentException("« {$race} » n'existe pas ici. Importez d'abord les races et les monstres.");
            }
            $populations[(int) $id] = ['chance' => (int) ($line['chance'] ?? 0), 'density' => (float) ($line['density'] ?? 0)];
        }

        return $populations;
    }

    /** A refusal says which line it is about. */
    private static function explain(string $about, \Closure $write): void
    {
        try {
            $write();
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw new InvalidArgumentException($about . ' : ' . $e->getMessage(), 0, $e);
        }
    }

    /** @param array<int|string, mixed> $line */
    private static function text(array $line, string $key): string
    {
        return is_scalar($line[$key] ?? null) ? (string) $line[$key] : '';
    }
}
