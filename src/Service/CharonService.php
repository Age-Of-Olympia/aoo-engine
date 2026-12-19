<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Classes\Item;
use Classes\Player;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * The objects a player entrusts to Charon, at his pavilion in the Elysian
 * Fields: they neither fall nor wear out when the player dies. Up to
 * MAX_PLEDGES of them, each dearer than the last (Hades loves mushrooms);
 * taking one back is free. Charon takes what the bank takes. An object
 * stays entrusted while its owner holds it: given, sold or dropped, it is
 * no longer.
 */
final class CharonService
{
    public const PAVILION = 'pavillon_charon';
    public const MAX_PLEDGES = 3;
    public const SETTING_PRICE_ITEM = 'charon_price_item';
    public const SETTING_PRICE_STEP = 'charon_price_step';
    public const DEFAULT_PRICE_ITEM = 'mycelium';
    /** The first object costs this many, the second twice as many, the third three times */
    public const DEFAULT_PRICE_STEP = 10;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return list<int> the exemplars (entity ids) the player entrusted and still holds */
    public function pledgedExemplars(int $playerId): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT c.exemplar_id FROM charon_pledges c JOIN players e ON e.id = c.exemplar_id AND e.holder_id = c.player_id
             WHERE c.player_id = ? ORDER BY c.pledged_at',
            [$playerId]
        ));
    }

    /**
     * Every exemplar the player holds that Charon takes (what the bank
     * takes), worn ones included (the sword they want to keep is in their
     * hand), in the panes' shape.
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

    /** Charon takes what the bank takes */
    private static function takes(int $itemId): bool
    {
        return (new Item($itemId))->is_bankable();
    }

    /** The exemplar (entity id) behind an item instance, or 0 */
    public function exemplarOfInstance(int $instanceId): int
    {
        return (int) $this->db->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instanceId]);
    }

    /** @return array{item: string, label: string, n: int} what the next object costs, the player holding $pledged already */
    public function nextPrice(int $pledged): array
    {
        $settings = new AdminSettingsService();
        $item = $settings->get(self::SETTING_PRICE_ITEM, self::DEFAULT_PRICE_ITEM);
        $label = $this->db->fetchOne('SELECT label FROM items WHERE name = ?', [$item]);

        return [
            'item' => $item,
            'label' => is_string($label) && $label !== '' ? $label : $item,
            'n' => max(0, (int) $settings->get(self::SETTING_PRICE_STEP, (string) self::DEFAULT_PRICE_STEP)) * ($pledged + 1),
        ];
    }

    /**
     * The player entrusts an exemplar they hold and pays its price.
     *
     * @return string what the player reads
     * @throws InvalidArgumentException why Charon refuses
     */
    public function offer(Player $player, int $exemplarId): string
    {
        $this->atPavilion($player);
        $playerId = (int) $player->id;
        // What the player no longer holds is no longer entrusted
        $this->db->executeStatement(
            'DELETE c FROM charon_pledges c JOIN players e ON e.id = c.exemplar_id WHERE c.player_id = ? AND (e.holder_id IS NULL OR e.holder_id <> c.player_id)',
            [$playerId]
        );
        $itemId = (int) $this->db->fetchOne('SELECT item_id FROM item_instances WHERE entity_id = ?', [$exemplarId]);
        if (!self::takes($itemId)) {
            throw new InvalidArgumentException('Charon refuse cet objet, comme la banque le refuse.');
        }
        $pledged = $this->pledgedExemplars($playerId);
        if (in_array($exemplarId, $pledged, true)) {
            throw new InvalidArgumentException('Charon garde déjà cet objet.');
        }
        if (count($pledged) >= self::MAX_PLEDGES) {
            throw new InvalidArgumentException('Charon garde déjà ' . self::MAX_PLEDGES . ' objets pour vous : reprenez-en un d\'abord.');
        }
        $price = $this->nextPrice(count($pledged));
        $coin = Item::get_item_by_name($price['item']) ?: null;
        if ($price['n'] > 0) {
            $owned = $coin === null ? 0 : $coin->get_n($player, includeInstances: false);
            if ($owned < $price['n']) {
                throw new InvalidArgumentException('Charon demande ' . $price['n'] . ' × ' . $price['label'] . ' (vous en avez ' . $owned . ').');
            }
        }

        $this->pledge($playerId, $exemplarId);
        if ($price['n'] > 0) {
            $coin->add_item($player, -$price['n']);
        }

        return 'Charon gardera cet objet : vous ne le perdrez pas en mourant.';
    }

    /**
     * The player takes an object back from Charon, for free.
     *
     * @throws InvalidArgumentException why Charon refuses
     */
    public function release(Player $player, int $exemplarId): string
    {
        $this->atPavilion($player);
        $this->db->executeStatement('DELETE FROM charon_pledges WHERE player_id = ? AND exemplar_id = ?', [(int) $player->id, $exemplarId]);

        return 'Charon vous rend cet objet : il peut de nouveau se perdre à votre mort.';
    }

    /** Record an exemplar the player holds as entrusted; the price is not taken here. */
    public function pledge(int $playerId, int $exemplarId): void
    {
        $holder = $this->db->fetchOne('SELECT holder_id FROM players WHERE id = ?', [$exemplarId]);
        if ((int) $holder !== $playerId) {
            throw new InvalidArgumentException('Vous ne portez pas cet objet.');
        }
        $this->db->executeStatement(
            'INSERT IGNORE INTO charon_pledges (player_id, exemplar_id, pledged_at) VALUES (?, ?, NOW())',
            [$playerId, $exemplarId]
        );
    }

    /** @throws InvalidArgumentException when the player is not at the pavilion, in the Elysian Fields */
    private function atPavilion(Player $player): void
    {
        $player->getCoords();
        $coords = $player->coords;
        if (!(new UnderworldService())->on() || $coords->plan !== plans()->deathPlan() || (int) $coords->z !== UnderworldService::ELYSIUM_LEVEL) {
            throw new InvalidArgumentException('Charon ne reçoit qu\'aux Champs Élysées.');
        }
        if ((new BuildingService())->openBuildingNearby($coords, [self::PAVILION], 1)['open'] === null) {
            throw new InvalidArgumentException('Il faut se tenir au Pavillon de Charon.');
        }
    }
}
