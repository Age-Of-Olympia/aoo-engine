<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230100000_MonsterChangesPrey extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'un monstre peut changer de proie une fois par tour';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT IGNORE INTO admin_settings (name, value) VALUES ('monster_switch_gap', '3')");
        $this->addSql("ALTER TABLE monsters ADD COLUMN IF NOT EXISTS switched_at INT NULL DEFAULT NULL
            COMMENT 'when it last left its prey for a closer one: once a turn at most'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM admin_settings WHERE name = 'monster_switch_gap'");
        $this->addSql('ALTER TABLE monsters DROP COLUMN IF EXISTS switched_at');
    }
}
