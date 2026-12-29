<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229140000_MonsterKeptActions extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'réglages de départ : actions gardées pour riposter, et distance qu\'un monstre garde avec un feu';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT IGNORE INTO admin_settings (name, value) VALUES ('monster_kept_actions', '0'), ('monster_fire_distance', '5')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM admin_settings WHERE name IN ('monster_kept_actions', 'monster_fire_distance')");
    }
}
