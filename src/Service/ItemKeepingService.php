<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use App\Service\Map\EntityLocationService;
use Classes\Item;
use Classes\Player;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * The keeping counter of a building type with keeping rules
 * (`keeping_rules`), in one of two modes:
 * - register: the player keeps the object; registered, it neither falls
 *   nor wears out when they die, as long as they hold it;
 * - deposit: the object leaves the player's bag and the building holds it,
 *   to be taken back at that building.
 * Each type sets how many objects, the currency, the price of the first
 * (the n-th costs n times more) and the price to unregister or take back
 * (0: free). The counter takes what the bank takes, equipment only when
 * the type says so.
 */
final class ItemKeepingService
{
    public const REGISTER = 'register';
    public const DEPOSIT = 'deposit';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The keeping rules of a building type, or null when it keeps nothing.
     *
     * @return array{mode: string, label: string, slots: int, price_item: string, price_step: int, release_price: int, equipment_only: bool}|null
     */
    public function rulesFor(string $buildingType): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT mode, label, slots, price_item, price_step, release_price, equipment_only FROM keeping_rules WHERE building_type = ?',
            [$buildingType]
        );

        return $row === false ? null : [
            'mode' => (string) $row['mode'] === self::DEPOSIT ? self::DEPOSIT : self::REGISTER,
            'label' => (string) $row['label'],
            'slots' => (int) $row['slots'],
            'price_item' => (string) $row['price_item'],
            'price_step' => (int) $row['price_step'],
            'release_price' => (int) $row['release_price'],
            'equipment_only' => (bool) $row['equipment_only'],
        ];
    }

    /**
     * Set the keeping rules of a building type, or remove them (null): the type then keeps nothing.
     *
     * @param array{mode: string, label: string, slots: int, price_item: string, price_step: int, release_price: int, equipment_only: bool}|null $rules
     * @throws InvalidArgumentException on an unknown mode or currency
     */
    public function saveRules(string $buildingType, ?array $rules): void
    {
        if ($rules === null) {
            $this->db->executeStatement('DELETE FROM keeping_rules WHERE building_type = ?', [$buildingType]);

            return;
        }
        if (!in_array($rules['mode'], [self::REGISTER, self::DEPOSIT], true)) {
            throw new InvalidArgumentException('Mode de consigne inconnu : ' . $rules['mode'] . '.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM items WHERE name = ?', [$rules['price_item']]) === false) {
            throw new InvalidArgumentException('Monnaie inconnue : ' . $rules['price_item'] . '.');
        }
        $this->db->executeStatement(
            'INSERT INTO keeping_rules (building_type, mode, label, slots, price_item, price_step, release_price, equipment_only) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE mode = VALUES(mode), label = VALUES(label), slots = VALUES(slots), price_item = VALUES(price_item),
                price_step = VALUES(price_step), release_price = VALUES(release_price), equipment_only = VALUES(equipment_only)',
            [$buildingType, $rules['mode'], trim($rules['label']), max(1, $rules['slots']), $rules['price_item'], max(0, $rules['price_step']), max(0, $rules['release_price']),
                (int) $rules['equipment_only']]
        );
    }

    /** @return list<int> the exemplars (entity ids) the player registered and still holds: they survive the player's death */
    public function keptExemplars(int $playerId): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT k.exemplar_id FROM kept_items k JOIN players e ON e.id = k.exemplar_id AND e.holder_id = k.player_id
             WHERE k.player_id = ? AND k.building_id IS NULL ORDER BY k.kept_at',
            [$playerId]
        ));
    }

    /** @return list<int> the exemplars (entity ids) the player deposited at this building */
    public function depositedExemplars(int $playerId, int $buildingId): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT k.exemplar_id FROM kept_items k JOIN players e ON e.id = k.exemplar_id AND e.holder_id = k.building_id
             WHERE k.player_id = ? AND k.building_id = ? ORDER BY k.kept_at',
            [$playerId, $buildingId]
        ));
    }

    /**
     * Registered exemplars the player holds, by item instance, with the label
     * of the counter that registered them: the mark the inventory and the
     * equipment show. Only the player's own, so a viewer never sees another's.
     *
     * @return array<int, string> instance id => counter label
     */
    public function keptMarks(int $playerId): array
    {
        $marks = $this->db->fetchAllKeyValue(
            "SELECT i.id, COALESCE(NULLIF(r.label, ''), 'Enregistré')
               FROM kept_items k
               JOIN players e ON e.id = k.exemplar_id AND e.holder_id = k.player_id
               JOIN item_instances i ON i.entity_id = k.exemplar_id
               LEFT JOIN keeping_rules r ON r.building_type = k.building_type
              WHERE k.player_id = ? AND k.building_id IS NULL",
            [$playerId]
        );

        return array_map('strval', $marks);
    }

    /**
     * The exemplars a player may hand over, in the exchange panes' shape:
     * what these rules take, worn ones included for a registration (the
     * sword they want to keep is in their hand), only the bag's for a deposit.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * @param array{mode: string, equipment_only: bool} $rules
     * @return list<array<string, mixed>>
     */
    public function heldExemplars(int $playerId, array $rules): array
    {
        return $this->exemplarsHeldBy($playerId, $rules['mode'] === self::DEPOSIT, $rules);
    }

    /**
     * What the player registered and still holds, in the exchange panes' shape;
     * unfiltered, so an object stays in sight to unregister if the rules changed.
     *
     * @return list<array<string, mixed>>
     */
    public function registeredRows(int $playerId): array
    {
        $ids = $this->keptExemplars($playerId);

        return array_values(array_filter($this->exemplarsHeldBy($playerId, false, null), fn (array $row): bool => in_array((int) $row['entity_id'], $ids, true)));
    }

    /**
     * What the player deposited at this building, in the exchange panes' shape.
     *
     * @return list<array<string, mixed>>
     */
    public function depositedRows(int $playerId, int $buildingId): array
    {
        $ids = $this->depositedExemplars($playerId, $buildingId);

        // Unfiltered: what was left here stays in sight even if the rules changed since
        return array_values(array_filter($this->exemplarsHeldBy($buildingId, false, null), fn (array $row): bool => in_array((int) $row['entity_id'], $ids, true)));
    }

    /** The exemplar (entity id) behind an item instance, or 0 */
    public function exemplarOfInstance(int $instanceId): int
    {
        return (int) $this->db->fetchOne('SELECT entity_id FROM item_instances WHERE id = ?', [$instanceId]);
    }

    /**
     * What the next object costs at a counter of these rules, the player keeping $kept already.
     *
     * @param array{mode: string, label: string, slots: int, price_item: string, price_step: int, release_price: int, equipment_only: bool} $rules
     * @return array{item: string, label: string, n: int}
     */
    public function nextPrice(array $rules, int $kept): array
    {
        return $this->price($rules['price_item'], max(0, $rules['price_step']) * ($kept + 1));
    }

    /**
     * What unregistering or taking back an object costs at a counter of these rules.
     *
     * @param array{mode: string, label: string, slots: int, price_item: string, price_step: int, release_price: int, equipment_only: bool} $rules
     * @return array{item: string, label: string, n: int}
     */
    public function releasePrice(array $rules): array
    {
        return $this->price($rules['price_item'], max(0, $rules['release_price']));
    }

    /**
     * The player registers or deposits an exemplar at the counter of $building, and pays.
     *
     * @return string what the player reads
     * @throws InvalidArgumentException why the counter refuses
     */
    public function keep(Player $player, Player $building, int $exemplarId): string
    {
        $rules = $this->rulesOf($building);
        $playerId = (int) $player->id;
        $deposit = $rules['mode'] === self::DEPOSIT;
        // A registered object the player no longer holds is no longer registered
        $this->db->executeStatement(
            'DELETE k FROM kept_items k JOIN players e ON e.id = k.exemplar_id
             WHERE k.player_id = ? AND k.building_id IS NULL AND (e.holder_id IS NULL OR e.holder_id <> k.player_id)',
            [$playerId]
        );
        $itemId = (int) $this->db->fetchOne('SELECT item_id FROM item_instances WHERE entity_id = ?', [$exemplarId]);
        if (!self::takes($itemId, $rules)) {
            throw new InvalidArgumentException($rules['equipment_only']
                ? 'Seul l\'équipement que la banque accepte est pris ici.'
                : 'Cet objet est refusé ici, comme à la banque.');
        }
        $held = $this->db->fetchAssociative('SELECT holder_id, slot FROM players WHERE id = ?', [$exemplarId]);
        if ($held === false || (int) $held['holder_id'] !== $playerId || ($deposit && (string) $held['slot'] !== EntityLocationService::SLOT_CARRIED)) {
            throw new InvalidArgumentException($deposit ? 'Cet objet n\'est pas dans votre sac.' : 'Vous ne portez pas cet objet.');
        }
        $kept = $deposit ? $this->depositedExemplars($playerId, (int) $building->id) : $this->keptExemplars($playerId);
        if (in_array($exemplarId, $kept, true)) {
            throw new InvalidArgumentException('Cet objet est déjà enregistré.');
        }
        if (count($kept) >= $rules['slots']) {
            throw new InvalidArgumentException($deposit
                ? 'Vous avez déjà déposé ' . $rules['slots'] . ' objets ici : reprenez-en un d\'abord.'
                : 'Vous avez déjà enregistré ' . $rules['slots'] . ' objets : désenregistrez-en un d\'abord.');
        }

        $this->pay($player, $this->nextPrice($rules, count($kept)), function () use ($playerId, $exemplarId, $deposit, $building): void {
            $this->db->executeStatement(
                'INSERT IGNORE INTO kept_items (player_id, exemplar_id, kept_at, building_id, building_type) VALUES (?, ?, NOW(), ?, ?)',
                [$playerId, $exemplarId, $deposit ? (int) $building->id : null, (string) $building->data->race]
            );
            if ($deposit) {
                (new EntityLocationService($this->db))->putInside($exemplarId, (int) $building->id);
            }
        });

        return $deposit ? 'Objet déposé : il vous attend ici.' : 'Objet enregistré : vous ne le perdrez pas en mourant.';
    }

    /**
     * The player unregisters an object, or takes back a deposited one, at the counter of $building, and pays.
     *
     * @throws InvalidArgumentException why the counter refuses
     */
    public function release(Player $player, Player $building, int $exemplarId): string
    {
        $rules = $this->rulesOf($building);
        $playerId = (int) $player->id;
        $deposit = $rules['mode'] === self::DEPOSIT;
        $kept = $deposit ? $this->depositedExemplars($playerId, (int) $building->id) : $this->keptExemplars($playerId);
        if (!in_array($exemplarId, $kept, true)) {
            throw new InvalidArgumentException($deposit ? 'Vous n\'avez pas déposé cet objet ici.' : 'Cet objet n\'est pas enregistré.');
        }
        $this->pay($player, $this->releasePrice($rules), function () use ($playerId, $exemplarId, $deposit): void {
            if ($deposit) {
                (new EntityLocationService($this->db))->putInside($exemplarId, $playerId);
            }
            $this->db->executeStatement('DELETE FROM kept_items WHERE player_id = ? AND exemplar_id = ?', [$playerId, $exemplarId]);
        });

        return $deposit ? 'Objet repris : il est de nouveau dans votre sac.' : 'Objet désenregistré : il peut de nouveau se perdre à votre mort.';
    }

    /** Record an exemplar the player holds as registered; the price is not taken here. */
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

    /**
     * @param ?array{equipment_only: bool} $rules null: every exemplar, unfiltered
     * @return list<array<string, mixed>>
     */
    private function exemplarsHeldBy(int $holderId, bool $bagOnly, ?array $rules): array
    {
        return array_values(array_filter($this->db->fetchAllAssociative(
            'SELECT it.name, it.type, ' . ItemInstanceService::DISPLAY_NAME . ' AS label, i.item_id, i.id AS instance_id, i.custom_name, e.id AS entity_id
               FROM players e
               JOIN item_instances i ON i.entity_id = e.id
               JOIN items it ON it.id = i.item_id
              WHERE e.holder_id = ? AND i.destroyed = 0' . ($bagOnly ? ' AND e.slot = ?' : '') . '
              ORDER BY it.name, i.id',
            $bagOnly ? [$holderId, EntityLocationService::SLOT_CARRIED] : [$holderId]
        ), fn (array $row): bool => $rules === null || self::takes((int) $row['item_id'], $rules)));
    }

    /**
     * Take the price from the player, then do the deed; refused when they cannot pay.
     *
     * @param array{item: string, label: string, n: int} $price
     * @throws InvalidArgumentException when the player cannot pay
     */
    private function pay(Player $player, array $price, callable $deed): void
    {
        $coin = $price['n'] > 0 ? (Item::get_item_by_name($price['item']) ?: null) : null;
        if ($price['n'] > 0) {
            $owned = $coin === null ? 0 : $coin->get_n($player, includeInstances: false);
            if ($owned < $price['n']) {
                throw new InvalidArgumentException('Il faut ' . $price['n'] . ' × ' . $price['label'] . ' (vous en avez ' . $owned . ').');
            }
        }
        $deed();
        if ($coin !== null) {
            $coin->add_item($player, -$price['n']);
        }
    }

    /** @return array{item: string, label: string, n: int} */
    private function price(string $item, int $n): array
    {
        $label = $this->db->fetchOne('SELECT label FROM items WHERE name = ?', [$item]);

        return ['item' => $item, 'label' => is_string($label) && $label !== '' ? $label : $item, 'n' => $n];
    }

    /**
     * A counter takes what the bank takes; equipment only, when its rules say
     * so: what the game would offer to equip (InventoryService::useKind).
     *
     * @param array{equipment_only: bool} $rules
     */
    private static function takes(int $itemId, array $rules): bool
    {
        $item = new Item($itemId);
        if (!$item->is_bankable()) {
            return false;
        }
        if (!$rules['equipment_only']) {
            return true;
        }
        $item->get_data();

        return InventoryService::useKind($item) === InventoryService::USE_EQUIP;
    }

    /**
     * @return array{mode: string, label: string, slots: int, price_item: string, price_step: int, release_price: int, equipment_only: bool}
     * @throws InvalidArgumentException when the building keeps nothing
     */
    private function rulesOf(Player $building): array
    {
        $building->get_data();

        return $this->rulesFor((string) ($building->data->race ?? ''))
            ?? throw new InvalidArgumentException('On ne confie rien ici.');
    }
}
