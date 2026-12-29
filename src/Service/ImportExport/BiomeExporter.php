<?php

namespace App\Service\ImportExport;

use App\Factory\EntityManagerFactory;
use App\Interface\ObjectExporterInterface;
use App\Service\Map\BiomeBundleService;
use App\Service\Map\MaterialService;
use InvalidArgumentException;

/**
 * Everything admin › Biomes edits, without the maps: the types, the biomes drawn on each plan with
 * what lives in them, and the materials those types use. Types, races and plans are given by name.
 */
final class BiomeExporter implements ObjectExporterInterface
{
    public function objectType(): string
    {
        return 'biome';
    }

    public function exportAll(): array
    {
        $bundle = new BiomeBundleService();
        $types = $bundle->allTypes();

        $plans = [];
        foreach (EntityManagerFactory::getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT p.slug FROM biomes b JOIN plans p ON p.id = b.plan_id ORDER BY p.slug'
        ) as $slug) {
            $plans[] = ['name' => (string) $slug, 'biomes' => array_map(
                static fn (array $biome): array => ['type' => $biome['type']['name']] + $biome,
                $bundle->export((string) $slug)
            )];
        }

        return [
            ['name' => BiomeImporter::MATERIALS, 'lines' => (new MaterialService())->export(array_filter(array_map(
                static fn (array $type): string => (string) $type['rules']['material'],
                $types
            )))],
            ['name' => BiomeImporter::TYPES, 'lines' => $types],
            ['name' => BiomeImporter::PLANS, 'lines' => $plans],
        ];
    }

    public function toArray(object $entity): array
    {
        throw new InvalidArgumentException('On exporte tous les biomes en une fois.');
    }
}
