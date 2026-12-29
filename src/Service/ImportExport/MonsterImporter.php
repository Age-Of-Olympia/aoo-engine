<?php

namespace App\Service\ImportExport;

use App\Interface\ObjectExporterInterface;
use App\Monster\MonsterCatalog;
use App\Monster\MonsterRules;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Imports a {@see MonsterExporter} bundle. Tempers, chances and fires replace those
 * here; a type missing from the bundle stays, some may be alive on the map.
 */
final class MonsterImporter extends AbstractSectionImporter
{
    public const SETTINGS = 'monster_settings';
    public const TEMPERS = 'monster_tempers';
    public const CHANCES = 'monster_notice_chances';
    public const FIRES = 'monster_fires';
    public const TYPES = 'monster_types';

    public function objectType(): string
    {
        return 'monster';
    }

    protected function exporter(): ObjectExporterInterface
    {
        return new MonsterExporter();
    }

    protected function titles(): array
    {
        return [self::SETTINGS => 'Réglages', self::TEMPERS => 'Tempéraments', self::CHANCES => 'Chances de repérer', self::FIRES => 'Feux qui les éloignent', self::TYPES => 'Monstres'];
    }

    protected function replaces(string $section): bool
    {
        return in_array($section, [self::TEMPERS, self::CHANCES, self::FIRES], true);
    }

    protected function writeLists(Connection $conn, array $sections): void
    {
        $catalog = new MonsterCatalog($conn);
        $lines = static fn (string $section): ?array => isset($sections[$section]['lines']) ? array_map(self::strings(...), $sections[$section]['lines']) : null;
        if (($chances = $lines(self::CHANCES)) !== null) {
            $catalog->saveNoticeChances($chances);
        }
        if (($fires = $lines(self::FIRES)) !== null) {
            $catalog->saveFires($fires);
        }

        $known = array_column($catalog->all(), null, 'name');
        $types = [];
        foreach ($sections[self::TYPES]['lines'] ?? [] as $line) {
            $name = is_string($line['name'] ?? null) ? $line['name'] : '';
            $raceId = $conn->fetchOne('SELECT id FROM races WHERE name = ?', [$name]);
            if ($raceId === false) {
                throw new InvalidArgumentException("Race inconnue : « {$name} » (il faut d'abord importer le bundle des races).");
            }
            // What an older bundle does not say stays as it is here
            $line += $known[$name] ?? [];
            $types[(int) $raceId] = [MonsterCatalog::behaviour($line), self::loot((array) ($line['loot'] ?? []))];
        }
        $catalog->saveTempers($lines(self::TEMPERS), $types);
    }

    protected function writeSettings(array $values): void
    {
        $rules = new MonsterRules();
        foreach (array_intersect_key($values, MonsterRules::LEAST) as $name => $value) {
            $rules->set($name, (int) $value);
        }
    }

    /**
     * @param array<int|string, mixed> $lines
     * @return list<array{item: string, n_min: int, n_max: int, chance: int}>
     */
    private static function loot(array $lines): array
    {
        return array_values(array_map(static function (mixed $line): array {
            $line = self::strings((array) $line);

            return ['item' => $line['item'] ?? '', 'n_min' => (int) ($line['n_min'] ?? 1), 'n_max' => (int) ($line['n_max'] ?? 1), 'chance' => (int) ($line['chance'] ?? 100)];
        }, $lines));
    }
}
