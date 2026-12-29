<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use App\Service\Map\EntityLocationService;
use Classes\View;
use Doctrine\DBAL\Connection;
use RuntimeException;

/**
 * The flows in and out of a CONTAINER — a chest, and any entity that
 * holds things. Its contents are its children (players.holder_id) for
 * exemplars and its own stack rows (players_items, bag slot) for the
 * fungible; there is no chest-specific storage, and no reader here
 * asks "is it a chest".
 *
 * Using one asks, in order: it stands on a cell, it is not shut
 * (closureReason — a ruin, a wreck, a turned lock all deny their
 * contents), the actor is one of its people (the household rule), and
 * the actor stands next to it. Every refusal speaks the words the
 * player reads.
 *
 * Stack moves are guarded UPDATEs read by their affected-row count:
 * the giver's row is debited only while it still holds enough, so two
 * hands taking the last unit cannot both walk away with it.
 */
final class ContainerService
{
    /** Within reach: on the container's cell or the one next to it. */
    private const REACH = 1;

    /** What a worn pouch holds: the meat and parts that monsters drop */
    private const IS_GAME = 'it.id IN (SELECT item_id FROM monster_loot)';

    /**
     * Joins keeping only chests standing on a cell: `p` is the entity,
     * `c` its cell, `i` its catalogue item.
     */
    public const STANDING_CHEST_JOIN = "JOIN item_instances ii ON ii.entity_id = p.id AND ii.destroyed = 0
               JOIN items i ON i.id = ii.item_id AND i.lockable = 1
               JOIN coords c ON c.id = p.coords_id AND p.slot = '" . EntityLocationService::SLOT_INSTALLED . "'";

    private Connection $conn;

    /**
     * A standing chest or door, as the asset tables show it.
     *
     * @param array<string, mixed> $row id, name, is_open, x, y, z, plan
     * @return array{id: int, name: string, isOpen: bool, x: int, y: int, z: int, plan: string}
     */
    public static function assetRow(array $row): array
    {
        return [
            'id'     => (int) $row['id'],
            'name'   => (string) $row['name'],
            'isOpen' => (bool) $row['is_open'],
            'x'      => (int) $row['x'],
            'y'      => (int) $row['y'],
            'z'      => (int) $row['z'],
            'plan'   => (string) $row['plan'],
        ];
    }

    /**
     * The chests a player owns in person.
     *
     * @return list<array{id: int, name: string, isOpen: bool, x: int, y: int, z: int, plan: string}>
     */
    public function chestsOwnedBy(int $playerId): array
    {
        return array_map(self::assetRow(...), $this->conn->fetchAllAssociative(
            'SELECT p.id, p.name, p.is_open, c.x, c.y, c.z, c.plan FROM players p ' . self::STANDING_CHEST_JOIN . '
              WHERE p.owner_id = ?
              ORDER BY c.plan, p.name',
            [$playerId]
        ));
    }

    public function __construct(?Connection $conn = null)
    {
        $this->conn = $conn ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * May $actorId use this container here and now? Throws the refusal
     * otherwise. An open chest serves whoever stands beside it, whoever
     * owns it: owning it only lets one shut it (LockService).
     */
    public function assertUsable(int $containerId, int $actorId): void
    {
        $row = $this->conn->fetchAssociative(
            'SELECT p.coords_id FROM players p WHERE p.id = ?',
            [$containerId]
        );
        if ($row === false || $row['coords_id'] === null) {
            throw new RuntimeException('Ce contenant n\'est posé nulle part.');
        }

        // Une porte n'est pas un coffre : seul ce qui peut contenir
        // s'ouvre en contenant — la banque garde sa porte, pas de malle.
        if (!$this->isContainer($containerId)) {
            throw new RuntimeException('Ceci n\'a pas de coffre.');
        }

        $reason = $this->closureReasonOf($containerId);
        if ($reason !== null) {
            throw new RuntimeException('Ce contenant est ' . $reason . '.');
        }

        $actorCoords = $this->conn->fetchAssociative(
            'SELECT c.x, c.y, c.z, c.plan FROM coords c JOIN players p ON p.coords_id = c.id WHERE p.id = ?',
            [$actorId]
        );
        if (
            $actorCoords === false
            || View::get_distance_to_entity($actorCoords, $containerId) > self::REACH
        ) {
            throw new RuntimeException('Approchez-vous pour l\'ouvrir.');
        }
    }

    /** Why this container denies its contents, or null when it serves. */
    public function closureReasonOf(int $containerId): ?string
    {
        return (new BuildingService())->closureReasonOf($containerId);
    }

    /**
     * What it holds: the fungible stacks first, then each exemplar with
     * its own identity — same dual read as a bag.
     *
     * @return array{stacks: array<int, array<string, mixed>>, exemplars: array<int, array<string, mixed>>}
     */
    public function contentsOf(int $containerId): array
    {
        $stacks = $this->conn->fetchAllAssociative(
            "SELECT pi.item_id, it.name, it.type, " . ItemInstanceService::DISPLAY_NAME . " AS label, pi.n
               FROM players_items pi
               JOIN items it ON it.id = pi.item_id
              WHERE pi.player_id = ? AND pi.slot = '' AND pi.equiped = '' AND pi.n > 0
              ORDER BY it.name",
            [$containerId]
        );

        $exemplars = $this->conn->fetchAllAssociative(
            "SELECT it.name, it.type, " . ItemInstanceService::DISPLAY_NAME . " AS label, i.item_id, i.id AS instance_id, i.custom_name, e.id AS entity_id
               FROM players e
               JOIN item_instances i ON i.entity_id = e.id
               JOIN items it ON it.id = i.item_id
              WHERE e.holder_id = ? AND e.slot = '' AND i.destroyed = 0
              ORDER BY it.name, i.id",
            [$containerId]
        );

        return ['stacks' => $stacks, 'exemplars' => $exemplars];
    }

    /** Moves $n units of a stack from the actor's bag into the container. */
    public function depositStack(int $containerId, int $actorId, int $itemId, int $n): void
    {
        $this->assertUsable($containerId, $actorId);

        /* A stack joining an EXISTING line takes no room, the coin
         * never does; a new line asks the capacity. */
        if ($this->stackNeedsRoom($containerId, $itemId)) {
            $this->assertRoomForALine($containerId);
        }

        $this->moveStack($actorId, $containerId, $itemId, $n, 'Vous n\'avez pas cela.');
        (new FactionLogService())->addAboutThing($containerId, $actorId, 'a déposé ' . $n . ' × ' . $this->itemLabel($itemId) . ' dans');
        (new AuditService())->addAuditLog("container #{$containerId}: #{$actorId} y dépose {$n} × item #{$itemId}");
    }

    /** Takes $n units of a stack out of the container, into the bag. */
    public function withdrawStack(int $containerId, int $actorId, int $itemId, int $n): void
    {
        $this->assertUsable($containerId, $actorId);
        if ($this->stackNeedsRoom($actorId, $itemId)) {
            $this->assertRoomForALine($actorId, 'Votre sac est plein.');
        }
        $this->moveStack($containerId, $actorId, $itemId, $n, 'Le contenant n\'a pas cela.');
        (new FactionLogService())->addAboutThing($containerId, $actorId, 'a pris ' . $n . ' × ' . $this->itemLabel($itemId) . ' dans');
        (new AuditService())->addAuditLog("container #{$containerId}: #{$actorId} en retire {$n} × item #{$itemId}");
    }

    /** Puts an exemplar from the actor's bag inside the container. */
    public function depositExemplar(int $containerId, int $actorId, int $instanceId): void
    {
        $this->assertUsable($containerId, $actorId);
        $this->assertRoomForALine($containerId);
        $entityId = $this->entityOfCarriedInstance($instanceId, $actorId, 'Vous ne portez pas cet objet.');

        /* Self-holding and cycles are putInside()'s own refusals. */
        $this->conn->transactional(function (Connection $conn) use ($entityId, $containerId): void {
            (new EntityLocationService($conn))->putInside($entityId, $containerId);
        });
        (new FactionLogService())->addAboutThing($containerId, $actorId, 'a déposé ' . $this->exemplarLabel($instanceId) . ' dans');
        (new AuditService())->addAuditLog("container #{$containerId}: #{$actorId} y dépose l'exemplaire #{$instanceId}");
    }

    /** Takes an exemplar out of the container, into the actor's bag. */
    public function withdrawExemplar(int $containerId, int $actorId, int $instanceId): void
    {
        $this->assertUsable($containerId, $actorId);
        $this->assertRoomForALine($actorId, 'Votre sac est plein.');

        $entityId = $this->conn->fetchOne(
            "SELECT e.id FROM players e
               JOIN item_instances i ON i.entity_id = e.id
              WHERE i.id = ? AND e.holder_id = ? AND e.slot = '' AND i.destroyed = 0",
            [$instanceId, $containerId]
        );
        if ($entityId === false) {
            throw new RuntimeException('Le contenant n\'a pas cet objet.');
        }

        $this->conn->transactional(function (Connection $conn) use ($entityId, $actorId): void {
            (new EntityLocationService($conn))->putInside((int) $entityId, $actorId);
        });
        (new FactionLogService())->addAboutThing($containerId, $actorId, 'a pris ' . $this->exemplarLabel($instanceId) . ' dans');
        (new AuditService())->addAuditLog("container #{$containerId}: #{$actorId} en retire l'exemplaire #{$instanceId}");
    }

    /**
     * Empties the container into the actor's bag — what fits. Composes
     * the unit withdrawals so every guard, journal line and audit entry
     * stays theirs; a full bag skips the line instead of aborting, like
     * the ground sweep: what does not fit stays in the chest.
     *
     * @return array{taken: string[], full: bool}
     */
    public function withdrawAll(int $containerId, int $actorId): array
    {
        $this->assertUsable($containerId, $actorId);

        $taken = [];
        $full = false;
        $contents = $this->contentsOf($containerId);

        foreach ($contents['stacks'] as $row) {
            if ($this->stackNeedsRoom($actorId, (int) $row['item_id']) && !$this->hasRoomForALine($actorId)) {
                $full = true;
                continue;
            }
            $this->withdrawStack($containerId, $actorId, (int) $row['item_id'], (int) $row['n']);
            $taken[] = self::stackLabel($row);
        }

        foreach ($contents['exemplars'] as $row) {
            /* Every exemplar is a new line: once the bag is at its
             * ceiling, none of the remaining ones can enter. */
            if (!$this->hasRoomForALine($actorId)) {
                $full = true;
                break;
            }
            $this->withdrawExemplar($containerId, $actorId, (int) $row['instance_id']);
            $taken[] = self::exemplarEntryLabel($row);
        }

        return ['taken' => $taken, 'full' => $full];
    }

    /**
     * May $actorId look inside from afar (inventory, faction panel)? Only
     * the chest's people: its owner, or a member of its faction whose rank
     * carries useChest. A public chest is seen from beside it only.
     */
    public function mayOversee(int $containerId, int $actorId): bool
    {
        $thing = $this->conn->fetchAssociative('SELECT owner_id, faction FROM players WHERE id = ?', [$containerId]);
        if ($thing === false || ($thing['owner_id'] === null && (string) $thing['faction'] === '')) {
            return false;
        }

        $lock = new LockService();

        return $lock->mayActOn($containerId, $actorId) && $lock->rankRefusal($containerId, $actorId) === null;
    }

    /** One guarded stack move: both ends, or neither. */
    private function moveStack(int $fromId, int $toId, int $itemId, int $n, string $refusal): void
    {
        if ($n <= 0) {
            throw new RuntimeException('Rien à déplacer.');
        }

        $this->conn->transactional(function (Connection $conn) use ($fromId, $toId, $itemId, $n, $refusal): void {
            $stacks = new ItemStackService($conn);
            if (!$stacks->take($fromId, $itemId, $n)) {
                throw new RuntimeException($refusal);
            }
            $stacks->put($toId, $itemId, $n);
        });
    }

    /** The coin: it counts for no line, in a bag or in a chest. */

    /**
     * The capacity in content LINES — one rule for every holder: an
     * OBJECT container reads its item type (`items.capacity`, NULL =
     * unlimited); everything else reads its race (`races.capacity`,
     * 0 = unlimited) — which is how a CHARACTER's bag gets its lines.
     */
    public function capacityOf(int $containerId): ?int
    {
        $row = $this->conn->fetchAssociative(
            'SELECT it.capacity AS item_capacity, i.id AS instance_id, r.capacity AS race_capacity
               FROM players p
               LEFT JOIN item_instances i ON i.entity_id = p.id
               LEFT JOIN items it ON it.id = i.item_id
               LEFT JOIN races r ON CONVERT(r.name USING utf8mb4) = CONVERT(p.race USING utf8mb4)
              WHERE p.id = ?',
            [$containerId]
        );
        if ($row === false) {
            return null;
        }

        if ($row['instance_id'] !== null) {
            return $row['item_capacity'] === null ? null : (int) $row['item_capacity'];
        }

        // A race without a bag stays unlimited whatever the bearer wears;
        // otherwise the `sac` carac (equipment and effects included) is
        // the ceiling, never below zero lines.
        if ((int) ($row['race_capacity'] ?? 0) <= 0) {
            return null;
        }

        $bearer = \App\Factory\PlayerFactory::legacy($containerId);
        $bearer->get_caracs();

        return max(0, (int) ($bearer->caracs->sac ?? $row['race_capacity']));
    }

    /**
     * Ce qui PEUT contenir : un exemplaire d'objet posé (le coffre — sa
     * capacité vient de l'objet), ou une entité dont le TYPE donne des
     * lignes (races.capacity > 0 : la tour de garde et son sac). Un
     * édifice à capacité nulle (banque, échoppe, atelier, porte) a une
     * PORTE mais pas de coffre : la fermeture reste, le contenant non —
     * le 0 « illimité » de capacityOf est le sac des PERSONNAGES, il ne
     * fait pas d'un comptoir une malle publique.
     */
    public function isContainer(int $containerId): bool
    {
        $row = $this->conn->fetchAssociative(
            'SELECT i.id AS instance_id, r.capacity AS race_capacity
               FROM players p
               LEFT JOIN item_instances i ON i.entity_id = p.id
               LEFT JOIN races r ON CONVERT(r.name USING utf8mb4) = CONVERT(p.race USING utf8mb4)
              WHERE p.id = ?',
            [$containerId]
        );
        if ($row === false) {
            return false;
        }

        return $row['instance_id'] !== null || (int) ($row['race_capacity'] ?? 0) > 0;
    }

    /**
     * How many lines a holder carries — the coin and what is equipped
     * count for nothing, exactly what capacityOf() limits. What monsters
     * drop fills the worn pouch first; only the overflow takes bag lines.
     */
    public function lineCountOf(int $holderId): int
    {
        $exemplars = (int) $this->conn->fetchOne(
            "SELECT COUNT(*) FROM players e
               JOIN item_instances ii ON ii.entity_id = e.id
              WHERE e.holder_id = ? AND e.slot = '' AND ii.destroyed = 0",
            [$holderId]
        );
        [$ordinary, $game] = $this->stackLines($holderId);

        return $exemplars + $ordinary + max(0, $game - $this->pouchLines($holderId));
    }

    /** @return array{int, int} the holder's ordinary stacks, then its stacks of what monsters drop */
    private function stackLines(int $holderId): array
    {
        $row = $this->conn->fetchNumeric(
            'SELECT COALESCE(SUM(NOT ' . self::IS_GAME . '), 0), COALESCE(SUM(' . self::IS_GAME . "), 0)
               FROM players_items pi JOIN items it ON it.id = pi.item_id
              WHERE pi.player_id = ? AND pi.slot = '' AND pi.equiped = '' AND pi.n > 0 AND it.name <> ?",
            [$holderId, GoldService::ITEM]
        );

        return $row === false ? [0, 0] : [(int) $row[0], (int) $row[1]];
    }

    /** Lines the worn items keep for what monsters drop: their `items.capacity`. */
    private function pouchLines(int $holderId): int
    {
        return (int) $this->conn->fetchOne(
            "SELECT COALESCE(SUM(it.capacity), 0) FROM items it WHERE it.capacity > 0 AND it.emplacement <> '' AND (
                EXISTS (SELECT 1 FROM players_items pi WHERE pi.item_id = it.id AND pi.player_id = ? AND pi.equiped <> '')
                OR EXISTS (SELECT 1 FROM players e JOIN item_instances ii ON ii.entity_id = e.id
                    WHERE ii.item_id = it.id AND e.holder_id = ? AND e.slot = it.emplacement AND ii.destroyed = 0))",
            [$holderId, $holderId]
        );
    }

    /** @return array{used: int, lines: int}|null how full the worn pouch is; null without one */
    public function pouchGauge(int $holderId): ?array
    {
        $lines = $this->pouchLines($holderId);

        return $lines === 0 ? null : ['used' => min($lines, $this->stackLines($holderId)[1]), 'lines' => $lines];
    }

    /** May one more line enter — or is the holder at its ceiling? */
    public function hasRoomForALine(int $holderId): bool
    {
        $capacity = $this->capacityOf($holderId);

        return $capacity === null || $this->lineCountOf($holderId) < $capacity;
    }

    /**
     * Would this stack need a NEW line in that holder's bag? The coin
     * never does, nor does a stack joining its existing line or going into the pouch.
     */
    public function stackNeedsRoom(int $holderId, int $itemId): bool
    {
        return $this->newLinesFor($holderId, [$itemId]) > 0;
    }

    /**
     * Bag lines these stacks would add together.
     *
     * @param list<int> $itemIds
     */
    public function newLinesFor(int $holderId, array $itemIds): int
    {
        return $this->linesChangedBy($holderId, $itemIds, arriving: true);
    }

    /**
     * Bag lines these stacks would leave free if they all went away.
     *
     * @param list<int> $itemIds
     */
    public function linesFreedBy(int $holderId, array $itemIds): int
    {
        return $this->linesChangedBy($holderId, $itemIds, arriving: false);
    }

    /** @param list<int> $itemIds */
    private function linesChangedBy(int $holderId, array $itemIds, bool $arriving): int
    {
        if ($itemIds === []) {
            return 0;
        }
        $row = $this->conn->fetchNumeric(
            'SELECT COALESCE(SUM(NOT ' . self::IS_GAME . '), 0), COALESCE(SUM(' . self::IS_GAME . "), 0)
               FROM items it
              WHERE it.id IN (?) AND it.name <> ? AND " . ($arriving ? 'NOT ' : '') . "EXISTS (
                SELECT 1 FROM players_items pi WHERE pi.player_id = ? AND pi.item_id = it.id AND pi.slot = '' AND pi.equiped = '')",
            [$itemIds, GoldService::ITEM, $holderId],
            [\Doctrine\DBAL\ArrayParameterType::INTEGER, \Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER]
        );
        [$ordinary, $game] = $row === false ? [0, 0] : [(int) $row[0], (int) $row[1]];
        if ($game === 0) {
            return $ordinary;
        }
        $pouch = $this->pouchLines($holderId);
        $before = $this->stackLines($holderId)[1];
        $after = $before + ($arriving ? $game : -$game);

        return $ordinary + abs(max(0, $after - $pouch) - max(0, $before - $pouch));
    }

    /**
     * Count distinct refund items that would add a new line to the holder's bag.
     *
     * @param list<string> $itemNames
     */
    public function newStackLineCount(int $holderId, array $itemNames): int
    {
        if ($itemNames === []) {
            return 0;
        }

        return $this->newLinesFor($holderId, array_map('intval', $this->conn->fetchFirstColumn(
            'SELECT id FROM items WHERE name IN (?)',
            [$itemNames],
            [\Doctrine\DBAL\ArrayParameterType::STRING]
        )));
    }

    /** Would unequipping this worn item take a bag line? Not an intact exemplar that rejoins its pile. */
    public function unequipNeedsLine(int $holderId, int $itemId, ?int $instanceId): bool
    {
        return $this->stackNeedsRoom($holderId, $itemId)
            || ($instanceId !== null && !(new ItemInstanceService())->isIntact($instanceId));
    }

    /**
     * Bag lines the items worn in these slots would take if unequipped.
     * Read from the slots, not from the worn list: two copies of one item share a list entry.
     *
     * @param list<string> $slots
     */
    public function linesToUnequip(int $holderId, array $slots): int
    {
        if ($slots === []) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($slots), '?'));
        $lines = 0;

        foreach ($this->conn->fetchFirstColumn(
            "SELECT item_id FROM players_items WHERE player_id = ? AND equiped IN ($in)",
            array_merge([$holderId], $slots)
        ) as $itemId) {
            $lines += (int) $this->unequipNeedsLine($holderId, (int) $itemId, null);
        }
        foreach ($this->conn->fetchAllAssociative(
            "SELECT i.id, i.item_id FROM players e JOIN item_instances i ON i.entity_id = e.id
              WHERE e.holder_id = ? AND e.slot IN ($in)",
            array_merge([$holderId], $slots)
        ) as $row) {
            $lines += (int) $this->unequipNeedsLine($holderId, (int) $row['item_id'], (int) $row['id']);
        }

        return $lines;
    }

    /** One more line must fit — a stack line or an exemplar, one each. */
    private function assertRoomForALine(int $holderId, string $refusal = 'Le contenant est plein.'): void
    {
        if (!$this->hasRoomForALine($holderId)) {
            throw new RuntimeException($refusal);
        }
    }

    /** One content line's label — a stack: « Bois ×3 ». */
    public static function stackLabel(array $row): string
    {
        return ucfirst((string) ($row['label'] ?? $row['name'])) . ' ×' . (int) $row['n'];
    }

    /** One content line's label — an exemplar: its own name if christened. */
    public static function exemplarEntryLabel(array $row): string
    {
        return (string) ($row['custom_name'] ?? '') !== ''
            ? '« ' . $row['custom_name'] . ' »'
            : ucfirst((string) ($row['label'] ?? $row['name']));
    }

    /** The item's display name, for a journal line. */
    private function itemLabel(int $itemId): string
    {
        return ucfirst((string) $this->conn->fetchOne('SELECT name FROM items WHERE id = ?', [$itemId]));
    }

    /** The exemplar's name — its own if christened, its type's otherwise. */
    private function exemplarLabel(int $instanceId): string
    {
        $row = $this->conn->fetchAssociative(
            'SELECT i.custom_name, ' . ItemInstanceService::DISPLAY_NAME . ' AS name FROM item_instances i JOIN items it ON it.id = i.item_id WHERE i.id = ?',
            [$instanceId]
        );
        if ($row === false) {
            return 'un objet';
        }

        return (string) $row['custom_name'] !== ''
            ? '« ' . $row['custom_name'] . ' »'
            : ucfirst((string) ($row['label'] ?? $row['name']));
    }

    /**
     * The entity id of an instance the actor carries in the BAG — not
     * equipped, not banked, not destroyed. Throws $refusal otherwise.
     */
    private function entityOfCarriedInstance(int $instanceId, int $actorId, string $refusal): int
    {
        $entityId = $this->conn->fetchOne(
            "SELECT e.id FROM players e
               JOIN item_instances i ON i.entity_id = e.id
              WHERE i.id = ? AND e.holder_id = ? AND e.slot = '' AND i.destroyed = 0",
            [$instanceId, $actorId]
        );
        if ($entityId === false) {
            throw new RuntimeException($refusal);
        }

        return (int) $entityId;
    }
}
