<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229140000_MonsterStrikeBacks extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'ripostes d\'un monstre, comptées à part de ses actions, et distance qu\'il garde avec un feu';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT IGNORE INTO admin_settings (name, value) VALUES ('monster_fire_distance', '5')");
        $this->addSql("ALTER TABLE monster_types ADD COLUMN IF NOT EXISTS strike_backs INT NOT NULL DEFAULT 1
            COMMENT 'blows it answers during each turn of its attacker, whatever actions it has left'");
        $this->addSql("ALTER TABLE monster_attacks ADD COLUMN IF NOT EXISTS is_answer TINYINT(1) NOT NULL DEFAULT 0
            COMMENT 'struck back, without an action of its own'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM admin_settings WHERE name = 'monster_fire_distance'");
        $this->addSql('ALTER TABLE monster_types DROP COLUMN IF EXISTS strike_backs');
        $this->addSql('ALTER TABLE monster_attacks DROP COLUMN IF EXISTS is_answer');
    }
}
