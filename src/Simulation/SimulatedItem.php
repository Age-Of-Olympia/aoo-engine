<?php

namespace App\Simulation;

use Classes\Item;

/**
 * DB-free stand-in for an equipped Classes\Item, backing a SimulatedPlayer's
 * emplacements. It IS a Classes\Item (so it satisfies the Item typehints the
 * combat code requires, e.g. Player::getMunition) but skips the DB constructor
 * and no-ops every mutation, so a simulation breaks/consumes nothing.
 */
class SimulatedItem extends Item
{
    public function __construct(string $subtype, string $name)
    {
        // Deliberately NOT calling parent::__construct() — it loads the item from the DB.
        $this->id = 0;
        $this->data = (object) ['subtype' => $subtype, 'name' => $name, 'addEffects' => []];
        $this->row = (object) ['name' => $name];
    }

    /**
     * Build from a real item's data (a datas/items entry) so the combat code
     * reads the same fields it would for the equipped item — notably spellMalus
     * (AntiSpell) and subtype (Dodge). Keeps the base shape and overlays
     * everything the item defines.
     *
     * @param object|array<string, mixed> $data
     */
    public static function fromData(object|array $data): self
    {
        $data = (object) $data;
        $item = new self((string) ($data->subtype ?? ''), (string) ($data->name ?? ''));
        foreach ((array) $data as $key => $value) {
            $item->data->{$key} = $value;
            $item->row->{$key} = $value;
        }
        if (!isset($item->data->addEffects)) {
            $item->data->addEffects = [];
        }

        return $item;
    }

    public function get_data()
    {
        return $this->data;
    }

    public function getItemEffects(): array
    {
        $rows = [];
        foreach ((array) $this->data->addEffects as $entry) {
            $entry = (object) $entry;
            $rows[] = (object) [
                'name' => (string) ($entry->name ?? ''),
                'duration' => (int) ($entry->duration ?? 1),
                'value' => (int) ($entry->value ?? 1),
                'outcome' => (string) ($entry->outcome ?? 'hit'),
                'target' => (string) ($entry->target ?? 'target'),
                'degressive' => (bool) ($entry->degressive ?? false),
            ];
        }

        return $rows;
    }

    public function is_crafted_with($ingredients)
    {
        return false;
    }

    public function add_item($player, int $n, bool $bank = false): bool
    {
        return true;
    }

    public function get_recipe(bool $deprecated = false): array
    {
        return [];
    }
}
