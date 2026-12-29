<?php

namespace App\Service\ImportExport;

use App\Cooking\CookingCatalog;
use App\Cooking\CookingEditor;
use App\Interface\ObjectExporterInterface;
use InvalidArgumentException;

/** Everything admin › Cuisine edits, one object per list; items and buildings travel by name. */
final class CookingExporter implements ObjectExporterInterface
{
    public function __construct(private ?CookingCatalog $catalog = null)
    {
    }

    public function objectType(): string
    {
        return 'cooking';
    }

    public function exportAll(): array
    {
        $catalog = $this->catalog ??= new CookingCatalog();
        $sections = [['name' => CookingImporter::SETTINGS, 'values' => $catalog->settings()]];
        foreach (CookingEditor::listNames() as $list) {
            $sections[] = ['name' => $list, 'lines' => array_map(static function (array $line): array {
                if (isset($line['item_id']) || isset($line['race_id'])) {
                    unset($line['item_id'], $line['race_id'], $line['label']);
                }

                return $line;
            }, $catalog->lines($list))];
        }

        return $sections;
    }

    public function toArray(object $entity): array
    {
        throw new InvalidArgumentException('On exporte toute la cuisine en une fois.');
    }
}
