<?php

namespace App\Service\ImportExport;

use App\Cooking\CookingCatalog;
use App\Cooking\CookingEditor;
use App\Interface\ObjectExporterInterface;
use Doctrine\DBAL\Connection;

/** Imports a {@see CookingExporter} bundle: each list it holds replaces the one here. */
final class CookingImporter extends AbstractSectionImporter
{
    public const SETTINGS = 'cooking_settings';

    public function objectType(): string
    {
        return 'cooking';
    }

    protected function exporter(): ObjectExporterInterface
    {
        return new CookingExporter(new CookingCatalog($this->connection()));
    }

    protected function titles(): array
    {
        return [
            self::SETTINGS => 'Réglages',
            'cooking_flavours' => 'Vertus',
            'cooking_ingredient_kinds' => 'Familles d\'ingrédients',
            'cooking_bases' => 'Bases des plats',
            'cooking_ingredients' => 'Ingrédients',
            'cooking_dish_kinds' => 'Types de plats',
            'cooking_dishes' => 'Plats',
            'cooking_rules' => 'Règles de mélange',
            'cooking_places' => 'Lieux de cuisine',
        ];
    }

    protected function replaces(string $section): bool
    {
        return $section !== self::SETTINGS;
    }

    protected function writeLists(Connection $conn, array $sections): void
    {
        $lists = [];
        foreach ($sections as $name => $section) {
            if (isset($section['lines'])) {
                $lists[$name] = array_map(self::strings(...), $section['lines']);
            }
        }
        (new CookingEditor($conn))->saveLists($lists);
    }

    protected function writeSettings(array $values): void
    {
        $catalog = new CookingCatalog($this->connection());
        $values += array_map(strval(...), $catalog->settings());
        (new CookingEditor($this->connection()))->saveSettings((int) $values[CookingCatalog::MAX_INGREDIENTS], (int) $values[CookingCatalog::MIXES_KEPT], $values[CookingCatalog::INTRO]);
    }
}
