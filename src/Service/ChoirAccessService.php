<?php
namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class ChoirAccessService
{
    // One lock order for threshold edits, multi-god prayers and sends.
    public static function lock(): void
    {
        CultService::db()->fetchFirstColumn('SELECT god_id FROM cults ORDER BY god_id FOR UPDATE');
    }

    public static function sync(?int $player=null): void
    {
        $db=CultService::db();
        self::lock();
        $threshold=PantheonSettingsService::all()['choir'];
        $filter=$player===null?'':" AND a.player_id=$player";
        $db->executeStatement("UPDATE choir_access_periods a JOIN choir_sequences s ON s.god_id=a.god_id
            LEFT JOIN player_gods g ON g.player_id=a.player_id AND g.god_id=a.god_id
            SET a.ends=s.seq+1 WHERE a.ends IS NULL AND (g.affinity IS NULL OR g.affinity<?) $filter",[$threshold]);
        $db->executeStatement("INSERT INTO choir_access_periods(player_id,god_id,starts)
            SELECT a.player_id,a.god_id,s.seq+1 FROM player_gods a JOIN choir_sequences s ON s.god_id=a.god_id
            WHERE a.affinity>=? $filter AND NOT EXISTS (SELECT 1 FROM choir_access_periods x
                WHERE x.player_id=a.player_id AND x.god_id=a.god_id AND x.ends IS NULL)
            ON DUPLICATE KEY UPDATE ends=NULL",[$threshold]);
    }
}
