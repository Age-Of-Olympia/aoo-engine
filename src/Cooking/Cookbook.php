<?php

namespace App\Cooking;

use App\Factory\EntityManagerFactory;
use Classes\Player;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** The dishes a cook has found, and the mixes that gave them. */
final class Cookbook
{
    private Connection $db;
    private CookingCatalog $catalog;

    public function __construct(?Connection $db = null, ?CookingCatalog $catalog = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->catalog = $catalog ?? new CookingCatalog($this->db);
    }

    /**
     * The mixes that gave a dish, the first ones found kept.
     *
     * @param array<int, int> $mix item id => count
     * @return bool whether the dish is new to this cook
     */
    public function write(int $playerId, int $dishId, array $mix): bool
    {
        ksort($mix);
        $page = $this->db->fetchOne('SELECT mixes FROM players_cookbook WHERE player_id = ? AND item_id = ? FOR UPDATE', [$playerId, $dishId]);
        $mixes = $page === false ? [] : (array) json_decode((string) $page, true);
        if (!in_array($mix, $mixes, false) && count($mixes) < $this->catalog->setting(CookingCatalog::MIXES_KEPT)) {
            $mixes[] = $mix;
        }
        $this->db->executeStatement(
            'INSERT INTO players_cookbook (player_id, item_id, mixes, cooked_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE mixes = VALUES(mixes), cooked_at = VALUES(cooked_at)',
            [$playerId, $dishId, json_encode($mixes), time()]
        );

        return $page === false;
    }

    /**
     * Every dish there is to find; those not cooked yet keep their secret.
     *
     * @return list<array{known: bool, name: string, label: string, text: string, mixes: list<string>}>
     */
    public function pages(Player $player): array
    {
        $player->get_data();
        $recipeDishes = array_column(array_column($this->catalog->cookedRecipes((string) $player->data->race), 'dish'), 'id');
        $rows = $this->db->fetchAllAssociative(
            'SELECT i.name, i.label, i.text, pc.mixes FROM items i
             LEFT JOIN cooking_dishes d ON d.item_id = i.id
             LEFT JOIN cooking_dish_kinds k ON k.code = d.kind
             LEFT JOIN players_cookbook pc ON pc.item_id = i.id AND pc.player_id = ?
             WHERE d.item_id IS NOT NULL OR i.id IN (?)
             ORDER BY k.position IS NULL, k.position, d.flavour, d.strength, i.label',
            [$player->id, $recipeDishes ?: [0]],
            [ParameterType::INTEGER, ArrayParameterType::INTEGER]
        );
        $labels = $this->db->fetchAllKeyValue('SELECT i.id, IF(i.label <> \'\', i.label, i.name) FROM cooking_ingredients ci JOIN items i ON i.id = ci.item_id');

        return array_map(static function (array $row) use ($labels): array {
            $mixes = array_map(static fn (array $mix): string => implode(', ', array_map(
                static fn (int $itemId, int $n): string => $n . ' × ' . ucfirst((string) ($labels[$itemId] ?? '?')),
                array_keys($mix),
                $mix
            )), (array) json_decode((string) $row['mixes'], true));

            return ['known' => $row['mixes'] !== null, 'name' => (string) $row['name'], 'label' => (string) $row['label'],
                'text' => (string) $row['text'], 'mixes' => array_values($mixes)];
        }, $rows);
    }
}
