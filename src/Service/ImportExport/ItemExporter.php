<?php

namespace App\Service\ImportExport;

use App\Interface\ObjectExporterInterface;
use App\Factory\EntityManagerFactory;
use App\Service\ItemEffectService;
use App\Service\ItemStatsSeeder;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Exporte le catalogue d'objets en payloads à clé naturelle (`name`).
 * Le payload porte tout ce que l'éditeur admin gère : flags, usure,
 * stats (colonnes JSON→DB), listes munitions/addEffects/forbid et le
 * fourre-tout extra — reservi verbatim, la garantie sans-perte suit
 * l'objet dans le bundle.
 */
final class ItemExporter implements ObjectExporterInterface
{
    private ?Connection $connection;

    public function __construct(?Connection $connection = null)
    {
        // Lazy : l'instanciation ne doit pas ouvrir de connexion DB.
        $this->connection = $connection;
    }

    public function objectType(): string
    {
        return 'item';
    }

    public function exportAll(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM items ORDER BY name');

        return array_map(fn (array $row): array => $this->toArray((object) $row), $rows);
    }

    public function exportOne(string $name): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM items WHERE name = ?', [$name]);
        if ($row === false) {
            throw new InvalidArgumentException("Objet inconnu : « {$name} ».");
        }

        return $this->toArray((object) $row);
    }

    /**
     * @param object $entity stdClass row of the items table
     * @return array<string, mixed>
     */
    public function toArray(object $entity): array
    {
        if (!isset($entity->name)) {
            throw new InvalidArgumentException('ItemExporter::toArray attend une ligne items.');
        }

        $payload = [
            'name' => (string) $entity->name,
            'label' => (string) ($entity->label ?? ''),
            'private' => (int) $entity->private,
            'vorpal' => (int) $entity->vorpal,
            'cursed' => (int) $entity->cursed,
            'spell' => (string) ($entity->spell ?? ''),
            'is_deprecated' => (int) $entity->is_deprecated,
            'is_bankable' => (int) $entity->is_bankable,
            'fragile' => (int) ($entity->fragile ?? 0),
            'exotique' => (string) ($entity->exotique ?? ''),
            'wear_triggers' => (string) ($entity->wear_triggers ?? ''),
            'wear_profile' => (string) ($entity->wear_profile ?? ''),
            'wear_rate' => (int) ($entity->wear_rate ?? 0),
            'durability_max' => (int) ($entity->durability_max ?? 100),
            'capacity' => isset($entity->capacity) ? (int) $entity->capacity : null,
            'holds' => (string) ($entity->holds ?? ''),
            'off_limit' => (int) ($entity->off_limit ?? 0),
            'stats_in_db' => (int) ($entity->stats_in_db ?? 0),
        ];

        foreach (ItemStatsSeeder::SCALAR_KEYS as $key) {
            $payload[$key] = match (true) {
                is_numeric($entity->$key ?? null) => $entity->$key + 0,
                in_array($key, ItemStatsSeeder::NULLABLE_KEYS, true) => null,
                default => (string) ($entity->$key ?? ''),
            };
        }

        foreach (['munitions' => 'munitions', 'forbid' => 'forbid', 'extra' => 'extra'] as $column => $key) {
            $payload[$key] = !empty($entity->$column) ? json_decode((string) $entity->$column, true) : null;
        }

        $payload['strikeEffects'] = array_map(
            static fn (object $row): array => (array) $row,
            (new ItemEffectService($this->connection()))->listForItems([(int) $entity->id])
        );

        // Placed storage mends by its item's name: both recipes travel with it.
        $payload['repair'] = (new \App\Service\TypeRepairService($this->connection()))->recipesOf((string) $entity->name);

        return $payload;
    }

    private function connection(): Connection
    {
        return $this->connection ??= EntityManagerFactory::getEntityManager()->getConnection();
    }
}
