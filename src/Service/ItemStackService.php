<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * The stacks somebody carries or a chest holds (`players_items`, no slot).
 * Call it inside a transaction when several stacks must move together.
 */
final class ItemStackService
{
    private Connection $conn;

    public function __construct(?Connection $conn = null)
    {
        $this->conn = $conn ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Take $n out of a stack. The row is debited only while it still holds
     * enough, never read then written, and an emptied row leaves the table.
     *
     * @return bool false, and nothing taken, when it does not hold that many
     */
    public function take(int $holderId, int $itemId, int $n): bool
    {
        $debited = $this->conn->executeStatement(
            "UPDATE players_items SET n = n - ?
              WHERE player_id = ? AND item_id = ? AND slot = '' AND equiped = '' AND n >= ?",
            [$n, $holderId, $itemId, $n]
        );
        if ($debited !== 1) {
            return false;
        }
        $this->conn->executeStatement(
            "DELETE FROM players_items WHERE player_id = ? AND item_id = ? AND slot = '' AND n <= 0",
            [$holderId, $itemId]
        );

        return true;
    }

    public function put(int $holderId, int $itemId, int $n): void
    {
        $this->conn->executeStatement(
            "INSERT INTO players_items (player_id, item_id, n, equiped, slot)
             VALUES (?, ?, ?, '', '')
             ON DUPLICATE KEY UPDATE n = n + VALUES(n)",
            [$holderId, $itemId, $n]
        );
    }
}
