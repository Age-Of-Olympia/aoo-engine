<?php

namespace App\Service\ImportExport;

use App\Interface\ObjectExporterInterface;
use App\Monster\MonsterCatalog;
use App\Monster\MonsterRepository;
use App\Monster\MonsterRules;
use InvalidArgumentException;

/** Everything admin › Monstres edits; races and loot travel by name, their own bundles carry the rest. */
final class MonsterExporter implements ObjectExporterInterface
{
    public function objectType(): string
    {
        return 'monster';
    }

    public function exportAll(): array
    {
        $catalog = new MonsterCatalog();
        $rules = new MonsterRules();
        $settings = [];
        foreach (array_keys(MonsterRules::LEAST) as $name) {
            $settings[$name] = $rules->get($name);
        }
        $chances = [];
        foreach ((new MonsterRepository())->noticeChances()->lines as $distance => [$awake, $asleep]) {
            $chances[] = ['distance' => $distance, 'awake' => $awake, 'asleep' => $asleep];
        }

        return [
            ['name' => MonsterImporter::SETTINGS, 'values' => $settings],
            ['name' => MonsterImporter::TEMPERS, 'lines' => array_values($catalog->tempers())],
            ['name' => MonsterImporter::CHANCES, 'lines' => $chances],
            ['name' => MonsterImporter::FIRES, 'lines' => $catalog->fires()],
            ['name' => MonsterImporter::TYPES, 'lines' => array_map(
                static fn (array $type): array => array_diff_key($type, ['race_id' => 0, 'label' => 0, 'alive' => 0]),
                $catalog->all()
            )],
        ];
    }

    public function toArray(object $entity): array
    {
        throw new InvalidArgumentException('On exporte tous les monstres en une fois.');
    }
}
