<?php

namespace App\Cooking;

use App\Discovery\Book;
use App\Discovery\Chapter;
use App\Discovery\Discoveries;
use App\Discovery\Page;
use App\Factory\EntityManagerFactory;
use Classes\Player;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** The dishes a cook has found, and the mixes that gave them. */
final class Cookbook implements Chapter
{
    private Connection $db;
    private CookingCatalog $catalog;
    private Discoveries $discoveries;

    /** @var array<string, list<array{name: string, label: string, text: string}>> by race, whose recipes differ */
    private array $menus = [];

    public function __construct(?Connection $db = null, ?CookingCatalog $catalog = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->catalog = $catalog ?? new CookingCatalog($this->db);
        $this->discoveries = new Discoveries($this->db);
    }

    /**
     * The mixes that gave a dish, the first ones found kept.
     *
     * @param array<string, int> $mix item name => count
     * @return bool whether the dish is new to this cook
     */
    public function write(int $playerId, string $dish, array $mix): bool
    {
        ksort($mix);
        $most = $this->catalog->setting(CookingCatalog::MIXES_KEPT);

        return $this->discoveries->record($playerId, Book::Dishes, $dish, static function (array $notes) use ($mix, $most): array {
            $mixes = $notes['mixes'] ?? [];

            return in_array($mix, $mixes, false) || count($mixes) >= $most ? $notes : ['mixes' => [...$mixes, $mix]] + $notes;
        });
    }

    /** @return list<Page> the dishes found, in the order of the menu */
    public function pages(Player $player): array
    {
        $found = $this->discoveries->in((int) $player->id, Book::Dishes);
        $labels = $this->db->fetchAllKeyValue("SELECT i.name, IF(i.label <> '', i.label, i.name) FROM cooking_ingredients ci JOIN items i ON i.id = ci.item_id");

        return array_values(array_map(static fn (array $dish): Page => new Page(
            (string) $dish['label'],
            'img/items/' . $dish['name'] . '_mini.webp',
            (string) $dish['text'],
            array_map(static fn (array $mix): string => implode(', ', array_map(
                static fn (string $item, int $n): string => $n . ' × ' . ucfirst(str_replace('_', ' ', (string) ($labels[$item] ?? $item))),
                array_keys($mix),
                $mix
            )), $found[$dish['name']]->notes['mixes'] ?? [])
        ), array_filter($this->menu($player), static fn (array $dish): bool => isset($found[$dish['name']]))));
    }

    /** How many dishes there are to find for that player, found or not */
    public function size(Player $player): int
    {
        return count($this->menu($player));
    }

    /** @return list<array{name: string, label: string, text: string}> */
    private function menu(Player $player): array
    {
        $player->get_data();
        $race = (string) $player->data->race;
        if (isset($this->menus[$race])) {
            return $this->menus[$race];
        }
        $recipeDishes = array_column(array_column($this->catalog->cookedRecipes($race), 'dish'), 'id');

        return $this->menus[$race] = $this->db->fetchAllAssociative(
            'SELECT i.name, i.label, i.text FROM items i
             LEFT JOIN cooking_dishes d ON d.item_id = i.id
             LEFT JOIN cooking_dish_kinds k ON k.code = d.kind
             LEFT JOIN cooking_bases b ON b.code = d.base
             WHERE d.item_id IS NOT NULL OR i.id IN (?)
             ORDER BY k.position IS NULL, k.position, d.flavour, b.position, d.strength, i.label',
            [$recipeDishes ?: [0]],
            [ArrayParameterType::INTEGER]
        );
    }
}
