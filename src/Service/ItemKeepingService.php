<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Classes\Item;
use Classes\Player;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * The keeping counter: at a building whose type has keeping rules
 * (`keeping_rules`), a player entrusts objects they hold; those objects
 * neither fall nor wear out when the player dies. Each building type sets
 * how many objects it keeps and their price, dearer for each object kept
 * already; taking one back is free. The counter takes what the bank takes.
 * An object stays kept while its owner holds it: given, sold or dropped,
 * it is no longer.
 */
final class ItemKeepingService
{
    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The keeping rules of a building type, or null when it keeps nothing.
     *
     * @return array{label: string, slots: int, price_item: string, price_step: int}|null
     */
    public function rulesFor(string $buildingType): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT label, slots, price_item, price_step FROM keeping_rules WHERE building_type = ?',
            [$buildingType]
        );

        return $row === false ? null : [
            'label' => (string) $row['label'],
            'slots' => (int) $row['slots'],
            'price_item' => (string) $row['price_item'],
            'price_step' => (int) $row['price_step'],
        ];
    }

    /** @return list<int> the exemplars (entity ids) the player keeps and still holds */
    public function keptExemplars(int $playerId): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT k.exemplar_id FROM kept_items k JOIN players e ON e.id = k.exemplar_id AND e.holder_id = k.player_id
             WHERE k.player_id = ? ORDER BY k.kept_at',
            [$playerId]
        ));
    }

    /**
     * Every exemplar the player holds that a counter takes (what the bank
     * takes), worn ones included, in the exchange panes' shape.
     *
     * @return list<array<string, mixed>>
     */
    public function heldExemplars(int $playerId): array
    {
        return array_values(array_filter($this->db->fetchAllAssociative(
            'SELECT it.name, it.type, ' . ItemInstanceService::DISPLAY_NAME . ' AS label, i.item_id, i.id AS instance_id, i.custom_name, e.id AS entity_id
               FROM players e
               JOIN item_instances i ON i.entity_id = e.id
               JOIN items it ON it.id = i.item_id
              WHERE e.holder_id = ? AND i.destroyed = 0
              ORDER BY it.name, i.id',
            [$playerId]
        ), fn (array $row): bool => self::takes((int) $row['item_id'])));
    }

    /** The exemplar (entity id) behind an item instance, or 0 */
    public function exemplarOfInstance(int $instanceId): int
    {
        return (int) $this->db->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instanceId]);
    }

    /**
     * What the next object costs at a counter of these rules, the player keeping $kept already.
     *
     * @param array{label: string, slots: int, price_item: string, price_step: int} $rules
     * @return array{item: string, label: string, n: int}
     */
    public function nextPrice(array $rules, int $kept): array
    {
        $label = $this->db->fetchOne('SELECT label FROM items WHERE name = ?', [$rules['price_item']]);

        return [
            'item' => $rules['price_item'],
            'label' => is_string($label) && $label !== '' ? $label : $rules['price_item'],
            'n' => max(0, $rules['price_step']) * ($kept + 1),
        ];
    }

    /**
     * The player entrusts an exemplar they hold to the counter of $building, and pays.
     *
     * @return string what the player reads
     * @throws InvalidArgumentException why the counter refuses
     */
    public function keep(Player $player, Player $building, int $exemplarId): string
    {
        $rules = $this->rulesOf($building);
        $playerId = (int) $player->id;
        // What the player no longer holds is no longer kept
        $this->db->executeStatement(
            'DELETE k FROM kept_items k JOIN players e ON e.id = k.exemplar_id WHERE k.player_id = ? AND (e.holder_id IS NULL OR e.holder_id <> k.player_id)',
            [$playerId]
        );
        $itemId = (int) $this->db->fetchOne('SELECT item_id FROM item_instances WHERE entity_id = ?', [$exemplarId]);
        if (!self::takes($itemId)) {
            throw new InvalidArgumentException('Cet objet est refusé ici, comme à la banque.');
        }
        $kept = $this->keptExemplars($playerId);
        if (in_array($exemplarId, $kept, true)) {
            throw new InvalidArgumentException('Cet objet est déjà confié.');
        }
        if (count($kept) >= $rules['slots']) {
            throw new InvalidArgumentException('Vous avez déjà confié ' . $rules['slots'] . ' objets : reprenez-en un d\'abord.');
        }
        $price = $this->nextPrice($rules, count($kept));
        $coin = Item::get_item_by_name($price['item']) ?: null;
        if ($price['n'] > 0) {
            $owned = $coin === null ? 0 : $coin->get_n($player, includeInstances: false);
            if ($owned < $price['n']) {
                throw new InvalidArgumentException('Il faut ' . $price['n'] . ' × ' . $price['label'] . ' (vous en avez ' . $owned . ').');
            }
        }

        $this->record($playerId, $exemplarId);
        if ($price['n'] > 0) {
            $coin->add_item($player, -$price['n']);
        }

        return 'Objet confié : vous ne le perdrez pas en mourant.';
    }

    /**
     * The player takes an object back from the counter of $building, for free.
     *
     * @throws InvalidArgumentException why the counter refuses
     */
    public function release(Player $player, Player $building, int $exemplarId): string
    {
        $this->rulesOf($building);
        $this->db->executeStatement('DELETE FROM kept_items WHERE player_id = ? AND exemplar_id = ?', [(int) $player->id, $exemplarId]);

        return 'Objet repris : il peut de nouveau se perdre à votre mort.';
    }

    /** Record an exemplar the player holds as kept; the price is not taken here. */
    public function record(int $playerId, int $exemplarId): void
    {
        $holder = $this->db->fetchOne('SELECT holder_id FROM players WHERE id = ?', [$exemplarId]);
        if ((int) $holder !== $playerId) {
            throw new InvalidArgumentException('Vous ne portez pas cet objet.');
        }
        $this->db->executeStatement(
            'INSERT IGNORE INTO kept_items (player_id, exemplar_id, kept_at) VALUES (?, ?, NOW())',
            [$playerId, $exemplarId]
        );
    }

    /** A counter takes what the bank takes */
    private static function takes(int $itemId): bool
    {
        return (bool) (new Item($itemId))->is_bankable();
    }

    /**
     * @return array{label: string, slots: int, price_item: string, price_step: int}
     * @throws InvalidArgumentException when the building keeps nothing
     */
    private function rulesOf(Player $building): array
    {
        $building->get_data();

        return $this->rulesFor((string) ($building->data->race ?? ''))
            ?? throw new InvalidArgumentException('On ne confie rien ici.');
    }
}
