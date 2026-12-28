<?php

namespace App\Discovery;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * What each player has found, book by book: one line of `players_discoveries`
 * per subject, with the notes its book keeps on it.
 */
final class Discoveries
{
    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Open the page of a subject, or add to it.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $amend from the notes so far to the new ones
     * @return bool whether the page is new
     */
    public function record(int $playerId, Book $book, string $subject, callable $amend): bool
    {
        // Locked while it is amended: two kills at the same instant must both count
        return $this->db->transactional(function (Connection $db) use ($playerId, $book, $subject, $amend): bool {
            $page = [$playerId, $book->value, $subject];
            $isNew = (int) $db->executeStatement(
                "INSERT IGNORE INTO players_discoveries (player_id, book, subject, notes, found_at) VALUES (?, ?, ?, '{}', ?)",
                [...$page, time()]
            ) === 1;
            $notes = self::decode((string) $db->fetchOne('SELECT notes FROM players_discoveries WHERE player_id = ? AND book = ? AND subject = ? FOR UPDATE', $page));
            $amended = $amend($notes);
            if ($amended !== $notes) {
                $db->executeStatement(
                    'UPDATE players_discoveries SET notes = ? WHERE player_id = ? AND book = ? AND subject = ?',
                    [json_encode((object) $amended, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), ...$page]
                );
            }

            return $isNew;
        });
    }

    /** @return array<string, Discovery> by subject, the first found first */
    public function in(int $playerId, Book $book): array
    {
        return array_map(static fn (array $line): Discovery => new Discovery((int) $line['found_at'], self::decode((string) $line['notes'])), $this->db->fetchAllAssociativeIndexed(
            'SELECT subject, found_at, notes FROM players_discoveries WHERE player_id = ? AND book = ? ORDER BY found_at, subject',
            [$playerId, $book->value]
        ));
    }

    /** @return array<string, mixed> */
    private static function decode(string $notes): array
    {
        return (array) json_decode($notes, true);
    }
}
