<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The stones are crafting materials that can also be thrown: they never wear.
 *
 * A worn stone is an exemplar, which recipes cannot take. So every stone is
 * made whole again, and those loose in a bag go back into their stack. The
 * ones worn, on the ground or entrusted stay exemplars: whole, they go back
 * into the stack by themselves when taken off.
 */
final class Version20261229200000_StonesNeverWear extends AbstractMigration
{
    private const STONES = "'pierre', 'pierre_noire'";

    public function getDescription(): string
    {
        return 'les pierres ne s\'usent plus, et celles déjà usées redeviennent utilisables pour l\'artisanat';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE items SET wear_profile = 'none' WHERE name IN (" . self::STONES . ") AND wear_profile = ''");

        $this->addSql(
            "DELETE wear FROM players_bonus wear
               JOIN item_instances i ON i.entity_id = wear.player_id
               JOIN items it ON it.id = i.item_id
              WHERE wear.name = 'pv' AND i.destroyed = 0 AND it.name IN (" . self::STONES . ')'
        );

        $this->addSql('DROP TEMPORARY TABLE IF EXISTS loose_stones');
        $this->addSql(
            "CREATE TEMPORARY TABLE loose_stones AS
             SELECT i.id AS instance_id, i.entity_id, i.item_id, e.holder_id
               FROM item_instances i
               JOIN items it ON it.id = i.item_id
               JOIN players e ON e.id = i.entity_id
              WHERE it.name IN (" . self::STONES . ")
                AND e.holder_id IS NOT NULL AND e.slot = ''
                AND i.destroyed = 0 AND i.custom_name = '' AND i.quality = 0 AND i.params IS NULL
                AND NOT EXISTS (SELECT 1 FROM kept_items k WHERE k.exemplar_id = e.id)"
        );
        $this->addSql(
            'INSERT INTO players_items (player_id, item_id, n)
             SELECT holder_id, item_id, COUNT(*) FROM loose_stones GROUP BY holder_id, item_id
             ON DUPLICATE KEY UPDATE n = players_items.n + VALUES(n)'
        );
        $this->addSql('DELETE i FROM item_instances i JOIN loose_stones s ON s.instance_id = i.id');
        $this->addSql('DELETE e FROM players e JOIN loose_stones s ON s.entity_id = e.id');
        $this->addSql('DROP TEMPORARY TABLE loose_stones');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE items SET wear_profile = '' WHERE name IN (" . self::STONES . ") AND wear_profile = 'none'");
    }
}
