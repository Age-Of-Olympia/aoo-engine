<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The legacy layout is gone: the redesigned HUD is the only interface, so the
 * `newHud` option no longer means anything.
 */
final class Version20261201100000_DropNewHudOption extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the obsolete newHud player option';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DELETE FROM players_options WHERE name = 'newHud'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO players_options (player_id, name)
             SELECT p.id, 'newHud'
             FROM players p
             WHERE NOT EXISTS (
                 SELECT 1 FROM players_options o
                 WHERE o.player_id = p.id AND o.name = 'newHud'
             )"
        );
    }
}
