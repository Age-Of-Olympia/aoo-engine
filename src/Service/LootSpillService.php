<?php

namespace App\Service;

use Classes\Db;
use Classes\Item;
use Classes\Log;
use Classes\Player;

/**
 * Ce qu'une entité laisse tomber en mourant.
 *
 * Extrait de `Player::death()`, où la répartition du butin était mêlée à ce qui
 * ne concerne QUE les personnages : la descente aux enfers, la purge des
 * effets, la remise à zéro des dégâts. Un coffre ne va pas en enfer, mais il
 * répand son contenu — c'est exactement la même chose que mourir, moins le
 * reste.
 *
 * Le geste s'adresse à une ENTITÉ, pas à un joueur : toute ligne `players` qui
 * possède des objets peut les répandre. C'est ce qui permet à un coffre de se
 * casser comme on meurt, au lieu de voir son contenu disparaître avec lui.
 */
final class LootSpillService
{
    private ?LootRulesService $rules = null;

    /**
     * Répand au sol ce que l'entité possède, chaque objet selon sa chance de
     * butin, et journalise la perte.
     *
     * @param bool $holderSurvives a dying character keeps the exemplars the
     *        roll left behind; a broken chest or structure loses them
     * @return string[] libellés de ce qui est tombé ([] = rien)
     */
    public function spill(Player $entity, bool $holderSurvives): array
    {
        // death() loads data first; vanish() does not.
        if (!isset($entity->data)) {
            $entity->get_data();
        }

        $db = new Db();

        $res = $db->exe(
            'SELECT item_id, n, equiped, i.name, i.label, i.lootChance
               FROM players_items AS pi
               INNER JOIN items AS i ON pi.item_id = i.id
              WHERE player_id = ? AND pi.slot = \'\'',
            $entity->id
        );

        $lootList = array();
        $lost = array();

        while ($row = $res->fetch_object()) {

            $loot = new Item($row->item_id, $row);
            $loot->get_data();

            // The partial row above has no data of its own: the label is what players read
            $label = (string) ($row->label ?: $loot->data->name);
            $nbLoot = $this->rollFor((int) $row->n, $this->chanceFor($entity, $loot, $row));

            if ($nbLoot > 0) {
                $entity->drop($loot, $nbLoot);
                $lootList[] = $label . ' x' . $nbLoot;
            }
            // What stays behind dies with a holder that does not survive
            if (!$holderSurvives && (int) $row->n > $nbLoot) {
                $lost[] = $label . ' x' . ((int) $row->n - $nbLoot);
            }
        }

        $lootList = array_merge($lootList, $this->spillFabric($entity, $db));
        $lootList = array_merge($lootList, $this->spillChildren($entity, $holderSurvives, $lost));

        if (count($lootList)) {
            $text = $entity->data->name . ' a perdu des objets: ' . implode(', ', $lootList) . '.';
            Log::put($entity, $entity, $text, type: "loot");
        }

        if ($lost !== []) {
            $this->reportLost($entity, $lootList, $lost);
        }

        return $lootList;
    }

    /**
     * A destroyed holder's people learn what fell and what is gone: its
     * owner in their events, its faction in the journal, the admins in the
     * audit (with the entity ids, to give a shelved exemplar back).
     *
     * @param string[] $fallen
     * @param string[] $lost
     */
    private function reportLost(Player $entity, array $fallen, array $lost): void
    {
        $text = $entity->data->name . ' a été détruit.'
            . ($fallen !== [] ? ' Tombé au sol : ' . implode(', ', $fallen) . '.' : '')
            . ' Perdu : ' . implode(', ', $lost) . '.';

        $ownerId = (int) ($entity->data->owner_id ?? 0);
        if ($ownerId !== 0) {
            $owner = \App\Factory\PlayerFactory::legacy($ownerId);
            Log::put($owner, $owner, $text, type: "loot");
        }
        (new \App\Service\FactionLogService())->add((string) ($entity->data->faction ?? ''), null, $text);
        (new \App\Service\AuditService())->addAuditLog('spill #' . (int) $entity->id . ' : ' . strip_tags($text));
    }

    /**
     * How many of $n units survive the fall, at $chance percent each.
     *
     * @return int units that drop
     */
    private function rollFor(int $n, int $chance): int
    {
        if ($chance >= 100) {
            return $n;
        }

        $dropped = 0;
        for ($i = 0; $i < $n; $i++) {
            if (random_int(1, 100) <= $chance) {
                $dropped++;
            }
        }

        return $dropped;
    }

    /**
     * The walls' materials take the same per-unit roll; what does not drop
     * is dust. The rows go with the fall either way — a broken chest keeps
     * no fabric, a vanished building even less.
     *
     * @return string[] labels of what fell
     */
    private function spillFabric(Player $entity, Db $db): array
    {
        $coordsId = (int) ($entity->data->coords_id ?? 0);

        $res = $db->exe(
            'SELECT f.item_id, f.n, 0 AS equiped, i.name, i.lootChance
               FROM players_items f
               INNER JOIN items i ON i.id = f.item_id
              WHERE f.player_id = ? AND f.slot = ?',
            [$entity->id, \App\Service\FabricService::SLOT]
        );

        $fallen = array();

        while ($row = $res->fetch_object()) {

            /* No get_data() here: on an item without a JSON file it would
             * CACHE one from this partial row (a loot line, not an item
             * definition) and poison every later read. The catalog column
             * is the chance; the row carries the name. */
            $loot = new Item($row->item_id, $row);

            $nbLoot = $this->rollFor((int) $row->n, $this->chanceFor($entity, $loot, $row));

            if ($nbLoot > 0 && $coordsId > 0) {
                GroundLootService::putOnGround((int) $loot->id, $coordsId, $nbLoot);
                $fallen[] = $row->name . ' x' . $nbLoot;
            }
        }

        $db->exe(
            'DELETE FROM players_items WHERE player_id = ? AND slot = ?',
            [$entity->id, \App\Service\FabricService::SLOT]
        );

        return $fallen;
    }

    /**
     * Held entities take the same roll as a stack unit, and the same chance
     * rules — the exemplar keeps its identity when it lands. When the roll
     * fails it stays with a holder that survives (a character), and is lost
     * with one that does not (a chest, a structure).
     *
     * @param string[] $lost what the roll left behind and the holder takes with it
     * @return string[] labels of what fell
     */
    private function spillChildren(Player $entity, bool $holderSurvives, array &$lost): array
    {
        $coordsId = (int) ($entity->data->coords_id ?? 0);

        if ($coordsId === 0) {
            return array();
        }

        $location = new \App\Service\Map\EntityLocationService();
        $fallen = array();

        // What the dead entrusted to a keeping counter stays with them
        $pledged = $holderSurvives ? (new ItemKeepingService())->keptExemplars((int) $entity->id) : [];

        foreach ($this->heldExemplars((int) $entity->id) as $child) {
            if (in_array((int) $child['id'], $pledged, true)) {
                continue;
            }
            $loot = new Item((int) $child['item_id'], (object) $child);
            $loot->get_data();

            if ($this->rollFor(1, $this->chanceFor($entity, $loot, (object) $child)) === 0) {
                if (!$holderSurvives) {
                    $location->shelve((int) $child['id']);
                    $lost[] = $child['label'] . ' (#' . (int) $child['id'] . ')';
                }
                continue;
            }

            $location->dropOnCell((int) $child['id'], $coordsId);
            $fallen[] = $child['label'];
        }

        return $fallen;
    }

    /**
     * What the entity holds, shaped like a `players_items` row so the chance
     * rules read it without knowing it is an exemplar.
     *
     * @return list<array{id: int, item_id: int, n: int, equiped: string, name: string, lootChance: int|null, label: string}>
     */
    private function heldExemplars(int $entityId): array
    {
        $rows = \App\Factory\EntityManagerFactory::getEntityManager()->getConnection()
            ->fetchAllAssociative(
                "SELECT p.id, ii.item_id, 1 AS n,
                        IF(p.slot IN (?, ?, ?), '', p.slot) AS equiped,
                        it.name, it.lootChance,
                        IF(ii.custom_name <> '', ii.custom_name, " . ItemInstanceService::DISPLAY_NAME . ") AS label
                   FROM players p
                   JOIN item_instances ii ON ii.entity_id = p.id
                   JOIN items it ON it.id = ii.item_id
                  WHERE p.holder_id = ?",
                [
                    \App\Service\Map\EntityLocationService::SLOT_CARRIED,
                    \App\Service\Map\EntityLocationService::SLOT_DROPPED,
                    \App\Service\Map\EntityLocationService::SLOT_INSTALLED,
                    $entityId,
                ]
            );

        /** @var list<array{id: int, item_id: int, n: int, equiped: string, name: string, lootChance: int|null, label: string}> */
        return $rows;
    }

    /** The item's own chance (catalog, then its legacy stats), through the admin's loot rules. */
    private function chanceFor(Player $entity, Item $loot, object $row): int
    {
        // Catalog chance: NULL = the default rule, 0 = never drops.
        $itemChance = isset($row->lootChance) ? (int) $row->lootChance : null;

        // Legacy per-item stats (JSON-served items) still win when set.
        if (!empty($loot->data->lootChance)) {
            $itemChance = (int) $loot->data->lootChance;
        }

        return ($this->rules ??= new LootRulesService())
            ->chance($itemChance, (bool) $row->equiped, $entity->id < 0);
    }
}
