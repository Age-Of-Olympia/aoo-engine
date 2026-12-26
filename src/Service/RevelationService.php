<?php

namespace App\Service;

use DomainException;

final class RevelationService
{
    /** Called under the cult lock, in the same transaction as the score or publication. */
    public static function unlock(?int $god, ?int $player = null, ?int $revelation = null): int
    {
        $params = [];
        $sql = 'INSERT INTO player_revelations (player_id, revelation_id)
            SELECT pg.player_id, r.id
              FROM player_gods pg
              JOIN cult_revelations r ON r.god_id=pg.god_id
              LEFT JOIN player_revelations pr ON pr.player_id=pg.player_id AND pr.revelation_id=r.id
             WHERE r.published=1 AND r.threshold<=pg.max_affinity AND pr.player_id IS NULL';
        if ($god !== null) {
            $sql .= ' AND pg.god_id=?';
            $params[] = $god;
        }
        if ($player !== null) {
            $sql .= ' AND pg.player_id=?';
            $params[] = $player;
        }
        if ($revelation !== null) {
            $sql .= ' AND r.id=?';
            $params[] = $revelation;
        }
        return (int) CultService::db()->executeStatement($sql, $params);
    }

    /** @return list<array<string,mixed>> */
    public static function read(int $player, int $god): array
    {
        $db = CultService::db();
        if (!$db->fetchOne('SELECT 1 FROM player_gods WHERE player_id=? AND god_id=?', [$player, $god])) {
            throw new DomainException('Divinité inconnue.');
        }

        // Only the nearest pending threshold is disclosed, after all acquired stories.
        $rows = $db->fetchAllAssociative(
            'SELECT pr.revelation_id, r.display_order, r.threshold,
                    IF(pr.player_id IS NULL, NULL, r.title) AS title,
                    IF(pr.player_id IS NULL, NULL, r.body) AS body,
                    IF(pr.player_id IS NULL, NULL, r.image_alt) AS image_alt
               FROM player_gods pg
               JOIN cult_revelations r ON r.god_id=pg.god_id
               LEFT JOIN player_revelations pr ON pr.revelation_id=r.id AND pr.player_id=pg.player_id
              WHERE pg.player_id=? AND pg.god_id=? AND (r.published=1 OR pr.player_id IS NOT NULL)
              ORDER BY r.display_order, r.id',
            [$player, $god]
        );
        $result = [];
        $nextThreshold = null;
        foreach ($rows as $row) {
            if ($row['revelation_id'] === null) {
                $threshold = (int) $row['threshold'];
                $nextThreshold = $nextThreshold === null ? $threshold : min($nextThreshold, $threshold);
                continue;
            }

            $entry = [
                'locked'=>false, 'position'=>(int) $row['display_order'],
                'title'=>$row['title'], 'body'=>$row['body'],
            ];
            if ($row['image_alt'] !== null) {
                $entry['image'] = (int) $row['revelation_id'];
                $entry['alt'] = $row['image_alt'];
            }
            $result[] = $entry;
        }
        if ($nextThreshold !== null) {
            $result[] = ['locked'=>true, 'threshold'=>$nextThreshold];
        }
        return $result;
    }

    /** @return array<string,mixed>|false */
    public static function illustration(int $player, int $id): array|false
    {
        return CultService::db()->fetchAssociative(
            'SELECT r.image_mime, r.illustration
               FROM player_revelations pr
               JOIN cult_revelations r ON r.id=pr.revelation_id
               JOIN player_gods pg ON pg.player_id=pr.player_id AND pg.god_id=r.god_id
              WHERE pr.player_id=? AND pr.revelation_id=? AND r.illustration IS NOT NULL',
            [$player, $id]
        );
    }

    /** @param array<string,mixed>|false $image */
    public static function sendImage(array|false $image): never
    {
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');
        if (!$image) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: '.$image['image_mime']);
        echo $image['illustration'];
        exit;
    }
}
